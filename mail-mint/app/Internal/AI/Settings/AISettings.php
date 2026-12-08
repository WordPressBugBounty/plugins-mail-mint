<?php
/**
 * AISettings — Mail Mint's view of the shared AI settings in ai-core.
 *
 * Since ai-core, the AI connection is stored once per site in
 * `getwpf_ai_settings` (see getwpf/ai-core Settings) and can be shared with
 * WPFunnels or kept separate. This class keeps Mail Mint's original static
 * API so existing callers (REST controllers, admin assets, agent loop) work
 * unchanged; every method reads or writes Mail Mint's profile in ai-core.
 *
 * The old `_mrm_ai_settings` option is no longer written. ai-core migrates
 * it once and leaves it untouched so a downgrade keeps working.
 *
 * @package Mint\MRM\Internal\AI
 */

namespace Mint\MRM\Internal\AI\Settings;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Providers\Models;
use GetWPF\AICore\Settings\Profile;
use GetWPF\AICore\Settings\Settings;
use GetWPF\AICore\Rest\SettingsController;

class AISettings {

    /** Slug Mail Mint is registered under in ai-core. */
    public const PLUGIN = 'mail-mint';

    /** Legacy option, read once by ai-core's migration. */
    public const OPTION_KEY = '_mrm_ai_settings';

    public const PROVIDERS      = Models::PROVIDERS;
    public const REQUIRES_KEY   = Models::REQUIRES_KEY;
    public const DEFAULT_MODELS = Models::DEFAULT_MODELS;
    public const RETIRED_MODELS = Models::RETIRED_MODELS;
    public const MODEL_LISTS    = Models::MODEL_LISTS;

    /**
     * Whether ai-core has booted (its classes exist from plugins_loaded:1).
     */
    public static function coreReady(): bool {
        return class_exists( Settings::class );
    }

    /**
     * Mail Mint's connection profile: shared, or its own separate one.
     */
    public static function profile(): ?Profile {
        return self::coreReady() ? Settings::profileFor( self::PLUGIN ) : null;
    }

    /**
     * Legacy-shaped settings array, for any code that still reads it.
     */
    public static function all(): array {
        $profile = self::profile();
        if ( ! $profile ) {
            return [];
        }
        return [
            'enabled'             => self::isEnabled(),
            'active_provider'     => $profile->getActiveProvider(),
            'custom_instructions' => self::pluginInstructions(),
        ];
    }

    public static function getActiveProvider(): string {
        $profile = self::profile();
        return $profile ? $profile->getActiveProvider() : '';
    }

    /**
     * Assistant on/off for Mail Mint: the site-wide AI switch and Mail Mint's
     * own switch must both be on.
     */
    public static function isEnabled(): bool {
        return self::coreReady() && Settings::isPluginEnabled( self::PLUGIN );
    }

    /**
     * Turning Mail Mint's assistant on also turns the site-wide AI switch on.
     * Turning it off affects Mail Mint only, never WPFunnels.
     */
    public static function setEnabled( bool $enabled ): void {
        if ( ! self::coreReady() ) {
            return;
        }
        Settings::updatePluginConfig( self::PLUGIN, [ 'enabled' => $enabled ] );
        if ( $enabled && ! Settings::isEnabled() ) {
            Settings::setEnabled( true );
        }
    }

    public static function isConnected( string $provider ): bool {
        $profile = self::profile();
        return $profile ? $profile->isConnected( $provider ) : false;
    }

    public static function getModel( string $provider ): string {
        $profile = self::profile();
        return $profile ? $profile->getModel( $provider ) : Models::resolve( $provider );
    }

    /**
     * Plain API key for a provider, or '' when not connected / no key needed.
     */
    public static function getApiKey( string $provider ): string {
        $profile = self::profile();
        return $profile ? $profile->getApiKey( $provider ) : '';
    }

    /**
     * Instructions injected into every system prompt: the site-wide
     * instructions first, then Mail Mint's own.
     */
    public static function getCustomInstructions(): string {
        return self::coreReady() ? Settings::instructionsFor( self::PLUGIN ) : '';
    }

    public static function saveCustomInstructions( string $text ): void {
        if ( self::coreReady() ) {
            Settings::updatePluginConfig( self::PLUGIN, [ 'instructions' => sanitize_textarea_field( $text ) ] );
        }
    }

    /**
     * Store a provider connection in Mail Mint's profile and make it active.
     * Connecting opts the admin into the feature, so the assistant is enabled.
     *
     * @return true|\WP_Error
     */
    public static function connect( string $provider, string $api_key, string $model = '' ) {
        $profile = self::profile();
        if ( ! $profile ) {
            return new \WP_Error( 'ai_core_missing', __( 'The AI module is not loaded.', 'mrm' ) );
        }
        $result = $profile->connect( $provider, $api_key, sanitize_text_field( $model ) );
        if ( true !== $result ) {
            return $result;
        }
        Settings::saveProfile( $profile );
        self::setEnabled( true );
        return true;
    }

    public static function disconnect( string $provider ): void {
        $profile = self::profile();
        if ( $profile ) {
            $profile->disconnect( $provider );
            Settings::saveProfile( $profile );
        }
    }

    public static function setActiveProvider( string $provider ): bool {
        $profile = self::profile();
        if ( ! $profile || ! $profile->setActiveProvider( $provider ) ) {
            return false;
        }
        Settings::saveProfile( $profile );
        self::setEnabled( true );
        return true;
    }

    /**
     * Update the stored model for a connected provider without re-entering the key.
     */
    public static function updateModel( string $provider, string $model ): bool {
        $profile = self::profile();
        if ( ! $profile || ! $profile->isConnected( $provider ) || ! $profile->updateModel( $provider, sanitize_text_field( $model ) ) ) {
            return false;
        }
        Settings::saveProfile( $profile );
        return true;
    }

    /**
     * Frontend-safe view: connection status + masked key tail per provider,
     * plus whether the connection is shared and with which plugins.
     */
    public static function publicState(): array {
        $profile = self::profile();
        if ( ! $profile ) {
            return [
                'enabled'             => false,
                'active_provider'     => '',
                'providers'           => [],
                'custom_instructions' => '',
                'connection'          => 'shared',
                'shared_with'         => [],
                'core_ready'          => false,
            ];
        }

        $state   = $profile->publicState();
        $plugins = SettingsController::plugins();
        unset( $plugins[ self::PLUGIN ] );

        return [
            'enabled'             => self::isEnabled(),
            'active_provider'     => $state['active_provider'],
            'providers'           => $state['providers'],
            'custom_instructions' => self::pluginInstructions(),
            'global_instructions' => Settings::globalInstructions(),
            'connection'          => Settings::usesSeparateProfile( self::PLUGIN ) ? 'own' : 'shared',
            'shared_with'         => array_values( $plugins ),
            'outdated_plugins'    => method_exists( SettingsController::class, 'outdatedPlugins' ) ? SettingsController::outdatedPlugins() : [],
            'killed'              => method_exists( Settings::class, 'isKilled' ) && Settings::isKilled(),
            'killed_by_constant'  => method_exists( Settings::class, 'killedByConstant' ) && Settings::killedByConstant(),
            'core_ready'          => true,
        ];
    }

    /**
     * Mail Mint's own instructions (without the site-wide ones).
     */
    private static function pluginInstructions(): string {
        return self::coreReady() ? Settings::pluginConfig( self::PLUGIN )['instructions'] : '';
    }
}
