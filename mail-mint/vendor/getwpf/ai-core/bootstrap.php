<?php
/**
 * Entry point of one bundled ai-core copy.
 *
 * Each plugin that bundles ai-core loads this file (through Composer's
 * "files" autoload or a plain require). It does not load any ai-core class
 * by itself: it registers this copy's version and path with the Loader.
 * On plugins_loaded (priority 1) the Loader boots the newest registered copy
 * only, so two plugins bundling different versions never mix classes.
 *
 * @package GetWPF\AICore
 */

// Return, not exit: Composer tools (PHPUnit, PHPCS) load this file through
// vendor/autoload.php outside WordPress, and exit would kill them silently.
if ( ! defined( 'ABSPATH' ) ) {
	return;
}

// Another copy of ai-core may have loaded its Loader already (a copy not
// loaded through Composer is not de-duplicated by Composer's file ids).
// Compiling a second Loader.php would fatal, so only load it when missing.
if ( ! class_exists( 'GetWPF\\AICore\\Loader', false ) ) {
	require_once __DIR__ . '/loader/Loader.php';
}

\GetWPF\AICore\Loader::register( require __DIR__ . '/version.php', __DIR__ );
