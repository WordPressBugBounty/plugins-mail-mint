<?php
/**
 * The Tutor LMS rows of the segment engine (spec 0019, child 0004).
 *
 * Mail Mint keeps no copy of what learners did. Every row reads Tutor LMS's own data live:
 * enrollment posts (`tutor_enrolled`, status `completed` means enrolled), course completion
 * comments (`course_completed`), lesson completion usermeta and the quiz attempts table.
 *
 * Used by `SegmentFilterService`, which owns the constants (`TUTOR_FILTERS`, `TUTOR_DATES`)
 * because a trait cannot hold constants on PHP 7.4.
 *
 * @package Mint\MRM\Internal\Admin\Segmentation
 * @since 1.33.0
 */

namespace Mint\MRM\Internal\Admin\Segmentation;

// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders

/**
 * Trait TutorLmsConditions
 *
 * @since 1.33.0
 */
trait TutorLmsConditions {

	/**
	 * Whether Tutor LMS rows may be offered: the installed Pro says it has them.
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	public static function tutorFiltersAvailable() {
		$pro = 'MailMintPro\\Mint\\Internal\\Admin\\Segmentation\\FilterSegmentContacts';

		return class_exists( $pro ) && method_exists( $pro, 'supports_tutor_filters' ) && $pro::supports_tutor_filters() && self::purchaseTimeframeAvailable();
	}

	/**
	 * Whether a Tutor LMS row can run now: Tutor is active and the custom tables the row reads are there.
	 * A row that cannot fails the segment and names the plugin (spec 0019, AC-1 and AC-5).
	 *
	 * @param array $needs Table name without the prefix => the columns the row reads.
	 * @return bool
	 * @since 1.33.0
	 */
	private function tutor_ready( array $needs = array() ) {
		return $this->pluginReady( 'Tutor LMS', defined( 'TUTOR_VERSION' ) && self::tutorFiltersAvailable(), $needs );
	}

	/**
	 * What is wrong with a Tutor LMS row. The five rows mean what the Creator LMS ones do.
	 *
	 * @param string $condition One of the `TUTOR_FILTERS`.
	 * @param array  $values Picked course ids.
	 * @param array  $settings The row's keys.
	 * @return string The problem, or empty when the row is fine.
	 * @since 1.33.0
	 */
	private function tutor_row_problem( $condition, array $values, array $settings ) {
		return $this->lms_row_problem( str_replace( 'wc_tutor_', 'wc_lms_', $condition ), $values, $settings );
	}

	/**
	 * Enrollments of one course in which the learner is enrolled today: Tutor's own test is a post of the
	 * enrollment type with status `completed`, an author and a parent. A cancelled or pending one is not.
	 *
	 * @param int $course Course id.
	 * @return string SQL from `FROM` to the end of the `WHERE`, on the aliases `e` (enrollment) and `u` (user).
	 * @since 1.33.0
	 */
	private function tutor_enrolled_from( $course ) {
		global $wpdb;

		return "FROM `{$wpdb->posts}` AS e INNER JOIN `{$wpdb->users}` AS u ON u.ID = e.post_author WHERE e.post_type = 'tutor_enrolled' AND e.post_status = 'completed' AND e.post_author > 0 AND " . $wpdb->prepare( 'e.post_parent = %d', $course );
	}

	/**
	 * Tutor's own completion record of a learner in a course.
	 *
	 * @param string $range Prepared extra test on the comment date, or empty.
	 * @return string SQL for the inside of an `EXISTS`, on the aliases `e` and `c`.
	 * @since 1.33.0
	 */
	private function tutor_completion_exists( $range = '' ) {
		global $wpdb;

		return "SELECT 1 FROM `{$wpdb->comments}` AS c WHERE c.comment_post_ID = e.post_parent AND c.user_id = e.post_author AND c.comment_type = 'course_completed' AND c.comment_agent = 'TutorLMSPlugin'{$range}";
	}

	/**
	 * Contacts by the state of their enrollment in the picked courses: enrolled, completed, or enrolled and not completed.
	 *
	 * Completed is Tutor's completion record, never the enrollment status (`completed` there means enrolled).
	 * The time range is on the completion date for Completed and on the enrollment date for the others.
	 *
	 * @param string $condition One of `wc_tutor_enrolled`, `wc_tutor_completed`, `wc_tutor_not_completed`.
	 * @param string $filter_name The row's field.
	 * @param array  $filter_value Course ids.
	 * @param array  $full_filter The whole row: `operator` and the timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function tutor_course_match( $condition, $filter_name, $filter_value, $full_filter ) {
		$values      = (array) $filter_value;
		$full_filter = (array) $full_filter;
		if ( ! $this->tutor_ready() || self::TUTOR_FILTERS[ $condition ] !== $filter_name || '' !== $this->tutor_row_problem( $condition, $values, $full_filter ) ) {
			return '';
		}

		$completed = 'wc_tutor_completed' === $condition;
		$window    = $this->purchase_window( $full_filter, $completed ? 'c.comment_date' : 'e.post_date', true );
		$list      = array();
		foreach ( array_unique( array_map( 'absint', $values ) ) as $course ) {
			$sql = 'SELECT ' . self::lms_email() . ' ' . $this->tutor_enrolled_from( $course );
			if ( $completed ) {
				$sql .= ' AND EXISTS ( ' . $this->tutor_completion_exists( '' === $window ? '' : $window ) . ' )';
			} else {
				$sql .= '' === $window ? '' : " AND e.post_date >= '1000-01-01 00:00:00'" . $window;
				$sql .= 'wc_tutor_not_completed' === $condition ? ' AND NOT EXISTS ( ' . $this->tutor_completion_exists() . ' )' : '';
			}
			$list[] = $sql;
		}

		return self::email_lists_match( $list, $full_filter['operator'], false );
	}

	private function wc_tutor_enrolled( $filter_name, $filter_value, $full_filter = array() ) {
		return $this->tutor_course_match( 'wc_tutor_enrolled', $filter_name, $filter_value, $full_filter );
	}

	private function wc_tutor_completed( $filter_name, $filter_value, $full_filter = array() ) {
		return $this->tutor_course_match( 'wc_tutor_completed', $filter_name, $filter_value, $full_filter );
	}

	private function wc_tutor_not_completed( $filter_name, $filter_value, $full_filter = array() ) {
		return $this->tutor_course_match( 'wc_tutor_not_completed', $filter_name, $filter_value, $full_filter );
	}

	/**
	 * The progress Tutor shows (`get_course_completed_percent`): the finished lessons and quizzes over the
	 * published lessons and quizzes under the course's topics, rounded half up. Tutor does not cap it at 99.
	 *
	 * @param int $finished Items finished.
	 * @param int $total Items the course holds now.
	 * @return int 0 to 100.
	 * @since 1.33.0
	 */
	private static function tutor_progress_of( $finished, $total ) {
		return $total < 1 ? 0 : min( 100, (int) number_format( ( $finished * 100 ) / $total, 0, '.', '' ) );
	}

	/**
	 * Contacts by how far through a Tutor LMS course they are. Only enrolled learners count.
	 *
	 * A lesson is finished when the learner has the usermeta key `_tutor_completed_lesson_id_{lesson}`. A
	 * quiz is finished when the learner has an attempt on it that is not still `attempt_started`. Assignments
	 * and add on content types are not counted (shortcut: Tutor adds them only through a filter; count them
	 * if a store asks). The comparison becomes ranges of the finished count, worked out here in PHP.
	 *
	 * @param string $filter_name Field name. Only `tutor_progress` is served.
	 * @param array  $filter_value Unused: the course is a key of the row.
	 * @param array  $full_filter The whole row: `course`, `number_operator`, `number` and `number_end`.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_tutor_progress( $filter_name, $filter_value, $full_filter = array() ) {
		global $wpdb;

		$full_filter = (array) $full_filter;
		$quiz_table  = array( 'tutor_quiz_attempts' => array( 'quiz_id', 'user_id', 'attempt_status' ) );
		if ( ! $this->tutor_ready( $quiz_table ) || 'tutor_progress' !== $filter_name || '' !== $this->tutor_row_problem( 'wc_tutor_progress', array(), $full_filter ) ) {
			return '';
		}

		$course  = (int) $full_filter['course'];
		$content = $wpdb->get_results( $wpdb->prepare( "SELECT i.ID, i.post_type FROM `{$wpdb->posts}` AS t INNER JOIN `{$wpdb->posts}` AS i ON i.post_parent = t.ID WHERE t.post_parent = %d AND i.post_status = 'publish' AND i.post_type IN ( 'lesson', 'tutor_quiz' )", $course ) );
		$total   = count( $content );
		$lessons = array();
		$quizzes = array();
		foreach ( $content as $item ) {
			if ( 'lesson' === $item->post_type ) {
				$lessons[] = (int) $item->ID;
			} else {
				$quizzes[] = (int) $item->ID;
			}
		}

		$ranges = array();
		for ( $finished = 0; $finished <= $total; $finished++ ) {
			if ( ! self::lms_progress_passes( self::tutor_progress_of( $finished, $total ), $full_filter ) ) {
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
			// The top range has no upper end: a lesson moved out of the course must not make a count fall out.
			$tests[] = $range[1] === $total ? $wpdb->prepare( 'COALESCE( f.finished, 0 ) >= %d', $range[0] ) : $wpdb->prepare( 'COALESCE( f.finished, 0 ) BETWEEN %d AND %d', $range[0], $range[1] );
		}
		if ( ! $tests ) {
			return '';
		}

		// Exact keys and ids only: a key pattern would scan the whole usermeta table.
		$counts = array();
		if ( $lessons ) {
			$keys     = implode( ', ', array_map( function ( $id ) {
				return "'_tutor_completed_lesson_id_{$id}'";
			}, $lessons ) );
			$counts[] = "SELECT um.user_id, COUNT(*) AS n FROM `{$wpdb->usermeta}` AS um WHERE um.meta_key IN ( {$keys} ) GROUP BY um.user_id";
		}
		if ( $quizzes ) {
			$counts[] = "SELECT a.user_id, COUNT( DISTINCT a.quiz_id ) AS n FROM `{$wpdb->prefix}tutor_quiz_attempts` AS a WHERE a.quiz_id IN ( " . implode( ', ', $quizzes ) . " ) AND a.attempt_status <> 'attempt_started' GROUP BY a.user_id";
		}
		$finished = $counts ? 'SELECT x.user_id, SUM( x.n ) AS finished FROM ( ' . implode( ' UNION ALL ', $counts ) . ' ) AS x GROUP BY x.user_id' : 'SELECT 0 AS user_id, 0 AS finished FROM DUAL WHERE 1 = 0';
		$people   = 'SELECT DISTINCT e.post_author AS user_id ' . $this->tutor_enrolled_from( $course );

		return 'c1.email IN ( SELECT ' . self::lms_email() . " FROM ( {$people} ) AS s INNER JOIN `{$wpdb->users}` AS u ON u.ID = s.user_id LEFT JOIN ( {$finished} ) AS f ON f.user_id = s.user_id WHERE ( " . implode( ' OR ', $tests ) . ' ) )';
	}

	/**
	 * Contacts enrolled in a course, not completed, enrolled at least N days ago, with no activity in that
	 * course since: no lesson finished and no quiz attempt started. N counts calendar days back from the
	 * start of today in site time. No course picked means every course.
	 *
	 * @param string $filter_name Field name. Only `tutor_inactive` is served.
	 * @param array  $filter_value Course ids, or none for every course.
	 * @param array  $full_filter The whole row: `operator` (`any` or `none`) and `days`.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_tutor_inactive( $filter_name, $filter_value, $full_filter = array() ) {
		global $wpdb;

		$values      = array_unique( array_map( 'absint', (array) $filter_value ) );
		$full_filter = (array) $full_filter;
		$quiz_table  = array( 'tutor_quiz_attempts' => array( 'course_id', 'user_id', 'attempt_started_at' ) );
		if ( ! $this->tutor_ready( $quiz_table ) || 'tutor_inactive' !== $filter_name || '' !== $this->tutor_row_problem( 'wc_tutor_inactive', (array) $filter_value, $full_filter ) ) {
			return '';
		}

		$cutoff = ( new \DateTime( 'today', wp_timezone() ) )->modify( '-' . (int) $full_filter['days'] . ' days' );
		// Lesson times are unix times. Quiz attempts are stored in site time, as Tutor writes them.
		$unix    = $cutoff->getTimestamp();
		$site    = $cutoff->format( 'Y-m-d H:i:s' );
		$courses = $values ? ' AND e.post_parent IN ( ' . implode( ', ', $values ) . ' )' : '';
		$lesson  = "NOT EXISTS ( SELECT 1 FROM `{$wpdb->posts}` AS t INNER JOIN `{$wpdb->posts}` AS i ON i.post_parent = t.ID AND i.post_type = 'lesson' INNER JOIN `{$wpdb->usermeta}` AS um ON um.user_id = e.post_author AND um.meta_key = CONCAT( '_tutor_completed_lesson_id_', i.ID ) WHERE t.post_parent = e.post_parent AND " . $wpdb->prepare( 'CAST( um.meta_value AS UNSIGNED ) >= %d', $unix ) . ' )';
		$quiz    = "NOT EXISTS ( SELECT 1 FROM `{$wpdb->prefix}tutor_quiz_attempts` AS a WHERE a.course_id = e.post_parent AND a.user_id = e.post_author AND " . $wpdb->prepare( 'a.attempt_started_at >= %s', $site ) . ' )';

		$list = 'SELECT ' . self::lms_email() . " FROM `{$wpdb->posts}` AS e INNER JOIN `{$wpdb->users}` AS u ON u.ID = e.post_author WHERE e.post_type = 'tutor_enrolled' AND e.post_status = 'completed' AND e.post_author > 0 AND e.post_parent > 0{$courses}"
			. " AND e.post_date >= '1000-01-01 00:00:00' AND " . $wpdb->prepare( 'e.post_date <= %s', $site )
			. ' AND NOT EXISTS ( ' . $this->tutor_completion_exists() . " ) AND {$lesson} AND {$quiz}";

		return self::email_lists_match( array( $list ), $full_filter['operator'], false );
	}

	/**
	 * Contacts by the day they were first enrolled in any of the picked courses (every course when none is picked).
	 * Only an enrollment that is current counts. The day is in site time.
	 *
	 * @param string $field One of the `TUTOR_DATES`.
	 * @param string $condition The row's operator.
	 * @param array  $values The day or the number of days.
	 * @param array  $full_filter The whole row: `courses` holds the optional picks and `endDate` the last day.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function tutor_date_match( $field, $condition, array $values, array $full_filter ) {
		global $wpdb;

		$bounds  = $this->tutor_ready() ? $this->date_bounds( self::TUTOR_DATES[ $field ], $condition, $values, $full_filter ) : null;
		$courses = $this->tutor_date_courses( $full_filter );
		if ( null === $bounds || null === $courses ) {
			return '';
		}

		$in   = $courses ? ' AND e.post_parent IN ( ' . implode( ', ', $courses ) . ' )' : '';
		$test = " AND m.at >= '1000-01-01 00:00:00'" . ( '' === $bounds[0] ? '' : $wpdb->prepare( ' AND m.at >= %s', $bounds[0] ) ) . ( '' === $bounds[1] ? '' : $wpdb->prepare( ' AND m.at <= %s', $bounds[1] ) );

		// The earliest first, per learner, on numbers. Then the user's email, brought to the contact side's collation.
		return 'c1.email IN ( SELECT ' . self::lms_email() . " FROM ( SELECT e.post_author AS user_id, MIN( e.post_date_gmt ) AS at FROM `{$wpdb->posts}` AS e WHERE e.post_type = 'tutor_enrolled' AND e.post_status = 'completed' AND e.post_author > 0 AND e.post_parent > 0{$in} GROUP BY e.post_author ) AS m INNER JOIN `{$wpdb->users}` AS u ON u.ID = m.user_id WHERE 1 = 1{$test} )";
	}

	/**
	 * The optional course picks of an enrollment date row.
	 *
	 * @param array $settings The row.
	 * @return int[]|null Course ids (empty for every course), or null when a pick is not valid.
	 * @since 1.33.0
	 */
	private function tutor_date_courses( array $settings ) {
		$picked = isset( $settings['courses'] ) ? (array) $settings['courses'] : array();
		$ids    = array();
		foreach ( $picked as $pick ) {
			$pick = is_array( $pick ) && isset( $pick['value'] ) ? $pick['value'] : $pick;
			if ( ! self::is_id( $pick ) ) {
				return null;
			}
			$ids[ (int) $pick ] = (int) $pick;
		}

		return count( $ids ) > 50 ? null : array_values( $ids );
	}
}
