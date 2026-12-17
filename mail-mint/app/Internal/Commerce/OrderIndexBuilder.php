<?php
/**
 * State of the WooCommerce order index, and the background build that fills it.
 *
 * @package Mint\MRM\Internal\Commerce
 * @since 1.33.0
 */

namespace Mint\MRM\Internal\Commerce;

use Mint\MRM\DataBase\Tables\WCCustomerSchema;
use Mint\MRM\DataBase\Tables\WCOrderIndexSchema;

// This class empties and reads the order index's own tables directly.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

/**
 * The index is `not_started`, `building` (orders are being read), `totals` (every customer's
 * totals are being recomputed), or `ready`.
 *
 * @since 1.33.0
 */
class OrderIndexBuilder {

	/**
	 * Option that holds the state.
	 *
	 * @since 1.33.0
	 */
	const OPTION = '_mrm_wc_order_index_state';

	/**
	 * Most failed order ids kept in the state.
	 *
	 * @since 1.33.0
	 */
	const MAX_FAILED = 1000;

	/**
	 * Action Scheduler hooks of the build and of the totals pass.
	 *
	 * @since 1.33.0
	 */
	const BUILD_ACTION  = 'mailmint_build_wc_order_index';
	const TOTALS_ACTION = 'mailmint_recompute_wc_totals';

	/**
	 * Action Scheduler hook of the fill pass: it indexes every indexed order again, to add data a
	 * newer index stores (spec 0006, AC-21).
	 *
	 * @since 1.33.0
	 */
	const FILL_ACTION = 'mailmint_fill_wc_order_index';

	/**
	 * Orders one fill batch may read, and the seconds it may take.
	 *
	 * @var int
	 * @since 1.33.0
	 */
	public static $fill_batch_size = 500;

	/**
	 * Seconds one fill batch may take before it queues the next.
	 *
	 * @var int|float
	 * @since 1.33.0
	 */
	public static $fill_budget = 20;

	/**
	 * Orders read per build batch, and customers recomputed per totals batch.
	 *
	 * @var int
	 * @since 1.33.0
	 */
	public static $batch_size = 200;

	/**
	 * Read the state, with every key present.
	 *
	 * @return array
	 * @since 1.33.0
	 */
	public static function state() {
		$state = get_option( self::OPTION, array() );

		return ( is_array( $state ) ? $state : array() ) + array(
			'status'         => 'not_started',
			'position'       => 0,
			'total'          => 0,
			'failed'         => 0,
			'failed_ids'     => array(),
			'totals_cursor'  => '',
			'totals_restart' => false,
			'started_at'     => '',
			'finished_at'    => '',
			// `pending`, `running` or `done`. Empty reads as not filled.
			'fill'           => '',
			'fill_cursor'    => 0,
			'fill_done'      => 0,
			'fill_total'     => 0,
		);
	}

	/**
	 * Write changes into the state.
	 *
	 * @param array $changes Keys to change.
	 * @return array The new state.
	 * @since 1.33.0
	 */
	public static function save_state( array $changes ) {
		$state = $changes + self::state();
		// Autoloaded: the start check reads it on every request, and it is small.
		update_option( self::OPTION, $state, true );

		return $state;
	}

	/**
	 * Whether every order is in the index, so a query on it gives a whole answer.
	 *
	 * True while the totals pass still runs: that pass only rewrites `mint_wc_customers`.
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	public static function is_complete() {
		return in_array( self::state()['status'], array( 'ready', 'totals' ), true );
	}

	/**
	 * Whether every indexed order carries the data added in 1.21.0 (places, shipping and attribute lines).
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	public static function is_filled() {
		return 'done' === self::state()['fill'];
	}

	/**
	 * Set the fill state when the 1.21.0 migration runs.
	 *
	 * Orders already indexed lack the new data, including those a build that is still running has
	 * read. A store that never built gets it all from its first build.
	 *
	 * @return void
	 * @since 1.33.0
	 */
	public static function request_fill() {
		self::save_state(
			array(
				'fill'        => 'not_started' === self::state()['status'] ? 'done' : 'pending',
				'fill_cursor' => 0,
				'fill_done'   => 0,
				'fill_total'  => 0,
			)
		);
	}

	/**
	 * Index the next orders of the fill pass, then queue the next batch.
	 *
	 * The index stays complete while this runs, so every other condition keeps working. When no
	 * order is left, failed ones are tried once more and the pass is done.
	 *
	 * @return void
	 * @since 1.33.0
	 */
	public static function run_fill_batch() {
		global $wpdb;

		if ( ! function_exists( 'wc_get_order' ) || ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}

		$state = self::state();
		if ( ! self::is_complete() || ! in_array( $state['fill'], array( 'pending', 'running' ), true ) ) {
			return;
		}

		$orders = $wpdb->prefix . WCOrderIndexSchema::$table_name;
		if ( 'pending' === $state['fill'] ) {
			$state = self::save_state(
				array(
					'fill'        => 'running',
					'fill_cursor' => 0,
					'fill_done'   => 0,
					'fill_total'  => (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$orders}`" ), // phpcs:ignore WordPress.DB.PreparedSQL
				)
			);
		}

		// The ids come from the index itself, which holds every order and pages the same with HPOS on or off.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT order_id FROM `{$orders}` WHERE order_id > %d ORDER BY order_id ASC LIMIT %d", $state['fill_cursor'], max( 1, (int) self::$fill_batch_size ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL

		$indexer = new OrderIndexer();
		$failed  = array();
		$cursor  = (int) $state['fill_cursor'];
		$done    = (int) $state['fill_done'];
		$started = microtime( true );
		foreach ( $ids as $id ) {
			if ( wc_get_order( (int) $id ) ) {
				$failed = array_merge( $failed, self::index_all( array( (int) $id ) ) );
			} else {
				$indexer->remove( (int) $id ); // Deleted without the index hearing of it.
			}
			$cursor = (int) $id;
			++$done;

			if ( microtime( true ) - $started >= self::$fill_budget ) {
				break;
			}
		}

		// A full rebuild started while this batch ran: it writes everything itself.
		$now = self::state();
		if ( 'running' !== $now['fill'] ) {
			return;
		}

		$failed = array_slice( array_values( array_unique( array_merge( array_map( 'intval', (array) $now['failed_ids'] ), $failed ) ) ), 0, self::MAX_FAILED );

		if ( ! $ids ) {
			$failed = self::index_all( $failed );
			self::save_state(
				array(
					'fill'       => 'done',
					'failed_ids' => $failed,
					'failed'     => count( $failed ),
				)
			);
			return;
		}

		self::save_state(
			array(
				'fill_cursor' => $cursor,
				'fill_done'   => $done,
				'failed_ids'  => $failed,
				'failed'      => count( $failed ),
			)
		);
		as_enqueue_async_action( self::FILL_ACTION, array(), OrderIndexHooks::GROUP );
	}

	/**
	 * Whether the index is fully built, so a customer's totals can be recomputed from it.
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	public static function is_ready() {
		return 'ready' === self::state()['status'];
	}

	/**
	 * Remember an order that could not be indexed.
	 *
	 * @param int $order_id WooCommerce order id.
	 * @return void
	 * @since 1.33.0
	 */
	public static function add_failed( $order_id ) {
		$state = self::state();
		$ids   = array_map( 'intval', (array) $state['failed_ids'] );

		if ( ! in_array( (int) $order_id, $ids, true ) && count( $ids ) < self::MAX_FAILED ) {
			$ids[] = (int) $order_id;
		}

		self::save_state(
			array(
				'failed_ids' => $ids,
				'failed'     => count( $ids ),
			)
		);
	}

	/**
	 * Start the build from the first order.
	 *
	 * Cancels a build that is running. With `$reset` the index tables are emptied first.
	 * The customer totals keep their current values until the build has finished.
	 *
	 * @param bool $reset Whether to empty the index tables first.
	 * @return array|\WP_Error The new state.
	 * @since 1.33.0
	 */
	public static function start( $reset ) {
		global $wpdb;

		if ( ! function_exists( 'wc_get_orders' ) || ! function_exists( 'as_enqueue_async_action' ) ) {
			return new \WP_Error( 'mint_wc_not_loaded', __( 'WooCommerce is not active.', 'mrm' ) );
		}

		as_unschedule_all_actions( self::BUILD_ACTION );
		as_unschedule_all_actions( self::TOTALS_ACTION );
		as_unschedule_all_actions( self::FILL_ACTION );

		if ( $reset ) {
			// shortcut: DELETE, not TRUNCATE, because TRUNCATE commits the transaction the WordPress test suite wraps each test in. Slower on a very large index.
			$wpdb->query( 'DELETE FROM `' . $wpdb->prefix . WCOrderIndexSchema::$table_name . '`' ); // phpcs:ignore WordPress.DB.PreparedSQL
			$wpdb->query( 'DELETE FROM `' . $wpdb->prefix . WCOrderIndexSchema::$lines_table_name . '`' ); // phpcs:ignore WordPress.DB.PreparedSQL
		}

		$count = wc_get_orders( self::query_args( 1, 0 ) + array( 'paginate' => true ) );
		$state = self::save_state(
			array(
				'status'         => 'building',
				'position'       => 0,
				'total'          => isset( $count->total ) ? (int) $count->total : 0,
				'failed'         => 0,
				'failed_ids'     => array(),
				'totals_cursor'  => '',
				'totals_restart' => false,
				'started_at'     => current_time( 'mysql', true ),
				'finished_at'    => '',
				// A full build writes everything a fill would add.
				'fill'           => '',
			)
		);

		as_enqueue_async_action( self::BUILD_ACTION, array(), OrderIndexHooks::GROUP );

		return $state;
	}

	/**
	 * Start the build on a site that has never built, and start a stalled build or totals pass again.
	 *
	 * Runs on `init`. Stalled means the state says work is under way but no action is waiting or
	 * running, for example after a crash or after WooCommerce was switched off for a while.
	 *
	 * @return void
	 * @since 1.33.0
	 */
	public static function maybe_start() {
		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_get_orders' ) || ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}

		$status = self::state()['status'];

		if ( 'not_started' === $status ) {
			if ( ! as_has_scheduled_action( self::BUILD_ACTION, null, OrderIndexHooks::GROUP ) ) {
				self::start( false );
			}
		} elseif ( 'building' === $status ) {
			if ( ! as_has_scheduled_action( self::BUILD_ACTION, null, OrderIndexHooks::GROUP ) ) {
				as_enqueue_async_action( self::BUILD_ACTION, array(), OrderIndexHooks::GROUP );
			}
		} elseif ( 'totals' === $status ) {
			if ( ! as_has_scheduled_action( self::TOTALS_ACTION, null, OrderIndexHooks::GROUP ) ) {
				as_enqueue_async_action( self::TOTALS_ACTION, array(), OrderIndexHooks::GROUP );
			}
		}

		// A fill that is waiting or stalled runs once the index holds every order.
		if ( self::is_complete() && in_array( self::state()['fill'], array( 'pending', 'running' ), true ) && ! as_has_scheduled_action( self::FILL_ACTION, null, OrderIndexHooks::GROUP ) ) {
			as_enqueue_async_action( self::FILL_ACTION, array(), OrderIndexHooks::GROUP );
		}
	}

	/**
	 * Read and index the next batch of orders, then queue the next batch.
	 *
	 * When no order is left: retry the failed ones once, then hand over to the totals pass.
	 *
	 * @return void
	 * @since 1.33.0
	 */
	public static function run_batch() {
		if ( ! function_exists( 'wc_get_orders' ) || ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}

		$state = self::state();
		if ( 'building' !== $state['status'] ) {
			return;
		}

		// The build pages by position: WooCommerce has no "order id above N" that works with HPOS on and off.
		$ids = wc_get_orders( self::query_args( max( 1, (int) self::$batch_size ), (int) $state['position'] ) );

		if ( ! $ids ) {
			$retry  = array_map( 'intval', (array) $state['failed_ids'] );
			$failed = self::index_all( $retry );

			self::save_state(
				array(
					'status'         => 'totals',
					'failed_ids'     => $failed,
					'failed'         => count( $failed ),
					'totals_cursor'  => '',
					'totals_restart' => false,
					// Pending only when an update asked for a fill while this build was running: it still owes the earlier orders.
					'fill'           => 'pending' === $state['fill'] ? 'pending' : 'done',
				)
			);
			as_enqueue_async_action( self::TOTALS_ACTION, array(), OrderIndexHooks::GROUP );
			return;
		}

		$failed = array_slice( array_values( array_unique( array_merge( array_map( 'intval', (array) $state['failed_ids'] ), self::index_all( $ids ) ) ) ), 0, self::MAX_FAILED );

		self::save_state(
			array(
				'position'   => (int) $state['position'] + count( $ids ),
				'failed_ids' => $failed,
				'failed'     => count( $failed ),
			)
		);
		as_enqueue_async_action( self::BUILD_ACTION, array(), OrderIndexHooks::GROUP );
	}

	/**
	 * Recompute the next batch of customers, then queue the next batch.
	 *
	 * The first batch also removes totals rows of emails that have no order in the index.
	 * When no customer is left the index is ready.
	 *
	 * @return void
	 * @since 1.33.0
	 */
	public static function run_totals_batch() {
		global $wpdb;

		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}

		$state = self::state();
		if ( 'totals' !== $state['status'] ) {
			return;
		}

		// The counted statuses changed since the last batch: start the pass over.
		if ( $state['totals_restart'] ) {
			$state = self::save_state(
				array(
					'totals_cursor'  => '',
					'totals_restart' => false,
				)
			);
		}

		$orders = $wpdb->prefix . WCOrderIndexSchema::$table_name;
		$totals = $wpdb->prefix . WCCustomerSchema::$table_name;
		$cursor = (string) $state['totals_cursor'];

		// phpcs:disable WordPress.DB.PreparedSQL -- table names come from the prefix and fixed schema names.
		if ( '' === $cursor ) {
			$wpdb->query( "DELETE c FROM `{$totals}` AS c WHERE NOT EXISTS ( SELECT 1 FROM `{$orders}` AS o WHERE o.billing_email = c.email_address OR o.account_email = c.email_address )" );
		}

		$emails = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT e.email FROM ( SELECT billing_email AS email FROM `{$orders}` UNION SELECT account_email AS email FROM `{$orders}` ) AS e WHERE e.email <> '' AND e.email > %s ORDER BY e.email ASC LIMIT %d",
				$cursor,
				max( 1, (int) self::$batch_size )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL

		if ( ! $emails ) {
			self::save_state(
				array(
					'status'      => 'ready',
					'finished_at' => current_time( 'mysql', true ),
				)
			);
			return;
		}

		$customer_totals = new CustomerTotals();
		foreach ( $emails as $email ) {
			$customer_totals->recompute( $email );
		}

		// Read the state again: a change of the counted statuses during this batch asks for a restart, and that must win.
		if ( ! self::state()['totals_restart'] ) {
			self::save_state( array( 'totals_cursor' => (string) end( $emails ) ) );
		}
		as_enqueue_async_action( self::TOTALS_ACTION, array(), OrderIndexHooks::GROUP );
	}

	/**
	 * Recompute every customer's totals from the index, in the background.
	 *
	 * Called when the counted order statuses change. Nothing is read from WooCommerce again.
	 * During a build nothing needs doing: the totals pass at its end uses the new statuses.
	 *
	 * @return void
	 * @since 1.33.0
	 */
	public static function recompute_all() {
		$status = self::state()['status'];

		if ( 'ready' === $status ) {
			self::save_state(
				array(
					'status'         => 'totals',
					'totals_cursor'  => '',
					'totals_restart' => false,
					'finished_at'    => '',
				)
			);
			if ( function_exists( 'as_enqueue_async_action' ) && function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::TOTALS_ACTION, null, OrderIndexHooks::GROUP ) ) {
				as_enqueue_async_action( self::TOTALS_ACTION, array(), OrderIndexHooks::GROUP );
			}
		} elseif ( 'totals' === $status ) {
			self::save_state( array( 'totals_restart' => true ) );
		}
	}

	/**
	 * Arguments that read order ids in ascending id order, any status.
	 *
	 * @param int $limit How many.
	 * @param int $offset How many to skip.
	 * @return array
	 * @since 1.33.0
	 */
	private static function query_args( $limit, $offset ) {
		return array(
			'type'    => 'shop_order',
			'status'  => 'any',
			'orderby' => 'ID',
			'order'   => 'ASC',
			'limit'   => $limit,
			'offset'  => $offset,
			'return'  => 'ids',
		);
	}

	/**
	 * Index a list of orders, and return the ids that failed.
	 *
	 * @param int[] $order_ids Order ids.
	 * @return int[]
	 * @since 1.33.0
	 */
	private static function index_all( array $order_ids ) {
		$indexer = new OrderIndexer();
		$failed  = array();

		foreach ( $order_ids as $order_id ) {
			$failure = null;
			try {
				$result = $indexer->index( (int) $order_id );
				if ( is_wp_error( $result ) ) {
					$failure = $result->get_error_message();
				}
			} catch ( \Throwable $error ) {
				$failure = $error->getMessage();
			}

			if ( null !== $failure ) {
				// Order id and error text only: no customer data goes to the log.
				error_log( sprintf( 'Mail Mint: order %d could not be indexed. %s', $order_id, $failure ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				$failed[] = (int) $order_id;
			}
		}

		return $failed;
	}
}
