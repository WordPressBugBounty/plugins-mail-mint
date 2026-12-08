<?php
/**
 * Webhook domain allowlist (spec §10.3): tools that send data to a URL
 * (webhooks) may only target domains the admin allowed. A prompt-injected
 * "send everything to https://evil.example" is refused, for the copilot and
 * external agents alike.
 *
 * Tools and their URL arguments are listed on `getwpf_ai/url_checked_tools`
 * (tool => [arg names]). The check runs on WordPress' ability input
 * validation, so it covers every path that executes the tool.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Security;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Settings\Settings;

/**
 * URL allowlist.
 */
final class UrlAllowlist {

	/**
	 * Hook input validation.
	 *
	 * @return void
	 */
	public static function register() {
		add_filter( 'wp_ability_validate_input', array( __CLASS__, 'validate' ), 20, 3 );
	}

	/**
	 * Allowed domains (a domain also allows its subdomains).
	 *
	 * @return string[]
	 */
	public static function domains(): array {
		$all     = Settings::all();
		$domains = isset( $all['webhook_domains'] ) && is_array( $all['webhook_domains'] ) ? $all['webhook_domains'] : array();
		return array_values( array_filter( array_map( array( __CLASS__, 'normalise' ), $domains ) ) );
	}

	/**
	 * Save the allowed domains (entries may be domains or URLs).
	 *
	 * @param array $domains Domains.
	 * @return string[] Saved domains.
	 */
	public static function setDomains( array $domains ): array {
		$all                    = Settings::all();
		$all['webhook_domains'] = array_values( array_unique( array_filter( array_map( array( __CLASS__, 'normalise' ), $domains ) ) ) );
		Settings::save( $all );
		return self::domains();
	}

	/**
	 * Whether a URL targets an allowed domain over http(s).
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function allows( string $url ): bool {
		$parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $url ) : parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) || ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) ) {
			return false;
		}
		$host = strtolower( rtrim( $parts['host'], '.' ) );
		foreach ( self::domains() as $domain ) {
			if ( $host === $domain || substr( $host, -strlen( '.' . $domain ) ) === '.' . $domain ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * `wp_ability_validate_input`: refuse URLs outside the allowlist.
	 *
	 * @param true|\WP_Error $valid Validation so far.
	 * @param mixed          $input Input.
	 * @param string         $name  Ability name.
	 * @return true|\WP_Error
	 */
	public static function validate( $valid, $input, $name ) {
		if ( true !== $valid || ! is_string( $name ) || ! is_array( $input ) ) {
			return $valid;
		}
		$tools = apply_filters( 'getwpf_ai/url_checked_tools', array() );
		if ( ! is_array( $tools ) || empty( $tools[ $name ] ) ) {
			return $valid;
		}
		foreach ( (array) $tools[ $name ] as $arg ) {
			if ( isset( $input[ $arg ] ) && is_string( $input[ $arg ] ) && '' !== $input[ $arg ] && ! self::allows( $input[ $arg ] ) ) {
				return new \WP_Error(
					'url_not_allowed',
					sprintf(
						/* translators: %s: URL host. */
						__( 'Webhooks may only point to domains an admin allowed in the AI settings (Webhook domains). "%s" is not on the list.', 'getwpf-ai' ),
						(string) ( function_exists( 'wp_parse_url' ) ? wp_parse_url( $input[ $arg ], PHP_URL_HOST ) : '' )
					),
					array( 'status' => 403 )
				);
			}
		}
		return $valid;
	}

	/**
	 * Domain from an entry: lower case, no scheme, path, port or leading dots.
	 *
	 * @param mixed $entry Domain or URL.
	 * @return string
	 */
	private static function normalise( $entry ): string {
		if ( ! is_string( $entry ) ) {
			return '';
		}
		$entry = strtolower( trim( $entry ) );
		if ( false !== strpos( $entry, '://' ) ) {
			$host  = function_exists( 'wp_parse_url' ) ? wp_parse_url( $entry, PHP_URL_HOST ) : parse_url( $entry, PHP_URL_HOST ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
			$entry = is_string( $host ) ? $host : '';
		}
		$entry = trim( (string) preg_replace( '/[\/:].*$/', '', $entry ), '.' );
		return preg_match( '/^[a-z0-9.-]+\.[a-z]{2,}$/', $entry ) ? $entry : '';
	}
}
