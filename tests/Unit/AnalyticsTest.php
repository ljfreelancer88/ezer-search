<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Tests\Unit;

use MinimaxWeb\EzerSearch\Analytics\AnalyticsStore;
use MinimaxWeb\EzerSearch\Analytics\AnalyticsTracker;
use MinimaxWeb\EzerSearch\Analytics\ProGate;
use MinimaxWeb\EzerSearch\Shared\Options;
use PHPUnit\Framework\TestCase;

final class AnalyticsTest extends TestCase {
	private string $dbPath;

	protected function setUp(): void {
		parent::setUp();
		Options::clearRuntimeOverrides();
		$this->dbPath = sys_get_temp_dir() . '/ezer_search_analytics_' . bin2hex( random_bytes( 4 ) ) . '.sqlite';
	}

	protected function tearDown(): void {
		Options::clearRuntimeOverrides();
		foreach ( [ $this->dbPath, $this->dbPath . '-wal', $this->dbPath . '-shm' ] as $file ) {
			if ( is_file( $file ) ) {
				@unlink( $file );
			}
		}
		parent::tearDown();
	}

	public function test_pro_gate_is_disabled_by_default_and_enabled_with_pro_key(): void {
		$this->assertFalse( ProGate::isEnabled() );

		Options::setRuntimeOverrides( [ 'pro_key' => 'pro_live_123' ] );
		$this->assertTrue( ProGate::isEnabled() );
	}

	public function test_records_search_demand_zero_results_snapshots_and_prunes(): void {
		$store   = new AnalyticsStore( $this->dbPath );
		$tracker = new AnalyticsTracker( $store );

		$tracker->onQueryExecuted(
			[ 'query' => 'Espresso Grinder', 'post_types' => [ 'product' ] ],
			[ 'total_hits' => 4, 'processing_time_ms' => 12 ]
		);
		$tracker->onQueryExecuted(
			[ 'query' => 'espresso grinder', 'post_types' => [ 'product' ] ],
			[ 'total_hits' => 4, 'processing_time_ms' => 8 ]
		);
		$tracker->onQueryExecuted(
			[ 'query' => 'matcha whisk', 'post_types' => [ 'product' ] ],
			[ 'total_hits' => 0, 'processing_time_ms' => 5 ]
		);

		$tracker->onReindexCompleted(
			[ 'total_indexed' => 150, 'batches' => 2, 'duration_ms' => 42.5 ],
			null
		);

		// Insert an old event (100 days ago) to verify retention pruning.
		$store->recordSearch( 'old query', 1, 10, null, [], false, time() - ( 100 * 86400 ) );

		$summary = $store->getSummary( 30 );
		$this->assertSame( 3, $summary['total_searches'] );
		$this->assertSame( 1, $summary['zero_result_searches'] );
		$this->assertSame( 33.33, $summary['zero_result_rate'] );
		$this->assertSame( 2, $summary['unique_queries'] );

		$top = $store->getTopQueries( 30, 10 );
		$this->assertSame( 'espresso grinder', $top[0]['query'] );
		$this->assertSame( 2, $top[0]['searches'] );

		$zeros = $store->getZeroResultQueries( 30, 10 );
		$this->assertCount( 1, $zeros );
		$this->assertSame( 'matcha whisk', $zeros[0]['query'] );

		$snapshots = $store->getLatestIndexSnapshots( 5 );
		$this->assertCount( 1, $snapshots );
		$this->assertSame( 150, $snapshots[0]['total_indexed'] );

		$pruned = $store->pruneOlderThan( 90 );
		$this->assertSame( 1, $pruned );
	}
}
