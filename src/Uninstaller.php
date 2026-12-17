<?php

namespace UPGeoSEO\Square;

use UPGeoSEO\Square\Backend\Client;
use UPGeoSEO\Square\Connection\ConnectionStore;

defined( 'ABSPATH' ) || exit;

final class Uninstaller {

	const REVOKE_TIMEOUT = 5;

	public static function run(): void {
		if ( ! is_multisite() ) {
			self::clean_site();
			return;
		}
		$site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);
		foreach ( $site_ids as $site_id ) {
			switch_to_blog( (int) $site_id );
			self::clean_site();
			restore_current_blog();
		}
		self::clean_network();
	}

	private static function clean_site(): void {
		self::revoke();
		self::delete_options();
		self::delete_meta();
		self::delete_actions();
		foreach ( Lifecycle::scheduled_hooks() as $hook ) {
			wp_unschedule_hook( $hook );
		}
	}

	private static function revoke(): void {
		$site_id = ConnectionStore::site_id();
		$secret  = ConnectionStore::secret();
		if ( null === $site_id || null === $secret ) {
			return;
		}
		Client::create( $site_id, $secret )->delete( self::REVOKE_TIMEOUT );
	}

	private static function delete_options(): void {
		global $wpdb;
		$prefix   = Lifecycle::PREFIX;
		$prefixes = array(
			$prefix,
			'_transient_' . $prefix,
			'_transient_timeout_' . $prefix,
			'_site_transient_' . $prefix,
			'_site_transient_timeout_' . $prefix,
		);
		foreach ( $prefixes as $option_prefix ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time uninstall cleanup; no API lists options by prefix. #83
			$names = $wpdb->get_col(
				$wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $option_prefix ) . '%' )
			);
			foreach ( $names as $name ) {
				delete_option( $name );
			}
		}
	}

	private static function delete_meta(): void {
		global $wpdb;
		foreach ( array( Lifecycle::PREFIX, Lifecycle::HIDDEN_PREFIX ) as $prefix ) {
			$like = $wpdb->esc_like( $prefix ) . '%';

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time uninstall cleanup; no API lists meta keys by prefix. #83
			$post_keys = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $like ) );
			foreach ( $post_keys as $key ) {
				delete_post_meta_by_key( $key );
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time uninstall cleanup; no API lists meta keys by prefix. #83
			$term_keys = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->termmeta} WHERE meta_key LIKE %s", $like ) );
			foreach ( $term_keys as $key ) {
				delete_metadata( 'term', 0, $key, '', true );
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time uninstall cleanup; no API lists meta keys by prefix. #83
			$user_keys = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $like ) );
			foreach ( $user_keys as $key ) {
				delete_metadata( 'user', 0, $key, '', true );
			}

			$orders_meta = $wpdb->prefix . 'wc_orders_meta';
			if ( self::table_exists( $orders_meta ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time uninstall cleanup of WooCommerce's order meta table. #83
				$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key LIKE %s', $orders_meta, $like ) );
			}

			$item_meta = $wpdb->prefix . 'woocommerce_order_itemmeta';
			if ( self::table_exists( $item_meta ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time uninstall cleanup of WooCommerce's order item meta table. #83
				$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key LIKE %s', $item_meta, $like ) );
			}
		}
	}

	private static function delete_actions(): void {
		global $wpdb;
		$actions = $wpdb->prefix . 'actionscheduler_actions';
		$groups  = $wpdb->prefix . 'actionscheduler_groups';
		$logs    = $wpdb->prefix . 'actionscheduler_logs';
		if ( ! self::table_exists( $actions ) || ! self::table_exists( $groups ) ) {
			return;
		}
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), Lifecycle::GROUP );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time uninstall cleanup of Action Scheduler's tables. #83
		$group_id = $wpdb->get_var( $wpdb->prepare( 'SELECT group_id FROM %i WHERE slug = %s', $groups, Lifecycle::GROUP ) );
		if ( null === $group_id ) {
			return;
		}
		if ( self::table_exists( $logs ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- As above. #83
			$wpdb->query( $wpdb->prepare( 'DELETE l FROM %i l JOIN %i a ON a.action_id = l.action_id WHERE a.group_id = %d', $logs, $actions, (int) $group_id ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- As above. #83
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE group_id = %d', $actions, (int) $group_id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- As above. #83
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE group_id = %d', $groups, (int) $group_id ) );
	}

	private static function clean_network(): void {
		global $wpdb;
		$network_id = get_current_network_id();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time uninstall cleanup; no API lists network options by prefix. #83
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT meta_key FROM {$wpdb->sitemeta} WHERE site_id = %d AND ( meta_key LIKE %s OR meta_key LIKE %s OR meta_key LIKE %s )",
				$network_id,
				$wpdb->esc_like( Lifecycle::PREFIX ) . '%',
				$wpdb->esc_like( '_site_transient_' . Lifecycle::PREFIX ) . '%',
				$wpdb->esc_like( '_site_transient_timeout_' . Lifecycle::PREFIX ) . '%'
			)
		);
		foreach ( $names as $name ) {
			delete_network_option( $network_id, $name );
		}
	}

	private static function table_exists( string $table ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema check during uninstall. #83
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}
}
