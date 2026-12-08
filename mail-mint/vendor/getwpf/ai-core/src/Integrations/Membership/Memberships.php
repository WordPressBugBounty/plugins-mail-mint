<?php
/**
 * Membership data across active plugins (toolset getwpf.membership, Pro).
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Integrations\Membership;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\People\People;

/**
 * Membership queries.
 */
final class Memberships {

	/**
	 * Active adapters by id.
	 *
	 * @return Adapter[]
	 */
	public static function adapters(): array {
		/**
		 * Membership adapters. Add one for another plugin.
		 *
		 * @param Adapter[] $adapters Adapters.
		 */
		$all = apply_filters( 'getwpf_ai/membership_adapters', array( new MemberPress(), new WcMemberships(), new BuddyPress(), new CreatorLms() ) );
		$out = array();
		foreach ( (array) $all as $adapter ) {
			if ( $adapter instanceof Adapter && $adapter->active() ) {
				$out[ $adapter->id() ] = $adapter;
			}
		}
		return $out;
	}

	/**
	 * Whether any membership plugin is active.
	 *
	 * @return bool
	 */
	public static function active(): bool {
		return ! empty( self::adapters() );
	}

	/**
	 * Who may read membership data.
	 *
	 * @return bool
	 */
	public static function canRead(): bool {
		return current_user_can( 'list_users' );
	}

	/**
	 * Levels of every source.
	 *
	 * @return array
	 */
	public static function listLevels(): array {
		$rows = array();
		foreach ( self::adapters() as $adapter ) {
			$rows = array_merge( $rows, $adapter->levels() );
		}
		return array( 'levels' => $rows );
	}

	/**
	 * A person's memberships.
	 *
	 * @param array $input person.
	 * @return array|\WP_Error
	 */
	public static function listMemberships( array $input ) {
		$identity = People::resolve( isset( $input['person'] ) ? $input['person'] : array() );
		if ( is_wp_error( $identity ) ) {
			return $identity;
		}
		$rows = array();
		if ( ! empty( $identity['user_id'] ) ) {
			foreach ( self::adapters() as $adapter ) {
				$rows = array_merge( $rows, $adapter->memberships( (int) $identity['user_id'] ) );
			}
		}
		return array(
			'person'      => $identity,
			'memberships' => $rows,
		);
	}

	/**
	 * Members of a level.
	 *
	 * @param array $input level_id, source, status, page, per_page.
	 * @return array|\WP_Error
	 */
	public static function listMembers( array $input ) {
		$adapters = self::adapters();
		$source   = (string) ( isset( $input['source'] ) ? $input['source'] : '' );
		$level    = (int) ( isset( $input['level_id'] ) ? $input['level_id'] : 0 );
		$adapter  = null;
		foreach ( $adapters as $id => $candidate ) {
			if ( ( '' === $source || $id === $source ) && in_array( $level, array_column( $candidate->levels(), 'id' ), true ) ) {
				$adapter = $candidate;
				break;
			}
		}
		if ( ! $adapter ) {
			return new \WP_Error( 'not_found', sprintf( 'Membership level %d not found. Use getwpf/list-membership-levels.', $level ) );
		}
		$status = sanitize_key( (string) ( isset( $input['status'] ) ? $input['status'] : '' ) );
		$rows   = array();
		foreach ( $adapter->members( $level ) as $user_id => $state ) {
			if ( '' !== $status && $state['status'] !== $status ) {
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
			'level_id' => $level,
			'source'   => $adapter->id(),
			'members'  => array_slice( $rows, ( $page - 1 ) * $per_page, $per_page ),
			'total'    => count( $rows ),
			'page'     => $page,
			'per_page' => $per_page,
			'has_more' => $page * $per_page < count( $rows ),
		);
	}
}
