<?php
/**
 * CreatorLMS.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Integrations\Lms;

defined( 'ABSPATH' ) || exit;

/**
 * CreatorLMS adapter: enrollments live in {prefix}crlms_user_enrollment.
 */
final class CreatorLms implements Adapter {

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function id(): string {
		return 'creatorlms';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return bool
	 */
	public function active(): bool {
		return post_type_exists( 'crlms-course' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $search Search.
	 * @param int    $limit  Limit.
	 * @return array
	 */
	public function courses( string $search, int $limit ): array {
		return Lms::postCourses( 'crlms-course', $search, $limit, $this->id() );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $course_id Course.
	 * @return bool
	 */
	public function owns( int $course_id ): bool {
		return 'crlms-course' === get_post_type( $course_id );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $user_id User.
	 * @return array
	 */
	public function enrollments( int $user_id ): array {
		$rows = array();
		foreach ( $this->query( 'user_id', $user_id ) as $row ) {
			$rows[] = array(
				'lms'       => $this->id(),
				'course_id' => (int) $row['course_id'],
				'course'    => get_the_title( (int) $row['course_id'] ),
			) + $this->state( $row );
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
		foreach ( $this->query( 'course_id', $course_id ) as $row ) {
			$rows[ (int) $row['user_id'] ] = $this->state( $row );
		}
		return $rows;
	}

	/**
	 * Enroll through CreatorLMS' own manual-enroll REST route, so its
	 * checks and hooks run.
	 *
	 * @param int $user_id   User.
	 * @param int $course_id Course.
	 * @return true|\WP_Error
	 */
	public function enroll( int $user_id, int $course_id ) {
		if ( ! function_exists( 'rest_get_server' ) ) {
			return new \WP_Error( 'unavailable', 'REST API unavailable.' );
		}
		foreach ( array_keys( rest_get_server()->get_routes() ) as $route ) {
			if ( false !== strpos( $route, '/(?P<id>\d+)/enroll' ) && false !== stripos( $route, 'creator' ) && false !== strpos( $route, 'course' ) ) {
				$request = new \WP_REST_Request( 'POST', str_replace( '(?P<id>\d+)', (string) $course_id, $route ) );
				$request->set_param( 'student_id', $user_id );
				$response = rest_do_request( $request );
				$data     = $response->get_data();
				if ( $response->is_error() ) {
					return $response->as_error();
				}
				if ( is_array( $data ) && isset( $data['success'] ) && ! $data['success'] ) {
					return new \WP_Error( 'enroll_failed', isset( $data['message'] ) ? (string) $data['message'] : 'CreatorLMS did not enroll the person.' );
				}
				return true;
			}
		}
		return new \WP_Error( 'unavailable', 'CreatorLMS enrollment route not found.' );
	}

	/**
	 * Enrollment rows.
	 *
	 * @param string $column user_id|course_id.
	 * @param int    $value  Id.
	 * @return array
	 */
	private function query( string $column, int $value ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'crlms_user_enrollment';
		$sql   = 'user_id' === $column
			? "SELECT * FROM {$table} WHERE user_id = %d AND course_id > 0 ORDER BY id DESC LIMIT 500"
			: "SELECT * FROM {$table} WHERE course_id = %d ORDER BY id DESC LIMIT 2000";
		$rows  = $wpdb->get_results( $wpdb->prepare( $sql, $value ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Status and progress of a row.
	 *
	 * @param array $row Row.
	 * @return array
	 */
	private function state( array $row ): array {
		$progress  = (string) $row['progress'];
		$completed = 'completed' === $progress;
		if ( ! $completed && class_exists( '\\CreatorLms\\Data\\Student' ) ) {
			try {
				$student = new \CreatorLms\Data\Student( (int) $row['user_id'] );
				$percent = (int) $student->get_course_progress_percentage( (int) $row['course_id'] );
			} catch ( \Throwable $e ) {
				$percent = null;
			}
		} else {
			$percent = $completed ? 100 : ( is_numeric( $progress ) ? (int) $progress : null );
		}
		return array(
			'status'       => $completed ? 'completed' : (string) $row['status'],
			'progress'     => $percent,
			'enrolled_at'  => $row['start_date'] ? mysql2date( 'Y-m-d', $row['start_date'] ) : null,
			'completed_at' => $completed && $row['end_date'] ? mysql2date( 'Y-m-d', $row['end_date'] ) : null,
		);
	}
}
