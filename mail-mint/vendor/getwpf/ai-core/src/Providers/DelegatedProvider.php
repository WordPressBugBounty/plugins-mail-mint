<?php
/**
 * DelegatedProvider: adapts a foreign provider object to our interface.
 *
 * Used when one plugin borrows another plugin's AI connection: the other
 * plugin hands back its own adapter and calls are forwarded to it. The API key
 * never crosses the plugin boundary, only the call does.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Providers;

defined( 'ABSPATH' ) || exit;

/**
 * Forwarding provider.
 */
class DelegatedProvider implements ProviderInterface {

	/**
	 * Foreign adapter. Must expose chat(), validateKey(), slug().
	 *
	 * @var object
	 */
	private $delegate;

	/**
	 * Where the delegate came from, for diagnostics.
	 *
	 * @var string
	 */
	private string $source;

	/**
	 * Constructor.
	 *
	 * @param object $delegate Foreign provider adapter.
	 * @param string $source   Source label, e.g. 'mail-mint'.
	 */
	public function __construct( $delegate, string $source = 'mail-mint' ) {
		$this->delegate = $delegate;
		$this->source   = $source;
	}

	/**
	 * Whether an object can stand in as a provider.
	 *
	 * @param mixed $candidate Object to check.
	 * @return bool
	 */
	public static function isCompatible( $candidate ): bool {
		return is_object( $candidate )
			&& method_exists( $candidate, 'chat' )
			&& method_exists( $candidate, 'validateKey' )
			&& method_exists( $candidate, 'slug' );
	}

	/**
	 * Source label of the delegate.
	 *
	 * @return string
	 */
	public function source(): string {
		return $this->source;
	}

	/**
	 * Run one model turn through the delegate.
	 *
	 * @param string $system         System prompt.
	 * @param array  $messages       Normalised message list.
	 * @param array  $tools          Normalised tool defs.
	 * @param bool   $force_tool_use Force a tool call.
	 * @return array|\WP_Error
	 */
	public function chat( string $system, array $messages, array $tools, bool $force_tool_use = false ) {
		try {
			return $this->delegate->chat( $system, $messages, $tools, $force_tool_use );
		} catch ( \Throwable $e ) {
			return $this->failure( $e );
		}
	}

	/**
	 * Stream through the delegate; a delegate without chatStream() gets chat()
	 * and the whole reply is delivered to $on_delta once.
	 *
	 * @param string   $system         System prompt.
	 * @param array    $messages       Normalised message list.
	 * @param array    $tools          Normalised tool defs.
	 * @param callable $on_delta       function( string $text_chunk ): void.
	 * @param bool     $force_tool_use Force a tool call.
	 * @return array|\WP_Error
	 */
	public function chatStream( string $system, array $messages, array $tools, callable $on_delta, bool $force_tool_use = false ) {
		try {
			if ( method_exists( $this->delegate, 'chatStream' ) ) {
				return $this->delegate->chatStream( $system, $messages, $tools, $on_delta, $force_tool_use );
			}
			$response = $this->delegate->chat( $system, $messages, $tools, $force_tool_use );
			if ( ! is_wp_error( $response ) && '' !== (string) ( $response['text'] ?? '' ) ) {
				$on_delta( (string) $response['text'] );
			}
			return $response;
		} catch ( \Throwable $e ) {
			return $this->failure( $e );
		}
	}

	/**
	 * Validate the delegate's credentials.
	 *
	 * @return true|\WP_Error
	 */
	public function validateKey() {
		try {
			return $this->delegate->validateKey();
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'ai_delegate_error', $e->getMessage() );
		}
	}

	/**
	 * Provider slug reported by the delegate.
	 *
	 * @return string
	 */
	public function slug(): string {
		try {
			return (string) $this->delegate->slug();
		} catch ( \Throwable $e ) {
			return 'delegated';
		}
	}

	/**
	 * Map a delegate exception to ai_delegate_error.
	 *
	 * @param \Throwable $e Exception.
	 * @return \WP_Error
	 */
	private function failure( \Throwable $e ): \WP_Error {
		return new \WP_Error(
			'ai_delegate_error',
			sprintf(
				/* translators: %1$s: source plugin, %2$s: error message. */
				__( 'The AI connection borrowed from %1$s failed: %2$s', 'getwpf-ai' ),
				$this->source,
				$e->getMessage()
			)
		);
	}
}
