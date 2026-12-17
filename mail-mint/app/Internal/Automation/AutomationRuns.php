<?php
/**
 * The record of automation runs.
 *
 * @package MintMail\App\Internal\Automation
 */

namespace MintMail\App\Internal\Automation;

use Mint\MRM\DataBase\Tables\AutomationLogSchema;
use Mint\MRM\DataBase\Tables\AutomationRunsSchema;
use Mint\MRM\DataBase\Tables\AutomationSchema;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL

/**
 * One row per contact per automation run: active, completed, stopped or failed (spec 0011).
 *
 * This class is the only writer of the runs table. Every change is conditional on the status the
 * run has, so a late job cannot reopen a run that has ended.
 *
 * @since 1.33.0
 */
class AutomationRuns {

	const SWEEP_HOOK   = 'mint_automation_runs_sweep';
	const FILL_HOOK    = 'mint_automation_runs_fill';
	const FILL_OPTION  = 'mint_automation_runs_fill';
	const NAMES_OPTION = 'mint_automation_names';

	/**
	 * Log rows one fill batch reads, and active runs one sweep batch reads.
	 *
	 * @var int
	 */
	public static $batch = 1000;

	/**
	 * Whether the runs table exists, asked once per request.
	 *
	 * @var bool|null
	 */
	private static $exists = null;

	/**
	 * Register the hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'action_scheduler_after_execute', array( __CLASS__, 'after_job' ), 10, 2 );
		add_action( 'init', array( __CLASS__, 'schedule' ), 20 );
		add_action( self::SWEEP_HOOK, array( __CLASS__, 'sweep' ) );
		add_action( self::FILL_HOOK, array( __CLASS__, 'fill' ) );
		add_action( 'mailmint_contact_email_changed', array( __CLASS__, 'move_email' ), 10, 3 );
	}

	/**
	 * The table with its prefix.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;

		return $wpdb->prefix . AutomationRunsSchema::$table_name;
	}

	/**
	 * Whether the runs table is there to write to.
	 *
	 * @return bool
	 */
	public static function exists() {
		global $wpdb;

		if ( null === self::$exists ) {
			self::$exists = self::table() === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( self::table() ) ) );
		}

		return self::$exists;
	}

	/**
	 * Forget whether the table exists, for a request that creates or drops it.
	 *
	 * @return void
	 */
	public static function forget_table() {
		self::$exists = null;
	}

	/**
	 * A contact entered an automation.
	 *
	 * @param int    $automation_id Automation id.
	 * @param string $identifier Run id.
	 * @param string $email Contact email.
	 * @return void
	 */
	public static function enter( $automation_id, $identifier, $email ) {
		global $wpdb;

		$email = strtolower( trim( (string) $email ) );
		if ( '' === $email || '' === (string) $identifier || ! $automation_id || HelperFunctions::is_test_run( $identifier ) || ! self::exists() ) {
			return;
		}

		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . self::table() . " (automation_id, identifier, email, status, entered_at) VALUES (%d, %s, %s, 'active', %s)", $automation_id, $identifier, $email, current_time( 'mysql' ) ) );
	}

	/**
	 * A run reached the end of its path: completed, or failed when any step of it failed.
	 *
	 * @param int    $automation_id Automation id.
	 * @param string $identifier Run id.
	 * @return void
	 */
	public static function end( $automation_id, $identifier ) {
		global $wpdb;

		if ( ! self::exists() ) {
			return;
		}
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET status = IF( step_failed = 1, 'failed', 'completed' ), ended_at = %s WHERE automation_id = %d AND identifier = %s AND status = 'active'", current_time( 'mysql' ), $automation_id, $identifier ) );
	}

	/**
	 * End the run when a step that just ran was the last of its path.
	 *
	 * The path is over when the step has no next step and no job of the run is waiting (a sequence
	 * email or a send retry can outlive the last step).
	 *
	 * @param int    $automation_id Automation id.
	 * @param string $identifier Run id.
	 * @param string $step_id The step that just ran.
	 * @return void
	 */
	public static function settle( $automation_id, $identifier, $step_id ) {
		if ( ! $automation_id || '' === (string) $identifier || '' === (string) $step_id || HelperFunctions::is_test_run( $identifier ) || ! self::exists() ) {
			return;
		}

		$next = HelperFunctions::get_next_step( $automation_id, $step_id );
		if ( ! empty( $next['step_id'] ) || HelperFunctions::get_run_pending_actions( $automation_id, $identifier ) ) {
			return;
		}

		self::end( $automation_id, $identifier );
	}

	/**
	 * Settle the run after one of its background jobs (a delayed step, a sequence email, a send retry).
	 *
	 * @param int    $action_id Action Scheduler action id.
	 * @param object $action The action, when Action Scheduler passes it.
	 * @return void
	 */
	public static function after_job( $action_id, $action = null ) {
		if ( ! is_object( $action ) || ! in_array( $action->get_group(), array( MINT_AUTOMATION_GROUP, 'mailmint' ), true ) ) {
			return;
		}

		$run = self::payload( $action->get_args() );
		if ( $run && ! empty( $run['step_id'] ) ) {
			self::settle( $run['automation_id'], $run['identifier'], $run['step_id'] );
		}
	}

	/**
	 * The step payload inside a job's arguments: top level, under `log`, or deeper.
	 *
	 * @param mixed $value Job arguments.
	 * @return array|null
	 */
	private static function payload( $value ) {
		if ( ! is_array( $value ) ) {
			return null;
		}
		if ( isset( $value['identifier'], $value['automation_id'] ) ) {
			return $value;
		}
		foreach ( $value as $child ) {
			$found = self::payload( $child );
			if ( $found ) {
				return $found;
			}
		}

		return null;
	}

	/**
	 * A step wrote its log: a failure is remembered, and a run the sweep stopped is running after all.
	 *
	 * @param array $log The log payload.
	 * @return void
	 */
	public static function step_logged( array $log ) {
		global $wpdb;

		if ( empty( $log['identifier'] ) || ! self::exists() || 'exited' === $log['status'] ) {
			return;
		}

		if ( 'fail' === $log['status'] ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET step_failed = 1, status = IF( status = 'completed', 'failed', status ) WHERE automation_id = %d AND identifier = %s", $log['automation_id'], $log['identifier'] ) );
			return;
		}

		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET status = 'active', stopped_by = '', ended_at = NULL WHERE automation_id = %d AND identifier = %s AND status = 'stopped' AND stopped_by = 'sweep'", $log['automation_id'], $log['identifier'] ) );
	}

	/**
	 * Stop one running or failed run.
	 *
	 * @param int    $automation_id Automation id.
	 * @param string $identifier Run id.
	 * @param string $by `user` or `step`.
	 * @return void
	 */
	public static function stop( $automation_id, $identifier, $by = 'user' ) {
		global $wpdb;

		if ( ! self::exists() ) {
			return;
		}
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET status = 'stopped', stopped_by = %s, ended_at = %s WHERE automation_id = %d AND identifier = %s AND status = 'active'", $by, current_time( 'mysql' ), $automation_id, $identifier ) );
	}

	/**
	 * A stopped or failed run was resumed.
	 *
	 * @param int    $automation_id Automation id.
	 * @param string $identifier Run id.
	 * @return void
	 */
	public static function reopen( $automation_id, $identifier ) {
		global $wpdb;

		if ( ! self::exists() ) {
			return;
		}
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET status = 'active', stopped_by = '', step_failed = 0, ended_at = NULL WHERE automation_id = %d AND identifier = %s AND status IN ( 'stopped', 'failed' )", $automation_id, $identifier ) );
	}

	/**
	 * Before an automation is deleted: keep its name for saved segments and stop its waiting runs.
	 * The runs themselves stay.
	 *
	 * @param int $automation_id Automation id.
	 * @return void
	 */
	public static function forget_automation( $automation_id ) {
		global $wpdb;

		$name = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT name FROM ' . $wpdb->prefix . AutomationSchema::$table_name . ' WHERE id = %d', $automation_id ) );
		if ( '' !== $name ) {
			$names                   = self::names();
			$names[ $automation_id ] = $name;
			update_option( self::NAMES_OPTION, $names, false );
		}

		if ( self::exists() ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET status = 'stopped', stopped_by = 'user', ended_at = %s WHERE automation_id = %d AND status = 'active'", current_time( 'mysql' ), $automation_id ) );
		}
	}

	/**
	 * Names of deleted automations, by id.
	 *
	 * @return array
	 */
	public static function names() {
		$names = get_option( self::NAMES_OPTION, array() );

		return is_array( $names ) ? $names : array();
	}

	/**
	 * Delete a contact's runs.
	 *
	 * @param string $email Email.
	 * @return int Rows removed.
	 */
	public static function forget_email( $email ) {
		global $wpdb;

		$email = strtolower( trim( (string) $email ) );

		return '' !== $email && self::exists() ? (int) $wpdb->delete( self::table(), array( 'email' => $email ) ) : 0;
	}

	/**
	 * A contact's runs follow their new address.
	 *
	 * @param int    $contact_id Contact id.
	 * @param string $old_email Address before.
	 * @param string $new_email Address now.
	 * @return void
	 */
	public static function move_email( $contact_id, $old_email, $new_email ) {
		global $wpdb;

		$old = strtolower( trim( (string) $old_email ) );
		$new = strtolower( trim( (string) $new_email ) );
		if ( '' !== $old && '' !== $new && self::exists() ) {
			$wpdb->update( self::table(), array( 'email' => $new ), array( 'email' => $old ) );
		}
	}

	/**
	 * Keep the daily sweep scheduled, and the fill of past runs going until it is done.
	 *
	 * @return void
	 */
	public static function schedule() {
		if ( ! function_exists( 'as_next_scheduled_action' ) || ! self::exists() ) {
			return;
		}
		if ( 'done' !== self::fill_state()['status'] && false === as_next_scheduled_action( self::FILL_HOOK ) ) {
			as_enqueue_async_action( self::FILL_HOOK, array(), 'mailmint' );
		}
		if ( false === as_next_scheduled_action( self::SWEEP_HOOK ) ) {
			as_schedule_recurring_action( time() + DAY_IN_SECONDS, DAY_IN_SECONDS, self::SWEEP_HOOK, array(), 'mailmint' );
		}
	}

	/**
	 * Where the fill of past runs stands.
	 *
	 * @return array `status` (`running` or `done`) and `last_id`, the last log row read.
	 */
	public static function fill_state() {
		$state = get_option( self::FILL_OPTION, array() );

		return array(
			'status'  => isset( $state['status'] ) ? $state['status'] : 'running',
			'last_id' => isset( $state['last_id'] ) ? (int) $state['last_id'] : 0,
		);
	}

	/**
	 * The run ids that have a job waiting.
	 *
	 * @return array Run id => true.
	 */
	private static function waiting() {
		global $wpdb;

		$actions = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.args, a.extended_args FROM {$wpdb->prefix}actionscheduler_actions a
				INNER JOIN {$wpdb->prefix}actionscheduler_groups g ON g.group_id = a.group_id
				WHERE a.status IN ( 'pending', 'in-progress' ) AND g.slug IN ( %s, %s )",
				MINT_AUTOMATION_GROUP,
				'mailmint'
			),
			ARRAY_A
		);

		$waiting = array();
		foreach ( (array) $actions as $action ) {
			$run = self::payload( json_decode( ! empty( $action['extended_args'] ) ? $action['extended_args'] : $action['args'], true ) );
			if ( $run ) {
				$waiting[ (string) $run['identifier'] ] = true;
			}
		}

		return $waiting;
	}

	/**
	 * One batch of the fill: build runs from the log, oldest rows first, then queue the next batch.
	 * A run already recorded is left as it is, so running twice is safe.
	 *
	 * @return void
	 */
	public static function fill() {
		global $wpdb;

		$state = self::fill_state();
		if ( 'done' === $state['status'] || ! self::exists() ) {
			return;
		}

		$log  = $wpdb->prefix . AutomationLogSchema::$table_name;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, email, identifier FROM {$log} WHERE id > %d ORDER BY id LIMIT %d", $state['last_id'], self::$batch ), ARRAY_A );
		if ( ! $rows ) {
			update_option(
				self::FILL_OPTION,
				array(
					'status'  => 'done',
					'last_id' => $state['last_id'],
				),
				false
			);
			return;
		}

		$emails      = array_values( array_unique( array_filter( array_column( $rows, 'email' ) ) ) );
		$identifiers = array_values( array_unique( array_filter( array_column( $rows, 'identifier' ) ) ) );
		if ( $emails && $identifiers ) {
			$in_emails = implode( ',', array_fill( 0, count( $emails ), '%s' ) );
			$in_runs   = implode( ',', array_fill( 0, count( $identifiers ), '%s' ) );
			// All the rows of each run in the batch, found by email so the index is used.
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders -- the placeholders are built above.
			$runs    = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT automation_id, identifier, email, MIN(created_at) AS entered_at, MAX(updated_at) AS ended_at, MAX(status = 'exited') AS exited, MAX(status = 'fail') AS failed
					FROM {$log} WHERE email IN ( {$in_emails} ) AND identifier IN ( {$in_runs} ) GROUP BY automation_id, identifier, email",
					array_merge( $emails, $identifiers )
				),
				ARRAY_A
			);
			$waiting = self::waiting();
			foreach ( $runs as $run ) {
				self::fill_run( $run, isset( $waiting[ $run['identifier'] ] ) );
			}
		}

		update_option(
			self::FILL_OPTION,
			array(
				'status'  => 'running',
				'last_id' => (int) end( $rows )['id'],
			),
			false
		);
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::FILL_HOOK, array(), 'mailmint' );
		}
	}

	/**
	 * Record one past run.
	 *
	 * @param array $run The run's log rows, summed up.
	 * @param bool  $waiting Whether a job of it is waiting.
	 * @return void
	 */
	private static function fill_run( array $run, $waiting ) {
		global $wpdb;

		$email = strtolower( trim( (string) $run['email'] ) );
		// The old log cut emails at 50 characters: take the contact only when exactly one starts that way.
		if ( 50 === strlen( $email ) ) {
			$matches = $wpdb->get_col( $wpdb->prepare( "SELECT email FROM {$wpdb->prefix}mint_contacts WHERE email LIKE %s LIMIT 2", $wpdb->esc_like( $email ) . '%' ) );
			$email   = 1 === count( $matches ) ? strtolower( $matches[0] ) : '';
		}
		if ( '' === $email ) {
			return;
		}

		$status = 'completed';
		if ( $waiting ) {
			$status = 'active';
		} elseif ( $run['exited'] ) {
			$status = 'stopped';
		} elseif ( $run['failed'] ) {
			$status = 'failed';
		}
		$entered = $run['entered_at'] ? $run['entered_at'] : current_time( 'mysql' );

		$wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO ' . self::table() . ' (automation_id, identifier, email, status, step_failed, stopped_by, entered_at, ended_at) VALUES (%d, %s, %s, %s, %d, %s, %s, NULLIF(%s, \'\'))',
				$run['automation_id'],
				$run['identifier'],
				$email,
				$status,
				$run['failed'],
				'stopped' === $status ? 'user' : '',
				$entered,
				'active' === $status ? '' : ( $run['ended_at'] ? $run['ended_at'] : $entered )
			)
		);
	}

	/**
	 * The daily safety net: a run with nothing waiting and no change for a day is not running any more.
	 *
	 * Runs of paused automations and of contacts still waiting to confirm their email are left alone.
	 *
	 * @return void
	 */
	public static function sweep() {
		global $wpdb;

		if ( ! self::exists() ) {
			return;
		}

		$table       = self::table();
		$log         = $wpdb->prefix . AutomationLogSchema::$table_name;
		$automations = $wpdb->prefix . AutomationSchema::$table_name;
		$cutoff      = wp_date( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		$waiting     = self::waiting();
		$last        = 0;
		$more        = false;

		do {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT r.id, r.identifier, r.email FROM {$table} AS r INNER JOIN {$automations} AS a ON a.id = r.automation_id AND a.status = 'active'
					WHERE r.id > %d AND r.status = 'active' AND r.entered_at < %s
					AND NOT EXISTS ( SELECT 1 FROM {$wpdb->prefix}mint_contacts AS c WHERE c.email = r.email AND c.status = 'pending' )
					ORDER BY r.id LIMIT %d",
					$last,
					$cutoff,
					self::$batch
				),
				ARRAY_A
			);
			if ( ! $rows ) {
				return;
			}
			$last = (int) end( $rows )['id'];
			$more = count( $rows ) === self::$batch;

			$idle = array();
			foreach ( $rows as $row ) {
				if ( ! isset( $waiting[ $row['identifier'] ] ) ) {
					$idle[] = $row;
				}
			}
			if ( ! $idle ) {
				continue;
			}

			// Runs whose log changed within the day are still moving.
			$emails  = array_values( array_unique( array_column( $idle, 'email' ) ) );
			$fresh   = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT identifier FROM {$log} WHERE email IN ( " . implode( ',', array_fill( 0, count( $emails ), '%s' ) ) . ' ) AND updated_at >= %s', array_merge( $emails, array( $cutoff ) ) ) );
			$fresh   = array_flip( $fresh );
			$stopped = array();
			foreach ( $idle as $row ) {
				if ( ! isset( $fresh[ $row['identifier'] ] ) ) {
					$stopped[] = (int) $row['id'];
				}
			}
			if ( $stopped ) {
				$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'stopped', stopped_by = 'sweep', ended_at = %s WHERE status = 'active' AND id IN ( " . implode( ',', $stopped ) . ' )', current_time( 'mysql' ) ) );
			}
		} while ( $more );
	}
}
