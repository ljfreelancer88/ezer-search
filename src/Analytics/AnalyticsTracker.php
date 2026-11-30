<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Analytics;

use MinimaxWeb\EzerSearch\Shared\Options;

/**
 * Listens to core search/index hooks when Pro is enabled.
 */
final class AnalyticsTracker {
	public const PRUNE_CRON_HOOK = 'ezer_search_prune_analytics';

	private AnalyticsStore $store;

	public function __construct( ?AnalyticsStore $store = null ) {
		$this->store = $store ?? new AnalyticsStore();
	}

	public function registerHooks(): void {
		if ( ! ProGate::isEnabled() || ! function_exists( 'add_action' ) ) {
			return;
		}

		add_action( 'ezer_search_query_executed', [ $this, 'onQueryExecuted' ], 10, 3 );
		add_action( 'ezer_search_reindex_completed', [ $this, 'onReindexCompleted' ], 10, 2 );
		add_action( self::PRUNE_CRON_HOOK, [ $this, 'prune' ] );

		if ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_event' ) ) {
			if ( ! wp_next_scheduled( self::PRUNE_CRON_HOOK ) ) {
				wp_schedule_event( time() + 3600, 'daily', self::PRUNE_CRON_HOOK );
			}
		}
	}

	/**
	 * @param array<string, mixed> $args
	 * @param array<string, mixed> $result
	 */
	public function onQueryExecuted( array $args, array $result, bool $fromCache = false ): void {
		try {
			$hasFilters = ! empty( $args['categories'] )
				|| isset( $args['min_price'] )
				|| isset( $args['max_price'] )
				|| ! empty( $args['on_sale'] )
				|| ! empty( $args['in_stock'] );

			$this->store->recordSearch(
				(string) ( $args['query'] ?? '' ),
				(int) ( $result['total_hits'] ?? 0 ),
				(int) ( $result['processing_time_ms'] ?? 0 ),
				isset( $args['language'] ) ? (string) $args['language'] : null,
				is_array( $args['post_types'] ?? null ) ? array_map( 'strval', $args['post_types'] ) : [],
				$hasFilters
			);
		} catch ( \Throwable ) {
			// Never disrupt search responses on analytics write errors.
		}
	}

	/**
	 * @param array<string, mixed> $stats
	 */
	public function onReindexCompleted( array $stats, ?string $language = null ): void {
		try {
			$this->store->recordReindex(
				(int) ( $stats['total_indexed'] ?? 0 ),
				(int) ( $stats['batches'] ?? 0 ),
				(float) ( $stats['duration_ms'] ?? 0.0 ),
				$language
			);
		} catch ( \Throwable ) {
			// Non-blocking.
		}
	}

	public function prune(): int {
		$days = max( 1, (int) Options::get( 'analytics_retention_days', 90 ) );
		return $this->store->pruneOlderThan( $days );
	}
}
