<?php
/**
 * AnthropicProvider: Claude via the Anthropic Messages API.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Providers;

defined( 'ABSPATH' ) || exit;

/**
 * Anthropic adapter. Streams through the AbstractProvider fallback.
 */
class AnthropicProvider extends AbstractProvider {

	private const API_URL     = 'https://api.anthropic.com/v1/messages';
	private const API_VERSION = '2023-06-01';

	/**
	 * Provider slug.
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'anthropic';
	}

	/**
	 * Run one model turn.
	 *
	 * @param string $system         System prompt.
	 * @param array  $messages       Normalised message list.
	 * @param array  $tools          Normalised tool defs.
	 * @param bool   $force_tool_use Force a tool call instead of a text-only reply.
	 * @return array|\WP_Error
	 */
	public function chat( string $system, array $messages, array $tools, bool $force_tool_use = false ) {
		$body = array(
			'model'      => $this->model,
			'max_tokens' => self::MAX_TOKENS,
			// Stable system prompt first with a cache breakpoint: history grows
			// after it, so repeated loop steps read the prefix from cache.
			'system'     => array(
				array(
					'type'          => 'text',
					'text'          => $system,
					'cache_control' => array( 'type' => 'ephemeral' ),
				),
			),
			'messages'   => $this->buildMessages( $messages ),
		);

		// Extended thinking only supports tool_choice 'auto' (or none): the API
		// rejects a forced choice alongside it. When the call must act, thinking
		// is skipped for that one request.
		if ( $force_tool_use && ! empty( $tools ) ) {
			$body['tool_choice'] = array( 'type' => 'any' );
		} else {
			$body['thinking'] = array( 'type' => 'adaptive' );
		}

		if ( ! empty( $tools ) ) {
			$body['tools'] = array_map(
				static function ( $tool ) {
					return array(
						// Tool names must match ^[a-zA-Z0-9_-]{1,64}$: no slashes.
						'name'         => ToolNames::wire( (string) $tool['name'] ),
						'description'  => $tool['description'],
						'input_schema' => $tool['input_schema'],
					);
				},
				$tools
			);
		}

		$response = $this->postJson( self::API_URL, $this->authHeaders(), $body );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$text       = '';
		$tool_calls = array();
		foreach ( (array) ( $response['content'] ?? array() ) as $block ) {
			if ( 'text' === ( $block['type'] ?? '' ) ) {
				$text .= $block['text'] ?? '';
			} elseif ( 'tool_use' === ( $block['type'] ?? '' ) ) {
				$tool_calls[] = array(
					'id'        => $block['id'] ?? uniqid( 'toolu_' ),
					'name'      => ToolNames::ability( (string) ( $block['name'] ?? '' ) ),
					'arguments' => is_array( $block['input'] ?? null ) ? $block['input'] : array(),
				);
			}
		}

		$stop_map = array(
			'tool_use'   => 'tool_use',
			'max_tokens' => 'max_tokens',
		);

		return array(
			'text'        => $text,
			'tool_calls'  => $tool_calls,
			'stop_reason' => $stop_map[ $response['stop_reason'] ?? '' ] ?? 'end_turn',
			// Full native content (incl. thinking blocks): replayed verbatim on
			// the next request of a tool-use loop.
			'raw'         => $response['content'] ?? array(),
			'usage'       => array(
				'input_tokens'  => (int) ( $response['usage']['input_tokens'] ?? 0 ),
				'output_tokens' => (int) ( $response['usage']['output_tokens'] ?? 0 ),
			),
		);
	}

	/**
	 * Cheap live credential check.
	 *
	 * @return true|\WP_Error
	 */
	public function validateKey() {
		$result = $this->postJson(
			self::API_URL,
			$this->authHeaders(),
			array(
				'model'      => $this->model,
				'max_tokens' => 1,
				'messages'   => array(
					array(
						'role'    => 'user',
						'content' => 'ping',
					),
				),
			)
		);
		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Auth headers.
	 *
	 * @return array
	 */
	private function authHeaders(): array {
		return array(
			'x-api-key'         => $this->api_key,
			'anthropic-version' => self::API_VERSION,
		);
	}

	/**
	 * Convert normalised history into Messages API turns.
	 *
	 * @param array $messages Normalised message list.
	 * @return array
	 */
	private function buildMessages( array $messages ): array {
		$out = array();

		foreach ( $messages as $message ) {
			$role    = $message['role'] ?? '';
			$content = self::content( $message );

			if ( 'user' === $role ) {
				$out[] = array(
					'role'    => 'user',
					'content' => (string) ( $content['text'] ?? '' ),
				);
				continue;
			}

			if ( 'assistant' === $role ) {
				$raw = $this->rawFor( $message );
				if ( is_array( $raw ) && ! empty( $raw ) ) {
					$out[] = array(
						'role'    => 'assistant',
						'content' => $raw,
					);
					continue;
				}
				// Reconstructed fallback (history produced by another provider).
				$blocks = array();
				if ( '' !== (string) ( $content['text'] ?? '' ) ) {
					$blocks[] = array(
						'type' => 'text',
						'text' => (string) $content['text'],
					);
				}
				foreach ( (array) ( $content['tool_calls'] ?? array() ) as $call ) {
					$blocks[] = array(
						'type'  => 'tool_use',
						'id'    => $call['id'],
						'name'  => ToolNames::wire( (string) $call['name'] ),
						'input' => ( is_array( $call['arguments'] ?? null ) && ! empty( $call['arguments'] ) ) ? $call['arguments'] : new \stdClass(),
					);
				}
				if ( ! empty( $blocks ) ) {
					$out[] = array(
						'role'    => 'assistant',
						'content' => $blocks,
					);
				}
				continue;
			}

			if ( 'tool' === $role ) {
				$result_block = array(
					'type'        => 'tool_result',
					'tool_use_id' => (string) ( $content['tool_call_id'] ?? '' ),
					'content'     => (string) ( $content['content'] ?? '' ),
				);
				if ( ! empty( $content['is_error'] ) ) {
					$result_block['is_error'] = true;
				}
				// Consecutive tool results merge into one user turn.
				$last = count( $out ) - 1;
				if ( $last >= 0 && 'user' === $out[ $last ]['role'] && is_array( $out[ $last ]['content'] )
					&& 'tool_result' === ( $out[ $last ]['content'][0]['type'] ?? '' ) ) {
					$out[ $last ]['content'][] = $result_block;
				} else {
					$out[] = array(
						'role'    => 'user',
						'content' => array( $result_block ),
					);
				}
			}
		}

		return self::cacheHistory( $out );
	}

	/**
	 * Second cache breakpoint on the newest user turn, so the history grown
	 * so far is read from cache on the next step of the loop.
	 *
	 * @param array $out Messages.
	 * @return array
	 */
	private static function cacheHistory( array $out ): array {
		$last = count( $out ) - 1;
		if ( $last < 0 || 'user' !== $out[ $last ]['role'] ) {
			return $out;
		}
		if ( is_string( $out[ $last ]['content'] ) ) {
			if ( '' === $out[ $last ]['content'] ) {
				return $out;
			}
			$out[ $last ]['content'] = array(
				array(
					'type' => 'text',
					'text' => $out[ $last ]['content'],
				),
			);
		}
		$block = count( $out[ $last ]['content'] ) - 1;
		if ( $block >= 0 ) {
			$out[ $last ]['content'][ $block ]['cache_control'] = array( 'type' => 'ephemeral' );
		}
		return $out;
	}
}
