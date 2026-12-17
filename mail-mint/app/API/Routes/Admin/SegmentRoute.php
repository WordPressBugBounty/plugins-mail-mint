<?php
/**
 * Segment REST Route (Free)
 *
 * Handles API route registration for segment field-types and preview contact filtering.
 *
 * @package Mint\MRM\Admin\API\Routes
 * @since 1.25.0
 */

namespace Mint\MRM\Admin\API\Routes;

use Mint\MRM\Admin\API\Controllers\SegmentController;
use WP_REST_Server;
use Mint\MRM\Utilities\Helper\PermissionManager;

/**
 * Handle Segment module field-types and contact filter preview endpoints.
 *
 * @package Mint\MRM\Admin\API\Routes
 * @since 1.25.0
 */
class SegmentRoute extends AdminRoute {

	/**
	 * Route base.
	 *
	 * @var string
	 * @since 1.25.0
	 */
	protected $rest_base = 'segments';

	/**
	 * SegmentController instance.
	 *
	 * @var SegmentController
	 */
	protected $controller;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->controller = new SegmentController();
	}

	/**
	 * Register API routes for segment filtering and field types.
	 *
	 * @return void
	 * @since 1.25.0
	 */
	public function register_routes() {
		// Get current segment contacts preview.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/contacts',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array(
						$this->controller,
						'get_preview_contacts',
					),
					'permission_callback' => PermissionManager::current_user_can( 'mint_read_contacts' ),
				),
			)
		);

		// Get segmentation field types.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/field-types',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array(
						$this->controller,
						'retrieve_available_field_types',
					),
					'permission_callback' => PermissionManager::current_user_can( 'mint_read_contacts' ),
				),
			)
		);

		// Products for the purchase rows: parents only, any stock status, 20 a page (spec 0006).
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/options/products',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array(
						$this->controller,
						'get_purchase_products',
					),
					'permission_callback' => PermissionManager::current_user_can( 'mint_read_contacts' ),
					'args'                => array(
						'search' => array(
							'type'    => 'string',
							'default' => '',
						),
						'page'   => array(
							'type'    => 'integer',
							'minimum' => 1,
							'default' => 1,
						),
					),
				),
			)
		);

		// The variations of one variable product, 20 a page, with their own search (spec 0006).
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/options/variations',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array(
						$this->controller,
						'get_purchase_variations',
					),
					'permission_callback' => PermissionManager::current_user_can( 'mint_read_contacts' ),
					'args'                => array(
						'product_id' => array(
							'required' => true,
							'type'     => 'integer',
							'minimum'  => 1,
						),
						'search'     => array(
							'type'    => 'string',
							'default' => '',
						),
						'page'       => array(
							'type'    => 'integer',
							'minimum' => 1,
							'default' => 1,
						),
					),
				),
			)
		);

		// Labels of the values a saved purchase row picked, and which of them no longer exist (spec 0006).
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/options/labels',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array(
						$this->controller,
						'get_purchase_labels',
					),
					'permission_callback' => PermissionManager::current_user_can( 'mint_read_contacts' ),
					'args'                => array(
						'field' => array(
							'required' => true,
							'type'     => 'string',
							'enum'     => array( 'purchased_products', 'product_purchase_count', 'purchased_categories', 'purchased_tags', 'used_coupons', 'purchased_attributes' ),
						),
						'ids'   => array(
							'required' => true,
							'type'     => 'array',
							'maxItems' => 50,
						),
					),
				),
			)
		);

		// Values of the global attributes, 20 a page, for the attribute row (spec 0006).
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/options/attributes',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array(
						$this->controller,
						'get_purchase_attributes',
					),
					'permission_callback' => PermissionManager::current_user_can( 'mint_read_contacts' ),
					'args'                => array(
						'search' => array(
							'type'    => 'string',
							'default' => '',
						),
						'page'   => array(
							'type'    => 'integer',
							'minimum' => 1,
							'default' => 1,
						),
					),
				),
			)
		);

		// Countries, or one country's states, for the place rows (spec 0006).
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/options/places',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array(
						$this->controller,
						'get_purchase_places',
					),
					'permission_callback' => PermissionManager::current_user_can( 'mint_read_contacts' ),
					'args'                => array(
						'country' => array(
							'type'    => 'string',
							'default' => '',
						),
					),
				),
			)
		);

		// Payment or shipping methods a purchase row can pick (spec 0006).
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/options/methods',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array(
						$this->controller,
						'get_purchase_methods',
					),
					'permission_callback' => PermissionManager::current_user_can( 'mint_read_contacts' ),
					'args'                => array(
						'kind' => array(
							'required' => true,
							'type'     => 'string',
							'enum'     => array( 'payment', 'shipping' ),
						),
					),
				),
			)
		);
	}
}
