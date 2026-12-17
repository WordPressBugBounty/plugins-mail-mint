<?php
/**
 * Mail Mint
 *
 * Records custom events for contacts (spec 0020). The PHP function and the REST route both call this
 * one class, so they cannot behave differently.
 *
 * @package /app/Internal/Events
 * @since   1.33.0
 */

namespace Mint\MRM\Internal\Events;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Mint\MRM\DataBase\Models\ContactModel;
use Mint\MRM\DataBase\Models\EventModel;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Validates and stores one event.
 *
 * @since 1.33.0
 */
class EventRecorder {

	/**
	 * Event name rule: lowercase snake case, up to 100 characters.
	 *
	 * @var string
	 * @since 1.33.0
	 */
	const NAME_PATTERN = '/^[a-z][a-z0-9_]{0,99}$/';

	/**
	 * Property key rule: lowercase snake case, up to 40 characters.
	 *
	 * @var string
	 * @since 1.33.0
	 */
	const KEY_PATTERN = '/^[a-z][a-z0-9_]{0,39}$/';

	/**
	 * Caller key rule.
	 *
	 * @var string
	 * @since 1.33.0
	 */
	const EVENT_ID_PATTERN = '/^[A-Za-z0-9_.:-]{1,100}$/';

	/**
	 * Strict ISO 8601 date and time with an offset.
	 *
	 * @var string
	 * @since 1.33.0
	 */
	const ISO_PATTERN = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/';

	/**
	 * Most properties one event may carry.
	 *
	 * @var int
	 * @since 1.33.0
	 */
	const MAX_PROPERTIES = 20;

	/**
	 * Longest text value, in characters.
	 *
	 * @var int
	 * @since 1.33.0
	 */
	const MAX_TEXT = 255;

	/**
	 * How far ahead of now an event time may be, in seconds.
	 *
	 * @var int
	 * @since 1.33.0
	 */
	const MAX_FUTURE = 300;

	/**
	 * How far back an event time may be, in seconds (one year).
	 *
	 * @var int
	 * @since 1.33.0
	 */
	const MAX_AGE = 31536000;

	/**
	 * Record one event.
	 *
	 * @param int|string $contact    Contact id or email address.
	 * @param string     $name       Event name.
	 * @param array      $properties Flat list of properties.
	 * @param array      $args       Optional `event_id` and `occurred_at`.
	 * @param string     $source     `php` or `rest`.
	 *
	 * @return int|WP_Error The event row id (the first one for a repeat), or an error with a `mint_event_` code.
	 * @since 1.33.0
	 */
	public static function record( $contact, $name, array $properties = array(), array $args = array(), $source = 'php' ) {
		$result = self::record_detailed( $contact, $name, $properties, $args, $source );
		return is_wp_error( $result ) ? $result : $result['id'];
	}

	/**
	 * Record one event and say whether it was a repeat.
	 *
	 * @param int|string $contact    Contact id or email address.
	 * @param string     $name       Event name.
	 * @param array      $properties Flat list of properties.
	 * @param array      $args       Optional `event_id` and `occurred_at`.
	 * @param string     $source     `php` or `rest`.
	 *
	 * @return array|WP_Error Keys: id, contact_id, name, occurred_at (ISO 8601 GMT), duplicate.
	 * @since 1.33.0
	 */
	public static function record_detailed( $contact, $name, array $properties = array(), array $args = array(), $source = 'php' ) {
		if ( ! EventModel::tables_ready() ) {
			return new WP_Error( 'mint_event_not_ready', __( 'The events tables are not created yet. Open any Mail Mint page to finish the update.', 'mrm' ), array( 'status' => 503 ) );
		}

		if ( ! is_string( $name ) || ! preg_match( self::NAME_PATTERN, $name ) ) {
			return new WP_Error( 'mint_event_invalid_name', __( 'The event name must use lowercase letters, numbers and underscores, start with a letter, and be at most 100 characters.', 'mrm' ), array( 'status' => 422 ) );
		}

		$contact_id = self::resolve_contact( $contact );
		if ( is_wp_error( $contact_id ) ) {
			return $contact_id;
		}

		$rows = self::normalise_properties( $properties );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}

		$event_id = self::normalise_event_id( isset( $args['event_id'] ) ? $args['event_id'] : null );
		if ( is_wp_error( $event_id ) ) {
			return $event_id;
		}

		$occurred_at = self::normalise_time( isset( $args['occurred_at'] ) ? $args['occurred_at'] : null );
		if ( is_wp_error( $occurred_at ) ) {
			return $occurred_at;
		}

		$user_id = get_current_user_id();

		$event_row_id = EventModel::insert(
			array(
				'contact_id'     => $contact_id,
				'name'           => $name,
				'event_id'       => $event_id,
				'occurred_at'    => $occurred_at,
				'source'         => 'rest' === $source ? 'rest' : 'php',
				'caller_user_id' => $user_id > 0 ? $user_id : null,
			),
			$rows
		);

		$duplicate = false;
		if ( false === $event_row_id && null !== $event_id && EventModel::last_insert_was_duplicate() ) {
			// Another call stored this key first. Hand back that event, store nothing.
			$event_row_id = EventModel::find_by_key( $contact_id, $name, $event_id );
			$duplicate    = $event_row_id > 0;
		}

		if ( ! $event_row_id ) {
			return new WP_Error( 'mint_event_store_failed', __( 'The event could not be stored.', 'mrm' ), array( 'status' => 500 ) );
		}

		$stored = $duplicate ? EventModel::get( $event_row_id ) : null;

		if ( ! $duplicate ) {
			/**
			 * Fires after an event is stored and committed. Not fired for an ignored repeat.
			 *
			 * @param int    $event_row_id Event id.
			 * @param int    $contact_id   Contact id.
			 * @param string $name         Event name.
			 * @param array  $typed        Properties by key: number, bool, or text (dates as `Y-m-d\TH:i:s\Z` text).
			 * @param string $occurred_at  When it happened, ISO 8601 in GMT.
			 * @since 1.33.0
			 */
			do_action( 'mailmint_event_recorded', (int) $event_row_id, $contact_id, $name, self::typed_values( $rows ), gmdate( 'Y-m-d\TH:i:s\Z', strtotime( $occurred_at . ' UTC' ) ) );
		}

		return array(
			'id'          => (int) $event_row_id,
			'contact_id'  => $contact_id,
			'name'        => $name,
			'occurred_at' => gmdate( 'Y-m-d\TH:i:s\Z', strtotime( ( $stored ? $stored['occurred_at'] : $occurred_at ) . ' UTC' ) ),
			'duplicate'   => $duplicate,
		);
	}

	/**
	 * Property rows as a plain key => value list for the hook.
	 *
	 * @param array $rows Rows from normalise_properties().
	 *
	 * @return array
	 * @since 1.33.0
	 */
	private static function typed_values( array $rows ) {
		$values = array();
		foreach ( $rows as $row ) {
			if ( 'bool' === $row['value_type'] ) {
				$values[ $row['prop_key'] ] = (bool) $row['value_num'];
			} elseif ( 'number' === $row['value_type'] ) {
				$values[ $row['prop_key'] ] = $row['value_num'];
			} else {
				$values[ $row['prop_key'] ] = $row['value_text'];
			}
		}
		return $values;
	}

	/**
	 * Find the contact id for an id or an email.
	 *
	 * An all digit value is an id. A value with an at sign is cleaned and matched by email.
	 * Anything else is invalid. A contact that does not exist is never created here.
	 *
	 * @param int|string $contact Contact id or email address.
	 *
	 * @return int|WP_Error
	 * @since 1.33.0
	 */
	public static function resolve_contact( $contact ) {
		if ( is_int( $contact ) || ( is_string( $contact ) && ctype_digit( $contact ) ) ) {
			$found = ContactModel::get( (int) $contact );
			if ( ! empty( $found['id'] ) ) {
				return (int) $found['id'];
			}
		} elseif ( is_string( $contact ) && false !== strpos( $contact, '@' ) ) {
			$email = strtolower( sanitize_email( $contact ) );
			if ( '' !== $email ) {
				$found = ContactModel::get_contact_by_email( $email );
				if ( ! empty( $found['id'] ) ) {
					return (int) $found['id'];
				}
			}
		} else {
			return new WP_Error( 'mint_event_invalid_contact', __( 'The contact must be a contact id or an email address.', 'mrm' ), array( 'status' => 422 ) );
		}

		return new WP_Error( 'mint_event_unknown_contact', __( 'No contact matches that id or email address.', 'mrm' ), array( 'status' => 404 ) );
	}

	/**
	 * Check the properties and turn them into typed rows.
	 *
	 * Numbers (not NaN or infinite) are `number`, true and false are `bool`, a string that is a strict
	 * ISO 8601 date with an offset (or a DateTimeInterface) is a `date` kept as `Y-m-d\TH:i:s\Z` in GMT,
	 * any other string is `text`. Numeric strings stay text. Null, lists and objects are refused.
	 *
	 * @param array $properties Properties keyed by name.
	 *
	 * @return array|WP_Error Rows for the properties table.
	 * @since 1.33.0
	 */
	private static function normalise_properties( array $properties ) {
		if ( count( $properties ) > self::MAX_PROPERTIES ) {
			return new WP_Error( 'mint_event_invalid_properties', __( 'An event can have at most 20 properties.', 'mrm' ), array( 'status' => 422 ) );
		}

		$rows = array();
		foreach ( $properties as $key => $value ) {
			$key = (string) $key;
			if ( ! preg_match( self::KEY_PATTERN, $key ) ) {
				/* translators: %s: property key */
				return new WP_Error( 'mint_event_invalid_property', sprintf( __( 'The property key "%s" must use lowercase letters, numbers and underscores, start with a letter, and be at most 40 characters.', 'mrm' ), $key ), array( 'status' => 422 ) );
			}

			$row = array(
				'prop_key'   => $key,
				'value_type' => 'text',
				'value_text' => null,
				'value_num'  => null,
			);

			if ( is_bool( $value ) ) {
				$row['value_type'] = 'bool';
				$row['value_num']  = $value ? 1 : 0;
			} elseif ( is_int( $value ) || is_float( $value ) ) {
				if ( is_float( $value ) && ! is_finite( $value ) ) {
					/* translators: %s: property key */
					return new WP_Error( 'mint_event_invalid_property', sprintf( __( 'The property "%s" must be a finite number.', 'mrm' ), $key ), array( 'status' => 422 ) );
				}
				$row['value_type'] = 'number';
				$row['value_num']  = $value;
			} elseif ( $value instanceof DateTimeInterface || ( is_string( $value ) && null !== self::parse_instant( $value ) ) ) {
				$instant           = self::parse_instant( $value );
				$row['value_type'] = 'date';
				$row['value_text'] = $instant->format( 'Y-m-d\TH:i:s\Z' );
			} elseif ( is_string( $value ) ) {
				if ( mb_strlen( $value, 'UTF-8' ) > self::MAX_TEXT ) {
					/* translators: %s: property key */
					return new WP_Error( 'mint_event_invalid_property', sprintf( __( 'The property "%s" is longer than 255 characters.', 'mrm' ), $key ), array( 'status' => 422 ) );
				}
				$row['value_text'] = $value;
			} else {
				/* translators: %s: property key */
				return new WP_Error( 'mint_event_invalid_property', sprintf( __( 'The property "%s" must be text, a number, true or false, or a date.', 'mrm' ), $key ), array( 'status' => 422 ) );
			}

			$rows[] = $row;
		}

		return $rows;
	}

	/**
	 * Check the caller key. Null and an empty string mean no key.
	 *
	 * @param mixed $event_id Caller key.
	 *
	 * @return string|null|WP_Error
	 * @since 1.33.0
	 */
	private static function normalise_event_id( $event_id ) {
		if ( null === $event_id || '' === $event_id ) {
			return null;
		}

		if ( ! is_string( $event_id ) || ! preg_match( self::EVENT_ID_PATTERN, $event_id ) ) {
			return new WP_Error( 'mint_event_invalid_event_id', __( 'The event_id may use letters, numbers and . _ : - and be at most 100 characters.', 'mrm' ), array( 'status' => 422 ) );
		}

		return $event_id;
	}

	/**
	 * Check the event time and return it as GMT `Y-m-d H:i:s`. No time means now.
	 *
	 * @param mixed $occurred_at ISO 8601 text with an offset, or a DateTimeInterface.
	 *
	 * @return string|WP_Error
	 * @since 1.33.0
	 */
	private static function normalise_time( $occurred_at ) {
		$now = time();

		if ( null === $occurred_at || '' === $occurred_at ) {
			return gmdate( 'Y-m-d H:i:s', $now );
		}

		$instant = self::parse_instant( $occurred_at );
		if ( null === $instant ) {
			return new WP_Error( 'mint_event_invalid_time', __( 'occurred_at must be an ISO 8601 date and time with an offset, for example 2026-12-15T10:30:00Z.', 'mrm' ), array( 'status' => 422 ) );
		}

		$stamp = $instant->getTimestamp();
		if ( $stamp > $now + self::MAX_FUTURE ) {
			return new WP_Error( 'mint_event_invalid_time', __( 'occurred_at cannot be more than 5 minutes in the future.', 'mrm' ), array( 'status' => 422 ) );
		}
		if ( $stamp < $now - self::MAX_AGE ) {
			return new WP_Error( 'mint_event_invalid_time', __( 'occurred_at cannot be older than one year.', 'mrm' ), array( 'status' => 422 ) );
		}

		return gmdate( 'Y-m-d H:i:s', $stamp );
	}

	/**
	 * Read a strict ISO 8601 instant (or a DateTimeInterface) as a GMT date, whole seconds.
	 *
	 * @param mixed $value Text or DateTimeInterface.
	 *
	 * @return DateTimeImmutable|null Null when the value is not a valid instant with an offset.
	 * @since 1.33.0
	 */
	public static function parse_instant( $value ) {
		if ( $value instanceof DateTimeInterface ) {
			return ( new DateTimeImmutable( '@' . $value->getTimestamp() ) )->setTimezone( new DateTimeZone( 'UTC' ) );
		}

		if ( ! is_string( $value ) || ! preg_match( self::ISO_PATTERN, $value ) ) {
			return null;
		}

		$parts = date_parse( $value );
		if ( ! empty( $parts['error_count'] ) || ! empty( $parts['warning_count'] ) ) {
			return null;
		}

		try {
			$instant = new DateTimeImmutable( $value );
		} catch ( \Exception $e ) {
			return null;
		}

		return ( new DateTimeImmutable( '@' . $instant->getTimestamp() ) )->setTimezone( new DateTimeZone( 'UTC' ) );
	}
}
