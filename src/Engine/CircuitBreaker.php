<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Engine;

use MinimaxWeb\EzerSearch\Shared\Options;

/**
 * Prevents cascading 500 errors on SQLITE_BUSY or disk I/O contention by
 * temporarily falling back to native WordPress search after consecutive failures.
 */
final class CircuitBreaker {
	private const TRANSIENT_KEY = 'ezer_search_circuit_breaker';

	/** @var array{failures: int, opened_at: int} */
	private static array $memoryState = [
		'failures'  => 0,
		'opened_at' => 0,
	];

	public function isOpen(): bool {
		$state = $this->readState();
		if ( $state['opened_at'] === 0 ) {
			return false;
		}

		$ttl = (int) Options::get( 'circuit_breaker_ttl', 60 );
		if ( ( time() - $state['opened_at'] ) >= $ttl ) {
			$this->reset();
			return false;
		}

		return true;
	}

	public function recordFailure(): void {
		$state       = $this->readState();
		$maxFailures = max( 1, (int) Options::get( 'circuit_max_failures', 3 ) );

		$state['failures']++;
		if ( $state['failures'] >= $maxFailures ) {
			$state['opened_at'] = time();
		}

		$this->writeState( $state );
	}

	public function recordSuccess(): void {
		$state = $this->readState();
		if ( $state['failures'] > 0 || $state['opened_at'] > 0 ) {
			$this->reset();
		}
	}

	public function reset(): void {
		self::$memoryState = [
			'failures'  => 0,
			'opened_at' => 0,
		];

		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( self::TRANSIENT_KEY );
		}
	}

	/**
	 * @return array{failures: int, opened_at: int}
	 */
	private function readState(): array {
		if ( function_exists( 'get_transient' ) ) {
			$stored = get_transient( self::TRANSIENT_KEY );
			if ( is_array( $stored ) && isset( $stored['failures'], $stored['opened_at'] ) ) {
				return [
					'failures'  => (int) $stored['failures'],
					'opened_at' => (int) $stored['opened_at'],
				];
			}
		}

		return self::$memoryState;
	}

	/**
	 * @param array{failures: int, opened_at: int} $state
	 */
	private function writeState( array $state ): void {
		self::$memoryState = $state;

		if ( function_exists( 'set_transient' ) ) {
			$ttl = max( 60, (int) Options::get( 'circuit_breaker_ttl', 60 ) * 2 );
			set_transient( self::TRANSIENT_KEY, $state, $ttl );
		}
	}
}
