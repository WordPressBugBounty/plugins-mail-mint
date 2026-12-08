<?php
/**
 * Risk tier of every AI tool (ability) this plugin and its Pro add-on register.
 *
 * Feeds the `getwpf_ai/tool_tiers` filter of getwpf/ai-core, which decides per
 * tier whether a tool runs without asking, needs approval, or is off. The Pro
 * tools are listed here too, so an older Pro build still gets tiers; a tool with
 * no tier is treated as admin (most restricted). Tiers: read, write,
 * destructive (deletes or changes live behaviour), egress (sends email or data
 * off the site), admin (site-wide settings, plugins, licences).
 *
 * @package Mint\MRM\Internal\MCP
 */

namespace Mint\MRM\Internal\MCP;

defined( 'ABSPATH' ) || exit;

/**
 * Tool tier map.
 */
final class ToolTiers {

	/**
	 * Tools whose results carry text outsiders control (form submissions,
	 * contact notes, order notes): reading them taints the copilot turn.
	 */
	const TAINTING = array(
		'mail-mint/get-contact',
		'mail-mint/list-contact-activity',
		'mail-mint/list-campaign-recipients',
		'mail-mint/list-form-submissions',
		'mail-mint/get-order',
		'mail-mint/list-orders',
		'mail-mint/list-email-history',
	);

	/**
	 * Tier used when a tool is not listed.
	 */
	const FALLBACK = 'admin';

	/**
	 * Ability name => tier.
	 */
	const TIERS = array(
		// Free.
		'mail-mint/check-setup-status'               => 'read',
		'mail-mint/find-automation-trigger'          => 'read',
		'mail-mint/get-automation'                   => 'read',
		'mail-mint/get-automation-capabilities'      => 'read',
		'mail-mint/get-campaign'                     => 'read',
		'mail-mint/get-campaign-analytics'           => 'read',
		'mail-mint/get-contact'                      => 'read',
		'mail-mint/get-crm-context'                  => 'read',
		'mail-mint/get-customer-stats'               => 'read',
		'mail-mint/get-email-template'               => 'read',
		'mail-mint/get-form'                         => 'read',
		'mail-mint/get-order'                        => 'read',
		'mail-mint/get-site-analytics'               => 'read',
		'mail-mint/list-automation-contacts'         => 'read',
		'mail-mint/list-automations'                 => 'read',
		'mail-mint/list-campaigns'                   => 'read',
		'mail-mint/list-contacts'                    => 'read',
		'mail-mint/list-email-history'               => 'read',
		'mail-mint/list-contact-activity'            => 'read',
		'mail-mint/get-contact-automation-journey'   => 'read',
		'mail-mint/get-sending-health'               => 'read',
		'mail-mint/list-campaign-recipients'         => 'read',
		'mail-mint/get-revenue-attribution'          => 'read',
		'mail-mint/duplicate-campaign'               => 'write',
		'mail-mint/delete-campaign'                  => 'destructive',
		'mail-mint/list-email-templates'             => 'read',
		'mail-mint/list-form-submissions'            => 'read',
		'mail-mint/list-forms'                       => 'read',
		'mail-mint/list-lists'                       => 'read',
		'mail-mint/list-orders'                      => 'read',
		'mail-mint/list-tags'                        => 'read',
		'mail-mint/resolve-segments'                 => 'read',
		'mail-mint/add-contact-note'                 => 'write',
		'mail-mint/apply-segments-to-contacts'       => 'write',
		'mail-mint/bulk-upsert-contacts'             => 'write',
		'mail-mint/compose-automation-email'         => 'write',
		'mail-mint/compose-campaign-email'           => 'write',
		'mail-mint/create-form'                      => 'write',
		'mail-mint/update-form'                      => 'write',
		'mail-mint/upsert-automation'                => 'write',
		'mail-mint/upsert-campaign'                  => 'write',
		'mail-mint/upsert-contact'                   => 'write',
		'mail-mint/delete-contact'                   => 'destructive',
		'mail-mint/delete-contact-note'              => 'destructive',
		'mail-mint/manage-custom-field'              => 'destructive',
		'mail-mint/manage-list'                      => 'destructive',
		'mail-mint/manage-tag'                       => 'destructive',
		'mail-mint/set-automation-status'            => 'destructive',
		'mail-mint/update-automation-contact-status' => 'destructive',
		'mail-mint/change-campaign-status'           => 'egress',
		'mail-mint/send-email-to-contact'            => 'egress',
		'mail-mint/send-test-email'                  => 'egress',
		'mail-mint/update-business-settings'         => 'admin',
		'mail-mint/update-email-settings'            => 'admin',
		// Pro add-on.
		'mail-mint/estimate-dynamic-segment'    => 'read',
		'mail-mint/get-abandoned-cart-stats'    => 'read',
		'mail-mint/get-ecommerce-context'       => 'read',
		'mail-mint/get-split-test'              => 'read',
		'mail-mint/get-split-test-report'       => 'read',
		'mail-mint/list-lead-magnets'           => 'read',
		'mail-mint/list-link-triggers'          => 'read',
		'mail-mint/list-segments'               => 'read',
		'mail-mint/upsert-segment'              => 'write',
		'mail-mint/list-split-tests'            => 'read',
		'mail-mint/list-webhooks'               => 'read',
		'mail-mint/search-products'             => 'read',
		'mail-mint/configure-split-test'        => 'write',
		'mail-mint/create-split-test'           => 'write',
		'mail-mint/declare-split-test-winner'   => 'egress',
		'mail-mint/resend-campaign-to-unopened' => 'egress',
		'mail-mint/send-email-sequence'         => 'egress',
		'mail-mint/send-split-test'             => 'egress',
		'mail-mint/trigger-automation'          => 'egress',
	);

	/**
	 * Add this plugin's tiers on `getwpf_ai/tool_tiers` without replacing others'.
	 *
	 * @param array $tiers Name => tier from other plugins.
	 * @return array
	 */
	public static function addTiers( $tiers ) {
		return ( is_array( $tiers ) ? $tiers : array() ) + self::TIERS;
	}

	/**
	 * Add this plugin's tainting tools on `getwpf_ai/tainting_tools`.
	 *
	 * @param array $tools Tools from other plugins.
	 * @return array
	 */
	public static function addTainting( $tools ) {
		return array_merge( is_array( $tools ) ? $tools : array(), self::TAINTING );
	}

	/**
	 * Tier of one ability, or admin when it is not listed.
	 *
	 * @param string $name Ability name.
	 * @return string
	 */
	public static function of( $name ) {
		return isset( self::TIERS[ $name ] ) ? self::TIERS[ $name ] : self::FALLBACK;
	}
}
