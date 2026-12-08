<?php
/**
 * Undo for reversible AI tool calls (spec §10.6, T2.9; Pro).
 *
 * Plugins register handlers on `getwpf_ai/undo_handlers`:
 *
 *     $handlers['mail-mint/upsert-contact'] = array(
 *         'snapshot' => callable( array $input ): array|null,   // before the call
 *         'restore'  => callable( array $snapshot ): true|WP_Error,
 *     );
 *
 * When undo is enabled (`getwpf_ai/undo_enabled`, Pro), the snapshot is
 * taken on `wp_before_execute_ability` (after permission checks), stored in
 * {prefix}getwpf_ai_snapshots and linked to the activity log row
 * (snapshot_ref). POST getwpf/v1/ai/activity/{id}/undo restores it, checked
 * against the tool's own permission, once.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Audit;

defined( 'ABSPATH' ) || exit;

/**
 * Snapshots and undo.
 */
final class Undo {

	/**
	 * Snapshot table name without the site prefix.
	 */
	const TABLE = 'getwpf_ai_snapshots';

	/**
	 * Option holding the installed table schema version.
	 */
	const DB_VERSION_OPTION = 'getwpf_ai_snapshots_db';

	/**
	 * Current table schema version.
	 */
	const DB_VERSION = '1';

	/**
	 * Snapshot ids taken in this request and not yet logged, by tool.
	 *
	 * @var array<string, int>
	 */
	private static $pending = array();

	/**
	 * Hook snapshots.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'wp_before_execute_ability', array( __CLASS__, 'onBeforeExecute' ), 10, 2 );
	}

	/**
	 * Whether undo is available (Pro).
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		return (bool) apply_filters( 'getwpf_ai/undo_enabled', false );
	}

	/**
	 * Registered handlers: tool => { snapshot, restore }.
	 *
	 * @return array
	 */
	public static function handlers(): array {
		$handlers = apply_filters( 'getwpf_ai/undo_handlers', array() );
		$valid    = array();
		foreach ( is_array( $handlers ) ? $handlers : array() as $tool => $handler ) {
			if ( is_string( $tool ) && is_array( $handler ) && isset( $handler['snapshot'], $handler['restore'] ) && is_callable( $handler['snapshot'] ) && is_callable( $handler['restore'] ) ) {
				$valid[ $tool ] = $handler;
			}
		}
		return $valid;
	}

	/**
	 * Whether a tool has an undo handler.
	 *
	 * @param string $tool Ability name.
	 * @return bool
	 */
	public static function supports( string $tool ): bool {
		return isset( self::handlers()[ $tool ] );
	}

	/**
	 * `wp_before_execute_ability`: take the snapshot.
	 *
	 * @param string $name  Ability name.
	 * @param mixed  $input Input.
	 * @return void
	 */
	public static function onBeforeExecute( $name, $input ) {
		if ( ! is_string( $name ) || ! self::enabled() ) {
			return;
		}
		$handlers = self::handlers();
		if ( ! isset( $handlers[ $name ] ) ) {
			return;
		}
		try {
			$snapshot = call_user_func( $handlers[ $name ]['snapshot'], is_array( $input ) ? $input : array() );
		} catch ( \Throwable $e ) {
			$snapshot = null;
		}
		if ( is_array( $snapshot ) ) {
			$id = self::store( $name, $snapshot );
			if ( $id > 0 ) {
				self::$pending[ $name ] = $id;
			}
		}
	}

	/**
	 * Snapshot reference for the call being logged (consumed once).
	 *
	 * @param string $tool Ability name.
	 * @return string|null
	 */
	public static function takeRef( string $tool ) {
		if ( ! isset( self::$pending[ $tool ] ) ) {
			return null;
		}
		$id = self::$pending[ $tool ];
		unset( self::$pending[ $tool ] );
		return (string) $id;
	}

	/**
	 * Undo the call logged in an activity row.
	 *
	 * @param int $audit_id Activity row id.
	 * @return true|\WP_Error
	 */
	public static function undo( int $audit_id ) {
		global $wpdb;
		if ( ! self::enabled() ) {
			return new \WP_Error( 'undo_pro', __( 'Undo is part of the Pro plan.', 'getwpf-ai' ), array( 'status' => 403 ) );
		}
		$audit = ActivityLog::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$audit} WHERE id = %d", $audit_id ), ARRAY_A );
		if ( ! is_array( $row ) || empty( $row['snapshot_ref'] ) ) {
			return new \WP_Error( 'undo_unavailable', __( 'This action cannot be undone.', 'getwpf-ai' ), array( 'status' => 400 ) );
		}
		if ( 'undone' === $row['status'] ) {
			return new \WP_Error( 'undo_done', __( 'This action was already undone.', 'getwpf-ai' ), array( 'status' => 409 ) );
		}

		$handlers = self::handlers();
		$tool     = (string) $row['tool'];
		if ( ! isset( $handlers[ $tool ] ) ) {
			return new \WP_Error( 'undo_unavailable', __( 'This action cannot be undone.', 'getwpf-ai' ), array( 'status' => 400 ) );
		}

		// The person undoing needs the tool's own permission.
		$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( $tool ) : null;
		if ( ! $ability || true !== $ability->check_permissions( array() ) ) {
			return new \WP_Error( 'undo_forbidden', __( 'You are not allowed to undo this action.', 'getwpf-ai' ), array( 'status' => 403 ) );
		}

		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$data     = $wpdb->get_var( $wpdb->prepare( "SELECT data FROM {$table} WHERE id = %d", (int) $row['snapshot_ref'] ) );
		$snapshot = is_string( $data ) ? json_decode( $data, true ) : null;
		if ( ! is_array( $snapshot ) ) {
			return new \WP_Error( 'undo_unavailable', __( 'The saved state of this action is gone (older than the retention period).', 'getwpf-ai' ), array( 'status' => 410 ) );
		}

		try {
			$result = call_user_func( $handlers[ $tool ]['restore'], $snapshot );
		} catch ( \Throwable $e ) {
			$result = new \WP_Error( 'undo_failed', $e->getMessage() );
		}
		if ( true !== $result ) {
			return $result instanceof \WP_Error ? $result : new \WP_Error( 'undo_failed', __( 'Undo failed.', 'getwpf-ai' ), array( 'status' => 500 ) );
		}

		$wpdb->update( $audit, array( 'status' => 'undone' ), array( 'id' => $audit_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return true;
	}

	/**
	 * Store a snapshot.
	 *
	 * @param string $tool     Ability name.
	 * @param array  $snapshot Data.
	 * @return int Snapshot id (0 on failure).
	 */
	private static function store( string $tool, array $snapshot ): int {
		global $wpdb;
		self::maybeInstall();
		$json = wp_json_encode( $snapshot );
		if ( false === $json ) {
			return 0;
		}
		$ok = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table(),
			array(
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
				'tool'       => substr( $tool, 0, 191 ),
				'data'       => $json,
			)
		);
		return false === $ok ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * Delete snapshots older than the activity log retention.
	 *
	 * @return void
	 */
	public static function purge() {
		global $wpdb;
		if ( false === get_option( self::DB_VERSION_OPTION ) ) {
			return;
		}
		$table  = self::table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ActivityLog::retentionDays() * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", $cutoff ) );
	}

	/**
	 * Create the table when its version changed.
	 *
	 * @return void
	 */
	public static function maybeInstall() {
		if ( self::DB_VERSION === get_option( self::DB_VERSION_OPTION ) ) {
			return;
		}
		global $wpdb;
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		$table = self::table();
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				created_at datetime NOT NULL,
				tool varchar(191) NOT NULL DEFAULT '',
				data longtext NULL,
				PRIMARY KEY  (id),
				KEY created_at (created_at)
			) {$wpdb->get_charset_collate()};"
		);
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
	}

	/**
	 * Full table name.
	 *
	 * @return string
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}
}
