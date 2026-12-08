<?php
/**
 * BuddyPress / BuddyBoss groups.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Integrations\Membership;

defined( 'ABSPATH' ) || exit;

/**
 * Groups as membership levels (BuddyBoss shares the BuddyPress API).
 */
final class BuddyPress implements Adapter {

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function id(): string {
		return 'buddypress-groups';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return bool
	 */
	public function active(): bool {
		return function_exists( 'groups_get_groups' ) && function_exists( 'bp_is_active' ) && bp_is_active( 'groups' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array
	 */
	public function levels(): array {
		$groups = groups_get_groups(
			array(
				'per_page'    => 200,
				'show_hidden' => true,
			)
		);
		$rows   = array();
		foreach ( isset( $groups['groups'] ) ? (array) $groups['groups'] : array() as $group ) {
			$rows[] = array(
				'id'     => (int) $group->id,
				'name'   => $group->name,
				'source' => $this->id(),
			);
		}
		return $rows;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $user_id User.
	 * @return array
	 */
	public function memberships( int $user_id ): array {
		$ids  = groups_get_user_groups( $user_id );
		$rows = array();
		foreach ( isset( $ids['groups'] ) ? (array) $ids['groups'] : array() as $group_id ) {
			$group  = groups_get_group( (int) $group_id );
			$rows[] = array(
				'source'   => $this->id(),
				'level_id' => (int) $group_id,
				'level'    => $group ? $group->name : '',
				'status'   => groups_is_user_admin( $user_id, $group_id ) ? 'admin' : 'member',
				'start'    => null,
				'end'      => null,
			);
		}
		return $rows;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $level_id Group.
	 * @return array
	 */
	public function members( int $level_id ): array {
		$members = groups_get_group_members(
			array(
				'group_id'            => $level_id,
				'per_page'            => 2000,
				'exclude_admins_mods' => false,
			)
		);
		$rows    = array();
		foreach ( isset( $members['members'] ) ? (array) $members['members'] : array() as $member ) {
			$rows[ (int) $member->ID ] = array(
				'status' => ! empty( $member->is_admin ) ? 'admin' : 'member',
				'start'  => ! empty( $member->date_modified ) ? mysql2date( 'Y-m-d', $member->date_modified ) : null,
				'end'    => null,
			);
		}
		return $rows;
	}
}
