<?php
/**
 * Booted ai-core: wires the services of the winning copy.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore;

defined( 'ABSPATH' ) || exit;

/**
 * Entry point of the booted copy.
 */
final class Core {

	/**
	 * Booted version.
	 *
	 * @var string
	 */
	private static $version = '';

	/**
	 * Path of the booted copy.
	 *
	 * @var string
	 */
	private static $path = '';

	/**
	 * Called once by Loader::boot().
	 *
	 * @param string $version Booted version.
	 * @param string $path    Copy path.
	 * @return void
	 */
	public static function boot( $version, $path ) {
		self::$version = (string) $version;
		self::$path    = (string) $path;

		Settings\Migration::maybeRun();
		Security\Access::register();
		Audit\ActivityLog::register();
		Audit\Undo::register();
		Audit\AiCreated::register();
		Usage\Meter::register();
		Privacy\Privacy::register();
		Privacy\ConversationData::register();
		Policy\Taint::register();
		Security\UrlAllowlist::register();
		Agent\ConversationMigration::register();
		Abilities\Registrar::register();
		Mcp\Server::register();
		Mcp\Clients::register();
		Mcp\ListChanged::register();
		Mcp\Approvals::register();
		Mcp\Digest::register();
		Mcp\Catalog::register();
		Mcp\RateLimit::register();
		Admin\AgentsPage::register();
		add_filter( 'getwpf_ai/audit_client', array( Mcp\Clients::class, 'auditLabel' ) );

		add_action( 'rest_api_init', array( Rest\SettingsController::class, 'register' ) );
		add_action( 'rest_api_init', array( Rest\ActivityController::class, 'register' ) );
		add_action( 'rest_api_init', array( Rest\PolicyController::class, 'register' ) );
		add_action( 'rest_api_init', array( Rest\ConversationController::class, 'register' ) );
		add_action( 'rest_api_init', array( Rest\McpClientsController::class, 'register' ) );
		add_action( 'rest_api_init', array( Rest\ApprovalsController::class, 'register' ) );
	}

	/**
	 * Booted version.
	 *
	 * @return string
	 */
	public static function version() {
		return self::$version;
	}

	/**
	 * Path of the booted copy.
	 *
	 * @return string
	 */
	public static function path() {
		return self::$path;
	}
}
