<?php
/**
 * The predictions table.
 *
 * @package /app/Database/Schemas
 */

namespace Mint\MRM\DataBase\Tables;

/**
 * One row per customer email, rebuilt by the nightly prediction job (spec 0018). Kept apart from
 * `mint_wc_customers`, whose row is deleted and written again on every order change.
 *
 * @since 1.33.0
 */
class PredictionsSchema {

	/**
	 * Table name, without the prefix.
	 *
	 * @var string
	 * @since 1.33.0
	 */
	public static $table_name = 'mint_predictions';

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
			gap_days decimal(8,2) NOT NULL,
			basis varchar(5) NOT NULL,
			expected_next_date date NOT NULL,
			churn_risk varchar(10) NOT NULL,
			est_value decimal(14,2) NOT NULL,
			scored_at datetime NOT NULL,
			PRIMARY KEY  (email_address),
			KEY churn_risk (churn_risk)
		) {$charset_collate};"
		);

		return '';
	}
}
