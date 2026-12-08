<?php
/**
 * The plugin bootstrap file
 *
 * This file is read by WordPress to generate the plugin information in the plugin
 * admin area. This file also includes all of the dependencies used by the plugin,
 * registers the activation and deactivation functions, and defines a function
 * that starts the plugin.
 *
 * @link              https://getwpfunnels.com/email-marketing-automation-mail-mint/
 * @since             1.0.0
 * @package           MintEmail
 *
 * @wordpress-plugin
 * Plugin Name:       Email Marketing Automation - Mail Mint
 * Plugin URI:        https://getwpfunnels.com/email-marketing-automation-mail-mint/
 * Description:       Effortless 📧 email marketing automation tool to collect & manage leads, run email campaigns, and initiate basic email automation.
 * Version:           1.32.4

 * Author:            WPFunnels Team
 * Author URI:        https://getwpfunnels.com/
 * License:           GPL-2.0+
 * License URI:       http://www.gnu.org/licenses/gpl-2.0.txt
 * Text Domain:       mrm
 * Domain Path:       /languages
 */

use LinnoSDK\Telemetry\Client;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Currently plugin version.
 * Start at version 1.0.0 and use SemVer - https://semver.org
 * Rename this for your plugin and update it as you release new versions.
 */
define( 'MRM_VERSION', '1.32.4' );
define( 'MAILMINT', 'mailmint' );
define( 'MRM_DB_VERSION', '1.18.0' );
define( 'MINT_DEV_MODE', false );
define( 'MRM_PLUGIN_NAME', 'mrm' );
define( 'MRM_FILE', __FILE__ );
define( 'MRM_FILE_DIR', __DIR__ );
define( 'MRM_PLUGIN_URL', plugin_dir_url(__FILE__) );
define( 'MRM_DIR_PATH', plugin_dir_path( __FILE__ ) );
define( 'MAILMINT_BASE_NAME', plugin_basename( MRM_FILE ) );
define( 'MRM_UPLOAD_DIR', WP_CONTENT_DIR . '/uploads/mailmint/' );
define( 'MRM_UPLOAD_URL', WP_CONTENT_URL . '/uploads/mailmint/' );
define( 'MRM_IMPORT_DIR', WP_CONTENT_DIR . '/uploads/mailmint/import' );
define( 'MRM_DIR_URL', plugins_url( '/', __FILE__ ) );
define( 'MRM_ADMIN_EXTERNAL_JS_FOLDER', 'assets/admin/js/' );
define( 'MRM_ADMIN_EXTERNAL_CSS_FOLDER', 'assets/admin/css/' );
define( 'MRM_ADMIN_DIST_JS_FOLDER', 'assets/admin/dist/' );
define( 'MRM_ADMIN_DIST_CSS_FOLDER', 'assets/admin/dist/css/' );
if ( !defined( 'MAILMINT_ACTIVATE_SCHEDULE_CAMPAIGN' ) ) {
	define( 'MAILMINT_ACTIVATE_SCHEDULE_CAMPAIGN', 'mailmint_activate_schedule_campaign' );
}

if ( !defined( 'MAILMINT_SCHEDULE_EMAILS' ) ) {
	define( 'MAILMINT_SCHEDULE_EMAILS', 'mailmint_schedule_emails' );
}

if ( !defined( 'MAILMINT_SEND_SCHEDULED_EMAILS' ) ) {
	define( 'MAILMINT_SEND_SCHEDULED_EMAILS', 'mailmint_send_scheduled_emails' );
}

if ( ! defined( 'MRM_POSTHOG_API_KEY' ) ) {
	define( 'MRM_POSTHOG_API_KEY', 'phc_rw2FnQu3QoGOkJs4r0uLGH7WQf8PTM1TscVUheNKB4U' );
}

/*
 * Abandoned cart tracking.
 *
 * These values MUST stay byte-identical to the ones Mail Mint Pro defined up to 1.30.1.
 * At update time a site can hold thousands of Action Scheduler jobs queued by Pro against
 * these exact hook names and group; Free's handlers execute them after the handover.
 */
if ( !defined( 'ABANDONED_CART_SCHEDULER' ) ) {
	define( 'ABANDONED_CART_SCHEDULER', 'mint_abandoned_cart_scheduler' );
}

if ( !defined( 'CART_CREATION_SCHEDULER' ) ) {
	define( 'CART_CREATION_SCHEDULER', 'mint_cart_creation_scheduler' );
}

if ( !defined( 'MINT_ABANDONED_CART_GROUP' ) ) {
	define( 'MINT_ABANDONED_CART_GROUP', 'mint_abandoned_cart' );
}

// Automation trigger actions.
if ( !defined( 'MINT_TRIGGER_AUTOMATION' ) ) {
	define( 'MINT_TRIGGER_AUTOMATION', 'mint_trigger_automation' );
}

if ( !defined( 'MINT_PROCESS_AUTOMATION' ) ) {
	define( 'MINT_PROCESS_AUTOMATION', 'mint_process_automation_data' );
}

if ( !defined( 'MINT_PROCESS_SEQUENCE' ) ) {
	define( 'MINT_PROCESS_SEQUENCE', 'mint_process_sequence' );
}

if ( !defined( 'MINT_AUTOMATION_GROUP' ) ) {
	define( 'MINT_AUTOMATION_GROUP', 'mint_automation' );
}

if ( !defined( 'MINT_AUTOMATION_AFTER_DOUBLE_OPTIN' ) ) {
	define( 'MINT_AUTOMATION_AFTER_DOUBLE_OPTIN', 'mint_automation_after_double_optin' );
}

if ( !defined( 'MINT_AUTOMATION_AFTER_EMAIL_OPEN' ) ) {
	define( 'MINT_AUTOMATION_AFTER_EMAIL_OPEN', 'mint_automation_after_email_open' );
}

if ( !defined( 'MINT_AUTOMATION_AFTER_EMAIL_CLICK' ) ) {
	define( 'MINT_AUTOMATION_AFTER_EMAIL_CLICK', 'mint_automation_after_email_click' );
}

/**
 * The code that runs during plugin activation.
 * This action is documented in includes/MrmActivator.php
 */
function activate_mrm( $network_wide ) {
	require_once plugin_dir_path( __FILE__ ) . 'includes/MrmActivator.php';

	if ( is_multisite() && $network_wide ) {
		$sites = get_sites( array( 'number' => 0 ) );
		foreach ( $sites as $site ) {
			MrmActivator::activate_for_blog( $site->blog_id );
		}
	} else {
		MrmActivator::activate();
	}
}

/**
 * The code that runs during plugin deactivation.
 * This action is documented in includes/MrmDeactivator.php
 */
function deactivate_mrm() {
	require_once plugin_dir_path( __FILE__ ) . 'includes/MrmDeactivator.php';
	MrmDeactivator::deactivate();
}

register_activation_hook( __FILE__, 'activate_mrm' );
register_deactivation_hook( __FILE__, 'deactivate_mrm' );

/**
 * Declare compatibility with WooCommerce High-Performance Order Storage (HPOS).
 *
 * Order-touching code (abandoned-cart tracking's new-order cleanup) already reads
 * orders through the CRUD API rather than raw postmeta, so it works under HPOS as-is;
 * this just tells WooCommerce that was verified so the "not tested" notice doesn't show.
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__ );
		}
	}
);

/**
 * Create Mail Mint tables and settings when a new subsite is added to the network.
 * Only runs when the plugin is network-activated.
 */
function mailmint_setup_new_site( $new_site ) {
	if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	if ( ! is_plugin_active_for_network( MAILMINT_BASE_NAME ) ) {
		return;
	}
	require_once plugin_dir_path( MRM_FILE ) . 'includes/MrmActivator.php';
	MrmActivator::activate_for_blog( $new_site->blog_id );
}
add_action( 'wp_initialize_site', 'mailmint_setup_new_site' );

/**
 * The core plugin class that is used to define internationalization,
 * admin-specific hooks, and public-facing site hooks.
 */
require plugin_dir_path( __FILE__ ) . 'includes/MailMint.php';

/**
 * Begins execution of the plugin.
 *
 * Since everything within the plugin is registered via hooks,
 * then kicking off the plugin from this point in the file does
 * not affect the page life cycle.
 *
 * @since 1.0.0
 * @since 1.10.0 Use MM instead of run_mrm for better coding experiences.
 */
function MM() {
	return MailMint::instance();
}
MM();

/**
 * Wire up the version-check and self-healing hooks so that:
 * - On a subsite that never got tables (multisite), they are created on the
 *   next request without any manual re-activation.
 * - Plugin updates trigger the DB migration path automatically.
 *
 * MrmActivator::init() was always designed for this purpose but was never
 * called from the bootstrap.
 */
require_once plugin_dir_path( __FILE__ ) . 'includes/MrmActivator.php';
MrmActivator::init();

if ( ! function_exists( 'init_mail_mint_telemetry' ) ) {
	/**
	 * Initialize the Linno Telemetry SDK client and register event triggers.
	 *
	 * Registers declarative hook-to-event mappings for onboarding completion,
	 * AHA moment (first campaign sent), and recurring feature usage events.
	 * Plugin activation and deactivation events are handled natively by the SDK.
	 *
	 * @return void
	 * @since 1.21.0
	 */
	function init_mail_mint_telemetry() {
		$client = new Client(
			array(
				'pluginFile' => __FILE__,
				'slug'       => 'mail-mint',
				'pluginName' => 'Mail Mint',
				'version'    => MRM_VERSION,
				'driver'     => 'posthog',
				'driver_config'  => array(
                    'host'    => 'https://eu.i.posthog.com',
                    'api_key' => MRM_POSTHOG_API_KEY,
                ),
				'review_prompt' => array(
					'webhook'              => 'https://getwpfunnels.com/wp-json/mrm/v1/form/44/webhook/receive?token=b553ed8f2d6f9ff1612b4fe79c19ff9ee8a30c170eb547f1aba9376eb7ac8039',
					'min_feedback_length'  => 50,
					'snooze_schedule'      => array( 7, 30, 90 ),
					'nps_question'         => 'How likely are you to recommend Mail Mint to your friends or colleagues?',
					'low_score_threshold'  => 7,
					'review_url'           => 'https://wordpress.org/support/plugin/mail-mint/reviews/#new-post',
					'support_url'          => 'https://getwpfunnels.com/support/',
					'privacy_url'          => 'https://getwpfunnels.com/privacy-policy/',
					'installed_option_key' => 'mailmint_install_timestamp',
					'position'             => 'bottom-right',
					'allowed_screens'      => array(
						'toplevel_page_mrm-admin',
						'mail-mint_page_mrm-admin',
					),
				),
			)
		);

		/*
		 * AHA moments: each is sent once per site. The SDK's `aha` trigger sends
		 * activation/aha_reached on every hook call (it only dedupes check_callback
		 * triggers), so "first_*" indicators were sent for every campaign, form,
		 * automation, import and campaign email step. They are wired here instead,
		 * gated with the SDK's own "event sent" flag. The flag is only set once the
		 * site has opted in, so a later opt-in still gets the first occurrence.
		 */
		$aha_triggers = array(
			'first_campaign_sent'       => array(
				'hook' => 'mailmint_campaign_email_sent',
			),
			'first_campaign_created'    => array(
				'hook'     => 'mailmint_campaign_created',
				'callback' => function ( $campaign_id ) {
					return array( 'campaign_id' => (int) $campaign_id );
				},
			),
			'contacts_imported'         => array(
				'hook'     => 'mailmint_contacts_imported',
				'callback' => function ( $count, $source ) {
					return array(
						'count'  => (int) $count,
						'source' => sanitize_text_field( $source ),
					);
				},
			),
			'first_form_created'        => array(
				'hook'     => 'mailmint_first_form_created',
				'callback' => function ( $form_id ) {
					return array( 'form_id' => (int) $form_id );
				},
			),
			'first_automation_created'  => array(
				'hook'     => 'mailmint_automation_created',
				'callback' => function ( $automation_id, $trigger_name ) {
					return array(
						'automation_id' => (int) $automation_id,
						'trigger_type'  => sanitize_text_field( $trigger_name ),
					);
				},
			),
			'wpfunnels_connected'       => array(
				'hook' => 'mailmint_wpfunnels_connected',
			),
			'woocommerce_connected'     => array(
				'hook' => 'mailmint_woocommerce_connected',
			),
		);

		$client->define_triggers(
			array(
				'onboarding' => array(
					'hook'     => 'mailmint_setup_wizard_complete',
					'callback' => function ( $goal ) {
						return array( 'goal' => sanitize_text_field( $goal ) );
					},
				),
			)
		);

		foreach ( $aha_triggers as $indicator => $aha ) {
			add_action(
				$aha['hook'],
				function ( ...$args ) use ( $client, $indicator, $aha ) {
					if ( 'yes' !== $client->get_optin_state() || $client->has_sent_event( 'aha_reached_' . $indicator ) ) {
						return;
					}

					$properties = isset( $aha['callback'] ) ? call_user_func_array( $aha['callback'], $args ) : array();
					$client->track_kui( $indicator, is_array( $properties ) ? $properties : array() );
					$client->mark_event_sent( 'aha_reached_' . $indicator );
				},
				10,
				10
			);
		}

		/**
		 * Send a feature_used event at most once per week, per site. Every
		 * retention/feature_used event goes through this gate.
		 *
		 * Most of these hooks fire on public, concurrent web requests (automation triggers
		 * such as email opens, opt-in form submissions, contact saves). A plain
		 * get_option/compare/update_option gate is NOT atomic: at each week boundary
		 * a burst of concurrent requests all read the stale timestamp before any of
		 * them writes the new one, so they all pass the gate and emit duplicate
		 * events — inflating the telemetry (PostHog) volume.
		 *
		 * To prevent this we claim the weekly slot with a single conditional UPDATE.
		 * MySQL serialises concurrent UPDATEs on the same row, so exactly one request
		 * can flip the timestamp (affected rows = 1) and send; every other concurrent
		 * request matches 0 rows and bails. The "unique user" in telemetry is the
		 * stable per-site profile id, so this is one event per unique user per week.
		 *
		 * @param string $feature     Feature name passed to track_feature_used().
		 * @param string $option_key  Per-feature gate option storing the last-sent time.
		 * @param array  $properties  Event properties.
		 * @return void
		 */
		$send_weekly_feature_used = function ( $feature, $option_key, $properties ) use ( $client ) {
			global $wpdb;

			// These hooks sit on hot public paths (email opens/clicks, form submits).
			// Bail before touching the database when the site hasn't opted in:
			// track_feature_used() would drop the event anyway.
			if ( 'yes' !== $client->get_optin_state() ) {
				return;
			}

			$now       = time();
			$threshold = $now - WEEK_IN_SECONDS;

			// Fast path: already sent this week. Skips the write for almost every call;
			// a stale read just falls through to the atomic claim below.
			if ( (int) get_option( $option_key, 0 ) >= $threshold ) {
				return;
			}

			// Ensure the row exists so the conditional UPDATE below has something to
			// claim. add_option is a no-op (returns false) if it already exists, so any
			// timestamp written by a previous send is preserved.
			add_option( $option_key, '0', '', false );

			// Atomically claim the send slot: only one concurrent request can match the
			// WHERE clause and flip the value; the rest affect 0 rows and skip.
			$claimed = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->options} SET option_value = %d WHERE option_name = %s AND option_value < %d",
					$now,
					$option_key,
					$threshold
				)
			); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- atomic claim; the options API check-then-set is racy under concurrency.

			if ( empty( $claimed ) ) {
				return; // Already sent this week, or another request won the slot.
			}

			// Keep the options cache in sync with the value we just wrote directly.
			wp_cache_delete( $option_key, 'options' );

			$client->track_feature_used( $feature, $properties );
		};

		/*
		 * Admin- and AI-driven retention signals. Each was sent on every use (every
		 * campaign email step, import, AI chat...), so they share the weekly gate:
		 * one retention/feature_used event per feature per site per week. The
		 * properties describe the occurrence that opened the week.
		 */
		$weekly_features = array(
			// campaign_sent — a campaign email step finished sending.
			'campaign_sent'                => array(
				'hook'     => 'mailmint_campaign_email_sent',
				'callback' => function ( $campaign_id ) {
					return array( 'campaign_id' => (int) $campaign_id );
				},
			),
			// contacts_imported — a bulk import finished.
			'contacts_imported'            => array(
				'hook'     => 'mailmint_contacts_imported',
				'callback' => function ( $count, $source = '' ) {
					return array(
						'source' => sanitize_text_field( (string) $source ),
						'count'  => (int) $count,
					);
				},
			),
			// one_off_email_sent — a single email sent to one contact (AI copilot / MCP email tool).
			'one_off_email_sent'           => array(
				'hook' => 'mailmint_one_off_email_sent',
			),
			// ai_conversation_started — the AI assistant was opened for real work.
			'ai_conversation_started'      => array(
				'hook'     => 'mailmint_ai_conversation_started',
				'callback' => function ( $conversation_id, $context_type = '' ) {
					return array( 'context_type' => sanitize_key( (string) $context_type ) );
				},
			),
			// split_test_created — A/B test campaign created (Pro).
			'split_test_created'           => array(
				'hook' => 'mailmint_pro_split_test_created',
			),
			// custom_field_added — contact data model extended.
			'custom_field_added'           => array(
				'hook' => 'mailmint_custom_field_added',
			),
			// recurring_campaign_scheduled — a recurring campaign saved or resumed in the admin.
			'recurring_campaign_scheduled' => array(
				'hook' => 'mailmint_process_recurring_campaign',
			),
		);

		foreach ( $weekly_features as $feature => $config ) {
			add_action(
				$config['hook'],
				function ( ...$args ) use ( $send_weekly_feature_used, $feature, $config ) {
					$properties = isset( $config['callback'] ) ? call_user_func_array( $config['callback'], $args ) : array();
					$send_weekly_feature_used(
						$feature,
						'mail-mint_telemetry_' . $feature . '_last_sent',
						is_array( $properties ) ? $properties : array()
					);
				},
				10,
				10
			);
		}

		// automation_triggered — fires on every automation execution, incl. email-open triggers.
		add_action(
			MINT_TRIGGER_AUTOMATION,
			function ( $data ) use ( $send_weekly_feature_used ) {
				$send_weekly_feature_used(
					'automation_triggered',
					'mail-mint_telemetry_automation_triggered_last_sent',
					array(
						'trigger_name'   => isset( $data['trigger_name'] ) ? $data['trigger_name'] : '',
						'connector_name' => isset( $data['connector_name'] ) ? $data['connector_name'] : '',
					)
				);
			},
			10,
			1
		);

		// form_submission_received — fires per visitor opt-in form submission.
		add_action(
			'mailmint_after_form_submit',
			function ( $form_id ) use ( $send_weekly_feature_used ) {
				$send_weekly_feature_used(
					'form_submission_received',
					'mail-mint_telemetry_form_submission_received_last_sent',
					array( 'form_id' => (int) $form_id )
				);
			},
			10,
			1
		);

		// contacts_added — fires per contact create/update.
		add_action(
			'mailmint_contacts_saved',
			function ( $contact_id ) use ( $send_weekly_feature_used ) {
				$send_weekly_feature_used(
					'contacts_added',
					'mail-mint_telemetry_contacts_added_last_sent',
					array( 'contact_id' => $contact_id )
				);
			},
			10,
			1
		);

		// cart_abandoned — fires when a WooCommerce cart is marked as abandoned.
		add_action(
			'mailmint_after_cart_abandoned',
			function ( $abandoned_id ) use ( $send_weekly_feature_used ) {
				$send_weekly_feature_used(
					'cart_abandoned',
					'mail-mint_telemetry_cart_abandoned_last_sent',
					array( 'abandoned_id' => (int) $abandoned_id )
				);
			},
			10,
			1
		);

		/*
		 * Weekly "value delivered" signals for retention: is Mail Mint actually
		 * producing results on this site this week? All fire on subscriber or
		 * cron traffic, so they share the weekly gate. No contact data is sent.
		 */

		// email_opened — a subscriber opened a Mail Mint email.
		add_action(
			'mailmint_after_email_open',
			function () use ( $send_weekly_feature_used ) {
				$send_weekly_feature_used( 'email_opened', 'mail-mint_telemetry_email_opened_last_sent', array() );
			}
		);

		// email_clicked — a subscriber clicked a link in a Mail Mint email.
		add_action(
			'mailmint_after_email_click',
			function () use ( $send_weekly_feature_used ) {
				$send_weekly_feature_used( 'email_clicked', 'mail-mint_telemetry_email_clicked_last_sent', array() );
			}
		);

		// cart_recovered — an abandoned WooCommerce cart turned into an order.
		// Free (1.31+) passes ( $cart, $order, $source, $closed ); older Pro passes ( $data ).
		add_action(
			'mailmint_after_abandoned_cart_recovered',
			function ( ...$args ) use ( $send_weekly_feature_used ) {
				$source = isset( $args[2] ) && is_string( $args[2] ) ? sanitize_key( $args[2] ) : 'unknown';
				$send_weekly_feature_used( 'cart_recovered', 'mail-mint_telemetry_cart_recovered_last_sent', array( 'source' => $source ) );
			},
			10,
			4
		);

		// automation_email_sent — an automation delivered an email (only when the send succeeded).
		add_action(
			'mailmint_after_automation_send_mail',
			function ( $automation_id, $email = '', $is_sent = false ) use ( $send_weekly_feature_used ) {
				if ( ! $is_sent ) {
					return;
				}
				$send_weekly_feature_used( 'automation_email_sent', 'mail-mint_telemetry_automation_email_sent_last_sent', array() );
			},
			10,
			3
		);

		// double_optin_confirmed — a contact confirmed their subscription.
		add_action(
			'mailmint_after_confirm_double_optin',
			function () use ( $send_weekly_feature_used ) {
				$send_weekly_feature_used( 'double_optin_confirmed', 'mail-mint_telemetry_double_optin_confirmed_last_sent', array() );
			}
		);

		// recurring_campaign_run — a scheduled recurring campaign occurrence ran (Pro, Action Scheduler).
		// Literal hook name: Pro defines MAILMINT_RECURRING_CAMPAIGN_SCHEDULE after Free loads.
		add_action(
			'mailmint_recurring_schedule',
			function () use ( $send_weekly_feature_used ) {
				$send_weekly_feature_used( 'recurring_campaign_run', 'mail-mint_telemetry_recurring_campaign_run_last_sent', array() );
			}
		);

		// link_triggered — a Pro link trigger was clicked by a known contact.
		add_action(
			'mailmint_link_triggered',
			function () use ( $send_weekly_feature_used ) {
				$send_weekly_feature_used( 'link_triggered', 'mail-mint_telemetry_link_triggered_last_sent', array() );
			}
		);

		// incoming_webhook_received — a Pro incoming webhook created or updated a contact.
		add_action(
			'mint_after_incoming_webhook',
			function () use ( $send_weekly_feature_used ) {
				$send_weekly_feature_used( 'incoming_webhook_received', 'mail-mint_telemetry_incoming_webhook_received_last_sent', array() );
			}
		);

		/*
		 * Workaround for linno/telemetry's daily queue flush: it sends every queued
		 * row and deletes them only after the last one, so on a large backlog the
		 * request times out, nothing is deleted, and the same rows are re-sent every
		 * day. Shrink our backlog just before the flush (priority 10) so it always
		 * finishes.
		 *
		 * shortcut: reaches into the SDK's queue table, remove once linno/telemetry
		 * deletes rows as it sends them.
		 */
		add_action(
			$client->get_cron_hook(),
			function () use ( $client ) {
				global $wpdb;

				$table = $wpdb->prefix . 'linno_telemetry_queue';
				$slug  = $client->get_slug();

				// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- SDK-owned table with no API for this; table name is built from $wpdb->prefix.
				if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
					return;
				}

				// Drop stale rows. The column holds site-local time, so the cutoff is off
				// by the UTC offset at most, which does not matter for a 7-day window.
				$wpdb->query(
					$wpdb->prepare(
						"DELETE FROM {$table} WHERE plugin_slug = %s AND timestamp < %s",
						$slug,
						gmdate( 'Y-m-d H:i:s', time() - WEEK_IN_SECONDS )
					)
				);

				// Keep only the newest 50 rows: find the 51st newest and delete it and everything older.
				$overflow_id = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT id FROM {$table} WHERE plugin_slug = %s ORDER BY id DESC LIMIT 1 OFFSET 50",
						$slug
					)
				);

				if ( $overflow_id ) {
					$wpdb->query(
						$wpdb->prepare(
							"DELETE FROM {$table} WHERE plugin_slug = %s AND id <= %d",
							$slug,
							$overflow_id
						)
					);
				}
				// phpcs:enable
			},
			5
		);

		/**
		 * Sync consent state independently when user accepts tracking consent.
		 *
		 * Registered as a separate callback from the setup trigger per FR-007.
		 * Calls set_optin_state('yes') to write consent to both the global
		 * linno_telemetry_allow_tracking and plugin-specific mail-mint_allow_tracking options.
		 *
		 * @since 1.21.0
		 */
		add_action(
			'mailmint_after_accept_consent',
			function () use ( $client ) {
				$client->set_optin_state( 'yes' );
			}
		);

		/**
		 * Update tracking consent from the General Settings page.
		 *
		 * Fired by TrackingSettingController::create_or_update() with either 'yes'
		 * or 'no', allowing the SDK to write to both linno_telemetry_allow_tracking
		 * and mail-mint_allow_tracking in a single call.
		 *
		 * @since 1.0.0
		 */
		add_action(
			'mailmint_tracking_consent_changed',
			function ( $state ) use ( $client ) {
				$client->set_optin_state( $state );
			}
		);

		/*
		 * Product activity trail: every screen and REST action, sent daily for
		 * opted-in sites and at deactivation for every site.
		 */
		\Mint\MRM\Internal\Tracking\ActivityTrail::init( $client );

		// Replace generic SDK deactivation reasons with mail mint specific ones.
        add_filter( 'mail-mint_telemetry_deactivation_reasons', function( $reasons ) {
			return [
				[
					'id'   => 'smtp-email-sending-issue',
					'text' => __( 'Emails are not sending', 'mrm' ),
					'icon' => '<svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z" stroke="#3B86FF" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/><path d="M22 6l-10 7L2 6" stroke="#3B86FF" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>',
				],
				[
					'id'   => 'too-complex-to-use',
					'text' => __( 'Too complex to get started', 'mrm' ),
					'icon' => '<svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none"><rect x="3" y="3" width="18" height="18" rx="3" stroke="#3B86FF" stroke-width="2"/><path d="M9 9h6M9 12h4" stroke="#3B86FF" stroke-width="2" stroke-linecap="round"/></svg>',
				],
				[
					'id'   => 'fatal-error-or-conflict',
					'text' => __( 'Caused a fatal error or conflict with another plugin', 'mrm' ),
					'icon' => '<svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none"><path d="M13 2L3 14h9l-1 8 10-12h-9l1-8z" stroke="#3B86FF" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>',
				],
				[
					'id'   => 'missing-integration',
					'text' => __( 'Missing a integration I need', 'mrm' ),
					'icon' => '<svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="10" stroke="#3B86FF" stroke-width="2"/><path d="M12 8v4M12 16h.01" stroke="#3B86FF" stroke-width="2" stroke-linecap="round"/></svg>',
				],
				[
					'id'   => 'switching-to-another-plugin',
					'text' => __( 'Switching to another plugin', 'mrm' ),
					'icon' => '<svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none"><path d="M5 12h14M12 5l7 7-7 7" stroke="#3B86FF" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>',
				],
				[
					'id'   => 'no-longer-needed',
					'text' => __( 'No longer need email marketing', 'mrm' ),
					'icon' => '<svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none"><path d="M18 6L6 18M6 6l12 12" stroke="#3B86FF" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>',
				],
				[
					'id'   => 'temporary',
					'text' => __( 'Temporarily deactivating', 'mrm' ),
					'icon' => '<svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="10" stroke="#3B86FF" stroke-width="2"/><path d="M12 6v6l4 2" stroke="#3B86FF" stroke-width="2" stroke-linecap="round"/></svg>',
				],
				[
					'id'   => 'missing-feature',
					'text' => __( 'Missing a feature I need', 'mrm' ),
					'icon' => '<svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="10" stroke="#3B86FF" stroke-width="2"/><path d="M9 9a3 3 0 1 1 4 2.83V13M12 17h.01" stroke="#3B86FF" stroke-width="2" stroke-linecap="round"/></svg>',
				],
			];
		} );
	}
}

/*
 * Guard the telemetry consent links (optin/optout) before any Linno SDK copy
 * handles them. Registered outside the SDK so it holds whichever plugin's SDK
 * copy wins the shared-namespace class collision.
 */
\Mint\MRM\Internal\Tracking\TelemetryConsentGuard::init();
init_mail_mint_telemetry();

/**
 * Fire one-time integration-connected hooks on plugins_loaded so the Linno
 * SDK can track when WooCommerce or WPFunnels becomes active alongside Mail Mint.
 */

add_action( 'plugins_loaded', function () {
	if ( in_array( 'woocommerce/woocommerce.php', apply_filters( 'active_plugins', get_option( 'active_plugins' ) ), true )
		&& ! get_option( 'mail_mint_woocommerce_connected_tracked' ) ) {
		do_action( 'mailmint_woocommerce_connected' );
		update_option( 'mail_mint_woocommerce_connected_tracked', 'yes' );
	}

	if ( in_array( 'wpfunnels/wpfnl.php', apply_filters( 'active_plugins', get_option( 'active_plugins' ) ), true )
		&& ! get_option( 'mail_mint_wpfunnels_connected_tracked' ) ) {
		do_action( 'mailmint_wpfunnels_connected' );
		update_option( 'mail_mint_wpfunnels_connected_tracked', 'yes' );
	}
}, 20 );


if ( ! function_exists( 'mmempty' ) ) {
	/**
	 * Determine if a value is empty
	 *
	 * @param string $name Name of the prop .
	 * @param null   $array array .
	 * @return bool True if empty otherwise false.
	 *
	 * @since 1.0.0
	 */
	function mmempty( $name, $array = null ) {
		if ( is_array( $name ) ) {
			return empty( $name );
		}

		if ( ! $array ) {
            $array = filter_input_array( INPUT_POST, FILTER_DEFAULT ); //phpcs:ignore
		}

		$val = mmarval( $array, $name );

		return empty( $val );
	}
}




if ( ! function_exists( 'mmarval' ) ) {

	/**
	 * Get an specific property of an array
	 *
	 * @param array  $array Array of which the property value should be retrieved.
	 * @param string $prop Name of the property to be retrieved.
	 * @param null   $default Default value if no value is found with that name .
	 * @return mixed|string|null
	 *
	 * @since 1.0.0
	 */
	function mmarval( $array, $prop, $default = null ) {
		if ( ! is_array( $array ) && ! ( is_object( $array ) && $array instanceof ArrayAccess ) ) {
			return $default;
		}

		if ( isset( $array[ $prop ] ) ) {
			$value = $array[ $prop ];
		} else {
			$value = '';
		}
		return empty( $value ) && null !== $default ? $default : $value;
	}
}

/**
 * Register WP CLI Commands
 *
 * @since 1.0.0
 */
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'mailmint', 'Mint\MRM\Includes\MintMailCLI' );
}



