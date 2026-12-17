<?php
/**
 * Mail Mint's copilot, as the shared ai-core agent loop sees it.
 *
 * The loop, tool gateway and getwpf/v1/ai/conversations routes live in
 * getwpf/ai-core; this adapter supplies Mail Mint's tools, prompt,
 * conversation store, confirmation wording and response envelope.
 *
 * @package Mint\MRM\Internal\AI
 */

namespace Mint\MRM\Internal\AI;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Agent\ConversationStore as Store;
use GetWPF\AICore\Agent\Host;
use GetWPF\AICore\Agent\StaticStore;
use Mint\MRM\Admin\API\Controllers\AIChatController;
use Mint\MRM\Internal\AI\Settings\AISettings;
use Mint\MRM\Utilities\Helper\PermissionManager;

/**
 * Copilot host for Mail Mint.
 */
class CopilotHost extends Host {

    /**
     * Tools that create or compose a campaign; the conversation binds to it.
     */
    private const CAMPAIGN_TOOLS = [ 'mail-mint/upsert-campaign', 'mail-mint/compose-campaign-email' ];

    /**
     * Shared instance.
     *
     * @var CopilotHost|null
     */
    private static $instance = null;

    /**
     * Store adapter.
     *
     * @var Store|null
     */
    private $store = null;

    /**
     * Shared instance.
     *
     * @return CopilotHost
     */
    public static function instance(): CopilotHost {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Register with ai-core (getwpf_ai/hosts).
     *
     * @param mixed $hosts Hosts.
     * @return array
     */
    public static function register( $hosts ): array {
        $hosts   = is_array( $hosts ) ? $hosts : [];
        $hosts[] = self::instance();
        return $hosts;
    }

    public function source(): string {
        return 'mail-mint';
    }

    public function toolPrefixes(): array {
        return [ 'mail-mint/' ];
    }

    /**
     * Blast radius for the confirmation card: sending or scheduling a
     * campaign counts the contacts it will email (same rules as the send:
     * subscribed, exclusions, segment). Other tools fall back to ai-core's
     * list-argument count.
     *
     * @param string $name      Tool.
     * @param array  $arguments Arguments.
     * @return array|null
     */
    public function impact( string $name, array $arguments ) {
        $action = (string) ( $arguments['action'] ?? '' );
        $id     = (int) ( $arguments['campaign_id'] ?? 0 );
        if ( 'mail-mint/change-campaign-status' !== $name || $id <= 0 || ! in_array( $action, [ 'schedule', 'resume' ], true ) ) {
            return null;
        }
        try {
            $count = \Mint\MRM\Internal\Campaign\CampaignRecipients::count( \Mint\MRM\Internal\Campaign\CampaignRecipients::forCampaign( $id ) );
            if ( is_wp_error( $count ) ) {
                return null;
            }
        } catch ( \Throwable $e ) {
            return null;
        }
        $campaign = \Mint\MRM\DataBase\Models\CampaignModel::get( $id );
        $title    = is_array( $campaign ) && ! empty( $campaign['title'] ) ? (string) $campaign['title'] : '';
        return [
            'count' => $count,
            /* translators: %s: campaign title */
            'label' => '' !== $title ? sprintf( __( 'contacts (campaign "%s")', 'mrm' ), $title ) : __( 'contacts', 'mrm' ),
        ];
    }

    public function label(): string {
        return __( 'Mail Mint', 'mrm' );
    }

    /**
     * Full-page assistant thread, for links from WPFunnels' history.
     *
     * @param int $conversation_id Id.
     * @return string
     */
    public function conversationUrl( int $conversation_id ): string {
        return admin_url( 'admin.php?page=mrm-admin#/ai-assistant/' . $conversation_id );
    }

    public function provider() {
        return AIInit::activeProvider();
    }

    public function systemPrompt( array $conversation ): string {
        return SystemPrompt::base();
    }

    public function contextPrompt( array $conversation ): string {
        return SystemPrompt::context( (string) $conversation['context_type'], (int) $conversation['context_id'] );
    }

    public function store(): Store {
        if ( null === $this->store ) {
            $this->store = new StaticStore( ConversationStore::class );
        }
        return $this->store;
    }

    public function canAccess( $request ) {
        $check  = PermissionManager::current_user_can( 'mint_view_dashboard' );
        $result = is_callable( $check ) ? call_user_func( $check, $request ) : $check;
        if ( is_wp_error( $result ) ) {
            // PermissionManager puts a string in data.status, which REST turns into a 500.
            return new \WP_Error( 'mail_mint_access_denied', $result->get_error_message(), [ 'status' => 403 ] );
        }
        return true === $result ? true : new \WP_Error( 'mail_mint_access_denied', __( 'Sorry, you are not authorized to perform this action.', 'mrm' ), [ 'status' => 403 ] );
    }

    public function alwaysConfirm(): array {
        return ToolGateway::alwaysConfirmTools();
    }

    public function describeCall( string $name, array $arguments ): string {
        return ToolGateway::describeCall( $name, $arguments );
    }

    public function describeCallDetails( string $name, array $arguments ): array {
        return ToolGateway::describeCallDetails( $name, $arguments );
    }

    /**
     * Campaign tools reuse the conversation's campaign when the model leaves
     * campaign_id out, so a later call never spawns a second campaign.
     */
    public function beforeCall( array $call, array $conversation ): array {
        if (
            'campaign' === ( $conversation['context_type'] ?? '' )
            && ! empty( $conversation['context_id'] )
            && in_array( $call['name'], self::CAMPAIGN_TOOLS, true )
            && empty( $call['arguments']['campaign_id'] )
        ) {
            $call['arguments']['campaign_id'] = (int) $conversation['context_id'];
        }
        return $call;
    }

    /**
     * Bind the conversation to the campaign a tool created or composed; the
     * copilot UI uses context_id to drive the live preview.
     */
    public function afterCall( array $call, array $result ): array {
        if ( ! in_array( $call['name'], self::CAMPAIGN_TOOLS, true ) ) {
            return [];
        }
        $decoded = json_decode( (string) $result['content'], true );
        if ( empty( $decoded['campaign_id'] ) ) {
            return [];
        }
        return [
            'context_type' => 'campaign',
            'context_id'   => (int) $decoded['campaign_id'],
        ];
    }

    public function decorateState( array $state ): array {
        return AIChatController::decorate( $state );
    }

    public function emptyReplyText(): string {
        return __( "I couldn't generate a response for this prompt. Please try asking again or rephrasing your prompt.", 'mrm' );
    }

    public function onToolExecuted( string $name, array $arguments, $result ) {
        do_action( 'mailmint_ai_tool_executed', $name, $arguments, $result );
    }

    public function onToolFailed( string $name, string $code ) {
        do_action( 'mailmint_ai_tool_failed', $name, $code );
    }

    public function prepareCreate( array $params ) {
        $message = trim( (string) ( $params['message'] ?? '' ) );
        if ( '' === $message ) {
            return new \WP_Error( 'missing_message', __( 'message is required.', 'mrm' ), [ 'status' => 400 ] );
        }
        if ( ! AISettings::isEnabled() ) {
            return new \WP_Error( 'ai_disabled', __( 'The AI Assistant is turned off. Enable it under Settings → AI.', 'mrm' ), [ 'status' => 400 ] );
        }
        $provider = AISettings::getActiveProvider();
        if ( '' === $provider ) {
            return new \WP_Error( 'ai_not_connected', __( 'No AI provider connected. Connect one first.', 'mrm' ), [ 'status' => 400 ] );
        }
        $context_type = (string) ( $params['context_type'] ?? '' );
        return [
            'message'      => $message,
            'context_type' => in_array( $context_type, AIChatController::CONTEXT_TYPES, true ) ? $context_type : 'dashboard',
            'context_id'   => (int) ( $params['context_id'] ?? 0 ),
            'title'        => mb_substr( $message, 0, 120 ),
            'provider'     => $provider,
        ];
    }

    public function onCreated( int $conversation_id, array $created ) {
        do_action( 'mailmint_ai_conversation_started', $conversation_id, $created['context_type'] );
    }

    public function formatConversation( array $conversation, array $messages, array $pending ): array {
        return AIChatController::conversationPayload( $conversation, $messages, $pending );
    }

    /**
     * Mail Mint's REST envelope: { code, message, data }.
     */
    public function respond( array $data, int $status = 200 ) {
        return new \WP_REST_Response(
            [
                'code'    => $status,
                'message' => '',
                'data'    => $data,
            ],
            $status
        );
    }
}
