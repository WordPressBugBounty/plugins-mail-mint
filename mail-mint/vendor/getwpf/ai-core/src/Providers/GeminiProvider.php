<?php
/**
 * GeminiProvider: Gemini via the Google Generative Language API.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Providers;

defined( 'ABSPATH' ) || exit;

/**
 * Gemini adapter with real SSE streaming.
 */
class GeminiProvider extends AbstractProvider {

	private const API_BASE = 'https://generativelanguage.googleapis.com/v1beta';

	/**
	 * Provider slug.
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'gemini';
	}

	/**
	 * Run one model turn.
	 *
	 * @param string $system         System prompt.
	 * @param array  $messages       Normalised message list.
	 * @param array  $tools          Normalised tool defs.
	 * @param bool   $force_tool_use Force a function call instead of a text-only reply.
	 * @return array|\WP_Error
	 */
	public function chat( string $system, array $messages, array $tools, bool $force_tool_use = false ) {
		$response = $this->postJson(
			self::API_BASE . '/models/' . rawurlencode( $this->model ) . ':generateContent',
			array( 'x-goog-api-key' => $this->api_key ),
			$this->buildRequestBody( $system, $messages, $tools, $force_tool_use )
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$candidate = $response['candidates'][0] ?? array();
		$parts     = (array) ( $candidate['content']['parts'] ?? array() );

		$text       = '';
		$tool_calls = array();
		foreach ( $parts as $part ) {
			if ( isset( $part['text'] ) ) {
				$text .= $part['text'];
			}
			if ( isset( $part['functionCall'] ) ) {
				$tool_calls[] = self::toolCall( $part );
			}
		}

		return array(
			'text'        => $text,
			'tool_calls'  => $tool_calls,
			'stop_reason' => self::stopReason( $tool_calls, (string) ( $candidate['finishReason'] ?? 'STOP' ) ),
			'raw'         => $candidate['content'] ?? array(),
			'usage'       => array(
				'input_tokens'  => (int) ( $response['usageMetadata']['promptTokenCount'] ?? 0 ),
				'output_tokens' => (int) ( $response['usageMetadata']['candidatesTokenCount'] ?? 0 ),
			),
		);
	}

	/**
	 * Real streaming: `:streamGenerateContent?alt=sse` emits `data: {...}`
	 * frames, each a PARTIAL GenerateContentResponse, so every `parts[].text`
	 * is an incremental fragment handed to $on_delta as it arrives.
	 * functionCall parts (typically on the final frame) are accumulated but
	 * never sent to $on_delta, which carries assistant text only.
	 *
	 * @param string   $system         System prompt.
	 * @param array    $messages       Normalised message list.
	 * @param array    $tools          Normalised tool defs.
	 * @param callable $on_delta       function( string $text_chunk ): void.
	 * @param bool     $force_tool_use Force a function call.
	 * @return array|\WP_Error
	 */
	public function chatStream( string $system, array $messages, array $tools, callable $on_delta, bool $force_tool_use = false ) {
		if ( ! function_exists( 'curl_init' ) ) {
			return parent::chatStream( $system, $messages, $tools, $on_delta, $force_tool_use );
		}

		$url  = self::API_BASE . '/models/' . rawurlencode( $this->model ) . ':streamGenerateContent?alt=sse';
		$body = $this->buildRequestBody( $system, $messages, $tools, $force_tool_use );

		$raw_parts  = array();
		$sse_buffer = '';
		$text       = '';
		$tool_calls = array();
		$finish     = 'STOP';
		$usage      = array(
			'input_tokens'  => 0,
			'output_tokens' => 0,
		);

		$on_chunk = function ( string $data ) use ( &$sse_buffer, &$text, &$tool_calls, &$raw_parts, &$finish, &$usage, $on_delta ) {
			foreach ( self::extractSseDataLines( $sse_buffer, $data ) as $payload ) {
				if ( '' === $payload ) {
					continue;
				}
				$decoded = json_decode( $payload, true );
				if ( ! is_array( $decoded ) ) {
					continue; // A frame split oddly across writes: drop it, keep the stream alive.
				}

				$candidate = $decoded['candidates'][0] ?? array();
				foreach ( (array) ( $candidate['content']['parts'] ?? array() ) as $part ) {
					if ( isset( $part['text'] ) && '' !== $part['text'] ) {
						$text .= $part['text'];
						$on_delta( (string) $part['text'] );
					}
					if ( isset( $part['functionCall'] ) ) {
						$tool_calls[] = self::toolCall( $part );
						$raw_parts[]  = $part;
					}
				}
				if ( isset( $candidate['finishReason'] ) ) {
					$finish = (string) $candidate['finishReason'];
				}
				if ( isset( $decoded['usageMetadata'] ) ) {
					// Cumulative usage on later frames: last one wins.
					$usage = array(
						'input_tokens'  => (int) ( $decoded['usageMetadata']['promptTokenCount'] ?? $usage['input_tokens'] ),
						'output_tokens' => (int) ( $decoded['usageMetadata']['candidatesTokenCount'] ?? $usage['output_tokens'] ),
					);
				}
			}
		};

		$result = $this->postJsonStreamed( $url, array( 'x-goog-api-key' => $this->api_key ), $body, $on_chunk );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( $result['code'] < 200 || $result['code'] >= 300 ) {
			// Error responses are not streamed: the body is the plain JSON error.
			return $this->decodeStatusAndBody( $result['code'], $result['body'], $result['retry_header'] );
		}

		// Reassemble the same { role: 'model', parts: [...] } shape chat()
		// stores in `raw` (one merged text part, then each function call).
		$parts = array();
		if ( '' !== $text ) {
			$parts[] = array( 'text' => $text );
		}
		if ( ! empty( $raw_parts ) ) {
			foreach ( $raw_parts as $raw_part ) {
				$parts[] = $raw_part;
			}
		} else {
			foreach ( $tool_calls as $call ) {
				$parts[] = array(
					'functionCall' => array(
						'name' => ToolNames::wire( $call['name'] ),
						'args' => self::toArgsObject( $call['arguments'] ),
					),
				);
			}
		}

		return array(
			'text'        => $text,
			'tool_calls'  => $tool_calls,
			'stop_reason' => self::stopReason( $tool_calls, $finish ),
			'raw'         => array(
				'role'  => 'model',
				'parts' => $parts,
			),
			'usage'       => $usage,
		);
	}

	/**
	 * Cheap live credential check.
	 *
	 * @return true|\WP_Error
	 */
	public function validateKey() {
		$result = $this->getJson(
			self::API_BASE . '/models?pageSize=1',
			array( 'x-goog-api-key' => $this->api_key )
		);
		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Normalised tool call from a functionCall part. Gemini has no call ids:
	 * mint one for the loop.
	 *
	 * @param array $part Response part holding a functionCall.
	 * @return array
	 */
	private static function toolCall( array $part ): array {
		return array(
			'id'        => uniqid( 'gcall_' ),
			'name'      => ToolNames::ability( (string) ( $part['functionCall']['name'] ?? '' ) ),
			'arguments' => is_array( $part['functionCall']['args'] ?? null ) ? $part['functionCall']['args'] : array(),
		);
	}

	/**
	 * Normalised stop reason.
	 *
	 * @param array  $tool_calls Normalised tool calls of the turn.
	 * @param string $finish     Gemini finishReason.
	 * @return string
	 */
	private static function stopReason( array $tool_calls, string $finish ): string {
		if ( ! empty( $tool_calls ) ) {
			return 'tool_use';
		}
		return 'MAX_TOKENS' === $finish ? 'max_tokens' : 'end_turn';
	}

	/**
	 * Shared request body for chat() and chatStream(): the streaming endpoint
	 * takes the same payload, posted to a different path.
	 *
	 * @param string $system         System prompt.
	 * @param array  $messages       Normalised message list.
	 * @param array  $tools          Normalised tool defs.
	 * @param bool   $force_tool_use functionCallingConfig mode ANY instead of AUTO.
	 * @return array
	 */
	private function buildRequestBody( string $system, array $messages, array $tools, bool $force_tool_use ): array {
		$body = array(
			'systemInstruction' => array( 'parts' => array( array( 'text' => $system ) ) ),
			'contents'          => $this->buildContents( $messages ),
			'generationConfig'  => array( 'maxOutputTokens' => self::MAX_TOKENS ),
		);

		if ( ! empty( $tools ) ) {
			$body['tools'] = array(
				array(
					'functionDeclarations' => array_map(
						static function ( $tool ) {
							return array(
								'name'        => ToolNames::wire( (string) $tool['name'] ),
								'description' => $tool['description'],
								'parameters'  => SchemaTranslator::forGemini( $tool['input_schema'] ),
							);
						},
						$tools
					),
				),
			);

			// 'ANY' makes the model act instead of narrating with no functionCall.
			$body['toolConfig'] = array(
				'functionCallingConfig' => array( 'mode' => $force_tool_use ? 'ANY' : 'AUTO' ),
			);
		}

		return $body;
	}

	/**
	 * Convert normalised history into Gemini contents.
	 *
	 * @param array $messages Normalised message list.
	 * @return array
	 */
	private function buildContents( array $messages ): array {
		$out = array();

		foreach ( $messages as $message ) {
			$role    = $message['role'] ?? '';
			$content = self::content( $message );

			if ( 'user' === $role ) {
				$out[] = array(
					'role'  => 'user',
					'parts' => array( array( 'text' => (string) ( $content['text'] ?? '' ) ) ),
				);
				continue;
			}

			if ( 'assistant' === $role ) {
				$raw = $this->rawFor( $message );
				if ( is_array( $raw ) && ! empty( $raw['parts'] ) ) {
					$out[] = array(
						'role'  => 'model',
						'parts' => self::normalizeParts( $raw['parts'] ),
					);
					continue;
				}
				$parts = array();
				if ( '' !== (string) ( $content['text'] ?? '' ) ) {
					$parts[] = array( 'text' => (string) $content['text'] );
				}
				foreach ( (array) ( $content['tool_calls'] ?? array() ) as $call ) {
					$parts[] = array(
						'functionCall' => array(
							'name' => ToolNames::wire( (string) $call['name'] ),
							'args' => self::toArgsObject( $call['arguments'] ?? null ),
						),
					);
				}
				if ( ! empty( $parts ) ) {
					$out[] = array(
						'role'  => 'model',
						'parts' => $parts,
					);
				}
				continue;
			}

			if ( 'tool' === $role ) {
				$decoded = json_decode( (string) ( $content['content'] ?? '' ), true );
				$part    = array(
					'functionResponse' => array(
						'name'     => ToolNames::wire( (string) ( $content['name'] ?? '' ) ),
						'response' => array( 'result' => null !== $decoded ? $decoded : (string) ( $content['content'] ?? '' ) ),
					),
				);
				// Consecutive function responses merge into one user turn.
				$last = count( $out ) - 1;
				if ( $last >= 0 && 'user' === $out[ $last ]['role'] && isset( $out[ $last ]['parts'][0]['functionResponse'] ) ) {
					$out[ $last ]['parts'][] = $part;
				} else {
					$out[] = array(
						'role'  => 'user',
						'parts' => array( $part ),
					);
				}
			}
		}

		// Gemini refuses any request whose contents end on a model turn
		// ("Requests ending with a model turn are not supported."). Drop the
		// trailing model turns so such a history still asks a valid question.
		while ( ! empty( $out ) && 'model' === $out[ count( $out ) - 1 ]['role'] ) {
			array_pop( $out );
		}

		return $out;
	}

	/**
	 * Gemini's proto rejects `functionCall.args: []`: an empty PHP array
	 * round-tripped through json_decode( ..., true ) is indistinguishable from
	 * an empty JSON object, so force it to a Struct on the way out.
	 *
	 * @param mixed $args Arguments.
	 * @return array|\stdClass
	 */
	private static function toArgsObject( $args ) {
		return ( is_array( $args ) && ! empty( $args ) ) ? $args : new \stdClass();
	}

	/**
	 * Self-heals stored `raw` parts whose functionCall.args decoded to an
	 * empty array before being replayed to Gemini.
	 *
	 * @param array $parts Stored parts.
	 * @return array
	 */
	private static function normalizeParts( array $parts ): array {
		foreach ( $parts as &$part ) {
			if ( isset( $part['functionCall'] ) && is_array( $part['functionCall'] ) ) {
				$part['functionCall']['args'] = self::toArgsObject( $part['functionCall']['args'] ?? null );
			}
		}
		unset( $part );
		return $parts;
	}
}
