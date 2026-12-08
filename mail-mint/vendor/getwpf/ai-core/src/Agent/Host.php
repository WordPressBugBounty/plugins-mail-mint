<?php
/**
 * A plugin's copilot, as the shared agent loop sees it.
 *
 * Mail Mint and WPFunnels each register one host. The loop, the tool gateway
 * and the getwpf/v1/ai/conversations routes are shared; what differs per
 * plugin (its tools, prompt, conversation store, confirmation wording,
 * previews, response envelope) comes from here.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Agent;

defined( 'ABSPATH' ) || exit;

/**
 * Per-plugin adapter.
 */
abstract class Host {

	/**
	 * Plugin slug: mail-mint | wpfunnels. Also the `plugin` REST param.
	 *
	 * @return string
	 */
	abstract public function source(): string;

	/**
	 * Ability name prefixes this copilot may call, e.g. [ 'mail-mint/' ].
	 *
	 * @return string[]
	 */
	abstract public function toolPrefixes(): array;

	/**
	 * Provider for this plugin's assistant.
	 *
	 * @return \GetWPF\AICore\Providers\ProviderInterface|\WP_Error
	 */
	abstract public function provider();

	/**
	 * The host's own, mostly stable prompt (identity, plugin rules). ai-core
	 * adds the shared rules, toolset playbooks and the date around it.
	 *
	 * @param array $conversation Conversation row.
	 * @return string
	 */
	abstract public function systemPrompt( array $conversation ): string;

	/**
	 * Changing part of the prompt (live site data, the page the user is on),
	 * sent after the playbooks. Default none.
	 *
	 * @param array $conversation Conversation row.
	 * @return string
	 */
	public function contextPrompt( array $conversation ): string {
		unset( $conversation );
		return '';
	}

	/**
	 * Conversation store.
	 *
	 * @return ConversationStore
	 */
	abstract public function store(): ConversationStore;

	/**
	 * Plugin-level REST permission (on top of getwpf_ai_use).
	 *
	 * @param mixed $request REST request.
	 * @return true|\WP_Error
	 */
	public function canAccess( $request ) {
		unset( $request );
		return true;
	}

	/**
	 * Tools that always need approval, whatever the policy says.
	 *
	 * @return string[]
	 */
	public function alwaysConfirm(): array {
		return array();
	}

	/**
	 * One-line summary of a call for the confirmation card.
	 *
	 * @param string $name      Tool.
	 * @param array  $arguments Arguments.
	 * @return string
	 */
	public function describeCall( string $name, array $arguments ): string {
		unset( $arguments );
		$short = substr( $name, (int) strpos( $name, '/' ) + 1 );
		return ucfirst( str_replace( '-', ' ', $short ) );
	}

	/**
	 * Structured confirmation card details.
	 *
	 * @param string $name      Tool.
	 * @param array  $arguments Arguments.
	 * @return array
	 */
	public function describeCallDetails( string $name, array $arguments ): array {
		return array(
			'title'  => $this->describeCall( $name, $arguments ),
			'fields' => array(),
		);
	}

	/**
	 * Adjust a call before it runs or is queued (e.g. bind the conversation's
	 * campaign when the model left the id out).
	 *
	 * @param array $call         {id, name, arguments}.
	 * @param array $conversation Conversation row (current context).
	 * @return array The call.
	 */
	public function beforeCall( array $call, array $conversation ): array {
		unset( $conversation );
		return $call;
	}

	/**
	 * After a call ran. Return changed conversation columns (context_type,
	 * context_id) to bind the conversation to what the call built; the loop
	 * saves them.
	 *
	 * @param array $call   {id, name, arguments}.
	 * @param array $result {content, is_error}.
	 * @return array Columns to update, empty for none.
	 */
	public function afterCall( array $call, array $result ): array {
		unset( $call, $result );
		return array();
	}

	/**
	 * Inline preview stored on the tool message, or null.
	 *
	 * @param string $name   Tool.
	 * @param array  $result {content, is_error}.
	 * @return array|null
	 */
	public function preview( string $name, array $result ) {
		unset( $name, $result );
		return null;
	}

	/**
	 * Add UI decoration (progress bar) to a loop state.
	 *
	 * @param array $state Loop state.
	 * @return array
	 */
	public function decorateState( array $state ): array {
		return $state;
	}

	/**
	 * Force a tool call on the first model call of a turn.
	 *
	 * @return bool
	 */
	public function forceToolUseOnFirstStep(): bool {
		return false;
	}

	/**
	 * Keep failed turns in the thread as assistant messages flagged is_error.
	 *
	 * @return bool
	 */
	public function persistErrors(): bool {
		return true;
	}

	/**
	 * Report a provider rate limit as status rate_limited (client waits and
	 * retries the same turn) instead of an error.
	 *
	 * @return bool
	 */
	public function rateLimitAsState(): bool {
		return false;
	}

	/**
	 * Text used when the model returns neither text nor tool calls.
	 *
	 * @return string
	 */
	public function emptyReplyText(): string {
		return __( "I couldn't generate a response for this prompt. Please try asking again or rephrasing your prompt.", 'getwpf-ai' );
	}

	/**
	 * Tool list when the Abilities API is missing, or null for none.
	 *
	 * @return array|null
	 */
	public function fallbackTools() {
		return null;
	}

	/**
	 * Run a tool when the Abilities API is missing. Return null when unknown.
	 *
	 * @param string $name      Tool.
	 * @param array  $arguments Arguments.
	 * @return mixed|null Result, WP_Error, or null for an unknown tool.
	 */
	public function fallbackExecute( string $name, array $arguments ) {
		unset( $name, $arguments );
		return null;
	}

	/**
	 * Fired after a tool ran (the plugin's legacy action).
	 *
	 * @param string $name      Tool.
	 * @param array  $arguments Arguments (redacted).
	 * @param mixed  $result    Result (redacted).
	 * @return void
	 */
	public function onToolExecuted( string $name, array $arguments, $result ) {
		unset( $name, $arguments, $result );
	}

	/**
	 * Fired when a tool failed or was refused (the plugin's legacy action).
	 *
	 * @param string $name Tool.
	 * @param string $code Error code.
	 * @return void
	 */
	public function onToolFailed( string $name, string $code ) {
		unset( $name, $code );
	}

	/**
	 * Validate a create request and return what to store.
	 *
	 * @param array $params Request params.
	 * @return array|\WP_Error {message, context_type, context_id, title, provider}
	 */
	public function prepareCreate( array $params ) {
		$message = trim( (string) ( isset( $params['message'] ) ? $params['message'] : '' ) );
		$title   = trim( (string) ( isset( $params['title'] ) ? $params['title'] : '' ) );
		return array(
			'message'      => $message,
			'context_type' => sanitize_key( (string) ( isset( $params['context_type'] ) ? $params['context_type'] : 'dashboard' ) ),
			'context_id'   => (int) ( isset( $params['context_id'] ) ? $params['context_id'] : 0 ),
			'title'        => '' !== $title ? $title : ( '' !== $message ? mb_substr( $message, 0, 120 ) : __( 'New conversation', 'getwpf-ai' ) ),
			'provider'     => '',
		);
	}

	/**
	 * After a conversation was created.
	 *
	 * @param int   $conversation_id Id.
	 * @param array $created         What prepareCreate() returned.
	 * @return void
	 */
	public function onCreated( int $conversation_id, array $created ) {
		unset( $conversation_id, $created );
	}

	/**
	 * Response body for GET conversations/{id}.
	 *
	 * @param array $conversation Conversation row.
	 * @param array $messages     Message rows.
	 * @param array $pending      Client-shaped pending calls.
	 * @return array
	 */
	public function formatConversation( array $conversation, array $messages, array $pending ): array {
		return array(
			'conversation' => $conversation,
			'messages'     => $messages,
			'pending'      => $pending,
		);
	}

	/**
	 * Wrap a response body the way this plugin's client expects.
	 *
	 * @param array $data   Body.
	 * @param int   $status HTTP status.
	 * @return \WP_REST_Response|array
	 */
	public function respond( array $data, int $status = 200 ) {
		$data = array( 'success' => true ) + $data;
		return class_exists( '\\WP_REST_Response' ) ? new \WP_REST_Response( $data, $status ) : $data;
	}

	/**
	 * How many records or people a call affects, for the confirmation card.
	 * Null = let ai-core count list arguments.
	 *
	 * @param string $name      Tool.
	 * @param array  $arguments Arguments.
	 * @return array{count: int, label: string}|null
	 */
	public function impact( string $name, array $arguments ) {
		unset( $name, $arguments );
		return null;
	}

	/**
	 * Name shown on this plugin's conversations in the shared history.
	 *
	 * @return string
	 */
	public function label(): string {
		return $this->source();
	}

	/**
	 * Admin URL that opens one of this plugin's conversations. The other
	 * plugin's history links here, since only this plugin's screen can
	 * continue the thread. '' = not linkable.
	 *
	 * @param int $conversation_id Id.
	 * @return string
	 */
	public function conversationUrl( int $conversation_id ): string {
		unset( $conversation_id );
		return '';
	}
}
