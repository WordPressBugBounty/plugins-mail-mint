<?php
/**
 * MCP Insight Tools
 *
 * Tools that answer "what happened" questions and two campaign housekeeping
 * actions:
 *   - list-contact-activity          one contact's timeline
 *   - get-contact-automation-journey the automations and steps a contact went through
 *   - get-sending-health             can this site send email right now
 *   - list-campaign-recipients       who got a campaign and what they did
 *   - get-revenue-attribution        revenue per campaign and automation
 *   - duplicate-campaign             copy a campaign as a new draft
 *   - delete-campaign                delete a campaign and its send log (destructive)
 *
 * @package Mint\MRM\Internal\MCP\Tools
 */

namespace Mint\MRM\Internal\MCP\Tools;

defined( 'ABSPATH' ) || exit;

use Mint\MRM\DataBase\Models\ContactModel;
use Mint\MRM\Database\Repositories\CampaignRepository;
use Mint\MRM\Internal\Admin\SendingHealth;
use Mint\MRM\Internal\MCP\Helpers\MCPHelper;
use Mint\MRM\Utilities\Helper\PermissionManager;

class InsightTools {

	/**
	 * Order statuses counted as revenue (same as the campaign analytics).
	 */
	const PAID = array( 'processing', 'completed', 'on-hold', 'wpfnl-main-order' );

	/**
	 * Tool definitions.
	 *
	 * @return array
	 */
	public static function definitions(): array {
		$paging = array(
			'page'     => array( 'type' => 'integer' ),
			'per_page' => array(
				'type'        => 'integer',
				'description' => 'Default 10, max 50.',
			),
		);
		return array(
			'mail-mint/list-contact-activity'          => array(
				'label'               => __( 'List Contact Activity', 'mrm' ),
				'description'         => 'One contact\'s timeline, newest first: emails sent, opened, clicked and unsubscribed from, automation steps reached, form submissions and notes.',
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'contact_id' ),
					'properties' => array(
						'contact_id' => array( 'type' => 'integer' ),
						'limit'      => array(
							'type'        => 'integer',
							'description' => 'Most events (default 30, max 100).',
						),
					),
				),
				'execute_callback'    => array( self::class, 'contactActivity' ),
				'permission_callback' => PermissionManager::current_user_can( 'mint_read_contacts' ),
				'annotations'         => array( 'readonly' ),
			),
			'mail-mint/get-contact-automation-journey' => array(
				'label'               => __( 'Get Contact Automation Journey', 'mrm' ),
				'description'         => 'The automations a contact entered and, for each, the steps reached with status and time.',
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'contact_id' ),
					'properties' => array(
						'contact_id'    => array( 'type' => 'integer' ),
						'automation_id' => array( 'type' => 'integer' ),
					),
				),
				'execute_callback'    => array( self::class, 'automationJourney' ),
				'permission_callback' => PermissionManager::current_user_can( 'mint_read_automations' ),
				'annotations'         => array( 'readonly' ),
			),
			'mail-mint/get-sending-health'             => array(
				'label'               => __( 'Get Sending Health', 'mrm' ),
				'description'         => 'Whether the site can send email: mailer/SMTP, sender email, background jobs (cron, Action Scheduler), queue size, recent send failures with the top reason, and the bounce rate of the last 30 days.',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => new \stdClass(),
				),
				'execute_callback'    => array( self::class, 'sendingHealth' ),
				'permission_callback' => PermissionManager::current_user_can( 'mint_view_dashboard' ),
				'annotations'         => array( 'readonly' ),
			),
			'mail-mint/list-campaign-recipients'       => array(
				'label'               => __( 'List Campaign Recipients', 'mrm' ),
				'description'         => 'Recipients of a campaign with what happened to each: sent, failed, bounced, opened, clicked, unsubscribed, and the failure or unsubscribe reason when stored. Filter with status.',
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'campaign_id' ),
					'properties' => array(
						'campaign_id' => array( 'type' => 'integer' ),
						'status'      => array(
							'type' => 'string',
							'enum' => array( 'sent', 'failed', 'bounced', 'scheduled', 'opened', 'clicked', 'unsubscribed', 'not_opened' ),
						),
					) + $paging,
				),
				'execute_callback'    => array( self::class, 'campaignRecipients' ),
				'permission_callback' => PermissionManager::current_user_can( 'mint_read_campaigns' ),
				'annotations'         => array( 'readonly' ),
			),
			'mail-mint/get-revenue-attribution'        => array(
				'label'               => __( 'Get Revenue Attribution', 'mrm' ),
				'description'         => 'WooCommerce revenue and orders attributed to Mail Mint emails, per campaign and per automation, optionally in a date range (YYYY-MM-DD).',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'date_from' => array( 'type' => 'string' ),
						'date_to'   => array( 'type' => 'string' ),
						'limit'     => array(
							'type'        => 'integer',
							'description' => 'Top N campaigns and automations (default 10).',
						),
					),
				),
				'execute_callback'    => array( self::class, 'revenueAttribution' ),
				'permission_callback' => PermissionManager::current_user_can( 'mint_read_campaigns' ),
				'annotations'         => array( 'readonly' ),
			),
			'mail-mint/duplicate-campaign'             => array(
				'label'               => __( 'Duplicate Campaign', 'mrm' ),
				'description'         => 'Copy a campaign (recipients, settings, every email with its design) as a new draft.',
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'campaign_id' ),
					'properties' => array(
						'campaign_id' => array( 'type' => 'integer' ),
						'title'       => array(
							'type'        => 'string',
							'description' => 'Title of the copy. Default: "<title> (copy)".',
						),
					),
				),
				'execute_callback'    => array( self::class, 'duplicateCampaign' ),
				'permission_callback' => PermissionManager::current_user_can( 'mint_manage_campaigns' ),
				'annotations'         => array(),
			),
			'mail-mint/delete-campaign'                => array(
				'label'               => __( 'Delete Campaign', 'mrm' ),
				'description'         => 'Delete a campaign with its emails, designs and send log, and cancel its scheduled sends. Cannot be undone.',
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'campaign_id' ),
					'properties' => array(
						'campaign_id' => array( 'type' => 'integer' ),
						'confirm'     => array( 'type' => 'boolean' ),
					),
				),
				'execute_callback'    => array( self::class, 'deleteCampaign' ),
				'permission_callback' => PermissionManager::current_user_can( 'mint_manage_campaigns_delete' ),
				'annotations'         => array( 'destructive' ),
			),
		);
	}

	/**
	 * A contact's timeline.
	 *
	 * @param array $params contact_id, limit.
	 * @return array|\WP_Error
	 */
	public static function contactActivity( array $params ) {
		global $wpdb;
		$contact_id = (int) ( $params['contact_id'] ?? 0 );
		$contact    = $contact_id ? ContactModel::get( $contact_id ) : null;
		if ( empty( $contact['email'] ) ) {
			return MCPHelper::error( 'not_found', sprintf( 'Contact %d not found.', $contact_id ) );
		}
		$limit  = min( 100, max( 1, (int) ( $params['limit'] ?? 30 ) ) );
		$events = array();

		// Emails and what the contact did with them.
		$emails = $wpdb->get_results( $wpdb->prepare( "SELECT id, campaign_id, automation_id, email_type, status, created_at FROM {$wpdb->prefix}mint_broadcast_emails WHERE contact_id = %d ORDER BY id DESC LIMIT %d", $contact_id, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$titles = self::titles( $emails );
		$meta   = self::emailMeta( array_column( (array) $emails, 'id' ), array( 'is_open', 'is_click', 'is_unsubscribe' ) );
		foreach ( (array) $emails as $email ) {
			$source   = $email['campaign_id'] ? array( 'campaign_id' => (int) $email['campaign_id'], 'campaign' => $titles['campaign'][ (int) $email['campaign_id'] ] ?? '' ) : array( 'automation_id' => (int) $email['automation_id'], 'automation' => $titles['automation'][ (int) $email['automation_id'] ] ?? '' );
			$events[] = array( 'date' => $email['created_at'], 'type' => 'email_' . $email['status'] ) + $source;
			foreach ( $meta[ (int) $email['id'] ] ?? array() as $key => $at ) {
				$events[] = array( 'date' => $at, 'type' => str_replace( array( 'is_open', 'is_click', 'is_unsubscribe' ), array( 'email_opened', 'email_clicked', 'unsubscribed' ), $key ) ) + $source;
			}
		}

		// Automation steps reached.
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT l.automation_id, l.step_id, l.status, l.created_at, a.name, s.`key` AS step_key FROM {$wpdb->prefix}mint_automation_log l LEFT JOIN {$wpdb->prefix}mint_automations a ON a.id = l.automation_id LEFT JOIN {$wpdb->prefix}mint_automation_steps s ON s.automation_id = l.automation_id AND s.step_id = l.step_id WHERE l.email = %s ORDER BY l.id DESC LIMIT %d", $contact['email'], $limit ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$events[] = array(
				'date'          => $row['created_at'],
				'type'          => 'automation_step',
				'automation_id' => (int) $row['automation_id'],
				'automation'    => (string) $row['name'],
				'step'          => (string) $row['step_key'],
				'status'        => (string) $row['status'],
			);
		}

		// Form submissions.
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT s.form_id, s.created_at, f.title FROM {$wpdb->prefix}mint_form_submissions s LEFT JOIN {$wpdb->prefix}mint_forms f ON f.id = s.form_id WHERE s.contact_id = %d ORDER BY s.id DESC LIMIT %d", $contact_id, $limit ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$events[] = array(
				'date'    => $row['created_at'],
				'type'    => 'form_submitted',
				'form_id' => (int) $row['form_id'],
				'form'    => (string) $row['title'],
			);
		}

		// Notes.
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT title, description, created_at FROM {$wpdb->prefix}mint_contact_note WHERE contact_id = %d ORDER BY id DESC LIMIT %d", $contact_id, $limit ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$events[] = array(
				'date'  => $row['created_at'],
				'type'  => 'note',
				'title' => (string) $row['title'],
				'text'  => wp_strip_all_tags( (string) $row['description'] ),
			);
		}

		usort(
			$events,
			static function ( $a, $b ) {
				return strcmp( (string) $b['date'], (string) $a['date'] );
			}
		);
		return array(
			'contact_id' => $contact_id,
			'email'      => $contact['email'],
			'events'     => array_slice( $events, 0, $limit ),
		);
	}

	/**
	 * Automations and steps a contact went through.
	 *
	 * @param array $params contact_id, automation_id.
	 * @return array|\WP_Error
	 */
	public static function automationJourney( array $params ) {
		global $wpdb;
		$contact_id = (int) ( $params['contact_id'] ?? 0 );
		$contact    = $contact_id ? ContactModel::get( $contact_id ) : null;
		if ( empty( $contact['email'] ) ) {
			return MCPHelper::error( 'not_found', sprintf( 'Contact %d not found.', $contact_id ) );
		}
		$filter = ! empty( $params['automation_id'] ) ? $wpdb->prepare( ' AND l.automation_id = %d', (int) $params['automation_id'] ) : '';
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT l.automation_id, l.step_id, l.status, l.count, l.created_at, l.updated_at, a.name, a.status AS automation_status, s.`key` AS step_key, s.type AS step_type FROM {$wpdb->prefix}mint_automation_log l LEFT JOIN {$wpdb->prefix}mint_automations a ON a.id = l.automation_id LEFT JOIN {$wpdb->prefix}mint_automation_steps s ON s.automation_id = l.automation_id AND s.step_id = l.step_id WHERE l.email = %s{$filter} ORDER BY l.automation_id ASC, l.id ASC LIMIT 500", $contact['email'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out    = array();
		foreach ( (array) $rows as $row ) {
			$id = (int) $row['automation_id'];
			if ( ! isset( $out[ $id ] ) ) {
				$out[ $id ] = array(
					'automation_id' => $id,
					'automation'    => (string) $row['name'],
					'status'        => (string) $row['automation_status'],
					'entered_at'    => $row['created_at'],
					'steps'         => array(),
				);
			}
			$out[ $id ]['steps'][]   = array(
				'step_id' => (string) $row['step_id'],
				'step'    => (string) $row['step_key'],
				'type'    => (string) $row['step_type'],
				'status'  => (string) $row['status'],
				'times'   => (int) $row['count'],
				'at'      => $row['updated_at'] ? $row['updated_at'] : $row['created_at'],
			);
			$out[ $id ]['last_step'] = (string) $row['step_key'];
		}
		return array(
			'contact_id'  => $contact_id,
			'email'       => $contact['email'],
			'automations' => array_values( $out ),
		);
	}

	/**
	 * Sending health report plus queue size and bounce rate.
	 *
	 * @return array
	 */
	public static function sendingHealth(): array {
		global $wpdb;
		$table  = $wpdb->prefix . 'mint_broadcast_emails';
		$since  = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
		$counts = $wpdb->get_results( $wpdb->prepare( "SELECT status, COUNT(*) AS c FROM {$table} WHERE created_at >= %s GROUP BY status", $since ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$by     = array();
		foreach ( (array) $counts as $row ) {
			$by[ $row['status'] ] = (int) $row['c'];
		}
		$attempted = ( $by['sent'] ?? 0 ) + ( $by['failed'] ?? 0 ) + ( $by['bounced'] ?? 0 );
		$queue     = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status IN ('scheduled','sending')" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$report = class_exists( SendingHealth::class ) ? SendingHealth::get_report() : array();
		return array(
			'status'       => $report['status'] ?? 'unknown',
			'checks'       => $report['checks'] ?? array(),
			'queue'        => $queue,
			'last_30_days' => array(
				'by_status'   => $by,
				'bounce_rate' => $attempted ? round( 100 * ( $by['bounced'] ?? 0 ) / $attempted, 2 ) : 0,
				'fail_rate'   => $attempted ? round( 100 * ( $by['failed'] ?? 0 ) / $attempted, 2 ) : 0,
			),
		);
	}

	/**
	 * Recipients of a campaign.
	 *
	 * @param array $params campaign_id, status, page, per_page.
	 * @return array|\WP_Error
	 */
	public static function campaignRecipients( array $params ) {
		global $wpdb;
		$campaign_id = (int) ( $params['campaign_id'] ?? 0 );
		$campaign    = $campaign_id ? ( new CampaignRepository() )->find( $campaign_id ) : null;
		if ( ! $campaign ) {
			return MCPHelper::error( 'not_found', sprintf( 'Campaign %d not found.', $campaign_id ) );
		}
		$emails   = $wpdb->prefix . 'mint_broadcast_emails';
		$meta     = $wpdb->prefix . 'mint_broadcast_email_meta';
		$status   = (string) ( $params['status'] ?? '' );
		$where    = $wpdb->prepare( 'b.campaign_id = %d', $campaign_id );
		$has_meta = static function ( $key, $not = false ) use ( $meta, $wpdb ) {
			return ( $not ? 'NOT ' : '' ) . $wpdb->prepare( "EXISTS (SELECT 1 FROM {$meta} m WHERE m.mint_email_id = b.id AND m.meta_key = %s)", $key ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		};
		switch ( $status ) {
			case 'sent':
			case 'failed':
			case 'bounced':
			case 'scheduled':
				$where .= $wpdb->prepare( ' AND b.status = %s', $status );
				break;
			case 'opened':
				$where .= ' AND ' . $has_meta( 'is_open' );
				break;
			case 'clicked':
				$where .= ' AND ' . $has_meta( 'is_click' );
				break;
			case 'unsubscribed':
				$where .= ' AND ' . $has_meta( 'is_unsubscribe' );
				break;
			case 'not_opened':
				$where .= " AND b.status = 'sent' AND " . $has_meta( 'is_open', true );
				break;
		}
		$page     = max( 1, (int) ( $params['page'] ?? 1 ) );
		$per_page = min( 50, max( 1, (int) ( $params['per_page'] ?? 10 ) ) );
		$total    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$emails} b WHERE {$where}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows     = $wpdb->get_results( $wpdb->prepare( "SELECT b.id, b.contact_id, b.email_address, b.status, b.created_at FROM {$emails} b WHERE {$where} ORDER BY b.id ASC LIMIT %d OFFSET %d", $per_page, ( $page - 1 ) * $per_page ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$meta_by  = self::emailMeta( array_column( (array) $rows, 'id' ), array( 'is_open', 'is_click', 'is_unsubscribe', 'failure_reason', 'unsubscribe_reason', 'unsubscribe_reason_text' ), true );
		$out      = array();
		foreach ( (array) $rows as $row ) {
			$m      = $meta_by[ (int) $row['id'] ] ?? array();
			$reason = $m['failure_reason'] ?? ( $m['unsubscribe_reason_text'] ?? ( $m['unsubscribe_reason'] ?? null ) );
			if ( null === $reason && 'bounced' === $row['status'] && $row['contact_id'] ) {
				$reason = ContactModel::get_meta_value_by_key( 'reason', (int) $row['contact_id'] );
			}
			$out[] = array(
				'contact_id'   => (int) $row['contact_id'],
				'email'        => $row['email_address'],
				'status'       => $row['status'],
				'opened'       => isset( $m['is_open'] ),
				'clicked'      => isset( $m['is_click'] ),
				'unsubscribed' => isset( $m['is_unsubscribe'] ),
				'reason'       => $reason ? wp_strip_all_tags( (string) $reason ) : null,
				'sent_at'      => $row['created_at'],
			);
		}
		return array(
			'campaign_id' => $campaign_id,
			'recipients'  => $out,
			'total'       => $total,
			'page'        => $page,
			'per_page'    => $per_page,
			'has_more'    => $page * $per_page < $total,
		);
	}

	/**
	 * Revenue per campaign and per automation.
	 *
	 * @param array $params date_from, date_to, limit.
	 * @return array|\WP_Error
	 */
	public static function revenueAttribution( array $params ) {
		global $wpdb;
		if ( ! function_exists( 'wc_get_order' ) ) {
			return MCPHelper::error( 'woocommerce_inactive', 'Revenue attribution needs WooCommerce.' );
		}
		$where = array( "m.meta_key = 'order_id'" );
		foreach ( array( 'date_from' => '>=', 'date_to' => '<=' ) as $key => $op ) {
			$date = trim( (string) ( $params[ $key ] ?? '' ) );
			if ( '' === $date ) {
				continue;
			}
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
				return MCPHelper::error( 'invalid_date', 'Dates must be YYYY-MM-DD.' );
			}
			$where[] = $wpdb->prepare( "DATE(m.created_at) {$op} %s", $date ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		$rows = $wpdb->get_results( "SELECT b.campaign_id, b.automation_id, m.meta_value AS order_id FROM {$wpdb->prefix}mint_broadcast_email_meta m INNER JOIN {$wpdb->prefix}mint_broadcast_emails b ON b.id = m.mint_email_id WHERE " . implode( ' AND ', $where ) . ' LIMIT 5000', ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared

		$totals = array(
			'campaign'   => array(),
			'automation' => array(),
		);
		$seen   = array();
		$grand  = 0.0;
		$orders = 0;
		foreach ( (array) $rows as $row ) {
			$order_id = (int) $row['order_id'];
			$order    = $order_id ? wc_get_order( $order_id ) : false;
			if ( ! $order || ! in_array( $order->get_status(), self::PAID, true ) ) {
				continue;
			}
			$kind = (int) $row['campaign_id'] ? 'campaign' : 'automation';
			$id   = (int) ( 'campaign' === $kind ? $row['campaign_id'] : $row['automation_id'] );
			$key  = $kind . ':' . $id . ':' . $order_id;
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			if ( ! isset( $totals[ $kind ][ $id ] ) ) {
				$totals[ $kind ][ $id ] = array(
					'id'      => $id,
					'orders'  => 0,
					'revenue' => 0.0,
				);
			}
			++$totals[ $kind ][ $id ]['orders'];
			$totals[ $kind ][ $id ]['revenue'] = round( $totals[ $kind ][ $id ]['revenue'] + (float) $order->get_total(), 2 );
			$grand                            += (float) $order->get_total();
			++$orders;
		}
		$limit  = min( 50, max( 1, (int) ( $params['limit'] ?? 10 ) ) );
		$titles = self::titles(
			array_merge(
				array_map(
					static function ( $id ) {
						return array( 'campaign_id' => $id, 'automation_id' => 0 );
					},
					array_keys( $totals['campaign'] )
				),
				array_map(
					static function ( $id ) {
						return array( 'campaign_id' => 0, 'automation_id' => $id );
					},
					array_keys( $totals['automation'] )
				)
			)
		);
		$top    = static function ( array $rows, string $kind ) use ( $limit, $titles ) {
			usort(
				$rows,
				static function ( $a, $b ) {
					return $b['revenue'] <=> $a['revenue'];
				}
			);
			return array_map(
				static function ( $row ) use ( $kind, $titles ) {
					return array( $kind . '_id' => $row['id'], 'name' => $titles[ $kind ][ $row['id'] ] ?? '' ) + array_diff_key( $row, array( 'id' => true ) );
				},
				array_slice( $rows, 0, $limit )
			);
		};
		return array(
			'currency'    => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
			'total'       => round( $grand, 2 ),
			'orders'      => $orders,
			'campaigns'   => $top( array_values( $totals['campaign'] ), 'campaign' ),
			'automations' => $top( array_values( $totals['automation'] ), 'automation' ),
			'counted'     => 'Paid orders (' . implode( ', ', self::PAID ) . ') placed after a Mail Mint email.',
		);
	}

	/**
	 * Copy a campaign as a draft.
	 *
	 * @param array $params campaign_id, title.
	 * @return array|\WP_Error
	 */
	public static function duplicateCampaign( array $params ) {
		global $wpdb;
		$campaign_id = (int) ( $params['campaign_id'] ?? 0 );
		$repo        = new CampaignRepository();
		$source      = $campaign_id ? $repo->find( $campaign_id ) : null;
		$source      = is_object( $source ) ? (array) $source : $source;
		if ( empty( $source ) ) {
			return MCPHelper::error( 'not_found', sprintf( 'Campaign %d not found.', $campaign_id ) );
		}
		$title  = sanitize_text_field( (string) ( $params['title'] ?? '' ) );
		$title  = '' !== $title ? $title : $source['title'] . ' (copy)';
		$now    = current_time( 'mysql' );
		$new_id = $repo->create(
			array(
				'title'      => $title,
				'type'       => $source['type'],
				'status'     => 'draft',
				'created_by' => get_current_user_id(),
			)
		);
		if ( is_wp_error( $new_id ) || ! $new_id ) {
			return MCPHelper::error( 'insert_failed', 'Failed to create the copy.' );
		}
		$new_id = (int) $new_id;

		// Settings and recipients.
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->prefix}mint_campaigns_meta WHERE campaign_id = %d", $campaign_id ), ARRAY_A ) as $meta ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->insert( $wpdb->prefix . 'mint_campaigns_meta', array( 'campaign_id' => $new_id, 'meta_key' => $meta['meta_key'], 'meta_value' => $meta['meta_value'], 'created_at' => $now, 'updated_at' => $now ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery
		}

		// Emails and their designs.
		$copied = 0;
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}mint_campaign_emails WHERE campaign_id = %d ORDER BY email_index ASC, id ASC", $campaign_id ), ARRAY_A ) as $email ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$old_email = (int) $email['id'];
			unset( $email['id'] );
			$email['campaign_id']  = $new_id;
			$email['status']       = 'draft';
			$email['scheduled_at'] = null;
			$email['created_at']   = $now;
			$email['updated_at']   = $now;
			$wpdb->insert( $wpdb->prefix . 'mint_campaign_emails', $email ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$new_email = (int) $wpdb->insert_id;
			if ( ! $new_email ) {
				continue;
			}
			++$copied;
			$design = $wpdb->get_row( $wpdb->prepare( "SELECT editor_type, email_body, json_data FROM {$wpdb->prefix}mint_campaign_email_builder WHERE email_id = %d", $old_email ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $design ) {
				$wpdb->insert( $wpdb->prefix . 'mint_campaign_email_builder', $design + array( 'email_id' => $new_email, 'created_at' => $now, 'updated_at' => $now ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		}
		do_action( 'mailmint_campaign_created', $new_id, array( 'title' => $title ) );
		return array(
			'result'         => 'duplicated',
			'campaign_id'    => $new_id,
			'source_id'      => $campaign_id,
			'title'          => $title,
			'emails_copied'  => $copied,
			'status'         => 'draft',
		);
	}

	/**
	 * Delete a campaign.
	 *
	 * @param array $params campaign_id.
	 * @return array|\WP_Error
	 */
	public static function deleteCampaign( array $params ) {
		$campaign_id = (int) ( $params['campaign_id'] ?? 0 );
		$repo        = new CampaignRepository();
		$campaign    = $campaign_id ? $repo->find( $campaign_id ) : null;
		$campaign    = is_object( $campaign ) ? (array) $campaign : $campaign;
		if ( empty( $campaign ) ) {
			return MCPHelper::error( 'not_found', sprintf( 'Campaign %d not found.', $campaign_id ) );
		}
		$done = $repo->destroy( $campaign_id );
		if ( is_wp_error( $done ) || false === $done ) {
			return MCPHelper::error( 'delete_failed', 'The campaign could not be deleted.' );
		}
		$repo->unscheduleCampaignActions( $campaign_id );
		do_action( 'mailmint_campaigns_deleted', $campaign_id );
		return array(
			'result'      => 'deleted',
			'campaign_id' => $campaign_id,
			'title'       => $campaign['title'],
		);
	}

	/**
	 * Campaign and automation titles of email rows.
	 *
	 * @param array $rows Rows with campaign_id / automation_id.
	 * @return array { campaign: id => title, automation: id => name }
	 */
	private static function titles( $rows ): array {
		global $wpdb;
		$ids = array(
			'campaign'   => array(),
			'automation' => array(),
		);
		foreach ( (array) $rows as $row ) {
			if ( ! empty( $row['campaign_id'] ) ) {
				$ids['campaign'][] = (int) $row['campaign_id'];
			} elseif ( ! empty( $row['automation_id'] ) ) {
				$ids['automation'][] = (int) $row['automation_id'];
			}
		}
		$out = array(
			'campaign'   => array(),
			'automation' => array(),
		);
		if ( $ids['campaign'] ) {
			$out['campaign'] = $wpdb->get_results( "SELECT id, title FROM {$wpdb->prefix}mint_campaigns WHERE id IN (" . implode( ',', array_unique( $ids['campaign'] ) ) . ')', OBJECT_K ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$out['campaign'] = array_map(
				static function ( $row ) {
					return $row->title;
				},
				(array) $out['campaign']
			);
		}
		if ( $ids['automation'] ) {
			$out['automation'] = $wpdb->get_results( "SELECT id, name FROM {$wpdb->prefix}mint_automations WHERE id IN (" . implode( ',', array_unique( $ids['automation'] ) ) . ')', OBJECT_K ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$out['automation'] = array_map(
				static function ( $row ) {
					return $row->name;
				},
				(array) $out['automation']
			);
		}
		return $out;
	}

	/**
	 * Meta of broadcast emails: email id => key => created_at (or value).
	 *
	 * @param array $email_ids Email ids.
	 * @param array $keys      Meta keys.
	 * @param bool  $values    Return values instead of times.
	 * @return array
	 */
	private static function emailMeta( array $email_ids, array $keys, bool $values = false ): array {
		global $wpdb;
		$email_ids = array_filter( array_map( 'intval', $email_ids ) );
		if ( empty( $email_ids ) ) {
			return array();
		}
		$in_keys = "'" . implode( "','", array_map( 'esc_sql', $keys ) ) . "'";
		$rows    = $wpdb->get_results( "SELECT mint_email_id, meta_key, meta_value, created_at FROM {$wpdb->prefix}mint_broadcast_email_meta WHERE mint_email_id IN (" . implode( ',', $email_ids ) . ") AND meta_key IN ({$in_keys})", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$out     = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['mint_email_id'] ][ $row['meta_key'] ] = $values ? $row['meta_value'] : $row['created_at'];
		}
		return $out;
	}
}
