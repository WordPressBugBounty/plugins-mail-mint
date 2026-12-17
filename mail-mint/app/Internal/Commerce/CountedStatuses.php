<?php
/**
 * The WooCommerce order statuses that count as a purchase.
 *
 * @package Mint\MRM\Internal\Commerce
 * @since 1.33.0
 */

namespace Mint\MRM\Internal\Commerce;

/**
 * The one place the counted statuses are read.
 *
 * @since 1.33.0
 */
class CountedStatuses {

	/**
	 * Statuses counted when nothing is stored: orders that are paid.
	 *
	 * @var string[]
	 * @since 1.33.0
	 */
	const DEFAULTS = array( 'completed', 'processing' );

	/**
	 * Statuses that can never count: no money was received, or it went back.
	 *
	 * @var string[]
	 * @since 1.33.0
	 */
	const NEVER = array( 'refunded', 'failed', 'cancelled', 'pending', 'checkout-draft' );

	/**
	 * Option that holds the WooCommerce settings, and the key of this setting inside it.
	 *
	 * @since 1.33.0
	 */
	const OPTION = '_mrm_woocommerce_settings';
	const KEY    = 'counted_order_statuses';

	/**
	 * Get the counted statuses, without the `wc-` prefix.
	 *
	 * Falls back to the defaults when nothing usable is stored.
	 *
	 * @return string[]
	 * @since 1.33.0
	 */
	public static function get() {
		$settings = get_option( self::OPTION, array() );
		$stored   = is_array( $settings ) && isset( $settings[ self::KEY ] ) && is_array( $settings[ self::KEY ] ) ? $settings[ self::KEY ] : array();
		$stored   = array_values( array_unique( array_filter( array_map( 'strval', $stored ) ) ) );

		// A status can disappear when the plugin that added it is removed.
		$allowed = self::allowed();
		if ( $allowed ) {
			$stored = array_values( array_intersect( $stored, array_keys( $allowed ) ) );
		}

		return $stored ? $stored : self::DEFAULTS;
	}

	/**
	 * The SQL test for "this order counts as a purchase", for a `mint_wc_orders` alias.
	 *
	 * An order counts when its status is a counted one and money is left after refunds
	 * (or it is a free order with no refund). Totals and segments share this one rule.
	 *
	 * @param string $alias Alias of `mint_wc_orders` in the query. Fixed text from the caller, never user input.
	 * @return string Prepared SQL.
	 * @since 1.33.0
	 */
	public static function sql( $alias ) {
		global $wpdb;

		$statuses     = self::get();
		$placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );

		// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- one placeholder per status is built above.
		return $wpdb->prepare( "{$alias}.status IN ( {$placeholders} ) AND ( {$alias}.total - {$alias}.refunded_total > 0 OR ( {$alias}.total = 0 AND {$alias}.refunded_total = 0 ) )", $statuses );
	}

	/**
	 * The statuses the setting may hold: status name => label.
	 *
	 * Empty when WooCommerce is not loaded.
	 *
	 * @return array
	 * @since 1.33.0
	 */
	public static function allowed() {
		if ( ! function_exists( 'wc_get_order_statuses' ) ) {
			return array();
		}

		$allowed = array();
		foreach ( wc_get_order_statuses() as $name => $label ) {
			$name = 0 === strpos( $name, 'wc-' ) ? substr( $name, 3 ) : $name;
			if ( ! in_array( $name, self::NEVER, true ) ) {
				$allowed[ $name ] = $label;
			}
		}

		return $allowed;
	}

	/**
	 * Check a list of statuses before it is saved.
	 *
	 * @param mixed $statuses The list sent by the settings screen.
	 * @return string[]|\WP_Error The clean list, or an error naming what is wrong.
	 * @since 1.33.0
	 */
	public static function sanitize( $statuses ) {
		$statuses = is_array( $statuses ) ? array_values( array_unique( array_filter( array_map( 'sanitize_key', $statuses ) ) ) ) : array();

		if ( ! $statuses ) {
			return new \WP_Error( 'mint_counted_statuses_empty', __( 'Pick at least one order status that counts as a purchase.', 'mrm' ) );
		}

		$unknown = array_diff( $statuses, array_keys( self::allowed() ) );
		if ( $unknown ) {
			/* translators: %s: The order status that cannot be used. */
			return new \WP_Error( 'mint_counted_statuses_invalid', sprintf( __( 'This order status cannot count as a purchase: %s', 'mrm' ), reset( $unknown ) ) );
		}

		return $statuses;
	}
}
