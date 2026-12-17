<?php
/**
 * Mail Mint
 *
 * @author [MRM Team]
 * @email [support@getwpfunnels.com]
 * @package /app/Database/Schemas
 */

namespace Mint\MRM\DataBase\Tables;

/**
 * One row per item of a tracked cart, so segments can ask what a cart holds (spec 0007).
 * The carts table keeps the items as one serialized value, which no query can search.
 *
 * @package /app/Database/Schemas
 * @since 1.33.0
 */
class AbandonedCartLinesSchema {

	/**
	 * Table name, without the prefix.
	 *
	 * @var string
	 * @since 1.33.0
	 */
	public static $table_name = 'mint_abandoned_cart_lines';

	/**
	 * Create or update the table.
	 *
	 * @return string
	 * @since 1.33.0
	 */
	public function get_sql() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta( $this->lines_sql( $wpdb->prefix . self::$table_name, $wpdb->get_charset_collate() ) );

		return '';
	}

	/**
	 * SQL of the table, in the layout dbDelta reads.
	 *
	 * @param string $table Table name with prefix.
	 * @param string $charset_collate Charset and collation clause.
	 * @return string
	 * @since 1.33.0
	 */
	public function lines_sql( $table, $charset_collate ) {
		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			cart_id bigint(20) unsigned NOT NULL,
			product_id bigint(20) unsigned NOT NULL,
			variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
			quantity decimal(12,4) NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY cart_id (cart_id),
			KEY product (product_id,variation_id,cart_id),
			KEY variation (variation_id,cart_id)
		) {$charset_collate};";
	}
}
