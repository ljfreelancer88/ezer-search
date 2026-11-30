<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\License;

use MinimaxWeb\EzerSearch\Shared\Options;

/**
 * Top-level license manager: validate, activate, deactivate, and cache.
 */
final class LicenseManager {
	public const VERIFY_CRON_HOOK = 'ezer_search_verify_license';

	private LicenseClient $client;

	public function __construct( ?LicenseClient $client = null ) {
		$this->client = $client ?? new LicenseClient();
	}

	public function registerHooks(): void {
		if ( ! function_exists( 'add_action' ) ) {
			return;
		}

		add_action( self::VERIFY_CRON_HOOK, [ $this, 'revalidate' ] );

		if ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_event' ) ) {
			if ( $this->hasKey() && ! wp_next_scheduled( self::VERIFY_CRON_HOOK ) ) {
				wp_schedule_event( time() + 3600, 'twicedaily', self::VERIFY_CRON_HOOK );
			}
		}
	}

	public function hasKey(): bool {
		return trim( (string) Options::get( 'pro_key', '' ) ) !== '';
	}

	/**
	 * @return array{valid: bool, status: string, expires_at: int|null, activations_left: int|null, message: string}
	 */
	public function status(): array {
		$key = trim( (string) Options::get( 'pro_key', '' ) );
		if ( $key === '' ) {
			return [
				'valid'            => false,
				'status'           => 'no_key',
				'expires_at'       => null,
				'activations_left' => null,
				'message'          => 'No EZER_SEARCH_PRO_KEY set.',
			];
		}

		$cached = LicenseCache::get( $key );
		if ( $cached !== null ) {
			return $cached;
		}

		return $this->revalidate();
	}

	/**
	 * @return array{valid: bool, status: string, expires_at: int|null, activations_left: int|null, message: string}
	 */
	public function revalidate(): array {
		$key    = trim( (string) Options::get( 'pro_key', '' ) );
		$domain = $this->currentDomain();

		if ( $key === '' ) {
			return [
				'valid'            => false,
				'status'           => 'no_key',
				'expires_at'       => null,
				'activations_left' => null,
				'message'          => 'No EZER_SEARCH_PRO_KEY set.',
			];
		}

		$result = $this->client->validate( $key, $domain );

		// Cache even failures so we don't hammer the server.
		LicenseCache::set( $key, $result );

		return $result;
	}

	/**
	 * @return array{valid: bool, status: string, expires_at: int|null, activations_left: int|null, message: string}
	 */
	public function activate( string $key ): array {
		$domain = $this->currentDomain();
		$result = $this->client->activate( $key, $domain );
		LicenseCache::set( $key, $result );
		return $result;
	}

	/**
	 * @return array{valid: bool, status: string, message: string}
	 */
	public function deactivate(): array {
		$key    = trim( (string) Options::get( 'pro_key', '' ) );
		$domain = $this->currentDomain();

		if ( $key === '' ) {
			return [ 'valid' => false, 'status' => 'no_key', 'message' => 'No key to deactivate.' ];
		}

		$result = $this->client->deactivate( $key, $domain );
		LicenseCache::clear();
		return $result;
	}

	private function currentDomain(): string {
		if ( function_exists( 'home_url' ) ) {
			$parsed = parse_url( home_url() );
			return (string) ( $parsed['host'] ?? '' );
		}

		return (string) ( $_SERVER['HTTP_HOST'] ?? gethostname() ?? 'localhost' );
	}
}
