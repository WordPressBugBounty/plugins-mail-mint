<?php
/**
 * Registers ai-core's own abilities (getwpf/*) and toolsets:
 *   getwpf.core      meta tools, always sent
 *   getwpf.commerce  WooCommerce orders, preloaded when WooCommerce is active
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Abilities;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Commerce\Store;
use GetWPF\AICore\Commerce\Woo;
use GetWPF\AICore\Commerce\WooReports;
use GetWPF\AICore\Policy\Gate;
use GetWPF\AICore\Policy\Policy;
use GetWPF\AICore\Privacy\Privacy;
use GetWPF\AICore\Security\Redactor;
use GetWPF\AICore\Toolsets\Registry;

/**
 * getwpf/* abilities.
 */
final class Registrar {

	/**
	 * Ability category.
	 */
	const CATEGORY = 'getwpf';

	/**
	 * Meta tool names.
	 */
	const META_TOOLS = array(
		'getwpf/get-site-context',
		'getwpf/find-person',
		'getwpf/get-person-summary',
		'getwpf/list-toolsets',
		'getwpf/load-toolset',
		'getwpf/search-tools',
	);

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'registerCategory' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'registerAbilities' ) );
		add_filter( 'getwpf_ai/tool_tiers', array( __CLASS__, 'tiers' ) );
		add_action( 'getwpf_ai/register_toolsets', array( __CLASS__, 'registerToolsets' ) );
		Integrations::register();
	}

	/**
	 * Tier of every getwpf/* tool.
	 *
	 * @param mixed $tiers Tiers.
	 * @return array
	 */
	public static function tiers( $tiers ): array {
		$tiers = is_array( $tiers ) ? $tiers : array();
		foreach ( self::definitions( true ) as $name => $definition ) {
			$tiers[ $name ] = $definition['tier'];
		}
		return $tiers;
	}

	/**
	 * Category.
	 *
	 * @return void
	 */
	public static function registerCategory() {
		if ( function_exists( 'wp_register_ability_category' ) ) {
			wp_register_ability_category(
				self::CATEGORY,
				array(
					'label'       => __( 'AI assistant', 'getwpf-ai' ),
					'description' => __( 'Site context, people and store data shared by Mail Mint and WPFunnels.', 'getwpf-ai' ),
				)
			);
		}
	}

	/**
	 * Abilities.
	 *
	 * @return void
	 */
	public static function registerAbilities() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		foreach ( self::definitions() as $name => $definition ) {
			$tier        = $definition['tier'];
			$annotations = array( 'readonly' => Policy::TIER_READ === $tier );
			wp_register_ability(
				$name,
				array(
					'label'               => $definition['label'],
					'description'         => $definition['description'],
					'category'            => self::CATEGORY,
					'input_schema'        => $definition['input_schema'],
					'execute_callback'    => self::wrap( $definition['execute'] ),
					'permission_callback' => Gate::permission( $name, $definition['permission'], $tier ),
					'meta'                => array(
						'annotations' => $annotations,
						'getwpf_tier' => $tier,
					),
				)
			);
		}
	}

	/**
	 * Toolsets.
	 *
	 * @param Registry $registry Registry.
	 * @return void
	 */
	public static function registerToolsets( $registry ) {
		$registry->add(
			'getwpf.core',
			array(
				'label'     => __( 'Assistant basics', 'getwpf-ai' ),
				'owner'     => 'getwpf',
				'summary'   => 'Site context, finding people and their summary, listing/loading/searching toolsets.',
				'abilities' => self::META_TOOLS,
				'always'    => true,
			)
		);
		$registry->add(
			'getwpf.commerce',
			array(
				'label'     => __( 'Store orders', 'getwpf-ai' ),
				'owner'     => 'getwpf',
				'summary'   => 'Store orders (WooCommerce or Easy Digital Downloads) of a person or the store, order details, customer stats, top customers, sales report, product search, top products, refunds, coupons, subscriptions.',
				'abilities' => array_keys( self::commerceDefinitions() ),
				'always'    => true,
				'requires'  => array( Store::class, 'active' ),
			)
		);
	}

	/**
	 * Wrap a handler: strip "[hidden]" placeholders from input, redact
	 * secrets and apply the privacy level to the result.
	 *
	 * @param callable $handler Handler.
	 * @return callable
	 */
	private static function wrap( callable $handler ): callable {
		return static function ( $input = array() ) use ( $handler ) {
			$input = Privacy::stripHidden( is_array( $input ) ? $input : array() );
			unset( $input['confirm'] );
			try {
				$result = call_user_func( $handler, $input );
			} catch ( \Throwable $e ) {
				$result = new \WP_Error( 'tool_exception', $e->getMessage() );
			}
			if ( is_wp_error( $result ) ) {
				return Redactor::error( $result );
			}
			return Privacy::apply( Redactor::redact( $result ) );
		};
	}

	/**
	 * Every definition (commerce only with WooCommerce, unless $all).
	 *
	 * @param bool $all Include tools whose plugin is missing.
	 * @return array name => { label, description, tier, input_schema, execute, permission }
	 */
	public static function definitions( bool $all = false ): array {
		$person = self::personSchema();
		$meta   = array(
			'getwpf/get-site-context'   => array(
				'label'        => 'Get Site Context',
				'description'  => 'Site name, timezone and current time, active integrations (WooCommerce, LMS, memberships...), store currency and order count, and the toolsets available to you. Call it first when you need to know what the site has.',
				'tier'         => Policy::TIER_READ,
				'input_schema' => self::object( array() ),
				'execute'      => array( MetaTools::class, 'siteContext' ),
				'permission'   => array( MetaTools::class, 'canUse' ),
			),
			'getwpf/find-person'        => array(
				'label'        => 'Find Person',
				'description'  => 'Find a person by email, name, WordPress user id or order number ("#123"). Returns up to 5 candidates with email, user_id and contact_id. If more than one matches, ask the user which one; never pick.',
				'tier'         => Policy::TIER_READ,
				'input_schema' => self::object(
					array(
						'query' => array(
							'type'        => 'string',
							'description' => 'Email, name, user id or #order.',
						),
						'limit' => array( 'type' => 'integer' ),
					),
					array( 'query' )
				),
				'execute'      => array( MetaTools::class, 'findPerson' ),
				'permission'   => array( MetaTools::class, 'canFindPeople' ),
			),
			'getwpf/get-person-summary' => array(
				'label'        => 'Get Person Summary',
				'description'  => 'One-call summary of a person from every source on the site: WordPress account, store orders and lifetime value, CRM tags/lists and engagement, funnels. Use detail tools for more.',
				'tier'         => Policy::TIER_READ,
				'input_schema' => self::object( array( 'person' => $person ), array( 'person' ) ),
				'execute'      => array( MetaTools::class, 'personSummary' ),
				'permission'   => array( MetaTools::class, 'canFindPeople' ),
			),
			'getwpf/list-toolsets'      => array(
				'label'        => 'List Toolsets',
				'description'  => 'Toolsets (groups of tools) you can load, with a one-line summary and whether they are loaded.',
				'tier'         => Policy::TIER_READ,
				'input_schema' => self::object( array() ),
				'execute'      => array( MetaTools::class, 'listToolsets' ),
				'permission'   => array( MetaTools::class, 'canUse' ),
			),
			'getwpf/load-toolset'       => array(
				'label'        => 'Load Toolset',
				'description'  => 'Load toolsets into this conversation; their tools are available from your next step.',
				'tier'         => Policy::TIER_READ,
				'input_schema' => self::object(
					array(
						'toolsets' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
					),
					array( 'toolsets' )
				),
				'execute'      => array( MetaTools::class, 'loadToolset' ),
				'permission'   => array( MetaTools::class, 'canUse' ),
			),
			'getwpf/search-tools'       => array(
				'label'        => 'Search Tools',
				'description'  => 'Keyword search over every tool you may use; returns tool names and their toolset.',
				'tier'         => Policy::TIER_READ,
				'input_schema' => self::object(
					array(
						'query' => array( 'type' => 'string' ),
						'limit' => array( 'type' => 'integer' ),
					),
					array( 'query' )
				),
				'execute'      => array( MetaTools::class, 'searchTools' ),
				'permission'   => array( MetaTools::class, 'canUse' ),
			),
		);
		$meta  += \GetWPF\AICore\Mcp\Approvals::definitions( $all );
		return ( $all || Store::active() ) ? $meta + self::commerceDefinitions() + Integrations::definitions( $all ) : $meta + Integrations::definitions( $all );
	}

	/**
	 * Commerce tool definitions.
	 *
	 * @return array
	 */
	private static function commerceDefinitions(): array {
		$person = self::personSchema();
		$range  = array(
			'date_from' => array(
				'type'        => 'string',
				'description' => 'YYYY-MM-DD, inclusive.',
			),
			'date_to'   => array(
				'type'        => 'string',
				'description' => 'YYYY-MM-DD, inclusive.',
			),
		);
		$paging = array(
			'page'     => array( 'type' => 'integer' ),
			'per_page' => array(
				'type'        => 'integer',
				'description' => 'Default 10, max 50.',
			),
		);
		$read   = array( Store::class, 'canRead' );
		$source = array(
			'source' => array(
				'type'        => 'string',
				'enum'        => array( 'woocommerce', 'edd' ),
				'description' => 'Store to read. Default WooCommerce when active, else Easy Digital Downloads.',
			),
		);
		$tools  = array(
			'getwpf/list-orders'        => array(
				'label'        => 'List Orders',
				'description'  => 'WooCommerce orders, newest first, of one person or the whole store. Filters: status, dates, product, funnel, minimum total. Returns id, date, status, total, item count and funnel attribution; pass fields[] to get fewer columns. For a person\'s totals (lifetime value, AOV) call getwpf/get-customer-stats instead of adding up orders.',
				'input_schema' => self::object(
					array(
						'person'     => $person,
						'status'     => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'description' => 'e.g. ["completed","processing"]. Default all.',
						),
						'product_id' => array( 'type' => 'integer' ),
						'funnel_id'  => array( 'type' => 'integer' ),
						'min_total'  => array( 'type' => 'number' ),
						'fields'     => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'description' => 'Subset of: ' . implode( ', ', Woo::ORDER_FIELDS ) . '.',
						),
					) + $range + $paging + $source
				),
				'execute'      => static function ( $input ) {
					return Store::call( 'listOrders', $input );
				},
			),
			'getwpf/get-order'          => array(
				'label'        => 'Get Order',
				'description'  => 'One order in detail: items, totals, coupons, refunds, payment method, customer name/email, funnel and step, private admin notes. Phone, address and IP are hidden.',
				'input_schema' => self::object( array( 'order_id' => array( 'type' => 'integer' ) ) + $source, array( 'order_id' ) ),
				'execute'      => static function ( $input ) {
					return Store::call( 'getOrder', $input, (int) ( isset( $input['order_id'] ) ? $input['order_id'] : 0 ) );
				},
			),
			'getwpf/get-customer-stats' => array(
				'label'        => 'Get Customer Stats',
				'description'  => 'Purchase summary of a person: paid order count, lifetime value (net of refunds), gross spent, average order, first/last order date, refunds, top 5 products. Same numbers as the contact page. A person with no orders gets zeros, not an error.',
				'input_schema' => self::object( array( 'person' => $person ) + $source, array( 'person' ) ),
				'execute'      => static function ( $input ) {
					return Store::call( 'customerStats', $input, isset( $input['person'] ) ? $input['person'] : array() );
				},
			),
			'getwpf/list-top-products'  => array(
				'label'        => 'List Top Products',
				'description'  => 'Best-selling products by revenue in a date range (paid orders).',
				'input_schema' => self::object( $range + array( 'limit' => array( 'type' => 'integer' ) ) + $source ),
				'execute'      => static function ( $input ) {
					return Store::call( 'topProducts', $input );
				},
			),
			'getwpf/list-top-customers' => array(
				'label'        => 'List Top Customers',
				'description'  => 'Customers ranked by lifetime value (default), order count, last order or average order, optionally within a date range. Each row: email, name, user_id, Mail Mint contact_id, orders, lifetime value (net of refunds), gross spent, AOV, first/last order date. Counts the same paid orders as get-customer-stats (guest and account orders merged). Use it to find best, frequent or lapsed buyers in one call instead of checking contacts one by one.',
				'input_schema' => self::object(
					array(
						'order_by'   => array(
							'type' => 'string',
							'enum' => WooReports::ORDER_BY,
						),
						'min_orders' => array(
							'type'        => 'integer',
							'description' => 'Only customers with at least this many paid orders. Default 1.',
						),
						'limit'      => array(
							'type'        => 'integer',
							'description' => 'Default 20, max 100.',
						),
					) + $range + $source
				),
				'execute'      => static function ( $input ) {
					return Store::call( 'topCustomers', $input );
				},
			),
			'getwpf/get-sales-report'   => array(
				'label'        => 'Get Sales Report',
				'description'  => 'Store revenue over time: paid orders, gross, refunds, net and AOV per day, week (Monday start) or month, plus totals. Default: the last 30 days by day. Refunds are counted on the refund date.',
				'input_schema' => self::object(
					array(
						'interval' => array(
							'type' => 'string',
							'enum' => WooReports::INTERVALS,
						),
					) + $range + $source
				),
				'execute'      => static function ( $input ) {
					return Store::call( 'salesReport', $input );
				},
			),
			'getwpf/search-products'    => array(
				'label'        => 'Search Products',
				'description'  => 'Find store products by name or SKU: id, name, SKU, type, status, price, regular/sale price, stock status and quantity, URL. Use the id with list-orders (product_id) or in emails.',
				'input_schema' => self::object(
					array(
						'query' => array(
							'type'        => 'string',
							'description' => 'Product name, part of it, or SKU.',
						),
						'limit' => array(
							'type'        => 'integer',
							'description' => 'Default 10, max 50.',
						),
					) + $source,
					array( 'query' )
				),
				'execute'      => static function ( $input ) {
					return Store::call( 'searchProducts', $input );
				},
			),
			'getwpf/list-refunds'       => array(
				'label'        => 'List Refunds',
				'description'  => 'Refunds with amount and reason, in a date range, optionally for one person.',
				'input_schema' => self::object( array( 'person' => $person ) + $range + $paging + $source ),
				'execute'      => static function ( $input ) {
					return Store::call( 'refunds', $input );
				},
			),
			'getwpf/list-coupon-usage'  => array(
				'label'        => 'List Coupon Usage',
				'description'  => 'How often a coupon was used in a date range: uses, revenue, distinct people, recent order ids.',
				'input_schema' => self::object( array( 'coupon' => array( 'type' => 'string' ) ) + $range + $source, array( 'coupon' ) ),
				'execute'      => static function ( $input ) {
					return Store::call( 'couponUsage', $input );
				},
			),
			'getwpf/add-order-note'     => array(
				'label'        => 'Add Order Note',
				'description'  => 'Add a private (admin-only) note to an order. The customer is not emailed.',
				'tier'         => Policy::TIER_WRITE,
				'input_schema' => self::object(
					array(
						'order_id' => array( 'type' => 'integer' ),
						'note'     => array( 'type' => 'string' ),
					) + $source,
					array( 'order_id', 'note' )
				),
				'execute'      => static function ( $input ) {
					return Store::call( 'addOrderNote', $input );
				},
			),
		);
		if ( function_exists( 'wcs_get_subscriptions' ) || class_exists( 'EDD_Recurring_Subscriber' ) ) {
			$tools['getwpf/list-subscriptions'] = array(
				'label'        => 'List Subscriptions',
				'description'  => 'A person\'s subscriptions (WooCommerce Subscriptions or EDD Recurring): status, total, period, next payment.',
				'input_schema' => self::object(
					array(
						'person' => $person,
						'status' => array(
							'type'        => 'string',
							'description' => 'active, on-hold, cancelled, ... Default any.',
						),
					) + $source,
					array( 'person' )
				),
				'execute'      => static function ( $input ) {
					return Store::call( 'subscriptions', $input );
				},
			);
		}
		if ( ! Woo::active() ) {
			// WooCommerce-only reports: Easy Digital Downloads has no equivalent.
			unset( $tools['getwpf/list-top-customers'], $tools['getwpf/get-sales-report'], $tools['getwpf/search-products'] );
		}
		foreach ( $tools as $name => $tool ) {
			$tools[ $name ] += array(
				'tier'       => Policy::TIER_READ,
				'permission' => $read,
			);
		}
		return $tools;
	}

	/**
	 * Person reference schema.
	 *
	 * @return array
	 */
	private static function personSchema(): array {
		return array(
			'type'        => 'object',
			'description' => 'Who: one of email, user_id (WordPress), contact_id (Mail Mint), order_id. Use getwpf/find-person to get these.',
			'properties'  => array(
				'email'      => array( 'type' => 'string' ),
				'user_id'    => array( 'type' => 'integer' ),
				'contact_id' => array( 'type' => 'integer' ),
				'order_id'   => array( 'type' => 'integer' ),
			),
		);
	}

	/**
	 * Object schema.
	 *
	 * @param array $properties Properties.
	 * @param array $required   Required names.
	 * @return array
	 */
	private static function object( array $properties, array $required = array() ): array {
		$schema = array(
			'type'       => 'object',
			'properties' => empty( $properties ) ? new \stdClass() : $properties,
		);
		if ( $required ) {
			$schema['required'] = $required;
		}
		return $schema;
	}
}
