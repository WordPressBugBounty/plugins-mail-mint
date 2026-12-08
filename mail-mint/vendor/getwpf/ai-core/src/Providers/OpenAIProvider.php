<?php
/**
 * OpenAIProvider: GPT via the OpenAI Chat Completions API.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Providers;

defined( 'ABSPATH' ) || exit;

/**
 * OpenAI adapter with real SSE streaming and image generation.
 */
class OpenAIProvider extends AbstractProvider {

	private const API_BASE = 'https://api.openai.com/v1';

	/**
	 * Provider slug.
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'openai';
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
		$response = $this->postJson(
			self::API_BASE . '/chat/completions',
			$this->authHeaders(),
			$this->buildRequestBody( $system, $messages, $tools, $force_tool_use )
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$choice  = $response['choices'][0] ?? array();
		$message = $choice['message'] ?? array();

		$tool_calls = array();
		foreach ( (array) ( $message['tool_calls'] ?? array() ) as $call ) {
			$arguments    = json_decode( (string) ( $call['function']['arguments'] ?? '{}' ), true );
			$tool_calls[] = array(
				'id'        => $call['id'] ?? uniqid( 'call_' ),
				'name'      => ToolNames::ability( (string) ( $call['function']['name'] ?? '' ) ),
				'arguments' => is_array( $arguments ) ? $arguments : array(),
			);
		}

		return array(
			'text'        => (string) ( $message['content'] ?? '' ),
			'tool_calls'  => $tool_calls,
			'stop_reason' => self::stopReason( (string) ( $choice['finish_reason'] ?? 'stop' ) ),
			'raw'         => $message,
			'usage'       => array(
				'input_tokens'  => (int) ( $response['usage']['prompt_tokens'] ?? 0 ),
				'output_tokens' => (int) ( $response['usage']['completion_tokens'] ?? 0 ),
			),
		);
	}

	/**
	 * Real streaming via the Chat Completions `stream: true` SSE format: a
	 * sequence of `data: {...}` frames, each with a `choices[0].delta` carrying
	 * incremental text and/or incremental tool-call fragments (arguments are a
	 * partial JSON string concatenated per `index`), ended by `data: [DONE]`.
	 * With `stream_options.include_usage` the final accounting arrives in a
	 * frame whose `choices` is empty.
	 *
	 * @param string   $system         System prompt.
	 * @param array    $messages       Normalised message list.
	 * @param array    $tools          Normalised tool defs.
	 * @param callable $on_delta       function( string $text_chunk ): void.
	 * @param bool     $force_tool_use Force a tool call.
	 * @return array|\WP_Error
	 */
	public function chatStream( string $system, array $messages, array $tools, callable $on_delta, bool $force_tool_use = false ) {
		if ( ! function_exists( 'curl_init' ) ) {
			return parent::chatStream( $system, $messages, $tools, $on_delta, $force_tool_use );
		}

		$body                   = $this->buildRequestBody( $system, $messages, $tools, $force_tool_use );
		$body['stream']         = true;
		$body['stream_options'] = array( 'include_usage' => true );

		$sse_buffer = '';
		$content    = '';
		$calls      = array(); // Index => id, name, arguments (a JSON string being accumulated).
		$finish     = 'stop';
		$usage      = array(
			'input_tokens'  => 0,
			'output_tokens' => 0,
		);

		$on_chunk = function ( string $data ) use ( &$sse_buffer, &$content, &$calls, &$finish, &$usage, $on_delta ) {
			foreach ( self::extractSseDataLines( $sse_buffer, $data ) as $payload ) {
				if ( '' === $payload || '[DONE]' === $payload ) {
					continue;
				}
				$decoded = json_decode( $payload, true );
				if ( ! is_array( $decoded ) ) {
					continue; // Malformed or split frame: skip, keep the stream alive.
				}

				$choice = $decoded['choices'][0] ?? null;
				if ( is_array( $choice ) ) {
					$delta = (array) ( $choice['delta'] ?? array() );
					if ( isset( $delta['content'] ) && '' !== (string) $delta['content'] ) {
						$content .= (string) $delta['content'];
						$on_delta( (string) $delta['content'] );
					}
					foreach ( (array) ( $delta['tool_calls'] ?? array() ) as $tc ) {
						$index = (int) ( $tc['index'] ?? 0 );
						if ( ! isset( $calls[ $index ] ) ) {
							$calls[ $index ] = array(
								'id'        => '',
								'name'      => '',
								'arguments' => '',
							);
						}
						if ( ! empty( $tc['id'] ) ) {
							$calls[ $index ]['id'] = (string) $tc['id'];
						}
						if ( isset( $tc['function']['name'] ) ) {
							$calls[ $index ]['name'] .= (string) $tc['function']['name'];
						}
						if ( isset( $tc['function']['arguments'] ) ) {
							$calls[ $index ]['arguments'] .= (string) $tc['function']['arguments'];
						}
					}
					if ( ! empty( $choice['finish_reason'] ) ) {
						$finish = (string) $choice['finish_reason'];
					}
				}
				if ( isset( $decoded['usage'] ) && is_array( $decoded['usage'] ) ) {
					$usage = array(
						'input_tokens'  => (int) ( $decoded['usage']['prompt_tokens'] ?? 0 ),
						'output_tokens' => (int) ( $decoded['usage']['completion_tokens'] ?? 0 ),
					);
				}
			}
		};

		$result = $this->postJsonStreamed( self::API_BASE . '/chat/completions', $this->authHeaders(), $body, $on_chunk );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( $result['code'] < 200 || $result['code'] >= 300 ) {
			return $this->decodeStatusAndBody( $result['code'], $result['body'], $result['retry_header'] );
		}

		$tool_calls = array();
		foreach ( $calls as $tc ) {
			$arguments    = json_decode( '' !== $tc['arguments'] ? $tc['arguments'] : '{}', true );
			$tool_calls[] = array(
				'id'        => '' !== $tc['id'] ? $tc['id'] : uniqid( 'call_' ),
				'name'      => ToolNames::ability( $tc['name'] ),
				'arguments' => is_array( $arguments ) ? $arguments : array(),
			);
		}

		// Reassemble the same OpenAI "message" object chat() stores in `raw`
		// (wire-format names, JSON-string arguments) so a streamed turn replays
		// exactly like a non-streamed one.
		$raw_message = array(
			'role'    => 'assistant',
			'content' => '' !== $content ? $content : null,
		);
		if ( ! empty( $calls ) ) {
			$raw_message['tool_calls'] = array_values(
				array_map(
					static function ( $tc ) {
						return array(
							'id'       => '' !== $tc['id'] ? $tc['id'] : uniqid( 'call_' ),
							'type'     => 'function',
							'function' => array(
								'name'      => $tc['name'],
								'arguments' => '' !== $tc['arguments'] ? $tc['arguments'] : '{}',
							),
						);
					},
					$calls
				)
			);
		}

		return array(
			'text'        => $content,
			'tool_calls'  => $tool_calls,
			'stop_reason' => self::stopReason( $finish ),
			'raw'         => $raw_message,
			'usage'       => $usage,
		);
	}

	/**
	 * Cheap live credential check.
	 *
	 * @return true|\WP_Error
	 */
	public function validateKey() {
		$result = $this->getJson( self::API_BASE . '/models', $this->authHeaders() );
		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Generate an image via the Images API, base64-encoded so the caller can
	 * write it straight to disk with no second (URL-fetch) network hop.
	 *
	 * @param string $prompt Image description.
	 * @param string $size   One of '1024x1024', '1792x1024', '1024x1792'.
	 * @return array|\WP_Error Response with a 'data' array of {b64_json}.
	 */
	public function generateImage( string $prompt, string $size = '1024x1024' ) {
		return $this->postJson(
			self::API_BASE . '/images/generations',
			$this->authHeaders(),
			array(
				'model'           => 'dall-e-3',
				'prompt'          => $prompt,
				'n'               => 1,
				'size'            => $size,
				'response_format' => 'b64_json',
			)
		);
	}

	/**
	 * Auth headers.
	 *
	 * @return array
	 */
	private function authHeaders(): array {
		return array( 'Authorization' => 'Bearer ' . $this->api_key );
	}

	/**
	 * Map a finish_reason to the normalised stop reason.
	 *
	 * @param string $finish OpenAI finish_reason.
	 * @return string
	 */
	private static function stopReason( string $finish ): string {
		$stop_map = array(
			'tool_calls' => 'tool_use',
			'length'     => 'max_tokens',
		);
		return $stop_map[ $finish ] ?? 'end_turn';
	}

	/**
	 * Shared request body for chat() and chatStream().
	 *
	 * @param string $system         System prompt.
	 * @param array  $messages       Normalised message list.
	 * @param array  $tools          Normalised tool defs.
	 * @param bool   $force_tool_use Use tool_choice 'required'.
	 * @return array
	 */
	private function buildRequestBody( string $system, array $messages, array $tools, bool $force_tool_use ): array {
		$body = array(
			'model'                 => $this->model,
			'max_completion_tokens' => self::MAX_TOKENS,
			'messages'              => array_merge(
				array(
					array(
						'role'    => 'system',
						'content' => $system,
					),
				),
				$this->buildMessages( $messages )
			),
		);

		if ( ! empty( $tools ) ) {
			$body['tools']       = array_map(
				static function ( $tool ) {
					return array(
						'type'     => 'function',
						'function' => array(
							'name'        => ToolNames::wire( (string) $tool['name'] ),
							'description' => $tool['description'],
							'parameters'  => $tool['input_schema'],
						),
					);
				},
				$tools
			);
			$body['tool_choice'] = $force_tool_use ? 'required' : 'auto';
		}

		return $body;
	}

	/**
	 * Convert normalised history into Chat Completions messages.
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
					$out[] = array_merge( array( 'role' => 'assistant' ), $raw );
					continue;
				}
				$assistant = array(
					'role'    => 'assistant',
					'content' => (string) ( $content['text'] ?? '' ),
				);
				$calls     = array();
				foreach ( (array) ( $content['tool_calls'] ?? array() ) as $call ) {
					$calls[] = array(
						'id'       => $call['id'] ?? uniqid( 'call_' ),
						'type'     => 'function',
						'function' => array(
							'name'      => ToolNames::wire( (string) ( $call['name'] ?? '' ) ),
							'arguments' => wp_json_encode( is_array( $call['arguments'] ?? null ) ? $call['arguments'] : array() ),
						),
					);
				}
				if ( ! empty( $calls ) ) {
					$assistant['tool_calls'] = $calls;
				}
				$out[] = $assistant;
				continue;
			}

			if ( 'tool' === $role ) {
				$out[] = array(
					'role'         => 'tool',
					'tool_call_id' => (string) ( $content['tool_call_id'] ?? '' ),
					'content'      => (string) ( $content['content'] ?? '' ),
				);
			}
		}

		return $out;
	}
}
