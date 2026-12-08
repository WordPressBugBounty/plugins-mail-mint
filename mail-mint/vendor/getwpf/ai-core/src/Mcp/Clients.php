<?php
/**
 * MCP client registry: scopes, toolsets, revoke (spec §7.3, Pro).
 *
 * A client is one credential an external agent uses: an Application Password
 * or an OAuth grant of Mail Mint / WPFunnels. Clients are registered the
 * first time they call a tool (scope "full", all toolsets: no change for
 * existing connections) or created on the External agents screen.
 *
 * The effective permission of a call is the intersection of user capability,
 * policy (mcp column), client scope and client toolsets: restrict() only ever
 * makes a mode stricter. Scopes:
 *   read   read tier only
 *   write  read + write; destructive/egress follow the policy; admin off
 *   full   everything the policy allows
 *
 * Revoking deletes the Application Password or the OAuth grant, so the
 * credential stops working at authentication. Clients are revoked when their
 * user's password changes or the user loses access to the assistant.
 *
 * Scopes, toolsets and revoke apply only when `getwpf_ai/mcp_clients_enabled`
 * returns true (Pro, D3); in Free every connection keeps full scope.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Mcp;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Policy\Policy;
use GetWPF\AICore\Security\Access;
use GetWPF\AICore\Toolsets\Registry;

/**
 * Client registry.
 */
final class Clients {

	const OPTION = 'getwpf_ai_mcp_clients';

	const SCOPE_READ  = 'read';
	const SCOPE_WRITE = 'write';
	const SCOPE_FULL  = 'full';

	const SCOPES = array( self::SCOPE_READ, self::SCOPE_WRITE, self::SCOPE_FULL );

	const TYPE_APP_PASSWORD = 'app_password';
	const TYPE_OAUTH        = 'oauth';

	/**
	 * Toolset every client keeps (site context, people lookup).
	 */
	const CORE_TOOLSET = 'getwpf.core';

	/**
	 * Most clients kept; the oldest revoked ones go first.
	 */
	const MAX_CLIENTS = 200;

	/**
	 * Seconds between last_used writes for one client.
	 */
	const LAST_USED_EVERY = 60;

	/**
	 * Client of this request: array, false (none) or null (not resolved yet).
	 *
	 * @var array|false|null
	 */
	private static $current = null;

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'profile_update', array( __CLASS__, 'onProfileUpdate' ), 10, 2 );
		add_action( 'after_password_reset', array( __CLASS__, 'onPasswordReset' ) );
		add_action( 'set_user_role', array( __CLASS__, 'onRoleChange' ) );
		add_action( 'remove_user_role', array( __CLASS__, 'onRoleChange' ) );
		add_action( 'deleted_user', array( __CLASS__, 'forgetUser' ) );
	}

	/**
	 * Whether scoped clients are on (Pro).
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		return (bool) apply_filters( 'getwpf_ai/mcp_clients_enabled', false );
	}

	/**
	 * All clients, newest first.
	 *
	 * @return array[]
	 */
	public static function all(): array {
		$clients = get_option( self::OPTION, array() );
		$clients = is_array( $clients ) ? $clients : array();
		uasort(
			$clients,
			static function ( $a, $b ) {
				return (int) $b['created'] - (int) $a['created'];
			}
		);
		return $clients;
	}

	/**
	 * One client.
	 *
	 * @param string $id Client id.
	 * @return array|null
	 */
	public static function get( string $id ) {
		$clients = self::all();
		return isset( $clients[ $id ] ) ? $clients[ $id ] : null;
	}

	/**
	 * Client of the current request, registering it on first sight.
	 *
	 * @return array|null Null for a cookie session or the copilot.
	 */
	public static function current() {
		if ( null !== self::$current ) {
			return false === self::$current ? null : self::$current;
		}
		$identity = self::identify();
		if ( null === $identity ) {
			self::$current = false;
			return null;
		}

		$clients = self::all();
		$id      = $identity['id'];
		if ( ! isset( $clients[ $id ] ) ) {
			$clients[ $id ] = self::record( $identity );
		}
		if ( time() - (int) $clients[ $id ]['last_used'] > self::LAST_USED_EVERY ) {
			$clients[ $id ]['last_used'] = time();
			self::save( $clients );
		}
		self::$current = $clients[ $id ];
		return self::$current;
	}

	/**
	 * Forget the resolved client (tests, user switch).
	 *
	 * @return void
	 */
	public static function reset() {
		self::$current = null;
	}

	/**
	 * Who is calling: an Application Password or an OAuth grant.
	 *
	 * @return array|null { id, type, plugin, ref, user_id, name }
	 */
	private static function identify() {
		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( $user_id <= 0 ) {
			return null;
		}

		/**
		 * OAuth grant that authenticated this request, supplied by the plugin
		 * that issued the token.
		 *
		 * @param array|null $client { plugin, grant, name, user_id } or null.
		 */
		$oauth = apply_filters( 'getwpf_ai/mcp_oauth_client', null );
		if ( is_array( $oauth ) && ! empty( $oauth['plugin'] ) && ! empty( $oauth['grant'] ) && (int) $oauth['user_id'] === $user_id ) {
			return array(
				'id'      => 'oauth:' . sanitize_key( $oauth['plugin'] ) . ':' . sanitize_key( $oauth['grant'] ),
				'type'    => self::TYPE_OAUTH,
				'plugin'  => sanitize_key( $oauth['plugin'] ),
				'ref'     => sanitize_key( $oauth['grant'] ),
				'user_id' => $user_id,
				'name'    => isset( $oauth['name'] ) ? (string) $oauth['name'] : '',
			);
		}

		$uuid = function_exists( 'rest_get_authenticated_app_password' ) ? rest_get_authenticated_app_password() : null;
		if ( ! empty( $uuid ) && class_exists( '\WP_Application_Passwords' ) ) {
			$item = \WP_Application_Passwords::get_user_application_password( $user_id, $uuid );
			return array(
				'id'      => 'app:' . $uuid,
				'type'    => self::TYPE_APP_PASSWORD,
				'plugin'  => '',
				'ref'     => (string) $uuid,
				'user_id' => $user_id,
				'name'    => is_array( $item ) && isset( $item['name'] ) ? (string) $item['name'] : '',
			);
		}
		return null;
	}

	/**
	 * New registry row.
	 *
	 * @param array $identity Identity.
	 * @param array $extra    Scope, toolsets, created_via.
	 * @return array
	 */
	private static function record( array $identity, array $extra = array() ): array {
		return array(
			'id'          => $identity['id'],
			'type'        => $identity['type'],
			'plugin'      => $identity['plugin'],
			'ref'         => $identity['ref'],
			'user_id'     => (int) $identity['user_id'],
			'name'        => '' !== $identity['name'] ? $identity['name'] : __( 'Unnamed client', 'getwpf-ai' ),
			'scope'       => isset( $extra['scope'] ) ? $extra['scope'] : self::SCOPE_FULL,
			'toolsets'    => isset( $extra['toolsets'] ) ? $extra['toolsets'] : array(),
			'rate_limit'  => isset( $extra['rate_limit'] ) ? (int) $extra['rate_limit'] : 0,
			'created_via' => isset( $extra['created_via'] ) ? $extra['created_via'] : 'first_use',
			'created'     => time(),
			'last_used'   => 0,
			'revoked'     => 0,
		);
	}

	/**
	 * Store the registry.
	 *
	 * @param array $clients Clients.
	 * @return void
	 */
	private static function save( array $clients ) {
		if ( count( $clients ) > self::MAX_CLIENTS ) {
			uasort(
				$clients,
				static function ( $a, $b ) {
					// Active before revoked, then newest first.
					if ( (bool) $a['revoked'] !== (bool) $b['revoked'] ) {
						return $a['revoked'] ? 1 : -1;
					}
					return (int) $b['created'] - (int) $a['created'];
				}
			);
			$clients = array_slice( $clients, 0, self::MAX_CLIENTS, true );
		}
		update_option( self::OPTION, $clients, false );
	}

	/**
	 * Create a client with a new Application Password.
	 *
	 * @param array $args { name, user_id, scope, toolsets, rate_limit }.
	 * @return array|\WP_Error { client, password }
	 */
	public static function create( array $args ) {
		if ( ! class_exists( '\WP_Application_Passwords' ) || ! wp_is_application_passwords_available() ) {
			return new \WP_Error( 'app_passwords_unavailable', __( 'Application Passwords are turned off on this site.', 'getwpf-ai' ), array( 'status' => 400 ) );
		}
		$name    = isset( $args['name'] ) ? sanitize_text_field( (string) $args['name'] ) : '';
		$user_id = isset( $args['user_id'] ) ? (int) $args['user_id'] : (int) get_current_user_id();
		if ( '' === $name ) {
			return new \WP_Error( 'invalid_name', __( 'Give the client a name.', 'getwpf-ai' ), array( 'status' => 400 ) );
		}
		if ( ! get_userdata( $user_id ) || ! Access::canUse( $user_id ) ) {
			return new \WP_Error( 'invalid_user', __( 'That user cannot use the AI assistant.', 'getwpf-ai' ), array( 'status' => 400 ) );
		}

		$created = \WP_Application_Passwords::create_new_application_password( $user_id, array( 'name' => $name ) );
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		list( $password, $item ) = $created;

		$identity = array(
			'id'      => 'app:' . $item['uuid'],
			'type'    => self::TYPE_APP_PASSWORD,
			'plugin'  => '',
			'ref'     => $item['uuid'],
			'user_id' => $user_id,
			'name'    => $name,
		);
		$client   = self::record(
			$identity,
			array(
				'scope'       => self::sanitizeScope( isset( $args['scope'] ) ? $args['scope'] : self::SCOPE_READ ),
				'toolsets'    => self::sanitizeToolsets( isset( $args['toolsets'] ) ? $args['toolsets'] : array() ),
				'rate_limit'  => isset( $args['rate_limit'] ) ? max( 0, (int) $args['rate_limit'] ) : 0,
				'created_via' => 'screen',
			)
		);

		$clients                  = self::all();
		$clients[ $client['id'] ] = $client;
		self::save( $clients );

		return array(
			'client'   => $client,
			'password' => \WP_Application_Passwords::chunk_password( $password ),
			'username' => get_userdata( $user_id )->user_login,
		);
	}

	/**
	 * Change a client's name, scope, toolsets or rate limit.
	 *
	 * @param string $id   Client id.
	 * @param array  $args Fields.
	 * @return array|\WP_Error Updated client.
	 */
	public static function update( string $id, array $args ) {
		$clients = self::all();
		if ( ! isset( $clients[ $id ] ) ) {
			return new \WP_Error( 'not_found', __( 'Client not found.', 'getwpf-ai' ), array( 'status' => 404 ) );
		}
		if ( isset( $args['name'] ) && '' !== trim( (string) $args['name'] ) ) {
			$clients[ $id ]['name'] = sanitize_text_field( (string) $args['name'] );
		}
		if ( isset( $args['scope'] ) ) {
			$clients[ $id ]['scope'] = self::sanitizeScope( $args['scope'] );
		}
		if ( isset( $args['toolsets'] ) ) {
			$clients[ $id ]['toolsets'] = self::sanitizeToolsets( $args['toolsets'] );
		}
		if ( isset( $args['rate_limit'] ) ) {
			$clients[ $id ]['rate_limit'] = max( 0, (int) $args['rate_limit'] );
		}
		self::save( $clients );
		self::reset();
		ListChanged::bump();
		return $clients[ $id ];
	}

	/**
	 * Revoke a client: delete its credential and keep the row as revoked.
	 *
	 * @param string $id Client id.
	 * @return bool
	 */
	public static function revoke( string $id ): bool {
		$clients = self::all();
		if ( ! isset( $clients[ $id ] ) ) {
			return false;
		}
		$client = $clients[ $id ];
		if ( self::TYPE_APP_PASSWORD === $client['type'] && class_exists( '\WP_Application_Passwords' ) ) {
			\WP_Application_Passwords::delete_application_password( (int) $client['user_id'], $client['ref'] );
		} elseif ( self::TYPE_OAUTH === $client['type'] ) {
			/**
			 * Revoke an OAuth grant. The plugin that issued it deletes it.
			 *
			 * @param string $plugin  Plugin id, e.g. 'mail-mint'.
			 * @param int    $user_id User.
			 * @param string $grant   Grant id.
			 */
			do_action( 'getwpf_ai/mcp_revoke_oauth', $client['plugin'], (int) $client['user_id'], $client['ref'] );
		}
		$clients[ $id ]['revoked'] = time();
		self::save( $clients );
		self::reset();
		ListChanged::bump();
		return true;
	}

	/**
	 * Revoke every OAuth grant of a user and the clients made on the screen.
	 * Application Passwords made elsewhere (other integrations) are left alone.
	 *
	 * @param int $user_id User.
	 * @return int Clients revoked.
	 */
	public static function revokeUser( int $user_id ): int {
		if ( ! self::enabled() || $user_id <= 0 ) {
			return 0;
		}
		$count = 0;
		foreach ( self::all() as $id => $client ) {
			if ( (int) $client['user_id'] !== $user_id || ! empty( $client['revoked'] ) ) {
				continue;
			}
			if ( self::TYPE_OAUTH === $client['type'] || 'screen' === $client['created_via'] ) {
				$count += self::revoke( $id ) ? 1 : 0;
			}
		}
		/**
		 * Revoke every OAuth grant of a user, including ones not seen yet.
		 *
		 * @param int $user_id User.
		 */
		do_action( 'getwpf_ai/mcp_revoke_user_oauth', $user_id );
		return $count;
	}

	/**
	 * profile_update: revoke when the password changed.
	 *
	 * @param int      $user_id  User.
	 * @param \WP_User $old_user User before the update.
	 * @return void
	 */
	public static function onProfileUpdate( $user_id, $old_user = null ) {
		$user = get_userdata( (int) $user_id );
		if ( $user && is_object( $old_user ) && isset( $old_user->user_pass ) && $old_user->user_pass !== $user->user_pass ) {
			self::revokeUser( (int) $user_id );
		}
	}

	/**
	 * after_password_reset.
	 *
	 * @param \WP_User $user User.
	 * @return void
	 */
	public static function onPasswordReset( $user ) {
		if ( is_object( $user ) && isset( $user->ID ) ) {
			self::revokeUser( (int) $user->ID );
		}
	}

	/**
	 * set_user_role / remove_user_role: revoke when the user lost access.
	 *
	 * @param int $user_id User.
	 * @return void
	 */
	public static function onRoleChange( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id > 0 && function_exists( 'clean_user_cache' ) ) {
			clean_user_cache( $user_id );
		}
		if ( $user_id > 0 && ! Access::canUse( $user_id ) ) {
			self::revokeUser( $user_id );
		}
	}

	/**
	 * deleted_user: drop the user's rows.
	 *
	 * @param int $user_id User.
	 * @return void
	 */
	public static function forgetUser( $user_id ) {
		$clients = self::all();
		foreach ( $clients as $id => $client ) {
			if ( (int) $client['user_id'] === (int) $user_id ) {
				unset( $clients[ $id ] );
			}
		}
		self::save( $clients );
	}

	/**
	 * Make a mode stricter for the calling client's scope and toolsets.
	 * Called by Policy::modeFor() for the mcp column only.
	 *
	 * @param string $mode    Mode after policy and floor.
	 * @param string $ability Ability name.
	 * @param string $tier    Tier.
	 * @return string
	 */
	public static function restrict( string $mode, string $ability, string $tier ): string {
		if ( Policy::OFF === $mode || ! self::enabled() ) {
			return $mode;
		}
		$client = self::current();
		if ( null === $client ) {
			return $mode;
		}
		if ( ! empty( $client['revoked'] ) ) {
			return Policy::OFF;
		}
		if ( self::SCOPE_READ === $client['scope'] && Policy::TIER_READ !== $tier ) {
			return Policy::OFF;
		}
		if ( self::SCOPE_WRITE === $client['scope'] && Policy::TIER_ADMIN === $tier ) {
			return Policy::OFF;
		}
		if ( ! empty( $client['toolsets'] ) && Approvals::TOOL !== $ability ) {
			$toolset = Registry::instance()->toolsetOf( $ability );
			if ( self::CORE_TOOLSET !== $toolset && ! in_array( $toolset, $client['toolsets'], true ) ) {
				return Policy::OFF;
			}
		}
		return $mode;
	}

	/**
	 * Client label for the activity log, e.g. "mcp: Claude Desktop".
	 *
	 * @param string $label Label so far.
	 * @return string
	 */
	public static function auditLabel( $label ) {
		if ( Policy::CLIENT_MCP !== $label ) {
			return $label;
		}
		$client = self::current();
		return null === $client ? $label : Policy::CLIENT_MCP . ': ' . $client['name'];
	}

	/**
	 * Public view of a client (no secrets are stored, so this is everything).
	 *
	 * @param array $client Client.
	 * @return array
	 */
	public static function present( array $client ): array {
		$user                = get_userdata( (int) $client['user_id'] );
		$client['user_name'] = $user ? $user->display_name : '';
		$client['revoked']   = (int) $client['revoked'];
		return $client;
	}

	/**
	 * Valid scope or "read".
	 *
	 * @param mixed $scope Scope.
	 * @return string
	 */
	public static function sanitizeScope( $scope ): string {
		return in_array( $scope, self::SCOPES, true ) ? $scope : self::SCOPE_READ;
	}

	/**
	 * Known toolset ids only.
	 *
	 * @param mixed $toolsets Toolset ids.
	 * @return string[]
	 */
	public static function sanitizeToolsets( $toolsets ): array {
		$known = array_keys( Registry::instance()->all() );
		$out   = array();
		foreach ( (array) $toolsets as $id ) {
			$id = (string) $id;
			if ( in_array( $id, $known, true ) && self::CORE_TOOLSET !== $id ) {
				$out[] = $id;
			}
		}
		return array_values( array_unique( $out ) );
	}
}
