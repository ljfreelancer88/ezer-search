<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Language;

final class LanguageNormalizer {
	public static function normalize( string $code ): string {
		$clean = strtolower( trim( $code ) );
		if ( $clean === '' ) {
			return 'en';
		}

		// Convert locales like "en_US" or "fr-CA" to primary ISO 639-1 code ("en", "fr")
		// while preserving safe alphanumeric characters.
		$parts = preg_split( '/[-_]/', $clean );
		$base  = $parts[0] ?? $clean;
		$safe  = preg_replace( '/[^a-z0-9]/', '', $base ) ?? 'en';

		return $safe !== '' ? $safe : 'en';
	}
}
