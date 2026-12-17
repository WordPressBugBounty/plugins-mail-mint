<?php
/**
 * The AffiliateWP rows of the segment engine (spec 0019, child 0006).
 *
 * Mail Mint keeps no copy of what AffiliateWP knows. Every row reads its tables live:
 * `affiliate_wp_affiliates` (a WordPress user's affiliate record and its status) and
 * `affiliate_wp_referrals` (what each affiliate earned). A referral counts as paid when its status is `paid`.
 * Earnings are summed from the paid referrals' amounts, never read from the affiliate's stored `earnings`
 * column, so they always match the referral list. AffiliateWP stores referral dates in GMT, and amounts as text.
 *
 * Used by `SegmentFilterService`, which owns the constants (`AFFILIATEWP_FILTERS`, `AFFILIATEWP_STATUSES`)
 * because a trait cannot hold constants on PHP 7.4.
 *
 * @package Mint\MRM\Internal\Admin\Segmentation
 * @since 1.33.0
 */

namespace Mint\MRM\Internal\Admin\Segmentation;

// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders

/**
 * Trait AffiliateWpConditions
 *
 * @since 1.33.0
 */
trait AffiliateWpConditions {

	/**
	 * Whether AffiliateWP rows may be offered: the installed Pro says it has them.
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	public static function affiliatewpFiltersAvailable() {
		$pro = 'MailMintPro\\Mint\\Internal\\Admin\\Segmentation\\FilterSegmentContacts';

		return class_exists( $pro ) && method_exists( $pro, 'supports_affiliatewp_filters' ) && $pro::supports_affiliatewp_filters() && self::purchaseTimeframeAvailable();
	}

	/**
	 * Whether an AffiliateWP row can run now: AffiliateWP is active and its two tables have the columns the
	 * rows read. A row that cannot fails the segment and names the plugin (spec 0019, AC-1 and AC-5).
	 *
	 * @param bool $referrals True for the rows that read the referrals table.
	 * @return bool
	 * @since 1.33.0
	 */
	private function affiliatewp_ready( $referrals = false ) {
		$needs = array( 'affiliate_wp_affiliates' => array( 'affiliate_id', 'user_id', 'status' ) );
		if ( $referrals ) {
			$needs['affiliate_wp_referrals'] = array( 'affiliate_id', 'status', 'amount', 'date' );
		}

		return $this->pluginReady( 'AffiliateWP', defined( 'AFFILIATEWP_VERSION' ) && self::affiliatewpFiltersAvailable(), $needs );
	}

	/**
	 * What is wrong with an AffiliateWP row, in words the user can act on.
	 *
	 * @param string $condition One of the `AFFILIATEWP_FILTERS`.
	 * @param array  $values The picked affiliate statuses.
	 * @param array  $settings The row's keys.
	 * @return string The problem, or empty when the row is fine.
	 * @since 1.33.0
	 */
	private function affiliatewp_row_problem( $condition, array $values, array $settings ) {
		if ( 'wc_awp_affiliate' === $condition ) {
			if ( ! isset( $settings['operator'] ) || ! in_array( $settings['operator'], array( 'any', 'none' ), true ) ) {
				return __( 'Is an Affiliate: pick "any of" or "none of".', 'mrm' );
			}
			if ( isset( $settings['timeframe'] ) && ! in_array( $settings['timeframe'], array( '', 'all_time' ), true ) ) {
				return __( 'Is an Affiliate: this row has no time range.', 'mrm' );
			}

			return ! $values || array_diff( $values, self::AFFILIATEWP_STATUSES ) ? __( 'Is an Affiliate: pick at least one status from the list.', 'mrm' ) : '';
		}

		return $this->number_row_problem( $condition, array(), $settings );
	}

	/**
	 * Contacts whose WordPress user has an affiliate record in one of the picked statuses, or in none of them.
	 * "None of" also includes contacts who are not affiliates at all.
	 *
	 * @param string $filter_name Field name. Only `awp_affiliate` is served.
	 * @param array  $filter_value Status keys.
	 * @param array  $full_filter The whole row: `operator` (`any` or `none`).
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function wc_awp_affiliate( $filter_name, $filter_value, $full_filter = array() ) {
		global $wpdb;

		$values      = array_values( array_unique( (array) $filter_value ) );
		$full_filter = (array) $full_filter;
		if ( ! $this->affiliatewp_ready() || 'awp_affiliate' !== $filter_name || '' !== $this->affiliatewp_row_problem( 'wc_awp_affiliate', $values, $full_filter ) ) {
			return '';
		}

		$in   = implode( ', ', array_fill( 0, count( $values ), '%s' ) );
		$list = 'SELECT ' . self::lms_email() . " FROM `{$wpdb->prefix}affiliate_wp_affiliates` AS a INNER JOIN `{$wpdb->users}` AS u ON u.ID = a.user_id WHERE " . $wpdb->prepare( "a.status IN ( {$in} )", $values );

		return self::email_lists_match( array( $list ), $full_filter['operator'], false );
	}

	/**
	 * Contacts who are affiliates, by a number over their paid referrals. An affiliate with no paid referral in
	 * the range reads 0, so "equal 0" and "less than 1" match them. Every affiliate is looked at, whatever the
	 * status of the record: a status row narrows it. A contact who is not an affiliate never matches.
	 *
	 * @param string $kind `referrals` (a count) or `earnings` (a sum of the paid amounts).
	 * @param string $filter_name Field name.
	 * @param array  $full_filter The whole row: `number_operator`, `number`, `number_end` and the timeframe keys.
	 * @return string SQL, or empty (the engine reads that as "match nobody").
	 * @since 1.33.0
	 */
	private function affiliatewp_number_match( $kind, $filter_name, $full_filter ) {
		global $wpdb;

		$full_filter = (array) $full_filter;
		$condition   = 'wc_awp_' . $kind;
		if ( ! $this->affiliatewp_ready( true ) || 'awp_' . $kind !== $filter_name || '' !== $this->affiliatewp_row_problem( $condition, array(), $full_filter ) ) {
			return '';
		}

		// Referral dates are GMT, as AffiliateWP writes them.
		$window = $this->purchase_window( $full_filter, 'r.date', false );
		$total  = 'referrals' === $kind ? 'COUNT( r.referral_id )' : 'COALESCE( SUM( CAST( r.amount AS DECIMAL( 16, 2 ) ) ), 0 )';
		$test   = self::number_test( 't.total', $full_filter, $full_filter['number_operator'] );

		return 'c1.email IN ( SELECT ' . self::lms_email() . " FROM ( SELECT a.user_id AS user_id, {$total} AS total FROM `{$wpdb->prefix}affiliate_wp_affiliates` AS a LEFT JOIN `{$wpdb->prefix}affiliate_wp_referrals` AS r ON r.affiliate_id = a.affiliate_id AND r.status = 'paid'{$window} WHERE a.user_id > 0 GROUP BY a.user_id ) AS t INNER JOIN `{$wpdb->users}` AS u ON u.ID = t.user_id WHERE {$test} )";
	}

	private function wc_awp_referrals( $filter_name, $filter_value, $full_filter = array() ) {
		return $this->affiliatewp_number_match( 'referrals', $filter_name, $full_filter );
	}

	private function wc_awp_earnings( $filter_name, $filter_value, $full_filter = array() ) {
		return $this->affiliatewp_number_match( 'earnings', $filter_name, $full_filter );
	}
}
