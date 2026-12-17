<?php

namespace UPGeoSEO\Square\Import;

use UPGeoSEO\Square\Settings;
use UPGeoSEO\Square\Sync\Matcher;
use UPGeoSEO\Square\Sync\Meta;
use UPGeoSEO\Square\Sync\StockSync;

defined( 'ABSPATH' ) || exit;

final class Products {

	const CREATE = 'create';
	const LINK   = 'link';
	const SKIP   = 'skip';

	/**
	 * @param array<int, array<string, mixed>> $items      SquareItem::read() results.
	 * @param string[]                         $duplicates SKUs on two or more Square variations (the scan's).
	 * @return array<int, array{item: array<string, mixed>, shape: string, parent_id: int, resume_id: int, rows: array<int, array{variation: array<string, mixed>, action: string, reason: string, product_id: int}>}>
	 *         parent_id: the variable product new variations join; resume_id: the variable product without
	 *         variations that an interrupted page left, made again as the new product.
	 */
	public static function plan( array $items, array $duplicates ): array {
		$duplicate = array_flip( $duplicates );
		$plans     = array();
		foreach ( $items as $item ) {
			$present = 0;
			foreach ( $item['variations'] as $variation ) {
				if ( '' === $item['skip'] && $variation['present'] ) {
					++$present;
				}
			}
			$rows   = array();
			$linked = array();
			foreach ( $item['variations'] as $variation ) {
				$row = array(
					'variation'  => $variation,
					'action'     => self::SKIP,
					'reason'     => '',
					'product_id' => 0,
				);
				if ( '' !== $item['skip'] ) {
					$row['reason'] = $item['skip'];
				} elseif ( ! $variation['present'] ) {
					$row['reason'] = 'not_at_location';
				} elseif ( '' === $variation['sku'] ) {
					$row['reason'] = 'no_sku';
				} elseif ( isset( $duplicate[ $variation['sku'] ] ) ) {
					$row['reason'] = 'conflict';
				} else {
					$existing = self::existing( $variation['sku'] );
					if ( 0 === $existing['id'] ) {
						$row['action'] = self::CREATE;
					} elseif ( $existing['linkable'] ) {
						$row['action']     = self::LINK;
						$row['product_id'] = $existing['id'];
						$linked[]          = $existing['id'];
					} else {
						$row['reason'] = 'sku_in_use';
					}
				}
				$rows[] = $row;
			}

			$parent_id = array() === $linked ? 0 : self::import_parent( $linked, (string) $item['id'] );
			if ( array() !== $linked && 0 === $parent_id ) {
				$rows = self::skip_creates( $rows, 'partly_in_store' );
			}
			$shape   = $present > 1 ? 'variable' : 'simple';
			$resume  = 'variable' === $shape && array() === $linked && in_array( self::CREATE, array_column( $rows, 'action' ), true );
			$plans[] = array(
				'item'      => $item,
				'shape'     => $shape,
				'parent_id' => $parent_id,
				'resume_id' => $resume ? self::orphan( (string) $item['id'] ) : 0,
				'rows'      => $rows,
			);
		}
		return $plans;
	}

	/**
	 * @param array<string, mixed> $plan A plan.
	 */
	public static function makes_product( array $plan ): bool {
		if ( $plan['parent_id'] > 0 ) {
			return false;
		}
		foreach ( $plan['rows'] as $row ) {
			if ( self::CREATE === $row['action'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param array<string, mixed> $plan A plan.
	 * @return array{product: string[], rows: array<int, string[]>} Row index → image ids.
	 */
	private static function image_slots( array $plan ): array {
		$product = array();
		$rows    = array();
		$creates = array();
		foreach ( $plan['rows'] as $r => $row ) {
			if ( self::CREATE === $row['action'] ) {
				$creates[ $r ] = $row;
			}
		}
		if ( self::makes_product( $plan ) ) {
			$product = $plan['item']['image_ids'];
			if ( 'simple' === $plan['shape'] ) {
				foreach ( $creates as $row ) {
					$product = array_merge( $product, $row['variation']['image_ids'] );
				}
			}
			$product = array_values( array_unique( $product ) );
		}
		if ( $plan['parent_id'] > 0 || 'variable' === $plan['shape'] ) {
			foreach ( $creates as $r => $row ) {
				if ( isset( $row['variation']['image_ids'][0] ) ) {
					$rows[ $r ] = array( (string) $row['variation']['image_ids'][0] );
				}
			}
		}
		return array(
			'product' => $product,
			'rows'    => $rows,
		);
	}

	/**
	 * @param array<int, array<string, mixed>> $plans      Products::plan().
	 * @param Categories                       $categories The page's categories, in preview mode.
	 * @param array<string, string>            $urls       The page's image URLs by id.
	 * @return array<int, array<string, mixed>> The plans, each with image_skips and image_preview counts.
	 */
	public static function preview( array $plans, Categories $categories, array $urls ): array {
		$wanted = array();
		foreach ( $plans as $p => $plan ) {
			if ( self::makes_product( $plan ) ) {
				$categories->terms( $plan['item']['category_ids'] );
			}
			$slots   = self::image_slots( $plan );
			$skipped = array();
			$entries = array();
			foreach ( array_merge( array( $slots['product'] ), array_values( $slots['rows'] ) ) as $image_ids ) {
				$planned = Images::entries( $image_ids, $urls );
				$entries = array_merge( $entries, $planned['entries'] );
				foreach ( $planned['skipped'] as $reason => $count ) {
					$skipped[ $reason ] = (int) ( $skipped[ $reason ] ?? 0 ) + $count;
				}
			}
			$plans[ $p ]['image_skips'] = $skipped;
			$wanted[ $p ]               = $entries;
		}
		$existing = Images::attachments( array_column( array_merge( array(), ...array_values( $wanted ) ), 'id' ) );
		$seen     = array();
		foreach ( $wanted as $p => $entries ) {
			$counts = array(
				'download' => 0,
				'reused'   => 0,
			);
			foreach ( $entries as $entry ) {
				if ( isset( $existing[ $entry['id'] ] ) || isset( $seen[ $entry['id'] ] ) ) {
					++$counts['reused'];
				} else {
					++$counts['download'];
				}
				$seen[ $entry['id'] ] = true;
			}
			$plans[ $p ]['image_preview'] = $counts;
		}
		return $plans;
	}

	/**
	 * @param string[]              $image_ids  Square image ids, in order.
	 * @param array<string, string> $urls       The page's image URLs by id.
	 * @param array<string, int>    $skipped    Reason → count, added to.
	 */
	private static function queue_images( int $product_id, array $image_ids, array $urls, array &$skipped ): void {
		$planned = Images::entries( $image_ids, $urls );
		foreach ( $planned['skipped'] as $reason => $count ) {
			$skipped[ $reason ] = (int) ( $skipped[ $reason ] ?? 0 ) + $count;
		}
		Images::queue( $product_id, $planned['entries'] );
	}

	/**
	 * @param array<int, array<string, mixed>> $plans      Products::plan().
	 * @param array<string, int>               $counts     Variation id → IN_STOCK at the chosen location.
	 * @param array<string, string>            $urls       The page's image URLs by id.
	 * @param array<string, string>            $times      Variation id → the count's calculated_at, when it has one.
	 * @return array<int, array<string, mixed>> The plans, with each created row's product id, a create that
	 *                                          WooCommerce refused turned into a skip, and image_skips counts.
	 */
	public static function apply( array $plans, array $counts, Categories $categories, array $urls, array $times = array() ): array {
		$records = array();
		$stock   = array();
		foreach ( $plans as $p => $plan ) {
			$creates = array();
			foreach ( $plan['rows'] as $r => $row ) {
				if ( self::CREATE === $row['action'] ) {
					$creates[ $r ] = $row;
				}
			}
			$skipped = array();
			if ( array() !== $creates ) {
				if ( $plan['parent_id'] > 0 ) {
					$made = self::extend( $plan['parent_id'], $creates, $counts );
				} elseif ( 'variable' === $plan['shape'] ) {
					$made = self::create_variable( $plan['item'], $creates, $counts, $categories, (int) ( $plan['resume_id'] ?? 0 ) );
				} else {
					$made = self::create_simple( $plan['item'], $creates, $counts, $categories );
				}
				foreach ( $creates as $r => $row ) {
					if ( isset( $made[ $r ] ) ) {
						$plans[ $p ]['rows'][ $r ]['product_id'] = $made[ $r ];
					} else {
						$plans[ $p ]['rows'][ $r ]['action'] = self::SKIP;
						$plans[ $p ]['rows'][ $r ]['reason'] = 'sku_in_use';
					}
				}
				$slots = self::image_slots( $plan );
				if ( array() !== $made && 0 === $plan['parent_id'] ) {
					$first = (int) reset( $made );
					self::queue_images( 'variable' === $plan['shape'] ? (int) wp_get_post_parent_id( $first ) : $first, $slots['product'], $urls, $skipped );
				}
				foreach ( $made as $r => $variation_id ) {
					if ( isset( $slots['rows'][ $r ] ) ) {
						self::queue_images( (int) $variation_id, $slots['rows'][ $r ], $urls, $skipped );
					}
				}
			}
			$plans[ $p ]['image_skips'] = $skipped;
			foreach ( $plans[ $p ]['rows'] as $row ) {
				if ( self::SKIP === $row['action'] || $row['product_id'] <= 0 ) {
					continue;
				}
				$tracked   = (bool) $row['variation']['tracked'];
				$records[] = array(
					'product_id' => (int) $row['product_id'],
					'outcome'    => $tracked ? Meta::MATCHED : Meta::UNTRACKED,
					'variation'  => $tracked ? (string) $row['variation']['id'] : '',
				);
				if ( self::LINK === $row['action'] && $tracked ) {
					$stock[ (int) $row['product_id'] ] = array(
						'count' => $counts[ $row['variation']['id'] ] ?? 0,
						'time'  => $times[ $row['variation']['id'] ] ?? '',
					);
				}
			}
		}
		Matcher::record( $records );
		if ( Settings::sync_enabled() ) {
			foreach ( $stock as $product_id => $in_stock ) {
				StockSync::apply( $product_id, $in_stock['count'], $in_stock['time'] );
			}
		}
		return $plans;
	}

	/**
	 * @param array<int, array<string, mixed>> $plans Products::plan().
	 * @return string[]
	 */
	public static function counted( array $plans ): array {
		$ids = array();
		foreach ( $plans as $plan ) {
			foreach ( $plan['rows'] as $row ) {
				if ( self::SKIP !== $row['action'] && $row['variation']['tracked'] ) {
					$ids[] = (string) $row['variation']['id'];
				}
			}
		}
		return $ids;
	}

	/**
	 * @return array{id: int, linkable: bool}
	 */
	private static function existing( string $sku ): array {
		$id = (int) wc_get_product_id_by_sku( $sku );
		if ( $id <= 0 ) {
			return array(
				'id'       => 0,
				'linkable' => false,
			);
		}
		$product = wc_get_product( $id );
		return array(
			'id'       => $id,
			'linkable' => $product instanceof \WC_Product
				&& in_array( $product->get_type(), array( 'simple', 'variation' ), true )
				&& trim( (string) $product->get_sku( 'edit' ) ) === $sku,
		);
	}

	/**
	 * @param int[]  $linked  Found products.
	 */
	private static function import_parent( array $linked, string $item_id ): int {
		$parents = array();
		foreach ( $linked as $product_id ) {
			$product = wc_get_product( $product_id );
			if ( ! $product instanceof \WC_Product_Variation ) {
				return 0;
			}
			$parents[ $product->get_parent_id() ] = true;
		}
		if ( 1 !== count( $parents ) ) {
			return 0;
		}
		$parent = wc_get_product( (int) key( $parents ) );
		return $parent instanceof \WC_Product_Variable && $parent->get_meta( Import::ITEM_META ) === $item_id ? $parent->get_id() : 0;
	}

	private static function orphan( string $item_id ): int {
		$ids = get_posts(
			array(
				'post_type'      => 'product',
				'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'meta_key'       => Import::ITEM_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one item's products, only when its page creates a variable product. #83
				'meta_value'     => $item_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- see meta_key. #83
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'fields'         => 'ids',
				'posts_per_page' => 10,
				'no_found_rows'  => true,
			)
		);
		foreach ( $ids as $id ) {
			$product = wc_get_product( (int) $id );
			if ( ! $product instanceof \WC_Product_Variable ) {
				continue;
			}
			$children = get_posts(
				array(
					'post_type'      => 'product_variation',
					'post_parent'    => $product->get_id(),
					'post_status'    => 'any',
					'fields'         => 'ids',
					'posts_per_page' => 1,
					'no_found_rows'  => true,
				)
			);
			if ( array() === $children ) {
				return $product->get_id();
			}
		}
		return 0;
	}

	/**
	 * @param array<int, array{variation: array<string, mixed>, action: string, reason: string, product_id: int}> $rows   Rows.
	 * @return array<int, array{variation: array<string, mixed>, action: string, reason: string, product_id: int}>
	 */
	private static function skip_creates( array $rows, string $reason ): array {
		foreach ( $rows as $r => $row ) {
			if ( self::CREATE === $row['action'] ) {
				$rows[ $r ]['action'] = self::SKIP;
				$rows[ $r ]['reason'] = $reason;
			}
		}
		return $rows;
	}

	/**
	 * @param array<string, mixed>             $item       SquareItem::read().
	 * @param array<int, array<string, mixed>> $creates    The one create row, by its index.
	 * @param array<string, int>               $counts     Counts.
	 * @return array<int, int> Row index → product id.
	 */
	private static function create_simple( array $item, array $creates, array $counts, Categories $categories ): array {
		$index     = (int) key( $creates );
		$variation = $creates[ $index ]['variation'];
		$product   = new \WC_Product_Simple();
		try {
			$product->set_sku( (string) $variation['sku'] );
		} catch ( \WC_Data_Exception $e ) {
			return array();
		}
		self::describe( $product, $item, null !== $variation['price'], $categories );
		self::price_and_stock( $product, $variation, $counts );
		return array( $index => $product->save() );
	}

	/**
	 * @param array<string, mixed>             $item       SquareItem::read().
	 * @param array<int, array<string, mixed>> $creates    Create rows, by index.
	 * @param array<string, int>               $counts     Counts.
	 * @param int                              $resume_id  The variable product an interrupted page left without
	 *                                                     variations, made here instead of a new one; or 0.
	 * @return array<int, int> Row index → variation id.
	 */
	private static function create_variable( array $item, array $creates, array $counts, Categories $categories, int $resume_id = 0 ): array {
		$values    = self::values( $creates, array() );
		$attribute = new \WC_Product_Attribute();
		$attribute->set_id( 0 );
		$attribute->set_name( __( 'Option', 'upgeoseo-inventory-sync-for-square' ) );
		$attribute->set_options( array_values( $values ) );
		$attribute->set_position( 0 );
		$attribute->set_visible( true );
		$attribute->set_variation( true );

		$priced = false;
		foreach ( $creates as $row ) {
			$priced = $priced || null !== $row['variation']['price'];
		}
		$parent = $resume_id > 0 ? wc_get_product( $resume_id ) : null;
		if ( ! $parent instanceof \WC_Product_Variable ) {
			$parent = new \WC_Product_Variable();
		}
		self::describe( $parent, $item, $priced, $categories );
		$parent->set_attributes( array( $attribute ) );
		$parent->set_status( 'draft' );
		$parent_id = $parent->save();

		$made = self::variations( $parent_id, sanitize_title( $attribute->get_name() ), $creates, $values, $counts );
		if ( array() === $made ) {
			$parent->delete( true );
			return $made;
		}
		$saved = $priced ? wc_get_product( $parent_id ) : null;
		if ( $saved instanceof \WC_Product ) {
			$saved->set_status( 'publish' );
			$saved->save();
		}
		return $made;
	}

	/**
	 * @param array<int, array<string, mixed>> $creates   Create rows, by index.
	 * @param array<string, int>               $counts    Counts.
	 * @return array<int, int> Row index → variation id.
	 */
	private static function extend( int $parent_id, array $creates, array $counts ): array {
		$parent = wc_get_product( $parent_id );
		if ( ! $parent instanceof \WC_Product_Variable ) {
			return array();
		}
		$attributes = $parent->get_attributes();
		foreach ( $attributes as $key => $attribute ) {
			if ( ! $attribute instanceof \WC_Product_Attribute || ! $attribute->get_variation() || $attribute->is_taxonomy() ) {
				continue;
			}
			$attribute = clone $attribute;
			$options   = array_map( 'strval', $attribute->get_options() );
			$values    = self::values( $creates, $options );
			$attribute->set_options( array_merge( $options, array_values( $values ) ) );
			$attributes[ $key ] = $attribute;
			$parent->set_attributes( array_values( $attributes ) );
			$parent->save();
			return self::variations( $parent_id, (string) $key, $creates, $values, $counts );
		}
		return array();
	}

	/**
	 * @param array<int, array<string, mixed>> $creates   Create rows, by index.
	 * @param array<int, string>               $values    Row index → attribute value.
	 * @param array<string, int>               $counts    Counts.
	 * @return array<int, int> Row index → variation id.
	 */
	private static function variations( int $parent_id, string $key, array $creates, array $values, array $counts ): array {
		$made = array();
		foreach ( $creates as $r => $row ) {
			$variation = new \WC_Product_Variation();
			try {
				$variation->set_sku( (string) $row['variation']['sku'] );
			} catch ( \WC_Data_Exception $e ) {
				continue;
			}
			$variation->set_parent_id( $parent_id );
			$variation->set_attributes( array( $key => $values[ $r ] ) );
			$variation->set_status( 'publish' );
			self::price_and_stock( $variation, $row['variation'], $counts );
			$made[ $r ] = $variation->save();
		}
		if ( array() !== $made ) {
			\WC_Product_Variable::sync( $parent_id );
			wc_delete_product_transients( $parent_id );
		}
		return $made;
	}

	/**
	 * @param array<int, array<string, mixed>> $creates Create rows, by index.
	 * @param string[]                         $taken   Values the attribute already has.
	 * @return array<int, string> Row index → value.
	 */
	private static function values( array $creates, array $taken ): array {
		$used = array();
		foreach ( $taken as $value ) {
			$used[ sanitize_title( $value ) ] = true;
		}
		$values = array();
		foreach ( $creates as $r => $row ) {
			$name = trim( str_replace( '|', '-', (string) $row['variation']['name'] ) );
			if ( '' === $name || isset( $used[ sanitize_title( $name ) ] ) ) {
				$name = (string) $row['variation']['sku'];
			}
			$used[ sanitize_title( $name ) ] = true;
			$values[ $r ]                    = $name;
		}
		return $values;
	}

	/**
	 * @param array<string, mixed> $item       SquareItem::read().
	 * @param bool                 $priced     Whether any of its variations has a price.
	 */
	private static function describe( \WC_Product $product, array $item, bool $priced, Categories $categories ): void {
		$product->set_name( '' === $item['name'] ? (string) $item['id'] : (string) $item['name'] );
		$product->set_description( (string) $item['description'] );
		$product->set_status( $priced ? 'publish' : 'draft' );
		$product->update_meta_data( Import::ITEM_META, (string) $item['id'] );
		$terms = $categories->terms( $item['category_ids'] );
		if ( array() !== $terms ) {
			$product->set_category_ids( $terms );
		}
	}

	/**
	 * @param array<string, mixed> $variation SquareItem::read()'s variation.
	 * @param array<string, int>   $counts    Counts.
	 */
	private static function price_and_stock( \WC_Product $product, array $variation, array $counts ): void {
		if ( null !== $variation['price'] ) {
			$product->set_regular_price( (string) $variation['price'] );
		}
		if ( ! $variation['tracked'] ) {
			$product->set_manage_stock( false );
			return;
		}
		$product->set_manage_stock( true );
		$product->set_stock_quantity( StockSync::target( $counts[ $variation['id'] ] ?? 0 ) );
	}
}
