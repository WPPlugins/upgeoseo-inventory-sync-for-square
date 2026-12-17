<?php

namespace UPGeoSEO\Square\Sync;

defined( 'ABSPATH' ) || exit;

final class Matcher {

	const PAGE_SIZE = 200;

	const LOCK = 'match';

	const AFTER_VAR = 'upgeoseo_sq_after_id';

	public static function run_action(): void {
		FullRun::start( self::LOCK );
	}

	/**
	 * @return array{ok: bool, code: string}
	 */
	public static function run(): array {
		$catalog = Catalog::index();
		if ( ! $catalog['ok'] ) {
			return array(
				'ok'   => false,
				'code' => $catalog['code'],
			);
		}
		$outcomes = array_fill_keys( Meta::outcomes(), 0 );
		$map      = array();
		$after    = 0;
		do {
			$page = self::page( $after, self::page_size(), $catalog['index'] );
			foreach ( $page['outcomes'] as $outcome => $count ) {
				$outcomes[ $outcome ] += $count;
			}
			foreach ( $page['map'] as $variation => $product_id ) {
				$map[ (string) $variation ] = $product_id;
			}
			$after = $page['last'];
		} while ( $page['more'] );
		self::finish( $map, $outcomes );
		return array(
			'ok'   => true,
			'code' => '',
		);
	}

	/**
	 * @param int                   $after Product id the page starts after.
	 * @param array<string, string> $index Catalog::index()'s index.
	 * @return array{last: int, checked: int, outcomes: array<string, int>, map: array<string, int>, more: bool} The last
	 *         id checked, the products checked, their outcome counts, the variation → product pairs matched, and
	 *         whether more products follow.
	 */
	public static function page( int $after, int $size, array $index ): array {
		$ids      = self::ids( $after, $size + 1 );
		$more     = count( $ids ) > $size;
		$ids      = array_slice( $ids, 0, $size );
		$outcomes = array_fill_keys( Meta::outcomes(), 0 );
		$map      = array();
		$last     = $after;
		foreach ( $ids as $id ) {
			$last    = $id;
			$product = wc_get_product( $id );
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}
			$outcome = self::match( $product, $index );
			if ( null === $outcome ) {
				continue;
			}
			++$outcomes[ $outcome ];
			if ( Meta::MATCHED === $outcome ) {
				$map[ Meta::variation_id( $product ) ] = $product->get_id();
			}
		}
		StockSync::free_memory();
		return array(
			'last'     => $last,
			'checked'  => count( $ids ),
			'outcomes' => $outcomes,
			'map'      => $map,
			'more'     => $more,
		);
	}

	/**
	 * @param array<string, int> $map      Variation id → product id.
	 * @param array<string, int> $outcomes Products per outcome.
	 */
	public static function finish( array $map, array $outcomes ): void {
		SyncStatus::save_map( $map );
		SyncStatus::update(
			array(
				'outcomes'   => $outcomes,
				'matched_at' => time(),
			)
		);
	}

	public static function page_size(): int {
		/**
		 * @param mixed  $size  Default 200 for products, 1,000 for counts.
		 * @param string $phase match or counts.
		 */
		return max( 1, min( 1000, (int) apply_filters( 'upgeoseo_sq_sync_page_size', self::PAGE_SIZE, 'match' ) ) );
	}

	/**
	 * @param mixed $where The WHERE clause.
	 * @param mixed $query The query.
	 * @return mixed
	 */
	public static function after_id( $where, $query ) {
		if ( ! is_string( $where ) || ! $query instanceof \WP_Query ) {
			return $where;
		}
		$after = (int) $query->get( self::AFTER_VAR );
		if ( $after <= 0 ) {
			return $where;
		}
		global $wpdb;
		return $where . $wpdb->prepare( " AND {$wpdb->posts}.ID > %d", $after );
	}

	/**
	 * @return int[]
	 */
	private static function ids( int $after, int $limit ): array {
		add_filter( 'posts_where', array( self::class, 'after_id' ), 10, 2 );
		try {
			$ids = wc_get_products(
				array(
					'type'          => array( 'simple', 'variation' ),
					'status'        => array( 'publish', 'private', 'draft', 'pending', 'future' ),
					'limit'         => $limit,
					'orderby'       => 'ID',
					'order'         => 'ASC',
					'return'        => 'ids',
					self::AFTER_VAR => $after,
				)
			);
		} finally {
			remove_filter( 'posts_where', array( self::class, 'after_id' ), 10 );
		}
		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * @param array<string, string> $index   Catalog::index()'s index.
	 */
	private static function match( \WC_Product $product, array $index ): ?string {
		$sku = trim( (string) $product->get_sku( 'edit' ) );
		if ( '' === $sku ) {
			if ( '' !== (string) $product->get_meta( Meta::MATCH ) ) {
				$product->delete_meta_data( Meta::MATCH );
				$product->delete_meta_data( Meta::VARIATION );
				$product->delete_meta_data( Meta::COUNTED_AT );
				$product->save_meta_data();
			}
			return null;
		}
		$entry     = $index[ $sku ] ?? null;
		$variation = '';
		if ( null === $entry ) {
			$outcome = Meta::UNMATCHED;
		} elseif ( '' === $entry ) {
			$outcome = Meta::CONFLICT;
		} elseif ( '1' !== $entry[0] ) {
			$outcome = Meta::UNTRACKED;
		} else {
			$outcome   = Meta::MATCHED;
			$variation = substr( $entry, 1 );
		}

		self::store( $product, $outcome, $variation );
		return $outcome;
	}

	/**
	 * @param array<int, array{product_id: int, outcome: string, variation: string}> $records Products to link.
	 */
	public static function record( array $records ): void {
		if ( array() === $records ) {
			return;
		}
		$outcomes = SyncStatus::get()['outcomes'];
		$map      = SyncStatus::map();
		$by_id    = array();
		foreach ( $map as $variation => $product_id ) {
			$by_id[ $product_id ][] = (string) $variation;
		}
		foreach ( $records as $record ) {
			$product = wc_get_product( $record['product_id'] );
			if ( ! $product instanceof \WC_Product || ! in_array( $record['outcome'], Meta::outcomes(), true ) ) {
				continue;
			}
			$id  = $product->get_id();
			$old = (string) $product->get_meta( Meta::MATCH );
			if ( isset( $outcomes[ $old ] ) ) {
				$outcomes[ $old ] = max( 0, $outcomes[ $old ] - 1 );
			}
			++$outcomes[ $record['outcome'] ];
			foreach ( $by_id[ $id ] ?? array() as $variation ) {
				unset( $map[ $variation ] );
			}
			$by_id[ $id ] = array();
			$variation    = Meta::MATCHED === $record['outcome'] ? $record['variation'] : '';
			if ( '' !== $variation ) {
				$map[ $variation ] = $id;
				$by_id[ $id ][]    = $variation;
			}
			self::store( $product, $record['outcome'], $variation );
		}
		SyncStatus::save_map( $map );
		SyncStatus::update( array( 'outcomes' => $outcomes ) );
	}

	/**
	 * @param string      $variation The matched variation's id, or ''.
	 */
	private static function store( \WC_Product $product, string $outcome, string $variation ): void {
		if ( $product->get_meta( Meta::MATCH ) === $outcome && (string) $product->get_meta( Meta::VARIATION ) === $variation ) {
			return;
		}
		if ( (string) $product->get_meta( Meta::VARIATION ) !== $variation ) {
			$product->delete_meta_data( Meta::COUNTED_AT );
		}
		$product->update_meta_data( Meta::MATCH, $outcome );
		if ( '' === $variation ) {
			$product->delete_meta_data( Meta::VARIATION );
		} else {
			$product->update_meta_data( Meta::VARIATION, $variation );
		}
		$product->save_meta_data();
	}
}
