<?php
/**
 * The nightly RFM scoring job (spec 0016).
 *
 * @package /app/Internal/Commerce
 */

namespace Mint\MRM\Internal\Commerce;

use Mint\MRM\DataBase\Tables\RfmScoresSchema;
use Mint\MRM\DataBase\Tables\WCCustomerSchema;
use Mint\MRM\Internal\Admin\Segmentation\SegmentFilterService;

/**
 * Scores every customer 1 to 5 on recency, frequency and money against the others, and files each one
 * in a group. A score is `1 + floor( 5 * lower / N )`, where `lower` counts the customers with a
 * strictly smaller value.
 *
 * @since 1.33.0
 */
class RfmScorer {

	const HOOK     = 'mailmint_rfm_score';
	const NOW_HOOK = 'mailmint_rfm_score_now';
	const LAST_RUN = 'mailmint_rfm_last_run';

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
	 * The scores and group of one email, for the contact profile.
	 *
	 * @param string $email Contact email.
	 * @return array|null `r`, `f`, `m`, `group` and `label`, or null when not scored.
	 */
	public static function for_email( $email ) {
		global $wpdb;

		$scores = $wpdb->prefix . RfmScoresSchema::$table_name;
		$row    = $wpdb->get_row( $wpdb->prepare( "SELECT r_score, f_score, m_score, rfm_group FROM {$scores} WHERE email_address = %s", $email ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $row ) {
			return null;
		}

		$labels = SegmentFilterService::rfmGroupLabels();

		return array(
			'r'     => (int) $row['r_score'],
			'f'     => (int) $row['f_score'],
			'm'     => (int) $row['m_score'],
			'group' => $row['rfm_group'],
			'label' => isset( $labels[ $row['rfm_group'] ] ) ? $labels[ $row['rfm_group'] ] : $row['rfm_group'],
		);
	}

	/**
	 * Keep the 03:00 run scheduled, and queue the first run at once.
	 *
	 * @return void
	 */
	public static function schedule() {
		if ( ! function_exists( 'as_next_scheduled_action' ) ) {
			return;
		}

		if ( false === as_next_scheduled_action( self::HOOK ) ) {
			$first = new \DateTime( 'today 03:00', wp_timezone() );
			if ( $first->getTimestamp() <= time() ) {
				$first->modify( '+1 day' );
			}
			as_schedule_recurring_action( $first->getTimestamp(), DAY_IN_SECONDS, self::HOOK, array(), 'mailmint' );
		}

		if ( ! get_option( self::LAST_RUN ) && SegmentFilterService::rfmFiltersAvailable() ) {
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
	 * Score every customer. A failed run leaves the previous scores and tries again in an hour.
	 *
	 * @return void
	 */
	public static function run() {
		if ( ! SegmentFilterService::rfmFiltersAvailable() ) {
			return;
		}

		// Not `is_complete()`: the totals are still being rewritten then.
		if ( ! OrderIndexBuilder::is_ready() || ! self::score() ) {
			self::queue( time() + HOUR_IN_SECONDS );
		}
	}

	/**
	 * Write the scores of all customers with a counted order, and remove everybody else's.
	 *
	 * @return bool False when a query failed.
	 */
	public static function score() {
		global $wpdb;

		$customers = $wpdb->prefix . WCCustomerSchema::$table_name;
		$scores    = $wpdb->prefix . RfmScoresSchema::$table_name;
		$now       = current_time( 'mysql', true );

		// One row per email: an old duplicate must not be counted twice.
		$source = "SELECT email_address AS email, MAX( l_order_date ) AS r, MAX( total_order_count ) AS f, MAX( COALESCE( total_order_value, 0 ) ) AS m FROM {$customers} WHERE total_order_count >= 1 AND email_address <> '' AND CHAR_LENGTH( email_address ) <= 190 AND l_order_date IS NOT NULL GROUP BY email_address";

		// phpcs:disable WordPress.DB.PreparedSQL -- table names come from the prefix, the rest is fixed text and integers.
		$wpdb->last_error = '';
		$count            = (int) $wpdb->get_var( "SELECT COUNT(*) FROM ( {$source} ) AS n" );
		if ( '' !== $wpdb->last_error ) {
			return self::fail();
		}

		if ( $count ) {
			$score = array();
			foreach ( array( 'r', 'f', 'm' ) as $column ) {
				$parts = array( '1' );
				for ( $k = 1; $k <= 4; $k++ ) {
					$position = (int) ceil( $k * $count / 5 ) - 1;
					// The cut off stays in SQL: a money value passed through PHP loses digits and splits ties.
					$parts[] = "( s.{$column} > ( SELECT c.{$column} FROM ( {$source} ) AS c ORDER BY c.{$column} LIMIT 1 OFFSET {$position} ) )";
				}
				$score[ $column ] = implode( ' + ', $parts ) . " AS {$column}_score";
			}

			$written = $wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$scores} ( email_address, r_score, f_score, m_score, rfm_group, scored_at )
					SELECT x.email, x.r_score, x.f_score, x.m_score, " . self::group_sql() . ', %s
					FROM ( SELECT s.email, ' . implode( ', ', $score ) . " FROM ( {$source} ) AS s ) AS x
					ON DUPLICATE KEY UPDATE r_score = VALUES( r_score ), f_score = VALUES( f_score ), m_score = VALUES( m_score ), rfm_group = VALUES( rfm_group ), scored_at = VALUES( scored_at )",
					$now
				)
			);
			if ( false === $written ) {
				return self::fail();
			}
		}

		if ( false === $wpdb->query( $wpdb->prepare( "DELETE FROM {$scores} WHERE scored_at < %s", $count ? $now : '9999-12-31' ) ) ) {
			return self::fail();
		}
		// phpcs:enable WordPress.DB.PreparedSQL

		update_option( self::LAST_RUN, $now );

		return true;
	}

	/**
	 * The group table of spec 0016 as SQL over `x`, where fm is the average of F and M, halves up.
	 *
	 * @return string
	 */
	private static function group_sql() {
		$fm = 'FLOOR( ( x.f_score + x.m_score + 1 ) / 2 )';

		return "CASE
			WHEN x.r_score >= 4 AND {$fm} >= 4 THEN 'champions'
			WHEN x.r_score >= 4 AND {$fm} >= 2 THEN 'potential_loyalists'
			WHEN x.r_score >= 4 THEN 'new'
			WHEN x.r_score = 3 AND {$fm} >= 4 THEN 'loyal'
			WHEN x.r_score = 3 THEN 'need_attention'
			WHEN {$fm} >= 5 THEN 'cannot_lose'
			WHEN {$fm} >= 3 THEN 'at_risk'
			ELSE 'lost'
		END";
	}

	/**
	 * Log the database error of a failed run.
	 *
	 * @return bool Always false.
	 */
	private static function fail() {
		global $wpdb;

		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->error( 'RFM scoring failed: ' . $wpdb->last_error, array( 'source' => 'mail-mint' ) );
		}

		return false;
	}
}
