<?php
/**
 * Tool input schema normalisation for provider requests.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Agent;

defined( 'ABSPATH' ) || exit;

/**
 * Schema helpers.
 */
final class Schema {

	/**
	 * Coerce a JSON Schema so strict validators (OpenAI) accept it: an empty
	 * `properties` map must encode as `{}`, not `[]`, and an array needs
	 * `items`.
	 *
	 * @param mixed $schema Schema node.
	 * @param bool  $root   Whether this is the top-level schema.
	 * @return mixed
	 */
	public static function normalize( $schema, bool $root = true ) {
		if ( ! is_array( $schema ) ) {
			return $root ? array(
				'type'       => 'object',
				'properties' => new \stdClass(),
			) : $schema;
		}
		if ( $root && empty( $schema ) ) {
			return array(
				'type'       => 'object',
				'properties' => new \stdClass(),
			);
		}
		// Examples only cost tokens; descriptions already say what to send.
		unset( $schema['examples'], $schema['example'] );
		foreach ( $schema as $key => $value ) {
			if ( 'properties' === $key && is_array( $value ) ) {
				if ( empty( $value ) ) {
					$schema[ $key ] = new \stdClass();
					continue;
				}
				foreach ( $value as $prop_key => $prop_schema ) {
					$value[ $prop_key ] = self::normalize( $prop_schema, false );
				}
				$schema[ $key ] = $value;
				continue;
			}
			if ( is_array( $value ) ) {
				$schema[ $key ] = self::normalize( $value, false );
			}
		}
		if ( isset( $schema['type'] ) && 'array' === $schema['type'] && ! isset( $schema['items'] ) ) {
			$schema['items'] = array( 'type' => 'string' );
		}
		return $schema;
	}
}
