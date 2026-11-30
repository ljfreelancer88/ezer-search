<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Shared;

/**
 * Environment-backed configuration (.env / $_ENV / getenv) with no database dependency.
 */
final class Options {
	/** @var array<string, mixed> */
	private static array $runtimeOverrides = [];

	/**
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return [
			'enabled'              => true,
			'multilingual'         => false,
			'post_types'           => [ 'post', 'page', 'product' ],
			'async_sync'           => true,
			'batch_size'           => 250,
			'hits_per_page'        => 20,
			'cache_ttl'            => 300,
			'typo_tolerance'       => true,
			'highlight_matches'    => true,
			'woocommerce_facets'   => true,
			'languages'            => [ 'en' ],
			'index_dir'            => '',
			'circuit_breaker_ttl'       => 60,
			'circuit_max_failures'      => 3,
			'pro_key'                   => '',
			'analytics_retention_days'  => 90,
			'analytics_db'              => '',
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function all( ?string $envPath = null ): array {
		$defaults = self::defaults();

		$envMap = [
			'enabled'              => [ 'EZER_SEARCH_ENABLED', 'bool' ],
			'multilingual'         => [ 'EZER_SEARCH_MULTILINGUAL', 'bool' ],
			'post_types'           => [ 'EZER_SEARCH_POST_TYPES', 'list' ],
			'async_sync'           => [ 'EZER_SEARCH_ASYNC_SYNC', 'bool' ],
			'batch_size'           => [ 'EZER_SEARCH_BATCH_SIZE', 'int' ],
			'hits_per_page'        => [ 'EZER_SEARCH_HITS_PER_PAGE', 'int' ],
			'cache_ttl'            => [ 'EZER_SEARCH_CACHE_TTL', 'int' ],
			'typo_tolerance'       => [ 'EZER_SEARCH_TYPO_TOLERANCE', 'bool' ],
			'highlight_matches'    => [ 'EZER_SEARCH_HIGHLIGHT_MATCHES', 'bool' ],
			'woocommerce_facets'   => [ 'EZER_SEARCH_WOOCOMMERCE_FACETS', 'bool' ],
			'languages'            => [ 'EZER_SEARCH_LANGUAGES', 'list' ],
			'index_dir'            => [ 'EZER_SEARCH_INDEX_DIR', 'string' ],
			'circuit_breaker_ttl'      => [ 'EZER_SEARCH_CIRCUIT_BREAKER_TTL', 'int' ],
			'circuit_max_failures'     => [ 'EZER_SEARCH_CIRCUIT_MAX_FAILURES', 'int' ],
			'pro_key'                  => [ 'EZER_SEARCH_PRO_KEY', 'string' ],
			'analytics_retention_days' => [ 'EZER_SEARCH_ANALYTICS_RETENTION_DAYS', 'int' ],
			'analytics_db'             => [ 'EZER_SEARCH_ANALYTICS_DB', 'string' ],
		];

		$resolved = $defaults;
		foreach ( $envMap as $key => [ $envKey, $type ] ) {
			$raw = EnvLoader::get( $envKey, $envPath );
			if ( $raw !== null ) {
				$resolved[ $key ] = self::castValue( $raw, $type );
			}
		}

		if ( ! empty( self::$runtimeOverrides ) ) {
			$resolved = array_merge( $resolved, self::$runtimeOverrides );
		}

		return $resolved;
	}

	public static function get( string $key, mixed $default = null ): mixed {
		$all = self::all();
		return $all[ $key ] ?? $default;
	}

	/**
	 * Sets in-memory runtime overrides (useful for tests or programmatic overrides).
	 *
	 * @param array<string, mixed> $values
	 */
	public static function setRuntimeOverrides( array $values ): void {
		self::$runtimeOverrides = array_merge( self::$runtimeOverrides, $values );
	}

	public static function clearRuntimeOverrides(): void {
		self::$runtimeOverrides = [];
	}

	private static function castValue( string $raw, string $type ): mixed {
		return match ( $type ) {
			'bool' => in_array( strtolower( trim( $raw ) ), [ '1', 'true', 'yes', 'on' ], true ),
			'int'  => (int) $raw,
			'list' => array_values( array_filter( array_map( 'trim', explode( ',', $raw ) ), static fn( string $v ): bool => $v !== '' ) ),
			default => $raw,
		};
	}
}
