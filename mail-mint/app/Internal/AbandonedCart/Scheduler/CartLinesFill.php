<?php
/**
 * Class CartLinesFill
 *
 * @package Mint\MRM\Internal\AbandonedCart\Scheduler
 * @since 1.33.0
 */

namespace Mint\MRM\Internal\AbandonedCart\Scheduler;

use Mint\MRM\DataBase\Tables\AbandonedCartLinesSchema;
use Mint\MRM\DataBase\Tables\AbandonedCartSchema;
use Mint\MRM\Internal\AbandonedCart\AbandonedCart;
use Mint\MRM\Internal\AbandonedCart\Helper\CartLines;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Reads the plugin's own cart tables directly.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL

/**
 * Writes lines for carts saved before the lines table, and repairs the table (spec 0007, AC-13, AC-18).
 *
 * @since 1.33.0
 */
class CartLinesFill {

	/**
	 * Option that holds the state: `status` (`pending`, `done`), `cursor`, `version`, `updated_at`.
	 *
	 * @since 1.33.0
	 */
	const OPTION = 'mint_cart_lines_fill';

	/**
	 * Set once the lines table is known to exist. Cleared when it is found missing.
	 *
	 * @since 1.33.0
	 */
	const TABLE_FLAG = '_mrm_cart_lines_table_ready';

	/**
	 * Action Scheduler hook of one fill batch.
	 *
	 * @since 1.33.0
	 */
	const HOOK = 'mailmint_fill_cart_lines';

	/**
	 * Seconds without progress before the fill is queued again.
	 *
	 * @since 1.33.0
	 */
	const STALLED_AFTER = 600;

	/**
	 * Carts one batch reads.
	 *
	 * @var int
	 * @since 1.33.0
	 */
	public static $batch_size = 500;

	/**
	 * CartLinesFill constructor.
	 *
	 * @since 1.33.0
	 */
	public function __construct() {
		add_action( self::HOOK, array( __CLASS__, 'run_batch' ) );
		add_action( 'init', array( __CLASS__, 'maintain' ), 20 );
	}

	/**
	 * Whether every cart has its lines, so a query on them gives a whole answer.
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	public static function is_ready() {
		if ( 'done' !== self::state()['status'] ) {
			return false;
		}
		if ( self::table_exists() ) {
			return true;
		}

		delete_option( self::TABLE_FLAG );
		return false;
	}

	/**
	 * Repair what is missing and keep the fill moving. Runs on `init`.
	 *
	 * @param bool|null $owned_by_pro Test seam. Production passes nothing.
	 * @return void
	 * @since 1.33.0
	 */
	public static function maintain( $owned_by_pro = null ) {
		// `init` passes an empty string.
		$owned_by_pro = is_bool( $owned_by_pro ) ? $owned_by_pro : AbandonedCart::is_owned_by_pro();
		$state        = self::state();

		// An older Pro saves carts without lines, so the next Free to track them must fill again.
		if ( $owned_by_pro ) {
			if ( '' !== $state['version'] ) {
				self::save_state( array( 'version' => '' ) );
			}
			return;
		}

		if ( 'yes' !== get_option( '_mrm_abandoned_cart_tables_ready' ) ) {
			return;
		}

		$created = false;
		if ( 'yes' !== get_option( self::TABLE_FLAG ) ) {
			if ( ! self::table_exists() ) {
				( new AbandonedCartLinesSchema() )->get_sql();
				if ( ! self::table_exists() ) {
					return;
				}
				$created = true;
			}
			update_option( self::TABLE_FLAG, 'yes' );
		}

		// A fresh install has no cart to fill.
		if ( false === get_option( self::OPTION ) && ! self::has_carts() ) {
			self::save_state(
				array(
					'status'  => 'done',
					'version' => MRM_VERSION,
				)
			);
			return;
		}

		// Any other version, older or newer, may have saved carts without lines.
		if ( $created || MRM_VERSION !== $state['version'] ) {
			self::save_state(
				array(
					'status'     => 'pending',
					'cursor'     => 0,
					'version'    => MRM_VERSION,
					// Zero reads as stalled, so a queue that is not loaded yet is retried next request.
					'updated_at' => 0,
				)
			);
			$state = self::state();
		}

		if ( 'pending' === $state['status'] && time() - (int) $state['updated_at'] >= self::STALLED_AFTER && function_exists( 'as_enqueue_async_action' ) ) {
			self::queue();
			self::save_state( array( 'updated_at' => time() ) );
		}
	}

	/**
	 * Write the lines of the next carts, then queue the next batch.
	 *
	 * @return void
	 * @since 1.33.0
	 */
	public static function run_batch() {
		global $wpdb;

		$state = self::state();
		if ( 'pending' !== $state['status'] || ! self::table_exists() ) {
			return;
		}

		$carts   = $wpdb->prefix . AbandonedCartSchema::$table_name;
		$started = current_time( 'mysql' );
		$ids     = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$carts} WHERE id > %d ORDER BY id ASC LIMIT %d", $state['cursor'], max( 1, (int) self::$batch_size ) ) );

		foreach ( $ids as $id ) {
			// Read just before writing: a cart saved since the batch started already has its lines.
			$cart = $wpdb->get_row( $wpdb->prepare( "SELECT items, updated_at FROM {$carts} WHERE id = %d", $id ) );
			if ( $cart && (string) $cart->updated_at <= $started ) {
				CartLines::replace( $id, $cart->items );
			}
		}

		// A repair that restarted the fill while this batch ran wins.
		if ( self::state()['cursor'] !== $state['cursor'] ) {
			return;
		}

		self::save_state(
			array(
				'status'     => $ids ? 'pending' : 'done',
				'cursor'     => $ids ? (int) end( $ids ) : (int) $state['cursor'],
				'updated_at' => time(),
			)
		);

		if ( $ids && function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HOOK, array(), CartGroupJanitor::GROUP );
		}
	}

	/**
	 * Read the state, with every key present.
	 *
	 * @return array
	 * @since 1.33.0
	 */
	public static function state() {
		$state = get_option( self::OPTION, array() );

		return ( is_array( $state ) ? $state : array() ) + array(
			'status'     => 'pending',
			'cursor'     => 0,
			'version'    => '',
			'updated_at' => 0,
		);
	}

	/**
	 * Write changes into the state.
	 *
	 * @param array $changes Keys to change.
	 * @return void
	 * @since 1.33.0
	 */
	private static function save_state( array $changes ) {
		// Autoloaded: `init` reads it on every request, and it is small.
		update_option( self::OPTION, $changes + self::state(), true );
	}

	/**
	 * Queue one batch, replacing any that stalled.
	 *
	 * @return void
	 * @since 1.33.0
	 */
	private static function queue() {
		as_unschedule_all_actions( self::HOOK );
		as_enqueue_async_action( self::HOOK, array(), CartGroupJanitor::GROUP );
	}

	/**
	 * Whether any cart is stored.
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	private static function has_carts() {
		global $wpdb;
		$carts = $wpdb->prefix . AbandonedCartSchema::$table_name;

		return (bool) $wpdb->get_var( "SELECT 1 FROM {$carts} LIMIT 1" );
	}

	/**
	 * Whether the lines table is there.
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	private static function table_exists() {
		global $wpdb;
		$table = $wpdb->prefix . AbandonedCartLinesSchema::$table_name;

		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;
	}
}
