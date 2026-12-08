<?php
/**
 * Blast radius of a call awaiting approval: how many records or people it
 * affects, shown on the confirmation card ("This emails 4,213 contacts").
 * Above the bulk threshold the card asks the user to type the number.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Agent;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Settings\Settings;

/**
 * Impact of a pending call.
 */
final class Impact {

	/**
	 * Default bulk threshold (records).
	 */
	const DEFAULT_THRESHOLD = 100;

	/**
	 * Argument keys whose list length counts as affected records.
	 */
	const LIST_KEYS = array( 'ids', 'contact_ids', 'contacts', 'emails', 'user_ids', 'order_ids', 'step_ids', 'funnel_ids', 'campaign_ids', 'people', 'records' );

	/**
	 * Impact of one call, or null when unknown.
	 *
	 * Hosts answer first (they can count a list's or segment's members);
	 * otherwise the longest list argument counts. Filter:
	 * `getwpf_ai/call_impact` ( ?array $impact, string $name, array $args ).
	 *
	 * @param Host   $host Host.
	 * @param string $name Tool.
	 * @param array  $args Arguments.
	 * @return array{count: int, label: string}|null
	 */
	public static function of( Host $host, string $name, array $args ) {
		$impact = $host->impact( $name, $args );
		if ( null === $impact ) {
			$impact = self::fromArguments( $args );
		}
		$impact = apply_filters( 'getwpf_ai/call_impact', $impact, $name, $args );
		if ( ! is_array( $impact ) || ! isset( $impact['count'] ) ) {
			return null;
		}
		return array(
			'count' => max( 0, (int) $impact['count'] ),
			'label' => isset( $impact['label'] ) && '' !== (string) $impact['label'] ? (string) $impact['label'] : 'records',
		);
	}

	/**
	 * Count from the longest list argument.
	 *
	 * @param array $args Arguments.
	 * @return array{count: int, label: string}|null
	 */
	public static function fromArguments( array $args ) {
		$best = null;
		foreach ( self::LIST_KEYS as $key ) {
			if ( ! isset( $args[ $key ] ) ) {
				continue;
			}
			$value = $args[ $key ];
			if ( is_string( $value ) ) {
				$value = array_filter( array_map( 'trim', explode( ',', $value ) ), 'strlen' );
			}
			if ( is_array( $value ) && ( null === $best || count( $value ) > $best['count'] ) ) {
				$best = array(
					'count' => count( $value ),
					'label' => self::labelFor( $key ),
				);
			}
		}
		return $best;
	}

	/**
	 * Bulk threshold: settings `safety.bulk_threshold`, filter
	 * `getwpf_ai/bulk_threshold`. 0 turns typed confirmation off.
	 *
	 * @return int
	 */
	public static function threshold(): int {
		$all       = Settings::all();
		$threshold = isset( $all['safety']['bulk_threshold'] ) ? (int) $all['safety']['bulk_threshold'] : self::DEFAULT_THRESHOLD;
		return max( 0, (int) apply_filters( 'getwpf_ai/bulk_threshold', $threshold ) );
	}

	/**
	 * Save the bulk threshold (0 = never ask to type).
	 *
	 * @param int $threshold Records.
	 * @return void
	 */
	public static function setThreshold( int $threshold ) {
		$all           = Settings::all();
		$all['safety'] = ( isset( $all['safety'] ) && is_array( $all['safety'] ) ? $all['safety'] : array() );

		$all['safety']['bulk_threshold'] = max( 0, $threshold );
		Settings::save( $all );
	}

	/**
	 * Number the user must type to approve, or 0 when no typing is needed.
	 *
	 * @param array|null $impact Impact.
	 * @return int
	 */
	public static function typedConfirm( $impact ): int {
		$threshold = self::threshold();
		if ( 0 === $threshold || ! is_array( $impact ) ) {
			return 0;
		}
		return $impact['count'] > $threshold ? (int) $impact['count'] : 0;
	}

	/**
	 * Label for a list key.
	 *
	 * @param string $key Key.
	 * @return string
	 */
	private static function labelFor( string $key ): string {
		$labels = array(
			'contact_ids'  => 'contacts',
			'contacts'     => 'contacts',
			'emails'       => 'people',
			'people'       => 'people',
			'user_ids'     => 'users',
			'order_ids'    => 'orders',
			'step_ids'     => 'steps',
			'funnel_ids'   => 'funnels',
			'campaign_ids' => 'campaigns',
		);
		return isset( $labels[ $key ] ) ? $labels[ $key ] : 'records';
	}
}
