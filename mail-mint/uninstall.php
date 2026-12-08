<?php
/**
 * Fired when the plugin is uninstalled.
 *
 * When populating this file, consider the following flow
 * of control:
 *
 * - This method should be static
 * - Check if the $_REQUEST content actually is the plugin name
 * - Run an admin referrer check to make sure it goes through authentication
 * - Verify the output of $_GET makes sense
 * - Repeat with other user roles. Best directly by using the links/query string parameters.
 * - Repeat things for multisite. Once for a single site in the network, once sitewide.
 *
 * This file may be updated more in future version of the Boilerplate; however, this is the
 * general skeleton and outline for how the file should work.
 *
 * For more information, see the following discussion:
 * https://github.com/tommcfarlin/WordPress-Plugin-Boilerplate/pull/123#issuecomment-28541913
 *
 * @link       http://rextheme.com/
 * @since      1.0.0
 *
 * @package    Mrm
 */

// If uninstall not called from WordPress, then exit.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once plugin_dir_path( __FILE__ ) . 'includes/DeletePluginData.php';

// Shared AI data (getwpf/ai-core): the AI connection and its encrypted API
// keys are shared with other plugins that bundle ai-core (e.g. WPFunnels).
// They are removed only when no other such plugin is installed.
if ( file_exists( __DIR__ . '/vendor/getwpf/ai-core/uninstall.php' ) ) {
	require_once __DIR__ . '/vendor/getwpf/ai-core/uninstall.php';
	if ( function_exists( 'getwpf_ai_core_uninstall' ) ) {
		getwpf_ai_core_uninstall( plugin_basename( __DIR__ . '/mail-mint.php' ) );
	}
}
