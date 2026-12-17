<?php
/**
 * The event properties table.
 *
 * @package /app/Database/Schemas
 */

namespace Mint\MRM\DataBase\Tables;

/**
 * One row per property of a custom event, typed so number and date tests can use plain columns
 * (spec 0020). Text and date values sit in `value_text`, number and yes or no values in `value_num`.
 *
 * @since 1.33.0
 */
class EventPropertiesSchema {

	/**
	 * Table name, without the prefix.
	 *
	 * @var string
	 * @since 1.33.0
	 */
	public static $table_name = 'mint_event_properties';

	/**
	 * Create or update the table.
	 *
	 * @return string
	 * @since 1.33.0
	 */
	public function get_sql() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table           = $wpdb->prefix . self::$table_name;
		$charset_collate = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_row_id bigint(20) unsigned NOT NULL,
			prop_key varchar(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			value_type varchar(8) NOT NULL,
			value_text varchar(255) DEFAULT NULL,
			value_num double DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY event_prop (event_row_id,prop_key)
		) {$charset_collate};"
		);

		return '';
	}
}
