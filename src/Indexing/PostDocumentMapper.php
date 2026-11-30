<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Indexing;

use MinimaxWeb\EzerSearch\Language\LanguageResolver;

class PostDocumentMapper implements DocumentMapperInterface {
	private LanguageResolver $languageResolver;

	public function __construct( ?LanguageResolver $languageResolver = null ) {
		$this->languageResolver = $languageResolver ?? new LanguageResolver();
	}

	public function supports( string $postType ): bool {
		return $postType !== 'product';
	}

	public function map( object $post ): ?array {
		$id     = (int) ( $post->ID ?? 0 );
		$status = (string) ( $post->post_status ?? '' );

		if ( $id <= 0 || $status !== 'publish' ) {
			return null;
		}

		$postType = (string) ( $post->post_type ?? 'post' );
		$title    = self::cleanText( (string) ( $post->post_title ?? '' ) );
		$excerpt  = self::cleanText( (string) ( $post->post_excerpt ?? '' ) );
		$content  = self::cleanText( (string) ( $post->post_content ?? '' ) );

		$categories = $this->getTermNames( $id, 'category' );
		$tags       = $this->getTermNames( $id, 'post_tag' );
		$taxText    = trim( implode( ' ', array_merge( $categories, $tags ) ) );

		$dateGmt = (string) ( $post->post_date_gmt ?? $post->post_date ?? '' );
		$dateTs  = $dateGmt !== '' ? (int) strtotime( $dateGmt ) : 0;

		return [
			'id'                 => $id,
			'language'           => $this->languageResolver->getPostLanguage( $id, $post ),
			'post_type'          => $postType,
			'status'             => $status,
			'title'              => $title,
			'excerpt'            => $excerpt,
			'content'            => $content,
			'slug'               => (string) ( $post->post_name ?? '' ),
			'author_id'          => (int) ( $post->post_author ?? 0 ),
			'date_ts'            => $dateTs,
			'menu_order'         => (int) ( $post->menu_order ?? 0 ),
			'categories'         => $categories,
			'tags'               => $tags,
			'taxonomies_text'    => $taxText,
			'sku'                => '',
			'price'              => 0.0,
			'on_sale'            => false,
			'stock_status'       => '',
			'stock_quantity'     => 0,
			'average_rating'     => 0.0,
			'total_sales'        => 0,
			'catalog_visibility' => 'visible',
		];
	}

	public static function cleanText( string $raw ): string {
		if ( $raw === '' ) {
			return '';
		}

		// Strip Gutenberg block comments and shortcodes before stripping HTML tags.
		$text = preg_replace( '/<!--\s*\/?wp:.*?-->/s', ' ', $raw ) ?? $raw;
		if ( function_exists( 'strip_shortcodes' ) ) {
			$text = strip_shortcodes( $text );
		} else {
			$text = preg_replace( '/\[[^\]]+\]/', ' ', $text ) ?? $text;
		}
		$text = strip_tags( $text );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = preg_replace( '/\s+/u', ' ', $text ) ?? $text;

		return trim( $text );
	}

	/**
	 * @return list<string>
	 */
	protected function getTermNames( int $postId, string $taxonomy ): array {
		if ( ! function_exists( 'get_the_terms' ) ) {
			return [];
		}

		$terms = get_the_terms( $postId, $taxonomy );
		if ( ! is_array( $terms ) ) {
			return [];
		}

		$names = [];
		foreach ( $terms as $term ) {
			if ( is_object( $term ) && isset( $term->name ) ) {
				$names[] = (string) $term->name;
			}
		}

		return array_values( array_unique( $names ) );
	}
}
