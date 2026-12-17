<?php

namespace UPGeoSEO\Square\Rest;

use UPGeoSEO\Square\Admin\Labels;
use UPGeoSEO\Square\Connection\ConnectionStore;
use UPGeoSEO\Square\Lifecycle;
use UPGeoSEO\Square\Log\Health;
use UPGeoSEO\Square\Settings;
use UPGeoSEO\Square\Sync\FailedWrites;
use UPGeoSEO\Square\Sync\FullRun;
use UPGeoSEO\Square\Sync\SyncStatus;
use UPGeoSEO\Square\Sync\Writer;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

final class HealthController {

	const LIST_LIMIT = 20;

	const COUNT_LIMIT = 1000;

	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	public static function routes(): void {
		register_rest_route(
			ConnectionController::ROUTE_NAMESPACE,
			'/health',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'get' ),
				'permission_callback' => array( ConnectionController::class, 'can_manage' ),
			)
		);
	}

	public static function get(): WP_REST_Response {
		return new WP_REST_Response( self::report() );
	}

	/**
	 * @return array{
	 *     connection: string,
	 *     log_bodies: bool,
	 *     calls: array{
	 *         last_ok_at: string|null,
	 *         last_failure: array{at: string|null, service: string, service_label: string, method: string, path: string, status: int, kind: string, code: string, message: string, label: string}|null,
	 *         last_24h: array{ok: int, failed: int, rate_limited: int, error_rate: float|int}
	 *     },
	 *     sync: array{
	 *         enabled: bool,
	 *         last_success_at: string|null,
	 *         last_full_at: string|null,
	 *         last_poll_at: string|null,
	 *         last_error: array{at: string|null, job: string, job_label: string, code: string, label: string}|null,
	 *         full_run: array{status: string, job: string, job_label: string, phase: string, variations: int, products: int, counted: int, started_at: string|null, finished_at: string|null, code: string, label: string}
	 *     },
	 *     products: array<string, int>,
	 *     writes: array{queued: int, failed: int},
	 *     queue: array{pending: int, failed: int},
	 *     needs_attention: array<int, array<string, mixed>>
	 * }
	 */
	public static function report(): array {
		$health = Health::get();
		$totals = Health::totals();
		$calls  = $totals['ok'] + $totals['failed'];
		$status = SyncStatus::get();
		$failed = $health['last_failure'];
		$error  = $status['last_error'];
		return array(
			'connection'      => ConnectionStore::state(),
			'log_bodies'      => Settings::log_bodies(),
			'calls'           => array(
				'last_ok_at'   => self::iso( $health['last_ok_at'] ),
				'last_failure' => array() === $failed ? null : array(
					'at'            => self::iso( (int) ( $failed['at'] ?? 0 ) ),
					'service'       => (string) ( $failed['service'] ?? '' ),
					'service_label' => Labels::service( (string) ( $failed['service'] ?? '' ) ),
					'method'        => (string) ( $failed['method'] ?? '' ),
					'path'          => (string) ( $failed['path'] ?? '' ),
					'status'        => (int) ( $failed['status'] ?? 0 ),
					'kind'          => (string) ( $failed['kind'] ?? '' ),
					'code'          => (string) ( $failed['code'] ?? '' ),
					'message'       => (string) ( $failed['message'] ?? '' ),
					'label'         => Labels::call_failure( (string) ( $failed['service'] ?? '' ), (string) ( $failed['kind'] ?? '' ) ),
				),
				'last_24h'     => array(
					'ok'           => $totals['ok'],
					'failed'       => $totals['failed'],
					'rate_limited' => $totals['rate_limited'],
					'error_rate'   => $calls > 0 ? round( $totals['failed'] / $calls, 4 ) : 0,
				),
			),
			'sync'            => array(
				'enabled'         => Settings::sync_enabled(),
				'last_success_at' => self::iso( SyncStatus::last_success_at() ),
				'last_full_at'    => self::iso( $status['full_at'] ),
				'last_poll_at'    => self::iso( $status['poll_at'] ),
				'last_error'      => array() === $error ? null : array(
					'at'        => self::iso( (int) ( $error['at'] ?? 0 ) ),
					'job'       => (string) ( $error['job'] ?? '' ),
					'job_label' => Labels::job( (string) ( $error['job'] ?? '' ) ),
					'code'      => (string) ( $error['code'] ?? '' ),
					'label'     => Labels::sync_error( (string) ( $error['code'] ?? '' ) ),
				),
				'full_run'        => self::full_run(),
			),
			'products'        => $status['outcomes'],
			'writes'          => array(
				'queued' => self::count_actions( \ActionScheduler_Store::STATUS_PENDING, Writer::HOOK ),
				'failed' => $status['failed_writes'],
			),
			'queue'           => array(
				'pending' => self::count_actions( \ActionScheduler_Store::STATUS_PENDING ),
				'failed'  => self::count_actions( \ActionScheduler_Store::STATUS_FAILED ),
			),
			'needs_attention' => self::needs_attention(),
		);
	}

	/**
	 * @return array{status: string, job: string, job_label: string, phase: string, variations: int, products: int, counted: int, started_at: string|null, finished_at: string|null, code: string, label: string}
	 */
	public static function full_run(): array {
		$state = FullRun::state();
		$code  = (string) $state['code'];
		return array(
			'status'      => '' === $state['run'] ? FullRun::IDLE : (string) $state['status'],
			'job'         => (string) $state['job'],
			'job_label'   => Labels::job( (string) $state['job'] ),
			'phase'       => (string) $state['phase'],
			'variations'  => (int) $state['variations'],
			'products'    => (int) $state['products'],
			'counted'     => (int) $state['counted'],
			'started_at'  => self::iso( (int) $state['started_at'] ),
			'finished_at' => self::iso( (int) $state['finished_at'] ),
			'code'        => $code,
			'label'       => '' === $code ? '' : Labels::sync_error( $code ),
		);
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public static function needs_attention(): array {
		$orders = wc_get_orders(
			array(
				'limit'        => self::LIST_LIMIT,
				'orderby'      => 'ID',
				'order'        => 'DESC',
				'type'         => 'shop_order',
				'status'       => array_keys( wc_get_order_statuses() ),
				'meta_key'     => FailedWrites::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- the health card's bounded list. #83
				'meta_compare' => 'EXISTS',
			)
		);
		$rows   = array();
		foreach ( is_array( $orders ) ? $orders : array() as $order ) {
			$writes = array();
			foreach ( FailedWrites::get( $order ) as $write ) {
				$product  = wc_get_product( $write['product_id'] );
				$writes[] = array(
					'key'           => $write['key'],
					'item_id'       => $write['item_id'],
					'product_id'    => $write['product_id'],
					'product_name'  => $product instanceof \WC_Product ? $product->get_name() : '#' . $write['product_id'],
					'quantity'      => $write['quantity'],
					'kind'          => $write['kind'],
					'kind_label'    => Labels::kind( $write['kind'] ),
					'attempts'      => $write['attempts'],
					'failure'       => $write['failure'],
					'failure_label' => Labels::failure( $write['failure'] ),
					'code'          => $write['code'],
					'message'       => $write['message'],
					'failed_at'     => self::iso( $write['failed_at'] ),
				);
			}
			if ( array() === $writes ) {
				continue;
			}
			$rows[] = array(
				'id'       => $order->get_id(),
				'number'   => (string) $order->get_order_number(),
				'edit_url' => $order->get_edit_order_url(),
				'writes'   => $writes,
			);
		}
		return $rows;
	}

	private static function count_actions( string $status, string $hook = '' ): int {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return 0;
		}
		$query = array(
			'group'    => Lifecycle::GROUP,
			'status'   => $status,
			'per_page' => self::COUNT_LIMIT,
		);
		if ( '' !== $hook ) {
			$query['hook'] = $hook;
		}
		return count( as_get_scheduled_actions( $query, 'ids' ) );
	}

	private static function iso( int $time ): ?string {
		return $time > 0 ? gmdate( 'c', $time ) : null;
	}
}
