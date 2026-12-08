<?php
/**
 * WooCommerce data for the commerce toolset (getwpf.commerce).
 *
 * Phone, street address and IP are never returned: they come back as
 * "[hidden]". Order notes for customers are not supported (that would email
 * the customer).
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Commerce;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\People\People;

/**
 * WooCommerce queries.
 */
final class Woo {

	/**
	 * Value sent in place of a masked field.
	 */
	const HIDDEN = '[hidden]';

	/**
	 * Default and largest page.
	 */
	const PER_PAGE     = 10;
	const MAX_PER_PAGE = 50;

	/**
	 * Most orders an aggregate report reads.
	 */
	const SCAN_LIMIT = 1000;

	/**
	 * Fields of an order row (list-orders `fields[]` picks from these).
	 */
	const ORDER_FIELDS = array( 'id', 'number', 'date', 'status', 'total', 'currency', 'item_count', 'email', 'funnel_id', 'offer_type' );

	/**
	 * Whether WooCommerce is active.
	 *
	 * @return bool
	 */
	public static function active(): bool {
		return class_exists( 'WooCommerce' ) && function_exists( 'wc_get_orders' );
	}

	/**
	 * Whether the current user may read orders.
	 *
	 * @return true|\WP_Error
	 */
	public static function canRead() {
		if ( current_user_can( 'edit_shop_orders' ) || current_user_can( 'manage_woocommerce' ) ) {
			return true;
		}
		return new \WP_Error( 'getwpf_ai_forbidden', __( 'Sorry, you are not allowed to view orders.', 'getwpf-ai' ), array( 'status' => 403 ) );
	}

	/**
	 * Orders, newest first, for a person or the whole store.
	 *
	 * @param array $params person, status[], date_from, date_to, product_id, funnel_id, min_total, fields[], page, per_page.
	 * @return array|\WP_Error
	 */
	public static function listOrders( array $params ) {
		$query    = array(
			'type'     => 'shop_order',
			'orderby'  => 'date',
			'order'    => 'DESC',
			'paginate' => true,
		);
		$identity = null;
		if ( ! empty( $params['person'] ) ) {
			$identity = self::identity( $params['person'] );
			if ( is_wp_error( $identity ) ) {
				return $identity;
			}
			$query['customer'] = self::match( $identity );
		}
		$statuses = self::statuses( isset( $params['status'] ) ? $params['status'] : array() );
		if ( is_wp_error( $statuses ) ) {
			return $statuses;
		}
		if ( $statuses ) {
			$query['status'] = $statuses;
		}
		$range = self::dateRange( $params );
		if ( is_wp_error( $range ) ) {
			return $range;
		}
		if ( $range ) {
			$query['date_created'] = $range;
		}
		$meta = array();
		if ( ! empty( $params['funnel_id'] ) ) {
			$meta[] = array(
				'key'   => '_wpfunnels_funnel_id',
				'value' => (int) $params['funnel_id'],
			);
		}
		if ( $meta ) {
			$query['meta_query'] = $meta; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		}

		$page     = max( 1, (int) ( isset( $params['page'] ) ? $params['page'] : 1 ) );
		$per_page = self::perPage( $params );
		$product  = (int) ( isset( $params['product_id'] ) ? $params['product_id'] : 0 );
		$min      = isset( $params['min_total'] ) ? (float) $params['min_total'] : null;

		if ( $product || null !== $min ) {
			// Item and total filters are applied in PHP over a bounded scan.
			$query['paginate'] = false;
			$query['limit']    = self::SCAN_LIMIT;
			$orders            = array_values(
				array_filter(
					wc_get_orders( $query ),
					static function ( $order ) use ( $product, $min ) {
						if ( null !== $min && (float) $order->get_total() < $min ) {
							return false;
						}
						if ( $product ) {
							foreach ( $order->get_items() as $item ) {
								if ( (int) $item->get_product_id() === $product || (int) $item->get_variation_id() === $product ) {
									return true;
								}
							}
							return false;
						}
						return true;
					}
				)
			);
			$total             = count( $orders );
			$orders            = array_slice( $orders, ( $page - 1 ) * $per_page, $per_page );
			$pages             = (int) ceil( $total / $per_page );
		} else {
			$query['limit'] = $per_page;
			$query['page']  = $page;
			$result         = wc_get_orders( $query );
			$orders         = $result->orders;
			$total          = (int) $result->total;
			$pages          = (int) $result->max_num_pages;
		}

		$fields = self::fields( isset( $params['fields'] ) ? $params['fields'] : array() );
		$rows   = array();
		foreach ( $orders as $order ) {
			$rows[] = array_intersect_key( self::summarise( $order ), array_flip( $fields ) );
		}
		return array(
			'person'      => $identity,
			'orders'      => $rows,
			'total'       => $total,
			'page'        => $page,
			'per_page'    => $per_page,
			'total_pages' => $pages,
			'has_more'    => $page < $pages,
		);
	}

	/**
	 * One order in detail.
	 *
	 * @param int $order_id Order.
	 * @return array|\WP_Error
	 */
	public static function getOrder( int $order_id ) {
		$order = self::order( $order_id );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$items = array();
		foreach ( $order->get_items() as $item ) {
			$items[] = array(
				'product_id'   => (int) $item->get_product_id(),
				'variation_id' => (int) $item->get_variation_id(),
				'name'         => $item->get_name(),
				'quantity'     => (int) $item->get_quantity(),
				'total'        => (float) $item->get_total(),
			);
		}
		$refunds = array();
		foreach ( $order->get_refunds() as $refund ) {
			$refunds[] = array(
				'id'     => (int) $refund->get_id(),
				'amount' => (float) $refund->get_amount(),
				'reason' => $refund->get_reason(),
				'date'   => self::date( $refund->get_date_created() ),
			);
		}
		$notes = array();
		if ( function_exists( 'wc_get_order_notes' ) ) {
			foreach ( wc_get_order_notes(
				array(
					'order_id' => $order_id,
					'type'     => 'internal',
					'limit'    => 10,
				)
			) as $note ) {
				$notes[] = array(
					'date'    => self::date( $note->date_created ),
					'content' => wp_strip_all_tags( $note->content ),
				);
			}
		}
		$step_id = (int) $order->get_meta( '_wpfunnels_step_id' );
		return array_merge(
			self::summarise( $order ),
			array(
				'step_id'        => $step_id ? $step_id : null,
				'customer'       => array(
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
				),
				'items'          => $items,
				'subtotal'       => (float) $order->get_subtotal(),
				'discount_total' => (float) $order->get_discount_total(),
				'shipping_total' => (float) $order->get_shipping_total(),
				'tax_total'      => (float) $order->get_total_tax(),
				'coupons'        => array_values( $order->get_coupon_codes() ),
				'refunds'        => $refunds,
				'refund_total'   => (float) $order->get_total_refunded(),
				'payment_method' => $order->get_payment_method_title(),
				'date_paid'      => self::date( $order->get_date_paid() ),
				'admin_notes'    => $notes,
			)
		);
	}

	/**
	 * Purchase summary of one person: paid orders (wc_get_is_paid_statuses)
	 * matched by billing email or customer user id. lifetime_value is net of
	 * refunds, gross_spent is before refunds; average_order is gross / count.
	 * Mail Mint's contact page shows these same numbers, so the AI and the UI
	 * agree.
	 *
	 * @param mixed $person Person reference or identity.
	 * @return array|\WP_Error
	 */
	public static function customerStats( $person ) {
		$identity = self::identity( $person );
		if ( is_wp_error( $identity ) ) {
			return $identity;
		}
		$paid   = self::paidStatuses();
		$orders = wc_get_orders(
			array(
				'type'     => 'shop_order',
				'customer' => self::match( $identity ),
				'status'   => $paid,
				'orderby'  => 'date',
				'order'    => 'ASC',
				'limit'    => self::SCAN_LIMIT,
			)
		);

		$count    = count( $orders );
		$revenue  = 0.0;
		$refunded = 0.0;
		$currency = '';
		$products = array();
		foreach ( $orders as $order ) {
			$revenue  += (float) $order->get_total();
			$refunded += (float) $order->get_total_refunded();
			$currency  = $order->get_currency();
			self::addItems( $products, $order );
		}
		usort(
			$products,
			static function ( $a, $b ) {
				return $b['revenue'] <=> $a['revenue'];
			}
		);
		return array(
			'person'           => $identity,
			'paid_order_count' => $count,
			'lifetime_value'   => round( $revenue - $refunded, 2 ),
			'gross_spent'      => round( $revenue, 2 ),
			'average_order'    => $count ? round( $revenue / $count, 2 ) : 0,
			'refund_total'     => round( $refunded, 2 ),
			'currency'         => $currency ? $currency : get_woocommerce_currency(),
			'first_order_date' => $count ? self::date( $orders[0]->get_date_created() ) : null,
			'last_order_date'  => $count ? self::date( $orders[ $count - 1 ]->get_date_created() ) : null,
			'top_products'     => array_slice( $products, 0, 5 ),
			'counted_statuses' => array_values( $paid ),
		);
	}

	/**
	 * Customers ranked by spend, orders, last order or average order.
	 *
	 * @param array $params Params.
	 * @return array|\WP_Error
	 */
	public static function topCustomers( array $params ) {
		return WooReports::topCustomers( $params );
	}

	/**
	 * Sales per day, week or month.
	 *
	 * @param array $params Params.
	 * @return array|\WP_Error
	 */
	public static function salesReport( array $params ) {
		return WooReports::salesReport( $params );
	}

	/**
	 * Products by name or SKU.
	 *
	 * @param array $params Params.
	 * @return array|\WP_Error
	 */
	public static function searchProducts( array $params ) {
		return WooReports::searchProducts( $params );
	}

	/**
	 * Best-selling products in a date range (paid orders).
	 *
	 * @param array $params date_from, date_to, limit.
	 * @return array|\WP_Error
	 */
	public static function topProducts( array $params ) {
		$range = self::dateRange( $params );
		if ( is_wp_error( $range ) ) {
			return $range;
		}
		$query = array(
			'type'   => 'shop_order',
			'status' => self::paidStatuses(),
			'limit'  => self::SCAN_LIMIT,
		);
		if ( $range ) {
			$query['date_created'] = $range;
		}
		$orders   = wc_get_orders( $query );
		$products = array();
		foreach ( $orders as $order ) {
			self::addItems( $products, $order );
		}
		usort(
			$products,
			static function ( $a, $b ) {
				return $b['revenue'] <=> $a['revenue'];
			}
		);
		$limit = max( 1, min( 50, (int) ( isset( $params['limit'] ) ? $params['limit'] : 10 ) ) );
		return array(
			'products'       => array_slice( $products, 0, $limit ),
			'orders_scanned' => count( $orders ),
			'capped'         => count( $orders ) >= self::SCAN_LIMIT,
			'currency'       => get_woocommerce_currency(),
		);
	}

	/**
	 * Refunds in a date range, optionally for one person.
	 *
	 * @param array $params date_from, date_to, person, page, per_page.
	 * @return array|\WP_Error
	 */
	public static function refunds( array $params ) {
		$range = self::dateRange( $params );
		if ( is_wp_error( $range ) ) {
			return $range;
		}
		$identity = null;
		if ( ! empty( $params['person'] ) ) {
			$identity = self::identity( $params['person'] );
			if ( is_wp_error( $identity ) ) {
				return $identity;
			}
		}
		$query = array(
			'type'    => 'shop_order_refund',
			'orderby' => 'date',
			'order'   => 'DESC',
			'limit'   => self::SCAN_LIMIT,
		);
		if ( $range ) {
			$query['date_created'] = $range;
		}
		$rows = array();
		foreach ( wc_get_orders( $query ) as $refund ) {
			$parent = wc_get_order( $refund->get_parent_id() );
			if ( $identity && ( ! $parent || ! self::belongsTo( $parent, $identity ) ) ) {
				continue;
			}
			$rows[] = array(
				'id'       => (int) $refund->get_id(),
				'order_id' => (int) $refund->get_parent_id(),
				'date'     => self::date( $refund->get_date_created() ),
				'amount'   => (float) $refund->get_amount(),
				'reason'   => $refund->get_reason(),
				'email'    => $parent ? $parent->get_billing_email() : '',
			);
		}
		return self::page( $rows, $params, 'refunds' ) + array( 'person' => $identity );
	}

	/**
	 * Uses of a coupon in a date range.
	 *
	 * @param array $params coupon, date_from, date_to.
	 * @return array|\WP_Error
	 */
	public static function couponUsage( array $params ) {
		$code = wc_format_coupon_code( (string) ( isset( $params['coupon'] ) ? $params['coupon'] : '' ) );
		if ( '' === $code ) {
			return new \WP_Error( 'missing_param', 'coupon is required.' );
		}
		$range = self::dateRange( $params );
		if ( is_wp_error( $range ) ) {
			return $range;
		}
		$query = array(
			'type'   => 'shop_order',
			'status' => self::paidStatuses(),
			'limit'  => self::SCAN_LIMIT,
		);
		if ( $range ) {
			$query['date_created'] = $range;
		}
		$uses    = 0;
		$revenue = 0.0;
		$people  = array();
		$orders  = array();
		foreach ( wc_get_orders( $query ) as $order ) {
			if ( ! in_array( $code, array_map( 'wc_format_coupon_code', $order->get_coupon_codes() ), true ) ) {
				continue;
			}
			++$uses;
			$revenue += (float) $order->get_total();
			$people[ strtolower( $order->get_billing_email() ) ] = true;
			if ( count( $orders ) < 10 ) {
				$orders[] = (int) $order->get_id();
			}
		}
		return array(
			'coupon'         => $code,
			'uses'           => $uses,
			'revenue'        => round( $revenue, 2 ),
			'people'         => count( $people ),
			'recent_orders'  => $orders,
			'currency'       => get_woocommerce_currency(),
			'orders_scanned' => self::SCAN_LIMIT,
		);
	}

	/**
	 * A person's subscriptions (WooCommerce Subscriptions).
	 *
	 * @param array $params person, status.
	 * @return array|\WP_Error
	 */
	public static function subscriptions( array $params ) {
		if ( ! function_exists( 'wcs_get_subscriptions' ) ) {
			return new \WP_Error( 'unavailable', 'WooCommerce Subscriptions is not active.' );
		}
		$identity = self::identity( isset( $params['person'] ) ? $params['person'] : array() );
		if ( is_wp_error( $identity ) ) {
			return $identity;
		}
		if ( empty( $identity['user_id'] ) ) {
			return array(
				'person'        => $identity,
				'subscriptions' => array(),
				'note'          => 'Subscriptions belong to WordPress accounts; this person has none.',
			);
		}
		$status = sanitize_key( (string) ( isset( $params['status'] ) ? $params['status'] : 'any' ) );
		$rows   = array();
		foreach ( wcs_get_subscriptions(
			array(
				'customer_id'            => (int) $identity['user_id'],
				'subscription_status'    => '' === $status ? 'any' : $status,
				'subscriptions_per_page' => self::MAX_PER_PAGE,
			)
		) as $sub ) {
			$items = array();
			foreach ( $sub->get_items() as $item ) {
				$items[] = $item->get_name();
			}
			$rows[] = array(
				'id'           => (int) $sub->get_id(),
				'status'       => $sub->get_status(),
				'total'        => (float) $sub->get_total(),
				'currency'     => $sub->get_currency(),
				'period'       => $sub->get_billing_interval() . ' ' . $sub->get_billing_period(),
				'start'        => self::date( $sub->get_date_created() ),
				'next_payment' => $sub->get_date( 'next_payment' ) ? $sub->get_date( 'next_payment' ) : null,
				'end'          => $sub->get_date( 'end' ) ? $sub->get_date( 'end' ) : null,
				'items'        => $items,
			);
		}
		return array(
			'person'        => $identity,
			'subscriptions' => $rows,
		);
	}

	/**
	 * Add a private note to an order.
	 *
	 * @param array $params order_id, note.
	 * @return array|\WP_Error
	 */
	public static function addOrderNote( array $params ) {
		$order = self::order( (int) ( isset( $params['order_id'] ) ? $params['order_id'] : 0 ) );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$note = trim( sanitize_textarea_field( (string) ( isset( $params['note'] ) ? $params['note'] : '' ) ) );
		if ( '' === $note ) {
			return new \WP_Error( 'missing_param', 'note is required.' );
		}
		$id = $order->add_order_note( $note, 0, true );
		return array(
			'order_id' => (int) $order->get_id(),
			'note_id'  => (int) $id,
			'private'  => true,
		);
	}

	/**
	 * Identity from a person reference (or an identity).
	 *
	 * @param mixed $person Person.
	 * @return array|\WP_Error
	 */
	private static function identity( $person ) {
		if ( is_array( $person ) && isset( $person['emails'] ) ) {
			return $person;
		}
		return People::resolve( $person );
	}

	/**
	 * Values for wc_get_orders' `customer` arg (emails and user id).
	 *
	 * @param array $identity Identity.
	 * @return array
	 */
	private static function match( array $identity ): array {
		$match = array_values( array_filter( (array) ( isset( $identity['emails'] ) ? $identity['emails'] : array( $identity['email'] ) ) ) );
		if ( ! empty( $identity['user_id'] ) ) {
			$match[] = (int) $identity['user_id'];
		}
		return $match;
	}

	/**
	 * Whether an order belongs to an identity.
	 *
	 * @param \WC_Order $order    Order.
	 * @param array     $identity Identity.
	 * @return bool
	 */
	private static function belongsTo( $order, array $identity ): bool {
		return in_array( strtolower( $order->get_billing_email() ), (array) $identity['emails'], true )
			|| ( ! empty( $identity['user_id'] ) && (int) $order->get_customer_id() === (int) $identity['user_id'] );
	}

	/**
	 * A real order or an error.
	 *
	 * @param int $order_id Order.
	 * @return \WC_Order|\WP_Error
	 */
	private static function order( int $order_id ) {
		$order = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order || ! is_a( $order, 'WC_Order' ) || is_a( $order, 'WC_Order_Refund' ) ) {
			return new \WP_Error( 'not_found', sprintf( 'Order %d not found.', $order_id ) );
		}
		return $order;
	}

	/**
	 * Compact order row.
	 *
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	private static function summarise( $order ): array {
		$funnel_id = (int) $order->get_meta( '_wpfunnels_funnel_id' );
		$offer     = $order->get_meta( '_wpfunnels_offer_type' );
		return array(
			'id'         => (int) $order->get_id(),
			'number'     => $order->get_order_number(),
			'date'       => self::date( $order->get_date_created() ),
			'status'     => $order->get_status(),
			'total'      => (float) $order->get_total(),
			'currency'   => $order->get_currency(),
			'item_count' => (int) $order->get_item_count(),
			'email'      => $order->get_billing_email(),
			'funnel_id'  => $funnel_id ? $funnel_id : null,
			'offer_type' => $offer ? $offer : null,
		);
	}

	/**
	 * Accumulate product quantity and revenue of an order.
	 *
	 * @param array     $products Accumulator.
	 * @param \WC_Order $order    Order.
	 * @return void
	 */
	private static function addItems( array &$products, $order ) {
		foreach ( $order->get_items() as $item ) {
			$pid = (int) $item->get_product_id();
			if ( ! isset( $products[ $pid ] ) ) {
				$products[ $pid ] = array(
					'product_id' => $pid,
					'name'       => $item->get_name(),
					'quantity'   => 0,
					'revenue'    => 0.0,
				);
			}
			$products[ $pid ]['quantity'] += (int) $item->get_quantity();
			$products[ $pid ]['revenue']   = round( $products[ $pid ]['revenue'] + (float) $item->get_total(), 2 );
		}
	}

	/**
	 * Valid statuses (no wc- prefix), or an error.
	 *
	 * @param mixed $given Statuses.
	 * @return array|\WP_Error
	 */
	private static function statuses( $given ) {
		$given = array_filter( array_map( 'sanitize_key', (array) $given ) );
		if ( empty( $given ) ) {
			return array();
		}
		$valid = array_map(
			static function ( $status ) {
				return str_replace( 'wc-', '', $status );
			},
			array_keys( wc_get_order_statuses() )
		);
		$ok    = array_values( array_intersect( str_replace( 'wc-', '', $given ), $valid ) );
		return $ok ? $ok : new \WP_Error( 'invalid_status', 'No valid status given. Valid: ' . implode( ', ', $valid ) );
	}

	/**
	 * Paid statuses.
	 *
	 * @return array
	 */
	private static function paidStatuses(): array {
		return function_exists( 'wc_get_is_paid_statuses' ) ? (array) wc_get_is_paid_statuses() : array( 'processing', 'completed' );
	}

	/**
	 * Fields to return from a list (default: all).
	 *
	 * @param mixed $fields Requested.
	 * @return array
	 */
	private static function fields( $fields ): array {
		$fields = array_values( array_intersect( array_map( 'strval', (array) $fields ), self::ORDER_FIELDS ) );
		if ( empty( $fields ) ) {
			return self::ORDER_FIELDS;
		}
		return in_array( 'id', $fields, true ) ? $fields : array_merge( array( 'id' ), $fields );
	}

	/**
	 * Page size from params.
	 *
	 * @param array $params Params.
	 * @return int
	 */
	private static function perPage( array $params ): int {
		return min( self::MAX_PER_PAGE, max( 1, (int) ( isset( $params['per_page'] ) ? $params['per_page'] : self::PER_PAGE ) ) );
	}

	/**
	 * Page through rows.
	 *
	 * @param array  $rows   Rows.
	 * @param array  $params Params.
	 * @param string $key    Result key.
	 * @return array
	 */
	private static function page( array $rows, array $params, string $key ): array {
		$page     = max( 1, (int) ( isset( $params['page'] ) ? $params['page'] : 1 ) );
		$per_page = self::perPage( $params );
		$total    = count( $rows );
		return array(
			$key       => array_slice( $rows, ( $page - 1 ) * $per_page, $per_page ),
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per_page,
			'has_more' => $page * $per_page < $total,
		);
	}

	/**
	 * Woo date_created range from date_from / date_to.
	 *
	 * @param array $params Params.
	 * @return string|null|\WP_Error
	 */
	private static function dateRange( array $params ) {
		$from = trim( (string) ( isset( $params['date_from'] ) ? $params['date_from'] : '' ) );
		$to   = trim( (string) ( isset( $params['date_to'] ) ? $params['date_to'] : '' ) );
		foreach ( array( $from, $to ) as $date ) {
			if ( '' !== $date && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
				return new \WP_Error( 'invalid_date', 'Dates must be YYYY-MM-DD.' );
			}
		}
		if ( '' !== $from && '' !== $to ) {
			return $from . '...' . $to;
		}
		if ( '' !== $from ) {
			return '>=' . $from;
		}
		return '' !== $to ? '<=' . $to : null;
	}

	/**
	 * Mask a personal field.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function mask( $value ): string {
		return '' === trim( (string) $value ) ? '' : self::HIDDEN;
	}

	/**
	 * ISO-8601 date or null.
	 *
	 * @param mixed $date WC_DateTime or null.
	 * @return string|null
	 */
	private static function date( $date ) {
		return $date ? $date->date( 'c' ) : null;
	}
}
