<?php

declare(strict_types=1);

namespace MinimaxWeb\EzerSearch\Indexing;

/**
 * Dedicated WooCommerce product mapper.
 * Reads pre-warmed postmeta / term caches directly when available to avoid N+1 wc_get_product() overhead.
 */
final class WooProductDocumentMapper extends PostDocumentMapper {
	public function supports( string $postType ): bool {
		return $postType === 'product';
	}

	public function map( object $post ): ?array {
		$base = parent::map( $post );
		if ( $base === null ) {
			return null;
		}

		$id = (int) $base['id'];

		$sku           = $this->getMetaString( $id, '_sku' );
		$price         = $this->getMetaFloat( $id, '_price' );
		$regularPrice  = $this->getMetaFloat( $id, '_regular_price' );
		$salePrice     = $this->getMetaFloat( $id, '_sale_price' );
		$stockStatus   = $this->getMetaString( $id, '_stock_status', 'instock' );
		$stockQuantity = (int) $this->getMetaFloat( $id, '_stock', 0.0 );
		$avgRating     = $this->getMetaFloat( $id, '_wc_average_rating', 0.0 );
		$totalSales    = (int) $this->getMetaFloat( $id, 'total_sales', 0.0 );

		$categories = $this->getTermNames( $id, 'product_cat' );
		$tags       = $this->getTermNames( $id, 'product_tag' );
		$visibility = $this->resolveVisibility( $id );

		if ( $visibility === 'hidden' ) {
			return null;
		}

		$onSale = $salePrice > 0.0 && $regularPrice > 0.0 && $salePrice < $regularPrice;

		$base['categories']         = $categories;
		$base['tags']               = $tags;
		$base['taxonomies_text']    = trim( implode( ' ', array_merge( $categories, $tags ) ) );
		$base['sku']                = $sku;
		$base['price']              = $price;
		$base['on_sale']            = $onSale;
		$base['stock_status']       = $stockStatus;
		$base['stock_quantity']     = $stockQuantity;
		$base['average_rating']     = $avgRating;
		$base['total_sales']        = $totalSales;
		$base['catalog_visibility'] = $visibility;

		return $base;
	}

	private function getMetaString( int $postId, string $key, string $default = '' ): string {
		if ( ! function_exists( 'get_post_meta' ) ) {
			return $default;
		}
		$value = get_post_meta( $postId, $key, true );
		return is_scalar( $value ) && (string) $value !== '' ? (string) $value : $default;
	}

	private function getMetaFloat( int $postId, string $key, float $default = 0.0 ): float {
		if ( ! function_exists( 'get_post_meta' ) ) {
			return $default;
		}
		$value = get_post_meta( $postId, $key, true );
		return is_numeric( $value ) ? (float) $value : $default;
	}

	private function resolveVisibility( int $postId ): string {
		$terms = $this->getTermNames( $postId, 'product_visibility' );
		$lower = array_map( 'strtolower', $terms );

		$excludeSearch  = in_array( 'exclude-from-search', $lower, true );
		$excludeCatalog = in_array( 'exclude-from-catalog', $lower, true );

		if ( $excludeSearch && $excludeCatalog ) {
			return 'hidden';
		}
		if ( $excludeSearch ) {
			return 'catalog';
		}
		if ( $excludeCatalog ) {
			return 'search';
		}

		return 'visible';
	}
}
