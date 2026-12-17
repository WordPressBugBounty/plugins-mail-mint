<?php
/**
 * Rewrites a customer's WooCommerce totals row from the order index.
 *
 * @package Mint\MRM\Internal\Commerce
 * @since 1.33.0
 */

namespace Mint\MRM\Internal\Commerce;

// This class is the data layer of the customer totals: it reads and writes its own tables directly.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

use Mint\MRM\DataBase\Tables\WCCustomerSchema;
use Mint\MRM\DataBase\Tables\WCOrderIndexSchema;
use Mint\MRM\Utilities\Helper\WPMLHelper;

/**
 * A totals row is always computed from the index and written whole. Nothing adds to it or
 * subtracts from it, so it cannot drift.
 *
 * @since 1.33.0
 */
class CustomerTotals {

	/**
	 * Whether the refunded total and coupon order count columns exist, or null when not read yet.
	 *
	 * @var bool|null
	 */
	private static $new_columns = null;


	/**
	 * Rewrite the `mint_wc_customers` row of one email, or remove it when no order counts.
	 *
	 * An order counts when its status is a counted one and money is left after refunds
	 * (or it is a free order with no refund).
	 *
	 * @param string $email Customer email.
	 * @return void
	 * @since 1.33.0
	 */
	public function recompute( $email ) {
		global $wpdb;

		$email = strtolower( trim( (string) $email ) );
		if ( '' === $email ) {
			return;
		}

		$orders_table = $wpdb->prefix . WCOrderIndexSchema::$table_name;
		$lines_table  = $wpdb->prefix . WCOrderIndexSchema::$lines_table_name;
		$totals_table = $wpdb->prefix . WCCustomerSchema::$table_name;

		// One row per order, so an order whose two emails are the same counts once.
		$counted = $wpdb->prepare( '( o.billing_email = %s OR o.account_email = %s ) AND ', $email, $email ) . CountedStatuses::sql( 'o' );

		// phpcs:disable WordPress.DB.PreparedSQL -- $counted is prepared above; table names come from the prefix and fixed schema names.
		$totals = $wpdb->get_row(
			"SELECT COUNT(*) AS orders, SUM( o.parent_id = 0 ) AS order_count, SUM( o.total - o.refunded_total ) AS value, MIN( o.created_gmt ) AS first_gmt, MAX( o.created_gmt ) AS last_gmt,
				SUM( o.parent_id = 0 AND EXISTS ( SELECT 1 FROM `{$lines_table}` AS c WHERE c.order_id = o.order_id AND c.line_type = 'coupon' ) ) AS coupon_order_count
			FROM `{$orders_table}` AS o WHERE {$counted}",
			ARRAY_A
		);
		$lines  = $totals && $totals['orders'] ? $wpdb->get_results( "SELECT DISTINCT l.line_type, l.product_id, l.variation_id, l.code FROM `{$lines_table}` AS l INNER JOIN `{$orders_table}` AS o ON o.order_id = l.order_id WHERE {$counted}", ARRAY_A ) : array();

		// Money refunded on any of the customer's orders, whatever their status: a fully refunded order no longer counts, but its refund does.
		$refunded = $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE( SUM( o.refunded_total ), 0 ) FROM `{$orders_table}` AS o WHERE o.billing_email = %s OR o.account_email = %s", $email, $email ) );
		// phpcs:enable WordPress.DB.PreparedSQL

		// The table has no unique key on the email and its collation ignores case, so this also clears old mixed case duplicates.
		// shortcut: no transaction around the delete and the insert, for the same reason as in OrderIndexer. A failure in between leaves no row until the next recompute.
		$wpdb->delete( $totals_table, array( 'email_address' => $email ) );

		if ( ! $totals || ! $totals['orders'] ) {
			return;
		}

		$products = array();
		$parents  = array();
		$coupons  = array();
		foreach ( $lines as $line ) {
			if ( 'coupon' === $line['line_type'] ) {
				$coupons[] = (string) $line['code'];
				continue;
			}
			// Shipping and attribute lines are not products.
			if ( 'product' !== $line['line_type'] ) {
				continue;
			}
			$parents[]  = (int) $line['product_id'];
			$products[] = (int) $line['product_id'];
			if ( $line['variation_id'] > 0 ) {
				$products[] = (int) $line['variation_id'];
			}
		}

		$order_count = (int) $totals['order_count'];
		$value       = (float) $totals['value'];
		$decimals    = function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2;

		$row = array(
			'email_address'           => $email,
			'f_order_date'            => $totals['first_gmt'] ? get_date_from_gmt( $totals['first_gmt'] ) : null,
			'l_order_date'            => $totals['last_gmt'] ? get_date_from_gmt( $totals['last_gmt'] ) : null,
			'total_order_count'       => $order_count,
			'total_order_value'       => $value,
			// A plain number: text with separators would be cut short by the number column.
			'aov'                     => $order_count > 0 ? round( $value / $order_count, $decimals ) : 0,
			'purchased_products'      => wp_json_encode( self::distinct( $products ) ),
			'purchased_products_cats' => wp_json_encode( $this->term_ids( $parents, 'product_cat' ) ),
			'purchased_products_tags' => wp_json_encode( $this->term_ids( $parents, 'product_tag' ) ),
			'used_coupons'            => wp_json_encode( self::distinct( $coupons ) ),
		);

		// Written only once the 1.20.0 migration added the columns: before that, an insert naming them would fail and lose the row.
		if ( self::has_refund_and_coupon_columns() ) {
			$row['refunded_total']     = round( (float) $refunded, $decimals );
			$row['coupon_order_count'] = (int) $totals['coupon_order_count'];
		}

		$wpdb->insert( $totals_table, $row );
	}

	/**
	 * Whether the totals table has the refunded total and coupon order count columns, read once per request.
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	private static function has_refund_and_coupon_columns() {
		global $wpdb;

		if ( null === self::$new_columns ) {
			$table             = $wpdb->prefix . WCCustomerSchema::$table_name;
			$columns           = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::$new_columns = in_array( 'refunded_total', $columns, true ) && in_array( 'coupon_order_count', $columns, true );
		}

		return self::$new_columns;
	}

	/**
	 * Read the columns again on the next recompute, after a migration changed them.
	 *
	 * @return void
	 * @since 1.33.0
	 */
	public static function forget_columns() {
		self::$new_columns = null;
	}

	/**
	 * The default language term ids of a taxonomy for a set of products, as they are right now.
	 *
	 * @param int[]  $product_ids Product ids.
	 * @param string $taxonomy Taxonomy name.
	 * @return int[]
	 * @since 1.33.0
	 */
	private function term_ids( array $product_ids, $taxonomy ) {
		$product_ids = self::distinct( $product_ids );
		if ( ! $product_ids ) {
			return array();
		}

		// One lookup for all the products: a heavy buyer has hundreds, and one query each is too slow.
		$terms = wp_get_object_terms( $product_ids, $taxonomy, array( 'fields' => 'ids' ) );

		return is_array( $terms ) ? array_map( 'intval', self::distinct( WPMLHelper::default_lang_term_ids( $terms, $taxonomy ) ) ) : array();
	}

	/**
	 * Distinct values of a list, as a plain list.
	 *
	 * @param array $values Values.
	 * @return array
	 * @since 1.33.0
	 */
	private static function distinct( array $values ) {
		return array_values( array_unique( $values ) );
	}
}
