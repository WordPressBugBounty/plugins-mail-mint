<?php
/**
 * Authorization guard for the telemetry consent (opt-in / opt-out) links.
 *
 * @package Mint\MRM\Internal\Tracking
 * @since 1.32.2
 */

namespace Mint\MRM\Internal\Tracking;

/**
 * Blocks unauthorized telemetry opt-in/opt-out requests for Mail Mint.
 *
 * The Linno telemetry SDK's `Consent::handle_optin_optout()` runs on `admin_init`,
 * which also fires for unauthenticated admin-ajax.php / admin-post.php requests.
 * Several Linno plugins ship the SDK under the same namespace and whichever copy
 * loads first wins, so Mail Mint cannot rely on its own (patched) SDK copy being the
 * one that runs. This guard runs first, independent of the SDK version, and for an
 * unauthorized request unhooks the SDK handler and strips the `plugin` query arg.
 *
 * A valid nonce authorizes the request. A same-site wp-admin Referer header is the
 * fallback, so the consent notice keeps working when an older SDK copy (whose links
 * carry no nonce) wins the class collision.
 *
 * @since 1.32.2
 */
class TelemetryConsentGuard {

	/**
	 * SDK client slug for Mail Mint.
	 *
	 * @var string
	 */
	const SLUG = 'mail-mint';

	/**
	 * Register the guard.
	 *
	 * @return void
	 * @since 1.32.2
	 */
	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'guard_consent_request' ), 1 );
	}

	/**
	 * Reject unauthorized opt-in/opt-out requests before the SDK handles them.
	 *
	 * @return void
	 * @since 1.32.2
	 */
	public static function guard_consent_request() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The nonce is verified below.
		if ( ! isset( $_GET['plugin'], $_GET['action'] ) ) {
			return;
		}

		if ( self::SLUG !== sanitize_key( wp_unslash( $_GET['plugin'] ) ) ) {
			return;
		}

		$action = sanitize_key( wp_unslash( $_GET['action'] ) );
		$nonce  = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $action, array( 'optin', 'optout' ), true ) ) {
			return;
		}

		$is_admin_post = isset( $GLOBALS['pagenow'] ) && 'admin-post.php' === $GLOBALS['pagenow'];
		$can_manage    = ! wp_doing_ajax() && ! $is_admin_post && current_user_can( 'manage_options' );
		$is_authorized = $can_manage
			&& (
				false !== wp_verify_nonce( $nonce, self::SLUG . '_telemetry_' . $action )
				|| self::is_same_site_admin_referer()
			);

		if ( $is_authorized ) {
			return;
		}

		self::block_sdk_consent_handler();

		// A real admin whose browser strips the Referer would otherwise see the notice
		// come back with no explanation.
		if ( $can_manage ) {
			add_action( 'admin_notices', array( __CLASS__, 'render_consent_rejected_notice' ) );
		}
	}

	/**
	 * Whether the request was referred by a wp-admin page on this site.
	 *
	 * Reads the Referer header only: wp_get_referer() prefers the `_wp_http_referer`
	 * request argument, which anyone can put in a link. The scheme is ignored so an
	 * http/https mismatch behind a proxy does not reject real admins.
	 *
	 * @return bool
	 * @since 1.32.2
	 */
	private static function is_same_site_admin_referer() {
		if ( empty( $_SERVER['HTTP_REFERER'] ) ) {
			return false;
		}

		$referer = wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) );
		$admin   = wp_parse_url( admin_url() );

		if ( empty( $referer['host'] ) || empty( $admin['host'] ) ) {
			return false;
		}

		if ( strtolower( $referer['host'] ) !== strtolower( $admin['host'] ) ) {
			return false;
		}

		if ( ( isset( $referer['port'] ) ? $referer['port'] : null ) !== ( isset( $admin['port'] ) ? $admin['port'] : null ) ) {
			return false;
		}

		$admin_path = trailingslashit( isset( $admin['path'] ) ? $admin['path'] : '/wp-admin/' );

		return isset( $referer['path'] ) && 0 === strpos( $referer['path'], $admin_path );
	}

	/**
	 * Stop every SDK consent handler from acting on the current request.
	 *
	 * Unhooks Consent::handle_optin_optout() whichever SDK copy registered it, and drops
	 * the `plugin` query arg for SDK versions that read it elsewhere. `action` is left
	 * alone because core admin-ajax / admin-post routing depends on it.
	 *
	 * @return void
	 * @since 1.32.2
	 */
	private static function block_sdk_consent_handler() {
		unset( $_GET['plugin'], $_REQUEST['plugin'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Discards the input of a rejected request.

		global $wp_filter;

		if ( empty( $wp_filter['admin_init'] ) || ! $wp_filter['admin_init'] instanceof \WP_Hook ) {
			return;
		}

		foreach ( $wp_filter['admin_init']->callbacks as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$function = $callback['function'];

				if (
					is_array( $function )
					&& isset( $function[0], $function[1] )
					&& $function[0] instanceof \LinnoSDK\Telemetry\Consent
					&& 'handle_optin_optout' === $function[1]
				) {
					remove_action( 'admin_init', $function, $priority );
				}
			}
		}
	}

	/**
	 * Tell an administrator that their telemetry choice was not saved.
	 *
	 * @return void
	 * @since 1.32.2
	 */
	public static function render_consent_rejected_notice() {
		printf(
			'<div class="notice notice-error is-dismissible"><p>%s</p></div>',
			esc_html__( 'Mail Mint could not verify your usage-tracking choice, so it was not saved. Please use the Allow / Do not allow buttons in the notice again.', 'mrm' )
		);
	}
}
