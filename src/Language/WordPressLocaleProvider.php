<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Language;

use MinimaxWeb\EzerSearch\Shared\Options;

final class WordPressLocaleProvider implements LanguageProviderInterface {
	public function isAvailable(): bool {
		return true;
	}

	public function getActiveLanguage(): string {
		if ( function_exists( 'determine_locale' ) ) {
			return LanguageNormalizer::normalize( (string) determine_locale() );
		}
		if ( function_exists( 'get_locale' ) ) {
			return LanguageNormalizer::normalize( (string) get_locale() );
		}

		$configured = (array) Options::get( 'languages', [ 'en' ] );
		return LanguageNormalizer::normalize( (string) ( $configured[0] ?? 'en' ) );
	}

	public function getPostLanguage( int $postId, ?object $post = null ): string {
		if ( $post !== null && isset( $post->language ) && is_string( $post->language ) && $post->language !== '' ) {
			return LanguageNormalizer::normalize( $post->language );
		}

		if ( function_exists( 'get_post_meta' ) ) {
			$metaLang = get_post_meta( $postId, '_ezer_search_lang', true );
			if ( is_string( $metaLang ) && $metaLang !== '' ) {
				return LanguageNormalizer::normalize( $metaLang );
			}
		}

		return $this->getActiveLanguage();
	}

	public function getAvailableLanguages(): array {
		$configured = (array) Options::get( 'languages', [] );
		if ( ! empty( $configured ) ) {
			return array_values( array_unique( array_map(
				static fn( mixed $l ): string => LanguageNormalizer::normalize( (string) $l ),
				$configured
			) ) );
		}

		return [ $this->getActiveLanguage() ];
	}
}
