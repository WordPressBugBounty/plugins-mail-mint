<?php
/**
 * Preference Controller's actions
 *
 * Handles requests to the Frontend endpoint.
 *
 * @author   MRM Team
 * @category API
 * @package  MRM
 * @since    1.0.0
 */

namespace Mint\MRM\API\Actions;

use Mint\MRM\API\Actions\Action;
use Mint\MRM\DataBase\Models\ContactGroupModel;
use Mint\MRM\DataBase\Models\ContactGroupPivotModel;
use Mint\MRM\DataBase\Models\ContactModel;
use Mint\MRM\DataBase\Models\CustomFieldModel;
use Mint\MRM\Internal\Optin\PreferenceCenter;
use MRM\Common\MrmCommon;


/**
 * This is the class that controls the Preference action. Responsibilities are:
 * Update preference
 */
class PreferenceAction implements Action {

	/**
	 * Saves a contact's choices from the email preference page.
	 *
	 * The contact's link token is the only credential on this endpoint, so
	 * everything it may change is decided here, from the preference settings,
	 * and never from what the form happens to post: fields the admin did not
	 * make editable are ignored, only lists the contact may manage are added or
	 * removed, and status changes follow PreferenceCenter::get_allowed_statuses().
	 *
	 * @param array $params Request parameters; `post_data` is the serialized form.
	 * @return array {
	 *     @type string $status         'success' or 'failed'.
	 *     @type string $message        Message for the contact.
	 *     @type string $contact_status The contact's status after saving (on success).
	 * }
	 * @since 1.0.0
	 * @since 1.33.0 Enforces the preference settings server-side.
	 */
	public function update_preference( $params ) {
		$response = array(
			'status'  => 'failed',
			'message' => __( 'Something went wrong. Please try again!', 'mrm' ),
		);
		if ( empty( $params['post_data'] ) || ! is_string( $params['post_data'] ) ) {
			return $response;
		}
		parse_str( wp_unslash( $params['post_data'] ), $post_data );

		// SECURITY: the link token is validated and resolved through the shared helper
		// rather than handed straight to a query. Prior to 1.31.2 the token was
		// md5( email ), which made every contact record forgeable by anyone who knew
		// the address.
		$contact_hash = isset( $post_data['contact_hash'] ) && is_string( $post_data['contact_hash'] ) ? $post_data['contact_hash'] : '';
		$contact_id   = MrmCommon::resolve_contact_id_by_link_hash( $contact_hash );
		$contact      = $contact_id ? ContactModel::get( $contact_id ) : array();

		if ( empty( $contact ) ) {
			return $response;
		}

		$settings       = PreferenceCenter::get_settings();
		$current_status = isset( $contact['status'] ) ? $contact['status'] : '';
		$contact_data   = array();

		foreach ( array( 'first_name', 'last_name' ) as $field ) {
			if ( PreferenceCenter::is_field_editable( $settings, $field ) && isset( $post_data[ $field ] ) && is_string( $post_data[ $field ] ) ) {
				$contact_data[ $field ] = sanitize_text_field( $post_data[ $field ] );
			}
		}

		$new_status = $current_status;
		if ( PreferenceCenter::is_field_editable( $settings, 'status' ) && isset( $post_data['status'] ) && is_string( $post_data['status'] ) ) {
			$requested = sanitize_key( $post_data['status'] );
			if ( $requested !== $current_status && in_array( $requested, PreferenceCenter::get_allowed_statuses( $current_status ), true ) ) {
				$new_status             = $requested;
				$contact_data['status'] = $requested;
			}
		}

		$meta_fields = $this->collect_custom_fields( $post_data );

		if ( ! empty( $contact_data ) && ! ContactModel::update( $contact_data, $contact_id ) ) {
			return $response;
		}
		if ( ! empty( $meta_fields ) ) {
			ContactModel::update_meta_fields( $contact_id, array( 'meta_fields' => $meta_fields ) );
		}
		if ( 'subscribed' === $new_status && 'unsubscribed' === $current_status ) {
			// Same clean-up as the resubscribe link.
			ContactModel::delete_contact_meta_by_key( $contact_id, 'unsubscribe_reason' );
			ContactModel::delete_contact_meta_by_key( $contact_id, 'unsubscribe_reason_text' );
		}

		$this->sync_lists( $settings, $contact_id, $post_data );

		return array(
			'status'         => 'success',
			'message'        => __( 'Your preferences have been saved.', 'mrm' ),
			'contact_status' => $new_status,
		);
	}

	/**
	 * Custom field values from the form, limited to fields that exist.
	 *
	 * Checkbox fields post an empty first value, so unticking every option
	 * clears the field instead of leaving it unchanged.
	 *
	 * @param array $post_data Parsed form data.
	 * @return array Field slug => sanitized value.
	 * @since 1.33.0
	 */
	private function collect_custom_fields( $post_data ) {
		$fields = CustomFieldModel::get_all( 0, 200 );
		$slugs  = isset( $fields['data'] ) && is_array( $fields['data'] ) ? array_column( $fields['data'], 'slug' ) : array();
		$values = array();

		foreach ( $slugs as $slug ) {
			if ( ! array_key_exists( $slug, $post_data ) ) {
				continue;
			}
			$value = $post_data[ $slug ];
			if ( is_array( $value ) ) {
				$value = array_values(
					array_filter(
						array_map( 'sanitize_text_field', array_filter( $value, 'is_string' ) ),
						'strlen'
					)
				);
			} elseif ( is_string( $value ) ) {
				$value = sanitize_textarea_field( $value );
			} else {
				continue;
			}
			$values[ $slug ] = $value;
		}

		return $values;
	}

	/**
	 * Adds and removes the contact's lists, touching only manageable lists.
	 *
	 * @param array $settings   Preference settings.
	 * @param int   $contact_id Contact ID.
	 * @param array $post_data  Parsed form data; `mrm_list` holds the checked list IDs.
	 * @return void
	 * @since 1.33.0
	 */
	private function sync_lists( $settings, $contact_id, $post_data ) {
		$manageable = array_column( PreferenceCenter::get_manageable_lists( $settings ), 'id' );
		if ( empty( $manageable ) ) {
			return;
		}

		$posted  = isset( $post_data['mrm_list'] ) && is_array( $post_data['mrm_list'] ) ? array_map( 'intval', $post_data['mrm_list'] ) : array();
		$chosen  = array_values( array_intersect( $manageable, $posted ) );
		$current = PreferenceCenter::get_contact_list_ids( $contact_id );

		$to_remove = array_values( array_intersect( array_diff( $manageable, $chosen ), $current ) );
		$to_add    = array_values( array_diff( $chosen, $current ) );

		if ( ! empty( $to_remove ) ) {
			ContactGroupPivotModel::delete_groups_to_contact( $contact_id, $to_remove );
		}
		if ( ! empty( $to_add ) ) {
			ContactGroupModel::set_lists_to_contact( $to_add, $contact_id );
		}
	}
}
