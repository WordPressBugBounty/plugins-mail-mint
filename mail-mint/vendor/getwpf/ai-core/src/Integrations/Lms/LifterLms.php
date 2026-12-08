<?php
/**
 * LifterLMS.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Integrations\Lms;

defined( 'ABSPATH' ) || exit;

/**
 * LifterLMS adapter (LLMS_Student).
 */
final class LifterLms implements Adapter {

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function id(): string {
		return 'lifterlms';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return bool
	 */
	public function active(): bool {
		return function_exists( 'llms_get_student' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $search Search.
	 * @param int    $limit  Limit.
	 * @return array
	 */
	public function courses( string $search, int $limit ): array {
		return Lms::postCourses( 'course', $search, $limit, $this->id() );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $course_id Course.
	 * @return bool
	 */
	public function owns( int $course_id ): bool {
		return 'course' === get_post_type( $course_id ) && function_exists( 'llms_get_post' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $user_id User.
	 * @return array
	 */
	public function enrollments( int $user_id ): array {
		$student = llms_get_student( $user_id );
		if ( ! $student ) {
			return array();
		}
		$courses = $student->get_courses(
			array(
				'limit'  => 500,
				'status' => 'any',
			)
		);
		$rows    = array();
		foreach ( isset( $courses['results'] ) ? (array) $courses['results'] : array() as $course ) {
			$rows[] = array(
				'lms'       => $this->id(),
				'course_id' => (int) $course,
				'course'    => get_the_title( (int) $course ),
			) + $this->state( $student, (int) $course );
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
		if ( ! class_exists( 'LLMS_Student_Query' ) ) {
			return $rows;
		}
		$query = new \LLMS_Student_Query(
			array(
				'post_id'  => $course_id,
				'statuses' => array( 'enrolled', 'expired', 'cancelled' ),
				'per_page' => 2000,
			)
		);
		foreach ( $query->get_students() as $student ) {
			$rows[ (int) $student->get_id() ] = $this->state( $student, $course_id );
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
		return function_exists( 'llms_enroll_student' ) && llms_enroll_student( $user_id, $course_id, 'getwpf_ai' )
			? true
			: new \WP_Error( 'enroll_failed', 'LifterLMS did not enroll the person.' );
	}

	/**
	 * Status and progress.
	 *
	 * @param object $student LLMS_Student.
	 * @param int    $course  Course.
	 * @return array
	 */
	private function state( $student, int $course ): array {
		$done = $student->is_complete( $course, 'course' );
		return array(
			'status'       => $done ? 'completed' : (string) $student->get_enrollment_status( $course ),
			'progress'     => (int) $student->get_progress( $course, 'course' ),
			'enrolled_at'  => $student->get_enrollment_date( $course, 'enrolled', 'Y-m-d' ) ? $student->get_enrollment_date( $course, 'enrolled', 'Y-m-d' ) : null,
			'completed_at' => $done ? $student->get_completion_date( $course, 'Y-m-d' ) : null,
		);
	}
}
