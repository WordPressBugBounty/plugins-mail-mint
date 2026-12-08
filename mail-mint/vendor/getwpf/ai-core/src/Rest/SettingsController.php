<?php
/**
 * REST routes for AI settings and connection profiles (getwpf/v1/ai/*).
 *
 * Both plugins' settings screens call these routes. Every route needs
 * manage_options. Keys are never returned, only the last 4 characters.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Rest;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Privacy\Privacy;
use GetWPF\AICore\Security\Access;
use GetWPF\AICore\Security\UrlAllowlist;
use GetWPF\AICore\Usage\Meter;
use GetWPF\AICore\Providers\Models;
use GetWPF\AICore\Providers\ProviderFactory;
use GetWPF\AICore\Security\KeyResolver;
use GetWPF\AICore\Settings\Settings;

/**
 * Settings REST controller.
 */
final class SettingsController {

	const NAMESPACE_V1 = 'getwpf/v1';

	/**
	 * Register routes (on rest_api_init).
	 *
	 * @return void
	 */
	public static function register() {
		$admin   = array( __CLASS__, 'canManage' );
		$profile = '/ai/profiles/(?P<id>[a-z0-9-]+)';

		$network = '/ai/network';
		foreach ( array(
			''            => 'networkState',
			'/connect'    => 'networkConnect',
			'/disconnect' => 'networkDisconnect',
		) as $suffix => $method ) {
			register_rest_route(
				self::NAMESPACE_V1,
				$network . $suffix,
				array(
					'methods'             => '' === $suffix ? 'GET' : 'POST',
					'callback'            => array( __CLASS__, $method ),
					'permission_callback' => array( __CLASS__, 'canManageNetwork' ),
				)
			);
		}

		register_rest_route(
			self::NAMESPACE_V1,
			'/ai/settings',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'getSettings' ),
					'permission_callback' => $admin,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'saveSettings' ),
					'permission_callback' => $admin,
				),
			)
		);
		register_rest_route(
			self::NAMESPACE_V1,
			$profile,
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'updateProfile' ),
				'permission_callback' => $admin,
			)
		);
		register_rest_route(
			self::NAMESPACE_V1,
			$profile . '/connect',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'connect' ),
				'permission_callback' => $admin,
			)
		);
		register_rest_route(
			self::NAMESPACE_V1,
			$profile . '/disconnect',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'disconnect' ),
				'permission_callback' => $admin,
			)
		);
		register_rest_route(
			self::NAMESPACE_V1,
			$profile . '/test',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'test' ),
				'permission_callback' => $admin,
			)
		);
	}

	/**
	 * Settings, profiles and limits need manage_options.
	 *
	 * @return bool
	 */
	public static function canManage(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Network connection routes: multisite network admins only.
	 *
	 * @return bool
	 */
	public static function canManageNetwork(): bool {
		return is_multisite() && current_user_can( 'manage_network_options' );
	}

	/**
	 * Known plugins that bundle ai-core in current versions, with the
	 * constant their main file defines. An active one that did not register
	 * on getwpf_ai/plugins is an older version with its own AI settings.
	 *
	 * @return array<string, array{label: string, constant: string}>
	 */
	public static function knownPlugins(): array {
		$known = array(
			'mail-mint' => array(
				'label'    => 'Mail Mint',
				'constant' => 'MRM_VERSION',
			),
			'wpfunnels' => array(
				'label'    => 'WPFunnels',
				'constant' => 'WPFNL_VERSION',
			),
		);
		$known = apply_filters( 'getwpf_ai/known_plugins', $known );
		return is_array( $known ) ? $known : array();
	}

	/**
	 * Labels of active plugins that still use their own AI settings because
	 * they are older than their ai-core release.
	 *
	 * @return string[]
	 */
	public static function outdatedPlugins(): array {
		$registered = self::plugins();
		$outdated   = array();
		foreach ( self::knownPlugins() as $slug => $plugin ) {
			if ( ! isset( $registered[ $slug ] ) && ! empty( $plugin['constant'] ) && defined( $plugin['constant'] ) ) {
				$outdated[] = (string) $plugin['label'];
			}
		}
		return $outdated;
	}

	/**
	 * GET the network connection state.
	 *
	 * @return array
	 */
	public static function networkState() {
		return Settings::networkProfile()->publicState();
	}

	/**
	 * POST connect a provider to the network connection: { provider, api_key, model? }.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function networkConnect( $request ) {
		$profile = Settings::networkProfile();
		$body    = self::body( $request );
		$result  = self::validateAndConnect( $profile, $body );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		Settings::saveNetworkProfile( $profile );
		return $profile->publicState();
	}

	/**
	 * POST disconnect a provider from the network connection: { provider }.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array
	 */
	public static function networkDisconnect( $request ) {
		$profile = Settings::networkProfile();
		$body    = self::body( $request );
		$profile->disconnect( isset( $body['provider'] ) ? (string) $body['provider'] : '' );
		Settings::saveNetworkProfile( $profile );
		return $profile->publicState();
	}

	/**
	 * Plugins registered as ai-core consumers: slug => label.
	 *
	 * @return array<string, string>
	 */
	public static function plugins(): array {
		/**
		 * Consumers register themselves, e.g. [ 'mail-mint' => 'Mail Mint' ].
		 *
		 * @param array $plugins Slug => label.
		 */
		$plugins = apply_filters( 'getwpf_ai/plugins', array() );
		return is_array( $plugins ) ? $plugins : array();
	}

	/**
	 * GET settings for one plugin's screen (?plugin=<slug>).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function getSettings( $request ) {
		$plugin = self::pluginParam( $request );
		if ( is_wp_error( $plugin ) ) {
			return $plugin;
		}
		return self::state( $plugin );
	}

	/**
	 * POST general and per-plugin settings.
	 *
	 * Body: plugin (required); optional enabled, killed, limits, access_roles,
	 * privacy_level, retention_days, privacy_notice_ack, webhook_domains, global_instructions,
	 * plugin_enabled, connection ('shared'|'own'), tool_scope, instructions.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function saveSettings( $request ) {
		$plugin = self::pluginParam( $request );
		if ( is_wp_error( $plugin ) ) {
			return $plugin;
		}
		$body = self::body( $request );

		if ( array_key_exists( 'enabled', $body ) ) {
			Settings::setEnabled( (bool) $body['enabled'] );
		}
		if ( array_key_exists( 'killed', $body ) ) {
			Settings::setKilled( (bool) $body['killed'] );
		}
		// Validate before saving anything, so a bad field never leaves a half-saved state.
		if ( isset( $body['privacy_level'] ) && ! in_array( $body['privacy_level'], Privacy::LEVELS, true ) ) {
			return new \WP_Error( 'invalid_privacy_level', __( 'privacy_level must be full, mask or aggregates.', 'getwpf-ai' ), array( 'status' => 400 ) );
		}
		if ( isset( $body['retention_days'] ) && ! in_array( (int) $body['retention_days'], Privacy::RETENTION_CHOICES, true ) ) {
			return new \WP_Error( 'invalid_retention_days', __( 'retention_days must be 30, 90, 365 or 0 (forever).', 'getwpf-ai' ), array( 'status' => 400 ) );
		}
		foreach ( array( 'limits', 'access_roles', 'webhook_domains' ) as $list ) {
			if ( isset( $body[ $list ] ) && ! is_array( $body[ $list ] ) ) {
				return new \WP_Error( 'invalid_' . $list, __( 'This setting must be a list.', 'getwpf-ai' ), array( 'status' => 400 ) );
			}
		}
		if ( isset( $body['privacy_level'] ) ) {
			Privacy::setLevel( (string) $body['privacy_level'] );
		}
		if ( isset( $body['retention_days'] ) ) {
			Privacy::setRetentionDays( (int) $body['retention_days'] );
		}
		if ( ! empty( $body['privacy_notice_ack'] ) ) {
			Privacy::acknowledgeNotice();
		}
		if ( isset( $body['webhook_domains'] ) ) {
			if ( ! is_array( $body['webhook_domains'] ) ) {
				return new \WP_Error( 'invalid_webhook_domains', __( 'webhook_domains must be a list of domains.', 'getwpf-ai' ), array( 'status' => 400 ) );
			}
			UrlAllowlist::setDomains( $body['webhook_domains'] );
		}
		if ( isset( $body['limits'] ) ) {
			if ( ! is_array( $body['limits'] ) ) {
				return new \WP_Error( 'invalid_limits', __( 'limits must be an object.', 'getwpf-ai' ), array( 'status' => 400 ) );
			}
			Meter::setLimits( $body['limits'] );
		}
		if ( isset( $body['access_roles'] ) ) {
			if ( ! is_array( $body['access_roles'] ) ) {
				return new \WP_Error( 'invalid_access_roles', __( 'access_roles must be a list of role slugs.', 'getwpf-ai' ), array( 'status' => 400 ) );
			}
			Access::setRoles( array_map( 'sanitize_key', array_filter( $body['access_roles'], 'is_string' ) ) );
		}
		if ( array_key_exists( 'global_instructions', $body ) ) {
			Settings::setGlobalInstructions( self::text( $body['global_instructions'] ) );
		}

		$changes = array();
		if ( array_key_exists( 'plugin_enabled', $body ) ) {
			$changes['enabled'] = (bool) $body['plugin_enabled'];
		}
		if ( isset( $body['connection'] ) ) {
			if ( ! in_array( $body['connection'], array( 'shared', 'own' ), true ) ) {
				return new \WP_Error( 'invalid_connection', __( 'connection must be "shared" or "own".', 'getwpf-ai' ), array( 'status' => 400 ) );
			}
			$changes['profile'] = 'own' === $body['connection'] ? $plugin : Settings::SHARED;
		}
		if ( isset( $body['tool_scope'] ) ) {
			if ( ! in_array( $body['tool_scope'], Settings::TOOL_SCOPES, true ) ) {
				return new \WP_Error( 'invalid_tool_scope', __( 'tool_scope must be "all" or "own".', 'getwpf-ai' ), array( 'status' => 400 ) );
			}
			$changes['tool_scope'] = $body['tool_scope'];
		}
		if ( array_key_exists( 'instructions', $body ) ) {
			$changes['instructions'] = self::text( $body['instructions'] );
		}
		if ( $changes ) {
			Settings::updatePluginConfig( $plugin, $changes );
		}

		return self::state( $plugin );
	}

	/**
	 * POST profile changes: active_provider and/or { provider, model }.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function updateProfile( $request ) {
		$profile = self::profileParam( $request );
		if ( is_wp_error( $profile ) ) {
			return $profile;
		}
		$body = self::body( $request );

		if ( isset( $body['active_provider'] ) && ! $profile->setActiveProvider( (string) $body['active_provider'] ) ) {
			return new \WP_Error( 'not_connected', __( 'That provider is not connected.', 'getwpf-ai' ), array( 'status' => 400 ) );
		}
		if ( isset( $body['provider'], $body['model'] ) && ! $profile->updateModel( (string) $body['provider'], (string) $body['model'] ) ) {
			return new \WP_Error( 'invalid_model', __( 'The model could not be changed.', 'getwpf-ai' ), array( 'status' => 400 ) );
		}

		Settings::saveProfile( $profile );
		return $profile->publicState();
	}

	/**
	 * POST connect a provider: { provider, api_key?, model? }. The key is
	 * checked with the provider before it is stored.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function connect( $request ) {
		$profile = self::profileParam( $request );
		if ( is_wp_error( $profile ) ) {
			return $profile;
		}
		$result = self::validateAndConnect( $profile, self::body( $request ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		Settings::saveProfile( $profile );
		if ( ! Settings::exists() || ! Settings::isEnabled() ) {
			Settings::setEnabled( true );
		}

		return $profile->publicState();
	}

	/**
	 * Check a key with the provider, then store it in the profile (not saved).
	 *
	 * @param \GetWPF\AICore\Settings\Profile $profile Profile.
	 * @param array                            $body    { provider, api_key?, model? }.
	 * @return true|\WP_Error
	 */
	private static function validateAndConnect( $profile, array $body ) {
		$provider = isset( $body['provider'] ) ? (string) $body['provider'] : '';
		$api_key  = isset( $body['api_key'] ) ? trim( (string) $body['api_key'] ) : '';
		$model    = isset( $body['model'] ) ? (string) $body['model'] : '';

		if ( ! in_array( $provider, Models::PROVIDERS, true ) ) {
			return new \WP_Error( 'invalid_provider', __( 'Unknown AI provider.', 'getwpf-ai' ), array( 'status' => 400 ) );
		}

		if ( '' === $api_key && in_array( $provider, Models::REQUIRES_KEY, true ) && ! KeyResolver::hasConstant( $provider ) ) {
			return new \WP_Error( 'missing_key', __( 'An API key is required.', 'getwpf-ai' ), array( 'status' => 400 ) );
		}

		$check_key = ( '' === $api_key && KeyResolver::hasConstant( $provider ) ) ? (string) constant( KeyResolver::constantName( $provider ) ) : $api_key;
		$adapter   = ProviderFactory::make( $provider, $check_key, $model );
		$valid     = $adapter ? $adapter->validateKey() : new \WP_Error( 'invalid_provider', __( 'Unknown AI provider.', 'getwpf-ai' ) );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		return $profile->connect( $provider, $api_key, $model );
	}

	/**
	 * POST disconnect a provider: { provider }.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function disconnect( $request ) {
		$profile = self::profileParam( $request );
		if ( is_wp_error( $profile ) ) {
			return $profile;
		}
		$body = self::body( $request );
		$profile->disconnect( isset( $body['provider'] ) ? (string) $body['provider'] : '' );
		Settings::saveProfile( $profile );

		return $profile->publicState();
	}

	/**
	 * POST test a stored connection: { provider? } (default: active).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function test( $request ) {
		$profile = self::profileParam( $request );
		if ( is_wp_error( $profile ) ) {
			return $profile;
		}
		$body     = self::body( $request );
		$provider = isset( $body['provider'] ) ? (string) $body['provider'] : $profile->getActiveProvider();

		if ( $profile->needsReconnect( $provider ) ) {
			return new \WP_Error( 'reconnect_needed', __( 'The stored API key can no longer be read. Enter it again to reconnect.', 'getwpf-ai' ), array( 'status' => 409 ) );
		}
		$adapter = $profile->makeProvider( $provider );
		if ( ! $adapter ) {
			return new \WP_Error( 'not_connected', __( 'That provider is not connected.', 'getwpf-ai' ), array( 'status' => 400 ) );
		}
		$valid = $adapter->validateKey();

		return is_wp_error( $valid ) ? $valid : array(
			'ok'       => true,
			'provider' => $provider,
		);
	}

	/**
	 * Settings state for a plugin, plus which consumers are active.
	 *
	 * @param string $plugin Plugin slug.
	 * @return array
	 */
	private static function state( string $plugin ): array {
		$state                     = Settings::publicState( $plugin );
		$state['plugins']          = self::plugins();
		$state['outdated_plugins'] = self::outdatedPlugins();
		$state['limits']           = Meter::limits();
		$state['webhook_domains']  = UrlAllowlist::domains();
		$state['privacy']          = array(
			'level'          => Privacy::level(),
			'retention_days' => Privacy::retentionDays(),
			'notice_ack'     => Privacy::noticeAcknowledged(),
		);
		$state['access']           = array(
			'roles'     => Access::roles(),
			'available' => Access::availableRoles(),
		);
		return $state;
	}

	/**
	 * Validated plugin param.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return string|\WP_Error
	 */
	private static function pluginParam( $request ) {
		$plugin = (string) $request->get_param( 'plugin' );
		if ( ! array_key_exists( $plugin, self::plugins() ) ) {
			return new \WP_Error( 'invalid_plugin', __( 'Unknown plugin.', 'getwpf-ai' ), array( 'status' => 400 ) );
		}
		return $plugin;
	}

	/**
	 * Validated profile from the route id ('shared' or a registered plugin).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \GetWPF\AICore\Settings\Profile|\WP_Error
	 */
	private static function profileParam( $request ) {
		$id = (string) $request->get_param( 'id' );
		if ( Settings::SHARED !== $id && ! array_key_exists( $id, self::plugins() ) ) {
			return new \WP_Error( 'invalid_profile', __( 'Unknown connection profile.', 'getwpf-ai' ), array( 'status' => 404 ) );
		}
		$profile = Settings::profile( $id );
		if ( $profile->isManaged() && 'test' !== basename( (string) $request->get_route() ) ) {
			return new \WP_Error( 'network_managed', __( 'This connection is managed by the network administrator.', 'getwpf-ai' ), array( 'status' => 403 ) );
		}
		return $profile;
	}

	/**
	 * JSON body (falls back to all params).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array
	 */
	private static function body( $request ): array {
		$body = $request->get_json_params();
		if ( ! is_array( $body ) || ! $body ) {
			$body = $request->get_params();
		}
		return is_array( $body ) ? $body : array();
	}

	/**
	 * Clean multi-line instruction text.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private static function text( $value ): string {
		return function_exists( 'sanitize_textarea_field' ) ? sanitize_textarea_field( (string) $value ) : trim( wp_strip_all_tags( (string) $value ) );
	}
}
