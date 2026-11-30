<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Shared;

final class DependencyCheck {
	public const MIN_PHP_VERSION    = '8.3.0';
	public const MIN_SQLITE_VERSION = '3.35.0';

	public static function passes(): bool {
		return empty( self::getErrors() );
	}

	/**
	 * @return list<string>
	 */
	public static function getErrors(): array {
		$errors = [];

		if ( version_compare( PHP_VERSION, self::MIN_PHP_VERSION, '<' ) ) {
			$errors[] = sprintf(
				'Ezer Search requires PHP %s or higher (running %s).',
				self::MIN_PHP_VERSION,
				PHP_VERSION
			);
		}

		foreach ( [ 'pdo_sqlite', 'intl', 'mbstring' ] as $ext ) {
			if ( ! extension_loaded( $ext ) ) {
				$errors[] = sprintf( 'Ezer Search requires the PHP "%s" extension.', $ext );
			}
		}

		if ( extension_loaded( 'pdo_sqlite' ) && class_exists( \SQLite3::class ) ) {
			$sqliteVersion = \SQLite3::version()['versionString'] ?? '0.0.0';
			if ( version_compare( $sqliteVersion, self::MIN_SQLITE_VERSION, '<' ) ) {
				$errors[] = sprintf(
					'Ezer Search requires SQLite %s or higher (found %s).',
					self::MIN_SQLITE_VERSION,
					$sqliteVersion
				);
			}
		}

		return $errors;
	}

	public static function isWooCommerceActive(): bool {
		return class_exists( 'WooCommerce' ) || function_exists( 'wc_get_product' );
	}
}
