<?php
/**
 * Conversation storage used by the agent loop.
 *
 * Each plugin keeps its own conversation tables until the shared tables
 * land (T3.2); a host hands the loop one of these.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Agent;

defined( 'ABSPATH' ) || exit;

/**
 * Conversation store contract.
 *
 * Conversation rows: id, user_id, provider, context_type, context_id, title,
 * status (idle|awaiting_confirmation), pending (decoded array|null).
 * Message rows: id, conversation_id, role, content (JSON string), meta (JSON
 * string), created_at.
 */
interface ConversationStore {

	/**
	 * Create a conversation.
	 *
	 * @param int    $user_id      Owner.
	 * @param string $provider     Provider slug.
	 * @param string $context_type Context type.
	 * @param int    $context_id   Context id.
	 * @param string $title        Title.
	 * @return int New id, 0 on failure.
	 */
	public function createConversation( int $user_id, string $provider, string $context_type, int $context_id, string $title ): int;

	/**
	 * One conversation.
	 *
	 * @param int $conversation_id Id.
	 * @return array|null
	 */
	public function getConversation( int $conversation_id );

	/**
	 * A user's conversations, newest first.
	 *
	 * @param int    $user_id      Owner.
	 * @param string $context_type Filter ('' = all).
	 * @param int    $context_id   Filter (0 = all).
	 * @param int    $limit        Page size.
	 * @param int    $offset       Offset.
	 * @return array
	 */
	public function listConversations( int $user_id, string $context_type, int $context_id, int $limit, int $offset ): array;

	/**
	 * Update conversation columns (pending is encoded by the store).
	 *
	 * @param int   $conversation_id Id.
	 * @param array $fields          Columns.
	 * @return void
	 */
	public function updateConversation( int $conversation_id, array $fields );

	/**
	 * Delete a conversation and its messages.
	 *
	 * @param int $conversation_id Id.
	 * @return void
	 */
	public function deleteConversation( int $conversation_id );

	/**
	 * Append a message.
	 *
	 * @param int    $conversation_id Id.
	 * @param string $role            user|assistant|tool.
	 * @param array  $content         Normalised content.
	 * @param array  $meta            Meta (provider, raw, usage).
	 * @return int Message id.
	 */
	public function appendMessage( int $conversation_id, string $role, array $content, array $meta = array() ): int;

	/**
	 * Messages in order.
	 *
	 * @param int $conversation_id Id.
	 * @return array
	 */
	public function getMessages( int $conversation_id ): array;

	/**
	 * Assistant messages since the last user message.
	 *
	 * @param array $messages Messages.
	 * @return int
	 */
	public function assistantStepsThisTurn( array $messages ): int;
}
