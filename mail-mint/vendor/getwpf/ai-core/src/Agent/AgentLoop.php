<?php
/**
 * The copilot agent loop, shared by Mail Mint and WPFunnels.
 *
 * Each step() does ONE model request plus its tool batch, then returns; the
 * client calls step() again while the status is 'running'. One model round
 * trip per HTTP request keeps every request inside shared-hosting timeouts.
 *
 * States returned by step():
 *   running              tools ran; call step() again
 *   pending_confirmation a call awaits the user's approval (confirm())
 *   done                 final assistant text produced
 *   rate_limited         provider throttled; wait retry_after and call step()
 *                        again (only for hosts with rateLimitAsState())
 *   error                provider or loop failure (message included)
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Agent;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Audit\ActivityLog;
use GetWPF\AICore\Policy\ConversationGrants;
use GetWPF\AICore\Policy\Taint;

/**
 * Agent loop.
 */
final class AgentLoop {

	/**
	 * Assistant message saved in place of a reply the user stopped.
	 */
	const STOPPED_TEXT = 'Stopped by the user.';

	/**
	 * Upper bound on model calls per user turn.
	 */
	const MAX_STEPS_PER_TURN = 25;

	/**
	 * Run one loop iteration.
	 *
	 * @param Host          $host            Host.
	 * @param int           $conversation_id Conversation.
	 * @param callable|null $on_delta        function( string $chunk ): void. When
	 *                                       given, the model turn streams and
	 *                                       text reaches this as it arrives.
	 *                                       Everything else is the same.
	 * @param int           $user_id         Acting user (0 = current user).
	 * @return array Loop state.
	 */
	public static function step( Host $host, int $conversation_id, $on_delta = null, int $user_id = 0 ): array {
		return Session::within(
			$host,
			$conversation_id,
			static function () use ( $host, $conversation_id, $on_delta, $user_id ) {
				return self::runStep( $host, $conversation_id, $on_delta, $user_id );
			}
		);
	}

	/**
	 * Body of step(), inside the conversation session.
	 *
	 * @param Host          $host            Host.
	 * @param int           $conversation_id Conversation.
	 * @param callable|null $on_delta        Stream callback.
	 * @param int           $user_id         User.
	 * @return array
	 */
	private static function runStep( Host $host, int $conversation_id, $on_delta, int $user_id ): array {
		self::tagConversation( $host, $conversation_id );
		$store        = $host->store();
		$conversation = self::owned( $host, $conversation_id, $user_id );
		if ( ! $conversation ) {
			return self::errorState( $host, 'Conversation not found or access denied.' );
		}
		if ( 'awaiting_confirmation' === ( isset( $conversation['status'] ) ? $conversation['status'] : '' ) ) {
			return array(
				'status'  => 'pending_confirmation',
				'pending' => self::pendingForClient( $host, isset( $conversation['pending'] ) ? $conversation['pending'] : array() ),
			);
		}

		$messages = $store->getMessages( $conversation_id );
		if ( empty( $messages ) ) {
			return self::errorState( $host, 'Conversation has no messages yet.' );
		}
		// A new message from the person starts a new turn: forget what the
		// previous turn read (taint rule).
		$last = end( $messages );
		if ( is_array( $last ) && 'user' === ( isset( $last['role'] ) ? $last['role'] : '' ) ) {
			Taint::clear();
			delete_transient( self::stopKey( $conversation_id ) );
		}

		// Read results are cached for the rest of this turn.
		foreach ( array_reverse( $messages ) as $message ) {
			if ( 'user' === ( isset( $message['role'] ) ? $message['role'] : '' ) ) {
				Session::setTurn( (string) ( isset( $message['id'] ) ? $message['id'] : md5( (string) wp_json_encode( $message ) ) ) );
				break;
			}
		}

		$history = ResultShaper::compact( self::providerHistory( $messages ) );
		if ( empty( $history ) ) {
			return self::errorState( $host, 'Conversation has no messages yet.' );
		}

		$steps_this_turn = $store->assistantStepsThisTurn( $messages );
		if ( $steps_this_turn >= self::MAX_STEPS_PER_TURN ) {
			$note = 'I hit the step limit for this request. Here is where things stand — tell me to continue if you want me to keep going.';
			$store->appendMessage(
				$conversation_id,
				'assistant',
				array(
					'text'       => $note,
					'tool_calls' => array(),
				)
			);
			$store->updateConversation( $conversation_id, array( 'status' => 'idle' ) );
			return $host->decorateState(
				array(
					'status'  => 'done',
					'message' => $note,
				)
			);
		}

		$provider = $host->provider();
		if ( is_wp_error( $provider ) ) {
			return self::errorState( $host, $provider->get_error_message(), (string) $provider->get_error_code(), $conversation_id );
		}

		$tools  = ToolGateway::definitions( $host, $conversation );
		$system = CorePrompt::build( $host, $conversation, ToolGateway::activeToolsets( $host, $conversation ) );
		$force  = $host->forceToolUseOnFirstStep() && 0 === $steps_this_turn && ! empty( $tools );

		$response = null !== $on_delta
			? $provider->chatStream( $system, $history, $tools, $on_delta, $force )
			: $provider->chat( $system, $history, $tools, $force );

		if ( is_wp_error( $response ) ) {
			$data        = $response->get_error_data();
			$retry_after = is_array( $data ) && isset( $data['retry_after'] ) ? $data['retry_after'] : null;
			if ( $host->rateLimitAsState() && 'ai_rate_limited' === $response->get_error_code() ) {
				// Nothing was persisted for this attempt, so the client can
				// wait out the cooldown and run the same turn again.
				return array(
					'status'      => 'rate_limited',
					'message'     => $response->get_error_message(),
					'retry_after' => $retry_after ? (float) $retry_after : 5.0,
				);
			}
			return self::errorState( $host, $response->get_error_message(), (string) $response->get_error_code(), $conversation_id, null === $retry_after ? null : (int) $retry_after );
		}

		if ( self::stopRequested( $conversation_id ) ) {
			// The user pressed Stop while the model was answering: drop the
			// reply and its tool calls; a short note keeps the history in
			// user/assistant turns.
			$store->appendMessage(
				$conversation_id,
				'assistant',
				array(
					'text'       => self::STOPPED_TEXT,
					'tool_calls' => array(),
				),
				array(
					'provider' => $provider->slug(),
					'usage'    => isset( $response['usage'] ) ? $response['usage'] : array(),
					'stopped'  => true,
				)
			);
			$store->updateConversation( $conversation_id, array( 'status' => 'idle' ) );
			return $host->decorateState(
				array(
					'status'    => 'stopped',
					'message'   => self::STOPPED_TEXT,
					'cancelled' => array_values(
						array_filter(
							array_map(
								static function ( $call ) {
									return is_array( $call ) && isset( $call['name'] ) ? (string) $call['name'] : '';
								},
								isset( $response['tool_calls'] ) && is_array( $response['tool_calls'] ) ? $response['tool_calls'] : array()
							)
						)
					),
				)
			);
		}

		$text       = trim( (string) ( isset( $response['text'] ) ? $response['text'] : '' ) );
		$tool_calls = isset( $response['tool_calls'] ) && is_array( $response['tool_calls'] ) ? $response['tool_calls'] : array();
		if ( '' === $text && empty( $tool_calls ) ) {
			$text = $host->emptyReplyText();
		}

		$store->appendMessage(
			$conversation_id,
			'assistant',
			array(
				'text'       => $text,
				'tool_calls' => $tool_calls,
			),
			array(
				'provider' => $provider->slug(),
				'raw'      => isset( $response['raw'] ) ? $response['raw'] : null,
				'usage'    => isset( $response['usage'] ) ? $response['usage'] : array(),
			)
		);

		if ( empty( $tool_calls ) ) {
			$store->updateConversation( $conversation_id, array( 'status' => 'idle' ) );
			return $host->decorateState(
				array(
					'status'  => 'done',
					'message' => $text,
				)
			);
		}

		$executed = array();
		$pending  = array();
		foreach ( $tool_calls as $call ) {
			$call = $host->beforeCall( self::normaliseCall( $call ), $conversation );
			$name = $call['name'];
			$args = $call['arguments'];

			if ( ToolGateway::requiresConfirmation( $host, $name ) ) {
				$pending[] = $call + array(
					'summary' => $host->describeCall( $name, $args ),
					// Structured twin of the summary: the confirmation card
					// renders this so the user never meets raw tool JSON.
					'details' => $host->describeCallDetails( $name, $args ),
					'note'    => Taint::noteFor( $name ),
					'impact'  => Impact::of( $host, $name, $args ),
				);
				continue;
			}

			$result = ToolGateway::execute( $host, $name, $args );
			self::recordResult( $host, $conversation_id, $call, $result );
			$executed[]   = array(
				'tool'     => $name,
				'is_error' => $result['is_error'],
			);
			$conversation = self::bind( $host, $conversation_id, $conversation, $call, $result );
		}

		if ( ! empty( $pending ) ) {
			$store->updateConversation(
				$conversation_id,
				array(
					'status'  => 'awaiting_confirmation',
					'pending' => $pending,
				)
			);
			return $host->decorateState(
				array(
					'status'         => 'pending_confirmation',
					'assistant_text' => $text,
					'executed'       => $executed,
					'pending'        => self::pendingForClient( $host, $pending ),
				)
			);
		}

		$store->updateConversation( $conversation_id, array( 'status' => 'idle' ) );
		return $host->decorateState(
			array(
				'status'         => 'running',
				'assistant_text' => $text,
				'executed'       => $executed,
			)
		);
	}

	/**
	 * Stop the running turn (the Stop button). Calls awaiting approval are
	 * declined; tool calls of a step still thinking are cancelled instead of
	 * run. Finished calls stay finished. The next message from the person
	 * starts a fresh turn.
	 *
	 * @param Host $host            Host.
	 * @param int  $conversation_id Conversation.
	 * @param int  $user_id         Acting user (0 = current user).
	 * @return array{status: string, cancelled: string[]}|array Loop state.
	 */
	public static function stop( Host $host, int $conversation_id, int $user_id = 0 ): array {
		$conversation = self::owned( $host, $conversation_id, $user_id );
		if ( ! $conversation ) {
			return self::errorState( $host, 'Conversation not found or access denied.' );
		}
		set_transient( self::stopKey( $conversation_id ), 1, 10 * MINUTE_IN_SECONDS );
		$cancelled = array();
		if ( 'awaiting_confirmation' === ( isset( $conversation['status'] ) ? $conversation['status'] : '' ) && ! empty( $conversation['pending'] ) ) {
			$state = self::confirm( $host, $conversation_id, false, 'Stopped by the user.', 'once', $user_id );
			foreach ( isset( $state['executed'] ) ? (array) $state['executed'] : array() as $event ) {
				$cancelled[] = isset( $event['tool'] ) ? (string) $event['tool'] : '';
			}
		}
		return $host->decorateState(
			array(
				'status'    => 'stopped',
				'cancelled' => array_values( array_filter( $cancelled ) ),
			)
		);
	}

	/**
	 * Whether Stop was pressed during the current turn.
	 *
	 * @param int $conversation_id Conversation.
	 * @return bool
	 */
	public static function stopRequested( int $conversation_id ): bool {
		return (bool) get_transient( self::stopKey( $conversation_id ) );
	}

	/**
	 * Transient key of the stop flag.
	 *
	 * @param int $conversation_id Conversation.
	 * @return string
	 */
	private static function stopKey( int $conversation_id ): string {
		return 'getwpf_ai_stop_' . $conversation_id;
	}

	/**
	 * Approve or deny the calls awaiting confirmation.
	 *
	 * @param Host   $host            Host.
	 * @param int    $conversation_id Conversation.
	 * @param bool   $approve         Approve.
	 * @param string $deny_reason     Reason, when denied.
	 * @param string $scope           once|conversation|always.
	 * @param int    $user_id         Acting user (0 = current user).
	 * @return array Loop state.
	 */
	public static function confirm( Host $host, int $conversation_id, bool $approve, string $deny_reason = '', string $scope = 'once', int $user_id = 0 ): array {
		return Session::within(
			$host,
			$conversation_id,
			static function () use ( $host, $conversation_id, $approve, $deny_reason, $scope, $user_id ) {
				return self::runConfirm( $host, $conversation_id, $approve, $deny_reason, $scope, $user_id );
			}
		);
	}

	/**
	 * Body of confirm(), inside the conversation session.
	 *
	 * @param Host   $host            Host.
	 * @param int    $conversation_id Conversation.
	 * @param bool   $approve         Approve.
	 * @param string $deny_reason     Reason.
	 * @param string $scope           Scope.
	 * @param int    $user_id         User.
	 * @return array
	 */
	private static function runConfirm( Host $host, int $conversation_id, bool $approve, string $deny_reason, string $scope, int $user_id ): array {
		self::tagConversation( $host, $conversation_id );
		$store        = $host->store();
		$conversation = self::owned( $host, $conversation_id, $user_id );
		if ( ! $conversation ) {
			return self::errorState( $host, 'Conversation not found or access denied.' );
		}
		if ( 'awaiting_confirmation' !== ( isset( $conversation['status'] ) ? $conversation['status'] : '' ) || empty( $conversation['pending'] ) ) {
			return self::errorState( $host, 'Nothing is awaiting confirmation.' );
		}
		$pending = (array) $conversation['pending'];

		// "Allow for this conversation" / "Always allow": applied before the
		// calls run, capped by the floor (never destructive, egress or admin).
		if ( $approve && 'once' !== $scope ) {
			ConversationGrants::applyApproval( array_values( array_diff( array_column( $pending, 'name' ), $host->alwaysConfirm() ) ), $scope );
		}

		$executed = array();
		foreach ( $pending as $call ) {
			$call = self::normaliseCall( $call );
			if ( $approve ) {
				// The user approved: pass the hard-stop token so the ability
				// wrapper runs a destructive call.
				$result = ToolGateway::execute( $host, $call['name'], array_merge( $call['arguments'], array( 'confirm' => true ) ) );
			} else {
				ActivityLog::recordDenied( $call['name'], $call['arguments'] );
				$result = array(
					'content'  => (string) wp_json_encode(
						array(
							'error'   => 'denied_by_user',
							'message' => 'The user declined this action.' . ( '' !== $deny_reason ? ' Reason: ' . $deny_reason : '' ),
						)
					),
					'is_error' => true,
				);
			}
			self::recordResult( $host, $conversation_id, $call, $result, $approve );
			$executed[] = array(
				'tool'     => $call['name'],
				'is_error' => $result['is_error'],
				'approved' => $approve,
			);
			if ( $approve ) {
				$conversation = self::bind( $host, $conversation_id, $conversation, $call, $result );
			}
		}

		$store->updateConversation(
			$conversation_id,
			array(
				'status'  => 'idle',
				'pending' => null,
			)
		);

		return $host->decorateState(
			array(
				'status'   => 'running',
				'executed' => $executed,
			)
		);
	}

	/**
	 * Pending calls as the confirmation card needs them. Public because a
	 * reloaded conversation must render the same card the live turn did.
	 *
	 * @param Host  $host    Host.
	 * @param mixed $pending Stored pending calls.
	 * @return array
	 */
	public static function pendingForClient( Host $host, $pending ): array {
		$always = $host->alwaysConfirm();
		return array_map(
			static function ( $call ) use ( $host, $always ) {
				$call   = is_array( $call ) ? $call : array();
				$name   = isset( $call['name'] ) ? (string) $call['name'] : '';
				$args   = isset( $call['arguments'] ) && is_array( $call['arguments'] ) ? $call['arguments'] : array();
				$impact = array_key_exists( 'impact', $call ) ? $call['impact'] : Impact::of( $host, $name, $args );
				return array(
					// Records or people affected, and the number the user must
					// type to approve (0 = a click is enough).
					'impact'        => $impact,
					'typed_confirm' => Impact::typedConfirm( $impact ),
					'tool'          => $name,
					'summary'       => isset( $call['summary'] ) ? (string) $call['summary'] : $host->describeCall( $name, $args ),
					'arguments'     => $args,
					// Rebuilt when absent so older queued calls still render.
					'details'       => isset( $call['details'] ) && is_array( $call['details'] ) ? $call['details'] : $host->describeCallDetails( $name, $args ),
					// Set when the taint rule sent this call to approval.
					'note'          => isset( $call['note'] ) ? (string) $call['note'] : '',
					// Approval scopes the card may offer. Tools the plugin
					// always confirms can't be allowed for longer.
					// Destructive-annotated tools ask every time, so a grant
					// would do nothing.
					'allow'         => in_array( $name, $always, true ) || ToolGateway::annotatedDestructive( $name )
						? array(
							'conversation' => false,
							'always'       => false,
						)
						: ConversationGrants::options( $name ),
				);
			},
			is_array( $pending ) ? array_values( $pending ) : array()
		);
	}

	/**
	 * The conversation if it exists and belongs to the user.
	 *
	 * @param Host $host            Host.
	 * @param int  $conversation_id Conversation.
	 * @param int  $user_id         User (0 = current user).
	 * @return array|null
	 */
	public static function owned( Host $host, int $conversation_id, int $user_id = 0 ) {
		$user_id      = $user_id ? $user_id : (int) get_current_user_id();
		$conversation = $conversation_id ? $host->store()->getConversation( $conversation_id ) : null;
		if ( ! $conversation || ! $user_id || (int) $conversation['user_id'] !== $user_id ) {
			return null;
		}
		return $conversation;
	}

	/**
	 * Tag activity log rows and the taint rule with the conversation.
	 *
	 * @param Host $host            Host.
	 * @param int  $conversation_id Conversation.
	 * @return void
	 */
	private static function tagConversation( Host $host, int $conversation_id ) {
		$tag = $host->source() . ':' . $conversation_id;
		ActivityLog::setConversation( $tag );
		Taint::setConversation( $tag );
	}

	/**
	 * A call with id, name and arguments always set.
	 *
	 * @param mixed $call Raw call.
	 * @return array
	 */
	private static function normaliseCall( $call ): array {
		$call              = is_array( $call ) ? $call : array();
		$call['id']        = isset( $call['id'] ) && '' !== (string) $call['id'] ? (string) $call['id'] : uniqid( 'call_' );
		$call['name']      = isset( $call['name'] ) ? (string) $call['name'] : '';
		$call['arguments'] = isset( $call['arguments'] ) && is_array( $call['arguments'] ) ? $call['arguments'] : array();
		return $call;
	}

	/**
	 * Store a tool result message.
	 *
	 * @param Host  $host            Host.
	 * @param int   $conversation_id Conversation.
	 * @param array $call            Call.
	 * @param array $result          Result.
	 * @param bool  $ran             Whether the tool ran (preview only then).
	 * @return void
	 */
	private static function recordResult( Host $host, int $conversation_id, array $call, array $result, bool $ran = true ) {
		$content = array(
			'tool_call_id' => $call['id'],
			'name'         => $call['name'],
			'content'      => $result['content'],
			'is_error'     => $result['is_error'],
		);
		$preview = $ran ? $host->preview( $call['name'], $result ) : null;
		if ( null !== $preview ) {
			$content['preview'] = $preview;
		}
		$host->store()->appendMessage( $conversation_id, 'tool', $content );
	}

	/**
	 * Save the context the host binds after a call, and return the updated row.
	 *
	 * @param Host  $host            Host.
	 * @param int   $conversation_id Conversation.
	 * @param array $conversation    Row.
	 * @param array $call            Call.
	 * @param array $result          Result.
	 * @return array
	 */
	private static function bind( Host $host, int $conversation_id, array $conversation, array $call, array $result ): array {
		$changes = empty( $result['is_error'] ) ? $host->afterCall( $call, $result ) : array();
		$changes = array_intersect_key( $changes, array_flip( array( 'context_type', 'context_id' ) ) );
		if ( ! empty( $changes ) ) {
			$host->store()->updateConversation( $conversation_id, $changes );
			$conversation = array_merge( $conversation, $changes );
		}
		return $conversation;
	}

	/**
	 * History as a provider should see it: failed turns (assistant messages
	 * flagged is_error) removed. Replaying one would end the history on an
	 * assistant turn, which Gemini rejects, and pass error text off as the
	 * model's own words.
	 *
	 * @param array $messages Messages.
	 * @return array
	 */
	private static function providerHistory( array $messages ): array {
		return array_values(
			array_filter(
				$messages,
				static function ( $message ) {
					if ( 'assistant' !== ( isset( $message['role'] ) ? $message['role'] : '' ) ) {
						return true;
					}
					$content = isset( $message['content'] ) ? $message['content'] : array();
					if ( is_string( $content ) ) {
						$content = json_decode( $content, true );
					}
					return ! ( is_array( $content ) && ! empty( $content['is_error'] ) );
				}
			)
		);
	}

	/**
	 * Error state. With a conversation id (a turn really failed) and a host
	 * that keeps errors, the failure is also stored so a retry can't hide it.
	 *
	 * @param Host     $host            Host.
	 * @param string   $message         Message.
	 * @param string   $code            Code.
	 * @param int      $conversation_id Conversation (0 = don't store).
	 * @param int|null $retry_after     Seconds.
	 * @return array
	 */
	private static function errorState( Host $host, string $message, string $code = 'ai_error', int $conversation_id = 0, $retry_after = null ): array {
		if ( $conversation_id && $host->persistErrors() ) {
			$host->store()->appendMessage(
				$conversation_id,
				'assistant',
				array(
					'text'       => $message,
					'tool_calls' => array(),
					'is_error'   => true,
				)
			);
		}
		if ( $conversation_id ) {
			$host->store()->updateConversation( $conversation_id, array( 'status' => 'idle' ) );
		}
		return array(
			'status'      => 'error',
			'code'        => '' !== $code ? $code : 'ai_error',
			'message'     => $message,
			'retry_after' => $retry_after,
		);
	}
}
