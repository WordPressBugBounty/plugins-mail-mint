<?php
/**
 * MCPInit — bootstraps the Mail Mint MCP surface.
 *
 * Responsibilities:
 *   - Register the "mail-mint" ability category.
 *   - Register all free abilities via AbilitiesRegistrar.
 *   - Create the custom MCP server at POST /wp-json/mrm/mcp.
 *   - Register cache-invalidation hooks for get-crm-context.
 *
 * @package Mint\MRM\Internal\MCP
 */

namespace Mint\MRM\Internal\MCP;

defined( 'ABSPATH' ) || exit;

use Mint\MRM\Internal\MCP\Tools\ContextTools;
use Mint\MRM\Internal\MCP\Observability\MintMcpObservabilityHandler;

class MCPInit {

    /**
     * Option that lets external MCP clients run destructive tools.
     * 'no' (default): destructive tools are refused over MCP.
     */
    public const ALLOW_DESTRUCTIVE_OPTION = '_mrm_mcp_allow_destructive';

    /**
     * Set once this request has passed the MCP transport gate, i.e. the
     * current request is an external MCP client call, not the copilot.
     *
     * @var bool
     */
    private static $is_mcp_request = false;

    /**
     * Whether the current request came in through the MCP endpoint.
     *
     * @return bool
     */
    public static function isMcpRequest(): bool {
        return self::$is_mcp_request
            || ( class_exists( '\\GetWPF\\AICore\\Mcp\\Server' ) && \GetWPF\AICore\Mcp\Server::isMcpRequest() );
    }

    /**
     * Whether the admin allows external MCP clients to run destructive tools.
     *
     * Over MCP the "confirm: true" flag is set by the agent itself, so it is
     * not a human approval. Destructive tools stay refused unless the admin
     * turns this on.
     *
     * @return bool
     */
    public static function allowsDestructiveTools(): bool {
        $allowed = 'yes' === get_option( self::ALLOW_DESTRUCTIVE_OPTION, 'no' );

        /**
         * Filter whether external MCP clients may run destructive tools.
         *
         * @param bool $allowed Current setting.
         */
        return (bool) apply_filters( 'mail_mint/mcp_allow_destructive_tools', $allowed );
    }

    /**
     * Policy escape hatch for the "Allow destructive tools" setting.
     *
     * Without an approval queue the ai-core policy turns destructive tools
     * off for external agents. An admin who turned this setting on keeps the
     * earlier behaviour (the tool runs after the agent re-calls it with
     * confirm:true), but only where the preset would ask, never in Read only.
     *
     * @param string $mode   Mode from the policy (off).
     * @param string $tier   Tier of the tool.
     * @param string $client copilot|mcp.
     * @param string $name   Ability name.
     * @return bool
     */
    public static function allowsOffTool( $mode, $tier, $client, $name ): bool {
        return 'mcp' === $client
            && 'destructive' === $tier
            && self::allowsDestructiveTools()
            && class_exists( '\\GetWPF\\AICore\\Policy\\Policy' )
            && 'ask' === \GetWPF\AICore\Policy\Policy::configuredMode( $name, $tier, 'mcp' );
    }

    /**
     * Wire up all action/filter hooks.
     */
    public function init(): void {
        add_action( 'wp_abilities_api_categories_init', [ $this, 'registerCategory' ] );
        add_action( 'wp_abilities_api_init',            [ $this, 'registerAbilities' ] );
        add_action( 'mcp_adapter_init',                 [ $this, 'registerCustomServer' ] );

        // Serve Mail Mint tools on the combined /getwpf/mcp endpoint too (ai-core).
        add_filter( 'getwpf_ai/mcp_namespaces', [ $this, 'addCombinedNamespace' ] );
        add_filter( 'getwpf_ai/mcp_show_off_tool', [ $this, 'showOffTool' ], 10, 3 );

        // Start the adapter ourselves. Without this, mcp_adapter_init only fires when another
        // plugin (WooCommerce, WPFunnels, ...) happens to boot it, and /mrm/mcp is missing
        // everywhere else. instance() is a singleton, so sharing it with those plugins is safe.
        $this->bootAdapter();

        // Cache invalidation for get-crm-context
        $invalidate = [ ContextTools::class, 'invalidateCache' ];
        foreach ( [
            'mailmint_tag_created', 'mailmint_tag_updated', 'mailmint_tag_deleted',
            'mailmint_list_created', 'mailmint_list_updated', 'mailmint_list_deleted',
            'mailmint_custom_field_added', 'mailmint_custom_field_updated', 'mailmint_custom_field_deleted',
        ] as $hook ) {
            add_action( $hook, $invalidate );
        }
    }

    /**
     * Opt the mail-mint namespace into the combined MCP endpoint.
     *
     * @param array $namespaces Namespaces.
     * @return array
     */
    public function addCombinedNamespace( $namespaces ): array {
        $namespaces   = (array) $namespaces;
        $namespaces[] = 'mail-mint';
        return $namespaces;
    }

    /**
     * Keep an off destructive tool listed while "Allow destructive tools" still permits it.
     *
     * @param bool   $show    Current decision.
     * @param string $name    Ability name.
     * @param string $tier    Tier.
     * @return bool
     */
    public function showOffTool( $show, $name, $tier ): bool {
        if ( 0 !== strpos( (string) $name, 'mail-mint/' ) ) {
            return (bool) $show;
        }
        return (bool) $show || self::allowsOffTool( 'off', (string) $tier, 'mcp', (string) $name );
    }

    /**
     * Ask the MCP adapter for its singleton so it schedules its own bootstrap on rest_api_init.
     */
    private function bootAdapter(): void {
        if ( ! class_exists( '\WP\MCP\Core\McpAdapter' ) ) {
            return;
        }

        try {
            \WP\MCP\Core\McpAdapter::instance();
        } catch ( \Throwable $e ) {
            error_log( 'Mail Mint MCP: adapter failed to start: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        }
    }

    /**
     * Register the "mail-mint" ability category.
     */
    public function registerCategory(): void {
        wp_register_ability_category( 'mail-mint', [
            'label'       => __( 'Mail Mint', 'mail-mint' ),
            'description' => __( 'Contact, campaign, and automation abilities for Mail Mint.', 'mail-mint' ),
        ] );
    }

    /**
     * Register all free abilities and fire the extension hook.
     */
    public function registerAbilities(): void {
        AbilitiesRegistrar::register();

        // Pro plugin hooks here to register its own tools
        do_action( 'mail_mint/mcp_loaded' );
    }

    /**
     * Create the custom MCP server via the adapter.
     *
     * @param \WP\MCP\Adapter $adapter
     */
    public function registerCustomServer( $adapter ): void {
        $ability_names = apply_filters(
            'mail_mint/mcp_ability_names',
            array_keys( AbilitiesRegistrar::getDefinitions() )
        );

        // Shared getwpf/* tools (orders, people, integrations) are served here too.
        if ( class_exists( '\\GetWPF\\AICore\\Mcp\\Server' ) ) {
            $ability_names = array_merge( (array) $ability_names, \GetWPF\AICore\Mcp\Server::sharedToolNames() );
        }

        $namespace = apply_filters( 'mail_mint/mcp_server_namespace', 'mrm' );
        $route     = apply_filters( 'mail_mint/mcp_server_route', 'mcp' );

        // Default audit logging: the Null handler records nothing, so for a surface that can
        // delete contacts and send email we log tool traffic by default. See the handler for
        // why the adapter's own error-log sink is not used. Override via the filter.
        $observability = apply_filters(
            'mail_mint/mcp_observability_handler',
            MintMcpObservabilityHandler::class
        );

        $adapter->create_server(
            'mail-mint',
            $namespace,
            $route,
            __( 'Mail Mint MCP Server', 'mail-mint' ),
            __( 'AI agent tools for Mail Mint contacts, campaigns, and automations.', 'mail-mint' ),
            MRM_VERSION,
            [ '\WP\MCP\Transport\HttpTransport' ],
            '\WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler',
            $observability,
            array_values( array_unique( array_filter( (array) $ability_names ) ) ),
            [], // resources
            [], // prompts
            [ $this, 'checkTransportPermission' ]
        );
    }

    /**
     * Transport-level auth gate.
     *
     * The adapter default only requires the 'read' capability (any logged-in subscriber).
     * Since per-tool permission_callbacks already enforce fine-grained caps, this adds a
     * defense-in-depth floor: the requester must at least be able to view the Mail Mint
     * dashboard. Per-tool callbacks still reject anything beyond that. Filterable so a site
     * can tighten or loosen it.
     *
     * @param \WP_REST_Request $request The incoming MCP request.
     * @return bool
     */
    public function checkTransportPermission( $request ): bool {
        $capability = apply_filters( 'mail_mint/mcp_transport_capability', 'mint_view_dashboard', $request );
        $allowed    = current_user_can( $capability );

        /**
         * Filter the final transport-level allow decision for the Mail Mint MCP endpoint.
         *
         * @param bool             $allowed Whether the request may reach the MCP server.
         * @param \WP_REST_Request $request The incoming request.
         */
        $allowed = (bool) apply_filters( 'mail_mint/mcp_transport_allowed', $allowed, $request );

        if ( $allowed ) {
            self::$is_mcp_request = true;
        }

        return $allowed;
    }

    /**
     * Return the full URL of the MCP REST endpoint.
     *
     * @return string
     */
    public static function getEndpointUrl(): string {
        $namespace = apply_filters( 'mail_mint/mcp_server_namespace', 'mrm' );
        $route     = apply_filters( 'mail_mint/mcp_server_route', 'mcp' );
        return get_rest_url( null, trailingslashit( $namespace ) . $route );
    }

    /**
     * Return the total number of registered free tools.
     *
     * @return int
     */
    public static function getToolCount(): int {
        $names = apply_filters(
            'mail_mint/mcp_ability_names',
            array_keys( AbilitiesRegistrar::getDefinitions() )
        );
        return count( array_values( array_unique( array_filter( (array) $names ) ) ) );
    }

    /**
     * How many tools external agents can actually use right now.
     *
     * Same list the endpoint serves (Mail Mint's tools plus the shared
     * getwpf/* ones), each run through the AI policy the way tools/list is:
     * a tool that is off for the MCP client is not counted, unless the plugin
     * still permits it ("Allow destructive tools"). Covers the kill switch, the
     * permission preset and per-tool overrides.
     *
     * @return array{total: int, available: int, killed: bool}
     */
    public static function getToolAvailability(): array {
        $names = (array) apply_filters(
            'mail_mint/mcp_ability_names',
            array_keys( AbilitiesRegistrar::getDefinitions() )
        );
        if ( class_exists( '\GetWPF\AICore\Mcp\Server' ) ) {
            $names = array_merge( $names, \GetWPF\AICore\Mcp\Server::sharedToolNames() );
        }
        $names = array_values( array_unique( array_filter( array_map( 'strval', $names ) ) ) );
        $total = count( $names );

        if ( ! class_exists( '\GetWPF\AICore\Policy\Policy' ) || ! class_exists( '\GetWPF\AICore\Policy\Tiers' ) ) {
            return [ 'total' => $total, 'available' => $total, 'killed' => false ];
        }

        $killed = class_exists( '\GetWPF\AICore\Settings\Settings' ) && \GetWPF\AICore\Settings\Settings::isKilled();
        if ( $killed ) {
            return [ 'total' => $total, 'available' => 0, 'killed' => true ];
        }

        $available = 0;
        foreach ( $names as $name ) {
            $ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( $name ) : null;
            $tier    = \GetWPF\AICore\Policy\Tiers::of( $ability ? $ability : $name );
            $mode    = \GetWPF\AICore\Policy\Policy::modeFor(
                $name,
                $tier,
                [
                    'client'  => \GetWPF\AICore\Policy\Policy::CLIENT_MCP,
                    'user_id' => get_current_user_id(),
                ]
            );
            if ( \GetWPF\AICore\Policy\Policy::OFF !== $mode
                || ( class_exists( '\GetWPF\AICore\Mcp\Server' ) && \GetWPF\AICore\Mcp\Server::showsOffTool( $name ) ) ) {
                $available++;
            }
        }

        return [ 'total' => $total, 'available' => $available, 'killed' => false ];
    }
}
