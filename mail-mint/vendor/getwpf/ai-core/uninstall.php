<?php
/**
 * Uninstall helper for ai-core data. Standalone: it works from a plugin's
 * uninstall.php, where the plugin (and ai-core) is not loaded.
 *
 * Usage, in a consumer plugin's uninstall.php:
 *
 *     require_once __DIR__ . '/vendor/getwpf/ai-core/uninstall.php';
 *     getwpf_ai_core_uninstall( plugin_basename( __DIR__ . '/my-plugin.php' ) );
 *
 * ai-core data (the shared settings with the encrypted API keys, circuit
 * breaker state and the network connection) is shared by every plugin that
 * bundles ai-core. It is deleted only when the plugin being uninstalled is
 * the last installed one that bundles ai-core.
 *
 * @package GetWPF\AICore
 */

if ( ! defined( 'ABSPATH' ) ) {
	return;
}

if ( ! function_exists( 'getwpf_ai_core_uninstall' ) ) {
	/**
	 * Delete ai-core data if no other installed plugin bundles ai-core.
	 *
	 * @param string $uninstalling Basename of the plugin being uninstalled, e.g. 'mail-mint/mail-mint.php'.
	 * @return bool Whether data was deleted.
	 */
	function getwpf_ai_core_uninstall( $uninstalling ) {
		if ( getwpf_ai_core_other_consumers( $uninstalling ) ) {
			return false;
		}

		if ( is_multisite() && function_exists( 'get_sites' ) ) {
			foreach ( get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			) as $site_id ) {
				switch_to_blog( $site_id );
				getwpf_ai_core_delete_site_data();
				restore_current_blog();
			}
			delete_site_option( 'getwpf_ai_network' );
		} else {
			getwpf_ai_core_delete_site_data();
		}

		return true;
	}

	/**
	 * Installed plugins, other than the one being uninstalled, that bundle ai-core.
	 *
	 * @param string $uninstalling Plugin basename being uninstalled.
	 * @return string[] Basenames.
	 */
	function getwpf_ai_core_other_consumers( $uninstalling ) {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$others = array();
		foreach ( array_keys( get_plugins() ) as $basename ) {
			if ( $basename === $uninstalling ) {
				continue;
			}
			$dir = dirname( $basename );
			if ( '.' !== $dir && file_exists( WP_PLUGIN_DIR . '/' . $dir . '/vendor/getwpf/ai-core/bootstrap.php' ) ) {
				$others[] = $basename;
			}
		}

		return $others;
	}

	/**
	 * Delete ai-core options of the current site.
	 *
	 * @return void
	 */
	function getwpf_ai_core_delete_site_data() {
		global $wpdb;

		delete_option( 'getwpf_ai_settings' );

		// Activity log table, its schema version and purge cron.
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}getwpf_ai_audit" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
		delete_option( 'getwpf_ai_audit_db' );
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}getwpf_ai_usage" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
		delete_option( 'getwpf_ai_usage_db' );
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}getwpf_ai_conversations" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}getwpf_ai_messages" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
		delete_option( 'getwpf_ai_conversations_db' );
		delete_option( 'getwpf_ai_conversation_migration' );
		delete_option( 'getwpf_ai_conversation_migration_lock' );
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( 'getwpf_ai_conversation_migrate' );
		}
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}getwpf_ai_snapshots" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
		delete_option( 'getwpf_ai_snapshots_db' );
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( 'getwpf_ai_privacy_purge' );
		}
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( 'getwpf_ai_audit_purge' );
		}

		// MCP: approval queue, client registry, digest, rate-limit buckets.
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}getwpf_ai_approvals" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
		delete_option( 'getwpf_ai_approvals_db' );
		delete_option( 'getwpf_ai_mcp_clients' );
		delete_option( 'getwpf_ai_approvals_email' );
		delete_option( 'getwpf_ai_approvals_email_last' );
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( 'getwpf_ai_approvals_cleanup' );
			wp_clear_scheduled_hook( 'getwpf_ai_approvals_digest' );
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_getwpf_ai_mcp_rl_' ) . '%', $wpdb->esc_like( '_transient_timeout_getwpf_ai_mcp_rl_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$names = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( 'getwpf_ai_circuit_' ) . '%'
			)
		);
		foreach ( (array) $names as $name ) {
			delete_option( $name );
		}
	}
}
