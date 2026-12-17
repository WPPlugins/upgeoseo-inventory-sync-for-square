<?php

namespace UPGeoSEO\Square\Sync;

use UPGeoSEO\Square\Lifecycle;
use UPGeoSEO\Square\Settings;

defined( 'ABSPATH' ) || exit;

final class Scheduler {

	const FULL = 'upgeoseo_sq_sync_full';

	const COUNTS = 'upgeoseo_sq_sync_counts';

	const MATCH = 'upgeoseo_sq_match';

	const POLL_SECONDS = 300;

	const NIGHTLY = '03:10';

	const SIGNAL_ARGS = array( 'trigger' => 'signal' );

	public static function hook(): void {
		add_action( self::FULL, array( StockSync::class, 'run_full' ) );
		add_action( self::COUNTS, array( StockSync::class, 'run_counts' ) );
		add_action( self::MATCH, array( Matcher::class, 'run_action' ) );
		add_action( Writer::HOOK, array( Writer::class, 'run' ) );
		FullRun::hook();
		add_action( 'upgeoseo_sq_signal', array( self::class, 'on_signal' ), 10, 2 );
		add_action( 'admin_init', array( self::class, 'ensure_recurring' ) );
	}

	/**
	 * @param mixed $types        Event types.
	 * @param mixed $location_ids Location ids.
	 */
	public static function on_signal( $types, $location_ids ): void {
		if ( ! Settings::sync_enabled() || ! is_array( $types ) ) {
			return;
		}
		$location = Settings::location_id();
		if ( in_array( 'inventory.count.updated', $types, true ) && is_array( $location_ids ) && in_array( $location, $location_ids, true ) ) {
			self::enqueue_once( self::COUNTS, self::SIGNAL_ARGS );
		}
		if ( in_array( 'catalog.version.updated', $types, true ) ) {
			self::enqueue_once( self::MATCH, array() );
		}
	}

	public static function enabled(): void {
		self::enqueue_once( self::FULL, array() );
		self::ensure_recurring();
	}

	public static function disabled(): void {
		FullRun::stop();
		if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}
		foreach ( array( self::FULL, self::COUNTS, self::MATCH, FullRun::HOOK ) as $hook ) {
			as_unschedule_all_actions( $hook );
		}
	}

	public static function run_now(): void {
		self::enqueue_once( self::FULL, array() );
	}

	/**
	 * @param string $job StockSync::LOCK_FULL or Matcher::LOCK.
	 */
	public static function again( string $job ): void {
		self::enqueue_once( Matcher::LOCK === $job ? self::MATCH : self::FULL, array() );
	}

	public static function ensure_recurring(): void {
		if ( ! Settings::sync_enabled() || ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}
		if ( ! as_has_scheduled_action( self::COUNTS, array(), Lifecycle::GROUP ) ) {
			as_schedule_recurring_action( time() + self::POLL_SECONDS, self::POLL_SECONDS, self::COUNTS, array(), Lifecycle::GROUP );
		}
		if ( ! as_has_scheduled_action( self::FULL, array( 'trigger' => 'nightly' ), Lifecycle::GROUP ) ) {
			as_schedule_recurring_action( self::next_nightly(), DAY_IN_SECONDS, self::FULL, array( 'trigger' => 'nightly' ), Lifecycle::GROUP );
		}
	}

	public static function next_nightly(): int {
		$zone = wp_timezone();
		$next = new \DateTimeImmutable( 'today ' . self::NIGHTLY, $zone );
		if ( $next->getTimestamp() <= time() ) {
			$next = $next->modify( '+1 day' );
		}
		return $next->getTimestamp();
	}

	/**
	 * @param array<string, mixed> $args Args.
	 */
	private static function enqueue_once( string $hook, array $args ): void {
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}
		if ( ! as_has_scheduled_action( $hook, $args, Lifecycle::GROUP ) ) {
			as_enqueue_async_action( $hook, $args, Lifecycle::GROUP );
		}
	}
}
