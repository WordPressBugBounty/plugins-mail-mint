<?php
/**
 * Privacy level for data sent to AI models (spec §10.4, decision D4).
 *
 * | Level        | What the model receives                                      |
 * |--------------|--------------------------------------------------------------|
 * | full         | everything the tool returns                                  |
 * | mask         | (default) name and email kept; phone, street address, IP,    |
 * |              | date of birth → [hidden]                                     |
 * | aggregates   | also names and emails hidden: ids, counts and totals only     |
 *
 * Applied to every tool result before it leaves the site (copilot and MCP),
 * by key name, so it works for any tool shape. Also owns conversation
 * retention: plugins delete conversations older than retentionDays() on the
 * daily `getwpf_ai/purge_conversations` action.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Privacy;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Settings\Settings;

/**
 * Privacy level and retention.
 */
final class Privacy {

	const FULL       = 'full';
	const MASK       = 'mask';
	const AGGREGATES = 'aggregates';

	const LEVELS = array( self::FULL, self::MASK, self::AGGREGATES );

	const DEFAULT_LEVEL = self::MASK;

	/**
	 * Replacement for hidden values.
	 */
	const HIDDEN = '[hidden]';

	/**
	 * Retention choices in days (0 = forever).
	 */
	const RETENTION_CHOICES = array( 30, 90, 365, 0 );

	/**
	 * Default conversation retention in days.
	 */
	const DEFAULT_RETENTION_DAYS = 90;

	/**
	 * Daily cron hook that asks plugins to purge old conversations.
	 */
	const CRON_HOOK = 'getwpf_ai_privacy_purge';

	/**
	 * Key words hidden at the mask level (contact details).
	 */
	const MASK_WORDS = array( 'phone', 'mobile', 'telephone', 'tel', 'fax', 'address', 'street', 'address1', 'address2', 'ip', 'dob', 'birthday', 'birthdate', 'postcode', 'zip', 'zipcode', 'postal' );

	/**
	 * Whole key names hidden at the mask level.
	 */
	const MASK_KEYS = array( 'date_of_birth', 'birth_date', 'ip_address', 'user_ip', 'customer_ip_address', 'address_line_1', 'address_line_2', 'address_1', 'address_2', 'phone_number' );

	/**
	 * Key words additionally hidden at the aggregates level (identity).
	 */
	const AGGREGATE_WORDS = array( 'name', 'email', 'firstname', 'lastname', 'fullname', 'username', 'login', 'nicename', 'displayname' );

	/**
	 * Keys never hidden, even when a word matches (labels, not personal data).
	 */
	const SAFE_KEYS = array( 'list_name', 'tag_name', 'segment_name', 'campaign_name', 'funnel_name', 'step_name', 'form_name', 'automation_name', 'product_name', 'field_name', 'template_name', 'group_name', 'name_field', 'email_subject', 'email_type', 'email_template', 'email_body', 'from_name', 'from_email', 'reply_name', 'reply_email', 'sender_name', 'sender_email', 'site_name', 'business_name', 'business_address', 'ip_tracking', 'email_count', 'emails_sent', 'email_sent' );

	/**
	 * Hook the purge cron.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'purge' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	/**
	 * Current level.
	 *
	 * @return string
	 */
	public static function level(): string {
		$all   = Settings::all();
		$level = isset( $all['privacy']['level'] ) ? (string) $all['privacy']['level'] : self::DEFAULT_LEVEL;
		return in_array( $level, self::LEVELS, true ) ? $level : self::DEFAULT_LEVEL;
	}

	/**
	 * Save the level.
	 *
	 * @param string $level full|mask|aggregates.
	 * @return bool
	 */
	public static function setLevel( string $level ): bool {
		if ( ! in_array( $level, self::LEVELS, true ) ) {
			return false;
		}
		$all                     = Settings::all();
		$all['privacy']['level'] = $level;
		Settings::save( $all );
		return true;
	}

	/**
	 * Conversation retention in days (0 = forever).
	 *
	 * @return int
	 */
	public static function retentionDays(): int {
		$all  = Settings::all();
		$days = isset( $all['privacy']['retention_days'] ) ? (int) $all['privacy']['retention_days'] : self::DEFAULT_RETENTION_DAYS;
		return in_array( $days, self::RETENTION_CHOICES, true ) ? $days : self::DEFAULT_RETENTION_DAYS;
	}

	/**
	 * Save the retention.
	 *
	 * @param int $days One of RETENTION_CHOICES.
	 * @return bool
	 */
	public static function setRetentionDays( int $days ): bool {
		if ( ! in_array( $days, self::RETENTION_CHOICES, true ) ) {
			return false;
		}
		$all                              = Settings::all();
		$all['privacy']['retention_days'] = $days;
		Settings::save( $all );
		return true;
	}

	/**
	 * Whether the admin has seen the first-enable data notice.
	 *
	 * @return bool
	 */
	public static function noticeAcknowledged(): bool {
		$all = Settings::all();
		return ! empty( $all['privacy']['notice_ack'] );
	}

	/**
	 * Record that the admin has seen the first-enable data notice.
	 *
	 * @return void
	 */
	public static function acknowledgeNotice() {
		$all                          = Settings::all();
		$all['privacy']['notice_ack'] = gmdate( 'c' );
		Settings::save( $all );
	}

	/**
	 * Apply the level to a tool result.
	 *
	 * @param mixed       $data  Result.
	 * @param string|null $level Level, or null for the current one.
	 * @param int         $depth Recursion guard.
	 * @return mixed
	 */
	public static function apply( $data, $level = null, int $depth = 0 ) {
		$level = null === $level ? self::level() : (string) $level;
		if ( self::FULL === $level || $depth > 32 ) {
			return $data;
		}
		if ( $data instanceof \stdClass ) {
			$array = (array) $data;
			return $array ? self::apply( $array, $level, $depth ) : $data;
		}
		if ( ! is_array( $data ) ) {
			return $data;
		}

		// Identity keys (name, email) are only hidden inside a person-like record,
		// so tag, list or funnel names stay readable at the aggregates level.
		$person = self::AGGREGATES === $level && self::looksLikePerson( $data );

		$out = array();
		foreach ( $data as $key => $value ) {
			if ( is_string( $key ) && self::isHidden( $key, $level, $person ) && null !== $value && '' !== $value && ! is_bool( $value ) ) {
				$out[ $key ] = is_array( $value ) || is_object( $value ) ? self::hideAll( $value ) : self::HIDDEN;
				continue;
			}
			$out[ $key ] = self::apply( $value, $level, $depth + 1 );
		}
		return $out;
	}

	/**
	 * Drop input values the model copied from a masked result ("[hidden]"),
	 * so a write never overwrites real data with the placeholder.
	 *
	 * @param mixed $input Tool input.
	 * @return mixed
	 */
	public static function stripHidden( $input ) {
		if ( ! is_array( $input ) ) {
			return $input;
		}
		$out = array();
		foreach ( $input as $key => $value ) {
			if ( self::HIDDEN === $value ) {
				continue;
			}
			$out[ $key ] = is_array( $value ) ? self::stripHidden( $value ) : $value;
		}
		return $out;
	}

	/**
	 * Whether a key is hidden at a level.
	 *
	 * @param string $key    Key name.
	 * @param string $level  Level.
	 * @param bool   $person Whether the key belongs to a person-like record (aggregates level).
	 * @return bool
	 */
	public static function isHidden( string $key, string $level, bool $person = true ): bool {
		if ( self::FULL === $level ) {
			return false;
		}
		$snake = strtolower( (string) preg_replace( '/([a-z0-9])([A-Z])/', '$1_$2', $key ) );
		$snake = trim( (string) preg_replace( '/[^a-z0-9]+/', '_', $snake ), '_' );

		if ( in_array( $snake, self::SAFE_KEYS, true ) ) {
			return false;
		}
		if ( in_array( $snake, self::MASK_KEYS, true ) ) {
			return true;
		}
		$words = explode( '_', $snake );
		$email = in_array( 'email', $words, true );
		// Any word decides (billing_phone, shipping_address_1, ...), except that
		// an email key (email_address) is identity, not a contact detail.
		if ( ! $email && array_intersect( $words, self::MASK_WORDS ) ) {
			return true;
		}
		if ( self::AGGREGATES === $level && ( $person || $email ) ) {
			if ( array_intersect( $words, self::AGGREGATE_WORDS ) || in_array( str_replace( '_', '', $snake ), self::AGGREGATE_WORDS, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether an array looks like a person record: it has an email key or a
	 * first/last name key.
	 *
	 * @param array $data Array.
	 * @return bool
	 */
	private static function looksLikePerson( array $data ): bool {
		foreach ( array_keys( $data ) as $key ) {
			if ( ! is_string( $key ) ) {
				continue;
			}
			$snake = strtolower( (string) preg_replace( '/([a-z0-9])([A-Z])/', '$1_$2', $key ) );
			$words = explode( '_', trim( (string) preg_replace( '/[^a-z0-9]+/', '_', $snake ), '_' ) );
			if ( in_array( 'email', $words, true ) || in_array( 'firstname', $words, true ) || in_array( 'lastname', $words, true ) || array_intersect( array( 'first', 'last' ), $words ) && in_array( 'name', $words, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Schedule the daily purge.
	 *
	 * @return void
	 */
	public static function schedule() {
		if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 2 * HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Ask plugins to delete conversations older than the retention period.
	 *
	 * @return void
	 */
	public static function purge() {
		$days = self::retentionDays();
		if ( $days <= 0 ) {
			return;
		}
		/**
		 * Delete AI conversations last updated before the cutoff.
		 *
		 * @param string $cutoff UTC datetime 'Y-m-d H:i:s'.
		 * @param int    $days   Retention in days.
		 */
		do_action( 'getwpf_ai/purge_conversations', gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ), $days );
	}

	/**
	 * Replace every scalar in a nested value.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function hideAll( $value ) {
		if ( is_object( $value ) ) {
			$value = (array) $value;
		}
		if ( ! is_array( $value ) ) {
			return null === $value || '' === $value || is_bool( $value ) ? $value : self::HIDDEN;
		}
		$out = array();
		foreach ( $value as $k => $v ) {
			$out[ $k ] = self::hideAll( $v );
		}
		return $out;
	}
}
