<?php
/**
 * Resolves who a campaign reaches.
 *
 * Count and send both build the same eligibility clause here, so the number a user
 * sees is the number of contacts the send queues.
 *
 * @package Mint\MRM\Internal\Campaign
 * @since 1.33.0
 */

namespace Mint\MRM\Internal\Campaign;

use Mint\MRM\DataBase\Models\CampaignModel;
use Mint\MRM\DataBase\Models\ContactGroupModel;
use Mint\MRM\DataBase\Models\ContactGroupPivotModel;
use Mint\MRM\DataBase\Tables\ContactGroupPivotSchema;
use Mint\MRM\Internal\Admin\Segmentation\SegmentFilterService;
use MRM\Common\MrmCommon;

/**
 * Every method takes a recipients array, the shape stored in the campaign's `recipients` meta:
 * `lists`, `tags`, `segments`, `exclude_lists`, `exclude_tags` and `exclude_segments`, each a list of `{ id }` rows
 * (`exclude_segments` rows also keep the `title` they had when picked, so a deleted one can still be named).
 *
 * @since 1.33.0
 */
class CampaignRecipients {

	/**
	 * Read the recipients array of a saved campaign.
	 *
	 * @param int $campaign_id Campaign id.
	 * @return array
	 * @since 1.33.0
	 */
	public static function forCampaign( $campaign_id ) {
		// Some rows hold the array serialized twice.
		$recipients = maybe_unserialize( maybe_unserialize( CampaignModel::get_campaign_meta_value( (int) $campaign_id, 'recipients' ) ) );

		return is_array( $recipients ) ? $recipients : array();
	}

	/**
	 * Build the eligibility clause on `mint_contacts AS c1`.
	 *
	 * Audience (segments, else lists and tags, else everyone), subscribed only, minus the excluded lists, tags and segments.
	 * An exclusion that cannot run matches nobody, so nobody the owner meant to leave out is ever emailed.
	 *
	 * @param array $recipients Recipients array.
	 * @return string SQL WHERE clause.
	 * @since 1.33.0
	 */
	public static function where( array $recipients ) {
		global $wpdb;

		if ( null !== self::exclusionProblem( $recipients ) ) {
			return SegmentFilterService::MATCH_NOBODY;
		}

		$segment_ids = self::ids( $recipients, 'segments' );
		$group_ids   = array_merge( self::ids( $recipients, 'lists' ), self::ids( $recipients, 'tags' ) );
		$audience    = '1=1';

		if ( $segment_ids ) {
			// Segments are a Pro feature: without Pro a segment campaign reaches nobody.
			$audience = MrmCommon::is_mailmint_pro_active()
				? '( ' . ( new SegmentFilterService() )->whereForSegments( $segment_ids ) . ' )'
				: SegmentFilterService::MATCH_NOBODY;
		} elseif ( $group_ids ) {
			$pivot_table = $wpdb->prefix . ContactGroupPivotSchema::$table_name;
			$audience    = "c1.id IN ( SELECT contact_id FROM `{$pivot_table}` WHERE group_id IN ( " . implode( ', ', $group_ids ) . ' ) )';
		}

		$exclude_ids = array_merge( self::ids( $recipients, 'exclude_lists' ), self::ids( $recipients, 'exclude_tags' ) );

		$where       = "{$audience} AND c1.status = 'subscribed'" . ContactGroupPivotModel::not_in_groups_sql( 'c1.id', $exclude_ids );
		$exclude_seg = self::ids( $recipients, 'exclude_segments' );

		// IS NOT TRUE keeps a contact the segment's rules cannot say anything about, as "none of" does.
		return $exclude_seg ? $where . ' AND ( ( ' . ( new SegmentFilterService() )->whereForSegments( $exclude_seg ) . ' ) IS NOT TRUE )' : $where;
	}

	/**
	 * Why the excluded segments of a campaign cannot be worked out, if they cannot.
	 *
	 * They cannot when Pro is not active, or an excluded segment no longer exists or its rules cannot run.
	 *
	 * @param array $recipients Recipients array.
	 * @return \WP_Error|null Null when there is nothing to exclude or every excluded segment can run.
	 * @since 1.33.0
	 */
	public static function exclusionProblem( array $recipients ) {
		$rows = isset( $recipients['exclude_segments'] ) && is_array( $recipients['exclude_segments'] ) ? $recipients['exclude_segments'] : array();
		if ( ! self::ids( $recipients, 'exclude_segments' ) ) {
			return null;
		}

		if ( ! MrmCommon::is_mailmint_pro_active() ) {
			return new \WP_Error( 'mint_campaign_exclusion_problem', __( 'This campaign leaves out a segment, and segments need Mail Mint Pro, which is not active. Nobody will be emailed until Pro is active again.', 'mrm' ), array( 'status' => 422 ) );
		}

		$engine = new SegmentFilterService();
		foreach ( $rows as $row ) {
			$id = is_array( $row ) && isset( $row['id'] ) ? absint( $row['id'] ) : 0;
			if ( $id && ! $engine->segmentCanRun( $id ) ) {
				$found = is_array( $row ) && ! empty( $row['title'] ) ? null : ContactGroupModel::get( $id );
				$title = is_array( $row ) && ! empty( $row['title'] ) ? $row['title'] : ( is_array( $found ) && ! empty( $found['title'] ) ? $found['title'] : '' );

				if ( '' === $title ) {
					// Deleted, and the request carried no title: the editor marks which one.
					return new \WP_Error( 'mint_campaign_exclusion_problem', __( 'An excluded segment was deleted, so nobody will be emailed. Remove it from Exclude.', 'mrm' ), array( 'status' => 422 ) );
				}

				/* translators: %s: The title of the excluded segment. */
				return new \WP_Error( 'mint_campaign_exclusion_problem', sprintf( __( 'The excluded segment "%s" was deleted or its rules cannot run, so nobody will be emailed. Remove it from Exclude, or fix the segment.', 'mrm' ), sanitize_text_field( $title ) ), array( 'status' => 422 ) );
			}
		}

		return null;
	}

	/**
	 * Count the contacts a campaign reaches.
	 *
	 * @param array $recipients Recipients array.
	 * @return int|\WP_Error
	 * @since 1.33.0
	 */
	public static function count( array $recipients ) {
		$problem = self::exclusionProblem( $recipients );

		return $problem ? $problem : ( new SegmentFilterService() )->count( self::where( $recipients ) );
	}

	/**
	 * Count the subscribed contacts of one segment, with no exclusions.
	 *
	 * @param int $segment_id Segment id.
	 * @return int|\WP_Error
	 * @since 1.33.0
	 */
	public static function countForSegment( $segment_id ) {
		return self::count( array( 'segments' => array( array( 'id' => $segment_id ) ) ) );
	}

	/**
	 * Get the next page of recipients after a contact id, ordered by id.
	 *
	 * @param array $recipients Recipients array.
	 * @param int   $after_id Last contact id of the previous page, 0 for the first page.
	 * @param int   $limit Page size.
	 * @return array|\WP_Error Rows of `id` and `email`.
	 * @since 1.33.0
	 */
	public static function batch( array $recipients, $after_id, $limit ) {
		$problem = self::exclusionProblem( $recipients );
		if ( $problem ) {
			return $problem;
		}

		return ( new SegmentFilterService() )->batchAfter( self::where( $recipients ), (int) $after_id, (int) $limit );
	}

	/**
	 * Get every recipient of a campaign, ordered by id.
	 *
	 * @param array $recipients Recipients array.
	 * @return array|\WP_Error Rows of `id` and `email`.
	 * @since 1.33.0
	 */
	public static function all( array $recipients ) {
		return self::batch( $recipients, 0, PHP_INT_MAX );
	}

	/**
	 * Pull the integer ids out of one key of the recipients array.
	 *
	 * @param array  $recipients Recipients array.
	 * @param string $key Key to read.
	 * @return int[]
	 * @since 1.33.0
	 */
	private static function ids( array $recipients, $key ) {
		$rows = isset( $recipients[ $key ] ) && is_array( $recipients[ $key ] ) ? $recipients[ $key ] : array();

		return array_values( array_unique( array_filter( array_map( 'absint', array_column( $rows, 'id' ) ) ) ) );
	}
}
