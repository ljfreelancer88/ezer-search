<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Cli;

use MinimaxWeb\EzerSearch\Analytics\AnalyticsStore;
use MinimaxWeb\EzerSearch\Analytics\ProGate;
use MinimaxWeb\EzerSearch\Engine\CircuitBreaker;
use MinimaxWeb\EzerSearch\Engine\LoupeClientFactory;
use MinimaxWeb\EzerSearch\Indexing\AtomicReindexManager;
use MinimaxWeb\EzerSearch\Indexing\IncrementalSyncQueue;
use MinimaxWeb\EzerSearch\License\LicenseManager;
use MinimaxWeb\EzerSearch\Query\SearchService;
/**
 * WP-CLI commands for zero-timeout indexing and diagnostics.
 *
 * Usage:
 *   wp ezer-search reindex [--batch-size=250]
 *   wp ezer-search flush-queue
 *   wp ezer-search status
 *   wp ezer-search search <query>
 */
final class CliCommand {
	public static function register(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			\WP_CLI::add_command( 'ezer-search', self::class );
		}
	}

	/**
	 * Performs a zero-downtime atomic full reindex.
	 *
	 * ## OPTIONS
	 *
	 * [--batch-size=<size>]
	 * : Number of posts per keyset batch.
	 *
	 * [--lang=<code>]
	 * : Reindex only a specific language code (defaults to all available languages).
	 *
	 * @param list<string>         $args
	 * @param array<string, mixed> $assocArgs
	 */
	public function reindex( array $args, array $assocArgs ): void {
		$batchSize = isset( $assocArgs['batch-size'] ) ? max( 1, (int) $assocArgs['batch-size'] ) : null;
		$lang      = isset( $assocArgs['lang'] ) && is_string( $assocArgs['lang'] ) && $assocArgs['lang'] !== ''
			? $assocArgs['lang']
			: null;

		$manager = new AtomicReindexManager();

		if ( $lang !== null ) {
			$stats = $manager->reindex( null, null, $batchSize, $lang );
			\WP_CLI::success( sprintf(
				'[%s] Indexed %d documents across %d batches in %.2f ms.',
				$lang,
				$stats['total_indexed'],
				$stats['batches'],
				$stats['duration_ms']
			) );
			return;
		}

		$allStats = $manager->reindexAllLanguages( null, null, $batchSize );
		foreach ( $allStats as $code => $stats ) {
			\WP_CLI::log( sprintf(
				'[%s] Indexed %d documents across %d batches in %.2f ms.',
				$code,
				$stats['total_indexed'],
				$stats['batches'],
				$stats['duration_ms']
			) );
		}
		\WP_CLI::success( sprintf( 'Reindexed %d language(s).', count( $allStats ) ) );
	}

	/**
	 * Flushes the pending incremental sync queue.
	 */
	public function flush_queue(): void {
		$queue = new IncrementalSyncQueue();
		$total = [ 'upserted' => 0, 'deleted' => 0 ];

		do {
			$batch              = $queue->flush();
			$total['upserted'] += $batch['upserted'];
			$total['deleted']  += $batch['deleted'];
		} while ( $batch['upserted'] > 0 || $batch['deleted'] > 0 );

		\WP_CLI::success( sprintf(
			'Flushed queue: %d upserted, %d deleted.',
			$total['upserted'],
			$total['deleted']
		) );
	}

	/**
	 * Displays index health, document count, and queue depth.
	 */
	public function status(): void {
		$client      = ( new LoupeClientFactory() )->getClient();
		$queue       = ( new IncrementalSyncQueue() )->getQueue();
		$circuitOpen = ( new CircuitBreaker() )->isOpen();

		\WP_CLI::log( sprintf( 'Documents: %d', $client->countDocuments() ) );
		\WP_CLI::log( sprintf( 'Queued upserts: %d', count( $queue['upsert'] ) ) );
		\WP_CLI::log( sprintf( 'Queued deletes: %d', count( $queue['delete'] ) ) );
		\WP_CLI::log( sprintf( 'Circuit breaker: %s', $circuitOpen ? 'OPEN' : 'CLOSED' ) );
	}

	/**
	 * Runs a test search query against the Loupe index.
	 *
	 * @param list<string> $args
	 */
	public function search( array $args ): void {
		$query  = implode( ' ', $args );
		$result = ( new SearchService() )->search( [ 'query' => $query ] );

		if ( $result === null ) {
			\WP_CLI::error( 'Search is unavailable (disabled or circuit breaker open).' );
		}

		\WP_CLI::log( sprintf(
			'Total hits: %d (in %d ms)',
			$result['total_hits'],
			$result['processing_time_ms']
		) );

		foreach ( $result['hits'] as $hit ) {
			\WP_CLI::log( sprintf( ' - [%s] %s', $hit['id'] ?? '?', $hit['title'] ?? '' ) );
		}
	}

	/**
	 * Displays search & index analytics (Premium / Pro only).
	 *
	 * ## OPTIONS
	 *
	 * [--days=<days>]
	 * : Lookback window in days.
	 *
	 * @param list<string>         $args
	 * @param array<string, mixed> $assocArgs
	 */
	public function analytics( array $args, array $assocArgs ): void {
		if ( ! ProGate::isEnabled() ) {
			\WP_CLI::error( 'Ezer Search Analytics requires EZER_SEARCH_PRO_KEY in .env.' );
		}

		$days    = isset( $assocArgs['days'] ) ? max( 1, (int) $assocArgs['days'] ) : 30;
		$store   = new AnalyticsStore();
		$summary = $store->getSummary( $days );

		\WP_CLI::log( sprintf(
			'Last %d days: %d searches | %d zero-result (%.2f%%) | avg %.2f ms | %d unique queries',
			$days,
			$summary['total_searches'],
			$summary['zero_result_searches'],
			$summary['zero_result_rate'],
			$summary['avg_processing_ms'],
			$summary['unique_queries']
		) );

		\WP_CLI::log( 'Top Zero-Result Queries (Missed Revenue):' );
		foreach ( $store->getZeroResultQueries( $days, 10 ) as $row ) {
			\WP_CLI::log( sprintf( ' - "%s" (%d searches)', $row['query'], $row['searches'] ) );
		}
	}

	/**
	 * Shows the license status and validates it against the licensing server.
	 *
	 * ## OPTIONS
	 *
	 * [--force]
	 * : Bypass the cache and re-check the licensing server.
	 *
	 * @param list<string>         $args
	 * @param array<string, mixed> $assocArgs
	 */
	public function license( array $args, array $assocArgs ): void {
		$manager = new LicenseManager();
		$status  = isset( $assocArgs['force'] ) ? $manager->revalidate() : $manager->status();

		$valid = $status['valid'] ? '✓ VALID' : '✗ ' . strtoupper( $status['status'] );
		\WP_CLI::log( sprintf( 'Status: %s — %s', $valid, $status['message'] ) );

		if ( $status['expires_at'] !== null ) {
			\WP_CLI::log( sprintf( 'Expires: %s', gmdate( 'Y-m-d', (int) $status['expires_at'] ) ) );
		}
		if ( $status['activations_left'] !== null ) {
			\WP_CLI::log( sprintf( 'Activations left: %d', $status['activations_left'] ) );
		}
	}

	/**
	 * Prunes analytics events older than the retention window.
	 *
	 * ## OPTIONS
	 *
	 * [--days=<days>]
	 * : Retention window in days.
	 *
	 * @param list<string>         $args
	 * @param array<string, mixed> $assocArgs
	 */
	public function prune_analytics( array $args, array $assocArgs ): void {
		if ( ! ProGate::isEnabled() ) {
			\WP_CLI::error( 'Ezer Search Analytics requires EZER_SEARCH_PRO_KEY in .env.' );
		}

		$days    = isset( $assocArgs['days'] ) ? max( 1, (int) $assocArgs['days'] ) : 90;
		$deleted = ( new AnalyticsStore() )->pruneOlderThan( $days );
		\WP_CLI::success( sprintf( 'Pruned %d analytics event(s) older than %d days.', $deleted, $days ) );
	}
}
