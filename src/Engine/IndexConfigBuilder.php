<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Engine;

use Loupe\Loupe\Config\TypoTolerance;
use Loupe\Loupe\Configuration;
use MinimaxWeb\EzerSearch\Language\LanguageNormalizer;
use MinimaxWeb\EzerSearch\Shared\Options;

final class IndexConfigBuilder {
	/**
	 * @param array<string, mixed>|null $overrides
	 */
	public static function buildForLanguage( string $language, ?array $overrides = null ): Configuration {
		$settings              = $overrides ?? Options::all();
		$settings['languages'] = [ LanguageNormalizer::normalize( $language ) ];

		return self::build( $settings );
	}

	/**
	 * @param array<string, mixed>|null $overrides
	 */
	public static function build( ?array $overrides = null ): Configuration {
		$settings = $overrides ?? Options::all();

		$typoEnabled = (bool) ( $settings['typo_tolerance'] ?? true );
		$languages   = is_array( $settings['languages'] ?? null ) && ! empty( $settings['languages'] )
			? array_values( array_map( 'strval', $settings['languages'] ) )
			: [ 'en' ];

		$typo = TypoTolerance::create();
		if ( ! $typoEnabled ) {
			$typo = $typo->disable();
		} else {
			$typo = $typo->withFirstCharTypoCountsDouble( false );
		}

		return self::createSafeConfiguration()
			->withPrimaryKey( 'id' )
			->withSearchableAttributes( [
				'title',
				'sku',
				'excerpt',
				'content',
				'taxonomies_text',
			] )
			->withFilterableAttributes( [
				'language',
				'post_type',
				'status',
				'author_id',
				'date_ts',
				'categories',
				'tags',
				'sku',
				'price',
				'on_sale',
				'stock_status',
				'stock_quantity',
				'average_rating',
				'catalog_visibility',
			] )
			->withSortableAttributes( [
				'date_ts',
				'title',
				'price',
				'total_sales',
				'average_rating',
				'menu_order',
			] )
			->withTypoTolerance( $typo )
			->withLanguages( $languages )
			->withVacuumProbability( 5 );
	}

	/**
	 * Avoids instantiating Loupe's ApcuCachePool when another WordPress plugin
	 * has already loaded an incompatible psr/cache (1.x/2.x) interface, or inside
	 * WordPress where global psr/cache 3.0 could conflict with other plugins.
	 */
	private static function createSafeConfiguration(): Configuration {
		$apcuAvailable = function_exists( 'apcu_fetch' ) && function_exists( 'apcu_store' );

		if ( ! $apcuAvailable ) {
			return Configuration::create();
		}

		$canUseApcuCache = ! defined( 'ABSPATH' ) && self::isPsrCacheV3Compatible();
		if ( $canUseApcuCache ) {
			return Configuration::create();
		}

		// Skip Configuration::__construct() so ApcuCachePool is never loaded;
		// TypoTolerance is initialized immediately via withTypoTolerance().
		return ( new \ReflectionClass( Configuration::class ) )->newInstanceWithoutConstructor();
	}

	private static function isPsrCacheV3Compatible(): bool {
		if ( ! interface_exists( \Psr\Cache\CacheItemPoolInterface::class ) ) {
			return false;
		}

		try {
			$method = new \ReflectionMethod( \Psr\Cache\CacheItemPoolInterface::class, 'getItem' );
			$params = $method->getParameters();

			return isset( $params[0] ) && $params[0]->hasType() && $method->hasReturnType();
		} catch ( \Throwable ) {
			return false;
		}
	}
}
