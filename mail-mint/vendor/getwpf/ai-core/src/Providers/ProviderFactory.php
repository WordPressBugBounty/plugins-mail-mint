<?php
/**
 * ProviderFactory: builds a provider adapter from a slug and credentials.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Providers;

defined( 'ABSPATH' ) || exit;

/**
 * Provider factory.
 */
final class ProviderFactory {

	/**
	 * Build a provider adapter from explicit credentials.
	 *
	 * An empty $model falls back to the provider default and retired ids are
	 * remapped (see Models::resolve()). For wordpress_ai the key is ignored.
	 *
	 * Options:
	 *   circuit_breaker (bool) enable the CircuitBreaker on HTTP providers. Default false.
	 *
	 * @param string $slug    Provider slug.
	 * @param string $api_key API key.
	 * @param string $model   Model id, '' for the default.
	 * @param array  $options Extra options, see above.
	 * @return ProviderInterface|null Null for an unknown slug.
	 */
	public static function make( string $slug, string $api_key, string $model = '', array $options = array() ): ?ProviderInterface {
		$model = Models::resolve( $slug, $model );

		switch ( $slug ) {
			case 'anthropic':
				$provider = new AnthropicProvider( $api_key, $model );
				break;
			case 'openai':
				$provider = new OpenAIProvider( $api_key, $model );
				break;
			case 'gemini':
				$provider = new GeminiProvider( $api_key, $model );
				break;
			case 'wordpress_ai':
				return new WordPressAIProvider( '', $model );
			default:
				return null;
		}

		if ( ! empty( $options['circuit_breaker'] ) ) {
			$provider->setCircuitBreaker( new CircuitBreaker( $slug ) );
		}

		return $provider;
	}
}
