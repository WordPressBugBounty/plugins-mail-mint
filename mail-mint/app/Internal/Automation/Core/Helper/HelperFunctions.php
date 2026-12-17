<?php
/**
 * Helper functions
 *
 * @package MintMail\App\Internal\Automation
 */

namespace MintMail\App\Internal\Automation;

use DateTime;
use Mint\MRM\DataBase\Models\FormModel;
use Mint\MRM\Database\Enums\ContactStatus;
use Mint\MRM\DataBase\Tables\AutomationSchema;
use Mint\MRM\DataBase\Tables\AutomationStepMetaSchema;
use Mint\MRM\DataBase\Tables\AutomationStepSchema;
use Mint\MRM\DataBase\Tables\AutomationJobSchema;
use Mint\MRM\DataBase\Tables\AutomationLogSchema;
use Mint\MRM\DataBase\Tables\AutomationMetaSchema;
use Mint\MRM\DataBase\Tables\EmailMetaSchema;
use Mint\MRM\DataBase\Tables\EmailSchema;
use Mint\MRM\DataBase\Models\ContactModel;
use MintMail\App\Internal\Automation\AutomationLogModel;
use Mint\MRM\DataBase\Tables\CampaignSchema;
use Mint\MRM\DataBase\Tables\CampaignEmailBuilderSchema;
use MRM\Common\MrmCommon;
use MailMintPro\App\Utilities\Helper\MintAutomaticCoupon;

/**
 * Helper functions
 *
 * @package MintMail\App\Internal\Automation;
 */
class HelperFunctions { //phpcs:ignore
	/**
	 * Get all automations
	 *
	 * @param string $trigger Set Trigger Name.
	 * @return array
	 * @since 1.0.0
	 */
	public static function get_all_automations_by_tigger( $trigger = '' ) {
		global $wpdb;
		$automation_table = $wpdb->prefix . AutomationSchema::$table_name;
		$order_by         = 'id';
		$order_type       = 'desc';
		$results          = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $automation_table WHERE trigger_name = %s AND status = %s ORDER BY $order_by $order_type ", $trigger, 'active' ), ARRAY_A ); // phpcs:ignore.
		if ( $results ) {
			return $results;
		}
		return false;
	}

	/**
	 * Get all automations
	 *
	 * @param string $trigger Set Trigger Name.
	 * @param int    $automation_id get automation id.
	 * @return array
	 * @since 1.0.0
	 */
	public static function get_specific_automation_by_trigger( $trigger, $automation_id ) {
		global $wpdb;
		$automation_table = $wpdb->prefix . AutomationSchema::$table_name;
        $results          = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $automation_table WHERE id =%d AND trigger_name = %s AND status = %s", $automation_id, $trigger, 'active' ), ARRAY_A ); // phpcs:ignore.
		if ( $results ) {
			return $results;
		}
		return array();
	}

	/**
	 * Update automation status.
	 *
	 * @param int    $automation_id Automation ID.
	 * @param string $status Automation status.
	 * @return bool
	 */
	public static function update_status( $automation_id, $status ) {
		global $wpdb;
		$table_name = $wpdb->prefix . AutomationSchema::$table_name;

		if ( $automation_id && $status ) {
			return $wpdb->update( $table_name, array( 'status' => $status ), array( 'id' => $automation_id ) ); //phpcs:ignore
		}
		return false;
	}

	/**
	 * Get all automation step
	 *
	 * @param int $automation_id Set Automation ID .
	 *
	 * @return array
	 * @since 1.0.0
	 */
	public static function get_all_automation_step_by_id( $automation_id = '' ) {
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching
		global $wpdb;
		$automation_table           = $wpdb->prefix . AutomationSchema::$table_name;
		$automation_step_table      = $wpdb->prefix . AutomationStepSchema::$table_name;
		$automation_step_meta_table = $wpdb->prefix . AutomationStepMetaSchema::$table_name;
		$results                    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT *, step.id FROM $automation_step_table as step LEFT JOIN $automation_step_meta_table as meta ON step.id = meta.automation_step_id WHERE step.automation_id = %d",
				$automation_id
			),
			ARRAY_A
		);
		if ( $results ) {
			foreach ( $results as $key =>$result ) {
				if ( isset( $result['settings'] ) ) {
					$results[ $key ]['settings'] = maybe_unserialize( $result['settings'] );
				}
				if ( 'logical' === $result['type'] && 'condition' === $result['key'] && isset( $result['next_step_id'] ) ) {
					$logical_next_step = maybe_unserialize( $result['next_step_id'] );
					if ( is_array( $logical_next_step ) ) {
						$results[ $key ]['next_step_id']         = $logical_next_step['next_step_id'];
						$results[ $key ]['logical_next_step_id'] = $logical_next_step['logical_next_step_id'];
					}
					$condition_node = maybe_unserialize( $result['meta_value'] );
					if ( is_array( $condition_node ) ) {
						$condition_node_yes           = $condition_node['yes'];
						$condition_node_no            = $condition_node['no'];
						$results[ $key ]['node_data'] = self::condition_node_step_analysis( $condition_node_yes, $condition_node_no );
					} else {
						$results[ $key ]['node_data'] = array( 'yes' => array(), 'no' => array() );
					}
				}
			}
			$formatted_steps = self::get_formatted_steps( $automation_id, $results );
			if ( !empty( $formatted_steps ) ) {
				return $formatted_steps;
			}
			return $results;
		}
		return array();
	}

	/**
	 * Retrieve the automation steps to index for a given automation ID.
	 *
	 * @param int $automation_id The ID of the automation.
	 * @return array An array of automation steps or an empty array if no steps found.
	 * @since 1.3.1
	 */
	public static function get_automations_steps_to_index( $automation_id = '' ) {
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching
		global $wpdb;
		$automation_step_table      = $wpdb->prefix . AutomationStepSchema::$table_name;
		$automation_step_meta_table = $wpdb->prefix . AutomationStepMetaSchema::$table_name;
		$results                    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT *, step.id FROM $automation_step_table as step LEFT JOIN $automation_step_meta_table as meta ON step.id = meta.automation_step_id WHERE step.automation_id = %d",
				$automation_id
			),
			ARRAY_A
		);

		if ( $results ) {
			$formatted_steps = self::get_formatted_steps( $automation_id, $results );
			if ( !empty( $formatted_steps ) ) {
				return $formatted_steps;
			}
			return $results;
		}
		return array();
	}

	/**
	 * Get conditional node analytics.
	 *
	 * @param array $condition_node_yes Get Node Yes step.
	 * @param array $condition_node_no Get Node No Step.
	 * @return array[]
	 */
	public static function condition_node_step_analysis( $condition_node_yes, $condition_node_no ) {
		if ( !empty( $condition_node_no ) ) {
			foreach ( $condition_node_no as $step_key => $step ) {
				$step_enterance                              = self::count_total_enterance_in_step( $step['step_id'] );
				$step_completed                              = self::count_completed_step( $step['step_id'] );
				$step_exited                                 = self::count_exited_step( $step['step_id'] );
				$condition_node_no[ $step_key ]['enterance'] = $step_enterance;
				$condition_node_no[ $step_key ]['completed'] = $step_completed;
				$condition_node_no[ $step_key ]['exited']    = $step_exited;
				
				// Generate metrics for this step
				$condition_node_no[ $step_key ]['metrics'] = AutomationLogModel::generate_step_metrics_public( $step, $step_enterance, $step_completed, $step_exited );
			}
		}
		if ( !empty( $condition_node_yes ) ) {
			foreach ( $condition_node_yes as $step_key => $step ) {
				$step_enterance                               = self::count_total_enterance_in_step( $step['step_id'] );
				$step_completed                               = self::count_completed_step( $step['step_id'] );
				$step_exited                                  = self::count_exited_step( $step['step_id'] );
				$condition_node_yes[ $step_key ]['enterance'] = $step_enterance;
				$condition_node_yes[ $step_key ]['completed'] = $step_completed;
				$condition_node_yes[ $step_key ]['exited']    = $step_exited;
				
				// Generate metrics for this step
				$condition_node_yes[ $step_key ]['metrics'] = AutomationLogModel::generate_step_metrics_public( $step, $step_enterance, $step_completed, $step_exited );
			}
		}

		$node_data = array(
			'yes' => $condition_node_yes,
			'no'  => $condition_node_no,
		);
		return $node_data;
	}

	/**
	 * Get All step by Automation ID.
	 *
	 * @param int $automation_id Get automaiton ID .
	 * @return array|object|\stdClass[]|null
	 */
	public static function get_all_step_by_automation_id( $automation_id = '' ) {
		global $wpdb;
		$automation_step_table      = $wpdb->prefix . AutomationStepSchema::$table_name;
		$automation_step_meta_table = $wpdb->prefix . AutomationStepMetaSchema::$table_name;
		$results                    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT *, step.id FROM $automation_step_table as step LEFT JOIN $automation_step_meta_table as meta ON step.id = meta.automation_step_id WHERE step.automation_id = %d",
				$automation_id
			),
			ARRAY_A
		);

		$results = array_map(function ($item) {
			if (isset($item['settings'])) {
				$item['settings'] = maybe_unserialize($item['settings']);
			}
			return $item;
		}, $results);

		return $results;
	}

	/**
	 * Get steps with proper formation
	 *
	 * @param int   $automation_id Get Autamation ID.
	 * @param array $steps Get all Steps.
	 *
	 * @return array
	 */
	public static function get_formatted_steps( $automation_id, $steps ) {
		if ( $steps ) {
			$first_step = self::get_next_step( $automation_id );
			if ( $first_step ) {
				$formatted_steps = array();
				$key             = array_search( $first_step['step_id'], array_column( $steps, 'step_id' ) ); //phpcs:ignore
				if ( false !== $key ) {
					array_push( $formatted_steps, $steps[ $key ] );
				}

				$current_setp = $first_step['step_id'];
				for ( $i =0; $i < count( $steps ); $i++ ) { //phpcs:ignore
					$next_step = self::get_next_step( $automation_id, $current_setp ); //phpcs:ignore
					if ( is_array( $next_step ) && isset( $next_step['step_id'] ) ) {
						$key   = array_search( $next_step['step_id'], array_column( $steps, 'step_id' ) ); //phpcs:ignore
						$index = array_search( $next_step['step_id'], array_column( $formatted_steps, 'step_id' ) ); //phpcs:ignore
						if ( false !== $key && false === $index ) {
							array_push( $formatted_steps, $steps[ $key ] );
							$current_setp = $next_step['step_id'];
						}
					}
				}
				return $formatted_steps;
			}
		}
		return array();
	}

	/**
	 * Get next step
	 *
	 * @param int    $automation_id automation id.
	 * @param string $step_id automation id.
	 *
	 * @since 1.0.0
	 */
	public static function get_next_step( $automation_id, $step_id = '' ) {
		if ( $automation_id ) {
			global $wpdb;
			if ( $step_id ) {
				$automation_table      = $wpdb->prefix . AutomationSchema::$table_name;
				$automation_step_table = $wpdb->prefix . AutomationStepSchema::$table_name;
				$results               = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $automation_step_table as step WHERE step.automation_id = %d and step.step_id = %s", $automation_id, $step_id ), ARRAY_A ); // phpcs:ignore.
				if ( is_array( $results ) && isset( $results[0] ) ) {
					if ( 'condition' === $results[0]['key'] ) {
						$next_step_data = maybe_unserialize( $results[0]['next_step_id'] );
						$step_data      = self::get_step_data( $automation_id, $next_step_data['next_step_id'] );
					} else {
						$step_data = self::get_step_data( $automation_id, $results[0]['next_step_id'] );
					}
					if ( is_array( $step_data ) && !empty( $step_data ) ) {
						$condition_step = array(
							'automation_id' => $automation_id,
							'step_id'       => $step_data['step_id'],
							'step_type'     => $step_data['step_type'],
							'key'           => $step_data['key'],
						);
						return $condition_step;
					}
					return '';
				}
			} else {
				$automation_step_table = $wpdb->prefix . AutomationStepSchema::$table_name;
				$results               = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $automation_step_table as step WHERE step.automation_id = %d AND step.type = %s", $automation_id ,'trigger'), ARRAY_A ); // phpcs:ignore.
				if ( $results ) {
					if ( is_array( $results ) ) {
						foreach ( $results as $step ) {
							if ( isset( $step['step_id'] ) ) {
								return array(
									'automation_id' => $automation_id,
									'step_id'       => $step['step_id'],
									'step_type'     => $step['type'],
									'key'           => $step['key'],
								);
							}
						}
					}
				}
			}
		}
		return false;
	}

	/**
	 * Get next step after logical step.
	 *
	 * @param int     $automation_id automation id.
	 * @param boolean $maybe_matched rule match.
	 * @param string  $step_id step id.
	 *
	 * @since 1.0.0
	 */
	public static function get_next_step_after_logical_step( $automation_id, $maybe_matched, $step_id = '' ) {
		if ( $automation_id ) {
			global $wpdb;
			if ( $step_id ) {
				$automation_step_table = $wpdb->prefix . AutomationStepSchema::$table_name;
				$results               = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $automation_step_table as step WHERE step.automation_id = %d and step.step_id = %s", $automation_id, $step_id ), ARRAY_A ); // phpcs:ignore.
				if ( is_array( $results ) && isset( $results[0] ) ) {
					if ( 'condition' === $results[0]['key'] ) {
						$next_step_data = maybe_unserialize( $results[0]['next_step_id'] );
						$condition_type = $maybe_matched ? 'yes' : 'no';
						$step_data      = self::get_step_data( $automation_id, $next_step_data['logical_next_step_id'][ $condition_type ] );
					}
					if ( is_array( $step_data ) && !empty( $step_data ) ) {
						$condition_step = array(
							'automation_id' => $automation_id,
							'step_id'       => $step_data['step_id'],
							'step_type'     => $step_data['step_type'],
							'key'           => $step_data['key'],
						);
						return $condition_step;
					}
					return '';
				}
			} else {
				$automation_step_table = $wpdb->prefix . AutomationStepSchema::$table_name;
				$results               = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $automation_step_table as step WHERE step.automation_id = %d", $automation_id ), ARRAY_A ); // phpcs:ignore.
				if ( $results ) {
					if ( is_array( $results ) ) {
						foreach ( $results as $step ) {
							if ( isset( $step['step_id'] ) ) {
								$key = array_search( $step['step_id'], array_column( $results, 'next_step_id' ) ); //phpcs:ignore
								if ( false === $key ) {
									return array(
										'automation_id' => $automation_id,
										'step_id'       => $step['step_id'],
										'step_type'     => $step['type'],
										'key'           => $step['key'],
									);
								}
							}
						}
					}
				}
			}
		}
		return false;
	}


	/**
	 * Get next step
	 *
	 * @param int    $automation_id automation id.
	 * @param string $step_id automation id.
	 *
	 * @since 1.0.0
	 */
	public static function get_prev_step( $automation_id, $step_id = '' ) {
		if ( $automation_id ) {
			global $wpdb;
			if ( $step_id ) {
				$automation_table      = $wpdb->prefix . AutomationSchema::$table_name;
				$automation_step_table = $wpdb->prefix . AutomationStepSchema::$table_name;
				$results               = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $automation_step_table as step WHERE step.automation_id = %d and step.next_step_id = %s", $automation_id, $step_id ), ARRAY_A ); // phpcs:ignore.
				if ( is_array( $results ) && isset( $results[0] ) ) {
					if ( 'condition' === $results[0]['key'] ) {
						$next_step_data = maybe_unserialize( $results[0]['next_step_id'] );
						$step_data      = self::get_step_data( $automation_id, $next_step_data['next_step_id'] );
					} else {
						$step_data = self::get_step_data( $automation_id, $results[0]['step_id'] );
					}

					if ( is_array( $step_data ) && !empty( $step_data ) ) {
						return array(
							'automation_id' => $automation_id,
							'step_id'       => $step_data['step_id'],
							'step_type'     => $step_data['step_type'],
							'key'           => $step_data['key'],
						);
					}

					return '';
				}
			}
		}
		return false;
	}


	/**
	 * Get step key
	 *
	 * @param int $automation_id Automation ID.
	 * @param int $step_id Step ID.
	 */
	public static function get_step_data( $automation_id, $step_id ) {
		global $wpdb;
		$automation_table      = $wpdb->prefix . AutomationSchema::$table_name;
		$automation_step_table = $wpdb->prefix . AutomationStepSchema::$table_name;
		$results               = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $automation_step_table as step WHERE step.automation_id = %d and step.step_id = %s", $automation_id, $step_id ), ARRAY_A );  // phpcs:ignore.
		if ( is_array( $results ) && isset( $results[0] ) ) {
			return array(
				'automation_id' => $automation_id,
				'step_id'       => $results[0]['step_id'],
				'step_type'     => $results[0]['type'],
				'key'           => $results[0]['key'],
				'settings'      => maybe_unserialize( $results[0]['settings'] ),
				'next_step_id'  => $results[0]['next_step_id'],
			);
		}
		return false;
	}


	/**
	 * Get step key
	 *
	 * @param int $automation_id Automation ID.
	 * @param int $step_ids Step ID.
	 */
	public static function get_conditional_next_step_data( $automation_id, $step_ids ) {
		global $wpdb;
		$automation_table      = $wpdb->prefix . AutomationSchema::$table_name;
		$automation_step_table = $wpdb->prefix . AutomationStepSchema::$table_name;
		$setp_data             = array();
		$step_ids              = maybe_unserialize( $step_ids );
		if ( is_array( $step_ids ) ) {
			if ( !empty( $step_ids['logical_next_step_id']['yes'] ) ) {
				$results = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $automation_step_table as step WHERE step.automation_id = %d and step.step_id = %s", $automation_id, $step_ids['logical_next_step_id']['yes'] ), ARRAY_A ); // phpcs:ignore.
				if ( is_array( $results ) && isset( $results[0] ) ) {
					$setp_data['node_data']['yes'] = array(
						'automation_id' => $automation_id,
						'step_id'       => $results[0]['step_id'],
						'step_type'     => $results[0]['type'],
						'key'           => $results[0]['key'],
						'settings'      => maybe_unserialize( $results[0]['settings'] ),
						'next_step_id'  => $results[0]['next_step_id'],
					);
				}
			}

			if ( !empty( $step_ids['logical_next_step_id']['no'] ) ) {
				$results = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $automation_step_table as step WHERE step.automation_id = %d and step.step_id = %s", $automation_id, $step_ids['logical_next_step_id']['no'] ), ARRAY_A ); // phpcs:ignore.
				if ( is_array( $results ) && isset( $results[0] ) ) {
					$setp_data['node_data']['no'] = array(
						'automation_id' => $automation_id,
						'step_id'       => $results[0]['step_id'],
						'step_type'     => $results[0]['type'],
						'key'           => $results[0]['key'],
						'next_step_id'  => $results[0]['next_step_id'],
					);
				}
			}

			return $setp_data;
		}

		return false;
	}


	/**
	 * Update or insert job
	 *
	 * @param int $automation_id Automation ID.
	 * @param int $next_step_id Automation Next Step ID.
	 * @param int $status Automation Status.
	 */
	public static function update_job( $automation_id, $next_step_id, $status ) {
		global $wpdb;
		$table_name = $wpdb->prefix . AutomationJobSchema::$table_name;
		$results    = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table_name as job WHERE job.automation_id = %d", $automation_id ), ARRAY_A ); // phpcs:ignore.
		if ( count( $results ) ) {
			$payload    = array(
				'next_step_id' => $next_step_id,
				'status'       => $status,
				'updated_at'   => current_time( 'mysql' ),
			);
			$table_name = $wpdb->prefix . AutomationJobSchema::$table_name;
			return $wpdb->update( $table_name, $payload, array( 'automation_id' => $automation_id ) ); // db call ok. ; no-cache ok.

		} else {
			global $wpdb;
			$table_name           = $wpdb->prefix . AutomationJobSchema::$table_name;
			$job['automation_id'] = $automation_id;
			$job['next_step_id']  = $next_step_id;
			$job['created_at']    = current_time( 'mysql' );
			$job['updated_at']    = current_time( 'mysql' );
			$inserted             = $wpdb->insert( $table_name, $job ); // db call ok. ; no-cache ok.
			if ( $inserted ) {
				return true;
			}
		}
	}

	/**
	 * Count steps by automation id
	 *
	 * @param int $id automation id.
	 * @return int
	 * @since 2.0.0
	 */
	public static function count_step_by_automation_id( $id ) {
		global $wpdb;
		$automation_step_table = $wpdb->prefix . AutomationStepSchema::$table_name;
		$rowcount              = $wpdb->get_var( "SELECT COUNT(*) FROM {$automation_step_table} WHERE automation_id = {$id}" ); //phpcs:ignore
		return $rowcount;
	}


	/**
	 * Update or insert log
	 *
	 * @param array $payload payload.
	 * @return void
	 * @since 1.0.0
	 */
	public static function update_log( $payload ) {
		// Test runs are kept out of the automation log, so they never show in the report or stats.
		if ( isset( $payload['identifier'] ) && self::is_test_run( $payload['identifier'] ) ) {
			return;
		}
		if ( isset( $payload['automation_id'], $payload['step_id'], $payload['email'], $payload['status'], $payload['identifier'] ) ) {
			global $wpdb;
			$table_name = $wpdb->prefix . AutomationLogSchema::$table_name;
			$now        = current_time( 'mysql' );

			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$table_name}
						(automation_id, step_id, email, count, status, identifier, created_at, updated_at)
					VALUES
						(%d, %s, %s, 1, %s, %s, %s, %s)
					ON DUPLICATE KEY UPDATE
						status     = VALUES(status),
						count      = 1,
						updated_at = VALUES(updated_at)",
					$payload['automation_id'],
					$payload['step_id'],
					$payload['email'],
					$payload['status'],
					$payload['identifier'],
					$now,
					$now
				)
			); // db call ok. ; no-cache ok.
			AutomationRuns::step_logged( $payload );
		}
	}

	/**
	 * Check if wc is installed
	 *
	 * @return bool
	 * @since  1.0.0
	 */
	public static function is_wc_active() {
		if ( in_array( 'woocommerce/woocommerce.php', apply_filters( 'active_plugins', get_option( 'active_plugins' ) ) ) ) { //phpcs:ignore
			return true;
		} elseif ( function_exists( 'is_plugin_active' ) ) {
			if ( is_plugin_active( 'woocommerce/woocommerce.php' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Check if mailpoet is installed
	 *
	 * @return bool
	 * @since  1.18.9
	 */
	public static function is_mailpoet_active() {
		static $is_active = null;
		
		if ($is_active === null) {
			$is_active = defined('MAILPOET_VERSION');
		}

		return $is_active;
	}



	/**
	 * Check if wpfunnels is installed
	 *
	 * @return bool
	 * @since  1.0.0
	 */
	public static function is_wpf_active() {
		$is_wpf_pro_activated = apply_filters( 'is_wpf_pro_active', false );
		return $is_wpf_pro_activated;
	}

	/**
	 * Check if wpfunnels is installed
	 *
	 * @return bool
	 * @since  1.0.0
	 */
	public static function is_wpf_free_pro_active() {
		$is_wpf_pro_activated  = apply_filters( 'is_wpf_pro_active', false );
		$is_wpf_free_activated = false;
        if ( in_array( 'wpfunnels/wpfnl.php', apply_filters( 'active_plugins', get_option( 'active_plugins' ) ) ) ) { //phpcs:ignore
			$is_wpf_free_activated = true;
		} elseif ( function_exists( 'is_plugin_active' ) ) {
			if ( is_plugin_active( 'wpfunnels/wpfnl.php' ) ) {
				$is_wpf_free_activated = true;
			}
		}
		if ( $is_wpf_pro_activated && $is_wpf_free_activated ) {
			return true;
		}
		return false;
	}

	/**
	 * Get automation id by stepID.
	 *
	 * @param string $id StepID.
	 * @return mix
	 * @since 1.0.0
	 */
	public static function get_automation_id_by_step_id( $id ) {
		global $wpdb;
		$automation_step_table = $wpdb->prefix . AutomationStepSchema::$table_name;
		$results               = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $automation_step_table as step WHERE step.id = %d", $id ), ARRAY_A ); // phpcs:ignore.
		if ( $results ) {
			foreach ( $results as $key =>$result ) {
				if ( isset( $result['automation_id'] ) ) {
					return $result['automation_id'];
				}
			}
		}
		return false;
	}


	/**
	 * Count the number of completed automations with a specific ID.
	 *
	 * This function retrieves the automation log entries associated with the provided ID and counts the number
	 * of completed automations based on the log entries and automation steps.
	 *
	 * @param int $id The ID of the automation.
	 * @return int The count of completed automations.
	 * @since 1.0.0
	 */
	public static function count_completed_automation( $id ) {
		global $wpdb;
		$automation_log_table = $wpdb->prefix . AutomationLogSchema::$table_name;

		// A contact is considered "completed" when they have NO steps with status 'processing' or 'pending'
		// and they have at least one step with status 'completed'
		$completed = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT identifier)
				FROM $automation_log_table
				WHERE automation_id = %d
				AND identifier NOT IN (
					SELECT DISTINCT identifier
					FROM $automation_log_table
					WHERE automation_id = %d
					AND status IN ('processing', 'pending')
				)
				AND identifier IN (
					SELECT DISTINCT identifier
					FROM $automation_log_table
					WHERE automation_id = %d
					AND status = 'completed'
				)",
				$id,
				$id,
				$id
			)
		);

		return $completed ? intval( $completed ) : 0;
	}


    /**
     * Count the total number of unique entrances for a specific automation.
     *
     * @param int $id The ID of the automation.
     *
     * @return int The total number of unique entrances.
     * @since 1.3.1
     */
    public static function count_total_enterance( $id ) {
        global $wpdb;
        $automation_log_table = $wpdb->prefix . AutomationLogSchema::$table_name;

        // Optimized: Direct COUNT DISTINCT on the composite key (email, identifier)
        // This eliminates the nested subquery and is much faster
        $result = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(DISTINCT CONCAT(COALESCE(email, ''), '|', COALESCE(identifier, ''))) 
                FROM $automation_log_table 
                WHERE automation_id = %d",
                $id
            )
        );

        return $result ? intval( $result ) : 0;
    }

	/**
	 * Count processing automation
	 *
	 * This function calculates the number of automation runs that are currently in progress
	 * by subtracting completed runs from total entries.
	 *
	 * @param int $id Automation ID.
	 * @return int The count of automation runs currently processing.
	 * @since 1.0.0
	 */
	public static function count_processing_automation( $id ) {
		$total_enter     = self::count_total_enterance( $id );
		$total_completed = self::count_completed_automation( $id );
		$processing      = $total_enter - $total_completed;
		return max( 0, $processing ); // Ensure non-negative value
	}

	/**
	 * Calculate total orders and revenue for an automation
	 *
	 * This function queries the broadcast emails associated with an automation
	 * and calculates the total number of orders and total revenue from the email meta data.
	 *
	 * @param int $automation_id The ID of the automation.
	 * @return array {
	 *     @type int    $total_orders  Total number of orders.
	 *     @type string $total_revenue WooCommerce formatted revenue HTML.
	 * }
	 * @since 1.0.0
	 */
	public static function get_automation_orders_and_revenue( $automation_id ) {
		global $wpdb;
		$broadcast_table      = $wpdb->prefix . 'mint_broadcast_emails';
		$broadcast_meta_table = $wpdb->prefix . 'mint_broadcast_email_meta';

		// Query to get total orders and revenue for the automation
		$query = $wpdb->prepare(
			"SELECT 
				COUNT(DISTINCT CASE WHEN bem.meta_key = 'order_id' THEN bem.meta_value END) as total_orders,
				COALESCE(SUM(CASE WHEN bem.meta_key = 'order_total' THEN CAST(bem.meta_value AS DECIMAL(10,2)) END), 0) as total_revenue
			FROM {$broadcast_table} AS be
			INNER JOIN {$broadcast_meta_table} AS bem ON be.id = bem.mint_email_id
			WHERE be.automation_id = %d
			AND be.email_type = 'automation'
			AND bem.meta_key IN ('order_id', 'order_total')",
			$automation_id
		);

		$result        = $wpdb->get_row( $query, ARRAY_A );
		$total_revenue = $result ? floatval( $result['total_revenue'] ) : 0.0;

		return array(
			'total_orders'  => $result ? intval( $result['total_orders'] ) : 0,
			'total_revenue' => MrmCommon::price_format_with_wc_currency( $total_revenue ),
		);
	}

	/**
	 * Get total email statistics for an automation
	 *
	 * This function queries the email table and email meta table to get
	 * total sent, opened, and clicked emails for a specific automation.
	 *
	 * @param int $automation_id The ID of the automation.
	 * @return array {
	 *     @type int   $total_sent    Total number of emails sent.
	 *     @type int   $total_opened  Total number of emails opened.
	 *     @type int   $total_clicked Total number of emails clicked.
	 *     @type float $open_rate     Open rate percentage.
	 *     @type float $click_rate    Click rate percentage.
	 * }
	 * @since 1.0.0
	 */
	public static function get_automation_email_stats( $automation_id ) {
		global $wpdb;
		$email_table      = $wpdb->prefix . EmailSchema::$table_name;
		$email_meta_table = $wpdb->prefix . EmailMetaSchema::$table_name;

		// Get total sent emails - using automation_id directly
		$total_sent = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(id) as total_sent 
				FROM {$email_table} 
				WHERE automation_id = %d
				AND email_type = 'automation'",
				$automation_id
			)
		);

		// Get total opened emails
		$total_opened = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT em.mint_email_id) as total_opened
				FROM {$email_meta_table} AS em
				INNER JOIN {$email_table} AS e ON em.mint_email_id = e.id
				WHERE e.automation_id = %d
				AND e.email_type = 'automation'
				AND em.meta_key = 'is_open'
				AND em.meta_value = '1'",
				$automation_id
			)
		);

		// Get total clicked emails
		$total_clicked = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT em.mint_email_id) as total_clicked
				FROM {$email_meta_table} AS em
				INNER JOIN {$email_table} AS e ON em.mint_email_id = e.id
				WHERE e.automation_id = %d
				AND e.email_type = 'automation'
				AND em.meta_key = 'is_click'
				AND em.meta_value = '1'",
				$automation_id
			)
		);

		// Get total unsubscribed emails
		$total_unsubscribed = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT em.mint_email_id) as total_unsubscribed
				FROM {$email_meta_table} AS em
				INNER JOIN {$email_table} AS e ON em.mint_email_id = e.id
				WHERE e.automation_id = %d
				AND e.email_type = 'automation'
				AND em.meta_key = 'is_unsubscribe'
				AND em.meta_value = '1'",
				$automation_id
			)
		);

		$total_sent         = $total_sent ? intval( $total_sent ) : 0;
		$total_opened       = $total_opened ? intval( $total_opened ) : 0;
		$total_clicked      = $total_clicked ? intval( $total_clicked ) : 0;
		$total_unsubscribed = $total_unsubscribed ? intval( $total_unsubscribed ) : 0;

		// Calculate rates
		$open_rate  = $total_sent > 0 ? ( $total_opened / $total_sent ) * 100 : 0.0;
		$click_rate = $total_sent > 0 ? ( $total_clicked / $total_sent ) * 100 : 0.0;

		return array(
			'total_sent'         => $total_sent,
			'total_opened'       => $total_opened,
			'total_clicked'      => $total_clicked,
			'total_unsubscribed' => $total_unsubscribed,
			'open_rate'          => round( $open_rate, 2 ),
			'click_rate'         => round( $click_rate, 2 ),
		);
	}

	/**
	 * Get orders and revenue for a specific step (email)
	 *
	 * @param int $step_id The step ID.
	 * @return array Array with total_orders and total_revenue (formatted HTML)
	 * @since 1.0.0
	 */
	public static function get_step_orders_and_revenue( $step_id ) {
		global $wpdb;
		$broadcast_table      = $wpdb->prefix . 'mint_broadcast_emails';
		$broadcast_meta_table = $wpdb->prefix . 'mint_broadcast_email_meta';

		// Get orders and revenue from broadcast_emails linked to this step
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT bm.meta_value as order_id
				FROM {$broadcast_table} AS b
				INNER JOIN {$broadcast_meta_table} AS bm ON b.id = bm.mint_email_id
				WHERE b.step_id = %s
				AND bm.meta_key = 'order_id'",
				$step_id
			)
		);

		$total_orders  = 0;
		$total_revenue = 0;

		if ( ! empty( $results ) ) {
			$total_orders = count( $results );
			
			foreach ( $results as $result ) {
				$order = wc_get_order( $result->order_id );
				if ( $order ) {
					$total_revenue += $order->get_total();
				}
			}
		}

		return array(
			'total_orders'  => $total_orders,
			'total_revenue' => MrmCommon::price_format_with_wc_currency( $total_revenue ),
		);
	}

	/**
	 * Count contacts that took the yes path in a condition step
	 *
	 * This counts contacts that entered the first step of the yes branch
	 *
	 * @param int   $step_id The condition step ID.
	 * @param array $yes_steps Array of step IDs in the yes branch.
	 * @return int Number of contacts that took yes path
	 * @since 1.0.0
	 */
	public static function count_condition_yes_path( $step_id, $yes_steps = array() ) {
		if ( empty( $yes_steps ) || ! is_array( $yes_steps ) ) {
			return 0;
		}

		// Get the first step in the yes branch
		$first_yes_step_id = isset( $yes_steps[0]['step_id'] ) ? $yes_steps[0]['step_id'] : null;
		
		if ( ! $first_yes_step_id ) {
			return 0;
		}

		// Count how many contacts entered the first step of yes branch
		return self::count_total_enterance_in_step( $first_yes_step_id );
	}

	/**
	 * Count contacts that took the no path in a condition step
	 *
	 * This counts contacts that entered the first step of the no branch
	 *
	 * @param int   $step_id The condition step ID.
	 * @param array $no_steps Array of step IDs in the no branch.
	 * @return int Number of contacts that took no path
	 * @since 1.0.0
	 */
	public static function count_condition_no_path( $step_id, $no_steps = array() ) {
		if ( empty( $no_steps ) || ! is_array( $no_steps ) ) {
			return 0;
		}

		// Get the first step in the no branch
		$first_no_step_id = isset( $no_steps[0]['step_id'] ) ? $no_steps[0]['step_id'] : null;
		
		if ( ! $first_no_step_id ) {
			return 0;
		}

		// Count how many contacts entered the first step of no branch
		return self::count_total_enterance_in_step( $first_no_step_id );
	}



	/**
	 * Count completed step
	 *
	 * @param string $step_id Automation Step ID.
	 */
	public static function count_completed_step( $step_id ) {
		global $wpdb;
		$automation_log_table = $wpdb->prefix . AutomationLogSchema::$table_name;
		$select_query     = $wpdb->get_results( $wpdb->prepare( "SELECT COUNT( DISTINCT log.identifier) AS count FROM $automation_log_table AS log WHERE log.step_id = %s AND status = %s GROUP BY log.email ORDER BY count DESC", $step_id, 'completed' ), ARRAY_A ); //  phpcs:ignore
		$completed            = 0;
		if ( is_array( $select_query ) ) {
			foreach ( $select_query as $key =>$data ) {
				if ( isset( $data['count'] ) ) {
					$completed = $completed + $data['count'];
				}
			}
		}
		return $completed;
	}


	/**
	 * Count total enterance in step
	 *
	 * @param string $step_id Automation Step ID.
	 */
	public static function count_total_enterance_in_step( $step_id ) {
		global $wpdb;
		$automation_log_table = $wpdb->prefix . AutomationLogSchema::$table_name;
		$status               = array(
			'hold',
			'completed',
		);
		$select_query     = $wpdb->get_results( $wpdb->prepare( "SELECT COUNT( DISTINCT log.identifier) AS count FROM $automation_log_table AS log WHERE log.step_id = %s AND log.status IN (" . self::escape_array($status) . ") GROUP BY log.email ORDER BY count DESC", $step_id ), ARRAY_A ); //  phpcs:ignore
		$enterance            = 0;
		if ( is_array( $select_query ) ) {
			foreach ( $select_query as $key =>$data ) {
				if ( isset( $data['count'] ) ) {
					$enterance = $enterance + $data['count'];
				}
			}
		}
		return $enterance;
	}


	/**
	 * Count exited autoamtion email
	 *
	 * @param string $step_id Automation Step ID.
	 */
	public static function count_exited_step( $step_id ) {
		global $wpdb;
		$exited          = 0;
		$total_completed = self::count_completed_step( $step_id );
		$enterance       = self::count_total_enterance_in_step( $step_id );
		$exited          = $enterance - $total_completed;
		return $exited;
	}


	/**
	 * Count sent autoamtion email
	 *
	 * @param string $step_id Automation Step ID.
	 */
	public static function count_sent_mail( $step_id ) {
		global $wpdb;
		$table        = $wpdb->prefix . EmailSchema::$table_name;
		$select_query     = $wpdb->get_results( $wpdb->prepare( "SELECT mail.id AS id FROM $table AS mail WHERE mail.step_id = %s AND mail.status = %s", $step_id, 'sent' ), ARRAY_A ); //  phpcs:ignore
		$count        = 0;
		if ( is_array( $select_query ) ) {
			$count = count( $select_query );
		}
		return $count;
	}


	/**
	 * Count opened autoamtion email
	 *
	 * @param string $step_id Automation Step ID.
	 */
	public static function count_opend_mail( $step_id ) {
		global $wpdb;
		$table        = $wpdb->prefix . EmailSchema::$table_name;
		$meta_table   = $wpdb->prefix . EmailMetaSchema::$table_name;
		$select_query = $wpdb->get_results( $wpdb->prepare( "SELECT mail.id AS id FROM $table AS mail INNER JOIN $meta_table AS mail_meta ON mail.id=mail_meta.mint_email_id WHERE mail.step_id = %s AND mail_meta.meta_key = %s", $step_id, "is_open" ), ARRAY_A ); //  phpcs:ignore
		$opend        = 0;
		if ( is_array( $select_query ) ) {
			$opend = count( $select_query );
		}
		return $opend;
	}


	/**
	 * Count clicked autoamtion email
	 *
	 * @param string $step_id Automation Step ID.
	 */
	public static function count_clicked_mail( $step_id ) {
		global $wpdb;
		$table        = $wpdb->prefix . EmailSchema::$table_name;
		$meta_table   = $wpdb->prefix . EmailMetaSchema::$table_name;
		$select_query = $wpdb->get_results( $wpdb->prepare( "SELECT mail.id AS id FROM $table AS mail INNER JOIN $meta_table AS mail_meta ON mail.id=mail_meta.mint_email_id WHERE mail.step_id = %s AND mail_meta.meta_key = %s", $step_id, "is_click" ), ARRAY_A ); //  phpcs:ignore
		$clicked      = 0;
		if ( is_array( $select_query ) ) {
			$clicked = count( $select_query );
		}
		return $clicked;
	}


	/**
	 * Update/insert automation meta.
	 *
	 * @param string $automation_id Automation ID.
	 * @param string $meta_key Meta Key.
	 * @param string $meta_value Meta value.
	 * @since 1.2.7
	 */
	public static function update_automation_meta( $automation_id, $meta_key, $meta_value ) {
		global $wpdb;
		$automation_meta_table = $wpdb->prefix . AutomationMetaSchema::$table_name;
		$select_query          = $wpdb->prepare( "SELECT * FROM $automation_meta_table WHERE automation_id = %d AND meta_key = %s", array( $automation_id, $meta_key ) );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared
		$results = $wpdb->get_results( $select_query ); // db call ok. ; no-cache ok.
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

		if ( is_array( $results ) && !empty( $results ) ) {
			try {
				$payload               = array(
					'id'         => isset( $results[0]->id ) ? $results[0]->id : '',
					'meta_key'   => $meta_key, // phpcs:ignore.
					'meta_value' => $meta_value, // phpcs:ignore.
				);
				$payload['updated_at'] = current_time( 'mysql' );
				$updated               = $wpdb->update(
					$automation_meta_table,
					$payload,
					array( 'ID' => $payload['id'] )
				); // db call ok. ; no-cache ok.

				if ( $updated ) {
					return true;
				} else {
					return false;
				}
			} catch ( \Exception $e ) {
				return false;
			}
		} else {
			try {
				$wpdb->insert(
					$automation_meta_table,
					array(
						'automation_id' => $automation_id,
						'meta_key'      => $meta_key, // phpcs:ignore.
						'meta_value'    => $meta_value, // phpcs:ignore.
						'created_at'    => current_time( 'mysql' ),
						'updated_at'    => current_time( 'mysql' ),
					)
				); // db call ok.
				return $wpdb->insert_id;
			} catch ( \Exception $e ) {
				return false;
			}
		}
	}


	/**
	 * Update/insert automation meta.
	 *
	 * @param string $automation_id Automation ID.
	 * @param string $meta_key Meta Key.
	 * @since 1.2.7
	 */
	public static function get_automation_meta( $automation_id, $meta_key ) {
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		global $wpdb;
		$automation_meta_table = $wpdb->prefix . AutomationMetaSchema::$table_name;
		$select_query          = $wpdb->prepare( "SELECT meta_key,meta_value FROM $automation_meta_table WHERE automation_id = %d AND meta_key = %s", array( $automation_id, $meta_key ) );
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared
		$results = $wpdb->get_results( $select_query, ARRAY_A ); // db call ok. ; no-cache ok.
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
		return $results;
	}

	/**
	 * Update/insert automation meta.
	 *
	 * @param string $automation_step_id Automation ID.
	 * @param string $meta_key Meta Key.
	 * @since 1.2.7
	 */
	public static function get_automation_step_meta( $automation_step_id, $meta_key ) {
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		global $wpdb;
		$automation_step_meta_table = $wpdb->prefix . AutomationStepMetaSchema::$table_name;
		$select_query               = $wpdb->prepare( "SELECT * FROM $automation_step_meta_table WHERE automation_step_id = %d AND meta_key = %s", array( $automation_step_id, $meta_key ) );

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared
		$results = $wpdb->get_row( $select_query, ARRAY_A ); // db call ok. ; no-cache ok.
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
		return $results;
	}

	/**
	 * Update/insert automation meta.
	 *
	 * @param string $automation_step_id Automation ID.
	 * @param string $meta_key Meta Key.
	 * @param string $meta_value Meta value.
	 */
	public static function update_automation_step_meta( $automation_step_id, $meta_key, $meta_value ) {
		global $wpdb;
		$automation_step_meta_table = $wpdb->prefix . AutomationStepMetaSchema::$table_name;
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared

		$select_query = $wpdb->prepare( "SELECT * FROM $automation_step_meta_table WHERE automation_step_id = %d AND meta_key = %s", array( $automation_step_id, $meta_key ) );
		$results      = $wpdb->get_results( $select_query ); // db call ok. ; no-cache ok.

		if ( is_array( $results ) && !empty( $results ) ) {
			try {
				$payload               = array(
					'id'         => isset( $results[0]->id ) ? $results[0]->id : '',
					'meta_key'   => $meta_key, // phpcs:ignore.
					'meta_value' => $meta_value, // phpcs:ignore.
				);
				$payload['updated_at'] = current_time( 'mysql' );
				$updated               = $wpdb->update(
					$automation_step_meta_table,
					$payload,
					array( 'ID' => $payload['id'] )
				); // db call ok. ; no-cache ok.

				if ( $updated ) {
					$updated_id = $wpdb->get_var(
						$wpdb->prepare(
							"SELECT ID FROM $automation_step_meta_table WHERE ID = %d",
							$payload['id']
						)
					);
					return $updated_id;
				} else {
					return false;
				}
			} catch ( \Exception $e ) {
				return false;
			}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
		} else {
			try {
				$wpdb->insert(
					$automation_step_meta_table,
					array(
						'automation_step_id' => $automation_step_id,
						'meta_key'      => $meta_key, // phpcs:ignore.
						'meta_value'    => $meta_value, // phpcs:ignore.
						'created_at'         => current_time( 'mysql' ),
						'updated_at'         => current_time( 'mysql' ),
					)
				); // db call ok.
				return $wpdb->insert_id;
			} catch ( \Exception $e ) {
				return false;
			}
		}
	}


	/**
	 * Count total completed subscriber
	 *
	 * @param int    $id Automation ID.
	 * @param string $filter Filter by Week/Month/Year.
	 */
	public static function count_completed_subscribers( $id, $filter ) {
		global $wpdb;
		$automation_log_table = $wpdb->prefix . AutomationLogSchema::$table_name;
		$day                  = 7;
		if ( 'weekly' === $filter ) {
			$day = 7;
		} elseif ( 'monthly' === $filter ) {
			$day = 30;
		} elseif ( 'yearly' === $filter ) {
			$day = 365;
		}
		$select_query     = $wpdb->get_results( $wpdb->prepare( "SELECT log.email, log.identifier as identifier FROM $automation_log_table AS log WHERE log.automation_id = %s AND created_at > DATE_SUB(NOW(), INTERVAL %d DAY) GROUP BY log.identifier ORDER BY count DESC", $id, $day ), ARRAY_A ); //  phpcs:ignore
		$completed    = 0;
		if ( is_array( $select_query ) ) {
			foreach ( $select_query as $key =>$data ) {
				if ( isset( $data['identifier'] ) ) {
					$count_query     = $wpdb->get_results( $wpdb->prepare( "SELECT COUNT( log.id ) as count FROM $automation_log_table AS log WHERE log.automation_id = %s AND log.identifier = %s AND log.status = %s AND created_at > DATE_SUB(NOW(), INTERVAL %d DAY) ", $id, $data['identifier'], 'completed', $day ), ARRAY_A ); //  phpcs:ignore
					$steps       = self::get_all_automation_step_by_id( $id );
					$steps_yes   = 0;
					$steps_no    = 0;
					foreach ( $steps as $step ) {
						if ( 'logical' === $step['type'] && 'condition' === $step['key'] && isset( $step['next_step_id'] ) ) {
							$condition_node = maybe_unserialize( $step['meta_value'] );
							$steps_yes      = count( $condition_node['yes'] );
							$steps_no       = count( $condition_node['no'] );
						}
					}
					if ( is_array( $count_query ) && isset( $count_query[0]['count'] ) && is_array( $steps ) ) {
						$total_steps_yes = count( $steps ) + $steps_yes;
						$total_steps_no  = count( $steps ) + $steps_no;
                        if ( $count_query[0]['count'] == $total_steps_yes || $count_query[0]['count'] == $total_steps_no ) { //phpcs:ignore
							$completed ++;
						}
					}
				}
			}
		}
		return $completed;
	}

	/**
	 * Count total email sent to subscribers
	 *
	 * @param int    $id Automation ID.
	 * @param string $filter Filter by Week/Month/Year.
	 */
	public static function count_total_email_sent( $id, $filter ) {
		global $wpdb;
		$email_table = $wpdb->prefix . EmailSchema::$table_name;
		$result      = array();

		$day = 7;
		if ( 'weekly' === $filter ) {
			$day = 7;
		} elseif ( 'monthly' === $filter ) {
			$day = 30;
		} elseif ( 'yearly' === $filter ) {
			$day = 365;
		}
		$select_query_sent = $wpdb->get_results( $wpdb->prepare( "SELECT COUNT(`id`) as total_sent FROM $email_table WHERE automation_id = %d AND email_type = %s AND status = %s AND created_at > DATE_SUB(NOW(), INTERVAL %d DAY) ORDER BY created_at DESC", $id, 'automation', 'sent', $day ), ARRAY_A ); //phpcs:ignore
		if ( is_array( $select_query_sent ) ) {
			foreach ( $select_query_sent as $key =>$data ) {
				$result = $data;
			}
		}
		return $result;
	}

	/**
	 * Count total enterance with filter
	 *
	 * @param int    $id Automation ID.
	 * @param string $filter Filter by Week/Month/Year.
	 */
	public static function count_total_entrance_with_filter( $id, $filter ) {
		global $wpdb;
		$automation_log_table = $wpdb->prefix . AutomationLogSchema::$table_name;
		$day                  = 7;
		if ( 'weekly' === $filter ) {
			$day = 7;
		} elseif ( 'monthly' === $filter ) {
			$day = 30;
		} elseif ( 'yearly' === $filter ) {
			$day = 365;
		}
		$select_query     = $wpdb->get_results( $wpdb->prepare( "SELECT COUNT( DISTINCT log.identifier) AS count FROM $automation_log_table AS log WHERE log.automation_id = %s AND created_at > DATE_SUB(NOW(), INTERVAL %d DAY) GROUP BY log.email ORDER BY count DESC", $id, $day ), ARRAY_A ); //  phpcs:ignore
		$enterance    = 0;
		if ( is_array( $select_query ) ) {
			foreach ( $select_query as $key =>$data ) {
				if ( isset( $data['count'] ) ) {
					$enterance = $enterance + $data['count'];
				}
			}
		}
		return $enterance;
	}

	/**
	 * Count total email sent
	 *
	 * @param int    $id Automation ID.
	 * @param string $filter Filter by Week/Month/Year.
	 */
	public static function count_performance_data( $id, $filter ) {
		global $wpdb;

		$email_table      = $wpdb->prefix . EmailSchema::$table_name;
		$email_meta_table = $wpdb->prefix . EmailMetaSchema::$table_name;

		$result = array();

		if ( 'weekly' === $filter ) {
			$select_query_sent  = $wpdb->get_results( $wpdb->prepare( "SELECT COUNT(`id`) as total_sent, DATE(created_at) as created_at FROM $email_table WHERE automation_id = %d AND email_type = %s AND status = %s AND created_at > DATE_SUB(NOW(), INTERVAL 7 DAY) GROUP BY DATE(created_at) ORDER BY created_at DESC", $id, 'automation', 'sent' ), ARRAY_A ); //  phpcs:ignore
			$select_query_open  = $wpdb->get_results( $wpdb->prepare( "SELECT COUNT(mail.id) AS total_open, DATE(mail_meta.created_at) as created_at FROM $email_table AS mail INNER JOIN $email_meta_table AS mail_meta ON mail.id=mail_meta.mint_email_id WHERE mail.automation_id = %d AND mail_meta.meta_key = %s AND mail_meta.created_at > DATE_SUB(NOW(), INTERVAL 7 DAY) GROUP BY DATE(mail_meta.created_at)", $id, "is_open" ), ARRAY_A ); //  phpcs:ignore
			$select_query_click = $wpdb->get_results( $wpdb->prepare( "SELECT COUNT(mail.id) AS total_click, DATE(mail_meta.created_at) as created_at FROM $email_table AS mail INNER JOIN $email_meta_table AS mail_meta ON mail.id=mail_meta.mint_email_id WHERE mail.automation_id = %d AND mail_meta.meta_key = %s  AND mail_meta.created_at > DATE_SUB(NOW(), INTERVAL 7 DAY) GROUP BY DATE(mail_meta.created_at)", $id, "is_click" ), ARRAY_A ); //  phpcs:ignore
			$result             = array(
				$select_query_sent,
				$select_query_open,
				$select_query_click,
			);

			$result = array_merge( $select_query_sent, $select_query_open, $select_query_click );

			$arr = array();

			foreach ( $result as $item ) {
				if ( !isset( $arr[ $item['created_at'] ]['total_sent'] ) && isset( $item['total_sent'] ) ) {
					$arr[ $item['created_at'] ]['total_sent'] = $item['total_sent'];
				} elseif ( !isset( $arr[ $item['created_at'] ]['total_sent'] ) ) {
					$arr[ $item['created_at'] ]['total_sent'] = 0;
				} elseif ( isset( $arr[ $item['created_at'] ]['total_sent'] ) && 0 === $arr[ $item['created_at'] ]['total_sent'] && isset( $item['total_sent'] ) ) {
					$arr[ $item['created_at'] ]['total_sent'] = $item['total_sent'];
				}

				if ( !isset( $arr[ $item['created_at'] ]['total_open'] ) && isset( $item['total_open'] ) ) {
					$arr[ $item['created_at'] ]['total_open'] = $item['total_open'];
				} elseif ( !isset( $arr[ $item['created_at'] ]['total_open'] ) ) {
					$arr[ $item['created_at'] ]['total_open'] = 0;
				} elseif ( isset( $arr[ $item['created_at'] ]['total_open'] ) && 0 === $arr[ $item['created_at'] ]['total_open'] && isset( $item['total_open'] ) ) {
					$arr[ $item['created_at'] ]['total_open'] = $item['total_open'];
				}

				if ( !isset( $arr[ $item['created_at'] ]['total_click'] ) && isset( $item['total_click'] ) ) {
					$arr[ $item['created_at'] ]['total_click'] = $item['total_click'];
				} elseif ( !isset( $arr[ $item['created_at'] ]['total_click'] ) ) {
					$arr[ $item['created_at'] ]['total_click'] = 0;
				} elseif ( isset( $arr[ $item['created_at'] ]['total_click'] ) && 0 === $arr[ $item['created_at'] ]['total_click'] && isset( $item['total_click'] ) ) {
					$arr[ $item['created_at'] ]['total_click'] = $item['total_click'];
				}
			}

			return $arr;
		} elseif ( 'monthly' === $filter ) {
			$select_query_sent  = $wpdb->get_results( $wpdb->prepare( "SELECT COUNT(`id`) as total_sent, DATE(created_at) as created_at FROM $email_table WHERE automation_id = %d AND email_type = %s AND status = %s AND created_at < CURDATE()+1 AND created_at > DATE_SUB(NOW(), INTERVAL 30 DAY) GROUP BY DATE(created_at) ORDER BY created_at DESC", $id, 'automation', 'sent' ), ARRAY_A ); //  phpcs:ignore
			$select_query_open  = $wpdb->get_results( $wpdb->prepare( "SELECT COUNT(mail.id) AS total_open, DATE(mail_meta.created_at) as created_at FROM $email_table AS mail INNER JOIN $email_meta_table AS mail_meta ON mail.id=mail_meta.mint_email_id WHERE mail.automation_id = %d AND mail_meta.meta_key = %s AND mail_meta.created_at > DATE_SUB(NOW(), INTERVAL 30 DAY) GROUP BY DATE(mail_meta.created_at)", $id, "is_open" ), ARRAY_A ); //  phpcs:ignore
			$select_query_click = $wpdb->get_results( $wpdb->prepare( "SELECT COUNT(mail.id) AS total_click, DATE(mail_meta.created_at) as created_at FROM $email_table AS mail INNER JOIN $email_meta_table AS mail_meta ON mail.id=mail_meta.mint_email_id WHERE mail.automation_id = %d AND mail_meta.meta_key = %s AND mail_meta.created_at > DATE_SUB(NOW(), INTERVAL 30 DAY) GROUP BY DATE(mail_meta.created_at)", $id, "is_click" ), ARRAY_A ); //  phpcs:ignore

			$result = array(
				$select_query_sent,
				$select_query_open,
				$select_query_click,
			);

			$result = array_merge( $select_query_sent, $select_query_open, $select_query_click );

			$arr = array();

			foreach ( $result as $item ) {
				if ( !isset( $arr[ $item['created_at'] ]['total_sent'] ) && isset( $item['total_sent'] ) ) {
					$arr[ $item['created_at'] ]['total_sent'] = $item['total_sent'];
				} elseif ( !isset( $arr[ $item['created_at'] ]['total_sent'] ) ) {
					$arr[ $item['created_at'] ]['total_sent'] = 0;
				} elseif ( isset( $arr[ $item['created_at'] ]['total_sent'] ) && 0 === $arr[ $item['created_at'] ]['total_sent'] && isset( $item['total_sent'] ) ) {
					$arr[ $item['created_at'] ]['total_sent'] = $item['total_sent'];
				}

				if ( !isset( $arr[ $item['created_at'] ]['total_open'] ) && isset( $item['total_open'] ) ) {
					$arr[ $item['created_at'] ]['total_open'] = $item['total_open'];
				} elseif ( !isset( $arr[ $item['created_at'] ]['total_open'] ) ) {
					$arr[ $item['created_at'] ]['total_open'] = 0;
				} elseif ( isset( $arr[ $item['created_at'] ]['total_open'] ) && 0 === $arr[ $item['created_at'] ]['total_open'] && isset( $item['total_open'] ) ) {
					$arr[ $item['created_at'] ]['total_open'] = $item['total_open'];
				}

				if ( !isset( $arr[ $item['created_at'] ]['total_click'] ) && isset( $item['total_click'] ) ) {
					$arr[ $item['created_at'] ]['total_click'] = $item['total_click'];
				} elseif ( !isset( $arr[ $item['created_at'] ]['total_click'] ) ) {
					$arr[ $item['created_at'] ]['total_click'] = 0;
				} elseif ( isset( $arr[ $item['created_at'] ]['total_click'] ) && 0 === $arr[ $item['created_at'] ]['total_click'] && isset( $item['total_click'] ) ) {
					$arr[ $item['created_at'] ]['total_click'] = $item['total_click'];
				}
			}

			return $arr;
		} elseif ( 'yearly' === $filter ) {
			$select_query_sent  = $wpdb->get_results( $wpdb->prepare( "SELECT COUNT(`id`) as total_sent, DATE(created_at) as created_at FROM $email_table WHERE automation_id = %d AND email_type = %s AND status = %s AND created_at < CURDATE()+1 AND created_at > DATE_SUB(NOW(), INTERVAL 365 DAY) GROUP BY DATE(created_at) ORDER BY created_at DESC", $id, 'automation', 'sent' ), ARRAY_A ); //  phpcs:ignore
			$select_query_open  = $wpdb->get_results( $wpdb->prepare( "SELECT COUNT(mail.id) AS total_open, DATE(mail_meta.created_at) as created_at FROM $email_table AS mail INNER JOIN $email_meta_table AS mail_meta ON mail.id=mail_meta.mint_email_id WHERE mail.automation_id = %d AND mail_meta.meta_key = %s  AND mail_meta.created_at > DATE_SUB(NOW(), INTERVAL 365 DAY) GROUP BY DATE(mail_meta.created_at)", $id, "is_open" ), ARRAY_A ); //  phpcs:ignore
			$select_query_click = $wpdb->get_results( $wpdb->prepare( "SELECT COUNT(mail.id) AS total_click, DATE(mail_meta.created_at) as created_at FROM $email_table AS mail INNER JOIN $email_meta_table AS mail_meta ON mail.id=mail_meta.mint_email_id WHERE mail.automation_id = %d AND mail_meta.meta_key = %s AND mail_meta.created_at > DATE_SUB(NOW(), INTERVAL 365 DAY) GROUP BY DATE(mail_meta.created_at)", $id, "is_click" ), ARRAY_A ); //  phpcs:ignore

			$result = array(
				$select_query_sent,
				$select_query_open,
				$select_query_click,
			);

			$result = array_merge( $select_query_sent, $select_query_open, $select_query_click );

			$arr = array();

			foreach ( $result as $item ) {
				if ( !isset( $arr[ $item['created_at'] ]['total_sent'] ) && isset( $item['total_sent'] ) ) {
					$arr[ $item['created_at'] ]['total_sent'] = $item['total_sent'];
				} elseif ( !isset( $arr[ $item['created_at'] ]['total_sent'] ) ) {
					$arr[ $item['created_at'] ]['total_sent'] = 0;
				} elseif ( isset( $arr[ $item['created_at'] ]['total_sent'] ) && 0 === $arr[ $item['created_at'] ]['total_sent'] && isset( $item['total_sent'] ) ) {
					$arr[ $item['created_at'] ]['total_sent'] = $item['total_sent'];
				}

				if ( !isset( $arr[ $item['created_at'] ]['total_open'] ) && isset( $item['total_open'] ) ) {
					$arr[ $item['created_at'] ]['total_open'] = $item['total_open'];
				} elseif ( !isset( $arr[ $item['created_at'] ]['total_open'] ) ) {
					$arr[ $item['created_at'] ]['total_open'] = 0;
				} elseif ( isset( $arr[ $item['created_at'] ]['total_open'] ) && 0 === $arr[ $item['created_at'] ]['total_open'] && isset( $item['total_open'] ) ) {
					$arr[ $item['created_at'] ]['total_open'] = $item['total_open'];
				}

				if ( !isset( $arr[ $item['created_at'] ]['total_click'] ) && isset( $item['total_click'] ) ) {
					$arr[ $item['created_at'] ]['total_click'] = $item['total_click'];
				} elseif ( !isset( $arr[ $item['created_at'] ]['total_click'] ) ) {
					$arr[ $item['created_at'] ]['total_click'] = 0;
				} elseif ( isset( $arr[ $item['created_at'] ]['total_click'] ) && 0 === $arr[ $item['created_at'] ]['total_click'] && isset( $item['total_click'] ) ) {
					$arr[ $item['created_at'] ]['total_click'] = $item['total_click'];
				}
			}

			return $arr;
		}

		return $result;
	}

	/**
	 * Get sequences from campaign table
	 *
	 * @return array
	 * @since  1.0.0
	 */
	public static function get_sequences() {
		global $wpdb;
		$campaign_table = $wpdb->prefix . CampaignSchema::$campaign_table;
		$results = $wpdb->get_results( $wpdb->prepare( "SELECT id as value, title as label FROM $campaign_table WHERE type = %s AND status = %s ", 'automation', 'created' ), ARRAY_A ); // phpcs:ignore.
		$default        = array(
			array(
				'value' => '',
				'label' => 'Select Sequence',
			),
		);
		return array_merge( $default, $results );
	}


	/**
	 * Get sequence from campaign table by id
	 *
	 * @param int $id campaign id.
	 * @return array
	 * @since  1.0.0
	 */
	public static function get_sequence_by_id( $id ) {
		global $wpdb;
		$campaign_table = $wpdb->prefix . CampaignSchema::$campaign_table;
		$results = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $campaign_table WHERE id = %d AND type = %s AND status = %s ", $id, 'sequence', 'schedule' ), ARRAY_A ); // phpcs:ignore.
		if ( is_array( $results ) && isset( $results[0] ) ) {
			return $results[0];
		}
		return array();
	}


	/**
	 * Get email by campaign ID
	 *
	 * @param int $id campaign id.
	 * @return array
	 * @since 1.0.0
	 */
	public static function get_emails_by_campaign_id( $id ) {
		global $wpdb;
		$campaign_emails_table = $wpdb->prefix . CampaignSchema::$campaign_emails_table;
		$results = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $campaign_emails_table WHERE campaign_id = %d", $id ), ARRAY_A ); // phpcs:ignore.
		return $results;
	}

	/**
	 * Get campaign email by email ID
	 *
	 * @param int $id email id.
	 * @return array
	 * @since 1.0.0
	 */
	public static function get_campaign_email_by_email_id( $id ) {
		global $wpdb;
		$campaign_emails_table = $wpdb->prefix . CampaignSchema::$campaign_emails_table;
		$results = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $campaign_emails_table WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore.
		if ( is_array( $results ) && isset( $results[0] ) ) {
			return $results[0];
		}
		return array();
	}


	/**
	 * Get email body by email ID
	 *
	 * @param int $id email id.
	 * @return array
	 * @since 1.0.0
	 */
	public static function get_email_body_by_email_id( $id ) {
		global $wpdb;
		$emails_table = $wpdb->prefix . CampaignEmailBuilderSchema::$table_name;
		$results = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $emails_table WHERE email_id = %d", $id ), ARRAY_A ); // phpcs:ignore.
		if ( is_array( $results ) && isset( $results[0] ) ) {
			return $results[0];
		}
		return array();
	}



	/**
	 * Whether a contact may be sent an automation email that is NOT marked transactional.
	 *
	 * Deliberately narrow: only `subscribed` clears this gate. SendMail evaluates it as
	 * `$is_transactional_step || maybe_user( $email )`, so the two together give:
	 *
	 * - subscribed    — receives every Send Email step.
	 * - transactional — receives only steps marked "Mark this email as Transactional".
	 * - pending       — same as transactional; the held step resumes if they confirm.
	 *
	 * A blocked send is a *skip*, never a stop: SendMail falls through to the next step
	 * either way, so a transactional contact still walks the whole automation.
	 *
	 * @param string $email Email.
	 * @return bool
	 * @since 1.0.0
	 */
	public static function maybe_user( $email ) {
		$contact = ContactModel::get_contact_by_email( $email );
		if ( isset( $contact['status'] ) && ContactStatus::SUBSCRIBED === $contact['status'] ) {
			return true;
		}
		return false;
	}

	/**
	 * Whether a mail-sending step will actually reach a contact.
	 *
	 * The same gate SendMail applies at send time — `$is_transactional_step || maybe_user()`
	 * — but answerable *before* the step runs, so a preceding Delay can decide whether to
	 * schedule the wait or skip ahead.
	 *
	 * Delay used to ask maybe_user() alone. That reads the contact's status without ever
	 * looking at the step, so a Send Email marked "Mark this email as Transactional" was
	 * skipped for exactly the contacts it exists to reach: the `transactional` ones, such as
	 * every contact abandoned cart capture creates. The Delay then dropped its wait too and
	 * ran the rest of the automation inline — no scheduled action, no email.
	 *
	 * Only `sendMail` carries a transactional flag. `sequence` has no per-step equivalent, so
	 * it keeps falling through to the contact-status check.
	 *
	 * @param array  $step  A step array with at least `automation_id`, `step_id` and `key`,
	 *                      as returned by get_next_step().
	 * @param string $email Contact email address.
	 * @return bool True when the step would send.
	 * @since 1.31.0
	 */
	public static function maybe_send_step( $step, $email ) {
		if ( self::maybe_user( $email ) ) {
			return true;
		}

		if ( empty( $step['key'] ) || 'sendMail' !== $step['key'] || empty( $step['automation_id'] ) || empty( $step['step_id'] ) ) {
			return false;
		}

		$step_data = self::get_step_data( $step['automation_id'], $step['step_id'] );

		return ! empty( $step_data['settings']['message_data']['make_transactional'] );
	}

	/**
	 * Get Contact Id for automation from brodcast table
	 *
	 * @param string $email contact email address.
	 * @return mixed|null
	 */
	public static function get_contact_id_by_broadcast_table( $email ) {
		$contact = ContactModel::get_contact_by_email( $email );
		if ( isset( $contact['id'] ) ) {
			return $contact['id'];
		}
		return null;
	}


	/**
	 * Check if edd is installed
	 *
	 * @return bool
	 * @since  1.0.0
	 * @since 1.10.7 Added EDD Pro check.
	 */
	public static function is_edd_active() {
        $active_plugins = apply_filters('active_plugins', get_option('active_plugins'));
		if (in_array('easy-digital-downloads/easy-digital-downloads.php', $active_plugins) || 
			in_array('easy-digital-downloads-pro/easy-digital-downloads.php', $active_plugins)) { //phpcs:ignore
			return true;
		} elseif (function_exists('is_plugin_active')) {
			if (is_plugin_active('easy-digital-downloads/easy-digital-downloads.php') || 
				is_plugin_active('easy-digital-downloads-pro/easy-digital-downloads.php')) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Check if tutor lms is installed
	 *
	 * @return bool
	 * @since  1.0.0
	 */
	public static function is_tutor_active() {
        if ( in_array( 'tutor/tutor.php', apply_filters( 'active_plugins', get_option( 'active_plugins' ) ) ) ) { //phpcs:ignore
			return true;
		} elseif ( function_exists( 'is_plugin_active' ) ) {
			if ( is_plugin_active( 'tutor/tutor.php' ) ) {
				return true;
			}
		}
		return false;
	}


	/**
	 * Check if gravity form is installed
	 *
	 * @return bool
	 * @since  1.0.0
	 */
	public static function is_gform_active() {
		if ( in_array( 'gravityforms/gravityforms.php', apply_filters( 'active_plugins', get_option( 'active_plugins' ) ) ) ) { //phpcs:ignore
			return true;
		} elseif ( function_exists( 'is_plugin_active' ) ) {
			if ( is_plugin_active( 'gravityforms/gravityforms.php' ) ) {
				return true;
			}
		}
		return false;
	}


	/**
	 * Get all gravity forms
	 */
	public static function get_gform_forms() {
		if ( self::is_gform_active() ) {
			if ( class_exists( 'GFFormsModel' ) ) {
				$forms = \GFFormsModel::get_forms( true, 'title', 'ASC', false );
				$formatted_forms = array(
					array(
						'value' => '',
						'label' => 'Select form',
						'fields' => array(),
					),
				);

				if ( is_array( $forms ) ) {
					foreach ($forms as $form) {
						$formatted_forms[] = array(
							'value' => $form->id,
							'label' => $form->title,
							'fields' => self::get_gravity_form_fields($form->id),
						);
					}
					return $formatted_forms;
				}
			}
		}
		return false;
	}

	/**
	 * Get all Mail Mint forms
	 *
	 * @return array|object|\stdClass[]|\string[][]|null
	 *
	 * @since 1.0.0
	 */
	public static function get_mailmint_forms() {
		$forms = FormModel::get_all_forms( 'id AS value, title AS label' );
		return array_merge(
			array(
				array(
					'value' => '',
					'label' => 'Select form',
				),
			),
			$forms
		);
	}


	/**
	 * Update automation steps status by automation id
	 *
	 * @param int   $automation_id Aitomation  ID.
	 * @param array $payload Array of status and user email.
	 * @return void
	 */
	public static function update_automation_steps_status( $automation_id, $payload ) {
		$steps = self::get_all_automation_step_by_id( $automation_id );
		if ( is_array( $steps ) && !empty( $payload['email'] ) ) {
			foreach ( $steps as $step ) {
				if ( isset( $step['step_id'], $step['type'] ) && 'action' === $step['type'] ) {
					$data = array(
						'automation_id' => $automation_id,
						'step_id'       => $step['step_id'],
						'status'        => isset( $payload['status'] ) ? $payload['status'] : 'processing',
						'email'         => $payload['email'],
						'identifier'    => $payload['identifier'],
					);
					self::update_log( $data );
				}
			}
		}
	}

	/**
	 * Get automation log data by email, optionally filtered to specific step keys
	 * and/or a specific automation.
	 *
	 * When $step_keys is provided, the query joins against mint_automation_steps so
	 * only logs whose step matches one of the requested keys are returned. When
	 * $automation_id is non-zero, results are further restricted to that automation.
	 * Both filters keep the result set bounded even for contacts that have accumulated
	 * large numbers of processing/hold log rows.
	 *
	 * @param string $email         User email.
	 * @param array  $status        Array of log statuses (e.g. ['processing','hold']).
	 * @param array  $step_keys     Optional whitelist of step keys (e.g. ['sendMail','condition']).
	 * @param int    $automation_id Optional automation id to restrict results.
	 */
	public static function get_automaiton_log_data_by_email( $email, $status, $step_keys = array(), $automation_id = 0 ) {
		global $wpdb;

		if ( empty( $email ) || empty( $status ) ) {
			return array();
		}

		$log_table  = $wpdb->prefix . AutomationLogSchema::$table_name;
		$step_table = $wpdb->prefix . AutomationStepSchema::$table_name;

		$status_sql = self::escape_array( $status );
		$join_sql   = '';
		$extra_sql  = '';

		if ( !empty( $step_keys ) ) {
			$keys_sql = self::escape_array( $step_keys );
			$join_sql = "INNER JOIN {$step_table} AS step ON step.step_id = log.step_id AND step.`key` IN ({$keys_sql})";
		}

		if ( $automation_id > 0 ) {
			$extra_sql = $wpdb->prepare( ' AND log.automation_id = %d', (int) $automation_id );
		}

		$results = $wpdb->get_results( $wpdb->prepare( "SELECT log.* FROM {$log_table} AS log {$join_sql} WHERE log.email = %s AND log.status IN ({$status_sql}){$extra_sql}", $email ), ARRAY_A ); // phpcs:ignore.

		return is_array( $results ) ? $results : array();
	}


	/**
	 * Array to string conversion
	 *
	 * @param array $arr escape options.
	 * @return string
	 */
	public static function escape_array( $arr ) {
		global $wpdb;
		$escaped = array();
		foreach ( $arr as $k => $v ) {
			if ( is_numeric( $v ) ) {
				$escaped[] = $wpdb->prepare( '%d', $v );
			} else {
				$escaped[] = $wpdb->prepare( '%s', $v );
			}
		}
		return implode( ',', $escaped );
	}


	/**
	 * Check if edd is installed
	 *
	 * @return bool
	 * @since  1.0.0
	 */
	public static function is_jetform_active() {
        if ( in_array( 'jetformbuilder/jet-form-builder.php', apply_filters( 'active_plugins', get_option( 'active_plugins' ) ) ) ) { //phpcs:ignore
			return true;
		} elseif ( function_exists( 'is_plugin_active' ) ) {
			if ( is_plugin_active( 'jetformbuilder/jet-form-builder.php' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Check if the Fluent Forms plugin is active on the WordPress site.
	 *
	 * @return bool Returns true if the Fluent Forms plugin is active, false otherwise.
	 * @since  1.2.5
	 */
	public static function is_fluentform_active() {
		if ( defined( 'FLUENTFORM' ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Checks if the Fluent Booking plugin is active.
	 *
	 * This function determines whether the Fluent Booking plugin is currently active
	 * by checking if 'fluent-booking/fluent-booking.php' is listed among the active plugins.
	 *
	 * @return bool True if the Fluent Booking plugin is active, false otherwise.
 	 * @since  1.16.6
	 */
	public static function is_fluent_booking_active() {

		if (in_array('fluent-booking/fluent-booking.php', apply_filters('active_plugins', get_option('active_plugins')))) {
			return true;
		}

		return false;
	}

	/**
	 * Checks if AffiliateWP is active.
	 *
	 * @return bool True when AffiliateWP is loaded.
	 * @since 1.33.0
	 */
	public static function is_affiliatewp_active() {
		return function_exists( 'affiliate_wp' );
	}

	/**
	 * Checks if CreatorLMS is active.
	 *
	 * @return bool True when CreatorLMS is loaded.
	 * @since 1.33.0
	 */
	public static function is_creatorlms_active() {
		return defined( 'CREATOR_LMS_VERSION' );
	}

	/**
	 * Checks if CreatorLMS Pro is active (CreatorLMS memberships).
	 *
	 * @return bool True when CreatorLMS and CreatorLMS Pro are loaded.
	 * @since 1.33.0
	 */
	public static function is_creatorlms_pro_active() {
		return defined( 'CREATOR_LMS_VERSION' ) && defined( 'CREATOR_LMS_PRO_VERSION' );
	}

	/**
	 * Checks if Easy Digital Downloads Software Licensing is active.
	 *
	 * @return bool True when EDD Software Licensing is loaded.
	 * @since 1.33.0
	 */
	public static function is_edd_software_licensing_active() {
		return function_exists( 'edd_software_licensing' );
	}

	/**
	 * Check if the Contact Form 7 plugin is active on the WordPress site.
	 *
	 * @return bool Returns true if the Contact Form 7 plugin is active, false otherwise.
	 * @since  1.5.17
	 */
	public static function is_contact_form_7_active() {
		if ( defined( 'WPCF7_VERSION' ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Check if LearnDash LMS is active.
	 *
	 * @return bool True if LearnDash is active, false otherwise.
	 * @since 1.7.1
	 */
	public static function is_learndash_lms_active() {
		// Check if LearnDash version constant is defined.
		if ( defined( 'LEARNDASH_VERSION' ) ) {
			return true;
		}
		return false;
	}



	/**
	 * Retrieve a list of Tutor LMS courses for use in a select field.
	 *
	 * This method checks if Tutor LMS is active, and if so, retrieves a list of published courses
	 * to be used as options in a select field. Each course is formatted as an associative array with
	 * 'value' representing the course ID and 'label' representing the course title.
	 *
	 * @return array|false An array of formatted courses or false if Tutor LMS is not active.
	 * @since 1.5.14
	 */
	public static function get_tutor_lms_courses() {
		if ( self::is_tutor_active() ) {
			$posts = get_posts(
				array(
					'post_type'      => 'courses',
					'posts_per_page' => 99,
					'orderby'        => 'created_at',
					'order'          => 'DESC',
					'post_status'    => 'publish',
				)
			);

			if ( is_array( $posts ) ) {
				// Use array_map function to format each form object as an array of options.
				$formatted_courses = array();
				foreach ( $posts as $post ) {
					$formatted_courses[] = array(
						'value' => $post->ID,
						'label' => $post->post_title,
					);
				}
			}
			return $formatted_courses;
		}
		return false;
	}

	/**
	 * Retrieve a list of Tutor LMS lessons for use in a select field.
	 *
	 * This method checks if Tutor LMS is active, and if so, retrieves a list of published lessons
	 * to be used as options in a select field.
	 *
	 * @return array|false An array of formatted lessons or false if Tutor LMS is not active.
	 * @since 1.8.1
	 */
	public static function get_tutor_lms_lessons() {
		if ( self::is_tutor_active() ) {
			$posts = get_posts(
				array(
					'post_type'   => 'lesson',
					'numberposts' => -1,
				)
			);

			if ( is_array( $posts ) ) {
				// Use array_map function to format each form object as an array of options.
				$formatted_courses = array();
				foreach ( $posts as $post ) {
					$formatted_courses[] = array(
						'value' => $post->ID,
						'label' => $post->post_title,
					);
				}
			}
			return $formatted_courses;
		}
		return false;
	}

	/**
	 * Get LearnDash courses as an array of options.
	 *
	 * @return array|false An array of formatted course options if LearnDash is active, false otherwise.
	 * @since 1.7.1
	 */
	public static function get_learndash_courses() {
		if ( self::is_learndash_lms_active() ) {
			$posts = get_posts(
				array(
					'post_type'   => 'sfwd-courses',
					'numberposts' => -1,
					'orderby'     => 'created_at',
					'order'       => 'DESC',
					'post_status' => 'publish',
				)
			);

			if ( is_array( $posts ) ) {
				// Use array_map function to format each form object as an array of options.
				$formatted_courses[] = array(
					'value'   => 0,
					'label'   => __( 'Select', 'mrm' ),
					'lessons' => array(),
				);
				foreach ( $posts as $post ) {
					$formatted_courses[] = array(
						'value'   => $post->ID,
						'label'   => $post->post_title,
						'lessons' => self::get_learndash_lessons_by_course( $post->ID ),
					);
				}
			}

			return $formatted_courses;
		}
		return false;
	}

	/**
	 * Summary: Get WooCommerce coupons.
	 *
	 * Description: This static method retrieves WooCommerce coupons using the MintAutomaticCoupon class.
	 * It checks for the active status of WooCommerce, the activation status of MailMint Pro, and the compatibility of MailMint Pro version.
	 *
	 * @access public
	 *
	 * @return array Returns an array of WooCommerce coupons if conditions are met; otherwise, an empty array.
	 *
	 * @since 1.7.1
	 */
	public static function get_woocommerce_coupons() {
		$wc_active = MrmCommon::is_wc_active();
		if ( $wc_active && MrmCommon::is_mailmint_pro_active() && MrmCommon::is_mailmint_pro_version_compatible( '1.7.0' ) ) {
			return MintAutomaticCoupon::get_woocommerce_coupons();
		} else {
			return array();
		}
	}

	/**
	 * Get LearnDash lessons for a given course and format them into an array.
	 *
	 * @param int $course_id The ID of the LearnDash course.
	 *
	 * @return array An array of lessons with 'value' as the lesson ID and 'label' as the lesson title.
	 * @since 1.6.1
	 */
	public static function get_learndash_lessons_by_course( $course_id ) {
		if ( !$course_id ) {
			return array();
		}

		$lessons = learndash_get_lesson_list( $course_id );

		$formatted_lessons = array();
		foreach ( $lessons as $lesson ) {
			$formatted_lessons[] = array(
				'value'  => strval( $lesson->ID ),
				'label'  => $lesson->post_title,
				'topics' => self::get_learndash_topics_by_course( $course_id, $lesson->ID ),

			);
		}
		return $formatted_lessons;
	}

	/**
	 * Get LearnDash topics for a given course and format them into an array.
	 *
	 * @param int $course_id The ID of the LearnDash course.
	 * @param int $lesson_id The ID of the LearnDash lesson.
	 *
	 * @return array An array of topics with 'value' as the lesson ID and 'label' as the lesson title.
	 * @since 1.11.0
	 */
	public static function get_learndash_topics_by_course( $course_id, $lesson_id ) {
		if ( !$course_id || !$lesson_id ) {
			return array();
		}

		$topics = learndash_get_topic_list( $lesson_id, $course_id );

		$formatted_topics = array();
		foreach ( $topics as $topic ) {
			$formatted_topics[] = array(
				'value'  => strval( $topic->ID ),
				'label'  => $topic->post_title,
			);
		}
		return $formatted_topics;
	}

	/**
	 * Wrapper function to find and return data related to sending an email in a larger automation or workflow system.
	 *
	 * @param mixed $autamation_data An array containing data related to an automation or workflow system.
	 *
	 * @return array
	 * @since 1.1.2
	 */
	public static function find_send_mail_action( $autamation_data ) {
		$step = self::get_prev_step( $autamation_data['automation_id'], $autamation_data['step_id'] );
		$data = self::find_send_mail_recursion( $step, $autamation_data );
		return $data;
	}

	/**
	 * Recursively find the step in an automation or workflow system that sends an email.
	 *
	 * @param mixed $step An array representing the current step in the automation or workflow system.
	 * @param mixed $autamation_data An array containing data related to the automation or workflow system.
	 *
	 * @return array|null
	 * @since 1.1.2
	 */
	private static function find_send_mail_recursion( $step, $autamation_data ) {
		if ( isset( $step['key'] ) && 'sendMail' === $step['key'] ) {
			return $step;
		} elseif ( isset( $step['key'] ) && 'trigger' === $step['step_type'] ) {
			return $step;
		} else {
			$step = self::get_prev_step( $step['automation_id'], $step['step_id'] );
			if ( isset( $step['key'] ) && 'sendMail' === $step['key'] ) {
				return $step;
			} else {
				self::find_send_mail_recursion( $step, $autamation_data );
			}
		}
	}

	/**
	 * Calculates the time difference in seconds between two date/time strings.
	 *
	 * @param string $datetime1 The first date/time string in 'Y-m-d H:i:s' format.
	 * @param string $datetime2 The second date/time string in 'Y-m-d H:i:s' format.
	 *
	 * @return int The time difference in seconds.
	 * @since 1.2.7
	 */
	public static function get_time_diff_in_seconds( $datetime1, $datetime2 ) {
		// phpcs:disable Generic.WhiteSpace.DisallowSpaceIndent.SpacesUsed
		// phpcs:disable WordPress.WhiteSpace.PrecisionAlignment.Found
		$datetime1 = new DateTime( $datetime1 );
		$datetime2 = new DateTime( $datetime2 );
		$interval  = $datetime1->diff( $datetime2 );
		$seconds   = ( $interval->days * 24 * 60 * 60 ) +
					 ( $interval->h * 60 * 60 ) +
					 ( $interval->i * 60 ) +
				   $interval->s;
		return $seconds;
	}

	/**
	 * Get the date from a specific key in a conditional step array.
	 *
	 * @param array  $automation_meta An array of automation meta data.
	 * @param string $key The key to search in the conditional step array.
	 * @return string|null Returns the date string if found, otherwise null.
	 * @since 1.2.7
	 */
	public static function get_date_from_conditional_step_array( $automation_meta, $key ) {
		$meta_value = isset( $automation_meta[0]['meta_value'] ) ? maybe_unserialize( $automation_meta[0]['meta_value'] ) : '';

		foreach ( $meta_value as $item ) {
			if ( array_key_exists( $key, $item ) ) {
				$format = 'n/j/Y, h:i:s A';
				$date   = DateTime::createFromFormat( $format, $item[ $key ] );
				if ( $date ) {
					return $item[ $key ];
				}
				return null;
			}
		}

		return null;
	}

	/**
	 * Run SQL Query to get email address by email id
	 *
	 * @param mixed $email_id Email id from the broadcast email meta.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public static function get_email_address_by_email_id( $email_id ) {
		global $wpdb;
		$emails_table = $wpdb->prefix . EmailSchema::$table_name;
		return $wpdb->get_var( $wpdb->prepare( "SELECT email_address FROM $emails_table WHERE id = %d", array( $email_id ) ) ); //phpcs:ignore
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Retrieves an automation step record from the database by step ID.
	 *
	 * @param string $step_id The unique ID of the automation step to retrieve.
	 *
	 * @return array|null The automation step record as an associative array, or null if not found.
	 * @since 1.2.6
	 */
	public static function get_automation_step_by_step_id( $step_id ) {
		global $wpdb;
		$step_table = $wpdb->prefix . AutomationStepSchema::$table_name;
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $step_table WHERE step_id = %s", array( $step_id ) ), ARRAY_A ); //phpcs:ignore
	}

    /**
     * Extracts the first 130 characters from the given text.
     *
     * @param string $text The input text to extract from.
     * @return string The extracted text.
     * @since 1.4.1
     */
    public static function extract_text( $text ) {
        $extracted_text = substr( $text, 0, 170 );
        return $extracted_text;
    }

	/**
	 * Clone an automation and update its name and status.
	 *
	 * @param array $original_automation The original automation to duplicate.
	 * @param int   $automation_id The original automation id to duplicate.
	 * @return int|false The new automation or false on failure.
	 *
	 * @since 1.2.6
	 */
	public static function clone_automation( $original_automation, $automation_id ) {
		// Create a copy of the original automation and update its name and status.
		$new_automation           = !empty( $original_automation['data'][0] ) ? $original_automation['data'][0] : array();
		$new_automation['name']   = self::extract_text( $new_automation['name'] ) . ' [Duplicate]';
		$new_automation['status'] = 'draft';

		// Remove the ID to allow a new one to be assigned when inserted into the database.
		unset( $new_automation['id'] );

		// Insert the new automation and get its ID.
		$new_automation_id = AutomationModel::get_instance()->create( $new_automation );
		if ( empty( $new_automation_id ) ) {
			return false;
		}

		// Get the at-most-date meta for the original automation and update it for the new automation.
		$most_date_meta = self::get_automation_meta( $automation_id, '_at_most_date' );
		$most_date_meta = isset( $most_date_meta[0]['meta_value'] ) ? $most_date_meta[0]['meta_value'] : maybe_serialize( array() );
		self::update_automation_meta( $new_automation_id, '_at_most_date', $most_date_meta );
		self::update_automation_meta( $new_automation_id, 'source', 'mint' );

		$new_automation['id'] = $new_automation_id;
		return $new_automation;
	}

	/**
	 * Updates the step data for "yes" node with new IDs and returns the updated $step_data.
	 *
	 * @param array      $yes_steps  The "yes" steps to process.
	 * @param array      $step_data  The existing step data.
	 * @param int|string $key The key of the current step in the parent node.
	 * @param int        $automation_id  The ID of the automation to be updated.
	 * @param string     $conditional_type  The type of the automation to be updated.
	 *
	 * @return array  The updated step data.
	 */
	public static function generate_automation_node_steps_data( $yes_steps, $step_data, $key, $automation_id, $conditional_type ) {
		foreach ( $yes_steps as $_key => $_step ) {
			$random           = substr( md5( mt_rand() ), 0, 5 ); //phpcs:ignore
			$next_step_random = substr( md5( mt_rand() ), 0, 5 ); //phpcs:ignore

			if ( isset( $_step['step_id'] ) ) {
				$step_data[ $key ]['node_data'][ $conditional_type ][ $_key ] = array(
					'automation_id' => $automation_id,
					'key'           => $_step['key'],
					'type'          => $_step['type'],
					'settings'      => isset( $_step['settings'] ) ? $_step['settings'] : array(),
					'old_id'        => $_step['id'],
				);

				if ( isset( $yes_steps[ $_key +1 ] ) ) {
					$step_data[ $key ]['node_data'][ $conditional_type ][ $_key ]['next_step_id'] = $next_step_random;
				} else {
					$step_data[ $key ]['node_data'][ $conditional_type ][ $_key ]['next_step_id'] = array();
				}

				if ( 0 === $_key ) {
					$step_data[ $key ]['node_data'][ $conditional_type ][ $_key ]['step_id'] = $random;
					$step_data[ $key ]['logical_next_step_id'][ $conditional_type ]          = $step_data[ $key ]['node_data'][ $conditional_type ][ $_key ]['step_id'];
				} else {
					$step_data[ $key ]['node_data'][ $conditional_type ][ $_key ]['step_id'] = $step_data[ $key ]['node_data'][ $conditional_type ][ $_key -1 ]['next_step_id'];
				}
			}
		}

		return $step_data;
	}

	/**
	 * Prepares the logical steps for an automation duplication.
	 *
	 * @param mixed $step_data The original step data for the automation.
	 * @param mixed $step The step data to be duplicated.
	 * @param mixed $key The key of the step in the step data array.
	 * @param mixed $automation_id The ID of the automation being duplicated.
	 *
	 * @return array The updated step data.
	 * @since 1.2.6
	 */
	public static function update_step_data_on_automation_duplication( $step_data, $step, $key, $automation_id ) {
		$step_data[ $key ]['node_data']  = $step['node_data'];
		$step_data[ $key ]['meta_key']   = $step['meta_key']; //phpcs:ignore
		$step_data[ $key ]['meta_value'] = $step['meta_value']; //phpcs:ignore

		$yes_steps = !empty( $step_data[ $key ]['node_data']['yes'] ) ? $step_data[ $key ]['node_data']['yes'] : array();
		$no_steps  = !empty( $step_data[ $key ]['node_data']['no'] ) ? $step_data[ $key ]['node_data']['no'] : array();

		$step_data[ $key ]['next_step_id'] = isset( $step_data[ $key ]['next_step_id'] ) ? $step_data[ $key ]['next_step_id'] : '';

		$step_data[ $key ]['logical_next_step_id'] = isset( $step['logical_next_step_id'] ) ? $step['logical_next_step_id'] : array();

		// Updates the step data for "yes" node with new IDs and returns the updated $step_data.
		$step_data = self::generate_automation_node_steps_data( $yes_steps, $step_data, $key, $automation_id, 'yes' );

		// Generate no node steps data for an automation.
		$step_data = self::generate_automation_node_steps_data( $no_steps, $step_data, $key, $automation_id, 'no' );
		return $step_data;
	}

	/**
	 * Creates duplicate steps for an automation and saves them in the database.
	 *
	 * @param array $step_data     An array of data for the steps to duplicate.
	 * @param int   $automation_id The ID of the automation to duplicate the steps for.
	 *
	 * @return void
	 * @since 1.2.6
	 */
	public static function create_duplicate_automation_steps( array $step_data, int $automation_id ): void {
		foreach ( $step_data as $step_key => $dup_step ) {
			if ( isset( $dup_step['step_id'] ) ) {
				$duplicate_step = array(
					'automation_id' => $automation_id,
					'step_id'       => $dup_step['step_id'],
					'key'           => $dup_step['key'],
					'type'          => $dup_step['type'],
					'settings'      => isset( $dup_step['settings'] ) ? $dup_step['settings'] : array(),
					'next_step_id'  => isset( $dup_step['next_step_id'] ) ? $dup_step['next_step_id'] : '',
				);

				if ( 'logical' === $dup_step['type'] ) {
					$yes_steps = !empty( $dup_step['node_data']['yes'] ) ? $dup_step['node_data']['yes'] : array();
					$no_steps  = !empty( $dup_step['node_data']['no'] ) ? $dup_step['node_data']['no'] : array();

					$duplicate_step['next_step_id'] = array(
						'logical_next_step_id' => isset( $dup_step['logical_next_step_id'] ) ? $dup_step['logical_next_step_id'] : array(),
						'next_step_id'         => isset( $dup_step['next_step_id'] ) ? $dup_step['next_step_id'] : '',
					);
					if ( isset( $step_data[ $step_key +1 ] ) ) {
						$yes_step_last_index = count( $dup_step['node_data']['yes'] ) - 1;
						if ( $yes_step_last_index >= 0 ) {
							$yes_steps[ $yes_step_last_index ]['next_step_id'] = $step_data[ $step_key +1 ]['step_id'];
						}
						$no_step_last_index = count( $dup_step['node_data']['no'] ) - 1;
						if ( $no_step_last_index >= 0 ) {
							$no_steps[ $no_step_last_index ]['next_step_id'] = $step_data[ $step_key +1 ]['step_id'];
						}
					}
					$dup_step = self::update_duplicate_automation_node_steps_data( $yes_steps, $automation_id, 'yes', $dup_step );
					$dup_step = self::update_duplicate_automation_node_steps_data( $no_steps, $automation_id, 'no', $dup_step );
				}
				$duplicate_step_id    = AutomationStepModel::get_instance()->create_or_update( $duplicate_step );
				$automation_step_data = self::get_automation_step_by_step_id( $dup_step['step_id'] );

				if ( is_array( $automation_step_data ) && 'condition' === $automation_step_data['key'] ) {
                    $yes_steps = !empty( $dup_step['node_data']['yes'] ) ? $dup_step['node_data']['yes'] : array();
                    $no_steps  = !empty( $dup_step['node_data']['no'] ) ? $dup_step['node_data']['no'] : array();

                    $duplicate_step['next_step_id'] = array(
                        'logical_next_step_id' => isset( $dup_step['logical_next_step_id'] ) ? $dup_step['logical_next_step_id'] : array(),
                        'next_step_id'         => isset( $dup_step['next_step_id'] ) ? $dup_step['next_step_id'] : '',
                    );
                    if ( isset( $step_data[ $step_key +1 ] ) ) {
                        $yes_step_last_index = count( $dup_step['node_data']['yes'] ) - 1;
                        if ( $yes_step_last_index >= 0 ) {
                            $yes_steps[ $yes_step_last_index ]['next_step_id'] = $step_data[ $step_key +1 ]['step_id'];
                        }
                        $no_step_last_index = count( $dup_step['node_data']['no'] ) - 1;
                        if ( $no_step_last_index >= 0 ) {
                            $no_steps[ $no_step_last_index ]['next_step_id'] = $step_data[ $step_key +1 ]['step_id'];
                        }
                    }
                    $dup_step['node_data']['yes'] = $yes_steps;
                    $dup_step['node_data']['no']  = $no_steps;
					self::update_automation_step_meta( $duplicate_step_id, 'conditional_node_step', maybe_serialize( $dup_step['node_data'] ) );
				}
			}
		}
	}

	/**
	 * Updates the yes node steps data for a duplicated automation.
	 *
	 * @param array  $yes_steps An array of yes node steps data.
	 * @param int    $automation_id The ID of the duplicated automation.
	 * @param string $type Conditional node type.
	 * @param array  $dup_step duplicate steps.
	 *
	 * @return $dup_step
	 * @since 1.2.6
	 */
	public static function update_duplicate_automation_node_steps_data( $yes_steps, $automation_id, $type, $dup_step ) {
		foreach ( $yes_steps as $value => $logical_step ) {
			$logical_step_data = array(
				'id'            => isset( $logical_step['id'] ) ? $logical_step['id'] : '',
				'automation_id' => $automation_id,
				'step_id'       => isset( $logical_step['step_id'] ) ? $logical_step['step_id'] : '',
				'key'           => isset( $logical_step['key'] ) ? $logical_step['key'] : '',
				'type'          => isset( $logical_step['type'] ) ? $logical_step['type'] : '',
				'settings'      => isset( $logical_step['settings'] ) ? $logical_step['settings'] : array(),
				'next_step_id'  => isset( $logical_step['next_step_id'] ) ? $logical_step['next_step_id'] : '',
			);

			$logical_step_id                                = AutomationStepModel::get_instance()->create_or_update( $logical_step_data );
			$dup_step['node_data'][ $type ][ $value ]['id'] = $logical_step_id;

			$_step_meta       = self::get_automation_step_meta( $logical_step['old_id'], 'conditional_data' );
			$_step_meta_value = isset( $_step_meta['meta_value'] ) ? maybe_unserialize( $_step_meta['meta_value'] ) : '';

			$dup_step['node_data'][ $type ][ $value ]['popover_type']   = isset( $_step_meta_value['popover_type'] ) ? $_step_meta_value['popover_type'] : '';
			$dup_step['node_data'][ $type ][ $value ]['parent_index']   = isset( $_step_meta_value['parent_index'] ) ? $_step_meta_value['parent_index'] : '';
			$dup_step['node_data'][ $type ][ $value ]['condition_type'] = isset( $_step_meta_value['condition_type'] ) ? $_step_meta_value['condition_type'] : '';

			$step_meta_value = array(
				'popover_type'   => isset( $_step_meta_value['popover_type'] ) ? $_step_meta_value['popover_type'] : '',
				'parent_index'   => isset( $_step_meta_value['parent_index'] ) ? $_step_meta_value['parent_index'] : '',
				'condition_type' => isset( $_step_meta_value['condition_type'] ) ? $_step_meta_value['condition_type'] : '',
			);
			self::update_automation_step_meta( $logical_step_id, 'conditional_data', maybe_serialize( $step_meta_value ) );
		}
        return $dup_step;
	}

	/**
	 * Updates step data with new IDs and next step IDs based on given step and key
	 *
	 * @param array $steps         Array of steps.
	 * @param array $step_data     Array of step data.
	 * @param int   $key           Key of the step to be updated.
	 * @param array $step          Array containing information about the step to be updated.
	 * @param int   $automation_id ID of the automation.
	 *
	 * @return array Array of updated step data.
	 * @since 1.2.6
	 */
	public static function generate_individual_step_data( array $steps, array $step_data, int $key, array $step, int $automation_id ): array {
		$random           = substr( md5( mt_rand() ), 0, 5 ); //phpcs:ignore
		$next_step_random = substr( md5( mt_rand() ), 0, 5 ); //phpcs:ignore

		if ( isset( $step['step_id'] ) ) {
			$step_data[ $key ] = array(
				'automation_id' => $automation_id,
				'key'           => $step['key'],
				'type'          => $step['type'],
				'settings'      => isset( $step['settings'] ) ? $step['settings'] : array(),
				'old_id'        => $step['id'],
			);

			if ( isset( $steps[ $key + 1 ] ) ) {
				$step_data[ $key ]['next_step_id'] = ( 'logical' === $step_data[ $key ]['type'] && 'condition' === $step_data[ $key ]['key'] ) ? $next_step_random : $next_step_random;
			} else {
				$step_data[ $key ]['next_step_id'] = array();
			}

			if ( 0 === $key ) {
				$step_data[ $key ]['step_id'] = $random;
			} else {
				$step_data[ $key ]['step_id'] = ( 'logical' === $step_data[ $key - 1 ]['type'] && 'condition' === $step_data[ $key - 1 ]['key'] ) ? $step_data[ $key - 1 ]['next_step_id'] : $step_data[ $key - 1 ]['next_step_id'];
			}

			if ( 'logical' === $step['type'] && 'condition' === $step['key'] ) {
				$step_data = self::update_step_data_on_automation_duplication( $step_data, $step, $key, $automation_id );
			}
		}

		return $step_data;
	}

    /**
     * Checks if an automation is active based on its ID.
     *
     * @param int $automation_id The ID of the automation.
     *
     * @return bool True if the automation is active, false otherwise.
     * @since 1.4.5
     */
    public static function is_automation_active( $automation_id ) {
		if ( !$automation_id ) {
            return false;
		}
        global $wpdb;
        $automation_table = $wpdb->prefix . AutomationSchema::$table_name;
        $results          = $wpdb->get_row( $wpdb->prepare( "SELECT id FROM $automation_table WHERE id = %d and status = %s", $automation_id, 'active' ), ARRAY_A ); //phpcs:ignore
		if ( !empty( $results['id'] ) ) {
			return true;
		}
        return false;
    }

    /**
     * Checks if a step exists in an automation based on the automation ID and step ID.
     *
     * @param int    $automation_id The ID of the automation.
     * @param string $step_id       The ID of the step.
     *
     * @return bool True if the step exists in the automation, false otherwise.
     * @since 1.4.5
     */
    public static function step_exist_in_automation( $automation_id, $step_id ) {
        if ( !$automation_id || !$step_id ) {
            return false;
        }
        global $wpdb;
        $automation_step_table = $wpdb->prefix . AutomationStepSchema::$table_name;
        $results               = $wpdb->get_row( $wpdb->prepare( "SELECT id FROM $automation_step_table as step WHERE step.automation_id = %d and step.step_id = %s", $automation_id, $step_id ), ARRAY_A ); //phpcs:ignore
        if ( !empty( $results['id'] ) ) {
            return true;
        }
        return false;
    }

    /**
     * Checks if a step exists in an active automation based on the automation ID and step ID.
     *
     * @param int    $automation_id The ID of the automation.
     * @param string $step_id       The ID of the step.
     *
     * @return bool True if the step exists in an active automation, false otherwise.
     * @since 1.4.5
     */
    public static function step_exist_with_active_automation( $automation_id, $step_id ) {
        if ( !$automation_id || !$step_id ) {
            return false;
        }
        $automation_active = self::is_automation_active( $automation_id );
        $step_id_exist     = self::step_exist_in_automation( $automation_id, $step_id );
        if ( $step_id_exist && $automation_active ) {
            return true;
        }
        return false;
    }

	/**
	 * Get broadcast email information by step ID and contact ID.
	 *
	 * @param string $step_id    The step ID associated with the broadcast email.
	 * @param int    $contact_id The ID of the contact for whom the broadcast email is intended.
	 * @param int    $broadcast_id The ID of the broadcast email.
	 *
	 * @return array|null An associative array containing the broadcast email information, or null if not found.
	 *
	 * @since 1.6.2
	 */
	public static function get_broadcast_email_by_step_id( $step_id, $contact_id, $broadcast_id ) {
		global $wpdb;
		$table_name = $wpdb->prefix . EmailSchema::$table_name;
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table_name WHERE step_id = %s AND contact_id = %d AND id = %d ", $step_id, $contact_id, $broadcast_id ), ARRAY_A );  // phpcs:ignore
	}

	/**
	 * Check if MemberPress is active.
	 *
	 * @return bool True if MemberPress is active, false otherwise.
	 * @since 1.8.0
	 */
	public static function is_memberpress_active() {
		// Check if LearnDash version constant is defined.
		if ( defined( 'MEPR_PLUGIN_NAME' ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Retrieve formatted MemberPress membership levels.
	 *
	 * This function checks if MemberPress is active and retrieves all membership levels,
	 * formatting them into an array suitable for use in form elements like dropdowns.
	 *
	 * @return array|false An array of formatted membership levels with 'value' and 'label' keys.
	 * @since 1.8.0
	 */
	public static function get_mp_membership_levels() {
		if ( self::is_memberpress_active() ) {
			$levels           = \MeprCptModel::all( 'MeprProduct' );
			$formatted_levels = array();
			foreach ( $levels as $level ) {
				$formatted_levels[] = array(
					'value' => strval( $level->ID ),
					'label' => $level->post_title,
				);
			}

			return $formatted_levels;
		}
		return false;
    }

	/**
	 * Check if BuddyPress or BuddyBoss is active.
	 *
	 * Both BuddyPress and BuddyBoss Platform define BP_REQUIRED_PHP_VERSION and the
	 * \buddypress() function, so this single check covers both plugins.
	 *
	 * @return bool True if BuddyPress/BuddyBoss is active, false otherwise.
	 * @since 1.20.0
	 */
	public static function is_buddypress_active() {
		return defined( 'BP_REQUIRED_PHP_VERSION' ) && function_exists( '\buddypress' );
	}

	/**
	 * Retrieve the display label for the active BuddyPress/BuddyBoss plugin.
	 *
	 * BuddyBoss Platform additionally defines BP_PLATFORM_VERSION; use it to brand the
	 * integration as "BuddyBoss" and fall back to "BuddyPress" otherwise.
	 *
	 * @return string The display label, either 'BuddyBoss' or 'BuddyPress'.
	 * @since 1.20.0
	 */
	public static function get_buddypress_label() {
		return defined( 'BP_PLATFORM_VERSION' ) ? 'BuddyBoss' : 'BuddyPress';
	}

	/**
	 * Retrieve a list of BuddyPress/BuddyBoss groups for use in a select field.
	 *
	 * @return array|false An array of formatted groups with 'value' and 'label' keys, or false if inactive.
	 * @since 1.20.0
	 */
	public static function get_buddypress_groups() {
		if ( ! self::is_buddypress_active() || ! class_exists( 'BP_Groups_Group' ) ) {
			return false;
		}

		$groups = \BP_Groups_Group::get(
			array(
				'per_page' => false,
				'populate_extras' => false,
			)
		);

		$formatted_groups = array();
		if ( ! empty( $groups['groups'] ) ) {
			foreach ( $groups['groups'] as $group ) {
				$formatted_groups[] = array(
					'value' => strval( $group->id ),
					'label' => $group->name,
				);
			}
		}
		return $formatted_groups;
	}

	/**
	 * Retrieve a list of BuddyPress/BuddyBoss member types for use in a select field.
	 *
	 * @return array|false An array of formatted member types with 'value' and 'label' keys, or false if inactive.
	 * @since 1.20.0
	 */
	public static function get_buddypress_member_types() {
		if ( ! self::is_buddypress_active() || ! function_exists( 'bp_get_member_types' ) ) {
			return false;
		}

		$member_types = bp_get_member_types( array(), 'objects' );

		$formatted_types = array();
		foreach ( $member_types as $slug => $type ) {
			$formatted_types[] = array(
				'value' => strval( $slug ),
				'label' => isset( $type->labels['name'] ) ? $type->labels['name'] : $slug,
			);
		}
		return $formatted_types;
	}

	/**
	 * Check if WooCommerce is active.
	 *
	 * @return bool True if WooCommerce is active, false otherwise.
	 * @since 1.10.0
	 */
	public static function get_woocommerce_order_statuses() {
		if ( ! self::is_wc_active() ) {
			return false;
		}

		$order_statuses = wc_get_order_statuses();

		$formatted_statuses[] = array(
			'value'   => 0,
			'label'   => __( 'Select status', 'mrm' ),
		);
		foreach ( $order_statuses as $key => $value ) {
			$formatted_statuses[] = array(
				'value' => str_replace( 'wc-', '', $key ),
				'label' => $value,
			);
		}

		return $formatted_statuses;
	}

	/**
	 * Check if LifterLMS is active.
	 *
	 * @return bool True if LifterLMS is active, false otherwise.
	 * @since 1.8.0
	 */
	public static function is_lifter_lms_active() {
		// Check if LearnDash version constant is defined.
		if ( defined( 'LLMS_PLUGIN_FILE' ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Retrieve a list of LifterLMS courses for use in a select field.
	 *
	 * This method checks if LifterLMS is active, and if so, retrieves a list of published courses
	 * to be used as options in a select field. Each course is formatted as an associative array with
	 * 'value' representing the course ID and 'label' representing the course title.
	 *
	 * @return array|false An array of formatted courses or false if LifterLMS is not active.
	 * @since 1.12.0
	 */
	public static function get_lifter_lms_courses() {
		if ( self::is_lifter_lms_active() ) {
			$courses = get_posts(
				array(
					'post_type'   => 'course',
					'numberposts' => -1,
					'post_status' => 'publish',
				)
			);

			$formatted_courses = array();
			foreach ( $courses as $course ) {
				$formatted_courses[] = [
					'value'    => strval( $course->ID ),
					'label' => $course->post_title
				];
			}
        	return $formatted_courses;
		}
		return false;
	}

	/**
	 * Retrieve a list of LifterLMS memberships for use in a select field.
	 *
	 * This method checks if LifterLMS is active, and if so, retrieves a list of published memberships
	 * to be used as options in a select field. Each course is formatted as an associative array with
	 * 'value' representing the course ID and 'label' representing the course title.
	 *
	 * @return array|false An array of formatted memberships or false if LifterLMS is not active.
	 * @since 1.12.0
	 */
	public static function get_lifter_lms_memberships() {
		if ( self::is_lifter_lms_active() ) {
			$courses = get_posts(
				array(
					'post_type'   => 'llms_membership',
					'numberposts' => -1,
					'post_status' => 'publish',
				)
			);

			$formatted_courses = array();
			foreach ( $courses as $course ) {
				$formatted_courses[] = [
					'value'    => strval( $course->ID ),
					'label' => $course->post_title
				];
			}

        	return $formatted_courses;
		}
		return false;
	}




	/**
	 * Get the list of Gravity Form fields.
	 *
	 * @param int $form_id The ID of the Gravity Form.
	 * 
	 * @return array The list of Gravity Form fields.
	 * @since 1.15.1
	 */
	public static function get_gravity_form_fields($form_id){
		if (empty($form_id)) {
			return array();
		}

		$form = \GFAPI::get_form($form_id);

		if ( empty( $form ) || ! is_array( $form ) || ! isset( $form['fields'] ) ) {
			return array();
		}

		$fields = array();
		foreach ($form['fields'] as $field) {
			$fields[] = array(
				'type'  => $field->type,
				'label' => $field->label,
				'value' => $field->id
			);
		}

		return $fields;
	}

	/**
	 * Get automation trigger name by automation ID.
	 *
	 * @param int $automation_id The ID of the automation.
	 * @return string|null The trigger name if found, or null if not found.
	 */
	public static function get_automation_trigger_name($automation_id){
		global $wpdb;
		$automation_table = $wpdb->prefix . AutomationSchema::$table_name;

		$result = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT trigger_name FROM $automation_table WHERE id = %d",
				$automation_id
			)
		);

		return $result ? $result : null;
	}

	/**
	 * Get automation steps by automation ID.
	 *
	 * @param int $automation_id The ID of the automation.
	 * @return array An array of automation steps or an empty array if no steps are found.
	 */
	public static function get_automation_steps_by_id($automation_id)
	{
		if (empty($automation_id)) {
			return array();
		}

		global $wpdb;
		$automation_step_table = $wpdb->prefix . AutomationStepSchema::$table_name;

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM $automation_step_table WHERE automation_id = %d",
				$automation_id
			),
			ARRAY_A
		);

		return $results ? $results : array();
	}

	/**
	 * Check if a given email is already in the automation log.
	 *
	 * @param string $email         The email address to check.
	 * @param int    $automation_id The ID of the automation.
	 *
	 * @return bool True if the email is already in the automation log, false otherwise.
	 * @since 1.17.12
	 */
	public static function if_already_in_automation($email, $automation_id){
		global $wpdb;
		$exists = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) 
        	FROM {$wpdb->prefix}mint_automation_log
        	WHERE email = %s 
        	AND automation_id = %d",
				$email,
				$automation_id
			)
		);
		return $exists > 0;
	}

	/**
	 * Check if a contact has exited an automation
	 *
	 * @param string $email         The email address to check.
	 * @param int    $automation_id The ID of the automation.
	 *
	 * @return bool True if the contact has exited the automation (not in processing/pending), false otherwise.
	 * @since 1.17.13
	 */
	public static function if_contact_has_exited_automation($email, $automation_id){
		global $wpdb;
		$is_active = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) 
        	FROM {$wpdb->prefix}mint_automation_log
        	WHERE email = %s 
        	AND automation_id = %d
        	AND status IN ('processing', 'pending')",
				$email,
				$automation_id
			)
		);

		return $is_active == 0;
	}

	/**
	 * Stop one contact's run of an automation.
	 *
	 * A run moves forward through pending Action Scheduler jobs (Delay, Sequence and
	 * send retries), so the run is stopped by cancelling every pending job that carries
	 * its identifier. Its unfinished log rows are then marked as exited. The automation
	 * and the contact's other runs are not touched.
	 *
	 * @param int    $automation_id The automation ID.
	 * @param string $identifier    The run identifier stored on the log rows.
	 *
	 * @return array{cancelled_actions:int, exited_steps:int}
	 * @since 1.32.0
	 */
	public static function stop_automation_run( $automation_id, $identifier ) {
		global $wpdb;
		$automation_id = (int) $automation_id;
		$identifier    = (string) $identifier;
		$result        = array(
			'cancelled_actions' => 0,
			'exited_steps'      => 0,
		);

		if ( ! $automation_id || '' === $identifier ) {
			return $result;
		}

		$log_table = $wpdb->prefix . AutomationLogSchema::$table_name;
		$now       = current_time( 'mysql' );
		foreach ( self::get_run_pending_actions( $automation_id, $identifier ) as $action_id => $run ) {
			try {
				\ActionScheduler::store()->cancel_action( $action_id );
			} catch ( \Exception $e ) {
				// The job started or finished between the query and the cancel.
				continue;
			}
			++$result['cancelled_actions'];

			// The step this job would have run may have no log row yet. Record it as exited so the report shows where the run stopped.
			$email = '';
			if ( ! empty( $run['data']['user_email'] ) ) {
				$email = $run['data']['user_email'];
			} elseif ( ! empty( $run['user_email'] ) ) {
				$email = $run['user_email'];
			} elseif ( ! empty( $run['email'] ) ) {
				$email = $run['email'];
			}
			if ( ! empty( $run['step_id'] ) && $email ) {
				self::update_log(
					array(
						'automation_id' => $automation_id,
						'step_id'       => $run['step_id'],
						'email'         => $email,
						'status'        => 'exited',
						'identifier'    => $identifier,
					)
				);
				++$result['exited_steps'];
			}
		}

		$updated = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"UPDATE {$log_table}
				SET status = 'exited', updated_at = %s
				WHERE automation_id = %d
				AND identifier = %s
				AND status IN ( 'processing', 'pending', 'hold' )",
				$now,
				$automation_id,
				$identifier
			)
		);
		$result['exited_steps'] += (int) $updated;
		AutomationRuns::stop( $automation_id, $identifier, 'user' );

		return $result;
	}

	/**
	 * Resume a failed or stopped run from its first unfinished step.
	 *
	 * The run keeps its identifier. Its failed and exited log rows go back to processing
	 * and the step is queued in the background. A Delay the run was waiting on when it
	 * was stopped is not waited again.
	 *
	 * @param int    $automation_id The automation ID.
	 * @param string $identifier    The run identifier stored on the log rows.
	 *
	 * @return array|\WP_Error The queued step ID, or an error.
	 * @since 1.32.0
	 */
	public static function resume_automation_run( $automation_id, $identifier ) {
		global $wpdb;
		$automation_id = (int) $automation_id;
		$identifier    = (string) $identifier;
		$log_table     = $wpdb->prefix . AutomationLogSchema::$table_name;

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( "SELECT step_id, email, status FROM {$log_table} WHERE automation_id = %d AND identifier = %s", $automation_id, $identifier ),
			ARRAY_A
		);
		if ( empty( $rows ) ) {
			return new \WP_Error( 'run_not_found', __( 'This run was not found.', 'mrm' ) );
		}
		if ( ! empty( self::get_run_pending_actions( $automation_id, $identifier ) ) ) {
			return new \WP_Error( 'run_in_progress', __( 'This run is still in progress.', 'mrm' ) );
		}

		$statuses = array_column( $rows, 'status', 'step_id' );
		$email    = $rows[0]['email'];

		// Walk the steps in order from the trigger and stop at the first one this run did not complete.
		$step  = self::get_next_step( $automation_id );
		$guard = 0;
		while ( ! empty( $step['step_id'] ) && isset( $statuses[ $step['step_id'] ] ) && 'completed' === $statuses[ $step['step_id'] ] && $guard++ < 500 ) {
			$step = self::get_next_step( $automation_id, $step['step_id'] );
		}
		if ( empty( $step['step_id'] ) || 'trigger' === $step['step_type'] ) {
			return new \WP_Error( 'nothing_to_resume', __( 'This run has no unfinished step to resume.', 'mrm' ) );
		}

		$queued = self::queue_run_step( $step, $identifier, $email );
		if ( is_wp_error( $queued ) ) {
			return $queued;
		}
		AutomationRuns::reopen( $automation_id, $identifier );

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"UPDATE {$log_table} SET status = 'processing', updated_at = %s WHERE automation_id = %d AND identifier = %s AND status IN ( 'exited', 'fail' )",
				current_time( 'mysql' ),
				$automation_id,
				$identifier
			)
		);

		return array( 'step_id' => $step['step_id'] );
	}

	/**
	 * Start a fresh run of an automation for the contact of an earlier run.
	 *
	 * The new run starts at the first step after the trigger. It gets the contact's
	 * email and name only, because the original trigger data is not stored.
	 *
	 * @param int    $automation_id The automation ID.
	 * @param string $identifier    The identifier of the earlier run.
	 *
	 * @return array|\WP_Error The new run identifier, or an error.
	 * @since 1.32.0
	 */
	public static function restart_automation_run( $automation_id, $identifier ) {
		global $wpdb;
		$automation_id = (int) $automation_id;
		$email         = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT email FROM {$wpdb->prefix}" . AutomationLogSchema::$table_name . ' WHERE automation_id = %d AND identifier = %s LIMIT 1',
				$automation_id,
				(string) $identifier
			)
		);
		if ( empty( $email ) ) {
			return new \WP_Error( 'run_not_found', __( 'This run was not found.', 'mrm' ) );
		}

		$trigger = self::get_next_step( $automation_id );
		$step    = ! empty( $trigger['step_id'] ) ? self::get_next_step( $automation_id, $trigger['step_id'] ) : '';
		if ( empty( $step['step_id'] ) ) {
			return new \WP_Error( 'no_steps', __( 'This automation has no steps to run.', 'mrm' ) );
		}

		$new_identifier = uniqid();
		$queued         = self::queue_run_step( $step, $new_identifier, $email );
		if ( is_wp_error( $queued ) ) {
			return $queued;
		}

		// Same log rows a trigger creates when a contact enters the automation.
		self::update_automation_steps_status(
			$automation_id,
			array(
				'status'     => 'processing',
				'email'      => $email,
				'identifier' => $new_identifier,
			)
		);
		self::update_log(
			array(
				'automation_id' => $automation_id,
				'step_id'       => $trigger['step_id'],
				'status'        => 'completed',
				'email'         => $email,
				'identifier'    => $new_identifier,
			)
		);
		AutomationRuns::enter( $automation_id, $new_identifier, $email );

		return array( 'identifier' => $new_identifier );
	}

	/**
	 * Start a test run of an automation for one recipient.
	 *
	 * The run starts at the first step after the trigger and works on draft and paused
	 * automations too. An email that is not a contact yet becomes a subscribed contact.
	 * Test runs are not logged, so they stay out of the report and stats.
	 *
	 * @param int    $automation_id The automation ID.
	 * @param string $email         The recipient email.
	 * @param bool   $skip_delays   Run Delay steps without waiting.
	 *
	 * @return array|\WP_Error The test run identifier, or an error.
	 * @since 1.32.0
	 */
	public static function start_test_run( $automation_id, $email, $skip_delays ) {
		$automation_id = (int) $automation_id;
		$email         = sanitize_email( $email );
		if ( ! is_email( $email ) ) {
			return new \WP_Error( 'invalid_email', __( 'Enter a valid email address.', 'mrm' ) );
		}

		$trigger = self::get_next_step( $automation_id );
		$step    = ! empty( $trigger['step_id'] ) ? self::get_next_step( $automation_id, $trigger['step_id'] ) : '';
		if ( empty( $step['step_id'] ) ) {
			return new \WP_Error( 'no_steps', __( 'Add a trigger and at least one step before testing.', 'mrm' ) );
		}

		if ( ! ContactModel::is_contact_exist( $email ) ) {
			$contact_id = ContactModel::insert( new \Mint\MRM\DataStores\ContactData( $email, array( 'status' => 'subscribed' ) ) );
			if ( ! $contact_id ) {
				return new \WP_Error( 'contact_not_created', __( 'Could not create a contact for this email.', 'mrm' ) );
			}
		}

		$identifier = 'test_' . uniqid();
		$queued     = self::queue_run_step(
			$step,
			$identifier,
			$email,
			array( 'mint_test_run' => array( 'skip_delays' => (bool) $skip_delays ) ),
			false
		);
		if ( is_wp_error( $queued ) ) {
			return $queued;
		}

		return array( 'identifier' => $identifier );
	}

	/**
	 * Whether a run identifier belongs to a test run.
	 *
	 * @param string $identifier The run identifier.
	 *
	 * @return bool
	 * @since 1.32.0
	 */
	public static function is_test_run( $identifier ) {
		return 0 === strpos( (string) $identifier, 'test_' );
	}

	/**
	 * Queue one step of a run in the background, with the contact's basic details as trigger data.
	 *
	 * @param array  $step           Step from get_next_step().
	 * @param string $identifier     The run identifier.
	 * @param string $email          The contact email.
	 * @param array  $extra_data     More trigger data for the run.
	 * @param bool   $require_active Refuse when the automation is not active.
	 *
	 * @return true|\WP_Error
	 * @since 1.32.0
	 */
	private static function queue_run_step( $step, $identifier, $email, $extra_data = array(), $require_active = true ) {
		if ( $require_active && ! self::step_exist_with_active_automation( $step['automation_id'], $step['step_id'] ) ) {
			return new \WP_Error( 'automation_inactive', __( 'Activate the automation first.', 'mrm' ) );
		}

		$contact            = ContactModel::get_contact_by_email( $email );
		$step['identifier'] = $identifier;
		$step['data']       = array_merge(
			array(
				'user_email' => $email,
				'first_name' => isset( $contact['first_name'] ) ? $contact['first_name'] : '',
				'last_name'  => isset( $contact['last_name'] ) ? $contact['last_name'] : '',
			),
			$extra_data
		);
		as_enqueue_async_action( MINT_PROCESS_AUTOMATION, array( $step ), MINT_AUTOMATION_GROUP );

		return true;
	}

	/**
	 * Get the pending Action Scheduler jobs of one automation run.
	 *
	 * A run waiting in a Delay step has only completed log rows, so these jobs are
	 * the only sign that it is still in progress.
	 *
	 * @param int    $automation_id The automation ID.
	 * @param string $identifier    The run identifier stored on the log rows.
	 *
	 * @return array Step payloads keyed by action ID.
	 * @since 1.32.0
	 */
	public static function get_run_pending_actions( $automation_id, $identifier ) {
		global $wpdb;
		$automation_id = (int) $automation_id;
		$identifier    = (string) $identifier;
		if ( ! $automation_id || '' === $identifier ) {
			return array();
		}

		$like = '%' . $wpdb->esc_like( $identifier ) . '%';

		// Short args are stored in `args`, longer ones in `extended_args`.
		$actions = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT a.action_id, a.args, a.extended_args
				FROM {$wpdb->prefix}actionscheduler_actions a
				INNER JOIN {$wpdb->prefix}actionscheduler_groups g ON g.group_id = a.group_id
				WHERE a.status = 'pending'
				AND g.slug IN ( %s, %s )
				AND ( a.args LIKE %s OR a.extended_args LIKE %s )",
				MINT_AUTOMATION_GROUP,
				'mailmint',
				$like,
				$like
			),
			ARRAY_A
		);

		$runs = array();
		foreach ( (array) $actions as $action ) {
			$args = json_decode( ! empty( $action['extended_args'] ) ? $action['extended_args'] : $action['args'], true );
			$run  = self::find_run_payload( $args, $automation_id, $identifier );
			if ( null !== $run ) {
				$runs[ (int) $action['action_id'] ] = $run;
			}
		}
		return $runs;
	}

	/**
	 * Find the step payload of one automation run inside Action Scheduler job args.
	 *
	 * Delay and Sequence jobs keep the payload at the top level, send retries keep it under `log`.
	 *
	 * @param mixed  $value         Decoded job args.
	 * @param int    $automation_id The automation ID.
	 * @param string $identifier    The run identifier.
	 *
	 * @return array|null The payload, or null when the job belongs to another run.
	 * @since 1.32.0
	 */
	private static function find_run_payload( $value, $automation_id, $identifier ) {
		if ( ! is_array( $value ) ) {
			return null;
		}
		if ( isset( $value['identifier'], $value['automation_id'] ) && (string) $value['identifier'] === $identifier && (int) $value['automation_id'] === $automation_id ) {
			return $value;
		}
		foreach ( $value as $child ) {
			$found = self::find_run_payload( $child, $automation_id, $identifier );
			if ( null !== $found ) {
				return $found;
			}
		}
		return null;
	}

	/**
	 * Check if WooCommerce Subscription is active.
	 *
	 * @return bool True if WooCommerce Subscription is active, false otherwise.
	 * @since 1.22.0
	 */
	public static function is_woocommerce_subscription_active() {
		if ( class_exists( 'WC_Subscriptions' ) && function_exists( 'wcs_get_subscription_statuses' ) ) {
			return true;
		}
		$active_plugins = (array) get_option( 'active_plugins', array() );
		return in_array( 'woocommerce-subscriptions/woocommerce-subscriptions.php', $active_plugins, true ) || array_key_exists( 'woocommerce-subscriptions/woocommerce-subscriptions.php', $active_plugins );
	}

	/**
	 * Check if WooCommerce Membership is active.
	 *
	 * @return bool True if WooCommerce Membership is active, false otherwise.
	 * @since 1.22.0
	 */
	public static function is_woocommerce_membership_active() {
		$active_plugins = (array) get_option( 'active_plugins', array() );
		return in_array( 'woocommerce-memberships/woocommerce-memberships.php', $active_plugins, true ) || array_key_exists( 'woocommerce-memberships/woocommerce-memberships.php', $active_plugins );
	}

	/**
	 * Check if WooCommerce Wishlist is active.
	 *
	 * @return bool True if WooCommerce Wishlist is active, false otherwise.
	 * @since 1.22.0
	 */
	public static function is_woocommerce_wishlist_active() {
		if ( class_exists( 'WC_Wishlists_Plugin' ) ) {
			return true;
		}

		$active_plugins = (array) get_option( 'active_plugins', array() );
		return in_array( 'woocommerce-wishlists/woocommerce-wishlists.php', $active_plugins, true ) || array_key_exists( 'woocommerce-wishlists/woocommerce-wishlists.php', $active_plugins );
	}

	/**
	 * Check if Bricks is active.
	 *
	 * @return bool True if Bricks is active, false otherwise.
	 * @since 1.22.0
	 */
	public static function is_bricks_active() {
        return wp_get_theme()->get_template() === 'bricks';
    }

	/**
	 * Check if the RexTheme theme is active.
	 *
	 * Gates private, theme-holder-only features (e.g. the EDD Upgrade Plan
	 * email block). Uses get_template() so RexTheme child themes also qualify.
	 *
	 * @return bool True if RexTheme (or a RexTheme child theme) is active.
	 * @since 1.22.0
	 */
	public static function is_rextheme_active() {
        return wp_get_theme()->get_template() === 'rextheme';
    }

	/**
	 * Check if Bricksforge is active.
	 *
	 * Bricksforge adds its own "Pro Forms" on top of the Bricks builder and defines
	 * the BRICKSFORGE_VERSION constant on load.
	 *
	 * @return bool True if Bricksforge is active, false otherwise.
	 * @since 1.22.0
	 */
	public static function is_bricksforge_active() {
		return defined( 'BRICKSFORGE_VERSION' );
	}

	/**
	 * Check if WPForms is active.
	 * 
	 * @return bool
	 * @since 1.22.0
	 */
	public static function is_wp_form_active() {
        if ( defined( 'WPFORMS_VERSION' ) ) {
            return true;
        }

		$active_plugins = (array) get_option( 'active_plugins', array() );
        return in_array( 'wpforms-lite/wpforms.php', $active_plugins, true ) || array_key_exists( 'wpforms-lite/wpforms.php', $active_plugins );
	}

	/**
	 * Check if Elementor Pro is active.
	 *
	 * @return bool
	 * @since 1.22.0
	 */
	public static function is_elementor_pro_active() {
		return class_exists( '\ElementorPro\Plugin' );
	}
}


