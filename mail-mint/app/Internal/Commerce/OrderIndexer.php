<?php
/**
 * Writes one WooCommerce order into the order index.
 *
 * @package Mint\MRM\Internal\Commerce
 * @since 1.33.0
 */

namespace Mint\MRM\Internal\Commerce;

// This class is the data layer of the order index: it reads and writes its own tables directly.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

use Mint\MRM\DataBase\Tables\WCOrderIndexSchema;
use Mint\MRM\Utilities\Helper\WPMLHelper;

/**
 * Indexing is a replace: the order row is written again and its lines are deleted and written
 * again, so running it twice for one order leaves the same rows.
 *
 * Order data is only read through WooCommerce's order objects, which keeps this the same code
 * with HPOS on or off.
 *
 * @since 1.33.0
 */
class OrderIndexer {

	/**
	 * Index one order.
	 *
	 * @param int $order_id WooCommerce order id.
	 * @return string[]|\WP_Error The emails this order touches, old and new, so their totals can be recomputed.
	 * @since 1.33.0
	 */
	public function index( $order_id ) {
		global $wpdb;

		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
		if ( ! $order || 'shop_order' !== $order->get_type() ) {
			return new \WP_Error( 'mint_wc_order_not_found', sprintf( 'Order %d is not an order that can be indexed.', $order_id ) );
		}

		$order_id     = (int) $order->get_id();
		$orders_table = $wpdb->prefix . WCOrderIndexSchema::$table_name;
		$lines_table  = $wpdb->prefix . WCOrderIndexSchema::$lines_table_name;
		$emails       = $this->emails_of( $order_id );

		$user    = $order->get_customer_id() ? get_userdata( $order->get_customer_id() ) : false;
		$created = $order->get_date_created();
		$methods = $order->get_shipping_methods();
		$method  = $methods ? reset( $methods ) : null;

		$row = array(
			'order_id'        => $order_id,
			'parent_id'       => (int) $order->get_parent_id(),
			'status'          => (string) $order->get_status(),
			'billing_email'   => self::normalize_email( $order->get_billing_email() ),
			'account_email'   => $user ? self::normalize_email( $user->user_email ) : '',
			'total'           => (float) $order->get_total(),
			'refunded_total'  => $this->refunded_total( $order ),
			'currency'        => (string) $order->get_currency(),
			'payment_method'  => (string) $order->get_payment_method(),
			'shipping_method' => $method ? (string) $method->get_method_id() : '',
			'created_gmt'     => $created ? gmdate( 'Y-m-d H:i:s', $created->getTimestamp() ) : null,
			'indexed_at'      => current_time( 'mysql', true ),
		) + $this->place( $order, 'billing' ) + $this->place( $order, 'shipping' );

		// shortcut: no transaction around the three writes, because the WordPress test suite wraps each test in one and a nested one would commit it. A failure here returns an error and the caller indexes the order again.
		if ( false === $wpdb->replace( $orders_table, $row ) || false === $wpdb->delete( $lines_table, array( 'order_id' => $order_id ) ) ) {
			return new \WP_Error( 'mint_wc_order_index_failed', $wpdb->last_error );
		}

		$values     = array();
		$attributes = array();
		foreach ( $this->product_lines( $order ) as $line ) {
			$values[] = $wpdb->prepare( '(%d, %s, %d, %d, %d, %f, %s)', $order_id, 'product', $line['product_id'], $line['variation_id'], $line['quantity'], $line['amount'], '' );
			foreach ( $this->attribute_terms( $line['item'], $line['variation_id'] ) as $term_id ) {
				$attributes[ $line['product_id'] . '|' . $line['variation_id'] . '|' . $term_id ] = array( $line['product_id'], $line['variation_id'], $term_id );
			}
		}
		foreach ( $attributes as $attribute ) {
			$values[] = $wpdb->prepare( '(%d, %s, %d, %d, %d, %f, %s)', $order_id, 'attribute', $attribute[0], $attribute[1], 0, 0, (string) $attribute[2] );
		}
		foreach ( $order->get_shipping_methods() as $shipping ) {
			if ( '' !== (string) $shipping->get_method_id() ) {
				$values[] = $wpdb->prepare( '(%d, %s, %d, %d, %d, %f, %s)', $order_id, 'shipping', 0, 0, 0, 0, (string) $shipping->get_method_id() );
			}
		}
		foreach ( array_unique( array_filter( array_map( 'wc_strtolower', $order->get_coupon_codes() ) ) ) as $code ) {
			$values[] = $wpdb->prepare( '(%d, %s, %d, %d, %d, %f, %s)', $order_id, 'coupon', 0, 0, 0, 0, $code );
		}

		if ( $values && false === $wpdb->query( "INSERT INTO `{$lines_table}` (order_id, line_type, product_id, variation_id, quantity, amount, code) VALUES " . implode( ', ', $values ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL
			return new \WP_Error( 'mint_wc_order_index_failed', $wpdb->last_error );
		}

		/**
		 * An order was written into the order index, by a live change, the first build or a fill.
		 *
		 * @param int $order_id WooCommerce order id.
		 * @since 1.33.0
		 */
		do_action( 'mint_order_indexed', $order_id );

		return array_values( array_unique( array_filter( array_merge( $emails, array( $row['billing_email'], $row['account_email'] ) ) ) ) );
	}

	/**
	 * Remove one order from the index.
	 *
	 * @param int $order_id WooCommerce order id.
	 * @return string[] The emails the order touched.
	 * @since 1.33.0
	 */
	public function remove( $order_id ) {
		global $wpdb;
		$emails = $this->emails_of( (int) $order_id );

		$wpdb->delete( $wpdb->prefix . WCOrderIndexSchema::$table_name, array( 'order_id' => (int) $order_id ) );
		$wpdb->delete( $wpdb->prefix . WCOrderIndexSchema::$lines_table_name, array( 'order_id' => (int) $order_id ) );

		return $emails;
	}

	/**
	 * Lowercase and trim an email. Empty when it is not a real address.
	 *
	 * WooCommerce's order anonymizer writes `deleted@site.invalid`. Keeping it would roll every
	 * anonymized order up into one made up customer.
	 *
	 * @param string $email Raw email.
	 * @return string
	 * @since 1.33.0
	 */
	public static function normalize_email( $email ) {
		$email = strtolower( trim( (string) $email ) );

		return ( 'deleted@site.invalid' === $email || ! is_email( $email ) ) ? '' : $email;
	}

	/**
	 * The emails the index holds for an order right now.
	 *
	 * @param int $order_id WooCommerce order id.
	 * @return string[]
	 * @since 1.33.0
	 */
	private function emails_of( $order_id ) {
		global $wpdb;
		$table = $wpdb->prefix . WCOrderIndexSchema::$table_name;
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT billing_email, account_email FROM `{$table}` WHERE order_id = %d", $order_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $row ? array_values( array_filter( $row ) ) : array();
	}

	/**
	 * The money refunded on an order, added up from its refunds.
	 *
	 * Not `$order->get_total_refunded()`: WooCommerce caches that figure and keeps returning the
	 * old one after a refund is deleted.
	 *
	 * @param \WC_Order $order The order.
	 * @return float
	 * @since 1.33.0
	 */
	private function refunded_total( $order ) {
		$total = 0.0;

		foreach ( $order->get_refunds() as $refund ) {
			$total += (float) $refund->get_amount();
		}

		return $total;
	}

	/**
	 * The billing or shipping place of an order, in the form place conditions compare: country in
	 * upper case, state as WooCommerce's code (else lower case text), city lower case, postcode upper
	 * case without spaces.
	 *
	 * @param \WC_Order $order The order.
	 * @param string    $type `billing` or `shipping`.
	 * @return array Column => value for the order row.
	 * @since 1.33.0
	 */
	private function place( $order, $type ) {
		$country  = strtoupper( substr( trim( (string) $order->{"get_{$type}_country"}() ), 0, 2 ) );
		$state    = trim( (string) $order->{"get_{$type}_state"}() );
		$listed   = '' !== $country && function_exists( 'WC' ) && WC()->countries ? (array) WC()->countries->get_states( $country ) : array();
		$state    = isset( $listed[ $state ] ) ? $state : wc_strtolower( $state );
		$postcode = strtoupper( preg_replace( '/\s+/', '', (string) $order->{"get_{$type}_postcode"}() ) );

		return array(
			"{$type}_country"  => $country,
			"{$type}_state"    => mb_substr( $state, 0, 100 ),
			"{$type}_city"     => mb_substr( wc_strtolower( trim( (string) $order->{"get_{$type}_city"}() ) ), 0, 100 ),
			"{$type}_postcode" => substr( $postcode, 0, 20 ),
		);
	}

	/**
	 * The global attribute values an order line stands for, as term_taxonomy_ids. For a variation,
	 * the values it was bought with, read from the line's `pa_*` meta (so an "any colour" variation
	 * keeps the colour picked). For a simple product, its global attribute terms as they are today.
	 *
	 * @param \WC_Order_Item_Product $item The order line.
	 * @param int                    $variation_id The variation bought, or 0.
	 * @return int[]
	 * @since 1.33.0
	 */
	private function attribute_terms( $item, $variation_id ) {
		$terms = array();

		// An order placed in a second language stores that language's slug, which WPML hides in any other.
		$language = WPMLHelper::is_active() ? apply_filters( 'wpml_current_language', null ) : null;
		if ( $language ) {
			do_action( 'wpml_switch_language', 'all' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		}

		// shortcut: a deleted simple product has no terms left to read, so its attribute lines are not rebuilt.
		if ( $variation_id ) {
			foreach ( $item->get_meta_data() as $meta ) {
				$key = (string) $meta->key;
				if ( 0 !== strpos( $key, 'pa_' ) || ! taxonomy_exists( $key ) || ! is_string( $meta->value ) || '' === $meta->value ) {
					continue;
				}
				$term = get_term_by( 'slug', $meta->value, $key );
				if ( $term ) {
					$terms[] = array( (int) $term->term_id, $key );
				}
			}
		} else {
			$product = $item->get_product();
			foreach ( $product ? $product->get_attributes() : array() as $attribute ) {
				if ( $attribute instanceof \WC_Product_Attribute && $attribute->is_taxonomy() ) {
					foreach ( $attribute->get_options() as $term_id ) {
						$terms[] = array( (int) $term_id, $attribute->get_name() );
					}
				}
			}
		}

		$ids = array();
		foreach ( $terms as $pair ) {
			$term = get_term( WPMLHelper::default_lang_term_id( $pair[0], $pair[1] ), $pair[1] );
			if ( $term && ! is_wp_error( $term ) ) {
				$ids[] = (int) $term->term_taxonomy_id;
			}
		}

		if ( $language ) {
			do_action( 'wpml_switch_language', $language ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * The product lines of an order, after refunds.
	 *
	 * @param \WC_Order $order The order.
	 * @return array[] Rows of product_id, variation_id, quantity, amount and the order item.
	 * @since 1.33.0
	 */
	private function product_lines( $order ) {
		$lines = array();

		foreach ( $order->get_items() as $item_id => $item ) {
			// A line item reads a permanently deleted product as id 0, though the order still stores the id bought.
			$ordered   = (int) $item->get_product_id();
			$variation = (int) $item->get_variation_id();
			if ( ! $ordered ) {
				$ordered = (int) wc_get_order_item_meta( $item_id, '_product_id' );
			}
			if ( ! $variation ) {
				$variation = (int) wc_get_order_item_meta( $item_id, '_variation_id' );
			}
			$product_id = WPMLHelper::default_lang_post_id( $ordered, 'product' );
			$quantity   = (int) $item->get_quantity() + (int) $order->get_qty_refunded_for_item( $item_id ); // The refunded quantity is negative.

			if ( ! $product_id || $quantity <= 0 ) {
				continue;
			}

			$lines[] = array(
				'product_id'   => $product_id,
				'variation_id' => $variation ? WPMLHelper::default_lang_post_id( $variation, 'product_variation' ) : 0,
				'quantity'     => $quantity,
				'amount'       => (float) $item->get_total() - (float) $order->get_total_refunded_for_item( $item_id ),
				'item'         => $item,
			);
		}

		return $lines;
	}
}
