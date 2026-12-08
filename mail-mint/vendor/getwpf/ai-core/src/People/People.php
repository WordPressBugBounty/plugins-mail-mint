<?php
/**
 * Who is "a person": one identity across WordPress users, Mail Mint
 * contacts and WooCommerce customers.
 *
 * Identity: { email, emails[], user_id, contact_id, name }.
 * Plugins fill in what they know through filters:
 *   getwpf_ai/person_identity    ( array $identity ): complete an identity
 *                                 (Mail Mint maps contact_id <-> email).
 *   getwpf_ai/person_candidates  ( array $candidates, string $query, int $limit ):
 *                                 add matches (Mail Mint searches contacts).
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\People;

defined( 'ABSPATH' ) || exit;

/**
 * Identity resolution and person search.
 */
final class People {

	/**
	 * Most candidates find() returns.
	 */
	const MAX_CANDIDATES = 5;

	/**
	 * Resolve a person reference to one identity.
	 *
	 * @param mixed $person { email?, user_id?, contact_id?, order_id? } or an email string.
	 * @return array|\WP_Error Identity.
	 */
	public static function resolve( $person ) {
		if ( is_string( $person ) ) {
			$person = array( 'email' => $person );
		}
		$person   = is_array( $person ) ? $person : array();
		$identity = array(
			'email'      => sanitize_email( isset( $person['email'] ) ? (string) $person['email'] : '' ),
			'user_id'    => (int) ( isset( $person['user_id'] ) ? $person['user_id'] : 0 ),
			'contact_id' => (int) ( isset( $person['contact_id'] ) ? $person['contact_id'] : 0 ),
			'name'       => '',
		);
		$order_id = (int) ( isset( $person['order_id'] ) ? $person['order_id'] : 0 );

		if ( ! $identity['email'] && ! $identity['user_id'] && ! $identity['contact_id'] && ! $order_id ) {
			return new \WP_Error( 'missing_param', 'person needs one of: email, user_id, contact_id, order_id.' );
		}

		if ( $order_id && ! $identity['email'] && function_exists( 'wc_get_order' ) ) {
			$order = wc_get_order( $order_id );
			if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
				return new \WP_Error( 'not_found', sprintf( 'Order %d not found.', $order_id ) );
			}
			$identity['email']   = sanitize_email( $order->get_billing_email() );
			$identity['user_id'] = $identity['user_id'] ? $identity['user_id'] : (int) $order->get_customer_id();
			$identity['name']    = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		}

		if ( $identity['user_id'] ) {
			$user = get_userdata( $identity['user_id'] );
			if ( ! $user ) {
				return new \WP_Error( 'not_found', sprintf( 'WordPress user %d not found.', $identity['user_id'] ) );
			}
			$identity['email'] = $identity['email'] ? $identity['email'] : $user->user_email;
			$identity['name']  = $identity['name'] ? $identity['name'] : $user->display_name;
		}

		/**
		 * Complete an identity (e.g. contact_id <-> email).
		 *
		 * @param array $identity Identity so far. Return a WP_Error for an unknown reference.
		 */
		$filtered = apply_filters( 'getwpf_ai/person_identity', $identity );
		if ( is_wp_error( $filtered ) ) {
			return $filtered;
		}
		$identity = is_array( $filtered ) ? array_merge( $identity, $filtered ) : $identity;

		if ( $identity['email'] && ! $identity['user_id'] ) {
			$user = get_user_by( 'email', $identity['email'] );
			if ( $user ) {
				$identity['user_id'] = (int) $user->ID;
				$identity['name']    = $identity['name'] ? $identity['name'] : $user->display_name;
			}
		}
		if ( ! $identity['email'] && ! $identity['user_id'] ) {
			return new \WP_Error( 'not_found', 'No person matches that reference.' );
		}

		$identity['emails'] = array_values( array_unique( array_filter( array( strtolower( $identity['email'] ) ) ) ) );
		return array(
			'email'      => $identity['email'],
			'emails'     => $identity['emails'],
			'user_id'    => $identity['user_id'] ? (int) $identity['user_id'] : null,
			'contact_id' => $identity['contact_id'] ? (int) $identity['contact_id'] : null,
			'name'       => (string) $identity['name'],
		);
	}

	/**
	 * Find people matching free text: an email, a name, a user id or "#<order id>".
	 *
	 * @param string $query Search text.
	 * @param int    $limit Most candidates.
	 * @return array Candidates (identities, plus sources[]).
	 */
	public static function find( string $query, int $limit = self::MAX_CANDIDATES ): array {
		$query = trim( $query );
		$limit = max( 1, min( self::MAX_CANDIDATES, $limit ) );
		if ( '' === $query ) {
			return array();
		}

		$candidates = array();
		$add        = static function ( array $row, string $source ) use ( &$candidates ) {
			$email = strtolower( (string) ( isset( $row['email'] ) ? $row['email'] : '' ) );
			$key   = '' !== $email ? $email : 'user:' . (int) ( isset( $row['user_id'] ) ? $row['user_id'] : 0 );
			if ( ! isset( $candidates[ $key ] ) ) {
				$candidates[ $key ] = array(
					'email'      => $email,
					'user_id'    => null,
					'contact_id' => null,
					'name'       => '',
					'sources'    => array(),
				);
			}
			foreach ( array( 'user_id', 'contact_id' ) as $id ) {
				if ( ! empty( $row[ $id ] ) && empty( $candidates[ $key ][ $id ] ) ) {
					$candidates[ $key ][ $id ] = (int) $row[ $id ];
				}
			}
			if ( ! empty( $row['name'] ) && '' === $candidates[ $key ]['name'] ) {
				$candidates[ $key ]['name'] = (string) $row['name'];
			}
			$candidates[ $key ]['sources'][] = $source;
		};

		// An order number: its customer.
		if ( preg_match( '/^#?(\d+)$/', $query, $m ) && function_exists( 'wc_get_order' ) && current_user_can( 'edit_shop_orders' ) ) {
			$order = wc_get_order( (int) $m[1] );
			if ( $order && is_a( $order, 'WC_Order' ) ) {
				$add(
					array(
						'email'   => $order->get_billing_email(),
						'user_id' => (int) $order->get_customer_id(),
						'name'    => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
					),
					'order'
				);
			}
		}

		// WordPress users.
		if ( current_user_can( 'list_users' ) ) {
			$args = ctype_digit( $query )
				? array( 'include' => array( (int) $query ) )
				: array(
					'search'         => '*' . $query . '*',
					'search_columns' => array( 'user_login', 'user_email', 'user_nicename', 'display_name' ),
				);
			foreach ( get_users( $args + array( 'number' => $limit * 2 ) ) as $user ) {
				$add(
					array(
						'email'   => $user->user_email,
						'user_id' => (int) $user->ID,
						'name'    => $user->display_name,
					),
					'wp-user'
				);
			}
		}

		// WooCommerce customers, guests included (billing name/email).
		if ( ! ctype_digit( ltrim( $query, '#' ) ) && function_exists( 'wc_order_search' ) && current_user_can( 'edit_shop_orders' ) ) {
			$ids = array_slice( (array) wc_order_search( $query ), 0, 50 );
			foreach ( $ids as $order_id ) {
				$order = wc_get_order( $order_id );
				if ( ! $order || ! is_a( $order, 'WC_Order' ) || is_a( $order, 'WC_Order_Refund' ) ) {
					continue;
				}
				$add(
					array(
						'email'   => $order->get_billing_email(),
						'user_id' => (int) $order->get_customer_id(),
						'name'    => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
					),
					'woocommerce'
				);
				if ( count( $candidates ) > $limit * 2 ) {
					break;
				}
			}
		}

		/**
		 * Add candidates from other sources (Mail Mint contacts, ...).
		 *
		 * @param array  $rows  Rows { email, user_id?, contact_id?, name?, source }.
		 * @param string $query Search text.
		 * @param int    $limit Most candidates wanted.
		 */
		$extra = apply_filters( 'getwpf_ai/person_candidates', array(), $query, $limit );
		foreach ( is_array( $extra ) ? $extra : array() as $row ) {
			if ( is_array( $row ) ) {
				$add( $row, isset( $row['source'] ) ? (string) $row['source'] : 'other' );
			}
		}

		// Exact email match wins outright.
		$needle = strtolower( $query );
		if ( isset( $candidates[ $needle ] ) ) {
			$candidates = array( $needle => $candidates[ $needle ] );
		}

		foreach ( $candidates as $key => $row ) {
			$candidates[ $key ]['sources'] = array_values( array_unique( $row['sources'] ) );
		}
		return array_slice( array_values( $candidates ), 0, $limit );
	}
}
