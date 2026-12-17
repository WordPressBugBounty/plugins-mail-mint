<?php
/**
 * The MemberPress rows of the segment engine (spec 0019, child 0002).
 *
 * Mail Mint keeps no copy of what MemberPress knows. Every row reads its tables live:
 * `mepr_transactions` (a member has access while a counted transaction has not ended) and
 * `mepr_subscriptions` (the status of a recurring subscription). MemberPress stores its dates in GMT,
 * and a transaction that never ends has the end date `0000-00-00 00:00:00` (or none).
 *
 * "Counted" is MemberPress's own test for access (`get_all_complete_by_user_id`): a payment type
 * transaction that is `complete`, or a subscription confirmation that is `confirmed`.
 *
 * Used by `SegmentFilterService`, which owns the constants (`MEMBERPRESS_FILTERS`, `MEMBERPRESS_DATES`,
 * `MEMBERPRESS_SUB_STATUSES`) because a trait cannot hold constants on PHP 7.4.
 *
 * @package Mint\MRM\Internal\Admin\Segmentation
 * @since 1.33.0
 */

namespace Mint\MRM\Internal\Admin\Segmentation;

// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders

/**
 * Trait MemberPressConditions
 *
 * @since 1.33.0
 */
trait MemberPressConditions {

	/**
	 * Whether MemberPress rows may be offered: the installed Pro says it has them.
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	public static function memberpressFiltersAvailable() {
		$pro = 'MailMintPro\\Mint\\Internal\\Admin\\Segmentation\\FilterSegmentContacts';

		return class_exists( $pro ) && method_exists( $pro, 'supports_memberpress_filters' ) && $pro::supports_memberpress_filters() && self::purchaseTimeframeAvailable();
	}

	/**
	 * Whether a MemberPress row can run now: MemberPress is active and its tables have the columns the row
	 * reads. A row that cannot fails the segment and names the plugin (spec 0019, AC-1 and AC-5).
	 *
	 * @param bool $subscriptions True for the rows that read the subscriptions table.
	 * @return bool
	 * @since 1.33.0
	 */
	private function memberpress_ready( $subscriptions = false ) {
		$needs = array( 'mepr_transactions' => array( 'user_id', 'product_id', 'status', 'txn_type', 'expires_at' ) );
		if ( $subscriptions ) {
			$needs = array( 'mepr_subscriptions' => array( 'user_id', 'product_id', 'status' ) );
		}

		return $this->pluginReady( 'MemberPress', defined( 'MEPR_VERSION' ) && self::memberpressFiltersAvailable(), $needs );
	}

	/**
	 * What is wrong with a MemberPress row, in words the user can act on.
	 *
	 * @param string $condition One of the `MEMBERPRESS_FILTERS`.
	 * @param array  $values Picked membership ids, or the picked subscription statuses.
	 * @param array  $settings The row's keys.
	 * @return string The problem, or empty when the row is fine.
	 * @since 1.33.0
	 */
	private function memberpress_row_problem( $condition, array $values, array $settings ) {
		if ( 'wc_mp_sub_status' === $condition ) {
			if ( ! isset( $settings['operator'] ) || ! in_array( $settings['operator'], array( 'any', 'none' ), true ) ) {
				return __( 'MemberPress Subscription Status: pick "any of" or "none of".', 'mrm' );
			}
			if ( ! $values || array_diff( $values, self::MEMBERPRESS_SUB_STATUSES ) ) {
				return __( 'MemberPress Subscription Status: pick at least one status from the list.', 'mrm' );
			}

			return null === $this->memberpress_memberships( $settings ) ? __( 'MemberPress Subscription Status: pick up to 50 memberships, or none.', 'mrm' ) : '';
		}

		$statuses = isset( $settings['statuses'] ) ? (array) $settings['statuses'] : array();
		if ( array_diff( $statuses, array( 'active', 'expired' ) ) ) {
			return __( 'Member of: the status can be active or expired.', 'mrm' );
		}
		if ( isset( $settings['timeframe'] ) && ! in_array( $settings['timeframe'], array( '', 'all_time' ), true ) ) {
			return __( 'Member of: this row has no time range. Use the MemberPress Expiry Date row for dates.', 'mrm' );
		}

		return $this->purchase_row_problem(
			$values,
			$settings,
			array(
				'label' => __( 'Member of', 'mrm' ),
				'one'   => __( 'membership', 'mrm' ),
				'many'  => __( 'memberships', 'mrm' ),
			)
		);
	}

	/**
	 * The optional membership picks of a row (`memberships`), as ids.
	 *
	 * @param array  $settings The row.
	 * @param string $key The key that holds the picks.
	 * @return int[]|null Ids (empty for every membership), or null when a pick is not valid.
	 * @since 1.33.0
	 */
	private function memberpress_memberships( array $settings, $key = 'memberships' ) {
		return $this->tutor_date_courses( array( 'courses' => isset( $settings[ $key ] ) ? $settings[ $key ] : array() ) );
	}

	/**
	 * MemberPress's own test for a transaction that gives access, on a transaction alias.
	 *
	 * @param string $t Alias of the transactions table.
	 * @return string SQL test.
	 * @since 1.33.0
	 */
	private function memberpress_counts( $t = 't' ) {
		return "( ( {$t}.txn_type IN ( 'payment', 'sub_account', 'wc_transaction', 'fallback' ) AND {$t}.status = 'complete' ) OR ( {$t}.txn_type = 'subscription_confirmation' AND {$t}.status = 'confirmed' ) )";
	}

	/**
	 * The test that a transaction has not ended: no end date, the lifetime date, or one still to come (GMT).
	 *
	 * @param string $t Alias of the transactions table.
	 * @return string SQL test.
	 * @since 1.33.0
	 */
	private function memberpress_open( $t = 't' ) {
		global $wpdb;

		return $wpdb->prepare( "( {$t}.expires_at IS NULL OR {$t}.expires_at = '0000-00-00 00:00:00' OR {$t}.expires_at > %s )", gmdate( 'Y-m-d H:i:s' ) );
	}

	/**
	 * The emails of members of one membership, active (access today) or expired (no access today and an
	 * ended counted transaction).
	 *
	 * @param int    $membership Membership (product) id.
	 * @param string $status `active` or `expired`.
	 * @return string SQL that selects one `email` column.
	 * @since 1.33.0
	 */
	private function memberpress_member_emails( $membership, $status ) {
		global $wpdb;

		$table = $wpdb->prefix . 'mepr_transactions';
		$from  = "FROM `{$table}` AS t INNER JOIN `{$wpdb->posts}` AS p ON p.ID = t.product_id INNER JOIN `{$wpdb->users}` AS u ON u.ID = t.user_id WHERE " . $wpdb->prepare( 't.product_id = %d', $membership ) . ' AND ' . $this->memberpress_counts();

		if ( 'active' === $status ) {
			return 'SELECT ' . self::lms_email() . " {$from} AND " . $this->memberpress_open();
		}

		return 'SELECT ' . self::lms_email() . " {$from} AND t.expires_at IS NOT NULL AND t.expires_at <> '0000-00-00 00:00:00' AND t.expires_at <= " . $wpdb->prepare( '%s', gmdate( 'Y-m-d H:i:s' ) )
			. " AND NOT EXISTS ( SELECT 1 FROM `{$table}` AS a WHERE a.user_id = t.user_id AND a.product_id = t.product_id AND " . $this->memberpress_counts( 'a' ) . ' AND ' . $this->memberpress_open( 'a' ) . ' )';
	}

	/**
	 * Contacts who are (or are not) members of the picked MemberPress memberships.
	 *
	 * @param string $filter_name Field name. Only `mp_member` is served.
	 * @param array  $filter_value Membership ids.
	 * @param array  $full_filter The whole row: `operator` and `statuses` (`active` by default, or `expired`).
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_mp_member( $filter_name, $filter_value, $full_filter = array() ) {
		$values      = (array) $filter_value;
		$full_filter = (array) $full_filter;
		if ( ! $this->memberpress_ready() || 'mp_member' !== $filter_name || '' !== $this->memberpress_row_problem( 'wc_mp_member', $values, $full_filter ) ) {
			return '';
		}

		$statuses = isset( $full_filter['statuses'] ) && $full_filter['statuses'] ? array_values( array_unique( (array) $full_filter['statuses'] ) ) : array( 'active' );
		$list     = array();
		foreach ( array_unique( array_map( 'absint', $values ) ) as $membership ) {
			$list[] = implode( ' UNION ', array_map( function ( $status ) use ( $membership ) {
				return $this->memberpress_member_emails( $membership, $status );
			}, $statuses ) );
		}

		return self::email_lists_match( $list, $full_filter['operator'], false );
	}

	/**
	 * Contacts with (or without) a subscription in one of the picked statuses, in any membership or in the picked ones.
	 *
	 * @param string $filter_name Field name. Only `mp_sub_status` is served.
	 * @param array  $filter_value Status keys.
	 * @param array  $full_filter The whole row: `operator` (`any` or `none`) and the optional `memberships`.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_mp_sub_status( $filter_name, $filter_value, $full_filter = array() ) {
		global $wpdb;

		$values      = array_values( array_unique( (array) $filter_value ) );
		$full_filter = (array) $full_filter;
		if ( ! $this->memberpress_ready( true ) || 'mp_sub_status' !== $filter_name || '' !== $this->memberpress_row_problem( 'wc_mp_sub_status', $values, $full_filter ) ) {
			return '';
		}

		$memberships = $this->memberpress_memberships( $full_filter );
		$in          = implode( ', ', array_fill( 0, count( $values ), '%s' ) );
		$list        = 'SELECT ' . self::lms_email() . " FROM `{$wpdb->prefix}mepr_subscriptions` AS s INNER JOIN `{$wpdb->users}` AS u ON u.ID = s.user_id WHERE " . $wpdb->prepare( "s.status IN ( {$in} )", $values )
			. ( $memberships ? ' AND s.product_id IN ( ' . implode( ', ', $memberships ) . ' )' : '' );

		return self::email_lists_match( array( $list ), $full_filter['operator'], false );
	}

	/**
	 * Contacts by the end date of their newest counted transaction for the picked memberships (every
	 * membership when none is picked). A transaction with no end date or the lifetime date never matches.
	 * The dates are GMT, as MemberPress stores them.
	 *
	 * @param string $field One of the `MEMBERPRESS_DATES`.
	 * @param string $condition The row's operator.
	 * @param array  $values The day or the number of days.
	 * @param array  $full_filter The whole row: `memberships` holds the optional picks and `endDate` the last day.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function memberpress_date_match( $field, $condition, array $values, array $full_filter ) {
		global $wpdb;

		$bounds      = $this->memberpress_ready() ? $this->date_bounds( self::MEMBERPRESS_DATES[ $field ], $condition, $values, $full_filter ) : null;
		$memberships = $this->memberpress_memberships( $full_filter );
		if ( null === $bounds || null === $memberships ) {
			return '';
		}

		$test = " AND m.at > '0000-00-00 00:00:00'" . ( '' === $bounds[0] ? '' : $wpdb->prepare( ' AND m.at >= %s', $bounds[0] ) ) . ( '' === $bounds[1] ? '' : $wpdb->prepare( ' AND m.at <= %s', $bounds[1] ) );
		$in   = $memberships ? ' AND t.product_id IN ( ' . implode( ', ', $memberships ) . ' )' : '';

		return 'c1.email IN ( SELECT ' . self::lms_email() . " FROM ( SELECT t.user_id AS user_id, MAX( t.expires_at ) AS at FROM `{$wpdb->prefix}mepr_transactions` AS t INNER JOIN `{$wpdb->posts}` AS p ON p.ID = t.product_id WHERE " . $this->memberpress_counts() . " AND t.expires_at IS NOT NULL AND t.expires_at > '0000-00-00 00:00:00'{$in} GROUP BY t.user_id ) AS m INNER JOIN `{$wpdb->users}` AS u ON u.ID = m.user_id WHERE 1 = 1{$test} )";
	}
}
