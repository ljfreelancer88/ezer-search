<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Indexing;

interface DocumentMapperInterface {
	public function supports( string $postType ): bool;

	/**
	 * Maps a WordPress post object to a Loupe document array, or null if it should not be indexed.
	 *
	 * @return array<string, mixed>|null
	 */
	public function map( object $post ): ?array;
}
