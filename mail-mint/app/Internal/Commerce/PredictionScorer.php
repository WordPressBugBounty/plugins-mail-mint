<?php
/**
 * The nightly prediction job (spec 0018).
 *
 * @package /app/Internal/Commerce
 */

namespace Mint\MRM\Internal\Commerce;

use Mint\MRM\DataBase\Tables\PredictionsSchema;
use Mint\MRM\DataBase\Tables\WCCustomerSchema;
use Mint\MRM\Internal\Admin\Segmentation\SegmentFilterService;

/**
 * Gives each customer an expected next order date, a churn risk and an estimated 12 month value from
 * simple rules over the order totals. A customer with 2 or more orders is judged by their own gap
 * between orders, and a one order customer by the store's median gap. All of it is an estimate.
 *
 * @since 1.33.0
 */
class PredictionScorer {

	const HOOK       = 'mailmint_prediction_score';
	const NOW_HOOK   = 'mailmint_prediction_score_now';
	const LAST_RUN   = 'mailmint_prediction_last_run';
	const MEDIAN_GAP = 'mailmint_prediction_median_gap';

	/**
	 * The fewest customers with 2 or more orders a store needs before one order customers are predicted.
	 *
	 * @var int
	 */
	const MIN_REPEAT_BUYERS = 10;

	/**
	 * Register the hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'schedule' ), 20 );
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( self::NOW_HOOK, array( __CLASS__, 'run' ) );
	}

	/**
	 * Whether the store has enough repeat buyers for one order customers to be predicted. False before
	 * the first run and while the store is below the minimum.
	 *
	 * @return bool
	 */
	public static function store_ready() {
		return '' !== (string) get_option( self::MEDIAN_GAP, '' );
	}

	/**
	 * Whether a run has finished but the store is still below the minimum of repeat buyers.
	 *
	 * @return bool
	 */
	public static function store_too_small() {
		return (bool) get_option( self::LAST_RUN ) && ! self::store_ready();
	}

	/**
	 * The prediction of one email, for the contact profile. All of it is an estimate.
	 *
	 * @param string $email Contact email.
	 * @return array|null The values, `not_enough_data` for a customer with an order but no prediction, or null for a contact with no order.
	 */
	public static function for_email( $email ) {
		global $wpdb;

		if ( ! get_option( self::LAST_RUN ) || '' === (string) $email ) {
			return null;
		}

		$table = $wpdb->prefix . PredictionsSchema::$table_name;
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT expected_next_date, churn_risk, est_value, basis FROM {$table} WHERE email_address = %s", $email ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( $row ) {
			$labels = SegmentFilterService::churnRiskLabels();
			$value  = (float) $row['est_value'];

			return array(
				'expected_next'      => mysql2date( get_option( 'date_format' ), $row['expected_next_date'] ),
				'churn_risk'         => $row['churn_risk'],
				'churn_label'        => isset( $labels[ $row['churn_risk'] ] ) ? $labels[ $row['churn_risk'] ] : $row['churn_risk'],
				'est_value'          => $value,
				// Plain text, with the store's currency and decimals.
				'est_value_formatted' => function_exists( 'wc_price' ) ? html_entity_decode( wp_strip_all_tags( wc_price( $value ) ) ) : number_format_i18n( $value, 2 ),
				'basis'              => $row['basis'],
			);
		}

		$customers = $wpdb->prefix . WCCustomerSchema::$table_name;
		$ordered   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$customers} WHERE email_address = %s AND total_order_count >= 1", $email ) ); // phpcs:ignore WordPress.DB.PreparedSQL

		return $ordered ? array( 'not_enough_data' => true ) : null;
	}

	/**
	 * Keep the 03:30 run scheduled, and queue the first run at once.
	 *
	 * @return void
	 */
	public static function schedule() {
		if ( ! function_exists( 'as_next_scheduled_action' ) ) {
			return;
		}

		if ( false === as_next_scheduled_action( self::HOOK ) ) {
			$first = new \DateTime( 'today 03:30', wp_timezone() );
			if ( $first->getTimestamp() <= time() ) {
				$first->modify( '+1 day' );
			}
			as_schedule_recurring_action( $first->getTimestamp(), DAY_IN_SECONDS, self::HOOK, array(), 'mailmint' );
		}

		if ( ! get_option( self::LAST_RUN ) && SegmentFilterService::predictionFiltersAvailable() ) {
			self::queue( time() );
		}
	}

	/**
	 * Queue one extra run, unless one is already waiting. The one running now does not count.
	 *
	 * @param int $time When to run.
	 * @return void
	 */
	private static function queue( $time ) {
		$waiting = as_get_scheduled_actions(
			array(
				'hook'     => self::NOW_HOOK,
				'status'   => 'pending',
				'per_page' => 1,
			),
			'ids'
		);
		if ( ! $waiting ) {
			as_schedule_single_action( $time, self::NOW_HOOK, array(), 'mailmint' );
		}
	}

	/**
	 * Predict every customer. A failed run leaves the previous rows and tries again in an hour.
	 *
	 * @return void
	 */
	public static function run() {
		if ( ! SegmentFilterService::predictionFiltersAvailable() ) {
			return;
		}

		// Not `is_complete()`: the totals are still being rewritten then.
		if ( ! OrderIndexBuilder::is_ready() || ! self::score() ) {
			self::queue( time() + HOUR_IN_SECONDS );
		}
	}

	/**
	 * One row per customer email: every column comes from the row with the largest order count, so the
	 * count and the total always belong together. shortcut: two rows with the same count take the later
	 * last date, the earlier first date and the larger total, when an old duplicate needs one.
	 *
	 * @return string SQL of a derived table of `email`, `orders`, `first_d`, `last_d` and `total`.
	 */
	private static function source_sql() {
		global $wpdb;

		$customers = $wpdb->prefix . WCCustomerSchema::$table_name;

		return "SELECT c.email_address AS email, c.total_order_count AS orders, MIN( DATE( c.f_order_date ) ) AS first_d, MAX( DATE( c.l_order_date ) ) AS last_d, MAX( COALESCE( c.total_order_value, 0 ) ) AS total
			FROM {$customers} AS c
			INNER JOIN ( SELECT email_address, MAX( total_order_count ) AS most FROM {$customers} WHERE total_order_count >= 1 AND email_address <> '' AND CHAR_LENGTH( email_address ) <= 190 GROUP BY email_address ) AS m ON m.email_address = c.email_address AND m.most = c.total_order_count
			WHERE c.l_order_date IS NOT NULL AND ( c.total_order_count < 2 OR c.f_order_date IS NOT NULL )
			GROUP BY c.email_address, c.total_order_count";
	}

	/**
	 * A customer's own gap in days: first to last order divided by the orders less one, rounded once.
	 *
	 * @return string SQL over a source row `s`.
	 */
	private static function own_gap_sql() {
		return 'ROUND( GREATEST( 1, DATEDIFF( s.last_d, s.first_d ) / ( s.orders - 1 ) ), 2 )';
	}

	/**
	 * Work out the store median gap, or clear it when too few customers have 2 or more orders.
	 *
	 * @return string|false|null The median (2 decimals), empty when the store has too few repeat buyers, or false when a query failed.
	 */
	private static function median_gap() {
		global $wpdb;

		$source = self::source_sql();
		$gap    = self::own_gap_sql();

		// phpcs:disable WordPress.DB.PreparedSQL -- table names come from the prefix, the rest is fixed text and integers.
		$wpdb->last_error = '';
		$count            = (int) $wpdb->get_var( "SELECT COUNT(*) FROM ( {$source} ) AS s WHERE s.orders >= 2" );
		if ( '' !== $wpdb->last_error ) {
			return false;
		}
		if ( $count < self::MIN_REPEAT_BUYERS ) {
			return '';
		}

		$low  = (int) floor( ( $count - 1 ) / 2 );
		$high = (int) ceil( ( $count - 1 ) / 2 );
		// No window functions (MySQL 5.7): the middle one or two values, in order.
		$middle = $wpdb->get_col( "SELECT g.gap FROM ( SELECT {$gap} AS gap FROM ( {$source} ) AS s WHERE s.orders >= 2 ) AS g ORDER BY g.gap LIMIT {$low}, " . ( $high - $low + 1 ) );
		if ( '' !== $wpdb->last_error || ! $middle ) {
			return false;
		}

		// The average of the two middle values, exact in SQL and rounded half up to 2 places.
		$median = $wpdb->get_var( $wpdb->prepare( 'SELECT ROUND( ( CAST( %s AS DECIMAL(8,2) ) + CAST( %s AS DECIMAL(8,2) ) ) / 2, 2 )', $middle[0], end( $middle ) ) );
		// phpcs:enable WordPress.DB.PreparedSQL

		return null === $median ? false : (string) max( 1, (float) $median );
	}

	/**
	 * Write the rows of all customers who qualify, and remove everybody else's.
	 *
	 * @return bool False when a query failed.
	 */
	public static function score() {
		global $wpdb;

		$table  = $wpdb->prefix . PredictionsSchema::$table_name;
		$now    = current_time( 'mysql', true );
		$today  = current_time( 'Y-m-d' );
		$median = self::median_gap();
		if ( false === $median ) {
			return self::fail();
		}

		$source = self::source_sql();
		$own    = self::own_gap_sql();
		// A one order customer takes the store median. Without one they are left out.
		$bound = '' === $median ? '0' : '1';
		$gap   = $wpdb->prepare( "CASE WHEN s.orders >= 2 THEN {$own} ELSE CAST( %s AS DECIMAL(8,2) ) END", '' === $median ? '1' : $median ); // phpcs:ignore WordPress.DB.PreparedSQL

		// phpcs:disable WordPress.DB.PreparedSQL -- table names come from the prefix, the rest is fixed text, integers and bound values.
		$written = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} ( email_address, gap_days, basis, expected_next_date, churn_risk, est_value, scored_at )
				SELECT p.email, p.gap, p.basis, DATE_ADD( p.last_d, INTERVAL ROUND( p.gap ) DAY ),
					CASE WHEN p.days_since > 2 * p.gap THEN 'high' WHEN p.days_since >= p.gap THEN 'medium' ELSE 'low' END,
					ROUND( GREATEST( 0, LEAST( p.total * 12 / p.orders, p.total * 365 / ( p.orders * p.gap ) ) ), 2 ), %s
				FROM ( SELECT s.email, s.orders, s.last_d, s.total, {$gap} AS gap, CASE WHEN s.orders >= 2 THEN 'own' ELSE 'store' END AS basis,
						GREATEST( 0, DATEDIFF( %s, s.last_d ) ) AS days_since
					FROM ( {$source} ) AS s WHERE s.orders >= 2 OR {$bound} = 1 ) AS p
				ON DUPLICATE KEY UPDATE gap_days = VALUES( gap_days ), basis = VALUES( basis ), expected_next_date = VALUES( expected_next_date ), churn_risk = VALUES( churn_risk ), est_value = VALUES( est_value ), scored_at = VALUES( scored_at )",
				$now,
				$today
			)
		);
		if ( false === $written ) {
			return self::fail();
		}

		// Only a delete that works counts as a finished run, as the RFM job does.
		if ( false === $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE scored_at < %s", $now ) ) ) {
			return self::fail();
		}
		// phpcs:enable WordPress.DB.PreparedSQL

		update_option( self::MEDIAN_GAP, $median );
		update_option( self::LAST_RUN, $now );

		return true;
	}

	/**
	 * Log the database error of a failed run.
	 *
	 * @return bool Always false.
	 */
	private static function fail() {
		global $wpdb;

		error_log( 'Mail Mint predictions failed: ' . $wpdb->last_error ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions

		return false;
	}
}
