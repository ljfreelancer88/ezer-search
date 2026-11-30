<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Rest;

use MinimaxWeb\EzerSearch\Analytics\AnalyticsStore;
use MinimaxWeb\EzerSearch\Analytics\ProGate;

/**
 * Admin-only, Pro-gated REST endpoint (/wp-json/ezer-search/v1/analytics)
 * exposing search demand, zero-result queries, and index coverage snapshots.
 */
final class AnalyticsRestController {
	public const NAMESPACE = 'ezer-search/v1';
	public const ROUTE     = '/analytics';

	private AnalyticsStore $store;

	public function __construct( ?AnalyticsStore $store = null ) {
		$this->store = $store ?? new AnalyticsStore();
	}

	public function registerHooks(): void {
		if ( ProGate::isEnabled() && function_exists( 'add_action' ) ) {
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
				'callback'            => [ $this, 'handleReport' ],
				'permission_callback' => static fn(): bool =>
					function_exists( 'current_user_can' ) && current_user_can( 'manage_options' ),
				'args'                => [
					'days'  => [ 'type' => 'integer', 'default' => 30 ],
					'limit' => [ 'type' => 'integer', 'default' => 20 ],
				],
			]
		);
	}

	public function handleReport( object $request ): mixed {
		$get = static fn( string $key, mixed $default = null ): mixed =>
			method_exists( $request, 'get_param' ) ? ( $request->get_param( $key ) ?? $default ) : $default;

		$days  = max( 1, min( 365, (int) $get( 'days', 30 ) ) );
		$limit = max( 1, min( 100, (int) $get( 'limit', 20 ) ) );

		$payload = [
			'days'                => $days,
			'summary'             => $this->store->getSummary( $days ),
			'top_queries'         => $this->store->getTopQueries( $days, $limit ),
			'zero_result_queries' => $this->store->getZeroResultQueries( $days, $limit ),
			'index_snapshots'     => $this->store->getLatestIndexSnapshots( 10 ),
		];

		if ( function_exists( 'rest_ensure_response' ) ) {
			return rest_ensure_response( $payload );
		}

		return $payload;
	}
}
