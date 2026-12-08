<?php
/**
 * One-time migration from the plugins' own AI settings into ai-core.
 *
 * Reads Mail Mint's `_mrm_ai_settings` and WPFunnels' `_wpfnl_ai_settings`
 * (spec §3.6) and writes `getwpf_ai_settings`:
 *
 * | Existing state                               | Result                                        |
 * |----------------------------------------------|-----------------------------------------------|
 * | only Mail Mint connected                     | its connection becomes 'shared'               |
 * | only WPFunnels connected                     | its connection becomes 'shared'               |
 * | both connected, same active provider and key | one 'shared' profile (providers merged)       |
 * | both connected, different                    | MM → 'shared', WPF → 'wpfunnels' + notice     |
 * | WPFunnels set to use Mail Mint's connection  | WPFunnels → 'shared'                          |
 *
 * Custom instructions move to each plugin's instructions. The old options
 * are left untouched so a downgrade keeps working. Legacy keys that no
 * longer decrypt are dropped (the admin reconnects), never re-encrypted
 * as garbage.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Settings;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Providers\Models;
use GetWPF\AICore\Security\Crypto;

/**
 * Legacy settings migration.
 */
final class Migration {

	const MAIL_MINT_OPTION = '_mrm_ai_settings';
	const WPFUNNELS_OPTION = '_wpfnl_ai_settings';

	/**
	 * Notice id stored when two different connections were found.
	 */
	const NOTICE_TWO_CONNECTIONS = 'two_connections';

	/**
	 * Run once: only while getwpf_ai_settings does not exist.
	 *
	 * @return bool Whether a migration ran.
	 */
	public static function maybeRun(): bool {
		if ( Settings::exists() ) {
			return false;
		}
		Settings::save( self::build( self::readOption( self::MAIL_MINT_OPTION ), self::readOption( self::WPFUNNELS_OPTION ) ) );
		return true;
	}

	/**
	 * Build ai-core settings from the two legacy options.
	 *
	 * @param array|null $mm  Mail Mint settings, or null if absent.
	 * @param array|null $wpf WPFunnels settings, or null if absent.
	 * @return array
	 */
	public static function build( $mm, $wpf ): array {
		$mm_profile  = null === $mm ? null : self::toProfile( $mm, Crypto::LEGACY_MAIL_MINT );
		$wpf_profile = null === $wpf ? null : self::toProfile( $wpf, Crypto::LEGACY_WPFUNNELS );

		$mm_connected  = $mm_profile && self::hasConnection( $mm_profile );
		$wpf_connected = $wpf_profile && self::hasConnection( $wpf_profile );
		$wpf_uses_mm   = is_array( $wpf ) && ! empty( $wpf['use_mail_mint_connection'] );

		$profiles = array();
		$plugins  = array(
			'mail-mint' => array( 'profile' => Settings::SHARED ),
			'wpfunnels' => array( 'profile' => Settings::SHARED ),
		);
		$notices  = array();

		if ( $mm_connected && ( ! $wpf_connected || $wpf_uses_mm ) ) {
			$profiles[ Settings::SHARED ] = $mm_profile;
		} elseif ( $wpf_connected && ! $mm_connected ) {
			$profiles[ Settings::SHARED ] = $wpf_profile;
		} elseif ( $mm_connected && $wpf_connected ) {
			if ( self::sameConnection( $mm_profile, $wpf_profile ) ) {
				$profiles[ Settings::SHARED ] = self::merge( $mm_profile, $wpf_profile );
			} else {
				$profiles[ Settings::SHARED ]    = $mm_profile;
				$profiles['wpfunnels']           = $wpf_profile;
				$plugins['wpfunnels']['profile'] = 'wpfunnels';
				$notices[]                       = self::NOTICE_TWO_CONNECTIONS;
			}
		}

		foreach ( array(
			'mail-mint' => $mm,
			'wpfunnels' => $wpf,
		) as $slug => $legacy ) {
			if ( ! is_array( $legacy ) ) {
				continue;
			}
			if ( isset( $legacy['enabled'] ) ) {
				$plugins[ $slug ]['enabled'] = (bool) $legacy['enabled'];
			}
			if ( ! empty( $legacy['custom_instructions'] ) ) {
				$plugins[ $slug ]['instructions'] = (string) $legacy['custom_instructions'];
			}
		}

		// Never persist the plain keys used for comparison.
		foreach ( $profiles as $id => $profile ) {
			foreach ( $profile['providers'] as $slug => $row ) {
				unset( $profiles[ $id ]['providers'][ $slug ]['plain'] );
			}
		}

		$enabled = ( $mm_connected && ! empty( $mm['enabled'] ) ) || ( ( $wpf_connected || $wpf_uses_mm ) && ! empty( $wpf['enabled'] ) );

		return array(
			'enabled'   => $enabled,
			'profiles'  => $profiles,
			'plugins'   => $plugins,
			'notices'   => $notices,
			'migration' => array(
				'from_mail_mint' => null !== $mm,
				'from_wpfunnels' => null !== $wpf,
				'version'        => 1,
			),
		);
	}

	/**
	 * Notices left by the migration that the admin has not dismissed.
	 *
	 * @return string[]
	 */
	public static function pendingNotices(): array {
		$all = Settings::all();
		return isset( $all['notices'] ) && is_array( $all['notices'] ) ? array_values( $all['notices'] ) : array();
	}

	/**
	 * Dismiss a migration notice.
	 *
	 * @param string $notice Notice id.
	 * @return void
	 */
	public static function dismissNotice( string $notice ) {
		$all            = Settings::all();
		$all['notices'] = array_values( array_diff( self::pendingNotices(), array( $notice ) ) );
		Settings::save( $all );
	}

	/**
	 * Convert one legacy option into profile data with keys re-encrypted.
	 *
	 * @param array  $legacy  Legacy settings.
	 * @param string $context Legacy crypto context.
	 * @return array
	 */
	private static function toProfile( array $legacy, string $context ): array {
		$crypto    = new Crypto();
		$providers = array();
		$rows      = isset( $legacy['providers'] ) && is_array( $legacy['providers'] ) ? $legacy['providers'] : array();

		foreach ( $rows as $slug => $row ) {
			if ( ! in_array( $slug, Models::PROVIDERS, true ) || ! is_array( $row ) ) {
				continue;
			}
			$model = isset( $row['model'] ) ? (string) $row['model'] : '';

			if ( in_array( $slug, Models::REQUIRES_KEY, true ) ) {
				$plain = Crypto::decryptLegacy( isset( $row['key'] ) ? (string) $row['key'] : '', $context );
				if ( null === $plain || '' === $plain ) {
					continue;
				}
				$encrypted = $crypto->encrypt( $plain );
				if ( '' === $encrypted ) {
					continue;
				}
				$providers[ $slug ] = array(
					'key'   => $encrypted,
					'model' => $model,
					'plain' => $plain, // Comparison only; stripped before saving.
				);
			} elseif ( ! empty( $row['connected'] ) ) {
				$providers[ $slug ] = array(
					'connected' => true,
					'model'     => $model,
				);
			}
		}

		$active = isset( $legacy['active_provider'] ) ? (string) $legacy['active_provider'] : '';
		if ( ! isset( $providers[ $active ] ) ) {
			$active = (string) key( $providers );
		}

		return array(
			'active_provider' => $active,
			'providers'       => $providers,
		);
	}

	/**
	 * Whether a converted profile has any usable provider.
	 *
	 * @param array $profile Profile data.
	 * @return bool
	 */
	private static function hasConnection( array $profile ): bool {
		return ! empty( $profile['providers'] );
	}

	/**
	 * Same active provider and the same plain key (or both keyless).
	 *
	 * @param array $a Profile.
	 * @param array $b Profile.
	 * @return bool
	 */
	private static function sameConnection( array $a, array $b ): bool {
		$active = $a['active_provider'];
		if ( '' === $active || $active !== $b['active_provider'] ) {
			return false;
		}
		$key_a = isset( $a['providers'][ $active ]['plain'] ) ? $a['providers'][ $active ]['plain'] : '';
		$key_b = isset( $b['providers'][ $active ]['plain'] ) ? $b['providers'][ $active ]['plain'] : '';
		return hash_equals( $key_a, $key_b );
	}

	/**
	 * Union of providers; Mail Mint's entry wins on conflict.
	 *
	 * @param array $primary   Mail Mint profile.
	 * @param array $secondary WPFunnels profile.
	 * @return array
	 */
	private static function merge( array $primary, array $secondary ): array {
		$primary['providers'] = $primary['providers'] + $secondary['providers'];
		return $primary;
	}

	/**
	 * Read a legacy option: array or null if absent.
	 *
	 * @param string $name Option name.
	 * @return array|null
	 */
	private static function readOption( string $name ) {
		$value = get_option( $name, null );
		return is_array( $value ) ? $value : null;
	}
}
