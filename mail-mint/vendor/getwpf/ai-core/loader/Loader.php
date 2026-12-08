<?php
/**
 * Version-negotiating loader for ai-core.
 *
 * FROZEN API. Whichever bundled copy is included first defines this class
 * for the whole request, so it may be an older copy than the one it boots.
 * Never remove or change the meaning of a public method or hook here; only
 * add. Everything else lives in src/ and is loaded from the winning copy.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore;

defined( 'ABSPATH' ) || exit;

if ( class_exists( __NAMESPACE__ . '\Loader', false ) ) {
	return;
}

/**
 * Picks the newest bundled ai-core copy and boots it once.
 */
final class Loader {

	/**
	 * Priority on plugins_loaded at which the winning copy boots.
	 */
	const BOOT_PRIORITY = 1;

	/**
	 * Registered copies: version => absolute path.
	 *
	 * @var array<string, string>
	 */
	private static $copies = array();

	/**
	 * Version that booted, or null before boot.
	 *
	 * @var string|null
	 */
	private static $booted = null;

	/**
	 * Error raised while booting the winning copy, or null.
	 *
	 * @var string|null
	 */
	private static $boot_error = null;

	/**
	 * Register one bundled copy. Call before plugins_loaded priority 1.
	 *
	 * A copy without src/Core.php is incomplete and is ignored, so a broken
	 * newer copy cannot beat a working older one. A copy registered after
	 * plugins_loaded has started (a late-loading plugin) boots right away
	 * instead of waiting for a priority that already ran.
	 *
	 * @param string $version Semantic version of the copy.
	 * @param string $path    Absolute path to the copy's root directory.
	 * @return void
	 */
	public static function register( $version, $path ) {
		$version = (string) $version;
		$path    = rtrim( (string) $path, '/\\' );

		if ( null !== self::$booted ) {
			// Registered too late to compete; the request already booted.
			return;
		}

		if ( ! is_readable( $path . '/src/Core.php' ) ) {
			return;
		}

		// Same version bundled twice: keep the first path, they are identical.
		if ( ! isset( self::$copies[ $version ] ) ) {
			self::$copies[ $version ] = $path;
		}

		if ( function_exists( 'did_action' ) && did_action( 'plugins_loaded' ) ) {
			self::boot();
			return;
		}

		if ( 1 === count( self::$copies ) && function_exists( 'add_action' ) ) {
			add_action( 'plugins_loaded', array( __CLASS__, 'boot' ), self::BOOT_PRIORITY );
		}
	}

	/**
	 * Boot the newest registered copy. Runs once per request.
	 *
	 * @return void
	 */
	public static function boot() {
		if ( null !== self::$booted || empty( self::$copies ) ) {
			return;
		}

		$version = self::latestVersion();
		$path    = self::$copies[ $version ];

		self::$booted = $version;

		if ( ! defined( 'GETWPF_AI_CORE_VERSION' ) ) {
			define( 'GETWPF_AI_CORE_VERSION', $version );
		}
		if ( ! defined( 'GETWPF_AI_CORE_PATH' ) ) {
			define( 'GETWPF_AI_CORE_PATH', $path );
		}

		spl_autoload_register(
			static function ( $class ) use ( $path ) {
				$prefix = __NAMESPACE__ . '\\';
				if ( 0 !== strpos( $class, $prefix ) ) {
					return;
				}
				$relative = substr( $class, strlen( $prefix ) );
				$file     = $path . '/src/' . str_replace( '\\', '/', $relative ) . '.php';
				if ( is_readable( $file ) ) {
					require $file;
				}
			}
		);

		try {
			Core::boot( $version, $path );
		} catch ( \Throwable $e ) {
			// Booted stays set: retrying a failing boot on every call would
			// only repeat the error. getwpf_ai/init does not fire, so
			// consumers see ai-core as unavailable instead of half-booted.
			self::$boot_error = $e->getMessage();
			if ( function_exists( 'error_log' ) ) {
				error_log( 'ai-core ' . $version . ' failed to boot: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
			return;
		}

		if ( function_exists( 'do_action' ) ) {
			/**
			 * Fires once ai-core has booted. Plugins hook their toolsets and
			 * providers from here on.
			 *
			 * @param string $version Booted ai-core version.
			 * @param string $path    Path of the booted copy.
			 */
			do_action( 'getwpf_ai/init', $version, $path );
		}
	}

	/**
	 * Highest registered version.
	 *
	 * @return string
	 */
	public static function latestVersion() {
		$versions = array_keys( self::$copies );
		usort( $versions, 'version_compare' );
		return (string) end( $versions );
	}

	/**
	 * Version that booted, or null if ai-core has not booted yet.
	 *
	 * @return string|null
	 */
	public static function bootedVersion() {
		return self::$booted;
	}

	/**
	 * Error message if the winning copy failed to boot, else null.
	 *
	 * @return string|null
	 */
	public static function bootError() {
		return self::$boot_error;
	}

	/**
	 * All registered copies (version => path), for diagnostics.
	 *
	 * @return array<string, string>
	 */
	public static function registeredCopies() {
		return self::$copies;
	}
}
