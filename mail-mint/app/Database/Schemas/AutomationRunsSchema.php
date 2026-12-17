<?php
/**
 * The automation runs table.
 *
 * @package /app/Database/Schemas
 */

namespace Mint\MRM\DataBase\Tables;

/**
 * One row per contact per automation run, so segments can ask who entered, is in or completed an
 * automation (spec 0011). The step log cannot say when a branching run is over.
 *
 * @since 1.33.0
 */
class AutomationRunsSchema {

	/**
	 * Table name, without the prefix.
	 *
	 * @var string
	 * @since 1.33.0
	 */
	public static $table_name = 'mint_automation_runs';

	/**
	 * Create or update the table.
	 *
	 * @return string
	 * @since 1.33.0
	 */
	public function get_sql() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta( $this->runs_sql( $wpdb->prefix . self::$table_name, $wpdb->get_charset_collate() ) );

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
	public function runs_sql( $table, $charset_collate ) {
		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			automation_id bigint(20) unsigned NOT NULL,
			identifier varchar(150) NOT NULL,
			email varchar(190) NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'active',
			step_failed tinyint(1) NOT NULL DEFAULT 0,
			stopped_by varchar(10) NOT NULL DEFAULT '',
			entered_at datetime NOT NULL,
			ended_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY run (automation_id,identifier),
			KEY automation_status (automation_id,status,email),
			KEY email (email),
			KEY status_entered (status,entered_at)
		) {$charset_collate};";
	}
}
