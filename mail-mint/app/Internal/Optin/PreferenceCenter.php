<?php
/**
 * Preference center rules.
 *
 * One place that decides what a contact may see and change on the email
 * preference page, so the page that renders the form and the endpoint that
 * saves it can never disagree.
 *
 * @package Mint\MRM\Internal\Optin
 * @since 1.33.0
 */

namespace Mint\MRM\Internal\Optin;

use Mint\MRM\DataBase\Models\ContactGroupModel;
use Mint\MRM\DataBase\Models\ContactModel;

/**
 * Preference center rules.
 *
 * @since 1.33.0
 */
class PreferenceCenter {

	/**
	 * Contacts cannot manage their list subscriptions.
	 */
	const MODE_NONE = 'no-contact-manage';

	/**
	 * Contacts can manage only the lists chosen in the settings.
	 */
	const MODE_SELECTED = 'contact-manage-following';

	/**
	 * Contacts can manage every list.
	 */
	const MODE_ALL = 'contact-manage';

	/**
	 * Preference settings merged over the defaults the plugin installs.
	 *
	 * @return array
	 * @since 1.33.0
	 */
	public static function get_settings() {
		$defaults = array(
			'enable'         => 1,
			'preference'     => self::MODE_NONE,
			'lists'          => array(),
			'primary_fields' => array(
				'first_name' => 1,
				'last_name'  => 1,
				'status'     => 1,
			),
		);

		$settings = get_option( '_mrm_general_preference', array() );
		$settings = is_array( $settings ) ? $settings : array();
		$settings = array_merge( $defaults, $settings );

		if ( ! is_array( $settings['primary_fields'] ) ) {
			$settings['primary_fields'] = array();
		}
		if ( ! is_array( $settings['lists'] ) ) {
			$settings['lists'] = array();
		}

		return $settings;
	}

	/**
	 * The list-management mode, normalised to a known value.
	 *
	 * @param array $settings Preference settings.
	 * @return string
	 * @since 1.33.0
	 */
	public static function get_mode( $settings ) {
		$mode = isset( $settings['preference'] ) ? $settings['preference'] : '';
		return in_array( $mode, array( self::MODE_NONE, self::MODE_SELECTED, self::MODE_ALL ), true ) ? $mode : self::MODE_NONE;
	}

	/**
	 * Whether a primary field (first_name, last_name, status) is editable.
	 *
	 * @param array  $settings Preference settings.
	 * @param string $field    Field key.
	 * @return bool
	 * @since 1.33.0
	 */
	public static function is_field_editable( $settings, $field ) {
		return ! empty( $settings['primary_fields'][ $field ] );
	}

	/**
	 * Lists the contact may manage, with their current titles and descriptions.
	 *
	 * Lists chosen in the settings are re-read from the database, so a renamed
	 * list shows its new name and a deleted one disappears.
	 *
	 * @param array $settings Preference settings.
	 * @return array[] Each item: id (int), title (string), description (string).
	 * @since 1.33.0
	 */
	public static function get_manageable_lists( $settings ) {
		$mode = self::get_mode( $settings );
		if ( self::MODE_NONE === $mode ) {
			return array();
		}

		$all  = ContactGroupModel::get_all_lists_with_data();
		$rows = array();
		foreach ( $all as $row ) {
			$rows[ (int) $row['id'] ] = $row;
		}

		$ids = array_keys( $rows );
		if ( self::MODE_SELECTED === $mode ) {
			$ids = array();
			foreach ( $settings['lists'] as $list ) {
				$id = is_array( $list ) && isset( $list['id'] ) ? (int) $list['id'] : 0;
				if ( $id && isset( $rows[ $id ] ) && ! in_array( $id, $ids, true ) ) {
					$ids[] = $id;
				}
			}
		}

		$lists = array();
		foreach ( $ids as $id ) {
			$lists[] = array(
				'id'          => $id,
				'title'       => (string) $rows[ $id ]['title'],
				'description' => self::get_list_description( isset( $rows[ $id ]['data'] ) ? $rows[ $id ]['data'] : '' ),
			);
		}

		return $lists;
	}

	/**
	 * A list's description. Lists keep it as plain text in `data`; anything
	 * that looks like JSON is configuration, not a description.
	 *
	 * @param mixed $data The group's `data` column.
	 * @return string
	 * @since 1.33.0
	 */
	public static function get_list_description( $data ) {
		if ( ! is_string( $data ) ) {
			return '';
		}
		$data = trim( $data );
		if ( '' === $data || in_array( $data[0], array( '{', '[' ), true ) ) {
			return '';
		}
		return $data;
	}

	/**
	 * IDs of the lists a contact belongs to.
	 *
	 * @param int $contact_id Contact ID.
	 * @return int[]
	 * @since 1.33.0
	 */
	public static function get_contact_list_ids( $contact_id ) {
		$contact = ContactModel::get( $contact_id );
		if ( empty( $contact ) ) {
			return array();
		}

		$groups = ContactGroupModel::get_lists_to_contact( $contact );
		$ids    = array();
		if ( ! empty( $groups['lists'] ) ) {
			foreach ( $groups['lists'] as $list ) {
				$ids[] = (int) ( is_object( $list ) ? $list->id : $list['id'] );
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Whether contacts may re-subscribe themselves after unsubscribing.
	 *
	 * @return bool
	 * @since 1.33.0
	 */
	public static function is_resubscription_allowed() {
		$settings = get_option( '_mrm_general_unsubscriber_settings', array() );
		$value    = is_array( $settings ) && isset( $settings['unsubscribe_allow_resubscription'] ) ? $settings['unsubscribe_allow_resubscription'] : 'yes';
		return 'no' !== $value;
	}

	/**
	 * Statuses a contact may choose from their current one, current included.
	 *
	 * A pending contact has not confirmed double opt-in, so they may withdraw
	 * but not confirm here. Re-subscribing follows the unsubscribe setting.
	 *
	 * @param string $current Current contact status.
	 * @return string[]
	 * @since 1.33.0
	 */
	public static function get_allowed_statuses( $current ) {
		switch ( $current ) {
			case 'subscribed':
				return array( 'subscribed', 'unsubscribed' );
			case 'unsubscribed':
				return self::is_resubscription_allowed() ? array( 'unsubscribed', 'subscribed' ) : array( 'unsubscribed' );
			case 'pending':
				return array( 'pending', 'unsubscribed' );
			default:
				return array( $current, 'unsubscribed' );
		}
	}

	/**
	 * Masks an email address for display, e.g. "j***@example.com".
	 *
	 * The page is reached through a link that may be forwarded, so it never
	 * shows the full address.
	 *
	 * @param string $email Email address.
	 * @return string
	 * @since 1.33.0
	 */
	public static function mask_email( $email ) {
		$email = (string) $email;
		$at    = strrpos( $email, '@' );
		if ( false === $at || 0 === $at ) {
			return '';
		}
		return mb_substr( $email, 0, 1 ) . '***' . substr( $email, $at );
	}
}
