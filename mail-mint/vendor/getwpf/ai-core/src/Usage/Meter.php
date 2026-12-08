<?php
/**
 * AI usage meter and limits (spec §9.1; replaces WPFunnels' unused AiGuardrails).
 *
 * Usage is stored as daily totals in {prefix}getwpf_ai_usage, one row per
 * day, user, client, profile, plugin and model: requests, input and output
 * tokens. Free shows site totals; per-user/client detail is a Pro screen.
 *
 * Limits (settings['limits']):
 * - requests_per_minute per user (default 30; 0 = off);
 * - daily_tokens_per_user (default 0 = off);
 * - monthly_tokens_site (default 0 = off).
 *
 * When a limit is reached the provider call is refused with `rate_limited`
 * (data: status 429, retry_after seconds, limit).
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Usage;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Settings\Settings;

/**
 * Usage meter.
 */
final class Meter {

	/**
	 * Table name without the site prefix.
	 */
	const TABLE = 'getwpf_ai_usage';

	/**
	 * Option holding the installed table schema version.
	 */
	const DB_VERSION_OPTION = 'getwpf_ai_usage_db';

	/**
	 * Current table schema version.
	 */
	const DB_VERSION = '1';

	/**
	 * Default limits.
	 */
	const DEFAULT_LIMITS = array(
		'requests_per_minute'   => 30,
		'daily_tokens_per_user' => 0,
		'monthly_tokens_site'   => 0,
	);

	/**
	 * Transient prefix of the per-user request counter.
	 */
	const RATE_KEY = 'getwpf_ai_rate_';

	/**
	 * Hook the table install.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'admin_init', array( __CLASS__, 'maybeInstall' ) );
	}

	/**
	 * Configured limits with defaults.
	 *
	 * @return array{requests_per_minute: int, daily_tokens_per_user: int, monthly_tokens_site: int}
	 */
	public static function limits(): array {
		$all    = Settings::all();
		$stored = isset( $all['limits'] ) && is_array( $all['limits'] ) ? $all['limits'] : array();
		$limits = array();
		foreach ( self::DEFAULT_LIMITS as $key => $default ) {
			$limits[ $key ] = isset( $stored[ $key ] ) ? max( 0, (int) $stored[ $key ] ) : $default;
		}
		/**
		 * Filter the effective AI limits.
		 *
		 * @param array $limits requests_per_minute, daily_tokens_per_user, monthly_tokens_site (0 = off).
		 */
		$filtered = apply_filters( 'getwpf_ai/limits', $limits );
		return is_array( $filtered ) ? array_merge( $limits, array_map( 'intval', array_intersect_key( $filtered, $limits ) ) ) : $limits;
	}

	/**
	 * Save limits (unknown keys ignored, negatives become 0).
	 *
	 * @param array $limits Limits.
	 * @return array Saved limits.
	 */
	public static function setLimits( array $limits ): array {
		$all     = Settings::all();
		$current = isset( $all['limits'] ) && is_array( $all['limits'] ) ? $all['limits'] : array();
		foreach ( array_keys( self::DEFAULT_LIMITS ) as $key ) {
			if ( array_key_exists( $key, $limits ) ) {
				$current[ $key ] = max( 0, (int) $limits[ $key ] );
			}
		}
		$all['limits'] = $current;
		Settings::save( $all );
		return self::limits();
	}

	/**
	 * Check the limits before a provider call and count the request.
	 *
	 * @param int $user_id User (0 = current).
	 * @return true|\WP_Error
	 */
	public static function check( int $user_id = 0 ) {
		$user_id = $user_id > 0 ? $user_id : ( function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 );
		$limits  = self::limits();

		if ( $limits['monthly_tokens_site'] > 0 && self::siteTokensThisMonth() >= $limits['monthly_tokens_site'] ) {
			$local = self::now() + self::offset();
			$next  = gmmktime( 0, 0, 0, (int) gmdate( 'n', $local ) + 1, 1, (int) gmdate( 'Y', $local ) );
			return self::limitError( 'monthly_tokens_site', max( 60, $next - $local ), __( 'This site\'s monthly AI limit is reached. It resets on the 1st of next month.', 'getwpf-ai' ) );
		}
		if ( $limits['daily_tokens_per_user'] > 0 && $user_id > 0 && self::userTokensToday( $user_id ) >= $limits['daily_tokens_per_user'] ) {
			$local = self::now() + self::offset();
			return self::limitError( 'daily_tokens_per_user', max( 60, DAY_IN_SECONDS - ( $local % DAY_IN_SECONDS ) ), __( 'Daily AI limit reached — resets at 00:00 (site time).', 'getwpf-ai' ) );
		}
		if ( $limits['requests_per_minute'] > 0 ) {
			$key   = self::RATE_KEY . $user_id;
			$count = (int) get_transient( $key );
			if ( $count >= $limits['requests_per_minute'] ) {
				return self::limitError( 'requests_per_minute', 60, __( 'Too many AI requests. Wait a minute and try again.', 'getwpf-ai' ) );
			}
			set_transient( $key, $count + 1, MINUTE_IN_SECONDS );
		}
		return true;
	}

	/**
	 * Add usage to today's totals.
	 *
	 * @param array $row user_id, client, profile, plugin, provider, model, input_tokens, output_tokens.
	 * @return bool
	 */
	public static function record( array $row ): bool {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return false;
		}
		self::maybeInstall();

		$table = self::table();
		$input = max( 0, (int) ( $row['input_tokens'] ?? 0 ) );
		$out   = max( 0, (int) ( $row['output_tokens'] ?? 0 ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table name only.
		$done = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} (day, user_id, client, profile, plugin, provider, model, requests, input_tokens, output_tokens)
				VALUES (%s, %d, %s, %s, %s, %s, %s, 1, %d, %d)
				ON DUPLICATE KEY UPDATE requests = requests + 1, input_tokens = input_tokens + VALUES(input_tokens), output_tokens = output_tokens + VALUES(output_tokens)",
				gmdate( 'Y-m-d', self::now() + self::offset() ),
				max( 0, (int) ( $row['user_id'] ?? 0 ) ),
				substr( (string) ( $row['client'] ?? 'copilot' ), 0, 64 ),
				substr( (string) ( $row['profile'] ?? '' ), 0, 64 ),
				substr( (string) ( $row['plugin'] ?? '' ), 0, 32 ),
				substr( (string) ( $row['provider'] ?? '' ), 0, 32 ),
				substr( (string) ( $row['model'] ?? '' ), 0, 100 ),
				$input,
				$out
			)
		);
		// phpcs:enable
		return false !== $done;
	}

	/**
	 * Daily totals between two site-local dates, newest first.
	 *
	 * @param string $from     Y-m-d.
	 * @param string $to       Y-m-d.
	 * @param bool   $detailed Group by user/client/profile/plugin/model too (Pro screen).
	 * @return array
	 */
	public static function totals( string $from, string $to, bool $detailed = false ): array {
		global $wpdb;
		if ( ! self::installed() ) {
			return array();
		}
		$table  = self::table();
		$fields = $detailed ? 'day, user_id, client, profile, plugin, provider, model' : 'day';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT {$fields}, SUM(requests) AS requests, SUM(input_tokens) AS input_tokens, SUM(output_tokens) AS output_tokens FROM {$table} WHERE day BETWEEN %s AND %s GROUP BY {$fields} ORDER BY day DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$from,
				$to
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Tokens used by a user today (site time).
	 *
	 * @param int $user_id User.
	 * @return int
	 */
	public static function userTokensToday( int $user_id ): int {
		global $wpdb;
		if ( ! self::installed() ) {
			return 0;
		}
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(input_tokens + output_tokens) FROM {$table} WHERE day = %s AND user_id = %d", gmdate( 'Y-m-d', self::now() + self::offset() ), $user_id ) );
	}

	/**
	 * Tokens used on the site this month (site time).
	 *
	 * @return int
	 */
	public static function siteTokensThisMonth(): int {
		global $wpdb;
		if ( ! self::installed() ) {
			return 0;
		}
		$table = self::table();
		$local = self::now() + self::offset();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(input_tokens + output_tokens) FROM {$table} WHERE day BETWEEN %s AND %s", gmdate( 'Y-m-01', $local ), gmdate( 'Y-m-t', $local ) ) );
	}

	/**
	 * Create or upgrade the table when its version changed.
	 *
	 * @return void
	 */
	public static function maybeInstall() {
		if ( self::DB_VERSION === get_option( self::DB_VERSION_OPTION ) ) {
			return;
		}
		global $wpdb;
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				day date NOT NULL,
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				client varchar(64) NOT NULL DEFAULT '',
				profile varchar(64) NOT NULL DEFAULT '',
				plugin varchar(32) NOT NULL DEFAULT '',
				provider varchar(32) NOT NULL DEFAULT '',
				model varchar(100) NOT NULL DEFAULT '',
				requests int(10) unsigned NOT NULL DEFAULT 0,
				input_tokens bigint(20) unsigned NOT NULL DEFAULT 0,
				output_tokens bigint(20) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY usage_key (day,user_id,client,profile,plugin,provider,model),
				KEY user_day (user_id,day)
			) {$charset};"
		);
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
	}

	/**
	 * Whether the table exists (installed at least once).
	 *
	 * @return bool
	 */
	public static function installed(): bool {
		return false !== get_option( self::DB_VERSION_OPTION );
	}

	/**
	 * Full table name for the current site.
	 *
	 * @return string
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * Limit error.
	 *
	 * @param string $limit       Limit name.
	 * @param int    $retry_after Seconds.
	 * @param string $message     Message.
	 * @return \WP_Error
	 */
	private static function limitError( string $limit, int $retry_after, string $message ): \WP_Error {
		return new \WP_Error(
			'rate_limited',
			$message,
			array(
				'status'      => 429,
				'retry_after' => $retry_after,
				'limit'       => $limit,
			)
		);
	}

	/**
	 * Current UTC timestamp.
	 *
	 * @return int
	 */
	private static function now(): int {
		return time();
	}

	/**
	 * Site timezone offset in seconds.
	 *
	 * @return int
	 */
	private static function offset(): int {
		return (int) round( (float) get_option( 'gmt_offset', 0 ) * HOUR_IN_SECONDS );
	}
}
