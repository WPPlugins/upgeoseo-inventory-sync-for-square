<?php

namespace UPGeoSEO\Square\Square;

use UPGeoSEO\Square\Config;

defined( 'ABSPATH' ) || exit;

final class Client {

	const PRODUCTION_URL = 'https://connect.squareup.com';

	const SANDBOX_URL = 'https://connect.squareupsandbox.com';

	const VERSION = '2026-11-18';

	const TIMEOUT = 15;

	const PAGE_SIZE = 1000;

	/**
	 * @var string
	 */
	private $token;

	/**
	 * @var string
	 */
	private $environment;

	public function __construct( string $token, string $environment ) {
		$this->token       = $token;
		$this->environment = $environment;
	}

	public function base_url(): string {
		return Config::SANDBOX === $this->environment ? self::SANDBOX_URL : self::PRODUCTION_URL;
	}

	public function merchant(): Response {
		return $this->request( 'GET', '/v2/merchants/me' );
	}

	public function locations(): Response {
		return $this->request( 'GET', '/v2/locations' );
	}

	/**
	 * @param string $cursor The previous page's cursor, or '' for the first page.
	 */
	public function search_variations( string $cursor = '' ): Response {
		$body = array(
			'object_types' => array( 'ITEM_VARIATION' ),
			'limit'        => self::PAGE_SIZE,
		);
		if ( '' !== $cursor ) {
			$body['cursor'] = $cursor;
		}
		return $this->request( 'POST', '/v2/catalog/search', $body );
	}

	/**
	 * @param string $cursor The previous page's cursor, or '' for the first page.
	 */
	public function search_scan( string $cursor = '' ): Response {
		$body = array(
			'object_types' => array( 'ITEM_VARIATION', 'CATEGORY' ),
			'limit'        => self::PAGE_SIZE,
		);
		if ( '' !== $cursor ) {
			$body['cursor'] = $cursor;
		}
		return $this->request( 'POST', '/v2/catalog/search', $body );
	}

	/**
	 * @param string $cursor The previous page's cursor, or '' for the first page.
	 * @param int    $limit  Items per page, kept within 1 and PAGE_SIZE.
	 */
	public function search_items( string $cursor = '', int $limit = self::PAGE_SIZE ): Response {
		$body = array(
			'object_types'            => array( 'ITEM' ),
			'include_related_objects' => true,
			'limit'                   => min( self::PAGE_SIZE, max( 1, $limit ) ),
		);
		if ( '' !== $cursor ) {
			$body['cursor'] = $cursor;
		}
		return $this->request( 'POST', '/v2/catalog/search', $body );
	}

	/**
	 * @param string[] $ids           Catalog object ids, or none to use $updated_after.
	 * @param string   $cursor        The previous page's cursor, or ''.
	 */
	public function counts( string $location_id, array $ids, string $updated_after = '', string $cursor = '' ): Response {
		$body = array(
			'location_ids' => array( $location_id ),
			'states'       => array( 'IN_STOCK' ),
			'limit'        => self::PAGE_SIZE,
		);
		if ( array() !== $ids ) {
			$body['catalog_object_ids'] = array_values( array_slice( $ids, 0, self::PAGE_SIZE ) );
		}
		if ( '' !== $updated_after ) {
			$body['updated_after'] = $updated_after;
		}
		if ( '' !== $cursor ) {
			$body['cursor'] = $cursor;
		}
		return $this->request( 'POST', '/v2/inventory/counts/batch-retrieve', $body );
	}

	/**
	 * @param string $from_state  From state, such as IN_STOCK or NONE.
	 * @param string $to_state    To state, such as SOLD or IN_STOCK.
	 */
	public function adjust( string $key, string $variation, string $location_id, string $from_state, string $to_state, int $quantity, int $occurred_at ): Response {
		return $this->request(
			'POST',
			'/v2/inventory/changes/batch-create',
			array(
				'idempotency_key'         => $key,
				'ignore_unchanged_counts' => true,
				'changes'                 => array(
					array(
						'type'       => 'ADJUSTMENT',
						'adjustment' => array(
							'from_state'        => $from_state,
							'to_state'          => $to_state,
							'from_location_id'  => $location_id,
							'to_location_id'    => $location_id,
							'catalog_object_id' => $variation,
							'quantity'          => (string) $quantity,
							'occurred_at'       => gmdate( 'Y-m-d\TH:i:s\Z', $occurred_at ),
						),
					),
				),
			)
		);
	}

	public static function in_stock( Response $response, string $variation ): ?int {
		$count = self::in_stock_count( $response, $variation );
		return null === $count ? null : $count['quantity'];
	}

	/**
	 * @return array{quantity: int, calculated_at: string}|null
	 */
	public static function in_stock_count( Response $response, string $variation ): ?array {
		$body = $response->body();
		foreach ( isset( $body['counts'] ) && is_array( $body['counts'] ) ? $body['counts'] : array() as $count ) {
			if ( is_array( $count ) && ( $count['catalog_object_id'] ?? '' ) === $variation && 'IN_STOCK' === ( $count['state'] ?? '' ) ) {
				return array(
					'quantity'      => (int) floor( (float) ( $count['quantity'] ?? 0 ) ),
					'calculated_at' => self::calculated_at( $count ),
				);
			}
		}
		return null;
	}

	/**
	 * @param array<mixed> $count An InventoryCount.
	 */
	public static function calculated_at( array $count ): string {
		$value = isset( $count['calculated_at'] ) && is_string( $count['calculated_at'] ) ? trim( $count['calculated_at'] ) : '';
		if ( ! preg_match( '/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.(\d{1,9}))?(Z|[+-]\d{2}:\d{2})$/i', $value, $parts ) ) {
			return '';
		}
		$fraction = substr( str_pad( $parts[2], 6, '0' ), 0, 6 );
		$offset   = 'Z' === strtoupper( $parts[3] ) ? '+00:00' : $parts[3];
		$time     = \DateTimeImmutable::createFromFormat( 'Y-m-d\TH:i:s.uP', strtoupper( $parts[1] ) . '.' . $fraction . $offset );
		if ( false === $time ) {
			return '';
		}
		return $time->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s.u\Z' );
	}

	/**
	 * @param array<mixed>|null $body   Encoded as JSON.
	 */
	public function request( string $method, string $path, ?array $body = null ): Response {
		$args = array(
			'method'      => $method,
			'timeout'     => self::TIMEOUT,
			'redirection' => 0,
			'user-agent'  => 'upgeoseo-inventory-sync-for-square/' . UPGEOSEO_SQ_VERSION,
			'headers'     => array(
				'Authorization'  => 'Bearer ' . $this->token,
				'Square-Version' => self::VERSION,
				'Accept'         => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = (string) wp_json_encode( $body );
		}

		$started = microtime( true );
		$raw     = wp_remote_request( $this->base_url() . $path, $args );
		if ( is_wp_error( $raw ) ) {
			$response = new Response( Response::NETWORK, 0, array(), '', $this->mask( $raw->get_error_message() ) );
			$this->report( $method, $path, $args, $response, '', $started );
			return $response;
		}
		$status  = (int) wp_remote_retrieve_response_code( $raw );
		$text    = (string) wp_remote_retrieve_body( $raw );
		$decoded = json_decode( $text, true );
		$decoded = is_array( $decoded ) ? $decoded : array();
		$code    = '';
		$message = '';
		if ( isset( $decoded['errors'][0] ) && is_array( $decoded['errors'][0] ) ) {
			$error   = $decoded['errors'][0];
			$code    = isset( $error['code'] ) && is_string( $error['code'] ) ? sanitize_text_field( $error['code'] ) : '';
			$message = isset( $error['detail'] ) && is_scalar( $error['detail'] ) ? $this->mask( (string) $error['detail'] ) : '';
		}
		$response = new Response( Response::kind_of( $status ), $status, $decoded, $code, $message );
		$this->report( $method, $path, $args, $response, $text, $started );
		return $response;
	}

	/**
	 * @param array<string, mixed> $args     The request's arguments.
	 * @param float                $started  microtime( true ) before the request.
	 */
	private function report( string $method, string $path, array $args, Response $response, string $body, float $started ): void {
		if ( ! has_action( 'upgeoseo_sq_api_call' ) ) {
			return;
		}
		do_action(
			'upgeoseo_sq_api_call',
			array(
				'service'       => 'square',
				'method'        => $method,
				'path'          => $path,
				'status'        => $response->status(),
				'kind'          => $response->kind(),
				'code'          => $response->code(),
				'message'       => $response->message(),
				'duration_ms'   => (int) round( ( microtime( true ) - $started ) * 1000 ),
				'request_body'  => $this->mask( isset( $args['body'] ) && is_string( $args['body'] ) ? $args['body'] : '' ),
				'response_body' => $this->mask( $body ),
			)
		);
	}

	/**
	 * @param string $text Text that Square or the HTTP API produced.
	 */
	private function mask( string $text ): string {
		if ( '' === $this->token ) {
			return $text;
		}
		return str_replace( $this->token, '••••' . substr( $this->token, -4 ), $text );
	}
}
