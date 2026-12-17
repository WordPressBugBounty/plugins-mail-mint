<?php
/**
 * REST API WCSetting Controller
 *
 * Handles requests to the WooCommerce settings endpoint.
 *
 * @author   MRM Team
 * @category API
 * @package  MRM
 * @since    1.0.0
 */

namespace Mint\MRM\Admin\API\Controllers;

use Mint\MRM\Internal\Commerce\CountedStatuses;
use Mint\MRM\DataBase\Tables\ContactGroupSchema;
use Mint\MRM\Internal\Frontend\WooCommerceCheckoutContact;
use Mint\MRM\Utilities\Helper\WPMLHelper;
use MRM\Common\MrmCommon;
use WP_REST_Request;

/**
 * This is the main class that controls the WooCommerce setting feature. Its responsibilities are:
 *
 * - Create or update WooCommerce settings
 * - Retrieve WooCommerce settings from options table
 *
 * @package Mint\MRM\Admin\API\Controllers
 */
class WCSettingController extends SettingBaseController {

	/**
	 * Update WooCommerce global settings into wp_option table
	 *
	 * @param WP_REST_Request $request Request object used to generate the response.
	 * @return WP_REST_Response|WP_Error
	 * @since 1.0.0
	 */
	public function create_or_update( WP_REST_Request $request ) {
		$params = MrmCommon::get_api_params_values( $request );
		$params = is_array( $params ) && ! empty( $params ) ? $params : array(
			'enable'                      => true,
			'checkbox_label'              => 'I would like to receive exclusive emails with discounts and product information.',
			'lists'                       => array(),
			'tags'                        => array(),
			'auto_coupon_cleanup_enabled' => false,
			'auto_coupon_cleanup_number'  => 7,
			'auto_coupon_cleanup_unit'    => 'day',
		);

		if ( is_array( $params ) && ! empty( $params ) ) {
			// Validate auto_coupon_cleanup_number: must be a positive integer (>= 1).
			if ( isset( $params['auto_coupon_cleanup_number'] ) ) {
				$cleanup_number = filter_var( $params['auto_coupon_cleanup_number'], FILTER_VALIDATE_INT );
				if ( false === $cleanup_number || $cleanup_number < 1 ) {
					return new \WP_REST_Response(
						array( 'message' => __( 'auto_coupon_cleanup_number must be a positive integer (>= 1).', 'mrm' ) ),
						400
					);
				}
			}

			// Validate auto_coupon_cleanup_unit: must be one of day, week, month.
			if ( isset( $params['auto_coupon_cleanup_unit'] ) ) {
				$allowed_units = array( 'day', 'week', 'month' );
				if ( ! in_array( $params['auto_coupon_cleanup_unit'], $allowed_units, true ) ) {
					return new \WP_REST_Response(
						array( 'message' => __( 'auto_coupon_cleanup_unit must be one of: day, week, month.', 'mrm' ) ),
						400
					);
				}
			}

			// The picker's option list is sent with the settings on read. It is never stored.
			unset( $params['countable_order_statuses'] );

			// Counted order statuses: checked when sent, kept as stored when the save does not send them.
			if ( array_key_exists( CountedStatuses::KEY, $params ) ) {
				$counted = CountedStatuses::sanitize( $params[ CountedStatuses::KEY ] );
				if ( is_wp_error( $counted ) ) {
					return new \WP_REST_Response( array( 'message' => $counted->get_error_message() ), 400 );
				}
				$params[ CountedStatuses::KEY ] = $counted;
			} else {
				$stored = get_option( '_mrm_woocommerce_settings', array() );
				if ( is_array( $stored ) && isset( $stored[ CountedStatuses::KEY ] ) ) {
					$params[ CountedStatuses::KEY ] = $stored[ CountedStatuses::KEY ];
				}
			}

			// Register the opt-in checkbox label with WPML String Translation so it is translatable per language (no-op without WPML).
			if ( ! empty( $params['checkbox_label'] ) ) {
				WPMLHelper::register_string( WooCommerceCheckoutContact::OPTIN_LABEL_STRING, $params['checkbox_label'] );
			}

			$counted_before = CountedStatuses::get();

			if ( update_option( '_mrm_woocommerce_settings', $params ) ) {
				// A different set of counted statuses changes every customer's totals.
				$counted_after = CountedStatuses::get();
				sort( $counted_before );
				sort( $counted_after );
				if ( $counted_before !== $counted_after ) {
					\Mint\MRM\Internal\Commerce\OrderIndexBuilder::recompute_all();
				}

				/**
				 * Fires after auto-coupon cleanup settings are successfully saved.
				 *
				 * @param array $params The full settings array that was persisted.
				 * @since 1.19.5
				 */
				do_action( 'mailmint_auto_coupon_cleanup_settings_saved', $params );
				return $this->get_success_response( __( 'WooCommerce settings have been successfully saved.', 'mrm' ) );
			}
			return $this->get_error_response( __( 'No changes have been made.', 'mrm' ) );
		}
	}

	/**
	 * Get WooCommerce global settings from wp_option table
	 *
	 * @param WP_REST_Request $request Request object used to generate the response.
	 * @return WP_REST_Response
	 * @since 1.0.0
	 */
	public function get( WP_REST_Request $request ) {
		$default  = array(
			'enable'                        => true,
			'checkbox_label' 		        => 'I would like to receive exclusive emails with discounts and product information.',
			'lists'          		        => array(),
			'tags'           		        => array(),
			'auto_coupon_cleanup_enabled'   => false,
			'auto_coupon_cleanup_number'    => 7,
			'auto_coupon_cleanup_unit'      => 'day',
		);
		$settings = get_option( '_mrm_woocommerce_settings', $default );
		$settings = $this->validate_groups( $settings );
		update_option( '_mrm_woocommerce_settings', $settings );
		$settings = is_array( $settings ) && ! empty( $settings ) ? $settings : $default;

		// What counts as a purchase, and what the picker may offer. The second is not stored.
		$settings[ CountedStatuses::KEY ]     = CountedStatuses::get();
		$settings['countable_order_statuses'] = array();
		foreach ( CountedStatuses::allowed() as $name => $label ) {
			$settings['countable_order_statuses'][] = array(
				'value' => $name,
				'label' => $label,
			);
		}

		return $this->get_success_response_data( $settings );
	}

	/**
	 * Progress of the WooCommerce order index.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 * @since 1.33.0
	 */
	public function get_index_state( WP_REST_Request $request ) {
		return $this->get_success_response_data( $this->index_state() );
	}

	/**
	 * Rebuild the WooCommerce order index from the first order, then every customer's totals.
	 *
	 * Works in any state: a build that is running is cancelled and started over.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 * @since 1.33.0
	 */
	public function rebuild_index( WP_REST_Request $request ) {
		$started = \Mint\MRM\Internal\Commerce\OrderIndexBuilder::start( true );

		if ( is_wp_error( $started ) ) {
			return new \WP_REST_Response( array( 'message' => $started->get_error_message() ), 400 );
		}

		return $this->get_success_response_data( $this->index_state() );
	}

	/**
	 * The index state as the settings screen reads it.
	 *
	 * @return array
	 * @since 1.33.0
	 */
	private function index_state() {
		$state = \Mint\MRM\Internal\Commerce\OrderIndexBuilder::state();
		$done  = (int) $state['position'];
		$total = (int) $state['total'];

		return array(
			'wc_loaded'   => function_exists( 'wc_get_orders' ),
			'status'      => $state['status'],
			'done'        => $done,
			'total'       => $total,
			'failed'      => (int) $state['failed'],
			// Orders placed during a build push "done" past "total".
			'percent'     => min( 100, (int) floor( $done / max( 1, $total ) * 100 ) ),
			'started_at'  => $state['started_at'],
			'finished_at' => $state['finished_at'],
			// The pass that adds places, shipping and attributes to orders indexed before 1.21.0.
			'fill'        => array(
				'status'  => $state['fill'],
				'done'    => (int) $state['fill_done'],
				'total'   => (int) $state['fill_total'],
				'percent' => min( 100, (int) floor( (int) $state['fill_done'] / max( 1, (int) $state['fill_total'] ) * 100 ) ),
			),
		);
	}

	/**
	 * Trigger a background sync of WooCommerce order data into the mint_wc_customers table.
	 *
	 * Creates the table up front, synchronously, so the response reflects whether it actually
	 * exists rather than only whether a job was queued — the batch processor cannot report a
	 * failed CREATE back to the user, and a site whose Action Scheduler queue is stalled would
	 * otherwise see a success message and no table.
	 *
	 * Then starts a rebuild of the order index (OrderIndexBuilder), which runs in batches through
	 * Action Scheduler and recomputes every customer's totals when it has read all orders.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 * @since 1.14.0
	 */
	public function sync_customers( WP_REST_Request $request ) {
		// Whether WooCommerce is loaded, not whether it is in this site's list of active plugins: that list misses a network activated WooCommerce.
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return $this->get_error_response( __( 'WooCommerce is not active.', 'mrm' ) );
		}

		global $wpdb;
		$table = $wpdb->prefix . \Mint\MRM\DataBase\Tables\WCCustomerSchema::$table_name;

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			( new \Mint\MRM\DataBase\Tables\WCCustomerSchema() )->get_sql();

			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
				return $this->get_error_response(
					/* translators: %s: database table name. */
					sprintf( __( 'Could not create the %s database table. Please check that your database user has CREATE TABLE permission.', 'mrm' ), $table )
				);
			}
		}

		// Rebuilds the order index, then every customer's totals from it. The totals keep their values until it finishes.
		$started = \Mint\MRM\Internal\Commerce\OrderIndexBuilder::start( true );
		if ( is_wp_error( $started ) ) {
			return $this->get_error_response( $started->get_error_message() );
		}

		return $this->get_success_response( __( 'WooCommerce customer sync has been started. It will complete in the background.', 'mrm' ) );
	}

	/**
	 * Trigger a background sync of Easy Digital Downloads order data into the mint_edd_customers table.
	 *
	 * Mirrors sync_customers(): creates the table synchronously so the response reflects reality,
	 * cancels any pending EDD sync, then schedules the first batch. DatabaseMigrator::sync_edd_customers_batch
	 * processes subsequent batches via Action Scheduler.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 * @since 1.31.3
	 */
	public function sync_edd_customers( WP_REST_Request $request ) {
		if ( ! MrmCommon::is_edd_active() ) {
			return $this->get_error_response( __( 'Easy Digital Downloads is not active.', 'mrm' ) );
		}

		global $wpdb;
		$table = $wpdb->prefix . \Mint\MRM\DataBase\Tables\EDDCustomerSchema::$table_name;

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			( new \Mint\MRM\DataBase\Tables\EDDCustomerSchema() )->get_sql();

			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
				return $this->get_error_response(
					/* translators: %s: database table name. */
					sprintf( __( 'Could not create the %s database table. Please check that your database user has CREATE TABLE permission.', 'mrm' ), $table )
				);
			}
		}

		// Hook only: with a group set, Action Scheduler cancels just actions whose args are exactly array().
		as_unschedule_all_actions( 'mail_mint_sync_edd_customers' );

		as_schedule_single_action(
			time() + 5,
			'mail_mint_sync_edd_customers',
			array( 'offset' => 0 ),
			'mail-mint-edd-sync'
		);

		return $this->get_success_response( __( 'Easy Digital Downloads customer sync has been started. It will complete in the background.', 'mrm' ) );
	}

	/**
	 * Validate selected tags/lists in the WooCommerce setting in MRM are still exists or not
	 *
	 * @param array $settings MRM WooCommerce Settings.
	 *
	 * @return array
	 * @since 1.0.0
	 */
	private function validate_groups( $settings ) {
		if ( isset( $settings[ 'lists' ] ) ) {
			foreach ( $settings[ 'lists' ] as $key => $list ) {
				if ( isset( $list[ 'id' ] ) && ! $this->is_group_exist( (int) $list[ 'id' ], 'lists' ) ) {
					unset( $settings[ 'lists' ][ $key ] );
					$settings[ 'lists' ] = array_values( $settings[ 'lists' ] );
				}
			}
		}
		if ( isset( $settings[ 'tags' ] ) ) {
			foreach ( $settings[ 'tags' ] as $key => $list ) {
				if ( isset( $list[ 'id' ] ) && ! $this->is_group_exist( (int) $list[ 'id' ], 'tags' ) ) {
					unset( $settings[ 'tags' ][ $key ] );
					$settings[ 'tags' ] = array_values( $settings[ 'tags' ] );
				}
			}
		}
		return $settings;
	}

	/**
	 * Check existing tag, list or segment on database
	 *
	 * @param mixed  $id Group id.
	 * @param string $type Group type.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	private function is_group_exist( $id, $type ) {
		global $wpdb;
		$group_table = $wpdb->prefix . ContactGroupSchema::$table_name;

		$select_query = $wpdb->prepare( 'SELECT `id` FROM %1s WHERE `id` = %d AND type = %s', $group_table, (int) $id, $type ); //phpcs:ignore
		$group_id = $wpdb->get_var( $select_query ); //phpcs:ignore
		return $group_id && (int) $group_id === (int) $id;
	}
}
