<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use MinimaxWeb\EzerSearch\Indexing\PostDocumentMapper;
use MinimaxWeb\EzerSearch\Indexing\WooProductDocumentMapper;
use PHPUnit\Framework\TestCase;

final class DocumentMapperTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_post_mapper_cleans_blocks_and_html_and_skips_drafts(): void {
		Functions\when( 'get_the_terms' )->justReturn( [
			(object) [ 'name' => 'News' ],
		] );

		$mapper = new PostDocumentMapper();

		$draft = (object) [
			'ID'          => 10,
			'post_status' => 'draft',
			'post_type'   => 'post',
			'post_title'  => 'Draft',
		];
		$this->assertNull( $mapper->map( $draft ) );

		$published = (object) [
			'ID'            => 11,
			'post_status'   => 'publish',
			'post_type'     => 'post',
			'post_title'    => 'Hello <strong>World</strong>',
			'post_excerpt'  => 'Short &amp; sweet',
			'post_content'  => '<!-- wp:paragraph --><p>Body [gallery id="1"] text</p><!-- /wp:paragraph -->',
			'post_name'     => 'hello-world',
			'post_author'   => 2,
			'post_date_gmt' => '2026-01-01 00:00:00',
		];

		$doc = $mapper->map( $published );
		$this->assertNotNull( $doc );
		$this->assertSame( 11, $doc['id'] );
		$this->assertSame( 'Hello World', $doc['title'] );
		$this->assertSame( 'Short & sweet', $doc['excerpt'] );
		$this->assertSame( 'Body text', $doc['content'] );
		$this->assertSame( [ 'News' ], $doc['categories'] );
	}

	public function test_woo_product_mapper_extracts_commerce_fields_and_skips_hidden(): void {
		Functions\when( 'get_post_meta' )->alias( static function ( int $id, string $key ): mixed {
			return match ( $key ) {
				'_sku'               => 'EZ-100',
				'_price'             => '19.99',
				'_regular_price'     => '29.99',
				'_sale_price'        => '19.99',
				'_stock_status'      => 'instock',
				'_stock'             => '15',
				'_wc_average_rating' => '4.8',
				'total_sales'        => '42',
				default              => '',
			};
		} );

		Functions\when( 'get_the_terms' )->alias( static function ( int $id, string $taxonomy ): array {
			if ( $id === 99 && $taxonomy === 'product_visibility' ) {
				return [
					(object) [ 'name' => 'exclude-from-search' ],
					(object) [ 'name' => 'exclude-from-catalog' ],
				];
			}
			return match ( $taxonomy ) {
				'product_cat' => [ (object) [ 'name' => 'Shoes' ] ],
				'product_tag' => [ (object) [ 'name' => 'Running' ] ],
				default       => [],
			};
		} );

		$mapper = new WooProductDocumentMapper();
		$this->assertTrue( $mapper->supports( 'product' ) );
		$this->assertFalse( $mapper->supports( 'post' ) );

		$product = (object) [
			'ID'            => 50,
			'post_status'   => 'publish',
			'post_type'     => 'product',
			'post_title'    => 'Trail Runner',
			'post_excerpt'  => 'Lightweight shoe',
			'post_content'  => 'Built for trails.',
			'post_name'     => 'trail-runner',
			'post_author'   => 1,
			'post_date_gmt' => '2026-02-01 00:00:00',
		];

		$doc = $mapper->map( $product );
		$this->assertNotNull( $doc );
		$this->assertSame( 'EZ-100', $doc['sku'] );
		$this->assertSame( 19.99, $doc['price'] );
		$this->assertTrue( $doc['on_sale'] );
		$this->assertSame( 'instock', $doc['stock_status'] );
		$this->assertSame( 15, $doc['stock_quantity'] );
		$this->assertSame( 4.8, $doc['average_rating'] );
		$this->assertSame( 42, $doc['total_sales'] );
		$this->assertSame( [ 'Shoes' ], $doc['categories'] );

		$hidden = clone $product;
		$hidden->ID = 99;
		$this->assertNull( $mapper->map( $hidden ) );
	}
}
