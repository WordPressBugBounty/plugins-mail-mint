<?php
/**
 * Copilot conversation routes, shared by both plugins.
 *
 *   GET    getwpf/v1/ai/conversations?plugin=          list mine
 *   POST   getwpf/v1/ai/conversations                  start one (+ first message)
 *   GET    getwpf/v1/ai/conversations/{id}?plugin=     history + pending card
 *   PATCH  getwpf/v1/ai/conversations/{id}             rename
 *   DELETE getwpf/v1/ai/conversations/{id}?plugin=     delete
 *   POST   getwpf/v1/ai/conversations/{id}/messages    append a user message
 *   POST   getwpf/v1/ai/conversations/{id}/step        one agent step
 *   POST   getwpf/v1/ai/conversations/{id}/step-stream one agent step as SSE
 *   POST   getwpf/v1/ai/conversations/{id}/confirm     approve/deny pending calls
 *
 * Every route takes `plugin` (mail-mint | wpfunnels): until the shared
 * conversation tables land, each plugin keeps its own conversations, and
 * the response body is shaped the way that plugin's client reads it.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Rest;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Agent\AgentLoop;
use GetWPF\AICore\Agent\Host;
use GetWPF\AICore\Agent\Hosts;
use GetWPF\AICore\Agent\SharedStore;
use GetWPF\AICore\Security\Access;

/**
 * Conversation REST controller.
 */
final class ConversationController {

	/**
	 * Register routes (on rest_api_init).
	 *
	 * @return void
	 */
	public static function register() {
		$can  = array( __CLASS__, 'canUse' );
		$base = '/ai/conversations';
		$item = $base . '/(?P<id>\d+)';
		$args = array(
			'plugin' => array(
				'type'     => 'string',
				'required' => true,
			),
		);

		register_rest_route(
			SettingsController::NAMESPACE_V1,
			$base,
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'listConversations' ),
					'permission_callback' => $can,
					'args'                => $args,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'create' ),
					'permission_callback' => $can,
					'args'                => $args,
				),
			)
		);
		register_rest_route(
			SettingsController::NAMESPACE_V1,
			$item,
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'get' ),
					'permission_callback' => $can,
					'args'                => $args,
				),
				array(
					'methods'             => 'PATCH, PUT, POST',
					'callback'            => array( __CLASS__, 'rename' ),
					'permission_callback' => $can,
					'args'                => $args,
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( __CLASS__, 'delete' ),
					'permission_callback' => $can,
					'args'                => $args,
				),
			)
		);
		foreach ( array(
			'messages'    => 'appendMessage',
			'step'        => 'step',
			'step-stream' => 'stepStream',
			'confirm'     => 'confirm',
			'stop'        => 'stop',
		) as $suffix => $method ) {
			register_rest_route(
				SettingsController::NAMESPACE_V1,
				$item . '/' . $suffix,
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, $method ),
					'permission_callback' => $can,
					'args'                => $args,
				)
			);
		}
	}

	/**
	 * Permission: a known plugin, assistant access (getwpf_ai_use) and the
	 * plugin's own capability.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public static function canUse( $request ) {
		$host = self::host( $request );
		if ( ! $host ) {
			return new \WP_Error( 'getwpf_ai_unknown_plugin', __( 'Unknown plugin.', 'getwpf-ai' ), array( 'status' => 400 ) );
		}
		if ( ! Access::canUse() ) {
			return Access::denied();
		}
		return $host->canAccess( $request );
	}

	/**
	 * GET conversations.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function listConversations( $request ) {
		$host   = self::host( $request );
		$limit  = (int) $request->get_param( 'limit' );
		$limit  = $limit > 0 ? min( 100, $limit ) : 50;
		$offset = max( 0, (int) $request->get_param( 'offset' ) );
		$scope  = sanitize_key( (string) $request->get_param( 'source' ) );
		$shared = self::sharedSources( $host, $request );
		$data   = array( 'sources' => array_values( $shared ) );
		if ( '' !== $scope && $scope !== $host->source() && count( $shared ) > 1 ) {
			$sources = 'all' === $scope ? array_keys( $shared ) : array_intersect( array( $scope ), array_keys( $shared ) );
			$rows    = SharedStore::listAcross( (int) get_current_user_id(), $sources, $limit, $offset );
			foreach ( $rows as $i => $row ) {
				$other               = Hosts::get( (string) $row['source'] );
				$rows[ $i ]['url']   = ( $other && $row['source'] !== $host->source() ) ? $other->conversationUrl( (int) $row['id'] ) : '';
				$rows[ $i ]['own']   = $row['source'] === $host->source();
				$rows[ $i ]['label'] = $other ? $other->label() : (string) $row['source'];
			}
			return $host->respond( array( 'conversations' => $rows ) + $data );
		}
		$rows = $host->store()->listConversations(
			(int) get_current_user_id(),
			sanitize_key( (string) $request->get_param( 'context_type' ) ),
			(int) $request->get_param( 'context_id' ),
			$limit,
			$offset
		);
		return $host->respond( array( 'conversations' => $rows ) + $data );
	}

	/**
	 * Sources this user can see in the shared history: hosts whose
	 * conversations are in the shared tables and whose plugin screen the
	 * user may open. Keyed by slug; always includes the asking host when
	 * it qualifies.
	 *
	 * @param Host             $host    Asking host.
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, array{slug: string, label: string}>
	 */
	private static function sharedSources( Host $host, $request ): array {
		$out = array();
		if ( ! SharedStore::ready( $host->source() ) ) {
			return $out;
		}
		foreach ( Hosts::all() as $slug => $candidate ) {
			if ( ! SharedStore::ready( $slug ) || true !== $candidate->canAccess( $request ) ) {
				continue;
			}
			$out[ $slug ] = array(
				'slug'  => $slug,
				'label' => $candidate->label(),
			);
		}
		return $out;
	}

	/**
	 * POST conversations.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function create( $request ) {
		$host    = self::host( $request );
		$created = $host->prepareCreate( self::params( $request ) );
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		$id = $host->store()->createConversation(
			(int) get_current_user_id(),
			(string) $created['provider'],
			(string) $created['context_type'],
			(int) $created['context_id'],
			(string) $created['title']
		);
		if ( ! $id ) {
			return new \WP_Error( 'create_failed', __( 'Could not create conversation.', 'getwpf-ai' ), array( 'status' => 500 ) );
		}
		if ( '' !== (string) $created['message'] ) {
			$host->store()->appendMessage(
				$id,
				'user',
				array(
					'text'       => (string) $created['message'],
					'tool_calls' => array(),
				)
			);
		}
		$host->onCreated( $id, $created );
		return $host->respond(
			array(
				'conversation_id' => $id,
				'title'           => (string) $created['title'],
				'context_type'    => (string) $created['context_type'],
				'context_id'      => (int) $created['context_id'],
				'status'          => '' !== (string) $created['message'] ? 'running' : 'idle',
			),
			201
		);
	}

	/**
	 * GET conversations/{id}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function get( $request ) {
		$host         = self::host( $request );
		$conversation = self::own( $host, $request );
		if ( is_wp_error( $conversation ) ) {
			return $conversation;
		}
		$pending = AgentLoop::pendingForClient( $host, isset( $conversation['pending'] ) ? $conversation['pending'] : array() );
		return $host->respond( $host->formatConversation( $conversation, $host->store()->getMessages( (int) $conversation['id'] ), $pending ) );
	}

	/**
	 * PATCH conversations/{id}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function rename( $request ) {
		$host         = self::host( $request );
		$conversation = self::own( $host, $request );
		if ( is_wp_error( $conversation ) ) {
			return $conversation;
		}
		$title = mb_substr( trim( sanitize_text_field( (string) $request->get_param( 'title' ) ) ), 0, 250 );
		if ( '' === $title ) {
			return new \WP_Error( 'invalid_title', __( 'Title cannot be empty.', 'getwpf-ai' ), array( 'status' => 400 ) );
		}
		$host->store()->updateConversation( (int) $conversation['id'], array( 'title' => $title ) );
		return $host->respond(
			array(
				'id'    => (int) $conversation['id'],
				'title' => $title,
			)
		);
	}

	/**
	 * DELETE conversations/{id}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function delete( $request ) {
		$host         = self::host( $request );
		$conversation = self::own( $host, $request );
		if ( is_wp_error( $conversation ) ) {
			return $conversation;
		}
		$host->store()->deleteConversation( (int) $conversation['id'] );
		return $host->respond(
			array(
				'id'      => (int) $conversation['id'],
				'deleted' => true,
			)
		);
	}

	/**
	 * POST conversations/{id}/messages. Body: message (or content).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function appendMessage( $request ) {
		$host         = self::host( $request );
		$conversation = self::own( $host, $request );
		if ( is_wp_error( $conversation ) ) {
			return $conversation;
		}
		if ( 'awaiting_confirmation' === ( isset( $conversation['status'] ) ? $conversation['status'] : '' ) ) {
			return new \WP_Error( 'pending_confirmation', __( 'Resolve the pending confirmation first.', 'getwpf-ai' ), array( 'status' => 409 ) );
		}
		$params = self::params( $request );
		$text   = trim( (string) ( isset( $params['message'] ) ? $params['message'] : ( isset( $params['content'] ) ? $params['content'] : '' ) ) );
		if ( '' === $text ) {
			return new \WP_Error( 'empty_message', __( 'Message content cannot be empty.', 'getwpf-ai' ), array( 'status' => 400 ) );
		}
		$message_id = $host->store()->appendMessage(
			(int) $conversation['id'],
			'user',
			array(
				'text'       => $text,
				'tool_calls' => array(),
			)
		);
		return $host->respond(
			array(
				'message_id' => $message_id,
				'status'     => 'running',
			)
		);
	}

	/**
	 * POST conversations/{id}/step.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function step( $request ) {
		$host         = self::host( $request );
		$conversation = self::own( $host, $request );
		if ( is_wp_error( $conversation ) ) {
			return $conversation;
		}
		return $host->respond( AgentLoop::step( $host, (int) $conversation['id'] ) );
	}

	/**
	 * POST conversations/{id}/confirm. Body: approve, deny_reason, scope.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function confirm( $request ) {
		$host         = self::host( $request );
		$conversation = self::own( $host, $request );
		if ( is_wp_error( $conversation ) ) {
			return $conversation;
		}
		$params  = self::params( $request );
		$scope   = isset( $params['scope'] ) ? (string) $params['scope'] : 'once';
		$approve = ! empty( $params['approve'] ) && 'false' !== $params['approve'];
		if ( $approve ) {
			$required = 0;
			foreach ( AgentLoop::pendingForClient( $host, isset( $conversation['pending'] ) ? $conversation['pending'] : array() ) as $call ) {
				$required = max( $required, (int) $call['typed_confirm'] );
			}
			$typed = isset( $params['typed'] ) ? (int) preg_replace( '/\D/', '', (string) $params['typed'] ) : -1;
			if ( $required > 0 && $typed !== $required ) {
				return new \WP_Error(
					'getwpf_ai_typed_confirm',
					/* translators: %s: number of records */
					sprintf( __( 'Type %s to confirm this bulk action.', 'getwpf-ai' ), number_format_i18n( $required ) ),
					array(
						'status'   => 400,
						'required' => $required,
					)
				);
			}
		}
		return $host->respond(
			AgentLoop::confirm(
				$host,
				(int) $conversation['id'],
				$approve,
				sanitize_text_field( (string) ( isset( $params['deny_reason'] ) ? $params['deny_reason'] : '' ) ),
				in_array( $scope, array( 'conversation', 'always' ), true ) ? $scope : 'once'
			)
		);
	}

	/**
	 * POST conversations/{id}/stop: the Stop button.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function stop( $request ) {
		$host         = self::host( $request );
		$conversation = self::own( $host, $request );
		if ( is_wp_error( $conversation ) ) {
			return $conversation;
		}
		return $host->respond( AgentLoop::stop( $host, (int) $conversation['id'] ) );
	}

	/**
	 * POST conversations/{id}/step-stream: step() as server-sent events.
	 *
	 * Events (one terminal event per request):
	 *   delta  {"text":"<chunk>"}
	 *   tool   {"tool":"<ability>","is_error":bool}
	 *   state  <the body step() returns>                       (terminal)
	 *   error  {"message":"...","code":"...","retry_after":n}  (terminal)
	 *
	 * Ownership is checked before any stream byte, so a probe for another
	 * user's conversation gets the ordinary JSON 404.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function stepStream( $request ) {
		$host         = self::host( $request );
		$conversation = self::own( $host, $request );
		if ( is_wp_error( $conversation ) ) {
			return $conversation;
		}

		// This method serves the response itself; core must not also encode
		// it, nor send no-cache headers after the body was flushed.
		add_filter( 'rest_pre_serve_request', '__return_true' );
		add_filter( 'rest_send_nocache_headers', '__return_false' );

		self::openStream();
		$state = AgentLoop::step(
			$host,
			(int) $conversation['id'],
			static function ( $text ) {
				if ( '' !== (string) $text ) {
					self::sendEvent( 'delta', array( 'text' => (string) $text ) );
				}
			}
		);

		foreach ( isset( $state['executed'] ) ? (array) $state['executed'] : array() as $event ) {
			self::sendEvent(
				'tool',
				array(
					'tool'     => isset( $event['tool'] ) ? (string) $event['tool'] : '',
					'is_error' => ! empty( $event['is_error'] ),
				)
			);
		}
		if ( 'error' === ( isset( $state['status'] ) ? $state['status'] : '' ) ) {
			self::sendEvent(
				'error',
				array(
					'message'     => isset( $state['message'] ) ? (string) $state['message'] : '',
					'code'        => isset( $state['code'] ) ? (string) $state['code'] : 'ai_error',
					'retry_after' => isset( $state['retry_after'] ) ? $state['retry_after'] : 0,
				)
			);
		} else {
			self::sendEvent( 'state', $state );
		}

		return class_exists( '\\WP_REST_Response' ) ? new \WP_REST_Response( null, 200 ) : null;
	}

	/**
	 * Host named by the `plugin` param.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return Host|null
	 */
	private static function host( $request ) {
		return Hosts::get( sanitize_key( (string) $request->get_param( 'plugin' ) ) );
	}

	/**
	 * The current user's conversation named by {id}.
	 *
	 * @param Host             $host    Host.
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	private static function own( Host $host, $request ) {
		$conversation = AgentLoop::owned( $host, (int) $request->get_param( 'id' ) );
		return $conversation ? $conversation : new \WP_Error( 'not_found', __( 'Conversation not found.', 'getwpf-ai' ), array( 'status' => 404 ) );
	}

	/**
	 * JSON body merged over query/body params.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array
	 */
	private static function params( $request ): array {
		$params = method_exists( $request, 'get_params' ) ? (array) $request->get_params() : array();
		$json   = method_exists( $request, 'get_json_params' ) ? $request->get_json_params() : null;
		return is_array( $json ) ? array_merge( $params, $json ) : $params;
	}

	/**
	 * Switch the response to raw SSE: headers, unwound output buffers,
	 * immediate flushing, abort safety.
	 *
	 * @return void
	 */
	private static function openStream() {
		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'Content-Type: text/event-stream; charset=utf-8' );
			header( 'Cache-Control: no-cache, no-store, must-revalidate' );
			header( 'Connection: keep-alive' );
			// Defeats nginx proxy buffering.
			header( 'X-Accel-Buffering: no' );
		}
		while ( ob_get_level() > 0 ) {
			if ( ! @ob_end_flush() ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				break;
			}
		}
		ob_implicit_flush( true );
		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		flush();
	}

	/**
	 * Write one SSE event and flush.
	 *
	 * @param string $event Event name.
	 * @param array  $data  Payload.
	 * @return void
	 */
	private static function sendEvent( string $event, array $data ) {
		if ( connection_aborted() ) {
			return;
		}
		$json = wp_json_encode( $data );
		echo 'event: ' . $event . "\n" . 'data: ' . ( false === $json ? '{}' : $json ) . "\n\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SSE frame of JSON.
		flush();
	}
}
