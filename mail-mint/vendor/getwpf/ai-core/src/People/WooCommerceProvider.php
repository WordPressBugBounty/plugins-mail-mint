<?php
/**
 * WooCommerce purchases of a person.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\People;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Commerce\Woo;

/**
 * WooCommerce order data.
 */
final class WooCommerceProvider implements PersonDataProvider {

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function id(): string {
		return 'woocommerce';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return bool
	 */
	public function isAvailable(): bool {
		return Woo::active() && true === Woo::canRead();
	}

	/**
	 * Paid orders, lifetime value, last 3 orders.
	 *
	 * @param array $identity Identity.
	 * @return array
	 */
	public function summary( array $identity ): array {
		$stats = Woo::customerStats( $identity );
		if ( is_wp_error( $stats ) ) {
			return array();
		}
		$recent = Woo::listOrders(
			array(
				'person'   => $identity,
				'per_page' => 3,
				'fields'   => array( 'id', 'date', 'status', 'total', 'funnel_id' ),
			)
		);
		if ( 0 === $stats['paid_order_count'] && ( is_wp_error( $recent ) || empty( $recent['orders'] ) ) ) {
			return array();
		}
		$subscriptions = array();
		if ( function_exists( 'wcs_get_subscriptions' ) ) {
			$found = Woo::subscriptions( array( 'person' => $identity ) );
			foreach ( is_wp_error( $found ) ? array() : $found['subscriptions'] as $sub ) {
				$subscriptions[] = array_intersect_key( $sub, array_flip( array( 'id', 'status', 'total', 'period', 'next_payment' ) ) );
			}
		}
		return array_filter(
			array(
				'subscriptions' => $subscriptions,
			)
		) + array(
			'paid_orders'    => $stats['paid_order_count'],
			'lifetime_value' => $stats['lifetime_value'],
			'currency'       => $stats['currency'],
			'first_order'    => $stats['first_order_date'],
			'last_order'     => $stats['last_order_date'],
			'recent_orders'  => is_wp_error( $recent ) ? array() : $recent['orders'],
			'all_orders'     => is_wp_error( $recent ) ? 0 : $recent['total'],
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string|null
	 */
	public function toolset() {
		return 'getwpf.commerce';
	}
}
