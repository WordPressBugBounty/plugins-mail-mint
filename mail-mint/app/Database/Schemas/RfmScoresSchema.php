<?php
/**
 * The RFM scores table.
 *
 * @package /app/Database/Schemas
 */

namespace Mint\MRM\DataBase\Tables;

/**
 * One row per customer email, rebuilt by the nightly scoring job (spec 0016). Kept apart from
 * `mint_wc_customers`, whose row is deleted and written again on every order change.
 *
 * @since 1.33.0
 */
class RfmScoresSchema {

	/**
	 * Table name, without the prefix.
	 *
	 * @var string
	 * @since 1.33.0
	 */
	public static $table_name = 'mint_rfm_scores';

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
			email_address varchar(190) NOT NULL,
			r_score tinyint(3) unsigned NOT NULL,
			f_score tinyint(3) unsigned NOT NULL,
			m_score tinyint(3) unsigned NOT NULL,
			rfm_group varchar(20) NOT NULL,
			scored_at datetime NOT NULL,
			PRIMARY KEY  (email_address),
			KEY rfm_group (rfm_group)
		) {$charset_collate};"
		);

		return '';
	}
}
