<?php

namespace UPGeoSEO\Square\Square;

use UPGeoSEO\Square\Connection\ConnectionStore;
use UPGeoSEO\Square\Settings;

defined( 'ABSPATH' ) || exit;

final class Locations {

	public static function refresh_merchant(): Response {
		$response = Api::call(
			static function ( Client $client ): Response {
				return $client->merchant();
			}
		);
		if ( $response->is_ok() ) {
			$body     = $response->body();
			$merchant = isset( $body['merchant'] ) && is_array( $body['merchant'] ) ? $body['merchant'] : array();
			ConnectionStore::save_merchant(
				self::text( $merchant, 'business_name' ),
				self::text( $merchant, 'country' ),
				self::text( $merchant, 'currency' )
			);
		}
		return $response;
	}

	/**
	 * @return array{response: Response, locations: array<int, array{id: string, name: string, locality: string, country: string}>}
	 */
	public static function active(): array {
		$response  = Api::call(
			static function ( Client $client ): Response {
				return $client->locations();
			}
		);
		$locations = array();
		if ( $response->is_ok() ) {
			$body = $response->body();
			foreach ( isset( $body['locations'] ) && is_array( $body['locations'] ) ? $body['locations'] : array() as $location ) {
				if ( ! is_array( $location ) || 'ACTIVE' !== ( $location['status'] ?? '' ) || '' === self::text( $location, 'id' ) ) {
					continue;
				}
				$address     = isset( $location['address'] ) && is_array( $location['address'] ) ? $location['address'] : array();
				$locations[] = array(
					'id'       => self::text( $location, 'id' ),
					'name'     => self::text( $location, 'name' ),
					'locality' => self::text( $address, 'locality' ),
					'country'  => self::text( $location, 'country' ),
				);
			}
			$chosen = Settings::location_id();
			if ( '' !== $chosen ) {
				ConnectionStore::save_location_active( in_array( $chosen, array_column( $locations, 'id' ), true ) );
			}
		}
		return array(
			'response'  => $response,
			'locations' => $locations,
		);
	}

	/**
	 * @return array{ok: bool, code: string, response: Response}
	 */
	public static function choose( string $location_id ): array {
		$active = self::active();
		if ( ! $active['response']->is_ok() ) {
			return array(
				'ok'       => false,
				'code'     => 'square_' . $active['response']->kind(),
				'response' => $active['response'],
			);
		}
		if ( ! in_array( $location_id, array_column( $active['locations'], 'id' ), true ) ) {
			return array(
				'ok'       => false,
				'code'     => 'unknown_location',
				'response' => $active['response'],
			);
		}
		Settings::set_location_id( $location_id );
		ConnectionStore::save_location_active( true );
		return array(
			'ok'       => true,
			'code'     => '',
			'response' => $active['response'],
		);
	}

	/**
	 * @param array<mixed> $source Array.
	 */
	private static function text( array $source, string $field ): string {
		return isset( $source[ $field ] ) && is_string( $source[ $field ] ) ? sanitize_text_field( $source[ $field ] ) : '';
	}
}
