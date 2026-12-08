<?php
/**
 * Mail Mint's toolsets for the shared AI layer (Free + Pro abilities).
 *
 * The copilot sends the model only the toolsets a conversation needs: the
 * ones its context preloads, and the ones the model loads with
 * getwpf/load-toolset. Pro abilities are listed here too; names that are not
 * registered on a site are skipped by the registry.
 *
 * @package Mint\MRM\Internal\AI
 */

namespace Mint\MRM\Internal\AI;

defined( 'ABSPATH' ) || exit;

class Toolsets {

    /**
     * Toolset definitions: id => [ label, summary, contexts, abilities ].
     */
    public const TOOLSETS = [
        'mail-mint.overview'    => [
            'label'     => 'CRM overview',
            'summary'   => 'A snapshot of the CRM: contacts, lists, tags, campaigns, site URL and brand.',
            'contexts'  => [ 'dashboard', 'campaign', 'automation', 'insights' ],
            'abilities' => [ 'mail-mint/get-crm-context' ],
        ],
        'mail-mint.contacts'    => [
            'label'     => 'Contacts',
            'summary'   => 'Find, view, create, update and delete contacts, their notes, custom fields and email history.',
            'contexts'  => [ 'dashboard' ],
            'abilities' => [
                'mail-mint/list-contacts',
                'mail-mint/get-contact',
                'mail-mint/upsert-contact',
                'mail-mint/bulk-upsert-contacts',
                'mail-mint/delete-contact',
                'mail-mint/add-contact-note',
                'mail-mint/delete-contact-note',
                'mail-mint/apply-segments-to-contacts',
                'mail-mint/list-email-history',
                'mail-mint/manage-custom-field',
                'mail-mint/list-contact-activity',
                'mail-mint/get-contact-automation-journey',
            ],
        ],
        'mail-mint.groups'      => [
            'label'     => 'Lists, tags and segments',
            'summary'   => 'List, create and edit lists and tags; resolve and estimate segments.',
            'contexts'  => [ 'campaign', 'automation' ],
            'abilities' => [
                'mail-mint/list-lists',
                'mail-mint/list-tags',
                'mail-mint/list-segments',
                'mail-mint/upsert-segment',
                'mail-mint/manage-list',
                'mail-mint/manage-tag',
                'mail-mint/resolve-segments',
                'mail-mint/estimate-dynamic-segment',
            ],
        ],
        'mail-mint.campaigns'   => [
            'label'     => 'Email campaigns',
            'summary'   => 'Create, write, test, schedule, send and analyse email campaigns and templates.',
            'contexts'  => [ 'campaign' ],
            'abilities' => [
                'mail-mint/list-campaigns',
                'mail-mint/get-campaign',
                'mail-mint/upsert-campaign',
                'mail-mint/compose-campaign-email',
                'mail-mint/change-campaign-status',
                'mail-mint/resend-campaign-to-unopened',
                'mail-mint/send-test-email',
                'mail-mint/list-email-templates',
                'mail-mint/get-email-template',
                'mail-mint/get-campaign-analytics',
                'mail-mint/search-products',
                'mail-mint/list-campaign-recipients',
                'mail-mint/duplicate-campaign',
                'mail-mint/delete-campaign',
            ],
        ],
        'mail-mint.automations' => [
            'label'     => 'Automations',
            'summary'   => 'Build, edit, start and stop automations; triggers, contacts in an automation, automation emails.',
            'contexts'  => [ 'automation' ],
            'abilities' => [
                'mail-mint/list-automations',
                'mail-mint/get-automation',
                'mail-mint/upsert-automation',
                'mail-mint/get-automation-capabilities',
                'mail-mint/find-automation-trigger',
                'mail-mint/set-automation-status',
                'mail-mint/list-automation-contacts',
                'mail-mint/update-automation-contact-status',
                'mail-mint/trigger-automation',
                'mail-mint/compose-automation-email',
            ],
        ],
        'mail-mint.email'       => [
            'label'     => 'Direct email',
            'summary'   => 'Send a one-off email or an email sequence to a contact.',
            'contexts'  => [],
            'abilities' => [ 'mail-mint/send-email-to-contact', 'mail-mint/send-email-sequence' ],
        ],
        'mail-mint.forms'       => [
            'label'     => 'Forms',
            'summary'   => 'List, create and edit opt-in forms; form submissions and lead magnets.',
            'contexts'  => [],
            'abilities' => [
                'mail-mint/list-forms',
                'mail-mint/get-form',
                'mail-mint/create-form',
                'mail-mint/update-form',
                'mail-mint/list-form-submissions',
                'mail-mint/list-lead-magnets',
            ],
        ],
        'mail-mint.split-tests' => [
            'label'     => 'A/B split tests',
            'summary'   => 'Create, configure, send and report on campaign split tests; declare a winner.',
            'contexts'  => [],
            'abilities' => [
                'mail-mint/list-split-tests',
                'mail-mint/get-split-test',
                'mail-mint/create-split-test',
                'mail-mint/configure-split-test',
                'mail-mint/send-split-test',
                'mail-mint/declare-split-test-winner',
                'mail-mint/get-split-test-report',
            ],
        ],
        'mail-mint.reports'     => [
            'label'     => 'Reports',
            'summary'   => 'Site email analytics, abandoned cart stats and store context for marketing.',
            'contexts'  => [ 'insights' ],
            'abilities' => [
                'mail-mint/get-site-analytics',
                'mail-mint/get-abandoned-cart-stats',
                'mail-mint/get-ecommerce-context',
                'mail-mint/get-revenue-attribution',
            ],
        ],
        // Aliases of ai-core's getwpf.commerce tools: hidden from the copilot
        // when that toolset exists (see register()).
        'mail-mint.orders'      => [
            'label'     => 'Customer orders',
            'summary'   => 'A customer\'s WooCommerce orders, one order\'s details, purchase totals.',
            'contexts'  => [ 'dashboard', 'insights' ],
            'abilities' => [ 'mail-mint/list-orders', 'mail-mint/get-order', 'mail-mint/get-customer-stats' ],
        ],
        'mail-mint.setup'       => [
            'label'     => 'Setup and settings',
            'summary'   => 'Setup audit (SMTP, sender, business address, lists, forms) and business/email settings.',
            'contexts'  => [],
            'abilities' => [ 'mail-mint/check-setup-status', 'mail-mint/get-sending-health', 'mail-mint/update-business-settings', 'mail-mint/update-email-settings' ],
        ],
        'mail-mint.developer'   => [
            'label'     => 'Developer',
            'summary'   => 'Webhooks and link triggers.',
            'contexts'  => [],
            'abilities' => [ 'mail-mint/list-webhooks', 'mail-mint/list-link-triggers' ],
        ],
    ];

    /**
     * Register on getwpf_ai/register_toolsets.
     *
     * @param \GetWPF\AICore\Toolsets\Registry $registry Registry.
     * @return void
     */
    public static function register( $registry ): void {
        foreach ( self::TOOLSETS as $id => $toolset ) {
            $extra = [
                'owner'    => 'mail-mint',
                'playbook' => Playbooks::get( $id ),
            ];
            if ( 'mail-mint.orders' === $id ) {
                $extra['requires'] = static function () {
                    return ! class_exists( '\\GetWPF\\AICore\\Commerce\\Woo' );
                };
            }
            $registry->add( $id, $toolset + $extra );
        }
    }
}
