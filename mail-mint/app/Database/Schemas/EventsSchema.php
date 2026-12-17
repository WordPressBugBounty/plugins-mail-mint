<?php
/**
 * The events table.
 *
 * @package /app/Database/Schemas
 */

namespace Mint\MRM\DataBase\Tables;

/**
 * One row per custom event recorded for a contact (spec 0020). Names and caller keys are ASCII
 * binary so every index stays under 767 bytes on older MySQL and MariaDB, and so a repeat key
 * is compared case sensitively.
 *
 * @since 1.33.0
 */
class EventsSchema {

	/**
	 * Table name, without the prefix.
	 *
	 * @var string
	 * @since 1.33.0
	 */
	public static $table_name = 'mint_events';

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
			contact_id bigint(20) unsigned NOT NULL,
			name varchar(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			event_id varchar(100) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
			occurred_at datetime NOT NULL,
			source varchar(10) NOT NULL DEFAULT 'php',
			caller_user_id bigint(20) unsigned DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY contact_name_event (contact_id,name,event_id),
			KEY contact_name_time (contact_id,name,occurred_at),
			KEY name_time (name,occurred_at),
			KEY occurred (occurred_at)
		) {$charset_collate};"
		);

		return '';
	}
}
