<?php
/**
 * Registry of person data providers.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\People;

defined( 'ABSPATH' ) || exit;

/**
 * Providers by id.
 */
final class Providers {

	/**
	 * Shared instance.
	 *
	 * @var Providers|null
	 */
	private static $instance = null;

	/**
	 * Providers by id.
	 *
	 * @var PersonDataProvider[]
	 */
	private $providers = array();

	/**
	 * Shared registry; fires getwpf_ai/register_data_providers once.
	 *
	 * @return Providers
	 */
	public static function instance(): Providers {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->add( new WordPressProvider() );
			self::$instance->add( new WooCommerceProvider() );
			foreach ( IntegrationProviders::all() as $provider ) {
				self::$instance->add( $provider );
			}
			do_action( 'getwpf_ai/register_data_providers', self::$instance );
		}
		return self::$instance;
	}

	/**
	 * Forget the registry (tests).
	 *
	 * @return void
	 */
	public static function reset() {
		self::$instance = null;
	}

	/**
	 * Add or replace a provider.
	 *
	 * @param PersonDataProvider $provider Provider.
	 * @return void
	 */
	public function add( PersonDataProvider $provider ) {
		$this->providers[ $provider->id() ] = $provider;
	}

	/**
	 * Available providers.
	 *
	 * @return PersonDataProvider[]
	 */
	public function available(): array {
		return array_filter(
			$this->providers,
			static function ( $provider ) {
				/**
				 * Whether a person data provider may be used. Follows the
				 * source plugin by default; a plugin can switch one off
				 * (e.g. when its own integration with that source is off).
				 *
				 * @param bool   $available Available so far.
				 * @param string $id        Provider id.
				 */
				return (bool) apply_filters( 'getwpf_ai/provider_available', $provider->isAvailable(), $provider->id() );
			}
		);
	}

	/**
	 * Summary blocks of every available provider that knows the person.
	 *
	 * @param array $identity Identity.
	 * @return array id => block (each block also names its detail toolset).
	 */
	public function summarize( array $identity ): array {
		$out = array();
		foreach ( $this->available() as $id => $provider ) {
			try {
				$block = $provider->summary( $identity );
			} catch ( \Throwable $e ) {
				continue; // One broken source must not hide the others.
			}
			if ( ! empty( $block ) ) {
				$toolset = $provider->toolset();
				if ( $toolset ) {
					$block['detail_toolset'] = $toolset;
				}
				$out[ $id ] = $block;
			}
		}
		return $out;
	}
}
