<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Indexing;

use MinimaxWeb\EzerSearch\Engine\CircuitBreaker;
use MinimaxWeb\EzerSearch\Engine\IndexConfigBuilder;
use MinimaxWeb\EzerSearch\Engine\LoupeClientFactory;
use MinimaxWeb\EzerSearch\Language\LanguageNormalizer;
use MinimaxWeb\EzerSearch\Language\LanguageResolver;
use MinimaxWeb\EzerSearch\Shared\Options;

/**
 * Zero-downtime full reindex manager.
 * Builds the new index in an isolated staging directory and atomically swaps it
 * into the active index path so live search never serves empty/partial results.
 */
final class AtomicReindexManager {
	private LoupeClientFactory $clientFactory;
	private BatchIndexer $batchIndexer;
	private CircuitBreaker $circuitBreaker;
	private LanguageResolver $languageResolver;

	public function __construct(
		?LoupeClientFactory $clientFactory = null,
		?BatchIndexer $batchIndexer = null,
		?CircuitBreaker $circuitBreaker = null,
		?LanguageResolver $languageResolver = null
	) {
		$this->clientFactory    = $clientFactory ?? new LoupeClientFactory();
		$this->batchIndexer     = $batchIndexer ?? new BatchIndexer();
		$this->circuitBreaker   = $circuitBreaker ?? new CircuitBreaker();
		$this->languageResolver = $languageResolver ?? new LanguageResolver();
	}

	/**
	 * Reindexes every available language into its own isolated `index/<lang>` directory.
	 *
	 * @param callable(int, int): list<object>|null $fetchBatch
	 * @return array<string, array{total_indexed: int, batches: int, duration_ms: float}>
	 */
	public function reindexAllLanguages(
		?string $baseDir = null,
		?callable $fetchBatch = null,
		?int $batchSize = null
	): array {
		if ( ! (bool) Options::get( 'multilingual', false ) ) {
			return [
				'default' => $this->reindex( $baseDir, $fetchBatch, $batchSize, null ),
			];
		}

		$results = [];
		foreach ( $this->languageResolver->getAvailableLanguages() as $lang ) {
			$langDir          = LoupeClientFactory::indexDirectoryForLanguage( $lang, $baseDir );
			$results[ $lang ] = $this->reindex( $langDir, $fetchBatch, $batchSize, $lang );
		}

		return $results;
	}

	/**
	 * @param callable(int, int): list<object>|null $fetchBatch
	 * @return array{total_indexed: int, batches: int, duration_ms: float}
	 */
	public function reindex(
		?string $targetDir = null,
		?callable $fetchBatch = null,
		?int $batchSize = null,
		?string $language = null
	): array {
		$start      = microtime( true );
		$normalized = $language !== null ? LanguageNormalizer::normalize( $language ) : null;
		$activeDir  = rtrim(
			$targetDir ?? ( $normalized !== null
				? LoupeClientFactory::indexDirectoryForLanguage( $normalized )
				: LoupeClientFactory::defaultIndexDirectory() ),
			'/\\'
		);
		$stagingDir = $activeDir . '_staging_' . bin2hex( random_bytes( 4 ) );
		$backupDir  = $activeDir . '_backup_' . bin2hex( random_bytes( 4 ) );
		$fetcher    = $fetchBatch ?? [ BatchIndexer::class, 'fetchWordPressBatch' ];
		$config     = $normalized !== null
			? IndexConfigBuilder::buildForLanguage( $normalized )
			: IndexConfigBuilder::build();

		try {
			$stagingClient = $this->clientFactory->getClient( $stagingDir, $config );
			$stats         = $this->batchIndexer->indexAll( $stagingClient, $fetcher, $batchSize, $normalized );

			// Release cached client references before swapping directories.
			LoupeClientFactory::reset( $stagingDir );
			LoupeClientFactory::reset( $activeDir );
			unset( $stagingClient );

			$parentDir = dirname( $activeDir );
			if ( ! is_dir( $parentDir ) && ! mkdir( $parentDir, 0755, true ) && ! is_dir( $parentDir ) ) {
				throw new \RuntimeException( sprintf( 'Unable to create parent directory: %s', $parentDir ) );
			}

			$hadActive = is_dir( $activeDir );
			if ( $hadActive && ! rename( $activeDir, $backupDir ) ) {
				throw new \RuntimeException( sprintf( 'Failed to move active index %s to backup.', $activeDir ) );
			}

			if ( ! rename( $stagingDir, $activeDir ) ) {
				if ( $hadActive && is_dir( $backupDir ) ) {
					@rename( $backupDir, $activeDir );
				}
				throw new \RuntimeException( sprintf( 'Failed to promote staging index %s to %s.', $stagingDir, $activeDir ) );
			}

			if ( $hadActive && is_dir( $backupDir ) ) {
				$this->removeDirectory( $backupDir );
			}

			$this->circuitBreaker->recordSuccess();

			if ( function_exists( 'update_option' ) ) {
				update_option( 'ezer_search_index_meta', [
					'last_reindexed_at' => time(),
					'total_indexed'     => $stats['total_indexed'],
					'batches'           => $stats['batches'],
				], false );
			}

			$statsPayload = [
				'total_indexed' => $stats['total_indexed'],
				'batches'       => $stats['batches'],
				'duration_ms'   => round( ( microtime( true ) - $start ) * 1000, 2 ),
			];

			if ( function_exists( 'do_action' ) ) {
				do_action( 'ezer_search_reindex_completed', $statsPayload, $normalized );
			}

			return $statsPayload;
		} catch ( \Throwable $e ) {
			LoupeClientFactory::reset( $stagingDir );
			if ( is_dir( $stagingDir ) ) {
				$this->removeDirectory( $stagingDir );
			}
			$this->circuitBreaker->recordFailure();
			throw $e;
		}
	}

	private function removeDirectory( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $iterator as $item ) {
			if ( $item->isDir() ) {
				@rmdir( $item->getPathname() );
			} else {
				@unlink( $item->getPathname() );
			}
		}

		@rmdir( $dir );
	}
}
