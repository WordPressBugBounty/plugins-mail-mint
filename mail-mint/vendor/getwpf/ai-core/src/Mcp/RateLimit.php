<?php
/**
 * Per-client rate limit for MCP tool calls (spec §7.2, §9.1).
 *
 * Fixed one-minute window per client (Application Password or OAuth grant),
 * or per user for a cookie session. Default 60 calls a minute
 * (`getwpf_ai/mcp_rate_limit`); with Pro a client's own limit on the External
 * agents screen wins. Over the limit a call returns
 *   { "error": "rate_limited", "retry_after": <seconds> }.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Mcp;

defined( 'ABSPATH' ) || exit;

/**
 * MCP rate limit.
 */
final class RateLimit {

	const DEFAULT_PER_MINUTE = 60;
	const WINDOW             = 60;
	const KEY                = 'getwpf_ai_mcp_rl_';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_filter( 'mcp_adapter_pre_tool_call', array( __CLASS__, 'check' ), 5, 2 );
	}

	/**
	 * Calls allowed per minute for a client.
	 *
	 * @param array|null $client Client or null.
	 * @return int 0 = unlimited.
	 */
	public static function limitFor( $client ): int {
		if ( is_array( $client ) && ! empty( $client['rate_limit'] ) && Clients::enabled() ) {
			return (int) $client['rate_limit'];
		}
		/**
		 * MCP tool calls allowed per client per minute (0 = no limit).
		 *
		 * @param int        $limit  Default 60.
		 * @param array|null $client Client, or null for a cookie session.
		 */
		return max( 0, (int) apply_filters( 'getwpf_ai/mcp_rate_limit', self::DEFAULT_PER_MINUTE, $client ) );
	}

	/**
	 * mcp_adapter_pre_tool_call: count the call, refuse it over the limit.
	 *
	 * @param mixed  $args      Tool arguments (or a WP_Error from an earlier filter).
	 * @param string $tool_name Tool name.
	 * @return mixed
	 */
	public static function check( $args, $tool_name = '' ) {
		if ( is_wp_error( $args ) ) {
			return $args;
		}
		$client = Clients::current();
		$limit  = self::limitFor( $client );
		if ( $limit <= 0 ) {
			return $args;
		}
		$key    = self::KEY . md5( null === $client ? 'user:' . get_current_user_id() : $client['id'] );
		$now    = time();
		$bucket = get_transient( $key );
		if ( ! is_array( $bucket ) || $now - (int) $bucket['start'] >= self::WINDOW ) {
			$bucket = array(
				'start' => $now,
				'count' => 0,
			);
		}
		if ( (int) $bucket['count'] >= $limit ) {
			$retry   = max( 1, self::WINDOW - ( $now - (int) $bucket['start'] ) );
			$payload = array(
				'error'       => 'rate_limited',
				'retry_after' => $retry,
				'message'     => sprintf( 'Too many tool calls: the limit is %d a minute. Retry after %d seconds.', $limit, $retry ),
			);
			return new \WP_Error( 'rate_limited', wp_json_encode( $payload ), $payload + array( 'status' => 429 ) );
		}
		++$bucket['count'];
		set_transient( $key, $bucket, self::WINDOW );
		return $args;
	}
}
