<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Tests\Integration;

use Brain\Monkey;
use Brain\Monkey\Functions;
use MinimaxWeb\EzerSearch\Engine\CircuitBreaker;
use MinimaxWeb\EzerSearch\Engine\LoupeClientFactory;
use MinimaxWeb\EzerSearch\Indexing\AtomicReindexManager;
use MinimaxWeb\EzerSearch\Indexing\BatchIndexer;
use MinimaxWeb\EzerSearch\Indexing\PostDocumentMapper;
use MinimaxWeb\EzerSearch\Indexing\WooProductDocumentMapper;
use MinimaxWeb\EzerSearch\Language\LanguageProviderInterface;
use MinimaxWeb\EzerSearch\Language\LanguageResolver;
use MinimaxWeb\EzerSearch\Query\SearchService;
use MinimaxWeb\EzerSearch\Shared\Options;
use PHPUnit\Framework\TestCase;

final class LoupeSearchIntegrationTest extends TestCase {
	private string $tempDir;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		( new CircuitBreaker() )->reset();
		LoupeClientFactory::reset();

		$this->tempDir = sys_get_temp_dir() . '/ezer_search_test_' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->tempDir, 0755, true );

		Functions\when( 'get_option' )->justReturn( [] );
		Functions\when( 'update_option' )->justReturn( true );
	}

	protected function tearDown(): void {
		Options::clearRuntimeOverrides();
		LoupeClientFactory::reset();
		$this->removeDir( $this->tempDir );
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_atomic_reindex_and_woocommerce_search_filtering_and_typo_tolerance(): void {
		$products = [
			1 => [
				'post' => (object) [
					'ID'            => 1,
					'post_status'   => 'publish',
					'post_type'     => 'product',
					'post_title'    => 'Espresso Grinder Pro',
					'post_excerpt'  => 'Precision burr coffee grinder.',
					'post_content'  => 'Stainless steel burrs for espresso.',
					'post_name'     => 'espresso-grinder-pro',
					'post_author'   => 1,
					'post_date_gmt' => '2026-01-10 10:00:00',
				],
				'meta' => [
					'_sku'          => 'ESP-001',
					'_price'        => '199.00',
					'_regular_price'=> '249.00',
					'_sale_price'   => '199.00',
					'_stock_status' => 'instock',
					'_stock'        => '10',
				],
				'cats' => [ 'Coffee Gear' ],
			],
			2 => [
				'post' => (object) [
					'ID'            => 2,
					'post_status'   => 'publish',
					'post_type'     => 'product',
					'post_title'    => 'Ceramic Pour Over Dripper',
					'post_excerpt'  => 'Handcrafted pour over coffee maker.',
					'post_content'  => 'Great for morning filter coffee.',
					'post_name'     => 'ceramic-pour-over',
					'post_author'   => 1,
					'post_date_gmt' => '2026-01-12 10:00:00',
				],
				'meta' => [
					'_sku'          => 'POU-002',
					'_price'        => '35.00',
					'_regular_price'=> '35.00',
					'_sale_price'   => '',
					'_stock_status' => 'outofstock',
					'_stock'        => '0',
				],
				'cats' => [ 'Coffee Gear' ],
			],
			3 => [
				'post' => (object) [
					'ID'            => 3,
					'post_status'   => 'publish',
					'post_type'     => 'post',
					'post_title'    => 'Brewing Guide for Espresso',
					'post_excerpt'  => 'Learn how to dial in espresso.',
					'post_content'  => 'Dialing in grind size and extraction.',
					'post_name'     => 'brewing-guide-espresso',
					'post_author'   => 1,
					'post_date_gmt' => '2026-01-15 10:00:00',
				],
				'meta' => [],
				'cats' => [ 'Guides' ],
			],
		];

		Functions\when( 'get_post_meta' )->alias( static function ( int $id, string $key ) use ( $products ): mixed {
			return $products[ $id ]['meta'][ $key ] ?? '';
		} );
		Functions\when( 'get_the_terms' )->alias( static function ( int $id, string $tax ) use ( $products ): array {
			if ( in_array( $tax, [ 'category', 'product_cat' ], true ) ) {
				return array_map(
					static fn( string $name ): object => (object) [ 'name' => $name ],
					$products[ $id ]['cats'] ?? []
				);
			}
			return [];
		} );

		// Keyset batch fetcher with batch size = 2 (exercises 2 batches: [1,2] and [3]).
		$fetchBatch = static function ( int $lastId, int $limit ) use ( $products ): array {
			$out = [];
			foreach ( $products as $id => $entry ) {
				if ( $id > $lastId ) {
					$out[] = $entry['post'];
					if ( count( $out ) >= $limit ) {
						break;
					}
				}
			}
			return $out;
		};

		$indexDir = $this->tempDir . '/active_index';
		$manager  = new AtomicReindexManager( new LoupeClientFactory(), new BatchIndexer() );
		$stats    = $manager->reindex( $indexDir, $fetchBatch, 2 );

		$this->assertSame( 3, $stats['total_indexed'] );
		$this->assertSame( 2, $stats['batches'] );
		$this->assertDirectoryExists( $indexDir );

		$searchService = new SearchService();

		// 1. Typo-tolerant search ("Espreso" -> matches Espresso Grinder Pro & Brewing Guide).
		$typoResults = $searchService->search( [
			'query' => 'Espreso',
		], $indexDir );

		$this->assertNotNull( $typoResults );
		$this->assertSame( 2, $typoResults['total_hits'] );

		// 2. WooCommerce filter: in_stock + on_sale + max_price <= 200.
		$filtered = $searchService->search( [
			'query'      => 'coffee',
			'post_types' => [ 'product' ],
			'in_stock'   => true,
			'on_sale'    => true,
			'max_price'  => 200.0,
			'facets'     => [ 'categories', 'stock_status' ],
		], $indexDir );

		$this->assertNotNull( $filtered );
		$this->assertSame( 1, $filtered['total_hits'] );
		$this->assertSame( 1, $filtered['hits'][0]['id'] );
		$this->assertArrayHasKey( 'categories', $filtered['facet_distribution'] );
	}

	public function test_per_language_indexing_and_filtering_with_custom_provider(): void {
		Options::setRuntimeOverrides( [ 'multilingual' => true ] );

		$docs = [
			10 => (object) [
				'ID'            => 10,
				'post_status'   => 'publish',
				'post_type'     => 'product',
				'post_title'    => 'Coffee Beans Roast',
				'post_excerpt'  => 'Single origin coffee.',
				'post_content'  => 'Roasted daily.',
				'post_name'     => 'coffee-beans-roast',
				'post_author'   => 1,
				'post_date_gmt' => '2026-01-10 10:00:00',
			],
			11 => (object) [
				'ID'            => 11,
				'post_status'   => 'publish',
				'post_type'     => 'product',
				'post_title'    => 'Granos de Café Tostado',
				'post_excerpt'  => 'Café de origen único.',
				'post_content'  => 'Tostado diariamente.',
				'post_name'     => 'granos-de-cafe',
				'post_author'   => 1,
				'post_date_gmt' => '2026-01-10 10:00:00',
			],
		];

		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'get_the_terms' )->justReturn( [] );

		$provider = new class implements LanguageProviderInterface {
			public string $active = 'en';
			public function isAvailable(): bool { return true; }
			public function getActiveLanguage(): string { return $this->active; }
			public function getPostLanguage( int $postId, ?object $post = null ): string {
				return $postId === 11 ? 'es' : 'en';
			}
			public function getAvailableLanguages(): array { return [ 'en', 'es' ]; }
		};

		$resolver = new LanguageResolver( $provider );
		$mappers  = [
			new WooProductDocumentMapper( $resolver ),
			new PostDocumentMapper( $resolver ),
		];

		$fetchBatch = static function ( int $lastId, int $limit ) use ( $docs ): array {
			$out = [];
			foreach ( $docs as $id => $post ) {
				if ( $id > $lastId ) {
					$out[] = $post;
					if ( count( $out ) >= $limit ) {
						break;
					}
				}
			}
			return $out;
		};

		$baseDir = $this->tempDir . '/multilang_index';
		$manager = new AtomicReindexManager(
			new LoupeClientFactory(),
			new BatchIndexer( $mappers ),
			new CircuitBreaker(),
			$resolver
		);

		$stats = $manager->reindexAllLanguages( $baseDir, $fetchBatch, 10 );
		$this->assertSame( 1, $stats['en']['total_indexed'] );
		$this->assertSame( 1, $stats['es']['total_indexed'] );

		$searchService = new SearchService( new LoupeClientFactory(), new CircuitBreaker(), $resolver );

		$enResults = $searchService->search( [
			'query'    => 'coffee',
			'language' => 'en',
		], LoupeClientFactory::indexDirectoryForLanguage( 'en', $baseDir ) );
		$this->assertNotNull( $enResults );
		$this->assertSame( 1, $enResults['total_hits'] );
		$this->assertSame( 10, $enResults['hits'][0]['id'] );

		$esResults = $searchService->search( [
			'query'    => 'café',
			'language' => 'es',
		], LoupeClientFactory::indexDirectoryForLanguage( 'es', $baseDir ) );
		$this->assertNotNull( $esResults );
		$this->assertSame( 1, $esResults['total_hits'] );
		$this->assertSame( 11, $esResults['hits'][0]['id'] );
	}

	private function removeDir( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$it = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $it as $item ) {
			$item->isDir() ? @rmdir( $item->getPathname() ) : @unlink( $item->getPathname() );
		}
		@rmdir( $dir );
	}
}
