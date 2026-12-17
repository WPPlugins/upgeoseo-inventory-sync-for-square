<?php

namespace UPGeoSEO\Square\Sync;

defined( 'ABSPATH' ) || exit;

final class Lock {

	const PREFIX = 'upgeoseo_sq_lock_';

	const SECONDS = 300;

	public static function acquire( string $kind ): bool {
		global $wpdb;
		$name = self::PREFIX . $kind;
		$now  = time();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The insert is the lock; no options API call is atomic. #83
		if ( 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'off' )", $name, (string) $now ) ) ) {
			return true;
		}
		$taken = self::taken_at( $name );
		if ( null === $taken || $taken > $now - self::SECONDS ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare-and-set on the lock's row. #83
		return 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", (string) $now, $name, (string) $taken ) );
	}

	public static function release( string $kind ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The lock's own row; see acquire(). #83
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", self::PREFIX . $kind ) );
	}

	public static function held( string $kind ): bool {
		$taken = self::taken_at( self::PREFIX . $kind );
		return null !== $taken && $taken > time() - self::SECONDS;
	}

	private static function taken_at( string $name ): ?int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The lock's own row; see acquire(). #83
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name ) );
		return null === $value ? null : (int) $value;
	}
}
