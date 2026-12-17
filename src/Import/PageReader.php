<?php

namespace UPGeoSEO\Square\Import;

defined( 'ABSPATH' ) || exit;

final class PageReader {

	/**
	 * @param array<mixed>          $body  The scan page's answer.
	 * @param array<string, mixed>  $tree  Categories read so far.
	 * @param array<mixed>          $skus  SKU counts read so far.
	 * @return array{tree: array<string, mixed>, variations: int, skus: array<mixed>}
	 */
	public static function scan( array $body, array $tree, array $skus ): array {
		$variations = 0;
		foreach ( isset( $body['objects'] ) && is_array( $body['objects'] ) ? $body['objects'] : array() as $object ) {
			$node = Categories::node( $object );
			if ( null !== $node ) {
				$tree[ $node['id'] ] = array(
					'name'   => $node['name'],
					'parent' => $node['parent'],
					'type'   => $node['type'],
				);
				continue;
			}
			if ( ! is_array( $object ) || 'ITEM_VARIATION' !== ( $object['type'] ?? '' ) ) {
				continue;
			}
			++$variations;
			$sku = isset( $object['item_variation_data']['sku'] ) && is_string( $object['item_variation_data']['sku'] ) ? trim( $object['item_variation_data']['sku'] ) : '';
			if ( '' !== $sku ) {
				$skus[ $sku ] = min( 2, (int) ( $skus[ $sku ] ?? 0 ) + 1 );
			}
		}
		return array(
			'tree'       => $tree,
			'variations' => $variations,
			'skus'       => $skus,
		);
	}

	/**
	 * @param array<mixed> $body The item search's answer.
	 * @param array<mixed> $tree The scan's categories.
	 * @return array{tree: array<string, array{name: string, parent: string, type: string}>, urls: array<string, string>}
	 */
	public static function related( array $body, array $tree ): array {
		$urls = array();
		foreach ( isset( $body['related_objects'] ) && is_array( $body['related_objects'] ) ? $body['related_objects'] : array() as $object ) {
			$node = Categories::node( $object );
			if ( null !== $node ) {
				if ( ! isset( $tree[ $node['id'] ] ) ) {
					$tree[ $node['id'] ] = array(
						'name'   => $node['name'],
						'parent' => $node['parent'],
						'type'   => $node['type'],
					);
				}
				continue;
			}
			if ( is_array( $object ) && 'IMAGE' === ( $object['type'] ?? '' ) && is_string( $object['id'] ?? null ) ) {
				$url                   = $object['image_data']['url'] ?? '';
				$urls[ $object['id'] ] = is_string( $url ) ? $url : '';
			}
		}
		$clean = array();
		foreach ( $tree as $id => $node ) {
			if ( is_array( $node ) ) {
				$clean[ (string) $id ] = array(
					'name'   => (string) ( $node['name'] ?? '' ),
					'parent' => (string) ( $node['parent'] ?? '' ),
					'type'   => (string) ( $node['type'] ?? '' ),
				);
			}
		}
		return array(
			'tree' => $clean,
			'urls' => $urls,
		);
	}
}
