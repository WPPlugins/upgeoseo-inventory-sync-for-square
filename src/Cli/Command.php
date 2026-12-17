<?php

namespace UPGeoSEO\Square\Cli;

use UPGeoSEO\Square\Admin\Labels;
use UPGeoSEO\Square\Connection\ConnectionStore;
use UPGeoSEO\Square\Import\Import;
use UPGeoSEO\Square\Lifecycle;
use UPGeoSEO\Square\Rest\HealthController;
use UPGeoSEO\Square\Rest\ImportController;
use UPGeoSEO\Square\Settings;
use UPGeoSEO\Square\Sync\FailedWrites;
use UPGeoSEO\Square\Sync\FullRun;
use UPGeoSEO\Square\Sync\StockSync;
use UPGeoSEO\Square\Sync\SyncStatus;
use UPGeoSEO\Square\Sync\WebSales;
use UPGeoSEO\Square\Sync\Writer;
use WC_Order;

defined( 'ABSPATH' ) || exit;

final class Command {

	const MAX_IMPORT_PAGES = 100000;

	/**
	 * @var Output
	 */
	private $out;

	public function __construct( Output $out ) {
		$this->out = $out;
	}

	/**
	 * @param array<int, string>   $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Named arguments.
	 */
	public function status( array $args, array $assoc_args ): void {
		if ( isset( $assoc_args['order'] ) ) {
			$this->order_status( $assoc_args );
			return;
		}
		$view    = ConnectionStore::view();
		$report  = HealthController::report();
		$calls   = $report['calls'];
		$sync    = $report['sync'];
		$failure = $calls['last_failure'];
		$error   = $sync['last_error'];
		$rows    = array(
			'connection'  => $report['connection'],
			'environment' => (string) ( $view['environment'] ?? '' ),
			'business'    => self::business( $view ),
			'location'    => '' === Settings::location_id() ? '—' : Settings::location_id(),
			'write_scope' => WebSales::has_write_scope() ? 'yes' : 'no',
			'sync'        => $sync['enabled'] ? 'on' : 'off',
			'buffer'      => (string) Settings::buffer(),
		);
		foreach ( $report['products'] as $outcome => $count ) {
			$rows[ $outcome ] = (string) $count;
		}
		$rows += array(
			'last_full_sync'           => self::when( $sync['last_full_at'] ),
			'last_check'               => self::when( $sync['last_poll_at'] ),
			'last_success'             => self::when( $sync['last_success_at'] ),
			'last_sync_error'          => null === $error ? 'none' : sprintf( '%1$s %2$s: %3$s (%4$s)', $error['at'], $error['job_label'], $error['label'], $error['code'] ),
			'full_sync'                => self::full_run( $sync['full_run'] ),
			'calls_24h'                => sprintf( '%1$d ok, %2$d failed, %3$d rate-limited', $calls['last_24h']['ok'], $calls['last_24h']['failed'], $calls['last_24h']['rate_limited'] ),
			'last_ok_call'             => self::when( $calls['last_ok_at'] ),
			'last_failed_call'         => null === $failure ? 'none' : trim(
				sprintf( '%1$s %2$s %3$s %4$s %5$d %6$s %7$s', $failure['at'], $failure['service'], $failure['method'], $failure['path'], $failure['status'], $failure['code'], $failure['message'] )
			),
			'queued_writes'            => (string) $report['writes']['queued'],
			'failed_writes'            => (string) $report['writes']['failed'],
			'orders_needing_attention' => self::orders( $report['needs_attention'] ),
		);
		$table = array();
		foreach ( $rows as $field => $value ) {
			$table[] = array(
				'field' => $field,
				'value' => $value,
			);
		}
		$this->out->table( $table, array( 'field', 'value' ) );
	}

	public function sync(): void {
		if ( ! Settings::sync_enabled() ) {
			$this->out->error( 'The sync is off. Turn it on under WooCommerce → Inventory Sync for Square first.' );
			return;
		}
		$step   = 0;
		$out    = $this->out;
		$result = FullRun::run_to_end(
			StockSync::LOCK_FULL,
			static function ( array $state ) use ( &$step, $out ): void {
				++$step;
				$out->line(
					sprintf(
						'Step %1$d (%2$s): %3$d variations read, %4$d products checked, %5$d counts read.',
						$step,
						FullRun::RUNNING === $state['status'] ? $state['phase'] : $state['status'],
						$state['variations'],
						$state['products'],
						$state['counted']
					)
				);
			}
		);
		if ( null === $result ) {
			$this->out->error( 'Another full sync is running. Try again in a few minutes.' );
			return;
		}
		if ( ! $result['ok'] ) {
			$this->out->error( sprintf( 'The full sync failed: %1$s (%2$s)', Labels::sync_error( $result['code'] ), $result['code'] ) );
			return;
		}
		$outcomes = SyncStatus::get()['outcomes'];
		$this->out->success(
			sprintf(
				'Full sync done: %1$d matched, %2$d with a SKU on several Square variations, %3$d not tracked in Square, %4$d not found in Square.',
				$outcomes['matched'] ?? 0,
				$outcomes['conflict'] ?? 0,
				$outcomes['untracked'] ?? 0,
				$outcomes['unmatched'] ?? 0
			)
		);
	}

	/**
	 * @param array<int, string>   $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Named arguments.
	 */
	public function resend( array $args, array $assoc_args ): void {
		$order = $this->order( $assoc_args );
		if ( null === $order ) {
			return;
		}
		$blocker = FailedWrites::blocker();
		if ( '' !== $blocker ) {
			$this->out->error( self::blocker_message( $blocker ) );
			return;
		}
		if ( array() === FailedWrites::get( $order ) ) {
			$this->out->error( sprintf( 'Order %d has no failed write to resend.', $order->get_id() ) );
			return;
		}
		$result = FailedWrites::resend( $order, ! empty( $assoc_args['now'] ) );
		foreach ( $result['kept'] as $write ) {
			$this->out->warning(
				sprintf( '%1$s is no longer matched to a Square variation: its %2$s of %3$d stays failed.', (string) $write['product_name'], (string) $write['kind'], (int) $write['quantity'] )
			);
		}
		if ( array() === $result['queued'] ) {
			$this->out->error( sprintf( 'Nothing of order %d was resent.', $order->get_id() ) );
			return;
		}
		if ( empty( $assoc_args['now'] ) ) {
			$this->out->success( sprintf( 'Order %1$d: %2$d write(s) queued.', $order->get_id(), count( $result['queued'] ) ) );
			return;
		}
		$counts = array_count_values( $result['outcomes'] );
		$this->out->success(
			sprintf( 'Order %1$d: %2$d written, %3$d retrying later, %4$d failed.', $order->get_id(), $counts['written'] ?? 0, $counts['retrying'] ?? 0, $counts['failed'] ?? 0 )
		);
	}

	/**
	 * @param array<int, string>   $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Named arguments.
	 */
	public function settle( array $args, array $assoc_args ): void {
		$order = $this->order( $assoc_args );
		if ( null === $order ) {
			return;
		}
		$item = 0;
		if ( isset( $assoc_args['item'] ) ) {
			$item = is_numeric( $assoc_args['item'] ) ? (int) $assoc_args['item'] : 0;
			if ( $item <= 0 ) {
				$this->out->error( sprintf( 'Order %1$d has no item %2$s.', $order->get_id(), is_scalar( $assoc_args['item'] ) ? (string) $assoc_args['item'] : '' ) );
				return;
			}
		}
		$result = FailedWrites::settle( $order, $item );
		if ( $result['busy'] ) {
			$this->out->error( sprintf( 'Another settle of order %d is running. Try again in a moment.', $order->get_id() ) );
			return;
		}
		if ( array() === $result['settled'] ) {
			$this->out->error(
				0 === $item
					? sprintf( 'Order %d has no failed write to settle.', $order->get_id() )
					: sprintf( 'Order %1$d has no failed write for item %2$d.', $order->get_id(), $item )
			);
			return;
		}
		foreach ( $result['settled'] as $write ) {
			$this->out->line( sprintf( 'Settled: %1$s of %2$d × %3$s.', (string) $write['kind'], (int) $write['quantity'], (string) $write['product_name'] ) );
		}
		$done = sprintf( 'Order %1$d: %2$d failed write(s) marked as fixed by hand. Nothing was written to Square.', $order->get_id(), count( $result['settled'] ) );
		if ( 'queued' === $result['stock'] ) {
			$this->out->warning( 'Square\'s count could not be read now: a full sync is queued to set the stock.' );
			$this->out->success( $done );
			return;
		}
		$this->out->success(
			$done . ( 'read' === $result['stock'] ? ' Stock set from Square\'s count.' : ' The stock was not read from Square now; the sync sets it when it next runs.' )
		);
	}

	/**
	 * @param array<int, string>   $args       Positional arguments.
	 * @param array<string, mixed> $assoc_args Named arguments.
	 */
	public function import( array $args, array $assoc_args ): void {
		$preview = ! empty( $assoc_args['dry-run'] );
		$begun   = Import::begin( $preview ? Import::PREVIEW : Import::IMPORT );
		if ( is_wp_error( $begun ) ) {
			$this->out->error( $begun->get_error_message() );
			return;
		}
		$outcome = $this->run_import_pages();
		$state   = Import::stored();
		if ( 'done' !== $outcome ) {
			$this->out->error( self::import_stopped( $outcome, $state ) );
			return;
		}
		$view = ImportController::view( $state );
		$this->out->table( self::summary_rows( $view, $preview ), array( 'field', 'value' ) );
		$this->print_skipped( $view );
		if ( ! $preview && ! Settings::sync_enabled() ) {
			$this->out->line( 'The stock sync is off: the new products keep the count from the import until you turn it on.' );
		}
		$this->out->success(
			$preview
				? sprintf( 'Preview done: %1$d to create in %2$d new products, %3$d already in WooCommerce to link, %4$d skipped. Nothing was written.', $view['created'], $view['products'], $view['matched'], $view['skipped'] )
				: sprintf( 'Import done: %1$d created in %2$d new products, %3$d already in WooCommerce and linked, %4$d skipped.', $view['created'], $view['products'], $view['matched'], $view['skipped'] )
		);
	}

	/**
	 * @return string Import::run_page()'s last result.
	 */
	private function run_import_pages(): string {
		$outcome = 'next';
		for ( $page = 0; 'next' === $outcome && $page < self::MAX_IMPORT_PAGES; $page++ ) {
			$outcome = Import::run_page( false );
			$state   = Import::stored();
			if ( Import::IMAGES === $state['phase'] && in_array( $outcome, array( 'next', 'done' ), true ) ) {
				$this->out->line( sprintf( 'Images: %1$d of %2$d done.', $state['images_done'], $state['images_queued'] ) );
			} elseif ( 'next' === $outcome ) {
				$this->out->line(
					Import::ITEMS === $state['phase'] && $state['variations_done'] > 0
						? sprintf( 'Items: %1$d of %2$d variations checked.', $state['variations_done'], $state['variations_scanned'] )
						: sprintf( 'Scan: %d variations read.', $state['variations_scanned'] )
				);
			}
		}
		return $outcome;
	}

	/**
	 * @param array<string, mixed> $view    ImportController::view().
	 * @return array<int, array{field: string, value: string}>
	 */
	private static function summary_rows( array $view, bool $preview ): array {
		$rows = array(
			array(
				'field' => $preview ? 'to create' : 'created',
				'value' => sprintf( '%1$d variations in %2$d new products', $view['created'], $view['products'] ),
			),
			array(
				'field' => 'already in WooCommerce (linked)',
				'value' => (string) $view['matched'],
			),
			array(
				'field' => 'skipped',
				'value' => (string) $view['skipped'],
			),
			array(
				'field' => $preview ? 'images to download' : 'images',
				'value' => $preview
					? sprintf( '%1$d to download, %2$d already in the media library, %3$d skipped', $view['images']['downloaded'], $view['images']['reused'], $view['images']['skipped'] )
					: sprintf( '%1$d downloaded, %2$d reused, %3$d skipped', $view['images']['downloaded'], $view['images']['reused'], $view['images']['skipped'] ),
			),
			array(
				'field' => $preview ? 'categories to create' : 'categories',
				'value' => $preview
					? sprintf( '%1$d to create, %2$d already in WooCommerce, %3$d skipped', $view['categories']['created'], $view['categories']['reused'], $view['categories']['skipped'] )
					: sprintf( '%1$d created, %2$d reused, %3$d skipped', $view['categories']['created'], $view['categories']['reused'], $view['categories']['skipped'] ),
			),
		);
		foreach ( array_merge( $view['reasons'], $view['notes'] ) as $row ) {
			$rows[] = array(
				'field' => $row['label'],
				'value' => (string) $row['count'],
			);
		}
		$by_kind = array(
			'Image'    => $view['image_reasons'],
			'Category' => $view['category_reasons'],
		);
		foreach ( $by_kind as $what => $reasons ) {
			foreach ( $reasons as $row ) {
				$rows[] = array(
					'field' => $what . ': ' . $row['label'],
					'value' => (string) $row['count'],
				);
			}
		}
		return $rows;
	}

	/**
	 * @param array<string, mixed> $view ImportController::view().
	 */
	private function print_skipped( array $view ): void {
		if ( array() === $view['skipped_rows'] ) {
			return;
		}
		$skipped = array();
		foreach ( $view['skipped_rows'] as $row ) {
			$skipped[] = array(
				'item'      => $row['item'],
				'variation' => $row['variation'],
				'sku'       => '' === $row['sku'] ? '—' : $row['sku'],
				'reason'    => $row['label'],
			);
		}
		$this->out->table( $skipped, array( 'item', 'variation', 'sku', 'reason' ) );
	}

	/**
	 * @param string               $outcome Import::run_page()'s last result.
	 * @param array<string, mixed> $state   Import::stored().
	 */
	private static function import_stopped( string $outcome, array $state ): string {
		if ( 'failed' === $outcome ) {
			$code = (string) ( $state['last_error']['code'] ?? '' );
			return sprintf( 'The import stopped: %1$s (%2$s). Run it again: it creates nothing twice.', Labels::import_error( $code ), $code );
		}
		if ( Import::CANCELLED === $state['status'] ) {
			return 'The import was cancelled. What it created so far stays.';
		}
		if ( 'busy' === $outcome ) {
			return 'Another import page is running. Try again in a few minutes.';
		}
		return 'Another import started meanwhile; this one stopped.';
	}

	/**
	 * @param array<string, mixed> $assoc_args Named arguments.
	 */
	private function order_status( array $assoc_args ): void {
		$order = $this->order( $assoc_args );
		if ( null === $order ) {
			return;
		}
		$rows = array();
		foreach ( self::queued_writes( $order->get_id() ) as $queued ) {
			$args   = $queued['args'];
			$rows[] = array(
				'product'  => self::product_name( (int) ( $args['product_id'] ?? 0 ) ),
				'quantity' => (int) ( $args['quantity'] ?? 0 ),
				'kind'     => (string) ( $args['kind'] ?? '' ),
				'state'    => 'queued',
				'attempt'  => (int) ( $args['attempt'] ?? 1 ),
				'reason'   => '',
				'at'       => $queued['at'],
			);
		}
		foreach ( FailedWrites::get( $order ) as $write ) {
			$rows[] = array(
				'product'  => self::product_name( $write['product_id'] ),
				'quantity' => $write['quantity'],
				'kind'     => $write['kind'],
				'state'    => 'failed',
				'attempt'  => $write['attempts'],
				'reason'   => trim( $write['failure'] . ' ' . $write['code'] ),
				'at'       => self::when( $write['failed_at'] > 0 ? gmdate( 'c', $write['failed_at'] ) : null ),
			);
		}
		if ( array() === $rows ) {
			$this->out->line( sprintf( 'Order %d has no queued or failed write.', $order->get_id() ) );
			return;
		}
		$this->out->table( $rows, array( 'product', 'quantity', 'kind', 'state', 'attempt', 'reason', 'at' ) );
	}

	/**
	 * @return array<int, array{args: array<string, mixed>, at: string}>
	 */
	private static function queued_writes( int $order_id ): array {
		$found   = array();
		$actions = as_get_scheduled_actions(
			array(
				'hook'     => Writer::HOOK,
				'group'    => Lifecycle::GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'orderby'  => 'date',
				'order'    => 'ASC',
				'per_page' => 500,
			)
		);
		foreach ( $actions as $action ) {
			if ( ! $action instanceof \ActionScheduler_Action ) {
				continue;
			}
			$args = $action->get_args();
			$args = isset( $args[0] ) && is_array( $args[0] ) ? $args[0] : array();
			if ( (int) ( $args['order_id'] ?? 0 ) !== $order_id ) {
				continue;
			}
			$schedule = $action->get_schedule();
			$date     = $schedule instanceof \ActionScheduler_Abstract_Schedule ? $schedule->get_date() : null;
			$found[]  = array(
				'args' => $args,
				'at'   => null === $date ? 'now' : gmdate( 'c', $date->getTimestamp() ),
			);
		}
		return $found;
	}

	/**
	 * @param array<string, mixed> $assoc_args Named arguments.
	 */
	private function order( array $assoc_args ): ?WC_Order {
		$id    = isset( $assoc_args['order'] ) && is_numeric( $assoc_args['order'] ) ? (int) $assoc_args['order'] : 0;
		$order = $id > 0 ? wc_get_order( $id ) : false;
		if ( ! $order instanceof WC_Order ) {
			$this->out->error( sprintf( 'No order %s.', isset( $assoc_args['order'] ) && is_scalar( $assoc_args['order'] ) ? (string) $assoc_args['order'] : '(missing --order)' ) );
			return null;
		}
		return $order;
	}

	private static function blocker_message( string $code ): string {
		switch ( $code ) {
			case 'not_connected':
				return 'Square is not connected. Connect it under WooCommerce → Inventory Sync for Square.';
			case 'no_location':
				return 'No Square location is chosen. Choose one under WooCommerce → Inventory Sync for Square.';
			case 'sync_off':
				return 'The sync is off, so nothing is written to Square. Turn it on first.';
		}
		return 'This connection cannot write inventory to Square. Disconnect and connect Square again.';
	}

	/**
	 * @param array<string, mixed> $view ConnectionStore::view().
	 */
	private static function business( array $view ): string {
		$name = (string) ( $view['business_name'] ?? '' );
		if ( '' === $name ) {
			return '—';
		}
		$where = trim( (string) ( $view['country'] ?? '' ) . ', ' . (string) ( $view['currency'] ?? '' ), ', ' );
		return '' === $where ? $name : $name . ' (' . $where . ')';
	}

	private static function when( ?string $iso ): string {
		return null === $iso ? 'never' : $iso;
	}

	/**
	 * @param array<string, mixed> $run HealthController::full_run().
	 */
	private static function full_run( array $run ): string {
		$counts = sprintf( '%1$d variations read, %2$d products checked, %3$d counts read', (int) $run['variations'], (int) $run['products'], (int) $run['counted'] );
		switch ( $run['status'] ) {
			case FullRun::IDLE:
				return 'none yet';
			case FullRun::RUNNING:
				return sprintf( 'running (%1$s) since %2$s: %3$s', (string) $run['phase'], self::when( $run['started_at'] ), $counts );
			case FullRun::DONE:
				return sprintf( 'done %1$s: %2$s', self::when( $run['finished_at'] ), $counts );
		}
		return trim( sprintf( '%1$s %2$s: %3$s (%4$s)', (string) $run['status'], self::when( $run['finished_at'] ), (string) $run['label'], (string) $run['code'] ) );
	}

	/**
	 * @param array<int, array<string, mixed>> $rows HealthController::needs_attention().
	 */
	private static function orders( array $rows ): string {
		if ( array() === $rows ) {
			return '0';
		}
		$ids = array();
		foreach ( $rows as $row ) {
			$ids[] = '#' . (string) ( $row['number'] ?? '' );
		}
		return count( $rows ) . ' (' . implode( ', ', $ids ) . ')';
	}

	private static function product_name( int $product_id ): string {
		$product = wc_get_product( $product_id );
		return $product instanceof \WC_Product ? $product->get_name() : '#' . $product_id;
	}
}
