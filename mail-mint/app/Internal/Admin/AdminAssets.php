<?php
/**
 * Mail Mint
 *
 * @author [MRM Team]
 * @email [support@getwpfunnels.com]
 * @create date 2022-08-09 11:03:17
 * @modify date 2022-08-09 11:03:17
 * @package /app/Internal/Admin
 */

namespace Mint\MRM\Internal\Admin;

use MailMintPro\App\Utilities\Helper\Integration;
use MailMintPro\App\Utilities\Helper\Telegram;
use MailMintPro\App\Utilities\Helper\WhatsApp;
use MailMintPro\App\Utilities\Helper\Vonage;
// Pro-only helpers (Twilio settings, custom date fields) still live on Pro's Common class.
use MailMintPro\Mint\Internal\AbandonedCart\Helper\Common;
use Mint\MRM\Internal\AbandonedCart\Helper\CartCommon;
use Mint\MRM\Internal\Constants;
use Mint\Mrm\Internal\Traits\Singleton;
use Mint\MRM\Utilites\Helper\Email;
use Mint\MRM\Utilities\Helper\PermissionManager;
use Mint\MRM\Utilities\Helper\TranslationString\TransStrings;
use Mint\MRM\Internal\Optin\UnsubscribeReasons;
use Mint\Utilities\CustomFonts;
use MintMail\App\Internal\Automation\HelperFunctions;
use MintMailPro\Mint_Pro_Helper;
use MRM\Common\MrmCommon;

/**
 * [Manage plugin's admin assets]
 *
 * @desc Manage plugin's admin assets
 * @package /app/Internal/Admin
 * @since 1.0.0
 */
class AdminAssets {

    use Singleton;

    /**
     * Initialize the plugin functionalities
     *
     * @since 1.0.0
     */
    public function __construct() {
        add_action( 'init', [ $this, 'register_all_scripts' ] );
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
        // An SMTP plugin being switched on/off changes the campaign-screen sending notice.
        add_action( 'activated_plugin', array( SendingHealth::class, 'clear_notice_cache' ) );
        add_action( 'deactivated_plugin', array( SendingHealth::class, 'clear_notice_cache' ) );
    }


    /**
     * Register all scripts and styles.
     *
     * @since 1.0.0
     *
     * @return void
     */
    public function register_all_scripts() {
        $this->register_styles( $this->get_styles() );
        $this->register_scripts( $this->get_scripts() );
    }


    /**
     * Add a button in a core button that is disabled by default
     *
     * @param array $buttons First-row list of TinyMCE buttons.
     * @return mixed
     * @since 1.0.0
     */
    public function my_mce_buttons_2( array $buttons ) {
        $buttons[] = 'wdm_mce_button';

        return $buttons;
    }


    /**
     * Get all styles.
     *
     * @since 1.0.0
     *
     * @return array
     */
    public function get_styles() {

        $styles = array(
            'mint-mail-css' => [
                'src'     => MRM_DIR_URL . 'assets/admin/dist/main.css',
                'version' => MRM_VERSION,
                'deps'    => [],
            ],
            'mint-mail-automation-editor-css' => [
                'src'     => MRM_DIR_URL . 'assets/admin/dist/automation_editor.css',
                'version' => MRM_VERSION,
                'deps'    => [],
            ],
        );

        if ( MINT_DEV_MODE ) {
            $styles['mint-mail-automation-editor-css'] = [
                'src'     => MRM_DIR_URL . 'assets/admin/dist/automation_editor.css',
                'version' => MRM_VERSION,
                'deps'    => [],
            ];
        }

        return $styles;
    }

    /**
     * Get all scripts.
     *
     * @since 1.0.0
     *
     * @return array
     */
    public function get_scripts() {
        $dependency         = require_once MRM_DIR_PATH . '/assets/admin/dist/main/index.min.asset.php';
        $editor_dependency  = require_once MRM_DIR_PATH . '/assets/admin/dist/automation_editor/index.min.asset.php';

        // Modules used by both the main app and the automation editor are
        // extracted into a single shared initial chunk by the `mmShared`
        // splitChunks cacheGroup in webpack.config.js. Webpack does not load
        // initial chunks itself, so it is registered here and declared as a
        // dependency of both entries — that also guarantees load order.
        //
        // Note the path: initial chunks are named by output.filename
        // ('[name]/index.min.js'), not output.chunkFilename, so this is
        // mm-shared/index.min.js rather than chunks/mm-shared.min.js.
        $shared_asset_file  = MRM_DIR_PATH . '/assets/admin/dist/mm-shared/index.min.asset.php';
        $has_shared_chunk   = file_exists( $shared_asset_file );
        $shared_dependency  = $has_shared_chunk ? require $shared_asset_file : array();

        $scripts = [];

        if ( $has_shared_chunk ) {
            $scripts['mail-mint-vendor'] = [
                'src'       => MRM_DIR_URL . 'assets/admin/dist/mm-shared/index.min.js',
                'version'   => ! empty( $shared_dependency['version'] ) ? $shared_dependency['version'] : MRM_VERSION,
                'deps'      => ! empty( $shared_dependency['dependencies'] ) ? $shared_dependency['dependencies'] : array(),
                'in_footer' => true,
            ];
        }

        $scripts += [
            'mail-mint-automation-editor' => [
                'src'     => MRM_DIR_URL . 'assets/admin/dist/automation_editor/index.min.js',
                'version'   => ! empty( $editor_dependency['version'] ) ? $editor_dependency['version'] : MRM_VERSION,
                'deps'      => $has_shared_chunk
                    ? array_merge( $editor_dependency['dependencies'], [ 'mail-mint-vendor' ] )
                    : $editor_dependency['dependencies'],
                'in_footer' => true,
            ],
            'mail-mint-js' => [
                'src'     => MRM_DIR_URL . 'assets/admin/dist/main/index.min.js',
                'version'   => ! empty( $dependency['version'] ) ? $dependency['version'] : MRM_VERSION,
                'deps'      => $has_shared_chunk
                    ? array_merge( $dependency['dependencies'], [ 'mail-mint-vendor' ] )
                    : $dependency['dependencies'],
                'in_footer' => true,
            ],
        ];

        if ( MINT_DEV_MODE ) {
            $scripts['mint-mail-automation-editor'] = [
                'src'       => MRM_DIR_URL . 'assets/admin/dist/vendors-src_components_Editor_Editor_tsx.min.js',
                'version'   => MRM_VERSION,
                'deps'      => [],
                'in_footer' => true,
            ];

        }

        return $scripts;
    }


    /**
     * Register styles.
     *
     * @param $styles
     *
     * @since 1.0.0
     */
    public function register_styles( $styles ) {
        foreach ( $styles as $handle => $style ) {
            wp_register_style( $handle, $style['src'], $style['deps'], $style['version'] );
        }
    }

    /**
     * Register scripts.
     *
     * @param $scripts
     *
     * @since 1.0.0
     *
     * @return void
     */
    public function register_scripts( $scripts ) {
        foreach ( $scripts as $handle => $script ) {
            wp_register_script( $handle, $script['src'], $script['deps'], $script['version'], $script['in_footer'] );
        }
    }


    /**
     * Enqueue admin styles and scripts.
     *
     * @param $hook
     * @return bool
     * @since 1.0.0
     */
    public function enqueue_admin_assets($hook) {
        wp_enqueue_script(
			MRM_PLUGIN_NAME,
			MRM_DIR_URL . 'assets/admin/js/admin.js',
			array( 'jquery' ),
			MRM_VERSION,
			true
		);

        wp_localize_script(
			MRM_PLUGIN_NAME,
			'mrm_admin_ajax',
			array(
				'ajaxurl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'promotional_banner_nonce' ),
			)
		);

        if ( ! $this->maybe_mrm_page( $hook ) ) {
            return false;
        }

	    $default         = array(
		    'business_name' => '',
		    'phone'         => '',
		    'business_address' => array(
                'address_line_1' => '',
                'postal'         => '',
                'city'           => '',
                'address_line_2' => '',
                'country'        => '',
                'state'          => '',
            ),
		    'logo_url'      => '',
	    );

        $recaptcha_default = MrmCommon::recaptcha_default_configuration();
        $wc_active         = MrmCommon::is_wc_active();

        $custom_fonts = new CustomFonts();
        $custom_fonts->enqueue_style();

        // Broadcasts.
        wp_tinymce_inline_scripts();
        wp_enqueue_editor();
        if ( 'toplevel_page_mrm-admin' === $hook ) {

            

            // Enqueue wp media.
            wp_enqueue_media();

            wp_enqueue_style( 'mint-mail-css' );
            wp_enqueue_style( 'mint-mail-email-editor' );
            wp_enqueue_script( 'mail-mint-js' );

            // Admin Name & Email Finding Starts
            $admin_email = get_option('admin_email');
            $admin_user = get_user_by('email', $admin_email);
            $admin_name = $admin_user ? $admin_user->display_name : '';
            
            // Get current user email.
            $current_user       = wp_get_current_user();
            $current_user_email = $current_user->user_email;

	        wp_localize_script(
		        'mail-mint-js',
		        'MRM_Vars',
		        array(
			        'ajaxurl'                        => admin_url( 'admin-ajax.php' ),
			        'api_base_url'                   => get_rest_url(),
			        'nonce'                          => wp_create_nonce( 'wp_rest' ),
			        'current_userID'                 => get_current_user_id(),
			        'editor_data_source'             => $this->get_editor_source(),
			        'admin_url'                      => get_admin_url(),
			        // pending | dismissed | hidden | completed; empty for sites that predate it.
			        'setup_wizard_status'            => current_user_can( 'manage_options' ) ? SetupWizard::get_status() : '',
			        'getting_started'                => SetupWizard::is_getting_started_active(),
			        'email_settings'                 => get_option( '_mrm_email_settings', Email::default_email_settings() ),
			        'is_wc_active'                   => $wc_active,
			        // False while the first order sync runs: a purchased products segment row then matches nobody, and says so.
			        'wc_order_index_ready'           => \Mint\MRM\Internal\Commerce\OrderIndexBuilder::is_complete(),
			        // False while old orders are filled with places, shipping and attributes: those rows then match nobody.
			        'wc_order_fill_ready'            => \Mint\MRM\Internal\Commerce\OrderIndexBuilder::is_filled(),
			        // False with a Pro that still runs its own segment engine: the builder then keeps the old purchased products row.
			        'segment_purchase_timeframe'     => \Mint\MRM\Internal\Admin\Segmentation\SegmentFilterService::purchaseTimeframeAvailable(),
			        // False with a Pro that counts segments without their grouping: the builder then keeps its old shape.
			        'segment_grouped_builder'        => \Mint\MRM\Internal\Admin\Segmentation\SegmentFilterService::groupedBuilderAvailable(),
			        // True with a Pro that lets segments use other segments: the Segment row, exclusion and If/Else condition.
			        'segment_membership'             => \Mint\MRM\Internal\Admin\Segmentation\SegmentFilterService::segmentRowAvailable(),
			        // True when Pro carries the AI segment builder and its licence is active (spec 0021).
			        'segment_ai_builder'             => \Mint\MRM\Internal\Admin\Segmentation\SegmentFilterService::aiBuilderAvailable(),
			        // Moves forward every night, so the counts on the suggested segment cards are counted again (spec 0021).
			        'segment_ideas_day'              => \Mint\MRM\Internal\Admin\Segmentation\SegmentIdeasRefresh::marker(),
			        // True with a Pro that knows the purchase conditions of spec 0006 (category, tag, coupon and the rest).
			        'purchase_filters'               => \Mint\MRM\Internal\Admin\Segmentation\SegmentFilterService::purchaseFiltersAvailable(),
			        // True when abandoned cart segment rows can be offered (spec 0007): WooCommerce on and a Pro that knows them.
			        'cart_filters'                   => $wc_active && \Mint\MRM\Internal\Admin\Segmentation\SegmentFilterService::cartFiltersAvailable(),
			        // False until every cart has its lines: product and category cart rows match nobody until then.
			        'cart_lines_ready'               => \Mint\MRM\Internal\AbandonedCart\Scheduler\CartLinesFill::is_ready(),
			        // True when Pro offers browsing segment rows (spec 0008), and whether Pro is recording right now.
			        'browse_filters'                 => \Mint\MRM\Internal\Admin\Segmentation\SegmentFilterService::browseFiltersAvailable(),
			        'browse_tracking_on'             => ! empty( get_option( '_mint_browse_tracking', array() )['enabled'] ),
			        // True when WPFunnels segment rows run (spec 0009), and whether past orders have been read.
			        'funnel_filters'                 => \Mint\MRM\Internal\Admin\Segmentation\SegmentFilterService::funnelFiltersAvailable(),
			        'funnel_fill_ready'              => 'done' === ( get_option( 'mint_funnel_fill' )['status'] ?? '' ),
			        // True when automation activity rows run (spec 0011), and whether past runs have been read.
			        'automation_filters'             => \Mint\MRM\Internal\Admin\Segmentation\SegmentFilterService::automationFiltersAvailable(),
			        'automation_fill_ready'          => 'done' === ( get_option( 'mint_automation_runs_fill' )['status'] ?? '' ),
			        // True when product review segment rows run (spec 0012).
			        'review_filters'                 => \Mint\MRM\Internal\Admin\Segmentation\SegmentFilterService::reviewFiltersAvailable(),
			        // True when WooCommerce Subscriptions segment rows run (spec 0013).
			        'subscription_filters'           => \Mint\MRM\Internal\Admin\Segmentation\SegmentFilterService::subscriptionFiltersAvailable(),
			        // True when WooCommerce Memberships segment rows run (spec 0014).
			        'membership_filters'             => \Mint\MRM\Internal\Admin\Segmentation\SegmentFilterService::membershipFiltersAvailable(),
			        // True when RFM segment rows run (spec 0016).
			        'rfm_filters'                    => \Mint\MRM\Internal\Admin\Segmentation\SegmentFilterService::rfmFiltersAvailable(),
			        // True when engagement tier segment rows run (spec 0017).
			        'engagement_filters'             => \Mint\MRM\Internal\Admin\Segmentation\SegmentFilterService::engagementFiltersAvailable(),
			        // True when Mail Mint form segment rows run (spec 0019).
			        'form_filters'                   => \Mint\MRM\Internal\Admin\Segmentation\SegmentFilterService::formFiltersAvailable(),
			        'tutor_filters'                  => \Mint\MRM\Internal\Admin\Segmentation\SegmentFilterService::tutorFiltersAvailable() && defined( 'TUTOR_VERSION' ),
			        'lifter_filters'                 => \Mint\MRM\Internal\Admin\Segmentation\SegmentFilterService::lifterFiltersAvailable() && defined( 'LLMS_VERSION' ),
			        'memberpress_filters'            => \Mint\MRM\Internal\Admin\Segmentation\SegmentFilterService::memberpressFiltersAvailable() && defined( 'MEPR_VERSION' ),
			        'learndash_filters'              => \Mint\MRM\Internal\Admin\Segmentation\SegmentFilterService::learndashFiltersAvailable() && defined( 'LEARNDASH_VERSION' ),
			        'affiliatewp_filters'            => \Mint\MRM\Internal\Admin\Segmentation\SegmentFilterService::affiliatewpFiltersAvailable() && defined( 'AFFILIATEWP_VERSION' ),
			        // True when the custom event segment rows run (spec 0020).
			        'event_filters'                  => \Mint\MRM\Internal\Admin\Segmentation\SegmentFilterService::eventFiltersAvailable(),
			        // True when prediction segment rows run (spec 0018).
			        'prediction_filters'             => \Mint\MRM\Internal\Admin\Segmentation\SegmentFilterService::predictionFiltersAvailable(),
			        // True when Creator LMS segment rows run (spec 0010).
			        'lms_filters'                    => \Mint\MRM\Internal\Admin\Segmentation\SegmentFilterService::lmsFiltersAvailable(),
			        'condition_post_types'           => MrmCommon::get_condition_post_types(),
			        'available_integrations'         => $this->get_available_integrations(),
			        'start_of_week'                  => get_option( 'start_of_week', 1 ),
			        'unsubscribe_url'                => home_url(),
			        'preference_url'                 => home_url(),
			        'business_basic_settings'        => get_option( '_mrm_business_basic_info_setting', $default ),
			        'business_social_settings'       => get_option( '_mrm_business_social_info_setting', array( 'socialMedia' => array() ) ),
			        'date_format'                    => get_option( 'date_format', 'F j, Y' ),
			        'time_format'                    => get_option( 'time_format', 'g:i a' ),
			        'local_time'                     => date_i18n( 'Y-m-d H:i:s' ),
			        'timezone'                       => MrmCommon::get_site_timezone_info(),
			        'site_url'                       => site_url(),
			        'currency_format'                => $wc_active ? html_entity_decode( get_woocommerce_currency_symbol() ) : '',
			        'is_mailmint_pro_active'         => MrmCommon::is_mailmint_pro_active(),
			        'is_mailmint_pro_license_active' => MrmCommon::is_mailmint_pro_license_active(),
			        // Older Pro versions evaluate "Email was sent" with no campaign as "no contacts", so
			        // the campaign stays required for that filter until Pro reports support for it.
			        'ee_sent_campaign_optional'      => ! defined( 'MAIL_MINT_PRO_VERSION' ) || (bool) apply_filters( 'mail_mint_segment_email_sent_campaign_optional', false ),
			        'is_edd_active'                  => HelperFunctions::is_edd_active(),
			        'is_rextheme_active'             => HelperFunctions::is_rextheme_active(),
                    'contacts_map_attrs'             => MrmCommon::import_contacts_map_attrs(),
                    'open_ai_key'                    => MrmCommon::is_mailmint_pro_active() && MrmCommon::is_mailmint_pro_version_compatible('1.15.2') ? Integration::get_open_ai_secret_key() : array(),
                    'recaptcha_settings'             => get_option( '_mint_recaptcha_settings', $recaptcha_default ),
                    'exist_contact_field'            => Constants::get_exsiting_fields_array(),
                    'contact_general_fields'         => MrmCommon::get_contact_general_fields(),
                    'cart_settings'                  => $wc_active ? CartCommon::get_abandoned_cart_settings() : array(),
                    'wc_order_statuses'              => $wc_active ? CartCommon::get_selectable_order_statuses() : array(),
                    // Cart recovery emails never send to a pending contact, so the cart
                    // settings screen needs to know whether double opt-in is on in order
                    // to warn about it. See the notice in Settings/AbandonedCart.jsx.
                    'is_double_optin_enabled'        => MrmCommon::is_double_optin_enable(),
                    'images_url'                     => plugins_url( 'Email-Templates/images', __FILE__ ) . '/',
                    'mint_page'                      => 'campaign',
                    'is_learndash_active'            => HelperFunctions::is_learndash_lms_active(),
                    'is_tutor_active'                => HelperFunctions::is_tutor_active(),
                    'is_memberpress_active'          => HelperFunctions::is_memberpress_active(),
                    'mint_trans'                     => TransStrings::getStrings(),
                    'total_batches'                  => MrmCommon::get_total_batches(),
                    'wp_uuid4'                       => wp_generate_uuid4(),
                    'is_lifterlms_active'            => HelperFunctions::is_lifter_lms_active(),
                    'is_bp_active'                   => HelperFunctions::is_buddypress_active(),
                    'is_bb_active'                   => HelperFunctions::is_buddypress_active() && MrmCommon::is_mailmint_pro_active(),
                    'bp_label'                       => HelperFunctions::get_buddypress_label(),
                    'admin_img_url'                  => MRM_DIR_URL.'admin/assets/images',
                    'admin_name'                     => $admin_name,
                    'admin_email'                    => $admin_email,
                    'address'                        => MrmCommon::get_business_full_address(),
                    'current_user_email'             => $current_user_email,
                    'current_user_login'             => $current_user->user_login,
                    'current_user_name'              => $current_user->display_name,
                    'current_user_first_name'        => $current_user->first_name,
                    'bounce_configs'                 => MrmCommon::get_bounce_configs(),
                    'is_wcs_active'                  => HelperFunctions::is_woocommerce_subscription_active(),
                    'is_wcm_active'                  => HelperFunctions::is_woocommerce_membership_active(),
                    'permissions'                    => PermissionManager::get_readable_permissions(),
                    'is_wcw_active'                  => HelperFunctions::is_woocommerce_wishlist_active(),
                    'is_fluent_booking_active'       => HelperFunctions::is_fluent_booking_active(),
                    'is_affiliatewp_active'          => HelperFunctions::is_affiliatewp_active(),
                    'is_learndash_active'            => HelperFunctions::is_learndash_lms_active(),
                    'is_creatorlms_active'           => HelperFunctions::is_creatorlms_active(),
                    'is_creatorlms_pro_active'       => HelperFunctions::is_creatorlms_pro_active(),
                    'is_edd_sl_active'               => HelperFunctions::is_edd_software_licensing_active(),
                    // Pro: active contact data providers per tab (courses, memberships, bookings, affiliate).
                    'contact_data_providers'         => MrmCommon::is_mailmint_pro_active() && method_exists( Mint_Pro_Helper::class, 'get_contact_data_providers' ) ? Mint_Pro_Helper::get_contact_data_providers() : null,
                    'is_mailpoet_active'             => HelperFunctions::is_mailpoet_active(),
                    'is_wc_st_active'                => MrmCommon::is_mailmint_pro_active() && MrmCommon::is_mailmint_pro_version_compatible('1.18.6') ? Mint_Pro_Helper::is_wc_shipment_tracking_active() : false,
                    'is_wc_ads_active'               => MrmCommon::is_mailmint_pro_active() && MrmCommon::is_mailmint_pro_version_compatible('1.18.6') ? Mint_Pro_Helper::is_wc_advanced_shipment_tracking_active() : false,
                    'is_zerobounce_connected'        => MrmCommon::is_mailmint_pro_active() && method_exists('MailMintPro\App\Utilities\Helper\Integration', 'is_zero_bounce_connected') ? Integration::is_zero_bounce_connected() : false,
                    'is_wpf_active'                  => MrmCommon::is_wpfnl_active(),
                    'smtp_notice'                    => MrmCommon::find_active_smtp_plugin(),
                    // Read by the campaign screens' MaillerWaring notice (key spelling is what the JS expects).
                    'smtp_warring'                   => SendingHealth::get_campaign_notice(),
                    'mint_mail_home_url'             => home_url(),
                    // Required by the form preview iframe (see FormBuilderHelper::mint_form_builder_preview).
                    'form_preview_nonce'             => wp_create_nonce( 'mint_form_preview' ),
                    'unsubscribe_reasons'            => UnsubscribeReasons::get_reasons(),
                    'wp_user_roles'                  => MrmCommon::get_wp_user_roles(),
                    'ai_settings'                    => \Mint\MRM\Internal\AI\Settings\AISettings::publicState(),
		        )
	        );
        }

        if ( 'mail-mint_page_mint-mail-automation-editor' === $hook ) {
            wp_enqueue_style( 'mint-mail-automation-editor-css' );
            
            // Enqueue wp media.
            wp_enqueue_media();

            wp_enqueue_script( 'mail-mint-vendor' );
            wp_enqueue_script( 'mail-mint-mjml' );
            wp_enqueue_script( 'mail-mint-automation-editor' );

            // Get current user email.
            $current_user       = wp_get_current_user();
            $current_user_email = $current_user->user_email;

	        wp_localize_script(
		        'mail-mint-automation-editor',
		        'MRM_Vars',
		        array(
			        'ajaxurl'                        => admin_url( 'admin-ajax.php' ),
			        'api_base_url'                   => get_rest_url(),
			        'nonce'                          => wp_create_nonce( 'wp_rest' ),
			        'current_userID'                 => get_current_user_id(),
			        'editor_data_source'             => $this->get_editor_source(),
			        'admin_url'                      => get_admin_url(),
			        'email_settings'                 => get_option( '_mrm_email_settings', Email::default_email_settings() ),
			        'is_wc_active'                   => HelperFunctions::is_wc_active(),
			        // True with a Pro that checks saved segments: the If/Else "Saved segment" condition.
			        'segment_membership'             => \Mint\MRM\Internal\Admin\Segmentation\SegmentFilterService::segmentRowAvailable(),
			        // True when Pro carries the AI segment builder and its licence is active (spec 0021).
			        'segment_ai_builder'             => \Mint\MRM\Internal\Admin\Segmentation\SegmentFilterService::aiBuilderAvailable(),
			        // Moves forward every night, so the counts on the suggested segment cards are counted again (spec 0021).
			        'segment_ideas_day'              => \Mint\MRM\Internal\Admin\Segmentation\SegmentIdeasRefresh::marker(),
			        'business_basic_settings'        => get_option( '_mrm_business_basic_info_setting', $default ),
			        'business_social_settings'       => get_option( '_mrm_business_social_info_setting', array( 'socialMedia' => array() ) ),
			        'date_format'                    => get_option( 'date_format', 'F j, Y' ),
			        'time_format'                    => get_option( 'time_format', 'H:i' ),
			        'gmt_offset'                     => get_option('gmt_offset'),
			        'admin_email'                    => get_bloginfo( 'admin_email' ),
			        'sequences'                      => HelperFunctions::get_sequences(),
			        'is_mailmint_pro_active'         => MrmCommon::is_mailmint_pro_active(),
			        'is_mailmint_pro_license_active' => MrmCommon::is_mailmint_pro_license_active(),
			        'is_edd_active'                  => HelperFunctions::is_edd_active(),
			        'is_rextheme_active'             => HelperFunctions::is_rextheme_active(),
			        'is_tutor_active'                => HelperFunctions::is_tutor_active(),
			        'is_gform_active'                => HelperFunctions::is_gform_active(),
			        'get_gforms'                     => HelperFunctions::get_gform_forms(),
                    'is_jetform_active'              => HelperFunctions::is_jetform_active(),
			        'get_mailmint_forms'             => HelperFunctions::get_mailmint_forms(),
                    'open_ai_key'                    => MrmCommon::is_mailmint_pro_active() && MrmCommon::is_mailmint_pro_version_compatible('1.15.2') ? Integration::get_open_ai_secret_key() : array(),
                    'is_fluentform_active'           => HelperFunctions::is_fluentform_active(),
                    'contact_general_fields'         => MrmCommon::get_contact_general_fields(),
                    'cart_settings'                  => $wc_active ? CartCommon::get_abandoned_cart_settings() : array(),
                    'images_url'                     => plugins_url( 'Email-Templates/images', __FILE__ ) . '/',
                    'mint_page'                      => 'automation',
                    'is_contact_form_active'         => HelperFunctions::is_contact_form_7_active(),
                    'is_learndash_active'            => HelperFunctions::is_learndash_lms_active(),
                    'is_memberpress_active'          => HelperFunctions::is_memberpress_active(),
                    'mint_trans'                     => TransStrings::getStrings(),
                    'wc_order_statuses'              => HelperFunctions::get_woocommerce_order_statuses(),
                    'twilio_settings'                => MrmCommon::is_mailmint_pro_active() && MrmCommon::is_mailmint_pro_version_compatible( '1.9.3' ) ? Common::get_twilio_settings() : array(),
                    // Public subset only: the bot token stays on the server.
                    'telegram_settings'              => MrmCommon::is_mailmint_pro_active() && class_exists( 'MailMintPro\\App\\Utilities\\Helper\\Telegram' ) ? Telegram::get_public_settings() : array(),
                    // Public subset only: the access token stays on the server.
                    'whatsapp_settings'              => MrmCommon::is_mailmint_pro_active() && class_exists( 'MailMintPro\\App\\Utilities\\Helper\\WhatsApp' ) ? WhatsApp::get_public_settings() : array(),
                    // Public subset only: the API key and secret stay on the server.
                    'vonage_settings'                => MrmCommon::is_mailmint_pro_active() && class_exists( 'MailMintPro\\App\\Utilities\\Helper\\Vonage' ) ? Vonage::get_public_settings() : array(),
                    'available_integrations'         => $this->get_available_integrations(),
                    'local_time'                     => date_i18n( 'Y-m-d H:i:s' ),
                    'timezone'                       => MrmCommon::get_site_timezone_info(),
                    'date_fields'                  => MrmCommon::is_mailmint_pro_active() && MrmCommon::is_mailmint_pro_version_compatible( '1.12.0' ) ? Common::get_date_fields() : array(),
                    'is_lifterlms_active'            => HelperFunctions::is_lifter_lms_active(),
                    'is_bricks_active'               => HelperFunctions::is_bricks_active(),
                    'is_bricksforge_active'          => HelperFunctions::is_bricksforge_active(),
                    'is_wcs_active'                  => HelperFunctions::is_woocommerce_subscription_active(),
                    'wcs_order_statuses'             => MrmCommon::is_mailmint_pro_active() && MrmCommon::is_mailmint_pro_version_compatible( '1.15.0' ) ? Mint_Pro_Helper::get_wcs_order_statuses() : false,
                    'is_wcm_active'                  => HelperFunctions::is_woocommerce_membership_active(),
                    'wcm_plans'                      => MrmCommon::is_mailmint_pro_active() && MrmCommon::is_mailmint_pro_version_compatible( '1.15.0' ) ? Mint_Pro_Helper::get_wcm_plans() : false,
                    'wcm_plan_statuses'              => MrmCommon::is_mailmint_pro_active() && MrmCommon::is_mailmint_pro_version_compatible( '1.15.0' ) ? Mint_Pro_Helper::get_wcm_plan_statuses() : false,
                    'is_wcw_active'                  => HelperFunctions::is_woocommerce_wishlist_active(),
                    'contacts_map_attrs'             => MrmCommon::import_contacts_map_attrs(),
                    'address'                        => MrmCommon::get_business_full_address(),
                    'current_user_email'             => $current_user_email,
                    'condition_fields'               => MrmCommon::is_mailmint_pro_active() && MrmCommon::is_mailmint_pro_version_compatible('1.16.1') ? Mint_Pro_Helper::get_automation_condition_fields() : false,
                    'is_wp_form_active'              => HelperFunctions::is_wp_form_active(),
                    'text_fields'                    => MrmCommon::is_mailmint_pro_active() && MrmCommon::is_mailmint_pro_version_compatible('1.17.2') ? Mint_Pro_Helper::get_text_type_fields() : false,
                    'is_fluent_booking_active'       => HelperFunctions::is_fluent_booking_active(),
                    'is_affiliatewp_active'          => HelperFunctions::is_affiliatewp_active(),
                    'is_learndash_active'            => HelperFunctions::is_learndash_lms_active(),
                    'is_creatorlms_active'           => HelperFunctions::is_creatorlms_active(),
                    'is_creatorlms_pro_active'       => HelperFunctions::is_creatorlms_pro_active(),
                    'is_edd_sl_active'               => HelperFunctions::is_edd_software_licensing_active(),
                    'is_wc_st_active'                => MrmCommon::is_mailmint_pro_active() && MrmCommon::is_mailmint_pro_version_compatible('1.18.6') ? Mint_Pro_Helper::is_wc_shipment_tracking_active() : false,
                    'is_wc_ads_active'               => MrmCommon::is_mailmint_pro_active() && MrmCommon::is_mailmint_pro_version_compatible('1.18.6') ? Mint_Pro_Helper::is_wc_advanced_shipment_tracking_active() : false,
                    'is_wpf_active'                  => MrmCommon::is_wpfnl_active(),
                    'is_elementor_pro_active'        => HelperFunctions::is_elementor_pro_active(),
                    'ai_settings'                    => \Mint\MRM\Internal\AI\Settings\AISettings::publicState(),
		        )
	        );
        }

    }



    /**
     * Check if the current page is CRM page or not
     *
     * @param string $hook Hook suffix of current admin page.
     *
     * @return bool
     * @since 1.0.0
     */
    private function maybe_mrm_page( string $hook ) {
        return 'toplevel_page_mrm-admin' === $hook || 'mail-mint_page_mint-mail-automation-editor' === $hook;
    }

    /**
     * Integrations the active Pro release can run.
     *
     * An active Pro release older than these integrations lacks their REST routes and
     * automation actions, so their integration cards and automation steps are hidden.
     *
     * @return array
     * @since 1.31.7
     */
    private function get_available_integrations() {
        return array(
            'telegram' => ! MrmCommon::is_mailmint_pro_active() || class_exists( 'MailMintPro\\App\\Utilities\\Helper\\Telegram' ),
            'whatsapp' => ! MrmCommon::is_mailmint_pro_active() || class_exists( 'MailMintPro\\App\\Utilities\\Helper\\WhatsApp' ),
            'vonage'   => ! MrmCommon::is_mailmint_pro_active() || class_exists( 'MailMintPro\\App\\Utilities\\Helper\\Vonage' ),
        );
    }



    /**
     * Get editor source data
     *
     * @return array
     * @since 1.0.0
     */
    private function get_editor_source() {
        // get product categories for email builder.
        $wc_categories = $this->get_formatted_wc_categories();
        $wp_categories = $this->get_formatted_wp_post_categories();

        return apply_filters(
            'plugin_hook_name',
            array(
                'product_categories' => $wc_categories,
                'post_categories'    => $wp_categories,
                'placeholder_image'  => MRM_DIR_URL . 'admin/assets/images/mint-placeholder.png'
            )
        );
    }



    /**
     * Get the WooCommerce product categories
     *
     * @return array
     * @since 1.0.0
     */
    private function get_formatted_wc_categories() {
        $taxonomy     = 'product_cat';
        $orderby      = 'name';
        $show_count   = 0;
        $pad_counts   = 0;
        $hierarchical = 1;
        $title        = '';
        $empty        = 0;

        $args               = array(
            'taxonomy'     => $taxonomy,
            'orderby'      => $orderby,
            'show_count'   => $show_count,
            'pad_counts'   => $pad_counts,
            'hierarchical' => $hierarchical,
            'title_li'     => $title,
            'hide_empty'   => $empty,
        );
        $product_categories = get_categories( $args );
        $wc_categories      = array();
        foreach ( $product_categories as $product_cat ) {
            $wc_categories[] = array(
                'value' => $product_cat->term_id,
                'label' => $product_cat->name,
            );
        }

        return $wc_categories;
    }


    /**
     * Get the WordPress post categories
     *
     * @return array
     * @since 1.0.0
     */
    private function get_formatted_wp_post_categories() {
        $taxonomy     = 'category';
        $orderby      = 'name';
        $show_count   = 0;
        $pad_counts   = 0;
        $hierarchical = 1;
        $title        = '';
        $empty        = 0;

        $args               = array(
            'taxonomy'     => $taxonomy,
            'orderby'      => $orderby,
            'show_count'   => $show_count,
            'pad_counts'   => $pad_counts,
            'hierarchical' => $hierarchical,
            'title_li'     => $title,
            'hide_empty'   => $empty,
        );
        $post_categories = get_categories( $args );
        $categories      = array();
        foreach ( $post_categories as $post_cat ) {
            $categories[] = array(
                'value' => $post_cat->term_id,
                'label' => $post_cat->name,
            );
        }
        return $categories;
    }
}