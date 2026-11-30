<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Engine;

use Loupe\Loupe\Configuration;
use Loupe\Loupe\Loupe;
use Loupe\Loupe\LoupeFactory;
use MinimaxWeb\EzerSearch\Language\LanguageNormalizer;
use MinimaxWeb\EzerSearch\Shared\Options;

/**
 * Request-scoped singleton factory for Loupe clients.
 * Prevents repeated SQLite schema/connection initialization within the same request.
 */
final class LoupeClientFactory {
	/** @var array<string, Loupe> */
	private static array $clients = [];

	private LoupeFactory $factory;

	public function __construct( ?LoupeFactory $factory = null ) {
		$this->factory = $factory ?? new LoupeFactory();
	}

	public function getClient( ?string $directory = null, ?Configuration $configuration = null ): Loupe {
		$dir = $directory ?? self::defaultIndexDirectory();
		$dir = rtrim( $dir, '/\\' );

		if ( isset( self::$clients[ $dir ] ) ) {
			return self::$clients[ $dir ];
		}

		if ( ! is_dir( $dir ) && ! mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) {
			throw new \RuntimeException( sprintf( 'Unable to create Ezer Search index directory: %s', $dir ) );
		}

		$config = $configuration ?? IndexConfigBuilder::build();
		$client = $this->factory->create( $dir, $config );

		self::$clients[ $dir ] = $client;

		return $client;
	}

	public function getClientForLanguage( string $language, ?string $baseDir = null ): Loupe {
		$lang = LanguageNormalizer::normalize( $language );
		return $this->getClient(
			self::indexDirectoryForLanguage( $lang, $baseDir ),
			IndexConfigBuilder::buildForLanguage( $lang )
		);
	}

	public static function indexDirectoryForLanguage( string $language, ?string $baseDir = null ): string {
		$base = rtrim( $baseDir ?? self::defaultIndexDirectory(), '/\\' );
		$lang = LanguageNormalizer::normalize( $language );
		return $base . '/' . $lang;
	}

	public static function reset( ?string $directory = null ): void {
		if ( $directory === null ) {
			self::$clients = [];
			return;
		}

		$dir = rtrim( $directory, '/\\' );
		unset( self::$clients[ $dir ] );
	}

	public static function defaultIndexDirectory(): string {
		$configured = (string) Options::get( 'index_dir', '' );
		if ( $configured !== '' ) {
			return rtrim( $configured, '/\\' );
		}

		if ( function_exists( 'wp_upload_dir' ) ) {
			$upload = wp_upload_dir();
			if ( ! empty( $upload['basedir'] ) ) {
				return rtrim( (string) $upload['basedir'], '/\\' ) . '/ezer-search/index';
			}
		}

		return sys_get_temp_dir() . '/ezer-search/index';
	}
}
