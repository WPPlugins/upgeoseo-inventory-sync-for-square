<?php

namespace UPGeoSEO\Square\Rest;

use UPGeoSEO\Square\Backend\Signature;
use UPGeoSEO\Square\Connection\ConnectionStore;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

final class SignalController {

	const SEEN_PREFIX = 'upgeoseo_sq_seen_';

	const SEEN_SECONDS = 600;

	const SEEN_MAX = 500;

	const MAX_ITEMS = 50;

	const REVOKED_TYPE = 'oauth.authorization.revoked';

	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	public static function routes(): void {
		register_rest_route(
			ConnectionController::ROUTE_NAMESPACE,
			'/signal',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'receive' ),
				'permission_callback' => array( self::class, 'verify' ),
			)
		);
	}

	/**
	 * @return true|WP_Error
	 */
	public static function verify( WP_REST_Request $request ) {
		$refused = new WP_Error( 'upgeoseo_sq_signal_refused', 'Signal refused.', array( 'status' => 401 ) );
		$site_id = ConnectionStore::site_id();
		$secret  = ConnectionStore::secret();
		if ( null === $site_id || null === $secret ) {
			return $refused;
		}
		$header_site = $request->get_header( 'x_upgeoseo_site' );
		if ( ! is_string( $header_site ) || ! hash_equals( $site_id, $header_site ) ) {
			return $refused;
		}
		$header = $request->get_header( 'x_upgeoseo_signature' );
		$parsed = is_string( $header ) ? Signature::parse( $header ) : null;
		$raw    = $request->get_body();
		if ( null === $parsed || ! Signature::verify( $secret, $parsed, $raw, time() ) ) {
			return $refused;
		}
		$body        = json_decode( $raw, true );
		$merchant_id = ConnectionStore::view()['merchant_id'] ?? '';
		if ( ! is_array( $body ) || ! isset( $body['merchant_id'] ) || ! is_string( $body['merchant_id'] ) || '' === $merchant_id || ! hash_equals( (string) $merchant_id, $body['merchant_id'] ) ) {
			return $refused;
		}
		return self::claim( $parsed['v1'] ) ? true : $refused;
	}

	public static function receive( WP_REST_Request $request ): WP_REST_Response {
		$body         = json_decode( $request->get_body(), true );
		$body         = is_array( $body ) ? $body : array();
		$types        = self::strings( $body['types'] ?? array() );
		$location_ids = self::strings( $body['location_ids'] ?? array() );

		ConnectionStore::record_signal( $types );
		if ( in_array( self::REVOKED_TYPE, $types, true ) ) {
			ConnectionStore::mark( ConnectionStore::REVOKED );
		}
		/**
		 * @param string[] $types        Square event types, such as inventory.count.updated.
		 * @param string[] $location_ids Square location ids the events concern.
		 */
		do_action( 'upgeoseo_sq_signal', $types, $location_ids );
		return new WP_REST_Response( null, 202 );
	}

	/**
	 * @param mixed $value A decoded JSON value.
	 * @return string[]
	 */
	private static function strings( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$strings = array();
		foreach ( $value as $item ) {
			if ( is_string( $item ) && '' !== $item && strlen( $item ) <= 191 ) {
				$strings[] = sanitize_text_field( $item );
			}
		}
		return array_slice( array_values( array_unique( $strings ) ), 0, self::MAX_ITEMS );
	}

	/**
	 * @param string $signature The v1 signature: 64 hex characters.
	 */
	private static function claim( string $signature ): bool {
		global $wpdb;
		$like = $wpdb->esc_like( self::SEEN_PREFIX ) . '%';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One row per signature, claimed atomically; no options API call is. #83
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST( option_value AS UNSIGNED ) < %d", $like, time() - self::SEEN_SECONDS ) );
		$remembered = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) );
		if ( $remembered >= self::SEEN_MAX ) {
			return false;
		}
		$claimed = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'off' )", self::SEEN_PREFIX . $signature, (string) time() ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return 1 === (int) $claimed;
	}
}
