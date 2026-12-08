<?php
/**
 * Risk tiers of AI tools (abilities).
 *
 * Every plugin that registers abilities supplies a map of ability name =>
 * tier on the `getwpf_ai/tool_tiers` filter (a Pro add-on adds its own map),
 * and its registrar stores the tier in the ability's meta under META_KEY.
 * A tool without a tier is treated as admin, the most restricted tier, and
 * the plugins' test suites fail when any registered tool lacks one.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Policy;

defined( 'ABSPATH' ) || exit;

/**
 * Tier lookup.
 */
final class Tiers {

	/**
	 * Ability meta key holding the tier.
	 */
	const META_KEY = 'getwpf_tier';

	/**
	 * Request cache of the merged map.
	 *
	 * @var array<string, string>|null
	 */
	private static $map = null;

	/**
	 * Merged name => tier map from every plugin.
	 *
	 * @return array<string, string>
	 */
	public static function map(): array {
		if ( null === self::$map ) {
			/**
			 * Register tool tiers: add ability name => read|write|destructive|egress|admin.
			 *
			 * @param array $tiers Name => tier.
			 */
			$map       = apply_filters( 'getwpf_ai/tool_tiers', array() );
			self::$map = array();
			foreach ( is_array( $map ) ? $map : array() as $name => $tier ) {
				if ( is_string( $name ) && in_array( $tier, Policy::TIERS, true ) ) {
					self::$map[ $name ] = $tier;
				}
			}
		}
		return self::$map;
	}

	/**
	 * Tier registered for an ability name, or null if none.
	 *
	 * @param string $name Ability name.
	 * @return string|null
	 */
	public static function lookup( string $name ) {
		$map = self::map();
		return isset( $map[ $name ] ) ? $map[ $name ] : null;
	}

	/**
	 * Tier of an ability: its meta, else the registered map, else admin.
	 *
	 * @param object|string $ability WP_Ability or ability name.
	 * @return string
	 */
	public static function of( $ability ): string {
		$name = is_object( $ability ) && method_exists( $ability, 'get_name' ) ? $ability->get_name() : (string) $ability;

		if ( is_object( $ability ) && method_exists( $ability, 'get_meta_item' ) ) {
			$tier = $ability->get_meta_item( self::META_KEY, null );
			if ( in_array( $tier, Policy::TIERS, true ) ) {
				return $tier;
			}
		}

		$tier = self::lookup( $name );
		return null === $tier ? Policy::TIER_ADMIN : $tier;
	}

	/**
	 * Names, among those given, that have no tier in meta or map.
	 *
	 * @param iterable $abilities WP_Ability objects or names.
	 * @return string[]
	 */
	public static function missing( $abilities ): array {
		$missing = array();
		foreach ( $abilities as $ability ) {
			$name = is_object( $ability ) && method_exists( $ability, 'get_name' ) ? $ability->get_name() : (string) $ability;
			$meta = is_object( $ability ) && method_exists( $ability, 'get_meta_item' ) ? $ability->get_meta_item( self::META_KEY, null ) : null;
			if ( ! in_array( $meta, Policy::TIERS, true ) && null === self::lookup( $name ) ) {
				$missing[] = $name;
			}
		}
		return $missing;
	}

	/**
	 * Drop the cached map (tests, or after late registration).
	 *
	 * @return void
	 */
	public static function flush() {
		self::$map = null;
	}
}
