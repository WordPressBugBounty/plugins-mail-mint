<?php
/**
 * The engagement tiers table.
 *
 * @package /app/Database/Schemas
 */

namespace Mint\MRM\DataBase\Tables;

/**
 * One row per tiered contact, rebuilt by the nightly job (spec 0017).
 *
 * @since 1.33.0
 */
class EngagementTiersSchema {

	/**
	 * Table name, without the prefix.
	 *
	 * @var string
	 * @since 1.33.0
	 */
	public static $table_name = 'mint_engagement_tiers';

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
			contact_id bigint(20) unsigned NOT NULL,
			tier varchar(20) NOT NULL,
			last_engaged_at datetime DEFAULT NULL,
			scored_at datetime NOT NULL,
			PRIMARY KEY  (contact_id),
			KEY tier (tier)
		) {$charset_collate};"
		);

		return '';
	}
}
