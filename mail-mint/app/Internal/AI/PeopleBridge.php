<?php
/**
 * Mail Mint's part in ai-core's people tools (getwpf/find-person,
 * getwpf/get-person-summary, getwpf/get-site-context): contacts as
 * identities and candidates, contact counts, and a contact data provider.
 *
 * @package Mint\MRM\Internal\AI
 */

namespace Mint\MRM\Internal\AI;

defined( 'ABSPATH' ) || exit;

use Mint\MRM\DataBase\Models\ContactModel;
use Mint\MRM\Utilities\Helper\PermissionManager;

class PeopleBridge {

    /**
     * Hooks.
     */
    public static function register(): void {
        add_filter( 'getwpf_ai/person_identity', [ __CLASS__, 'identity' ] );
        add_filter( 'getwpf_ai/person_candidates', [ __CLASS__, 'candidates' ], 10, 3 );
        add_filter( 'getwpf_ai/can_find_people', [ __CLASS__, 'canFind' ] );
        add_filter( 'getwpf_ai/site_context', [ __CLASS__, 'siteContext' ] );
        add_action( 'getwpf_ai/register_data_providers', [ __CLASS__, 'registerProvider' ] );
    }

    /**
     * Whether the current user may read contacts.
     */
    public static function canReadContacts(): bool {
        $check = PermissionManager::current_user_can( 'mint_read_contacts' );
        return true === ( is_callable( $check ) ? call_user_func( $check ) : $check );
    }

    /**
     * Map contact_id <-> email.
     *
     * @param mixed $identity Identity.
     * @return mixed Identity or WP_Error.
     */
    public static function identity( $identity ) {
        if ( ! is_array( $identity ) ) {
            return $identity;
        }
        if ( ! empty( $identity['contact_id'] ) && empty( $identity['email'] ) ) {
            $contact = ContactModel::get( (int) $identity['contact_id'] );
            if ( empty( $contact['email'] ) ) {
                return new \WP_Error( 'not_found', sprintf( 'Contact %d not found.', (int) $identity['contact_id'] ) );
            }
            $identity['email'] = sanitize_email( $contact['email'] );
            if ( empty( $identity['name'] ) ) {
                $identity['name'] = trim( ( $contact['first_name'] ?? '' ) . ' ' . ( $contact['last_name'] ?? '' ) );
            }
        }
        if ( ! empty( $identity['email'] ) && empty( $identity['contact_id'] ) ) {
            $contact                = ContactModel::get_contact_by_email( $identity['email'] );
            $identity['contact_id'] = ! empty( $contact['id'] ) ? (int) $contact['id'] : 0;
            if ( empty( $identity['name'] ) && ! empty( $contact ) ) {
                $identity['name'] = trim( ( $contact['first_name'] ?? '' ) . ' ' . ( $contact['last_name'] ?? '' ) );
            }
        }
        return $identity;
    }

    /**
     * Contacts matching a search.
     *
     * @param mixed  $rows  Rows so far.
     * @param string $query Search text.
     * @param int    $limit Wanted.
     * @return array
     */
    public static function candidates( $rows, $query, $limit ): array {
        $rows = is_array( $rows ) ? $rows : [];
        if ( ! self::canReadContacts() || '' === trim( (string) $query ) ) {
            return $rows;
        }
        if ( ctype_digit( ltrim( (string) $query, '#' ) ) ) {
            $contact = ContactModel::get( (int) ltrim( (string) $query, '#' ) );
            if ( ! empty( $contact['email'] ) ) {
                $rows[] = [
                    'email'      => $contact['email'],
                    'contact_id' => (int) $contact['id'],
                    'name'       => trim( ( $contact['first_name'] ?? '' ) . ' ' . ( $contact['last_name'] ?? '' ) ),
                    'source'     => 'mailmint',
                ];
            }
            return $rows;
        }
        $found = ContactModel::get_all( 0, max( 1, (int) $limit ) * 2, (string) $query );
        foreach ( (array) ( $found['data'] ?? [] ) as $contact ) {
            $rows[] = [
                'email'      => $contact['email'] ?? '',
                'contact_id' => (int) ( $contact['id'] ?? 0 ),
                'name'       => trim( ( $contact['first_name'] ?? '' ) . ' ' . ( $contact['last_name'] ?? '' ) ),
                'source'     => 'mailmint',
            ];
        }
        return $rows;
    }

    /**
     * Contact access lets a user look people up.
     *
     * @param mixed $allowed Allowed so far.
     */
    public static function canFind( $allowed ): bool {
        return (bool) $allowed || self::canReadContacts();
    }

    /**
     * Contact count in the site context.
     *
     * @param mixed $context Context.
     * @return array
     */
    public static function siteContext( $context ): array {
        $context = is_array( $context ) ? $context : [];
        if ( self::canReadContacts() ) {
            $context['mail_mint'] = [
                'contacts'            => (int) ContactModel::get_contact_total(),
                'subscribed_contacts' => (int) ContactModel::get_contacts_status_count( 'subscribed' ),
            ];
        }
        return $context;
    }

    /**
     * Register the contact data provider.
     *
     * @param \GetWPF\AICore\People\Providers $providers Registry.
     */
    public static function registerProvider( $providers ): void {
        $providers->add( new MailMintProvider() );
    }
}
