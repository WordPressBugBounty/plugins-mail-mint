<?php
/**
 * REST: AI activity log (manage_options).
 *
 * GET getwpf/v1/ai/activity?user_id=&tool=&tier=&client=&mode=&plugin=&date_from=&date_to=&page=&per_page=
 * Add format=csv to get { filename, csv } with up to 5000 matching rows.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Rest;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Audit\ActivityLog;
use GetWPF\AICore\Audit\Undo;
use GetWPF\AICore\Usage\Meter;

/**
 * Activity log routes.
 */
final class ActivityController {

	/**
	 * CSV columns, in order.
	 */
	const CSV_COLUMNS = array( 'created_at', 'user_id', 'client', 'conversation_id', 'plugin', 'tool', 'tier', 'mode', 'status', 'error_code', 'affected', 'args' );

	/**
	 * Most rows in one CSV export.
	 */
	const CSV_LIMIT = 5000;

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public static function register() {
		register_rest_route(
			SettingsController::NAMESPACE_V1,
			'/ai/activity',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'list' ),
				'permission_callback' => array( SettingsController::class, 'canManage' ),
			)
		);
		register_rest_route(
			SettingsController::NAMESPACE_V1,
			'/ai/activity/(?P<id>\d+)/undo',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'undo' ),
				// The tool's own permission is checked in Undo::undo().
				'permission_callback' => array( SettingsController::class, 'canManage' ),
			)
		);
		register_rest_route(
			SettingsController::NAMESPACE_V1,
			'/ai/usage',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'usage' ),
				'permission_callback' => array( SettingsController::class, 'canManage' ),
			)
		);
	}

	/**
	 * POST undo one logged call.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public static function undo( $request ) {
		$result = Undo::undo( (int) $request->get_param( 'id' ) );
		return true === $result ? array( 'undone' => true ) : $result;
	}

	/**
	 * GET usage totals per day (from/to as Y-m-d, default last 30 days).
	 * Per-user/client/model rows only when the Pro filter enables them.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array
	 */
	public static function usage( $request ) {
		$to   = (string) $request->get_param( 'to' );
		$from = (string) $request->get_param( 'from' );
		$to   = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) ? $to : gmdate( 'Y-m-d' );
		$from = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) ? $from : gmdate( 'Y-m-d', strtotime( $to . ' -29 days' ) );

		/**
		 * Whether usage can be broken down by user, client, profile and model (Pro).
		 *
		 * @param bool $enabled Default false.
		 */
		$detailed = (bool) apply_filters( 'getwpf_ai/usage_details_enabled', false ) && 'detailed' === $request->get_param( 'view' );

		return array(
			'from'     => $from,
			'to'       => $to,
			'detailed' => $detailed,
			'rows'     => Meter::totals( $from, $to, $detailed ),
			'limits'   => Meter::limits(),
		);
	}

	/**
	 * GET rows (JSON page or CSV export).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array
	 */
	public static function list( $request ) {
		$filters = array();
		foreach ( array( 'tool', 'tier', 'client', 'mode', 'plugin', 'date_from', 'date_to' ) as $key ) {
			$value = $request->get_param( $key );
			if ( is_string( $value ) && '' !== $value ) {
				$filters[ $key ] = sanitize_text_field( $value );
			}
		}
		$user_id = (int) $request->get_param( 'user_id' );
		if ( $user_id > 0 ) {
			$filters['user_id'] = $user_id;
		}

		if ( 'csv' === $request->get_param( 'format' ) ) {
			$result = ActivityLog::query( $filters, 1, self::CSV_LIMIT );
			return array(
				'filename' => 'ai-activity-' . gmdate( 'Y-m-d' ) . '.csv',
				'csv'      => self::csv( $result['rows'] ),
				'total'    => $result['total'],
			);
		}

		$page     = max( 1, (int) $request->get_param( 'page' ) );
		$per_page = (int) $request->get_param( 'per_page' );
		$result   = ActivityLog::query( $filters, $page, $per_page > 0 ? $per_page : 50 );

		$undo = Undo::enabled();
		foreach ( $result['rows'] as &$row ) {
			$row['can_undo'] = $undo && ! empty( $row['snapshot_ref'] ) && 'undone' !== $row['status'] && Undo::supports( (string) $row['tool'] );
		}
		unset( $row );

		return array(
			'rows'           => $result['rows'],
			'total'          => $result['total'],
			'page'           => $page,
			'retention_days' => ActivityLog::retentionDays(),
			'undo_enabled'   => $undo,
		);
	}

	/**
	 * Rows as CSV text. Cells that a spreadsheet would run as a formula are
	 * prefixed with a quote.
	 *
	 * @param array $rows Rows.
	 * @return string
	 */
	public static function csv( array $rows ): string {
		$lines = array( implode( ',', self::CSV_COLUMNS ) );
		foreach ( $rows as $row ) {
			$cells = array();
			foreach ( self::CSV_COLUMNS as $column ) {
				$value = isset( $row[ $column ] ) ? (string) $row[ $column ] : '';
				if ( '' !== $value && in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
					$value = "'" . $value;
				}
				$cells[] = '"' . str_replace( '"', '""', $value ) . '"';
			}
			$lines[] = implode( ',', $cells );
		}
		return implode( "\r\n", $lines ) . "\r\n";
	}
}
