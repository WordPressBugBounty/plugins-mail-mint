<?php
/**
 * Mail Mint
 *
 * Lists the custom events of a contact (spec 0020).
 *
 * @package /app/API/Controllers/Admin
 * @since   1.33.0
 */

namespace Mint\MRM\Admin\API\Controllers;

use Mint\MRM\DataBase\Models\ContactModel;
use Mint\MRM\DataBase\Models\EventModel;
use Mint\MRM\Internal\Events\EventRecorder;
use Mint\MRM\Utilities\Helper\PermissionManager;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Events API callbacks.
 *
 * @since 1.33.0
 */
class EventController extends AdminBaseController {

	/**
	 * Largest request body the events route accepts, in bytes.
	 *
	 * @var int
	 * @since 1.33.0
	 */
	const MAX_BODY = 16384;

	/**
	 * Length of the rate limit window, in seconds.
	 *
	 * @var int
	 * @since 1.33.0
	 */
	const RATE_WINDOW = 60;

	/**
	 * Who may record events: a logged in user with the contacts capability.
	 *
	 * Gives 401 to a caller with no login and 403 to a login without the capability. Callers log in
	 * with a WordPress Application Password, which WordPress only offers over HTTPS on most sites.
	 *
	 * @return true|\WP_Error
	 * @since 1.33.0
	 */
	public function can_record() {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error( 'mint_event_unauthorized', __( 'Log in with a WordPress Application Password. Application Passwords need HTTPS on most sites.', 'mrm' ), array( 'status' => 401 ) );
		}

		$allowed = call_user_func( PermissionManager::current_user_can( 'mint_manage_contacts' ) );
		if ( true !== $allowed ) {
			return new \WP_Error( 'mint_event_forbidden', __( 'Your user cannot record events.', 'mrm' ), array( 'status' => 403 ) );
		}

		return true;
	}

	/**
	 * Event names for the segment pickers.
	 *
	 * @param WP_REST_Request $request The REST request.
	 *
	 * @return WP_REST_Response
	 * @since 1.33.0
	 */
	public function names( WP_REST_Request $request ) {
		return rest_ensure_response(
			array(
				'success' => true,
				'code'    => 200,
				'data'    => EventModel::get_names( sanitize_text_field( (string) $request->get_param( 'search' ) ) ),
			)
		);
	}

	/**
	 * Property keys and types of one event name for the segment pickers.
	 *
	 * @param WP_REST_Request $request The REST request.
	 *
	 * @return WP_REST_Response
	 * @since 1.33.0
	 */
	public function property_keys( WP_REST_Request $request ) {
		return rest_ensure_response(
			array(
				'success' => true,
				'code'    => 200,
				'data'    => EventModel::get_property_keys( sanitize_text_field( (string) $request->get_param( 'name' ) ) ),
			)
		);
	}

	/**
	 * Record one event from the request body.
	 *
	 * Order of checks: login and capability (permission callback), body size, rate limit, content type,
	 * then validation in the recorder.
	 *
	 * @param WP_REST_Request $request The REST request.
	 *
	 * @return WP_REST_Response|\WP_Error
	 * @since 1.33.0
	 */
	public function record_event( WP_REST_Request $request ) {
		if ( strlen( (string) $request->get_body() ) > self::MAX_BODY ) {
			return new \WP_Error( 'mint_event_too_large', __( 'The request body is larger than 16 KB.', 'mrm' ), array( 'status' => 413 ) );
		}

		$limited = $this->rate_limit_response();
		if ( $limited ) {
			return $limited;
		}

		if ( ! $request->is_json_content_type() ) {
			return new \WP_Error( 'mint_event_unsupported_media_type', __( 'Send the event as JSON with the header Content-Type: application/json.', 'mrm' ), array( 'status' => 415 ) );
		}

		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) {
			return new \WP_Error( 'mint_event_invalid_body', __( 'The request body is not valid JSON.', 'mrm' ), array( 'status' => 422 ) );
		}

		$properties = isset( $body['properties'] ) ? $body['properties'] : array();
		if ( ! is_array( $properties ) ) {
			return new \WP_Error( 'mint_event_invalid_properties', __( 'properties must be an object of keys and values.', 'mrm' ), array( 'status' => 422 ) );
		}

		$result = EventRecorder::record_detailed(
			isset( $body['contact'] ) ? $body['contact'] : null,
			isset( $body['name'] ) ? $body['name'] : null,
			$properties,
			array(
				'event_id'    => isset( $body['event_id'] ) ? $body['event_id'] : null,
				'occurred_at' => isset( $body['occurred_at'] ) ? $body['occurred_at'] : null,
			),
			'rest'
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response( $result, $result['duplicate'] ? 200 : 201 );
	}

	/**
	 * Count this call against the caller's minute. Every login that reaches this point counts,
	 * including invalid calls and repeats. Fixed window of 60 seconds.
	 *
	 * The count is one row in the options table, raised by a single SQL statement, so calls that arrive
	 * at the same moment cannot overwrite each other's count. The row is named after the window, and the
	 * row of the window before is removed when a new window starts.
	 *
	 * @return WP_REST_Response|null A 429 response, or null when the call may go on.
	 * @since 1.33.0
	 */
	private function rate_limit_response() {
		global $wpdb;

		$user_id = get_current_user_id();
		$limit   = (int) apply_filters( 'mailmint_events_rate_limit', 300, $user_id );
		if ( $limit <= 0 ) {
			return null;
		}

		$now    = time();
		$window = (int) floor( $now / self::RATE_WINDOW );
		$name   = "mint_events_rl_{$user_id}_{$window}";

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'no') ON DUPLICATE KEY UPDATE option_value = option_value + 1", $name ) );
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		if ( 1 === $count ) {
			$wpdb->delete( $wpdb->options, array( 'option_name' => "mint_events_rl_{$user_id}_" . ( $window - 1 ) ) );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		if ( $count > $limit ) {
			$retry    = max( 1, ( $window + 1 ) * self::RATE_WINDOW - $now );
			$response = new WP_REST_Response(
				array(
					'code'    => 'mint_event_rate_limited',
					'message' => __( 'Too many events. Try again in a moment.', 'mrm' ),
					'data'    => array( 'status' => 429 ),
				),
				429
			);
			$response->header( 'Retry-After', (string) $retry );
			return $response;
		}

		return null;
	}

	/**
	 * Events of one contact, newest first.
	 *
	 * @param WP_REST_Request $request The REST request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 * @since 1.33.0
	 */
	public function list_for_contact( WP_REST_Request $request ) {
		$contact_id = (int) $request->get_param( 'contact_id' );
		$found      = ContactModel::get( $contact_id );
		if ( empty( $found['id'] ) ) {
			return new \WP_Error( 'mint_event_unknown_contact', __( 'No contact matches that id.', 'mrm' ), array( 'status' => 404 ) );
		}

		$page     = max( 1, (int) $request->get_param( 'page' ) );
		$per_page = min( 50, max( 1, (int) $request->get_param( 'per_page' ) ) );

		if ( ! EventModel::tables_ready() ) {
			$result = array(
				'events' => array(),
				'total'  => 0,
			);
		} else {
			$result = EventModel::get_for_contact( $contact_id, $page, $per_page );
		}

		// occurred_at is stored in GMT. Send it as ISO 8601 and as text in the site timezone.
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		foreach ( $result['events'] as $index => $event ) {
			$stamp                                        = strtotime( $event['occurred_at'] . ' UTC' );
			$result['events'][ $index ]['occurred_at']      = gmdate( 'Y-m-d\TH:i:s\Z', $stamp );
			$result['events'][ $index ]['occurred_at_local'] = wp_date( $format, $stamp );
		}

		return rest_ensure_response(
			array(
				'success' => true,
				'code'    => 200,
				'data'    => array(
					'events'      => $result['events'],
					'total_count' => $result['total'],
					'total_pages' => (int) ceil( $result['total'] / $per_page ),
				),
			)
		);
	}
}
