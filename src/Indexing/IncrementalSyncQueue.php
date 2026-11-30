<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Indexing;

use MinimaxWeb\EzerSearch\Engine\CircuitBreaker;
use MinimaxWeb\EzerSearch\Engine\LoupeClientFactory;
use MinimaxWeb\EzerSearch\Language\LanguageResolver;
use MinimaxWeb\EzerSearch\Shared\Options;

/**
 * Deduplicated, async-first sync queue that prevents synchronous SQLite write contention
 * during save_post and WooCommerce product updates.
 */
final class IncrementalSyncQueue {
	public const OPTION_KEY = 'ezer_search_sync_queue';
	public const CRON_HOOK  = 'ezer_search_flush_queue';

	private LoupeClientFactory $clientFactory;
	private CircuitBreaker $circuitBreaker;
	private LanguageResolver $languageResolver;
	/** @var list<DocumentMapperInterface> */
	private array $mappers;

	/**
	 * @param list<DocumentMapperInterface>|null $mappers
	 */
	public function __construct(
		?LoupeClientFactory $clientFactory = null,
		?CircuitBreaker $circuitBreaker = null,
		?array $mappers = null,
		?LanguageResolver $languageResolver = null
	) {
		$this->clientFactory    = $clientFactory ?? new LoupeClientFactory();
		$this->circuitBreaker   = $circuitBreaker ?? new CircuitBreaker();
		$this->languageResolver = $languageResolver ?? new LanguageResolver();
		$this->mappers          = $mappers ?? [
			new WooProductDocumentMapper( $this->languageResolver ),
			new PostDocumentMapper( $this->languageResolver ),
		];
	}

	public function registerHooks(): void {
		if ( ! function_exists( 'add_action' ) ) {
			return;
		}

		add_action( 'save_post', [ $this, 'onSavePost' ], 20, 2 );
		add_action( 'before_delete_post', [ $this, 'onDeletePost' ], 10, 1 );
		add_action( 'trashed_post', [ $this, 'onDeletePost' ], 10, 1 );
		add_action( 'untrashed_post', [ $this, 'onUntrashPost' ], 10, 1 );
		add_action( 'woocommerce_update_product', [ $this, 'onWooProductUpdate' ], 20, 1 );
		add_action( 'woocommerce_product_set_stock_status', [ $this, 'onWooProductUpdate' ], 20, 1 );
		add_action( self::CRON_HOOK, [ $this, 'flush' ] );
	}

	public function onSavePost( int $postId, object $post ): void {
		if ( function_exists( 'wp_is_post_revision' ) && wp_is_post_revision( $postId ) ) {
			return;
		}
		if ( function_exists( 'wp_is_post_autosave' ) && wp_is_post_autosave( $postId ) ) {
			return;
		}

		$postType     = (string) ( $post->post_type ?? '' );
		$allowedTypes = (array) Options::get( 'post_types', [ 'post', 'page', 'product' ] );
		if ( ! in_array( $postType, $allowedTypes, true ) ) {
			return;
		}

		if ( (string) ( $post->post_status ?? '' ) === 'publish' ) {
			$this->enqueueUpsert( $postId );
		} else {
			$this->enqueueDelete( $postId );
		}
	}

	public function onDeletePost( int $postId ): void {
		$this->enqueueDelete( $postId );
	}

	public function onUntrashPost( int $postId ): void {
		$this->enqueueUpsert( $postId );
	}

	public function onWooProductUpdate( int $productId ): void {
		$allowedTypes = (array) Options::get( 'post_types', [ 'post', 'page', 'product' ] );
		if ( in_array( 'product', $allowedTypes, true ) ) {
			$this->enqueueUpsert( $productId );
		}
	}

	public function enqueueUpsert( int $postId ): void {
		if ( $postId <= 0 ) {
			return;
		}

		if ( ! Options::get( 'async_sync', true ) ) {
			$this->processBatch( [ $postId ], [] );
			return;
		}

		$queue                      = $this->getQueue();
		$queue['upsert'][ $postId ] = $postId;
		unset( $queue['delete'][ $postId ] );
		$this->saveQueue( $queue );
		$this->scheduleFlush();
	}

	public function enqueueDelete( int $postId ): void {
		if ( $postId <= 0 ) {
			return;
		}

		if ( ! Options::get( 'async_sync', true ) ) {
			$this->processBatch( [], [ $postId ] );
			return;
		}

		$queue                      = $this->getQueue();
		$queue['delete'][ $postId ] = $postId;
		unset( $queue['upsert'][ $postId ] );
		$this->saveQueue( $queue );
		$this->scheduleFlush();
	}

	/**
	 * Flushes up to $limit queued items into Loupe in a single batch transaction.
	 *
	 * @return array{upserted: int, deleted: int}
	 */
	public function flush( int $limit = 250 ): array {
		$queue = $this->getQueue();
		if ( empty( $queue['upsert'] ) && empty( $queue['delete'] ) ) {
			return [ 'upserted' => 0, 'deleted' => 0 ];
		}

		$upsertIds = array_slice( array_values( $queue['upsert'] ), 0, $limit );
		$deleteIds = array_slice( array_values( $queue['delete'] ), 0, $limit );

		$result = $this->processBatch( $upsertIds, $deleteIds );

		foreach ( $upsertIds as $id ) {
			unset( $queue['upsert'][ $id ] );
		}
		foreach ( $deleteIds as $id ) {
			unset( $queue['delete'][ $id ] );
		}
		$this->saveQueue( $queue );

		if ( ! empty( $queue['upsert'] ) || ! empty( $queue['delete'] ) ) {
			$this->scheduleFlush();
		}

		return $result;
	}

	/**
	 * @param list<int> $upsertIds
	 * @param list<int> $deleteIds
	 * @return array{upserted: int, deleted: int}
	 */
	public function processBatch( array $upsertIds, array $deleteIds ): array {
		if ( $this->circuitBreaker->isOpen() ) {
			return [ 'upserted' => 0, 'deleted' => 0 ];
		}

		try {
			$multilingual = (bool) Options::get( 'multilingual', false );
			$upserted     = 0;
			$deleted      = 0;

			if ( ! empty( $upsertIds ) && function_exists( 'get_posts' ) ) {
				$posts = get_posts( [
					'post__in'               => $upsertIds,
					'post_type'              => (array) Options::get( 'post_types', [ 'post', 'page', 'product' ] ),
					'post_status'            => 'any',
					'posts_per_page'         => count( $upsertIds ),
					'orderby'                => 'none',
					'no_found_rows'          => true,
					'update_post_meta_cache' => true,
					'update_post_term_cache' => true,
				] );

				if ( $multilingual ) {
					/** @var array<string, list<array<string, mixed>>> $docsByLang */
					$docsByLang = [];
					foreach ( $posts as $post ) {
						$doc = $this->mapPost( $post );
						if ( $doc !== null ) {
							$lang                  = (string) ( $doc['language'] ?? 'en' );
							$docsByLang[ $lang ][] = $doc;
						} else {
							$deleteIds[] = (int) $post->ID;
						}
					}

					foreach ( $docsByLang as $lang => $docs ) {
						$this->clientFactory->getClientForLanguage( $lang )->addDocuments( $docs );
						$upserted += count( $docs );
					}
				} else {
					$documents = [];
					foreach ( $posts as $post ) {
						$doc = $this->mapPost( $post );
						if ( $doc !== null ) {
							$documents[] = $doc;
						} else {
							$deleteIds[] = (int) $post->ID;
						}
					}

					if ( ! empty( $documents ) ) {
						$this->clientFactory->getClient()->addDocuments( $documents );
						$upserted = count( $documents );
					}
				}
			}

			$deleteIds = array_values( array_unique( array_filter( $deleteIds, static fn( int $id ): bool => $id > 0 ) ) );
			if ( ! empty( $deleteIds ) ) {
				if ( $multilingual ) {
					foreach ( $this->languageResolver->getAvailableLanguages() as $lang ) {
						$this->clientFactory->getClientForLanguage( $lang )->deleteDocuments( $deleteIds );
					}
				} else {
					$this->clientFactory->getClient()->deleteDocuments( $deleteIds );
				}
				$deleted = count( $deleteIds );
			}

			$this->circuitBreaker->recordSuccess();

			return [
				'upserted' => $upserted,
				'deleted'  => $deleted,
			];
		} catch ( \Throwable ) {
			$this->circuitBreaker->recordFailure();
			return [ 'upserted' => 0, 'deleted' => 0 ];
		}
	}

	/**
	 * @return array{upsert: array<int, int>, delete: array<int, int>}
	 */
	public function getQueue(): array {
		if ( ! function_exists( 'get_option' ) ) {
			return [ 'upsert' => [], 'delete' => [] ];
		}

		$raw = get_option( self::OPTION_KEY, [] );
		if ( ! is_array( $raw ) ) {
			return [ 'upsert' => [], 'delete' => [] ];
		}

		return [
			'upsert' => is_array( $raw['upsert'] ?? null ) ? $raw['upsert'] : [],
			'delete' => is_array( $raw['delete'] ?? null ) ? $raw['delete'] : [],
		];
	}

	/**
	 * @param array{upsert: array<int, int>, delete: array<int, int>} $queue
	 */
	private function saveQueue( array $queue ): void {
		if ( function_exists( 'update_option' ) ) {
			update_option( self::OPTION_KEY, $queue, false );
		}
	}

	private function scheduleFlush(): void {
		if ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_single_event' ) ) {
			if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
				wp_schedule_single_event( time() + 5, self::CRON_HOOK );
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
