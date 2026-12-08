<?php
/**
 * WordPress account of a person.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\People;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress user data.
 */
final class WordPressProvider implements PersonDataProvider {

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function id(): string {
		return 'wp-user';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return bool
	 */
	public function isAvailable(): bool {
		return current_user_can( 'list_users' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array $identity Identity.
	 * @return array
	 */
	public function summary( array $identity ): array {
		$user = empty( $identity['user_id'] ) ? false : get_userdata( (int) $identity['user_id'] );
		if ( ! $user ) {
			return array();
		}
		return array(
			'user_id'    => (int) $user->ID,
			'name'       => $user->display_name,
			'roles'      => array_values( (array) $user->roles ),
			'registered' => mysql2date( 'Y-m-d', $user->user_registered ),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string|null
	 */
	public function toolset() {
		return null;
	}
}
