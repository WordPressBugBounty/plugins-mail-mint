<?php
/**
 * Resolves the API key a provider call should use.
 *
 * A key defined in wp-config.php wins over the stored one, which keeps it out
 * of the database and DB dumps:
 *
 *     define( 'GETWPF_AI_ANTHROPIC_KEY', 'sk-ant-...' );
 *
 * A stored key that no longer decrypts (salts changed, value tampered) is
 * reported as needing reconnection. It is never sent to the provider.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Key lookup with wp-config constants and reconnect detection.
 */
final class KeyResolver {

	const SOURCE_CONSTANT = 'constant';
	const SOURCE_STORED   = 'stored';
	const SOURCE_NONE     = 'none';

	const STATUS_OK        = 'ok';
	const STATUS_MISSING   = 'missing';
	const STATUS_RECONNECT = 'reconnect';

	/**
	 * Crypto used for stored keys.
	 *
	 * @var Crypto
	 */
	private $crypto;

	/**
	 * Constructor.
	 *
	 * @param Crypto|null $crypto Crypto; defaults to the 'getwpf-ai' context.
	 */
	public function __construct( ?Crypto $crypto = null ) {
		$this->crypto = $crypto ? $crypto : new Crypto();
	}

	/**
	 * Name of the wp-config constant for a provider.
	 *
	 * @param string $provider Provider slug, e.g. 'anthropic'.
	 * @return string e.g. 'GETWPF_AI_ANTHROPIC_KEY'.
	 */
	public static function constantName( string $provider ): string {
		return 'GETWPF_AI_' . strtoupper( preg_replace( '/[^a-z0-9]/i', '_', $provider ) ) . '_KEY';
	}

	/**
	 * Whether the key for a provider is set in wp-config.php.
	 *
	 * @param string $provider Provider slug.
	 * @return bool
	 */
	public static function hasConstant( string $provider ): bool {
		$name = self::constantName( $provider );
		return defined( $name ) && is_string( constant( $name ) ) && '' !== constant( $name );
	}

	/**
	 * Resolve the key for a provider.
	 *
	 * @param string $provider   Provider slug.
	 * @param string $stored_key Encrypted value from settings ('' if none).
	 * @return array{key: string, source: string, status: string}
	 */
	public function resolve( string $provider, string $stored_key ): array {
		if ( self::hasConstant( $provider ) ) {
			return array(
				'key'    => (string) constant( self::constantName( $provider ) ),
				'source' => self::SOURCE_CONSTANT,
				'status' => self::STATUS_OK,
			);
		}

		if ( '' === $stored_key ) {
			return array(
				'key'    => '',
				'source' => self::SOURCE_NONE,
				'status' => self::STATUS_MISSING,
			);
		}

		$plain = $this->crypto->decrypt( $stored_key );
		if ( null === $plain || '' === $plain ) {
			return array(
				'key'    => '',
				'source' => self::SOURCE_STORED,
				'status' => self::STATUS_RECONNECT,
			);
		}

		return array(
			'key'    => $plain,
			'source' => self::SOURCE_STORED,
			'status' => self::STATUS_OK,
		);
	}

	/**
	 * Masked form for UIs: bullets plus the last 4 characters.
	 *
	 * @param string $key Plain key.
	 * @return string
	 */
	public static function mask( string $key ): string {
		return '' === $key ? '' : '••••' . substr( $key, -4 );
	}
}
