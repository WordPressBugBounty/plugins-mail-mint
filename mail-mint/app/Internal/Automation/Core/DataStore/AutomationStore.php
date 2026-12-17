<?php
/**
 * Manage Automation related database operations
 *
 * @package MintMail\App\Internal\Automation
 * @namespace MintMail\App\Internal\Automation
 * @author [MRM Team]
 * @email [support@getwpfunnels.com]
 * @create date 2022-08-09 11:03:17
 * @modify date 2022-08-09 11:03:17
 */

namespace MintMail\App\Internal\Automation;

use Mint\MRM\DataBase\Models\EmailModel;
use Mint\MRM\DataBase\Tables\AutomationMetaSchema;
use Mint\MRM\DataBase\Tables\AutomationLogSchema;
use Mint\MRM\DataBase\Tables\AutomationJobSchema;
use Mint\MRM\DataBase\Tables\AutomationStepMetaSchema;
use Mint\Mrm\Internal\Traits\Singleton;
use Mint\MRM\DataBase\Tables\AutomationSchema;
use Mint\MRM\DataBase\Tables\AutomationStepSchema;
use MintMail\App\Internal\Automation\AutomationStepModel;
use MintMail\App\Internal\Automation\HelperFunctions;
use MintMailPro\Mint_Pro_Helper;
use wpdb;

/**
 * AutomationModel class
 *
 * Manage Automation database related operations.
 *
 * @package MintMail\App\Internal\Automation
 * @namespace MintMail\App\Internal\Automation
 *
 * @version 1.0.0
 */
class AutomationModel {

	use Singleton;

	/**
	 * Create or update automation
	 *
	 * @param array $payload payload.
	 * @return int Automation id.
	 */
	public function create_or_update( $payload ) {
		try {
			if ( isset( $payload['name'], $payload['author'], $payload['trigger_name'], $payload['status'] ) ) {
				$automation_id = '';
				$saved_steps   = array();
				if ( isset( $payload['id'] ) ) {
					$saved_steps = HelperFunctions::get_all_step_by_automation_id( $payload['id'] );
					$response    = $this->update( $payload );
					if ( $response ) {
						$automation_id = $payload['id'];
					}
				} else {
					$automation_id = $this->create( $payload );
				}

				if ( $automation_id ) {
					if ( !empty( $payload['steps'] ) && is_array( $payload['steps'] ) ) {
						$steps            = $payload['steps'];
						$updated_step_ids = array();
						foreach ( $steps as $key => $step ) {
							if ( isset( $step['step_id'] ) ) {

								// Decode base64 encoded email body if present
								if ( isset( $step['settings']['message_data']['body'] ) ) {
									$body = $step['settings']['message_data']['body'];
									
									// Try to decode - if it's base64, it will decode, otherwise it stays as is
									$decoded = base64_decode( $body, true );
									
									// Check if it was valid base64 and the decoded content looks like HTML/text
									if ( $decoded !== false && base64_encode( $decoded ) === $body ) {
										$step['settings']['message_data']['body'] = $decoded;
									}
								}
								
								$step_data = array(
									'id'            => isset( $step['id'] ) ? $step['id'] : '',
									'automation_id' => $automation_id,
									'step_id'       => $step['step_id'],
									'key'           => $step['key'],
									'type'          => $step['type'],
									'settings'      => isset( $step['settings'] ) ? $step['settings'] : array(),
									'next_step_id'  => isset( $step['next_step_id'] ) ? $step['next_step_id'] : '',
								);
								if ( 'logical' === $step['type'] ) {
									$yes_steps                 = !empty( $step['node_data']['yes'] ) ? $step['node_data']['yes'] : array();
									$no_steps                  = !empty( $step['node_data']['no'] ) ? $step['node_data']['no'] : array();
									$step_data['next_step_id'] = array(
										'logical_next_step_id' => isset( $step['logical_next_step_id'] ) ? $step['logical_next_step_id'] : array(),
										'next_step_id' => isset( $step['next_step_id'] ) ? $step['next_step_id'] : '',
									);
									foreach ( $yes_steps as $value => $logical_step ) {
										// Decode base64 encoded email body for logical steps (yes branch)
										if ( isset( $logical_step['settings']['message_data']['body'] ) ) {
											$body = $logical_step['settings']['message_data']['body'];
											$decoded = base64_decode( $body, true );
											
											if ( $decoded !== false && base64_encode( $decoded ) === $body ) {
												$logical_step['settings']['message_data']['body'] = $decoded;
											}
										}
										$logical_step_data = array(
											'id'           => isset( $logical_step['id'] ) ? $logical_step['id'] : '',
											'automation_id' => $automation_id,
											'step_id'      => $logical_step['step_id'],
											'key'          => $logical_step['key'],
											'type'         => $logical_step['type'],
											'settings'     => isset( $logical_step['settings'] ) ? $logical_step['settings'] : array(),
											'next_step_id' => isset( $logical_step['next_step_id'] ) ? $logical_step['next_step_id'] : '',
										);
										if ( !empty( $logical_step['id'] ) ) {
											array_push( $updated_step_ids, $logical_step['id'] );
										}
										$logical_step_id                          = AutomationStepModel::get_instance()->create_or_update( $logical_step_data );
										$step['node_data']['yes'][ $value ]['id'] = $logical_step_id;
										$step_meta_value                          = array(
											'popover_type' => $logical_step['popover_type'],
											'parent_index' => $logical_step['parent_index'],
											'condition_type' => $logical_step['condition_type'],
										);
										HelperFunctions::update_automation_step_meta( $logical_step_id, 'conditional_data', maybe_serialize( $step_meta_value ) );
									}
									foreach ( $no_steps as $no_value => $logical_step ) {
										// Decode base64 encoded email body for logical steps (no branch)
										if ( isset( $logical_step['settings']['message_data']['body'] ) ) {
											$body = $logical_step['settings']['message_data']['body'];
											$decoded = base64_decode( $body, true );
											
											if ( $decoded !== false && base64_encode( $decoded ) === $body ) {
												$logical_step['settings']['message_data']['body'] = $decoded;
											}
										}
										$logical_step_data = array(
											'id'           => isset( $logical_step['id'] ) ? $logical_step['id'] : '',
											'automation_id' => $automation_id,
											'step_id'      => $logical_step['step_id'],
											'key'          => $logical_step['key'],
											'type'         => $logical_step['type'],
											'settings'     => isset( $logical_step['settings'] ) ? $logical_step['settings'] : array(),
											'next_step_id' => isset( $logical_step['next_step_id'] ) ? $logical_step['next_step_id'] : '',
										);
										if ( !empty( $logical_step['id'] ) ) {
											array_push( $updated_step_ids, $logical_step['id'] );
										}
										$logical_step_id                            = AutomationStepModel::get_instance()->create_or_update( $logical_step_data );
										$step['node_data']['no'][ $no_value ]['id'] = $logical_step_id;
										$step_meta_value                            = array(
											'popover_type' => $logical_step['popover_type'],
											'parent_index' => $logical_step['parent_index'],
											'condition_type' => $logical_step['condition_type'],
										);
										HelperFunctions::update_automation_step_meta( $logical_step_id, 'conditional_data', maybe_serialize( $step_meta_value ) );
									}
								}
								if ( !empty( $step['id'] ) ) {
									array_push( $updated_step_ids, $step['id'] );
								}

								$step_id = AutomationStepModel::get_instance()->create_or_update( $step_data );
								if ( 'logical' === $step['type'] ) {
									HelperFunctions::update_automation_step_meta( $step_id, 'conditional_node_step', maybe_serialize( $step['node_data'] ) );
								}
							}
						}
						if ( !empty( $saved_steps ) ) {
							foreach ( $saved_steps as $saved_step ) {
								if ( isset( $saved_step['id'] ) && !in_array( $saved_step['id'], $updated_step_ids ) ) { //phpcs:ignore
									AutomationStepModel::get_instance()->destroy( $saved_step['id'] );
								}
							}
						}
					}

					if ( 'wc_customer_winback' === $payload['trigger_name'] && 'active' === $payload['status'] ) {
						$trigger = !empty( $payload['steps'] ) ? $payload['steps'][0] : array();
						$step_id = isset( $trigger['step_id'] ) ? $trigger['step_id'] : '';

						// Extract settings from the trigger.
						$current = date('Y-m-d');
						$time    = isset( $trigger['settings']['wc_customer_winback_settings']['time_to_check'] ) ? $trigger['settings']['wc_customer_winback_settings']['time_to_check'] : new \DateTime( 'now', wp_timezone() );
						$time    = $current . substr( $time, 10 );
						$time    = Mint_Pro_Helper::get_action_scheduler_starting_timestamp( $time );

						// Prepare arguments for the recurring action callback.
						$args = array(
							'automation_id' => $automation_id,
							'step_id'       => $step_id,
							'offset'        => 0,
							'per_page'      => 20,
						);

						// Check if a scheduled action with the same automation_id exists.
						$group = 'mailmint-process-customer-win-back-' . $automation_id;
						if ( as_has_scheduled_action( 'mailmint_process_customer_win_back_daily', $args, $group ) ) {
							// Unschedule all events with the hook 'mailmint_process_customer_win_back_daily' from the group $group.
    						as_unschedule_all_actions('mailmint_process_customer_win_back_daily', $args, $group);
						}

						/**
						 * Action: mailmint_process_customer_win_back_daily
						 * 
						 * Summary: Fires when processing customer win back steps.
						 * 
						 * Description: This action is triggered when processing customer win back steps.
						 * It provides an opportunity for developers to hook into the re-engage process and perform additional actions or custom logic.
						 * 
						 * @param array $args An array containing information about the customer win back steps being processed.
						 * @since 1.12.0
						 */
						as_schedule_recurring_action( $time, DAY_IN_SECONDS, 'mailmint_process_customer_win_back_daily', $args, $group );
					}

					// Schedule events for anniversary automation.
					if ( 'mint_anniversary_reminder' === $payload['trigger_name'] && 'active' === $payload['status'] ) {
						$trigger = !empty( $payload['steps'] ) ? $payload['steps'][0] : array();
						$step_id = isset( $trigger['step_id'] ) ? $trigger['step_id'] : '';

						// Extract settings from the trigger.
						$current = date('Y-m-d');
						$time    = isset( $trigger['settings']['anniversary']['time_to_check'] ) ? $trigger['settings']['anniversary']['time_to_check'] : new \DateTime( 'now', wp_timezone() );
						$time    = $current . substr($time, 10);
						$time    = Mint_Pro_Helper::get_action_scheduler_starting_timestamp( $time );

						// Prepare arguments for the recurring action callback.
						$args = array(
							'automation_id' => $automation_id,
							'step_id'       => $step_id,
							'offset'        => 0,
							'per_page'      => 20,
						);

						// Check if a scheduled action with the same automation_id exists.
						$group = 'mailmint-process-contact-anniversary-' . $automation_id;
						if ( as_has_scheduled_action( 'mailmint_process_contact_anniversary_daily', $args, $group ) ) {
							// Unschedule all events with the hook 'mailmint_process_contact_anniversary_daily' from the group $group.
    						as_unschedule_all_actions('mailmint_process_contact_anniversary_daily', $args, $group);
						}

						/**
						 * Action: mailmint_process_contact_anniversary_daily
						 * 
						 * Summary: Fires when processing contact anniversary steps.
						 * 
						 * Description: This action is triggered when processing contact anniversary steps.
						 * It provides an opportunity for developers to hook into the anniversary process and perform additional actions or custom logic.
						 * 
						 * @param array $args An array containing information about the contact anniversary steps being processed.
						 * @since 1.11.0
						 */
						as_schedule_recurring_action( $time, DAY_IN_SECONDS, 'mailmint_process_contact_anniversary_daily', $args, $group );
					}

					// Schedule events for Inactive Subscriber automation.
					if ( 'mint_inactive_subscriber' === $payload['trigger_name'] && 'active' === $payload['status'] ) {
						$trigger  = !empty( $payload['steps'] ) ? $payload['steps'][0] : array();
						$step_id  = isset( $trigger['step_id'] ) ? $trigger['step_id'] : '';
						$schedule = isset( $trigger['settings']['inactive_subscriber']['schedule'] ) ? $trigger['settings']['inactive_subscriber']['schedule'] : array();

						$frequency = isset( $schedule['frequency'] ) ? $schedule['frequency'] : 'daily';
						$hour      = isset( $schedule['hour'] )      ? $schedule['hour']      : '09';
						$minute    = isset( $schedule['minute'] )    ? $schedule['minute']    : '00';
						$ampm      = isset( $schedule['ampm'] )      ? $schedule['ampm']      : 'AM';

						// Build the 24-hour time string.
						$hour_24 = ( 'PM' === $ampm && intval( $hour ) < 12 )
							? intval( $hour ) + 12
							: ( ( 'AM' === $ampm && '12' === $hour ) ? 0 : intval( $hour ) );
						$time_string = sprintf( '%02d:%s:00', $hour_24, $minute );

						// Determine the first run date.
						switch ( $frequency ) {
							case 'weekly':
								$weekday     = isset( $schedule['weekday'] ) ? $schedule['weekday'] : 'monday';
								$first_run   = date( 'Y-m-d', strtotime( "next {$weekday}" ) ) . ' ' . $time_string;
								$interval    = WEEK_IN_SECONDS;
								break;
							case 'monthly':
								$month_day = isset( $schedule['month_day'] ) ? $schedule['month_day'] : '1';
								if ( 'last' === $month_day ) {
									$first_run = date( 'Y-m-t' ) . ' ' . $time_string;
								} else {
									$day_num   = intval( $month_day );
									$today_num = intval( date( 'j' ) );
									if ( $today_num >= $day_num ) {
										$first_run = date( 'Y-m-' . sprintf( '%02d', $day_num ), strtotime( 'first day of next month' ) ) . ' ' . $time_string;
									} else {
										$first_run = date( 'Y-m-' . sprintf( '%02d', $day_num ) ) . ' ' . $time_string;
									}
								}
								$interval = 30 * DAY_IN_SECONDS;
								break;
							default: // daily
								$first_run = date( 'Y-m-d' ) . ' ' . $time_string;
								$interval  = DAY_IN_SECONDS;
								break;
						}

						$time = Mint_Pro_Helper::get_action_scheduler_starting_timestamp( $first_run );

						$args = array(
							'automation_id' => $automation_id,
							'step_id'       => $step_id,
							'offset'        => 0,
							'per_page'      => 200,
						);

						$group = 'mailmint-process-inactive-subscriber-' . $automation_id;
						// Cancel any existing scheduled or in-progress jobs for this automation
						// before scheduling a fresh one (e.g. user changed schedule settings).
						if ( class_exists( 'ActionScheduler_Store' ) ) {
							\ActionScheduler_Store::instance()->cancel_actions_by_group( $group );
						}

						/**
						 * Action: mailmint_process_inactive_subscriber_daily
						 *
						 * Summary: Fires when processing inactive subscriber steps.
						 *
						 * Description: This action is triggered when processing inactive subscriber steps.
						 * It provides an opportunity for developers to hook into the inactive subscriber
						 * process and perform additional actions or custom logic.
						 *
						 * @param array $args An array containing information about the inactive subscriber steps being processed.
						 * @since 1.14.0
						 */
						as_schedule_recurring_action( $time, $interval, 'mailmint_process_inactive_subscriber_daily', $args, $group );
					}

					// Cancel scheduled jobs when Inactive Subscriber automation is set to draft.
					if ( 'mint_inactive_subscriber' === $payload['trigger_name'] && 'draft' === $payload['status'] ) {
						$group = 'mailmint-process-inactive-subscriber-' . $automation_id;

						// cancel_actions_by_group() is the only reliable way to cancel all pending
						// jobs in a group when args vary (e.g. different offsets in batch jobs).
						// as_unschedule_all_actions( $hook, array(), $group ) falls into a loop
						// that tries to match by exact (empty) args and never finds a match.
						if ( class_exists( 'ActionScheduler_Store' ) ) {
							\ActionScheduler_Store::instance()->cancel_actions_by_group( $group );
						}
					}

					// Schedule events for WooCommerce Subscription automation.
					if ( 'wcs_subscription_before_renewal' === $payload['trigger_name'] && 'active' === $payload['status'] ) {
						$trigger = !empty( $payload['steps'] ) ? $payload['steps'][0] : array();
						$step_id = isset( $trigger['step_id'] ) ? $trigger['step_id'] : '';

						// Extract settings from the trigger.
						$current = date('Y-m-d');
						$time    = isset( $trigger['settings']['product_settings']['time_to_check'] ) ? $trigger['settings']['product_settings']['time_to_check'] : new \DateTime( 'now', wp_timezone() );
						$time    = $current . substr($time, 10);
						$time    = Mint_Pro_Helper::get_action_scheduler_starting_timestamp( $time );

						// Prepare arguments for the recurring action callback.
						$args = array(
							'automation_id' => $automation_id,
							'step_id'       => $step_id,
							'offset'        => 0,
							'per_page'      => 20,
						);

						// Check if a scheduled action with the same automation_id exists.
						$group = 'mailmint-process-wcs-renewal-' . $automation_id;
						if ( as_has_scheduled_action( 'mailmint_process_wcs_renewal_daily', $args, $group ) ) {
							// Unschedule all events with the hook 'mailmint_process_wcs_renewal_daily' from the group $group.
    						as_unschedule_all_actions('mailmint_process_wcs_renewal_daily', $args, $group);
						}

						/**
						 * Action: mailmint_process_wcs_renewal_daily
						 * 
						 * Summary: Fires when processing WooCommerce Subscription renewal.
						 * 
						 * Description: This action is triggered when processing WooCommerce Subscription renewal.
						 * It provides an opportunity for developers to hook into the WooCommerce Subscription renewal process and perform additional actions or custom logic.
						 * 
						 * @param array $args An array containing information about the WooCommerce Subscription renewal steps being processed.
						 * @since 1.3.3
						 */
						as_schedule_recurring_action( $time, DAY_IN_SECONDS, 'mailmint_process_wcs_renewal_daily', $args, $group );
					}

					// Schedule events for WooCommerce Subscription End automation.
					if ( 'wcs_subscription_before_end' === $payload['trigger_name'] && 'active' === $payload['status'] ) {
						$trigger = !empty( $payload['steps'] ) ? $payload['steps'][0] : array();
						$step_id = isset( $trigger['step_id'] ) ? $trigger['step_id'] : '';

						// Extract settings from the trigger.
						$current = date('Y-m-d');
						$time    = isset( $trigger['settings']['product_settings']['time_to_check'] ) ? $trigger['settings']['product_settings']['time_to_check'] : new \DateTime( 'now', wp_timezone() );
						$time    = $current . substr($time, 10);
						$time    = Mint_Pro_Helper::get_action_scheduler_starting_timestamp( $time );

						// Prepare arguments for the recurring action callback.
						$args = array(
							'automation_id' => $automation_id,
							'step_id'       => $step_id,
							'offset'        => 0,
							'per_page'      => 20,
						);

						// Check if a scheduled action with the same automation_id exists.
						$group = 'mailmint-process-wcs-end-' . $automation_id;
						if ( as_has_scheduled_action( 'mailmint_process_wcs_end_daily', $args, $group ) ) {
							// Unschedule all events with the hook 'mailmint_process_wcs_end_daily' from the group $group.
    						as_unschedule_all_actions('mailmint_process_wcs_end_daily', $args, $group);
						}

						/**
						 * Action: mailmint_process_wcs_end_daily
						 * 
						 * Summary: Fires when processing WooCommerce Subscription end.
						 * 
						 * Description: This action is triggered when processing WooCommerce Subscription end.
						 * It provides an opportunity for developers to hook into the WooCommerce Subscription end process and perform additional actions or custom logic.
						 * 
						 * @param array $args An array containing information about the WooCommerce Subscription end steps being processed.
						 * @since 1.3.3
						 */
						as_schedule_recurring_action( $time, DAY_IN_SECONDS, 'mailmint_process_wcs_end_daily', $args, $group );
					}
					return $automation_id;
				}
			}
		} catch ( \Exception $e ) {
			return false;
		}

		return false;
	}



	/**
	 * Create automation
	 *
	 * @param array $payload payload.
	 * @return int Automation id.
	 */
	public function create( $payload ) {
		try {
			global $wpdb;
			$automations_table = $wpdb->prefix . AutomationSchema::$table_name;
			$wpdb->insert(
				$automations_table,
				array(
					'name'         => $payload['name'],
					'author'       => $payload['author'],
					'trigger_name' => $payload['trigger_name'],
					'status'       => $payload['status'],
					'created_at'   => current_time( 'mysql' ),
					'updated_at'   => current_time( 'mysql' ),
				)
			); // db call ok.
			$automation_id = $wpdb->insert_id;
			do_action( 'mailmint_'.$payload['trigger_name'].'_automation_created' );
			do_action( 'mailmint_automation_created', $automation_id, $payload['trigger_name'] ?? '' );
			return $automation_id;
		} catch ( \Exception $e ) {
			return false;
		}
	}

	/**
	 * Update automation
	 *
	 * @param array $payload payload.
	 * @return bool Automation id.
	 */
	private function update( array $payload ) {
		try {
			global $wpdb;
			$automations_table = $wpdb->prefix . AutomationSchema::$table_name;

			// The payload is the whole automation object as the editor holds it, merged
			// with every request/query parameter (see MrmCommon::get_api_params_values).
			// Anything that is not a real column of the table - `steps`, `created_ago`,
			// `_locale`, `rest_route`, or a query arg appended by another plugin - makes
			// MySQL reject the whole UPDATE with "Unknown column", so keep columns only.
			$data = self::only_table_columns( $automations_table, $payload );

			// `created_at` is a column but must never be rewritten from the client.
			unset( $data['created_at'] );
			// The primary key belongs in the WHERE clause, not in the SET list.
			unset( $data['id'] );

			$data['updated_at'] = current_time( 'mysql' );
			$updated            = $wpdb->update(
				$automations_table,
				$data,
				array( 'id' => $payload['id'] )
			); // db call ok. ; no-cache ok.
			do_action('mailmint_' . $payload['trigger_name'] . '_automation_updated', $payload['id']);

			// Only a real database error means the save failed. `0` just means MySQL
			// found nothing to change - two saves within the same second, or a save
			// that re-sends the values already stored - and the row still holds exactly
			// what the client asked for, so report success as long as the row exists.
			if ( false === $updated ) {
				return false;
			}

			return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $automations_table WHERE id = %d", $payload['id'] ) ); // phpcs:ignore
		} catch ( \Exception $e ) {
			return false;
		}
	}

	/**
	 * Strip every key from a payload that is not a column of the given table.
	 *
	 * $wpdb->update()/insert() turn unknown keys into unknown columns and MySQL then
	 * fails the whole statement, so callers that pass a request payload straight
	 * through must filter it first.
	 *
	 * @param string $table   Fully prefixed table name.
	 * @param array  $payload Payload to filter.
	 * @return array Payload containing known columns only.
	 * @since 1.31.1
	 */
	private static function only_table_columns( $table, array $payload ) {
		global $wpdb;
		static $columns = array();

		if ( ! isset( $columns[ $table ] ) ) {
			$columns[ $table ] = $wpdb->get_col( "SHOW COLUMNS FROM `$table`" ); // phpcs:ignore
		}

		// Never silently drop everything if the lookup failed.
		if ( empty( $columns[ $table ] ) ) {
			return $payload;
		}

		return array_intersect_key( $payload, array_flip( $columns[ $table ] ) );
	}

	/**
	 * Run SQL query to get or search automations automation database
	 *
	 * @param string $order_by sorting order.
	 * @param string $order_type sorting order type.
	 * @param int    $offset offset.
	 * @param int    $limit limit.
	 * @param string $search search.
	 * @param string $status status.
	 *
	 * @return array
	 * @since 1.0.0
	 */
	public static function get_all( $order_by, $order_type, $offset = 0, $limit = 10, $search = '', $status = '' ) {
		global $wpdb;
		$automation_table      = $wpdb->prefix . AutomationSchema::$table_name;
		$automation_meta_table = $wpdb->prefix . AutomationMetaSchema::$table_name;
		$search_terms          = null;
		$condition             = 'WHERE';

		// Validate order_by against whitelist
		$allowed_order_by = array( 'id', 'name', 'created_at', 'status' );
		$order_by         = in_array( $order_by, $allowed_order_by, true ) ? $order_by : 'created_at';

		// Validate order_type against whitelist (ASC or DESC only)
		$allowed_order_types = array( 'asc', 'desc', 'ASC', 'DESC' );
		$order_type_param    = strtolower( $order_type );
		$order_type          = in_array( $order_type_param, array( 'asc', 'desc' ), true ) ? strtoupper( $order_type_param ) : 'DESC';

		// Search automation by name.
		if ( ! empty( $search ) ) {
			$search       = $wpdb->esc_like( $search );
			$search_terms = "WHERE automation.name LIKE '%%$search%%'";
			$condition    = 'AND';
		}

		// Prepare sql results for list view.
		try {
			// Return automations in list view.
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( 'all' === $status ) {
				$select_query = $wpdb->get_results( $wpdb->prepare( "SELECT automation.id,automation.name,automation.status,automation.created_at FROM $automation_table as automation LEFT JOIN $automation_meta_table AS meta ON automation.id = meta.automation_id {$search_terms} {$condition} meta.meta_key = %s AND meta.meta_value = %s ORDER BY automation.{$order_by} {$order_type} LIMIT %d, %d", array( 'source', 'mint', $offset, $limit ) ), ARRAY_A ); // db call ok. ; no-cache ok.
				$count_query  = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $automation_table as automation LEFT JOIN $automation_meta_table AS meta ON automation.id = meta.automation_id {$search_terms} {$condition} meta.meta_key  = %s AND  meta.meta_value  = %s", array( 'source', 'mint' ) ) ); // db call ok. ; no-cache ok.
			} else {
				$select_query = $wpdb->get_results( $wpdb->prepare( "SELECT automation.id,automation.name,automation.status,automation.created_at FROM $automation_table as automation LEFT JOIN $automation_meta_table AS meta ON automation.id = meta.automation_id {$search_terms} {$condition} meta.meta_key = %s AND meta.meta_value = %s AND automation.status = %s ORDER BY automation.{$order_by} {$order_type} LIMIT %d, %d", array( 'source', 'mint', $status, $offset, $limit ) ), ARRAY_A ); // db call ok. ; no-cache ok.
				$count_query  = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $automation_table as automation LEFT JOIN $automation_meta_table AS meta ON automation.id = meta.automation_id {$search_terms} {$condition} meta.meta_key  = %s AND  meta.meta_value  = %s AND automation.status = %s", array( 'source', 'mint', $status ) ) ); // db call ok. ; no-cache ok.
			}

			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			$count       = (int) $count_query;
			$total_pages = ceil( $count / $limit );
			return array(
				'data'        => $select_query,
				'total_pages' => $total_pages,
				'count'       => $count,
			);
		} catch ( \Exception $e ) {
			return null;
		}
	}

	/**
	 * Delete a automation automation the database
	 *
	 * @param mixed $id automation id.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public static function destroy( $id ) {
		global $wpdb;
		$automation_table = $wpdb->prefix . AutomationSchema::$table_name;

		if ( ! self::is_automation_exist( $id ) ) {
			return false;
		}
		self::delete_child_row_by_autoamtion_id( $id );
		EmailModel::delete_scheduled_emails( 'automation_id', $id );
		return $wpdb->delete( $automation_table, array( 'id' => $id ) ); // db call ok. ; no-cache ok.
	}

	/**
	 * Delete multiple forms
	 *
	 * @param array $automation_ids form ids.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public static function destroy_all( $automation_ids ) {
		global $wpdb;
		$automation_table = $wpdb->prefix . AutomationSchema::$table_name;

		if ( is_array( $automation_ids ) && count( $automation_ids ) > 0 ) {
			foreach ( $automation_ids as $automation_id ) {
				EmailModel::delete_scheduled_emails( 'automation_id', $automation_id );
			}
			$automation_ids = implode( ',', array_map( 'intval', $automation_ids ) );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$result = $wpdb->query( $wpdb->prepare( 'DELETE FROM %1s WHERE id IN(%1s)', $automation_table, $automation_ids ) ); //  phpcs:ignore.
			self::delete_all_child_row_by_autoamtion_ids( $automation_ids );
			return $result;
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		return false;
	}

	/**
	 * Check existing automation on database
	 *
	 * @param mixed $id automation id.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public static function is_automation_exist( $id ) {
		global $wpdb;
		$automation_table = $wpdb->prefix . AutomationSchema::$table_name;
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$select_query = $wpdb->prepare( "SELECT * FROM $automation_table WHERE id = %d", array( $id ) );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared
		$results = $wpdb->get_results( $select_query ); // db call ok. ; no-cache ok.
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

		if ( $results ) {
			return true;
		}
		return false;
	}



	/**
	 * Run SQL query to get a automation from automation database
	 *
	 * @param int $id automation id.
	 * @return array
	 * @since 1.0.0
	 */
	public static function get_single( $id ) {
		try {
			global $wpdb;
			$automation_table = $wpdb->prefix . AutomationSchema::$table_name;
			$select_query     = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $automation_table as automation WHERE automation.id = %d", array( $id ) ), ARRAY_A ); //  phpcs:ignore
			if ( is_array( $select_query ) ) {
				foreach ( $select_query as $key =>$data ) {
					if ( isset( $data['id'] ) ) {
						$select_query[ $key ]['steps'] = HelperFunctions::get_all_automation_step_by_id( $id );
						if ( !empty( $select_query[ $key ]['steps'] ) ) {
							foreach ( $select_query[ $key ]['steps'] as $step_key => $step ) {
								$step_enterance = HelperFunctions::count_total_enterance_in_step( $step['step_id'] );
								$step_completed = HelperFunctions::count_completed_step( $step['step_id'] );
								$step_exited    = HelperFunctions::count_exited_step( $step['step_id'] );
								$select_query[ $key ]['steps'][ $step_key ]['enterance'] = $step_enterance;
								$select_query[ $key ]['steps'][ $step_key ]['completed'] = $step_completed;
								$select_query[ $key ]['steps'][ $step_key ]['exited']    = $step_exited;
							}
						}
					}
				}
			}

			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return array(
				'data' => $select_query,
			);
		} catch ( \Exception $e ) {
			return null;
		}
	}


	/**
	 * Delete all row from child table by automation ids
	 *
	 * @param string $automation_ids Automation IDs.
	 * @return bool
	 */
	public static function delete_all_child_row_by_autoamtion_ids( $automation_ids ) {
		if ( $automation_ids ) {
			global $wpdb;
			$automation_meta_table = $wpdb->prefix . AutomationMetaSchema::$table_name;
			$automation_log_table  = $wpdb->prefix . AutomationLogSchema::$table_name;
			$automation_job_table  = $wpdb->prefix . AutomationJobSchema::$table_name;
			$automation_step_table = $wpdb->prefix . AutomationStepSchema::$table_name;

			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %1s WHERE automation_id IN(%1s)', $automation_meta_table, $automation_ids ) ); //  phpcs:ignore.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %1s WHERE automation_id IN(%1s)', $automation_log_table, $automation_ids ) ); //  phpcs:ignore.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %1s WHERE automation_id IN(%1s)', $automation_job_table, $automation_ids ) ); //  phpcs:ignore.
			$step_ids = AutomationStepModel::get_step_ids_by_automation_ids( $automation_ids );
			AutomationStepModel::delete_all_child_row_by_step_ids( $step_ids );
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %1s WHERE automation_id IN(%1s)', $automation_step_table, $automation_ids ) ); //  phpcs:ignore.

			return true;
		}
		return false;
	}


	/**
	 * Delete row from child table by automation id
	 *
	 * @param int $automation_id Automation ID.
	 * @return bool
	 */
	public static function delete_child_row_by_autoamtion_id( $automation_id ) {
		if ( $automation_id ) {
			global $wpdb;
			$automation_meta_table = $wpdb->prefix . AutomationMetaSchema::$table_name;
			$automation_log_table  = $wpdb->prefix . AutomationLogSchema::$table_name;
			$automation_job_table  = $wpdb->prefix . AutomationJobSchema::$table_name;
			$automation_step_table = $wpdb->prefix . AutomationStepSchema::$table_name;

			// Before the automation's own rows go: keep its name and stop its waiting runs (spec 0011).
			\MintMail\App\Internal\Automation\AutomationRuns::forget_automation( $automation_id );

			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->delete( $automation_meta_table, array( 'automation_id' => $automation_id ) ); // db call ok. ; no-cache ok. //  phpcs:ignore.
			$wpdb->delete( $automation_log_table, array( 'automation_id' => $automation_id ) ); // db call ok. ; no-cache ok. //  phpcs:ignore.
			$wpdb->delete( $automation_job_table, array( 'automation_id' => $automation_id ) ); // db call ok. ; no-cache ok. //  phpcs:ignore.
			$step_ids = AutomationStepModel::get_step_ids_by_automation_id( $automation_id );
			AutomationStepModel::delete_all_child_row_by_step_ids( $step_ids );
			$wpdb->delete( $automation_step_table, array( 'automation_id' => $automation_id ) ); // db call ok. ; no-cache ok. //  phpcs:ignore.

			return true;
		}
		return false;
	}

	public static function search_automation( $params ){
		global $wpdb;
		$term  = isset($params['term']) ? $params['term'] : '';
		$table = $wpdb->prefix . AutomationSchema::$table_name;

		// Prepare the search string with wildcards for a LIKE query.
		$search = '%' . $wpdb->esc_like($term) . '%';

		// Query to fetch id as value and name as label.
		$query = $wpdb->prepare("SELECT id AS value, name AS label
			FROM {$table}
			WHERE name LIKE %s
		", $search);

		// Execute the query and return the results
		return $wpdb->get_results($query, ARRAY_A);
	}

	public static function get_automation_count(){
		global $wpdb;
		$table_name = $wpdb->prefix . AutomationSchema::$table_name;
		return absint($wpdb->get_var($wpdb->prepare('SELECT COUNT(`id`) FROM %1s', $table_name))); //phpcs:ignore
	}

	/**
	 * Count automations still in draft, plus the most recently updated one.
	 *
	 * @return array { count: int, latest: array|null } latest holds id, name.
	 * @since 1.32.0
	 */
	public static function get_draft_automations_summary() {
		global $wpdb;
		$table_name = $wpdb->prefix . AutomationSchema::$table_name;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$count  = absint( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(`id`) FROM {$table_name} WHERE `status` = %s", 'draft' ) ) ); // db call ok. ; no-cache ok.
		$latest = $count ? $wpdb->get_row( $wpdb->prepare( "SELECT `id`, `name` FROM {$table_name} WHERE `status` = %s ORDER BY `updated_at` DESC, `id` DESC LIMIT 1", 'draft' ), ARRAY_A ) : null; // db call ok. ; no-cache ok.
		// phpcs:enable

		return array(
			'count'  => $count,
			'latest' => $latest ? $latest : null,
		);
	}

	/**
	 * Count automations, in any status, that start from one of the given triggers.
	 *
	 * @param array $trigger_names Trigger keys, e.g. wc_abandoned_cart.
	 * @return int
	 * @since 1.32.0
	 */
	public static function count_by_triggers( array $trigger_names ) {
		if ( empty( $trigger_names ) ) {
			return 0;
		}
		global $wpdb;
		$table_name   = $wpdb->prefix . AutomationSchema::$table_name;
		$placeholders = implode( ', ', array_fill( 0, count( $trigger_names ), '%s' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		return absint( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(`id`) FROM {$table_name} WHERE `trigger_name` IN ( {$placeholders} )", array_values( $trigger_names ) ) ) ); // db call ok. ; no-cache ok.
		// phpcs:enable
	}
}
