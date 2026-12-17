<?php

namespace UPGeoSEO\Square\Rest;

use UPGeoSEO\Square\Connection\ConnectionStore;
use UPGeoSEO\Square\Connection\Connector;
use UPGeoSEO\Square\Settings;
use UPGeoSEO\Square\Square\Locations;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

final class ConnectionController {

	const ROUTE_NAMESPACE = 'upgeoseo-sq/v1';

	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	public static function routes(): void {
		$manage = array( self::class, 'can_manage' );
		self::connection_routes( $manage );
		self::settings_routes( $manage );
	}

	/**
	 * @param callable $manage Permission callback.
	 */
	private static function connection_routes( callable $manage ): void {
		register_rest_route(
			self::ROUTE_NAMESPACE,
			'/connection',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'get' ),
					'permission_callback' => $manage,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( self::class, 'connect' ),
					'permission_callback' => $manage,
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( self::class, 'disconnect' ),
					'permission_callback' => $manage,
					'args'                => array(
						'local' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
			)
		);
		register_rest_route(
			self::ROUTE_NAMESPACE,
			'/connection/complete',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'complete' ),
				'permission_callback' => $manage,
				'args'                => array(
					'result' => array(
						'type'     => 'string',
						'enum'     => array( 'connected', 'error' ),
						'required' => true,
					),
					'state'  => array(
						'type'     => 'string',
						'required' => true,
					),
					'code'   => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);
		register_rest_route(
			self::ROUTE_NAMESPACE,
			'/connection/recheck',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'recheck' ),
				'permission_callback' => $manage,
			)
		);
	}

	/**
	 * @param callable $manage Permission callback.
	 */
	private static function settings_routes( callable $manage ): void {
		register_rest_route(
			self::ROUTE_NAMESPACE,
			'/locations',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'locations' ),
				'permission_callback' => $manage,
			)
		);
		register_rest_route(
			self::ROUTE_NAMESPACE,
			'/settings',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'save_settings' ),
				'permission_callback' => $manage,
				'args'                => array(
					'location_id' => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'log_bodies'  => array(
						'type' => 'boolean',
					),
				),
			)
		);
	}

	public static function can_manage(): bool {
		return current_user_can( 'manage_woocommerce' );
	}

	public static function get(): WP_REST_Response {
		return new WP_REST_Response( self::state() );
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public static function connect() {
		$result = Connector::start( get_current_user_id() );
		if ( ! $result['ok'] ) {
			return self::error( $result );
		}
		return new WP_REST_Response( array( 'authorize_url' => $result['authorize_url'] ) );
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public static function complete( WP_REST_Request $request ) {
		$result = Connector::complete(
			get_current_user_id(),
			(string) $request->get_param( 'result' ),
			(string) $request->get_param( 'state' ),
			(string) $request->get_param( 'code' )
		);
		return $result['ok'] ? new WP_REST_Response( self::state() ) : self::error( $result );
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public static function recheck() {
		$result = Connector::recheck();
		return $result['ok'] ? new WP_REST_Response( self::state() ) : self::error( $result );
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public static function disconnect( WP_REST_Request $request ) {
		$result = Connector::disconnect( (bool) $request->get_param( 'local' ) );
		if ( ! $result['ok'] ) {
			return self::error( $result );
		}
		return new WP_REST_Response( array_merge( self::state(), array( 'needs_square' => $result['needs_square'] ) ) );
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public static function locations() {
		$active = Locations::active();
		if ( ! $active['response']->is_ok() ) {
			return self::error(
				array(
					'code'   => 'square_' . $active['response']->kind(),
					'square' => $active['response']->to_array(),
				)
			);
		}
		return new WP_REST_Response(
			array(
				'locations'   => $active['locations'],
				'location_id' => Settings::location_id(),
			)
		);
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public static function save_settings( WP_REST_Request $request ) {
		$location   = $request->get_param( 'location_id' );
		$log_bodies = $request->get_param( 'log_bodies' );
		if ( null === $location && null === $log_bodies ) {
			return new WP_Error(
				'upgeoseo_sq_nothing_to_save',
				__( 'Nothing to save.', 'upgeoseo-inventory-sync-for-square' ),
				array( 'status' => 400 )
			);
		}
		if ( null !== $location ) {
			$result = Locations::choose( (string) $location );
			if ( ! $result['ok'] ) {
				return self::error(
					array(
						'code'   => $result['code'],
						'square' => $result['response']->to_array(),
					)
				);
			}
		}
		if ( null !== $log_bodies ) {
			Settings::set_log_bodies( (bool) $log_bodies );
		}
		return new WP_REST_Response( self::state() );
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function state(): array {
		return array(
			'connection'  => ConnectionStore::view(),
			'location_id' => Settings::location_id(),
			'log_bodies'  => Settings::log_bodies(),
			'sends'       => array(
				'site_url'       => home_url( '/' ),
				'return_url'     => Connector::return_url(),
				'plugin_version' => UPGEOSEO_SQ_VERSION,
			),
		);
	}

	/**
	 * @param array<string, mixed> $result Connector or Locations result.
	 */
	private static function error( array $result ): WP_Error {
		$code = isset( $result['code'] ) && is_string( $result['code'] ) ? $result['code'] : 'unknown';
		$data = array(
			'status' => self::status_for( $code ),
			'reason' => $code,
		);
		foreach ( array( 'offer_local', 'backend', 'square', 'square_code' ) as $field ) {
			if ( isset( $result[ $field ] ) ) {
				$data[ $field ] = $result[ $field ];
			}
		}
		return new WP_Error( 'upgeoseo_sq_' . $code, Messages::for_code( $code ), $data );
	}

	private static function status_for( string $code ): int {
		if ( 'too_soon' === $code ) {
			return 429;
		}
		if ( in_array( $code, array( 'not_connected', 'needs_reconnect' ), true ) ) {
			return 409;
		}
		if ( 0 === strpos( $code, 'backend_' ) || 0 === strpos( $code, 'square_' ) || in_array( $code, array( 'foreign_authorize_url', 'token_unavailable' ), true ) ) {
			return 502;
		}
		return 400;
	}
}
