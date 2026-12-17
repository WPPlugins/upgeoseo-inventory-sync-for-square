<?php

namespace UPGeoSEO\Square\Sync;

use UPGeoSEO\Square\Connection\ConnectionStore;
use UPGeoSEO\Square\Lifecycle;
use UPGeoSEO\Square\Log\CallLog;
use UPGeoSEO\Square\Log\Context;
use UPGeoSEO\Square\Settings;
use UPGeoSEO\Square\Square\Response;

defined( 'ABSPATH' ) || exit;

final class FailedWrites {

	const META = '_upgeoseo_sq_failed_writes';

	const LOCK_PREFIX = 'settle_';

	/**
	 * @param array<string, mixed> $args     The write's args.
	 */
	public static function add( \WC_Order $order, array $args, Response $response ): void {
		$key            = (string) $args['key'];
		$writes         = self::get( $order );
		$writes[ $key ] = array(
			'key'          => $key,
			'item_id'      => (int) ( $args['item_id'] ?? 0 ),
			'product_id'   => (int) ( $args['product_id'] ?? 0 ),
			'variation_id' => (string) $args['variation_id'],
			'quantity'     => (int) $args['quantity'],
			'kind'         => Writer::SALE === $args['kind'] ? Writer::SALE : Writer::RESTOCK,
			'occurred_at'  => (int) ( $args['occurred_at'] ?? 0 ),
			'attempts'     => max( 0, (int) ( $args['attempt'] ?? 1 ) ),
			'failure'      => $response->kind(),
			'code'         => $response->code(),
			'message'      => mb_substr( CallLog::redact( $response->message() ), 0, CallLog::MESSAGE_LIMIT ),
			'failed_at'    => time(),
		);
		$order->update_meta_data( self::META, $writes );
		$order->save_meta_data();
	}

	/**
	 * @return array<string, array{key: string, item_id: int, product_id: int, variation_id: string, quantity: int, kind: string, occurred_at: int, attempts: int, failure: string, code: string, message: string, failed_at: int}>
	 */
	public static function get( \WC_Order $order ): array {
		$stored = $order->get_meta( self::META );
		$writes = array();
		foreach ( is_array( $stored ) ? $stored : array() as $key => $write ) {
			if ( ! is_array( $write ) || ! isset( $write['variation_id'], $write['quantity'], $write['kind'] ) ) {
				continue;
			}
			$writes[ (string) $key ] = array(
				'key'          => (string) $key,
				'item_id'      => (int) ( $write['item_id'] ?? 0 ),
				'product_id'   => (int) ( $write['product_id'] ?? 0 ),
				'variation_id' => (string) $write['variation_id'],
				'quantity'     => (int) $write['quantity'],
				'kind'         => Writer::SALE === $write['kind'] ? Writer::SALE : Writer::RESTOCK,
				'occurred_at'  => (int) ( $write['occurred_at'] ?? 0 ),
				'attempts'     => (int) ( $write['attempts'] ?? 1 ),
				'failure'      => (string) ( $write['failure'] ?? '' ),
				'code'         => (string) ( $write['code'] ?? '' ),
				'message'      => (string) ( $write['message'] ?? '' ),
				'failed_at'    => (int) ( $write['failed_at'] ?? 0 ),
			);
		}
		return $writes;
	}

	/**
	 * @return string '', not_connected, no_location, sync_off or no_write_scope.
	 */
	public static function blocker(): string {
		if ( ConnectionStore::CONNECTED !== ConnectionStore::state() ) {
			return 'not_connected';
		}
		if ( '' === Settings::location_id() ) {
			return 'no_location';
		}
		if ( ! Settings::sync_enabled() ) {
			return 'sync_off';
		}
		return WebSales::has_write_scope() ? '' : 'no_write_scope';
	}

	/**
	 * @param bool      $now   Run the writes in this process.
	 * @return array{queued: array<int, array<string, mixed>>, kept: array<int, array<string, mixed>>, outcomes: string[]}
	 */
	public static function resend( \WC_Order $order, bool $now ): array {
		$queued = array();
		$kept   = array();
		$left   = array();
		foreach ( self::get( $order ) as $key => $write ) {
			$product   = wc_get_product( $write['product_id'] );
			$variation = $product instanceof \WC_Product ? Meta::variation_id( $product ) : '';
			if ( '' === $variation ) {
				$left[ $key ] = $write;
				$kept[]       = $write + array( 'product_name' => $product instanceof \WC_Product ? $product->get_name() : '#' . $write['product_id'] );
				continue;
			}
			$same     = ( in_array( $write['failure'], Writer::RETRYABLE, true ) || Writer::DEACTIVATED === $write['failure'] ) && $variation === $write['variation_id'];
			$queued[] = array(
				'order_id'     => $order->get_id(),
				'item_id'      => $write['item_id'],
				'product_id'   => $write['product_id'],
				'variation_id' => $variation,
				'quantity'     => $write['quantity'],
				'kind'         => $write['kind'],
				'key'          => $same ? $write['key'] : Writer::key( $order->get_id(), $write['item_id'], $write['kind'] ),
				'occurred_at'  => $write['occurred_at'] > 0 ? $write['occurred_at'] : time(),
				'attempt'      => 1,
			);
			self::clear_item_mark( $order, $write['item_id'] );
		}
		if ( array() === $queued ) {
			return array(
				'queued'   => array(),
				'kept'     => $kept,
				'outcomes' => array(),
			);
		}

		if ( array() === $left ) {
			$order->delete_meta_data( self::META );
		} else {
			$order->update_meta_data( self::META, $left );
		}
		$order->save_meta_data();
		$status = SyncStatus::get();
		SyncStatus::update( array( 'failed_writes' => max( 0, $status['failed_writes'] - count( $queued ) ) ) );

		$outcomes = array();
		foreach ( $queued as $args ) {
			if ( $now ) {
				$outcomes[] = Writer::run_now( $args );
			} else {
				Writer::enqueue( $args );
			}
		}
		return array(
			'queued'   => $queued,
			'kept'     => $kept,
			'outcomes' => $outcomes,
		);
	}

	/**
	 * @param \WC_Order $order   The order object the caller holds, so a later save of it keeps the change.
	 * @param int       $item_id Only this order item's writes, or 0 for every write of the order.
	 * @return array{settled: array<int, array<string, mixed>>, stock: string, busy: bool} The settled writes with their
	 *         product names, and how the stock was set: read, queued, skipped, or '' when nothing was settled.
	 */
	public static function settle( \WC_Order $order, int $item_id = 0 ): array {
		$lock = self::LOCK_PREFIX . $order->get_id();
		if ( ! Lock::acquire( $lock ) ) {
			return array(
				'settled' => array(),
				'stock'   => '',
				'busy'    => true,
			);
		}
		try {
			return Context::with(
				'settle',
				$order->get_id(),
				static function () use ( $order, $item_id ): array {
					return self::settle_locked( $order, $item_id );
				}
			);
		} finally {
			Lock::release( $lock );
		}
	}

	/**
	 * @return array{settled: array<int, array<string, mixed>>, stock: string, busy: bool}
	 */
	private static function settle_locked( \WC_Order $order, int $item_id ): array {
		$order->read_meta_data( true );
		$writes  = self::get( $order );
		$settled = array();
		foreach ( $writes as $key => $write ) {
			if ( 0 === $item_id || $write['item_id'] === $item_id ) {
				$settled[ $key ] = $write;
			}
		}
		if ( array() === $settled ) {
			return array(
				'settled' => array(),
				'stock'   => '',
				'busy'    => false,
			);
		}

		$rows     = self::forget( $order, $writes, $settled );
		$products = array_column( $rows, 'product_id' );

		$user = wp_get_current_user();
		CallLog::decision( 'info', sprintf( '%1$d failed write(s) marked as fixed by hand in Square by user %2$d. Nothing was written to Square.', count( $rows ), $user->ID ) );
		$stock = StockSync::refresh( $products );
		if ( 'failed' === $stock ) {
			Scheduler::run_now();
			CallLog::decision( 'warning', 'Square\'s count could not be read after the settle: a full sync is queued to set the stock.' );
			$stock = 'queued';
		}
		$order->add_order_note( self::settle_note( $user, $rows, $stock ), 0, true );
		return array(
			'settled' => $rows,
			'stock'   => $stock,
			'busy'    => false,
		);
	}

	/**
	 * @param \WC_Order $order   The order WooCommerce restores.
	 * @return int|null The units of the failed sales settled here (0 for none), or null while another settle of the
	 *                  order holds its lock (bounded-sync-order-edits, design.md, Decision 10).
	 */
	public static function void_sale( \WC_Order $order, int $item_id ): ?int {
		$lock = self::LOCK_PREFIX . $order->get_id();
		if ( $item_id <= 0 ) {
			return 0;
		}
		if ( ! Lock::acquire( $lock ) ) {
			return null;
		}
		try {
			$order->read_meta_data( true );
			$writes = self::get( $order );
			$void   = array();
			foreach ( $writes as $key => $write ) {
				if ( $write['item_id'] === $item_id && Writer::SALE === $write['kind'] ) {
					$void[ $key ] = $write;
				}
			}
			if ( array() === $void ) {
				return 0;
			}
			$rows = self::forget( $order, $writes, $void );
			$order->add_order_note(
				sprintf(
					/* translators: %s: the changes, such as "sale of 2 × Product A". */
					__( 'WooCommerce put this order’s stock back, but its %s never reached Square, so no restock was sent for it. The failed sale is settled; nothing was written to Square.', 'upgeoseo-inventory-sync-for-square' ),
					self::changes( $rows )
				)
			);
			return (int) array_sum( array_column( $rows, 'quantity' ) );
		} finally {
			Lock::release( $lock );
		}
	}

	public static function keep_queued(): void {
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! class_exists( '\ActionScheduler_Store' ) || ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		for ( $offset = 0; ; $offset += 100 ) {
			$actions = as_get_scheduled_actions(
				array(
					'hook'     => Writer::HOOK,
					'group'    => Lifecycle::GROUP,
					'status'   => \ActionScheduler_Store::STATUS_PENDING,
					'orderby'  => 'date',
					'order'    => 'ASC',
					'per_page' => 100,
					'offset'   => $offset,
				)
			);
			foreach ( $actions as $action ) {
				$args  = $action instanceof \ActionScheduler_Action ? $action->get_args() : array();
				$write = $args[0] ?? null;
				if ( is_array( $write ) && isset( $write['variation_id'], $write['quantity'], $write['kind'], $write['key'] ) ) {
					Writer::drop( $write );
				}
			}
			if ( count( $actions ) < 100 ) {
				return;
			}
		}
	}

	/**
	 * @param array<string, array<string, mixed>> $writes  Every failed write of the order, by key.
	 * @param array<string, array<string, mixed>> $settled The ones settled, by key.
	 * @return array<int, array<string, mixed>> The settled writes with their product names.
	 */
	private static function forget( \WC_Order $order, array $writes, array $settled ): array {
		$left = array_diff_key( $writes, $settled );
		if ( array() === $left ) {
			$order->delete_meta_data( self::META );
		} else {
			$order->update_meta_data( self::META, $left );
		}
		$order->save_meta_data();
		$status = SyncStatus::get();
		SyncStatus::update( array( 'failed_writes' => max( 0, $status['failed_writes'] - count( $settled ) ) ) );

		$rows = array();
		foreach ( $settled as $write ) {
			if ( Writer::SALE === $write['kind'] ) {
				Meta::add_pending( (int) $write['product_id'], - (int) $write['quantity'] );
			}
			self::clear_item_mark( $order, (int) $write['item_id'] );
			$product = wc_get_product( (int) $write['product_id'] );
			$rows[]  = $write + array( 'product_name' => $product instanceof \WC_Product ? $product->get_name() : '#' . (int) $write['product_id'] );
		}
		return $rows;
	}

	/**
	 * @param array<int, array<string, mixed>> $rows The settled writes with their product names.
	 */
	private static function changes( array $rows ): string {
		$changes = array();
		foreach ( $rows as $row ) {
			$changes[] = sprintf(
				/* translators: 1: "sale" or "restock", 2: units, 3: product name. */
				__( '%1$s of %2$d × %3$s', 'upgeoseo-inventory-sync-for-square' ),
				Writer::SALE === $row['kind'] ? __( 'sale', 'upgeoseo-inventory-sync-for-square' ) : __( 'restock', 'upgeoseo-inventory-sync-for-square' ),
				(int) $row['quantity'],
				(string) $row['product_name']
			);
		}
		return implode( ', ', $changes );
	}

	/**
	 * @param \WP_User                         $user  The current user; none in WP-CLI without --user.
	 * @param array<int, array<string, mixed>> $rows  The settled writes with their product names.
	 */
	private static function settle_note( \WP_User $user, array $rows, string $stock ): string {
		if ( 'read' === $stock ) {
			$after = __( 'The stock was set from Square’s count.', 'upgeoseo-inventory-sync-for-square' );
		} elseif ( 'queued' === $stock ) {
			$after = __( 'Square’s count could not be read just now, so a full sync is queued to set the stock.', 'upgeoseo-inventory-sync-for-square' );
		} else {
			$after = __( 'The stock was not read from Square now; the sync sets it when it next runs.', 'upgeoseo-inventory-sync-for-square' );
		}
		return sprintf(
			/* translators: 1: user name, or "WP-CLI"; 2: the changes, such as "sale of 2 × Product A"; 3: how the stock was set. */
			__( '%1$s marked this order’s failed Square stock changes as fixed by hand: %2$s. Nothing was written to Square. %3$s', 'upgeoseo-inventory-sync-for-square' ),
			$user->exists() ? $user->display_name : 'WP-CLI',
			self::changes( $rows ),
			$after
		);
	}

	private static function clear_item_mark( \WC_Order $order, int $item_id ): void {
		$item = $item_id > 0 ? $order->get_item( $item_id ) : false;
		if ( $item instanceof \WC_Order_Item && '' !== $item->get_meta( Meta::WRITE_FAILED ) ) {
			$item->delete_meta_data( Meta::WRITE_FAILED );
			$item->save();
		}
	}
}
