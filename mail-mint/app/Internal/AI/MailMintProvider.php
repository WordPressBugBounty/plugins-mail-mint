<?php
/**
 * A person as a Mail Mint contact: status, tags, lists, email engagement.
 *
 * @package Mint\MRM\Internal\AI
 */

namespace Mint\MRM\Internal\AI;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\People\PersonDataProvider;
use Mint\MRM\Internal\AI\Context\ContactSummaryContext;
use Mint\MRM\Internal\MCP\Tools\ContactTools;

class MailMintProvider implements PersonDataProvider {

    public function id(): string {
        return 'mailmint';
    }

    public function isAvailable(): bool {
        return PeopleBridge::canReadContacts();
    }

    public function summary( array $identity ): array {
        if ( empty( $identity['contact_id'] ) ) {
            return [];
        }
        $contact = ContactTools::getContact( [ 'contact_id' => (int) $identity['contact_id'] ] );
        if ( is_wp_error( $contact ) ) {
            return [];
        }
        $emails = ContactSummaryContext::email_engagement( (int) $identity['contact_id'] );
        return [
            'contact_id' => (int) $identity['contact_id'],
            'status'     => $contact['status'] ?? '',
            'source'     => $contact['source'] ?? '',
            'created_at' => $contact['created_at'] ?? '',
            'tags'       => self::names( $contact['tags'] ?? [] ),
            'lists'      => self::names( $contact['lists'] ?? [] ),
            'emails'     => [
                'received' => (int) ( $emails['total'] ?? 0 ),
                'opened'   => (int) ( $emails['opened'] ?? 0 ),
                'clicked'  => (int) ( $emails['clicked'] ?? 0 ),
            ],
        ];
    }

    public function toolset() {
        return 'mail-mint.contacts';
    }

    /**
     * Titles of tags/lists (rows or strings).
     *
     * @param mixed $items Items.
     */
    private static function names( $items ): array {
        $out = [];
        foreach ( (array) $items as $item ) {
            $out[] = is_array( $item ) ? (string) ( $item['title'] ?? ( $item['name'] ?? '' ) ) : (string) $item;
        }
        return array_values( array_filter( $out ) );
    }
}
