<?php
/**
 * Tool policy: decides for each tool call whether it runs without asking
 * (auto), needs a person's approval (ask) or is not available (off).
 *
 * Resolution order (spec §5): per-tool override → per-toolset override →
 * preset → `getwpf_ai/tool_policy` filter → floor. The floor is applied last
 * so neither the UI, stored settings nor a filter can lower it:
 *
 * - destructive and egress tools are never auto;
 * - admin tools are never auto, and off for users without manage_options.
 *
 * Two columns: 'copilot' (the in-plugin assistant, a person is watching) and
 * 'mcp' (external agents), each with its own preset table. Write tools stay
 * auto over MCP in the standard preset (decided 2026-12-04: no change for
 * existing MCP users). Over MCP, ask means off unless an approval queue is
 * available (Pro, D5), because nobody is there to click Approve.
 *
 * Per-tool and per-toolset overrides are a Pro feature (D3): they apply only
 * when the `getwpf_ai/policy_overrides_enabled` filter returns true.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Policy;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Settings\Settings;

/**
 * Policy engine.
 */
final class Policy {

	const TIER_READ        = 'read';
	const TIER_WRITE       = 'write';
	const TIER_DESTRUCTIVE = 'destructive';
	const TIER_EGRESS      = 'egress';
	const TIER_ADMIN       = 'admin';

	const TIERS = array( self::TIER_READ, self::TIER_WRITE, self::TIER_DESTRUCTIVE, self::TIER_EGRESS, self::TIER_ADMIN );

	const AUTO = 'auto';
	const ASK  = 'ask';
	const OFF  = 'off';

	const MODES = array( self::AUTO, self::ASK, self::OFF );

	const CLIENT_COPILOT = 'copilot';
	const CLIENT_MCP     = 'mcp';

	const DEFAULT_PRESET = 'standard';

	/**
	 * Presets for the copilot column (spec §5.2).
	 */
	const PRESETS = array(
		'read_only' => array(
			'read'        => self::AUTO,
			'write'       => self::OFF,
			'destructive' => self::OFF,
			'egress'      => self::OFF,
			'admin'       => self::OFF,
		),
		'standard'  => array(
			'read'        => self::AUTO,
			'write'       => self::ASK,
			'destructive' => self::ASK,
			'egress'      => self::ASK,
			'admin'       => self::OFF,
		),
		'full_auto' => array(
			'read'        => self::AUTO,
			'write'       => self::AUTO,
			'destructive' => self::ASK,
			'egress'      => self::ASK,
			'admin'       => self::ASK,
		),
	);

	/**
	 * Presets for the MCP column (external agents).
	 */
	const MCP_PRESETS = array(
		'read_only' => array(
			'read'        => self::AUTO,
			'write'       => self::OFF,
			'destructive' => self::OFF,
			'egress'      => self::OFF,
			'admin'       => self::OFF,
		),
		'standard'  => array(
			'read'        => self::AUTO,
			'write'       => self::AUTO,
			'destructive' => self::ASK,
			'egress'      => self::ASK,
			'admin'       => self::OFF,
		),
		'full_auto' => array(
			'read'        => self::AUTO,
			'write'       => self::AUTO,
			'destructive' => self::ASK,
			'egress'      => self::ASK,
			'admin'       => self::ASK,
		),
	);

	/**
	 * Strictness order, least strict first.
	 */
	const STRICTNESS = array(
		self::AUTO => 0,
		self::ASK  => 1,
		self::OFF  => 2,
	);

	/**
	 * Mode for one tool call.
	 *
	 * @param string $ability Ability name, e.g. 'mail-mint/delete-contact'.
	 * @param string $tier    Risk tier of the ability.
	 * @param array  $context { client: copilot|mcp, user_id: int, toolset?: string, mcp_client_id?: string }.
	 * @return string auto|ask|off
	 */
	public static function modeFor( string $ability, string $tier, array $context = array() ): string {
		if ( Settings::isKilled() ) {
			return self::OFF; // Kill switch: nothing runs, whatever the filter says.
		}

		$client = isset( $context['client'] ) && self::CLIENT_MCP === $context['client'] ? self::CLIENT_MCP : self::CLIENT_COPILOT;
		$tier   = in_array( $tier, self::TIERS, true ) ? $tier : self::TIER_ADMIN; // Unknown tier: treat as the most dangerous.

		$context['client'] = $client;

		$mode = self::configuredMode( $ability, $tier, $client, isset( $context['toolset'] ) ? (string) $context['toolset'] : '' );

		/**
		 * Change a tool's mode. The floor is applied after this filter, so it
		 * cannot make a destructive, egress or admin tool run without asking.
		 *
		 * @param string $mode    auto|ask|off.
		 * @param string $ability Ability name.
		 * @param array  $context client, user_id, toolset, mcp_client_id, tier.
		 */
		$filtered = apply_filters( 'getwpf_ai/tool_policy', $mode, $ability, $context + array( 'tier' => $tier ) );
		$mode     = in_array( $filtered, self::MODES, true ) ? $filtered : $mode;

		$mode = self::applyFloor( $mode, $tier, isset( $context['user_id'] ) ? (int) $context['user_id'] : 0 );

		if ( self::CLIENT_MCP === $client ) {
			// Client scope and toolsets (Pro): only ever stricter.
			$mode = \GetWPF\AICore\Mcp\Clients::restrict( $mode, $ability, $tier );
		}

		if ( self::CLIENT_MCP === $client && self::ASK === $mode && ! self::approvalQueueAvailable() ) {
			// Nobody can click Approve for an external agent without the queue.
			$mode = self::OFF;
		}

		return $mode;
	}

	/**
	 * Mode from settings (override → toolset → preset), before filter and floor.
	 *
	 * @param string $ability Ability name.
	 * @param string $tier    Tier.
	 * @param string $client  copilot|mcp.
	 * @param string $toolset Toolset id or ''.
	 * @return string
	 */
	public static function configuredMode( string $ability, string $tier, string $client, string $toolset = '' ): string {
		$policy = self::stored();

		if ( self::overridesEnabled() ) {
			$column = isset( $policy[ $client ] ) && is_array( $policy[ $client ] ) ? $policy[ $client ] : array();
			if ( isset( $column['tools'][ $ability ] ) && in_array( $column['tools'][ $ability ], self::MODES, true ) ) {
				return $column['tools'][ $ability ];
			}
			if ( '' !== $toolset && isset( $column['toolsets'][ $toolset ][ $tier ] ) && in_array( $column['toolsets'][ $toolset ][ $tier ], self::MODES, true ) ) {
				return $column['toolsets'][ $toolset ][ $tier ];
			}
		}

		$presets = self::CLIENT_MCP === $client ? self::MCP_PRESETS : self::PRESETS;
		return $presets[ self::preset() ][ $tier ];
	}

	/**
	 * Apply the floor: destructive/egress never auto; admin never auto and
	 * off for users without manage_options.
	 *
	 * @param string $mode    Mode.
	 * @param string $tier    Tier.
	 * @param int    $user_id User the call runs as.
	 * @return string
	 */
	public static function applyFloor( string $mode, string $tier, int $user_id = 0 ): string {
		if ( in_array( $tier, array( self::TIER_DESTRUCTIVE, self::TIER_EGRESS, self::TIER_ADMIN ), true ) && self::AUTO === $mode ) {
			$mode = self::ASK;
		}
		if ( self::TIER_ADMIN === $tier && ! self::userCan( $user_id, 'manage_options' ) ) {
			$mode = self::OFF;
		}
		return $mode;
	}

	/**
	 * Lowest mode the floor allows for a tier (what "always allow" may set).
	 *
	 * @param string $tier Tier.
	 * @return string
	 */
	public static function floorFor( string $tier ): string {
		// Only read and write may run without asking; unknown tiers count as admin.
		return in_array( $tier, array( self::TIER_READ, self::TIER_WRITE ), true ) ? self::AUTO : self::ASK;
	}

	/**
	 * Active preset name.
	 *
	 * @return string
	 */
	public static function preset(): string {
		$preset = isset( self::stored()['preset'] ) ? (string) self::stored()['preset'] : self::DEFAULT_PRESET;
		return isset( self::PRESETS[ $preset ] ) ? $preset : self::DEFAULT_PRESET;
	}

	/**
	 * Save the preset.
	 *
	 * @param string $preset Preset name.
	 * @return bool
	 */
	public static function setPreset( string $preset ): bool {
		if ( ! isset( self::PRESETS[ $preset ] ) ) {
			return false;
		}
		$policy           = self::stored();
		$policy['preset'] = $preset;
		self::store( $policy );
		return true;
	}

	/**
	 * Set or clear a per-tool override (Pro). The value is clamped to the
	 * floor, so "always allow" cannot make a destructive tool auto.
	 *
	 * @param string      $client  copilot|mcp.
	 * @param string      $ability Ability name.
	 * @param string      $tier    Tier of the ability.
	 * @param string|null $mode    auto|ask|off, or null to clear.
	 * @return bool
	 */
	public static function setToolOverride( string $client, string $ability, string $tier, $mode ): bool {
		if ( ! self::overridesEnabled() || ! in_array( $client, array( self::CLIENT_COPILOT, self::CLIENT_MCP ), true ) ) {
			return false;
		}
		$policy = self::stored();
		if ( null === $mode ) {
			unset( $policy[ $client ]['tools'][ $ability ] );
		} else {
			if ( ! in_array( $mode, self::MODES, true ) ) {
				return false;
			}
			if ( self::STRICTNESS[ $mode ] < self::STRICTNESS[ self::floorFor( $tier ) ] ) {
				$mode = self::floorFor( $tier );
			}
			$policy[ $client ]['tools'][ $ability ] = $mode;
		}
		self::store( $policy );
		return true;
	}

	/**
	 * Set or clear a per-toolset, per-tier override (Pro).
	 *
	 * @param string      $client  copilot|mcp.
	 * @param string      $toolset Toolset id.
	 * @param string      $tier    Tier.
	 * @param string|null $mode    auto|ask|off, or null to clear.
	 * @return bool
	 */
	public static function setToolsetOverride( string $client, string $toolset, string $tier, $mode ): bool {
		if ( ! self::overridesEnabled() || ! in_array( $client, array( self::CLIENT_COPILOT, self::CLIENT_MCP ), true ) || ! in_array( $tier, self::TIERS, true ) ) {
			return false;
		}
		$policy = self::stored();
		if ( null === $mode ) {
			unset( $policy[ $client ]['toolsets'][ $toolset ][ $tier ] );
		} else {
			if ( ! in_array( $mode, self::MODES, true ) ) {
				return false;
			}
			if ( self::STRICTNESS[ $mode ] < self::STRICTNESS[ self::floorFor( $tier ) ] ) {
				$mode = self::floorFor( $tier );
			}
			$policy[ $client ]['toolsets'][ $toolset ][ $tier ] = $mode;
		}
		self::store( $policy );
		return true;
	}

	/**
	 * Whether per-tool/toolset overrides are enabled (Pro, D3).
	 *
	 * @return bool
	 */
	public static function overridesEnabled(): bool {
		return (bool) apply_filters( 'getwpf_ai/policy_overrides_enabled', false );
	}

	/**
	 * Whether an MCP approval queue exists (Pro, D5). Without it, ask over MCP is off.
	 *
	 * @return bool
	 */
	public static function approvalQueueAvailable(): bool {
		return (bool) apply_filters( 'getwpf_ai/approval_queue_available', false );
	}

	/**
	 * Stored policy block of the settings.
	 *
	 * @return array
	 */
	public static function stored(): array {
		$all = Settings::all();
		return isset( $all['policy'] ) && is_array( $all['policy'] ) ? $all['policy'] : array();
	}

	/**
	 * Save the policy block.
	 *
	 * @param array $policy Policy.
	 * @return void
	 */
	private static function store( array $policy ) {
		$all           = Settings::all();
		$all['policy'] = $policy;
		Settings::save( $all );
	}

	/**
	 * Capability check for a user id (0 = current user).
	 *
	 * @param int    $user_id User id.
	 * @param string $cap     Capability.
	 * @return bool
	 */
	private static function userCan( int $user_id, string $cap ): bool {
		if ( $user_id > 0 && function_exists( 'user_can' ) ) {
			return user_can( $user_id, $cap );
		}
		return function_exists( 'current_user_can' ) && current_user_can( $cap );
	}
}
