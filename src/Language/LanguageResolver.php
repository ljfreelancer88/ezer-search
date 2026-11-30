<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Language;

/**
 * Resolves the active LanguageProviderInterface (WPML, Polylang, custom filter, or WP locale fallback).
 */
final class LanguageResolver {
	private ?LanguageProviderInterface $provider;

	public function __construct( ?LanguageProviderInterface $provider = null ) {
		$this->provider = $provider;
	}

	public function getProvider(): LanguageProviderInterface {
		if ( $this->provider !== null ) {
			return $this->provider;
		}

		$candidates = [
			new WpmlLanguageProvider(),
			new PolylangLanguageProvider(),
			new WordPressLocaleProvider(),
		];

		$resolved = $candidates[2];
		foreach ( $candidates as $candidate ) {
			if ( $candidate->isAvailable() ) {
				$resolved = $candidate;
				break;
			}
		}

		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'ezer_search_language_provider', $resolved );
			if ( $filtered instanceof LanguageProviderInterface ) {
				$resolved = $filtered;
			}
		}

		return $resolved;
	}

	public function getActiveLanguage(): string {
		$lang = $this->getProvider()->getActiveLanguage();

		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'ezer_search_current_language', $lang );
			if ( is_string( $filtered ) && $filtered !== '' ) {
				$lang = $filtered;
			}
		}

		return LanguageNormalizer::normalize( $lang );
	}

	public function getPostLanguage( int $postId, ?object $post = null ): string {
		$lang = $this->getProvider()->getPostLanguage( $postId, $post );

		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'ezer_search_post_language', $lang, $postId, $post );
			if ( is_string( $filtered ) && $filtered !== '' ) {
				$lang = $filtered;
			}
		}

		return LanguageNormalizer::normalize( $lang );
	}

	/**
	 * @return list<string>
	 */
	public function getAvailableLanguages(): array {
		$langs = $this->getProvider()->getAvailableLanguages();

		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'ezer_search_available_languages', $langs );
			if ( is_array( $filtered ) && ! empty( $filtered ) ) {
				$langs = $filtered;
			}
		}

		return array_values( array_unique( array_map(
			static fn( mixed $l ): string => LanguageNormalizer::normalize( (string) $l ),
			$langs
		) ) );
	}
}
