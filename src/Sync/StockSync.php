<?php

namespace UPGeoSEO\Square\Sync;

use UPGeoSEO\Square\Connection\ConnectionStore;
use UPGeoSEO\Square\Log\CallLog;
use UPGeoSEO\Square\Log\Context;
use UPGeoSEO\Square\Settings;
use UPGeoSEO\Square\Square\Api;
use UPGeoSEO\Square\Square\Client;
use UPGeoSEO\Square\Square\Response;

defined( 'ABSPATH' ) || exit;

final class StockSync {

	const LOCK_FULL = 'full';

	const LOCK_COUNTS = 'counts';

	const OVERLAP = 60;

	const MAX_PAGES = 100;

	const TOO_MANY = 'square_too_many_changes';

	public static function run_full(): void {
		FullRun::start( self::LOCK_FULL );
	}

	public static function run_counts(): void {
		self::run_job( self::LOCK_COUNTS );
	}

	/**
	 * @param string $job self::LOCK_FULL or self::LOCK_COUNTS.
	 * @return array{ok: bool, code: string}|null Null when the sync is off or another run holds the lock.
	 */
	public static function run_job( string $job ): ?array {
		if ( self::LOCK_FULL === $job ) {
			return FullRun::run_to_end( self::LOCK_FULL );
		}
		if ( ! Settings::sync_enabled() || ! Lock::acquire( $job ) ) {
			return null;
		}
		try {
			$result = Context::with(
				$job,
				0,
				static function () use ( $job ): array {
					$result = self::poll();
					self::finish( $job, $result );
					return $result;
				}
			);
		} finally {
			Lock::release( $job );
		}
		return $result;
	}

	/**
	 * @param array{ok: bool, code: string} $result The run's result.
	 */
	public static function finish( string $job, array $result ): void {
		if ( $result['ok'] ) {
			return;
		}
		SyncStatus::record_error( $job, $result['code'] );
		CallLog::decision( 'error', sprintf( 'The %1$s run failed: %2$s. The next run tries again.', $job, $result['code'] ) );
	}

	/**
	 * @return array{ok: bool, code: string} The code `busy` while another run is active, `sync_off` with the sync off.
	 */
	public static function full(): array {
		$result = FullRun::run_to_end( self::LOCK_FULL );
		if ( null !== $result ) {
			return $result;
		}
		return array(
			'ok'   => false,
			'code' => Settings::sync_enabled() ? 'busy' : 'sync_off',
		);
	}

	/**
	 * @return array{ok: bool, code: string}
	 */
	public static function count_all(): array {
		$location = Settings::location_id();
		$map      = SyncStatus::map();
		foreach ( array_chunk( array_keys( $map ), self::counts_size() ) as $ids ) {
			$read = self::count_page( $location, $ids, $map );
			if ( ! $read['ok'] ) {
				return $read;
			}
		}
		SyncStatus::update( array( 'full_at' => time() ) );
		return array(
			'ok'   => true,
			'code' => '',
		);
	}

	/**
	 * @param string[]           $ids      Variation ids, at most Client::PAGE_SIZE.
	 * @param array<string, int> $map      Variation id → product id.
	 * @return array{ok: bool, code: string}
	 */
	public static function count_page( string $location, array $ids, array $map ): array {
		$read   = self::read( $location, $ids, '' );
		$counts = $read['counts'];
		if ( $read['ok'] ) {
			foreach ( $ids as $variation ) {
				if ( ! isset( $counts[ $variation ] ) ) {
					$counts[ $variation ] = 0;
				}
			}
		}
		self::apply_counts( $counts, $map, $read['times'] );
		self::free_memory();
		return array(
			'ok'   => $read['ok'],
			'code' => $read['code'],
		);
	}

	/**
	 * @return int<1, 1000>
	 */
	public static function counts_size(): int {
		return max( 1, min( Client::PAGE_SIZE, (int) apply_filters( 'upgeoseo_sq_sync_page_size', Client::PAGE_SIZE, 'counts' ) ) );
	}

	public static function free_memory(): void {
		if ( function_exists( 'wp_cache_supports' ) && function_exists( 'wp_cache_flush_runtime' ) && wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
	}

	/**
	 * @return array{ok: bool, code: string}
	 */
	public static function poll(): array {
		$started = time();
		$status  = SyncStatus::get();
		$from    = $status['poll_from'] > 0 ? $status['poll_from'] - self::OVERLAP : $started - DAY_IN_SECONDS;
		$map     = SyncStatus::map();
		$read    = self::read( Settings::location_id(), array(), gmdate( 'Y-m-d\TH:i:s\Z', $from ) );
		self::apply_counts( array_intersect_key( $read['counts'], $map ), $map, $read['times'] );
		$fields = array( 'poll_at' => $started );
		if ( $read['ok'] ) {
			$fields['poll_from'] = $started;
		} elseif ( self::TOO_MANY === $read['code'] ) {
			Scheduler::run_now();
		}
		SyncStatus::update( $fields );
		return array(
			'ok'   => $read['ok'],
			'code' => $read['code'],
		);
	}

	/**
	 * @param int    $in_stock      Square's IN_STOCK at the chosen location.
	 * @param string $calculated_at The count's calculated_at (Client::calculated_at()), or '' for none.
	 */
	public static function apply( int $product_id, int $in_stock, string $calculated_at = '' ): void {
		$product = wc_get_product( $product_id );
		if ( ! $product instanceof \WC_Product || '' === Meta::variation_id( $product ) ) {
			return;
		}
		$applied = (string) $product->get_meta( Meta::COUNTED_AT );
		if ( '' !== $calculated_at && $calculated_at < $applied ) {
			return;
		}
		$stamp = '' !== $calculated_at && $calculated_at !== $applied;
		if ( $stamp ) {
			$product->update_meta_data( Meta::COUNTED_AT, $calculated_at );
		}
		$target = self::target( $in_stock, Meta::pending( $product ) );
		if ( true !== $product->get_manage_stock( 'edit' ) ) {
			$product->set_manage_stock( true );
			$product->set_stock_quantity( $target );
			$product->save();
			return;
		}
		if ( $stamp ) {
			$product->save_meta_data();
		}
		if ( (int) $product->get_stock_quantity( 'edit' ) !== $target ) {
			wc_update_product_stock( $product, $target, 'set' );
		}
	}

	/**
	 * @param int $in_stock Square's IN_STOCK at the chosen location.
	 * @param int $pending  The product's web-sold units not yet written to Square.
	 */
	public static function target( int $in_stock, int $pending = 0 ): int {
		return max( 0, $in_stock - Settings::buffer() - $pending );
	}

	/**
	 * @param string[] $ids      Variation ids.
	 * @return array{ok: bool, response: Response|null, counts: array<string, int>, times: array<string, string>} The
	 *         failed answer when a read failed; times holds the calculated_at of the counts Square returned.
	 */
	public static function counts_for( string $location, array $ids ): array {
		$counts = array();
		$times  = array();
		foreach ( array_chunk( array_values( array_unique( $ids ) ), Client::PAGE_SIZE ) as $chunk ) {
			$read = self::read( $location, $chunk, '' );
			if ( ! $read['ok'] ) {
				return array(
					'ok'       => false,
					'response' => $read['response'],
					'counts'   => array(),
					'times'    => array(),
				);
			}
			foreach ( $chunk as $variation ) {
				$counts[ $variation ] = $read['counts'][ $variation ] ?? 0;
				if ( isset( $read['times'][ $variation ] ) ) {
					$times[ $variation ] = $read['times'][ $variation ];
				}
			}
		}
		return array(
			'ok'       => true,
			'response' => null,
			'counts'   => $counts,
			'times'    => $times,
		);
	}

	/**
	 * @param int[] $product_ids Product ids.
	 * @return string read, failed (the read failed; what complete pages gave is applied) or skipped (no request).
	 */
	public static function refresh( array $product_ids ): string {
		$location = Settings::location_id();
		if ( ! Settings::sync_enabled() || '' === $location || ConnectionStore::CONNECTED !== ConnectionStore::state() ) {
			return 'skipped';
		}
		$map = array();
		foreach ( array_unique( array_map( 'intval', $product_ids ) ) as $product_id ) {
			$product   = wc_get_product( $product_id );
			$variation = $product instanceof \WC_Product ? Meta::variation_id( $product ) : '';
			if ( '' !== $variation ) {
				$map[ $variation ] = $product_id;
			}
		}
		if ( array() === $map ) {
			return 'skipped';
		}
		$seen  = array();
		$times = array();
		foreach ( array_chunk( array_keys( $map ), Client::PAGE_SIZE ) as $ids ) {
			$read = self::read( $location, $ids, '' );
			if ( ! $read['ok'] ) {
				self::apply_counts( $seen, $map, $times );
				return 'failed';
			}
			foreach ( $ids as $variation ) {
				$seen[ $variation ] = $read['counts'][ $variation ] ?? 0;
				if ( isset( $read['times'][ $variation ] ) ) {
					$times[ $variation ] = $read['times'][ $variation ];
				}
			}
		}
		self::apply_counts( $seen, $map, $times );
		return 'read';
	}

	/**
	 * @param array<string, int>    $counts Variation id → IN_STOCK.
	 * @param array<string, int>    $map    Variation id → product id.
	 * @param array<string, string> $times  Variation id → calculated_at, for the counts Square returned.
	 */
	private static function apply_counts( array $counts, array $map, array $times ): void {
		foreach ( $counts as $variation => $quantity ) {
			if ( isset( $map[ $variation ] ) ) {
				self::apply( $map[ $variation ], $quantity, $times[ $variation ] ?? '' );
			}
		}
	}

	/**
	 * @param string[] $ids           Variation ids (at most Client::PAGE_SIZE), or none.
	 * @return array{ok: bool, code: string, counts: array<string, int>, times: array<string, string>, response: Response|null}
	 *         The failed answer in response; times holds each count's calculated_at (Client::calculated_at()) when it
	 *         has one.
	 */
	private static function read( string $location, array $ids, string $updated_after ): array {
		$counts = array();
		$times  = array();
		$cursor = '';
		for ( $page = 0; $page < self::MAX_PAGES; $page++ ) {
			$response = Api::call(
				static function ( Client $client ) use ( $location, $ids, $updated_after, $cursor ): Response {
					return $client->counts( $location, $ids, $updated_after, $cursor );
				}
			);
			if ( ! $response->is_ok() ) {
				return array(
					'ok'       => false,
					'code'     => 'square_' . $response->kind(),
					'counts'   => $counts,
					'times'    => $times,
					'response' => $response,
				);
			}
			$body = $response->body();
			foreach ( isset( $body['counts'] ) && is_array( $body['counts'] ) ? $body['counts'] : array() as $count ) {
				if ( is_array( $count ) && 'IN_STOCK' === ( $count['state'] ?? '' ) && is_string( $count['catalog_object_id'] ?? null ) && ( $count['location_id'] ?? '' ) === $location ) {
					$counts[ $count['catalog_object_id'] ] = (int) floor( (float) ( $count['quantity'] ?? 0 ) );
					$time                                  = Client::calculated_at( $count );
					if ( '' !== $time ) {
						$times[ $count['catalog_object_id'] ] = $time;
					}
				}
			}
			$cursor = isset( $body['cursor'] ) && is_string( $body['cursor'] ) ? $body['cursor'] : '';
			if ( '' === $cursor ) {
				break;
			}
		}
		return array(
			'ok'       => '' === $cursor,
			'code'     => '' === $cursor ? '' : self::TOO_MANY,
			'counts'   => $counts,
			'times'    => $times,
			'response' => null,
		);
	}
}
