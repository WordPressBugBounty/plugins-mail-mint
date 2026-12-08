<?php
/**
 * LMS data across the active LMS plugins (toolset getwpf.lms, Pro).
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Integrations\Lms;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\People\People;

/**
 * LMS queries.
 */
final class Lms {

	/**
	 * Active adapters by id.
	 *
	 * @return Adapter[]
	 */
	public static function adapters(): array {
		/**
		 * LMS adapters. Add one for another LMS plugin.
		 *
		 * @param Adapter[] $adapters Adapters.
		 */
		$all = apply_filters( 'getwpf_ai/lms_adapters', array( new Tutor(), new LearnDash(), new LifterLms(), new CreatorLms() ) );
		$out = array();
		foreach ( (array) $all as $adapter ) {
			if ( $adapter instanceof Adapter && $adapter->active() ) {
				$out[ $adapter->id() ] = $adapter;
			}
		}
		return $out;
	}

	/**
	 * Whether any LMS is active.
	 *
	 * @return bool
	 */
	public static function active(): bool {
		return ! empty( self::adapters() );
	}

	/**
	 * Who may read LMS data.
	 *
	 * @return bool
	 */
	public static function canRead(): bool {
		return current_user_can( 'manage_options' ) || current_user_can( 'edit_others_posts' );
	}

	/**
	 * Courses of a post type.
	 *
	 * @param string $post_type Post type.
	 * @param string $search    Search.
	 * @param int    $limit     Limit.
	 * @param string $lms       LMS id.
	 * @return array
	 */
	public static function postCourses( string $post_type, string $search, int $limit, string $lms ): array {
		$posts = get_posts(
			array(
				'post_type'   => $post_type,
				'post_status' => array( 'publish', 'private', 'draft' ),
				's'           => $search,
				'numberposts' => max( 1, $limit ),
				'orderby'     => 'title',
				'order'       => 'ASC',
			)
		);
		return array_map(
			static function ( $post ) use ( $lms ) {
				return array(
					'id'     => (int) $post->ID,
					'title'  => $post->post_title,
					'status' => $post->post_status,
					'lms'    => $lms,
				);
			},
			$posts
		);
	}

	/**
	 * List courses.
	 *
	 * @param array $input search, lms, limit.
	 * @return array
	 */
	public static function listCourses( array $input ): array {
		$limit = max( 1, min( 50, (int) ( isset( $input['limit'] ) ? $input['limit'] : 20 ) ) );
		$rows  = array();
		foreach ( self::pick( isset( $input['lms'] ) ? (string) $input['lms'] : '' ) as $adapter ) {
			$rows = array_merge( $rows, $adapter->courses( (string) ( isset( $input['search'] ) ? $input['search'] : '' ), $limit ) );
		}
		return array(
			'courses' => array_slice( $rows, 0, $limit ),
			'lms'     => array_keys( self::adapters() ),
		);
	}

	/**
	 * A person's enrollments.
	 *
	 * @param array $input person, lms.
	 * @return array|\WP_Error
	 */
	public static function listEnrollments( array $input ) {
		$identity = People::resolve( isset( $input['person'] ) ? $input['person'] : array() );
		if ( is_wp_error( $identity ) ) {
			return $identity;
		}
		if ( empty( $identity['user_id'] ) ) {
			return array(
				'person'      => $identity,
				'enrollments' => array(),
				'note'        => 'Course enrollments belong to WordPress accounts; this person has none.',
			);
		}
		$rows = array();
		foreach ( self::pick( isset( $input['lms'] ) ? (string) $input['lms'] : '' ) as $adapter ) {
			$rows = array_merge( $rows, $adapter->enrollments( (int) $identity['user_id'] ) );
		}
		return array(
			'person'      => $identity,
			'enrollments' => $rows,
		);
	}

	/**
	 * Enrollment and completion numbers of a course.
	 *
	 * @param array $input course_id.
	 * @return array|\WP_Error
	 */
	public static function courseStats( array $input ) {
		$adapter = self::owner( (int) ( isset( $input['course_id'] ) ? $input['course_id'] : 0 ) );
		if ( is_wp_error( $adapter ) ) {
			return $adapter;
		}
		$course   = (int) $input['course_id'];
		$students = $adapter->students( $course );
		$done     = 0;
		$sum      = 0;
		$counted  = 0;
		$statuses = array();
		foreach ( $students as $row ) {
			$statuses[ $row['status'] ] = isset( $statuses[ $row['status'] ] ) ? $statuses[ $row['status'] ] + 1 : 1;
			if ( 'completed' === $row['status'] ) {
				++$done;
			}
			if ( null !== $row['progress'] ) {
				$sum += (int) $row['progress'];
				++$counted;
			}
		}
		$total = count( $students );
		return array(
			'course_id'        => $course,
			'course'           => get_the_title( $course ),
			'lms'              => $adapter->id(),
			'enrolled'         => $total,
			'completed'        => $done,
			'completion_rate'  => $total ? round( 100 * $done / $total, 1 ) : 0,
			'average_progress' => $counted ? round( $sum / $counted, 1 ) : null,
			'by_status'        => $statuses,
		);
	}

	/**
	 * Students of a course.
	 *
	 * @param array $input course_id, status, page, per_page.
	 * @return array|\WP_Error
	 */
	public static function courseStudents( array $input ) {
		$adapter = self::owner( (int) ( isset( $input['course_id'] ) ? $input['course_id'] : 0 ) );
		if ( is_wp_error( $adapter ) ) {
			return $adapter;
		}
		$status = sanitize_key( (string) ( isset( $input['status'] ) ? $input['status'] : '' ) );
		$rows   = array();
		foreach ( $adapter->students( (int) $input['course_id'] ) as $user_id => $state ) {
			if ( '' !== $status && 'in_progress' !== $status && $state['status'] !== $status ) {
				continue;
			}
			if ( 'in_progress' === $status && ( 'completed' === $state['status'] || empty( $state['progress'] ) ) ) {
				continue;
			}
			$user   = get_userdata( (int) $user_id );
			$rows[] = array(
				'user_id' => (int) $user_id,
				'name'    => $user ? $user->display_name : '',
				'email'   => $user ? $user->user_email : '',
			) + $state;
		}
		$page     = max( 1, (int) ( isset( $input['page'] ) ? $input['page'] : 1 ) );
		$per_page = max( 1, min( 50, (int) ( isset( $input['per_page'] ) ? $input['per_page'] : 10 ) ) );
		return array(
			'course_id' => (int) $input['course_id'],
			'students'  => array_slice( $rows, ( $page - 1 ) * $per_page, $per_page ),
			'total'     => count( $rows ),
			'page'      => $page,
			'per_page'  => $per_page,
			'has_more'  => $page * $per_page < count( $rows ),
		);
	}

	/**
	 * Enroll a person in a course.
	 *
	 * @param array $input person, course_id.
	 * @return array|\WP_Error
	 */
	public static function enroll( array $input ) {
		$identity = People::resolve( isset( $input['person'] ) ? $input['person'] : array() );
		if ( is_wp_error( $identity ) ) {
			return $identity;
		}
		if ( empty( $identity['user_id'] ) ) {
			return new \WP_Error( 'no_account', 'This person has no WordPress account to enroll.' );
		}
		$adapter = self::owner( (int) ( isset( $input['course_id'] ) ? $input['course_id'] : 0 ) );
		if ( is_wp_error( $adapter ) ) {
			return $adapter;
		}
		$done = $adapter->enroll( (int) $identity['user_id'], (int) $input['course_id'] );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		return array(
			'enrolled'  => true,
			'user_id'   => (int) $identity['user_id'],
			'course_id' => (int) $input['course_id'],
			'course'    => get_the_title( (int) $input['course_id'] ),
			'lms'       => $adapter->id(),
		);
	}

	/**
	 * Adapters to query: one by id, or all.
	 *
	 * @param string $lms Id or ''.
	 * @return Adapter[]
	 */
	private static function pick( string $lms ): array {
		$adapters = self::adapters();
		return '' !== $lms && isset( $adapters[ $lms ] ) ? array( $adapters[ $lms ] ) : $adapters;
	}

	/**
	 * Adapter that owns a course.
	 *
	 * @param int $course_id Course.
	 * @return Adapter|\WP_Error
	 */
	private static function owner( int $course_id ) {
		foreach ( self::adapters() as $adapter ) {
			if ( $course_id && $adapter->owns( $course_id ) ) {
				return $adapter;
			}
		}
		return new \WP_Error( 'not_found', sprintf( 'Course %d not found in an active LMS. Use getwpf/list-courses.', $course_id ) );
	}
}
