<?php

namespace UPGeoSEO\Square\Import;

use UPGeoSEO\Square\Connection\ConnectionStore;
use UPGeoSEO\Square\Lifecycle;
use UPGeoSEO\Square\Log\CallLog;
use UPGeoSEO\Square\Log\Context;
use UPGeoSEO\Square\Settings;
use UPGeoSEO\Square\Square\Api;
use UPGeoSEO\Square\Square\Client;
use UPGeoSEO\Square\Square\Response;
use UPGeoSEO\Square\Sync\Lock;
use UPGeoSEO\Square\Sync\StockSync;
use UPGeoSEO\Square\Sync\SyncStatus;
use UPGeoSEO\Square\Sync\Writer;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class Import {

	const OPTION = 'upgeoseo_sq_import';

	const SKUS_OPTION = 'upgeoseo_sq_import_skus';

	const HOOK = 'upgeoseo_sq_import';

	const JOB = 'import';

	const ITEM_META = '_upgeoseo_sq_item_id';

	const IMPORT  = 'import';
	const PREVIEW = 'preview';

	const IDLE      = 'idle';
	const RUNNING   = 'running';
	const DONE      = 'done';
	const CANCELLED = 'cancelled';
	const FAILED    = 'failed';

	const SCAN   = 'scan';
	const ITEMS  = 'items';
	const IMAGES = 'images';

	const PAGE_SIZE = 100;

	const STALE_SECONDS = 300;

	const MAX_SKIPPED_ROWS = 50;

	const SCOPES = array( 'ITEMS_READ', 'INVENTORY_READ' );

	const RETRYABLE = array( Response::NETWORK, Response::SERVER_ERROR, Response::RATE_LIMITED );

	public static function hook(): void {
		add_action( self::HOOK, array( self::class, 'run_action' ) );
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'run'                => '',
			'mode'               => self::IMPORT,
			'status'             => self::IDLE,
			'phase'              => self::SCAN,
			'cursor'             => '',
			'attempt'            => 1,
			'variations_scanned' => 0,
			'variations_done'    => 0,
			'items_done'         => 0,
			'duplicates'         => array(),
			'created'            => 0,
			'products'           => 0,
			'matched'            => 0,
			'skipped'            => 0,
			'reasons'            => array(),
			'notes'              => array(),
			'currencies'         => array(),
			'skipped_rows'       => array(),
			'images_queued'      => 0,
			'images_done'        => 0,
			'images_downloaded'  => 0,
			'images_reused'      => 0,
			'images_skipped'     => 0,
			'image_reasons'      => array(),
			'categories_created' => 0,
			'categories_reused'  => 0,
			'categories_skipped' => 0,
			'category_reasons'   => array(),
			'category_seen'      => array(),
			'category_tree'      => array(),
			'started_at'         => 0,
			'updated_at'         => 0,
			'finished_at'        => 0,
			'last_error'         => array(),
		);
	}

	const COUNTERS = array( 'attempt', 'variations_scanned', 'variations_done', 'items_done', 'created', 'products', 'matched', 'skipped', 'images_queued', 'images_done', 'images_downloaded', 'images_reused', 'images_skipped', 'categories_created', 'categories_reused', 'categories_skipped', 'started_at', 'updated_at', 'finished_at' );

	const LISTS = array( 'duplicates', 'reasons', 'notes', 'currencies', 'skipped_rows', 'image_reasons', 'category_reasons', 'category_seen', 'category_tree', 'last_error' );

	/**
	 * @return array<string, mixed>
	 */
	public static function stored(): array {
		wp_cache_delete( self::OPTION, 'options' );
		$stored = get_option( self::OPTION, array() );
		$state  = array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
		foreach ( self::COUNTERS as $field ) {
			$state[ $field ] = (int) $state[ $field ];
		}
		foreach ( self::LISTS as $field ) {
			$state[ $field ] = is_array( $state[ $field ] ) ? $state[ $field ] : array();
		}
		return $state;
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function state(): array {
		$state = self::stored();
		if ( self::RUNNING === $state['status'] && ! self::active( $state ) ) {
			$state['status']     = self::FAILED;
			$state['last_error'] = array(
				'code'        => 'interrupted',
				'square_code' => '',
				'message'     => '',
				'at'          => $state['updated_at'],
			);
		}
		return $state;
	}

	/**
	 * @param array<string, mixed>|null $state The stored state, or null to read it.
	 */
	public static function active( ?array $state = null ): bool {
		$state = $state ?? self::stored();
		if ( self::RUNNING !== $state['status'] ) {
			return false;
		}
		return self::pending() || Lock::held( self::JOB ) || time() - (int) $state['updated_at'] < self::STALE_SECONDS;
	}

	/**
	 * @return string[]
	 */
	public static function missing_scopes(): array {
		$scopes = ConnectionStore::view()['scopes'] ?? array();
		$scopes = is_array( $scopes ) ? $scopes : array();
		return array_values( array_diff( self::SCOPES, $scopes ) );
	}

	public static function blocker(): string {
		if ( ConnectionStore::CONNECTED !== ConnectionStore::state() ) {
			return 'not_connected';
		}
		if ( '' === Settings::location_id() ) {
			return 'no_location';
		}
		if ( array() !== self::missing_scopes() ) {
			return 'needs_scope';
		}
		return self::active() ? 'running' : '';
	}

	/**
	 * @param string $mode self::IMPORT or self::PREVIEW.
	 * @return array<string, mixed>|WP_Error The state.
	 */
	public static function start( string $mode ) {
		$state = self::begin( $mode );
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		self::schedule( (string) $state['run'], 0 );
		return self::state();
	}

	/**
	 * @param string $mode self::IMPORT or self::PREVIEW.
	 * @return array<string, mixed>|WP_Error The state.
	 */
	public static function begin( string $mode ) {
		$blocker = self::blocker();
		if ( '' !== $blocker ) {
			return self::refusal( $blocker );
		}
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK );
		}
		delete_option( self::SKUS_OPTION );
		$state = array_merge(
			self::defaults(),
			array(
				'run'        => wp_generate_password( 12, false ),
				'mode'       => self::PREVIEW === $mode ? self::PREVIEW : self::IMPORT,
				'status'     => self::RUNNING,
				'started_at' => time(),
			)
		);
		self::save( $state );
		return self::stored();
	}

	/**
	 * @return array<string, mixed>|WP_Error The state.
	 */
	public static function cancel() {
		$state = self::stored();
		if ( ! self::active( $state ) ) {
			return new WP_Error( 'upgeoseo_sq_import_not_running', __( 'No import is running.', 'upgeoseo-inventory-sync-for-square' ), array( 'status' => 409 ) );
		}
		self::stop( $state );
		return self::state();
	}

	public static function cancel_on_deactivate(): void {
		$state = self::stored();
		if ( self::RUNNING === $state['status'] ) {
			self::stop( $state );
		}
	}

	/**
	 * @param mixed $run The run id it was queued for.
	 */
	public static function run_action( $run = '' ): void {
		$state = self::stored();
		if ( self::RUNNING !== $state['status'] || '' === $state['run'] || ! is_string( $run ) || $state['run'] !== $run ) {
			return;
		}
		self::run_page( true );
	}

	/**
	 * @param bool $background Whether Action Scheduler runs it.
	 * @return string next, retry, done, failed, cancelled, busy (another page holds the lock) or stale (no run).
	 */
	public static function run_page( bool $background ): string {
		if ( ! Lock::acquire( self::JOB ) ) {
			return 'busy';
		}
		try {
			$state = self::stored();
			if ( self::RUNNING !== $state['status'] ) {
				return 'stale';
			}
			$result = Context::with(
				self::JOB,
				0,
				static function () use ( $state, $background ): array {
					if ( self::IMAGES === $state['phase'] ) {
						return self::images_page( $state );
					}
					return self::SCAN === $state['phase'] ? self::scan_page( $state, $background ) : self::items_page( $state, $background );
				}
			);
			$saved  = self::persist( $result['state'] );
			if ( 'saved' !== $saved ) {
				return $saved;
			}
			if ( $background && in_array( $result['outcome'], array( 'next', 'retry' ), true ) ) {
				self::schedule( (string) $state['run'], $result['delay'] );
			}
			return $result['outcome'];
		} finally {
			Lock::release( self::JOB );
		}
	}

	/**
	 * @param array<string, mixed> $state      State.
	 * @param bool                 $background Whether a failure may be retried.
	 * @return array{state: array<string, mixed>, outcome: string, delay: int}
	 */
	private static function scan_page( array $state, bool $background ): array {
		$cursor   = (string) $state['cursor'];
		$response = Api::call(
			static function ( Client $client ) use ( $cursor ): Response {
				return $client->search_scan( $cursor );
			}
		);
		if ( ! $response->is_ok() ) {
			return self::failed_page( $state, $response, $background );
		}
		$skus = get_option( self::SKUS_OPTION, array() );
		$body = $response->body();
		$read = PageReader::scan( $body, $state['category_tree'], is_array( $skus ) ? $skus : array() );
		$skus = $read['skus'];

		$state['category_tree']       = $read['tree'];
		$state['variations_scanned'] += $read['variations'];

		$state  = self::page_done( $state );
		$cursor = isset( $body['cursor'] ) && is_string( $body['cursor'] ) ? $body['cursor'] : '';
		if ( '' !== $cursor ) {
			$state['cursor'] = $cursor;
			self::save_skus( $skus );
			return array(
				'state'   => $state,
				'outcome' => 'next',
				'delay'   => 0,
			);
		}
		$state['duplicates'] = array_map(
			'strval',
			array_keys(
				array_filter(
					$skus,
					static function ( $count ): bool {
						return $count > 1;
					}
				)
			)
		);
		$state['phase']      = self::ITEMS;
		$state['cursor']     = '';
		delete_option( self::SKUS_OPTION );
		return array(
			'state'   => $state,
			'outcome' => 'next',
			'delay'   => 0,
		);
	}

	/**
	 * @param array<string, mixed> $state      State.
	 * @param bool                 $background Whether a failure may be retried.
	 * @return array{state: array<string, mixed>, outcome: string, delay: int}
	 */
	private static function items_page( array $state, bool $background ): array {
		$cursor   = (string) $state['cursor'];
		$limit    = self::page_size();
		$response = Api::call(
			static function ( Client $client ) use ( $cursor, $limit ): Response {
				return $client->search_items( $cursor, $limit );
			}
		);
		if ( ! $response->is_ok() ) {
			return self::failed_page( $state, $response, $background );
		}
		$location = Settings::location_id();
		$currency = (string) get_woocommerce_currency();
		$body     = $response->body();
		$items    = array();
		foreach ( isset( $body['objects'] ) && is_array( $body['objects'] ) ? $body['objects'] : array() as $object ) {
			$item = SquareItem::read( $object, $location, $currency );
			if ( null !== $item ) {
				$items[] = $item;
			}
		}
		$related    = PageReader::related( $body, $state['category_tree'] );
		$categories = new Categories( $related['tree'], self::IMPORT === $state['mode'] );
		$plans      = Products::plan( $items, array_map( 'strval', $state['duplicates'] ) );
		if ( self::IMPORT === $state['mode'] ) {
			$ids    = Products::counted( $plans );
			$counts = array();
			$times  = array();
			if ( array() !== $ids ) {
				$read = StockSync::counts_for( $location, $ids );
				if ( ! $read['ok'] ) {
					return self::failed_page( $state, $read['response'] ?? Response::not_connected(), $background );
				}
				$counts = $read['counts'];
				$times  = $read['times'];
			}
			$plans = Products::apply( $plans, $counts, $categories, $related['urls'], $times );
		} else {
			$plans = Products::preview( $plans, $categories, $related['urls'] );
		}
		$state  = self::tally_images( self::tally_categories( self::tally( self::page_done( $state ), $plans ), $categories->outcomes() ), $plans );
		$cursor = isset( $body['cursor'] ) && is_string( $body['cursor'] ) ? $body['cursor'] : '';
		if ( '' === $cursor ) {
			$state['cursor'] = '';
			$queued          = self::IMPORT === $state['mode'] ? Images::pending_count() : 0;
			if ( $queued > 0 ) {
				$state['phase']         = self::IMAGES;
				$state['images_queued'] = $queued;
				return array(
					'state'   => $state,
					'outcome' => 'next',
					'delay'   => 0,
				);
			}
			$state['status']      = self::DONE;
			$state['finished_at'] = time();
			return array(
				'state'   => $state,
				'outcome' => 'done',
				'delay'   => 0,
			);
		}
		$state['cursor'] = $cursor;
		return array(
			'state'   => $state,
			'outcome' => 'next',
			'delay'   => 0,
		);
	}

	/**
	 * @param array<string, mixed> $state State.
	 * @return array{state: array<string, mixed>, outcome: string, delay: int}
	 */
	private static function images_page( array $state ): array {
		$result                      = Images::run( self::images_per_action(), self::image_seconds() );
		$state                       = self::page_done( $state );
		$state['images_done']       += $result['processed'];
		$state['images_downloaded'] += $result['downloaded'];
		$state['images_reused']     += $result['reused'];
		$state['images_skipped']    += $result['skipped'];
		foreach ( $result['reasons'] as $reason => $count ) {
			$state['image_reasons'][ $reason ] = (int) ( $state['image_reasons'][ $reason ] ?? 0 ) + $count;
		}
		ksort( $state['image_reasons'] );
		if ( $result['left'] ) {
			return array(
				'state'   => $state,
				'outcome' => 'next',
				'delay'   => 0,
			);
		}
		$state['status']      = self::DONE;
		$state['finished_at'] = time();
		CallLog::decision(
			'info',
			sprintf( 'The import\'s images: %1$d downloaded, %2$d reused, %3$d skipped.', $state['images_downloaded'], $state['images_reused'], $state['images_skipped'] )
		);
		return array(
			'state'   => $state,
			'outcome' => 'done',
			'delay'   => 0,
		);
	}

	/**
	 * @param array<string, mixed>             $state State.
	 * @param array<int, array<string, mixed>> $plans Products::apply() or Products::preview().
	 * @return array<string, mixed>
	 */
	private static function tally_images( array $state, array $plans ): array {
		foreach ( $plans as $plan ) {
			foreach ( (array) ( $plan['image_skips'] ?? array() ) as $reason => $count ) {
				$state['images_skipped']          += (int) $count;
				$state['image_reasons'][ $reason ] = (int) ( $state['image_reasons'][ $reason ] ?? 0 ) + (int) $count;
			}
			$state['images_downloaded'] += (int) ( $plan['image_preview']['download'] ?? 0 );
			$state['images_reused']     += (int) ( $plan['image_preview']['reused'] ?? 0 );
		}
		ksort( $state['image_reasons'] );
		return $state;
	}

	private static function images_per_action(): int {
		/**
		 * @param mixed $count Default 10.
		 */
		return max( 1, min( 50, (int) apply_filters( 'upgeoseo_sq_import_images_per_action', Images::PER_ACTION ) ) );
	}

	private static function image_seconds(): int {
		/**
		 * @param mixed $seconds Default 10.
		 */
		return max( 0, min( 20, (int) apply_filters( 'upgeoseo_sq_import_image_seconds', Images::SECONDS ) ) );
	}

	/**
	 * @param array<string, mixed>  $state    State.
	 * @param array<string, string> $outcomes Categories::outcomes().
	 * @return array<string, mixed>
	 */
	private static function tally_categories( array $state, array $outcomes ): array {
		foreach ( $outcomes as $id => $outcome ) {
			if ( isset( $state['category_seen'][ $id ] ) ) {
				continue;
			}
			$state['category_seen'][ $id ] = true;
			if ( Categories::CREATED === $outcome ) {
				++$state['categories_created'];
			} elseif ( Categories::REUSED === $outcome ) {
				++$state['categories_reused'];
			} else {
				++$state['categories_skipped'];
				$state['category_reasons'][ $outcome ] = (int) ( $state['category_reasons'][ $outcome ] ?? 0 ) + 1;
			}
		}
		ksort( $state['category_reasons'] );
		return $state;
	}

	/**
	 * @param array<string, mixed> $state      State.
	 * @return array{state: array<string, mixed>, outcome: string, delay: int}
	 */
	private static function failed_page( array $state, Response $response, bool $background ): array {
		$code                = 'square_' . $response->kind();
		$attempt             = max( 1, (int) $state['attempt'] );
		$state['last_error'] = array(
			'code'        => $code,
			'square_code' => $response->code(),
			'message'     => $response->message(),
			'at'          => time(),
		);
		if ( $background && in_array( $response->kind(), self::RETRYABLE, true ) && $attempt < Writer::MAX_ATTEMPTS ) {
			$delay            = Writer::BACKOFF[ $attempt - 1 ];
			$state['attempt'] = $attempt + 1;
			CallLog::decision(
				'warning',
				sprintf( 'The import\'s %1$s page failed (%2$s): attempt %3$d of %4$d in %5$d s.', (string) $state['phase'], $code, $attempt + 1, Writer::MAX_ATTEMPTS, $delay )
			);
			return array(
				'state'   => $state,
				'outcome' => 'retry',
				'delay'   => $delay,
			);
		}
		$state['status']      = self::FAILED;
		$state['finished_at'] = time();
		SyncStatus::record_error( self::JOB, $code );
		CallLog::decision( 'error', sprintf( 'The import run failed: %1$s after %2$d attempt(s). Start it again to go on.', $code, $attempt ) );
		return array(
			'state'   => $state,
			'outcome' => 'failed',
			'delay'   => 0,
		);
	}

	/**
	 * @param array<string, mixed> $state State.
	 * @return array<string, mixed>
	 */
	private static function page_done( array $state ): array {
		$state['attempt']    = 1;
		$state['last_error'] = array();
		return $state;
	}

	/**
	 * @param array<string, mixed>             $state State.
	 * @param array<int, array<string, mixed>> $plans Products::plan(), carried out for an import.
	 * @return array<string, mixed>
	 */
	private static function tally( array $state, array $plans ): array {
		foreach ( $plans as $plan ) {
			++$state['items_done'];
			$made = false;
			foreach ( $plan['rows'] as $row ) {
				++$state['variations_done'];
				$variation = $row['variation'];
				if ( Products::LINK === $row['action'] ) {
					++$state['matched'];
					continue;
				}
				if ( Products::CREATE === $row['action'] ) {
					++$state['created'];
					$made = true;
					if ( '' !== $variation['note'] ) {
						$state['notes'][ $variation['note'] ] = (int) ( $state['notes'][ $variation['note'] ] ?? 0 ) + 1;
					}
					if ( '' !== $variation['currency'] && ! in_array( $variation['currency'], $state['currencies'], true ) ) {
						$state['currencies'][] = $variation['currency'];
					}
					if ( ! $variation['tracked'] ) {
						$state['notes']['untracked'] = (int) ( $state['notes']['untracked'] ?? 0 ) + 1;
					}
					continue;
				}
				++$state['skipped'];
				$state['reasons'][ $row['reason'] ] = (int) ( $state['reasons'][ $row['reason'] ] ?? 0 ) + 1;
				if ( count( $state['skipped_rows'] ) < self::MAX_SKIPPED_ROWS ) {
					$state['skipped_rows'][] = array(
						'item'      => (string) $plan['item']['name'],
						'variation' => (string) $variation['name'],
						'sku'       => (string) $variation['sku'],
						'reason'    => (string) $row['reason'],
					);
				}
			}
			if ( $made && 0 === $plan['parent_id'] ) {
				++$state['products'];
			}
		}
		ksort( $state['reasons'] );
		ksort( $state['notes'] );
		return $state;
	}

	/**
	 * @param array<string, mixed> $state State.
	 */
	private static function persist( array $state ): string {
		$stored = self::stored();
		if ( $stored['run'] !== $state['run'] ) {
			return 'stale';
		}
		if ( self::CANCELLED === $stored['status'] ) {
			$state['status']      = self::CANCELLED;
			$state['finished_at'] = $stored['finished_at'];
			self::save( $state );
			return 'cancelled';
		}
		self::save( $state );
		return 'saved';
	}

	/**
	 * @param array<string, mixed> $state The stored state.
	 */
	private static function stop( array $state ): void {
		$state['status']      = self::CANCELLED;
		$state['finished_at'] = time();
		self::save( $state );
		delete_option( self::SKUS_OPTION );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK );
		}
	}

	private static function schedule( string $run, int $delay ): void {
		if ( ! function_exists( 'as_enqueue_async_action' ) || ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		if ( $delay > 0 ) {
			as_schedule_single_action( time() + $delay, self::HOOK, array( $run ), Lifecycle::GROUP );
			return;
		}
		as_enqueue_async_action( self::HOOK, array( $run ), Lifecycle::GROUP );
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

	private static function page_size(): int {
		/**
		 * @param mixed $size Default 100.
		 */
		return max( 1, min( Client::PAGE_SIZE, (int) apply_filters( 'upgeoseo_sq_import_page_size', self::PAGE_SIZE ) ) );
	}

	/**
	 * @param array<string, mixed> $state State.
	 */
	private static function save( array $state ): void {
		$state['updated_at'] = time();
		if ( self::RUNNING !== $state['status'] ) {
			$state['category_tree'] = array();
			$state['category_seen'] = array();
		}
		update_option( self::OPTION, $state, false );
	}

	/**
	 * @param array<string, int> $skus Trimmed SKU → count.
	 */
	private static function save_skus( array $skus ): void {
		update_option( self::SKUS_OPTION, $skus, false );
	}

	private static function refusal( string $blocker ): WP_Error {
		switch ( $blocker ) {
			case 'not_connected':
				return new WP_Error( 'upgeoseo_sq_not_connected', __( 'Connect Square first.', 'upgeoseo-inventory-sync-for-square' ), array( 'status' => 409 ) );
			case 'no_location':
				return new WP_Error( 'upgeoseo_sq_no_location', __( 'Choose a Square location first.', 'upgeoseo-inventory-sync-for-square' ), array( 'status' => 409 ) );
			case 'needs_scope':
				return new WP_Error(
					'upgeoseo_sq_import_needs_scope',
					sprintf(
						/* translators: %s: Square permission names, such as ITEMS_READ. */
						__( 'This connection cannot read your Square catalog: it lacks %s. Disconnect and connect Square again.', 'upgeoseo-inventory-sync-for-square' ),
						implode( ', ', self::missing_scopes() )
					),
					array(
						'status' => 409,
						'scopes' => self::missing_scopes(),
					)
				);
		}
		return new WP_Error( 'upgeoseo_sq_import_running', __( 'An import or a preview is already running.', 'upgeoseo-inventory-sync-for-square' ), array( 'status' => 409 ) );
	}
}
