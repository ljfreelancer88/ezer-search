<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Query;

use Loupe\Loupe\SearchParameters;
use MinimaxWeb\EzerSearch\Engine\CircuitBreaker;
use MinimaxWeb\EzerSearch\Engine\LoupeClientFactory;
use MinimaxWeb\EzerSearch\Language\LanguageNormalizer;
use MinimaxWeb\EzerSearch\Language\LanguageResolver;
use MinimaxWeb\EzerSearch\Shared\Options;

/**
 * Executes Loupe search queries with object-cache memoization and circuit-breaker protection.
 */
final class SearchService {
	private const CACHE_GROUP = 'ezer_search';

	private LoupeClientFactory $clientFactory;
	private CircuitBreaker $circuitBreaker;
	private LanguageResolver $languageResolver;

	public function __construct(
		?LoupeClientFactory $clientFactory = null,
		?CircuitBreaker $circuitBreaker = null,
		?LanguageResolver $languageResolver = null
	) {
		$this->clientFactory    = $clientFactory ?? new LoupeClientFactory();
		$this->circuitBreaker   = $circuitBreaker ?? new CircuitBreaker();
		$this->languageResolver = $languageResolver ?? new LanguageResolver();
	}

	/**
	 * @param array{
	 *   query?: string,
	 *   language?: string|null,
	 *   post_types?: list<string>,
	 *   categories?: list<string>,
	 *   min_price?: float|null,
	 *   max_price?: float|null,
	 *   on_sale?: bool|null,
	 *   in_stock?: bool|null,
	 *   sort?: string,
	 *   page?: int,
	 *   per_page?: int,
	 *   facets?: list<string>,
	 *   attributes_to_retrieve?: list<string>,
	 *   highlight?: bool
	 * } $args
	 * @return array{
	 *   hits: list<array<string, mixed>>,
	 *   total_hits: int,
	 *   total_pages: int,
	 *   page: int,
	 *   hits_per_page: int,
	 *   processing_time_ms: int,
	 *   facet_distribution: array<string, array<string, int>>
	 * }|null Returns null when Loupe is unavailable (circuit open) so callers can fall back to WP_Query.
	 */
	public function search( array $args, ?string $indexDir = null ): ?array {
		if ( ! Options::get( 'enabled', true ) || $this->circuitBreaker->isOpen() ) {
			return null;
		}

		$query        = trim( (string) ( $args['query'] ?? '' ) );
		$multilingual = (bool) Options::get( 'multilingual', false );
		$explicitLang = isset( $args['language'] ) && is_string( $args['language'] ) && $args['language'] !== ''
			? LanguageNormalizer::normalize( $args['language'] )
			: null;

		$language = null;
		if ( $multilingual || $explicitLang !== null ) {
			$language         = $explicitLang ?? $this->languageResolver->getActiveLanguage();
			$args['language'] = $language;
		} else {
			unset( $args['language'] );
		}

		$page        = max( 1, (int) ( $args['page'] ?? 1 ) );
		$perPage     = max( 1, min( 100, (int) ( $args['per_page'] ?? Options::get( 'hits_per_page', 20 ) ) ) );
		$cacheTtl    = max( 0, (int) Options::get( 'cache_ttl', 300 ) );
		$cacheKey    = 'q_' . md5( serialize( [ $args, $indexDir, $language ] ) );

		if ( $cacheTtl > 0 && function_exists( 'wp_cache_get' ) ) {
			$cached = wp_cache_get( $cacheKey, self::CACHE_GROUP );
			if ( is_array( $cached ) ) {
				if ( function_exists( 'do_action' ) ) {
					do_action( 'ezer_search_query_executed', $args, $cached, true );
				}
				return $cached;
			}
		}

		try {
			if ( $indexDir !== null ) {
				$client = $this->clientFactory->getClient( $indexDir );
			} elseif ( $language !== null ) {
				$client = $this->clientFactory->getClientForLanguage( $language );
			} else {
				$client = $this->clientFactory->getClient();
			}
			$params = SearchParameters::create()
				->withQuery( $query )
				->withPage( $page )
				->withHitsPerPage( $perPage );

			$filter = $this->buildFilter( $args );
			if ( $filter !== '' ) {
				$params = $params->withFilter( $filter );
			}

			$sort = $this->resolveSort( (string) ( $args['sort'] ?? 'relevance' ) );
			if ( ! empty( $sort ) ) {
				$params = $params->withSort( $sort );
			}

			if ( ! empty( $args['facets'] ) && is_array( $args['facets'] ) ) {
				$params = $params->withFacets( array_values( array_map( 'strval', $args['facets'] ) ) );
			}

			if ( ! empty( $args['attributes_to_retrieve'] ) && is_array( $args['attributes_to_retrieve'] ) ) {
				$params = $params->withAttributesToRetrieve(
					array_values( array_map( 'strval', $args['attributes_to_retrieve'] ) )
				);
			}

			$highlight = (bool) ( $args['highlight'] ?? Options::get( 'highlight_matches', true ) );
			if ( $highlight && $query !== '' ) {
				$params = $params->withAttributesToHighlight( [ 'title', 'excerpt' ] );
			}

			$result  = $client->search( $params );
			$raw     = $result->toArray();
			$payload = [
				'hits'               => $raw['hits'] ?? [],
				'total_hits'         => (int) ( $raw['totalHits'] ?? count( $raw['hits'] ?? [] ) ),
				'total_pages'        => (int) ( $raw['totalPages'] ?? 1 ),
				'page'               => (int) ( $raw['page'] ?? $page ),
				'hits_per_page'      => (int) ( $raw['hitsPerPage'] ?? $perPage ),
				'processing_time_ms' => (int) ( $raw['processingTimeMs'] ?? 0 ),
				'facet_distribution' => $raw['facetDistribution'] ?? [],
			];

			$this->circuitBreaker->recordSuccess();

			if ( $cacheTtl > 0 && function_exists( 'wp_cache_set' ) ) {
				wp_cache_set( $cacheKey, $payload, self::CACHE_GROUP, $cacheTtl );
			}

			if ( function_exists( 'do_action' ) ) {
				do_action( 'ezer_search_query_executed', $args, $payload, false );
			}

			return $payload;
		} catch ( \Throwable ) {
			$this->circuitBreaker->recordFailure();
			return null;
		}
	}

	/**
	 * @param array<string, mixed> $args
	 */
	public function buildFilter( array $args ): string {
		$clauses = [ "status = 'publish'" ];

		if ( ! empty( $args['language'] ) && is_string( $args['language'] ) ) {
			$clauses[] = "language = '" . self::escapeFilterValue( LanguageNormalizer::normalize( $args['language'] ) ) . "'";
		}

		if ( ! empty( $args['post_types'] ) && is_array( $args['post_types'] ) ) {
			$types = array_map(
				static fn( mixed $t ): string => "post_type = '" . self::escapeFilterValue( (string) $t ) . "'",
				$args['post_types']
			);
			$clauses[] = '(' . implode( ' OR ', $types ) . ')';
		}

		if ( ! empty( $args['categories'] ) && is_array( $args['categories'] ) ) {
			$cats = array_map(
				static fn( mixed $c ): string => "categories = '" . self::escapeFilterValue( (string) $c ) . "'",
				$args['categories']
			);
			$clauses[] = '(' . implode( ' OR ', $cats ) . ')';
		}

		if ( isset( $args['min_price'] ) && is_numeric( $args['min_price'] ) ) {
			$clauses[] = sprintf( 'price >= %s', (float) $args['min_price'] );
		}

		if ( isset( $args['max_price'] ) && is_numeric( $args['max_price'] ) ) {
			$clauses[] = sprintf( 'price <= %s', (float) $args['max_price'] );
		}

		if ( ! empty( $args['on_sale'] ) ) {
			$clauses[] = 'on_sale = true';
		}

		if ( ! empty( $args['in_stock'] ) ) {
			$clauses[] = "stock_status = 'instock'";
		}

		return implode( ' AND ', $clauses );
	}

	/**
	 * @return list<string>
	 */
	private function resolveSort( string $sort ): array {
		return match ( $sort ) {
			'date'       => [ 'date_ts:desc' ],
			'date-asc'   => [ 'date_ts:asc' ],
			'price'      => [ 'price:asc' ],
			'price-desc' => [ 'price:desc' ],
			'popularity' => [ 'total_sales:desc' ],
			'rating'     => [ 'average_rating:desc' ],
			'title'      => [ 'title:asc' ],
			default      => [],
		};
	}

	private static function escapeFilterValue( string $value ): string {
		return str_replace( "'", "\\'", $value );
	}
}
