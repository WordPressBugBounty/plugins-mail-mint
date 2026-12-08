<?php
/**
 * Enforcement point of the tool policy for a plugin's abilities.
 *
 * A plugin wraps each ability's permission_callback with permission(), so a
 * tool whose mode is off is hidden from every tool list and refused on
 * execute (WP_Ability::execute() checks permissions first).
 *
 * The client column is chosen by who runs the call: the in-plugin copilot
 * wraps its listing and execution in withClient('copilot'); everything else
 * (MCP servers, the Abilities REST endpoint, other plugins) counts as an
 * external agent and uses the stricter 'mcp' column, so a path nobody
 * thought of never gets the copilot's ask-and-approve treatment for free.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Policy;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Security\Access;
use GetWPF\AICore\Settings\Settings;

/**
 * Policy gate.
 */
final class Gate {

	/**
	 * Client of the call in progress, or null for an external agent.
	 *
	 * @var string|null
	 */
	private static $client = null;

	/**
	 * Run a callback as the given client and restore the previous one.
	 *
	 * @param string   $client copilot|mcp.
	 * @param callable $fn     Callback.
	 * @return mixed The callback's return value.
	 * @throws \Throwable Whatever the callback throws, after restoring the client.
	 */
	public static function withClient( string $client, callable $fn ) {
		$previous     = self::$client;
		self::$client = Policy::CLIENT_COPILOT === $client ? Policy::CLIENT_COPILOT : Policy::CLIENT_MCP;
		try {
			$result = $fn();
		} catch ( \Throwable $e ) {
			self::$client = $previous;
			throw $e;
		}
		self::$client = $previous;
		return $result;
	}

	/**
	 * Client of the call in progress.
	 *
	 * @return string copilot|mcp
	 */
	public static function client(): string {
		return null === self::$client ? Policy::CLIENT_MCP : self::$client;
	}

	/**
	 * Mode of an ability for the current client and user.
	 *
	 * @param object|string $ability WP_Ability or ability name.
	 * @param array         $context Extra context for the policy (toolset, mcp_client_id).
	 * @return string auto|ask|off
	 */
	public static function mode( $ability, array $context = array() ): string {
		$name = is_object( $ability ) && method_exists( $ability, 'get_name' ) ? $ability->get_name() : (string) $ability;

		$tier = Tiers::of( $ability );
		$mode = Policy::modeFor(
			$name,
			$tier,
			$context + array(
				'client'  => self::client(),
				'user_id' => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
			)
		);

		// The person allowed this tool for the conversation (floor-capped, so
		// only read/write tools ever reach here).
		if ( Policy::ASK === $mode && Policy::CLIENT_COPILOT === self::client() && ConversationGrants::allows( $name ) ) {
			$mode = Policy::AUTO;
		}

		// Taint rule: after reading user-submitted content in this turn, the
		// copilot asks before any write, even in Full auto (and despite a grant).
		if ( Policy::AUTO === $mode && Policy::TIER_WRITE === $tier && Policy::CLIENT_COPILOT === self::client() && Taint::active() ) {
			$mode = Policy::ASK;
		}
		return $mode;
	}

	/**
	 * Wrap a permission_callback so tools that are off are not permitted.
	 *
	 * @param string        $name     Ability name.
	 * @param mixed         $original Original permission callback; a non-callable value is used as the result (null = allowed).
	 * @param string        $tier     Tier of the ability.
	 * @param callable|null $allow    Optional fn( $mode, $tier, $client, $name ): bool that may
	 *                                still permit an off tool (a plugin's legacy opt-in); null = never.
	 * @return callable
	 */
	public static function permission( string $name, $original, string $tier, $allow = null ): callable {
		return static function ( $input = null ) use ( $name, $original, $tier, $allow ) {
			if ( ! Settings::isKilled() && ! Access::canUse() ) {
				return Access::denied(); // Gate 1: the user may not use the assistant at all.
			}

			if ( is_callable( $original ) ) {
				$permitted = call_user_func( $original, $input );
			} else {
				$permitted = null === $original ? true : $original;
			}
			if ( true !== $permitted ) {
				return $permitted;
			}

			$client = self::client();
			$mode   = Policy::modeFor(
				$name,
				$tier,
				array(
					'client'  => $client,
					'user_id' => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
				)
			);

			if ( Policy::ASK === $mode && Policy::CLIENT_MCP === $client ) {
				// External agent: a human approves through the queue (Pro), never the agent itself.
				return \GetWPF\AICore\Mcp\Approvals::gate( $name, $input );
			}
			if ( Policy::OFF !== $mode ) {
				return true;
			}
			if ( is_callable( $allow ) && true === call_user_func( $allow, $mode, $tier, $client, $name ) ) {
				return true;
			}
			return self::refusal( $name, $client );
		};
	}

	/**
	 * Error returned for a tool that is off.
	 *
	 * @param string $name   Ability name.
	 * @param string $client copilot|mcp.
	 * @return \WP_Error
	 */
	public static function refusal( string $name, string $client ): \WP_Error {
		if ( Settings::isKilled() ) {
			return new \WP_Error(
				'ai_disabled',
				sprintf( 'Tool "%s" is unavailable: all AI features are turned off on this site.', $name ),
				array( 'status' => 403 )
			);
		}

		$message = Policy::CLIENT_MCP === $client
			? sprintf( 'Tool "%s" is turned off for external AI agents by the site\'s AI permissions.', $name )
			: sprintf( 'Tool "%s" is turned off by the site\'s AI permissions.', $name );

		return new \WP_Error( 'policy_off', $message, array( 'status' => 403 ) );
	}
}
