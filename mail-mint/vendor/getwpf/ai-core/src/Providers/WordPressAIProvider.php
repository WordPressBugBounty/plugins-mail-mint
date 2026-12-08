<?php
/**
 * WordPressAIProvider: wraps the WordPress AI client / AI Services plugin.
 *
 * Delegates to whichever AI service the site owner configured: the native
 * WordPress AI Client (wp_ai_client_prompt(), core since WP 7.0) or the
 * third-party AI Services plugin. No API key is stored; the underlying
 * service handles credentials.
 *
 * Tool use is not guaranteed across backends, so this provider runs in
 * text-generation mode: responses never carry tool_calls, and force_tool_use
 * is ignored. For the full agent (write operations) use a direct API key.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Providers;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress AI adapter.
 */
class WordPressAIProvider implements ProviderInterface {

	/**
	 * Model id ('auto' lets the service choose).
	 *
	 * @var string
	 */
	protected string $model;

	/**
	 * Constructor.
	 *
	 * @param string $api_key Ignored; kept for a uniform constructor.
	 * @param string $model   Model id.
	 */
	public function __construct( string $api_key = '', string $model = '' ) {
		unset( $api_key );
		$this->model = '' !== $model ? $model : 'auto';
	}

	/**
	 * Provider slug.
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'wordpress_ai';
	}

	/**
	 * Check whether a WordPress AI service is available and configured.
	 *
	 * @return true|\WP_Error
	 */
	public function validateKey() {
		if ( self::isNativeAvailable() ) {
			if ( ! self::isNativeConfigured() ) {
				return new \WP_Error(
					'wp_ai_no_service',
					__( 'WordPress AI is available but no provider is configured under it. Add one under Settings → Connectors (or your hosting panel).', 'getwpf-ai' )
				);
			}

			return true;
		}

		if ( ! self::isAvailable() ) {
			return new \WP_Error(
				'wp_ai_unavailable',
				__( 'WordPress AI is not available on this site. Install the AI Services plugin (wordpress.org/plugins/ai-services) or use hosting that provides the WordPress AI Client API.', 'getwpf-ai' )
			);
		}

		if ( empty( self::getAvailableServices() ) ) {
			return new \WP_Error(
				'wp_ai_no_service',
				__( 'WordPress AI is installed but no AI provider is configured under it. Add one under Settings → AI Services (or your hosting panel).', 'getwpf-ai' )
			);
		}

		return true;
	}

	/**
	 * Run one text-generation turn. Tools and force_tool_use are accepted but
	 * not forwarded: the response always has an empty tool_calls array.
	 *
	 * @param string $system         System prompt text.
	 * @param array  $messages       Normalised message list.
	 * @param array  $tools          Ignored.
	 * @param bool   $force_tool_use Ignored.
	 * @return array|\WP_Error
	 */
	public function chat( string $system, array $messages, array $tools, bool $force_tool_use = false ) {
		unset( $tools, $force_tool_use );

		if ( self::isNativeAvailable() ) {
			try {
				return $this->doNativeChat( $system, $messages );
			} catch ( \Throwable $e ) {
				return new \WP_Error( 'wp_ai_error', $e->getMessage() );
			}
		}

		if ( ! self::isAvailable() ) {
			return new \WP_Error( 'wp_ai_unavailable', __( 'WordPress AI is not available.', 'getwpf-ai' ) );
		}

		try {
			return $this->doChat( $system, $messages );
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'wp_ai_error', $e->getMessage() );
		}
	}

	/**
	 * No uniform streaming transport across the wrapped backends: run chat()
	 * and deliver the whole reply as a single delta.
	 *
	 * @param string   $system         System prompt.
	 * @param array    $messages       Normalised message list.
	 * @param array    $tools          Ignored.
	 * @param callable $on_delta       function( string $text_chunk ): void.
	 * @param bool     $force_tool_use Ignored.
	 * @return array|\WP_Error
	 */
	public function chatStream( string $system, array $messages, array $tools, callable $on_delta, bool $force_tool_use = false ) {
		$response = $this->chat( $system, $messages, $tools, $force_tool_use );
		if ( ! is_wp_error( $response ) && '' !== (string) ( $response['text'] ?? '' ) ) {
			$on_delta( (string) $response['text'] );
		}
		return $response;
	}

	/**
	 * Run one turn via the native WordPress AI Client.
	 *
	 * @param string $system   System prompt.
	 * @param array  $messages Normalised message list.
	 * @return array|\WP_Error
	 * @throws \Throwable From the wrapped client.
	 */
	private function doNativeChat( string $system, array $messages ) {
		$prompt = wp_ai_client_prompt( self::flattenMessagesToPrompt( $messages ) );

		if ( '' !== $system ) {
			$prompt->using_system_instruction( $system );
		}

		if ( ! $prompt->is_supported_for_text_generation() ) {
			return new \WP_Error( 'wp_ai_no_service', __( 'WordPress AI is installed but no provider is configured for text generation.', 'getwpf-ai' ) );
		}

		$result = $prompt->generate_text();
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( '' === trim( (string) $result ) ) {
			return new \WP_Error( 'wp_ai_empty_response', __( 'WordPress AI returned no response.', 'getwpf-ai' ) );
		}

		return self::textResponse( $result );
	}

	/**
	 * Flatten normalised messages into role-prefixed prompt text.
	 *
	 * @param array $messages Normalised message list.
	 * @return string
	 */
	private static function flattenMessagesToPrompt( array $messages ): string {
		$lines = array();
		foreach ( $messages as $msg ) {
			$role    = $msg['role'] ?? 'user';
			$content = $msg['content'] ?? array();
			if ( is_array( $content ) ) {
				$text = $content['text'] ?? wp_json_encode( $content );
			} else {
				$text = (string) $content;
			}
			$label   = 'assistant' === $role ? 'Assistant' : 'User';
			$lines[] = $label . ': ' . $text;
		}
		return implode( "\n\n", $lines );
	}

	/**
	 * Run one turn via the AI Services plugin.
	 *
	 * @param string $system   System prompt.
	 * @param array  $messages Normalised message list.
	 * @return array|\WP_Error
	 * @throws \Throwable From the wrapped service.
	 */
	private function doChat( string $system, array $messages ) {
		$fn  = self::servicesFunctionName();
		$api = $fn();

		$service = method_exists( $api, 'get_available_service' )
			? $api->get_available_service( array( 'feature' => 'text-generation' ) )
			: null;

		if ( null === $service || is_wp_error( $service ) ) {
			return new \WP_Error( 'wp_ai_no_service', __( 'No WordPress AI service is available.', 'getwpf-ai' ) );
		}

		$model_args = array( 'feature' => 'text-generation' );
		if ( 'auto' !== $this->model && '' !== $this->model ) {
			$model_args['model'] = $this->model;
		}

		$model_obj = method_exists( $service, 'get_model_object' )
			? $service->get_model_object( $model_args )
			: null;

		if ( null === $model_obj || is_wp_error( $model_obj ) ) {
			return new \WP_Error( 'wp_ai_model_error', __( 'Could not load a WordPress AI model.', 'getwpf-ai' ) );
		}

		$history_lines = array();
		if ( '' !== $system ) {
			$history_lines[] = 'System: ' . $system;
		}
		$history_lines[] = self::flattenMessagesToPrompt( $messages );

		$candidates = method_exists( $model_obj, 'generate_text' )
			? $model_obj->generate_text( implode( "\n\n", $history_lines ), array() )
			: null;

		if ( null === $candidates || is_wp_error( $candidates ) ) {
			$msg = is_wp_error( $candidates ) ? $candidates->get_error_message() : __( 'WordPress AI returned no response.', 'getwpf-ai' );
			return new \WP_Error( 'wp_ai_empty_response', $msg );
		}

		// Extract text from the candidates object (various AI Services versions).
		$response_text = '';
		if ( function_exists( 'ai_candidates_text' ) ) {
			$response_text = ai_candidates_text( $candidates );
		} elseif ( is_string( $candidates ) ) {
			$response_text = $candidates;
		} elseif ( method_exists( $candidates, 'get_candidates' ) ) {
			$first = $candidates->get_candidates()[0] ?? null;
			if ( $first && method_exists( $first, 'get_content' ) ) {
				foreach ( $first->get_content()->get_parts() as $part ) {
					if ( method_exists( $part, 'get_text' ) ) {
						$response_text .= $part->get_text();
					}
				}
			}
		}

		return self::textResponse( $response_text );
	}

	/**
	 * Normalised text-only response.
	 *
	 * @param string $text Reply text.
	 * @return array
	 */
	private static function textResponse( $text ): array {
		return array(
			'text'        => $text,
			'tool_calls'  => array(),
			'stop_reason' => 'end_turn',
			'raw'         => null,
			'usage'       => array(
				'input_tokens'  => 0,
				'output_tokens' => 0,
			),
		);
	}

	/**
	 * Whether the native WordPress AI Client is present on this site.
	 *
	 * @return bool
	 */
	public static function isNativeAvailable(): bool {
		return function_exists( 'wp_ai_client_prompt' );
	}

	/**
	 * Whether the native client has a connector that supports text generation.
	 *
	 * @return bool
	 */
	public static function isNativeConfigured(): bool {
		if ( ! self::isNativeAvailable() ) {
			return false;
		}
		try {
			return (bool) wp_ai_client_prompt( 'Test' )->is_supported_for_text_generation();
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Whether the AI Services plugin API is present.
	 *
	 * @return bool
	 */
	public static function isAvailable(): bool {
		return '' !== self::servicesFunctionName();
	}

	/**
	 * Services registered under the AI Services plugin.
	 *
	 * @return array
	 */
	public static function getAvailableServices(): array {
		if ( ! self::isAvailable() ) {
			return array();
		}
		try {
			$fn  = self::servicesFunctionName();
			$api = $fn();
			if ( method_exists( $api, 'get_available_services' ) ) {
				$result = $api->get_available_services();
				return is_array( $result ) ? $result : array();
			}
		} catch ( \Throwable $e ) {
			return array(); // Not available.
		}
		return array();
	}

	/**
	 * Name of the AI Services accessor function, '' when absent.
	 *
	 * @return string
	 */
	private static function servicesFunctionName(): string {
		if ( function_exists( 'ai_services' ) ) {
			return 'ai_services';
		}
		if ( function_exists( 'wp_ai_services' ) ) {
			return 'wp_ai_services';
		}
		return '';
	}
}
