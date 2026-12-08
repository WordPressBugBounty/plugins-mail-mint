<?php
/**
 * Shared conversation tables for every copilot.
 *
 *   {prefix}getwpf_ai_conversations  one row per conversation, `source` = plugin
 *   {prefix}getwpf_ai_messages       messages of all conversations
 *
 * A plugin's conversations move here from its own tables in the background
 * (ConversationMigration). Until that finishes for a plugin, the plugin keeps
 * using its own tables; see ready().
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Agent;

defined( 'ABSPATH' ) || exit;

/**
 * Conversation store over the shared tables, scoped to one source.
 */
final class SharedStore implements ConversationStore {

	/**
	 * Schema version.
	 */
	const DB_VERSION = '1';

	/**
	 * Option holding the installed schema version.
	 */
	const DB_VERSION_OPTION = 'getwpf_ai_conversations_db';

	/**
	 * Source (plugin slug).
	 *
	 * @var string
	 */
	private $source;

	/**
	 * Constructor.
	 *
	 * @param string $source Plugin slug.
	 */
	public function __construct( string $source ) {
		$this->source = $source;
	}

	/**
	 * Conversations table.
	 *
	 * @return string
	 */
	public static function conversationsTable(): string {
		global $wpdb;
		return $wpdb->prefix . 'getwpf_ai_conversations';
	}

	/**
	 * Messages table.
	 *
	 * @return string
	 */
	public static function messagesTable(): string {
		global $wpdb;
		return $wpdb->prefix . 'getwpf_ai_messages';
	}

	/**
	 * Create or upgrade the tables.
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
		$charset       = $wpdb->get_charset_collate();
		$conversations = self::conversationsTable();
		$messages      = self::messagesTable();
		dbDelta(
			"CREATE TABLE {$conversations} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				source varchar(32) NOT NULL DEFAULT '',
				title varchar(255) NOT NULL DEFAULT '',
				provider varchar(50) NOT NULL DEFAULT '',
				context_type varchar(50) NOT NULL DEFAULT '',
				context_id bigint(20) unsigned DEFAULT NULL,
				status varchar(30) NOT NULL DEFAULT 'idle',
				pending longtext DEFAULT NULL,
				toolsets text DEFAULT NULL,
				legacy_id bigint(20) unsigned DEFAULT NULL,
				created_at datetime DEFAULT NULL,
				updated_at datetime DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY user_source (user_id, source),
				KEY context (context_type, context_id),
				KEY legacy (source, legacy_id)
			) {$charset};"
		);
		dbDelta(
			"CREATE TABLE {$messages} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				conversation_id bigint(20) unsigned NOT NULL DEFAULT 0,
				role varchar(20) NOT NULL DEFAULT 'user',
				content longtext DEFAULT NULL,
				meta longtext DEFAULT NULL,
				created_at datetime DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY conversation_id (conversation_id)
			) {$charset};"
		);
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
	}

	/**
	 * Whether a source's conversations live in the shared tables.
	 *
	 * @param string $source Plugin slug.
	 * @return bool
	 */
	public static function ready( string $source ): bool {
		return self::DB_VERSION === get_option( self::DB_VERSION_OPTION ) && ConversationMigration::done( $source );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int    $user_id      Owner.
	 * @param string $provider     Provider.
	 * @param string $context_type Context type.
	 * @param int    $context_id   Context id.
	 * @param string $title        Title.
	 * @return int
	 */
	public function createConversation( int $user_id, string $provider, string $context_type, int $context_id, string $title ): int {
		global $wpdb;
		$now = current_time( 'mysql' );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			self::conversationsTable(),
			array(
				'user_id'      => $user_id,
				'source'       => $this->source,
				'title'        => mb_substr( $title, 0, 250 ),
				'provider'     => $provider,
				'context_type' => $context_type,
				'context_id'   => $context_id ? $context_id : null,
				'status'       => 'idle',
				'created_at'   => $now,
				'updated_at'   => $now,
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $conversation_id Id.
	 * @return array|null
	 */
	public function getConversation( int $conversation_id ) {
		global $wpdb;
		$table = self::conversationsTable();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d AND source = %s", $conversation_id, $this->source ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $row ) {
			return null;
		}
		$row['pending']  = ! empty( $row['pending'] ) ? json_decode( $row['pending'], true ) : null;
		$toolsets        = ! empty( $row['toolsets'] ) ? json_decode( $row['toolsets'], true ) : array();
		$row['toolsets'] = is_array( $toolsets ) ? $toolsets : array();
		return $row;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int    $user_id      Owner.
	 * @param string $context_type Filter.
	 * @param int    $context_id   Filter.
	 * @param int    $limit        Page size.
	 * @param int    $offset       Offset.
	 * @return array
	 */
	public function listConversations( int $user_id, string $context_type, int $context_id, int $limit, int $offset ): array {
		global $wpdb;
		$table = self::conversationsTable();
		$where = 'user_id = %d AND source = %s';
		$args  = array( $user_id, $this->source );
		if ( '' !== $context_type ) {
			$where .= ' AND context_type = %s';
			$args[] = $context_type;
		}
		if ( $context_id > 0 ) {
			$where .= ' AND context_id = %d';
			$args[] = $context_id;
		}
		$args[] = max( 1, $limit );
		$args[] = max( 0, $offset );
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT id, title, provider, context_type, context_id, status, created_at, updated_at FROM {$table} WHERE {$where} ORDER BY id DESC LIMIT %d OFFSET %d", $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders built with $args.
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * One user's conversations across several sources, newest first. Each
	 * row carries its `source`.
	 *
	 * @param int      $user_id User id.
	 * @param string[] $sources Plugin slugs.
	 * @param int      $limit   Page size.
	 * @param int      $offset  Offset.
	 * @return array
	 */
	public static function listAcross( int $user_id, array $sources, int $limit, int $offset ): array {
		global $wpdb;
		$sources = array_values( array_filter( array_map( 'strval', $sources ) ) );
		if ( empty( $sources ) ) {
			return array();
		}
		$table = self::conversationsTable();
		$in    = implode( ', ', array_fill( 0, count( $sources ), '%s' ) );
		$args  = array_merge( array( $user_id ), $sources, array( max( 1, $limit ), max( 0, $offset ) ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, source, title, provider, context_type, context_id, status, created_at, updated_at FROM {$table} WHERE user_id = %d AND source IN ({$in}) ORDER BY updated_at DESC, id DESC LIMIT %d OFFSET %d", $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built with $args.
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int   $conversation_id Id.
	 * @param array $fields          Columns.
	 * @return void
	 */
	public function updateConversation( int $conversation_id, array $fields ) {
		global $wpdb;
		$fields = array_intersect_key( $fields, array_flip( array( 'title', 'provider', 'context_type', 'context_id', 'status', 'pending', 'toolsets' ) ) );
		foreach ( array( 'pending', 'toolsets' ) as $json ) {
			if ( array_key_exists( $json, $fields ) && null !== $fields[ $json ] ) {
				$fields[ $json ] = wp_json_encode( $fields[ $json ] );
			}
		}
		$fields['updated_at'] = current_time( 'mysql' );
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::conversationsTable(),
			$fields,
			array(
				'id'     => $conversation_id,
				'source' => $this->source,
			)
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $conversation_id Id.
	 * @return void
	 */
	public function deleteConversation( int $conversation_id ) {
		global $wpdb;
		if ( ! $this->getConversation( $conversation_id ) ) {
			return;
		}
		$wpdb->delete( self::messagesTable(), array( 'conversation_id' => $conversation_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( self::conversationsTable(), array( 'id' => $conversation_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int    $conversation_id Id.
	 * @param string $role            Role.
	 * @param array  $content         Content.
	 * @param array  $meta            Meta.
	 * @return int
	 */
	public function appendMessage( int $conversation_id, string $role, array $content, array $meta = array() ): int {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			self::messagesTable(),
			array(
				'conversation_id' => $conversation_id,
				'role'            => $role,
				'content'         => wp_json_encode( $content ),
				'meta'            => ! empty( $meta ) ? wp_json_encode( $meta ) : null,
				'created_at'      => current_time( 'mysql' ),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $conversation_id Id.
	 * @return array
	 */
	public function getMessages( int $conversation_id ): array {
		global $wpdb;
		$table = self::messagesTable();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, role, content, meta, created_at FROM {$table} WHERE conversation_id = %d ORDER BY id ASC", $conversation_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array $messages Messages.
	 * @return int
	 */
	public function assistantStepsThisTurn( array $messages ): int {
		$steps = 0;
		for ( $i = count( $messages ) - 1; $i >= 0; $i-- ) {
			if ( 'user' === $messages[ $i ]['role'] ) {
				break;
			}
			if ( 'assistant' === $messages[ $i ]['role'] ) {
				++$steps;
			}
		}
		return $steps;
	}
}
