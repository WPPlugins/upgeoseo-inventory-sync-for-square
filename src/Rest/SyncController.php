<?php

namespace UPGeoSEO\Square\Rest;

use UPGeoSEO\Square\Connection\ConnectionStore;
use UPGeoSEO\Square\Settings;
use UPGeoSEO\Square\Sync\Scheduler;
use UPGeoSEO\Square\Sync\SyncStatus;
use UPGeoSEO\Square\Sync\WebSales;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

final class SyncController {

	const RUN_LOCK = 'upgeoseo_sq_sync_run_lock';

	const RUN_LOCK_SECONDS = 60;

	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	public static function routes(): void {
		$manage = array( ConnectionController::class, 'can_manage' );
		register_rest_route(
			ConnectionController::ROUTE_NAMESPACE,
			'/sync',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'get' ),
					'permission_callback' => $manage,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( self::class, 'save' ),
					'permission_callback' => $manage,
					'args'                => array(
						'sync_enabled' => array(
							'type'     => 'boolean',
							'required' => true,
						),
						'buffer'       => array(
							'type'     => 'integer',
							'required' => true,
							'minimum'  => 0,
							'maximum'  => Settings::MAX_BUFFER,
						),
					),
				),
			)
		);
		register_rest_route(
			ConnectionController::ROUTE_NAMESPACE,
			'/sync/run',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'run' ),
				'permission_callback' => $manage,
			)
		);
	}

	public static function get(): WP_REST_Response {
		return new WP_REST_Response( self::state() );
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public static function save( WP_REST_Request $request ) {
		$enabled = (bool) $request->get_param( 'sync_enabled' );
		$buffer  = (int) $request->get_param( 'buffer' );
		if ( $enabled && ( ConnectionStore::CONNECTED !== ConnectionStore::state() || '' === Settings::location_id() ) ) {
			return new WP_Error(
				'upgeoseo_sq_sync_needs_location',
				__( 'Connect Square and choose a location before turning the sync on.', 'upgeoseo-inventory-sync-for-square' ),
				array( 'status' => 400 )
			);
		}
		if ( $enabled && ! self::stock_management() ) {
			return new WP_Error(
				'upgeoseo_sq_sync_needs_stock',
				__( 'Turn on WooCommerce’s stock management first: tick “Enable stock management” under WooCommerce → Settings → Products → Inventory.', 'upgeoseo-inventory-sync-for-square' ),
				array( 'status' => 400 )
			);
		}
		$was = Settings::sync_enabled();
		Settings::set_sync( $enabled, $buffer );
		if ( $enabled && ! $was ) {
			Scheduler::enabled();
		} elseif ( ! $enabled && $was ) {
			Scheduler::disabled();
		}
		return new WP_REST_Response( self::state() );
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public static function run() {
		if ( ! Settings::sync_enabled() ) {
			return new WP_Error( 'upgeoseo_sq_sync_off', __( 'Turn the sync on first.', 'upgeoseo-inventory-sync-for-square' ), array( 'status' => 400 ) );
		}
		if ( false !== get_transient( self::RUN_LOCK ) ) {
			return new WP_Error( 'upgeoseo_sq_too_soon', __( 'A sync was started less than a minute ago.', 'upgeoseo-inventory-sync-for-square' ), array( 'status' => 429 ) );
		}
		set_transient( self::RUN_LOCK, 1, self::RUN_LOCK_SECONDS );
		Scheduler::run_now();
		return new WP_REST_Response( self::state() );
	}

	public static function stock_management(): bool {
		return 'yes' === get_option( 'woocommerce_manage_stock' );
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function state(): array {
		$status = SyncStatus::get();
		$iso    = static function ( int $time ): ?string {
			return $time > 0 ? gmdate( 'c', $time ) : null;
		};
		return array(
			'sync_enabled'      => Settings::sync_enabled(),
			'buffer'            => Settings::buffer(),
			'can_enable'        => ConnectionStore::CONNECTED === ConnectionStore::state() && '' !== Settings::location_id() && self::stock_management(),
			'stock_management'  => self::stock_management(),
			'outcomes'          => $status['outcomes'],
			'matched_at'        => $iso( $status['matched_at'] ),
			'full_at'           => $iso( $status['full_at'] ),
			'poll_at'           => $iso( $status['poll_at'] ),
			'failed_writes'     => $status['failed_writes'],
			'needs_write_scope' => ConnectionStore::CONNECTED === ConnectionStore::state() && ! WebSales::has_write_scope(),
		);
	}
}
