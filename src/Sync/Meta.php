<?php

namespace UPGeoSEO\Square\Sync;

defined( 'ABSPATH' ) || exit;

final class Meta {

	const MATCH = '_upgeoseo_sq_match';

	const VARIATION = '_upgeoseo_sq_variation_id';

	const PENDING = '_upgeoseo_sq_pending';

	const COUNTED_AT = '_upgeoseo_sq_counted_at';

	const WRITE_FAILED = '_upgeoseo_sq_write_failed';

	const SOLD = '_upgeoseo_sq_sold';

	const MATCHED   = 'matched';
	const CONFLICT  = 'conflict';
	const UNTRACKED = 'untracked';
	const UNMATCHED = 'unmatched';

	/**
	 * @return string[]
	 */
	public static function outcomes(): array {
		return array( self::MATCHED, self::CONFLICT, self::UNTRACKED, self::UNMATCHED );
	}

	public static function variation_id( \WC_Product $product ): string {
		if ( self::MATCHED !== $product->get_meta( self::MATCH ) ) {
			return '';
		}
		$id = $product->get_meta( self::VARIATION );
		return is_string( $id ) ? $id : '';
	}

	public static function pending( \WC_Product $product ): int {
		return max( 0, (int) $product->get_meta( self::PENDING ) );
	}

	/**
	 * @param int $delta      Units to add (negative to subtract).
	 */
	public static function add_pending( int $product_id, int $delta ): void {
		if ( ! wc_get_product( $product_id ) instanceof \WC_Product ) {
			return;
		}
		if ( ! self::update_pending( $product_id, $delta ) && ! add_post_meta( $product_id, self::PENDING, (string) max( 0, $delta ), true ) ) {
			self::update_pending( $product_id, $delta );
		}
		clean_post_cache( $product_id );
		wp_cache_delete( \WC_Data::generate_meta_cache_key( $product_id, 'products' ), 'products' );
	}

	private static function update_pending( int $product_id, int $delta ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One atomic update instead of a read and a write; add_pending() clears the caches. #83
		$changed = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_value = GREATEST( 0, CAST( meta_value AS SIGNED ) + %d ) WHERE post_id = %d AND meta_key = %s", $delta, $product_id, self::PENDING ) );
		if ( $changed > 0 ) {
			return true;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Whether the row exists, right after the update. #83
		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s LIMIT 1", $product_id, self::PENDING ) );
	}
}
