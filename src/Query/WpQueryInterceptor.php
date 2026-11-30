<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Query;

use MinimaxWeb\EzerSearch\Shared\Options;

/**
 * Intercepts WordPress main front-end search queries via `posts_pre_query`,
 * bypassing slow MySQL `LIKE '%...%'` full-table scans.
 */
final class WpQueryInterceptor {
	private SearchService $searchService;

	public function __construct( ?SearchService $searchService = null ) {
		$this->searchService = $searchService ?? new SearchService();
	}

	public function registerHooks(): void {
		if ( ! function_exists( 'add_filter' ) ) {
			return;
		}

		add_filter( 'posts_pre_query', [ $this, 'intercept' ], 10, 2 );
	}

	/**
	 * @param array<int, object>|null $posts
	 * @return array<int, object>|null
	 */
	public function intercept( ?array $posts, object $query ): ?array {
		if ( $posts !== null || ! Options::get( 'enabled', true ) ) {
			return $posts;
		}

		if ( ! $this->shouldIntercept( $query ) ) {
			return null;
		}

		$searchTerm = method_exists( $query, 'get' ) ? (string) $query->get( 's' ) : '';
		$paged      = method_exists( $query, 'get' ) ? max( 1, (int) $query->get( 'paged' ) ) : 1;
		$perPage    = method_exists( $query, 'get' ) ? (int) $query->get( 'posts_per_page' ) : 0;
		if ( $perPage <= 0 ) {
			$perPage = (int) Options::get( 'hits_per_page', 20 );
		}

		$postTypes = method_exists( $query, 'get' ) ? $query->get( 'post_type' ) : null;
		if ( is_string( $postTypes ) && $postTypes !== '' && $postTypes !== 'any' ) {
			$postTypes = [ $postTypes ];
		} elseif ( ! is_array( $postTypes ) || empty( $postTypes ) ) {
			$postTypes = (array) Options::get( 'post_types', [ 'post', 'page', 'product' ] );
		}

		$orderby = method_exists( $query, 'get' ) ? (string) $query->get( 'orderby' ) : '';
		$order   = method_exists( $query, 'get' ) ? strtoupper( (string) $query->get( 'order' ) ) : 'DESC';

		$result = $this->searchService->search( [
			'query'                  => $searchTerm,
			'post_types'             => array_values( array_map( 'strval', $postTypes ) ),
			'sort'                   => $this->mapOrderby( $orderby, $order ),
			'page'                   => $paged,
			'per_page'               => $perPage,
			'attributes_to_retrieve' => [ 'id' ],
			'highlight'              => false,
		] );

		if ( $result === null ) {
			return null;
		}

		$ids = array_values( array_filter( array_map(
			static fn( array $hit ): int => (int) ( $hit['id'] ?? 0 ),
			$result['hits']
		) ) );

		$query->found_posts   = $result['total_hits'];
		$query->max_num_pages = max( 1, (int) ceil( $result['total_hits'] / $perPage ) );

		if ( empty( $ids ) ) {
			return [];
		}

		if ( function_exists( 'get_posts' ) ) {
			return get_posts( [
				'post__in'               => $ids,
				'post_type'              => $postTypes,
				'post_status'            => 'publish',
				'posts_per_page'         => count( $ids ),
				'orderby'                => 'post__in',
				'no_found_rows'          => true,
				'update_post_meta_cache' => true,
				'update_post_term_cache' => true,
			] );
		}

		return null;
	}

	private function shouldIntercept( object $query ): bool {
		if ( function_exists( 'is_admin' ) && is_admin() ) {
			return false;
		}

		$isSearch = method_exists( $query, 'is_search' ) && $query->is_search();
		$isMain   = method_exists( $query, 'is_main_query' ) && $query->is_main_query();

		return $isSearch && $isMain;
	}

	private function mapOrderby( string $orderby, string $order ): string {
		return match ( $orderby ) {
			'date'       => $order === 'ASC' ? 'date-asc' : 'date',
			'price'      => $order === 'DESC' ? 'price-desc' : 'price',
			'popularity' => 'popularity',
			'rating'     => 'rating',
			'title'      => 'title',
			default      => 'relevance',
		};
	}
}
