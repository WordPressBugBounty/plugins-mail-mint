<?php
/**
 * Nightly refresh of the suggested segments (spec 0021).
 *
 * The cards count their contacts in the browser. This job runs at 04:00 site time, after the 03:00 RFM,
 * engagement and prediction scoring, and moves a day marker forward. A count kept in the browser is only
 * used while the marker is the same, so the first visit of the day counts again on fresh scores.
 *
 * @package Mint\MRM\Internal\Admin\Segmentation
 * @since 1.33.0
 */

namespace Mint\MRM\Internal\Admin\Segmentation;

defined( 'ABSPATH' ) || exit;

/**
 * Class SegmentIdeasRefresh
 *
 * @since 1.33.0
 */
class SegmentIdeasRefresh {

	const HOOK   = 'mailmint_segment_ideas_refresh';
	const MARKER = 'mailmint_segment_ideas_day';

	/**
	 * Register the job.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'schedule' ), 20 );
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
	}

	/**
	 * Keep the 04:00 run scheduled.
	 *
	 * @return void
	 */
	public static function schedule() {
		if ( ! function_exists( 'as_next_scheduled_action' ) || false !== as_next_scheduled_action( self::HOOK ) ) {
			return;
		}
		$first = new \DateTime( 'today 04:00', wp_timezone() );
		if ( $first->getTimestamp() <= time() ) {
			$first->modify( '+1 day' );
		}
		as_schedule_recurring_action( $first->getTimestamp(), DAY_IN_SECONDS, self::HOOK, array(), 'mailmint' );
	}

	/**
	 * Move the marker to now.
	 *
	 * @return void
	 */
	public static function run() {
		update_option( self::MARKER, time(), false );
	}

	/**
	 * The marker the browser keeps its counts against.
	 *
	 * @return int
	 */
	public static function marker() {
		return (int) get_option( self::MARKER, 0 );
	}
}
