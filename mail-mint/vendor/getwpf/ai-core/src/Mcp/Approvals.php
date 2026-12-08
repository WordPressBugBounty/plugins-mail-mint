<?php
/**
 * MCP approval queue (spec §7.4, Pro, D5).
 *
 * Over MCP an agent can send `confirm: true` by itself, so confirmation is no
 * human approval. With the queue, a tool whose mode is Ask for an external
 * agent is not run: the call is stored as a pending approval and the agent
 * gets
 *   { status: approval_required, approval_id, approve_url, expires_at }.
 * A site admin approves or denies it in WP admin. The agent then calls
 * getwpf/get-approval-status; once approved, the stored call runs with the
 * stored arguments (the agent cannot change them) and the result is returned.
 * Approvals expire after 24 hours. The queue exists only when
 * `getwpf_ai/approval_queue_available` is true; without it Ask over MCP is Off.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Mcp;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Policy\Gate;
use GetWPF\AICore\Policy\Policy;
use GetWPF\AICore\Privacy\Privacy;
use GetWPF\AICore\Security\Redactor;

/**
 * Approval queue.
 */
final class Approvals {

	const TABLE             = 'getwpf_ai_approvals';
	const DB_VERSION_OPTION = 'getwpf_ai_approvals_db';
	const DB_VERSION        = '1';
	const CRON_HOOK         = 'getwpf_ai_approvals_cleanup';

	const TOOL = 'getwpf/get-approval-status';

	const PAGE = 'getwpf-ai-approvals';

	const TTL = DAY_IN_SECONDS;

	/**
	 * Decided rows are kept this many days, then deleted.
	 */
	const KEEP_DAYS = 30;

	const PENDING  = 'pending';
	const APPROVED = 'approved';
	const DENIED   = 'denied';
	const RUNNING  = 'running';
	const EXECUTED = 'executed';
	const FAILED   = 'failed';
	const EXPIRED  = 'expired';

	/**
	 * Largest stored result (characters of JSON).
	 */
	const RESULT_LIMIT = 20000;

	/**
	 * Tools being run from an approval in this request.
	 *
	 * @var array<string, int>
	 */
	private static $running = array();

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'admin_init', array( __CLASS__, 'maybeInstall' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'cleanup' ) );
	}

	/**
	 * Whether the queue is on (Pro).
	 *
	 * @return bool
	 */
	public static function available(): bool {
		return Policy::approvalQueueAvailable();
	}

	/**
	 * Permission for a tool in Ask mode over MCP.
	 *
	 * @param string $name  Ability name.
	 * @param mixed  $input Call input.
	 * @return true|\WP_Error True while the approved call runs; otherwise approval_required.
	 */
	public static function gate( string $name, $input ) {
		if ( self::isRunning( $name ) || self::$listing ) {
			return true;
		}
		if ( ! self::available() ) {
			return new \WP_Error( 'policy_off', sprintf( 'Tool "%s" is turned off for external AI agents by the site\'s AI permissions.', $name ), array( 'status' => 403 ) );
		}
		$row = self::request( $name, is_array( $input ) ? $input : array() );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		$payload = array(
			'status'      => 'approval_required',
			'approval_id' => $row['id'],
			'approve_url' => self::approveUrl( $row['id'] ),
			'expires_at'  => self::iso( $row['expires_at'] ),
			'next_step'   => sprintf( 'A site admin must approve this call. Then call %s with this approval_id to run it and get the result. Do not call the tool again.', self::TOOL ),
		);
		return new \WP_Error( 'approval_required', wp_json_encode( $payload ), $payload + array( 'status' => 403 ) );
	}

	/**
	 * ISO 8601 UTC time for a stored UTC datetime.
	 *
	 * @param string $utc UTC datetime.
	 * @return string e.g. 2026-12-05T11:14:44Z
	 */
	private static function iso( string $utc ): string {
		return gmdate( 'Y-m-d\\TH:i:s\\Z', (int) strtotime( $utc . ' UTC' ) );
	}

	/**
	 * Listing tools: gate() permits without storing anything.
	 *
	 * @var bool
	 */
	private static $listing = false;

	/**
	 * Run a callback while tools are being listed (no approval rows are made).
	 *
	 * @param callable $fn Callback.
	 * @return mixed
	 */
	public static function whileListing( callable $fn ) {
		$previous      = self::$listing;
		self::$listing = true;
		try {
			return $fn();
		} finally {
			self::$listing = $previous;
		}
	}

	/**
	 * Whether a tool is being run from an approval right now.
	 *
	 * @param string $name Ability name.
	 * @return bool
	 */
	public static function isRunning( string $name ): bool {
		return ! empty( self::$running[ $name ] );
	}

	/**
	 * Store a pending approval, or return the identical one still pending.
	 *
	 * @param string $name Ability name.
	 * @param array  $args Arguments.
	 * @return array|\WP_Error Row.
	 */
	public static function request( string $name, array $args ) {
		global $wpdb;
		self::maybeInstall();

		unset( $args['confirm'] );
		$args_json = wp_json_encode( $args );
		$user_id   = (int) get_current_user_id();
		$hash      = hash( 'sha256', $user_id . '|' . $name . '|' . $args_json );
		$table     = self::table();
		$now       = current_time( 'mysql', true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$existing = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE call_hash = %s AND status = %s AND expires_at > %s LIMIT 1", $hash, self::PENDING, $now ), ARRAY_A );
		if ( $existing ) {
			return $existing;
		}

		$client = Clients::current();
		$row    = array(
			'id'          => wp_generate_uuid4(),
			'call_hash'   => $hash,
			'tool'        => $name,
			'args'        => $args_json,
			'summary'     => self::summarize( $name, $args ),
			'client_id'   => null === $client ? '' : $client['id'],
			'client_name' => null === $client ? '' : $client['name'],
			'user_id'     => $user_id,
			'status'      => self::PENDING,
			'created_at'  => $now,
			'expires_at'  => gmdate( 'Y-m-d H:i:s', time() + self::TTL ),
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( false === $wpdb->insert( $table, $row ) ) {
			return new \WP_Error( 'approval_store_failed', 'The approval request could not be stored.', array( 'status' => 500 ) );
		}

		/**
		 * A new approval is waiting.
		 *
		 * @param array $row Approval row.
		 */
		do_action( 'getwpf_ai/approval_requested', $row );
		return $row;
	}

	/**
	 * One-line plain-English summary of a call.
	 *
	 * @param string $name Ability name.
	 * @param array  $args Arguments.
	 * @return string
	 */
	public static function summarize( string $name, array $args ): string {
		$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( $name ) : null;
		$label   = is_object( $ability ) && method_exists( $ability, 'get_label' ) ? $ability->get_label() : $name;
		$parts   = array();
		foreach ( $args as $key => $value ) {
			$value   = is_scalar( $value ) ? (string) $value : wp_json_encode( $value );
			$parts[] = $key . ': ' . ( strlen( $value ) > 60 ? substr( $value, 0, 57 ) . '...' : $value );
		}
		$summary = $label . ( $parts ? ' (' . implode( ', ', $parts ) . ')' : '' );
		return strlen( $summary ) > 300 ? substr( $summary, 0, 297 ) . '...' : $summary;
	}

	/**
	 * Admin link for one approval.
	 *
	 * @param string $id Approval id.
	 * @return string
	 */
	public static function approveUrl( string $id = '' ): string {
		$url = admin_url( 'admin.php?page=' . self::PAGE );
		return '' === $id ? $url : add_query_arg( 'id', rawurlencode( $id ), $url );
	}

	/**
	 * One row (expiring it when its time is up).
	 *
	 * @param string $id Approval id.
	 * @return array|null
	 */
	public static function get( string $id ) {
		global $wpdb;
		if ( ! self::installed() ) {
			return null;
		}
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %s", $id ), ARRAY_A );
		if ( ! $row ) {
			return null;
		}
		if ( in_array( $row['status'], array( self::PENDING, self::APPROVED ), true ) && strtotime( $row['expires_at'] . ' UTC' ) <= time() ) {
			self::transition( $id, $row['status'], self::EXPIRED );
			$row['status'] = self::EXPIRED;
		}
		return $row;
	}

	/**
	 * Rows for the admin screen.
	 *
	 * @param string $status Status or '' for all.
	 * @param int    $limit  Max rows.
	 * @return array[]
	 */
	public static function query( string $status = '', int $limit = 50 ): array {
		global $wpdb;
		if ( ! self::installed() ) {
			return array();
		}
		self::expireDue();
		$table = self::table();
		$limit = max( 1, min( 200, $limit ) );
		if ( '' !== $status ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE status = %s ORDER BY created_at DESC LIMIT %d", $status, $limit ), ARRAY_A );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} ORDER BY created_at DESC LIMIT %d", $limit ), ARRAY_A );
	}

	/**
	 * Number of pending approvals.
	 *
	 * @param string $since Only rows created after this UTC datetime ('' = all).
	 * @return int
	 */
	public static function pendingCount( string $since = '' ): int {
		global $wpdb;
		if ( ! self::installed() ) {
			return 0;
		}
		$table = self::table();
		$now   = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = %s AND expires_at > %s AND created_at > %s", self::PENDING, $now, '' === $since ? '1970-01-01 00:00:00' : $since ) );
	}

	/**
	 * Approve or deny a pending approval.
	 *
	 * @param string $id       Approval id.
	 * @param string $decision approve|deny.
	 * @return array|\WP_Error Updated row.
	 */
	public static function decide( string $id, string $decision ) {
		global $wpdb;
		$row = self::get( $id );
		if ( null === $row ) {
			return new \WP_Error( 'not_found', __( 'Approval not found.', 'getwpf-ai' ), array( 'status' => 404 ) );
		}
		if ( self::PENDING !== $row['status'] ) {
			/* translators: %s: status */
			return new \WP_Error( 'not_pending', sprintf( __( 'This request is already %s.', 'getwpf-ai' ), $row['status'] ), array( 'status' => 409 ) );
		}
		$to = 'approve' === $decision ? self::APPROVED : self::DENIED;
		if ( ! self::transition( $id, self::PENDING, $to ) ) {
			return new \WP_Error( 'not_pending', __( 'Someone else decided this request first.', 'getwpf-ai' ), array( 'status' => 409 ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update(
			self::table(),
			array(
				'decided_by' => (int) get_current_user_id(),
				'decided_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $id )
		);

		/**
		 * An approval was approved or denied.
		 *
		 * @param string $id     Approval id.
		 * @param string $status approved|denied.
		 */
		do_action( 'getwpf_ai/approval_decided', $id, $to );
		return self::get( $id );
	}

	/**
	 * getwpf/get-approval-status: report the status; run the call once approved.
	 *
	 * @param array $input { approval_id }.
	 * @return array|\WP_Error
	 */
	public static function status( array $input ) {
		$id  = isset( $input['approval_id'] ) ? (string) $input['approval_id'] : '';
		$row = '' === $id ? null : self::get( $id );
		if ( null === $row || ( (int) get_current_user_id() !== (int) $row['user_id'] && ! current_user_can( 'manage_options' ) ) ) {
			return new \WP_Error( 'not_found', 'No approval with that id for you.', array( 'status' => 404 ) );
		}

		if ( self::APPROVED === $row['status'] ) {
			$row = self::run( $row );
		}

		$out = array(
			'approval_id' => $row['id'],
			'status'      => $row['status'],
			'tool'        => $row['tool'],
			'summary'     => $row['summary'],
		);
		switch ( $row['status'] ) {
			case self::PENDING:
				$out['expires_at'] = self::iso( $row['expires_at'] );
				$out['next_step']  = 'Still waiting for a site admin. Check again later; do not call the tool again.';
				break;
			case self::DENIED:
				$out['next_step'] = 'A site admin denied this call. Do not retry it.';
				break;
			case self::EXPIRED:
				$out['next_step'] = 'Nobody approved this call within 24 hours. Ask the user before requesting it again.';
				break;
			case self::RUNNING:
				$out['next_step'] = 'The approved call is running. Check again in a moment.';
				break;
			case self::EXECUTED:
			case self::FAILED:
				$out['result'] = json_decode( (string) $row['result'], true );
				break;
		}
		return $out;
	}

	/**
	 * Run an approved call once, with the stored arguments, as the requester.
	 *
	 * @param array $row Approved row.
	 * @return array Row after the run.
	 */
	private static function run( array $row ): array {
		global $wpdb;
		if ( (int) get_current_user_id() !== (int) $row['user_id'] ) {
			return $row; // Only the requester's own session runs it (an admin checking sees the status).
		}
		if ( ! self::transition( $row['id'], self::APPROVED, self::RUNNING ) ) {
			return self::get( $row['id'] ); // Another request is running it.
		}

		$name    = $row['tool'];
		$args    = json_decode( (string) $row['args'], true );
		$args    = is_array( $args ) ? $args : array();
		$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( $name ) : null;
		if ( ! is_object( $ability ) ) {
			$result = new \WP_Error( 'not_found', sprintf( 'Tool "%s" no longer exists.', $name ) );
		} else {
			$schema = method_exists( $ability, 'get_input_schema' ) ? (array) $ability->get_input_schema() : array();
			if ( isset( $schema['properties']['confirm'] ) ) {
				$args['confirm'] = true; // The admin's approval is the confirmation.
			}
			self::$running[ $name ] = ( isset( self::$running[ $name ] ) ? self::$running[ $name ] : 0 ) + 1;
			try {
				$result = Gate::withClient(
					Policy::CLIENT_MCP,
					static function () use ( $ability, $args ) {
						return $ability->execute( $args );
					}
				);
			} catch ( \Throwable $e ) {
				$result = new \WP_Error( 'tool_exception', $e->getMessage() );
			}
			--self::$running[ $name ];
			if ( self::$running[ $name ] <= 0 ) {
				unset( self::$running[ $name ] );
			}
		}

		if ( is_wp_error( $result ) ) {
			$result = Redactor::error( $result );
			$stored = array(
				'error'   => $result->get_error_code(),
				'message' => $result->get_error_message(),
			);
			$status = self::FAILED;
		} else {
			$stored = Privacy::apply( Redactor::redact( $result ) );
			$status = self::EXECUTED;
		}
		$json = wp_json_encode( $stored );
		if ( strlen( (string) $json ) > self::RESULT_LIMIT ) {
			$json = wp_json_encode(
				array(
					'truncated' => true,
					'preview'   => substr( (string) $json, 0, self::RESULT_LIMIT - 200 ),
				)
			);
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update(
			self::table(),
			array(
				'status'      => $status,
				'result'      => $json,
				'executed_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $row['id'] )
		);
		return self::get( $row['id'] );
	}

	/**
	 * Move a row from one status to another, atomically.
	 *
	 * @param string $id   Approval id.
	 * @param string $from Expected status.
	 * @param string $to   New status.
	 * @return bool Whether this call made the change.
	 */
	private static function transition( string $id, string $from, string $to ): bool {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s WHERE id = %s AND status = %s", $to, $id, $from ) );
	}

	/**
	 * Mark rows whose time is up as expired.
	 *
	 * @return void
	 */
	private static function expireDue() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s WHERE status IN (%s, %s) AND expires_at <= %s", self::EXPIRED, self::PENDING, self::APPROVED, current_time( 'mysql', true ) ) );
	}

	/**
	 * Cron: expire due rows, delete old decided rows.
	 *
	 * @return void
	 */
	public static function cleanup() {
		global $wpdb;
		if ( ! self::installed() ) {
			return;
		}
		self::expireDue();
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE status NOT IN (%s, %s) AND created_at < %s", self::PENDING, self::APPROVED, gmdate( 'Y-m-d H:i:s', time() - self::KEEP_DAYS * DAY_IN_SECONDS ) ) );
	}

	/**
	 * Schedule the cleanup.
	 *
	 * @return void
	 */
	public static function schedule() {
		if ( self::installed() && function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CRON_HOOK );
		}
	}

	/**
	 * Ability definition of getwpf/get-approval-status (only with the queue).
	 *
	 * @param bool $all Include it even when the queue is off.
	 * @return array
	 */
	public static function definitions( bool $all = false ): array {
		if ( ! $all && ! self::available() ) {
			return array();
		}
		return array(
			self::TOOL => array(
				'label'        => 'Get Approval Status',
				'description'  => 'Check a call that is waiting for a site admin (you got status "approval_required" with an approval_id). Once approved, this runs the stored call and returns its result; pending, denied and expired calls return their status.',
				'tier'         => Policy::TIER_READ,
				'input_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'approval_id' => array(
							'type'        => 'string',
							'description' => 'approval_id from the approval_required response.',
						),
					),
					'required'             => array( 'approval_id' ),
					'additionalProperties' => false,
				),
				'execute'      => array( __CLASS__, 'status' ),
				'permission'   => static function () {
					return is_user_logged_in();
				},
			),
		);
	}

	/**
	 * Create or update the table.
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
				id varchar(36) NOT NULL,
				call_hash char(64) NOT NULL DEFAULT '',
				tool varchar(191) NOT NULL DEFAULT '',
				args longtext NULL,
				summary text NULL,
				client_id varchar(191) NOT NULL DEFAULT '',
				client_name varchar(191) NOT NULL DEFAULT '',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				status varchar(16) NOT NULL DEFAULT '',
				result longtext NULL,
				created_at datetime NOT NULL,
				expires_at datetime NOT NULL,
				decided_by bigint(20) unsigned NOT NULL DEFAULT 0,
				decided_at datetime NULL,
				executed_at datetime NULL,
				PRIMARY KEY  (id),
				KEY status (status),
				KEY call_hash (call_hash),
				KEY created_at (created_at)
			) {$charset};"
		);
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
	}

	/**
	 * Whether the table exists.
	 *
	 * @return bool
	 */
	public static function installed(): bool {
		return false !== get_option( self::DB_VERSION_OPTION );
	}

	/**
	 * Drop the table (uninstall).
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
	 * Table name.
	 *
	 * @return string
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}
}
