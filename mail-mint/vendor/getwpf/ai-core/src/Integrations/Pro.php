<?php
/**
 * Integration data (LMS, memberships, bookings, affiliates, third-party
 * forms) is a Pro feature (spec §13). A licensed Pro plugin turns it on:
 *
 *     add_filter( 'getwpf_ai/integration_data_enabled', '__return_true' );
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Integrations;

defined( 'ABSPATH' ) || exit;

/**
 * Pro gate for integration data.
 */
final class Pro {

	/**
	 * Whether integration data is enabled on this site.
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		return (bool) apply_filters( 'getwpf_ai/integration_data_enabled', false );
	}

	/**
	 * Permission part: an error when the feature is off.
	 *
	 * @return true|\WP_Error
	 */
	public static function check() {
		if ( self::enabled() ) {
			return true;
		}
		return new \WP_Error( 'getwpf_ai_pro_required', __( 'Reading LMS, membership, booking, affiliate and form data needs Mail Mint Pro or WPFunnels Pro with an active license.', 'getwpf-ai' ), array( 'status' => 403 ) );
	}
}
