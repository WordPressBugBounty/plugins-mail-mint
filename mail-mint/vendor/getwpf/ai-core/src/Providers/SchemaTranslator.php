<?php
/**
 * SchemaTranslator: adapts ability JSON Schemas per provider.
 *
 * Anthropic and OpenAI accept the ability schemas as-is. Gemini's
 * functionDeclarations accept only a restricted OpenAPI-style subset, so
 * unsupported keywords are stripped recursively.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Providers;

defined( 'ABSPATH' ) || exit;

/**
 * Schema sanitiser.
 */
class SchemaTranslator {

	/**
	 * Keys Gemini accepts inside a schema node.
	 */
	const GEMINI_ALLOWED = array( 'type', 'description', 'properties', 'required', 'items', 'enum', 'nullable', 'format' );

	const GEMINI_ALLOWED_FORMATS = array( 'enum', 'date-time' );

	/**
	 * Sanitise a JSON Schema for Gemini functionDeclarations.parameters.
	 *
	 * @param array $schema JSON Schema node.
	 * @return array
	 */
	public static function forGemini( array $schema ): array {
		$clean = array();
		foreach ( $schema as $key => $value ) {
			if ( ! in_array( $key, self::GEMINI_ALLOWED, true ) ) {
				continue;
			}
			if ( 'format' === $key && ! in_array( $value, self::GEMINI_ALLOWED_FORMATS, true ) ) {
				continue;
			}
			if ( 'properties' === $key && is_array( $value ) ) {
				$props = array();
				foreach ( $value as $prop => $prop_schema ) {
					$props[ $prop ] = is_array( $prop_schema ) ? self::forGemini( $prop_schema ) : $prop_schema;
				}
				// Gemini rejects empty properties objects on type:object nodes.
				if ( ! empty( $props ) ) {
					$clean['properties'] = $props;
				}
				continue;
			}
			if ( 'items' === $key && is_array( $value ) ) {
				$clean['items'] = self::forGemini( $value );
				continue;
			}
			if ( 'enum' === $key && is_array( $value ) ) {
				// Gemini requires enum values to be strings regardless of the declared type.
				$clean['enum'] = array_map( 'strval', $value );
				continue;
			}
			$clean[ $key ] = $value;
		}

		// An object schema with no properties confuses Gemini: degrade gracefully.
		if ( ( $clean['type'] ?? '' ) === 'object' && empty( $clean['properties'] ) ) {
			$clean['properties'] = array(
				'_' => array(
					'type'        => 'string',
					'description' => 'Unused placeholder.',
				),
			);
		}

		return $clean;
	}
}
