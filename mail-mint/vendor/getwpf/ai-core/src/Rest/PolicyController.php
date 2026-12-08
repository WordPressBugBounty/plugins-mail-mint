<?php
/**
 * REST: tool policy (manage_options).
 *
 * - GET  getwpf/v1/ai/catalog  every registered tool with plugin, tier and its
 *   configured and effective mode for the copilot and MCP columns.
 * - GET  getwpf/v1/ai/policy   preset, presets, overrides and feature flags.
 * - POST getwpf/v1/ai/policy   { preset } and/or { client, tool, mode|null }
 *   (tool overrides need Pro: getwpf_ai/policy_overrides_enabled).
 *
 * Until toolsets arrive (M3) the catalog groups tools by plugin.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Rest;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Agent\Impact;
use GetWPF\AICore\Policy\Policy;
use GetWPF\AICore\Policy\Tiers;

/**
 * Policy routes.
 */
final class PolicyController {

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public static function register() {
		$admin = array( SettingsController::class, 'canManage' );
		register_rest_route(
			SettingsController::NAMESPACE_V1,
			'/ai/catalog',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'catalog' ),
				'permission_callback' => $admin,
			)
		);
		register_rest_route(
			SettingsController::NAMESPACE_V1,
			'/ai/policy',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'getPolicy' ),
					'permission_callback' => $admin,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'savePolicy' ),
					'permission_callback' => $admin,
				),
			)
		);
	}

	/**
	 * GET catalog.
	 *
	 * @return array{preset: string, tools: array}
	 */
	public static function catalog() {
		$abilities = function_exists( 'wp_get_abilities' ) ? wp_get_abilities() : array();
		$tools     = array();
		$user_id   = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;

		foreach ( $abilities as $ability ) {
			$name = $ability->get_name();
			if ( null === Tiers::lookup( $name ) && ! in_array( $ability->get_meta_item( Tiers::META_KEY, null ), Policy::TIERS, true ) ) {
				continue; // Not one of our tools.
			}
			$tier  = Tiers::of( $ability );
			$slash = strpos( $name, '/' );
			$row   = array(
				'name'        => $name,
				'label'       => (string) $ability->get_label(),
				'description' => (string) $ability->get_description(),
				'plugin'      => false === $slash ? '' : substr( $name, 0, $slash ),
				'tier'        => $tier,
				'floor'       => Policy::floorFor( $tier ),
				'toolset'     => (string) \GetWPF\AICore\Toolsets\Registry::instance()->toolsetOf( $name ),
			);
			foreach ( array( Policy::CLIENT_COPILOT, Policy::CLIENT_MCP ) as $client ) {
				$row[ $client ] = array(
					'configured' => Policy::configuredMode( $name, $tier, $client ),
					'effective'  => Policy::modeFor(
						$name,
						$tier,
						array(
							'client'  => $client,
							'user_id' => $user_id,
						)
					),
				);
			}
			$tools[] = $row;
		}

		usort(
			$tools,
			static function ( $a, $b ) {
				return array( $a['plugin'], array_search( $a['tier'], Policy::TIERS, true ), $a['name'] ) <=> array( $b['plugin'], array_search( $b['tier'], Policy::TIERS, true ), $b['name'] );
			}
		);

		$toolsets = array();
		foreach ( \GetWPF\AICore\Toolsets\Registry::instance()->all() as $id => $toolset ) {
			$toolsets[] = array(
				'id'      => $id,
				'label'   => $toolset['label'],
				'owner'   => $toolset['owner'],
				'summary' => $toolset['summary'],
			);
		}

		return array(
			'preset'   => Policy::preset(),
			'tools'    => $tools,
			'toolsets' => $toolsets,
		);
	}

	/**
	 * GET policy.
	 *
	 * @return array
	 */
	public static function getPolicy() {
		$stored = Policy::stored();
		return array(
			'preset'                   => Policy::preset(),
			'presets'                  => array(
				'copilot' => Policy::PRESETS,
				'mcp'     => Policy::MCP_PRESETS,
			),
			// Objects in JSON even when empty ({} not []).
			'overrides'                => array(
				'copilot' => (object) ( isset( $stored['copilot']['tools'] ) ? (array) $stored['copilot']['tools'] : array() ),
				'mcp'     => (object) ( isset( $stored['mcp']['tools'] ) ? (array) $stored['mcp']['tools'] : array() ),
			),
			'overrides_enabled'        => Policy::overridesEnabled(),
			'approval_queue_available' => Policy::approvalQueueAvailable(),
			// Approvals affecting more records than this ask the user to
			// type the number. 0 = never.
			'bulk_threshold'           => Impact::threshold(),
			'bulk_threshold_default'   => Impact::DEFAULT_THRESHOLD,
		);
	}

	/**
	 * POST policy.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function savePolicy( $request ) {
		$body = $request->get_json_params();
		$body = is_array( $body ) ? $body : (array) $request->get_body_params();

		if ( isset( $body['preset'] ) && ! isset( Policy::PRESETS[ (string) $body['preset'] ] ) ) {
			return new \WP_Error( 'invalid_preset', __( 'preset must be read_only, standard or full_auto.', 'getwpf-ai' ), array( 'status' => 400 ) );
		}
		if ( isset( $body['bulk_threshold'] ) && ( ! is_numeric( $body['bulk_threshold'] ) || (int) $body['bulk_threshold'] < 0 || (int) $body['bulk_threshold'] > 1000000 ) ) {
			return new \WP_Error( 'invalid_bulk_threshold', __( 'bulk_threshold must be a whole number from 0 to 1000000.', 'getwpf-ai' ), array( 'status' => 400 ) );
		}
		if ( isset( $body['tool'] ) ) {
			if ( ! Policy::overridesEnabled() ) {
				return new \WP_Error( 'overrides_pro', __( 'Per-tool permissions are part of the Pro plan.', 'getwpf-ai' ), array( 'status' => 403 ) );
			}
			$client = isset( $body['client'] ) ? (string) $body['client'] : '';
			$mode   = array_key_exists( 'mode', $body ) ? $body['mode'] : null;
			if ( ! in_array( $client, array( Policy::CLIENT_COPILOT, Policy::CLIENT_MCP ), true ) || ( null !== $mode && ! in_array( $mode, Policy::MODES, true ) ) ) {
				return new \WP_Error( 'invalid_override', __( 'client must be copilot or mcp, and mode auto, ask, off or null.', 'getwpf-ai' ), array( 'status' => 400 ) );
			}
			$tool = (string) $body['tool'];
			if ( null === Tiers::lookup( $tool ) ) {
				return new \WP_Error( 'unknown_tool', __( 'Unknown tool.', 'getwpf-ai' ), array( 'status' => 400 ) );
			}
		}

		if ( isset( $body['preset'] ) ) {
			Policy::setPreset( (string) $body['preset'] );
		}
		if ( isset( $body['bulk_threshold'] ) ) {
			Impact::setThreshold( (int) $body['bulk_threshold'] );
		}
		if ( isset( $tool ) ) {
			Policy::setToolOverride( $client, $tool, Tiers::of( $tool ), $mode );
		}
		return self::getPolicy();
	}
}
