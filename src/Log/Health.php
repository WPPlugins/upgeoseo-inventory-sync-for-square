<?php

namespace UPGeoSEO\Square\Log;

defined( 'ABSPATH' ) || exit;

final class Health {

	const OPTION = 'upgeoseo_sq_health';

	const HOURS = 24;

	public static function hook(): void {
		add_action( CallLog::ACTION, array( self::class, 'record' ) );
	}

	/**
	 * @param mixed $call The call, as the clients pass it.
	 */
	public static function record( $call ): void {
		if ( ! is_array( $call ) ) {
			return;
		}
		$call   = CallLog::normalize( $call );
		$health = self::get();
		$hour   = gmdate( 'Y-m-d\TH' );
		$bucket = $health['hours'][ $hour ] ?? array(
			'ok'           => 0,
			'failed'       => 0,
			'rate_limited' => 0,
		);
		if ( 'ok' === $call['kind'] ) {
			++$bucket['ok'];
			$health['last_ok_at'] = time();
		} else {
			++$bucket['failed'];
			if ( 'rate_limited' === $call['kind'] ) {
				++$bucket['rate_limited'];
			}
			$health['last_failure'] = array(
				'at'      => time(),
				'service' => $call['service'],
				'method'  => $call['method'],
				'path'    => $call['path'],
				'status'  => $call['status'],
				'kind'    => $call['kind'],
				'code'    => $call['code'],
				'message' => $call['message'],
			);
		}
		$health['hours'][ $hour ] = $bucket;
		$health['hours']          = self::recent( $health['hours'] );
		update_option( self::OPTION, $health, false );
	}

	/**
	 * @return array{last_ok_at: int, last_failure: array<string, mixed>, hours: array<string, array{ok: int, failed: int, rate_limited: int}>}
	 */
	public static function get(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$hours  = array();
		foreach ( isset( $stored['hours'] ) && is_array( $stored['hours'] ) ? $stored['hours'] : array() as $hour => $counts ) {
			$counts                  = is_array( $counts ) ? $counts : array();
			$hours[ (string) $hour ] = array(
				'ok'           => (int) ( $counts['ok'] ?? 0 ),
				'failed'       => (int) ( $counts['failed'] ?? 0 ),
				'rate_limited' => (int) ( $counts['rate_limited'] ?? 0 ),
			);
		}
		return array(
			'last_ok_at'   => (int) ( $stored['last_ok_at'] ?? 0 ),
			'last_failure' => isset( $stored['last_failure'] ) && is_array( $stored['last_failure'] ) ? $stored['last_failure'] : array(),
			'hours'        => self::recent( $hours ),
		);
	}

	/**
	 * @return array{ok: int, failed: int, rate_limited: int}
	 */
	public static function totals(): array {
		$totals = array(
			'ok'           => 0,
			'failed'       => 0,
			'rate_limited' => 0,
		);
		foreach ( self::get()['hours'] as $counts ) {
			foreach ( $totals as $field => $total ) {
				$totals[ $field ] = $total + $counts[ $field ];
			}
		}
		return $totals;
	}

	/**
	 * @param array<string, array{ok: int, failed: int, rate_limited: int}> $hours Buckets by hour (Y-m-d\TH, UTC).
	 * @return array<string, array{ok: int, failed: int, rate_limited: int}>
	 */
	private static function recent( array $hours ): array {
		$oldest = gmdate( 'Y-m-d\TH', time() - ( self::HOURS - 1 ) * HOUR_IN_SECONDS );
		return array_filter(
			$hours,
			static function ( $hour ) use ( $oldest ): bool {
				return strcmp( (string) $hour, $oldest ) >= 0;
			},
			ARRAY_FILTER_USE_KEY
		);
	}
}
