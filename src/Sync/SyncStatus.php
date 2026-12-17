<?php

namespace UPGeoSEO\Square\Sync;

defined( 'ABSPATH' ) || exit;

final class SyncStatus {

	const OPTION = 'upgeoseo_sq_sync_status';

	const MAP_OPTION = 'upgeoseo_sq_sync_map';

	/**
	 * @return array{outcomes: array<string, int>, matched_at: int, full_at: int, poll_at: int, poll_from: int, failed_writes: int, last_error: array{at?: int, job?: string, code?: string}}
	 */
	public static function get(): array {
		$stored   = get_option( self::OPTION, array() );
		$stored   = is_array( $stored ) ? $stored : array();
		$outcomes = array();
		foreach ( Meta::outcomes() as $outcome ) {
			$outcomes[ $outcome ] = (int) ( $stored['outcomes'][ $outcome ] ?? 0 );
		}
		$error = isset( $stored['last_error']['job'] ) && is_array( $stored['last_error'] ) ? array(
			'at'   => (int) ( $stored['last_error']['at'] ?? 0 ),
			'job'  => (string) $stored['last_error']['job'],
			'code' => (string) ( $stored['last_error']['code'] ?? '' ),
		) : array();
		return array(
			'outcomes'      => $outcomes,
			'matched_at'    => (int) ( $stored['matched_at'] ?? 0 ),
			'full_at'       => (int) ( $stored['full_at'] ?? 0 ),
			'poll_at'       => (int) ( $stored['poll_at'] ?? 0 ),
			'poll_from'     => (int) ( $stored['poll_from'] ?? 0 ),
			'failed_writes' => (int) ( $stored['failed_writes'] ?? 0 ),
			'last_error'    => $error,
		);
	}

	/**
	 * @param string $code Why it failed, such as square_rate_limited.
	 */
	public static function record_error( string $job, string $code ): void {
		self::update(
			array(
				'last_error' => array(
					'at'   => time(),
					'job'  => $job,
					'code' => $code,
				),
			)
		);
	}

	public static function last_success_at(): int {
		$status = self::get();
		return max( $status['full_at'], $status['poll_from'] );
	}

	/**
	 * @param array<string, mixed> $fields Fields.
	 */
	public static function update( array $fields ): void {
		$status = array_merge( self::get(), $fields );
		if ( false === get_option( self::OPTION ) ) {
			add_option( self::OPTION, $status, '', false );
			return;
		}
		update_option( self::OPTION, $status, false );
	}

	/**
	 * @return array<string, int>
	 */
	public static function map(): array {
		$map = get_option( self::MAP_OPTION, array() );
		return is_array( $map ) ? array_map( 'intval', $map ) : array();
	}

	/**
	 * @param array<string, int> $map Variation id → product id.
	 */
	public static function save_map( array $map ): void {
		if ( false === get_option( self::MAP_OPTION ) ) {
			add_option( self::MAP_OPTION, $map, '', false );
			return;
		}
		update_option( self::MAP_OPTION, $map, false );
	}
}
