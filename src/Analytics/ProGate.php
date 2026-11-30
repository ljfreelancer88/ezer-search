<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Analytics;

use MinimaxWeb\EzerSearch\License\LicenseCache;
use MinimaxWeb\EzerSearch\Shared\Options;

final class ProGate {
	public static function isEnabled(): bool {
		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'ezer_search_is_pro', null );
			if ( is_bool( $filtered ) ) {
				return $filtered;
			}
		}

		$key = trim( (string) Options::get( 'pro_key', '' ) );
		if ( $key === '' ) {
			return false;
		}

		// Check cached validation first (never blocks a web request).
		$cached = LicenseCache::get( $key );
		if ( $cached !== null ) {
			return (bool) ( $cached['valid'] ?? false );
		}

		// Key is set but not yet validated — optimistically allow until next cron validation.
		return true;
	}
}
