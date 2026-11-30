<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Tests\Unit;

use MinimaxWeb\EzerSearch\Query\SearchService;
use MinimaxWeb\EzerSearch\Shared\EnvLoader;
use MinimaxWeb\EzerSearch\Shared\Options;
use PHPUnit\Framework\TestCase;

final class EnvOptionsTest extends TestCase {
	private string $envFile;

	protected function setUp(): void {
		parent::setUp();
		EnvLoader::reset();
		Options::clearRuntimeOverrides();
		$this->envFile = sys_get_temp_dir() . '/ezer_search_env_' . bin2hex( random_bytes( 4 ) );
	}

	protected function tearDown(): void {
		EnvLoader::reset();
		Options::clearRuntimeOverrides();
		if ( is_file( $this->envFile ) ) {
			@unlink( $this->envFile );
		}
		parent::tearDown();
	}

	public function test_multilingual_is_disabled_by_default_and_reads_env_file(): void {
		$defaults = Options::defaults();
		$this->assertFalse( $defaults['multilingual'] );

		file_put_contents(
			$this->envFile,
			<<<'ENV'
# Ezer Search test config
EZER_SEARCH_ENABLED=true
EZER_SEARCH_MULTILINGUAL=true
EZER_SEARCH_POST_TYPES="product,post"
EZER_SEARCH_BATCH_SIZE=500
EZER_SEARCH_LANGUAGES=en,es,fr
ENV
		);

		$loaded = Options::all( $this->envFile );
		$this->assertTrue( $loaded['enabled'] );
		$this->assertTrue( $loaded['multilingual'] );
		$this->assertSame( [ 'product', 'post' ], $loaded['post_types'] );
		$this->assertSame( 500, $loaded['batch_size'] );
		$this->assertSame( [ 'en', 'es', 'fr' ], $loaded['languages'] );
	}

	public function test_search_filter_omits_language_when_disabled(): void {
		$service = new SearchService();
		$filter  = $service->buildFilter( [ 'post_types' => [ 'product' ] ] );

		$this->assertSame( "status = 'publish' AND (post_type = 'product')", $filter );
		$this->assertStringNotContainsString( 'language =', $filter );
	}
}
