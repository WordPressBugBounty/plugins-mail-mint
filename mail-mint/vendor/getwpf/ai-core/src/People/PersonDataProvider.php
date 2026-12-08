<?php
/**
 * A source of data about a person, for getwpf/get-person-summary.
 *
 * Register on `getwpf_ai/register_data_providers`:
 *
 *     add_action( 'getwpf_ai/register_data_providers', function ( $providers ) {
 *         $providers->add( new MyProvider() );
 *     } );
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\People;

defined( 'ABSPATH' ) || exit;

/**
 * Person data provider.
 */
interface PersonDataProvider {

	/**
	 * Provider id: woocommerce, mailmint, wpfunnels, ...
	 *
	 * @return string
	 */
	public function id(): string;

	/**
	 * Whether the source plugin is active, its integration is on, and the
	 * current user may read this data.
	 *
	 * @return bool
	 */
	public function isAvailable(): bool;

	/**
	 * Small summary block for one person (kept under ~400 tokens).
	 *
	 * @param array $identity Identity from People::resolve().
	 * @return array Empty when the source knows nothing about the person.
	 */
	public function summary( array $identity ): array;

	/**
	 * Toolset with the detail tools, or null.
	 *
	 * @return string|null
	 */
	public function toolset();
}
