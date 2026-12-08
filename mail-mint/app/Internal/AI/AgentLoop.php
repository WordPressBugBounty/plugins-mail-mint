<?php
/**
 * AgentLoop — Mail Mint's entry point to the shared ai-core agent loop.
 *
 * The loop itself lives in getwpf/ai-core (GetWPF\AICore\Agent\AgentLoop);
 * Mail Mint's specifics come from CopilotHost. This class keeps the old
 * static API for the legacy mrm/v1/ai/* routes, the eval scripts and any
 * third-party caller.
 *
 * States returned by step():
 *   running              — tools executed; client should call step() again
 *   pending_confirmation — a tool call awaits user approval (confirm())
 *   done                 — final assistant text produced
 *   error                — provider or loop failure (message included)
 *
 * @package Mint\MRM\Internal\AI
 */

namespace Mint\MRM\Internal\AI;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Agent\AgentLoop as CoreLoop;

class AgentLoop {

    /**
     * Upper bound on autonomous model calls per user turn (kept in sync with
     * the client-side cap in useAgentLoop.js).
     */
    public const MAX_STEPS_PER_TURN = 25;

    /**
     * Run one loop iteration for a conversation.
     *
     * @param int           $conversation_id Conversation to advance.
     * @param callable|null $on_delta        function( string $text_chunk ): void — streams the
     *                                       model turn; everything else is identical.
     */
    public static function step( int $conversation_id, ?callable $on_delta = null ): array {
        if ( ! self::ready() ) {
            return self::unavailable();
        }
        return CoreLoop::step( CopilotHost::instance(), $conversation_id, $on_delta );
    }

    /**
     * Resolve a pending confirmation: execute or refuse the queued calls.
     */
    public static function confirm( int $conversation_id, bool $approve, string $deny_reason = '', string $scope = 'once' ): array {
        if ( ! self::ready() ) {
            return self::unavailable();
        }
        return CoreLoop::confirm( CopilotHost::instance(), $conversation_id, $approve, $deny_reason, $scope );
    }

    /**
     * Normalize queued calls for the confirmation UI.
     *
     * @param mixed $pending Stored pending calls.
     * @return array Client-shaped pending calls.
     */
    public static function pendingForClient( $pending ): array {
        if ( ! self::ready() ) {
            return [];
        }
        return CoreLoop::pendingForClient( CopilotHost::instance(), $pending );
    }

    /**
     * Whether the shared loop is loaded.
     */
    private static function ready(): bool {
        return class_exists( CoreLoop::class );
    }

    /**
     * Error state when ai-core is missing.
     */
    private static function unavailable(): array {
        return [
            'status'      => 'error',
            'code'        => 'ai_core_missing',
            'message'     => __( 'The AI module is not loaded.', 'mrm' ),
            'retry_after' => null,
        ];
    }
}
