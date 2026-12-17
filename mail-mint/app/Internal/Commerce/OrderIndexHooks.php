<?php
/**
 * Keeps the WooCommerce order index current as orders change.
 *
 * @package Mint\MRM\Internal\Commerce
 * @since 1.33.0
 */

namespace Mint\MRM\Internal\Commerce;

use Mint\MRM\DataBase\Tables\WCOrderIndexSchema;

// This class updates the order index's own table directly when an account email changes.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

/**
 * A change to an order only queues a background action for it. The action reindexes the order
 * and, once the index is fully built, recomputes the totals of every customer it touches.
 * Checkout and order saves do no index work themselves.
 *
 * Always registered. Every callback does nothing when WooCommerce is not loaded.
 *
 * @since 1.33.0
 */
class OrderIndexHooks {

	/**
	 * Action Scheduler hook that reindexes one order, and the group of all index actions.
	 *
	 * @since 1.33.0
	 */
	const INDEX_ACTION = 'mailmint_index_wc_order';
	const GROUP        = 'mail-mint-wc-index';

	/**
	 * How many times a failing reindex is tried before the order is listed as failed.
	 *
	 * @since 1.33.0
	 */
	const MAX_ATTEMPTS = 3;

	/**
	 * Register every hook.
	 *
	 * @return void
	 * @since 1.33.0
	 */
	public function register() {
		// Created, updated (a status change is an update), refunded.
		add_action( 'woocommerce_new_order', array( $this, 'queue' ), 100, 1 );
		add_action( 'woocommerce_update_order', array( $this, 'queue' ), 100, 1 );
		add_action( 'woocommerce_order_refunded', array( $this, 'queue' ), 100, 1 );
		add_action( 'woocommerce_refund_deleted', array( $this, 'queue_parent_of_deleted_refund' ), 100, 2 );
		// With HPOS a refund deleted through the REST API fires nothing that still knows its order, except this.
		add_action( 'woocommerce_rest_delete_shop_order_refund_object', array( $this, 'queue_parent_of_rest_deleted_refund' ), 100, 3 );

		// Trashed, restored, deleted. The "before" hook still sees a refund, so its parent order can be found.
		add_action( 'woocommerce_trash_order', array( $this, 'queue' ), 100, 1 );
		add_action( 'woocommerce_untrash_order', array( $this, 'queue' ), 100, 1 );
		add_action( 'woocommerce_before_delete_order', array( $this, 'queue' ), 100, 1 );
		add_action( 'woocommerce_delete_order', array( $this, 'queue' ), 100, 1 );

		// The same three where orders are stored as posts.
		add_action( 'wp_trash_post', array( $this, 'queue_order_post' ), 100, 1 );
		add_action( 'untrashed_post', array( $this, 'queue_order_post' ), 100, 1 );
		add_action( 'before_delete_post', array( $this, 'queue_order_post' ), 100, 1 );

		// The account that placed an order changes its email, or is deleted.
		add_action( 'profile_update', array( $this, 'account_email_changed' ), 100, 2 );
		add_action( 'deleted_user', array( $this, 'account_deleted' ), 100, 3 );

		add_action( self::INDEX_ACTION, array( $this, 'run' ), 10, 2 );

		// The background build, its totals pass, and the check that starts or restarts them.
		add_action( OrderIndexBuilder::BUILD_ACTION, array( OrderIndexBuilder::class, 'run_batch' ) );
		add_action( OrderIndexBuilder::TOTALS_ACTION, array( OrderIndexBuilder::class, 'run_totals_batch' ) );
		add_action( OrderIndexBuilder::FILL_ACTION, array( OrderIndexBuilder::class, 'run_fill_batch' ) );
		add_action( 'init', array( OrderIndexBuilder::class, 'maybe_start' ), 20 );
	}

	/**
	 * Queue a reindex of an order, unless one is already waiting.
	 *
	 * A refund id is swapped for its order. An action that is already running does not block a
	 * new one, so a change made while it runs is not lost.
	 *
	 * @param int $order_id Order or refund id.
	 * @return void
	 * @since 1.33.0
	 */
	public function queue( $order_id ) {
		if ( ! function_exists( 'wc_get_order' ) || ! function_exists( 'as_enqueue_async_action' ) || ! function_exists( 'as_get_scheduled_actions' ) ) {
			return;
		}

		$order_id = (int) $order_id;
		$order    = $order_id ? wc_get_order( $order_id ) : false;
		if ( $order instanceof \WC_Order_Refund ) {
			$order_id = (int) $order->get_parent_id();
		}
		if ( ! $order_id ) {
			return;
		}

		// Action Scheduler's own "unique" flag ignores the arguments, so it cannot tell orders apart.
		$waiting = as_get_scheduled_actions(
			array(
				'hook'     => self::INDEX_ACTION,
				'args'     => array( $order_id ),
				'group'    => self::GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 1,
			),
			'ids'
		);

		if ( ! $waiting ) {
			as_enqueue_async_action( self::INDEX_ACTION, array( $order_id ), self::GROUP );
		}
	}

	/**
	 * Queue the order of a refund that was just deleted.
	 *
	 * @param int $refund_id Refund id.
	 * @param int $order_id Order id.
	 * @return void
	 * @since 1.33.0
	 */
	public function queue_parent_of_deleted_refund( $refund_id, $order_id ) {
		$this->queue( $order_id );
	}

	/**
	 * Queue the order of a refund that was just deleted through the REST API.
	 *
	 * @param \WC_Order_Refund $refund The deleted refund. Its own id is gone, its order id is not.
	 * @param mixed            $response The REST response.
	 * @param mixed            $request The REST request, which names the order.
	 * @return void
	 * @since 1.33.0
	 */
	public function queue_parent_of_rest_deleted_refund( $refund, $response = null, $request = null ) {
		$order_id = ( $request instanceof \WP_REST_Request && $request['order_id'] ) ? (int) $request['order_id'] : 0;

		if ( ! $order_id && is_object( $refund ) && method_exists( $refund, 'get_parent_id' ) ) {
			$order_id = (int) $refund->get_parent_id();
		}

		$this->queue( $order_id );
	}

	/**
	 * Queue an order, or the order of a refund, that is stored as a post.
	 *
	 * @param int $post_id Post id.
	 * @return void
	 * @since 1.33.0
	 */
	public function queue_order_post( $post_id ) {
		if ( in_array( get_post_type( $post_id ), array( 'shop_order', 'shop_order_refund' ), true ) ) {
			$this->queue( $post_id );
		}
	}

	/**
	 * Reindex one order, then recompute the totals of the customers it touches.
	 *
	 * While the index is still being built the totals are left alone: the pass at the end of
	 * the build computes them, so no customer shows totals from a half built index.
	 *
	 * @param int $order_id Order id.
	 * @param int $attempt Which try this is, from 1.
	 * @return void
	 * @since 1.33.0
	 */
	public function run( $order_id, $attempt = 1 ) {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return;
		}

		$order_id = (int) $order_id;
		$attempt  = max( 1, (int) $attempt );

		$failure = null;

		try {
			$order = wc_get_order( $order_id );
			if ( $order instanceof \WC_Order_Refund ) {
				$order_id = (int) $order->get_parent_id();
				$order    = wc_get_order( $order_id );
			}

			$indexer = new OrderIndexer();
			$emails  = ( ! $order || 'shop_order' !== $order->get_type() || 'trash' === $order->get_status() )
				? $indexer->remove( $order_id )
				: $indexer->index( $order_id );

			if ( is_wp_error( $emails ) ) {
				$failure = $emails->get_error_message();
			} elseif ( OrderIndexBuilder::is_ready() ) {
				$totals = new CustomerTotals();
				foreach ( $emails as $email ) {
					$totals->recompute( $email );
				}
			}
		} catch ( \Throwable $error ) {
			$failure = $error->getMessage();
		}

		if ( null === $failure ) {
			return;
		}

		if ( $attempt < self::MAX_ATTEMPTS && function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + 60 * $attempt, self::INDEX_ACTION, array( $order_id, $attempt + 1 ), self::GROUP );
			return;
		}

		// Order id and error text only: no customer data goes to the log.
		error_log( sprintf( 'Mail Mint: order %d could not be indexed. %s', $order_id, $failure ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		OrderIndexBuilder::add_failed( $order_id );
	}

	/**
	 * Move orders to the new email when the account that placed them changes its email.
	 *
	 * @param int      $user_id User id.
	 * @param \WP_User $old_user_data The user before the update.
	 * @return void
	 * @since 1.33.0
	 */
	public function account_email_changed( $user_id, $old_user_data ) {
		$user = get_userdata( $user_id );
		$old  = OrderIndexer::normalize_email( isset( $old_user_data->user_email ) ? $old_user_data->user_email : '' );
		$new  = $user ? OrderIndexer::normalize_email( $user->user_email ) : '';

		if ( '' !== $old && $old !== $new ) {
			$this->replace_account_email( $old, $new );
		}
	}

	/**
	 * Clear the account email on the orders of an account that was deleted.
	 *
	 * @param int           $user_id User id.
	 * @param int|null      $reassign User the content was reassigned to.
	 * @param \WP_User|null $user The deleted user.
	 * @return void
	 * @since 1.33.0
	 */
	public function account_deleted( $user_id, $reassign = null, $user = null ) {
		$old = OrderIndexer::normalize_email( $user && isset( $user->user_email ) ? $user->user_email : '' );

		if ( '' !== $old ) {
			$this->replace_account_email( $old, '' );
		}
	}

	/**
	 * Change the account email on indexed orders, and recompute both customers.
	 *
	 * @param string $old Email the orders hold now.
	 * @param string $new Email to store, or '' to clear it.
	 * @return void
	 * @since 1.33.0
	 */
	private function replace_account_email( $old, $new ) {
		global $wpdb;

		$changed = $wpdb->update( $wpdb->prefix . WCOrderIndexSchema::$table_name, array( 'account_email' => $new ), array( 'account_email' => $old ) );

		if ( $changed && OrderIndexBuilder::is_ready() ) {
			$totals = new CustomerTotals();
			$totals->recompute( $old );
			$totals->recompute( $new );
		}
	}
}
