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

		return Configuration::create()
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
}
