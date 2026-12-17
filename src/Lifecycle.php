<?php

namespace UPGeoSEO\Square;

defined( 'ABSPATH' ) || exit;

final class Lifecycle {

	const PREFIX = 'upgeoseo_sq_';

	const HIDDEN_PREFIX = '_upgeoseo_sq_';

	const GROUP = 'upgeoseo-sq';

	public static function activate(): void {
		add_option( Settings::OPTION, Settings::defaults() );
	}

	public static function deactivate(): void {
		Import\Import::cancel_on_deactivate();
		Sync\FailedWrites::keep_queued();
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), self::GROUP );
		}
		foreach ( self::scheduled_hooks() as $hook ) {
			wp_unschedule_hook( $hook );
		}
	}

	/**
	 * @return string[]
	 */
	public static function scheduled_hooks(): array {
		$hooks = array();
		foreach ( _get_cron_array() as $events ) {
			foreach ( array_keys( $events ) as $hook ) {
				$hook = (string) $hook;
				if ( 0 === strncmp( $hook, self::PREFIX, strlen( self::PREFIX ) ) ) {
					$hooks[ $hook ] = true;
				}
			}
		}
		return array_keys( $hooks );
	}
}
