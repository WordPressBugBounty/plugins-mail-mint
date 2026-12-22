<?php

namespace Mint\MRM\Internal\Admin;

use MRM\Common\MrmCommon;

/**
 * SpecialOccasionBanner Class
 *
 * This class is responsible for displaying a special occasion banner in the WordPress admin.
 *
 * @package YourVendor\SpecialOccasionPlugin
 */
class SpecialOccasionBanner
{
    /**
     * Site-time datetime when the logo switches from Merry Christmas to Happy New Year.
     *
     * @var string
     */
    const NEW_YEAR_START = '2027-01-01 00:00:00';


    /**
     * The occasion identifier.
     *
     * @var string
     */
    private $occasion;

    /**
     * The start date and time for displaying the banner.
     *
     * @var int
     */
    private $start_date;

    /**
     * The end date and time for displaying the banner.
     *
     * @var int
     */
    private $end_date;

    /**
     * Constructor method for SpecialOccasionBanner class.
     *
     * @param string $occasion   The occasion identifier.
     * @param string $start_date The start date and time for displaying the banner.
     * @param string $end_date   The end date and time for displaying the banner.
     */
    public function __construct($occasion, $start_date, $end_date)
    {
        $this->occasion = $occasion;
        $this->start_date = strtotime($start_date);
        $this->end_date = strtotime($end_date);

        // Hook into the admin_notices action to display the banner
        add_action('admin_notices', array($this, 'display_banner'));

        // Add styles
        add_action('admin_head', array($this, 'add_styles'));
    }

    /**
     * Displays the special occasion banner if the current date and time are within the specified range.
     */
    public function display_banner()
    {
        $screen = get_current_screen();
        $promotional_notice_pages = ['dashboard', 'plugins', 'toplevel_page_mrm-admin'];
        $current_date_time = current_time('timestamp');
        $btn_link = 'https://getwpfunnels.com/pricing/?utm_source=plugin&utm_medium=dashboard-banner-mm&utm_campaign=holiday2026';

        if (!in_array($screen->id, $promotional_notice_pages)) {
            return;
        }

        if (defined('MAIL_MINT_PRO_VERSION') || ($current_date_time < $this->start_date || $current_date_time > $this->end_date) || 'no' === get_option('_is_show_holiday_2026_banner')) {
            return;
        }

        // WPFunnels free shows its own banner on the shared screens, but never on Mail Mint's page.
        if ('toplevel_page_mrm-admin' !== $screen->id && MrmCommon::is_wpfnl_active() && !defined('WPFNL_PRO_VERSION')) {
            return;
        }

        ?>

        <div class="gwpf-promotional-notice mailmint-promotional-notice <?php echo esc_attr($this->occasion); ?>-banner notice wp-exclude-emoji">
            <section class="mint-xmas-banner" aria-label="<?php esc_attr_e('Mail Mint Christmas offer', 'mrm'); ?>">
                <?php
                $is_new_year = $current_date_time >= strtotime(self::NEW_YEAR_START);
                $logo_file = $is_new_year ? 'happy-new-year.png' : 'merry-christmas.png';
                $logo_w    = $is_new_year ? 123 : 84;
                $logo_h    = $is_new_year ? 43 : 50;
                ?>
                <div class="mint-xmas-banner__content<?php echo $is_new_year ? ' mint-xmas-banner__content--new-year' : ''; ?>">
                    <figure class="mint-xmas-banner__logo">
                        <img src="<?php echo esc_url(MRM_DIR_URL . 'admin/assets/images/promotional/' . $logo_file); ?>" alt="<?php echo $is_new_year ? esc_attr__( 'Happy New Year 2027', 'mrm' ) : esc_attr__( 'Merry Christmas', 'mrm' ); ?>" width="<?php echo (int) $logo_w; ?>" height="<?php echo (int) $logo_h; ?>">
                    </figure>

                    <p class="mint-xmas-banner__text">
                        <?php esc_html_e('Get Ready To Sell More Next Year With', 'mrm'); ?>
                        <span class="mint-xmas-banner__offer"><?php esc_html_e('30% OFF!', 'mrm'); ?></span>
                    </p>

                    <a href="<?php echo esc_url($btn_link); ?>" class="mint-xmas-banner__cta" target="_blank" rel="noopener noreferrer">
                        <?php esc_html_e('View Offer', 'mrm'); ?>
                        <svg width="10" height="10" fill="none" viewBox="0 0 10 10" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="1.6" d="M1 9L9 1m0 0H2.5M9 1v6.5"/></svg>
                    </a>
                </div>

                <button class="close-promotional-banner" type="button" aria-label="<?php esc_attr_e('Close banner', 'mrm'); ?>">
                    <svg width="9" height="9" fill="none" viewBox="0 0 8 8" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><path stroke="currentColor" stroke-linecap="round" stroke-width="1.2" d="M7.5.5l-7 7m0-7l7 7"/></svg>
                </button>
            </section>
        </div>
    <?php
    }

    /**
     * Adds internal CSS styles for the special occasion banners.
     */
    public function add_styles()
    {
        $font_url = MRM_DIR_URL . 'admin/assets/fonts/campaign-font/';
    ?>
        <script id="mailmint-promotional-banner-wizard-sync">
            /**
             * The setup wizard is a hash route, so it cannot be detected server-side.
             * Sync the flag class as early as possible (admin_head) so the banner never
             * flashes before Hooks::remove_jetpack_note_from_mail_mint() runs in the footer.
             */
            (function() {
                function mintSyncPromoWizardClass() {
                    document.documentElement.classList.toggle(
                        'mrm-setup-wizard',
                        window.location.href.indexOf('setup-wizard') !== -1
                    );
                }

                mintSyncPromoWizardClass();
                window.addEventListener('hashchange', mintSyncPromoWizardClass);
            })();
        </script>

        <style id="mailmint-promotional-banner-style">
            @font-face {
                font-family: 'Mint Promo Inter';
                src: url(<?php echo esc_url($font_url . 'Inter-Regular.woff2'); ?>) format('woff2');
                font-weight: 400;
                font-style: normal;
                font-display: swap;
            }

            @font-face {
                font-family: 'Mint Promo Inter';
                src: url(<?php echo esc_url($font_url . 'Inter-SemiBold.woff2'); ?>) format('woff2');
                font-weight: 600;
                font-style: normal;
                font-display: swap;
            }

            @font-face {
                font-family: 'Mint Promo Inter';
                src: url(<?php echo esc_url($font_url . 'Inter-Bold.woff2'); ?>) format('woff2');
                font-weight: 700 800;
                font-style: normal;
                font-display: swap;
            }

            @font-face {
                font-family: 'Mint Promo Circular';
                src: url(<?php echo esc_url($font_url . 'CircularStd-Book.woff2'); ?>) format('woff2');
                font-weight: 400;
                font-style: normal;
                font-display: swap;
            }

            @font-face {
                font-family: 'Mint Promo Circular';
                src: url(<?php echo esc_url($font_url . 'CircularStd-Bold.woff2'); ?>) format('woff2');
                font-weight: 700;
                font-style: normal;
                font-display: swap;
            }

            /* Never promote inside the setup wizard. */
            html.mrm-setup-wizard .mailmint-promotional-notice {
                display: none !important;
            }

            .gwpf-promotional-notice.notice {
                border: none;
                padding: 0;
                display: block;
                background: transparent;
                margin: 20px 0;
                box-shadow: none !important;
            }

            .mailmint-promotional-notice .mint-xmas-banner,
            .mailmint-promotional-notice .mint-xmas-banner * {
                box-sizing: border-box;
            }

            /* Measured from the 1920px design: 60px bar, content block centered. */
            .mailmint-promotional-notice .mint-xmas-banner {
                position: relative;
                display: flex;
                align-items: center;
                justify-content: center;
                min-height: 60px;
                padding: 0 64px;
                background-color: #211183;
                background-image: linear-gradient(101.59deg, #02c4fb -6.28%, #211183 7.75%, #211183 82.48%, #affe4b 112.73%);
                color: #fff;
                font-family: 'Mint Promo Circular', 'Mint Promo Inter', 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
            }

            .mailmint-promotional-notice .mint-xmas-banner__content {
                display: flex;
                align-items: center;
                justify-content: center;
            }

            .mailmint-promotional-notice .mint-xmas-banner__logo {
                flex-shrink: 0;
                width: 84px;
                height: 50px;
                margin: 0 15px 0 0;
                padding: 0;
            }

            .mailmint-promotional-notice .mint-xmas-banner__logo img {
                display: block;
                width: 84px;
                height: 50px;
                max-width: none;
            }

            .mailmint-promotional-notice .mint-xmas-banner__text {
                margin: 0 19px 0 0;
                font-size: 16px;
                font-weight: 400;
                line-height: 30px;
                text-transform: capitalize;
                color: #fff;
                white-space: nowrap;
            }

            .mailmint-promotional-notice .mint-xmas-banner__offer {
                font-weight: 700;
                color: #02c4fb;
            }

            /* New Year phase: 123x43 logo, 36px logo-to-text gap. */
            .mailmint-promotional-notice .mint-xmas-banner__content--new-year .mint-xmas-banner__logo {
                position: relative;
                width: 123px;
                height: 43px;
                margin-right: 36px;
            }

            .mailmint-promotional-notice .mint-xmas-banner__content--new-year .mint-xmas-banner__logo img {
                width: 123px;
                height: 43px;
            }

            /* 1px x 33px divider, 18px after the logo (17px before the text). */
            .mailmint-promotional-notice .mint-xmas-banner__content--new-year .mint-xmas-banner__logo::after {
                content: '';
                position: absolute;
                top: 50%;
                left: calc(100% + 18px);
                width: 1px;
                height: 33px;
                margin-top: -16.5px;
                background: rgba(90, 65, 147, .7);
            }

            .mailmint-promotional-notice .mint-xmas-banner__cta {
                display: inline-flex;
                align-items: center;
                justify-content: center;
                gap: 6px;
                flex-shrink: 0;
                width: 119px;
                height: 32px;
                padding: 0;
                font-family: 'Mint Promo Inter', 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
                font-size: 14px;
                font-weight: 700;
                line-height: 12px;
                letter-spacing: -0.084px;
                color: #1a0d65;
                text-decoration: none;
                white-space: nowrap;
                background: #fff;
                border-radius: 100px;
                box-shadow: 0 4px 10px rgba(110, 66, 211, .3);
                transition: transform .15s ease, box-shadow .2s ease;
            }

            .mailmint-promotional-notice .mint-xmas-banner__cta:hover,
            .mailmint-promotional-notice .mint-xmas-banner__cta:focus,
            .mailmint-promotional-notice .mint-xmas-banner__cta:visited {
                color: #1a0d65;
                text-decoration: none;
            }

            .mailmint-promotional-notice .mint-xmas-banner__cta:hover,
            .mailmint-promotional-notice .mint-xmas-banner__cta:focus {
                transform: translateY(-1px);
                box-shadow: 0 6px 14px rgba(110, 66, 211, .4);
            }

            .mailmint-promotional-notice .close-promotional-banner {
                position: absolute;
                top: 50%;
                right: 24px;
                display: flex;
                align-items: center;
                justify-content: center;
                width: 30px;
                height: 30px;
                margin-top: -15px;
                padding: 0;
                color: rgba(255, 255, 255, .7);
                background: transparent;
                border: none;
                border-radius: 50%;
                cursor: pointer;
                transition: color .2s ease, background .2s ease;
            }

            .mailmint-promotional-notice .close-promotional-banner:hover,
            .mailmint-promotional-notice .close-promotional-banner:focus {
                color: #fff;
                background: rgba(255, 255, 255, .15);
                outline: none;
            }

            @media only screen and (max-width: 1080px) {
                .mailmint-promotional-notice .mint-xmas-banner {
                    /* 50px logo + 5px + 5px = 60px bar on one line. */
                    padding: 5px 48px 5px 20px;
                }

                .mailmint-promotional-notice .mint-xmas-banner__content {
                    flex-wrap: wrap;
                    gap: 6px 15px;
                }

                .mailmint-promotional-notice .mint-xmas-banner__logo,
                .mailmint-promotional-notice .mint-xmas-banner__text {
                    margin-right: 0;
                }

                .mailmint-promotional-notice .mint-xmas-banner__text {
                    white-space: normal;
                }

                /* Keep the 36px logo-to-text gap (15px flex gap + 21px). */
                .mailmint-promotional-notice .mint-xmas-banner__content--new-year .mint-xmas-banner__logo {
                    margin-right: 21px;
                }

                .mailmint-promotional-notice .close-promotional-banner {
                    right: 8px;
                }
            }
            /* New Year phase, 783-1080px: the 123x43 logo + 36px gap + divider is ~60px wider than the Christmas lockup, so scale it down to keep one 60px line clear of the close button. */
            @media only screen and (min-width: 783px) and (max-width: 1080px) {
                .mailmint-promotional-notice .mint-xmas-banner__content--new-year .mint-xmas-banner__logo {
                    width: 92px;
                    height: 32px;
                    margin-right: 0;
                }

                .mailmint-promotional-notice .mint-xmas-banner__content--new-year .mint-xmas-banner__logo img {
                    width: 92px;
                    height: 32px;
                }

                .mailmint-promotional-notice .mint-xmas-banner__content--new-year .mint-xmas-banner__logo::after {
                    display: none;
                }
            }
            /* 783-920px: the admin menu leaves too little room, so tighten the lockup (smaller logo, 12px copy, 100px CTA) to keep one 60px line clear of the close button. */
            @media only screen and (min-width: 783px) and (max-width: 920px) {
                .mailmint-promotional-notice .mint-xmas-banner {
                    padding: 5px 46px 5px 16px;
                }

                .mailmint-promotional-notice .mint-xmas-banner__content {
                    flex-wrap: nowrap;
                    gap: 0 10px;
                }

                .mailmint-promotional-notice .mint-xmas-banner__text {
                    font-size: 12px;
                    line-height: 20px;
                    white-space: nowrap;
                }

                .mailmint-promotional-notice .mint-xmas-banner__cta {
                    width: 100px;
                }

                .mailmint-promotional-notice .mint-xmas-banner__logo {
                    width: 60px;
                    height: 36px;
                }

                .mailmint-promotional-notice .mint-xmas-banner__logo img {
                    width: 60px;
                    height: 36px;
                }

                .mailmint-promotional-notice .mint-xmas-banner__content--new-year .mint-xmas-banner__logo {
                    width: 80px;
                    height: 28px;
                }

                .mailmint-promotional-notice .mint-xmas-banner__content--new-year .mint-xmas-banner__logo img {
                    width: 80px;
                    height: 28px;
                }
            }

        </style>

<?php
    }
}
