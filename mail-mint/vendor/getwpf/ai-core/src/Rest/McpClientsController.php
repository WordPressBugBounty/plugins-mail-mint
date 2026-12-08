<?php
/**
 * REST: MCP clients (spec §12, Pro).
 *
 *   GET    getwpf/v1/mcp/clients        list (+ endpoint URL, scopes, toolsets)
 *   POST   getwpf/v1/mcp/clients        create an Application Password client
 *   POST   getwpf/v1/mcp/clients/{id}   change name, scope, toolsets, rate limit
 *   DELETE getwpf/v1/mcp/clients/{id}   revoke
 *
 * Listing works in Free (so the screen can show what is connected); changes
 * need `getwpf_ai/mcp_clients_enabled`.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Rest;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Mcp\Clients;
use GetWPF\AICore\Mcp\Server;
use GetWPF\AICore\Toolsets\Registry;

/**
 * MCP clients controller.
 */
final class McpClientsController {

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public static function register() {
		$admin = array( SettingsController::class, 'canManage' );
		register_rest_route(
			SettingsController::NAMESPACE_V1,
			'/mcp/clients',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'index' ),
					'permission_callback' => $admin,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'create' ),
					'permission_callback' => $admin,
				),
			)
		);
		register_rest_route(
			SettingsController::NAMESPACE_V1,
			'/mcp/clients/(?P<id>[A-Za-z0-9:_-]+)',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'update' ),
					'permission_callback' => $admin,
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( __CLASS__, 'revoke' ),
					'permission_callback' => $admin,
				),
			)
		);
	}

	/**
	 * GET list.
	 *
	 * @return \WP_REST_Response
	 */
	public static function index() {
		$toolsets = array();
		foreach ( Registry::instance()->all() as $id => $toolset ) {
			if ( Clients::CORE_TOOLSET !== $id ) {
				$toolsets[] = array(
					'id'    => $id,
					'label' => isset( $toolset['label'] ) ? (string) $toolset['label'] : $id,
				);
			}
		}
		return rest_ensure_response(
			array(
				'enabled'  => Clients::enabled(),
				'endpoint' => Server::url(),
				'scopes'   => Clients::SCOPES,
				'toolsets' => $toolsets,
				'clients'  => array_values( array_map( array( Clients::class, 'present' ), Clients::all() ) ),
			)
		);
	}

	/**
	 * POST create.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function create( $request ) {
		$locked = self::locked();
		if ( $locked ) {
			return $locked;
		}
		$result = Clients::create(
			array(
				'name'       => $request->get_param( 'name' ),
				'user_id'    => $request->get_param( 'user_id' ) ? (int) $request->get_param( 'user_id' ) : get_current_user_id(),
				'scope'      => $request->get_param( 'scope' ),
				'toolsets'   => (array) $request->get_param( 'toolsets' ),
				'rate_limit' => (int) $request->get_param( 'rate_limit' ),
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$result['client']   = Clients::present( $result['client'] );
		$result['endpoint'] = Server::url();
		return rest_ensure_response( $result );
	}

	/**
	 * POST update.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function update( $request ) {
		$locked = self::locked();
		if ( $locked ) {
			return $locked;
		}
		$fields = array();
		foreach ( array( 'name', 'scope', 'toolsets', 'rate_limit' ) as $key ) {
			if ( null !== $request->get_param( $key ) ) {
				$fields[ $key ] = $request->get_param( $key );
			}
		}
		$client = Clients::update( (string) $request['id'], $fields );
		return is_wp_error( $client ) ? $client : rest_ensure_response( Clients::present( $client ) );
	}

	/**
	 * DELETE revoke.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function revoke( $request ) {
		$locked = self::locked();
		if ( $locked ) {
			return $locked;
		}
		if ( ! Clients::revoke( (string) $request['id'] ) ) {
			return new \WP_Error( 'not_found', __( 'Client not found.', 'getwpf-ai' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( array( 'revoked' => true ) );
	}

	/**
	 * Error when scoped clients are not enabled.
	 *
	 * @return \WP_Error|null
	 */
	private static function locked() {
		return Clients::enabled() ? null : new \WP_Error(
			'pro_required',
			__( 'Scoped MCP clients need a Pro license.', 'getwpf-ai' ),
			array( 'status' => 403 )
		);
	}
}
