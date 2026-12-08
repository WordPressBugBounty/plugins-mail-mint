<?php
/**
 * Bookings (FluentBooking) for toolset getwpf.bookings (Pro).
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Integrations\Other;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\People\People;

/**
 * FluentBooking bookings ({prefix}fcal_bookings).
 */
final class Bookings {

	/**
	 * Whether FluentBooking is active.
	 *
	 * @return bool
	 */
	public static function active(): bool {
		return defined( 'FLUENT_BOOKING_VERSION' ) || class_exists( '\\FluentBooking\\App\\App' );
	}

	/**
	 * Who may read bookings.
	 *
	 * @return bool
	 */
	public static function canRead(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Bookings of a person and/or in a date range.
	 *
	 * @param array $input person, date_from, date_to, status, page, per_page.
	 * @return array|\WP_Error
	 */
	public static function listBookings( array $input ) {
		global $wpdb;
		$table    = $wpdb->prefix . 'fcal_bookings';
		$where    = array( '1=1' );
		$args     = array();
		$identity = null;
		if ( ! empty( $input['person'] ) ) {
			$identity = People::resolve( $input['person'] );
			if ( is_wp_error( $identity ) ) {
				return $identity;
			}
			$where[] = '(email = %s' . ( $identity['user_id'] ? ' OR person_user_id = %d' : '' ) . ')';
			$args[]  = $identity['email'];
			if ( $identity['user_id'] ) {
				$args[] = (int) $identity['user_id'];
			}
		}
		foreach ( array(
			'date_from' => '>=',
			'date_to'   => '<=',
		) as $key => $op ) {
			$date = trim( (string) ( isset( $input[ $key ] ) ? $input[ $key ] : '' ) );
			if ( '' === $date ) {
				continue;
			}
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
				return new \WP_Error( 'invalid_date', 'Dates must be YYYY-MM-DD.' );
			}
			$where[] = "DATE(start_time) {$op} %s";
			$args[]  = $date;
		}
		if ( ! empty( $input['status'] ) ) {
			$where[] = 'status = %s';
			$args[]  = sanitize_key( (string) $input['status'] );
		}
		$page     = max( 1, (int) ( isset( $input['page'] ) ? $input['page'] : 1 ) );
		$per_page = max( 1, min( 50, (int) ( isset( $input['per_page'] ) ? $input['per_page'] : 10 ) ) );
		$sql      = "SELECT * FROM {$table} WHERE " . implode( ' AND ', $where ) . ' ORDER BY start_time DESC LIMIT %d OFFSET %d';
		$rows     = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $args, array( $per_page + 1, ( $page - 1 ) * $per_page ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$rows     = is_array( $rows ) ? $rows : array();
		$more     = count( $rows ) > $per_page;
		$out      = array();
		foreach ( array_slice( $rows, 0, $per_page ) as $row ) {
			$out[] = array(
				'id'       => (int) $row['id'],
				'start'    => isset( $row['start_time'] ) ? $row['start_time'] : null,
				'end'      => isset( $row['end_time'] ) ? $row['end_time'] : null,
				'status'   => isset( $row['status'] ) ? $row['status'] : '',
				'event_id' => isset( $row['event_id'] ) ? (int) $row['event_id'] : null,
				'event'    => isset( $row['event_id'] ) ? self::eventTitle( (int) $row['event_id'] ) : '',
				'name'     => trim( ( isset( $row['first_name'] ) ? $row['first_name'] : '' ) . ' ' . ( isset( $row['last_name'] ) ? $row['last_name'] : '' ) ),
				'email'    => isset( $row['email'] ) ? $row['email'] : '',
			);
		}
		return array(
			'person'   => $identity,
			'bookings' => $out,
			'page'     => $page,
			'per_page' => $per_page,
			'has_more' => $more,
		);
	}

	/**
	 * Event title.
	 *
	 * @param int $event_id Event.
	 * @return string
	 */
	private static function eventTitle( int $event_id ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT title FROM {$wpdb->prefix}fcal_calendar_events WHERE id = %d", $event_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
