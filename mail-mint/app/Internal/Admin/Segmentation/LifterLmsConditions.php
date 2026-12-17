<?php
/**
 * The LifterLMS rows of the segment engine (spec 0019, child 0005).
 *
 * Mail Mint keeps no copy of what students did. Every row reads LifterLMS's own table
 * `lifterlms_user_postmeta`, a key and value history: the newest `_status` row of a student and a
 * course (or membership) says whether they are enrolled, `_is_complete` rows say what they finished,
 * and `_start_date` holds the enrollment date. Its `updated_date` is site time. The table has indexes
 * on `user_id` and `post_id` only, so every query filters by one of them.
 *
 * Used by `SegmentFilterService`, which owns the constants (`LIFTER_FILTERS`, `LIFTER_DATES`)
 * because a trait cannot hold constants on PHP 7.4.
 *
 * @package Mint\MRM\Internal\Admin\Segmentation
 * @since 1.33.0
 */

namespace Mint\MRM\Internal\Admin\Segmentation;

// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders

/**
 * Trait LifterLmsConditions
 *
 * @since 1.33.0
 */
trait LifterLmsConditions {

	/**
	 * Whether LifterLMS rows may be offered: the installed Pro says it has them.
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	public static function lifterFiltersAvailable() {
		$pro = 'MailMintPro\\Mint\\Internal\\Admin\\Segmentation\\FilterSegmentContacts';

		return class_exists( $pro ) && method_exists( $pro, 'supports_lifter_filters' ) && $pro::supports_lifter_filters() && self::purchaseTimeframeAvailable();
	}

	/**
	 * Whether a LifterLMS row can run now: LifterLMS is active and its table has the columns the rows read.
	 * A row that cannot fails the segment and names the plugin (spec 0019, AC-1 and AC-5).
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	private function lifter_ready() {
		return $this->pluginReady( 'LifterLMS', defined( 'LLMS_VERSION' ) && self::lifterFiltersAvailable(), array( 'lifterlms_user_postmeta' => array( 'meta_id', 'user_id', 'post_id', 'meta_key', 'meta_value', 'updated_date' ) ) );
	}

	/**
	 * What is wrong with a LifterLMS row. The five course rows mean what the Creator LMS ones do.
	 *
	 * @param string $condition One of the `LIFTER_FILTERS`.
	 * @param array  $values Picked course or membership ids.
	 * @param array  $settings The row's keys.
	 * @return string The problem, or empty when the row is fine.
	 * @since 1.33.0
	 */
	private function lifter_row_problem( $condition, array $values, array $settings ) {
		if ( 'wc_llms_membership' === $condition ) {
			return $this->purchase_row_problem(
				$values,
				$settings,
				array(
					'label' => __( 'Enrolled in Membership', 'mrm' ),
					'one'   => __( 'membership', 'mrm' ),
					'many'  => __( 'memberships', 'mrm' ),
				)
			);
		}

		return $this->lms_row_problem( str_replace( 'wc_llms_', 'wc_lms_', $condition ), $values, $settings );
	}

	/**
	 * The test that a student's newest `_status` row for a course or membership says enrolled. LifterLMS's
	 * own rule: the newest `updated_date` wins, and `meta_id` breaks a tie.
	 *
	 * @param string $s Alias of the `_status` row.
	 * @return string SQL test on that alias, to put after `WHERE`.
	 * @since 1.33.0
	 */
	private function lifter_enrolled_test( $s = 's' ) {
		global $wpdb;

		$table = $wpdb->prefix . 'lifterlms_user_postmeta';

		return "{$s}.meta_key = '_status' AND {$s}.meta_value = 'enrolled' AND NOT EXISTS ( SELECT 1 FROM `{$table}` AS n WHERE n.user_id = {$s}.user_id AND n.post_id = {$s}.post_id AND n.meta_key = '_status' AND ( n.updated_date > {$s}.updated_date OR ( n.updated_date = {$s}.updated_date AND n.meta_id > {$s}.meta_id ) ) )";
	}

	/**
	 * The date a student's enrollment counts from: LifterLMS's own `_start_date` row (written once, a later
	 * re-enrollment does not add one), or the enrolled status row when there is none. Site time.
	 *
	 * @param string $s Alias of the `_status` row.
	 * @return string SQL expression.
	 * @since 1.33.0
	 */
	private function lifter_enrolled_date( $s = 's' ) {
		global $wpdb;

		return "COALESCE( ( SELECT MAX( d.updated_date ) FROM `{$wpdb->prefix}lifterlms_user_postmeta` AS d WHERE d.user_id = {$s}.user_id AND d.post_id = {$s}.post_id AND d.meta_key = '_start_date' ), {$s}.updated_date )";
	}

	/**
	 * Whether the student has a completion row for the post, optionally in a time range.
	 *
	 * @param string $range Prepared extra test on `c.updated_date`, or empty.
	 * @return string SQL for the inside of an `EXISTS`, on the alias `s` (the status row).
	 * @since 1.33.0
	 */
	private function lifter_completion_exists( $range = '' ) {
		global $wpdb;

		return "SELECT 1 FROM `{$wpdb->prefix}lifterlms_user_postmeta` AS c WHERE c.user_id = s.user_id AND c.post_id = s.post_id AND c.meta_key = '_is_complete' AND c.meta_value = 'yes'{$range}";
	}

	/**
	 * Contacts by the state of their enrollment in the picked courses or memberships.
	 *
	 * Completed is the course's own `_is_complete` row. The time range is on the completion date for
	 * Completed and on the enrollment date for the others.
	 *
	 * @param string $condition One of the enrollment conditions.
	 * @param string $filter_name The row's field.
	 * @param array  $filter_value Course or membership ids.
	 * @param array  $full_filter The whole row: `operator` and the timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function lifter_course_match( $condition, $filter_name, $filter_value, $full_filter ) {
		global $wpdb;

		$values      = (array) $filter_value;
		$full_filter = (array) $full_filter;
		if ( ! $this->lifter_ready() || self::LIFTER_FILTERS[ $condition ] !== $filter_name || '' !== $this->lifter_row_problem( $condition, $values, $full_filter ) ) {
			return '';
		}

		$completed = 'wc_llms_completed' === $condition;
		$window    = $this->purchase_window( $full_filter, $completed ? 'c.updated_date' : $this->lifter_enrolled_date(), true );
		$table     = $wpdb->prefix . 'lifterlms_user_postmeta';
		$list      = array();
		foreach ( array_unique( array_map( 'absint', $values ) ) as $post ) {
			$sql = 'SELECT ' . self::lms_email() . " FROM `{$table}` AS s INNER JOIN `{$wpdb->users}` AS u ON u.ID = s.user_id WHERE " . $wpdb->prepare( 's.post_id = %d', $post ) . ' AND ' . $this->lifter_enrolled_test();
			if ( $completed ) {
				$sql .= ' AND EXISTS ( ' . $this->lifter_completion_exists( '' === $window ? '' : " AND c.updated_date >= '1000-01-01 00:00:00'" . $window ) . ' )';
			} else {
				$sql .= '' === $window ? '' : ' AND ' . $this->lifter_enrolled_date() . " >= '1000-01-01 00:00:00'" . $window;
				$sql .= 'wc_llms_not_completed' === $condition ? ' AND NOT EXISTS ( ' . $this->lifter_completion_exists() . ' )' : '';
			}
			$list[] = $sql;
		}

		return self::email_lists_match( $list, $full_filter['operator'], false );
	}

	private function wc_llms_enrolled( $filter_name, $filter_value, $full_filter = array() ) {
		return $this->lifter_course_match( 'wc_llms_enrolled', $filter_name, $filter_value, $full_filter );
	}

	private function wc_llms_completed( $filter_name, $filter_value, $full_filter = array() ) {
		return $this->lifter_course_match( 'wc_llms_completed', $filter_name, $filter_value, $full_filter );
	}

	private function wc_llms_not_completed( $filter_name, $filter_value, $full_filter = array() ) {
		return $this->lifter_course_match( 'wc_llms_not_completed', $filter_name, $filter_value, $full_filter );
	}

	private function wc_llms_membership( $filter_name, $filter_value, $full_filter = array() ) {
		return $this->lifter_course_match( 'wc_llms_membership', $filter_name, $filter_value, $full_filter );
	}

	/**
	 * Whether a progress passes the row's comparison. LifterLMS rounds progress to two decimals, so the
	 * numbers are compared as decimals, not as whole numbers.
	 *
	 * @param float $progress 0 to 100.
	 * @param array $row The row, already checked.
	 * @return bool
	 * @since 1.33.0
	 */
	private static function lifter_progress_passes( $progress, array $row ) {
		$number = (float) $row['number'];
		$end    = isset( $row['number_end'] ) ? (float) $row['number_end'] : 0.0;
		$same   = abs( $progress - $number ) < 0.005;

		switch ( $row['number_operator'] ) {
			case 'greater_than':
				return $progress > $number && ! $same;
			case 'less_than':
				return $progress < $number && ! $same;
			case 'equal':
				return $same;
			case 'does_not_equal':
				return ! $same;
			case 'at_least':
				return $progress >= $number || $same;
			case 'at_most':
				return $progress <= $number || $same;
			default:
				return ( $progress >= $number || $same ) && ( $progress <= $end || abs( $progress - $end ) < 0.005 );
		}
	}

	/**
	 * Contacts by how far through a LifterLMS course they are. Only enrolled students count.
	 *
	 * Progress is read the way LifterLMS does (`get_progress`): the lessons a student finished over the
	 * published lessons in the course's published sections, rounded to two decimals. A lesson is finished
	 * when the student has an `_is_complete` row of `yes` on it. The comparison becomes ranges of the
	 * finished count, worked out here in PHP.
	 *
	 * @param string $filter_name Field name. Only `llms_progress` is served.
	 * @param array  $filter_value Unused: the course is a key of the row.
	 * @param array  $full_filter The whole row: `course`, `number_operator`, `number` and `number_end`.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_llms_progress( $filter_name, $filter_value, $full_filter = array() ) {
		global $wpdb;

		$full_filter = (array) $full_filter;
		if ( ! $this->lifter_ready() || 'llms_progress' !== $filter_name || '' !== $this->lifter_row_problem( 'wc_llms_progress', array(), $full_filter ) ) {
			return '';
		}

		$course  = (int) $full_filter['course'];
		$lessons = array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT l.ID FROM `{$wpdb->posts}` AS sec INNER JOIN `{$wpdb->postmeta}` AS pc ON pc.post_id = sec.ID AND pc.meta_key = '_llms_parent_course' AND pc.meta_value = %s INNER JOIN `{$wpdb->postmeta}` AS ps ON ps.meta_key = '_llms_parent_section' AND ps.meta_value = sec.ID INNER JOIN `{$wpdb->posts}` AS l ON l.ID = ps.post_id AND l.post_type = 'lesson' AND l.post_status = 'publish' WHERE sec.post_type = 'section' AND sec.post_status = 'publish'",
					(string) $course
				)
			)
		);
		$lessons = array_values( array_unique( $lessons ) );
		$total   = count( $lessons );

		$ranges = array();
		for ( $finished = 0; $finished <= $total; $finished++ ) {
			$progress = $finished && $total ? round( 100 / ( $total / $finished ), 2 ) : 0.0;
			if ( ! self::lifter_progress_passes( $progress, $full_filter ) ) {
				continue;
			}
			$last = count( $ranges ) - 1;
			if ( $last >= 0 && $ranges[ $last ][1] === $finished - 1 ) {
				$ranges[ $last ][1] = $finished;
			} else {
				$ranges[] = array( $finished, $finished );
			}
		}

		$tests = array();
		foreach ( $ranges as $range ) {
			$tests[] = $range[1] === $total ? $wpdb->prepare( 'COALESCE( f.finished, 0 ) >= %d', $range[0] ) : $wpdb->prepare( 'COALESCE( f.finished, 0 ) BETWEEN %d AND %d', $range[0], $range[1] );
		}
		if ( ! $tests ) {
			return '';
		}

		$table    = $wpdb->prefix . 'lifterlms_user_postmeta';
		$finished = $lessons
			? "SELECT up.user_id, COUNT( DISTINCT up.post_id ) AS finished FROM `{$table}` AS up WHERE up.post_id IN ( " . implode( ', ', $lessons ) . " ) AND up.meta_key = '_is_complete' AND up.meta_value = 'yes' GROUP BY up.user_id"
			: 'SELECT 0 AS user_id, 0 AS finished FROM DUAL WHERE 1 = 0';
		$people   = "SELECT DISTINCT s.user_id FROM `{$table}` AS s WHERE " . $wpdb->prepare( 's.post_id = %d', $course ) . ' AND ' . $this->lifter_enrolled_test();

		return 'c1.email IN ( SELECT ' . self::lms_email() . " FROM ( {$people} ) AS e INNER JOIN `{$wpdb->users}` AS u ON u.ID = e.user_id LEFT JOIN ( {$finished} ) AS f ON f.user_id = e.user_id WHERE ( " . implode( ' OR ', $tests ) . ' ) )';
	}

	/**
	 * Contacts enrolled in a course, not completed, enrolled at least N days ago, with no activity in that
	 * course since: no lesson finished. N counts calendar days back from the start of today in site time.
	 * No course picked means every course.
	 *
	 * @param string $filter_name Field name. Only `llms_inactive` is served.
	 * @param array  $filter_value Course ids, or none for every course.
	 * @param array  $full_filter The whole row: `operator` (`any` or `none`) and `days`.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_llms_inactive( $filter_name, $filter_value, $full_filter = array() ) {
		global $wpdb;

		$values      = array_unique( array_map( 'absint', (array) $filter_value ) );
		$full_filter = (array) $full_filter;
		if ( ! $this->lifter_ready() || 'llms_inactive' !== $filter_name || '' !== $this->lifter_row_problem( 'wc_llms_inactive', (array) $filter_value, $full_filter ) ) {
			return '';
		}

		$cutoff = ( new \DateTime( 'today', wp_timezone() ) )->modify( '-' . (int) $full_filter['days'] . ' days' )->format( 'Y-m-d H:i:s' );
		$table  = $wpdb->prefix . 'lifterlms_user_postmeta';
		// Every course means the posts of the course type, so a membership never counts.
		$courses  = $values ? ' AND s.post_id IN ( ' . implode( ', ', $values ) . ' )' : " AND EXISTS ( SELECT 1 FROM `{$wpdb->posts}` AS cp WHERE cp.ID = s.post_id AND cp.post_type = 'course' )";
		$activity = "NOT EXISTS ( SELECT 1 FROM `{$table}` AS a INNER JOIN `{$wpdb->postmeta}` AS pm ON pm.post_id = a.post_id AND pm.meta_key = '_llms_parent_course' WHERE a.user_id = s.user_id AND a.meta_key = '_is_complete' AND a.meta_value = 'yes' AND pm.meta_value = s.post_id AND " . $wpdb->prepare( 'a.updated_date >= %s', $cutoff ) . ' )';

		$list = 'SELECT ' . self::lms_email() . " FROM `{$table}` AS s INNER JOIN `{$wpdb->users}` AS u ON u.ID = s.user_id WHERE " . $this->lifter_enrolled_test() . $courses
			. ' AND ' . $this->lifter_enrolled_date() . " >= '1000-01-01 00:00:00' AND " . $wpdb->prepare( $this->lifter_enrolled_date() . ' <= %s', $cutoff )
			. ' AND NOT EXISTS ( ' . $this->lifter_completion_exists() . " ) AND {$activity}";

		return self::email_lists_match( array( $list ), $full_filter['operator'], false );
	}

	/**
	 * Contacts by the day they were first enrolled in any of the picked courses (every course when none is
	 * picked). Only an enrollment that is current counts. The day is in site time.
	 *
	 * @param string $field One of the `LIFTER_DATES`.
	 * @param string $condition The row's operator.
	 * @param array  $values The day or the number of days.
	 * @param array  $full_filter The whole row: `courses` holds the optional picks and `endDate` the last day.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function lifter_date_match( $field, $condition, array $values, array $full_filter ) {
		global $wpdb;

		$bounds  = $this->lifter_ready() ? $this->date_bounds( self::LIFTER_DATES[ $field ], $condition, $values, $full_filter ) : null;
		$courses = $this->tutor_date_courses( $full_filter );
		if ( null === $bounds || null === $courses ) {
			return '';
		}

		// The bounds are GMT moments, the stored dates are site time.
		$test = " AND m.at >= '1000-01-01 00:00:00'" . ( '' === $bounds[0] ? '' : $wpdb->prepare( ' AND m.at >= %s', get_date_from_gmt( $bounds[0] ) ) ) . ( '' === $bounds[1] ? '' : $wpdb->prepare( ' AND m.at <= %s', get_date_from_gmt( $bounds[1] ) ) );
		$in   = $courses ? ' AND s.post_id IN ( ' . implode( ', ', $courses ) . ' )' : '';
		$from = "`{$wpdb->prefix}lifterlms_user_postmeta` AS s INNER JOIN `{$wpdb->posts}` AS cp ON cp.ID = s.post_id AND cp.post_type = 'course' WHERE " . $this->lifter_enrolled_test() . $in;

		return 'c1.email IN ( SELECT ' . self::lms_email() . ' FROM ( SELECT s.user_id AS user_id, MIN( ' . $this->lifter_enrolled_date() . " ) AS at FROM {$from} GROUP BY s.user_id ) AS m INNER JOIN `{$wpdb->users}` AS u ON u.ID = m.user_id WHERE 1 = 1{$test} )";
	}
}
