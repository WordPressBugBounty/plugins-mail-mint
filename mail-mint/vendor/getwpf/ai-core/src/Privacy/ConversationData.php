<?php
/**
 * Personal data in AI conversations and the activity log (spec §10.4):
 * WordPress privacy exporter and eraser, removal when a WP user is deleted,
 * and conversation retention.
 *
 * Each plugin registers its conversation store on the
 * `getwpf_ai/conversation_stores` filter:
 *
 *     $stores['mail-mint'] = array(
 *         'label'         => 'Mail Mint',
 *         'conversations' => 'mint_ai_conversations', // table without prefix
 *         'messages'      => 'mint_ai_messages',
 *     );
 *
 * Tables must have conversations(id, user_id, title, created_at, updated_at)
 * and messages(id, conversation_id, role, content, created_at), with times
 * stored in site time (current_time( 'mysql' )).
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Privacy;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Audit\ActivityLog;

/**
 * Conversation personal data.
 */
final class ConversationData {

	/**
	 * Conversations exported per page.
	 */
	const PAGE_SIZE = 20;

	/**
	 * Hook WordPress privacy tools, user deletion and the retention purge.
	 *
	 * @return void
	 */
	public static function register() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'addExporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'addEraser' ) );
		add_action( 'deleted_user', array( __CLASS__, 'onUserDeleted' ), 10, 1 );
		add_action( 'getwpf_ai/purge_conversations', array( __CLASS__, 'purge' ), 10, 2 );
	}

	/**
	 * Registered stores: slug => { label, conversations, messages } (validated).
	 *
	 * @return array<string, array{label: string, conversations: string, messages: string}>
	 */
	public static function stores(): array {
		$stores = apply_filters( 'getwpf_ai/conversation_stores', array() );
		$valid  = array();
		foreach ( is_array( $stores ) ? $stores : array() as $slug => $store ) {
			if ( ! is_string( $slug ) || ! is_array( $store ) || empty( $store['conversations'] ) || empty( $store['messages'] ) ) {
				continue;
			}
			$conversations = (string) $store['conversations'];
			$messages      = (string) $store['messages'];
			if ( ! preg_match( '/^[a-z0-9_]+$/', $conversations ) || ! preg_match( '/^[a-z0-9_]+$/', $messages ) ) {
				continue;
			}
			$valid[ $slug ] = array(
				'label'         => isset( $store['label'] ) ? (string) $store['label'] : $slug,
				'conversations' => $conversations,
				'messages'      => $messages,
			);
		}
		return $valid;
	}

	/**
	 * Add the exporter.
	 *
	 * @param array $exporters Exporters.
	 * @return array
	 */
	public static function addExporter( $exporters ) {
		$exporters['getwpf-ai'] = array(
			'exporter_friendly_name' => __( 'AI assistant conversations and activity', 'getwpf-ai' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Add the eraser.
	 *
	 * @param array $erasers Erasers.
	 * @return array
	 */
	public static function addEraser( $erasers ) {
		$erasers['getwpf-ai'] = array(
			'eraser_friendly_name' => __( 'AI assistant conversations and activity', 'getwpf-ai' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Exporter callback.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page, from 1.
	 * @return array{data: array, done: bool}
	 */
	public static function export( $email, $page = 1 ) {
		$user = get_user_by( 'email', (string) $email );
		if ( ! $user ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		$all   = self::conversationsOf( (int) $user->ID );
		$slice = array_slice( $all, ( max( 1, (int) $page ) - 1 ) * self::PAGE_SIZE, self::PAGE_SIZE );
		$data  = array();

		foreach ( $slice as $conversation ) {
			$data[] = array(
				'group_id'    => 'getwpf-ai-conversations',
				'group_label' => __( 'AI assistant conversations', 'getwpf-ai' ),
				'item_id'     => 'getwpf-ai-' . $conversation['store'] . '-' . $conversation['id'],
				'data'        => array(
					array(
						'name'  => __( 'Plugin', 'getwpf-ai' ),
						'value' => $conversation['label'],
					),
					array(
						'name'  => __( 'Title', 'getwpf-ai' ),
						'value' => $conversation['title'],
					),
					array(
						'name'  => __( 'Started', 'getwpf-ai' ),
						'value' => $conversation['created_at'],
					),
					array(
						'name'  => __( 'Messages', 'getwpf-ai' ),
						'value' => self::messagesText( $conversation['store'], (int) $conversation['id'] ),
					),
				),
			);
		}

		$done = count( $all ) <= max( 1, (int) $page ) * self::PAGE_SIZE;
		if ( $done ) {
			foreach ( self::activityOf( (int) $user->ID ) as $row ) {
				$data[] = array(
					'group_id'    => 'getwpf-ai-activity',
					'group_label' => __( 'AI assistant activity', 'getwpf-ai' ),
					'item_id'     => 'getwpf-ai-activity-' . $row['id'],
					'data'        => array(
						array(
							'name'  => __( 'Time (UTC)', 'getwpf-ai' ),
							'value' => $row['created_at'],
						),
						array(
							'name'  => __( 'Tool', 'getwpf-ai' ),
							'value' => $row['tool'],
						),
						array(
							'name'  => __( 'Result', 'getwpf-ai' ),
							'value' => $row['mode'] . ' / ' . $row['status'],
						),
					),
				);
			}
		}

		return array(
			'data' => $data,
			'done' => $done,
		);
	}

	/**
	 * Eraser callback: delete the user's conversations and anonymise their
	 * activity log rows (the log itself is kept for the site's records).
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page (all done in one pass).
	 * @return array
	 */
	public static function erase( $email, $page = 1 ) {
		$user = get_user_by( 'email', (string) $email );
		if ( ! $user ) {
			return array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			);
		}
		$removed = self::deleteForUser( (int) $user->ID );
		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}

	/**
	 * `deleted_user`: remove the user's AI data.
	 *
	 * @param int $user_id User id.
	 * @return void
	 */
	public static function onUserDeleted( $user_id ) {
		self::deleteForUser( (int) $user_id );
	}

	/**
	 * Delete a user's conversations in every store and anonymise their log rows.
	 *
	 * @param int $user_id User id.
	 * @return int Conversations deleted plus log rows anonymised.
	 */
	public static function deleteForUser( int $user_id ): int {
		global $wpdb;
		if ( $user_id <= 0 ) {
			return 0;
		}
		$count = 0;
		foreach ( self::stores() as $store ) {
			$conversations = $wpdb->prefix . $store['conversations'];
			if ( ! self::tableExists( $conversations ) ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$ids    = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$conversations} WHERE user_id = %d", $user_id ) ) );
			$count += self::deleteConversations( $store, $ids );
		}

		if ( ActivityLog::installed() ) {
			$table = ActivityLog::table();
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$count += (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET user_id = 0, args = '' WHERE user_id = %d", $user_id ) );
		}
		return $count;
	}

	/**
	 * `getwpf_ai/purge_conversations`: delete conversations not updated
	 * within the retention period.
	 *
	 * @param string $cutoff_utc UTC cutoff (unused; recomputed in site time).
	 * @param int    $days       Retention in days.
	 * @return int Conversations deleted.
	 */
	public static function purge( $cutoff_utc = '', $days = 0 ) {
		global $wpdb;
		$days = (int) $days > 0 ? (int) $days : Privacy::retentionDays();
		if ( $days <= 0 ) {
			return 0;
		}
		$offset = (int) round( (float) get_option( 'gmt_offset', 0 ) * HOUR_IN_SECONDS );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() + $offset - $days * DAY_IN_SECONDS );

		$count = 0;
		foreach ( self::stores() as $store ) {
			$conversations = $wpdb->prefix . $store['conversations'];
			if ( ! self::tableExists( $conversations ) ) {
				continue;
			}
			do {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
				$ids    = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$conversations} WHERE COALESCE(updated_at, created_at) < %s LIMIT 500", $cutoff ) ) );
				$count += self::deleteConversations( $store, $ids );
			} while ( 500 === count( $ids ) );
		}
		return $count;
	}

	/**
	 * Delete conversations and their messages.
	 *
	 * @param array $store Store.
	 * @param int[] $ids   Conversation ids.
	 * @return int Conversations deleted.
	 */
	private static function deleteConversations( array $store, array $ids ): int {
		global $wpdb;
		$ids = array_values( array_filter( $ids ) );
		if ( ! $ids ) {
			return 0;
		}
		$conversations = $wpdb->prefix . $store['conversations'];
		$messages      = $wpdb->prefix . $store['messages'];
		$in            = implode( ',', $ids ); // Integers only (intval above).

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- table names and integer ids only.
		if ( self::tableExists( $messages ) ) {
			$wpdb->query( "DELETE FROM {$messages} WHERE conversation_id IN ({$in})" );
		}
		$deleted = (int) $wpdb->query( "DELETE FROM {$conversations} WHERE id IN ({$in})" );
		// phpcs:enable
		return $deleted;
	}

	/**
	 * A user's conversations across stores, newest first.
	 *
	 * @param int $user_id User id.
	 * @return array[] { store, label, id, title, created_at }
	 */
	private static function conversationsOf( int $user_id ): array {
		global $wpdb;
		$out = array();
		foreach ( self::stores() as $slug => $store ) {
			$conversations = $wpdb->prefix . $store['conversations'];
			if ( ! self::tableExists( $conversations ) ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, title, created_at FROM {$conversations} WHERE user_id = %d ORDER BY id DESC", $user_id ), ARRAY_A );
			foreach ( (array) $rows as $row ) {
				$out[] = array(
					'store'      => $slug,
					'label'      => $store['label'],
					'id'         => (int) $row['id'],
					'title'      => (string) $row['title'],
					'created_at' => (string) $row['created_at'],
				);
			}
		}
		return $out;
	}

	/**
	 * A conversation's user and assistant messages as plain text.
	 *
	 * @param string $slug            Store slug.
	 * @param int    $conversation_id Conversation id.
	 * @return string
	 */
	private static function messagesText( string $slug, int $conversation_id ): string {
		global $wpdb;
		$stores = self::stores();
		if ( ! isset( $stores[ $slug ] ) ) {
			return '';
		}
		$messages = $wpdb->prefix . $stores[ $slug ]['messages'];
		if ( ! self::tableExists( $messages ) ) {
			return '';
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT role, content, created_at FROM {$messages} WHERE conversation_id = %d AND role IN ('user','assistant') ORDER BY id ASC", $conversation_id ), ARRAY_A );
		$lines = array();
		foreach ( (array) $rows as $row ) {
			$content = json_decode( (string) $row['content'], true );
			$text    = is_array( $content ) && isset( $content['text'] ) ? (string) $content['text'] : (string) $row['content'];
			$lines[] = '[' . $row['created_at'] . '] ' . $row['role'] . ': ' . $text;
		}
		return implode( "\n", $lines );
	}

	/**
	 * A user's activity log rows.
	 *
	 * @param int $user_id User id.
	 * @return array[]
	 */
	private static function activityOf( int $user_id ): array {
		if ( ! ActivityLog::installed() ) {
			return array();
		}
		$result = ActivityLog::query( array( 'user_id' => $user_id ), 1, 500 );
		return $result['rows'];
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Full table name.
	 * @return bool
	 */
	private static function tableExists( string $table ): bool {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
