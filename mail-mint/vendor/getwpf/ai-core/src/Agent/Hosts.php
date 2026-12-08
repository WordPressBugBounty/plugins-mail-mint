<?php
/**
 * Registry of copilot hosts.
 *
 * Plugins add theirs on the `getwpf_ai/hosts` filter:
 *
 *     add_filter( 'getwpf_ai/hosts', function ( $hosts ) {
 *         $hosts['mail-mint'] = new MailMintHost();
 *         return $hosts;
 *     } );
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Agent;

defined( 'ABSPATH' ) || exit;

/**
 * Host lookup.
 */
final class Hosts {

	/**
	 * Resolved hosts, or null before the first lookup.
	 *
	 * @var Host[]|null
	 */
	private static $hosts = null;

	/**
	 * All hosts, keyed by source.
	 *
	 * @return Host[]
	 */
	public static function all(): array {
		if ( null === self::$hosts ) {
			$hosts       = apply_filters( 'getwpf_ai/hosts', array() );
			self::$hosts = array();
			foreach ( is_array( $hosts ) ? $hosts : array() as $host ) {
				if ( $host instanceof Host ) {
					self::$hosts[ $host->source() ] = $host;
				}
			}
		}
		return self::$hosts;
	}

	/**
	 * One host.
	 *
	 * @param string $source Plugin slug.
	 * @return Host|null
	 */
	public static function get( string $source ) {
		$hosts = self::all();
		return isset( $hosts[ $source ] ) ? $hosts[ $source ] : null;
	}

	/**
	 * Forget resolved hosts (tests).
	 *
	 * @return void
	 */
	public static function reset() {
		self::$hosts = null;
	}
}
