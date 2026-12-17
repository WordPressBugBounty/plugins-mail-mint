<?php
/**
 * Class CartLines
 *
 * @package Mint\MRM\Internal\AbandonedCart\Helper
 * @since 1.33.0
 */

namespace Mint\MRM\Internal\AbandonedCart\Helper;

use Mint\MRM\DataBase\Tables\AbandonedCartLinesSchema;
use Mint\MRM\DataBase\Tables\AbandonedCartSchema;
use Mint\MRM\Internal\AbandonedCart\Scheduler\CartLinesFill;
use Mint\MRM\Utilities\Helper\WPMLHelper;

/**
 * Keeps one row per cart item in step with the cart (spec 0007, AC-12).
 *
 * Lines are only ever read through the carts table, so a line left behind by a deleted cart can
 * match nobody. The daily sweep removes them, which is why no delete path has to.
 */
class CartLines {

	/**
	 * Lines removed by one sweep.
	 *
	 * @var int
	 * @since 1.33.0
	 */
	const SWEEP_BATCH = 5000;

	/**
	 * Replace a cart's lines with what it holds now. Never stops the cart from being saved.
	 *
	 * @param int   $cart_id Cart id.
	 * @param mixed $items The cart's items, serialized or not, as WooCommerce gives them.
	 * @return void
	 * @since 1.33.0
	 */
	public static function replace( $cart_id, $items ) {
		global $wpdb;

		$cart_id = (int) $cart_id;
		if ( ! $cart_id ) {
			return;
		}
		if ( ! self::table_exists() ) {
			// So the next request creates it again and refills.
			delete_option( CartLinesFill::TABLE_FLAG );
			return;
		}

		try {
			$items = maybe_unserialize( $items );
			$table = self::table();
			$wpdb->delete( $table, array( 'cart_id' => $cart_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

			foreach ( is_array( $items ) ? $items : array() as $item ) {
				$product_id = isset( $item['product_id'] ) ? WPMLHelper::default_lang_post_id( $item['product_id'], 'product' ) : 0;
				if ( ! $product_id ) {
					continue;
				}

				$variation_id = empty( $item['variation_id'] ) ? 0 : WPMLHelper::default_lang_post_id( $item['variation_id'], 'product_variation' );
				$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$table,
					array(
						'cart_id'      => $cart_id,
						'product_id'   => $product_id,
						'variation_id' => $variation_id,
						'quantity'     => isset( $item['quantity'] ) ? (float) $item['quantity'] : 0,
					)
				);
			}
		} catch ( \Throwable $e ) {
			// An unreadable cart keeps no lines; the shopper's request goes on.
			return;
		}
	}

	/**
	 * Remove a batch of lines whose cart no longer exists.
	 *
	 * @return void
	 * @since 1.33.0
	 */
	public static function purge_orphans() {
		global $wpdb;

		if ( ! self::table_exists() ) {
			return;
		}

		$lines = self::table();
		$carts = $wpdb->prefix . AbandonedCartSchema::$table_name;
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT l.id FROM {$lines} AS l LEFT JOIN {$carts} AS a ON a.id = l.cart_id WHERE a.id IS NULL LIMIT %d", self::SWEEP_BATCH ) ); // phpcs:ignore WordPress.DB

		if ( $ids ) {
			$wpdb->query( "DELETE FROM {$lines} WHERE id IN (" . implode( ',', array_map( 'absint', $ids ) ) . ')' ); // phpcs:ignore WordPress.DB
		}
	}

	/**
	 * The table name with its prefix.
	 *
	 * @return string
	 * @since 1.33.0
	 */
	private static function table() {
		global $wpdb;

		return $wpdb->prefix . AbandonedCartLinesSchema::$table_name;
	}

	/**
	 * Whether the table is there. A failed migration must not put database errors on the storefront.
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	private static function table_exists() {
		global $wpdb;
		$table = self::table();

		// shortcut: one query per cart save; cache it in an option if a store ever shows it in a profile.
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
