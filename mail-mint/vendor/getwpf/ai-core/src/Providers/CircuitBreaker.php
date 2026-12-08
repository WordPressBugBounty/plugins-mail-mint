<?php
/**
 * CircuitBreaker: per-provider failure counter that pauses outbound calls.
 *
 * After repeated failures the adapter refuses to call out for a cool-off
 * window instead of burning a request on every loop step. It never sleeps: a
 * blocking retry inside a synchronous REST request is worse than failing fast.
 * State lives in a non-autoloaded option named getwpf_ai_circuit_<slug>.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Providers;

defined( 'ABSPATH' ) || exit;

/**
 * Circuit breaker.
 */
class CircuitBreaker {

	const OPTION_PREFIX = 'getwpf_ai_circuit_';

	/**
	 * Consecutive failures that trip the breaker.
	 */
	const THRESHOLD = 5;

	/**
	 * How long the breaker stays open, in seconds.
	 */
	const COOLOFF = 300;

	/**
	 * Provider slug.
	 *
	 * @var string
	 */
	private $slug;

	/**
	 * Constructor.
	 *
	 * @param string $slug Provider slug.
	 */
	public function __construct( string $slug ) {
		$this->slug = $slug;
	}

	/**
	 * Option name holding the state.
	 *
	 * @return string
	 */
	public function optionName(): string {
		return self::OPTION_PREFIX . $this->slug;
	}

	/**
	 * Whether the breaker is currently open. Closes itself once the cool-off
	 * has elapsed.
	 *
	 * @return bool
	 */
	public function isOpen(): bool {
		$state = $this->state();
		if ( empty( $state['open_until'] ) ) {
			return false;
		}
		if ( time() >= (int) $state['open_until'] ) {
			$this->reset();
			return false;
		}
		return true;
	}

	/**
	 * Seconds until the breaker closes again.
	 *
	 * @return int
	 */
	public function cooloffRemaining(): int {
		$state = $this->state();
		return empty( $state['open_until'] ) ? 0 : max( 0, (int) $state['open_until'] - time() );
	}

	/**
	 * Record a failure, tripping the breaker once the threshold is reached.
	 *
	 * @return void
	 */
	public function recordFailure(): void {
		$state    = $this->state();
		$failures = isset( $state['failures'] ) ? (int) $state['failures'] + 1 : 1;

		$state['failures']     = $failures;
		$state['last_failure'] = time();
		if ( $failures >= self::THRESHOLD ) {
			$state['open_until'] = time() + self::COOLOFF;
		}

		update_option( $this->optionName(), $state, false );
	}

	/**
	 * Clear the breaker after a success or once the cool-off has elapsed.
	 *
	 * @return void
	 */
	public function reset(): void {
		if ( array() === $this->state() ) {
			return;
		}
		delete_option( $this->optionName() );
	}

	/**
	 * Current state.
	 *
	 * @return array
	 */
	private function state(): array {
		$state = get_option( $this->optionName(), array() );
		return is_array( $state ) ? $state : array();
	}
}
