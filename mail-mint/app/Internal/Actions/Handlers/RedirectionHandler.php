<?php

/**
 * This class is responsible for redirection 
 * based on various routes provided through data input.
 *
 * @author WPFunnels Team
 * @email support@getwpfunnels.com
 * @create date 2024-08-07 09:30:00
 * @modify date 2024-08-07 11:03:17
 * @package Mint\App\Internal\Actions\Handlers
 */

namespace Mint\App\Internal\Actions\Handlers;

use MailMint\App\Helper;
use MailMintPro\Internal\LeadMagnet\LeadMagnetDownloader;
use Mint\MRM\DataBase\Models\CampaignEmailBuilderModel;
use Mint\MRM\DataBase\Models\CampaignModel;
use Mint\MRM\DataBase\Models\EmailModel;
use MintMail\App\Internal\Automation\HelperFunctions;
use Mint\MRM\Internal\Optin\UnsubscribeConfirmation;
use Mint\MRM\Utilites\Helper\Campaign;
use MRM\Common\MrmCommon;
use Mint\MRM\API\Actions\ComplianceAction;

/**
 * Class RedirectionHandler
 *
 * This class handles redirection based on various routes provided through data input.
 * It processes unsubscribe confirmations, preference page redirection, lead magnet downloads, 
 * and link triggers. It also manages tracking of email link clicks and handling cookies 
 * for WooCommerce links.
 *
 * @package Mint\App\Internal\Actions\Handlers
 * @since 1.14.0
 */
class RedirectionHandler {

    /**
     * Redirects based on the route provided in the data.
     *
     * @param array $data The data array containing information about the route and hash.
     * @param array $server The server array containing information like query string.
     * 
     * @return void
     * @since 1.14.0
     */
    public function redirect( $data, $server ){
        nocache_headers();

        $target_url = ! empty( $data['target'] ) ? $data['target'] : '#';

        if ( !empty( $server['QUERY_STRING'] ) ) {
			$target_url = $this->get_target_url( $server['QUERY_STRING'] );
		}

        $hash     = $data['hash'] ?? '';
		$route    = $data['route'] ?? '';
		$email_id = EmailModel::get_broadcast_email_by_hash( $hash );

        switch ($route) {
            case 'unsubscribe':
                $this->handle_unsubscribe( $hash );
                break;
            case 'mrm-preference':
                $this->handle_preference( $hash, $email_id );
                break;
            case 'lead-magnet':
                $this->handle_lead_magnet( $data );
                break;
            case 'link-trigger':
                $this->handle_link_triggers( $data, $hash, $email_id );
            default:
                if ( ! $this->is_safe_redirect_url( $target_url ) ) {
                    exit( wp_redirect( home_url() ) );
                }
                $signature    = isset( $data['mts'] ) && is_string( $data['mts'] ) ? $data['mts'] : '';
                $query_string = ! empty( $server['QUERY_STRING'] ) ? $server['QUERY_STRING'] : '';
                $candidates   = $this->get_target_url_variants( $target_url, $query_string );
                if ( '' !== $signature ) {
                    // Signed link (sent by 1.14.0 or later): the signature must match, otherwise
                    // the target was swapped. Never follow a forged target off-site.
                    if ( ! $this->is_valid_signature( $hash, $candidates, $signature ) ) {
                        $this->redirect_without_tracking( $target_url );
                    }
                } elseif ( ! $this->is_legacy_tracked_link( $email_id, $candidates ) ) {
                    // Unsigned link: only links in emails sent before 1.14.0 lack a signature.
                    // Accept one only when its hash belongs to a stored email that contains
                    // the target; anything else is a crafted URL.
                    $this->redirect_without_tracking( $target_url );
                }
                // tmode is baked into the URL at send time — pass it through so old emails
                // are not retroactively affected by later compliance setting changes.
                $tmode = isset( $data['tmode'] ) && in_array( $data['tmode'], array( 'yes', 'anonymous' ), true )
                    ? $data['tmode']
                    : null;
                $this->handle_default( $hash, $target_url, $email_id, $tmode );
                break;
        }
    }

    /**
     * Redirects without tracking to a same-site target, or to the home page.
     *
     * Used for click-tracking requests that cannot be trusted (missing or wrong
     * signature). wp_validate_redirect() only allows the site's own host and hosts
     * added through the allowed_redirect_hosts filter, so a crafted link can never
     * send the visitor to an external site.
     *
     * @param string $target_url The requested target URL.
     *
     * @return void
     * @since 1.32.5
     */
    private function redirect_without_tracking( $target_url ) {
        exit( wp_redirect( wp_validate_redirect( $target_url, home_url() ), 302 ) ); //phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- target already validated.
    }

    /**
     * Builds the forms a target URL may have had when its tracking link was built.
     *
     * The signature is made from the href as written in the email HTML (for example
     * with &amp; between query args, or %20 in the path), while the target rebuilt
     * from the request is entity- and percent-decoded. Every form here is derived
     * from the requested target itself, so checking a signature against all of them
     * cannot accept a different destination.
     *
     * @param string $target_url   The target URL rebuilt from the request.
     * @param string $query_string The request query string.
     *
     * @return string[] Unique, non-empty target forms.
     * @since 1.32.5
     */
    private function get_target_url_variants( $target_url, $query_string ) {
        $bases = array( $target_url );
        if ( ! empty( $query_string ) ) {
            $bases[] = $this->get_target_url( $query_string, false );
        }

        $variants = array();
        foreach ( $bases as $base ) {
            if ( empty( $base ) || ! is_string( $base ) ) {
                continue;
            }
            $decoded = html_entity_decode( $base, ENT_QUOTES, 'UTF-8' );
            foreach ( array( $base, $decoded ) as $form ) {
                $variants[] = $form;
                // An href written with &#038; is cut at the "#" when the link is built, so
                // the signed target ends with a bare "&" that the request no longer carries.
                $variants[] = $form . '&';
                $variants[] = str_replace( '&', '&amp;', $form );
                $variants[] = str_replace( '&', '&#038;', $form );
            }
        }

        return array_values( array_unique( $variants ) );
    }

    /**
     * Checks a tracking signature against the possible forms of the target URL.
     *
     * @param string   $hash       The email hash.
     * @param string[] $candidates Target URL forms from get_target_url_variants().
     * @param string   $signature  The signature from the request.
     *
     * @return bool
     * @since 1.32.5
     */
    private function is_valid_signature( $hash, $candidates, $signature ) {
        foreach ( $candidates as $candidate ) {
            if ( Helper::verify_tracking_signature( $hash, $candidate, $signature ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Checks whether an unsigned target URL belongs to a legacy (pre-1.14.0) tracked email.
     *
     * Emails sent before 1.14.0 carry tracked links without the mts signature. Such a
     * link is accepted only when its hash resolves to a stored broadcast email and the
     * target URL appears in that email's stored content (campaign email body or the
     * automation step's message).
     *
     * @param int|string|null $email_id   Broadcast email ID resolved from the hash.
     * @param string[]        $candidates Target URL forms from get_target_url_variants();
     *                                    the first one is the target that will be followed.
     *
     * @return bool True when the target is a link recorded for that email.
     * @since 1.32.5
     */
    private function is_legacy_tracked_link( $email_id, $candidates ) {
        if ( empty( $email_id ) ) {
            return false;
        }

        $row = EmailModel::get_broadcast_email_row( $email_id );
        if ( empty( $row ) ) {
            return false;
        }

        $content = '';
        if ( ! empty( $row['automation_id'] ) && ! empty( $row['step_id'] ) ) {
            $step_data = HelperFunctions::get_step_data( $row['automation_id'], $row['step_id'] );
            if ( ! empty( $step_data['settings']['message_data'] ) ) {
                $content = maybe_serialize( $step_data['settings']['message_data'] );
            }
        } elseif ( ! empty( $row['email_id'] ) ) {
            $email = CampaignEmailBuilderModel::get_email_body( $row['email_id'] );
            if ( ! empty( $email['email_body'] ) ) {
                $content = is_string( $email['email_body'] ) ? $email['email_body'] : maybe_serialize( $email['email_body'] );
            }
        }

        $is_recorded = false;
        foreach ( $candidates as $candidate ) {
            if ( $this->content_contains_url( $content, $candidate ) ) {
                $is_recorded = true;
                break;
            }
        }
        $target_url = isset( $candidates[0] ) ? $candidates[0] : '';

        /**
         * Filters whether an unsigned click-tracking target is a link recorded for the email.
         *
         * @param bool   $is_recorded Whether the target was found in the stored email.
         * @param string $target_url  The requested target URL.
         * @param array  $row         The broadcast email row.
         * @since 1.32.5
         */
        return (bool) apply_filters( 'mail_mint_is_legacy_tracked_link', $is_recorded, $target_url, $row );
    }

    /**
     * Checks whether stored email content contains the given URL as a whole link.
     *
     * The content may be HTML (entities such as &amp;) or JSON (escaped slashes), so
     * both forms are normalised first. The URL must start and end at a link boundary so
     * a prefix of a longer stored URL, or a URL nested inside another one, is not
     * treated as a match.
     *
     * @param string $content    Stored email content.
     * @param string $target_url The requested target URL.
     *
     * @return bool
     * @since 1.32.5
     */
    private function content_contains_url( $content, $target_url ) {
        if ( empty( $content ) || ! is_string( $content ) || empty( $target_url ) ) {
            return false;
        }

        $content = str_replace( '\\/', '/', $content );
        $content = html_entity_decode( $content, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $content = str_replace( '\\u0026', '&', $content );

        $pattern = '~(?<=^|["\'\s>(])' . preg_quote( untrailingslashit( $target_url ), '~' ) . '/?(?=$|["\'\s<>#\\\\)\]])~i';
        return 1 === preg_match( $pattern, $content );
    }

    /**
     * Validates that a redirect target URL is safe (http/https only, has a valid host).
     *
     * Prevents open-redirect abuse where an attacker supplies a javascript:,
     * data:, or other dangerous URI as the target parameter.
     *
     * @param string $url The URL to validate.
     * @return bool True when the URL is safe to redirect to.
     * @since 1.14.0
     */
    private function is_safe_redirect_url( $url ) {
        if ( empty( $url ) || '#' === $url ) {
            return false;
        }
        $parsed = wp_parse_url( $url );
        if ( empty( $parsed['host'] ) ) {
            return false;
        }
        $allowed_schemes = array( 'http', 'https' );
        return isset( $parsed['scheme'] ) && in_array( strtolower( $parsed['scheme'] ), $allowed_schemes, true );
    }

    /**
     * Redirects based on the route provided in the data.
     *
     * @param array $data The data array containing information about the route and hash.
     * @param array $server The server array containing information like query string.
     * 
     * @return void
     * @since 1.14.0
     */
    private function handle_unsubscribe( $hash ){
        $unsubscribe = new UnsubscribeConfirmation();
        $unsubscribe->process_unsubscribe( $hash );
    }

    /**
     * Handles redirection to the preference page based on the given hash and email ID.
     *
     * @param string $hash The hash used to identify the email or user.
     * @param int $email_id The ID of the email associated with the preference update.
     * 
     * @return void
     * @since 1.14.0
     */
    private function handle_preference( $hash, $email_id ){
        $preference_url = Helper::get_preference_url( $hash );
        // Only record the meta when the hash resolves to a valid broadcast email. Stale links,
        // deleted campaigns, or legacy hash formats yield a null id, which would otherwise fail
        // the INSERT against the NOT NULL mint_email_id column.
        if ( ! empty( $email_id ) ) {
            EmailModel::insert_or_update_email_meta( 'is_preference', 1, $email_id );
        }
        exit( wp_redirect( $preference_url ) );
    }

    /**
     * Handles the lead magnet download process.
     *
     * @param array $data The data array containing information for the lead magnet download.
     * 
     * @return void
     * @since 1.14.0
     */
    private function handle_lead_magnet( $data ){
        if ( !MrmCommon::is_mailmint_pro_active() ) {
            exit( wp_redirect( site_url() ) );
        } else {
            new LeadMagnetDownloader( $data );
        }
    }

    /**
     * Handles the default redirection process, including tracking clicks and setting cookies.
     *
     * @param string $hash The hash used to identify the email or user.
     * @param string $target_url The URL to which the user should be redirected.
     * @param int $email_id The ID of the email associated with the click.
     * 
     * @return void
     * @since 1.14.0
     */
    private function handle_default($hash, $target_url, $email_id, $tmode = null){
        // Use send-time mode baked in the URL; old links without tmode were sent
        // before this feature existed (no compliance setting in place) — treat as
        // 'yes' (full tracking) regardless of what the current global setting is.
        $click_tracking_mode = ( null !== $tmode ) ? $tmode : 'yes';

        // Rate-limit: allow at most one tracked click per email per URL per minute
        // to guard against bot crawlers inflating click counts.
        $dedup_key = 'mint_click_' . (int) $email_id . '_' . substr( md5( $target_url ), 0, 8 );
        $already_counted = get_transient( $dedup_key );
        if ( ! $already_counted ) {
            set_transient( $dedup_key, 1, MINUTE_IN_SECONDS );
        }

        // Resolve campaign_id once — used for both anonymous tracking and UTM appending.
        $campaign_id = (int) EmailModel::get_campaign_id_by_email_id( $email_id );

        if ( 'anonymous' === $click_tracking_mode ) {
            /*
             * In anonymous mode we increment an aggregate counter on mint_campaigns_meta
             * (keyed by campaign_id) instead of writing to mint_broadcast_email_meta.
             * mint_broadcast_email_meta.mint_email_id is a FK to mint_broadcast_emails
             * which carries contact_id — any row there lets a JOIN identify the contact.
             * mint_campaigns_meta only references campaign_id, so no contact is traceable.
             */
            if ( ! $already_counted && $campaign_id ) {
                $current = (int) CampaignModel::get_campaign_meta_value( $campaign_id, '_anon_click_count' );
                CampaignModel::insert_or_update_campaign_meta( $campaign_id, '_anon_click_count', $current + 1 );
            }

            /**
             * Fires when a tracked link is clicked in anonymous mode.
             *
             * @param int    $email_id   The ID of the email.
             * @param string $target_url The destination URL.
             * @since 1.14.0
             */
            do_action( 'mailmint_after_email_click_anonymous', $email_id, $target_url );
        } elseif ( 'yes' === $click_tracking_mode ) {
            // WooCommerce active check.
            $is_wc_active = MrmCommon::is_wc_active();

            if ($is_wc_active) {
                // Set cookie to track product buying from the link.
                $cookie = MrmCommon::get_sanitized_get_post();
                $cookie = !empty($cookie['cookie']) ? $cookie['cookie'] : array();
                if (isset($cookie['mail_mint_link_trigger'])) {
                    setcookie('mail_mint_link_trigger', '', time() - 3600);
                    unset($cookie['mail_mint_link_trigger']);
                }
                MrmCommon::set_cookie('mail_mint_link_trigger', $hash, time() + HOUR_IN_SECONDS);
            }

            $compliance          = get_option('_mint_compliance', array());
            $should_anonymize_ip = ! empty($compliance['anonymize_ip']) && 'yes' === $compliance['anonymize_ip'];

            if ( ! $already_counted ) {
                Campaign::track_email_link_click_performance($email_id, $target_url);
                EmailModel::bulk_insert_or_update_email_meta(
                    array(
                        'is_click'        => 1,
                        'user_click_agent' => Helper::get_user_agent(),
                        'user_click_ip'    => $should_anonymize_ip ? Helper::get_anonymized_ip() : Helper::get_user_ip(),
                    ),
                    $email_id
                );
            }

            do_action('mailmint_after_email_click', $email_id, $target_url);
        }

        // Append UTM params from campaign config — evaluated at click-time so already-inboxed
        // emails are never affected (their URLs are unchanged; only the final destination changes).
        if ( $campaign_id ) {
            $utm_params = Campaign::get_utm_params( $campaign_id );
            if ( ! empty( $utm_params ) ) {
                $target_url = add_query_arg( $utm_params, $target_url );
            }
        }

        wp_redirect($target_url, 307);
        exit;
    }

    /**
     * Handles link triggers based on the provided data and hash.
     *
     * @param array $data The data array containing information for the link trigger.
     * @param string $hash The hash used to identify the email or user.
     * @param int $email_id The email_id used to identify sending email ID.
     * 
     * @return void
     * @since 1.14.0
     */
    private function handle_link_triggers( $data, $hash, $email_id ){
        if( ! MrmCommon::is_mailmint_pro_active() ) {
            exit( wp_redirect( site_url() ) );
        } else {
            $contact_hash = EmailModel::get_contact_id_by_hash( $hash );
            $contact_id   = isset( $contact_hash['contact_id'] ) ? $contact_hash['contact_id'] : false;

            // SECURITY: a legacy token with a guessable random half must not run link-trigger actions on the contact.
            if ( ! empty( $contact_hash ) && MrmCommon::is_guessable_email_hash( $hash, isset( $contact_hash['email_address'] ) ? $contact_hash['email_address'] : '' ) ) {
                $contact_id = false;
            }
            MM()->link_trigger_handler->handle_click( $data, $contact_id, $email_id );
        }
    }

    /**
     * Generates the target URL using parameters from the query string.
     *
     * @param string $query_string The query string from the server request.
     * @param bool   $decode       Whether to percent-decode the target. Default true.
     * 
     * @return string The generated target URL.
     * @since 1.2.7
     */
    public function get_target_url( $query_string, $decode = true ){
        if ( empty( $query_string ) ) {
            return '';
        }

        $query_string = str_replace( '&amp;', '&', $query_string );
        $params       = explode( '&', $query_string );
        $target_index = null;

        foreach ( $params as $index => $param ) {
            if ( strpos( $param, 'target=' ) === 0 ) {
                $target_index = $index;
                break;
            }
        }

        if ( null === $target_index ) {
            return '';
        }

        $target = substr( $params[ $target_index ], 7 );
        if ( $decode ) {
            $target = rawurldecode( $target );
        }

        // These are Mail Mint's own tracking params — strip them so they are never
        // forwarded to the destination URL as query params.
        $mint_params  = array( 'hash=', 'mts=', 'tmode=', 'action=', 'mint=' );
        $extra_params = array();
        $count        = count( $params );
        for ( $i = $target_index + 1; $i < $count; $i++ ) {
            if ( empty( $params[ $i ] ) ) {
                continue;
            }
            $is_mint_param = false;
            foreach ( $mint_params as $mint_param ) {
                if ( strpos( $params[ $i ], $mint_param ) === 0 ) {
                    $is_mint_param = true;
                    break;
                }
            }
            if ( $is_mint_param ) {
                continue;
            }
            $extra_params[] = $params[ $i ];
        }

        if ( ! empty( $extra_params ) ) {
            $glue      = ( false === strpos( $target, '?' ) ) ? '?' : '&';
            $last_char = substr( $target, -1 );
            if ( '?' === $last_char || '&' === $last_char ) {
                $glue = '';
            }
            $target .= $glue . implode( '&', $extra_params );
        }

        return $target;
    }

    /**
     * Filters out the hash from the query string parameters.
     *
     * @param string $query_string The query string from the server request.
     * 
     * @return string[] The filtered parameters.
     * @since 1.2.7
     */
    public function filter_params_by_hash( $query_string ){
        if (!$query_string) {
            return array();
        }
        $query_string = str_replace( '&amp;', '&', $query_string );
        $params = explode('&', $query_string);
        $params = array_filter(
            $params,
            function ($param) {
                return strpos($param, 'hash=') !== 0;
            }
        );
        return $params;
    }
}
