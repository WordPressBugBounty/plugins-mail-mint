<?php
/**
 * ToolNames: the one wire encoding for tool names.
 *
 * Ability names contain a slash ('mail-mint/list-orders') but every provider
 * only accepts [a-zA-Z0-9_-] in function names, so '/' travels as '__'.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Providers;

defined( 'ABSPATH' ) || exit;

/**
 * Tool name encoder/decoder.
 */
final class ToolNames {

	/**
	 * Ability name to provider wire name.
	 *
	 * @param string $ability_name Ability name, e.g. 'mail-mint/list-orders'.
	 * @return string
	 */
	public static function wire( string $ability_name ): string {
		return str_replace( '/', '__', $ability_name );
	}

	/**
	 * Provider wire name back to ability name.
	 *
	 * @param string $wire_name Wire name, e.g. 'mail-mint__list-orders'.
	 * @return string
	 */
	public static function ability( string $wire_name ): string {
		return str_replace( '__', '/', $wire_name );
	}
}
