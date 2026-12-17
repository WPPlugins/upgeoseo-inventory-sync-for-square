<?php

namespace UPGeoSEO\Square\Rest;

use UPGeoSEO\Square\Admin\Labels;
use UPGeoSEO\Square\Connection\ConnectionStore;
use UPGeoSEO\Square\Import\Import;
use UPGeoSEO\Square\Settings;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

final class ImportController {

	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	public static function routes(): void {
		$manage = array( ConnectionController::class, 'can_manage' );
		register_rest_route(
			ConnectionController::ROUTE_NAMESPACE,
			'/import',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'get' ),
					'permission_callback' => $manage,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( self::class, 'post' ),
					'permission_callback' => $manage,
					'args'                => array(
						'action' => array(
							'type'     => 'string',
							'required' => true,
							'enum'     => array( 'preview', 'start', 'cancel' ),
						),
					),
				),
			)
		);
	}

	public static function get(): WP_REST_Response {
		return new WP_REST_Response( self::view( Import::state() ) );
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public static function post( WP_REST_Request $request ) {
		$action = (string) $request->get_param( 'action' );
		if ( 'cancel' === $action ) {
			$state = Import::cancel();
		} else {
			$state = Import::start( 'preview' === $action ? Import::PREVIEW : Import::IMPORT );
		}
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		return new WP_REST_Response( self::view( $state ) );
	}

	/**
	 * @param array<string, mixed> $state Import::state().
	 * @return array<string, mixed>
	 */
	public static function view( array $state ): array {
		$store      = (string) get_woocommerce_currency();
		$currencies = array_map( 'strval', $state['currencies'] );

		$blocker = Import::blocker();
		return array(
			'connection'         => ConnectionStore::state(),
			'status'             => (string) $state['status'],
			'mode'               => (string) $state['mode'],
			'phase'              => (string) $state['phase'],
			'active'             => Import::active(),
			'can_start'          => '' === $blocker,
			'blocker'            => $blocker,
			'sync_enabled'       => Settings::sync_enabled(),
			'variations_scanned' => (int) $state['variations_scanned'],
			'variations_done'    => (int) $state['variations_done'],
			'items_done'         => (int) $state['items_done'],
			'created'            => (int) $state['created'],
			'products'           => (int) $state['products'],
			'matched'            => (int) $state['matched'],
			'skipped'            => (int) $state['skipped'],
			'reasons'            => self::labelled( $state['reasons'], array( Labels::class, 'import_reason' ) ),
			'notes'              => self::labelled(
				$state['notes'],
				static function ( string $code ) use ( $currencies, $store ): string {
					return Labels::import_note( $code, $currencies, $store );
				}
			),
			'currencies'         => $currencies,
			'store_currency'     => $store,
			'skipped_rows'       => self::skipped_rows( $state['skipped_rows'] ),
			'images'             => array(
				'downloaded' => (int) $state['images_downloaded'],
				'reused'     => (int) $state['images_reused'],
				'skipped'    => (int) $state['images_skipped'],
				'queued'     => (int) $state['images_queued'],
				'done'       => (int) $state['images_done'],
			),
			'image_reasons'      => self::labelled( $state['image_reasons'], array( Labels::class, 'import_image_reason' ) ),
			'categories'         => array(
				'created' => (int) $state['categories_created'],
				'reused'  => (int) $state['categories_reused'],
				'skipped' => (int) $state['categories_skipped'],
			),
			'category_reasons'   => self::labelled( $state['category_reasons'], array( Labels::class, 'import_category_reason' ) ),
			'started_at'         => self::iso( (int) $state['started_at'] ),
			'finished_at'        => self::iso( (int) $state['finished_at'] ),
			'last_error'         => self::last_error( $state['last_error'] ),
		);
	}

	/**
	 * @param array<mixed>             $counts Reason → count.
	 * @param callable(string): string $label  The reason's label.
	 * @return array<int, array{code: string, label: string, count: int}>
	 */
	private static function labelled( array $counts, callable $label ): array {
		$rows = array();
		foreach ( $counts as $code => $count ) {
			$rows[] = array(
				'code'  => (string) $code,
				'label' => (string) $label( (string) $code ),
				'count' => (int) $count,
			);
		}
		return $rows;
	}

	private static function iso( int $time ): ?string {
		return $time > 0 ? gmdate( 'c', $time ) : null;
	}

	/**
	 * @param array<mixed> $rows The import's skipped rows.
	 * @return array<int, array{item: string, variation: string, sku: string, reason: string, label: string}>
	 */
	private static function skipped_rows( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'item'      => (string) ( $row['item'] ?? '' ),
				'variation' => (string) ( $row['variation'] ?? '' ),
				'sku'       => (string) ( $row['sku'] ?? '' ),
				'reason'    => (string) ( $row['reason'] ?? '' ),
				'label'     => Labels::import_reason( (string) ( $row['reason'] ?? '' ) ),
			);
		}
		return $out;
	}

	/**
	 * @param array<mixed> $error The import's last error.
	 * @return array{code: string, label: string, square_code: string, message: string, at: string|null}|null
	 */
	private static function last_error( array $error ): ?array {
		if ( array() === $error ) {
			return null;
		}
		return array(
			'code'        => (string) ( $error['code'] ?? '' ),
			'label'       => Labels::import_error( (string) ( $error['code'] ?? '' ) ),
			'square_code' => (string) ( $error['square_code'] ?? '' ),
			'message'     => (string) ( $error['message'] ?? '' ),
			'at'          => self::iso( (int) ( $error['at'] ?? 0 ) ),
		);
	}
}
