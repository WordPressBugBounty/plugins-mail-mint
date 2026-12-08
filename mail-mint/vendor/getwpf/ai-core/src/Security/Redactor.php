<?php
/**
 * Central redactor for secrets in tool arguments, tool results, logs and
 * error messages (spec §10.1).
 *
 * Two rules:
 *
 * - Any array or object key whose name contains a secret word (key, secret,
 *   token, password, authorization, ...) has its value replaced, whatever the
 *   value is. Names are split into words (snake_case, kebab-case, camelCase),
 *   so `api_key`, `smtpPassword` and `X-Auth-Token` match but `keyword` and
 *   `author` do not. A bare `key` is treated as an identifier (custom field
 *   and setting keys), not a secret.
 * - Any string has well-known credential formats masked in place: provider
 *   API keys (sk-…, sk-ant-…, AIza…), GitHub and Slack tokens, Bearer/Basic
 *   authorization values and private-key blocks.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Secret redaction.
 */
final class Redactor {

	/**
	 * Replacement for a secret.
	 */
	const MASK = '[redacted]';

	/**
	 * Words that mark a key as secret.
	 */
	const SECRET_WORDS = array(
		'key',
		'apikey',
		'secret',
		'token',
		'password',
		'passwd',
		'pwd',
		'passphrase',
		'authorization',
		'auth',
		'credential',
		'credentials',
		'bearer',
		'cookie',
		'salt',
		'nonce',
	);

	/**
	 * Key names that contain a secret word but are not secrets.
	 */
	const SAFE_KEYS = array(
		'key', // Usually an identifier (custom field, setting); key values are still caught by PATTERNS.
		'primary_key',
		'key_id',
		'meta_key',
		'option_key',
		'idempotency_key',
		'sort_key',
		'group_key',
		'field_key',
		'merge_key',
		'token_count',
		'input_tokens',
		'output_tokens',
		'max_tokens',
		'total_tokens',
	);

	/**
	 * Credential formats masked inside any string: pattern => replacement.
	 */
	const PATTERNS = array(
		'/-----BEGIN [A-Z ]*PRIVATE KEY-----.*?-----END [A-Z ]*PRIVATE KEY-----/s' => self::MASK,
		'/\b(Bearer|Basic)\s+[A-Za-z0-9\-._~+\/]{8,}=*/i' => '$1 ' . self::MASK,
		'/\bsk-(?:ant-|proj-)?[A-Za-z0-9_\-]{16,}/'       => self::MASK,
		'/\bAIza[0-9A-Za-z_\-]{30,}/'                     => self::MASK,
		'/\b(?:ghp|gho|ghu|ghs|ghr|github_pat)_[A-Za-z0-9_]{20,}/' => self::MASK,
		'/\bxox[abposr]-[A-Za-z0-9\-]{10,}/'              => self::MASK,
	);

	/**
	 * Redact a value of any shape: arrays and objects recursively, strings by pattern.
	 *
	 * Objects are returned as arrays (results are JSON-encoded anyway).
	 *
	 * @param mixed $data  Value.
	 * @param int   $depth Recursion guard.
	 * @return mixed
	 */
	public static function redact( $data, int $depth = 0 ) {
		if ( is_string( $data ) ) {
			return self::text( $data );
		}
		if ( $depth > 32 ) {
			return $data;
		}
		if ( is_object( $data ) ) {
			if ( $data instanceof \JsonSerializable ) {
				$data = $data->jsonSerialize();
				return is_array( $data ) || is_object( $data ) || is_string( $data ) ? self::redact( $data, $depth + 1 ) : $data;
			}
			if ( $data instanceof \stdClass ) {
				$data = (array) $data;
				if ( ! $data ) {
					return new \stdClass(); // Keep `{}` for empty objects.
				}
			} else {
				return $data;
			}
		}
		if ( ! is_array( $data ) ) {
			return $data;
		}

		$out = array();
		foreach ( $data as $key => $value ) {
			if ( is_string( $key ) && self::isSecretKey( $key ) && null !== $value && '' !== $value && ! is_bool( $value ) ) {
				$out[ $key ] = self::MASK;
				continue;
			}
			$out[ $key ] = self::redact( $value, $depth + 1 );
		}
		return $out;
	}

	/**
	 * Mask credential formats inside a string.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function text( string $text ): string {
		if ( '' === $text ) {
			return $text;
		}
		foreach ( self::PATTERNS as $pattern => $replacement ) {
			$masked = preg_replace( $pattern, $replacement, $text );
			if ( null !== $masked ) {
				$text = $masked;
			}
		}
		return $text;
	}

	/**
	 * Redact the message of a WP_Error (data is redacted too).
	 *
	 * @param \WP_Error $error Error.
	 * @return \WP_Error
	 */
	public static function error( \WP_Error $error ): \WP_Error {
		$code = $error->get_error_code();
		$data = $error->get_error_data();
		return new \WP_Error( $code, self::text( $error->get_error_message() ), null === $data ? '' : self::redact( $data ) );
	}

	/**
	 * Whether a key name marks a secret value.
	 *
	 * @param string $key Key name.
	 * @return bool
	 */
	public static function isSecretKey( string $key ): bool {
		// camelCase → snake_case, then split into words.
		$snake = strtolower( (string) preg_replace( '/([a-z0-9])([A-Z])/', '$1_$2', $key ) );
		$snake = (string) preg_replace( '/[^a-z0-9]+/', '_', $snake );
		$snake = trim( $snake, '_' );

		if ( in_array( $snake, self::SAFE_KEYS, true ) ) {
			return false;
		}
		foreach ( explode( '_', $snake ) as $word ) {
			if ( in_array( $word, self::SECRET_WORDS, true ) ) {
				return true;
			}
		}
		return false;
	}
}
