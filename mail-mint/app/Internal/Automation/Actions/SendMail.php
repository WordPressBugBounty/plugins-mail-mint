<?php
/**
 * Automation action class for MRM Autoamtion
 *
 * Class SendMail
 *
 * @package MintMail\App\Internal\Automation\Action
 */

namespace MintMail\App\Internal\Automation\Action;

use MailMint\App\Helper;
use MailMintPro\Internal\EmailCustomization\Render\EmailRender;
use Mint\MRM\Internal\Campaign\EmailPersonalizer;
use Mint\MRM\Internal\Parser\Parser;
use Mint\MRM\DataBase\Models\CampaignEmailBuilderModel;
use Mint\MRM\DataBase\Models\ContactModel;
use Mint\MRM\DataBase\Models\EmailModel;
use Mint\MRM\Database\Repositories\BroadcastRepository;
use Mint\Mrm\Internal\Traits\Singleton;
use Mint\MRM\Utilites\Helper\Email;
use MintMail\App\Internal\Automation\Action\AbstractAutomationAction;
use MintMail\App\Internal\Automation\HelperFunctions;
use MintMail\App\Internal\Automation\ActionScheduler;
use MintMailPro\Mint_Pro_Helper;
use MRM\Common\MrmCommon;
use Mint\MRM\API\Actions\ComplianceAction;

/**
 * SendMail action
 *
 * Class SendMail
 *
 * @package MintMail\App\Internal\Automation\Action
 */
class SendMail extends AbstractAutomationAction {

	use Singleton;
	/**
	 * Action scheduler.
	 *
	 * @var object $action_scheduler
	 */
	private $action_scheduler;

	/**
	 * Initialization
	 */
	public function __construct() {
		$this->action_scheduler = new ActionScheduler();
	}


	/**
	 * Get connector name
	 *
	 * @return String
	 * @since  1.0.0
	 */
	public function get_name() {
		return __( 'SendMail', 'mrm' );
	}

	/**
	 * Process.
	 *
	 * @param array $data Get All data.
	 */
	public function process( $data ) {
		if ( $data ) {
			// Get email settings from the options table.
			$global_email_settings = get_option( '_mrm_email_settings', Email::default_email_settings() );

			// Get business settings default configuration.
			$default_business_settings = MrmCommon::business_settings_default_configuration();
			$business_settings         = get_option( '_mrm_business_basic_info_setting', $default_business_settings );
			$business_settings         = is_array( $business_settings ) && ! empty( $business_settings ) ? $business_settings : $default_business_settings;
			// Prepare replay to information.
			$reply_name      = isset( $global_email_settings['reply_name'] ) ? $global_email_settings['reply_name'] : '';
			$reply_email     = isset( $global_email_settings['reply_email'] ) ? $global_email_settings['reply_email'] : '';
			$user_email      = !empty( $data['data']['user_email'] ) ? $data['data']['user_email'] : '';
			$contact_id      = HelperFunctions::get_contact_id_by_broadcast_table( $user_email );
			$wp_user_id      = isset( $data['data']['user_id'] ) ? $data['data']['user_id'] : '';
			$post_id         = isset( $data['data']['post_id'] ) ? $data['data']['post_id'] : '';
			$order_id	     = isset( $data['data']['order_id'] ) ? $data['data']['order_id'] : '';
			$abandoned_id    = isset( $data['data']['abandoned_id'] ) ? $data['data']['abandoned_id'] : '';
			$payment_id      = isset( $data['data']['payment_id'] ) ? $data['data']['payment_id'] : '';
			$subscription_id = isset( $data['data']['subscription_id'] ) ? $data['data']['subscription_id'] : '';
			$product_id	  	 = isset( $data['data']['product_id'] ) ? $data['data']['product_id'] : '';
			$user_membership_id = isset($data['data']['user_membership_id']) ? $data['data']['user_membership_id'] : '';
			$wishlist_id 	 = isset($data['data']['wishlist_id']) ? $data['data']['wishlist_id'] : '';
			$ld_course_id	 = isset( $data['data']['ld_course_id'] ) ? $data['data']['ld_course_id'] : '';
			$ld_quiz_id		 = isset( $data['data']['ld_quiz_id'] ) ? $data['data']['ld_quiz_id'] : '';
			$ld_lesson_id	 = isset( $data['data']['ld_lesson_id'] ) ? $data['data']['ld_lesson_id'] : '';
			$ld_group_id	 = isset( $data['data']['ld_group_id'] ) ? $data['data']['ld_group_id'] : '';
			$ld_topic_id	 = isset( $data['data']['ld_topic_id'] ) ? $data['data']['ld_topic_id'] : '';
			$booking_id 	 = isset($data['data']['booking_id']) ? $data['data']['booking_id'] : '';
			$funnel_id       = ContactModel::get_contact_meta_value_by_key( $user_email, 'wpfunnel_id' );

			$step_data = HelperFunctions::get_step_data(  $data['automation_id'], $data['step_id'] );

			$log_payload = array(
				'automation_id' => $data['automation_id'],
				'step_id'       => $data['step_id'],
				'status'        => 'hold',
				'identifier'    => $data['identifier'],
				'email'         => $user_email,
			);
			HelperFunctions::update_log( $log_payload );
			/**
			 * Fires before sending an email as part of an automation process.
			 *
			 * @since 1.0.0
			 *
			 * @param string $automation_id The ID of the automation.
			 * @param string $data The step data.
			 */
			do_action( 'mailmint_before_automation_send_mail', $data['automation_id'], $data['data']['user_email'] );
			do_action( 'mint_before_automation_send_mail', $data['automation_id'], $data['data'] );

			/*
			 * The transactional gate. A step marked transactional sends regardless of the
			 * contact's subscription status; an unmarked one needs a `subscribed` contact
			 * (see HelperFunctions::maybe_user()). That is what makes the `transactional`
			 * contact status work — such a contact receives transactional steps only.
			 *
			 * Failing this check skips the send, it does not stop the automation: the
			 * next-step dispatch below runs either way, so a transactional contact still
			 * progresses through delays, tags, lists and conditions.
			 */
			$transactional_email = isset($step_data['settings']['message_data']['make_transactional']) ? $step_data['settings']['message_data']['make_transactional']: false;
			if (!empty($step_data['settings']['message_data']) &&
				( $transactional_email || HelperFunctions::maybe_user($data['data']['user_email']))) {
	
				// Check if the email body contains the product block.
				$serialized_body = maybe_serialize($step_data['settings']['message_data']['json_body']);
				if (strpos($serialized_body, 'product_block') !== false) {
					do_action('mailmint_product_block_automation_email');
				}

				$headers = array(
					'MIME-Version: 1.0',
					'Content-type: text/html;charset=UTF-8',
				);
				$rand_hash   = MrmCommon::get_rand_email_hash( $data['data']['user_email'], $data['automation_id'] );
				$sender_name = isset( $step_data['settings']['message_data']['sender_name'] ) ? $step_data['settings']['message_data']['sender_name'] : '';
				$from        = 'From: ' . $sender_name;
				$headers[]   = $from . ' <' . $step_data['settings']['message_data']['sender_email'] . '>';
				$reply_name  = isset( $step_data['settings']['message_data']['reply_name'] ) ? $step_data['settings']['message_data']['reply_name'] : '';
				$reply_email = isset( $step_data['settings']['message_data']['reply_email'] ) ? $step_data['settings']['message_data']['reply_email'] : '';
				$preview     = isset( $step_data['settings']['message_data']['email_preview_text'] ) ? $step_data['settings']['message_data']['email_preview_text'] : '';
				if ( $reply_name && $reply_email ) {
					$headers[] = 'Reply-To: ' . $reply_name . ' <' . $reply_email . '>';
				} elseif ( $reply_email ) {
					$headers[] = $reply_email;
				}

				// Get contact and merge meta fields with contact fields.
				$contact = ContactModel::get( $contact_id );
				if (isset($contact['meta_fields']) && is_array($contact['meta_fields'])) {
					$contact = \MRM\Common\MrmCommon::flatten_contact_meta( $contact );
					unset($contact['meta_fields']);
				}

				if( empty( $contact ) && $transactional_email ) {
					$contact = array(
						'first_name' => isset( $data['data']['first_name'] ) ? $data['data']['first_name'] : '',
						'last_name'  => isset( $data['data']['last_name'] ) ? $data['data']['last_name'] : '',
						'email'      => $user_email,
					);

				}

				$preview = Parser::parse( 
					$preview, 
					$contact, 
					$post_id, 
					$order_id, 
					array( 
						'abandoned_id'       => $abandoned_id, 
						'edd_payment_id'     => $payment_id, 
						'subscription_id'    => $subscription_id, 
						'product_id'         => $product_id, 
						'user_membership_id' => $user_membership_id, 
						'wishlist_id'        => $wishlist_id, 
						'ld_course_id'       => $ld_course_id,
						'ld_quiz_id'         => $ld_quiz_id,
						'ld_lesson_id'       => $ld_lesson_id,
						'ld_group_id'        => $ld_group_id,
						'ld_topic_id'        => $ld_topic_id,
						'booking_id' 		 => $booking_id,
						'wp_user_id'         => $wp_user_id,
						'funnel_id'          => $funnel_id,
					)
				);
				$preview   = Helper::replace_dynamic_coupon( $preview, $user_email );
				$preview   = Helper::replace_dynamic_edd_coupon( $preview, $user_email );

				$personalizer = new EmailPersonalizer();
				$headers      = $personalizer->buildHeaders( $preview, $rand_hash, $headers );

				$email_data = array(
					'receiver_email' => $user_email,
					'subject'        => !empty( $step_data['settings']['message_data']['subject'] ) ? $step_data['settings']['message_data']['subject'] : 'Welcome to Mint email',
					'body'           => !empty( $step_data['settings']['message_data']['body'] ) ? $step_data['settings']['message_data']['body'] : '',
					'header'         => $headers,
					'editor_type'    => !empty( $step_data['settings']['message_data']['json_body']['editor'] ) ? $step_data['settings']['message_data']['json_body']['editor'] : 'advanced-builder',
					'preview_text'   => $preview,
				);

				if ('plain-text-editor' === $email_data['editor_type']) {
					$email_data['body'] = nl2br(html_entity_decode($email_data['body']));
				}

				$email_data['subject'] = Parser::parse( 
					$email_data['subject'], 
					$contact, 
					$post_id, 
					$order_id, 
					array(
						'abandoned_id'       => $abandoned_id, 
						'edd_payment_id'     => $payment_id, 
						'subscription_id'    => $subscription_id, 
						'product_id'         => $product_id, 
						'user_membership_id' => $user_membership_id, 
						'wishlist_id'        => $wishlist_id, 
						'ld_course_id'       => $ld_course_id,
						'ld_quiz_id'         => $ld_quiz_id,
						'ld_lesson_id'       => $ld_lesson_id,
						'ld_group_id'        => $ld_group_id,
						'ld_topic_id'        => $ld_topic_id,
						'booking_id'         => $booking_id,
						'wp_user_id'         => $wp_user_id,
						'funnel_id'          => $funnel_id,
					) 
				);
				$email_data['subject'] = Helper::replace_dynamic_coupon( $email_data['subject'], $email_data['receiver_email'] );
				$email_data['subject'] = Helper::replace_dynamic_edd_coupon( $email_data['subject'], $email_data['receiver_email'] );
				$click_tracking_mode = ComplianceAction::get_click_tracking_mode();
				if ( 'no' !== $click_tracking_mode ) {
					$email_data['body'] = Helper::replace_url( $email_data['body'], $rand_hash, $click_tracking_mode );
				}
				$email_data['body']    = Parser::parse( 
					$email_data['body'],
					$contact,
					$post_id,
					$order_id,
					array(
						'abandoned_id'       => $abandoned_id, 
						'edd_payment_id'     => $payment_id, 
						'subscription_id'    => $subscription_id, 
						'product_id'         => $product_id, 
						'user_membership_id' => $user_membership_id, 
						'wishlist_id'        => $wishlist_id, 
						'ld_course_id'       => $ld_course_id,
						'ld_quiz_id'         => $ld_quiz_id,
						'ld_lesson_id'       => $ld_lesson_id,
						'ld_group_id'        => $ld_group_id,
						'ld_topic_id'        => $ld_topic_id,
						'booking_id'         => $booking_id,
						'wp_user_id'         => $wp_user_id,
						'funnel_id'          => $funnel_id,
						/*
						 * Body parse only. Merge tags that resolve to a URL — the cart
						 * recovery link — need this to wrap themselves for click tracking,
						 * because Helper::replace_url() above ran while the href was still
						 * an unparsed merge tag and could not see it.
						 */
						'email_hash'         => $rand_hash,
					)
				);
				$email_data['body']    = Helper::replace_dynamic_coupon( $email_data['body'], $email_data['receiver_email'] );
				$email_data['body']    = Helper::replace_dynamic_edd_coupon( $email_data['body'], $email_data['receiver_email'] );

				// Resolve {{link.view_in_browser}} merge tag.
				$view_in_browser_url   = ! empty( $rand_hash ) ? Helper::get_view_in_browser_url( $rand_hash ) : '';
				$email_data['body']    = str_replace( '{{link.view_in_browser}}', $view_in_browser_url, $email_data['body'] );

				/**
				 * Summary: Applies the 'mint_replace_abandoned_carts_placeholder' filter to replace abandoned carts placeholders in the email body.
				 *
				 * Description: This code section applies the 'mint_replace_abandoned_carts_placeholder' filter hook to the email body.
				 * The filter allows for customization of the replacement of abandoned carts placeholders with actual values in the email body.
				 *
				 * @param string $email_data['body'] The email body to be filtered.
				 * @param array  $data            An array containing data to be passed to the filter hook.
				 *
				 * @return string The filtered email body with replaced abandoned carts placeholders.
				 * @since 1.5.0
				 */
				$email_data['body'] = apply_filters('mint_automation_email_body', $email_data['body'], $data);

				// Call EmailRender class to dynamically render the custom blocks.
				if ( $order_id && class_exists('MailMintPro\Internal\EmailCustomization\Render\EmailRender') ) {
					$order = wc_get_order($order_id);
					$email_render = new EmailRender(
						array(
							'object_type' => 'order',
							'object'      => $order,
							'render_type' => 'wc_action',
							'template'    => $email_data['body'],
						)
					);

					$email_data['body'] = $email_render->render();
				}

				// Process URL for lead-magnet tracking if MailMint Pro is active.
				if (MrmCommon::is_mailmint_pro_active()) {
					$email_data['body'] = Mint_Pro_Helper::replace_automatic_latest_content($email_data['body'], get_post_type($post_id));
				}
				$email_data['body'] = $personalizer->applyProProcessing( $email_data['body'], $user_email );

				MM()->mailer->reset_last_error();
				$is_sent = $this->send_message( $email_data, $rand_hash );
				// Read it now: hooks below may send other emails and overwrite the mailer's last error.
				$failure_reason = $is_sent ? '' : MM()->mailer->get_last_error();
				if ( ! $is_sent && '' === $failure_reason ) {
					$failure_reason = __( 'The email has no recipient address.', 'mrm' );
				}
				do_action('mailmint_after_automation_send_mail', $data['automation_id'], $data['data']['user_email'], $is_sent);
				$payload = array(
					'automation_id' => $data['automation_id'],
					'step_id'       => $data['step_id'],
					'email_id'      => $data['step_id'],
					'email_type'    => 'automation',
					'email_address' => $user_email,
					'contact_id'    => $contact_id,
					'email_hash'    => $rand_hash,
					'created_at'    => current_time( 'mysql' ),
					'updated_at'    => current_time( 'mysql' ),
				);
				if ( $is_sent ) {
					$payload['status'] = 'sent';
					$log_payload       = array(
						'automation_id' => $data['automation_id'],
						'step_id'       => $data['step_id'],
						'status'        => 'completed',
						'identifier'    => $data['identifier'],
						'email'         => $user_email,
					);
					HelperFunctions::update_log( $log_payload );
				} else {
					$payload['status'] = 'failed';
					$log_payload       = array(
						'automation_id' => $data['automation_id'],
						'step_id'       => $data['step_id'],
						'identifier'    => $data['identifier'],
						'status'        => 'fail',
						'email'         => $user_email,
					);
					HelperFunctions::update_log( $log_payload );
				}
				// Test sends are left out of the email records so they don't count in the report.
				if ( !HelperFunctions::is_test_run( $data['identifier'] ) ) {
					$broadcast_email_id = EmailModel::insert( $payload );
					if ( '' !== $failure_reason && $broadcast_email_id ) {
						( new BroadcastRepository() )->insertOrUpdateMeta( (int) $broadcast_email_id, 'failure_reason', sanitize_text_field( $failure_reason ) );
					}
				}
			}

			if ( !isset( $data['double_optin'] ) ) {
				$next_step = HelperFunctions::get_next_step( $data['automation_id'], $data['step_id'] );

				HelperFunctions::update_job( $data['automation_id'], isset( $next_step['step_id'] ) ? $next_step['step_id'] : null, isset( $next_step['step_id'] ) ? 'processing' : 'completed' );
				if ( $next_step ) {
					$next_step['data']       = $data['data'];
					$next_step['identifier'] = $data['identifier'];
					do_action(MINT_PROCESS_AUTOMATION, $next_step);
				}
			}
		}
	}


	/**
	 * Send a message to contact
	 *
	 * @param mixed $data Single message object.
	 * 
	 * @return bool
	 * @since 1.0.0
	 * @since 1.14.1 Add $rand_hash parameter to the function.
	 * @since 1.20.0 Delegate post-processing to EmailPersonalizer::personalizeBody().
	 */
	public function send_message( $data, $rand_hash ) {
		$to      = isset( $data['receiver_email'] ) ? $data['receiver_email'] : '';
		$subject = isset( $data['subject'] ) ? $data['subject'] : 'Mail from Mint Email';
		$body    = isset( $data['body'] ) ? MrmCommon::safe_html_entity_decode( $data['body'] ) : '';

		$editor_type = isset( $data['editor_type'] ) ? $data['editor_type'] : 'advanced-builder';
		$watermark   = CampaignEmailBuilderModel::get_email_footer_watermark();
		$preview     = isset( $data['preview_text'] ) ? $data['preview_text'] : '';

		$personalizer = new EmailPersonalizer();
		$body         = $personalizer->personalizeBody( $body, $rand_hash, $preview, $editor_type, $watermark );

		$headers = isset( $data['header'] ) ? $data['header'] : '';
		if ( $to ) {
			return MM()->mailer->send( $to, $subject, $body, $headers );
		}
		return false;
	}
}
