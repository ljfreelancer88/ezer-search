<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Tests\Unit;

use MinimaxWeb\EzerSearch\Engine\CircuitBreaker;
use PHPUnit\Framework\TestCase;

final class CircuitBreakerTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		( new CircuitBreaker() )->reset();
	}

	public function test_opens_after_three_consecutive_failures_and_resets_on_success(): void {
		$breaker = new CircuitBreaker();

		$this->assertFalse( $breaker->isOpen() );
		$breaker->recordFailure();
		$breaker->recordFailure();
		$this->assertFalse( $breaker->isOpen() );

		$breaker->recordFailure();
		$this->assertTrue( $breaker->isOpen() );

		$breaker->recordSuccess();
		$this->assertFalse( $breaker->isOpen() );
	}
}
