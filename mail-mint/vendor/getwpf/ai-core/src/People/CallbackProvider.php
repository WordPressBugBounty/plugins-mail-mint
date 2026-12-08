<?php
/**
 * A person data provider made of callbacks.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\People;

defined( 'ABSPATH' ) || exit;

/**
 * Callback provider.
 */
final class CallbackProvider implements PersonDataProvider {

	/**
	 * Id.
	 *
	 * @var string
	 */
	private $id;

	/**
	 * Availability callback.
	 *
	 * @var callable
	 */
	private $available;

	/**
	 * Summary callback.
	 *
	 * @var callable
	 */
	private $summary;

	/**
	 * Toolset.
	 *
	 * @var string|null
	 */
	private $toolset;

	/**
	 * Constructor.
	 *
	 * @param string      $id        Id.
	 * @param callable    $available fn(): bool.
	 * @param callable    $summary   fn( array $identity ): array.
	 * @param string|null $toolset   Detail toolset.
	 */
	public function __construct( string $id, callable $available, callable $summary, $toolset = null ) {
		$this->id        = $id;
		$this->available = $available;
		$this->summary   = $summary;
		$this->toolset   = $toolset;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function id(): string {
		return $this->id;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return bool
	 */
	public function isAvailable(): bool {
		return (bool) call_user_func( $this->available );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array $identity Identity.
	 * @return array
	 */
	public function summary( array $identity ): array {
		return (array) call_user_func( $this->summary, $identity );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string|null
	 */
	public function toolset() {
		return $this->toolset;
	}
}
