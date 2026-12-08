<?php
/**
 * Adapter for a plugin's static conversation store class.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Agent;

defined( 'ABSPATH' ) || exit;

/**
 * Forwards every call to static methods of the same name on a class.
 */
final class StaticStore implements ConversationStore {

	/**
	 * Class with the static methods.
	 *
	 * @var string
	 */
	private $class;

	/**
	 * Constructor.
	 *
	 * @param string $class_name Store class.
	 */
	public function __construct( string $class_name ) {
		$this->class = $class_name;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int    $user_id      Owner.
	 * @param string $provider     Provider slug.
	 * @param string $context_type Context type.
	 * @param int    $context_id   Context id.
	 * @param string $title        Title.
	 * @return int
	 */
	public function createConversation( int $user_id, string $provider, string $context_type, int $context_id, string $title ): int {
		return (int) call_user_func( array( $this->class, 'createConversation' ), $user_id, $provider, $context_type, $context_id, $title );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $conversation_id Id.
	 * @return array|null
	 */
	public function getConversation( int $conversation_id ) {
		$row = call_user_func( array( $this->class, 'getConversation' ), $conversation_id );
		return is_array( $row ) ? $row : null;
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
		return (array) call_user_func( array( $this->class, 'listConversations' ), $user_id, $context_type, $context_id, $limit, $offset );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int   $conversation_id Id.
	 * @param array $fields          Columns.
	 * @return void
	 */
	public function updateConversation( int $conversation_id, array $fields ) {
		call_user_func( array( $this->class, 'updateConversation' ), $conversation_id, $fields );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $conversation_id Id.
	 * @return void
	 */
	public function deleteConversation( int $conversation_id ) {
		call_user_func( array( $this->class, 'deleteConversation' ), $conversation_id );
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
		return (int) call_user_func( array( $this->class, 'appendMessage' ), $conversation_id, $role, $content, $meta );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $conversation_id Id.
	 * @return array
	 */
	public function getMessages( int $conversation_id ): array {
		return (array) call_user_func( array( $this->class, 'getMessages' ), $conversation_id );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array $messages Messages.
	 * @return int
	 */
	public function assistantStepsThisTurn( array $messages ): int {
		return (int) call_user_func( array( $this->class, 'assistantStepsThisTurn' ), $messages );
	}
}
