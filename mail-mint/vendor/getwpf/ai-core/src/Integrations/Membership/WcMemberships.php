<?php
/**
 * WooCommerce Memberships.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Integrations\Membership;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce Memberships: plans and user memberships through its API.
 */
final class WcMemberships implements Adapter {

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function id(): string {
		return 'wc-memberships';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return bool
	 */
	public function active(): bool {
		return function_exists( 'wc_memberships_get_user_memberships' ) && function_exists( 'wc_memberships_get_membership_plans' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array
	 */
	public function levels(): array {
		$rows = array();
		foreach ( (array) wc_memberships_get_membership_plans() as $plan ) {
			$rows[] = array(
				'id'     => (int) $plan->get_id(),
				'name'   => $plan->get_name(),
				'source' => $this->id(),
			);
		}
		return $rows;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $user_id User.
	 * @return array
	 */
	public function memberships( int $user_id ): array {
		$rows = array();
		foreach ( (array) wc_memberships_get_user_memberships( $user_id ) as $membership ) {
			$rows[] = array(
				'source'   => $this->id(),
				'level_id' => (int) $membership->get_plan_id(),
				'level'    => $membership->get_plan() ? $membership->get_plan()->get_name() : '',
			) + $this->state( $membership );
		}
		return $rows;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $level_id Level.
	 * @return array
	 */
	public function members( int $level_id ): array {
		$rows = array();
		$plan = function_exists( 'wc_memberships_get_membership_plan' ) ? wc_memberships_get_membership_plan( $level_id ) : null;
		if ( ! $plan ) {
			return $rows;
		}
		foreach ( (array) $plan->get_memberships( array( 'posts_per_page' => 2000 ) ) as $membership ) {
			$rows[ (int) $membership->get_user_id() ] = $this->state( $membership );
		}
		return $rows;
	}

	/**
	 * Status and dates.
	 *
	 * @param object $membership WC_Memberships_User_Membership.
	 * @return array
	 */
	private function state( $membership ): array {
		$start = $membership->get_start_date( 'Y-m-d' );
		$end   = $membership->get_end_date( 'Y-m-d' );
		return array(
			'status' => (string) $membership->get_status(),
			'start'  => $start ? $start : null,
			'end'    => $end ? $end : null,
		);
	}
}
