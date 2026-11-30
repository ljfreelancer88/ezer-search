<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Rest;

use MinimaxWeb\EzerSearch\Query\SearchService;
use MinimaxWeb\EzerSearch\Shared\Options;

/**
 * Lightweight REST API endpoint (/wp-json/ezer-search/v1/search) for instant/live search
 * without full theme/WP_Query rendering overhead.
 */
final class SearchRestController {
	public const NAMESPACE = 'ezer-search/v1';
	public const ROUTE     = '/search';

	private SearchService $searchService;

	public function __construct( ?SearchService $searchService = null ) {
		$this->searchService = $searchService ?? new SearchService();
	}

	public function registerHooks(): void {
		if ( function_exists( 'add_action' ) ) {
			add_action( 'rest_api_init', [ $this, 'registerRoutes' ] );
		}
	}

	public function registerRoutes(): void {
		if ( ! function_exists( 'register_rest_route' ) ) {
			return;
		}

		register_rest_route(
			self::NAMESPACE,
			self::ROUTE,
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'handleSearch' ],
				'permission_callback' => '__return_true',
				'args'                => [
					'q'         => [ 'type' => 'string', 'default' => '' ],
					'lang'      => [ 'type' => 'string', 'default' => '' ],
					'post_type' => [ 'type' => 'string', 'default' => '' ],
					'category'  => [ 'type' => 'string', 'default' => '' ],
					'min_price' => [ 'type' => 'number' ],
					'max_price' => [ 'type' => 'number' ],
					'on_sale'   => [ 'type' => 'boolean', 'default' => false ],
					'in_stock'  => [ 'type' => 'boolean', 'default' => false ],
					'sort'      => [ 'type' => 'string', 'default' => 'relevance' ],
					'page'      => [ 'type' => 'integer', 'default' => 1 ],
					'per_page'  => [ 'type' => 'integer', 'default' => 10 ],
				],
			]
		);
	}

	public function handleSearch( object $request ): mixed {
		$get = static fn( string $key, mixed $default = null ): mixed =>
			method_exists( $request, 'get_param' ) ? ( $request->get_param( $key ) ?? $default ) : $default;

		$postTypeParam = trim( (string) $get( 'post_type', '' ) );
		$postTypes     = $postTypeParam !== ''
			? array_values( array_filter( array_map( 'trim', explode( ',', $postTypeParam ) ) ) )
			: (array) Options::get( 'post_types', [ 'post', 'page', 'product' ] );

		$catParam   = trim( (string) $get( 'category', '' ) );
		$categories = $catParam !== ''
			? array_values( array_filter( array_map( 'trim', explode( ',', $catParam ) ) ) )
			: [];

		$facets = Options::get( 'woocommerce_facets', true )
			? [ 'post_type', 'categories', 'stock_status', 'on_sale' ]
			: [ 'post_type', 'categories' ];

		$langParam = trim( (string) $get( 'lang', '' ) );

		$result = $this->searchService->search( [
			'query'                  => (string) $get( 'q', '' ),
			'language'               => $langParam !== '' ? $langParam : null,
			'post_types'             => $postTypes,
			'categories'             => $categories,
			'min_price'              => $get( 'min_price' ),
			'max_price'              => $get( 'max_price' ),
			'on_sale'                => (bool) $get( 'on_sale', false ),
			'in_stock'               => (bool) $get( 'in_stock', false ),
			'sort'                   => (string) $get( 'sort', 'relevance' ),
			'page'                   => max( 1, (int) $get( 'page', 1 ) ),
			'per_page'               => max( 1, min( 50, (int) $get( 'per_page', 10 ) ) ),
			'facets'                 => $facets,
			'attributes_to_retrieve' => [ 'id', 'title', 'excerpt', 'slug', 'post_type', 'sku', 'price', 'on_sale', 'stock_status', 'categories' ],
		] );

		if ( $result === null ) {
			if ( class_exists( '\WP_Error' ) ) {
				return new \WP_Error(
					'ezer_search_unavailable',
					'Search index is temporarily unavailable.',
					[ 'status' => 503 ]
				);
			}
			return [ 'error' => 'Search index is temporarily unavailable.' ];
		}

		if ( function_exists( 'rest_ensure_response' ) ) {
			return rest_ensure_response( $result );
		}

		return $result;
	}
}
