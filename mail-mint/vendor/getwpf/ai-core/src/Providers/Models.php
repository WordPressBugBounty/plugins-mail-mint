<?php
/**
 * Models: provider slugs, default and selectable models, retired-model remap.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Providers;

defined( 'ABSPATH' ) || exit;

/**
 * Static model catalogue.
 */
final class Models {

	const PROVIDERS = array( 'anthropic', 'openai', 'gemini', 'wordpress_ai' );

	/**
	 * Providers that need an API key (wordpress_ai uses the site-level WP AI client).
	 */
	const REQUIRES_KEY = array( 'anthropic', 'openai', 'gemini' );

	const DEFAULT_MODELS = array(
		'anthropic'    => 'claude-opus-4-8',
		'openai'       => 'gpt-4o',
		'gemini'       => 'gemini-3.6-flash',
		'wordpress_ai' => 'auto',
	);

	/**
	 * Retired model ids mapped to their replacement, so sites connected before
	 * a deprecation do not keep sending a dead model id.
	 */
	const RETIRED_MODELS = array(
		'gemini-2.0-flash'      => 'gemini-3.6-flash',
		'gemini-2.0-flash-lite' => 'gemini-3.6-flash-lite',
	);

	/**
	 * Selectable models per provider. The first item is the default.
	 */
	const MODEL_LISTS = array(
		'anthropic'    => array(
			array(
				'id'    => 'claude-opus-4-8',
				'label' => 'Claude Opus 4.8 (Default)',
			),
			array(
				'id'    => 'claude-sonnet-4-6',
				'label' => 'Claude Sonnet 4.6',
			),
			array(
				'id'    => 'claude-haiku-4-5-20251001',
				'label' => 'Claude Haiku 4.5',
			),
			array(
				'id'    => 'claude-fable-5',
				'label' => 'Claude Fable 5',
			),
			array(
				'id'    => 'claude-opus-4-6',
				'label' => 'Claude Opus 4.6',
			),
		),
		'openai'       => array(
			array(
				'id'    => 'gpt-4o',
				'label' => 'GPT-4o (Default)',
			),
			array(
				'id'    => 'gpt-4o-mini',
				'label' => 'GPT-4o Mini',
			),
			array(
				'id'    => 'gpt-4.1',
				'label' => 'GPT-4.1',
			),
			array(
				'id'    => 'gpt-4.1-mini',
				'label' => 'GPT-4.1 Mini',
			),
			array(
				'id'    => 'gpt-4.1-nano',
				'label' => 'GPT-4.1 Nano',
			),
			array(
				'id'    => 'o4-mini',
				'label' => 'o4 Mini',
			),
			array(
				'id'    => 'o3',
				'label' => 'o3',
			),
		),
		'gemini'       => array(
			array(
				'id'    => 'gemini-3.6-flash',
				'label' => 'Gemini 3.6 Flash (Default)',
			),
			array(
				'id'    => 'gemini-2.5-flash',
				'label' => 'Gemini 2.5 Flash',
			),
			array(
				'id'    => 'gemini-2.5-pro',
				'label' => 'Gemini 2.5 Pro',
			),
			array(
				'id'    => 'gemini-2.5-flash-lite',
				'label' => 'Gemini 2.5 Flash Lite',
			),
			array(
				'id'    => 'gemini-3.6-flash-lite',
				'label' => 'Gemini 3.6 Flash Lite',
			),
		),
		'wordpress_ai' => array(
			array(
				'id'    => 'auto',
				'label' => 'WordPress Default Model',
			),
		),
	);

	/**
	 * Effective model id: the given one (or the provider default when empty),
	 * with retired ids remapped to their replacement.
	 *
	 * @param string $slug  Provider slug.
	 * @param string $model Stored model id, may be empty.
	 * @return string
	 */
	public static function resolve( string $slug, string $model = '' ): string {
		if ( '' === $model ) {
			$model = self::DEFAULT_MODELS[ $slug ] ?? '';
		}
		return self::RETIRED_MODELS[ $model ] ?? $model;
	}
}
