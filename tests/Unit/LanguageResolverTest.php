<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Filters;
use MinimaxWeb\EzerSearch\Language\LanguageNormalizer;
use MinimaxWeb\EzerSearch\Language\LanguageProviderInterface;
use MinimaxWeb\EzerSearch\Language\LanguageResolver;
use PHPUnit\Framework\TestCase;

final class LanguageResolverTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_normalizes_locales_and_language_codes(): void {
		$this->assertSame( 'en', LanguageNormalizer::normalize( 'en_US' ) );
		$this->assertSame( 'fr', LanguageNormalizer::normalize( 'fr-CA' ) );
		$this->assertSame( 'es', LanguageNormalizer::normalize( ' ES ' ) );
		$this->assertSame( 'en', LanguageNormalizer::normalize( '' ) );
	}

	public function test_supports_custom_provider_and_wordpress_filters(): void {
		$customProvider = new class implements LanguageProviderInterface {
			public function isAvailable(): bool {
				return true;
			}

			public function getActiveLanguage(): string {
				return 'es_MX';
			}

			public function getPostLanguage( int $postId, ?object $post = null ): string {
				return $postId === 20 ? 'fr_FR' : 'es_MX';
			}

			public function getAvailableLanguages(): array {
				return [ 'es_MX', 'fr_FR' ];
			}
		};

		$resolver = new LanguageResolver( $customProvider );

		$this->assertSame( 'es', $resolver->getActiveLanguage() );
		$this->assertSame( 'fr', $resolver->getPostLanguage( 20 ) );
		$this->assertSame( [ 'es', 'fr' ], $resolver->getAvailableLanguages() );

		Filters\expectApplied( 'ezer_search_post_language' )->once()->andReturn( 'de' );
		$this->assertSame( 'de', $resolver->getPostLanguage( 10 ) );
	}
}
