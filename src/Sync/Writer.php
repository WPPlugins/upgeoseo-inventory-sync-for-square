<?php

namespace UPGeoSEO\Square\Sync;

use UPGeoSEO\Square\Lifecycle;
use UPGeoSEO\Square\Log\CallLog;
use UPGeoSEO\Square\Log\Context;
use UPGeoSEO\Square\Settings;
use UPGeoSEO\Square\Square\Api;
use UPGeoSEO\Square\Square\Client;
use UPGeoSEO\Square\Square\Response;

defined( 'ABSPATH' ) || exit;

final class Writer {

	const HOOK = 'upgeoseo_sq_write';

	const SALE = 'sale';

	const RESTOCK = 'restock';

	const MAX_ATTEMPTS = 5;

	const DEACTIVATED = 'deactivated';

	const BACKOFF = array( 60, 300, 1800, 1800 );

	const RETRYABLE = array( Response::NETWORK, Response::SERVER_ERROR, Response::RATE_LIMITED, Response::UNAUTHORIZED, Response::NOT_CONNECTED );

	public static function key( int $order_id, int $item_id, string $kind ): string {
		return sprintf( 'wc-%s-%d-%d-%s-%s', substr( md5( home_url() ), 0, 8 ), $order_id, $item_id, $kind, bin2hex( random_bytes( 6 ) ) );
	}

	/**
	 * @param array<string, mixed> $args  The write.
	 */
	public static function enqueue( array $args, int $delay = 0 ): void {
		if ( ! function_exists( 'as_enqueue_async_action' ) || ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		if ( $delay > 0 ) {
			as_schedule_single_action( time() + $delay, self::HOOK, array( $args ), Lifecycle::GROUP );
			return;
		}
		as_enqueue_async_action( self::HOOK, array( $args ), Lifecycle::GROUP );
	}

	/**
	 * @param mixed $args The write, as enqueue() stored it.
	 */
	public static function run( $args ): void {
		if ( is_array( $args ) ) {
			self::run_now( $args );
		}
	}

	/**
	 * @param array<string, mixed> $args The write, as enqueue() stored it.
	 * @return string What happened: written, retrying, failed, or invalid for args that are not a write.
	 */
	public static function run_now( array $args ): string {
		if ( ! isset( $args['variation_id'], $args['quantity'], $args['kind'], $args['key'] ) ) {
			return 'invalid';
		}
		return Context::with(
			'write',
			(int) ( $args['order_id'] ?? 0 ),
			static function () use ( $args ): string {
				return self::attempt( $args );
			}
		);
	}

	/**
	 * @param array<string, mixed> $args The write.
	 */
	private static function attempt( array $args ): string {
		$sale     = self::SALE === $args['kind'];
		$location = Settings::location_id();
		$response = '' === $location ? Response::not_connected() : Api::call(
			static function ( Client $client ) use ( $args, $location, $sale ): Response {
				return $client->adjust(
					(string) $args['key'],
					(string) $args['variation_id'],
					$location,
					$sale ? 'IN_STOCK' : 'NONE',
					$sale ? 'SOLD' : 'IN_STOCK',
					(int) $args['quantity'],
					(int) ( $args['occurred_at'] ?? time() )
				);
			}
		);

		if ( $response->is_ok() ) {
			if ( $sale ) {
				Meta::add_pending( (int) ( $args['product_id'] ?? 0 ), - (int) $args['quantity'] );
			}
			$count = Client::in_stock_count( $response, (string) $args['variation_id'] );
			if ( null !== $count ) {
				StockSync::apply( (int) ( $args['product_id'] ?? 0 ), $count['quantity'], $count['calculated_at'] );
			}
			return 'written';
		}

		$attempt = max( 1, (int) ( $args['attempt'] ?? 1 ) );
		$reason  = '' !== $response->code() ? $response->kind() . ' ' . $response->code() : $response->kind();
		if ( in_array( $response->kind(), self::RETRYABLE, true ) && $attempt < self::MAX_ATTEMPTS ) {
			$args['attempt'] = $attempt + 1;
			$delay           = self::BACKOFF[ $attempt - 1 ];
			CallLog::decision(
				'warning',
				sprintf( 'The %1$s write of %2$d × %3$s failed (%4$s): attempt %5$d of %6$d in %7$d s.', (string) $args['kind'], (int) $args['quantity'], (string) $args['variation_id'], $reason, $attempt + 1, self::MAX_ATTEMPTS, $delay )
			);
			self::enqueue( $args, $delay );
			return 'retrying';
		}
		CallLog::decision(
			'error',
			sprintf(
				'The %1$s write of %2$d × %3$s failed for good (%4$s) after %5$d attempt(s). The order has a note.',
				(string) $args['kind'],
				(int) $args['quantity'],
				(string) $args['variation_id'],
				$reason,
				$attempt
			)
		);
		self::give_up( $args, $response );
		return 'failed';
	}

	/**
	 * @param array<string, mixed> $args     The write.
	 */
	private static function give_up( array $args, Response $response ): void {
		$reason = '' !== $response->code() ? $response->code() : $response->kind();
		self::keep(
			$args,
			$response,
			static function ( string $name, int $quantity, string $kind, int $order_id ) use ( $reason ): string {
				return sprintf(
					/* translators: 1: product name, 2: units, 3: "sale" or "restock", 4: Square's error code or kind, 5: order ID. */
					__( 'UPGeoSEO Inventory Sync for Square could not write this order\'s %3$s of %2$d × %1$s to Square (%4$s). If Square never got this change, write it again with WP-CLI: wp upgeoseo-sq resend --order=%5$d. If you already fixed the count in Square by hand, choose “Mark Square stock as fixed by hand” under Order actions, or run wp upgeoseo-sq settle --order=%5$d: nothing is written to Square then.', 'upgeoseo-inventory-sync-for-square' ),
					$name,
					$quantity,
					$kind,
					$reason,
					$order_id
				);
			}
		);
	}

	/**
	 * @param array<string, mixed> $args The write, as enqueue() stored it.
	 */
	public static function drop( array $args ): void {
		$args['attempt'] = max( 0, (int) ( $args['attempt'] ?? 1 ) - 1 );
		self::keep(
			$args,
			new Response( self::DEACTIVATED, 0, array(), '', '' ),
			static function ( string $name, int $quantity, string $kind, int $order_id ): string {
				return sprintf(
					/* translators: 1: product name, 2: units, 3: "sale" or "restock", 4: order ID. */
					__( 'UPGeoSEO Inventory Sync for Square was deactivated before this order\'s %3$s of %2$d × %1$s reached Square, so the change was not sent. Once the plugin is active again: if Square never got this change, write it with WP-CLI: wp upgeoseo-sq resend --order=%4$d. If you already fixed the count in Square by hand, choose “Mark Square stock as fixed by hand” under Order actions, or run wp upgeoseo-sq settle --order=%4$d: nothing is written to Square then.', 'upgeoseo-inventory-sync-for-square' ),
					$name,
					$quantity,
					$kind,
					$order_id
				);
			}
		);
	}

	/**
	 * @param array<string, mixed> $args     The write.
	 * @param Response             $response Its last answer, or the deactivation.
	 * @param callable             $note     The note: ( product name, units, "sale" or "restock", order ID ) → text.
	 */
	private static function keep( array $args, Response $response, callable $note ): void {
		$status = SyncStatus::get();
		SyncStatus::update( array( 'failed_writes' => $status['failed_writes'] + 1 ) );

		$order = wc_get_order( (int) ( $args['order_id'] ?? 0 ) );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$product = wc_get_product( (int) ( $args['product_id'] ?? 0 ) );
		$name    = $product instanceof \WC_Product ? $product->get_name() : '#' . (int) ( $args['product_id'] ?? 0 );
		$order->add_order_note(
			(string) $note(
				$name,
				(int) $args['quantity'],
				self::SALE === $args['kind'] ? __( 'sale', 'upgeoseo-inventory-sync-for-square' ) : __( 'restock', 'upgeoseo-inventory-sync-for-square' ),
				$order->get_id()
			)
		);
		FailedWrites::add( $order, $args, $response );
		$item_id = (int) ( $args['item_id'] ?? 0 );
		$item    = $item_id > 0 ? $order->get_item( $item_id ) : false;
		if ( $item instanceof \WC_Order_Item ) {
			$item->update_meta_data( Meta::WRITE_FAILED, (string) $args['kind'] );
			$item->save();
		}
	}
}
