<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Engine;

use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Loupe\Loupe\Configuration;
use Loupe\Loupe\Internal\ConnectionPool;
use Loupe\Loupe\Internal\Engine;
use Loupe\Loupe\Loupe;
use Loupe\Loupe\LoupeFactory;
use MinimaxWeb\EzerSearch\Language\LanguageNormalizer;
use MinimaxWeb\EzerSearch\Shared\Options;
use Psr\Log\LoggerInterface;

/**
 * Request-scoped singleton factory for Loupe clients.
 * Prevents repeated SQLite schema/connection initialization within the same request.
 */
final class LoupeClientFactory {
	/** @var array<string, Loupe> */
	private static array $clients = [];

	private LoupeFactory $factory;
	private bool $customFactoryProvided;

	public function __construct( ?LoupeFactory $factory = null ) {
		$this->customFactoryProvided = $factory !== null;
		$this->factory               = $factory ?? new LoupeFactory();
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
		$client = ( $this->customFactoryProvided || self::isPsrLogV3Compatible() )
			? $this->factory->create( $dir, $config )
			: $this->createCompatibleLoupe( $dir, $config );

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

	private static function isPsrLogV3Compatible(): bool {
		if ( ! interface_exists( LoggerInterface::class ) ) {
			return false;
		}

		try {
			$method = new \ReflectionMethod( LoggerInterface::class, 'log' );
			$params = $method->getParameters();

			return isset( $params[1] ) && $params[1]->hasType() && $method->hasReturnType();
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * Mirrors LoupeFactory::create() without instantiating PrefixDecoratedLogger or
	 * psr/log v3 NullLogger, preventing fatal declaration errors when another plugin
	 * has already loaded psr/log 1.x.
	 */
	private function createCompatibleLoupe( string $dataDir, Configuration $configuration ): Loupe {
		$resolvedDir = (string) realpath( $dataDir );
		$dsnParser   = new DsnParser();
		$dbalConfig  = new DbalConfiguration();

		$loupeConnection = DriverManager::getConnection(
			$dsnParser->parse( 'pdo-sqlite://notused:inthis@case/' . $resolvedDir . '/loupe.db' ),
			$dbalConfig
		);
		$ticketsConnection = DriverManager::getConnection(
			$dsnParser->parse( 'pdo-sqlite://notused:inthis@case/' . $resolvedDir . '/tickets.db' ),
			$dbalConfig
		);

		$connectionPool = new ConnectionPool( $loupeConnection, $ticketsConnection );
		$logger         = $configuration->getLogger() ?? new CompatibleNullLogger();
		$engine         = new Engine( $connectionPool, $configuration, $logger, $resolvedDir );

		foreach ( [ $loupeConnection, $ticketsConnection ] as $conn ) {
			foreach ( [
				'PRAGMA page_size = 8192',
				'PRAGMA journal_mode=WAL',
				'PRAGMA auto_vacuum = incremental',
				'PRAGMA cache_size = -' . LoupeFactory::SQLITE_SEARCH_CACHE_SIZE,
				'PRAGMA mmap_size = 33554432',
				'PRAGMA temp_store = MEMORY',
				'PRAGMA busy_timeout = ' . LoupeFactory::SQLITE_BUSY_TIMEOUT,
				'PRAGMA synchronous = OFF',
			] as $pragma ) {
				try {
					$conn->executeStatement( $pragma );
				} catch ( \Throwable ) {
					// Ignore unsupported pragmas on older SQLite builds.
				}
			}
		}

		return new Loupe( $engine );
	}
}
