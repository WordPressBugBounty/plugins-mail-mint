<?php
/**
 * Core meta tools, always sent to the copilot:
 *   getwpf/get-site-context, find-person, get-person-summary,
 *   list-toolsets, load-toolset, search-tools.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Abilities;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Agent\Session;
use GetWPF\AICore\Commerce\Woo;
use GetWPF\AICore\People\People;
use GetWPF\AICore\People\Providers;
use GetWPF\AICore\Policy\Gate;
use GetWPF\AICore\Policy\Policy;
use GetWPF\AICore\Toolsets\Registry;

/**
 * Meta tool handlers.
 */
final class MetaTools {

	/**
	 * Third-party plugins worth naming, by detection callback.
	 */
	const INTEGRATIONS = array(
		'woocommerce'               => 'WooCommerce',
		'woocommerce-subscriptions' => 'WC_Subscriptions',
		'easy-digital-downloads'    => 'Easy_Digital_Downloads',
		'learndash'                 => 'SFWD_LMS',
		'tutor'                     => 'TUTOR\\Tutor',
		'lifterlms'                 => 'LifterLMS',
		'memberpress'               => 'MeprCtrlFactory',
		'creatorlms'                => 'CreatorLms',
	);

	/**
	 * Permission for the toolset and context tools: assistant access.
	 *
	 * @return bool
	 */
	public static function canUse(): bool {
		return \GetWPF\AICore\Security\Access::canUse();
	}

	/**
	 * Permission for the people tools: some way to read people.
	 *
	 * @return bool|\WP_Error
	 */
	public static function canFindPeople() {
		$allowed = current_user_can( 'list_users' ) || current_user_can( 'edit_shop_orders' ) || current_user_can( 'manage_woocommerce' );
		/**
		 * Whether the current user may look people up (plugins add their own
		 * capability, e.g. Mail Mint's contact access).
		 *
		 * @param bool $allowed Allowed so far.
		 */
		if ( apply_filters( 'getwpf_ai/can_find_people', $allowed ) ) {
			return true;
		}
		return new \WP_Error( 'getwpf_ai_forbidden', __( 'Sorry, you are not allowed to look up people.', 'getwpf-ai' ), array( 'status' => 403 ) );
	}

	/**
	 * Site, store and toolset overview.
	 *
	 * @return array
	 */
	public static function siteContext(): array {
		$integrations = array();
		foreach ( self::INTEGRATIONS as $slug => $class ) {
			if ( class_exists( $class ) ) {
				$integrations[] = $slug;
			}
		}
		$context = array(
			'site'         => array(
				'name'     => get_bloginfo( 'name' ),
				'url'      => home_url(),
				'timezone' => wp_timezone_string(),
				'now'      => current_time( 'c' ),
			),
			'integrations' => $integrations,
		);
		if ( Woo::active() ) {
			$context['store'] = array( 'currency' => get_woocommerce_currency() );
			if ( true === Woo::canRead() && function_exists( 'wc_orders_count' ) ) {
				$orders = 0;
				foreach ( array_keys( wc_get_order_statuses() ) as $status ) {
					$orders += (int) wc_orders_count( str_replace( 'wc-', '', $status ) );
				}
				$context['store']['orders'] = $orders;
			}
		}
		$context['toolsets'] = self::toolsets();

		/**
		 * Add a block to the site context (e.g. Mail Mint contact counts).
		 *
		 * @param array $context Context.
		 */
		return (array) apply_filters( 'getwpf_ai/site_context', $context );
	}

	/**
	 * Find people.
	 *
	 * @param array $input query, limit.
	 * @return array
	 */
	public static function findPerson( array $input ): array {
		$candidates = People::find( (string) ( isset( $input['query'] ) ? $input['query'] : '' ), (int) ( isset( $input['limit'] ) ? $input['limit'] : People::MAX_CANDIDATES ) );
		$count      = count( $candidates );
		return array(
			'candidates' => $candidates,
			'ambiguous'  => $count > 1,
			'hint'       => 0 === $count
				? 'No one matches. Ask for an email address.'
				: ( $count > 1 ? 'More than one person matches: ask the user which one. Never pick for them.' : 'One match: use its email, user_id or contact_id as `person` in other tools.' ),
		);
	}

	/**
	 * Everything the site knows about one person, summarised.
	 *
	 * @param array $input person.
	 * @return array|\WP_Error
	 */
	public static function personSummary( array $input ) {
		$identity = People::resolve( isset( $input['person'] ) ? $input['person'] : array() );
		if ( is_wp_error( $identity ) ) {
			return $identity;
		}
		return array(
			'person'  => $identity,
			'sources' => Providers::instance()->summarize( $identity ),
		);
	}

	/**
	 * Toolsets the user may use.
	 *
	 * @return array
	 */
	public static function listToolsets(): array {
		return array(
			'toolsets' => self::toolsets(),
			'hint'     => 'Call getwpf/load-toolset with the ids you need; their tools arrive on your next step.',
		);
	}

	/**
	 * Load toolsets into the current conversation.
	 *
	 * @param array $input toolsets[].
	 * @return array|\WP_Error
	 */
	public static function loadToolset( array $input ) {
		$available = array();
		foreach ( self::toolsets() as $row ) {
			$available[ $row['id'] ] = $row;
		}
		$wanted  = array_values( array_unique( array_map( 'strval', (array) ( isset( $input['toolsets'] ) ? $input['toolsets'] : array() ) ) ) );
		$unknown = array_values( array_diff( $wanted, array_keys( $available ) ) );
		$wanted  = array_values( array_intersect( $wanted, array_keys( $available ) ) );
		if ( empty( $wanted ) ) {
			return new \WP_Error( 'unknown_toolset', 'No such toolset. Available: ' . implode( ', ', array_keys( $available ) ) );
		}
		$loaded = Session::loadToolsets( $wanted );
		$tools  = array();
		foreach ( $wanted as $id ) {
			$tools = array_merge( $tools, Registry::instance()->get( $id )['abilities'] );
		}
		return array(
			'loaded'  => $loaded ? $loaded : $wanted,
			'tools'   => $tools,
			'unknown' => $unknown,
			'note'    => 'These tools are available from your next step.',
		);
	}

	/**
	 * Keyword search over the tools the user may call.
	 *
	 * @param array $input query, limit.
	 * @return array
	 */
	public static function searchTools( array $input ): array {
		$words = array_filter( preg_split( '/[^a-z0-9]+/', strtolower( (string) ( isset( $input['query'] ) ? $input['query'] : '' ) ) ) );
		$limit = max( 1, min( 20, (int) ( isset( $input['limit'] ) ? $input['limit'] : 8 ) ) );
		$hits  = array();
		if ( empty( $words ) || ! function_exists( 'wp_get_ability' ) ) {
			return array( 'tools' => array() );
		}
		$registry = Registry::instance();
		foreach ( $registry->all() as $id => $toolset ) {
			foreach ( $toolset['abilities'] as $name ) {
				$ability = wp_get_ability( $name );
				if ( ! $ability || ! self::allowed( $ability ) ) {
					continue;
				}
				$haystack_name = strtolower( $name );
				$haystack      = strtolower( $ability->get_label() . ' ' . $ability->get_description() . ' ' . $toolset['summary'] );
				$score         = 0;
				foreach ( $words as $word ) {
					$score += ( false !== strpos( $haystack_name, $word ) ? 3 : 0 ) + ( false !== strpos( $haystack, $word ) ? 1 : 0 );
				}
				if ( $score > 0 ) {
					$description = (string) $ability->get_description();
					$dot         = strpos( $description, '. ' );
					$hits[]      = array(
						'name'        => $name,
						'toolset'     => $id,
						'description' => false === $dot ? $description : substr( $description, 0, $dot + 1 ),
						'score'       => $score,
					);
				}
			}
		}
		usort(
			$hits,
			static function ( $a, $b ) {
				return array( $b['score'], $a['name'] ) <=> array( $a['score'], $b['name'] );
			}
		);
		$hits = array_slice( $hits, 0, $limit );
		foreach ( $hits as &$hit ) {
			unset( $hit['score'] );
		}
		return array(
			'tools' => $hits,
			'hint'  => 'Load a tool\'s toolset with getwpf/load-toolset to use it.',
		);
	}

	/**
	 * Toolsets with at least one tool the user may call (not Off), with
	 * whether the current conversation loaded them.
	 *
	 * @return array
	 */
	public static function toolsets(): array {
		$loaded = Session::loadedToolsets();
		$rows   = array();
		foreach ( Registry::instance()->all() as $id => $toolset ) {
			$usable = 0;
			foreach ( $toolset['abilities'] as $name ) {
				$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( $name ) : null;
				if ( $ability && self::allowed( $ability ) ) {
					++$usable;
				}
			}
			if ( 0 === $usable ) {
				continue;
			}
			$rows[] = array(
				'id'      => $id,
				'label'   => $toolset['label'],
				'summary' => $toolset['summary'],
				'tools'   => $usable,
				'loaded'  => in_array( $id, $loaded, true ) || $toolset['always'],
			);
		}
		return $rows;
	}

	/**
	 * Whether the copilot may call an ability for this user (policy not Off).
	 *
	 * @param object $ability Ability.
	 * @return bool
	 */
	private static function allowed( $ability ): bool {
		return Gate::withClient(
			Policy::CLIENT_COPILOT,
			static function () use ( $ability ) {
				return true === $ability->check_permissions( array() );
			}
		);
	}
}
