<?php
/**
 * Public function for custom events.
 *
 * @package /includes/Events/
 */

use Mint\MRM\Internal\Events\EventRecorder;

if ( ! function_exists( 'mailmint_track_event' ) ) {
	/**
	 * Record a named event for an existing contact.
	 *
	 * @param int|string $email_or_id Contact id or email address.
	 * @param string     $name        Event name: lowercase letters, numbers and underscores.
	 * @param array      $properties  Flat properties, text, number, true or false, or an ISO 8601 date.
	 * @param array      $args        Optional `event_id` and `occurred_at`.
	 *
	 * @return int|WP_Error The event id, or a WP_Error with a `mint_event_` code.
	 * @since 1.33.0
	 */
	function mailmint_track_event( $email_or_id, $name, $properties = array(), $args = array() ) {
		return EventRecorder::record( $email_or_id, $name, (array) $properties, (array) $args, 'php' );
	}
}
