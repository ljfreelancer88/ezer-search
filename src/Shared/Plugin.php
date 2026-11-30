<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Shared;

use MinimaxWeb\EzerSearch\Admin\SettingsPage;
use MinimaxWeb\EzerSearch\Analytics\AnalyticsTracker;
use MinimaxWeb\EzerSearch\Cli\CliCommand;
use MinimaxWeb\EzerSearch\Indexing\IncrementalSyncQueue;
use MinimaxWeb\EzerSearch\License\LicenseManager;
use MinimaxWeb\EzerSearch\Query\WpQueryInterceptor;
use MinimaxWeb\EzerSearch\Rest\AnalyticsRestController;
use MinimaxWeb\EzerSearch\Rest\SearchRestController;

final class Plugin {
	public static function boot(): void {
		( new LicenseManager() )->registerHooks();
		( new IncrementalSyncQueue() )->registerHooks();
		( new WpQueryInterceptor() )->registerHooks();
		( new SearchRestController() )->registerHooks();
		( new AnalyticsTracker() )->registerHooks();
		( new AnalyticsRestController() )->registerHooks();

		if ( function_exists( 'is_admin' ) && is_admin() ) {
			( new SettingsPage() )->registerHooks();
		}

		CliCommand::register();
	}

	public static function activate(): void {
		// Configuration is loaded from .env / environment variables (no DB settings option).
	}

	public static function deactivate(): void {
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( IncrementalSyncQueue::CRON_HOOK );
			wp_clear_scheduled_hook( AnalyticsTracker::PRUNE_CRON_HOOK );
			wp_clear_scheduled_hook( LicenseManager::VERIFY_CRON_HOOK );
		}
	}
}
