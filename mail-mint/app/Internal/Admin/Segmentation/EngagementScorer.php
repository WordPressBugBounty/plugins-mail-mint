<?php
/**
 * The nightly engagement tier job (spec 0017).
 *
 * @package /app/Internal/Admin/Segmentation
 */

namespace Mint\MRM\Internal\Admin\Segmentation;

use Mint\MRM\API\Actions\ComplianceAction;
use Mint\MRM\DataBase\Tables\ContactSchema;
use Mint\MRM\DataBase\Tables\EngagementTiersSchema;

/**
 * Files each subscribed contact who was sent enough email as highly engaged, engaged, unengaged or
 * dormant, from their opens and clicks. All compared times are site local.
 *
 * @since 1.33.0
 */
class EngagementScorer {

	const HOOK        = 'mailmint_engagement_score';
	const NOW_HOOK    = 'mailmint_engagement_score_now';
	const LAST_RUN    = 'mailmint_engagement_last_run';
	const CLICKS_ONLY = '_mrm_general_engagement_clicks_only';
	const RANGE       = 5000;

	/**
	 * Register the hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'schedule' ), 20 );
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( self::NOW_HOOK, array( __CLASS__, 'run' ) );
		add_action( 'add_option_' . self::CLICKS_ONLY, array( __CLASS__, 'rescore' ) );
		add_action( 'update_option_' . self::CLICKS_ONLY, array( __CLASS__, 'rescore' ) );
	}

	/**
	 * Whether clicks are recorded per contact. Without that no tier can be worked out.
	 *
	 * @return bool
	 */
	public static function tracking_on() {
		return 'yes' === ComplianceAction::get_click_tracking_mode();
	}

	/**
	 * The tier of one contact, for the contact profile.
	 *
	 * @param int $contact_id Contact id.
	 * @return array|null `tier`, `label` and `last_engaged` (empty when never), or null when there is no tier.
	 */
	public static function for_contact( $contact_id ) {
		global $wpdb;

		// The same test the segment condition makes: a tier the segments ignore is not shown.
		if ( ! get_option( self::LAST_RUN ) || ! self::tracking_on() ) {
			return null;
		}

		$tiers = $wpdb->prefix . EngagementTiersSchema::$table_name;
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT tier, last_engaged_at FROM {$tiers} WHERE contact_id = %d", $contact_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $row ) {
			return null;
		}

		$labels = SegmentFilterService::engagementTierLabels();

		return array(
			'tier'         => $row['tier'],
			'label'        => isset( $labels[ $row['tier'] ] ) ? $labels[ $row['tier'] ] : $row['tier'],
			'last_engaged' => $row['last_engaged_at'] ? mysql2date( get_option( 'date_format' ), $row['last_engaged_at'] ) : '',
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

		if ( ! get_option( self::LAST_RUN ) && self::tracking_on() && SegmentFilterService::engagementFiltersAvailable() ) {
			self::queue( time() );
		}
	}

	/**
	 * Run again at once, after the clicks only setting changed.
	 *
	 * @return void
	 */
	public static function rescore() {
		if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}

		// A retry waiting an hour would otherwise hold this run back.
		as_unschedule_all_actions( self::NOW_HOOK );
		self::queue( time() );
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
	 * Tier every contact. A failed run keeps the previous tiers and tries again in an hour.
	 *
	 * @return void
	 */
	public static function run() {
		if ( ! SegmentFilterService::engagementFiltersAvailable() ) {
			return;
		}

		if ( ! self::tracking_on() ) {
			delete_option( self::LAST_RUN );
			return;
		}

		if ( ! self::score() ) {
			self::queue( time() + HOUR_IN_SECONDS );
		}
	}

	/**
	 * Write the tiers, one contact id range at a time, then remove the rows this run did not write.
	 *
	 * @return bool False when a query failed.
	 */
	public static function score() {
		global $wpdb;

		$contacts = $wpdb->prefix . ContactSchema::$table_name;
		$tiers    = $wpdb->prefix . EngagementTiersSchema::$table_name;
		$emails   = $wpdb->prefix . 'mint_broadcast_emails';
		$meta     = $wpdb->prefix . 'mint_broadcast_email_meta';
		$started  = current_time( 'mysql', true );
		$now      = strtotime( current_time( 'mysql' ) );
		$ago      = function ( $days ) use ( $now ) {
			return gmdate( 'Y-m-d H:i:s', $now - $days * DAY_IN_SECONDS );
		};

		$clicks_only = 'yes' === get_option( self::CLICKS_ONLY, 'no' ) || 'yes' !== ComplianceAction::get_open_tracking_mode();
		$keys        = $clicks_only ? "'is_click'" : "'is_click', 'is_open'";

		$wpdb->last_error = '';
		$max              = (int) $wpdb->get_var( "SELECT MAX( id ) FROM {$contacts}" ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( '' !== $wpdb->last_error ) {
			return self::fail();
		}

		// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- table names come from the prefix, the keys are fixed text.
		for ( $from = 1; $from <= $max; $from += self::RANGE ) {
			// `meta_value` is text, so it is compared as text: a number test can fail an INSERT in strict mode.
			$sent = "SELECT e.contact_id, e.created_at AS sent_at, MAX( COALESCE( m.updated_at, m.created_at ) ) AS engaged_at
				FROM {$emails} AS e
				INNER JOIN {$contacts} AS c ON c.id = e.contact_id AND c.status = 'subscribed'
				LEFT JOIN {$meta} AS m ON m.mint_email_id = e.id AND m.meta_key IN ( {$keys} ) AND m.meta_value NOT IN ( '', '0' )
				WHERE e.contact_id BETWEEN %d AND %d AND e.status = 'sent' AND e.email_type IN ( 'campaign', 'automation' )
				GROUP BY e.id, e.contact_id, e.created_at";

			$per_contact = "SELECT s.contact_id, COUNT(*) AS sends, MIN( s.sent_at ) AS first_sent, MAX( s.engaged_at ) AS last_engaged,
					SUM( s.engaged_at >= %s ) AS recent,
					MAX( CASE WHEN s.sent_at <= %s THEN s.sent_at END ) AS last_old_send
				FROM ( {$sent} ) AS s
				GROUP BY s.contact_id
				HAVING COUNT(*) >= 3";

			// Unanswered: a send at least 7 days old and newer than the last open or click.
			$unanswered = 'p.last_old_send IS NOT NULL AND ( p.last_engaged IS NULL OR p.last_old_send > p.last_engaged )';

			$written = $wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$tiers} ( contact_id, tier, last_engaged_at, scored_at )
					SELECT t.contact_id, t.tier, t.last_engaged, %s
					FROM (
						SELECT p.contact_id, p.last_engaged, CASE
							WHEN p.recent >= 2 THEN 'highly_engaged'
							WHEN p.last_engaged >= %s THEN 'engaged'
							WHEN COALESCE( p.last_engaged, p.first_sent ) < %s AND {$unanswered} THEN 'dormant'
							WHEN COALESCE( p.last_engaged, p.first_sent ) < %s AND p.sends >= 5 AND {$unanswered} THEN 'unengaged'
						END AS tier
						FROM ( {$per_contact} ) AS p
					) AS t
					WHERE t.tier IS NOT NULL
					ON DUPLICATE KEY UPDATE tier = VALUES( tier ), last_engaged_at = VALUES( last_engaged_at ), scored_at = VALUES( scored_at )",
					$started,
					$ago( 90 ),
					$ago( 180 ),
					$ago( 90 ),
					$ago( 30 ),
					$ago( 7 ),
					$from,
					$from + self::RANGE - 1
				)
			);
			if ( false === $written ) {
				return self::fail();
			}
		}

		if ( false === $wpdb->query( $wpdb->prepare( "DELETE FROM {$tiers} WHERE scored_at < %s", $started ) ) ) {
			return self::fail();
		}
		// phpcs:enable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders

		update_option( self::LAST_RUN, $started );

		return true;
	}

	/**
	 * Log the database error of a failed run.
	 *
	 * @return bool Always false.
	 */
	private static function fail() {
		global $wpdb;

		error_log( 'Mail Mint engagement tiers failed: ' . $wpdb->last_error ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions

		return false;
	}
}
