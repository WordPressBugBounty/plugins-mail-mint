<?php
/**
 * "AI-created" mark on campaigns: set when the assistant (copilot or MCP)
 * creates a campaign, cleared the first time a person saves it in the
 * campaign editor. The campaign list shows an "AI-created" badge while set.
 *
 * @package Mint\MRM\Internal\AI
 */

namespace Mint\MRM\Internal\AI;

use Mint\MRM\DataBase\Models\CampaignModel;
use Mint\MRM\DataBase\Tables\CampaignSchema;

defined( 'ABSPATH' ) || exit;

/**
 * Campaign AI-created mark (campaign meta `ai_created` = ability name).
 */
class AiCreatedCampaigns {

    const META_KEY = 'ai_created';

    /**
     * Hooks.
     *
     * @return void
     */
    public static function register() {
        add_action( 'mailmint_campaign_created', [ __CLASS__, 'onCreated' ], 10, 1 );
    }

    /**
     * Whether code runs inside an AI tool call (ai-core loaded).
     *
     * @return bool
     */
    private static function aiActive(): bool {
        return class_exists( '\\GetWPF\\AICore\\Audit\\AiCreated' ) && \GetWPF\AICore\Audit\AiCreated::active();
    }

    /**
     * Mark a campaign created inside an AI tool call.
     *
     * @param int $campaign_id Campaign.
     * @return void
     */
    public static function onCreated( $campaign_id ) {
        $campaign_id = (int) $campaign_id;
        if ( $campaign_id <= 0 || ! self::aiActive() || self::isMarked( $campaign_id ) ) {
            return;
        }
        CampaignModel::insert_campaign_meta( $campaign_id, self::META_KEY, \GetWPF\AICore\Audit\AiCreated::ability() );
    }

    /**
     * A person saved the campaign: drop the mark.
     *
     * @param int $campaign_id Campaign.
     * @return void
     */
    public static function clear( $campaign_id ) {
        if ( self::aiActive() ) {
            return;
        }
        global $wpdb;
        $wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->prefix . CampaignSchema::$campaign_meta_table,
            [
                'campaign_id' => (int) $campaign_id,
                'meta_key'    => self::META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
            ]
        );
    }

    /**
     * Whether a campaign carries the mark.
     *
     * @param int $campaign_id Campaign.
     * @return bool
     */
    public static function isMarked( $campaign_id ): bool {
        return ! empty( CampaignModel::get_campaign_meta_value( (int) $campaign_id, self::META_KEY ) );
    }

    /**
     * Marked ids among a list of campaign ids (one query, for list screens).
     *
     * @param int[] $ids Campaign ids.
     * @return int[]
     */
    public static function markedAmong( array $ids ): array {
        $ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
        if ( empty( $ids ) ) {
            return [];
        }
        global $wpdb;
        $table = $wpdb->prefix . CampaignSchema::$campaign_meta_table;
        $in    = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        $rows = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT campaign_id FROM {$table} WHERE meta_key = %s AND campaign_id IN ({$in})", array_merge( [ self::META_KEY ], $ids ) ) );
        return array_map( 'intval', (array) $rows );
    }
}
