<?php
/**
 * Fired when the plugin is uninstalled.
 */

declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'ezer_search_sync_queue' );
delete_option( 'ezer_search_index_meta' );
delete_transient( 'ezer_search_circuit_breaker' );

// Remove local index directory under uploads/ezer-search if present.
$upload_dir = wp_upload_dir();
if ( ! empty( $upload_dir['basedir'] ) ) {
	$base = rtrim( $upload_dir['basedir'], '/\\' ) . '/ezer-search';
	if ( is_dir( $base ) ) {
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $item ) {
			if ( $item->isDir() ) {
				@rmdir( $item->getPathname() );
			} else {
				@unlink( $item->getPathname() );
			}
		}
		@rmdir( $base );
	}
}
