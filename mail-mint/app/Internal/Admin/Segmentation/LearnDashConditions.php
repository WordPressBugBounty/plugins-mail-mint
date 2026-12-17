<?php
/**
 * The LearnDash rows of the segment engine (spec 0019, child 0003).
 *
 * Mail Mint keeps no copy of what learners did. Every row reads LearnDash's own data live:
 *
 * - Direct access: the usermeta key `course_{course}_access_from`, a unix time. LearnDash deletes the key
 *   when access is removed or expires. (Its activity table keeps an old `access` row, so that table is
 *   never used to tell who has access.)
 * - Access through a group: the usermeta key `learndash_group_users_{group}` of the learner, and the
 *   course's own post meta `learndash_group_enrolled_{group}`, a unix time.
 * - Completion and activity: `learndash_user_activity` (its `course_id` column holds the course, its
 *   times are unix times).
 * - A course's steps: lessons and topics carry the post meta `ld_course_{course}`.
 *
 * Every key is read by its exact name, never by a pattern over all users.
 *
 * Used by `SegmentFilterService`, which owns the constants (`LEARNDASH_FILTERS`, `LEARNDASH_DATES`)
 * because a trait cannot hold constants on PHP 7.4.
 *
 * @package Mint\MRM\Internal\Admin\Segmentation
 * @since 1.33.0
 */

namespace Mint\MRM\Internal\Admin\Segmentation;

// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders

/**
 * Trait LearnDashConditions
 *
 * @since 1.33.0
 */
trait LearnDashConditions {

	/**
	 * Whether LearnDash rows may be offered: the installed Pro says it has them.
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	public static function learndashFiltersAvailable() {
		$pro = 'MailMintPro\\Mint\\Internal\\Admin\\Segmentation\\FilterSegmentContacts';

		return class_exists( $pro ) && method_exists( $pro, 'supports_learndash_filters' ) && $pro::supports_learndash_filters() && self::purchaseTimeframeAvailable();
	}

	/**
	 * Whether a LearnDash row can run now: LearnDash is active and, for the rows that read it, its activity
	 * table has the columns they use. A row that cannot fails the segment and names the plugin.
	 *
	 * @param bool $activity True for the rows that read `learndash_user_activity`.
	 * @return bool
	 * @since 1.33.0
	 */
	private function learndash_ready( $activity = false ) {
		$needs = $activity ? array( 'learndash_user_activity' => array( 'user_id', 'post_id', 'course_id', 'activity_type', 'activity_status', 'activity_completed', 'activity_updated' ) ) : array();

		return $this->pluginReady( 'LearnDash', defined( 'LEARNDASH_VERSION' ) && self::learndashFiltersAvailable(), $needs );
	}

	/**
	 * What is wrong with a LearnDash row. The five course rows mean what the Creator LMS ones do.
	 *
	 * @param string $condition One of the `LEARNDASH_FILTERS`.
	 * @param array  $values Picked course or group ids.
	 * @param array  $settings The row's keys.
	 * @return string The problem, or empty when the row is fine.
	 * @since 1.33.0
	 */
	private function learndash_row_problem( $condition, array $values, array $settings ) {
		if ( 'wc_ld_group' === $condition ) {
			if ( isset( $settings['timeframe'] ) && ! in_array( $settings['timeframe'], array( '', 'all_time' ), true ) ) {
				return __( 'Member of Group: this row has no time range.', 'mrm' );
			}

			return $this->purchase_row_problem(
				$values,
				$settings,
				array(
					'label' => __( 'Member of Group', 'mrm' ),
					'one'   => __( 'group', 'mrm' ),
					'many'  => __( 'groups', 'mrm' ),
				)
			);
		}

		return $this->lms_row_problem( str_replace( 'wc_ld_', 'wc_lms_', $condition ), $values, $settings );
	}

	/**
	 * The date a unix time column holds, as a GMT datetime, so a row's time range (GMT) can be put on it.
	 *
	 * @param string $column A column or expression holding a unix time.
	 * @return string SQL expression.
	 * @since 1.33.0
	 */
	private static function learndash_time( $column ) {
		return "DATE_ADD( '1970-01-01 00:00:00', INTERVAL {$column} SECOND )";
	}

	/**
	 * The ids of every course, for the rows that look at all of them. Capped, so a site with a very large
	 * number of courses does not build an enormous query (shortcut: 1,000 courses, raise if a store needs more).
	 *
	 * @return int[]
	 * @since 1.33.0
	 */
	private function learndash_all_courses() {
		global $wpdb;

		return array_map( 'intval', $wpdb->get_col( "SELECT ID FROM `{$wpdb->posts}` WHERE post_type = 'sfwd-courses' AND post_status NOT IN ( 'trash', 'auto-draft' ) ORDER BY ID LIMIT 1000" ) );
	}

	/**
	 * Who has access to the given courses, as one query: `user_id`, `course_id` and `at`, the unix time access
	 * counts from. Direct access wins for the date. Without it, the earliest of the groups' course times is used
	 * (LearnDash's own `learndash_user_group_enrolled_to_course_from`). Group membership of a sub group and a
	 * group leader's own managed groups are not read (shortcut: say so on the owner page).
	 *
	 * @param int[] $courses Course ids.
	 * @return string SQL derived table, or empty when there are no courses.
	 * @since 1.33.0
	 */
	private function learndash_access_rows( array $courses ) {
		global $wpdb;

		$courses = array_values( array_unique( array_filter( array_map( 'absint', $courses ) ) ) );
		if ( ! $courses ) {
			return '';
		}

		$cases = '';
		$keys  = array();
		foreach ( $courses as $course ) {
			$keys[] = "'course_{$course}_access_from'";
			$cases .= " WHEN 'course_{$course}_access_from' THEN {$course}";
		}
		$parts = array( "SELECT um.user_id, CASE um.meta_key{$cases} END AS course_id, CAST( um.meta_value AS UNSIGNED ) AS at, 1 AS direct FROM `{$wpdb->usermeta}` AS um WHERE um.meta_key IN ( " . implode( ', ', $keys ) . ' ) AND CAST( um.meta_value AS UNSIGNED ) > 0' );

		// The groups that give these courses, found by the exact course and the prefix of the key.
		$in     = implode( ', ', $courses );
		$groups = $wpdb->get_col( "SELECT DISTINCT meta_key FROM `{$wpdb->postmeta}` WHERE post_id IN ( {$in} ) AND meta_key LIKE 'learndash\\_group\\_enrolled\\_%'" );
		foreach ( (array) $groups as $key ) {
			$group = (int) substr( $key, strlen( 'learndash_group_enrolled_' ) );
			if ( $group < 1 ) {
				continue;
			}
			$parts[] = "SELECT um.user_id, pm.post_id AS course_id, CAST( pm.meta_value AS UNSIGNED ) AS at, 0 AS direct FROM `{$wpdb->usermeta}` AS um INNER JOIN `{$wpdb->postmeta}` AS pm ON pm.meta_key = 'learndash_group_enrolled_{$group}' AND pm.post_id IN ( {$in} ) WHERE um.meta_key = 'learndash_group_users_{$group}'";
		}

		return 'SELECT x.user_id, x.course_id, COALESCE( MAX( CASE WHEN x.direct = 1 THEN x.at END ), MIN( x.at ) ) AS at FROM ( ' . implode( ' UNION ALL ', $parts ) . ' ) AS x GROUP BY x.user_id, x.course_id';
	}

	/**
	 * Tutor's pattern for a course completion on LearnDash's activity table: a `course` row that is complete.
	 *
	 * @param string $range Prepared extra test on the completion time, or empty.
	 * @param string $s Alias of the access row the test is for.
	 * @return string SQL for the inside of an `EXISTS`.
	 * @since 1.33.0
	 */
	private function learndash_completion_exists( $range = '', $s = 's' ) {
		global $wpdb;

		return "SELECT 1 FROM `{$wpdb->prefix}learndash_user_activity` AS a WHERE a.user_id = {$s}.user_id AND a.post_id = {$s}.course_id AND a.course_id = {$s}.course_id AND a.activity_type = 'course' AND a.activity_status = 1 AND a.activity_completed > 0{$range}";
	}

	/**
	 * Contacts by the state of their access to the picked courses: enrolled, completed, or enrolled and not completed.
	 *
	 * @param string $condition One of `wc_ld_enrolled`, `wc_ld_completed`, `wc_ld_not_completed`.
	 * @param string $filter_name The row's field.
	 * @param array  $filter_value Course ids.
	 * @param array  $full_filter The whole row: `operator` and the timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function learndash_course_match( $condition, $filter_name, $filter_value, $full_filter ) {
		global $wpdb;

		$values      = (array) $filter_value;
		$full_filter = (array) $full_filter;
		$completed   = 'wc_ld_completed' === $condition;
		if ( ! $this->learndash_ready( 'wc_ld_enrolled' !== $condition ) || self::LEARNDASH_FILTERS[ $condition ] !== $filter_name || '' !== $this->learndash_row_problem( $condition, $values, $full_filter ) ) {
			return '';
		}

		$window = $this->purchase_window( $full_filter, $completed ? self::learndash_time( 'a.activity_completed' ) : self::learndash_time( 's.at' ), false );
		$list   = array();
		foreach ( array_unique( array_map( 'absint', $values ) ) as $course ) {
			$access = $this->learndash_access_rows( array( $course ) );
			$sql    = 'SELECT ' . self::lms_email() . " FROM ( {$access} ) AS s INNER JOIN `{$wpdb->users}` AS u ON u.ID = s.user_id WHERE s.course_id = {$course}";
			if ( $completed ) {
				$sql .= ' AND EXISTS ( ' . $this->learndash_completion_exists( $window ) . ' )';
			} else {
				$sql .= $window;
				$sql .= 'wc_ld_not_completed' === $condition ? ' AND NOT EXISTS ( ' . $this->learndash_completion_exists() . ' )' : '';
			}
			$list[] = $sql;
		}

		return self::email_lists_match( $list, $full_filter['operator'], false );
	}

	private function wc_ld_enrolled( $filter_name, $filter_value, $full_filter = array() ) {
		return $this->learndash_course_match( 'wc_ld_enrolled', $filter_name, $filter_value, $full_filter );
	}

	private function wc_ld_completed( $filter_name, $filter_value, $full_filter = array() ) {
		return $this->learndash_course_match( 'wc_ld_completed', $filter_name, $filter_value, $full_filter );
	}

	private function wc_ld_not_completed( $filter_name, $filter_value, $full_filter = array() ) {
		return $this->learndash_course_match( 'wc_ld_not_completed', $filter_name, $filter_value, $full_filter );
	}

	/**
	 * Contacts who are in the picked LearnDash groups, by the exact key of each group.
	 *
	 * @param string $filter_name Field name. Only `ld_group` is served.
	 * @param array  $filter_value Group ids.
	 * @param array  $full_filter The whole row: `operator`.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_ld_group( $filter_name, $filter_value, $full_filter = array() ) {
		global $wpdb;

		$values      = (array) $filter_value;
		$full_filter = (array) $full_filter;
		if ( ! $this->learndash_ready() || 'ld_group' !== $filter_name || '' !== $this->learndash_row_problem( 'wc_ld_group', $values, $full_filter ) ) {
			return '';
		}

		$list = array();
		foreach ( array_unique( array_map( 'absint', $values ) ) as $group ) {
			$list[] = 'SELECT ' . self::lms_email() . " FROM `{$wpdb->usermeta}` AS um INNER JOIN `{$wpdb->users}` AS u ON u.ID = um.user_id WHERE um.meta_key = 'learndash_group_users_{$group}'";
		}

		return self::email_lists_match( $list, $full_filter['operator'], false );
	}

	/**
	 * The progress LearnDash shows: the completed lessons and topics over the course's lessons and topics,
	 * cut down to a whole number (2 of 3 is 66).
	 *
	 * @param int $finished Steps finished.
	 * @param int $total Steps the course holds.
	 * @return int 0 to 100.
	 * @since 1.33.0
	 */
	private static function learndash_progress_of( $finished, $total ) {
		return $total < 1 ? 0 : min( 100, (int) floor( ( $finished * 100 ) / $total ) );
	}

	/**
	 * Contacts by how far through a LearnDash course they are. Only learners with access count.
	 *
	 * The steps are the lessons and topics that carry the course's `ld_course_{id}` meta. A drafted step counts,
	 * as it does in LearnDash, and quizzes do not. A step is finished when the learner has a complete activity
	 * row for it in this course. A learner whose course is marked complete is at 100, as LearnDash keeps showing
	 * them even after steps are added. The comparison becomes ranges of the finished count, worked out here in PHP.
	 *
	 * @param string $filter_name Field name. Only `ld_progress` is served.
	 * @param array  $filter_value Unused: the course is a key of the row.
	 * @param array  $full_filter The whole row: `course`, `number_operator`, `number` and `number_end`.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_ld_progress( $filter_name, $filter_value, $full_filter = array() ) {
		global $wpdb;

		$full_filter = (array) $full_filter;
		if ( ! $this->learndash_ready( true ) || 'ld_progress' !== $filter_name || '' !== $this->learndash_row_problem( 'wc_ld_progress', array(), $full_filter ) ) {
			return '';
		}

		$course = (int) $full_filter['course'];
		$steps  = array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT p.ID FROM `{$wpdb->posts}` AS p INNER JOIN `{$wpdb->postmeta}` AS m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_type IN ( 'sfwd-lessons', 'sfwd-topic' ) AND p.post_status NOT IN ( 'trash', 'auto-draft' )",
					'ld_course_' . $course
				)
			)
		);
		$total  = count( $steps );

		$ranges = array();
		for ( $finished = 0; $finished <= $total; $finished++ ) {
			if ( ! self::lms_progress_passes( self::learndash_progress_of( $finished, $total ), $full_filter ) ) {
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

		// A completed course is 100, whatever the steps are now.
		$done_ok = self::lms_progress_passes( 100, $full_filter );
		$matches = array();
		if ( $done_ok ) {
			$matches[] = 'e.done = 1';
		}
		if ( $tests ) {
			$matches[] = 'e.done = 0 AND ( ' . implode( ' OR ', $tests ) . ' )';
		}
		if ( ! $matches ) {
			return '';
		}

		$finished = $steps
			? "SELECT a.user_id, COUNT( DISTINCT a.post_id ) AS finished FROM `{$wpdb->prefix}learndash_user_activity` AS a WHERE a.course_id = {$course} AND a.activity_type IN ( 'lesson', 'topic' ) AND a.activity_status = 1 AND a.activity_completed > 0 AND a.post_id IN ( " . implode( ', ', $steps ) . ' ) GROUP BY a.user_id'
			: 'SELECT 0 AS user_id, 0 AS finished FROM DUAL WHERE 1 = 0';

		$people = 'SELECT s.user_id, s.course_id, EXISTS ( ' . $this->learndash_completion_exists( '', 's' ) . ' ) AS done FROM ( ' . $this->learndash_access_rows( array( $course ) ) . ' ) AS s';

		return 'c1.email IN ( SELECT ' . self::lms_email() . " FROM ( {$people} ) AS e INNER JOIN `{$wpdb->users}` AS u ON u.ID = e.user_id LEFT JOIN ( {$finished} ) AS f ON f.user_id = e.user_id WHERE e.course_id = {$course} AND ( " . implode( ' ) OR ( ', $matches ) . ' ) )';
	}

	/**
	 * Contacts with access to a course, not completed, with access for at least N days, and no activity in that
	 * course since: no lesson, topic or quiz touched. A learner with no activity at all counts from the day they
	 * got access. N counts calendar days back from the start of today in site time. No course picked means every
	 * course.
	 *
	 * @param string $filter_name Field name. Only `ld_inactive` is served.
	 * @param array  $filter_value Course ids, or none for every course.
	 * @param array  $full_filter The whole row: `operator` (`any` or `none`) and `days`.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_ld_inactive( $filter_name, $filter_value, $full_filter = array() ) {
		global $wpdb;

		$values      = array_unique( array_map( 'absint', (array) $filter_value ) );
		$full_filter = (array) $full_filter;
		if ( ! $this->learndash_ready( true ) || 'ld_inactive' !== $filter_name || '' !== $this->learndash_row_problem( 'wc_ld_inactive', (array) $filter_value, $full_filter ) ) {
			return '';
		}

		$access = $this->learndash_access_rows( $values ? $values : $this->learndash_all_courses() );
		if ( '' === $access ) {
			return '';
		}

		$cutoff = ( new \DateTime( 'today', wp_timezone() ) )->modify( '-' . (int) $full_filter['days'] . ' days' )->getTimestamp();
		$list   = 'SELECT ' . self::lms_email() . " FROM ( {$access} ) AS s INNER JOIN `{$wpdb->users}` AS u ON u.ID = s.user_id WHERE s.at > 0 AND " . $wpdb->prepare( 's.at <= %d', $cutoff )
			. ' AND NOT EXISTS ( ' . $this->learndash_completion_exists() . ' )'
			. " AND NOT EXISTS ( SELECT 1 FROM `{$wpdb->prefix}learndash_user_activity` AS b WHERE b.user_id = s.user_id AND b.course_id = s.course_id AND b.activity_type <> 'access' AND " . $wpdb->prepare( 'b.activity_updated >= %d', $cutoff ) . ' )';

		return self::email_lists_match( array( $list ), $full_filter['operator'], false );
	}

	/**
	 * Contacts by the day they first got access to any of the picked courses (every course when none is picked).
	 * Direct access has its own date. Access that comes only through a group uses the time the course joined the
	 * group, as LearnDash does. The day is in site time.
	 *
	 * @param string $field One of the `LEARNDASH_DATES`.
	 * @param string $condition The row's operator.
	 * @param array  $values The day or the number of days.
	 * @param array  $full_filter The whole row: `courses` holds the optional picks and `endDate` the last day.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function learndash_date_match( $field, $condition, array $values, array $full_filter ) {
		global $wpdb;

		$bounds  = $this->learndash_ready() ? $this->date_bounds( self::LEARNDASH_DATES[ $field ], $condition, $values, $full_filter ) : null;
		$courses = $this->tutor_date_courses( $full_filter );
		if ( null === $bounds || null === $courses ) {
			return '';
		}

		$access = $this->learndash_access_rows( $courses ? $courses : $this->learndash_all_courses() );
		if ( '' === $access ) {
			return '';
		}

		// The bounds are GMT moments, the stored times are unix times.
		$test = ' AND m.at > 0' . ( '' === $bounds[0] ? '' : $wpdb->prepare( ' AND m.at >= %d', strtotime( $bounds[0] . ' UTC' ) ) ) . ( '' === $bounds[1] ? '' : $wpdb->prepare( ' AND m.at <= %d', strtotime( $bounds[1] . ' UTC' ) ) );

		return 'c1.email IN ( SELECT ' . self::lms_email() . " FROM ( SELECT s.user_id AS user_id, MIN( s.at ) AS at FROM ( {$access} ) AS s GROUP BY s.user_id ) AS m INNER JOIN `{$wpdb->users}` AS u ON u.ID = m.user_id WHERE 1 = 1{$test} )";
	}
}
