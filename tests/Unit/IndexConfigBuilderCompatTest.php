<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Tests\Unit;

use Loupe\Loupe\LoupeFactory;
use Loupe\Loupe\SearchParameters;
use MinimaxWeb\EzerSearch\Engine\IndexConfigBuilder;
use PHPUnit\Framework\TestCase;

final class IndexConfigBuilderCompatTest extends TestCase {
	public function test_builds_configuration_safely_when_apcu_and_psr_cache_v1_conflict_exist(): void {
		$autoloadPath = dirname( __DIR__, 2 ) . '/vendor/autoload.php';
		$tempDir      = sys_get_temp_dir() . '/ezer_compat_idx_' . bin2hex( random_bytes( 4 ) );
		$script       = sprintf(
			<<<'PHP'
namespace Psr\Cache {
	interface CacheItemInterface {}
	interface CacheItemPoolInterface {
		public function getItem($key);
		public function getItems(array $keys = []);
		public function hasItem($key);
		public function clear();
		public function deleteItem($key);
		public function deleteItems(array $keys);
		public function save(CacheItemInterface $item);
		public function saveDeferred(CacheItemInterface $item);
		public function commit();
	}
}
namespace Psr\Log {
	interface LoggerInterface {
		public function emergency($message, array $context = []);
		public function alert($message, array $context = []);
		public function critical($message, array $context = []);
		public function error($message, array $context = []);
		public function warning($message, array $context = []);
		public function notice($message, array $context = []);
		public function info($message, array $context = []);
		public function debug($message, array $context = []);
		public function log($level, $message, array $context = []);
	}
	trait LoggerTrait {
		public function emergency($message, array $context = []) {}
		public function alert($message, array $context = []) {}
		public function critical($message, array $context = []) {}
		public function error($message, array $context = []) {}
		public function warning($message, array $context = []) {}
		public function notice($message, array $context = []) {}
		public function info($message, array $context = []) {}
		public function debug($message, array $context = []) {}
		abstract public function log($level, $message, array $context = []);
	}
}
namespace {
	define('ABSPATH', '/tmp/wp/');
	if (!function_exists('apcu_fetch')) {
		function apcu_fetch($key, &$success = null) { $success = false; return false; }
	}
	if (!function_exists('apcu_store')) {
		function apcu_store($key, $var, $ttl = 0) { return true; }
	}
	require %s;
	$loupe = (new \MinimaxWeb\EzerSearch\Engine\LoupeClientFactory())->getClient(%s);
	$loupe->addDocuments([['id' => 1, 'status' => 'publish', 'post_type' => 'post', 'title' => 'Compatible Cache And Logger Test']]);
	$res = $loupe->search(\Loupe\Loupe\SearchParameters::create()->withQuery('Compatible'));
	echo $res->getTotalHits();
}
PHP,
			var_export( $autoloadPath, true ),
			var_export( $tempDir, true )
		);

		$tmpScript = sys_get_temp_dir() . '/ezer_psr_compat_' . bin2hex( random_bytes( 4 ) ) . '.php';
		file_put_contents( $tmpScript, "<?php\n" . $script );

		try {
			$output   = [];
			$exitCode = 1;
			exec( escapeshellarg( PHP_BINARY ) . ' -d memory_limit=256M ' . escapeshellarg( $tmpScript ) . ' 2>&1', $output, $exitCode );

			$this->assertSame( 0, $exitCode, implode( "\n", $output ) );
			$this->assertSame( '1', trim( implode( '', $output ) ) );
		} finally {
			@unlink( $tmpScript );
			if ( is_dir( $tempDir ) ) {
				$it = new \RecursiveIteratorIterator(
					new \RecursiveDirectoryIterator( $tempDir, \FilesystemIterator::SKIP_DOTS ),
					\RecursiveIteratorIterator::CHILD_FIRST
				);
				foreach ( $it as $item ) {
					$item->isDir() ? @rmdir( $item->getPathname() ) : @unlink( $item->getPathname() );
				}
				@rmdir( $tempDir );
			}
		}
	}

	public function test_build_initializes_all_required_loupe_configuration_fields(): void {
		$config = IndexConfigBuilder::build( [
			'typo_tolerance' => true,
			'languages'      => [ 'en' ],
		] );

		$loupe = ( new LoupeFactory() )->createInMemory( $config );
		$loupe->addDocuments( [ [ 'id' => 7, 'status' => 'publish', 'post_type' => 'post', 'title' => 'Ezer Loupe' ] ] );
		$hits = $loupe->search( SearchParameters::create()->withQuery( 'Ezer' ) );

		$this->assertSame( 1, $hits->getTotalHits() );
		$this->assertNull( $config->getLogger() );
	}
}
