<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Language;

/**
 * Provider-agnostic contract for resolving document and request languages.
 * Implementations can back onto WPML, Polylang, WordPress locales, or custom tables/meta.
 */
interface LanguageProviderInterface {
	public function isAvailable(): bool;

	public function getActiveLanguage(): string;

	public function getPostLanguage( int $postId, ?object $post = null ): string;

	/**
	 * @return list<string>
	 */
	public function getAvailableLanguages(): array;
}
