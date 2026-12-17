<?php

namespace UPGeoSEO\Square\Sync;

use UPGeoSEO\Square\Connection\ConnectionStore;
use UPGeoSEO\Square\Settings;

defined( 'ABSPATH' ) || exit;

final class WebSales {

	const SCOPE = 'INVENTORY_WRITE';

	public static function hook(): void {
		add_action( 'woocommerce_reduce_order_item_stock', array( self::class, 'on_reduce' ), 10, 3 );
		add_action( 'woocommerce_restore_order_item_stock', array( self::class, 'on_restore' ), 10, 4 );
		add_action( 'woocommerce_restock_refunded_item', array( self::class, 'on_refund_restock' ), 10, 5 );
		OrderEdits::hook();
	}

	public static function has_write_scope(): bool {
		$scopes = ConnectionStore::view()['scopes'] ?? array();
		return is_array( $scopes ) && in_array( self::SCOPE, $scopes, true );
	}

	/**
	 * @param mixed $item   Order item (WC_Order_Item_Product).
	 * @param mixed $change WooCommerce's change: product, from, to.
	 * @param mixed $order  Order (WC_Order).
	 */
	public static function on_reduce( $item, $change, $order ): void {
		if ( ! $item instanceof \WC_Order_Item_Product || ! $order instanceof \WC_Order || ! is_array( $change ) ) {
			return;
		}
		$quantity = (int) round( (float) ( is_numeric( $change['from'] ?? null ) ? $change['from'] : 0 ) - (float) ( is_numeric( $change['to'] ?? null ) ? $change['to'] : 0 ) );
		self::follow( $item, $order, $quantity, 0 );
	}

	/**
	 * @param mixed $item      Order item (WC_Order_Item_Product).
	 * @param mixed $new_stock New stock.
	 * @param mixed $old_stock Old stock.
	 * @param mixed $order     Order (WC_Order).
	 */
	public static function on_restore( $item, $new_stock, $old_stock, $order ): void {
		if ( ! $item instanceof \WC_Order_Item_Product || ! $order instanceof \WC_Order ) {
			return;
		}
		$restored = (int) round( ( is_numeric( $new_stock ) ? (float) $new_stock : 0.0 ) - ( is_numeric( $old_stock ) ? (float) $old_stock : 0.0 ) );
		$voided   = 0;
		if ( Writer::SALE === $item->get_meta( Meta::WRITE_FAILED ) ) {
			$voided = FailedWrites::void_sale( $order, (int) $item->get_id() );
			if ( null === $voided || '' === (string) $item->get_meta( Meta::SOLD ) ) {
				return;
			}
		}
		self::follow( $item, $order, 0, $restored, $voided );
	}

	/**
	 * @param mixed $product_id Product id.
	 * @param mixed $old_stock  Old stock.
	 * @param mixed $new_stock  New stock.
	 * @param mixed $order      Order (WC_Order).
	 * @param mixed $product    Product (WC_Product).
	 */
	public static function on_refund_restock( $product_id, $old_stock, $new_stock, $order, $product ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$product = $product instanceof \WC_Product ? $product : wc_get_product( is_numeric( $product_id ) ? (int) $product_id : 0 );
		if ( ! $product instanceof \WC_Product ) {
			return;
		}
		$refunded = OrderEdits::refunded_item( $order, $product );
		if ( null !== $refunded ) {
			self::follow( $refunded['item'], $order, $refunded['after'], $refunded['before'], 0, true );
			return;
		}
		$quantity = (int) round( ( is_numeric( $new_stock ) ? (float) $new_stock : 0.0 ) - ( is_numeric( $old_stock ) ? (float) $old_stock : 0.0 ) );
		self::queue( $product, $order, 0, $quantity, Writer::RESTOCK );
	}

	/**
	 * @param int                    $after  The item's reduced stock after WooCommerce's change.
	 * @param int                    $before The item's reduced stock before it: what an item without a record sent.
	 * @param int                    $voided Units of the item's failed sales just settled, which Square never got.
	 * @param bool                   $refund Whether a refund's restock: its write carries item 0.
	 */
	public static function follow( \WC_Order_Item_Product $item, \WC_Order $order, int $after, int $before, int $voided = 0, bool $refund = false ): void {
		$product = $item->get_product();
		if ( ! $product instanceof \WC_Product || '' === Meta::variation_id( $product ) ) {
			return;
		}
		$stored = (string) $item->get_meta( Meta::SOLD );
		$sent   = max( 0, ( '' === $stored ? $before : (int) $stored ) - $voided );
		$after  = max( 0, $after );
		$delta  = $after - $sent;
		$queued = 0 === $delta || self::queue( $product, $order, $refund ? 0 : (int) $item->get_id(), abs( $delta ), $delta > 0 ? Writer::SALE : Writer::RESTOCK );
		$record = (string) ( $queued ? $after : $sent );
		if ( $record !== $stored ) {
			$item->update_meta_data( Meta::SOLD, $record );
			$item->save();
		}
	}

	/**
	 * @param mixed     $product  Product.
	 * @param int       $item_id  Order item id, or 0 for a refund.
	 * @param string    $kind     Writer::SALE or Writer::RESTOCK.
	 */
	private static function queue( $product, \WC_Order $order, int $item_id, int $quantity, string $kind ): bool {
		if ( $quantity <= 0 || ! $product instanceof \WC_Product || ! Settings::sync_enabled() || ! self::has_write_scope() ) {
			return false;
		}
		$variation = Meta::variation_id( $product );
		if ( '' === $variation ) {
			return false;
		}
		if ( Writer::SALE === $kind ) {
			Meta::add_pending( $product->get_id(), $quantity );
		}
		Writer::enqueue(
			array(
				'order_id'     => $order->get_id(),
				'item_id'      => $item_id,
				'product_id'   => $product->get_id(),
				'variation_id' => $variation,
				'quantity'     => $quantity,
				'kind'         => $kind,
				'key'          => Writer::key( $order->get_id(), $item_id, $kind ),
				'occurred_at'  => time(),
				'attempt'      => 1,
			)
		);
		return true;
	}
}
