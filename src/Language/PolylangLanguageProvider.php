<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Language;

final class PolylangLanguageProvider implements LanguageProviderInterface {
	public function isAvailable(): bool {
		return function_exists( 'pll_current_language' ) && function_exists( 'pll_get_post_language' );
	}

	public function getActiveLanguage(): string {
		if ( function_exists( 'pll_current_language' ) ) {
			$lang = pll_current_language( 'slug' );
			if ( is_string( $lang ) && $lang !== '' ) {
				return LanguageNormalizer::normalize( $lang );
			}
		}

		return 'en';
	}

	public function getPostLanguage( int $postId, ?object $post = null ): string {
		if ( function_exists( 'pll_get_post_language' ) ) {
			$lang = pll_get_post_language( $postId, 'slug' );
			if ( is_string( $lang ) && $lang !== '' ) {
				return LanguageNormalizer::normalize( $lang );
			}
		}

		return $this->getActiveLanguage();
	}

	public function getAvailableLanguages(): array {
		if ( function_exists( 'pll_languages_list' ) ) {
			$langs = pll_languages_list( [ 'fields' => 'slug' ] );
			if ( is_array( $langs ) && ! empty( $langs ) ) {
				return array_values( array_unique( array_map(
					static fn( mixed $l ): string => LanguageNormalizer::normalize( (string) $l ),
					$langs
				) ) );
			}
		}

		return [ $this->getActiveLanguage() ];
	}
}
