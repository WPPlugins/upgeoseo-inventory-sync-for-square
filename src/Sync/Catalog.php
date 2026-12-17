<?php

namespace UPGeoSEO\Square\Sync;

use UPGeoSEO\Square\Square\Api;
use UPGeoSEO\Square\Square\Client;
use UPGeoSEO\Square\Square\Response;

defined( 'ABSPATH' ) || exit;

final class Catalog {

	const MAX_PAGES = 100;

	const INCOMPLETE = 'square_catalog_incomplete';

	/**
	 * @return array{ok: bool, code: string, index: array<string, string>}
	 */
	public static function index(): array {
		$index  = array();
		$cursor = '';
		for ( $page = 0; $page < self::MAX_PAGES; $page++ ) {
			$read = self::page( $cursor );
			if ( ! $read['ok'] ) {
				return array(
					'ok'    => false,
					'code'  => $read['code'],
					'index' => array(),
				);
			}
			$index  = self::merge( $index, $read['entries'] );
			$cursor = $read['cursor'];
			if ( '' === $cursor ) {
				return array(
					'ok'    => true,
					'code'  => '',
					'index' => $index,
				);
			}
		}
		return array(
			'ok'    => false,
			'code'  => self::INCOMPLETE,
			'index' => array(),
		);
	}

	/**
	 * @param string $cursor Square's cursor, or '' for the first page.
	 * @return array{ok: bool, code: string, entries: array<string, string>, variations: int, cursor: string} The page's
	 *         index entries, the variations it held, and the next cursor ('' after the last page).
	 */
	public static function page( string $cursor ): array {
		$response = Api::call(
			static function ( Client $client ) use ( $cursor ): Response {
				return $client->search_variations( $cursor );
			}
		);
		if ( ! $response->is_ok() ) {
			return array(
				'ok'         => false,
				'code'       => 'square_' . $response->kind(),
				'entries'    => array(),
				'variations' => 0,
				'cursor'     => '',
			);
		}
		$entries    = array();
		$variations = 0;
		$body       = $response->body();
		foreach ( isset( $body['objects'] ) && is_array( $body['objects'] ) ? $body['objects'] : array() as $object ) {
			if ( ! is_array( $object ) || 'ITEM_VARIATION' !== ( $object['type'] ?? '' ) || ! is_string( $object['id'] ?? null ) ) {
				continue;
			}
			++$variations;
			$data = isset( $object['item_variation_data'] ) && is_array( $object['item_variation_data'] ) ? $object['item_variation_data'] : array();
			$sku  = isset( $data['sku'] ) && is_string( $data['sku'] ) ? trim( $data['sku'] ) : '';
			if ( '' === $sku ) {
				continue;
			}
			$entries = self::merge( $entries, array( $sku => ( empty( $data['track_inventory'] ) ? '0' : '1' ) . $object['id'] ) );
		}
		return array(
			'ok'         => true,
			'code'       => '',
			'entries'    => $entries,
			'variations' => $variations,
			'cursor'     => isset( $body['cursor'] ) && is_string( $body['cursor'] ) ? $body['cursor'] : '',
		);
	}

	/**
	 * @param array<string, string> $index   Index.
	 * @param array<string, string> $entries Entries to add.
	 * @return array<string, string>
	 */
	public static function merge( array $index, array $entries ): array {
		foreach ( $entries as $sku => $entry ) {
			$index[ (string) $sku ] = isset( $index[ $sku ] ) ? '' : (string) $entry;
		}
		return $index;
	}
}
