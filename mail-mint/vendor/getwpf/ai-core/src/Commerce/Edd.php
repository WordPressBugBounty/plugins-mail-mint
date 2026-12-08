<?php
/**
 * Easy Digital Downloads (3.x) data for the commerce toolset.
 *
 * Same method names and row shapes as Woo, so the commerce tools can pick
 * either with their `source` argument.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Commerce;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\People\People;

/**
 * EDD queries.
 */
final class Edd {

	/**
	 * Whether EDD 3 is active.
	 *
	 * @return bool
	 */
	public static function active(): bool {
		return function_exists( 'edd_get_orders' ) && function_exists( 'edd_get_order' );
	}

	/**
	 * Whether the current user may read orders.
	 *
	 * @return true|\WP_Error
	 */
	public static function canRead() {
		if ( current_user_can( 'view_shop_reports' ) || current_user_can( 'edit_shop_payments' ) || current_user_can( 'manage_shop_settings' ) ) {
			return true;
		}
		return new \WP_Error( 'getwpf_ai_forbidden', __( 'Sorry, you are not allowed to view orders.', 'getwpf-ai' ), array( 'status' => 403 ) );
	}

	/**
	 * Orders, newest first.
	 *
	 * @param array $params person, status[], date_from, date_to, product_id, fields[], page, per_page.
	 * @return array|\WP_Error
	 */
	public static function listOrders( array $params ) {
		$args     = array(
			'type'    => 'sale',
			'orderby' => 'date_created',
			'order'   => 'DESC',
		);
		$identity = null;
		if ( ! empty( $params['person'] ) ) {
			$identity = self::identity( $params['person'] );
			if ( is_wp_error( $identity ) ) {
				return $identity;
			}
			$args['email'] = $identity['email'];
		}
		if ( ! empty( $params['status'] ) ) {
			$args['status__in'] = array_map( 'sanitize_key', (array) $params['status'] );
		}
		$range = self::range( $params );
		if ( is_wp_error( $range ) ) {
			return $range;
		}
		if ( $range ) {
			$args['date_created_query'] = $range;
		}
		if ( ! empty( $params['product_id'] ) ) {
			$args['product_id'] = (int) $params['product_id'];
		}
		$page     = max( 1, (int) ( isset( $params['page'] ) ? $params['page'] : 1 ) );
		$per_page = min( Woo::MAX_PER_PAGE, max( 1, (int) ( isset( $params['per_page'] ) ? $params['per_page'] : Woo::PER_PAGE ) ) );
		$total    = (int) edd_count_orders( $args );
		$orders   = edd_get_orders(
			$args + array(
				'number' => $per_page,
				'offset' => ( $page - 1 ) * $per_page,
			)
		);
		$fields   = array_values( array_intersect( array_map( 'strval', (array) ( isset( $params['fields'] ) ? $params['fields'] : array() ) ), Woo::ORDER_FIELDS ) );
		$keep     = empty( $fields ) ? null : array_flip( array_merge( array( 'id' ), $fields ) );
		$rows     = array();
		foreach ( (array) $orders as $order ) {
			$row    = self::summarise( $order );
			$rows[] = null === $keep ? $row : array_intersect_key( $row, $keep );
		}
		$pages = (int) ceil( $total / $per_page );
		return array(
			'source'      => 'edd',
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
		$order = $order_id ? edd_get_order( $order_id ) : false;
		if ( ! $order ) {
			return new \WP_Error( 'not_found', sprintf( 'Order %d not found.', $order_id ) );
		}
		$items = array();
		foreach ( (array) $order->get_items() as $item ) {
			$items[] = array(
				'product_id' => (int) $item->product_id,
				'name'       => $item->product_name,
				'quantity'   => (int) $item->quantity,
				'total'      => (float) $item->total,
			);
		}
		$refunds = array();
		foreach ( (array) edd_get_orders(
			array(
				'type'   => 'refund',
				'parent' => $order_id,
			)
		) as $refund ) {
			$refunds[] = array(
				'id'     => (int) $refund->id,
				'amount' => abs( (float) $refund->total ),
				'date'   => $refund->date_created,
			);
		}
		return array_merge(
			self::summarise( $order ),
			array(
				'customer'       => array(
					'user_id' => (int) $order->user_id,
					'email'   => $order->email,
				),
				'items'          => $items,
				'subtotal'       => (float) $order->subtotal,
				'discount_total' => (float) $order->discount,
				'tax_total'      => (float) $order->tax,
				'refunds'        => $refunds,
				'payment_method' => $order->gateway,
				'ip_address'     => '' === (string) $order->ip ? '' : Woo::HIDDEN,
			)
		);
	}

	/**
	 * Purchase summary of a person.
	 *
	 * @param mixed $person Person.
	 * @return array|\WP_Error
	 */
	public static function customerStats( $person ) {
		$identity = self::identity( $person );
		if ( is_wp_error( $identity ) ) {
			return $identity;
		}
		$orders   = edd_get_orders(
			array(
				'type'       => 'sale',
				'email'      => $identity['email'],
				'status__in' => function_exists( 'edd_get_complete_order_statuses' ) ? edd_get_complete_order_statuses() : array( 'complete' ),
				'orderby'    => 'date_created',
				'order'      => 'ASC',
				'number'     => Woo::SCAN_LIMIT,
			)
		);
		$count    = count( (array) $orders );
		$revenue  = 0.0;
		$products = array();
		foreach ( (array) $orders as $order ) {
			$revenue += (float) $order->total;
			foreach ( (array) $order->get_items() as $item ) {
				$pid = (int) $item->product_id;
				if ( ! isset( $products[ $pid ] ) ) {
					$products[ $pid ] = array(
						'product_id' => $pid,
						'name'       => $item->product_name,
						'quantity'   => 0,
						'revenue'    => 0.0,
					);
				}
				$products[ $pid ]['quantity'] += (int) $item->quantity;
				$products[ $pid ]['revenue']   = round( $products[ $pid ]['revenue'] + (float) $item->total, 2 );
			}
		}
		usort(
			$products,
			static function ( $a, $b ) {
				return $b['revenue'] <=> $a['revenue'];
			}
		);
		return array(
			'source'           => 'edd',
			'person'           => $identity,
			'paid_order_count' => $count,
			'lifetime_value'   => round( $revenue, 2 ),
			'gross_spent'      => round( $revenue, 2 ),
			'average_order'    => $count ? round( $revenue / $count, 2 ) : 0,
			'currency'         => function_exists( 'edd_get_currency' ) ? edd_get_currency() : '',
			'first_order_date' => $count ? $orders[0]->date_created : null,
			'last_order_date'  => $count ? $orders[ $count - 1 ]->date_created : null,
			'top_products'     => array_slice( $products, 0, 5 ),
		);
	}

	/**
	 * Refunds in a date range, optionally for a person.
	 *
	 * @param array $params person, date_from, date_to, page, per_page.
	 * @return array|\WP_Error
	 */
	public static function refunds( array $params ) {
		$args = array(
			'type'    => 'refund',
			'orderby' => 'date_created',
			'order'   => 'DESC',
			'number'  => Woo::SCAN_LIMIT,
		);
		if ( ! empty( $params['person'] ) ) {
			$identity = self::identity( $params['person'] );
			if ( is_wp_error( $identity ) ) {
				return $identity;
			}
			$args['email'] = $identity['email'];
		}
		$range = self::range( $params );
		if ( is_wp_error( $range ) ) {
			return $range;
		}
		if ( $range ) {
			$args['date_created_query'] = $range;
		}
		$rows = array();
		foreach ( (array) edd_get_orders( $args ) as $refund ) {
			$rows[] = array(
				'id'       => (int) $refund->id,
				'order_id' => (int) $refund->parent,
				'date'     => $refund->date_created,
				'amount'   => abs( (float) $refund->total ),
				'email'    => $refund->email,
			);
		}
		$page     = max( 1, (int) ( isset( $params['page'] ) ? $params['page'] : 1 ) );
		$per_page = min( Woo::MAX_PER_PAGE, max( 1, (int) ( isset( $params['per_page'] ) ? $params['per_page'] : Woo::PER_PAGE ) ) );
		return array(
			'source'   => 'edd',
			'refunds'  => array_slice( $rows, ( $page - 1 ) * $per_page, $per_page ),
			'total'    => count( $rows ),
			'page'     => $page,
			'per_page' => $per_page,
			'has_more' => $page * $per_page < count( $rows ),
		);
	}

	/**
	 * A person's EDD Recurring subscriptions.
	 *
	 * @param array $params person.
	 * @return array|\WP_Error
	 */
	public static function subscriptions( array $params ) {
		if ( ! class_exists( 'EDD_Recurring_Subscriber' ) ) {
			return new \WP_Error( 'unavailable', 'EDD Recurring Payments is not active.' );
		}
		$identity = self::identity( isset( $params['person'] ) ? $params['person'] : array() );
		if ( is_wp_error( $identity ) ) {
			return $identity;
		}
		$subscriber = new \EDD_Recurring_Subscriber( $identity['email'] );
		$rows       = array();
		foreach ( (array) $subscriber->get_subscriptions() as $sub ) {
			$rows[] = array(
				'id'           => (int) $sub->id,
				'status'       => $sub->status,
				'total'        => (float) $sub->recurring_amount,
				'period'       => $sub->period,
				'start'        => $sub->created,
				'next_payment' => $sub->expiration,
				'items'        => array( get_the_title( (int) $sub->product_id ) ),
			);
		}
		return array(
			'source'        => 'edd',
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
		$order_id = (int) ( isset( $params['order_id'] ) ? $params['order_id'] : 0 );
		if ( ! $order_id || ! edd_get_order( $order_id ) ) {
			return new \WP_Error( 'not_found', sprintf( 'Order %d not found.', $order_id ) );
		}
		$note = trim( sanitize_textarea_field( (string) ( isset( $params['note'] ) ? $params['note'] : '' ) ) );
		if ( '' === $note ) {
			return new \WP_Error( 'missing_param', 'note is required.' );
		}
		$id = edd_add_note(
			array(
				'object_id'   => $order_id,
				'object_type' => 'order',
				'content'     => $note,
				'user_id'     => get_current_user_id(),
			)
		);
		return array(
			'source'   => 'edd',
			'order_id' => $order_id,
			'note_id'  => (int) $id,
			'private'  => true,
		);
	}

	/**
	 * Identity.
	 *
	 * @param mixed $person Person or identity.
	 * @return array|\WP_Error
	 */
	private static function identity( $person ) {
		return is_array( $person ) && isset( $person['emails'] ) ? $person : People::resolve( $person );
	}

	/**
	 * Order row (same keys as Woo).
	 *
	 * @param object $order EDD\Orders\Order.
	 * @return array
	 */
	private static function summarise( $order ): array {
		return array(
			'id'         => (int) $order->id,
			'number'     => (string) $order->order_number,
			'date'       => $order->date_created,
			'status'     => $order->status,
			'total'      => (float) $order->total,
			'currency'   => $order->currency,
			'item_count' => count( (array) $order->get_items() ),
			'email'      => $order->email,
			'funnel_id'  => null,
			'offer_type' => null,
		);
	}

	/**
	 * date_created_query from date_from / date_to.
	 *
	 * @param array $params Params.
	 * @return array|null|\WP_Error
	 */
	private static function range( array $params ) {
		$query = array();
		foreach ( array(
			'date_from' => 'after',
			'date_to'   => 'before',
		) as $key => $op ) {
			$date = trim( (string) ( isset( $params[ $key ] ) ? $params[ $key ] : '' ) );
			if ( '' === $date ) {
				continue;
			}
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
				return new \WP_Error( 'invalid_date', 'Dates must be YYYY-MM-DD.' );
			}
			$query[ $op ] = 'after' === $op ? $date . ' 00:00:00' : $date . ' 23:59:59';
		}
		if ( empty( $query ) ) {
			return null;
		}
		return $query + array( 'inclusive' => true );
	}
}
