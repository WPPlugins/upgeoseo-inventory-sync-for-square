<?php

namespace UPGeoSEO\Square\Import;

defined( 'ABSPATH' ) || exit;

final class Categories {

	const TAXONOMY = 'product_cat';

	const META = '_upgeoseo_sq_category_id';

	const TYPES = array( '', 'REGULAR_CATEGORY', 'MENU_CATEGORY' );

	const MAX_DEPTH = 10;

	const CREATED = 'created';
	const REUSED  = 'reused';

	const WOULD_CREATE = -1;

	/**
	 * @var array<string, array{name: string, parent: string, type: string}>
	 */
	private $tree;

	/**
	 * @var bool
	 */
	private $write;

	/**
	 * @var array<string, int|null>
	 */
	private $terms = array();

	/**
	 * @var array<string, string>
	 */
	private $outcomes = array();

	/**
	 * @var array<int, array<string, int>>
	 */
	private $children = array();

	/**
	 * @param array<string, array{name: string, parent: string, type: string}> $tree  The scan's categories and the page's.
	 */
	public function __construct( array $tree, bool $write ) {
		$this->tree  = $tree;
		$this->write = $write;
	}

	/**
	 * @param mixed $catalog_object A catalog object.
	 * @return array{id: string, name: string, parent: string, type: string}|null
	 */
	public static function node( $catalog_object ): ?array {
		if ( ! is_array( $catalog_object ) || 'CATEGORY' !== ( $catalog_object['type'] ?? '' ) || ! is_string( $catalog_object['id'] ?? null ) || ! empty( $catalog_object['is_deleted'] ) ) {
			return null;
		}
		$data   = isset( $catalog_object['category_data'] ) && is_array( $catalog_object['category_data'] ) ? $catalog_object['category_data'] : array();
		$parent = isset( $data['parent_category']['id'] ) && is_string( $data['parent_category']['id'] ) ? $data['parent_category']['id'] : '';
		return array(
			'id'     => $catalog_object['id'],
			'name'   => isset( $data['name'] ) && is_string( $data['name'] ) ? sanitize_text_field( $data['name'] ) : '',
			'parent' => $parent === $catalog_object['id'] ? '' : $parent,
			'type'   => isset( $data['category_type'] ) && is_string( $data['category_type'] ) ? $data['category_type'] : '',
		);
	}

	/**
	 * @param string[] $square_ids The item's category ids.
	 * @return int[]
	 */
	public function terms( array $square_ids ): array {
		$terms = array();
		foreach ( $square_ids as $square_id ) {
			$term = $this->resolve( (string) $square_id, 0 );
			if ( null !== $term && $term > 0 ) {
				$terms[ $term ] = $term;
			}
		}
		return array_values( $terms );
	}

	/**
	 * @return array<string, string> Square id → created, reused, not_found, not_a_product_category or term_error.
	 */
	public function outcomes(): array {
		return $this->outcomes;
	}

	/**
	 * @param int    $depth     Levels below the category first asked for.
	 */
	private function resolve( string $square_id, int $depth ): ?int {
		if ( array_key_exists( $square_id, $this->terms ) ) {
			return $this->terms[ $square_id ];
		}
		$node = $this->tree[ $square_id ] ?? null;
		if ( null === $node ) {
			return $this->skip( $square_id, 'not_found' );
		}
		if ( ! in_array( $node['type'], self::TYPES, true ) ) {
			return $this->skip( $square_id, 'not_a_product_category' );
		}
		$this->terms[ $square_id ] = null;

		$by_id = self::term_with_square_id( $square_id );
		if ( $by_id > 0 ) {
			return $this->found( $square_id, $by_id );
		}
		$parent = 0;
		if ( '' !== $node['parent'] && $depth < self::MAX_DEPTH ) {
			$parent = $this->resolve( $node['parent'], $depth + 1 ) ?? 0;
		}
		if ( self::WOULD_CREATE !== $parent ) {
			$by_name = $this->child_named( $parent, $node['name'] );
			if ( $by_name > 0 ) {
				return $this->found( $square_id, $by_name );
			}
		}
		if ( '' === $node['name'] ) {
			return $this->skip( $square_id, 'term_error' );
		}
		if ( ! $this->write ) {
			$this->outcomes[ $square_id ] = self::CREATED;
			$this->terms[ $square_id ]    = self::WOULD_CREATE;
			return self::WOULD_CREATE;
		}

		$made = wp_insert_term( $node['name'], self::TAXONOMY, array( 'parent' => max( 0, $parent ) ) );
		if ( is_wp_error( $made ) ) {
			$existing = $made->get_error_data( 'term_exists' );
			if ( is_numeric( $existing ) && (int) $existing > 0 ) {
				return $this->found( $square_id, (int) $existing );
			}
			return $this->skip( $square_id, 'term_error' );
		}
		$term_id = (int) $made['term_id'];
		update_term_meta( $term_id, self::META, $square_id );
		$this->remember( max( 0, $parent ), $node['name'], $term_id );
		$this->outcomes[ $square_id ] = self::CREATED;
		$this->terms[ $square_id ]    = $term_id;
		return $term_id;
	}

	private function found( string $square_id, int $term_id ): int {
		if ( $this->write && '' === (string) get_term_meta( $term_id, self::META, true ) ) {
			update_term_meta( $term_id, self::META, $square_id );
		}
		$this->outcomes[ $square_id ] = self::REUSED;
		$this->terms[ $square_id ]    = $term_id;
		return $term_id;
	}

	/**
	 * @return null
	 */
	private function skip( string $square_id, string $reason ) {
		$this->outcomes[ $square_id ] = $reason;
		$this->terms[ $square_id ]    = null;
		return null;
	}

	private static function term_with_square_id( string $square_id ): int {
		$terms = get_terms(
			array(
				'taxonomy'   => self::TAXONOMY,
				'hide_empty' => false,
				'number'     => 1,
				'fields'     => 'ids',
				'orderby'    => 'term_id',
				'order'      => 'ASC',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one term, by the import's own key. #83
				'meta_query' => array(
					array(
						'key'   => self::META,
						'value' => $square_id,
					),
				),
			)
		);
		return is_array( $terms ) && array() !== $terms ? (int) reset( $terms ) : 0;
	}

	/**
	 * @param int    $parent_term Parent term id, 0 for the top level.
	 */
	private function child_named( int $parent_term, string $name ): int {
		if ( '' === $name ) {
			return 0;
		}
		if ( ! isset( $this->children[ $parent_term ] ) ) {
			$this->children[ $parent_term ] = array();
			$terms                          = get_terms(
				array(
					'taxonomy'   => self::TAXONOMY,
					'hide_empty' => false,
					'parent'     => $parent_term,
					'orderby'    => 'term_id',
					'order'      => 'ASC',
				)
			);
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				$this->remember( $parent_term, $term->name, (int) $term->term_id );
			}
		}
		return $this->children[ $parent_term ][ self::fold( $name ) ] ?? 0;
	}

	/**
	 * @param int    $parent_term Parent term id, 0 for the top level.
	 */
	private function remember( int $parent_term, string $name, int $term_id ): void {
		$key = self::fold( $name );
		if ( ! isset( $this->children[ $parent_term ][ $key ] ) ) {
			$this->children[ $parent_term ][ $key ] = $term_id;
		}
	}

	private static function fold( string $name ): string {
		$name = trim( wp_specialchars_decode( $name, ENT_QUOTES ) );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $name, 'UTF-8' ) : strtolower( $name );
	}
}
