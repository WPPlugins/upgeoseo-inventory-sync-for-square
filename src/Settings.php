<?php

namespace UPGeoSEO\Square;

defined( 'ABSPATH' ) || exit;

final class Settings {

	const OPTION = 'upgeoseo_sq_settings';

	/**
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'log_bodies'   => false,
			'location_id'  => '',
			'sync_enabled' => false,
			'buffer'       => 0,
		);
	}

	public static function log_bodies(): bool {
		return true === self::get()['log_bodies'];
	}

	public static function set_log_bodies( bool $on ): void {
		$settings               = self::get();
		$settings['log_bodies'] = $on;
		update_option( self::OPTION, $settings );
	}

	const MAX_BUFFER = 999;

	public static function sync_enabled(): bool {
		return true === self::get()['sync_enabled'];
	}

	public static function buffer(): int {
		return min( self::MAX_BUFFER, max( 0, (int) self::get()['buffer'] ) );
	}

	public static function set_sync( bool $enabled, int $buffer ): void {
		$settings                 = self::get();
		$settings['sync_enabled'] = $enabled;
		$settings['buffer']       = min( self::MAX_BUFFER, max( 0, $buffer ) );
		update_option( self::OPTION, $settings );
	}

	public static function location_id(): string {
		$id = self::get()['location_id'];
		return is_string( $id ) ? $id : '';
	}

	public static function set_location_id( string $location_id ): void {
		$settings                = self::get();
		$settings['location_id'] = $location_id;
		update_option( self::OPTION, $settings );
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function get(): array {
		$stored = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
	}
}
