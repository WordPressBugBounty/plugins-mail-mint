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
 * Tables of the WooCommerce order index: one row per order, and one row per product line or coupon.
 *
 * Every order is stored whatever its status. Which statuses count as a purchase is decided when
 * totals are computed, not when rows are written.
 *
 * @package /app/Database/Schemas
 * @since 1.33.0
 */
class WCOrderIndexSchema {

	/**
	 * Orders table name, without the prefix.
	 *
	 * @var string
	 * @since 1.33.0
	 */
	public static $table_name = 'mint_wc_orders';

	/**
	 * Order lines table name, without the prefix.
	 *
	 * @var string
	 * @since 1.33.0
	 */
	public static $lines_table_name = 'mint_wc_order_lines';

	/**
	 * Create or update both tables.
	 *
	 * @return string
	 * @since 1.33.0
	 */
	public function get_sql() {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta( $this->orders_sql( $wpdb->prefix . self::$table_name, $charset_collate ) );
		dbDelta( $this->lines_sql( $wpdb->prefix . self::$lines_table_name, $charset_collate ) );

		return '';
	}

	/**
	 * SQL of the orders table, in the layout dbDelta reads.
	 *
	 * @param string $table Table name with prefix.
	 * @param string $charset_collate Charset and collation clause.
	 * @return string
	 * @since 1.33.0
	 */
	public function orders_sql( $table, $charset_collate ) {
		return "CREATE TABLE {$table} (
			order_id bigint(20) unsigned NOT NULL,
			parent_id bigint(20) unsigned NOT NULL DEFAULT 0,
			status varchar(40) NOT NULL DEFAULT '',
			billing_email varchar(190) NOT NULL DEFAULT '',
			account_email varchar(190) NOT NULL DEFAULT '',
			total decimal(19,4) NOT NULL DEFAULT 0,
			refunded_total decimal(19,4) NOT NULL DEFAULT 0,
			currency char(3) NOT NULL DEFAULT '',
			payment_method varchar(100) NOT NULL DEFAULT '',
			shipping_method varchar(100) NOT NULL DEFAULT '',
			created_gmt datetime NULL DEFAULT NULL,
			billing_country char(2) NOT NULL DEFAULT '',
			billing_state varchar(100) NOT NULL DEFAULT '',
			billing_city varchar(100) NOT NULL DEFAULT '',
			billing_postcode varchar(20) NOT NULL DEFAULT '',
			shipping_country char(2) NOT NULL DEFAULT '',
			shipping_state varchar(100) NOT NULL DEFAULT '',
			shipping_city varchar(100) NOT NULL DEFAULT '',
			shipping_postcode varchar(20) NOT NULL DEFAULT '',
			indexed_at datetime NOT NULL,
			PRIMARY KEY  (order_id),
			KEY billing_status (billing_email,status),
			KEY account_status (account_email,status),
			KEY created_gmt (created_gmt),
			KEY billing_place (billing_country,billing_state),
			KEY shipping_place (shipping_country,shipping_state)
		) {$charset_collate};";
	}

	/**
	 * SQL of the order lines table, in the layout dbDelta reads.
	 *
	 * @param string $table Table name with prefix.
	 * @param string $charset_collate Charset and collation clause.
	 * @return string
	 * @since 1.33.0
	 */
	public function lines_sql( $table, $charset_collate ) {
		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			order_id bigint(20) unsigned NOT NULL,
			line_type varchar(10) NOT NULL DEFAULT 'product',
			product_id bigint(20) unsigned NOT NULL DEFAULT 0,
			variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
			quantity int(11) NOT NULL DEFAULT 0,
			amount decimal(19,4) NOT NULL DEFAULT 0,
			code varchar(100) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY order_id (order_id),
			KEY type_product (line_type,product_id,order_id),
			KEY type_code (line_type,code)
		) {$charset_collate};";
	}
}
