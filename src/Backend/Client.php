<?php

namespace UPGeoSEO\Square\Backend;

use UPGeoSEO\Square\Config;
use UPGeoSEO\Square\Connection\ConnectionStore;

defined( 'ABSPATH' ) || exit;

final class Client {

	const TIMEOUT = 15;

	/**
	 * @var string
	 */
	private $base_url;

	/**
	 * @var string
	 */
	private $site_id;

	/**
	 * @var string
	 */
	private $secret;

	/**
	 * @param string $secret   Site secret, or '' to register.
	 */
	public function __construct( string $base_url, string $site_id = '', string $secret = '' ) {
		$this->base_url = untrailingslashit( $base_url );
		$this->site_id  = $site_id;
		$this->secret   = $secret;
	}

	/**
	 * @param string $secret  Site secret, or '' to register.
	 */
	public static function create( string $site_id = '', string $secret = '' ): self {
		return new self( Config::backend_url(), $site_id, $secret );
	}

	/**
	 * @param array<string, string> $body site_url, return_url, signal_url, environment, scope_set, plugin_version.
	 */
	public function register( array $body ): Response {
		return $this->request( 'POST', '/sites', $body, false );
	}

	/**
	 * @param string $state The plugin's state for the return.
	 */
	public function connect( string $state ): Response {
		return $this->request( 'POST', $this->site_path( '/connect' ), array( 'state' => $state ) );
	}

	public function token(): Response {
		return $this->request( 'POST', $this->site_path( '/token' ), array() );
	}

	public function status(): Response {
		return $this->request( 'GET', $this->site_path( '' ), null );
	}

	/**
	 * @param int $timeout Seconds; uninstall uses a shorter one.
	 */
	public function delete( int $timeout = self::TIMEOUT ): Response {
		return $this->request( 'DELETE', $this->site_path( '' ), null, true, $timeout );
	}

	/**
	 * @param array<mixed>|null $body    Encoded as JSON; null sends no body.
	 */
	private function request( string $method, string $path, ?array $body, bool $signed = true, int $timeout = self::TIMEOUT ): Response {
		$raw     = null === $body ? '' : (string) wp_json_encode( array() === $body ? new \stdClass() : $body );
		$headers = array( 'Accept' => 'application/json' );
		if ( null !== $body ) {
			$headers['Content-Type'] = 'application/json';
		}
		if ( $signed ) {
			$headers[ Signature::SITE_HEADER ] = $this->site_id;
			$headers[ Signature::HEADER ]      = Signature::sign( $this->secret, $raw, time() );
		}
		$args = array(
			'method'      => $method,
			'timeout'     => $timeout,
			'redirection' => 0,
			'user-agent'  => 'upgeoseo-inventory-sync-for-square/' . self::version(),
			'headers'     => $headers,
		);
		if ( null !== $body ) {
			$args['body'] = $raw;
		}

		$started      = microtime( true );
		$raw_response = wp_remote_request( $this->base_url . $path, $args );
		if ( is_wp_error( $raw_response ) ) {
			$response = new Response( Response::NETWORK, 0, array(), '', $this->mask( $raw_response->get_error_message() ) );
			$this->report( $method, $path, $response, $started );
			return $response;
		}
		$status   = (int) wp_remote_retrieve_response_code( $raw_response );
		$decoded  = json_decode( (string) wp_remote_retrieve_body( $raw_response ), true );
		$decoded  = is_array( $decoded ) ? $decoded : array();
		$code     = isset( $decoded['code'] ) && is_string( $decoded['code'] ) ? sanitize_key( $decoded['code'] ) : '';
		$message  = isset( $decoded['message'] ) && is_scalar( $decoded['message'] ) ? $this->mask( (string) $decoded['message'] ) : '';
		$response = new Response( Response::kind_of( $status ), $status, $decoded, $code, $message );
		$this->report( $method, $path, $response, $started );
		return $response;
	}

	/**
	 * @param float    $started  microtime( true ) before the request.
	 */
	private function report( string $method, string $path, Response $response, float $started ): void {
		if ( ! has_action( 'upgeoseo_sq_api_call' ) ) {
			return;
		}
		do_action(
			'upgeoseo_sq_api_call',
			array(
				'service'       => 'backend',
				'method'        => $method,
				'path'          => '' === $this->site_id ? $path : str_replace( '/sites/' . rawurlencode( $this->site_id ), '/sites/{site}', $path ),
				'status'        => $response->status(),
				'kind'          => $response->kind(),
				'code'          => $response->code(),
				'message'       => $response->message(),
				'duration_ms'   => (int) round( ( microtime( true ) - $started ) * 1000 ),
				'request_body'  => '',
				'response_body' => '',
			)
		);
	}

	private static function version(): string {
		return defined( 'UPGEOSEO_SQ_VERSION' ) ? (string) constant( 'UPGEOSEO_SQ_VERSION' ) : 'uninstall';
	}

	private function site_path( string $suffix ): string {
		return '/sites/' . rawurlencode( $this->site_id ) . $suffix;
	}

	/**
	 * @param string $text A message from the backend or the HTTP API.
	 */
	private function mask( string $text ): string {
		if ( '' === $text ) {
			return $text;
		}
		$text  = '' === $this->secret ? $text : str_replace( $this->secret, '••••', $text );
		$token = ConnectionStore::token();
		if ( null !== $token && '' !== $token['token'] ) {
			$text = str_replace( $token['token'], '••••' . substr( $token['token'], -4 ), $text );
		}
		return $text;
	}
}
