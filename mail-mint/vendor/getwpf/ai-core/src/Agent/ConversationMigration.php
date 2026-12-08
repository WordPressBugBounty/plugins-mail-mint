<?php
/**
 * Moves each plugin's conversations into the shared tables, in the
 * background (Action Scheduler when present, WP-Cron otherwise).
 *
 * Per source (the plugin's `getwpf_ai/conversation_stores` entry) it copies
 * conversations and messages in small batches by id watermark, keeping the
 * old id in `legacy_id`. When both are caught up it re-syncs the columns a
 * conversation can change (title, status, pending, context), drops copies of
 * conversations deleted meanwhile, and marks the source done. From then on
 * the plugin reads and writes the shared tables. The old tables are kept.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Agent;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Privacy\ConversationData;

// Table names below are $wpdb->prefix plus fixed names, never user input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * Background conversation migration.
 */
final class ConversationMigration {

	/**
	 * Hook that runs one batch.
	 */
	const HOOK = 'getwpf_ai_conversation_migrate';

	/**
	 * State option: source => {conv, msg, done}.
	 */
	const STATE_OPTION = 'getwpf_ai_conversation_migration';

	/**
	 * Lock option.
	 */
	const LOCK_OPTION = 'getwpf_ai_conversation_migration_lock';

	/**
	 * Conversations per query.
	 */
	const CONV_BATCH = 200;

	/**
	 * Messages per batch.
	 */
	const MSG_BATCH = 1000;

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybeSchedule' ) );
		add_filter( 'getwpf_ai/conversation_stores', array( __CLASS__, 'addSharedStore' ), 99 );
	}

	/**
	 * The shared tables, for the privacy exporter, eraser and retention.
	 *
	 * @param mixed $stores Stores.
	 * @return array
	 */
	public static function addSharedStore( $stores ) {
		$stores = is_array( $stores ) ? $stores : array();
		if ( SharedStore::DB_VERSION === get_option( SharedStore::DB_VERSION_OPTION ) ) {
			$stores['getwpf'] = array(
				'label'         => __( 'AI assistant', 'getwpf-ai' ),
				'conversations' => 'getwpf_ai_conversations',
				'messages'      => 'getwpf_ai_messages',
			);
		}
		return $stores;
	}

	/**
	 * Whether a source is fully migrated.
	 *
	 * @param string $source Plugin slug.
	 * @return bool
	 */
	public static function done( string $source ): bool {
		$state = self::state();
		return ! empty( $state[ $source ]['done'] );
	}

	/**
	 * Install the tables and queue a batch while a source is not done.
	 *
	 * @return void
	 */
	public static function maybeSchedule() {
		SharedStore::maybeInstall();
		if ( empty( self::pending() ) || self::scheduled() ) {
			return;
		}
		self::schedule();
	}

	/**
	 * Run one batch for every source, then queue the next if needed.
	 *
	 * @return array State after the batch.
	 */
	public static function run(): array {
		SharedStore::maybeInstall();
		if ( ! self::lock() ) {
			return self::state();
		}
		try {
			foreach ( self::pending() as $source => $store ) {
				self::batch( $source, $store );
			}
		} finally {
			delete_option( self::LOCK_OPTION );
		}
		if ( ! empty( self::pending() ) ) {
			self::schedule();
		}
		return self::state();
	}

	/**
	 * Legacy stores not migrated yet.
	 *
	 * @return array source => store.
	 */
	public static function pending(): array {
		// Only plugins that registered a copilot host read the shared tables
		// once migrated; an older plugin version keeps its own tables.
		$hosts   = Hosts::all();
		$pending = array();
		foreach ( ConversationData::stores() as $source => $store ) {
			if ( isset( $hosts[ $source ] ) && ! self::done( $source ) ) {
				$pending[ $source ] = $store;
			}
		}
		return $pending;
	}

	/**
	 * Migrate one batch of a source.
	 *
	 * @param string $source Plugin slug.
	 * @param array  $store  {conversations, messages} table names without prefix.
	 * @return void
	 */
	private static function batch( string $source, array $store ) {
		global $wpdb;
		$old_conv = $wpdb->prefix . $store['conversations'];
		$old_msg  = $wpdb->prefix . $store['messages'];
		$new_conv = SharedStore::conversationsTable();
		$new_msg  = SharedStore::messagesTable();
		$state    = self::state();
		$current  = isset( $state[ $source ] ) ? $state[ $source ] : array(
			'conv' => 0,
			'msg'  => 0,
			'done' => false,
		);

		if ( ! self::tableExists( $old_conv ) || ! self::tableExists( $old_msg ) ) {
			$current['done'] = true;
			self::save( $source, $current );
			return;
		}

		// Messages up to this id belong to conversations that exist now:
		// a conversation is always created before its messages.
		$msg_max   = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id), 0) FROM {$old_msg}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$msg_upper = min( $msg_max, (int) $current['msg'] + self::MSG_BATCH );

		$current['conv'] = self::copyConversations( $source, $old_conv, (int) $current['conv'] );

		if ( $msg_upper > (int) $current['msg'] ) {
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"INSERT INTO {$new_msg} (conversation_id, role, content, meta, created_at)
					SELECT c.id, m.role, m.content, m.meta, m.created_at FROM {$old_msg} m
					INNER JOIN {$new_conv} c ON c.source = %s AND c.legacy_id = m.conversation_id
					WHERE m.id > %d AND m.id <= %d ORDER BY m.id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$source,
					(int) $current['msg'],
					$msg_upper
				)
			);
			$current['msg'] = $msg_upper;
		}

		if ( $current['msg'] >= $msg_max ) {
			// Caught up: copy what changed on already-copied conversations and
			// drop copies of conversations deleted meanwhile, then switch.
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"UPDATE {$new_conv} c INNER JOIN {$old_conv} o ON c.source = %s AND c.legacy_id = o.id
					SET c.title = o.title, c.status = o.status, c.pending = o.pending, c.context_type = o.context_type,
					c.context_id = o.context_id, c.updated_at = o.updated_at", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$source
				)
			);
			$orphans = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT c.id FROM {$new_conv} c LEFT JOIN {$old_conv} o ON o.id = c.legacy_id
					WHERE c.source = %s AND c.legacy_id IS NOT NULL AND o.id IS NULL", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$source
				)
			);
			foreach ( (array) $orphans as $orphan ) {
				$wpdb->delete( $new_msg, array( 'conversation_id' => (int) $orphan ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->delete( $new_conv, array( 'id' => (int) $orphan ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
			$current['done'] = true;
		}
		self::save( $source, $current );
	}

	/**
	 * Copy conversations above the watermark until caught up.
	 *
	 * @param string $source   Plugin slug.
	 * @param string $old_conv Legacy table.
	 * @param int    $from     Watermark.
	 * @return int New watermark.
	 */
	private static function copyConversations( string $source, string $old_conv, int $from ): int {
		global $wpdb;
		$new_conv = SharedStore::conversationsTable();
		for ( $i = 0; $i < 50; $i++ ) {
			$copied = (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"INSERT INTO {$new_conv} (user_id, source, title, provider, context_type, context_id, status, pending, legacy_id, created_at, updated_at)
					SELECT user_id, %s, title, provider, context_type, context_id, status, pending, id, created_at, updated_at
					FROM {$old_conv} WHERE id > %d ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$source,
					$from,
					self::CONV_BATCH
				)
			);
			$from   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(MAX(legacy_id), 0) FROM {$new_conv} WHERE source = %s", $source ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $copied < self::CONV_BATCH ) {
				break;
			}
		}
		return $from;
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Table.
	 * @return bool
	 */
	private static function tableExists( string $table ): bool {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * State.
	 *
	 * @return array
	 */
	private static function state(): array {
		$state = get_option( self::STATE_OPTION, array() );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Save one source's state.
	 *
	 * @param string $source Source.
	 * @param array  $value  State.
	 * @return void
	 */
	private static function save( string $source, array $value ) {
		$state            = self::state();
		$state[ $source ] = $value;
		update_option( self::STATE_OPTION, $state, true );
	}

	/**
	 * Take the lock (stale after 5 minutes).
	 *
	 * @return bool
	 */
	private static function lock(): bool {
		if ( add_option( self::LOCK_OPTION, time(), '', 'no' ) ) {
			return true;
		}
		if ( (int) get_option( self::LOCK_OPTION ) < time() - 300 ) {
			update_option( self::LOCK_OPTION, time(), false );
			return true;
		}
		return false;
	}

	/**
	 * Whether a batch is queued.
	 *
	 * @return bool
	 */
	private static function scheduled(): bool {
		if ( function_exists( 'as_has_scheduled_action' ) ) {
			return as_has_scheduled_action( self::HOOK );
		}
		return false !== wp_next_scheduled( self::HOOK );
	}

	/**
	 * Queue a batch.
	 *
	 * @return void
	 */
	private static function schedule() {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HOOK, array(), 'getwpf-ai' );
			return;
		}
		wp_schedule_single_event( time(), self::HOOK );
	}
}
