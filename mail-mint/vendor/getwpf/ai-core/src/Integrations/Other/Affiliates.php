<?php
/**
 * Affiliates (AffiliateWP) for toolset getwpf.affiliates (Pro).
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Integrations\Other;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\People\People;

/**
 * AffiliateWP stats and referrals.
 */
final class Affiliates {

	/**
	 * Whether AffiliateWP is active.
	 *
	 * @return bool
	 */
	public static function active(): bool {
		return function_exists( 'affiliate_wp' ) && function_exists( 'affwp_get_affiliate_id' );
	}

	/**
	 * Who may read affiliate data.
	 *
	 * @return bool
	 */
	public static function canRead(): bool {
		return current_user_can( 'manage_affiliates' ) || current_user_can( 'manage_options' );
	}

	/**
	 * Affiliate id of a person.
	 *
	 * @param mixed $person Person.
	 * @return array|\WP_Error { identity, affiliate_id }
	 */
	private static function affiliate( $person ) {
		$identity = People::resolve( $person );
		if ( is_wp_error( $identity ) ) {
			return $identity;
		}
		$id = $identity['user_id'] ? (int) affwp_get_affiliate_id( (int) $identity['user_id'] ) : 0;
		if ( ! $id ) {
			return new \WP_Error( 'not_found', 'This person is not an affiliate.' );
		}
		return array(
			'identity'     => $identity,
			'affiliate_id' => $id,
		);
	}

	/**
	 * Earnings, referrals and visits of an affiliate.
	 *
	 * @param array $input person.
	 * @return array|\WP_Error
	 */
	public static function stats( array $input ) {
		$found = self::affiliate( isset( $input['person'] ) ? $input['person'] : array() );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		$id = $found['affiliate_id'];
		return array(
			'person'          => $found['identity'],
			'affiliate_id'    => $id,
			'status'          => function_exists( 'affwp_get_affiliate_status' ) ? affwp_get_affiliate_status( $id ) : '',
			'earnings'        => function_exists( 'affwp_get_affiliate_earnings' ) ? (float) affwp_get_affiliate_earnings( $id ) : null,
			'unpaid_earnings' => function_exists( 'affwp_get_affiliate_unpaid_earnings' ) ? (float) affwp_get_affiliate_unpaid_earnings( $id ) : null,
			'referrals'       => function_exists( 'affwp_get_affiliate_referral_count' ) ? (int) affwp_get_affiliate_referral_count( $id ) : null,
			'visits'          => function_exists( 'affwp_get_affiliate_visit_count' ) ? (int) affwp_get_affiliate_visit_count( $id ) : null,
		);
	}

	/**
	 * Referrals of an affiliate.
	 *
	 * @param array $input person, status, page, per_page.
	 * @return array|\WP_Error
	 */
	public static function referrals( array $input ) {
		$found = self::affiliate( isset( $input['person'] ) ? $input['person'] : array() );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		$page     = max( 1, (int) ( isset( $input['page'] ) ? $input['page'] : 1 ) );
		$per_page = max( 1, min( 50, (int) ( isset( $input['per_page'] ) ? $input['per_page'] : 10 ) ) );
		$args     = array(
			'affiliate_id' => $found['affiliate_id'],
			'number'       => $per_page,
			'offset'       => ( $page - 1 ) * $per_page,
		);
		if ( ! empty( $input['status'] ) ) {
			$args['status'] = sanitize_key( (string) $input['status'] );
		}
		$rows = array();
		foreach ( (array) affiliate_wp()->referrals->get_referrals( $args ) as $referral ) {
			$rows[] = array(
				'id'          => (int) $referral->referral_id,
				'amount'      => (float) $referral->amount,
				'status'      => $referral->status,
				'reference'   => $referral->reference,
				'description' => $referral->description,
				'date'        => $referral->date,
			);
		}
		return array(
			'person'       => $found['identity'],
			'affiliate_id' => $found['affiliate_id'],
			'referrals'    => $rows,
			'page'         => $page,
			'per_page'     => $per_page,
			'has_more'     => count( $rows ) === $per_page,
		);
	}
}
