<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Analytics;

use MinimaxWeb\EzerSearch\Engine\LoupeClientFactory;
use MinimaxWeb\EzerSearch\Shared\Options;

/**
 * Privacy-conscious SQLite analytics store (WAL mode, zero PII).
 * Tracks search demand, zero-result queries, latency, and index snapshots.
 */
final class AnalyticsStore {
	private ?\PDO $pdo = null;
	private string $dbPath;

	public function __construct( ?string $dbPath = null ) {
		$this->dbPath = $dbPath ?? self::defaultDbPath();
	}

	public static function defaultDbPath(): string {
		$configured = trim( (string) Options::get( 'analytics_db', '' ) );
		if ( $configured !== '' ) {
			return $configured;
		}

		$indexDir = LoupeClientFactory::defaultIndexDirectory();
		return dirname( rtrim( $indexDir, '/\\' ) ) . '/analytics.sqlite';
	}

	public function recordSearch(
		string $query,
		int $totalHits,
		int $processingTimeMs,
		?string $language = null,
		array $postTypes = [],
		bool $hasFilters = false,
		?int $timestamp = null
	): void {
		$clean = trim( $query );
		if ( $clean === '' ) {
			return;
		}

		$norm = function_exists( 'mb_strtolower' )
			? mb_strtolower( $clean, 'UTF-8' )
			: strtolower( $clean );

		$stmt = $this->pdo()->prepare(
			'INSERT INTO search_events
			 (query_norm, query_raw, total_hits, processing_time_ms, language, post_types, has_filters, created_at)
			 VALUES (:query_norm, :query_raw, :total_hits, :processing_time_ms, :language, :post_types, :has_filters, :created_at)'
		);

		$stmt->execute( [
			':query_norm'         => $norm,
			':query_raw'          => $clean,
			':total_hits'         => max( 0, $totalHits ),
			':processing_time_ms' => max( 0, $processingTimeMs ),
			':language'           => $language ?? '',
			':post_types'         => implode( ',', $postTypes ),
			':has_filters'        => $hasFilters ? 1 : 0,
			':created_at'         => $timestamp ?? time(),
		] );
	}

	public function recordReindex(
		int $totalIndexed,
		int $batches,
		float $durationMs,
		?string $language = null,
		?int $timestamp = null
	): void {
		$stmt = $this->pdo()->prepare(
			'INSERT INTO index_snapshots (language, total_indexed, batches, duration_ms, created_at)
			 VALUES (:language, :total_indexed, :batches, :duration_ms, :created_at)'
		);

		$stmt->execute( [
			':language'      => $language ?? 'default',
			':total_indexed' => max( 0, $totalIndexed ),
			':batches'       => max( 0, $batches ),
			':duration_ms'   => max( 0.0, $durationMs ),
			':created_at'    => $timestamp ?? time(),
		] );
	}

	/**
	 * @return array{
	 *   total_searches: int,
	 *   zero_result_searches: int,
	 *   zero_result_rate: float,
	 *   avg_processing_ms: float,
	 *   unique_queries: int
	 * }
	 */
	public function getSummary( int $days = 30 ): array {
		$since = time() - ( max( 1, $days ) * 86400 );
		$stmt  = $this->pdo()->prepare(
			'SELECT
				COUNT(*) AS total_searches,
				SUM(CASE WHEN total_hits = 0 THEN 1 ELSE 0 END) AS zero_result_searches,
				AVG(processing_time_ms) AS avg_processing_ms,
				COUNT(DISTINCT query_norm) AS unique_queries
			 FROM search_events
			 WHERE created_at >= :since'
		);
		$stmt->execute( [ ':since' => $since ] );
		$row = $stmt->fetch( \PDO::FETCH_ASSOC ) ?: [];

		$total = (int) ( $row['total_searches'] ?? 0 );
		$zeros = (int) ( $row['zero_result_searches'] ?? 0 );

		return [
			'total_searches'       => $total,
			'zero_result_searches' => $zeros,
			'zero_result_rate'     => $total > 0 ? round( ( $zeros / $total ) * 100, 2 ) : 0.0,
			'avg_processing_ms'    => round( (float) ( $row['avg_processing_ms'] ?? 0.0 ), 2 ),
			'unique_queries'       => (int) ( $row['unique_queries'] ?? 0 ),
		];
	}

	/**
	 * @return list<array{query: string, searches: int, avg_hits: float, avg_ms: float}>
	 */
	public function getTopQueries( int $days = 30, int $limit = 20 ): array {
		$since = time() - ( max( 1, $days ) * 86400 );
		$stmt  = $this->pdo()->prepare(
			'SELECT
				query_norm AS query,
				COUNT(*) AS searches,
				ROUND(AVG(total_hits), 1) AS avg_hits,
				ROUND(AVG(processing_time_ms), 1) AS avg_ms
			 FROM search_events
			 WHERE created_at >= :since
			 GROUP BY query_norm
			 ORDER BY searches DESC, query_norm ASC
			 LIMIT :limit'
		);
		$stmt->bindValue( ':since', $since, \PDO::PARAM_INT );
		$stmt->bindValue( ':limit', max( 1, $limit ), \PDO::PARAM_INT );
		$stmt->execute();

		return array_map(
			static fn( array $r ): array => [
				'query'    => (string) $r['query'],
				'searches' => (int) $r['searches'],
				'avg_hits' => (float) $r['avg_hits'],
				'avg_ms'   => (float) $r['avg_ms'],
			],
			$stmt->fetchAll( \PDO::FETCH_ASSOC )
		);
	}

	/**
	 * Zero-result queries represent missed revenue / missing catalog items.
	 *
	 * @return list<array{query: string, searches: int, last_seen: int}>
	 */
	public function getZeroResultQueries( int $days = 30, int $limit = 20 ): array {
		$since = time() - ( max( 1, $days ) * 86400 );
		$stmt  = $this->pdo()->prepare(
			'SELECT
				query_norm AS query,
				COUNT(*) AS searches,
				MAX(created_at) AS last_seen
			 FROM search_events
			 WHERE created_at >= :since AND total_hits = 0
			 GROUP BY query_norm
			 ORDER BY searches DESC, last_seen DESC
			 LIMIT :limit'
		);
		$stmt->bindValue( ':since', $since, \PDO::PARAM_INT );
		$stmt->bindValue( ':limit', max( 1, $limit ), \PDO::PARAM_INT );
		$stmt->execute();

		return array_map(
			static fn( array $r ): array => [
				'query'     => (string) $r['query'],
				'searches'  => (int) $r['searches'],
				'last_seen' => (int) $r['last_seen'],
			],
			$stmt->fetchAll( \PDO::FETCH_ASSOC )
		);
	}

	/**
	 * @return list<array{language: string, total_indexed: int, batches: int, duration_ms: float, created_at: int}>
	 */
	public function getLatestIndexSnapshots( int $limit = 10 ): array {
		$stmt = $this->pdo()->prepare(
			'SELECT language, total_indexed, batches, duration_ms, created_at
			 FROM index_snapshots
			 ORDER BY id DESC
			 LIMIT :limit'
		);
		$stmt->bindValue( ':limit', max( 1, $limit ), \PDO::PARAM_INT );
		$stmt->execute();

		return array_map(
			static fn( array $r ): array => [
				'language'      => (string) $r['language'],
				'total_indexed' => (int) $r['total_indexed'],
				'batches'       => (int) $r['batches'],
				'duration_ms'   => (float) $r['duration_ms'],
				'created_at'    => (int) $r['created_at'],
			],
			$stmt->fetchAll( \PDO::FETCH_ASSOC )
		);
	}

	public function pruneOlderThan( int $days ): int {
		$cutoff = time() - ( max( 1, $days ) * 86400 );
		$stmt   = $this->pdo()->prepare( 'DELETE FROM search_events WHERE created_at < :cutoff' );
		$stmt->execute( [ ':cutoff' => $cutoff ] );

		return $stmt->rowCount();
	}

	private function pdo(): \PDO {
		if ( $this->pdo !== null ) {
			return $this->pdo;
		}

		$dir = dirname( $this->dbPath );
		if ( ! is_dir( $dir ) && ! mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) {
			throw new \RuntimeException( sprintf( 'Unable to create analytics directory: %s', $dir ) );
		}

		$pdo = new \PDO( 'sqlite:' . $this->dbPath );
		$pdo->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION );
		$pdo->exec( 'PRAGMA journal_mode = WAL;' );
		$pdo->exec( 'PRAGMA busy_timeout = 2000;' );

		$pdo->exec(
			'CREATE TABLE IF NOT EXISTS search_events (
				id INTEGER PRIMARY KEY AUTOINCREMENT,
				query_norm TEXT NOT NULL,
				query_raw TEXT NOT NULL,
				total_hits INTEGER NOT NULL DEFAULT 0,
				processing_time_ms INTEGER NOT NULL DEFAULT 0,
				language TEXT NOT NULL DEFAULT "",
				post_types TEXT NOT NULL DEFAULT "",
				has_filters INTEGER NOT NULL DEFAULT 0,
				created_at INTEGER NOT NULL
			);
			CREATE INDEX IF NOT EXISTS idx_search_events_created_at ON search_events(created_at);
			CREATE INDEX IF NOT EXISTS idx_search_events_zero_hits ON search_events(total_hits, created_at);
			CREATE INDEX IF NOT EXISTS idx_search_events_query_norm ON search_events(query_norm);

			CREATE TABLE IF NOT EXISTS index_snapshots (
				id INTEGER PRIMARY KEY AUTOINCREMENT,
				language TEXT NOT NULL DEFAULT "default",
				total_indexed INTEGER NOT NULL DEFAULT 0,
				batches INTEGER NOT NULL DEFAULT 0,
				duration_ms REAL NOT NULL DEFAULT 0,
				created_at INTEGER NOT NULL
			);'
		);

		$this->pdo = $pdo;
		return $this->pdo;
	}
}
