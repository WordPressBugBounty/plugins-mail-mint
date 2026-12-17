<?php
/**
 * OrderIndexRepository: reads of the WooCommerce order index that are not segment conditions.
 *
 * @package Mint\MRM\Database\Repositories
 * @since   1.33.0
 */

namespace Mint\MRM\Database\Repositories;

use Mint\MRM\DataBase\Tables\WCOrderIndexSchema;

/**
 * Class OrderIndexRepository
 *
 * @since 1.33.0
 */
class OrderIndexRepository {

	/**
	 * The payment or shipping method ids found on indexed orders, so a gateway that was removed but
	 * still has orders can be picked.
	 *
	 * @param string $kind `payment` or `shipping`.
	 * @return string[]
	 * @since 1.33.0
	 */
	public static function methods_seen( $kind ) {
		global $wpdb;

		$key   = 'mint_wc_methods_seen_' . ( 'shipping' === $kind ? 'shipping' : 'payment' );
		$found = get_transient( $key );
		if ( is_array( $found ) ) {
			return $found;
		}

		// Every shipping line is stored, not only the first method of an order. The list is kept for an hour.
		if ( 'shipping' === $kind ) {
			$lines = $wpdb->prefix . WCOrderIndexSchema::$lines_table_name;
			$found = $wpdb->get_col( "SELECT DISTINCT code FROM `{$lines}` WHERE line_type = 'shipping' AND code <> '' ORDER BY code LIMIT 200" ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
		} else {
			$orders = $wpdb->prefix . WCOrderIndexSchema::$table_name;
			$found  = $wpdb->get_col( "SELECT DISTINCT payment_method FROM `{$orders}` WHERE payment_method <> '' ORDER BY payment_method LIMIT 200" ); // phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
		}
		$found = is_array( $found ) ? array_map( 'strval', $found ) : array();
		set_transient( $key, $found, HOUR_IN_SECONDS );

		return $found;
	}
}
