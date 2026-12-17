<?php
/**
 * Handles unsubscription process
 *
 * @author   MRM Team
 * @category API
 * @package  MRM
 * @since    1.0.0
 */

namespace Mint\MRM\Internal\Optin;

use Mint\MRM\DataBase\Models\ContactModel;
use Mint\MRM\DataBase\Models\EmailModel;
use MRM\Common\MrmCommon;

/**
 * UnsubscribeConfirmation class.
 *
 * @since 1.1.0
 */
class UnsubscribeConfirmation {

	/**
	 * OptinConfirmation constructor.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		add_action( 'init', array( $this, 'unsubscribe_confirmation_page' ), 9999 );
		add_action( 'init', array( $this, 'unsubscribe_confirmation' ), 9999 );
		add_action( 'init', array( $this, 'resubscribe_confirmation_page' ), 9999 );
		add_action( 'template_redirect', array( $this, 'disable_cache_for_survey_pages' ) );
	}

	/**
	 * Prevents full-page cache plugins (WP Rocket, LiteSpeed, etc.) from caching the
	 * per-recipient unsubscribe confirmation / survey pages.
	 *
	 * These pages render a contact-specific `hash` straight into the HTML, so a cached
	 * copy served to a different visitor (or served stale after a status change) would
	 * carry someone else's or an outdated hash, causing survey submissions to fail with
	 * "This action is not allowed."
	 *
	 * @return void
	 * @since 1.24.5
	 */
	public function disable_cache_for_survey_pages() {
		// The preference page shows a contact's name and masked email, so a cached
		// copy would leak one contact's details to the next visitor.
		$preference = get_option( '_mrm_general_preference', array() );
		$page_ids   = array(
			MrmCommon::get_page_id_by_slug( 'unsubscribe_confirmation' ),
			MrmCommon::get_page_id_by_slug( 'unsubscribe_survey' ),
			MrmCommon::get_page_id_by_slug( 'preference_page' ),
			is_array( $preference ) && ! empty( $preference['preference_page_id'] ) ? (int) $preference['preference_page_id'] : 0,
		);

		$post             = get_post();
		$has_preference   = is_singular() && $post instanceof \WP_Post && has_shortcode( $post->post_content, 'preference_page' );
		$is_personal_page = is_page( array_filter( $page_ids ) ) || $has_preference;

		if ( ! $is_personal_page ) {
			return;
		}

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();
	}

	/**
	 * Summary: Unsubscribe confirmation page handler.
	 *
	 * Description: This method handles the logic for the unsubscribe confirmation page.
	 * It checks the GET parameters to determine if it's a valid unsubscribe route.
	 *
	 * @access public
	 *
	 * @return void
	 *
	 * @since 1.0.0
	 * @modified 1.7.1 Apply DRY principle by creating two functions.
	 */
	public function unsubscribe_confirmation_page() {
		// Get sanitized GET parameters.
		$get = MrmCommon::get_sanitized_get_post();
		$get = isset( $get[ 'get' ] ) ? $get[ 'get' ] : array();

		// Check if the route is 'unsubscribe'.
		if ( !isset( $get['mrm'] ) || !isset( $get['route'] ) || 'unsubscribe' !== $get['route'] ) {
			return;
		}

		nocache_headers();

		// Retrieve the hash from the URL.
		$hash = isset( $get[ 'hash' ] ) ? $get[ 'hash' ] : '';

		// Process the unsubscribe confirmation.
		$this->process_unsubscribe( $hash );
	}

	/**
	 * Process the unsubscribe confirmation.
	 *
	 * This method processes the unsubscribe confirmation based on the configuration settings.
	 *
	 * @access public
	 *
	 * @param string $hash The unsubscribe confirmation hash.
	 *
	 * @return void
	 *
	 * @since 1.14.0
	 */
	public function process_unsubscribe( $hash ){
		// SECURITY: resolve through the shared validated helper. Before
		// 1.31.2 this token was md5( email ), so anyone who knew an address could
		// unsubscribe that contact.
		$contact_id = MrmCommon::resolve_contact_id_by_link_hash( $hash );

		// Nothing to unsubscribe when the hash does not resolve to a contact.
		if ( empty( $contact_id ) ) {
			exit( wp_redirect( home_url() ) ); //phpcs:ignore
		}

		// Get compliance and unsubscribe settings.
		$compliance = get_option('_mint_compliance');
		$one_click  = isset($compliance['one_click_unsubscribe']) ? $compliance['one_click_unsubscribe'] : 'no';
		$settings   = get_option('_mrm_general_unsubscriber_settings');

		// Process redirection or one-click confirmation based on configuration and contact status.
		if ('no' === $one_click) {
			$this->process_redirect_confirmation($hash, $settings);
		} elseif ('yes' === $one_click) {
			$this->process_one_click_confirmation($hash, $settings, $contact_id);
		}
	}

	/**
	 * Summary: Process redirection-based unsubscribe confirmation.
	 *
	 * Description: This method processes the unsubscribe confirmation using a redirection-based approach.
	 *
	 * @access public
	 *
	 * @param string $hash     The unsubscribe confirmation hash.
	 * @param array  $settings Unsubscribe confirmation settings.
	 *
	 * @return void
	 *
	 * @since 1.7.1
	 */
	public function process_redirect_confirmation( $hash, $settings ) {
		$default_page_id = MrmCommon::get_page_id_by_slug( 'unsubscribe_confirmation' );
		$page_id         = isset( $settings[ 'confirmation_page_id' ] ) ? $settings[ 'confirmation_page_id' ] : $default_page_id;
		$redirect_url    = $page_id ? get_permalink( $page_id ) : '';

		// Perform a WordPress redirect to the confirmation page.
		exit( wp_redirect( esc_url( add_query_arg( 'hash', $hash, $redirect_url ) ) ) ); //phpcs:ignore
	}

	/**
	 * Summary: Process one-click confirmation with redirection.
	 *
	 * Description: This method processes the one-click unsubscribe confirmation with redirection.
	 *
	 * @access public
	 *
	 * @param string $hash        The unsubscribe confirmation hash.
	 * @param array  $settings    Unsubscribe confirmation settings.
	 * @param int    $contact_id  The ID of the contact associated with the confirmation.
	 *
	 * @return void
	 *
	 * @since 1.7.1
	 */
	public function process_one_click_confirmation( $hash, $settings, $contact_id ) {
		$confirmation_type  = isset( $settings[ 'confirmation_type' ] ) ? $settings[ 'confirmation_type' ] : 'redirect-page';
		$broadcast_email_id = EmailModel::get_broadcast_email_by_hash( $hash );

		if ( 'redirect' === $confirmation_type || 'redirect-page' === $confirmation_type ) {

			// update the contact's subscription status.
			ContactModel::update_subscription_status( $contact_id, 'unsubscribed' );

			// Only record the unsubscribe meta when the hash resolves to a valid broadcast email.
			// Stale links, deleted campaigns, or legacy hash formats can yield a null id, which would
			// otherwise fail the INSERT against the NOT NULL mint_email_id column.
			if ( ! empty( $broadcast_email_id ) ) {
				EmailModel::insert_or_update_email_meta( 'is_unsubscribe', 1, $broadcast_email_id );
			}

			// Redirect to unsubscribe survey page when the survey is enabled.
			$unsubscriber_settings = get_option( '_mrm_general_unsubscriber_settings', array() );
			if ( 'yes' === ( isset( $unsubscriber_settings['unsubscribe_survey_enabled'] ) ? $unsubscriber_settings['unsubscribe_survey_enabled'] : 'no' ) ) {
				$survey_page_id = MrmCommon::get_page_id_by_slug( 'unsubscribe_survey' );
				if ( $survey_page_id ) {
					$survey_url = add_query_arg( 'hash', $hash, get_permalink( $survey_page_id ) );
					exit( wp_redirect( esc_url( $survey_url ) ) ); //phpcs:ignore
				}
			}

			// if redirecting to a page, get the page's URL.
			if ( 'redirect-page' === $confirmation_type ) {
				$page_id      = isset( $settings[ 'page_id' ] ) ? $settings[ 'page_id' ] : '';
				$redirect_url = $page_id ? get_permalink( $page_id ) : home_url();
			}

			// if no page URL is available, get the URL from settings.
			if ( empty( $redirect_url ) ) {
				$redirect_url = isset( $settings[ 'url' ] ) ? esc_url( $settings[ 'url' ] ) : false;
			}

			// check if the URL is valid before redirecting.
			if ( $redirect_url && MrmCommon::is_valid_url( $redirect_url ) ) {
				exit( wp_redirect( $redirect_url ) ); //phpcs:ignore
			}
		}
	}

	/**
	 * Handle resubscription requests via /?mrm=1&route=resubscribe&hash=X.
	 *
	 * Restores an unsubscribed contact to subscribed status and removes
	 * the stored unsubscribe reason meta.
	 *
	 * @return void
	 * @since 1.20.0
	 */
	public function resubscribe_confirmation_page() {
		$get = MrmCommon::get_sanitized_get_post();
		$get = isset( $get['get'] ) ? $get['get'] : array();

		if ( ! isset( $get['mrm'] ) || ! isset( $get['route'] ) || 'resubscribe' !== $get['route'] ) {
			return;
		}

		nocache_headers();

		$unsubscriber_settings = get_option( '_mrm_general_unsubscriber_settings', array() );
		if ( 'no' === ( isset( $unsubscriber_settings['unsubscribe_allow_resubscription'] ) ? $unsubscriber_settings['unsubscribe_allow_resubscription'] : 'yes' ) ) {
			exit( wp_redirect( home_url() ) ); //phpcs:ignore
		}

		$hash = isset( $get['hash'] ) ? $get['hash'] : '';

		// SECURITY: forced re-subscription of a contact who opted out is the most
		// damaging thing a forged token could do here, so this goes through the shared
		// validated resolver. See MrmCommon::get_rand_hash().
		$contact_id = MrmCommon::resolve_contact_id_by_link_hash( $hash );

		if ( ! $contact_id ) {
			exit( wp_redirect( home_url() ) ); //phpcs:ignore
		}

		$contact = ContactModel::get( $contact_id );
		if ( empty( $contact ) || 'unsubscribed' !== ( isset( $contact['status'] ) ? $contact['status'] : '' ) ) {
			exit( wp_redirect( home_url() ) ); //phpcs:ignore
		}

		// Restore subscription status.
		ContactModel::update_subscription_status( $contact_id, 'subscribed' );

		// Remove stored unsubscribe reason.
		ContactModel::delete_contact_meta_by_key( $contact_id, 'unsubscribe_reason' );
		ContactModel::delete_contact_meta_by_key( $contact_id, 'unsubscribe_reason_text' );

		exit( wp_redirect( esc_url( add_query_arg( 'resubscribed', '1', home_url() ) ) ) ); //phpcs:ignore
	}

	/**
	 * Summary: Unsubscribe confirmation handler.
	 *
	 * Description: This method serves as the handler for the unsubscribe confirmation.
	 *
	 * @access public
	 *
	 * @return void
	 *
	 * @since 1.0.0
	 * @modified 1.7.1 Remove duplicate code.
	 */
	public function unsubscribe_confirmation() {
		// get sanitized GET request data.
		$get = MrmCommon::get_sanitized_get_post();
		$get = isset( $get[ 'get' ] ) ? $get[ 'get' ] : array();

		// check if the correct route is accessed.
		if ( isset( $get[ 'mrm' ] ) && isset( $get[ 'route' ] ) && 'unsubscribe-confirmation' === $get[ 'route' ] ) {
			nocache_headers();

			// get the contact's unique hash.
			$hash = isset( $get[ 'hash' ] ) ? $get[ 'hash' ] : '';

			// get the contact's ID by their unique hash (validated).
			$contact_id = MrmCommon::resolve_contact_id_by_link_hash( $hash );

			if ( ! $contact_id ) {
				exit( wp_redirect( home_url() ) ); //phpcs:ignore
			}

			// get the contact's information.
			$contact = ContactModel::get( $contact_id );
			// get the plugin's unsubscribe settings.
			$unsubscribe_settings = get_option( '_mrm_general_unsubscriber_settings' );
			$this->process_one_click_confirmation( $hash, $unsubscribe_settings, $contact_id );
		}
	}
}
