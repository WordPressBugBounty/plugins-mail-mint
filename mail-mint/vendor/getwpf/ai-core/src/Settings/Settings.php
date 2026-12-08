<?php
/**
 * Site-wide AI settings stored in one option, `getwpf_ai_settings`.
 *
 * Holds the connection profiles ('shared' and per-plugin separate ones),
 * each plugin's choice of profile, tool scope and instructions, and the
 * global switch and instructions. A plugin set to a separate profile never
 * falls back to the shared one.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Settings store.
 */
final class Settings {

	/**
	 * Option name.
	 */
	const OPTION = 'getwpf_ai_settings';

	/**
	 * Current schema version.
	 */
	const SCHEMA_VERSION = 1;

	/**
	 * Id of the shared profile.
	 */
	const SHARED = 'shared';

	/**
	 * Multisite network option: { profile: <profile data> }.
	 */
	const NETWORK_OPTION = 'getwpf_ai_network';

	/**
	 * Valid tool scopes.
	 */
	const TOOL_SCOPES = array( 'all', 'own' );

	/**
	 * Request-level cache of the option.
	 *
	 * @var array|null
	 */
	private static $cache = null;

	/**
	 * Normalised settings.
	 *
	 * @return array
	 */
	public static function all(): array {
		if ( null === self::$cache ) {
			$stored      = get_option( self::OPTION, array() );
			self::$cache = self::normalise( is_array( $stored ) ? $stored : array() );
		}
		return self::$cache;
	}

	/**
	 * Whether the option exists yet (false before migration/first save).
	 *
	 * @return bool
	 */
	public static function exists(): bool {
		return false !== get_option( self::OPTION, false );
	}

	/**
	 * Persist settings (not autoloaded).
	 *
	 * @param array $settings Settings.
	 * @return void
	 */
	public static function save( array $settings ) {
		self::$cache = self::normalise( $settings );
		update_option( self::OPTION, self::$cache, false );
	}

	/**
	 * Drop the request cache (tests, or after another process wrote).
	 *
	 * @return void
	 */
	public static function flush() {
		self::$cache = null;
	}

	/**
	 * Global AI switch.
	 *
	 * @return bool
	 */
	public static function isEnabled(): bool {
		return ! self::isKilled() && (bool) self::all()['enabled'];
	}

	/**
	 * Kill switch: when on, every AI feature is off at once, the copilot and
	 * external agents (MCP) alike. Separate from the global switch, which
	 * only turns the assistant on and is off until an admin enables it.
	 *
	 * @return bool
	 */
	public static function isKilled(): bool {
		return self::killedByConstant() || ! empty( self::all()['killed'] );
	}

	/**
	 * Whether the GETWPF_AI_DISABLED constant (wp-config.php) forces the kill switch.
	 *
	 * @return bool
	 */
	public static function killedByConstant(): bool {
		return defined( 'GETWPF_AI_DISABLED' ) && (bool) constant( 'GETWPF_AI_DISABLED' );
	}

	/**
	 * Turn the stored kill switch on or off (the constant still wins).
	 *
	 * @param bool $killed On/off.
	 * @return void
	 */
	public static function setKilled( bool $killed ) {
		$settings           = self::all();
		$settings['killed'] = $killed;
		self::save( $settings );
	}

	/**
	 * Set the global AI switch.
	 *
	 * @param bool $enabled On/off.
	 * @return void
	 */
	public static function setEnabled( bool $enabled ) {
		$settings            = self::all();
		$settings['enabled'] = $enabled;
		self::save( $settings );
	}

	/**
	 * A plugin's configuration with defaults.
	 *
	 * @param string $plugin Plugin slug, e.g. 'mail-mint'.
	 * @return array{enabled: bool, profile: string, tool_scope: string, instructions: string}
	 */
	public static function pluginConfig( string $plugin ): array {
		$plugins = self::all()['plugins'];
		return self::normalisePlugin( $plugin, isset( $plugins[ $plugin ] ) ? $plugins[ $plugin ] : array() );
	}

	/**
	 * Update part of a plugin's configuration.
	 *
	 * @param string $plugin  Plugin slug.
	 * @param array  $changes Any of enabled, profile ('shared'|'own'|<plugin>), tool_scope, instructions.
	 * @return void
	 */
	public static function updatePluginConfig( string $plugin, array $changes ) {
		$settings = self::all();
		$config   = self::pluginConfig( $plugin );

		if ( array_key_exists( 'profile', $changes ) && 'own' === $changes['profile'] ) {
			$changes['profile'] = $plugin;
		}

		$settings['plugins'][ $plugin ] = self::normalisePlugin( $plugin, array_merge( $config, $changes ) );
		self::save( $settings );
	}

	/**
	 * Whether the assistant is on for a plugin (global switch and plugin switch).
	 *
	 * @param string $plugin Plugin slug.
	 * @return bool
	 */
	public static function isPluginEnabled( string $plugin ): bool {
		return self::isEnabled() && self::pluginConfig( $plugin )['enabled'];
	}

	/**
	 * Whether a plugin uses its own separate connection.
	 *
	 * @param string $plugin Plugin slug.
	 * @return bool
	 */
	public static function usesSeparateProfile( string $plugin ): bool {
		return self::SHARED !== self::pluginConfig( $plugin )['profile'];
	}

	/**
	 * Profile a plugin's calls must use.
	 *
	 * @param string $plugin Plugin slug.
	 * @return Profile
	 */
	public static function profileFor( string $plugin ): Profile {
		return self::profile( self::pluginConfig( $plugin )['profile'] );
	}

	/**
	 * A profile by id (empty profile if not stored yet).
	 *
	 * @param string $id Profile id.
	 * @return Profile
	 */
	public static function profile( string $id ): Profile {
		if ( self::SHARED === $id ) {
			$network = self::networkProfile();
			if ( $network && $network->getActiveProvider() ) {
				return $network->markManaged();
			}
		}

		$profiles = self::all()['profiles'];
		return new Profile( $id, isset( $profiles[ $id ] ) && is_array( $profiles[ $id ] ) ? $profiles[ $id ] : array() );
	}

	/**
	 * Store a profile after changing it.
	 *
	 * @param Profile $profile Profile.
	 * @return void
	 */
	public static function saveProfile( Profile $profile ) {
		if ( $profile->isManaged() ) {
			// Only the network admin changes a network connection (saveNetworkProfile).
			return;
		}
		$settings                               = self::all();
		$settings['profiles'][ $profile->id() ] = $profile->toArray();
		self::save( $settings );
	}

	/**
	 * The network connection on multisite, or null (single site / not set).
	 * When it has an active provider it replaces every site's shared profile.
	 *
	 * @return Profile|null
	 */
	public static function networkProfile() {
		if ( ! function_exists( 'is_multisite' ) || ! is_multisite() ) {
			return null;
		}
		$network = get_site_option( self::NETWORK_OPTION, array() );
		$data    = is_array( $network ) && isset( $network['profile'] ) && is_array( $network['profile'] ) ? $network['profile'] : array();
		return new Profile( 'network', $data );
	}

	/**
	 * Store the network connection (network admins only; checked by callers).
	 *
	 * @param Profile $profile Network profile.
	 * @return void
	 */
	public static function saveNetworkProfile( Profile $profile ) {
		update_site_option( self::NETWORK_OPTION, array( 'profile' => $profile->toArray() ) );
	}

	/**
	 * Global instructions.
	 *
	 * @return string
	 */
	public static function globalInstructions(): string {
		return self::all()['global_instructions'];
	}

	/**
	 * Set global instructions.
	 *
	 * @param string $text Instructions.
	 * @return void
	 */
	public static function setGlobalInstructions( string $text ) {
		$settings                        = self::all();
		$settings['global_instructions'] = $text;
		self::save( $settings );
	}

	/**
	 * Instructions for a plugin's assistant: global first, then the plugin's.
	 *
	 * @param string $plugin Plugin slug.
	 * @return string
	 */
	public static function instructionsFor( string $plugin ): string {
		$parts = array_filter(
			array(
				trim( self::globalInstructions() ),
				trim( self::pluginConfig( $plugin )['instructions'] ),
			),
			'strlen'
		);
		return implode( "\n\n", $parts );
	}

	/**
	 * State safe for the browser, for one plugin's settings screen.
	 *
	 * @param string $plugin Plugin slug.
	 * @return array
	 */
	public static function publicState( string $plugin ): array {
		$config = self::pluginConfig( $plugin );

		return array(
			'enabled'             => self::isEnabled(),
			'killed'              => self::isKilled(),
			'killed_by_constant'  => self::killedByConstant(),
			'global_instructions' => self::globalInstructions(),
			'plugin'              => array(
				'slug'         => $plugin,
				'enabled'      => $config['enabled'],
				'connection'   => self::usesSeparateProfile( $plugin ) ? 'own' : 'shared',
				'tool_scope'   => $config['tool_scope'],
				'instructions' => $config['instructions'],
			),
			'profile'             => self::profileFor( $plugin )->publicState(),
		);
	}

	/**
	 * Normalise the whole option.
	 *
	 * @param array $raw Stored value.
	 * @return array
	 */
	public static function normalise( array $raw ): array {
		$profiles = array();
		if ( isset( $raw['profiles'] ) && is_array( $raw['profiles'] ) ) {
			foreach ( $raw['profiles'] as $id => $data ) {
				if ( is_string( $id ) && preg_match( '/^[a-z0-9-]+$/', $id ) && is_array( $data ) ) {
					$profiles[ $id ] = Profile::normalise( $data );
				}
			}
		}

		$plugins = array();
		if ( isset( $raw['plugins'] ) && is_array( $raw['plugins'] ) ) {
			foreach ( $raw['plugins'] as $slug => $config ) {
				if ( is_string( $slug ) && preg_match( '/^[a-z0-9-]+$/', $slug ) && is_array( $config ) ) {
					$plugins[ $slug ] = self::normalisePlugin( $slug, $config );
				}
			}
		}

		$normalised = $raw;

		$normalised['schema_version']      = self::SCHEMA_VERSION;
		$normalised['enabled']             = isset( $raw['enabled'] ) ? (bool) $raw['enabled'] : false;
		$normalised['killed']              = ! empty( $raw['killed'] );
		$normalised['profiles']            = $profiles;
		$normalised['plugins']             = $plugins;
		$normalised['global_instructions'] = isset( $raw['global_instructions'] ) ? (string) $raw['global_instructions'] : '';

		return $normalised;
	}

	/**
	 * Normalise one plugin's configuration.
	 *
	 * @param string $plugin Plugin slug.
	 * @param array  $config Raw config.
	 * @return array
	 */
	private static function normalisePlugin( string $plugin, array $config ): array {
		$profile = isset( $config['profile'] ) ? (string) $config['profile'] : self::SHARED;
		if ( self::SHARED !== $profile && $plugin !== $profile ) {
			// A plugin may use the shared profile or its own, never another plugin's.
			$profile = self::SHARED;
		}

		$scope = isset( $config['tool_scope'] ) ? (string) $config['tool_scope'] : 'all';

		return array(
			'enabled'      => isset( $config['enabled'] ) ? (bool) $config['enabled'] : true,
			'profile'      => $profile,
			'tool_scope'   => in_array( $scope, self::TOOL_SCOPES, true ) ? $scope : 'all',
			'instructions' => isset( $config['instructions'] ) ? (string) $config['instructions'] : '',
		);
	}
}
