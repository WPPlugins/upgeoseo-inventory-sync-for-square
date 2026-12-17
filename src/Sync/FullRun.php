<?php

namespace UPGeoSEO\Square\Sync;

use UPGeoSEO\Square\Lifecycle;
use UPGeoSEO\Square\Log\Context;
use UPGeoSEO\Square\Settings;

defined( 'ABSPATH' ) || exit;

final class FullRun {

	const OPTION = 'upgeoseo_sq_full_run';

	const AGAIN_OPTION = 'upgeoseo_sq_full_again';

	const HOOK = 'upgeoseo_sq_sync_step';

	const INDEX_PREFIX = 'upgeoseo_sq_full_index_';

	const MAP_PREFIX = 'upgeoseo_sq_full_map_';

	const LOCK = StockSync::LOCK_FULL;

	const IDLE    = 'idle';
	const RUNNING = 'running';
	const DONE    = 'done';
	const FAILED  = 'failed';
	const STOPPED = 'stopped';

	const CATALOG = 'catalog';
	const MATCH   = 'match';
	const COUNTS  = 'counts';

	const STEP_PAGES = 5;

	const STEP_SECONDS = 10;

	const STALE_SECONDS = 300;

	public static function hook(): void {
		add_action( self::HOOK, array( self::class, 'run_action' ) );
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'run'          => '',
			'job'          => StockSync::LOCK_FULL,
			'status'       => self::IDLE,
			'phase'        => self::CATALOG,
			'cursor'       => '',
			'after'        => 0,
			'offset'       => 0,
			'pages'        => 0,
			'variations'   => 0,
			'products'     => 0,
			'counted'      => 0,
			'outcomes'     => array_fill_keys( Meta::outcomes(), 0 ),
			'index_chunks' => 0,
			'map_chunks'   => 0,
			'started_at'   => 0,
			'updated_at'   => 0,
			'finished_at'  => 0,
			'code'         => '',
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function stored(): array {
		wp_cache_delete( self::OPTION, 'options' );
		$stored = get_option( self::OPTION, array() );
		$state  = array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
		foreach ( array( 'after', 'offset', 'pages', 'variations', 'products', 'counted', 'index_chunks', 'map_chunks', 'started_at', 'updated_at', 'finished_at' ) as $field ) {
			$state[ $field ] = (int) $state[ $field ];
		}
		foreach ( array( 'run', 'job', 'status', 'phase', 'cursor', 'code' ) as $field ) {
			$state[ $field ] = (string) $state[ $field ];
		}
		$outcomes = array_fill_keys( Meta::outcomes(), 0 );
		foreach ( array_keys( $outcomes ) as $outcome ) {
			$outcomes[ $outcome ] = (int) ( is_array( $state['outcomes'] ) ? ( $state['outcomes'][ $outcome ] ?? 0 ) : 0 );
		}
		$state['outcomes'] = $outcomes;
		return $state;
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function state(): array {
		$state = self::stored();
		if ( self::RUNNING === $state['status'] && ! self::active( $state ) ) {
			$state['status'] = self::FAILED;
			$state['code']   = 'interrupted';
		}
		return $state;
	}

	/**
	 * @param array<string, mixed>|null $state The stored state, or null to read it.
	 */
	public static function active( ?array $state = null ): bool {
		$state = $state ?? self::stored();
		return self::alive( $state ) || ( self::RUNNING === $state['status'] && Lock::held( self::LOCK ) );
	}

	/**
	 * @param string $job        StockSync::LOCK_FULL, or Matcher::LOCK for a catalog signal's match.
	 * @param bool   $background Whether Action Scheduler runs it.
	 * @return string started, kept (the start waits for the active run), busy (WP-CLI only) or off.
	 */
	public static function start( string $job, bool $background = true ): string {
		if ( ! Settings::sync_enabled() ) {
			return 'off';
		}
		$job = Matcher::LOCK === $job ? Matcher::LOCK : StockSync::LOCK_FULL;
		if ( self::active() || ! Lock::acquire( self::LOCK ) ) {
			return self::keep( $job, $background );
		}
		try {
			$state = self::stored();
			if ( self::alive( $state ) ) {
				return self::keep( $job, $background );
			}
			self::clear();
			$state = array_merge(
				self::defaults(),
				array(
					'run'        => wp_generate_password( 12, false ),
					'job'        => $job,
					'status'     => self::RUNNING,
					'started_at' => time(),
				)
			);
			self::save( $state );
			if ( $background ) {
				self::step_locked( true );
			}
			return 'started';
		} finally {
			Lock::release( self::LOCK );
		}
	}

	/**
	 * @param string        $job      StockSync::LOCK_FULL or Matcher::LOCK.
	 * @param callable|null $progress Called with the stored state after each step.
	 * @return array{ok: bool, code: string}|null Null when the sync is off or another run is active.
	 */
	public static function run_to_end( string $job, ?callable $progress = null ): ?array {
		if ( 'started' !== self::start( $job, false ) ) {
			return null;
		}
		$busy = 0;
		do {
			$outcome = self::step( false );
			if ( 'busy' === $outcome && $busy < 25 ) {
				++$busy;
				usleep( 200000 );
				continue;
			}
			if ( null !== $progress ) {
				$progress( self::stored() );
			}
		} while ( in_array( $outcome, array( 'next', 'busy' ), true ) && $busy < 25 );
		$state = self::stored();
		return array(
			'ok'   => self::DONE === $state['status'],
			'code' => self::DONE === $state['status'] ? '' : ( '' !== $state['code'] ? $state['code'] : $outcome ),
		);
	}

	/**
	 * @param mixed $run The run id it was queued for.
	 */
	public static function run_action( $run = '' ): void {
		$state = self::stored();
		if ( self::RUNNING !== $state['status'] || '' === $state['run'] || ! is_string( $run ) || $state['run'] !== $run ) {
			return;
		}
		self::step( true );
	}

	/**
	 * @param bool $background Whether Action Scheduler runs it: then the time budget applies and the next step is queued.
	 * @return string next, done, failed, stopped, busy (another step holds the lock) or stale (no run).
	 */
	public static function step( bool $background ): string {
		if ( ! Lock::acquire( self::LOCK ) ) {
			return 'busy';
		}
		try {
			return self::step_locked( $background );
		} finally {
			Lock::release( self::LOCK );
		}
	}

	public static function stop(): void {
		$state = self::stored();
		if ( self::RUNNING === $state['status'] ) {
			self::halt( $state );
		}
		delete_option( self::AGAIN_OPTION );
	}

	/**
	 * @param bool $background Whether Action Scheduler runs it.
	 * @return string next, done, failed, stopped or stale.
	 */
	private static function step_locked( bool $background ): string {
		$state = self::stored();
		if ( self::RUNNING !== $state['status'] ) {
			return 'stale';
		}
		if ( ! Settings::sync_enabled() ) {
			self::halt( $state );
			return self::STOPPED;
		}
		$state = Context::with(
			$state['job'],
			0,
			static function () use ( $state, $background ): array {
				return self::work( $state, $background );
			}
		);
		if ( self::RUNNING === $state['status'] ) {
			self::save( $state );
			if ( $background ) {
				self::schedule( $state['run'] );
			}
			return 'next';
		}
		self::end( $state );
		return $state['status'];
	}

	/**
	 * @param array<string, mixed> $state      The run.
	 * @param bool                 $background Whether the time budget applies.
	 * @return array<string, mixed> The run afterwards.
	 */
	private static function work( array $state, bool $background ): array {
		$began   = microtime( true );
		$limit   = self::step_pages();
		$seconds = $background ? self::step_seconds() : null;
		$index   = null;
		$entries = array();
		$pairs   = array();
		for ( $pages = 0; self::RUNNING === $state['status']; $pages++ ) {
			if ( $pages > 0 && ( $pages >= $limit || ( null !== $seconds && microtime( true ) - $began >= $seconds ) ) ) {
				break;
			}
			if ( self::CATALOG === $state['phase'] ) {
				$state = self::catalog_page( $state, $entries );
			} elseif ( self::MATCH === $state['phase'] ) {
				$index = $index ?? self::index( $state );
				$state = self::match_page( $state, $index, $pairs );
			} else {
				$state = self::counts_page( $state );
			}
		}
		if ( self::RUNNING === $state['status'] ) {
			$state = self::store( $state, self::CATALOG === $state['phase'] ? $entries : $pairs );
		}
		return $state;
	}

	/**
	 * @param array<string, mixed>  $state The run.
	 * @param array<string, string> $found The step's entries so far.
	 * @return array<string, mixed>
	 */
	private static function catalog_page( array $state, array &$found ): array {
		if ( $state['pages'] >= Catalog::MAX_PAGES ) {
			return self::fail( $state, Catalog::INCOMPLETE );
		}
		$read = Catalog::page( (string) $state['cursor'] );
		if ( ! $read['ok'] ) {
			return self::fail( $state, $read['code'] );
		}
		++$state['pages'];
		$state['variations'] += $read['variations'];
		$state['cursor']      = $read['cursor'];
		$found                = Catalog::merge( $found, $read['entries'] );
		if ( '' === $read['cursor'] ) {
			$state          = self::store( $state, $found );
			$found          = array();
			$state['phase'] = self::MATCH;
			$state['after'] = 0;
		}
		return $state;
	}

	/**
	 * @param array<string, mixed>  $state The run.
	 * @param array<string, string> $index The whole catalog index.
	 * @param array<string, int>    $found The step's matched pairs so far.
	 * @return array<string, mixed>
	 */
	private static function match_page( array $state, array $index, array &$found ): array {
		$page               = Matcher::page( (int) $state['after'], Matcher::page_size(), $index );
		$state['after']     = $page['last'];
		$state['products'] += $page['checked'];
		foreach ( $page['outcomes'] as $outcome => $count ) {
			$state['outcomes'][ $outcome ] += $count;
		}
		foreach ( $page['map'] as $variation => $product_id ) {
			$found[ (string) $variation ] = $product_id;
		}
		if ( ! $page['more'] ) {
			$state = self::store( $state, $found );
			$found = array();
			Matcher::finish( self::stored_map( $state ), $state['outcomes'] );
			self::clear();
			$state['phase']        = self::COUNTS;
			$state['offset']       = 0;
			$state['index_chunks'] = 0;
			$state['map_chunks']   = 0;
		}
		return $state;
	}

	/**
	 * @param array<string, mixed> $state The run.
	 * @return array<string, mixed>
	 */
	private static function counts_page( array $state ): array {
		$map = SyncStatus::map();
		$ids = array_slice( array_map( 'strval', array_keys( $map ) ), (int) $state['offset'], StockSync::counts_size() );
		if ( array() !== $ids ) {
			$read = StockSync::count_page( Settings::location_id(), $ids, $map );
			if ( ! $read['ok'] ) {
				return self::fail( $state, $read['code'] );
			}
			$state['offset']  += count( $ids );
			$state['counted'] += count( $ids );
		}
		if ( $state['offset'] < count( $map ) ) {
			return $state;
		}
		$status               = SyncStatus::get();
		$state['status']      = self::DONE;
		$state['finished_at'] = time();
		SyncStatus::update(
			array(
				'full_at'   => time(),
				'poll_from' => max( $status['poll_from'], (int) $state['started_at'] ),
			)
		);
		return $state;
	}

	/**
	 * @param array<string, mixed> $state The run.
	 * @param array<string, mixed> $found The findings.
	 * @return array<string, mixed>
	 */
	private static function store( array $state, array $found ): array {
		if ( array() === $found ) {
			return $state;
		}
		if ( self::CATALOG === $state['phase'] ) {
			update_option( self::INDEX_PREFIX . $state['index_chunks'], $found, false );
			++$state['index_chunks'];
		} elseif ( self::MATCH === $state['phase'] ) {
			update_option( self::MAP_PREFIX . $state['map_chunks'], $found, false );
			++$state['map_chunks'];
		}
		return $state;
	}

	/**
	 * @param array<string, mixed> $state The run.
	 * @return array<string, string>
	 */
	private static function index( array $state ): array {
		$index = array();
		for ( $chunk = 0; $chunk < $state['index_chunks']; $chunk++ ) {
			$entries = get_option( self::INDEX_PREFIX . $chunk, array() );
			$index   = Catalog::merge( $index, is_array( $entries ) ? $entries : array() );
		}
		return $index;
	}

	/**
	 * @param array<string, mixed> $state The run.
	 * @return array<string, int>
	 */
	private static function stored_map( array $state ): array {
		$map = array();
		for ( $chunk = 0; $chunk < $state['map_chunks']; $chunk++ ) {
			$pairs = get_option( self::MAP_PREFIX . $chunk, array() );
			foreach ( is_array( $pairs ) ? $pairs : array() as $variation => $product_id ) {
				$map[ (string) $variation ] = (int) $product_id;
			}
		}
		return $map;
	}

	/**
	 * @param array<string, mixed> $state The run.
	 * @param string               $code  The failure, such as square_server_error.
	 * @return array<string, mixed>
	 */
	private static function fail( array $state, string $code ): array {
		$state['status']      = self::FAILED;
		$state['code']        = $code;
		$state['finished_at'] = time();
		return $state;
	}

	/**
	 * @param array<string, mixed> $state The run, done or failed.
	 */
	private static function end( array $state ): void {
		self::save( $state );
		self::clear();
		if ( self::FAILED === $state['status'] ) {
			StockSync::finish(
				$state['job'],
				array(
					'ok'   => false,
					'code' => $state['code'],
				)
			);
		}
		$again = get_option( self::AGAIN_OPTION, '' );
		if ( is_string( $again ) && '' !== $again ) {
			delete_option( self::AGAIN_OPTION );
			Scheduler::again( $again );
		}
	}

	/**
	 * @param array<string, mixed> $state The run.
	 */
	private static function halt( array $state ): void {
		$state['status']      = self::STOPPED;
		$state['finished_at'] = time();
		self::save( $state );
		self::clear();
	}

	/**
	 * @param bool   $background Whether Action Scheduler asked.
	 */
	private static function keep( string $job, bool $background ): string {
		if ( ! $background ) {
			return 'busy';
		}
		if ( StockSync::LOCK_FULL !== get_option( self::AGAIN_OPTION, '' ) ) {
			update_option( self::AGAIN_OPTION, $job, false );
		}
		return 'kept';
	}

	/**
	 * @param array<string, mixed> $state The stored state.
	 */
	private static function alive( array $state ): bool {
		if ( self::RUNNING !== $state['status'] ) {
			return false;
		}
		return self::pending() || time() - (int) $state['updated_at'] < self::STALE_SECONDS;
	}

	private static function clear(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The run's own options, found by prefix; each goes through delete_option(). #83
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( self::INDEX_PREFIX ) . '%', $wpdb->esc_like( self::MAP_PREFIX ) . '%' ) );
		foreach ( is_array( $names ) ? $names : array() as $name ) {
			delete_option( (string) $name );
		}
	}

	/**
	 * @param array<string, mixed> $state The run.
	 */
	private static function save( array $state ): void {
		$state['updated_at'] = time();
		update_option( self::OPTION, $state, false );
	}

	private static function schedule( string $run ): void {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HOOK, array( $run ), Lifecycle::GROUP );
		}
	}

	private static function pending(): bool {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return false;
		}
		return array() !== as_get_scheduled_actions(
			array(
				'hook'     => self::HOOK,
				'group'    => Lifecycle::GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 1,
			),
			'ids'
		);
	}

	private static function step_pages(): int {
		/**
		 * @param mixed $pages Default 5.
		 */
		return max( 1, min( 20, (int) apply_filters( 'upgeoseo_sq_sync_step_pages', self::STEP_PAGES ) ) );
	}

	private static function step_seconds(): int {
		/**
		 * @param mixed $seconds Default 10.
		 */
		return max( 0, min( 20, (int) apply_filters( 'upgeoseo_sq_sync_step_seconds', self::STEP_SECONDS ) ) );
	}
}
