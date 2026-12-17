<?php
/**
 * Custom events REST API route
 *
 * Registers /mrm/v1/events.
 *
 * @package /app/API/Routes/Admin
 * @since   1.33.0
 */

namespace Mint\MRM\Admin\API\Routes;

use Mint\MRM\Admin\API\Controllers\EventController;
use Mint\MRM\Utilities\Helper\PermissionManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class EventRoute
 *
 * @package Mint\MRM\Admin\API\Routes
 * @since   1.33.0
 */
class EventRoute extends AdminRoute {

	/**
	 * Route base.
	 *
	 * @var string
	 * @since 1.33.0
	 */
	protected $rest_base = 'events';

	/**
	 * Controller instance.
	 *
	 * @var EventController
	 * @since 1.33.0
	 */
	protected $controller;

	/**
	 * Register the events routes.
	 *
	 * @return void
	 * @since 1.33.0
	 */
	public function register_routes() {
		$this->controller = new EventController();

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this->controller, 'record_event' ),
					'permission_callback' => array( $this->controller, 'can_record' ),
				),
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this->controller, 'list_for_contact' ),
					'permission_callback' => PermissionManager::current_user_can( 'mint_manage_contacts' ),
					'args'                => array(
						'contact_id' => array(
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'page'       => array(
							'default'           => 1,
							'sanitize_callback' => 'absint',
						),
						'per_page'   => array(
							'default'           => 20,
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/names',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this->controller, 'names' ),
					'permission_callback' => PermissionManager::current_user_can( 'mint_manage_contacts' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/properties',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this->controller, 'property_keys' ),
					'permission_callback' => PermissionManager::current_user_can( 'mint_manage_contacts' ),
				),
			)
		);
	}
}
