<?php
/**
 * The copilot conversation the current request is running, if any.
 *
 * Set by the agent loop around a step so tools such as getwpf/load-toolset
 * can change the conversation they were called from.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Agent;

defined( 'ABSPATH' ) || exit;

/**
 * Current conversation.
 */
final class Session {

	/**
	 * Host.
	 *
	 * @var Host|null
	 */
	private static $host = null;

	/**
	 * Conversation id.
	 *
	 * @var int
	 */
	private static $conversation_id = 0;

	/**
	 * Current turn (id of the user message that started it).
	 *
	 * @var string
	 */
	private static $turn = '';

	/**
	 * Run a callback inside a conversation.
	 *
	 * @param Host     $host            Host.
	 * @param int      $conversation_id Conversation.
	 * @param callable $fn              Callback.
	 * @return mixed
	 * @throws \Throwable Whatever the callback throws, after restoring.
	 */
	public static function within( Host $host, int $conversation_id, callable $fn ) {
		$previous              = array( self::$host, self::$conversation_id );
		self::$host            = $host;
		self::$conversation_id = $conversation_id;
		try {
			return $fn();
		} finally {
			list( self::$host, self::$conversation_id ) = $previous;
		}
	}

	/**
	 * Current host, or null outside a copilot step (e.g. MCP).
	 *
	 * @return Host|null
	 */
	public static function host() {
		return self::$host;
	}

	/**
	 * Current conversation id (0 outside a step).
	 *
	 * @return int
	 */
	public static function conversationId(): int {
		return self::$conversation_id;
	}

	/**
	 * Mark the current turn.
	 *
	 * @param string $turn Turn id.
	 * @return void
	 */
	public static function setTurn( string $turn ) {
		self::$turn = $turn;
	}

	/**
	 * Cache key prefix for this turn's read results, or '' outside a turn.
	 *
	 * @return string
	 */
	public static function turnKey(): string {
		if ( ! self::$host || ! self::$conversation_id || '' === self::$turn ) {
			return '';
		}
		return self::$host->source() . ':' . self::$conversation_id . ':' . self::$turn;
	}

	/**
	 * Toolsets loaded in the current conversation.
	 *
	 * @return string[]
	 */
	public static function loadedToolsets(): array {
		if ( ! self::$host || ! self::$conversation_id ) {
			return array();
		}
		$row = self::$host->store()->getConversation( self::$conversation_id );
		if ( $row && array_key_exists( 'toolsets', $row ) ) {
			return is_array( $row['toolsets'] ) ? array_values( $row['toolsets'] ) : array();
		}
		// A plugin still on its own tables (migration pending) has no column.
		$stored = get_transient( self::transientKey() );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Add toolsets to the current conversation.
	 *
	 * @param string[] $ids Toolset ids.
	 * @return string[] Loaded toolsets after the change, or [] outside a step.
	 */
	public static function loadToolsets( array $ids ): array {
		if ( ! self::$host || ! self::$conversation_id ) {
			return array();
		}
		$loaded = array_values( array_unique( array_merge( self::loadedToolsets(), $ids ) ) );
		sort( $loaded );
		$row = self::$host->store()->getConversation( self::$conversation_id );
		if ( $row && array_key_exists( 'toolsets', $row ) ) {
			self::$host->store()->updateConversation( self::$conversation_id, array( 'toolsets' => $loaded ) );
		} else {
			set_transient( self::transientKey(), $loaded, 30 * DAY_IN_SECONDS );
		}
		return $loaded;
	}

	/**
	 * Transient of a conversation's toolsets before migration.
	 *
	 * @return string
	 */
	private static function transientKey(): string {
		return 'getwpf_ai_ts_' . md5( self::$host->source() . ':' . self::$conversation_id );
	}
}
