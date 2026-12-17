<?php
/**
 * Mail Mint
 *
 * @package Mint\MRM\Admin\API\Controllers
 * @since 1.0.0
 */

namespace Mint\MRM\Admin\API\Controllers;

use MintMail\App\Internal\Automation\HelperFunctions;
use Mint\MRM\Utilities\Helper\WPMLHelper;
use MRM\Common\MrmCommon;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Provides lazy-loaded integration data via REST API instead of wp_localize_script.
 *
 * @package Mint\MRM\Admin\API\Controllers
 * @since 1.20.0
 */
class IntegrationDataController extends AdminBaseController {

	public function rest_permissions_check() {
		return current_user_can( 'manage_options' );
	}

	public function get_post_types( WP_REST_Request $request ): WP_REST_Response {
		$post_types = MrmCommon::get_all_post_types();

		// ?public=1 keeps only types with front-end pages, for pickers that choose a page a visitor was on.
		if ( $request->get_param( 'public' ) ) {
			$post_types = array_filter(
				$post_types,
				function ( $post_type ) {
					return ! in_array( $post_type['value'], array( 'attachment', 'elementor_library' ), true ) && is_post_type_viewable( $post_type['value'] );
				}
			);
			// Plugins often share a label (an LMS and JetEngine can both register "Courses"), so show the slug too.
			$post_types = array_values(
				array_map(
					function ( $post_type ) {
						$post_type['label'] = sprintf( '%s (%s)', $post_type['label'], $post_type['value'] );
						return $post_type;
					},
					$post_types
				)
			);
		}

		return $this->get_success_response( '', 200, $post_types );
	}

	/**
	 * Search published posts of one public post type for the automation post picker.
	 *
	 * Each result's value is the WPML default-language ID, so a condition stores one ID that
	 * every translation of the post shares. Translations of the same post collapse to one row.
	 *
	 * @param WP_REST_Request $request Takes post_type and search.
	 * @return WP_REST_Response List of { value, label }, at most 20.
	 * @since 1.32.5
	 */
	public function get_posts( WP_REST_Request $request ): WP_REST_Response {
		$post_type = sanitize_key( (string) $request->get_param( 'post_type' ) );

		if ( ! $post_type || in_array( $post_type, array( 'attachment', 'elementor_library' ), true ) || ! post_type_exists( $post_type ) || ! is_post_type_viewable( $post_type ) ) {
			return $this->get_success_response( '', 200, array() );
		}

		$posts = get_posts(
			array(
				'post_type'   => $post_type,
				'post_status' => 'publish',
				's'           => sanitize_text_field( (string) $request->get_param( 'search' ) ),
				'numberposts' => 20,
				'orderby'     => 'title',
				'order'       => 'ASC',
			)
		);

		$results = array();
		foreach ( $posts as $post ) {
			$id = WPMLHelper::default_lang_post_id( $post->ID, $post->post_type );
			if ( ! isset( $results[ $id ] ) ) {
				$results[ $id ] = array(
					'value' => (string) $id,
					'label' => get_the_title( $id ),
				);
			}
		}

		return $this->get_success_response( '', 200, array_values( $results ) );
	}

	public function get_tutor_courses( WP_REST_Request $request ): WP_REST_Response {
		$data = HelperFunctions::get_tutor_lms_courses();
		return $this->get_success_response( '', 200, $data ?: array() );
	}

	public function get_tutor_lessons( WP_REST_Request $request ): WP_REST_Response {
		$data = HelperFunctions::get_tutor_lms_lessons();
		return $this->get_success_response( '', 200, $data ?: array() );
	}

	public function get_lifter_courses( WP_REST_Request $request ): WP_REST_Response {
		$data = HelperFunctions::get_lifter_lms_courses();
		return $this->get_success_response( '', 200, $data ?: array() );
	}

	public function get_lifter_memberships( WP_REST_Request $request ): WP_REST_Response {
		$data = HelperFunctions::get_lifter_lms_memberships();
		return $this->get_success_response( '', 200, $data ?: array() );
	}

	public function get_contact_custom_fields( WP_REST_Request $request ): WP_REST_Response {
		return $this->get_success_response( '', 200, MrmCommon::get_contact_custom_fields() );
	}

	public function get_buddypress_groups( WP_REST_Request $request ): WP_REST_Response {
		$data = HelperFunctions::get_buddypress_groups();
		return $this->get_success_response( '', 200, $data ?: array() );
	}

	public function get_buddypress_member_types( WP_REST_Request $request ): WP_REST_Response {
		$data = HelperFunctions::get_buddypress_member_types();
		return $this->get_success_response( '', 200, $data ?: array() );
	}
}
