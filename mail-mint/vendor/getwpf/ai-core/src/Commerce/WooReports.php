<?php
/**
 * Store-wide WooCommerce reports that cannot scan orders one by one:
 * customers ranked by spend, sales by period, product search.
 *
 * Totals come from grouped SQL over the order tables (HPOS `wc_orders`, or
 * posts + postmeta when HPOS is off) and count the same orders as
 * Woo::customerStats(): paid statuses (wc_get_is_paid_statuses), order total
 * before refunds as gross, refunds subtracted for the lifetime value, and a
 * person's guest orders merged with their account orders.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Commerce;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce reports.
 */
final class WooReports {

	const ORDER_BY = array( 'spent', 'orders', 'last_order', 'average_order' );

	const INTERVALS = array( 'day', 'week', 'month' );

	/**
	 * Customers ranked by spend, order count, last order or average order.
	 *
	 * @param array $params order_by, date_from, date_to, min_orders, limit.
	 * @return array|\WP_Error
	 */
	public static function topCustomers( array $params ) {
		$range = self::range( $params );
		if ( is_wp_error( $range ) ) {
			return $range;
		}
		$order_by = isset( $params['order_by'] ) && in_array( $params['order_by'], self::ORDER_BY, true ) ? $params['order_by'] : 'spent';
		$limit    = max( 1, min( 100, (int) ( isset( $params['limit'] ) ? $params['limit'] : 20 ) ) );
		$min      = max( 1, (int) ( isset( $params['min_orders'] ) ? $params['min_orders'] : 1 ) );

		$rows      = self::customerRows( $range );
		$customers = self::mergeCustomers( $rows, self::usersByEmail( $rows ) );
		$customers = array_values(
			array_filter(
				$customers,
				static function ( $c ) use ( $min ) {
					return $c['orders'] >= $min;
				}
			)
		);
		$total     = count( $customers );
		$customers = array_slice( self::sortCustomers( $customers, $order_by ), 0, $limit );

		foreach ( $customers as $i => $customer ) {
			$customers[ $i ] = array( 'rank' => $i + 1 ) + self::describe( $customer );
		}

		return array(
			'customers'        => $customers,
			'total_customers'  => $total,
			'order_by'         => $order_by,
			'date_from'        => $range['from'],
			'date_to'          => $range['to'],
			'currency'         => get_woocommerce_currency(),
			'counted_statuses' => self::paidStatuses(),
		);
	}

	/**
	 * Revenue, orders and refunds per day, week or month.
	 *
	 * @param array $params interval, date_from, date_to (default last 30 days).
	 * @return array|\WP_Error
	 */
	public static function salesReport( array $params ) {
		$interval = isset( $params['interval'] ) && in_array( $params['interval'], self::INTERVALS, true ) ? $params['interval'] : 'day';
		if ( empty( $params['date_from'] ) && empty( $params['date_to'] ) ) {
			$params['date_to']   = wp_date( 'Y-m-d' );
			$params['date_from'] = wp_date( 'Y-m-d', strtotime( '-29 days' ) );
		}
		$range = self::range( $params );
		if ( is_wp_error( $range ) ) {
			return $range;
		}
		if ( 'day' === $interval && $range['from'] && $range['to'] && ( strtotime( $range['to'] ) - strtotime( $range['from'] ) ) > 366 * DAY_IN_SECONDS ) {
			return new \WP_Error( 'range_too_long', 'Daily reports cover at most a year; use interval "week" or "month".' );
		}

		$periods = self::bucket( self::salesRows( $range, $interval ) );
		$totals  = array(
			'orders'  => 0,
			'gross'   => 0.0,
			'refunds' => 0.0,
		);
		foreach ( $periods as $period ) {
			$totals['orders']  += $period['orders'];
			$totals['gross']   += $period['gross'];
			$totals['refunds'] += $period['refunds'];
		}
		$totals['gross']         = round( $totals['gross'], 2 );
		$totals['refunds']       = round( $totals['refunds'], 2 );
		$totals['net']           = round( $totals['gross'] - $totals['refunds'], 2 );
		$totals['average_order'] = $totals['orders'] ? round( $totals['gross'] / $totals['orders'], 2 ) : 0;

		return array(
			'interval'         => $interval,
			'date_from'        => $range['from'],
			'date_to'          => $range['to'],
			'periods'          => $periods,
			'totals'           => $totals,
			'currency'         => get_woocommerce_currency(),
			'counted_statuses' => self::paidStatuses(),
			'note'             => 'Orders and gross by order date; refunds by refund date. Periods without sales are left out.',
		);
	}

	/**
	 * Products by name or SKU.
	 *
	 * @param array $params query, limit.
	 * @return array|\WP_Error
	 */
	public static function searchProducts( array $params ) {
		$query = trim( (string) ( isset( $params['query'] ) ? $params['query'] : '' ) );
		if ( '' === $query ) {
			return new \WP_Error( 'missing_param', 'query is required (product name or SKU).' );
		}
		$limit = max( 1, min( 50, (int) ( isset( $params['limit'] ) ? $params['limit'] : 10 ) ) );

		$ids = array();
		$sku = function_exists( 'wc_get_product_id_by_sku' ) ? (int) wc_get_product_id_by_sku( $query ) : 0;
		if ( $sku ) {
			$ids[] = $sku;
		}
		if ( class_exists( '\WC_Data_Store' ) ) {
			$store = \WC_Data_Store::load( 'product' );
			if ( is_callable( array( $store, 'search_products' ) ) ) { // WC_Data_Store forwards through __call.
				$ids = array_merge( $ids, array_map( 'intval', (array) $store->search_products( $query, '', true, true, $limit + 1 ) ) );
			}
		}
		$ids = array_slice( array_values( array_unique( array_filter( $ids ) ) ), 0, $limit );

		$products = array();
		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			if ( ! $product || 'trash' === $product->get_status() ) {
				continue;
			}
			$products[] = array(
				'id'             => (int) $product->get_id(),
				'name'           => $product->get_name(),
				'sku'            => (string) $product->get_sku(),
				'type'           => $product->get_type(),
				'status'         => $product->get_status(),
				'price'          => '' === $product->get_price() ? null : (float) $product->get_price(),
				'regular_price'  => '' === $product->get_regular_price() ? null : (float) $product->get_regular_price(),
				'sale_price'     => '' === $product->get_sale_price() ? null : (float) $product->get_sale_price(),
				'stock_status'   => $product->get_stock_status(),
				'stock_quantity' => $product->managing_stock() ? (int) $product->get_stock_quantity() : null,
				'parent_id'      => (int) $product->get_parent_id(),
				'url'            => get_permalink( $product->get_id() ),
			);
		}

		return array(
			'products' => $products,
			'currency' => get_woocommerce_currency(),
		);
	}

	/**
	 * Merge per (email, account) order rows into one entry per person: a
	 * customer account collects its orders under any billing email, plus
	 * guest orders placed with the account's email.
	 *
	 * @param array $rows          { email, user_id, orders, gross, refunded, first, last } (dates GMT).
	 * @param array $email_to_user Lower-case email => user id, for guest rows.
	 * @return array Keyed by person: { user_id, email, emails[], orders, gross, refunded, first, last }.
	 */
	public static function mergeCustomers( array $rows, array $email_to_user ): array {
		$people = array();
		foreach ( $rows as $row ) {
			$email   = strtolower( trim( (string) $row['email'] ) );
			$user_id = (int) $row['user_id'];
			if ( ! $user_id && '' !== $email && isset( $email_to_user[ $email ] ) ) {
				$user_id = (int) $email_to_user[ $email ];
			}
			if ( ! $user_id && '' === $email ) {
				continue; // An order with neither account nor email belongs to nobody we can name.
			}
			$key = $user_id ? 'u' . $user_id : 'e' . $email;
			if ( ! isset( $people[ $key ] ) ) {
				$people[ $key ] = array(
					'user_id'  => $user_id ? $user_id : null,
					'email'    => $email,
					'emails'   => array(),
					'orders'   => 0,
					'gross'    => 0.0,
					'refunded' => 0.0,
					'first'    => null,
					'last'     => null,
				);
			}
			$person = &$people[ $key ];
			if ( '' !== $email && ! in_array( $email, $person['emails'], true ) ) {
				$person['emails'][] = $email;
			}
			$person['orders']   += (int) $row['orders'];
			$person['gross']    += (float) $row['gross'];
			$person['refunded'] += (float) $row['refunded'];
			if ( $row['first'] && ( null === $person['first'] || $row['first'] < $person['first'] ) ) {
				$person['first'] = $row['first'];
			}
			if ( $row['last'] && ( null === $person['last'] || $row['last'] > $person['last'] ) ) {
				$person['last'] = $row['last'];
			}
			unset( $person );
		}
		return array_values( $people );
	}

	/**
	 * Sort merged customers, best first; ties by spend then email.
	 *
	 * @param array  $customers Merged customers.
	 * @param string $order_by  spent|orders|last_order|average_order.
	 * @return array
	 */
	public static function sortCustomers( array $customers, string $order_by ): array {
		$value = static function ( $c ) use ( $order_by ) {
			switch ( $order_by ) {
				case 'orders':
					return (float) $c['orders'];
				case 'last_order':
					return (float) strtotime( (string) $c['last'] . ' UTC' );
				case 'average_order':
					return $c['orders'] ? $c['gross'] / $c['orders'] : 0.0;
				default:
					return $c['gross'] - $c['refunded'];
			}
		};
		usort(
			$customers,
			static function ( $a, $b ) use ( $value ) {
				$cmp = $value( $b ) <=> $value( $a );
				if ( 0 === $cmp ) {
					$cmp = ( $b['gross'] - $b['refunded'] ) <=> ( $a['gross'] - $a['refunded'] );
				}
				return 0 === $cmp ? strcmp( $a['email'], $b['email'] ) : $cmp;
			}
		);
		return $customers;
	}

	/**
	 * Fill every period in the result with all four numbers.
	 *
	 * @param array $rows { period, orders, gross, refunds } (refunds positive), any order.
	 * @return array Sorted by period.
	 */
	public static function bucket( array $rows ): array {
		$periods = array();
		foreach ( $rows as $row ) {
			$key = (string) $row['period'];
			if ( ! isset( $periods[ $key ] ) ) {
				$periods[ $key ] = array(
					'period'  => $key,
					'orders'  => 0,
					'gross'   => 0.0,
					'refunds' => 0.0,
				);
			}
			$periods[ $key ]['orders']  += (int) ( isset( $row['orders'] ) ? $row['orders'] : 0 );
			$periods[ $key ]['gross']   += (float) ( isset( $row['gross'] ) ? $row['gross'] : 0 );
			$periods[ $key ]['refunds'] += (float) ( isset( $row['refunds'] ) ? $row['refunds'] : 0 );
		}
		ksort( $periods );
		foreach ( $periods as $key => $period ) {
			$periods[ $key ]['gross']         = round( $period['gross'], 2 );
			$periods[ $key ]['refunds']       = round( $period['refunds'], 2 );
			$periods[ $key ]['net']           = round( $period['gross'] - $period['refunds'], 2 );
			$periods[ $key ]['average_order'] = $period['orders'] ? round( $period['gross'] / $period['orders'], 2 ) : 0;
		}
		return array_values( $periods );
	}

	/**
	 * A merged customer as the tool returns it.
	 *
	 * @param array $c Merged customer.
	 * @return array
	 */
	private static function describe( array $c ): array {
		$email = $c['email'];
		$name  = '';
		if ( $c['user_id'] ) {
			$user = get_userdata( (int) $c['user_id'] );
			if ( $user ) {
				$email = strtolower( $user->user_email );
				$name  = $user->display_name;
			}
		}
		$identity = apply_filters(
			'getwpf_ai/person_identity',
			array(
				'email'      => $email,
				'user_id'    => (int) $c['user_id'],
				'contact_id' => 0,
				'name'       => $name,
			)
		);
		$identity = is_array( $identity ) ? $identity : array();

		return array(
			'email'            => $email,
			'name'             => isset( $identity['name'] ) && $identity['name'] ? (string) $identity['name'] : $name,
			'user_id'          => $c['user_id'],
			'contact_id'       => ! empty( $identity['contact_id'] ) ? (int) $identity['contact_id'] : null,
			'orders'           => (int) $c['orders'],
			'lifetime_value'   => round( $c['gross'] - $c['refunded'], 2 ),
			'gross_spent'      => round( $c['gross'], 2 ),
			'average_order'    => $c['orders'] ? round( $c['gross'] / $c['orders'], 2 ) : 0,
			'first_order_date' => self::iso( $c['first'] ),
			'last_order_date'  => self::iso( $c['last'] ),
		);
	}

	/**
	 * Per (billing email, customer account) totals of paid orders.
	 *
	 * @param array $range { from, to, gmt_from, gmt_to }.
	 * @return array
	 */
	private static function customerRows( array $range ): array {
		global $wpdb;
		$statuses = self::dbStatuses();
		$in       = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );

		if ( self::hpos() ) {
			$orders = $wpdb->prefix . 'wc_orders';
			$where  = self::dateWhere( 'o.date_created_gmt', $range );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table names, status placeholders and pre-escaped date bounds.
			$rows    = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT LOWER(o.billing_email) AS email, o.customer_id AS user_id, COUNT(*) AS orders,
						SUM(o.total_amount) AS gross, MIN(o.date_created_gmt) AS first, MAX(o.date_created_gmt) AS last
					FROM {$orders} o
					WHERE o.type = 'shop_order' AND o.status IN ({$in}) {$where}
					GROUP BY LOWER(o.billing_email), o.customer_id",
					$statuses
				),
				ARRAY_A
			);
			$refunds = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT LOWER(o.billing_email) AS email, o.customer_id AS user_id, -SUM(r.total_amount) AS refunded
					FROM {$orders} r JOIN {$orders} o ON o.id = r.parent_order_id
					WHERE r.type = 'shop_order_refund' AND o.type = 'shop_order' AND o.status IN ({$in}) {$where}
					GROUP BY LOWER(o.billing_email), o.customer_id",
					$statuses
				),
				ARRAY_A
			);
		} else {
			$where   = self::dateWhere( 'p.post_date_gmt', $range );
			$rows    = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT LOWER(em.meta_value) AS email, CAST(cu.meta_value AS UNSIGNED) AS user_id, COUNT(*) AS orders,
						SUM(tot.meta_value) AS gross, MIN(p.post_date_gmt) AS first, MAX(p.post_date_gmt) AS last
					FROM {$wpdb->posts} p
					LEFT JOIN {$wpdb->postmeta} em ON em.post_id = p.ID AND em.meta_key = '_billing_email'
					LEFT JOIN {$wpdb->postmeta} cu ON cu.post_id = p.ID AND cu.meta_key = '_customer_user'
					LEFT JOIN {$wpdb->postmeta} tot ON tot.post_id = p.ID AND tot.meta_key = '_order_total'
					WHERE p.post_type = 'shop_order' AND p.post_status IN ({$in}) {$where}
					GROUP BY LOWER(em.meta_value), CAST(cu.meta_value AS UNSIGNED)",
					$statuses
				),
				ARRAY_A
			);
			$refunds = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT LOWER(em.meta_value) AS email, CAST(cu.meta_value AS UNSIGNED) AS user_id, -SUM(rt.meta_value) AS refunded
					FROM {$wpdb->posts} r
					JOIN {$wpdb->posts} p ON p.ID = r.post_parent
					LEFT JOIN {$wpdb->postmeta} rt ON rt.post_id = r.ID AND rt.meta_key = '_order_total'
					LEFT JOIN {$wpdb->postmeta} em ON em.post_id = p.ID AND em.meta_key = '_billing_email'
					LEFT JOIN {$wpdb->postmeta} cu ON cu.post_id = p.ID AND cu.meta_key = '_customer_user'
					WHERE r.post_type = 'shop_order_refund' AND p.post_type = 'shop_order' AND p.post_status IN ({$in}) {$where}
					GROUP BY LOWER(em.meta_value), CAST(cu.meta_value AS UNSIGNED)",
					$statuses
				),
				ARRAY_A
			);
			// phpcs:enable
		}

		$refunded = array();
		foreach ( (array) $refunds as $r ) {
			$refunded[ strtolower( (string) $r['email'] ) . '|' . (int) $r['user_id'] ] = abs( (float) $r['refunded'] );
		}
		$out = array();
		foreach ( (array) $rows as $row ) {
			$key   = strtolower( (string) $row['email'] ) . '|' . (int) $row['user_id'];
			$out[] = array(
				'email'    => (string) $row['email'],
				'user_id'  => (int) $row['user_id'],
				'orders'   => (int) $row['orders'],
				'gross'    => (float) $row['gross'],
				'refunded' => isset( $refunded[ $key ] ) ? $refunded[ $key ] : 0.0,
				'first'    => $row['first'],
				'last'     => $row['last'],
			);
		}
		return $out;
	}

	/**
	 * Orders, gross and refunds per period.
	 *
	 * @param array  $range    Range.
	 * @param string $interval day|week|month.
	 * @return array { period, orders, gross, refunds }
	 */
	private static function salesRows( array $range, string $interval ): array {
		global $wpdb;
		$statuses = self::dbStatuses();
		$in       = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		$offset   = (int) round( (float) get_option( 'gmt_offset', 0 ) * HOUR_IN_SECONDS );

		if ( self::hpos() ) {
			$orders  = $wpdb->prefix . 'wc_orders';
			$o_where = self::dateWhere( 'o.date_created_gmt', $range );
			$r_where = self::dateWhere( 'r.date_created_gmt', $range );
			$period  = self::periodSql( 'o.date_created_gmt', $interval, $offset );
			$rperiod = self::periodSql( 'r.date_created_gmt', $interval, $offset );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table names, status placeholders and pre-escaped date bounds.
			$sales   = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT {$period} AS period, COUNT(*) AS orders, SUM(o.total_amount) AS gross
					FROM {$orders} o
					WHERE o.type = 'shop_order' AND o.status IN ({$in})  {$o_where}
					GROUP BY period",
					$statuses
				),
				ARRAY_A
			);
			$refunds = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT {$rperiod} AS period, -SUM(r.total_amount) AS refunds
					FROM {$orders} r JOIN {$orders} o ON o.id = r.parent_order_id
					WHERE r.type = 'shop_order_refund' AND o.status IN ({$in})  {$r_where}
					GROUP BY period",
					$statuses
				),
				ARRAY_A
			);
		} else {
			$p_where  = self::dateWhere( 'p.post_date_gmt', $range );
			$rp_where = self::dateWhere( 'r.post_date_gmt', $range );
			$period   = self::periodSql( 'p.post_date_gmt', $interval, $offset );
			$rperiod  = self::periodSql( 'r.post_date_gmt', $interval, $offset );
			$sales    = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT {$period} AS period, COUNT(*) AS orders, SUM(tot.meta_value) AS gross
					FROM {$wpdb->posts} p
					LEFT JOIN {$wpdb->postmeta} tot ON tot.post_id = p.ID AND tot.meta_key = '_order_total'
					WHERE p.post_type = 'shop_order' AND p.post_status IN ({$in})  {$p_where}
					GROUP BY period",
					$statuses
				),
				ARRAY_A
			);
			$refunds  = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT {$rperiod} AS period, -SUM(rt.meta_value) AS refunds
					FROM {$wpdb->posts} r
					JOIN {$wpdb->posts} p ON p.ID = r.post_parent
					LEFT JOIN {$wpdb->postmeta} rt ON rt.post_id = r.ID AND rt.meta_key = '_order_total'
					WHERE r.post_type = 'shop_order_refund' AND p.post_status IN ({$in})  {$rp_where}
					GROUP BY period",
					$statuses
				),
				ARRAY_A
			);
			// phpcs:enable
		}

		$rows = (array) $sales;
		foreach ( (array) $refunds as $r ) {
			$rows[] = array(
				'period'  => $r['period'],
				'refunds' => abs( (float) $r['refunds'] ),
			);
		}
		return $rows;
	}

	/**
	 * SQL expression for the local-time period of a GMT column. Its % signs
	 * are doubled because it goes through $wpdb->prepare().
	 *
	 * @param string $column   Column.
	 * @param string $interval day|week|month.
	 * @param int    $offset   Site offset in seconds (current; DST changes inside the range are not followed).
	 * @return string
	 */
	private static function periodSql( string $column, string $interval, int $offset ): string {
		$local = "DATE_ADD({$column}, INTERVAL {$offset} SECOND)";
		switch ( $interval ) {
			case 'month':
				return "DATE_FORMAT({$local}, '%%Y-%%m')";
			case 'week':
				// ISO week, labelled by its Monday.
				return "DATE_FORMAT(DATE_SUB(DATE({$local}), INTERVAL WEEKDAY({$local}) DAY), '%%Y-%%m-%%d')";
			default:
				return "DATE_FORMAT({$local}, '%%Y-%%m-%%d')";
		}
	}

	/**
	 * Guest billing emails that belong to a WordPress account.
	 *
	 * @param array $rows Customer rows.
	 * @return array Lower-case email => user id.
	 */
	private static function usersByEmail( array $rows ): array {
		global $wpdb;
		$emails = array();
		foreach ( $rows as $row ) {
			if ( ! (int) $row['user_id'] && '' !== (string) $row['email'] ) {
				$emails[] = strtolower( (string) $row['email'] );
			}
		}
		$map = array();
		foreach ( array_chunk( array_values( array_unique( $emails ) ), 500 ) as $chunk ) {
			$in = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one %s per email.
			$found = $wpdb->get_results( $wpdb->prepare( "SELECT ID, LOWER(user_email) AS email FROM {$wpdb->users} WHERE user_email IN ({$in})", $chunk ), ARRAY_A );
			foreach ( (array) $found as $user ) {
				$map[ $user['email'] ] = (int) $user['ID'];
			}
		}
		return $map;
	}

	/**
	 * Date range in site time, plus its GMT bounds for SQL.
	 *
	 * @param array $params date_from, date_to (YYYY-MM-DD, inclusive).
	 * @return array|\WP_Error { from, to, gmt_from, gmt_to }
	 */
	private static function range( array $params ) {
		$from = trim( (string) ( isset( $params['date_from'] ) ? $params['date_from'] : '' ) );
		$to   = trim( (string) ( isset( $params['date_to'] ) ? $params['date_to'] : '' ) );
		foreach ( array( $from, $to ) as $date ) {
			if ( '' !== $date && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
				return new \WP_Error( 'invalid_date', 'Dates must be YYYY-MM-DD.' );
			}
		}
		if ( '' !== $from && '' !== $to && $from > $to ) {
			return new \WP_Error( 'invalid_date', 'date_from is after date_to.' );
		}
		return array(
			'from'     => '' !== $from ? $from : null,
			'to'       => '' !== $to ? $to : null,
			'gmt_from' => '' !== $from ? get_gmt_from_date( $from . ' 00:00:00' ) : null,
			'gmt_to'   => '' !== $to ? get_gmt_from_date( $to . ' 23:59:59' ) : null,
		);
	}

	/**
	 * " AND column BETWEEN ..." for a range (values escaped).
	 *
	 * @param string $column Column.
	 * @param array  $range  Range.
	 * @return string
	 */
	private static function dateWhere( string $column, array $range ): string {
		global $wpdb;
		$sql = '';
		if ( $range['gmt_from'] ) {
			$sql .= $wpdb->prepare( " AND {$column} >= %s", $range['gmt_from'] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		if ( $range['gmt_to'] ) {
			$sql .= $wpdb->prepare( " AND {$column} <= %s", $range['gmt_to'] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		return $sql;
	}

	/**
	 * Paid statuses without the wc- prefix (as the tools report them).
	 *
	 * @return array
	 */
	private static function paidStatuses(): array {
		return array_values( function_exists( 'wc_get_is_paid_statuses' ) ? (array) wc_get_is_paid_statuses() : array( 'processing', 'completed' ) );
	}

	/**
	 * Paid statuses as stored (wc- prefix).
	 *
	 * @return array
	 */
	private static function dbStatuses(): array {
		return array_map(
			static function ( $status ) {
				return 0 === strpos( $status, 'wc-' ) ? $status : 'wc-' . $status;
			},
			self::paidStatuses()
		);
	}

	/**
	 * Whether orders live in the HPOS tables.
	 *
	 * @return bool
	 */
	private static function hpos(): bool {
		return class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/**
	 * A GMT MySQL date as ISO 8601 (UTC), or null.
	 *
	 * @param string|null $gmt Date.
	 * @return string|null
	 */
	private static function iso( $gmt ) {
		return $gmt ? gmdate( 'c', strtotime( $gmt . ' UTC' ) ) : null;
	}
}
