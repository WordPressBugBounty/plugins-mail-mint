<?php
/**
 * One membership plugin, as the membership tools read it.
 *
 * Level rows: { id, name, source }.
 * Membership rows: { source, level_id, level, status, start, end }.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Integrations\Membership;

defined( 'ABSPATH' ) || exit;

/**
 * Membership adapter.
 */
interface Adapter {

	/**
	 * Slug: memberpress, wc-memberships, buddypress, creatorlms.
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
	 * Membership levels (or groups).
	 *
	 * @return array
	 */
	public function levels(): array;

	/**
	 * A user's memberships.
	 *
	 * @param int $user_id User.
	 * @return array
	 */
	public function memberships( int $user_id ): array;

	/**
	 * Members of a level: user_id => { status, start, end }.
	 *
	 * @param int $level_id Level.
	 * @return array
	 */
	public function members( int $level_id ): array;
}
