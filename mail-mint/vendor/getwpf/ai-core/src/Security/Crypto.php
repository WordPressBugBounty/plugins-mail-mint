<?php
/**
 * Encryption for stored API keys: AES-256-CBC with encrypt-then-MAC.
 *
 * Stored format: "v2:" . base64( iv(16) . hmac(32) . ciphertext ).
 * The HMAC-SHA256 covers iv . ciphertext, so tampered or truncated values
 * are rejected instead of decrypting to garbage. Encryption and MAC keys are
 * derived separately from the WordPress salts and a context string, so a
 * value encrypted for one context does not decrypt in another.
 *
 * decryptLegacy() reads the format Mail Mint and WPFunnels stored before
 * ai-core (base64( iv . ciphertext ), no MAC), for migration only.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Encrypts and decrypts secrets bound to a context.
 */
final class Crypto {

	/**
	 * Marker of the current format.
	 */
	const PREFIX = 'v2:';

	/**
	 * Legacy context of Mail Mint's `_mrm_ai_settings`.
	 */
	const LEGACY_MAIL_MINT = 'mail-mint-ai';

	/**
	 * Legacy context of WPFunnels' `_wpfnl_ai_settings`.
	 */
	const LEGACY_WPFUNNELS = 'wpfunnels-ai';

	/**
	 * Cipher.
	 */
	const CIPHER = 'aes-256-cbc';

	/**
	 * Context the keys are bound to.
	 *
	 * @var string
	 */
	private $context;

	/**
	 * Constructor.
	 *
	 * @param string $context Context, e.g. 'getwpf-ai'.
	 */
	public function __construct( string $context = 'getwpf-ai' ) {
		$this->context = $context;
	}

	/**
	 * Whether this server can encrypt at all.
	 *
	 * @return bool
	 */
	public static function available(): bool {
		return function_exists( 'openssl_encrypt' ) && function_exists( 'hash_hmac' ) && '' !== self::salt();
	}

	/**
	 * Encrypt a secret.
	 *
	 * @param string $plaintext Secret.
	 * @return string Stored value, or '' if empty input or encryption is unavailable.
	 */
	public function encrypt( string $plaintext ): string {
		if ( '' === $plaintext || ! self::available() ) {
			return '';
		}

		$iv     = random_bytes( 16 );
		$cipher = openssl_encrypt( $plaintext, self::CIPHER, $this->key( 'enc' ), OPENSSL_RAW_DATA, $iv );
		if ( false === $cipher ) {
			return '';
		}
		$mac = hash_hmac( 'sha256', $iv . $cipher, $this->key( 'mac' ), true );

		return self::PREFIX . base64_encode( $iv . $mac . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Decrypt a value made by encrypt().
	 *
	 * @param string $stored Stored value.
	 * @return string|null Plaintext; '' for an empty value; null when the value
	 *                     is tampered, truncated, from another context, or the
	 *                     salts changed (the profile then needs reconnecting).
	 */
	public function decrypt( string $stored ) {
		if ( '' === $stored ) {
			return '';
		}
		if ( 0 !== strpos( $stored, self::PREFIX ) || ! self::available() ) {
			return null;
		}

		$raw = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw || strlen( $raw ) <= 48 ) {
			return null;
		}

		$iv     = substr( $raw, 0, 16 );
		$mac    = substr( $raw, 16, 32 );
		$cipher = substr( $raw, 48 );

		if ( ! hash_equals( hash_hmac( 'sha256', $iv . $cipher, $this->key( 'mac' ), true ), $mac ) ) {
			return null;
		}

		$plain = openssl_decrypt( $cipher, self::CIPHER, $this->key( 'enc' ), OPENSSL_RAW_DATA, $iv );

		return false === $plain ? null : $plain;
	}

	/**
	 * Decrypt a value in the pre-ai-core format (no MAC).
	 *
	 * Without a MAC a wrong key can occasionally "decrypt" to garbage, so the
	 * result is accepted only if it looks like an API key (printable ASCII,
	 * no spaces). Garbage is never returned as a key.
	 *
	 * @param string $stored         Legacy stored value.
	 * @param string $legacy_context LEGACY_MAIL_MINT or LEGACY_WPFUNNELS.
	 * @return string|null Plaintext, '' for empty, or null if unreadable.
	 */
	public static function decryptLegacy( string $stored, string $legacy_context ) {
		if ( '' === $stored ) {
			return '';
		}
		if ( ! function_exists( 'openssl_decrypt' ) || '' === self::salt() ) {
			return null;
		}

		$raw = base64_decode( $stored, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw || strlen( $raw ) <= 16 ) {
			return null;
		}

		$key   = hash( 'sha256', $legacy_context . '|' . self::salt(), true );
		$plain = openssl_decrypt( substr( $raw, 16 ), self::CIPHER, $key, OPENSSL_RAW_DATA, substr( $raw, 0, 16 ) );

		if ( false === $plain || ! preg_match( '/^[\x21-\x7e]+$/', $plain ) ) {
			return null;
		}

		return $plain;
	}

	/**
	 * Derive a purpose-specific key from the salts and context.
	 *
	 * @param string $purpose 'enc' or 'mac'.
	 * @return string 32 raw bytes.
	 */
	private function key( string $purpose ): string {
		$master = hash( 'sha256', 'getwpf-ai-core|' . $this->context . '|' . self::salt(), true );
		return hash_hmac( 'sha256', $purpose, $master, true );
	}

	/**
	 * WordPress salts used as key material (same source as the legacy code).
	 *
	 * @return string
	 */
	private static function salt(): string {
		$salt = ( defined( 'AUTH_KEY' ) ? AUTH_KEY : '' ) . ( defined( 'SECURE_AUTH_KEY' ) ? SECURE_AUTH_KEY : '' );
		if ( '' === $salt && function_exists( 'wp_salt' ) ) {
			$salt = wp_salt( 'auth' );
		}
		return (string) $salt;
	}
}
