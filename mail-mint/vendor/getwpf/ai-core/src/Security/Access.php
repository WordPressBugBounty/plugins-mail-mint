<?php
/**
 * Who may use the AI assistant: the `getwpf_ai_use` capability (spec §5.4).
 *
 * The capability is granted at runtime through `user_has_cap`, not written
 * into roles, so nothing is left in the database on uninstall:
 *
 * - users with manage_options (administrators) always have it;
 * - users of the roles chosen on the Access screen have it;
 * - a role or user that explicitly denies the capability keeps it denied.
 *
 * It gates the assistant routes and every AI tool call (copilot and MCP),
 * in addition to each tool's own capability.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Security;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Settings\Settings;

/**
 * Assistant access.
 */
final class Access {

	/**
	 * The capability.
	 */
	const CAP = 'getwpf_ai_use';

	/**
	 * Roles with access by default.
	 */
	const DEFAULT_ROLES = array( 'administrator' );

	/**
	 * Hook the runtime grant.
	 *
	 * @return void
	 */
	public static function register() {
		add_filter( 'user_has_cap', array( __CLASS__, 'grant' ), 10, 4 );
	}

	/**
	 * `user_has_cap` callback: add getwpf_ai_use for admins and chosen roles.
	 *
	 * @param array    $allcaps Capabilities the user has.
	 * @param string[] $caps    Primitive capabilities being checked.
	 * @param array    $args    has_cap() arguments.
	 * @param object   $user    WP_User.
	 * @return array
	 */
	public static function grant( $allcaps, $caps, $args, $user ) {
		if ( ! is_array( $allcaps ) || ! in_array( self::CAP, (array) $caps, true ) ) {
			return $allcaps;
		}
		if ( array_key_exists( self::CAP, $allcaps ) ) {
			return $allcaps; // Explicitly granted or denied on the role or user.
		}
		if ( ! empty( $allcaps['manage_options'] ) ) {
			$allcaps[ self::CAP ] = true;
			return $allcaps;
		}
		$roles = is_object( $user ) && isset( $user->roles ) ? (array) $user->roles : array();
		if ( array_intersect( $roles, self::roles() ) ) {
			$allcaps[ self::CAP ] = true;
		}
		return $allcaps;
	}

	/**
	 * Roles chosen on the Access screen (administrator always included).
	 *
	 * @return string[]
	 */
	public static function roles(): array {
		$all   = Settings::all();
		$roles = isset( $all['access']['roles'] ) && is_array( $all['access']['roles'] ) ? $all['access']['roles'] : self::DEFAULT_ROLES;
		$roles = array_values( array_unique( array_merge( self::DEFAULT_ROLES, array_filter( $roles, 'is_string' ) ) ) );
		return $roles;
	}

	/**
	 * Save the roles with access. Unknown roles are dropped.
	 *
	 * @param string[] $roles Role slugs.
	 * @return string[] Saved roles.
	 */
	public static function setRoles( array $roles ): array {
		$known = self::availableRoles();
		$roles = array_values(
			array_filter(
				$roles,
				static function ( $role ) use ( $known ) {
					return is_string( $role ) && ( ! $known || isset( $known[ $role ] ) );
				}
			)
		);

		$all                    = Settings::all();
		$all['access']['roles'] = array_values( array_unique( array_merge( self::DEFAULT_ROLES, $roles ) ) );
		Settings::save( $all );
		return self::roles();
	}

	/**
	 * Roles on this site: slug => name.
	 *
	 * @return array<string, string>
	 */
	public static function availableRoles(): array {
		if ( ! function_exists( 'wp_roles' ) ) {
			return array();
		}
		$names = wp_roles()->get_names();
		return is_array( $names ) ? array_map( 'strval', $names ) : array();
	}

	/**
	 * Whether a user may use the assistant (0 = current user).
	 *
	 * @param int $user_id User id.
	 * @return bool
	 */
	public static function canUse( int $user_id = 0 ): bool {
		if ( $user_id > 0 ) {
			return function_exists( 'user_can' ) && user_can( $user_id, self::CAP );
		}
		return function_exists( 'current_user_can' ) && current_user_can( self::CAP );
	}

	/**
	 * Error for a user without access.
	 *
	 * @return \WP_Error
	 */
	public static function denied(): \WP_Error {
		return new \WP_Error(
			'ai_access_denied',
			__( 'You do not have access to the AI assistant. A site admin can grant it on the AI Access screen.', 'getwpf-ai' ),
			array( 'status' => 403 )
		);
	}
}
