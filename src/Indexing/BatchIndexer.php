<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Indexing;

use Loupe\Loupe\Loupe;
use MinimaxWeb\EzerSearch\Language\LanguageNormalizer;
use MinimaxWeb\EzerSearch\Shared\Options;

/**
 * Cursor-based (keyset) batch indexer.
 * Avoids O(N^2) OFFSET pagination and preloads meta + term caches in bulk per batch.
 */
final class BatchIndexer {
	/** @var list<DocumentMapperInterface> */
	private array $mappers;

	/**
	 * @param list<DocumentMapperInterface>|null $mappers
	 */
	public function __construct( ?array $mappers = null ) {
		$this->mappers = $mappers ?? [
			new WooProductDocumentMapper(),
			new PostDocumentMapper(),
		];
	}

	/**
	 * Indexes a single keyset page starting after $lastId.
	 *
	 * @param callable(int, int): list<object> $fetchBatch Receives ($lastId, $limit), returns post objects ordered by ID ASC.
	 * @return array{indexed: int, last_id: int, has_more: bool}
	 */
	public function indexBatch(
		Loupe $client,
		callable $fetchBatch,
		int $lastId = 0,
		?int $batchSize = null,
		?string $targetLanguage = null
	): array {
		$limit = max( 1, $batchSize ?? (int) Options::get( 'batch_size', 250 ) );
		$posts = $fetchBatch( $lastId, $limit );

		if ( empty( $posts ) ) {
			return [
				'indexed'  => 0,
				'last_id'  => $lastId,
				'has_more' => false,
			];
		}

		$this->warmCaches( $posts );

		$documents      = [];
		$maxId          = $lastId;
		$normalizedLang = $targetLanguage !== null ? LanguageNormalizer::normalize( $targetLanguage ) : null;

		foreach ( $posts as $post ) {
			$postId = (int) ( $post->ID ?? 0 );
			if ( $postId > $maxId ) {
				$maxId = $postId;
			}

			$doc = $this->mapPost( $post );
			if ( $doc !== null ) {
				if ( $normalizedLang !== null && ( $doc['language'] ?? '' ) !== $normalizedLang ) {
					continue;
				}
				$documents[] = $doc;
			}
		}

		if ( ! empty( $documents ) ) {
			$client->addDocuments( $documents );
		}

		return [
			'indexed'  => count( $documents ),
			'last_id'  => $maxId,
			'has_more' => count( $posts ) === $limit,
		];
	}

	/**
	 * Runs a complete keyset-paginated index pass over all batches.
	 *
	 * @param callable(int, int): list<object> $fetchBatch
	 * @return array{total_indexed: int, batches: int}
	 */
	public function indexAll(
		Loupe $client,
		callable $fetchBatch,
		?int $batchSize = null,
		?string $targetLanguage = null
	): array {
		$lastId       = 0;
		$totalIndexed = 0;
		$batches      = 0;

		do {
			$result        = $this->indexBatch( $client, $fetchBatch, $lastId, $batchSize, $targetLanguage );
			$totalIndexed += $result['indexed'];
			$lastId        = $result['last_id'];
			$batches++;
		} while ( $result['has_more'] );

		return [
			'total_indexed' => $totalIndexed,
			'batches'       => $batches,
		];
	}

	/**
	 * Fetches a keyset batch directly from WordPress $wpdb.
	 *
	 * @return list<object>
	 */
	public static function fetchWordPressBatch( int $lastId, int $limit ): array {
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return [];
		}

		$postTypes    = (array) Options::get( 'post_types', [ 'post', 'page', 'product' ] );
		$placeholders = implode( ',', array_fill( 0, count( $postTypes ), '%s' ) );

		$sql = $wpdb->prepare(
			"SELECT * FROM {$wpdb->posts}
			 WHERE ID > %d
			   AND post_status = 'publish'
			   AND post_type IN ({$placeholders})
			 ORDER BY ID ASC
			 LIMIT %d",
			array_merge( [ $lastId ], $postTypes, [ $limit ] )
		);

		$rows = $wpdb->get_results( $sql );
		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * @param list<object> $posts
	 */
	private function warmCaches( array $posts ): void {
		$idsByType = [];
		$allIds    = [];

		foreach ( $posts as $post ) {
			$id       = (int) ( $post->ID ?? 0 );
			$postType = (string) ( $post->post_type ?? 'post' );
			if ( $id > 0 ) {
				$allIds[]                 = $id;
				$idsByType[ $postType ][] = $id;
			}
		}

		if ( ! empty( $allIds ) && function_exists( 'update_meta_cache' ) ) {
			update_meta_cache( 'post', $allIds );
		}

		if ( function_exists( 'update_object_term_cache' ) ) {
			foreach ( $idsByType as $postType => $ids ) {
				update_object_term_cache( $ids, $postType );
			}
		}
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function mapPost( object $post ): ?array {
		$postType = (string) ( $post->post_type ?? 'post' );
		foreach ( $this->mappers as $mapper ) {
			if ( $mapper->supports( $postType ) ) {
				return $mapper->map( $post );
			}
		}
		return null;
	}
}
