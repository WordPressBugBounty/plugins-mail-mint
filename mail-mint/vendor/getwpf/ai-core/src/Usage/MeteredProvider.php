<?php
/**
 * Provider decorator that applies the limits before each model call and
 * records the tokens after it. Profile::makeActiveProvider() returns the
 * active provider wrapped in this, so every assistant call is metered.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Usage;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Providers\ProviderInterface;

/**
 * Metered provider.
 */
final class MeteredProvider implements ProviderInterface {

	/**
	 * Wrapped provider.
	 *
	 * @var ProviderInterface
	 */
	private $inner;

	/**
	 * Profile id the provider belongs to.
	 *
	 * @var string
	 */
	private $profile;

	/**
	 * Plugin making the calls ('' when unknown).
	 *
	 * @var string
	 */
	private $plugin;

	/**
	 * Model name, for the usage rows.
	 *
	 * @var string
	 */
	private $model;

	/**
	 * Constructor.
	 *
	 * @param ProviderInterface $inner   Provider.
	 * @param string            $profile Profile id.
	 * @param string            $plugin  Plugin slug.
	 * @param string            $model   Model.
	 */
	public function __construct( ProviderInterface $inner, string $profile = '', string $plugin = '', string $model = '' ) {
		$this->inner   = $inner;
		$this->profile = $profile;
		$this->plugin  = $plugin;
		$this->model   = $model;
	}

	/**
	 * The wrapped provider.
	 *
	 * @return ProviderInterface
	 */
	public function inner(): ProviderInterface {
		return $this->inner;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $system         System prompt.
	 * @param array  $messages       Messages.
	 * @param array  $tools          Tools.
	 * @param bool   $force_tool_use Force a tool call.
	 * @return array|\WP_Error
	 */
	public function chat( string $system, array $messages, array $tools, bool $force_tool_use = false ) {
		$allowed = Meter::check();
		if ( true !== $allowed ) {
			return $allowed;
		}
		return $this->recorded( $this->inner->chat( $system, $messages, $tools, $force_tool_use ) );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string   $system         System prompt.
	 * @param array    $messages       Messages.
	 * @param array    $tools          Tools.
	 * @param callable $on_delta       Text callback.
	 * @param bool     $force_tool_use Force a tool call.
	 * @return array|\WP_Error
	 */
	public function chatStream( string $system, array $messages, array $tools, callable $on_delta, bool $force_tool_use = false ) {
		$allowed = Meter::check();
		if ( true !== $allowed ) {
			return $allowed;
		}
		return $this->recorded( $this->inner->chatStream( $system, $messages, $tools, $on_delta, $force_tool_use ) );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return true|\WP_Error
	 */
	public function validateKey() {
		return $this->inner->validateKey();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function slug(): string {
		return $this->inner->slug();
	}

	/**
	 * Forward provider-specific methods (e.g. OpenAI generateImage()).
	 *
	 * @param string $name      Method.
	 * @param array  $arguments Arguments.
	 * @return mixed
	 * @throws \BadMethodCallException When the wrapped provider has no such method.
	 */
	public function __call( $name, $arguments ) {
		if ( ! method_exists( $this->inner, $name ) ) {
			throw new \BadMethodCallException( esc_html( sprintf( 'Provider has no method %s().', $name ) ) );
		}
		return call_user_func_array( array( $this->inner, $name ), $arguments );
	}

	/**
	 * Record the usage of a successful response and return it unchanged.
	 *
	 * @param array|\WP_Error $response Response.
	 * @return array|\WP_Error
	 */
	private function recorded( $response ) {
		if ( is_array( $response ) ) {
			$usage = isset( $response['usage'] ) && is_array( $response['usage'] ) ? $response['usage'] : array();
			Meter::record(
				array(
					'user_id'       => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
					'client'        => 'copilot', // Only the in-plugin assistant calls our provider; MCP agents bring their own model.
					'profile'       => $this->profile,
					'plugin'        => $this->plugin,
					'provider'      => $this->inner->slug(),
					'model'         => $this->model,
					'input_tokens'  => isset( $usage['input_tokens'] ) ? (int) $usage['input_tokens'] : 0,
					'output_tokens' => isset( $usage['output_tokens'] ) ? (int) $usage['output_tokens'] : 0,
				)
			);
		}
		return $response;
	}
}
