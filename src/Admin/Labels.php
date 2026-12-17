<?php

namespace UPGeoSEO\Square\Admin;

use UPGeoSEO\Square\Sync\Writer;

defined( 'ABSPATH' ) || exit;

final class Labels {

	/**
	 * @param string $kind Writer::SALE or Writer::RESTOCK.
	 */
	public static function kind( string $kind ): string {
		if ( Writer::SALE === $kind ) {
			return __( 'Sale', 'upgeoseo-inventory-sync-for-square' );
		}
		if ( Writer::RESTOCK === $kind ) {
			return __( 'Restock', 'upgeoseo-inventory-sync-for-square' );
		}
		return $kind;
	}

	/**
	 * @param string $kind A Square or backend result kind.
	 */
	public static function failure( string $kind ): string {
		switch ( $kind ) {
			case 'network':
				return __( 'Square could not be reached.', 'upgeoseo-inventory-sync-for-square' );
			case 'server_error':
				return __( 'Square answered with a server error.', 'upgeoseo-inventory-sync-for-square' );
			case 'rate_limited':
				return __( 'Square asked the plugin to slow down (rate limit).', 'upgeoseo-inventory-sync-for-square' );
			case 'unauthorized':
				return __( 'Square refused the access token. Connect Square again.', 'upgeoseo-inventory-sync-for-square' );
			case 'forbidden':
				return __( 'Square refused: the connection lacks a permission. Connect Square again.', 'upgeoseo-inventory-sync-for-square' );
			case 'not_found':
				return __( 'Square does not know this item variation any more.', 'upgeoseo-inventory-sync-for-square' );
			case 'invalid':
				return __( 'Square refused the change.', 'upgeoseo-inventory-sync-for-square' );
			case 'not_connected':
				return __( 'No access token was available. Check the connection.', 'upgeoseo-inventory-sync-for-square' );
			case 'bad_signature':
				return __( 'The connection service did not accept this site’s request. Check the site’s clock.', 'upgeoseo-inventory-sync-for-square' );
			case 'unknown_site':
				return __( 'The connection service no longer knows this site. Connect Square again.', 'upgeoseo-inventory-sync-for-square' );
			case 'revoked':
				return __( 'The Square authorization was revoked. Connect Square again.', 'upgeoseo-inventory-sync-for-square' );
			case Writer::DEACTIVATED:
				return __( 'The plugin was deactivated before this change reached Square.', 'upgeoseo-inventory-sync-for-square' );
		}
		return $kind;
	}

	public static function call_failure( string $service, string $kind ): string {
		if ( 'backend' !== $service ) {
			return self::failure( $kind );
		}
		switch ( $kind ) {
			case 'network':
				return __( 'The connection service could not be reached.', 'upgeoseo-inventory-sync-for-square' );
			case 'server_error':
				return __( 'The connection service answered with a server error.', 'upgeoseo-inventory-sync-for-square' );
			case 'rate_limited':
				return __( 'The connection service asked the plugin to slow down.', 'upgeoseo-inventory-sync-for-square' );
			case 'not_connected':
				return __( 'The connection service has no Square authorization for this site yet.', 'upgeoseo-inventory-sync-for-square' );
			case 'invalid':
				return __( 'The connection service refused the request.', 'upgeoseo-inventory-sync-for-square' );
		}
		return self::failure( $kind );
	}

	public static function sync_error( string $code ): string {
		switch ( $code ) {
			case 'square_catalog_incomplete':
				return __( 'Square\'s catalog has more pages than one sync reads, so no product was changed.', 'upgeoseo-inventory-sync-for-square' );
			case 'square_too_many_changes':
				return __( 'More Square counts changed than one check reads. A full sync is queued.', 'upgeoseo-inventory-sync-for-square' );
			case 'interrupted':
				return __( 'The run stopped before it ended. The next run starts again.', 'upgeoseo-inventory-sync-for-square' );
		}
		if ( 0 === strpos( $code, 'square_' ) ) {
			return self::failure( substr( $code, strlen( 'square_' ) ) );
		}
		return $code;
	}

	/**
	 * @param string $job full, counts, match, write or import.
	 */
	public static function job( string $job ): string {
		switch ( $job ) {
			case 'full':
				return __( 'Full sync', 'upgeoseo-inventory-sync-for-square' );
			case 'counts':
				return __( 'Check for changes', 'upgeoseo-inventory-sync-for-square' );
			case 'match':
				return __( 'Matching', 'upgeoseo-inventory-sync-for-square' );
			case 'write':
				return __( 'Stock change to Square', 'upgeoseo-inventory-sync-for-square' );
			case 'import':
				return __( 'Import from Square', 'upgeoseo-inventory-sync-for-square' );
		}
		return $job;
	}

	public static function import_reason( string $reason ): string {
		switch ( $reason ) {
			case 'no_sku':
				return __( 'No SKU in Square', 'upgeoseo-inventory-sync-for-square' );
			case 'conflict':
				return __( 'SKU on several Square variations', 'upgeoseo-inventory-sync-for-square' );
			case 'sku_in_use':
				return __( 'SKU already used in WooCommerce by a product that cannot be linked (another letter case, or a variable, grouped or external product)', 'upgeoseo-inventory-sync-for-square' );
			case 'partly_in_store':
				return __( 'Other variations of this item are already in WooCommerce as another product', 'upgeoseo-inventory-sync-for-square' );
			case 'not_at_location':
				return __( 'Not sold at the chosen location', 'upgeoseo-inventory-sync-for-square' );
			case 'archived':
				return __( 'Archived in Square', 'upgeoseo-inventory-sync-for-square' );
			case 'not_a_product':
				return __( 'A service, event, donation, gift card or digital item in Square', 'upgeoseo-inventory-sync-for-square' );
		}
		return $reason;
	}

	/**
	 * @param string   $note       price_currency, price_variable or untracked.
	 * @param string[] $currencies Square's currencies that differ from the store's.
	 */
	public static function import_note( string $note, array $currencies, string $store ): string {
		switch ( $note ) {
			case 'price_currency':
				return sprintf(
					/* translators: 1: Square's currency codes, such as EUR; 2: the store's currency code, such as USD. */
					__( 'No price set: Square\'s price is in %1$s and the store\'s currency is %2$s. Prices are never converted.', 'upgeoseo-inventory-sync-for-square' ),
					implode( ', ', $currencies ),
					$store
				);
			case 'price_variable':
				return __( 'No price set: the variation has no fixed price in Square', 'upgeoseo-inventory-sync-for-square' );
			case 'untracked':
				return __( 'Square does not track its stock: created without stock management', 'upgeoseo-inventory-sync-for-square' );
		}
		return $note;
	}

	public static function import_image_reason( string $reason ): string {
		switch ( $reason ) {
			case 'not_square_host':
				return __( 'Not on Square\'s image host, so not downloaded', 'upgeoseo-inventory-sync-for-square' );
			case 'missing':
				return __( 'Square gave no address for the image', 'upgeoseo-inventory-sync-for-square' );
			case 'timeout':
				return __( 'The download took longer than 10 seconds', 'upgeoseo-inventory-sync-for-square' );
			case 'download_failed':
				return __( 'The download failed', 'upgeoseo-inventory-sync-for-square' );
			case 'too_large':
				return __( 'Larger than 10 MB', 'upgeoseo-inventory-sync-for-square' );
			case 'not_an_image':
				return __( 'Not a JPEG, PNG, GIF or WebP image', 'upgeoseo-inventory-sync-for-square' );
			case 'media_error':
				return __( 'WordPress could not add it to the media library', 'upgeoseo-inventory-sync-for-square' );
		}
		return $reason;
	}

	public static function import_category_reason( string $reason ): string {
		switch ( $reason ) {
			case 'not_a_product_category':
				return __( 'A kitchen category in Square, which is not a product category', 'upgeoseo-inventory-sync-for-square' );
			case 'not_found':
				return __( 'Square did not return the category', 'upgeoseo-inventory-sync-for-square' );
			case 'term_error':
				return __( 'WordPress could not create the category', 'upgeoseo-inventory-sync-for-square' );
		}
		return $reason;
	}

	/**
	 * @param string $code interrupted, or a square_<kind> code.
	 */
	public static function import_error( string $code ): string {
		if ( 'interrupted' === $code ) {
			return __( 'The run stopped without finishing. Start it again: it links what it already made and creates nothing twice.', 'upgeoseo-inventory-sync-for-square' );
		}
		return self::sync_error( $code );
	}

	public static function service( string $service ): string {
		return 'backend' === $service ? __( 'Connection service', 'upgeoseo-inventory-sync-for-square' ) : __( 'Square', 'upgeoseo-inventory-sync-for-square' );
	}
}
