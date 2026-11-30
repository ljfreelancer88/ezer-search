<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use MinimaxWeb\EzerSearch\Indexing\IncrementalSyncQueue;
use PHPUnit\Framework\TestCase;

final class IncrementalSyncQueueTest extends TestCase {
	/** @var array<string, mixed> */
	private array $options = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->options = [];

		Functions\when( 'get_option' )->alias( function ( string $key, mixed $default = false ): mixed {
			return $this->options[ $key ] ?? $default;
		} );
		Functions\when( 'update_option' )->alias( function ( string $key, mixed $value ): bool {
			$this->options[ $key ] = $value;
			return true;
		} );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_schedule_single_event' )->justReturn( true );
		Functions\when( 'wp_is_post_revision' )->justReturn( false );
		Functions\when( 'wp_is_post_autosave' )->justReturn( false );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_queue_deduplicates_upserts_and_deletes(): void {
		$queue = new IncrementalSyncQueue();

		$queue->enqueueUpsert( 42 );
		$queue->enqueueUpsert( 42 );
		$queue->enqueueDelete( 42 );

		$stored = $queue->getQueue();
		$this->assertArrayNotHasKey( 42, $stored['upsert'] );
		$this->assertArrayHasKey( 42, $stored['delete'] );

		$queue->enqueueUpsert( 42 );
		$stored = $queue->getQueue();
		$this->assertArrayHasKey( 42, $stored['upsert'] );
		$this->assertArrayNotHasKey( 42, $stored['delete'] );
	}
}
