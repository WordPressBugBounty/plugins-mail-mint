<?php
/**
 * ModelJson — reads the JSON a model sends back, tolerating a markdown code fence.
 *
 * @package Mint\MRM\Internal\AI
 */

namespace Mint\MRM\Internal\AI;

defined( 'ABSPATH' ) || exit;

class ModelJson {

    /**
     * Cut the JSON out of model text and decode it.
     *
     * @param string $raw Raw model output.
     * @return array|null The decoded array, or null when it is not JSON that decodes to an array.
     */
    public static function decode( string $raw ) {
        $raw = trim( $raw );
        if ( preg_match( '/```(?:json)?\s*(.*?)\s*```/is', $raw, $match ) ) {
            $raw = $match[1];
        }

        $decoded = json_decode( $raw, true );

        return is_array( $decoded ) ? $decoded : null;
    }
}
