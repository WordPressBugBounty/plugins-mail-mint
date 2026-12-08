<?php
/**
 * One LMS plugin, as the LMS tools read it.
 *
 * Course rows: { id, title, lms }.
 * Enrollment rows: { lms, course_id, course, status (enrolled|completed|cancelled|...), progress (0-100|null), enrolled_at, completed_at }.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Integrations\Lms;

defined( 'ABSPATH' ) || exit;

/**
 * LMS adapter.
 */
interface Adapter {

	/**
	 * Slug: tutor, learndash, lifterlms, creatorlms.
	 *
	 * @return string
	 */
	public function id(): string;

	/**
	 * Whether the plugin is active.
	 *
	 * @return bool
	 */
	public function active(): bool;

	/**
	 * Courses, optionally matching a search.
	 *
	 * @param string $search Search text.
	 * @param int    $limit  Most rows.
	 * @return array
	 */
	public function courses( string $search, int $limit ): array;

	/**
	 * Whether a course id belongs to this LMS.
	 *
	 * @param int $course_id Course.
	 * @return bool
	 */
	public function owns( int $course_id ): bool;

	/**
	 * A user's enrollments.
	 *
	 * @param int $user_id User.
	 * @return array
	 */
	public function enrollments( int $user_id ): array;

	/**
	 * User ids enrolled in a course, with status.
	 *
	 * @param int $course_id Course.
	 * @return array user_id => { status, progress, enrolled_at, completed_at }
	 */
	public function students( int $course_id ): array;

	/**
	 * Enroll a user.
	 *
	 * @param int $user_id   User.
	 * @param int $course_id Course.
	 * @return true|\WP_Error
	 */
	public function enroll( int $user_id, int $course_id );
}
