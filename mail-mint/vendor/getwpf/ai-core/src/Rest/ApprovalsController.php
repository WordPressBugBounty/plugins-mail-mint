<?php
/**
 * REST: MCP approval queue (spec §12, Pro).
 *
 *   GET  getwpf/v1/ai/approvals?status=pending   list
 *   POST getwpf/v1/ai/approvals  { id, decision: approve|deny }
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Rest;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Mcp\Approvals;

/**
 * Approvals controller.
 */
final class ApprovalsController {

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public static function register() {
		$admin = array( SettingsController::class, 'canManage' );
		register_rest_route(
			SettingsController::NAMESPACE_V1,
			'/ai/approvals',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'index' ),
					'permission_callback' => $admin,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'decide' ),
					'permission_callback' => $admin,
				),
			)
		);
	}

	/**
	 * GET list.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function index( $request ) {
		$status = sanitize_key( (string) $request->get_param( 'status' ) );
		$rows   = Approvals::query( $status, 100 );
		foreach ( $rows as &$row ) {
			$row['args']   = json_decode( (string) $row['args'], true );
			$row['result'] = null === $row['result'] ? null : json_decode( (string) $row['result'], true );
			unset( $row['call_hash'] );
		}
		unset( $row );
		return rest_ensure_response(
			array(
				'available' => Approvals::available(),
				'pending'   => Approvals::pendingCount(),
				'items'     => $rows,
			)
		);
	}

	/**
	 * POST decide.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function decide( $request ) {
		if ( ! Approvals::available() ) {
			return new \WP_Error( 'pro_required', __( 'The approval queue needs a Pro license.', 'getwpf-ai' ), array( 'status' => 403 ) );
		}
		$decision = (string) $request->get_param( 'decision' );
		if ( ! in_array( $decision, array( 'approve', 'deny' ), true ) ) {
			return new \WP_Error( 'invalid_decision', 'decision must be approve or deny.', array( 'status' => 400 ) );
		}
		$row = Approvals::decide( (string) $request->get_param( 'id' ), $decision );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		unset( $row['call_hash'] );
		return rest_ensure_response( $row );
	}
}
