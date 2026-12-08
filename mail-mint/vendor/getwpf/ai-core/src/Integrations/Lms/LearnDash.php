<?php
/**
 * LearnDash.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Integrations\Lms;

defined( 'ABSPATH' ) || exit;

/**
 * LearnDash adapter (LearnDash's public functions).
 */
final class LearnDash implements Adapter {

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function id(): string {
		return 'learndash';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return bool
	 */
	public function active(): bool {
		return function_exists( 'learndash_user_get_enrolled_courses' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $search Search.
	 * @param int    $limit  Limit.
	 * @return array
	 */
	public function courses( string $search, int $limit ): array {
		return Lms::postCourses( 'sfwd-courses', $search, $limit, $this->id() );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $course_id Course.
	 * @return bool
	 */
	public function owns( int $course_id ): bool {
		return 'sfwd-courses' === get_post_type( $course_id );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $user_id User.
	 * @return array
	 */
	public function enrollments( int $user_id ): array {
		$rows = array();
		foreach ( (array) learndash_user_get_enrolled_courses( $user_id, array(), true ) as $course ) {
			$rows[] = array(
				'lms'       => $this->id(),
				'course_id' => (int) $course,
				'course'    => get_the_title( (int) $course ),
			) + $this->state( $user_id, (int) $course );
		}
		return $rows;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $course_id Course.
	 * @return array
	 */
	public function students( int $course_id ): array {
		$rows  = array();
		$query = function_exists( 'learndash_get_users_for_course' ) ? learndash_get_users_for_course( $course_id, array( 'number' => 2000 ), false ) : null;
		$ids   = is_object( $query ) && method_exists( $query, 'get_results' ) ? $query->get_results() : (array) $query;
		foreach ( $ids as $user_id ) {
			$user_id          = is_object( $user_id ) ? (int) $user_id->ID : (int) $user_id;
			$rows[ $user_id ] = $this->state( $user_id, $course_id );
		}
		return $rows;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $user_id   User.
	 * @param int $course_id Course.
	 * @return true|\WP_Error
	 */
	public function enroll( int $user_id, int $course_id ) {
		if ( ! function_exists( 'ld_update_course_access' ) ) {
			return new \WP_Error( 'unavailable', 'LearnDash enrollment is unavailable.' );
		}
		ld_update_course_access( $user_id, $course_id );
		return true;
	}

	/**
	 * Status and progress.
	 *
	 * @param int $user_id User.
	 * @param int $course  Course.
	 * @return array
	 */
	private function state( int $user_id, int $course ): array {
		$progress = function_exists( 'learndash_course_progress' ) ? learndash_course_progress(
			array(
				'user_id'   => $user_id,
				'course_id' => $course,
				'array'     => true,
			)
		) : array();
		$done     = function_exists( 'learndash_course_completed' ) && learndash_course_completed( $user_id, $course );
		$since    = function_exists( 'ld_course_access_from' ) ? (int) ld_course_access_from( $course, $user_id ) : 0;
		$finished = $done ? (int) get_user_meta( $user_id, 'course_completed_' . $course, true ) : 0;
		return array(
			'status'       => $done ? 'completed' : 'enrolled',
			'progress'     => is_array( $progress ) && isset( $progress['percentage'] ) ? (int) $progress['percentage'] : null,
			'enrolled_at'  => $since ? gmdate( 'Y-m-d', $since ) : null,
			'completed_at' => $finished ? gmdate( 'Y-m-d', $finished ) : null,
		);
	}
}
