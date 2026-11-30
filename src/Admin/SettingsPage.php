<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Admin;

use MinimaxWeb\EzerSearch\Analytics\AnalyticsStore;
use MinimaxWeb\EzerSearch\Analytics\ProGate;
use MinimaxWeb\EzerSearch\Engine\CircuitBreaker;
use MinimaxWeb\EzerSearch\Engine\LoupeClientFactory;
use MinimaxWeb\EzerSearch\Indexing\AtomicReindexManager;
use MinimaxWeb\EzerSearch\Indexing\IncrementalSyncQueue;
use MinimaxWeb\EzerSearch\License\LicenseManager;
use MinimaxWeb\EzerSearch\Shared\DependencyCheck;
use MinimaxWeb\EzerSearch\Shared\EnvLoader;
use MinimaxWeb\EzerSearch\Shared\Options;

final class SettingsPage {
	public const PAGE_SLUG = 'ezer-search';

	public function registerHooks(): void {
		if ( ! function_exists( 'add_action' ) ) {
			return;
		}

		add_action( 'admin_menu', [ $this, 'addMenuPage' ] );
		add_action( 'admin_post_ezer_search_reindex', [ $this, 'handleManualReindex' ] );
		add_action( 'admin_post_ezer_search_check_license', [ $this, 'handleCheckLicense' ] );
	}

	public function addMenuPage(): void {
		if ( function_exists( 'add_options_page' ) ) {
			add_options_page(
				'Ezer Search',
				'Ezer Search',
				'manage_options',
				self::PAGE_SLUG,
				[ $this, 'renderPage' ]
			);
		}
	}

	public function handleManualReindex(): void {
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Unauthorized.' );
		}
		check_admin_referer( 'ezer_search_reindex' );

		( new AtomicReindexManager() )->reindexAllLanguages();

		wp_safe_redirect( admin_url( 'options-general.php?page=' . self::PAGE_SLUG . '&reindexed=1' ) );
		exit;
	}

	public function handleCheckLicense(): void {
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Unauthorized.' );
		}
		check_admin_referer( 'ezer_search_check_license' );

		( new LicenseManager() )->revalidate();

		wp_safe_redirect( admin_url( 'options-general.php?page=' . self::PAGE_SLUG . '&license_checked=1' ) );
		exit;
	}

	public function renderPage(): void {
		$settings    = Options::all();
		$queue       = ( new IncrementalSyncQueue() )->getQueue();
		$circuitOpen = ( new CircuitBreaker() )->isOpen();
		$envPath     = EnvLoader::discoverPath() ?? 'Not found (using defaults / environment)';
		$docCount    = 0;

		try {
			$docCount = ( new LoupeClientFactory() )->getClient()->countDocuments();
		} catch ( \Throwable ) {
			$docCount = 0;
		}
		?>
		<div class="wrap">
			<h1>Ezer Search</h1>
			<p>
				<strong>Indexed Documents:</strong> <?php echo esc_html( (string) $docCount ); ?> |
				<strong>Queued Syncs:</strong> <?php echo esc_html( (string) ( count( $queue['upsert'] ) + count( $queue['delete'] ) ) ); ?> |
				<strong>Circuit Breaker:</strong> <?php echo $circuitOpen ? 'OPEN (Fallback Active)' : 'Closed (Healthy)'; ?> |
				<strong>WooCommerce:</strong> <?php echo DependencyCheck::isWooCommerceActive() ? 'Detected' : 'Inactive'; ?>
			</p>
			<p>
				<strong>Configuration Source (.env):</strong> <code><?php echo esc_html( $envPath ); ?></code>
			</p>

			<hr />
			<h2>Pro License</h2>
			<?php
			$license = ( new LicenseManager() )->status();
			$statusColor = $license['valid'] ? 'green' : ( $license['status'] === 'unreachable' ? 'orange' : 'red' );
			?>
			<p>
				<strong>Status:</strong>
				<span style="color: <?php echo esc_attr( $statusColor ); ?>; font-weight: bold;">
					<?php echo esc_html( strtoupper( $license['status'] ) ); ?>
				</span>
				&mdash; <?php echo esc_html( $license['message'] ); ?>
				<?php if ( $license['expires_at'] !== null ) : ?>
					| <strong>Expires:</strong> <?php echo esc_html( gmdate( 'Y-m-d', $license['expires_at'] ) ); ?>
				<?php endif; ?>
				<?php if ( $license['activations_left'] !== null ) : ?>
					| <strong>Activations Left:</strong> <?php echo esc_html( (string) $license['activations_left'] ); ?>
				<?php endif; ?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="ezer_search_check_license" />
				<?php wp_nonce_field( 'ezer_search_check_license' ); ?>
				<?php submit_button( 'Re-check License Now', 'small' ); ?>
			</form>

			<h2>Active Environment Configuration</h2>
			<table class="widefat striped" style="max-width: 700px;">
				<tbody>
					<?php foreach ( $settings as $key => $value ) : ?>
						<tr>
							<th><code><?php echo esc_html( $key ); ?></code></th>
							<td>
								<code>
									<?php
									if ( is_bool( $value ) ) {
										echo $value ? 'true' : 'false';
									} elseif ( is_array( $value ) ) {
										echo esc_html( implode( ', ', $value ) );
									} else {
										echo esc_html( (string) $value );
									}
									?>
								</code>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top: 16px;">
				<input type="hidden" name="action" value="ezer_search_reindex" />
				<?php wp_nonce_field( 'ezer_search_reindex' ); ?>
				<?php submit_button( 'Run Atomic Full Reindex', 'secondary' ); ?>
			</form>

			<hr />
			<h2>Search &amp; Index Analytics (Premium)</h2>
			<?php if ( ! ProGate::isEnabled() ) : ?>
				<p><em>Premium analytics is inactive. Set <code>EZER_SEARCH_PRO_KEY</code> in <code>.env</code> to track zero-result queries, top search demand, and index coverage.</em></p>
			<?php else : ?>
				<?php
				$store   = new AnalyticsStore();
				$summary = $store->getSummary( 30 );
				$zeros   = $store->getZeroResultQueries( 30, 10 );
				$tops    = $store->getTopQueries( 30, 10 );
				?>
				<p>
					<strong>30-Day Searches:</strong> <?php echo esc_html( (string) $summary['total_searches'] ); ?> |
					<strong>Zero-Result Rate:</strong> <?php echo esc_html( (string) $summary['zero_result_rate'] ); ?>% |
					<strong>Avg Latency:</strong> <?php echo esc_html( (string) $summary['avg_processing_ms'] ); ?> ms |
					<strong>Unique Queries:</strong> <?php echo esc_html( (string) $summary['unique_queries'] ); ?>
				</p>
				<h3>Top Zero-Result Queries (Missed Demand)</h3>
				<ul>
					<?php foreach ( $zeros as $row ) : ?>
						<li><code><?php echo esc_html( $row['query'] ); ?></code> — <?php echo esc_html( (string) $row['searches'] ); ?> searches</li>
					<?php endforeach; ?>
				</ul>
				<h3>Top Search Queries</h3>
				<ul>
					<?php foreach ( $tops as $row ) : ?>
						<li><code><?php echo esc_html( $row['query'] ); ?></code> — <?php echo esc_html( (string) $row['searches'] ); ?> searches (avg <?php echo esc_html( (string) $row['avg_hits'] ); ?> hits)</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</div>
		<?php
	}
}
