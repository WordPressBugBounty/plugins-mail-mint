<?php
/**
 * Bridges the agent loop to the WordPress Abilities registry.
 *
 * The copilot and the MCP server share one tool surface: the abilities. The
 * copilot sees the abilities under its host's prefixes. WP_Ability::execute()
 * validates the input and runs the permission callback (which the policy
 * gate wraps) as the logged-in user.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Agent;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Audit\ActivityLog;
use GetWPF\AICore\Policy\Gate;
use GetWPF\AICore\Policy\Policy;
use GetWPF\AICore\Policy\Tiers;
use GetWPF\AICore\Security\Redactor;
use GetWPF\AICore\Settings\Settings;
use GetWPF\AICore\Toolsets\Registry;

/**
 * Tool listing and execution for the copilot.
 */
final class ToolGateway {

	/**
	 * Cap on one tool result fed back to the model.
	 */
	const RESULT_CHAR_LIMIT = 12000;

	/**
	 * Read tools whose answer depends on state the turn itself changes.
	 */
	const NO_CACHE = array( 'getwpf/load-toolset', 'getwpf/list-toolsets', 'getwpf/get-site-context' );

	/**
	 * Tool definitions sent to the model: the tools of the active toolsets
	 * (always-on, preloaded for the conversation context, loaded by the
	 * model) that the current user may call, sorted by name so the prompt
	 * prefix stays stable for provider caching. Tools the policy turns off
	 * fail check_permissions() and are left out.
	 *
	 * @param Host       $host         Host.
	 * @param array|null $conversation Conversation row (null: every owned tool).
	 * @return array {name, label, description, input_schema, destructive, annotations}
	 */
	public static function definitions( Host $host, $conversation = null ): array {
		return Gate::withClient(
			Policy::CLIENT_COPILOT,
			static function () use ( $host, $conversation ) {
				if ( ! function_exists( 'wp_get_abilities' ) ) {
					$fallback = $host->fallbackTools();
					return is_array( $fallback ) ? array_values( $fallback ) : array();
				}

				$wanted = null;
				if ( is_array( $conversation ) ) {
					$wanted   = array();
					$registry = Registry::instance();
					foreach ( self::activeToolsets( $host, $conversation ) as $id ) {
						$toolset = $registry->get( $id );
						foreach ( $toolset ? $toolset['abilities'] : array() as $name ) {
							$wanted[ $name ] = true;
						}
					}
				}

				$definitions = array();
				foreach ( wp_get_abilities() as $ability ) {
					$name = $ability->get_name();
					if ( null !== $wanted ) {
						// The host's tools that no toolset lists can't be
						// loaded, so they are always sent.
						$unlisted = null === Registry::instance()->toolsetOf( $name ) && ! Registry::instance()->isHidden( $name ) && self::ownsByPrefix( $host, $name );
						if ( ( ! isset( $wanted[ $name ] ) && ! $unlisted ) || ! self::owns( $host, $name ) ) {
							continue;
						}
					} elseif ( ! self::owns( $host, $name ) ) {
						continue;
					}
					if ( true !== $ability->check_permissions( array() ) ) {
						continue;
					}
					$annotations   = $ability->get_meta_item( 'annotations', array() );
					$annotations   = is_array( $annotations ) ? $annotations : array();
					$definitions[] = array(
						'name'         => $name,
						'label'        => method_exists( $ability, 'get_label' ) ? $ability->get_label() : $name,
						'description'  => $ability->get_description(),
						'input_schema' => ResultShaper::schema( $name, Schema::normalize( $ability->get_input_schema() ) ),
						'destructive'  => ! empty( $annotations['destructive'] ),
						'annotations'  => array_keys( array_filter( $annotations ) ),
					);
				}
				usort(
					$definitions,
					static function ( $a, $b ) {
						return strcmp( $a['name'], $b['name'] );
					}
				);
				return $definitions;
			}
		);
	}

	/**
	 * Toolsets active in a conversation: always-on ones, the ones its
	 * context preloads, and the ones loaded during it. Sorted.
	 *
	 * @param Host  $host         Host.
	 * @param array $conversation Conversation row.
	 * @return string[]
	 */
	public static function activeToolsets( Host $host, array $conversation ): array {
		$registry = Registry::instance();
		$ids      = $registry->preloadFor( $host->source(), (string) ( isset( $conversation['context_type'] ) ? $conversation['context_type'] : '' ) );
		$loaded   = isset( $conversation['toolsets'] ) && is_array( $conversation['toolsets'] )
			? $conversation['toolsets']
			: ( Session::conversationId() === (int) ( isset( $conversation['id'] ) ? $conversation['id'] : 0 ) ? Session::loadedToolsets() : array() );
		foreach ( $loaded as $id ) {
			if ( $registry->get( (string) $id ) ) {
				$ids[] = (string) $id;
			}
		}
		$ids = array_values( array_unique( $ids ) );
		sort( $ids );
		return $ids;
	}

	/**
	 * Whether a call must wait for the user's approval.
	 *
	 * @param Host   $host Host.
	 * @param string $name Tool.
	 * @return bool
	 */
	public static function requiresConfirmation( Host $host, string $name ): bool {
		if ( in_array( $name, $host->alwaysConfirm(), true ) ) {
			return true;
		}
		if ( ! self::owns( $host, $name ) ) {
			return false; // Not this copilot's tool: execute() refuses it.
		}
		$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( $name ) : null;
		if ( ! $ability ) {
			$fallback = $host->fallbackTools();
			foreach ( is_array( $fallback ) ? $fallback : array() as $tool ) {
				if ( isset( $tool['name'] ) && $name === $tool['name'] ) {
					return ! empty( $tool['destructive'] );
				}
			}
			// Unknown tool: execute() refuses it, nothing to approve.
			return false;
		}
		$mode = Gate::withClient(
			Policy::CLIENT_COPILOT,
			static function () use ( $ability ) {
				return Gate::mode( $ability );
			}
		);
		if ( Policy::ASK === $mode ) {
			return true;
		}
		$annotations = $ability->get_meta_item( 'annotations', array() );
		return is_array( $annotations ) && ! empty( $annotations['destructive'] );
	}

	/**
	 * Run a tool as the current user.
	 *
	 * @param Host   $host      Host.
	 * @param string $name      Tool.
	 * @param array  $arguments Arguments.
	 * @return array{content: string, is_error: bool}
	 */
	public static function execute( Host $host, string $name, array $arguments ): array {
		return Gate::withClient(
			Policy::CLIENT_COPILOT,
			static function () use ( $host, $name, $arguments ) {
				return self::run( $host, $name, $arguments );
			}
		);
	}

	/**
	 * Whether an ability carries the destructive annotation.
	 *
	 * @param string $name Tool.
	 * @return bool
	 */
	public static function annotatedDestructive( string $name ): bool {
		$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( $name ) : null;
		if ( ! is_object( $ability ) || ! method_exists( $ability, 'get_meta_item' ) ) {
			return false;
		}
		$annotations = $ability->get_meta_item( 'annotations', array() );
		return is_array( $annotations ) && ! empty( $annotations['destructive'] );
	}

	/**
	 * Whether a tool name belongs to the host.
	 *
	 * @param Host   $host Host.
	 * @param string $name Tool.
	 * @return bool
	 */
	public static function owns( Host $host, string $name ): bool {
		if ( 0 === strpos( $name, 'getwpf/' ) || self::ownsByPrefix( $host, $name ) ) {
			return true;
		}
		if ( null === Registry::instance()->toolsetOf( $name ) ) {
			return false;
		}
		// Every registered toolset serves every copilot, unless this plugin's
		// tool scope is "own" (Settings → per plugin → Tool scope).
		return ! self::ownScope( $host );
	}

	/**
	 * Whether the host is limited to its own tools (plus the shared getwpf/ ones).
	 *
	 * @param Host $host Host.
	 * @return bool
	 */
	public static function ownScope( Host $host ): bool {
		$config = Settings::pluginConfig( $host->source() );
		return isset( $config['tool_scope'] ) && 'own' === $config['tool_scope'];
	}

	/**
	 * Whether a tool name has one of the host's prefixes.
	 *
	 * @param Host   $host Host.
	 * @param string $name Tool.
	 * @return bool
	 */
	private static function ownsByPrefix( Host $host, string $name ): bool {
		foreach ( $host->toolPrefixes() as $prefix ) {
			if ( '' !== $prefix && 0 === strpos( $name, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Execute inside the copilot client.
	 *
	 * @param Host   $host      Host.
	 * @param string $name      Tool.
	 * @param array  $arguments Arguments.
	 * @return array{content: string, is_error: bool}
	 */
	private static function run( Host $host, string $name, array $arguments ): array {
		if ( function_exists( 'wp_get_ability' ) ) {
			$ability = wp_get_ability( $name );
			if ( ! $ability || ! self::owns( $host, $name ) ) {
				$host->onToolFailed( $name, 'unknown_tool' );
				return array(
					'content'  => sprintf( 'Unknown tool "%s".', $name ),
					'is_error' => true,
				);
			}
			// Say why when the policy turns the tool off; WP_Ability::execute()
			// would only report a generic permission error.
			if ( Policy::OFF === Gate::mode( $ability ) ) {
				$refusal = Gate::refusal( $name, Gate::client() );
				$host->onToolFailed( $name, $refusal->get_error_code() );
				// The ability never runs, so the activity log hooks would not see the call.
				ActivityLog::record(
					array(
						'tool'       => $name,
						'mode'       => 'refused',
						'args'       => $arguments,
						'status'     => 'error',
						'error_code' => $refusal->get_error_code(),
					)
				);
				return self::errorResult( $refusal );
			}
			$schema    = $ability->get_input_schema();
			$prepared  = ResultShaper::arguments( $arguments, is_array( $schema ) ? $schema : array(), $name );
			$arguments = $prepared['arguments'];
			$fields    = $prepared['fields'];

			// The same read with the same arguments in this turn: reuse it.
			$cache_key = self::cacheKey( $ability, $name, $arguments, $fields );
			if ( '' !== $cache_key ) {
				$cached = get_transient( $cache_key );
				if ( is_string( $cached ) ) {
					return array(
						'content'  => $cached,
						'is_error' => false,
					);
				}
			}

			$result = $ability->execute( $arguments );
			self::invalidateReads( $ability );
			// The model called a tool it was not sent (it knew the name):
			// load its toolset so the tool stays available.
			$toolset = Registry::instance()->toolsetOf( $name );
			$always  = $toolset ? ! empty( Registry::instance()->get( $toolset )['always'] ) : true;
			if ( ! $always && Session::conversationId() && ! in_array( $toolset, Session::loadedToolsets(), true ) ) {
				Session::loadToolsets( array( $toolset ) );
			}
		} else {
			$fields    = array();
			$cache_key = '';
			try {
				$result = $host->fallbackExecute( $name, $arguments );
			} catch ( \Throwable $e ) {
				$result = new \WP_Error( 'tool_exception', $e->getMessage() );
			}
			if ( null === $result ) {
				return array(
					'content'  => sprintf( 'Unknown tool "%s".', $name ),
					'is_error' => true,
				);
			}
		}

		if ( is_wp_error( $result ) ) {
			// Secrets never reach the model, logs or error output.
			$result = Redactor::error( $result );
			$host->onToolFailed( $name, (string) $result->get_error_code() );
			return self::errorResult( $result );
		}

		// Secrets (API keys, passwords, tokens) never reach the model or the logs.
		$result    = Redactor::redact( $result );
		$arguments = Redactor::redact( $arguments );

		$encoded = ResultShaper::encode( ResultShaper::project( $result, $fields ), self::RESULT_CHAR_LIMIT );
		if ( '' !== $cache_key ) {
			set_transient( $cache_key, $encoded, 10 * MINUTE_IN_SECONDS );
		}

		$host->onToolExecuted( $name, is_array( $arguments ) ? $arguments : array(), $result );

		return array(
			'content'  => $encoded,
			'is_error' => false,
		);
	}

	/**
	 * Transient key of a cacheable read in this turn, or ''.
	 *
	 * @param object $ability   Ability.
	 * @param string $name      Tool.
	 * @param array  $arguments Arguments.
	 * @param array  $fields    Requested fields.
	 * @return string
	 */
	private static function cacheKey( $ability, string $name, array $arguments, array $fields ): string {
		$turn = Session::turnKey();
		if ( '' === $turn || Policy::TIER_READ !== Tiers::of( $ability ) || in_array( $name, self::NO_CACHE, true ) ) {
			return '';
		}
		$generation = (int) get_transient( 'getwpf_ai_rcg_' . md5( $turn ) );
		return 'getwpf_ai_rc_' . md5( $turn . '|' . $generation . '|' . $name . '|' . wp_json_encode( $arguments ) . '|' . wp_json_encode( $fields ) );
	}

	/**
	 * A tool that may change data ran: earlier reads of this turn are stale.
	 *
	 * @param object $ability Ability.
	 * @return void
	 */
	private static function invalidateReads( $ability ) {
		$turn = Session::turnKey();
		if ( '' === $turn || Policy::TIER_READ === Tiers::of( $ability ) ) {
			return;
		}
		$key = 'getwpf_ai_rcg_' . md5( $turn );
		set_transient( $key, (int) get_transient( $key ) + 1, 10 * MINUTE_IN_SECONDS );
	}

	/**
	 * Tool result for an error.
	 *
	 * @param \WP_Error $error Error.
	 * @return array{content: string, is_error: bool}
	 */
	private static function errorResult( \WP_Error $error ): array {
		$body = array(
			'error'   => $error->get_error_code(),
			'message' => $error->get_error_message(),
		);
		$data = $error->get_error_data();
		if ( ! empty( $data ) ) {
			$body['data'] = $data;
		}
		return array(
			'content'  => (string) wp_json_encode( $body ),
			'is_error' => true,
		);
	}
}
