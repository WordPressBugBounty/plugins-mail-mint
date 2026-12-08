<?php
/**
 * Email digest of pending MCP approvals (spec §7.4, D6, Pro).
 *
 * Opt-in, off by default. Every 15 minutes, if new requests arrived since the
 * last email, one email goes out with the count and a link to the approvals
 * screen. Link only: no tool names, arguments or customer data in the email.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Mcp;

defined( 'ABSPATH' ) || exit;

/**
 * Approval digest.
 */
final class Digest {

	const OPTION      = 'getwpf_ai_approvals_email';
	const LAST_OPTION = 'getwpf_ai_approvals_email_last';
	const CRON_HOOK   = 'getwpf_ai_approvals_digest';
	const SCHEDULE    = 'getwpf_ai_15min';
	const INTERVAL    = 15 * MINUTE_IN_SECONDS;

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- 15 minutes is the spec'd batch.
		add_action( self::CRON_HOOK, array( __CLASS__, 'send' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	/**
	 * Add the 15-minute schedule.
	 *
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public static function schedules( $schedules ) {
		$schedules                   = is_array( $schedules ) ? $schedules : array();
		$schedules[ self::SCHEDULE ] = array(
			'interval' => self::INTERVAL,
			'display'  => __( 'Every 15 minutes', 'getwpf-ai' ),
		);
		return $schedules;
	}

	/**
	 * Settings: { enabled: bool, to: email }.
	 *
	 * @return array
	 */
	public static function settings(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		return array(
			'enabled' => ! empty( $stored['enabled'] ),
			'to'      => isset( $stored['to'] ) && is_email( $stored['to'] ) ? $stored['to'] : (string) get_option( 'admin_email' ),
		);
	}

	/**
	 * Save settings.
	 *
	 * @param bool   $enabled On/off.
	 * @param string $to      Recipient.
	 * @return array Saved settings.
	 */
	public static function save( bool $enabled, string $to ): array {
		$to = sanitize_email( $to );
		update_option(
			self::OPTION,
			array(
				'enabled' => $enabled,
				'to'      => is_email( $to ) ? $to : '',
			),
			false
		);
		if ( $enabled ) {
			update_option( self::LAST_OPTION, current_time( 'mysql', true ), false ); // Only requests from now on.
		}
		self::schedule();
		return self::settings();
	}

	/**
	 * Whether the digest should run.
	 *
	 * @return bool
	 */
	public static function active(): bool {
		return Approvals::available() && self::settings()['enabled'];
	}

	/**
	 * Keep the cron event in step with the setting.
	 *
	 * @return void
	 */
	public static function schedule() {
		if ( ! function_exists( 'wp_next_scheduled' ) ) {
			return;
		}
		$next = wp_next_scheduled( self::CRON_HOOK );
		if ( self::active() && ! $next ) {
			wp_schedule_event( time() + self::INTERVAL, self::SCHEDULE, self::CRON_HOOK );
		} elseif ( ! self::active() && $next ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}
	}

	/**
	 * Cron: email when new requests arrived since the last email.
	 *
	 * @return bool Whether an email was sent.
	 */
	public static function send(): bool {
		if ( ! self::active() ) {
			return false;
		}
		$since = (string) get_option( self::LAST_OPTION, '' );
		$new   = Approvals::pendingCount( $since );
		if ( $new < 1 ) {
			return false;
		}
		$total = Approvals::pendingCount();
		$site  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );

		/* translators: 1: site name, 2: number of requests */
		$subject = sprintf( _n( '[%1$s] %2$d AI agent request waits for your approval', '[%1$s] %2$d AI agent requests wait for your approval', $total, 'getwpf-ai' ), $site, $total );
		$body    = sprintf(
			/* translators: 1: number of requests, 2: link */
			__( "External AI agents asked to run %1\$d tool call(s) on your site that need a human approval.\n\nReview them here (you will be asked to log in):\n%2\$s\n\nRequests expire after 24 hours. You can turn these emails off on the same screen.", 'getwpf-ai' ),
			$total,
			Approvals::approveUrl()
		);

		update_option( self::LAST_OPTION, current_time( 'mysql', true ), false );
		return (bool) wp_mail( self::settings()['to'], $subject, $body );
	}
}
