<?php
/**
 * One AI connection profile: its connected providers, keys and models.
 *
 * A profile mirrors what each plugin stored before ai-core (several
 * providers may be connected, one is active), so the plugins' existing
 * settings screens map onto it one to one. Profiles are 'shared' or named
 * after a plugin that uses a separate connection.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Settings;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Usage\MeteredProvider;
use GetWPF\AICore\Providers\Models;
use GetWPF\AICore\Providers\ProviderFactory;
use GetWPF\AICore\Providers\ProviderInterface;
use GetWPF\AICore\Security\Crypto;
use GetWPF\AICore\Security\KeyResolver;

/**
 * Connection profile.
 */
final class Profile {

	/**
	 * Profile id.
	 *
	 * @var string
	 */
	private $id;

	/**
	 * Stored data: { active_provider, providers: { slug: { key?, model, connected? } } }.
	 *
	 * @var array
	 */
	private $data;

	/**
	 * Key resolver.
	 *
	 * @var KeyResolver
	 */
	private $keys;

	/**
	 * Set by a network admin on multisite: site admins can't change it.
	 *
	 * @var bool
	 */
	private $managed = false;

	/**
	 * Constructor.
	 *
	 * @param string $id   Profile id.
	 * @param array  $data Stored data.
	 */
	public function __construct( string $id, array $data ) {
		$this->id   = $id;
		$this->data = self::normalise( $data );
		$this->keys = new KeyResolver( new Crypto() );
	}

	/**
	 * Normalised empty/stored profile data.
	 *
	 * @param array $data Raw data.
	 * @return array
	 */
	public static function normalise( array $data ): array {
		$providers = array();
		if ( isset( $data['providers'] ) && is_array( $data['providers'] ) ) {
			foreach ( $data['providers'] as $slug => $row ) {
				if ( in_array( $slug, Models::PROVIDERS, true ) && is_array( $row ) ) {
					$providers[ $slug ] = $row;
				}
			}
		}

		return array(
			'active_provider' => isset( $data['active_provider'] ) ? (string) $data['active_provider'] : '',
			'providers'       => $providers,
		);
	}

	/**
	 * Mark as managed by the network (read-only for site admins).
	 *
	 * @return self
	 */
	public function markManaged(): self {
		$this->managed = true;
		return $this;
	}

	/**
	 * Whether a network admin manages this profile.
	 *
	 * @return bool
	 */
	public function isManaged(): bool {
		return $this->managed;
	}

	/**
	 * Profile id.
	 *
	 * @return string
	 */
	public function id(): string {
		return $this->id;
	}

	/**
	 * Stored data (keys encrypted).
	 *
	 * @return array
	 */
	public function toArray(): array {
		return $this->data;
	}

	/**
	 * Whether a provider is usable: it was connected in this profile and its
	 * key resolves (wp-config constant or a stored key that decrypts).
	 * WordPress AI only needs its connected flag. A wp-config constant alone
	 * does not connect a provider to a profile the admin never connected it in.
	 *
	 * @param string $provider Provider slug.
	 * @return bool
	 */
	public function isConnected( string $provider ): bool {
		if ( ! in_array( $provider, Models::PROVIDERS, true ) ) {
			return false;
		}
		if ( ! isset( $this->data['providers'][ $provider ] ) ) {
			return false;
		}
		if ( ! in_array( $provider, Models::REQUIRES_KEY, true ) ) {
			return ! empty( $this->data['providers'][ $provider ]['connected'] );
		}
		return KeyResolver::STATUS_OK === $this->resolveKey( $provider )['status'];
	}

	/**
	 * Whether a stored key exists but no longer decrypts (salts changed or
	 * value tampered). The UI shows "Reconnect needed".
	 *
	 * @param string $provider Provider slug.
	 * @return bool
	 */
	public function needsReconnect( string $provider ): bool {
		return in_array( $provider, Models::REQUIRES_KEY, true )
			&& KeyResolver::STATUS_RECONNECT === $this->resolveKey( $provider )['status'];
	}

	/**
	 * Plain API key for a provider ('' if none or undecryptable).
	 *
	 * @param string $provider Provider slug.
	 * @return string
	 */
	public function getApiKey( string $provider ): string {
		return $this->resolveKey( $provider )['key'];
	}

	/**
	 * Model for a provider, with retired models remapped.
	 *
	 * @param string $provider Provider slug.
	 * @return string
	 */
	public function getModel( string $provider ): string {
		$model = isset( $this->data['providers'][ $provider ]['model'] ) ? (string) $this->data['providers'][ $provider ]['model'] : '';
		return Models::resolve( $provider, $model );
	}

	/**
	 * Active provider if it is connected, else ''.
	 *
	 * @return string
	 */
	public function getActiveProvider(): string {
		$active = $this->data['active_provider'];
		return ( '' !== $active && $this->isConnected( $active ) ) ? $active : '';
	}

	/**
	 * Store a provider connection and make it active.
	 *
	 * Validating the key against the provider is the caller's job (REST
	 * connect route); this only stores it. With a wp-config constant set, the
	 * key argument may be empty.
	 *
	 * @param string $provider Provider slug.
	 * @param string $api_key  Plain key ('' for WordPress AI or a wp-config key).
	 * @param string $model    Model ('' = default).
	 * @return true|\WP_Error
	 */
	public function connect( string $provider, string $api_key, string $model = '' ) {
		if ( ! in_array( $provider, Models::PROVIDERS, true ) ) {
			return new \WP_Error( 'invalid_provider', __( 'Unknown AI provider.', 'getwpf-ai' ) );
		}

		$row = array( 'model' => self::cleanModel( $model ) );

		if ( in_array( $provider, Models::REQUIRES_KEY, true ) ) {
			if ( '' !== $api_key ) {
				$encrypted = ( new Crypto() )->encrypt( $api_key );
				if ( '' === $encrypted ) {
					return new \WP_Error( 'encryption_failed', __( 'The API key could not be encrypted on this server.', 'getwpf-ai' ) );
				}
				$row['key'] = $encrypted;
			} elseif ( ! KeyResolver::hasConstant( $provider ) ) {
				return new \WP_Error( 'missing_key', __( 'An API key is required.', 'getwpf-ai' ) );
			}
		} else {
			$row['connected'] = true;
		}

		$this->data['providers'][ $provider ] = $row;
		$this->data['active_provider']        = $provider;

		return true;
	}

	/**
	 * Remove a provider. If it was active, the next connected provider
	 * becomes active.
	 *
	 * @param string $provider Provider slug.
	 * @return void
	 */
	public function disconnect( string $provider ) {
		unset( $this->data['providers'][ $provider ] );

		if ( $provider === $this->data['active_provider'] ) {
			$this->data['active_provider'] = '';
			foreach ( Models::PROVIDERS as $slug ) {
				if ( $this->isConnected( $slug ) ) {
					$this->data['active_provider'] = $slug;
					break;
				}
			}
		}
	}

	/**
	 * Make a connected provider active.
	 *
	 * @param string $provider Provider slug.
	 * @return bool
	 */
	public function setActiveProvider( string $provider ): bool {
		if ( ! $this->isConnected( $provider ) ) {
			return false;
		}
		$this->data['active_provider'] = $provider;
		return true;
	}

	/**
	 * Change a connected provider's model.
	 *
	 * @param string $provider Provider slug.
	 * @param string $model    Model id.
	 * @return bool
	 */
	public function updateModel( string $provider, string $model ): bool {
		$model = self::cleanModel( $model );
		if ( '' === $model || ! isset( $this->data['providers'][ $provider ] ) ) {
			return false;
		}
		$this->data['providers'][ $provider ]['model'] = $model;
		return true;
	}

	/**
	 * Provider adapter for the active provider, or null if none is usable.
	 *
	 * Wrapped in the usage meter, so limits apply and tokens are recorded.
	 *
	 * @param array  $options ProviderFactory options.
	 * @param string $plugin  Plugin making the calls, for the usage rows.
	 * @return ProviderInterface|null
	 */
	public function makeActiveProvider( array $options = array(), string $plugin = '' ) {
		$active = $this->getActiveProvider();
		if ( '' === $active ) {
			return null;
		}
		$provider = $this->makeProvider( $active, $options );
		return null === $provider ? null : new MeteredProvider( $provider, $this->id(), $plugin, $this->getModel( $active ) );
	}

	/**
	 * Provider adapter for one connected provider.
	 *
	 * @param string $provider Provider slug.
	 * @param array  $options  ProviderFactory options.
	 * @return ProviderInterface|null
	 */
	public function makeProvider( string $provider, array $options = array() ) {
		if ( ! $this->isConnected( $provider ) ) {
			return null;
		}
		return ProviderFactory::make( $provider, $this->getApiKey( $provider ), $this->getModel( $provider ), $options );
	}

	/**
	 * State safe to send to the browser: no keys, only the last 4 characters.
	 *
	 * @return array
	 */
	public function publicState(): array {
		$providers = array();
		foreach ( Models::PROVIDERS as $slug ) {
			$resolved           = $this->resolveKey( $slug );
			$providers[ $slug ] = array(
				'connected'       => $this->isConnected( $slug ),
				'needs_reconnect' => $this->needsReconnect( $slug ),
				'key_source'      => in_array( $slug, Models::REQUIRES_KEY, true ) ? $resolved['source'] : KeyResolver::SOURCE_NONE,
				'masked_key'      => KeyResolver::mask( $resolved['key'] ),
				'model'           => $this->getModel( $slug ),
				'model_list'      => isset( Models::MODEL_LISTS[ $slug ] ) ? Models::MODEL_LISTS[ $slug ] : array(),
				'requires_key'    => in_array( $slug, Models::REQUIRES_KEY, true ),
			);
		}

		return array(
			'id'                 => $this->id,
			'active_provider'    => $this->getActiveProvider(),
			'providers'          => $providers,
			'managed_by_network' => $this->managed,
		);
	}

	/**
	 * Resolve a provider's key.
	 *
	 * @param string $provider Provider slug.
	 * @return array{key: string, source: string, status: string}
	 */
	private function resolveKey( string $provider ): array {
		if ( ! in_array( $provider, Models::REQUIRES_KEY, true ) ) {
			return array(
				'key'    => '',
				'source' => KeyResolver::SOURCE_NONE,
				'status' => KeyResolver::STATUS_MISSING,
			);
		}
		$stored = isset( $this->data['providers'][ $provider ]['key'] ) ? (string) $this->data['providers'][ $provider ]['key'] : '';
		return $this->keys->resolve( $provider, $stored );
	}

	/**
	 * Keep only characters a model id can contain.
	 *
	 * @param string $model Raw model id.
	 * @return string
	 */
	private static function cleanModel( string $model ): string {
		return (string) preg_replace( '/[^A-Za-z0-9._:\-\/]/', '', $model );
	}
}
