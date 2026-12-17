<?php
/**
 * The custom event rows of the segment engine (spec 0020).
 *
 * Mail Mint Free records the events (`mint_events` and `mint_event_properties`). The two rows that
 * segment on them run here, and are offered only when the installed Pro says it has them.
 *
 * - Performed Event: one event name, a count test and a time range. A contact with no event of that name
 *   has a count of 0, so "never" and "fewer than N" include them.
 * - Event Property: any one event of that name, in the time range, whose property passes a typed test.
 *
 * Event times are stored in GMT, so the time range is worked out in GMT. Used by `SegmentFilterService`,
 * which owns the constants (`EVENT_FILTERS`, `EVENT_PROPERTY_OPERATORS`) because a trait cannot hold
 * constants on PHP 7.4.
 *
 * @package Mint\MRM\Internal\Admin\Segmentation
 * @since 1.33.0
 */

namespace Mint\MRM\Internal\Admin\Segmentation;

use Mint\MRM\Internal\Events\EventRecorder;

// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders

/**
 * Trait EventConditions
 *
 * @since 1.33.0
 */
trait EventConditions {

	/**
	 * Whether the event rows may be offered: the installed Pro says it has them.
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	public static function eventFiltersAvailable() {
		$pro = 'MailMintPro\\Mint\\Internal\\Admin\\Segmentation\\FilterSegmentContacts';

		return class_exists( $pro ) && method_exists( $pro, 'supports_event_filters' ) && $pro::supports_event_filters() && self::purchaseTimeframeAvailable();
	}

	/**
	 * Whether an event row can run now: Pro offers it and both event tables have the columns it reads.
	 * A row that cannot fails the segment, so it matches nobody and the sweep skips it.
	 *
	 * @param bool $properties True for the row that reads the properties table.
	 * @return bool
	 * @since 1.33.0
	 */
	private function event_ready( $properties = false ) {
		$needs = array( 'mint_events' => array( 'id', 'contact_id', 'name', 'occurred_at' ) );
		if ( $properties ) {
			$needs['mint_event_properties'] = array( 'event_row_id', 'prop_key', 'value_type', 'value_text', 'value_num' );
		}

		return $this->pluginReady( 'Mail Mint events', self::eventFiltersAvailable(), $needs );
	}

	/**
	 * What is wrong with an event row, in words the user can act on.
	 *
	 * @param string $condition One of the `EVENT_FILTERS`.
	 * @param array  $values The event name, as the first value.
	 * @param array  $settings The row's keys.
	 * @return string The problem, or empty when the row is fine.
	 * @since 1.33.0
	 */
	private function event_row_problem( $condition, array $values, array $settings ) {
		$label = 'wc_event_performed' === $condition ? __( 'Performed Event', 'mrm' ) : __( 'Event Property', 'mrm' );
		$name  = isset( $values[0] ) && is_string( $values[0] ) ? $values[0] : '';
		if ( ! preg_match( EventRecorder::NAME_PATTERN, $name ) ) {
			/* translators: %s: the field's label. */
			return sprintf( __( '%s: enter an event name with lowercase letters, numbers and underscores.', 'mrm' ), $label );
		}

		if ( 'wc_event_performed' === $condition ) {
			return $this->number_row_problem( $condition, array(), $settings );
		}

		$key = isset( $settings['prop_key'] ) && is_string( $settings['prop_key'] ) ? $settings['prop_key'] : '';
		if ( ! preg_match( EventRecorder::KEY_PATTERN, $key ) ) {
			/* translators: %s: the field's label. */
			return sprintf( __( '%s: enter a property key with lowercase letters, numbers and underscores.', 'mrm' ), $label );
		}

		$type = isset( $settings['prop_type'] ) ? $settings['prop_type'] : '';
		if ( ! isset( self::EVENT_PROPERTY_OPERATORS[ $type ] ) ) {
			/* translators: %s: the field's label. */
			return sprintf( __( '%s: pick the property type, text, number or yes or no.', 'mrm' ), $label );
		}

		$operator = isset( $settings['prop_operator'] ) ? $settings['prop_operator'] : '';
		if ( ! in_array( $operator, self::EVENT_PROPERTY_OPERATORS[ $type ], true ) ) {
			/* translators: %s: the field's label. */
			return sprintf( __( '%s: pick how to compare the property.', 'mrm' ), $label );
		}

		if ( 'text' === $type ) {
			$value = isset( $settings['prop_value'] ) && is_string( $settings['prop_value'] ) ? $settings['prop_value'] : '';
			if ( '' === $value || mb_strlen( $value, 'UTF-8' ) > EventRecorder::MAX_TEXT ) {
				/* translators: %s: the field's label. */
				return sprintf( __( '%s: enter the text to compare, up to 255 characters.', 'mrm' ), $label );
			}
		}

		if ( 'number' === $type ) {
			$number = self::event_number( isset( $settings['prop_value'] ) ? $settings['prop_value'] : null );
			$end    = 'between_numbers' === $operator ? self::event_number( isset( $settings['prop_value_end'] ) ? $settings['prop_value_end'] : null ) : 0;
			if ( null === $number || null === $end ) {
				/* translators: %s: the field's label. */
				return sprintf( __( '%s: enter a number.', 'mrm' ), $label );
			}
			if ( 'between_numbers' === $operator && $end < $number ) {
				/* translators: %s: the field's label. */
				return sprintf( __( '%s: the second number cannot be smaller than the first.', 'mrm' ), $label );
			}
		}

		if ( null === $this->purchase_window( $settings ) ) {
			/* translators: %s: the field's label. */
			return sprintf( __( '%s: check the time range. The number must be a whole number from 1 to 3650, each date must be a real date, and the end date cannot be before the start date.', 'mrm' ), $label );
		}

		return '';
	}

	/**
	 * A property number from a row: any finite number up to 12 digits and 6 decimals, or null.
	 *
	 * @param mixed $raw The number as sent.
	 * @return float|null
	 * @since 1.33.0
	 */
	private static function event_number( $raw ) {
		$raw = is_scalar( $raw ) ? trim( (string) $raw ) : '';

		return preg_match( '/^-?\d{1,12}(\.\d{1,6})?$/', $raw ) ? (float) $raw : null;
	}

	/**
	 * Contacts whose count of one event, in the time range, passes the row's number test. A contact with no
	 * such event has a count of 0, so "never" and "fewer than N" include them.
	 *
	 * @param string $filter_name Field name. Only `event_performed` is served.
	 * @param array  $filter_value The event name.
	 * @param array  $full_filter The whole row: `number_operator`, `number`, `number_end` and the timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_event_performed( $filter_name, $filter_value, $full_filter = array() ) {
		global $wpdb;

		$values      = array_values( (array) $filter_value );
		$full_filter = (array) $full_filter;
		if ( 'event_performed' !== $filter_name || ! $this->event_ready() || '' !== $this->event_row_problem( 'wc_event_performed', $values, $full_filter ) ) {
			return '';
		}

		$window = $this->purchase_window( $full_filter, 'e.occurred_at', false );
		$events = "`{$wpdb->prefix}mint_events`";
		$from   = "FROM {$events} AS e WHERE e.name = " . $wpdb->prepare( '%s', $values[0] ) . $window;
		// HAVING, so the counts are worked out once and not once per contact.
		$passing = "c1.id IN ( SELECT e.contact_id {$from} GROUP BY e.contact_id HAVING " . self::number_test( 'COUNT(*)', $full_filter, $full_filter['number_operator'] ) . ' )';

		return self::zero_passes( $full_filter ) ? "( {$passing} OR c1.id NOT IN ( SELECT e.contact_id {$from} ) )" : $passing;
	}

	/**
	 * Contacts with at least one event of the name, in the time range, whose property passes the typed test.
	 *
	 * @param string $filter_name Field name. Only `event_property` is served.
	 * @param array  $filter_value The event name.
	 * @param array  $full_filter The whole row: `prop_key`, `prop_type`, `prop_operator`, `prop_value`, `prop_value_end` and the timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_event_property( $filter_name, $filter_value, $full_filter = array() ) {
		global $wpdb;

		$values      = array_values( (array) $filter_value );
		$full_filter = (array) $full_filter;
		if ( 'event_property' !== $filter_name || ! $this->event_ready( true ) || '' !== $this->event_row_problem( 'wc_event_property', $values, $full_filter ) ) {
			return '';
		}

		$type     = $full_filter['prop_type'];
		$operator = $full_filter['prop_operator'];
		$value    = isset( $full_filter['prop_value'] ) ? $full_filter['prop_value'] : '';

		if ( 'bool' === $type ) {
			$test = 'is_yes' === $operator ? 'p.value_num = 1' : 'p.value_num = 0';
		} elseif ( 'number' === $type ) {
			$test = self::number_test(
				'p.value_num',
				array(
					'number'     => self::event_number( $value ),
					'number_end' => self::event_number( isset( $full_filter['prop_value_end'] ) ? $full_filter['prop_value_end'] : 0 ),
				),
				$operator
			);
		} elseif ( 'contains' === $operator ) {
			$test = $wpdb->prepare( 'p.value_text LIKE %s', '%' . $wpdb->esc_like( $value ) . '%' );
		} else {
			$test = $wpdb->prepare( 'equals' === $operator ? 'p.value_text = %s' : 'p.value_text <> %s', $value );
		}

		$window = $this->purchase_window( $full_filter, 'e.occurred_at', false );

		return "c1.id IN ( SELECT e.contact_id FROM `{$wpdb->prefix}mint_events` AS e INNER JOIN `{$wpdb->prefix}mint_event_properties` AS p ON p.event_row_id = e.id WHERE e.name = "
			. $wpdb->prepare( '%s', $values[0] ) . ' AND p.prop_key = ' . $wpdb->prepare( '%s', $full_filter['prop_key'] ) . ' AND p.value_type = ' . $wpdb->prepare( '%s', $type ) . $window . " AND {$test} )";
	}
}
