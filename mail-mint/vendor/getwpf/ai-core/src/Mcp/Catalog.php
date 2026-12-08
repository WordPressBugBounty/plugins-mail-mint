<?php
/**
 * What MCP clients see besides plain tools (spec §7.2):
 *   - tool annotations from the risk tier (readOnlyHint, destructiveHint,
 *     idempotentHint, openWorldHint), on every server;
 *   - the getwpf://site-context resource, so a client need not spend a tool
 *     call on it;
 *   - ready prompts for common jobs.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Mcp;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Policy\Gate;
use GetWPF\AICore\Policy\Policy;
use GetWPF\AICore\Policy\Tiers;
use GetWPF\AICore\Security\Access;

/**
 * MCP annotations, resources and prompts.
 */
final class Catalog {

	const SITE_CONTEXT_URI = 'getwpf://site-context';

	/**
	 * MCP hints per tier. Egress (sends email, calls webhooks) reaches outside
	 * the site, so it is the open-world tier.
	 */
	const HINTS = array(
		Policy::TIER_READ        => array(
			'readOnlyHint'    => true,
			'destructiveHint' => false,
			'openWorldHint'   => false,
		),
		Policy::TIER_WRITE       => array(
			'readOnlyHint'    => false,
			'destructiveHint' => false,
			'openWorldHint'   => false,
		),
		Policy::TIER_DESTRUCTIVE => array(
			'readOnlyHint'    => false,
			'destructiveHint' => true,
			'openWorldHint'   => false,
		),
		Policy::TIER_EGRESS      => array(
			'readOnlyHint'    => false,
			'destructiveHint' => false,
			'openWorldHint'   => true,
		),
		Policy::TIER_ADMIN       => array(
			'readOnlyHint'    => false,
			'destructiveHint' => true,
			'openWorldHint'   => false,
		),
	);

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_filter( 'mcp_adapter_tools_list', array( __CLASS__, 'annotate' ), 20, 2 );
		add_filter( 'getwpf_ai/mcp_resources', array( __CLASS__, 'resources' ) );
		add_filter( 'getwpf_ai/mcp_prompts', array( __CLASS__, 'prompts' ) );
	}

	/**
	 * Annotations for a tier, merged over the tool's own (title, idempotent).
	 *
	 * @param string $tier     Tier.
	 * @param array  $existing Annotations the tool already has.
	 * @return array
	 */
	public static function hintsFor( string $tier, array $existing = array() ): array {
		$hints = isset( self::HINTS[ $tier ] ) ? self::HINTS[ $tier ] : self::HINTS[ Policy::TIER_ADMIN ];
		$out   = array_merge( $existing, $hints );
		if ( ! isset( $out['idempotentHint'] ) && Policy::TIER_READ === $tier ) {
			$out['idempotentHint'] = true;
		}
		return $out;
	}

	/**
	 * tools/list: set annotations from each tool's tier.
	 *
	 * @param array  $tools  ToolDto list.
	 * @param object $server McpServer.
	 * @return array
	 */
	public static function annotate( $tools, $server ) {
		if ( ! is_array( $tools ) ) {
			return $tools;
		}
		$out = array();
		foreach ( $tools as $tool ) {
			if ( ! is_object( $tool ) || ! method_exists( $tool, 'toArray' ) || ! method_exists( get_class( $tool ), 'fromArray' ) ) {
				$out[] = $tool;
				continue;
			}
			$ability = Server::abilityOf( $server, $tool->getName() );
			if ( '' === $ability ) {
				$out[] = $tool;
				continue;
			}
			$data                = $tool->toArray();
			$existing            = isset( $data['annotations'] ) && is_array( $data['annotations'] ) ? $data['annotations'] : array();
			$data['annotations'] = self::hintsFor( Tiers::of( $ability ), $existing );
			// Hand the schema objects back as they are: their array form holds
			// stdClass values that fromArray() rejects.
			$data['inputSchema'] = $tool->getInputSchema();
			if ( method_exists( $tool, 'getOutputSchema' ) && null !== $tool->getOutputSchema() ) {
				$data['outputSchema'] = $tool->getOutputSchema();
			}
			if ( method_exists( $tool, 'getExecution' ) && null !== $tool->getExecution() ) {
				$data['execution'] = $tool->getExecution();
			}
			try {
				$class = get_class( $tool );
				$out[] = $class::fromArray( $data );
			} catch ( \Throwable $e ) {
				$out[] = $tool;
			}
		}
		return $out;
	}

	/**
	 * Resources for the combined server.
	 *
	 * @param array $resources Resources so far.
	 * @return array
	 */
	public static function resources( $resources ) {
		$resources = (array) $resources;
		$class     = '\WP\MCP\Domain\Resources\McpResource';
		if ( ! class_exists( $class ) || ! method_exists( $class, 'fromArray' ) ) {
			return $resources;
		}
		$resource = $class::fromArray(
			array(
				'uri'         => self::SITE_CONTEXT_URI,
				'name'        => 'site-context',
				'title'       => 'Site context',
				'description' => 'Read-only summary of this site: name, time, active integrations, store currency and order count, and the tool areas available.',
				'mimeType'    => 'application/json',
				'handler'     => array( __CLASS__, 'siteContext' ),
				'permission'  => static function () {
					return Access::canUse();
				},
			)
		);
		if ( ! is_wp_error( $resource ) ) {
			$resources[] = $resource;
		}
		return $resources;
	}

	/**
	 * Contents of getwpf://site-context (the getwpf/get-site-context tool's result).
	 *
	 * @return string|\WP_Error JSON.
	 */
	public static function siteContext() {
		$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'getwpf/get-site-context' ) : null;
		if ( ! is_object( $ability ) ) {
			return new \WP_Error( 'not_found', 'Site context is not available.' );
		}
		$result = Gate::withClient(
			Policy::CLIENT_MCP,
			static function () use ( $ability ) {
				return $ability->execute( array() );
			}
		);
		return is_wp_error( $result ) ? $result : (string) wp_json_encode( $result );
	}

	/**
	 * Ready prompts for the combined server (only for plugins that are on).
	 *
	 * @param array $prompts Prompts so far.
	 * @return array
	 */
	public static function prompts( $prompts ) {
		$prompts = (array) $prompts;
		$class   = '\WP\MCP\Domain\Prompts\McpPrompt';
		if ( ! class_exists( $class ) || ! method_exists( $class, 'fromArray' ) ) {
			return $prompts;
		}
		$namespaces = Server::namespaces();
		$mm         = in_array( 'mail-mint', $namespaces, true );
		$wpf        = in_array( 'wpfunnels', $namespaces, true );

		$defs = array(
			array(
				'name'        => 'customer-lookup',
				'title'       => 'Customer lookup',
				'description' => 'Everything about one person: account, orders, CRM and funnels.',
				'arguments'   => array(
					array(
						'name'        => 'person',
						'description' => 'Email, name, user id or #order number.',
						'required'    => true,
					),
				),
				'text'        => 'Look up the person "{person}" on this site. Use getwpf/find-person first; if more than one person matches, list them and ask me which one. Then use getwpf/get-person-summary and give me: who they are, their orders and lifetime value, their CRM tags/lists and email engagement, and any funnels they went through. Keep it short. Do not change anything.',
			),
		);
		if ( $mm ) {
			$defs[] = array(
				'name'        => 'weekly-email-report',
				'title'       => 'Weekly email report',
				'description' => 'Campaigns, automations and list growth of the last 7 days.',
				'arguments'   => array(),
				'text'        => 'Write my weekly email marketing report for the last 7 days: campaigns sent with open, click and unsubscribe rates, the best and worst campaign, automation emails sent, new and lost contacts, and revenue attributed to email if available. Use only read tools. End with three concrete suggestions.',
			);
			$defs[] = array(
				'name'        => 'churn-risk-customers',
				'title'       => 'Find churn-risk customers',
				'description' => 'Customers who bought before but went quiet.',
				'arguments'   => array(
					array(
						'name'        => 'days',
						'description' => 'Days without an order or email engagement. Default 90.',
						'required'    => false,
					),
				),
				'text'        => 'Find customers at risk of churning: people who ordered before but have no order and no email open or click in the last {days} days. Rank them by lifetime value and show the top 20 with last order date and last engagement. Use only read tools. Suggest a win-back segment and email, but do not create anything until I say so.',
			);
		}
		if ( $wpf ) {
			$defs[] = array(
				'name'        => 'audit-funnel',
				'title'       => 'Audit a funnel',
				'description' => 'Review a funnel\'s steps, conversion and offers.',
				'arguments'   => array(
					array(
						'name'        => 'funnel',
						'description' => 'Funnel id or name.',
						'required'    => true,
					),
				),
				'text'        => 'Audit the funnel "{funnel}". Look at its steps, conversion between steps, order bumps and upsell/downsell offers, A/B tests and revenue. Point out the weakest step and give five specific improvements, most impact first. Use only read tools; do not change the funnel.',
			);
		}
		if ( $mm && $wpf ) {
			$defs[] = array(
				'name'        => 'cross-plugin-report',
				'title'       => 'Funnels and email together',
				'description' => 'How funnel buyers are followed up by email.',
				'arguments'   => array(),
				'text'        => 'Show how my funnels and email marketing work together over the last 30 days: buyers per funnel, how many of them are in Mail Mint lists or automations, and which funnels have no email follow-up. Use only read tools and suggest the follow-up automations worth adding.',
			);
		}

		foreach ( $defs as $def ) {
			$text   = $def['text'];
			$prompt = $class::fromArray(
				array(
					'name'        => $def['name'],
					'title'       => $def['title'],
					'description' => $def['description'],
					'arguments'   => $def['arguments'],
					'handler'     => static function ( $args ) use ( $text ) {
						$args = is_array( $args ) ? $args : array();
						if ( empty( $args['days'] ) ) {
							$args['days'] = '90';
						}
						foreach ( $args as $key => $value ) {
							$text = str_replace( '{' . $key . '}', sanitize_text_field( (string) $value ), $text );
						}
						return array(
							'messages' => array(
								array(
									'role'    => 'user',
									'content' => array(
										'type' => 'text',
										'text' => $text,
									),
								),
							),
						);
					},
					'permission'  => static function () {
						return Access::canUse();
					},
				)
			);
			if ( ! is_wp_error( $prompt ) ) {
				$prompts[] = $prompt;
			}
		}
		return $prompts;
	}
}
