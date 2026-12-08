<?php
/**
 * Combined MCP endpoint: POST /wp-json/getwpf/mcp (spec §7.1).
 *
 * Serves every allowed tool of each active plugin plus the shared getwpf/*
 * tools. A plugin opts its namespace in through `getwpf_ai/mcp_namespaces`
 * while its own MCP surface is switched on, so turning MCP off in a plugin
 * also takes its tools off this endpoint. The legacy endpoints
 * (/mrm/mcp, /wpfunnels/mcp) stay as they were and add sharedToolNames().
 *
 * tools/list on every server (combined and legacy) is filtered by the policy:
 * a tool that is off for the caller is not listed.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Mcp;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Core;
use GetWPF\AICore\Policy\Gate;
use GetWPF\AICore\Policy\Policy;
use GetWPF\AICore\Security\Access;

/**
 * Combined MCP server.
 */
final class Server {

	const ID              = 'getwpf';
	const ROUTE_NAMESPACE = 'getwpf';
	const ROUTE           = 'mcp';

	/**
	 * Shared namespace, always served when the endpoint exists.
	 */
	const SHARED_NAMESPACE = 'getwpf';

	/**
	 * getwpf/* tools that only make sense inside the copilot loop (an MCP
	 * client already sees every allowed tool, so loading toolsets does nothing).
	 */
	const COPILOT_ONLY = array(
		'getwpf/list-toolsets',
		'getwpf/load-toolset',
		'getwpf/search-tools',
	);

	/**
	 * Whether the current request passed an ai-core MCP transport gate.
	 *
	 * @var bool
	 */
	private static $is_mcp_request = false;

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'mcp_adapter_init', array( __CLASS__, 'create' ), 20 );
		add_filter( 'mcp_adapter_tools_list', array( __CLASS__, 'filterTools' ), 10, 2 );
	}

	/**
	 * Plugin namespaces served on the combined endpoint.
	 *
	 * @return string[]
	 */
	public static function namespaces(): array {
		/**
		 * Namespaces of plugins whose MCP surface is on, e.g. 'mail-mint'.
		 *
		 * @param string[] $namespaces Namespaces.
		 */
		$namespaces = (array) apply_filters( 'getwpf_ai/mcp_namespaces', array() );
		$namespaces = array_map( 'strval', $namespaces );
		return array_values( array_unique( array_filter( $namespaces ) ) );
	}

	/**
	 * Registered ability names in the given namespaces, minus copilot-only tools.
	 *
	 * @param string[] $namespaces Namespaces (without slash).
	 * @return string[]
	 */
	public static function toolNames( array $namespaces ): array {
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return array();
		}
		$names = array();
		foreach ( wp_get_abilities() as $ability ) {
			$name   = is_object( $ability ) && method_exists( $ability, 'get_name' ) ? $ability->get_name() : '';
			$prefix = strstr( $name, '/', true );
			if ( false === $prefix || ! in_array( $prefix, $namespaces, true ) || in_array( $name, self::COPILOT_ONLY, true ) ) {
				continue;
			}
			$names[] = $name;
		}
		sort( $names );
		return $names;
	}

	/**
	 * Shared getwpf/* tools a legacy endpoint should add to its own.
	 *
	 * @return string[]
	 */
	public static function sharedToolNames(): array {
		return self::toolNames( array( self::SHARED_NAMESPACE ) );
	}

	/**
	 * Create the combined server (mcp_adapter_init).
	 *
	 * @param object $adapter \WP\MCP\Core\McpAdapter.
	 * @return void
	 */
	public static function create( $adapter ) {
		$namespaces = self::namespaces();
		if ( empty( $namespaces ) || ! is_object( $adapter ) || ! method_exists( $adapter, 'create_server' ) ) {
			return;
		}
		$namespaces[] = self::SHARED_NAMESPACE;

		$error_handler = '\WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler';

		$adapter->create_server(
			self::ID,
			self::ROUTE_NAMESPACE,
			self::ROUTE,
			__( 'GetWPF AI MCP Server', 'getwpf-ai' ),
			__( 'Every AI tool of this site in one place: Mail Mint, WPFunnels and shared store, people and integration data.', 'getwpf-ai' ),
			Core::version(),
			array( '\WP\MCP\Transport\HttpTransport' ),
			class_exists( $error_handler ) ? $error_handler : null,
			null,
			self::toolNames( array_values( array_unique( $namespaces ) ) ),
			(array) apply_filters( 'getwpf_ai/mcp_resources', array() ),
			(array) apply_filters( 'getwpf_ai/mcp_prompts', array() ),
			array( __CLASS__, 'checkTransport' )
		);
	}

	/**
	 * Transport gate: logged-in user with access to the assistant.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool
	 */
	public static function checkTransport( $request ): bool {
		$allowed = is_user_logged_in() && Access::canUse();

		/**
		 * Final allow decision for the combined MCP endpoint.
		 *
		 * @param bool             $allowed Whether the request may reach the server.
		 * @param \WP_REST_Request $request Request.
		 */
		$allowed = (bool) apply_filters( 'getwpf_ai/mcp_transport_allowed', $allowed, $request );
		if ( $allowed ) {
			self::$is_mcp_request = true;
		}
		return $allowed;
	}

	/**
	 * Whether the current request came in through the combined endpoint.
	 *
	 * @return bool
	 */
	public static function isMcpRequest(): bool {
		return self::$is_mcp_request;
	}

	/**
	 * REST route of the combined endpoint, e.g. "/getwpf/mcp".
	 *
	 * @return string
	 */
	public static function route(): string {
		return '/' . self::ROUTE_NAMESPACE . '/' . self::ROUTE;
	}

	/**
	 * Full URL of the combined endpoint.
	 *
	 * @return string
	 */
	public static function url(): string {
		return rest_url( self::ROUTE_NAMESPACE . '/' . self::ROUTE );
	}

	/**
	 * Ability behind an MCP tool name on a server.
	 *
	 * @param object $server    \WP\MCP\Core\McpServer.
	 * @param string $tool_name MCP tool name.
	 * @return string Ability name or ''.
	 */
	public static function abilityOf( $server, string $tool_name ): string {
		if ( ! is_object( $server ) || ! method_exists( $server, 'get_mcp_tool' ) ) {
			return '';
		}
		$tool = $server->get_mcp_tool( $tool_name );
		if ( ! is_object( $tool ) || ! method_exists( $tool, 'get_observability_context' ) ) {
			return '';
		}
		$context = (array) $tool->get_observability_context();
		return isset( $context['ability_name'] ) ? (string) $context['ability_name'] : '';
	}

	/**
	 * Whether a plugin still permits an off tool (its legacy opt-in, e.g.
	 * "Allow destructive tools"), so it stays listed.
	 *
	 * @param string $ability Ability name.
	 * @return bool
	 */
	public static function showsOffTool( string $ability ): bool {
		/**
		 * Keep an off tool in tools/list because the plugin still permits it.
		 *
		 * @param bool   $show    Default false.
		 * @param string $ability Ability name.
		 * @param string $tier    Tier of the ability.
		 */
		return true === apply_filters( 'getwpf_ai/mcp_show_off_tool', false, $ability, \GetWPF\AICore\Policy\Tiers::of( $ability ) );
	}

	/**
	 * Whether the current user passes the ability's own permission check.
	 * Run without input and without creating approvals; a check that throws
	 * or needs input it did not get keeps the tool listed (execute re-checks).
	 *
	 * @param string $name Ability name.
	 * @return bool
	 */
	public static function userMay( string $name ): bool {
		$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( $name ) : null;
		if ( ! is_object( $ability ) || ! method_exists( $ability, 'check_permissions' ) ) {
			return true;
		}
		try {
			$result = Approvals::whileListing(
				static function () use ( $ability ) {
					return \GetWPF\AICore\Audit\ActivityLog::quiet(
						static function () use ( $ability ) {
							return $ability->check_permissions( array() );
						}
					);
				}
			);
		} catch ( \Throwable $e ) {
			return true;
		}
		if ( true === $result ) {
			return true;
		}
		// Only a plain "no" hides the tool; input validation errors do not.
		return is_wp_error( $result ) && in_array( $result->get_error_code(), array( 'ability_invalid_input', 'rest_invalid_param' ), true );
	}

	/**
	 * tools/list: drop tools the policy turns off for this caller.
	 *
	 * @param array  $tools  ToolDto list.
	 * @param object $server \WP\MCP\Core\McpServer.
	 * @return array
	 */
	public static function filterTools( $tools, $server ) {
		if ( ! is_array( $tools ) ) {
			return $tools;
		}
		$out = array();
		foreach ( $tools as $tool ) {
			$ability = is_object( $tool ) && method_exists( $tool, 'getName' ) ? self::abilityOf( $server, $tool->getName() ) : '';
			if ( '' !== $ability && Policy::OFF === Gate::mode( $ability ) && ! self::showsOffTool( $ability ) ) {
				continue;
			}
			if ( '' !== $ability && ! self::userMay( $ability ) ) {
				continue; // The user's role cannot run it (spec §7.2: capability AND policy).
			}
			$out[] = $tool;
		}
		return $out;
	}
}
