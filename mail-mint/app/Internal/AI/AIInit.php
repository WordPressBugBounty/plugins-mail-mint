<?php
/**
 * AIInit — resolves the AI provider for Mail Mint's assistant.
 *
 * Provider adapters live in the shared getwpf/ai-core package; this class
 * picks the one for Mail Mint's connection profile.
 *
 * @package Mint\MRM\Internal\AI
 */

namespace Mint\MRM\Internal\AI;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Providers\ProviderFactory;
use GetWPF\AICore\Providers\ProviderInterface;
use Mint\MRM\Internal\AI\Settings\AISettings;

class AIInit {

    /**
     * Build an adapter for a provider slug, or null for an unknown provider.
     */
    public static function makeProvider( string $provider, string $api_key, string $model = '' ): ?ProviderInterface {
        if ( ! AISettings::coreReady() ) {
            return null;
        }
        return ProviderFactory::make( $provider, $api_key, $model );
    }

    /**
     * The provider Mail Mint's assistant should use right now.
     *
     * @return ProviderInterface|\WP_Error
     */
    public static function activeProvider() {
        /**
         * Replace the provider (tests, or a site-specific adapter). Return an
         * object implementing GetWPF\AICore\Providers\ProviderInterface.
         *
         * @param ProviderInterface|null $provider Null to use the configured one.
         */
        $override = apply_filters( 'mail_mint/ai/provider_override', null );
        if ( $override instanceof ProviderInterface ) {
            return $override;
        }

        if ( ! AISettings::coreReady() ) {
            return new \WP_Error( 'ai_core_missing', 'The AI module is not loaded.' );
        }
        if ( ! AISettings::isEnabled() ) {
            return new \WP_Error( 'ai_disabled', 'The AI Assistant is turned off. Enable it under Mail Mint → Settings → AI.' );
        }

        $profile = AISettings::profile();
        $active  = $profile->getActiveProvider();
        if ( '' === $active ) {
            foreach ( AISettings::REQUIRES_KEY as $slug ) {
                if ( $profile->needsReconnect( $slug ) ) {
                    return new \WP_Error( 'ai_reconnect_needed', 'The saved AI API key can no longer be read (the site security keys changed). Reconnect under Mail Mint → Settings → AI.' );
                }
            }
            return new \WP_Error( 'ai_not_connected', 'No AI provider is connected. Connect one under Mail Mint → Settings → AI.' );
        }

        $adapter = $profile->makeActiveProvider( [], 'mail-mint' );
        return $adapter ?: new \WP_Error( 'ai_not_connected', 'Unknown AI provider configured.' );
    }
}
