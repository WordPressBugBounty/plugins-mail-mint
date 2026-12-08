<?php
/**
 * AI activity log (spec §10.6): one row per tool call, copilot or MCP.
 *
 * Calls are captured from the Abilities API's own hooks, so every path that
 * runs a tool (copilot, MCP servers, the Abilities REST endpoint) is logged
 * without the plugins doing anything:
 *
 * - `wp_ability_invoked` opens a pending call;
 * - `wp_ability_permission_result` logs a refused call (mode 'refused');
 * - `wp_after_execute_ability` logs a call that ran (mode 'auto', or
 *   'approved' when the policy asked a person first).
 *
 * Only tools with a registered tier (our plugins' tools) are logged.
 * Arguments are stored redacted. Rows can't be edited; they are purged after
 * the retention period (7 days in Free; Pro raises it with the
 * `getwpf_ai/audit_retention_days` filter).
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Audit;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Policy\Gate;
use GetWPF\AICore\Policy\Policy;
use GetWPF\AICore\Policy\Tiers;
use GetWPF\AICore\Security\Redactor;

/**
 * Activity log.
 */
final class ActivityLog {

	/**
	 * Table name without the site prefix.
	 */
	const TABLE = 'getwpf_ai_audit';

	/**
	 * Option holding the installed table schema version.
	 */
	const DB_VERSION_OPTION = 'getwpf_ai_audit_db';

	/**
	 * Current table schema version.
	 */
	const DB_VERSION = '1';

	/**
	 * Daily purge cron hook.
	 */
	const CRON_HOOK = 'getwpf_ai_audit_purge';

	/**
	 * Default retention in days (Free).
	 */
	const DEFAULT_RETENTION_DAYS = 7;

	/**
	 * Modes stored in the log.
	 */
	const MODES = array( 'auto', 'approved', 'denied', 'refused' );

	/**
	 * Largest stored argument JSON, in bytes.
	 */
	const ARGS_LIMIT = 4000;

	/**
	 * Calls invoked and not yet logged, by ability name.
	 *
	 * @var array<string, bool>
	 */
	private static $pending = array();

	/**
	 * Conversation id for rows logged during this request (set by the copilot).
	 *
	 * @var string
	 */
	private static $conversation = '';

	/**
	 * Depth of quiet() calls; nothing is logged while above 0.
	 *
	 * @var int
	 */
	private static $quiet = 0;

	/**
	 * Run a callback without logging the tool calls it makes (internal
	 * context lookups that no person or agent asked for).
	 *
	 * @param callable $fn Callback.
	 * @return mixed The callback's return value.
	 * @throws \Throwable Whatever the callback throws.
	 */
	public static function quiet( callable $fn ) {
		++self::$quiet;
		try {
			$result = $fn();
		} catch ( \Throwable $e ) {
			--self::$quiet;
			throw $e;
		}
		--self::$quiet;
		return $result;
	}

	/**
	 * Hook into the Abilities API and schedule the purge.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'wp_ability_invoked', array( __CLASS__, 'onInvoked' ), 10, 1 );
		add_filter( 'wp_ability_validate_input', array( __CLASS__, 'onValidate' ), 999, 3 );
		add_filter( 'wp_ability_permission_result', array( __CLASS__, 'onPermission' ), 999, 3 );
		add_action( 'wp_after_execute_ability', array( __CLASS__, 'onExecuted' ), 10, 3 );
		add_action( self::CRON_HOOK, array( __CLASS__, 'purge' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybeInstall' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	/**
	 * Set the conversation id for rows logged in this request.
	 *
	 * @param string $conversation_id Conversation id.
	 * @return void
	 */
	public static function setConversation( string $conversation_id ) {
		self::$conversation = substr( $conversation_id, 0, 64 );
	}

	/**
	 * `wp_ability_invoked`: a call starts.
	 *
	 * @param string $name Ability name.
	 * @return void
	 */
	public static function onInvoked( $name ) {
		if ( 0 === self::$quiet && is_string( $name ) && null !== Tiers::lookup( $name ) ) {
			self::$pending[ $name ] = true;
		}
	}

	/**
	 * `wp_ability_validate_input`: a call with invalid input stops here and
	 * never reaches the permission check; forget it so a later listing check
	 * is not mistaken for it.
	 *
	 * @param mixed  $valid Validation result.
	 * @param mixed  $input Input.
	 * @param string $name  Ability name.
	 * @return mixed Unchanged result.
	 */
	public static function onValidate( $valid, $input, $name ) {
		if ( true !== $valid && is_string( $name ) ) {
			unset( self::$pending[ $name ] );
		}
		return $valid;
	}

	/**
	 * `wp_ability_permission_result`: log a refused call. Permission checks
	 * made while listing tools are not calls and are ignored.
	 *
	 * @param mixed  $result Permission result.
	 * @param string $name   Ability name.
	 * @param mixed  $input  Input.
	 * @return mixed Unchanged result.
	 */
	public static function onPermission( $result, $name, $input = null ) {
		if ( true !== $result && is_string( $name ) && ! empty( self::$pending[ $name ] ) ) {
			unset( self::$pending[ $name ] );
			self::record(
				array(
					'tool'       => $name,
					'mode'       => 'refused',
					'args'       => $input,
					'status'     => 'error',
					'error_code' => function_exists( 'is_wp_error' ) && is_wp_error( $result ) ? $result->get_error_code() : 'permission_denied',
				)
			);
		}
		return $result;
	}

	/**
	 * `wp_after_execute_ability`: log a call that ran.
	 *
	 * @param string $name   Ability name.
	 * @param mixed  $input  Input.
	 * @param mixed  $result Result.
	 * @return void
	 */
	public static function onExecuted( $name, $input, $result ) {
		if ( ! is_string( $name ) || empty( self::$pending[ $name ] ) ) {
			return;
		}
		unset( self::$pending[ $name ] );
		// Always consume the snapshot of this call, so a failed call never
		// leaves it for a later call to the same tool.
		$snapshot_ref = Undo::takeRef( $name );

		$is_error = function_exists( 'is_wp_error' ) && is_wp_error( $result );
		if ( ! $is_error && is_array( $result ) && ! empty( $result['confirmation_required'] ) ) {
			return; // The confirm hard stop answered and nothing ran; the approved call is logged.
		}
		$status = $is_error ? 'error' : 'success';

		self::record(
			array(
				'tool'         => $name,
				'mode'         => Policy::ASK === Gate::mode( $name ) ? 'approved' : 'auto',
				'args'         => $input,
				'status'       => $status,
				'error_code'   => $is_error ? $result->get_error_code() : '',
				'snapshot_ref' => $is_error ? null : $snapshot_ref,
			)
		);
	}

	/**
	 * Log a call that a person denied on the confirmation card.
	 *
	 * @param string $tool Ability name.
	 * @param mixed  $args Arguments.
	 * @return void
	 */
	public static function recordDenied( string $tool, $args = null ) {
		self::record(
			array(
				'tool'   => $tool,
				'mode'   => 'denied',
				'args'   => $args,
				'status' => 'denied',
				'client' => 'copilot', // Only the copilot's confirmation card can deny.
			)
		);
	}

	/**
	 * Insert a row.
	 *
	 * @param array $row tool, mode, args, status, error_code, affected, snapshot_ref, user_id, client.
	 * @return bool
	 */
	public static function record( array $row ): bool {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || empty( $row['tool'] ) ) {
			return false;
		}
		self::maybeInstall();

		$tool = (string) $row['tool'];
		$args = isset( $row['args'] ) ? wp_json_encode( Redactor::redact( $row['args'] ) ) : '';
		$args = false === $args ? '' : (string) $args;
		if ( strlen( $args ) > self::ARGS_LIMIT ) {
			$args = substr( $args, 0, self::ARGS_LIMIT ) . '…';
		}

		$mode  = isset( $row['mode'] ) && in_array( $row['mode'], self::MODES, true ) ? $row['mode'] : 'auto';
		$slash = strpos( $tool, '/' );

		$data = array(
			'created_at'      => gmdate( 'Y-m-d H:i:s' ),
			'user_id'         => isset( $row['user_id'] ) ? (int) $row['user_id'] : ( function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 ),
			'client'          => substr( isset( $row['client'] ) ? (string) $row['client'] : self::client(), 0, 64 ),
			'conversation_id' => self::$conversation,
			'plugin'          => false === $slash ? '' : substr( $tool, 0, $slash ),
			'tool'            => substr( $tool, 0, 191 ),
			'tier'            => Tiers::of( $tool ),
			'mode'            => $mode,
			'args'            => $args,
			'status'          => substr( isset( $row['status'] ) ? (string) $row['status'] : 'success', 0, 16 ),
			'error_code'      => substr( isset( $row['error_code'] ) ? (string) $row['error_code'] : '', 0, 64 ),
			'affected'        => isset( $row['affected'] ) ? (int) $row['affected'] : null,
			'snapshot_ref'    => isset( $row['snapshot_ref'] ) ? substr( (string) $row['snapshot_ref'], 0, 191 ) : null,
		);

		$inserted = $wpdb->insert( self::table(), $data ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		return false !== $inserted;
	}

	/**
	 * Rows matching filters, newest first.
	 *
	 * @param array $filters  user_id, tool, tier, client, mode, date_from, date_to (Y-m-d, UTC).
	 * @param int   $page     Page, from 1.
	 * @param int   $per_page Rows per page (max 500).
	 * @return array{rows: array, total: int}
	 */
	public static function query( array $filters = array(), int $page = 1, int $per_page = 50 ): array {
		global $wpdb;
		if ( ! self::installed() ) {
			return array(
				'rows'  => array(),
				'total' => 0,
			);
		}

		$where  = array( '1 = %d' ); // Always one placeholder, so every query is prepared.
		$params = array( 1 );
		foreach ( array( 'tool', 'tier', 'client', 'mode', 'plugin' ) as $column ) {
			if ( isset( $filters[ $column ] ) && '' !== (string) $filters[ $column ] ) {
				$where[]  = "{$column} = %s";
				$params[] = (string) $filters[ $column ];
			}
		}
		if ( ! empty( $filters['user_id'] ) ) {
			$where[]  = 'user_id = %d';
			$params[] = (int) $filters['user_id'];
		}
		if ( ! empty( $filters['date_from'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $filters['date_from'] ) ) {
			$where[]  = 'created_at >= %s';
			$params[] = $filters['date_from'] . ' 00:00:00';
		}
		if ( ! empty( $filters['date_to'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $filters['date_to'] ) ) {
			$where[]  = 'created_at <= %s';
			$params[] = $filters['date_to'] . ' 23:59:59';
		}

		$per_page = max( 1, min( 500, $per_page ) );
		$offset   = ( max( 1, $page ) - 1 ) * $per_page;
		$table    = self::table();
		$sql_w    = implode( ' AND ', $where );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- WHERE is built from fixed column names; values are placeholders.
		$total_sql = "SELECT COUNT(*) FROM {$table} WHERE {$sql_w}";
		$total     = (int) $wpdb->get_var( $wpdb->prepare( $total_sql, $params ) );
		$rows      = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE {$sql_w} ORDER BY id DESC LIMIT %d OFFSET %d", array_merge( $params, array( $per_page, $offset ) ) ),
			ARRAY_A
		);
		// phpcs:enable

		return array(
			'rows'  => is_array( $rows ) ? $rows : array(),
			'total' => $total,
		);
	}

	/**
	 * Delete rows older than the retention period.
	 *
	 * @return int Rows deleted.
	 */
	public static function purge(): int {
		global $wpdb;
		Undo::purge();
		if ( ! self::installed() ) {
			return 0;
		}
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::retentionDays() * DAY_IN_SECONDS );
		$table  = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", $cutoff ) );
		return (int) $deleted;
	}

	/**
	 * Retention in days (0 or less = keep forever).
	 *
	 * @return int
	 */
	public static function retentionDays(): int {
		/**
		 * Days activity log rows are kept. Free keeps 7; Pro can raise it.
		 *
		 * @param int $days Days.
		 */
		$days = (int) apply_filters( 'getwpf_ai/audit_retention_days', self::DEFAULT_RETENTION_DAYS );
		return $days > 0 ? $days : 36500;
	}

	/**
	 * Schedule the daily purge.
	 *
	 * @return void
	 */
	public static function schedule() {
		if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Create or upgrade the table when its version changed.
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
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				created_at datetime NOT NULL,
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				client varchar(64) NOT NULL DEFAULT '',
				conversation_id varchar(64) NOT NULL DEFAULT '',
				plugin varchar(32) NOT NULL DEFAULT '',
				tool varchar(191) NOT NULL DEFAULT '',
				tier varchar(16) NOT NULL DEFAULT '',
				mode varchar(16) NOT NULL DEFAULT '',
				args longtext NULL,
				status varchar(16) NOT NULL DEFAULT '',
				error_code varchar(64) NOT NULL DEFAULT '',
				affected int(11) NULL,
				snapshot_ref varchar(191) NULL,
				PRIMARY KEY  (id),
				KEY created_at (created_at),
				KEY user_id (user_id),
				KEY tool (tool)
			) {$charset};"
		);
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
	}

	/**
	 * Whether the table exists (installed at least once).
	 *
	 * @return bool
	 */
	public static function installed(): bool {
		return false !== get_option( self::DB_VERSION_OPTION );
	}

	/**
	 * Drop the table and its options (uninstall).
	 *
	 * @return void
	 */
	public static function uninstall() {
		global $wpdb;
		$table = self::table();
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
		delete_option( self::DB_VERSION_OPTION );
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}
	}

	/**
	 * Full table name for the current site.
	 *
	 * @return string
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * Client label of the call in progress.
	 *
	 * @return string
	 */
	private static function client(): string {
		/**
		 * Label the client of a logged call, e.g. an MCP client's name.
		 *
		 * @param string $client copilot|mcp.
		 */
		return (string) apply_filters( 'getwpf_ai/audit_client', Gate::client() );
	}
}
