<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Language;

final class WpmlLanguageProvider implements LanguageProviderInterface {
	public function isAvailable(): bool {
		return defined( 'ICL_SITEPRESS_VERSION' )
			|| ( function_exists( 'has_filter' ) && has_filter( 'wpml_current_language' ) );
	}

	public function getActiveLanguage(): string {
		if ( function_exists( 'apply_filters' ) ) {
			$lang = apply_filters( 'wpml_current_language', null );
			if ( is_string( $lang ) && $lang !== '' && $lang !== 'all' ) {
				return LanguageNormalizer::normalize( $lang );
			}
		}

		if ( defined( 'ICL_LANGUAGE_CODE' ) && is_string( ICL_LANGUAGE_CODE ) && ICL_LANGUAGE_CODE !== '' ) {
			return LanguageNormalizer::normalize( ICL_LANGUAGE_CODE );
		}

		return 'en';
	}

	public function getPostLanguage( int $postId, ?object $post = null ): string {
		if ( function_exists( 'apply_filters' ) ) {
			$details = apply_filters( 'wpml_post_language_details', null, $postId );
			if ( is_array( $details ) && ! empty( $details['language_code'] ) ) {
				return LanguageNormalizer::normalize( (string) $details['language_code'] );
			}
		}

		return $this->getActiveLanguage();
	}

	public function getAvailableLanguages(): array {
		if ( function_exists( 'apply_filters' ) ) {
			$langs = apply_filters( 'wpml_active_languages', null, [ 'skip_missing' => 0 ] );
			if ( is_array( $langs ) && ! empty( $langs ) ) {
				$codes = [];
				foreach ( $langs as $code => $info ) {
					$raw = is_array( $info ) && isset( $info['code'] ) ? (string) $info['code'] : (string) $code;
					if ( $raw !== '' ) {
						$codes[] = LanguageNormalizer::normalize( $raw );
					}
				}
				if ( ! empty( $codes ) ) {
					return array_values( array_unique( $codes ) );
				}
			}
		}

		return [ $this->getActiveLanguage() ];
	}
}
