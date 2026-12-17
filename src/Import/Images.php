<?php

namespace UPGeoSEO\Square\Import;

use UPGeoSEO\Square\Log\CallLog;

defined( 'ABSPATH' ) || exit;

final class Images {

	const PENDING_META = '_upgeoseo_sq_images_pending';

	const IMAGE_META = '_upgeoseo_sq_image_id';

	// phpcs:disable PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- an allowlist for downloads into the media library, not remote assets. #83
	const HOSTS = array(
		'items-images-sandbox.s3.us-west-2.amazonaws.com',
		'items-images-production.s3.us-west-2.amazonaws.com',
	);
	// phpcs:enable PluginCheck.CodeAnalysis.Offloading.OffloadedContent

	const MAX_BYTES = 10485760;

	const TIMEOUT = 10;

	const PER_ACTION = 10;

	const SECONDS = 10;

	const TYPES = array(
		'image/jpeg' => 'jpg',
		'image/png'  => 'png',
		'image/gif'  => 'gif',
		'image/webp' => 'webp',
	);

	const DOWNLOADED = 'downloaded';
	const REUSED     = 'reused';

	/**
	 * @param string[]              $image_ids Square image ids, in order.
	 * @param array<string, string> $urls      The page's image URLs by id.
	 * @return array{entries: array<int, array{id: string, url: string}>, skipped: array<string, int>}
	 */
	public static function entries( array $image_ids, array $urls ): array {
		$entries = array();
		$skipped = array();
		foreach ( $image_ids as $id ) {
			$url    = (string) ( $urls[ $id ] ?? '' );
			$reason = '';
			if ( '' === $url ) {
				$reason = 'missing';
			} elseif ( ! self::allowed( $url ) ) {
				$reason = 'not_square_host';
			}
			if ( '' !== $reason ) {
				$skipped[ $reason ] = (int) ( $skipped[ $reason ] ?? 0 ) + 1;
				continue;
			}
			$entries[] = array(
				'id'  => (string) $id,
				'url' => $url,
			);
		}
		return array(
			'entries' => $entries,
			'skipped' => $skipped,
		);
	}

	public static function allowed( string $url ): bool {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['port'] ) ) {
			return false;
		}
		/**
		 * @param string[] $hosts Square's image hosts.
		 */
		$hosts = (array) apply_filters( 'upgeoseo_sq_import_image_hosts', self::HOSTS );
		$hosts = array_map( 'strtolower', array_map( 'strval', $hosts ) );
		return in_array( strtolower( (string) ( $parts['host'] ?? '' ) ), $hosts, true );
	}

	/**
	 * @param array<int, array{id: string, url: string}> $entries    Images::entries()'s entries.
	 */
	public static function queue( int $product_id, array $entries ): void {
		if ( array() !== $entries ) {
			update_post_meta( $product_id, self::PENDING_META, array_values( $entries ) );
		}
	}

	/**
	 * @param string[] $square_ids Square image ids.
	 * @return array<string, int>
	 */
	public static function attachments( array $square_ids ): array {
		$square_ids = array_values( array_unique( array_filter( array_map( 'strval', $square_ids ) ) ) );
		if ( array() === $square_ids ) {
			return array();
		}
		$ids = get_posts(
			array(
				'post_type'   => 'attachment',
				'post_status' => 'inherit',
				'numberposts' => -1,
				'fields'      => 'ids',
				'orderby'     => 'ID',
				'order'       => 'ASC',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the import's own key, a page's images at a time. #83
				'meta_query'  => array(
					array(
						'key'     => self::IMAGE_META,
						'value'   => $square_ids,
						'compare' => 'IN',
					),
				),
			)
		);
		$ids = array_map( 'intval', $ids );
		update_meta_cache( 'post', $ids );
		$found = array();
		foreach ( $ids as $id ) {
			$square = (string) get_post_meta( $id, self::IMAGE_META, true );
			if ( '' !== $square && ! isset( $found[ $square ] ) ) {
				$found[ $square ] = $id;
			}
		}
		return $found;
	}

	public static function pending_count(): int {
		$ids = self::pending_products( -1 );
		update_meta_cache( 'post', $ids );
		$count = 0;
		foreach ( $ids as $id ) {
			$entries = get_post_meta( $id, self::PENDING_META, true );
			$count  += is_array( $entries ) ? count( $entries ) : 0;
		}
		return $count;
	}

	/**
	 * @return array{processed: int, downloaded: int, reused: int, skipped: int, reasons: array<string, int>, left: bool}
	 */
	public static function run( int $max, int $seconds ): array {
		self::load_media_functions();
		$started = microtime( true );
		$result  = array(
			'processed'  => 0,
			'downloaded' => 0,
			'reused'     => 0,
			'skipped'    => 0,
			'reasons'    => array(),
			'left'       => false,
		);
		while ( $result['processed'] < $max && ( 0 === $result['processed'] || microtime( true ) - $started < $seconds ) ) {
			$next = self::pending_products( 1 );
			if ( array() === $next ) {
				break;
			}
			$product_id = $next[0];
			$entries    = get_post_meta( $product_id, self::PENDING_META, true );
			$entries    = is_array( $entries ) ? array_values( $entries ) : array();
			$entry      = array_shift( $entries );
			if ( array() === $entries ) {
				delete_post_meta( $product_id, self::PENDING_META );
			} else {
				update_post_meta( $product_id, self::PENDING_META, $entries );
			}
			if ( ! is_array( $entry ) || ! isset( $entry['id'], $entry['url'] ) ) {
				continue;
			}
			$square_id = (string) $entry['id'];
			$outcome   = self::fetch( $product_id, $square_id, (string) $entry['url'] );
			++$result['processed'];
			if ( self::DOWNLOADED === $outcome ) {
				++$result['downloaded'];
			} elseif ( self::REUSED === $outcome ) {
				++$result['reused'];
			} else {
				++$result['skipped'];
				$result['reasons'][ $outcome ] = (int) ( $result['reasons'][ $outcome ] ?? 0 ) + 1;
				CallLog::decision( 'warning', sprintf( 'An image of a product the import created was skipped: Square image %1$s, %2$s.', $square_id, $outcome ) );
			}
		}
		$result['left'] = array() !== self::pending_products( 1 );
		return $result;
	}

	/**
	 * @return int[]
	 */
	private static function pending_products( int $limit ): array {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'   => array( 'product', 'product_variation' ),
					'post_status' => 'any',
					'numberposts' => $limit,
					'fields'      => 'ids',
					'orderby'     => 'ID',
					'order'       => 'ASC',
					'meta_key'    => self::PENDING_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- the import's own queue. #83
				)
			)
		);
	}

	/**
	 * @return string downloaded, reused, or the reason it was skipped.
	 */
	private static function fetch( int $product_id, string $square_id, string $url ): string {
		$product = wc_get_product( $product_id );
		if ( ! $product instanceof \WC_Product ) {
			return 'media_error';
		}
		$existing = self::attachments( array( $square_id ) )[ $square_id ] ?? 0;
		if ( $existing > 0 ) {
			self::attach( $product, $existing );
			return self::REUSED;
		}
		if ( ! self::allowed( $url ) ) {
			return 'not_square_host';
		}
		$file = self::download( $url );
		if ( is_string( $file ) ) {
			return $file;
		}
		$name       = $product->get_name( 'edit' );
		$parent     = $product instanceof \WC_Product_Variation ? $product->get_parent_id() : $product->get_id();
		$attachment = media_handle_sideload(
			array(
				'name'     => ( '' === sanitize_title( $name ) ? 'image' : sanitize_title( $name ) ) . '.' . $file['ext'],
				'tmp_name' => $file['path'],
			),
			$parent,
			$name
		);
		if ( is_wp_error( $attachment ) ) {
			if ( file_exists( $file['path'] ) ) {
				wp_delete_file( $file['path'] );
			}
			return 'media_error';
		}
		update_post_meta( (int) $attachment, '_wp_attachment_image_alt', $name );
		update_post_meta( (int) $attachment, self::IMAGE_META, $square_id );
		self::attach( $product, (int) $attachment );
		return self::DOWNLOADED;
	}

	/**
	 * @param string $url Address on Square's image host.
	 * @return array{path: string, ext: string}|string The file, or the reason it was skipped.
	 */
	private static function download( string $url ) {
		$path = wp_tempnam( 'upgeoseo-sq-image' );
		if ( '' === $path ) {
			return 'media_error';
		}
		$reason   = '';
		$mime     = '';
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => self::TIMEOUT,
				'redirection'         => 0,
				'stream'              => true,
				'filename'            => $path,
				'limit_response_size' => self::MAX_BYTES + 1,
				'user-agent'          => 'upgeoseo-inventory-sync-for-square/' . UPGEOSEO_SQ_VERSION,
			)
		);
		if ( is_wp_error( $response ) ) {
			$message = $response->get_error_message();
			$reason  = false !== stripos( $message, 'timed out' ) || false !== stripos( $message, 'cURL error 28' ) ? 'timeout' : 'download_failed';
		} elseif ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			$reason = 'download_failed';
		} else {
			$length = wp_remote_retrieve_header( $response, 'content-length' );
			clearstatcache( true, $path );
			$size = file_exists( $path ) ? (int) filesize( $path ) : 0;
			$mime = (string) wp_get_image_mime( $path );
			if ( ( is_numeric( $length ) && (int) $length > self::MAX_BYTES ) || $size > self::MAX_BYTES ) {
				$reason = 'too_large';
			} elseif ( ! isset( self::TYPES[ $mime ] ) ) {
				$reason = 'not_an_image';
			}
		}
		if ( '' !== $reason ) {
			if ( file_exists( $path ) ) {
				wp_delete_file( $path );
			}
			return $reason;
		}
		return array(
			'path' => $path,
			'ext'  => self::TYPES[ $mime ],
		);
	}

	private static function attach( \WC_Product $product, int $attachment ): void {
		$featured = (int) $product->get_image_id( 'edit' );
		if ( $product instanceof \WC_Product_Variation ) {
			if ( 0 === $featured ) {
				$product->set_image_id( $attachment );
				$product->save();
			}
			return;
		}
		$gallery = array_map( 'intval', $product->get_gallery_image_ids( 'edit' ) );
		if ( $featured === $attachment || in_array( $attachment, $gallery, true ) ) {
			return;
		}
		if ( 0 === $featured ) {
			$product->set_image_id( $attachment );
		} else {
			$gallery[] = $attachment;
			$product->set_gallery_image_ids( $gallery );
		}
		$product->save();
	}

	private static function load_media_functions(): void {
		foreach ( array( 'file', 'media', 'image' ) as $file ) {
			require_once ABSPATH . 'wp-admin/includes/' . $file . '.php';
		}
	}
}
