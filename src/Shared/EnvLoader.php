<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Shared;

/**
 * Lightweight, zero-dependency .env file parser.
 */
final class EnvLoader {
	/** @var array<string, string> */
	private static array $cache = [];
	private static ?string $loadedPath = null;

	/**
	 * @return array<string, string>
	 */
	public static function load( ?string $envPath = null ): array {
		$path = $envPath ?? self::discoverPath();
		if ( $path === null || ! is_file( $path ) || ! is_readable( $path ) ) {
			return [];
		}

		if ( self::$loadedPath === $path ) {
			return self::$cache;
		}

		$lines = file( $path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
		if ( ! is_array( $lines ) ) {
			return [];
		}

		$parsed = [];
		foreach ( $lines as $line ) {
			$trimmed = trim( $line );
			if ( $trimmed === '' || str_starts_with( $trimmed, '#' ) ) {
				continue;
			}

			if ( str_starts_with( $trimmed, 'export ' ) ) {
				$trimmed = trim( substr( $trimmed, 7 ) );
			}

			$eqPos = strpos( $trimmed, '=' );
			if ( $eqPos === false ) {
				continue;
			}

			$key   = trim( substr( $trimmed, 0, $eqPos ) );
			$value = trim( substr( $trimmed, $eqPos + 1 ) );

			if ( $key === '' ) {
				continue;
			}

			$value          = self::unquote( $value );
			$parsed[ $key ] = $value;
		}

		self::$loadedPath = $path;
		self::$cache      = $parsed;

		return $parsed;
	}

	public static function get( string $key, ?string $envPath = null ): ?string {
		$envVal = $_ENV[ $key ] ?? $_SERVER[ $key ] ?? getenv( $key );
		if ( is_string( $envVal ) && $envVal !== '' ) {
			return $envVal;
		}
		if ( is_string( $envVal ) && $envVal === 'false' ) {
			return 'false';
		}

		$fileVars = self::load( $envPath );
		return $fileVars[ $key ] ?? null;
	}

	public static function reset(): void {
		self::$cache      = [];
		self::$loadedPath = null;
	}

	public static function discoverPath(): ?string {
		$explicit = $_ENV['EZER_SEARCH_ENV_PATH'] ?? getenv( 'EZER_SEARCH_ENV_PATH' );
		if ( is_string( $explicit ) && $explicit !== '' && is_file( $explicit ) ) {
			return $explicit;
		}

		if ( defined( 'EZER_SEARCH_ENV_PATH' ) && is_string( EZER_SEARCH_ENV_PATH ) && is_file( EZER_SEARCH_ENV_PATH ) ) {
			return EZER_SEARCH_ENV_PATH;
		}

		$candidates = [];
		if ( defined( 'ABSPATH' ) ) {
			$candidates[] = rtrim( (string) ABSPATH, '/\\' ) . '/.env';
		}
		if ( defined( 'EZER_SEARCH_DIR' ) ) {
			$candidates[] = rtrim( (string) EZER_SEARCH_DIR, '/\\' ) . '/.env';
		}
		$candidates[] = dirname( __DIR__, 2 ) . '/.env';

		foreach ( $candidates as $candidate ) {
			if ( is_file( $candidate ) ) {
				return $candidate;
			}
		}

		return null;
	}

	private static function unquote( string $value ): string {
		$len = strlen( $value );
		if ( $len >= 2 ) {
			$first = $value[0];
			$last  = $value[ $len - 1 ];
			if ( ( $first === '"' && $last === '"' ) || ( $first === "'" && $last === "'" ) ) {
				return substr( $value, 1, -1 );
			}
		}

		// Strip inline comments for unquoted values.
		$hashPos = strpos( $value, ' #' );
		if ( $hashPos !== false ) {
			$value = trim( substr( $value, 0, $hashPos ) );
		}

		return $value;
	}
}
