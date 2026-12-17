<?php
/**
 * REST API Segment Controller (Free Base)
 *
 * Handles field types retrieval and contact preview filtering.
 *
 * @package Mint\MRM\Admin\API\Controllers
 * @since 1.25.0
 */

namespace Mint\MRM\Admin\API\Controllers;

use Mint\MRM\Constants;
use Mint\MRM\DataBase\Models\CustomFieldModel;
use Mint\MRM\DataBase\Models\ContactModel;
use Mint\MRM\DataBase\Models\ContactGroupModel;
use Mint\MRM\Database\Repositories\OrderIndexRepository;
use Mint\MRM\Internal\Admin\Segmentation\SegmentFilterService;
use MRM\Common\MrmCommon;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Segment Controller (Free Base)
 *
 * Provides available field types for filtering and evaluates advanced contact filters.
 *
 * @package Mint\MRM\Admin\API\Controllers
 * @since 1.25.0
 */
class SegmentController extends AdminBaseController {

	/**
	 * Get specific segment contacts (preview with filters)
	 *
	 * Uses SegmentFilterService to build WHERE clause and retrieve contacts.
	 *
	 * @param WP_REST_Request $request WP_REST_Request.
	 * @return WP_REST_Response|array
	 * @since 1.25.0
	 */
	public function get_preview_contacts( WP_REST_Request $request ) {
		$params          = MrmCommon::get_api_params_values( $request );
		$segment_filters = isset( $params['filters'] ) ? $params['filters'] : array();

		$page       = isset( $params['page'] ) ? $params['page'] : 1;
		$per_page   = isset( $params['per-page'] ) ? $params['per-page'] : 10;
		$count_only = isset( $params['count-only'] ) ? $params['count-only'] : false;
		$order_by   = isset( $params['order-by'] ) ? strtolower( $params['order-by'] ) : 'email';
		$order_type = isset( $params['order-type'] ) ? strtolower( $params['order-type'] ) : 'ASC';

		$filter_service = new SegmentFilterService();

		// A Segment row with no pick, too many picks, a loop or a chain too deep is refused, as on save.
		$segment_rows = is_array( $segment_filters ) ? $filter_service->segmentRowsProblem( $segment_filters ) : null;
		if ( null !== $segment_rows ) {
			return $this->get_error_response( $segment_rows->get_error_message(), 422 );
		}

		// A grouped builder sends how its rows are grouped; without it the rows are joined left to right, as before.
		$where_query    = $segment_filters ? $filter_service->whereForDefinition( (array) $segment_filters, SegmentFilterService::cleanLogic( isset( $params['logic'] ) ? $params['logic'] : null ) ) : false;

		if ( ! $where_query || SegmentFilterService::MATCH_NOBODY === $where_query ) {
			// A row for a plugin that is off or cannot be read matches nobody, and the answer says which plugin (spec 0019).
			$unreadable = $filter_service->unreadablePlugins();
			if ( $unreadable ) {
				/* translators: %s: plugin names. */
				$reason = new \WP_Error( 'mint_segment_unreadable', sprintf( __( 'No contacts matched. %s could not be read, so its conditions match nobody.', 'mrm' ), implode( ', ', $unreadable ) ), array( 'unreadable_plugins' => $unreadable ) );

				return $this->get_error_response( '', 201, $reason );
			}

			return $this->get_error_response( __( 'No contacts matched.', 'mrm' ), 201 );
		}

		// Contacts list "Export" on an advanced filter needs every matching ID, not a page.
		if ( ! empty( $params['ids-only'] ) ) {
			$ids = $filter_service->getContactIds( $where_query );

			if ( is_wp_error( $ids ) ) {
				return $this->get_error_response( $ids->get_error_message(), 500 );
			}

			return $this->get_success_response( __( 'Successfully fetched segment contacts!', 'mrm' ), 200, array( 'ids' => $ids ) );
		}

		$query_params = array(
			'page'       => $page,
			'per_page'   => $per_page,
			'order_by'   => $order_by,
			'order_type' => $order_type,
			'count_only' => $count_only,
		);

		$segment_contacts = $filter_service->getContacts( $where_query, $query_params );

		if ( is_wp_error( $segment_contacts ) ) {
			return $this->get_error_response( $segment_contacts->get_error_message(), 500 );
		}

		// A count with its per status split, so a list row can show all contacts and subscribed contacts.
		if ( $count_only && ! empty( $params['with-status-count'] ) ) {
			$count_status = $filter_service->getStatusCounts( $where_query );

			if ( is_wp_error( $count_status ) ) {
				return $this->get_error_response( $count_status->get_error_message(), 500 );
			}

			$segment_contacts = array(
				'total_count'  => (int) $segment_contacts,
				'count_status' => $count_status,
			);
		}

		if ( ! $count_only && is_array( $segment_contacts ) && ! empty( $segment_contacts['data'] ) ) {
			foreach ( $segment_contacts['data'] as $key => $contact ) {
				$contact_id                       = isset( $contact['id'] ) ? $contact['id'] : 0;
				$meta_fields                      = ContactModel::get_meta( $contact_id );
				$contact                          = array_merge( $contact, $meta_fields );
				$contact                          = ContactGroupModel::get_tags_to_contact( $contact );
				$contact                          = ContactGroupModel::get_lists_to_contact( $contact );
				$segment_contacts['data'][ $key ] = $contact;
			}
		}

		// Contacts list status cards reflect the advanced filter result, not the whole list.
		if ( ! $count_only && is_array( $segment_contacts ) && ! empty( $params['with-status-count'] ) ) {
			$count_status = $filter_service->getStatusCounts( $where_query );

			if ( is_wp_error( $count_status ) ) {
				return $this->get_error_response( $count_status->get_error_message(), 500 );
			}

			$segment_contacts['count_status'] = $count_status;
		}

		if ( ! empty( $segment_contacts ) ) {
			return $this->get_success_response( __( 'Successfully fetched segment contacts!', 'mrm' ), 200, $segment_contacts );
		}

		return $this->get_error_response( __( 'No contacts matched.', 'mrm' ), 201 );
	}

	/**
	 * Retrieve a list of available field types, including default, primary, custom, and engagement fields.
	 *
	 * @return WP_REST_Response
	 * @since 1.25.0
	 */
	public function retrieve_available_field_types() {
		$field_types = $this->get_default_field_types();
		$field_types = $this->add_primary_fields( $field_types );
		$field_types = $this->add_custom_fields( $field_types );
		$field_types = $this->add_email_engagement_fields( $field_types );

		// Another saved segment as a row, only with a Pro that runs it through this engine.
		if ( SegmentFilterService::segmentRowAvailable() ) {
			$field_types['Segments'] = array(
				array(
					'label' => __( 'Segment', 'mrm' ),
					'type'  => 'segment',
					'value' => 'segments',
				),
			);
		}

		/**
		 * Filter available segment field types.
		 * Allows Pro and integrations to append additional field categories (e.g. WooCommerce).
		 *
		 * @param array $field_types Field types array.
		 * @since 1.25.0
		 */
		$field_types = apply_filters( 'mrm_available_segment_field_types', $field_types );

		// The one operator list: the builder draws each field's operator dropdown from it.
		$field_types = SegmentFilterService::withOperators( (array) $field_types );

		$response['status']  = 'success';
		$response['message'] = __( 'Field types have been retrieved successfully.', 'mrm' );
		$response['data']    = $field_types;

		return new WP_REST_Response( $response );
	}

	/**
	 * The payment or shipping methods a purchase row can pick: every one WooCommerce knows, plus any
	 * id found on indexed orders (a removed gateway that still has orders), by title when known.
	 *
	 * @param WP_REST_Request $request The request, with `kind` set to `payment` or `shipping`.
	 * @return WP_REST_Response
	 * @since 1.33.0
	 */
	public function get_purchase_methods( WP_REST_Request $request ) {
		$kind    = 'shipping' === $request->get_param( 'kind' ) ? 'shipping' : 'payment';
		$methods = array();

		if ( function_exists( 'WC' ) ) {
			$known = 'shipping' === $kind ? WC()->shipping()->get_shipping_methods() : WC()->payment_gateways()->payment_gateways();
			foreach ( (array) $known as $id => $method ) {
				$title          = is_object( $method ) && method_exists( $method, 'get_method_title' ) ? $method->get_method_title() : '';
				$methods[ $id ] = '' !== (string) $title ? wp_strip_all_tags( (string) $title ) : (string) $id;
			}
		}

		foreach ( OrderIndexRepository::methods_seen( $kind ) as $id ) {
			if ( ! isset( $methods[ $id ] ) ) {
				$methods[ $id ] = $id;
			}
		}

		// Two methods can share a title (WooCommerce has two "Local pickup"), so those name their id too.
		$titles  = array_count_values( array_map( 'strval', $methods ) );
		$options = array();
		foreach ( $methods as $id => $label ) {
			$options[] = array(
				'value' => (string) $id,
				'label' => $titles[ (string) $label ] > 1 ? "{$label} ({$id})" : $label,
			);
		}

		return new WP_REST_Response(
			array(
				'status' => 'success',
				'data'   => $options,
			)
		);
	}

	/**
	 * Products a purchase row can pick: parent products of any stock status, 20 a page, each marked
	 * when it has variations to open.
	 *
	 * @param WP_REST_Request $request `search` and `page`.
	 * @return WP_REST_Response
	 * @since 1.33.0
	 */
	public function get_purchase_products( WP_REST_Request $request ) {
		$search = trim( (string) $request->get_param( 'search' ) );
		$page   = max( 1, (int) $request->get_param( 'page' ) );
		$items  = array();
		$ids    = array();

		if ( class_exists( '\WC_Data_Store' ) && '' !== $search ) {
			// shortcut: the first 200 matches are paged in PHP; a store with more matches for one word should narrow the search.
			$ids = \WC_Data_Store::load( 'product' )->search_products( $search, '', false, true, 200 );
		}

		$ids = array_values( array_filter( array_map( 'absint', (array) $ids ) ) );
		foreach ( array_slice( $ids, ( $page - 1 ) * 20, 20 ) as $id ) {
			$product = wc_get_product( $id );
			if ( ! $product || 'trash' === $product->get_status() ) {
				continue;
			}
			$items[] = array(
				'value'    => $product->get_id(),
				'label'    => wp_strip_all_tags( rawurldecode( $product->get_name() ) ),
				'variable' => $product->is_type( 'variable' ) || $product->is_type( 'variable-subscription' ),
			);
		}

		return $this->options_response( $items, count( $ids ) > $page * 20 );
	}

	/**
	 * The variations of one variable product, of any stock status, 20 a page, with their own search.
	 *
	 * @param WP_REST_Request $request `product_id`, `search` and `page`.
	 * @return WP_REST_Response|\WP_Error 404 when the product is not a variable product.
	 * @since 1.33.0
	 */
	public function get_purchase_variations( WP_REST_Request $request ) {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( absint( $request->get_param( 'product_id' ) ) ) : false;
		if ( ! $product || ! ( $product->is_type( 'variable' ) || $product->is_type( 'variable-subscription' ) ) ) {
			return new \WP_Error( 'mint_not_a_variable_product', __( 'This product has no variations.', 'mrm' ), array( 'status' => 404 ) );
		}

		// Page in the database: only the 20 shown are loaded, whatever the product's number of variations.
		$page  = max( 1, (int) $request->get_param( 'page' ) );
		$query = new \WP_Query(
			array(
				'post_type'      => 'product_variation',
				'post_parent'    => $product->get_id(),
				'post_status'    => array( 'publish', 'private' ),
				's'              => trim( (string) $request->get_param( 'search' ) ),
				'orderby'        => array(
					'menu_order' => 'ASC',
					'ID'         => 'ASC',
				),
				'fields'         => 'ids',
				'posts_per_page' => 20,
				'paged'          => $page,
			)
		);

		$items = array();
		foreach ( $query->posts as $id ) {
			$variation = wc_get_product( $id );
			if ( $variation ) {
				$items[] = array(
					'value' => $variation->get_id(),
					'label' => wp_strip_all_tags( rawurldecode( $variation->get_name() ) ),
				);
			}
		}

		return $this->options_response( $items, $query->found_posts > $page * 20 );
	}

	/**
	 * Countries, or the states of one country, for the place rows.
	 *
	 * @param WP_REST_Request $request Optional `country` code.
	 * @return WP_REST_Response|\WP_Error
	 * @since 1.33.0
	 */
	public function get_purchase_places( WP_REST_Request $request ) {
		$country   = strtoupper( trim( (string) $request->get_param( 'country' ) ) );
		$countries = function_exists( 'WC' ) && WC()->countries ? (array) WC()->countries->get_countries() : array();

		if ( '' !== $country && ! isset( $countries[ $country ] ) ) {
			return new \WP_Error( 'mint_unknown_country', __( 'This country is not known.', 'mrm' ), array( 'status' => 422 ) );
		}

		$items = array();
		// A country with no state list gives false, which a bare cast would turn into one blank state.
		foreach ( '' === $country ? $countries : array_filter( (array) WC()->countries->get_states( $country ) ) as $code => $name ) {
			$items[] = array(
				'value' => (string) $code,
				'label' => html_entity_decode( wp_strip_all_tags( (string) $name ), ENT_QUOTES, 'UTF-8' ),
			);
		}

		return $this->options_response( $items, false );
	}

	/**
	 * Values of the global attributes (`pa_*`), 20 a page, as "Attribute: Value".
	 *
	 * @param WP_REST_Request $request `search` and `page`.
	 * @return WP_REST_Response
	 * @since 1.33.0
	 */
	public function get_purchase_attributes( WP_REST_Request $request ) {
		$taxonomies = function_exists( 'wc_get_attribute_taxonomy_names' ) ? wc_get_attribute_taxonomy_names() : array();
		$page       = max( 1, (int) $request->get_param( 'page' ) );
		$items      = array();

		if ( $taxonomies ) {
			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomies,
					'hide_empty' => false,
					'search'     => trim( (string) $request->get_param( 'search' ) ),
					'orderby'    => 'name',
					'number'     => 21,
					'offset'     => ( $page - 1 ) * 20,
				)
			);
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				$items[] = array(
					'value' => (int) $term->term_taxonomy_id,
					'label' => self::attribute_label( $term ),
				);
			}
		}

		return $this->options_response( array_slice( $items, 0, 20 ), count( $items ) > 20 );
	}

	/**
	 * "Colour: Red" for a term of a global attribute.
	 *
	 * @param \WP_Term $term The term.
	 * @return string
	 * @since 1.33.0
	 */
	private static function attribute_label( $term ) {
		$name = function_exists( 'wc_attribute_label' ) ? wc_attribute_label( $term->taxonomy ) : $term->taxonomy;

		return wp_strip_all_tags( $name . ': ' . $term->name );
	}

	/**
	 * Labels of the values a saved purchase row picked, with the ones that no longer exist marked
	 * `deleted`, so the builder can show them as a red chip.
	 *
	 * @param WP_REST_Request $request `field` and `ids`.
	 * @return WP_REST_Response
	 * @since 1.33.0
	 */
	public function get_purchase_labels( WP_REST_Request $request ) {
		$field = (string) $request->get_param( 'field' );
		$items = array();

		foreach ( array_slice( (array) $request->get_param( 'ids' ), 0, 50 ) as $raw ) {
			if ( ! is_scalar( $raw ) ) {
				continue;
			}
			$label = '';
			if ( 'used_coupons' === $field ) {
				$code  = trim( (string) $raw );
				$label = function_exists( 'wc_get_coupon_id_by_code' ) && wc_get_coupon_id_by_code( $code ) ? $code : '';
				$value = $code;
			} elseif ( in_array( $field, array( 'purchased_categories', 'purchased_tags' ), true ) ) {
				$value = absint( $raw );
				$term  = get_term( $value, 'purchased_categories' === $field ? 'product_cat' : 'product_tag' );
				$label = $term && ! is_wp_error( $term ) ? $term->name : '';
			} elseif ( 'purchased_attributes' === $field ) {
				$value = absint( $raw );
				$term  = get_term_by( 'term_taxonomy_id', $value );
				$label = $term && 0 === strpos( $term->taxonomy, 'pa_' ) ? self::attribute_label( $term ) : '';
			} else {
				$value   = absint( $raw );
				$product = function_exists( 'wc_get_product' ) ? wc_get_product( $value ) : false;
				$label   = $product && 'trash' !== $product->get_status() ? wp_strip_all_tags( rawurldecode( $product->get_name() ) ) : '';
			}

			$items[] = array(
				'value'   => $value,
				'label'   => '' !== $label ? $label : (string) $value,
				'deleted' => '' === $label,
			);
		}

		return $this->options_response( $items, false );
	}

	/**
	 * The answer of the purchase option routes.
	 *
	 * @param array $items List of options.
	 * @param bool  $has_more Whether another page follows.
	 * @return WP_REST_Response
	 * @since 1.33.0
	 */
	private function options_response( array $items, $has_more ) {
		return new WP_REST_Response(
			array(
				'status'   => 'success',
				'data'     => $items,
				'has_more' => (bool) $has_more,
			)
		);
	}

	/**
	 * Get default static field types.
	 *
	 * @return array
	 * @since 1.25.0
	 */
	public function get_default_field_types() {
		return array(
			'Contact Segment' => Constants::$static_primary_field_types,
		);
	}

	/**
	 * Add primary fields to field types array.
	 *
	 * @param array $field_types Field types array.
	 * @return array
	 * @since 1.25.0
	 */
	public function add_primary_fields( $field_types ) {
		$fields = get_option( 'mint_contact_primary_fields', Constants::$primary_contact_fields );
		$fields = array_merge( ...array_values( $fields ) );

		$primary_fields = array();
		foreach ( $fields as $item ) {
			$slug  = isset( $item['slug'] ) ? $item['slug'] : '';
			$label = isset( $item['meta']['label'] ) ? $item['meta']['label'] : '';
			$type  = isset( $item['segment'] ) ? $item['segment'] : 'address';

			foreach ( Constants::$segment_primary_field_slugs as $group => $slugs ) {
				if ( in_array( $slug, $slugs, true ) ) {
					$primary_fields[ $group ][] = array(
						'label' => $label,
						'type'  => $type,
						'value' => $slug,
					);
					break;
				}
			}
		}

		return array_merge( $primary_fields, $field_types );
	}

	/**
	 * Add custom fields to field types array.
	 *
	 * @param array $field_types Field types array.
	 * @return array
	 * @since 1.25.0
	 */
	public function add_custom_fields( $field_types ) {
		$customer_fields = CustomFieldModel::get_custom_fields_to_segment();

		if ( empty( $customer_fields ) ) {
			return $field_types;
		}

		$customer_fields = array_map(
			function ( $customer_field ) {
				$meta                      = maybe_unserialize( $customer_field['meta'] );
				$customer_field['label']   = isset( $meta['label'] ) ? $meta['label'] : '';
				$customer_field['options'] = isset( $meta['options'] ) ? $meta['options'] : '';
				unset( $customer_field['meta'] );
				return $customer_field;
			},
			$customer_fields
		);

		$field_types['Custom'] = $customer_fields;

		return $field_types;
	}

	/**
	 * Add email engagement fields to field types array.
	 *
	 * @param array $field_types Field types array.
	 * @return array
	 * @since 1.25.0
	 */
	public function add_email_engagement_fields( array $field_types ): array {
		return array_merge(
			$field_types,
			array(
				'Email Engagement' => array(
					array(
						'label' => __( 'Opened Email', 'mrm' ),
						'type'  => 'email_engagement',
						'value' => 'opened_email',
					),
					array(
						'label' => __( 'Clicked Link', 'mrm' ),
						'type'  => 'email_engagement',
						'value' => 'clicked_link',
					),
					array(
						'label' => __( 'Email Was Sent', 'mrm' ),
						'type'  => 'email_engagement',
						'value' => 'email_was_sent',
					),
					array(
						'label' => __( 'Total Opens Count', 'mrm' ),
						'type'  => 'email_engagement',
						'value' => 'total_opens_count',
					),
					array(
						'label' => __( 'Total Clicks Count', 'mrm' ),
						'type'  => 'email_engagement',
						'value' => 'total_clicks_count',
					),
					array(
						'label' => __( 'Emails Received', 'mrm' ),
						'type'  => 'email_engagement',
						'value' => 'emails_received_count',
					),
					array(
						'label' => __( 'Email Bounced', 'mrm' ),
						'type'  => 'email_engagement',
						'value' => 'email_bounced',
					),
				),
			)
		);
	}
}
