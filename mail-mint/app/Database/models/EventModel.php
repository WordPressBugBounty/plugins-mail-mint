<?php
/**
 * Mail Mint
 *
 * Reads and writes custom events (spec 0020).
 *
 * @package /app/Database/models
 * @since   1.33.0
 */

namespace Mint\MRM\DataBase\Models;

use Mint\MRM\DataBase\Tables\EventPropertiesSchema;
use Mint\MRM\DataBase\Tables\EventsSchema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Data access for the events and event properties tables.
 *
 * @since 1.33.0
 */
class EventModel {

	/**
	 * Whether the last failed insert was refused by the repeat key.
	 *
	 * @var bool
	 * @since 1.33.0
	 */
	private static $duplicate = false;

	/**
	 * Whether the last failed insert was a repeated (contact, name, event_id).
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	public static function last_insert_was_duplicate() {
		return self::$duplicate;
	}

	/**
	 * The event row id stored under a caller key, or 0.
	 *
	 * @param int    $contact_id Contact id.
	 * @param string $name       Event name.
	 * @param string $event_id   Caller key.
	 *
	 * @return int
	 * @since 1.33.0
	 */
	public static function find_by_key( $contact_id, $name, $event_id ) {
		global $wpdb;

		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE contact_id = %d AND name = %s AND event_id = %s", $contact_id, $name, $event_id ) );
	}

	/**
	 * Events table name with prefix.
	 *
	 * @return string
	 * @since 1.33.0
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . EventsSchema::$table_name;
	}

	/**
	 * Properties table name with prefix.
	 *
	 * @return string
	 * @since 1.33.0
	 */
	public static function properties_table() {
		global $wpdb;
		return $wpdb->prefix . EventPropertiesSchema::$table_name;
	}

	/**
	 * Whether both tables exist (false until the 1.27.0 migration has run).
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	public static function tables_ready() {
		global $wpdb;
		$table = self::table();
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Store one event and its property rows.
	 *
	 * @param array $event      Keys: contact_id, name, event_id (or null), occurred_at (GMT), source, caller_user_id.
	 * @param array $properties Rows with prop_key, value_type, value_text, value_num.
	 *
	 * @return int|false The new event row id, or false on failure.
	 * @since 1.33.0
	 */
	public static function insert( array $event, array $properties = array() ) {
		global $wpdb;

		self::$duplicate = false;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$wpdb->query( 'START TRANSACTION' );

		// A repeated caller key is expected, so keep the database error off the page.
		$suppressed = $wpdb->suppress_errors( true );
		$stored     = $wpdb->insert( self::table(), $event );
		$wpdb->suppress_errors( $suppressed );
		if ( false === $stored ) {
			self::$duplicate = false !== stripos( (string) $wpdb->last_error, 'duplicate entry' );
			$wpdb->query( 'ROLLBACK' );
			return false;
		}

		$event_row_id = (int) $wpdb->insert_id;
		foreach ( $properties as $property ) {
			$property['event_row_id'] = $event_row_id;
			if ( false === $wpdb->insert( self::properties_table(), $property ) ) {
				$wpdb->query( 'ROLLBACK' );
				return false;
			}
		}

		$wpdb->query( 'COMMIT' );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		return $event_row_id;
	}

	/**
	 * Events of one contact, newest first, with their properties.
	 *
	 * @param int $contact_id Contact id.
	 * @param int $page       Page number, from 1.
	 * @param int $per_page   Rows per page.
	 *
	 * @return array{events: array, total: int}
	 * @since 1.33.0
	 */
	public static function get_for_contact( $contact_id, $page = 1, $per_page = 20 ) {
		global $wpdb;

		$table  = self::table();
		$offset = max( 0, ( (int) $page - 1 ) * (int) $per_page );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE contact_id = %d", $contact_id ) );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, name, event_id, occurred_at, source, caller_user_id FROM {$table} WHERE contact_id = %d ORDER BY occurred_at DESC, id DESC LIMIT %d OFFSET %d",
				$contact_id,
				(int) $per_page,
				$offset
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return array(
			'events' => self::with_properties( is_array( $rows ) ? $rows : array() ),
			'total'  => $total,
		);
	}

	/**
	 * One event with its properties, or null.
	 *
	 * @param int $event_row_id Event row id.
	 *
	 * @return array|null
	 * @since 1.33.0
	 */
	public static function get( $event_row_id ) {
		global $wpdb;

		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, contact_id, name, event_id, occurred_at, source, caller_user_id FROM {$table} WHERE id = %d", $event_row_id ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return null;
		}

		$rows = self::with_properties( array( $row ) );
		return $rows[0];
	}

	/**
	 * Event names that contain the search text, for the segment pickers. At most 50.
	 *
	 * @param string $search Part of a name, or empty for the first 50.
	 *
	 * @return string[]
	 * @since 1.33.0
	 */
	public static function get_names( $search = '' ) {
		global $wpdb;

		if ( ! self::tables_ready() ) {
			return array();
		}

		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT name FROM {$table} WHERE name LIKE %s ORDER BY name LIMIT 50", '%' . $wpdb->esc_like( $search ) . '%' ) );

		return is_array( $names ) ? $names : array();
	}

	/**
	 * The property keys of one event name, with every type seen. Read from the last 1,000 events of that name.
	 *
	 * @param string $name Event name.
	 *
	 * @return array[] Each: key, types (a list).
	 * @since 1.33.0
	 */
	public static function get_property_keys( $name ) {
		global $wpdb;

		if ( ! self::tables_ready() ) {
			return array();
		}

		$events = self::table();
		$props  = self::properties_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT p.prop_key, p.value_type FROM ( SELECT id FROM {$events} WHERE name = %s ORDER BY occurred_at DESC, id DESC LIMIT 1000 ) AS e INNER JOIN {$props} AS p ON p.event_row_id = e.id GROUP BY p.prop_key, p.value_type ORDER BY p.prop_key", $name ), ARRAY_A );

		$keys = array();
		foreach ( (array) $rows as $row ) {
			$keys[ $row['prop_key'] ]['key']     = $row['prop_key'];
			$keys[ $row['prop_key'] ]['types'][] = $row['value_type'];
		}

		return array_values( $keys );
	}

	/**
	 * Attach a `properties` list (key, type, value) to each event row.
	 *
	 * @param array $rows Event rows, each with an `id`.
	 *
	 * @return array
	 * @since 1.33.0
	 */
	private static function with_properties( array $rows ) {
		global $wpdb;

		if ( empty( $rows ) ) {
			return $rows;
		}

		$ids   = array_map( 'intval', wp_list_pluck( $rows, 'id' ) );
		$table = self::properties_table();
		$in    = implode( ',', $ids );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$props = $wpdb->get_results( "SELECT event_row_id, prop_key, value_type, value_text, value_num FROM {$table} WHERE event_row_id IN ({$in}) ORDER BY prop_key", ARRAY_A );

		$by_event = array();
		foreach ( (array) $props as $prop ) {
			$value = null;
			if ( 'number' === $prop['value_type'] ) {
				$value = 0 + $prop['value_num'];
			} elseif ( 'bool' === $prop['value_type'] ) {
				$value = (bool) (int) $prop['value_num'];
			} else {
				$value = $prop['value_text'];
			}
			$by_event[ (int) $prop['event_row_id'] ][] = array(
				'key'   => $prop['prop_key'],
				'type'  => $prop['value_type'],
				'value' => $value,
			);
		}

		foreach ( $rows as $index => $row ) {
			$rows[ $index ]['id']         = (int) $row['id'];
			$rows[ $index ]['properties'] = isset( $by_event[ (int) $row['id'] ] ) ? $by_event[ (int) $row['id'] ] : array();
		}

		return $rows;
	}

	/**
	 * Delete every event of these contacts, properties first, in batches.
	 *
	 * @param int[] $contact_ids Contact ids.
	 *
	 * @return void
	 * @since 1.33.0
	 */
	public static function forget_contacts( array $contact_ids ) {
		global $wpdb;

		$contact_ids = array_values( array_filter( array_map( 'intval', $contact_ids ) ) );
		if ( empty( $contact_ids ) || ! self::tables_ready() ) {
			return;
		}

		$events = self::table();
		$props  = self::properties_table();
		$in     = implode( ',', $contact_ids );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		do {
			$batch = $wpdb->get_col( "SELECT id FROM {$events} WHERE contact_id IN ({$in}) LIMIT 1000" );
			if ( empty( $batch ) ) {
				break;
			}
			$batch_in = implode( ',', array_map( 'intval', $batch ) );
			$wpdb->query( "DELETE FROM {$props} WHERE event_row_id IN ({$batch_in})" );
			$wpdb->query( "DELETE FROM {$events} WHERE id IN ({$batch_in})" );
		} while ( count( $batch ) === 1000 );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
