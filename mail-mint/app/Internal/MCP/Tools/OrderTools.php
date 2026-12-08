<?php
/**
 * MCP Order Tools (WooCommerce)
 *
 * Lets the assistant answer person-level commerce questions such as
 * "show me the orders of jane@acme.com" or "what did contact 318 buy":
 *   - list-orders         — a person's orders (or all orders) with filters
 *   - get-order           — one order: items, totals, coupons, refunds
 *   - get-customer-stats  — order count, lifetime value, AOV, top products
 *
 * Registered only when WooCommerce is active. Phone, street address and IP
 * are never sent to the model: they come back as "[hidden]".
 *
 * @package Mint\MRM\Internal\MCP\Tools
 */

namespace Mint\MRM\Internal\MCP\Tools;

defined( 'ABSPATH' ) || exit;

use Mint\MRM\DataBase\Models\ContactModel;
use Mint\MRM\Internal\MCP\Helpers\MCPHelper;
use Mint\MRM\Utilities\Helper\PermissionManager;

class OrderTools {

	/**
	 * Value sent in place of a masked field.
	 */
	const HIDDEN = '[hidden]';

	/**
	 * Largest page a list tool returns.
	 */
	const MAX_PER_PAGE = 50;

	/**
	 * Tool definitions. Empty when WooCommerce is not active.
	 *
	 * @return array
	 */
	public static function definitions(): array {
		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_get_orders' ) ) {
			return [];
		}

		$person = [
			'type'        => 'object',
			'description' => 'Who the orders belong to. Give one of: email, contact_id (Mail Mint contact), user_id (WordPress user). Omit to query all orders.',
			'properties'  => [
				'email'      => [ 'type' => 'string', 'format' => 'email' ],
				'contact_id' => [ 'type' => 'integer' ],
				'user_id'    => [ 'type' => 'integer' ],
			],
		];

		return [
			'mail-mint/list-orders' => [
				'label'       => __( 'List Orders', 'mail-mint' ),
				'description' => 'List WooCommerce orders, newest first, for one person (by email, Mail Mint contact_id or WordPress user_id) or for the whole store. Filter by status and date range. Returns id, date, status, total, currency, item count and WPFunnels funnel attribution. Use get-order for line items. For totals (lifetime value, AOV) call get-customer-stats instead of adding up orders.',
				'input_schema' => [
					'type'       => 'object',
					'properties' => [
						'person'    => $person,
						'status'    => [
							'type'        => 'array',
							'items'       => [ 'type' => 'string' ],
							'description' => 'WooCommerce statuses without the wc- prefix, e.g. ["completed","processing"]. Default: all.',
						],
						'date_from' => [ 'type' => 'string', 'description' => 'YYYY-MM-DD, inclusive.' ],
						'date_to'   => [ 'type' => 'string', 'description' => 'YYYY-MM-DD, inclusive.' ],
						'page'      => [ 'type' => 'integer', 'default' => 1 ],
						'per_page'  => [ 'type' => 'integer', 'default' => 10, 'description' => 'Max 50.' ],
					],
				],
				'execute_callback'    => [ self::class, 'listOrders' ],
				'permission_callback' => [ self::class, 'canReadOrders' ],
				'annotations'         => [ 'readonly' ],
			],

			'mail-mint/get-order' => [
				'label'       => __( 'Get Order', 'mail-mint' ),
				'description' => 'One WooCommerce order in detail: line items, totals, coupons, refunds, payment method, customer name/email, funnel attribution and private admin notes. Phone, street address and IP are hidden.',
				'input_schema' => [
					'type'       => 'object',
					'required'   => [ 'order_id' ],
					'properties' => [
						'order_id' => [ 'type' => 'integer' ],
					],
				],
				'execute_callback'    => [ self::class, 'getOrder' ],
				'permission_callback' => [ self::class, 'canReadOrders' ],
				'annotations'         => [ 'readonly' ],
			],

			'mail-mint/get-customer-stats' => [
				'label'       => __( 'Get Customer Stats', 'mail-mint' ),
				'description' => 'Purchase summary for one person (by email, contact_id or user_id): paid order count, lifetime value (net of refunds), gross_spent (before refunds), average order value, first/last order date, refund total and top 5 products. Counts paid orders (processing, completed) by billing email or the customer\'s account; same numbers as the contact page. A person with no orders gets zeros, not an error. Use it to judge customer value before segmenting or writing to them.',
				'input_schema' => [
					'type'       => 'object',
					'required'   => [ 'person' ],
					'properties' => [
						'person' => $person,
					],
				],
				'execute_callback'    => [ self::class, 'getCustomerStats' ],
				'permission_callback' => [ self::class, 'canReadOrders' ],
				'annotations'         => [ 'readonly' ],
			],
		];
	}

	/**
	 * Order data needs both the Mail Mint contact permission and the
	 * WooCommerce order capability: a Mail Mint role alone must not open
	 * the store's orders.
	 *
	 * @return bool|\WP_Error
	 */
	public static function canReadOrders() {
		$mint = call_user_func( PermissionManager::current_user_can( 'mint_read_contacts' ) );
		if ( true !== $mint ) {
			return $mint;
		}

		if ( ! current_user_can( 'edit_shop_orders' ) && ! current_user_can( 'manage_woocommerce' ) ) {
			return new \WP_Error( 'mail_mint_access_denied', __( 'Sorry, you are not allowed to view orders.', 'mail-mint' ), [ 'status' => 403 ] );
		}

		return true;
	}

	// -----------------------------------------------------------------------
	// Handlers
	// -----------------------------------------------------------------------

	/**
	 * Alias of getwpf/list-orders (ai-core); this local copy is the fallback
	 * when an older ai-core without the commerce toolset is loaded.
	 *
	 * @return array|\WP_Error
	 */
	public static function listOrders( array $params ) {
		if ( self::core() ) {
			return self::legacyPerson( \GetWPF\AICore\Commerce\Woo::listOrders( $params ) );
		}
		return self::localListOrders( $params );
	}

	/**
	 * Alias of getwpf/get-order (ai-core).
	 *
	 * @return array|\WP_Error
	 */
	public static function getOrder( array $params ) {
		if ( self::core() ) {
			return \GetWPF\AICore\Commerce\Woo::getOrder( (int) ( $params['order_id'] ?? 0 ) );
		}
		return self::localGetOrder( $params );
	}

	/**
	 * Alias of getwpf/get-customer-stats (ai-core).
	 *
	 * @return array|\WP_Error
	 */
	public static function getCustomerStats( array $params ) {
		if ( self::core() ) {
			return self::legacyPerson( \GetWPF\AICore\Commerce\Woo::customerStats( isset( $params['person'] ) && is_array( $params['person'] ) ? $params['person'] : [] ) );
		}
		return self::localGetCustomerStats( $params );
	}

	/**
	 * Whether ai-core's commerce toolset is loaded.
	 */
	private static function core(): bool {
		return class_exists( '\\GetWPF\\AICore\\Commerce\\Woo' );
	}

	/**
	 * Keep this tool's person shape: { email, user_id, contact_id }.
	 *
	 * @param array|\WP_Error $result Result.
	 * @return array|\WP_Error
	 */
	private static function legacyPerson( $result ) {
		if ( is_array( $result ) && is_array( $result['person'] ?? null ) ) {
			$result['person'] = [
				'email'      => $result['person']['email'] ?? '',
				'user_id'    => $result['person']['user_id'] ?? null,
				'contact_id' => $result['person']['contact_id'] ?? null,
			];
		}
		return $result;
	}

	/** @return array|\WP_Error */
	private static function localListOrders( array $params ) {
		$query = [
			'type'     => 'shop_order',
			'orderby'  => 'date',
			'order'    => 'DESC',
			'paginate' => true,
		];

		$person = null;
		if ( ! empty( $params['person'] ) && is_array( $params['person'] ) && array_filter( $params['person'] ) ) {
			$person = self::resolvePerson( $params['person'] );
			if ( is_wp_error( $person ) ) {
				return $person;
			}
			$query['customer'] = $person['match'];
		}

		if ( ! empty( $params['status'] ) ) {
			$valid    = array_map(
				static function ( $s ) {
					return str_replace( 'wc-', '', $s );
				},
				array_keys( wc_get_order_statuses() )
			);
			$statuses = array_values( array_intersect( array_map( 'sanitize_key', (array) $params['status'] ), $valid ) );
			if ( empty( $statuses ) ) {
				return MCPHelper::error( 'invalid_status', 'No valid status given. Valid: ' . implode( ', ', $valid ) );
			}
			$query['status'] = $statuses;
		}

		$range = self::dateRange( $params );
		if ( is_wp_error( $range ) ) {
			return $range;
		}
		if ( $range ) {
			$query['date_created'] = $range;
		}

		$page              = max( 1, (int) ( $params['page'] ?? 1 ) );
		$per_page          = min( self::MAX_PER_PAGE, max( 1, (int) ( $params['per_page'] ?? 10 ) ) );
		$query['limit']    = $per_page;
		$query['page']     = $page;

		$result = wc_get_orders( $query );
		$orders = array_map( [ self::class, 'summariseOrder' ], $result->orders );

		return [
			'person'      => $person ? $person['identity'] : null,
			'orders'      => $orders,
			'total'       => (int) $result->total,
			'page'        => $page,
			'per_page'    => $per_page,
			'total_pages' => (int) $result->max_num_pages,
		];
	}

	/** @return array|\WP_Error */
	private static function localGetOrder( array $params ) {
		$order_id = (int) ( $params['order_id'] ?? 0 );
		$order    = $order_id ? wc_get_order( $order_id ) : false;

		if ( ! $order || ! is_a( $order, 'WC_Order' ) || is_a( $order, 'WC_Order_Refund' ) ) {
			return MCPHelper::error( 'not_found', sprintf( 'Order %d not found.', $order_id ) );
		}

		$items = [];
		foreach ( $order->get_items() as $item ) {
			$items[] = [
				'product_id'   => (int) $item->get_product_id(),
				'variation_id' => (int) $item->get_variation_id(),
				'name'         => $item->get_name(),
				'quantity'     => (int) $item->get_quantity(),
				'total'        => (float) $item->get_total(),
			];
		}

		$refunds = [];
		foreach ( $order->get_refunds() as $refund ) {
			$refunds[] = [
				'id'     => (int) $refund->get_id(),
				'amount' => (float) $refund->get_amount(),
				'reason' => $refund->get_reason(),
				'date'   => self::formatDate( $refund->get_date_created() ),
			];
		}

		$notes = [];
		if ( function_exists( 'wc_get_order_notes' ) ) {
			foreach ( wc_get_order_notes( [ 'order_id' => $order_id, 'type' => 'internal', 'limit' => 10 ] ) as $note ) {
				$notes[] = [
					'date'    => self::formatDate( $note->date_created ),
					'content' => wp_strip_all_tags( $note->content ),
				];
			}
		}

		return array_merge(
			self::summariseOrder( $order ),
			[
				'customer'       => [
					'user_id'          => (int) $order->get_customer_id(),
					'first_name'       => $order->get_billing_first_name(),
					'last_name'        => $order->get_billing_last_name(),
					'email'            => $order->get_billing_email(),
					'city'             => $order->get_billing_city(),
					'country'          => $order->get_billing_country(),
					'phone'            => self::mask( $order->get_billing_phone() ),
					'billing_address'  => self::mask( $order->get_billing_address_1() . $order->get_billing_address_2() ),
					'shipping_address' => self::mask( $order->get_shipping_address_1() . $order->get_shipping_address_2() ),
					'ip_address'       => self::mask( $order->get_customer_ip_address() ),
				],
				'items'          => $items,
				'subtotal'       => (float) $order->get_subtotal(),
				'discount_total' => (float) $order->get_discount_total(),
				'shipping_total' => (float) $order->get_shipping_total(),
				'tax_total'      => (float) $order->get_total_tax(),
				'coupons'        => array_values( $order->get_coupon_codes() ),
				'refunds'        => $refunds,
				'refund_total'   => (float) $order->get_total_refunded(),
				'payment_method' => $order->get_payment_method_title(),
				'date_paid'      => self::formatDate( $order->get_date_paid() ),
				'admin_notes'    => $notes,
			]
		);
	}

	/** @return array|\WP_Error */
	private static function localGetCustomerStats( array $params ) {
		$person = self::resolvePerson( isset( $params['person'] ) && is_array( $params['person'] ) ? $params['person'] : [] );
		if ( is_wp_error( $person ) ) {
			return $person;
		}

		$paid_statuses = function_exists( 'wc_get_is_paid_statuses' ) ? wc_get_is_paid_statuses() : [ 'processing', 'completed' ];

		$orders = wc_get_orders(
			[
				'type'     => 'shop_order',
				'customer' => $person['match'],
				'status'   => $paid_statuses,
				'orderby'  => 'date',
				'order'    => 'ASC',
				'limit'    => -1,
			]
		);

		$count    = count( $orders );
		$revenue  = 0.0;
		$refunded = 0.0;
		$products = [];
		$currency = '';

		foreach ( $orders as $order ) {
			$revenue  += (float) $order->get_total();
			$refunded += (float) $order->get_total_refunded();
			$currency  = $order->get_currency();
			foreach ( $order->get_items() as $item ) {
				$pid = (int) $item->get_product_id();
				if ( ! isset( $products[ $pid ] ) ) {
					$products[ $pid ] = [ 'product_id' => $pid, 'name' => $item->get_name(), 'quantity' => 0, 'revenue' => 0.0 ];
				}
				$products[ $pid ]['quantity'] += (int) $item->get_quantity();
				$products[ $pid ]['revenue']  += (float) $item->get_total();
			}
		}

		usort(
			$products,
			static function ( $a, $b ) {
				return $b['revenue'] <=> $a['revenue'];
			}
		);

		$ltv = round( $revenue - $refunded, 2 );

		return [
			'person'           => $person['identity'],
			'paid_order_count' => $count,
			'lifetime_value'   => $ltv,
			'gross_spent'      => round( $revenue, 2 ),
			'average_order'    => $count ? round( $revenue / $count, 2 ) : 0,
			'refund_total'     => round( $refunded, 2 ),
			'currency'         => $currency ? $currency : get_woocommerce_currency(),
			'first_order_date' => $count ? self::formatDate( $orders[0]->get_date_created() ) : null,
			'last_order_date'  => $count ? self::formatDate( $orders[ $count - 1 ]->get_date_created() ) : null,
			'top_products'     => array_slice( $products, 0, 5 ),
			'counted_statuses' => array_values( $paid_statuses ),
		];
	}

	/**
	 * Handler for `mint_mail/ai/contact_summary_commerce`: adds the contact's
	 * WooCommerce history (paid total + 10 most recent orders) to the AI
	 * contact summary.
	 *
	 * @param array  $providers     Provider blocks so far.
	 * @param int    $contact_id    Contact ID.
	 * @param string $contact_email Contact email.
	 * @return array
	 */
	public static function contactSummaryCommerce( $providers, $contact_id, $contact_email ) {
		$providers = is_array( $providers ) ? $providers : [];

		if ( ! function_exists( 'wc_get_orders' ) || ! is_email( $contact_email ) ) {
			return $providers;
		}

		// Another handler (e.g. a future Pro one) already supplied WooCommerce.
		foreach ( $providers as $block ) {
			if ( is_array( $block ) && isset( $block['title'] ) && 'WooCommerce' === $block['title'] ) {
				return $providers;
			}
		}

		$person = self::resolvePerson( [ 'email' => $contact_email ] );
		if ( is_wp_error( $person ) ) {
			return $providers;
		}

		$paid_statuses = function_exists( 'wc_get_is_paid_statuses' ) ? wc_get_is_paid_statuses() : [ 'processing', 'completed' ];
		$paid          = wc_get_orders(
			[
				'type'     => 'shop_order',
				'customer' => $person['match'],
				'status'   => $paid_statuses,
				'limit'    => -1,
			]
		);
		$total         = 0.0;
		foreach ( $paid as $order ) {
			$total += (float) $order->get_total() - (float) $order->get_total_refunded();
		}

		$recent = wc_get_orders(
			[
				'type'     => 'shop_order',
				'customer' => $person['match'],
				'orderby'  => 'date',
				'order'    => 'DESC',
				'limit'    => 10,
			]
		);

		if ( empty( $recent ) ) {
			return $providers;
		}

		$orders = [];
		foreach ( $recent as $order ) {
			$items = [];
			foreach ( $order->get_items() as $item ) {
				$items[] = $item->get_name();
			}
			$created  = $order->get_date_created();
			$orders[] = [
				'id'     => (int) $order->get_id(),
				'total'  => (float) $order->get_total(),
				'date'   => $created ? $created->date( 'Y-m-d' ) : '',
				'status' => $order->get_status(),
				'items'  => $items,
			];
		}

		$providers[] = [
			'title'       => 'WooCommerce',
			'total'       => round( $total, 2 ),
			'currency'    => get_woocommerce_currency(),
			'paid_orders' => count( $paid ),
			'orders'      => $orders,
		];

		return $providers;
	}

	// -----------------------------------------------------------------------
	// Helpers
	// -----------------------------------------------------------------------

	/**
	 * Turn a person reference into the values WooCommerce's `customer` query
	 * arg matches (billing email and/or customer user id), plus the identity
	 * the model can quote back.
	 *
	 * @param array $person { email?, contact_id?, user_id? }.
	 * @return array|\WP_Error { match: array, identity: array }
	 */
	private static function resolvePerson( array $person ) {
		$email      = sanitize_email( $person['email'] ?? '' );
		$contact_id = (int) ( $person['contact_id'] ?? 0 );
		$user_id    = (int) ( $person['user_id'] ?? 0 );

		if ( ! $email && ! $contact_id && ! $user_id ) {
			return MCPHelper::error( 'missing_param', 'person needs one of: email, contact_id, user_id.' );
		}

		if ( $contact_id && ! $email ) {
			$contact = ContactModel::get( $contact_id );
			if ( empty( $contact['email'] ) ) {
				return MCPHelper::error( 'not_found', sprintf( 'Contact %d not found.', $contact_id ) );
			}
			$email = sanitize_email( $contact['email'] );
		}

		if ( $user_id && ! $email ) {
			$user = get_userdata( $user_id );
			if ( ! $user ) {
				return MCPHelper::error( 'not_found', sprintf( 'WordPress user %d not found.', $user_id ) );
			}
			$email = $user->user_email;
		}

		if ( $email && ! $user_id ) {
			$user    = get_user_by( 'email', $email );
			$user_id = $user ? (int) $user->ID : 0;
		}

		if ( $email && ! $contact_id ) {
			$contact    = ContactModel::get_contact_by_email( $email );
			$contact_id = ! empty( $contact['id'] ) ? (int) $contact['id'] : 0;
		}

		$match = [];
		if ( $email ) {
			$match[] = $email;
		}
		if ( $user_id ) {
			$match[] = $user_id;
		}

		return [
			'match'    => $match,
			'identity' => [
				'email'      => $email,
				'user_id'    => $user_id ? $user_id : null,
				'contact_id' => $contact_id ? $contact_id : null,
			],
		];
	}

	/**
	 * Compact order row for list results.
	 *
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	private static function summariseOrder( $order ): array {
		$funnel_id = (int) $order->get_meta( '_wpfunnels_funnel_id' );
		$offer     = $order->get_meta( '_wpfunnels_offer_type' );

		return [
			'id'         => (int) $order->get_id(),
			'number'     => $order->get_order_number(),
			'date'       => self::formatDate( $order->get_date_created() ),
			'status'     => $order->get_status(),
			'total'      => (float) $order->get_total(),
			'currency'   => $order->get_currency(),
			'item_count' => (int) $order->get_item_count(),
			'email'      => $order->get_billing_email(),
			'funnel_id'  => $funnel_id ? $funnel_id : null,
			'offer_type' => $offer ? $offer : null,
		];
	}

	/**
	 * Build a WooCommerce date_created range from date_from / date_to.
	 *
	 * @param array $params Tool input.
	 * @return string|null|\WP_Error
	 */
	private static function dateRange( array $params ) {
		$from = trim( (string) ( $params['date_from'] ?? '' ) );
		$to   = trim( (string) ( $params['date_to'] ?? '' ) );

		foreach ( [ $from, $to ] as $date ) {
			if ( '' !== $date && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
				return MCPHelper::error( 'invalid_date', 'Dates must be YYYY-MM-DD.' );
			}
		}

		if ( '' !== $from && '' !== $to ) {
			return $from . '...' . $to;
		}
		if ( '' !== $from ) {
			return '>=' . $from;
		}
		if ( '' !== $to ) {
			return '<=' . $to;
		}

		return null;
	}

	/**
	 * Mask a personal field: "[hidden]" when it has a value, empty otherwise.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	private static function mask( $value ): string {
		return '' === trim( (string) $value ) ? '' : self::HIDDEN;
	}

	/**
	 * ISO-8601 date or null.
	 *
	 * @param \WC_DateTime|null $date Date.
	 * @return string|null
	 */
	private static function formatDate( $date ) {
		return $date ? $date->date( 'c' ) : null;
	}
}
