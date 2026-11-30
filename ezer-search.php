<?php
/**
 * Plugin Name:       Ezer Search
 * Plugin URI:        https://minimaxweb.ca/ezer-search
 * Description:       High-performance, WooCommerce-ready WordPress search powered by Loupe (SQLite full-text search engine).
 * Version:           1.0.0
 * Requires at least: 6.5
 * Requires PHP:      8.3
 * Author:            Jake Pucan
 * Author URI:        https://minimaxweb.ca
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       ezer-search
 * Domain Path:       /languages
 */

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'EZER_SEARCH_VERSION', '1.0.0' );
define( 'EZER_SEARCH_FILE', __FILE__ );
define( 'EZER_SEARCH_DIR', plugin_dir_path( __FILE__ ) );
define( 'EZER_SEARCH_URL', plugin_dir_url( __FILE__ ) );
define( 'EZER_SEARCH_SLUG', 'ezer-search' );

if ( file_exists( EZER_SEARCH_DIR . 'vendor/autoload.php' ) ) {
	require_once EZER_SEARCH_DIR . 'vendor/autoload.php';
} else {
	spl_autoload_register( static function ( string $class ): void {
		$prefix = 'MinimaxWeb\\EzerSearch\\';
		if ( ! str_starts_with( $class, $prefix ) ) {
			return;
		}
		$relative = str_replace( '\\', DIRECTORY_SEPARATOR, substr( $class, strlen( $prefix ) ) );
		$file     = EZER_SEARCH_DIR . 'src/' . $relative . '.php';
		if ( file_exists( $file ) ) {
			require $file;
		}
	} );
}

add_action( 'plugins_loaded', static function (): void {
	if ( ! Shared\DependencyCheck::passes() ) {
		return;
	}
	Shared\Plugin::boot();
}, 10 );

register_activation_hook( __FILE__, static function (): void {
	Shared\Plugin::activate();
} );

register_deactivation_hook( __FILE__, static function (): void {
	Shared\Plugin::deactivate();
} );
