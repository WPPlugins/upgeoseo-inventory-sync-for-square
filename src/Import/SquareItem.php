<?php

namespace UPGeoSEO\Square\Import;

defined( 'ABSPATH' ) || exit;

final class SquareItem {

	const PRODUCT_TYPES = array( '', 'REGULAR', 'FOOD_AND_BEV' );

	const ZERO_DECIMAL = array( 'BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'UYI', 'VND', 'VUV', 'XAF', 'XOF', 'XPF' );

	const THREE_DECIMAL = array( 'BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND' );

	/**
	 * @param mixed  $catalog_object A catalog object.
	 * @return array{id: string, name: string, description: string, skip: string, image_ids: string[], category_ids: string[], variations: array<int, array{id: string, name: string, sku: string, tracked: bool, present: bool, price: string|null, note: string, currency: string, image_ids: string[]}>}|null
	 *         skip is '' or the reason every variation is skipped for: archived, not_a_product or not_at_location.
	 *         category_ids: the item's categories in order, then its reporting category (import-images-categories).
	 */
	public static function read( $catalog_object, string $location, string $currency ): ?array {
		if ( ! is_array( $catalog_object ) || 'ITEM' !== ( $catalog_object['type'] ?? '' ) || ! is_string( $catalog_object['id'] ?? null ) ) {
			return null;
		}
		$data = isset( $catalog_object['item_data'] ) && is_array( $catalog_object['item_data'] ) ? $catalog_object['item_data'] : array();
		$type = isset( $data['product_type'] ) && is_string( $data['product_type'] ) ? $data['product_type'] : '';
		$skip = '';
		if ( ! empty( $data['is_archived'] ) ) {
			$skip = 'archived';
		} elseif ( ! in_array( $type, self::PRODUCT_TYPES, true ) ) {
			$skip = 'not_a_product';
		} elseif ( ! self::present( $catalog_object, $location ) ) {
			$skip = 'not_at_location';
		}

		$variations = array();
		foreach ( isset( $data['variations'] ) && is_array( $data['variations'] ) ? $data['variations'] : array() as $variation ) {
			if ( ! is_array( $variation ) || 'ITEM_VARIATION' !== ( $variation['type'] ?? '' ) || ! is_string( $variation['id'] ?? null ) ) {
				continue;
			}
			$fields       = isset( $variation['item_variation_data'] ) && is_array( $variation['item_variation_data'] ) ? $variation['item_variation_data'] : array();
			$price        = self::price( $fields, $currency );
			$variations[] = array(
				'id'        => $variation['id'],
				'name'      => isset( $fields['name'] ) && is_string( $fields['name'] ) ? sanitize_text_field( $fields['name'] ) : '',
				'sku'       => isset( $fields['sku'] ) && is_string( $fields['sku'] ) ? trim( $fields['sku'] ) : '',
				'tracked'   => ! empty( $fields['track_inventory'] ),
				'present'   => self::present( $variation, $location ),
				'price'     => $price['price'],
				'note'      => $price['note'],
				'currency'  => $price['currency'],
				'image_ids' => self::ids( $fields['image_ids'] ?? array() ),
			);
		}

		$categories = array();
		foreach ( isset( $data['categories'] ) && is_array( $data['categories'] ) ? $data['categories'] : array() as $category ) {
			$categories[] = is_array( $category ) ? ( $category['id'] ?? '' ) : '';
		}
		$categories[] = isset( $data['reporting_category'] ) && is_array( $data['reporting_category'] ) ? ( $data['reporting_category']['id'] ?? '' ) : '';

		return array(
			'id'           => $catalog_object['id'],
			'name'         => isset( $data['name'] ) && is_string( $data['name'] ) ? sanitize_text_field( $data['name'] ) : '',
			'description'  => self::description( $data ),
			'skip'         => $skip,
			'image_ids'    => self::ids( $data['image_ids'] ?? array() ),
			'category_ids' => self::ids( $categories ),
			'variations'   => $variations,
		);
	}

	/**
	 * @param mixed $values A list of ids.
	 * @return string[]
	 */
	private static function ids( $values ): array {
		$ids = array();
		foreach ( is_array( $values ) ? $values : array() as $id ) {
			if ( is_string( $id ) && '' !== $id ) {
				$ids[ $id ] = $id;
			}
		}
		return array_values( $ids );
	}

	/**
	 * @param array<mixed> $catalog_object A catalog object.
	 */
	public static function present( array $catalog_object, string $location ): bool {
		$everywhere = ! array_key_exists( 'present_at_all_locations', $catalog_object ) || ! empty( $catalog_object['present_at_all_locations'] );
		$absent     = isset( $catalog_object['absent_at_location_ids'] ) && is_array( $catalog_object['absent_at_location_ids'] ) ? $catalog_object['absent_at_location_ids'] : array();
		$present    = isset( $catalog_object['present_at_location_ids'] ) && is_array( $catalog_object['present_at_location_ids'] ) ? $catalog_object['present_at_location_ids'] : array();
		if ( $everywhere ) {
			return ! in_array( $location, $absent, true );
		}
		return in_array( $location, $present, true );
	}

	/**
	 * @param array<mixed> $fields   The variation's item_variation_data.
	 * @return array{price: string|null, note: string, currency: string} note: '', price_currency or price_variable;
	 *         currency: Square's, when it differs.
	 */
	public static function price( array $fields, string $currency ): array {
		$money = isset( $fields['price_money'] ) && is_array( $fields['price_money'] ) ? $fields['price_money'] : array();
		$fixed = 'FIXED_PRICING' === ( $fields['pricing_type'] ?? 'FIXED_PRICING' );
		if ( ! $fixed || ! isset( $money['amount'] ) || ! is_numeric( $money['amount'] ) || (int) $money['amount'] < 0 ) {
			return array(
				'price'    => null,
				'note'     => 'price_variable',
				'currency' => '',
			);
		}
		$theirs = strtoupper( isset( $money['currency'] ) && is_string( $money['currency'] ) ? $money['currency'] : '' );
		if ( strtoupper( $currency ) !== $theirs ) {
			return array(
				'price'    => null,
				'note'     => 'price_currency',
				'currency' => sanitize_text_field( $theirs ),
			);
		}
		return array(
			'price'    => self::decimal( (int) $money['amount'], self::exponent( $theirs ) ),
			'note'     => '',
			'currency' => '',
		);
	}

	public static function exponent( string $currency ): int {
		if ( in_array( $currency, self::ZERO_DECIMAL, true ) ) {
			return 0;
		}
		return in_array( $currency, self::THREE_DECIMAL, true ) ? 3 : 2;
	}

	private static function decimal( int $amount, int $exponent ): string {
		if ( 0 === $exponent ) {
			return (string) $amount;
		}
		$unit = (int) pow( 10, $exponent );
		return sprintf( '%d.%0' . $exponent . 'd', intdiv( $amount, $unit ), $amount % $unit );
	}

	/**
	 * @param array<mixed> $data The item's item_data.
	 */
	private static function description( array $data ): string {
		if ( isset( $data['description_html'] ) && is_string( $data['description_html'] ) && '' !== trim( $data['description_html'] ) ) {
			return trim( wp_kses_post( $data['description_html'] ) );
		}
		foreach ( array( 'description_plaintext', 'description' ) as $field ) {
			if ( isset( $data[ $field ] ) && is_string( $data[ $field ] ) && '' !== trim( $data[ $field ] ) ) {
				return esc_html( trim( $data[ $field ] ) );
			}
		}
		return '';
	}
}
