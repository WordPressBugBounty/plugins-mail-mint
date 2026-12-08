<?php
/**
 * Picks the store a commerce tool reads: WooCommerce or EDD.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Commerce;

defined( 'ABSPATH' ) || exit;

/**
 * Store dispatch.
 */
final class Store {

	/**
	 * Whether any store is active.
	 *
	 * @return bool
	 */
	public static function active(): bool {
		return Woo::active() || Edd::active();
	}

	/**
	 * Active sources.
	 *
	 * @return string[]
	 */
	public static function sources(): array {
		return array_values( array_filter( array( Woo::active() ? 'woocommerce' : '', Edd::active() ? 'edd' : '' ) ) );
	}

	/**
	 * Class for a `source` argument (default: WooCommerce when active, else EDD).
	 *
	 * @param mixed $input Tool input.
	 * @return string|\WP_Error Class name.
	 */
	public static function pick( $input ) {
		$source = is_array( $input ) && isset( $input['source'] ) ? (string) $input['source'] : '';
		if ( '' === $source ) {
			$source = Woo::active() ? 'woocommerce' : 'edd';
		}
		if ( 'woocommerce' === $source && Woo::active() ) {
			return Woo::class;
		}
		if ( 'edd' === $source && Edd::active() ) {
			return Edd::class;
		}
		return new \WP_Error( 'unavailable', sprintf( 'Store "%s" is not active. Active: %s.', $source, implode( ', ', self::sources() ) ) );
	}

	/**
	 * Permission for the picked store.
	 *
	 * @param mixed $input Tool input.
	 * @return true|\WP_Error
	 */
	public static function canRead( $input = null ) {
		$class = self::pick( $input );
		return is_wp_error( $class ) ? $class : call_user_func( array( $class, 'canRead' ) );
	}

	/**
	 * Run a method on the picked store, if it has it.
	 *
	 * @param string $method Method.
	 * @param array  $input  Input.
	 * @param mixed  $arg    Argument passed (default: the input).
	 * @return mixed
	 */
	public static function call( string $method, array $input, $arg = null ) {
		$class = self::pick( $input );
		if ( is_wp_error( $class ) ) {
			return $class;
		}
		if ( ! method_exists( $class, $method ) ) {
			return new \WP_Error( 'unsupported', sprintf( 'Not available for this store (%s).', Woo::class === $class ? 'woocommerce' : 'edd' ) );
		}
		return call_user_func( array( $class, $method ), null === $arg ? $input : $arg );
	}
}
