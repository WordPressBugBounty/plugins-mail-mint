<?php
/**
 * tools/list_changed over a stateless HTTP transport (spec §7.2).
 *
 * The MCP adapter answers POST only (no SSE stream), so the server cannot push
 * notifications/tools/list_changed. Instead, when the policy, toolsets or a
 * client's scope change, every MCP session is ended. Per the MCP Streamable
 * HTTP rules a client whose session is gone starts a new one, and that new
 * session lists the tools again, so it sees the change on its next call.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Mcp;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Settings\Settings;

/**
 * Ends MCP sessions when the tool list changes.
 */
final class ListChanged {

	/**
	 * User meta where the MCP adapter keeps sessions.
	 */
	const SESSION_META_KEY = 'mcp_adapter_sessions';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'update_option_' . Settings::OPTION, array( __CLASS__, 'onSettingsUpdate' ), 10, 2 );
	}

	/**
	 * Settings saved: end sessions when the policy block changed.
	 *
	 * @param mixed $old Old value.
	 * @param mixed $new New value.
	 * @return void
	 */
	public static function onSettingsUpdate( $old, $new ) {
		$before = is_array( $old ) && isset( $old['policy'] ) ? $old['policy'] : null;
		$after  = is_array( $new ) && isset( $new['policy'] ) ? $new['policy'] : null;
		$killed = static function ( $v ) {
			return is_array( $v ) && ! empty( $v['killed'] );
		};
		if ( $before !== $after || $killed( $old ) !== $killed( $new ) ) {
			self::bump();
		}
	}

	/**
	 * End every MCP session on the site.
	 *
	 * @return void
	 */
	public static function bump() {
		delete_metadata( 'user', 0, self::SESSION_META_KEY, '', true );

		/**
		 * The MCP tool list changed and sessions were ended.
		 */
		do_action( 'getwpf_ai/mcp_list_changed' );
	}
}
