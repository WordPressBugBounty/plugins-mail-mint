<?php
/**
 * Tutor LMS.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Integrations\Lms;

defined( 'ABSPATH' ) || exit;

/**
 * Tutor LMS adapter: enrollments are `tutor_enrolled` posts (author = student,
 * parent = course).
 */
final class Tutor implements Adapter {

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function id(): string {
		return 'tutor';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return bool
	 */
	public function active(): bool {
		return function_exists( 'tutor_utils' ) && function_exists( 'tutor' );
	}

	/**
	 * Course post type.
	 *
	 * @return string
	 */
	private function postType(): string {
		return (string) tutor()->course_post_type;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $search Search.
	 * @param int    $limit  Limit.
	 * @return array
	 */
	public function courses( string $search, int $limit ): array {
		return Lms::postCourses( $this->postType(), $search, $limit, $this->id() );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $course_id Course.
	 * @return bool
	 */
	public function owns( int $course_id ): bool {
		return get_post_type( $course_id ) === $this->postType();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $user_id User.
	 * @return array
	 */
	public function enrollments( int $user_id ): array {
		$rows = array();
		foreach ( $this->enrolledPosts( array( 'author' => $user_id ) ) as $post ) {
			$course = (int) $post->post_parent;
			$rows[] = array(
				'lms'       => $this->id(),
				'course_id' => $course,
				'course'    => get_the_title( $course ),
			) + $this->state( $post, $course, $user_id );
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
		$rows = array();
		foreach ( $this->enrolledPosts( array( 'post_parent' => $course_id ) ) as $post ) {
			$rows[ (int) $post->post_author ] = $this->state( $post, $course_id, (int) $post->post_author );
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
		if ( tutor_utils()->is_enrolled( $course_id, $user_id ) ) {
			return new \WP_Error( 'already_enrolled', 'The person is already enrolled in this course.' );
		}
		$id = tutor_utils()->do_enroll( $course_id, 0, $user_id );
		return $id ? true : new \WP_Error( 'enroll_failed', 'Tutor LMS did not enroll the person.' );
	}

	/**
	 * Enrollment posts.
	 *
	 * @param array $args Query args.
	 * @return \WP_Post[]
	 */
	private function enrolledPosts( array $args ): array {
		return get_posts(
			$args + array(
				'post_type'   => 'tutor_enrolled',
				'post_status' => 'any',
				'numberposts' => 500,
			)
		);
	}

	/**
	 * Status and progress of one enrollment.
	 *
	 * @param \WP_Post $post    Enrollment.
	 * @param int      $course  Course.
	 * @param int      $user_id User.
	 * @return array
	 */
	private function state( $post, int $course, int $user_id ): array {
		$completed = tutor_utils()->is_completed_course( $course, $user_id );
		$status    = 'completed' === $post->post_status ? 'enrolled' : (string) $post->post_status;
		return array(
			'status'       => $completed ? 'completed' : $status,
			'progress'     => (int) tutor_utils()->get_course_completed_percent( $course, $user_id ),
			'enrolled_at'  => mysql2date( 'Y-m-d', $post->post_date ),
			'completed_at' => is_object( $completed ) && ! empty( $completed->completion_date ) ? mysql2date( 'Y-m-d', $completed->completion_date ) : null,
		);
	}
}
