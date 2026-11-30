<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\License;

use MinimaxWeb\EzerSearch\Shared\Options;

/**
 * Transient-backed license cache so validation never blocks a search request.
 */
final class LicenseCache {
	private const TRANSIENT_KEY = 'ezer_search_license';
	private const FILE_FALLBACK = 'ezer_search_license_cache';

	/** @var array<string, mixed>|null */
	private static ?array $memoryCache = null;

	/**
	 * @return array{valid: bool, status: string, expires_at: int|null, activations_left: int|null}|null
	 */
	public static function get( string $key ): ?array {
		if ( self::$memoryCache !== null && ( self::$memoryCache['_key'] ?? '' ) === $key ) {
			return self::$memoryCache;
		}

		if ( function_exists( 'get_transient' ) ) {
			$stored = get_transient( self::TRANSIENT_KEY );
			if ( is_array( $stored ) && ( $stored['_key'] ?? '' ) === $key ) {
				self::$memoryCache = $stored;
				return $stored;
			}
		}

		// File fallback for setups without persistent object cache.
		$file = self::filePath();
		if ( $file !== null && is_file( $file ) ) {
			$raw = @json_decode( (string) file_get_contents( $file ), true );
			if ( is_array( $raw )
				&& ( $raw['_key'] ?? '' ) === $key
				&& isset( $raw['_cached_at'] )
				&& ( time() - (int) $raw['_cached_at'] ) < self::cacheTtl()
			) {
				self::$memoryCache = $raw;
				return $raw;
			}
		}

		return null;
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public static function set( string $key, array $data ): void {
		$payload = array_merge( $data, [
			'_key'       => $key,
			'_cached_at' => time(),
		] );

		self::$memoryCache = $payload;
		$ttl               = self::cacheTtl();

		if ( function_exists( 'set_transient' ) ) {
			set_transient( self::TRANSIENT_KEY, $payload, $ttl );
		}

		$file = self::filePath();
		if ( $file !== null ) {
			@file_put_contents( $file, json_encode( $payload, JSON_UNESCAPED_UNICODE ) );
		}
	}

	public static function clear(): void {
		self::$memoryCache = null;
		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( self::TRANSIENT_KEY );
		}
		$file = self::filePath();
		if ( $file !== null && is_file( $file ) ) {
			@unlink( $file );
		}
	}

	private static function cacheTtl(): int {
		return 43200; // 12 hours.
	}

	private static function filePath(): ?string {
		if ( function_exists( 'wp_upload_dir' ) ) {
			$upload = wp_upload_dir();
			if ( ! empty( $upload['basedir'] ) ) {
				return rtrim( (string) $upload['basedir'], '/\\' ) . '/ezer-search/' . self::FILE_FALLBACK . '.json';
			}
		}

		$indexDir = \MinimaxWeb\EzerSearch\Engine\LoupeClientFactory::defaultIndexDirectory();
		return dirname( rtrim( $indexDir, '/\\' ) ) . '/' . self::FILE_FALLBACK . '.json';
	}
}
