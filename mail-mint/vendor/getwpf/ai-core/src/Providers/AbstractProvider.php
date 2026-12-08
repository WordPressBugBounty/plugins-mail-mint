<?php
/**
 * AbstractProvider: shared HTTP plumbing for AI provider adapters.
 *
 * Optionally guarded by a CircuitBreaker (off by default, see
 * setCircuitBreaker()).
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Providers;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Security\Redactor;

/**
 * Base class of the HTTP-backed providers.
 */
abstract class AbstractProvider implements ProviderInterface {

	/**
	 * Per-step output ceiling. Deliberately below the SDK-default 16K: each
	 * agent-loop step runs inside one synchronous REST request, and shared
	 * hosting PHP timeouts are the binding constraint, not output length.
	 */
	protected const MAX_TOKENS = 8192;

	protected const HTTP_TIMEOUT = 90;

	/**
	 * API key.
	 *
	 * @var string
	 */
	protected string $api_key;

	/**
	 * Model id.
	 *
	 * @var string
	 */
	protected string $model;

	/**
	 * Circuit breaker, null when disabled.
	 *
	 * @var CircuitBreaker|null
	 */
	protected ?CircuitBreaker $breaker = null;

	/**
	 * Constructor.
	 *
	 * @param string $api_key Plaintext API key.
	 * @param string $model   Model id.
	 */
	public function __construct( string $api_key, string $model ) {
		$this->api_key = $api_key;
		$this->model   = $model;
	}

	/**
	 * Enable (or, with null, disable) the circuit breaker for this provider.
	 *
	 * @param CircuitBreaker|null $breaker Breaker or null.
	 * @return void
	 */
	public function setCircuitBreaker( ?CircuitBreaker $breaker ): void {
		$this->breaker = $breaker;
	}

	/**
	 * Whether the breaker is enabled and currently open.
	 *
	 * @return bool
	 */
	public function isCircuitOpen(): bool {
		return null !== $this->breaker && $this->breaker->isOpen();
	}

	/**
	 * Default chatStream(): providers without a verified streaming transport
	 * degrade to the blocking chat() call and deliver the whole reply as a
	 * single delta.
	 *
	 * @param string   $system         System prompt.
	 * @param array    $messages       Normalised message list.
	 * @param array    $tools          Normalised tool defs.
	 * @param callable $on_delta       function( string $text_chunk ): void.
	 * @param bool     $force_tool_use Force a tool call.
	 * @return array|\WP_Error Normalised response, same shape as chat().
	 */
	public function chatStream( string $system, array $messages, array $tools, callable $on_delta, bool $force_tool_use = false ) {
		$response = $this->chat( $system, $messages, $tools, $force_tool_use );
		if ( ! is_wp_error( $response ) && '' !== (string) ( $response['text'] ?? '' ) ) {
			$on_delta( (string) $response['text'] );
		}
		return $response;
	}

	/**
	 * POST JSON and decode the response, mapping HTTP failures to WP_Error.
	 *
	 * @param string $url     Endpoint.
	 * @param array  $headers Extra headers.
	 * @param array  $body    Request body.
	 * @return array|\WP_Error Decoded JSON body.
	 */
	protected function postJson( string $url, array $headers, array $body ) {
		$open = $this->circuitOpenError();
		if ( null !== $open ) {
			return $open;
		}

		$response = wp_remote_post(
			$url,
			array(
				'timeout' => self::HTTP_TIMEOUT,
				'headers' => array_merge( array( 'Content-Type' => 'application/json' ), $headers ),
				'body'    => wp_json_encode( $body ),
			)
		);
		return $this->decodeResponse( $response );
	}

	/**
	 * GET and decode, same error mapping.
	 *
	 * @param string $url     Endpoint.
	 * @param array  $headers Extra headers.
	 * @return array|\WP_Error
	 */
	protected function getJson( string $url, array $headers ) {
		$open = $this->circuitOpenError();
		if ( null !== $open ) {
			return $open;
		}

		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 30,
				'headers' => $headers,
			)
		);
		return $this->decodeResponse( $response );
	}

	/**
	 * POST a request whose body arrives over the wire in chunks, invoking
	 * $on_chunk with each raw fragment AS IT ARRIVES.
	 *
	 * wp_remote_post() has no per-chunk callback, so this reaches into the
	 * cURL handle through the `http_api_curl` action (fired with the live
	 * handle immediately before curl_exec()) and attaches a WRITEFUNCTION for
	 * this one request, detaching in `finally` because the hook is global. An
	 * XFERINFOFUNCTION also fires while curl waits on the socket: it aborts
	 * the transfer when the client went away and emits an SSE keepalive
	 * comment after 15 s of silence.
	 *
	 * @param string   $url      Request URL.
	 * @param array    $headers  Extra request headers (Content-Type is added).
	 * @param array    $body     Request body; JSON-encoded before sending.
	 * @param callable $on_chunk function( string $raw_bytes ): void.
	 * @return array|\WP_Error {code:int, body:string, retry_header:string} for ANY HTTP
	 *         response, so callers run non-2xx bodies through decodeStatusAndBody();
	 *         WP_Error for ai_no_curl, ai_circuit_open or a network failure.
	 */
	protected function postJsonStreamed( string $url, array $headers, array $body, callable $on_chunk ) {
		if ( ! function_exists( 'curl_init' ) ) {
			return new \WP_Error( 'ai_no_curl', __( 'Streaming requires the PHP cURL extension.', 'getwpf-ai' ) );
		}

		$open = $this->circuitOpenError();
		if ( null !== $open ) {
			return $open;
		}

		$raw            = '';
		$last_heartbeat = microtime( true );

		$hook = static function ( $handle ) use ( $on_chunk, &$raw, &$last_heartbeat ) {
			// Raw curl_setopt() is unavoidable: no wp_remote_*() wrapper exposes a write callback.
			curl_setopt( // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
				$handle,
				CURLOPT_WRITEFUNCTION,
				static function ( $curl_handle, $data ) use ( $on_chunk, &$raw, &$last_heartbeat ) {
					$raw           .= $data;
					$last_heartbeat = microtime( true );
					$on_chunk( $data );
					if ( connection_aborted() ) {
						// Returning fewer bytes than were handed in aborts the transfer.
						return 0;
					}
					return strlen( $data );
				}
			);

			// NOPROGRESS defaults to true; it must be turned off for XFERINFOFUNCTION to fire.
			curl_setopt( $handle, CURLOPT_NOPROGRESS, false ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
			curl_setopt( // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
				$handle,
				CURLOPT_XFERINFOFUNCTION,
				static function ( $curl_handle, $expected_down, $downloaded, $expected_up, $uploaded ) use ( &$last_heartbeat ) {
					if ( connection_aborted() ) {
						return 1; // Non-zero aborts the transfer.
					}
					if ( microtime( true ) - $last_heartbeat >= 15 ) {
						echo ": keepalive\n\n";
						flush();
						$last_heartbeat = microtime( true );
					}
					return 0;
				}
			);

			// A streamed reply legitimately runs the whole HTTP_TIMEOUT.
			curl_setopt( $handle, CURLOPT_TIMEOUT, self::HTTP_TIMEOUT ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
		};

		add_action( 'http_api_curl', $hook );
		try {
			$response = wp_remote_post(
				$url,
				array(
					'timeout' => self::HTTP_TIMEOUT,
					'headers' => array_merge( array( 'Content-Type' => 'application/json' ), $headers ),
					'body'    => wp_json_encode( $body ),
				)
			);
		} finally {
			remove_action( 'http_api_curl', $hook );
		}

		if ( is_wp_error( $response ) ) {
			return $this->networkError( $response );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( null !== $this->breaker && $code >= 200 && $code < 300 ) {
			$this->breaker->reset();
		}

		return array(
			'code'         => $code,
			'body'         => $raw,
			'retry_header' => $this->retryHeader( $response ),
		);
	}

	/**
	 * Drain an SSE byte fragment into the raw `data: ...` payload strings it
	 * contains, carrying any incomplete trailing line over in $buffer. Shared
	 * by providers whose stream uses plain `data: <json>` framing.
	 *
	 * @param string $buffer Carried across calls; mutated in place.
	 * @param string $chunk  Newly arrived raw bytes.
	 * @return string[] Trimmed payload strings, in order.
	 */
	protected static function extractSseDataLines( string &$buffer, string $chunk ): array {
		$buffer  .= $chunk;
		$payloads = array();
		$pos      = strpos( $buffer, "\n" );
		while ( false !== $pos ) {
			$line   = rtrim( substr( $buffer, 0, $pos ), "\r" );
			$buffer = substr( $buffer, $pos + 1 );
			$pos    = strpos( $buffer, "\n" );
			if ( '' === $line || 0 !== strpos( $line, 'data:' ) ) {
				// Frame separators and other SSE fields carry nothing callers act on.
				continue;
			}
			$payloads[] = trim( substr( $line, 5 ) );
		}
		return $payloads;
	}

	/**
	 * The ai_circuit_open error when the breaker is enabled and open.
	 *
	 * @return \WP_Error|null
	 */
	private function circuitOpenError(): ?\WP_Error {
		if ( null === $this->breaker || ! $this->breaker->isOpen() ) {
			return null;
		}
		return new \WP_Error(
			'ai_circuit_open',
			sprintf(
				/* translators: %1$s: provider slug, %2$d: seconds remaining. */
				__( '%1$s failed repeatedly and is paused. Try again in %2$d seconds.', 'getwpf-ai' ),
				$this->slug(),
				$this->breaker->cooloffRemaining()
			)
		);
	}

	/**
	 * Map a transport failure to ai_network_error and count it.
	 *
	 * @param \WP_Error $error Transport error.
	 * @return \WP_Error
	 */
	private function networkError( \WP_Error $error ): \WP_Error {
		if ( null !== $this->breaker ) {
			$this->breaker->recordFailure();
		}
		return new \WP_Error(
			'ai_network_error',
			sprintf(
				/* translators: %1$s: provider slug, %2$s: transport error. */
				__( 'Could not reach %1$s: %2$s', 'getwpf-ai' ),
				$this->slug(),
				Redactor::text( $error->get_error_message() )
			)
		);
	}

	/**
	 * The Retry-After header of a wp_remote_* result, '' when absent.
	 *
	 * @param array $response wp_remote_* result.
	 * @return string
	 */
	private function retryHeader( $response ): string {
		$header = wp_remote_retrieve_header( $response, 'retry-after' );
		return is_string( $header ) ? $header : '';
	}

	/**
	 * Decode a wp_remote_* result.
	 *
	 * @param array|\WP_Error $response wp_remote_* result.
	 * @return array|\WP_Error
	 */
	private function decodeResponse( $response ) {
		if ( is_wp_error( $response ) ) {
			return $this->networkError( $response );
		}

		return $this->decodeStatusAndBody(
			(int) wp_remote_retrieve_response_code( $response ),
			(string) wp_remote_retrieve_body( $response ),
			$this->retryHeader( $response )
		);
	}

	/**
	 * The status-code/body error mapping, also used by streamed callers whose
	 * body arrives through the WRITEFUNCTION instead of wp_remote_retrieve_body().
	 * Feeds the circuit breaker when enabled.
	 *
	 * @param int    $code         HTTP status.
	 * @param string $raw_body     Raw response body.
	 * @param string $retry_header Retry-After header value, '' when absent.
	 * @return array|\WP_Error
	 */
	protected function decodeStatusAndBody( int $code, string $raw_body, string $retry_header = '' ) {
		$body = json_decode( $raw_body, true );

		if ( $code >= 200 && $code < 300 ) {
			if ( null !== $this->breaker ) {
				$this->breaker->reset();
			}
			return is_array( $body ) ? $body : array();
		}

		$detail = '';
		if ( is_array( $body ) ) {
			$detail = $body['error']['message'] ?? ( $body['message'] ?? ( $body['error'] ?? '' ) );
			$detail = is_string( $detail ) ? $detail : (string) wp_json_encode( $detail );
		}

		// A rejected key or missing model will not fix itself: count those, and
		// server-side failures, toward the breaker. Rate limits are transient and
		// carry their own retry signal.
		if ( 429 !== $code && null !== $this->breaker ) {
			$this->breaker->recordFailure();
		}

		// OpenAI (and others) reuse HTTP 429 for transient rate-limiting AND a
		// hard quota/billing stop; the latter needs its real, actionable message.
		$error_type = is_array( $body ) ? ( $body['error']['type'] ?? ( $body['error']['code'] ?? '' ) ) : '';
		if ( 429 === $code && in_array( $error_type, array( 'insufficient_quota', 'billing_not_active' ), true ) ) {
			return new \WP_Error(
				'ai_quota_exceeded',
				'' !== $detail ? $detail : __( 'The provider account has no quota remaining.', 'getwpf-ai' ),
				array( 'status' => $code )
			);
		}

		$map = array(
			401 => array( 'ai_auth_error', __( 'The API key was rejected. Reconnect with a valid key.', 'getwpf-ai' ) ),
			403 => array( 'ai_auth_error', __( 'The API key lacks permission for this request.', 'getwpf-ai' ) ),
			404 => array( 'ai_model_error', __( 'The configured model was not found.', 'getwpf-ai' ) ),
			429 => array( 'ai_rate_limited', __( 'The provider rate-limited the request. Try again shortly.', 'getwpf-ai' ) ),
			529 => array( 'ai_overloaded', __( 'The provider is temporarily overloaded. Try again shortly.', 'getwpf-ai' ) ),
		);
		if ( isset( $map[ $code ] ) ) {
			list( $err_code, $err_message ) = $map[ $code ];
		} else {
			$err_code = 'ai_provider_error';
			/* translators: %d: HTTP status code. */
			$err_message = sprintf( __( 'Provider returned HTTP %d.', 'getwpf-ai' ), $code );
		}

		// Rate-limit/overload bodies are long, link-filled walls of text: keep
		// the friendly message and fold in only how long to wait, when known.
		if ( in_array( $code, array( 429, 529 ), true ) ) {
			$retry_after = self::extractRetrySeconds( $body, $retry_header, $detail );
			if ( null !== $retry_after ) {
				/* translators: %d: seconds to wait. */
				$err_message = rtrim( $err_message, '.' ) . sprintf( __( '. Retry in %ds.', 'getwpf-ai' ), $retry_after );
			}
			return new \WP_Error(
				$err_code,
				$err_message,
				array(
					'status'      => $code,
					'retry_after' => $retry_after,
				)
			);
		}

		// Provider bodies can echo the key back ("Incorrect API key provided: sk-…").
		return new \WP_Error( $err_code, Redactor::text( trim( $err_message . ( '' !== $detail ? ' (' . $detail . ')' : '' ) ) ), array( 'status' => $code ) );
	}

	/**
	 * Retry delay in whole seconds, from (in order) the Retry-After header,
	 * Gemini's error.details[].retryDelay ("30s"), or OpenAI's prose
	 * ("Please try again in 6.6s"). Null when the provider did not say.
	 *
	 * @param mixed  $body         Decoded error body.
	 * @param string $retry_header Retry-After header value.
	 * @param string $detail       Error message text.
	 * @return int|null
	 */
	private static function extractRetrySeconds( $body, string $retry_header, string $detail ): ?int {
		$seconds = null;

		$retry_header = trim( $retry_header );
		if ( '' !== $retry_header && is_numeric( $retry_header ) ) {
			$seconds = (int) ceil( (float) $retry_header );
		}

		if ( null === $seconds ) {
			$details = is_array( $body ) ? ( $body['error']['details'] ?? null ) : null;
			if ( is_array( $details ) ) {
				foreach ( $details as $entry ) {
					if ( is_array( $entry ) && isset( $entry['retryDelay'] ) && is_string( $entry['retryDelay'] )
						&& preg_match( '/^(\d+(?:\.\d+)?)s$/', $entry['retryDelay'], $matches ) ) {
						$seconds = (int) ceil( (float) $matches[1] );
						break;
					}
				}
			}
		}

		if ( null === $seconds && preg_match( '/try again in\s*([\d.]+)\s*s/i', $detail, $matches ) ) {
			$seconds = (int) ceil( (float) $matches[1] );
		}

		return ( null !== $seconds && $seconds > 0 ) ? $seconds : null;
	}

	/**
	 * Decode a message row's JSON content into an array.
	 *
	 * @param array $message Message row.
	 * @return array
	 */
	protected static function content( array $message ): array {
		$content = $message['content'] ?? array();
		if ( is_string( $content ) ) {
			$content = json_decode( $content, true );
		}
		return is_array( $content ) ? $content : array();
	}

	/**
	 * Provider-native raw payload stored on an assistant message, if it was
	 * produced by THIS provider (raw blocks are not portable across providers).
	 *
	 * @param array $message Message row.
	 * @return mixed|null
	 */
	protected function rawFor( array $message ) {
		$meta = $message['meta'] ?? array();
		if ( is_string( $meta ) ) {
			$meta = json_decode( $meta, true );
		}
		if ( is_array( $meta ) && ( $meta['provider'] ?? '' ) === $this->slug() && isset( $meta['raw'] ) ) {
			return $meta['raw'];
		}
		return null;
	}
}
