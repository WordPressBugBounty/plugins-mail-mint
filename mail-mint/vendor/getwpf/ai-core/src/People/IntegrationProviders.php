<?php
/**
 * Person data providers for integration data (Pro) and EDD (Free).
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\People;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Commerce\Edd;
use GetWPF\AICore\Integrations\Lms\Lms;
use GetWPF\AICore\Integrations\Membership\Memberships;
use GetWPF\AICore\Integrations\Other\Affiliates;
use GetWPF\AICore\Integrations\Other\Bookings;
use GetWPF\AICore\Integrations\Pro;

/**
 * Builds the providers.
 */
final class IntegrationProviders {

	/**
	 * All of them.
	 *
	 * @return PersonDataProvider[]
	 */
	public static function all(): array {
		return array(
			new CallbackProvider(
				'edd',
				static function () {
					return Edd::active() && true === Edd::canRead();
				},
				static function ( array $identity ) {
					$stats = Edd::customerStats( $identity );
					if ( is_wp_error( $stats ) || 0 === $stats['paid_order_count'] ) {
						return array();
					}
					return array(
						'paid_orders'    => $stats['paid_order_count'],
						'lifetime_value' => $stats['lifetime_value'],
						'currency'       => $stats['currency'],
						'first_order'    => $stats['first_order_date'],
						'last_order'     => $stats['last_order_date'],
					);
				},
				'getwpf.commerce'
			),
			new CallbackProvider(
				'lms',
				static function () {
					return Pro::enabled() && Lms::active() && Lms::canRead();
				},
				static function ( array $identity ) {
					$found = Lms::listEnrollments( array( 'person' => $identity ) );
					if ( is_wp_error( $found ) || empty( $found['enrollments'] ) ) {
						return array();
					}
					$rows = array_slice( $found['enrollments'], 0, 10 );
					return array(
						'enrollments' => count( $found['enrollments'] ),
						'completed'   => count(
							array_filter(
								$found['enrollments'],
								static function ( $row ) {
									return 'completed' === $row['status'];
								}
							)
						),
						'courses'     => array_map(
							static function ( $row ) {
								return array_intersect_key( $row, array_flip( array( 'lms', 'course_id', 'course', 'status', 'progress' ) ) );
							},
							$rows
						),
					);
				},
				'getwpf.lms'
			),
			new CallbackProvider(
				'memberships',
				static function () {
					return Pro::enabled() && Memberships::active() && Memberships::canRead();
				},
				static function ( array $identity ) {
					$found = Memberships::listMemberships( array( 'person' => $identity ) );
					return is_wp_error( $found ) || empty( $found['memberships'] ) ? array() : array( 'memberships' => array_slice( $found['memberships'], 0, 10 ) );
				},
				'getwpf.membership'
			),
			new CallbackProvider(
				'bookings',
				static function () {
					return Pro::enabled() && Bookings::active() && Bookings::canRead();
				},
				static function ( array $identity ) {
					$found = Bookings::listBookings(
						array(
							'person'   => $identity,
							'per_page' => 3,
						)
					);
					return is_wp_error( $found ) || empty( $found['bookings'] ) ? array() : array( 'recent_bookings' => $found['bookings'] );
				},
				'getwpf.bookings'
			),
			new CallbackProvider(
				'affiliatewp',
				static function () {
					return Pro::enabled() && Affiliates::active() && Affiliates::canRead();
				},
				static function ( array $identity ) {
					$stats = Affiliates::stats( array( 'person' => $identity ) );
					return is_wp_error( $stats ) ? array() : array_diff_key( $stats, array( 'person' => true ) );
				},
				'getwpf.affiliates'
			),
		);
	}
}
