<?php
/**
 * AbilitiesRegistrar — single source of truth for all free MCP tool definitions.
 *
 * Calls wp_register_ability() for each of the free tools, using
 * wrapExecuteCallback() to provide consistent error handling.
 *
 * @package Mint\MRM\Internal\MCP
 */

namespace Mint\MRM\Internal\MCP;

defined( 'ABSPATH' ) || exit;

use Mint\MRM\Internal\MCP\Tools\ContextTools;
use Mint\MRM\Internal\MCP\Tools\ContactTools;
use Mint\MRM\Internal\MCP\Tools\CampaignTools;
use Mint\MRM\Internal\MCP\Tools\AutomationTools;
use Mint\MRM\Internal\MCP\Tools\SegmentTools;
use Mint\MRM\Internal\MCP\Tools\EmailTools;
use Mint\MRM\Internal\MCP\Tools\TemplateTools;
use Mint\MRM\Internal\MCP\Tools\FormTools;
use Mint\MRM\Internal\MCP\Tools\ReportTools;
use Mint\MRM\Internal\MCP\Tools\CustomFieldTools;
use Mint\MRM\Internal\MCP\Tools\OrderTools;

class AbilitiesRegistrar {

	private static $definitions = null;

	/**
	 * Build and return all free tool definitions (keyed by tool name).
	 *
	 * @return array
	 */
	public static function getDefinitions(): array {
		if ( null !== self::$definitions ) {
			return self::$definitions;
		}

		self::$definitions = array_merge(
			array(
				'mail-mint/get-crm-context'          => ContextTools::definition(),
				'mail-mint/check-setup-status'       => ContextTools::setupDefinition(),
				'mail-mint/update-email-settings'    => ContextTools::updateEmailSettingsDefinition(),
				'mail-mint/update-business-settings' => ContextTools::updateBusinessSettingsDefinition(),
			),
			ContactTools::definitions(),
			CampaignTools::definitions(),
			AutomationTools::definitions(),
			SegmentTools::definitions(),
			EmailTools::definitions(),
			TemplateTools::definitions(),
			FormTools::definitions(),
			ReportTools::definitions(),
			Tools\InsightTools::definitions(),
			CustomFieldTools::definitions(),
			OrderTools::definitions()
		);

		return self::$definitions;
	}

	/**
	 * Register all free abilities via wp_register_ability().
	 */
	public static function register(): void {
		foreach ( self::getDefinitions() as $name => $args ) {
			$args['category'] = 'mail-mint';

			// Captured before the annotations array is folded into meta below.
			$is_destructive = ! empty( $args['annotations'] )
				&& is_array( $args['annotations'] )
				&& in_array( 'destructive', $args['annotations'], true );

			// WP_Ability expects annotations inside meta as key=>bool pairs,
			// not as a top-level indexed array of strings.
			if ( isset( $args['annotations'] ) && is_array( $args['annotations'] ) ) {
				$map = array();
				foreach ( $args['annotations'] as $flag ) {
					$map[ $flag ] = true;
				}
				$args['meta']['annotations'] = array_merge(
					$args['meta']['annotations'] ?? array(),
					$map
				);
				unset( $args['annotations'] );
			}

			// Risk tier read by the ai-core tool policy, which hides and
			// refuses tools that are off for the current client.
			$tier                        = ToolTiers::of( $name );
			$args['meta']['getwpf_tier'] = $tier;
			if ( class_exists( '\\GetWPF\\AICore\\Policy\\Gate' ) ) {
				$args['permission_callback'] = \GetWPF\AICore\Policy\Gate::permission(
					$name,
					$args['permission_callback'] ?? null,
					$tier,
					array( MCPInit::class, 'allowsOffTool' )
				);
			}

			$args['execute_callback'] = self::wrapExecuteCallback(
				$args['execute_callback'],
				$name,
				$is_destructive
			);
			wp_register_ability( $name, $args );
		}
	}

	/**
	 * Wrap an execute callback with two cross-cutting guards:
	 *
	 *   1. Server-side hard stop — a destructive tool refuses to act unless the
	 *      caller passes confirm:true, returning a confirmation-required preview
	 *      instead. The in-plugin copilot injects confirm:true only AFTER the
	 *      user approves (see AgentLoop::confirm). An external MCP client
	 *      could send confirm:true by itself, which is no human approval, so
	 *      over MCP a destructive tool is refused outright unless the admin
	 *      allows it (MCPInit::allowsDestructiveTools()).
	 *   2. Exception → structured WP_Error.
	 *
	 * @param callable $cb            The tool's execute callback.
	 * @param string   $tool_name     Fully-qualified ability name.
	 * @param bool     $is_destructive Whether the tool is annotated destructive.
	 * @return callable
	 */
	public static function wrapExecuteCallback( callable $cb, string $tool_name, bool $is_destructive = false ): callable {
		return function ( array $params ) use ( $cb, $tool_name, $is_destructive ) {
			// A call a site admin approved in the ai-core queue is a human approval.
			$approved = class_exists( '\\GetWPF\\AICore\\Mcp\\Approvals' ) && \GetWPF\AICore\Mcp\Approvals::isRunning( $tool_name );
			if ( $is_destructive && MCPInit::isMcpRequest() && ! MCPInit::allowsDestructiveTools() && ! $approved ) {
				return new \WP_Error(
					'policy_off',
					sprintf(
						'Tool "%s" changes or deletes data and is disabled for external AI agents. A site admin can allow it in Mail Mint > Settings > MCP > "Allow destructive tools".',
						$tool_name
					),
					array( 'status' => 403 )
				);
			}
			if ( $is_destructive && empty( $params['confirm'] ) ) {
				return array(
					'confirmation_required' => true,
					'tool'                  => $tool_name,
					'message'               => 'This action changes or deletes data and needs confirmation. Re-call this tool with "confirm": true to execute it.',
					'pending_action'        => $params,
				);
			}
			// Never forward the control flag to the tool: keeps tool logic and
			// idempotency hashing identical to a call that never used confirm.
			unset( $params['confirm'] );

			try {
				// A write never stores the "[hidden]" placeholder the model may copy
				// from a masked result.
				if ( class_exists( '\\GetWPF\\AICore\\Privacy\\Privacy' ) ) {
					$params = \GetWPF\AICore\Privacy\Privacy::stripHidden( $params );
				}
				$result = call_user_func( $cb, $params );
				// Secrets never leave the site, to the copilot or to external agents.
				if ( ! class_exists( '\\GetWPF\\AICore\\Security\\Redactor' ) ) {
					return $result;
				}
				if ( is_wp_error( $result ) ) {
					return \GetWPF\AICore\Security\Redactor::error( $result );
				}
				$result = \GetWPF\AICore\Security\Redactor::redact( $result );
				// Contact details are masked at the site's AI privacy level.
				return class_exists( '\\GetWPF\\AICore\\Privacy\\Privacy' ) ? \GetWPF\AICore\Privacy\Privacy::apply( $result ) : $result;
			} catch ( \Throwable $e ) {
				do_action( 'mail_mint/mcp_tool_exception', $e, $tool_name, $params );
				return new \WP_Error(
					'mcp_tool_exception',
					sprintf(
						'Tool "%s" threw an exception: %s',
						$tool_name,
						$e->getMessage()
					),
					array( 'exception' => get_class( $e ) )
				);
			}
		};
	}
}
