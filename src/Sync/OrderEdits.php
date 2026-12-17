<?php

namespace UPGeoSEO\Square\Sync;

defined( 'ABSPATH' ) || exit;

final class OrderEdits {

	/**
	 * @var array<int, int>
	 */
	private static $adjusting = array();

	/**
	 * @var array<int, array<int, int>>
	 */
	private static $refunding = array();

	public static function hook(): void {
		add_filter( 'woocommerce_prevent_adjust_line_item_product_stock', array( self::class, 'before_adjust' ), PHP_INT_MAX, 3 );
		add_action( 'woocommerce_after_order_item_object_save', array( self::class, 'after_save' ) );
		add_filter( 'woocommerce_can_restock_refunded_items', array( self::class, 'before_refund' ), PHP_INT_MAX, 3 );
	}

	/**
	 * @param mixed $prevent       Whether another filter stops the adjustment.
	 * @param mixed $item          Order item.
	 * @param mixed $item_quantity The quantity to adjust to, or -1 for the item's own.
	 * @return mixed
	 */
	public static function before_adjust( $prevent, $item, $item_quantity = -1 ) {
		if ( $prevent || ! $item instanceof \WC_Order_Item_Product || $item->get_id() <= 0 ) {
			return $prevent;
		}
		$product = $item->get_product();
		if ( ! $product instanceof \WC_Product || ! $product->managing_stock() ) {
			return $prevent;
		}
		$quantity = is_numeric( $item_quantity ) && $item_quantity >= 0 ? self::amount( $item_quantity ) : self::amount( $item->get_quantity() );
		$reduced  = self::amount( $item->get_meta( '_reduced_stock', true ) );
		$refunded = self::amount( $item->get_meta( '_restock_refunded_items', true ) );
		$diff     = 0 === $quantity ? -$reduced : $quantity - $refunded - $reduced;
		if ( 0 !== $diff ) {
			self::$adjusting[ $item->get_id() ] = $reduced;
		}
		return $prevent;
	}

	/**
	 * @param mixed $item The saved order item.
	 */
	public static function after_save( $item ): void {
		if ( ! $item instanceof \WC_Order_Item_Product || ! isset( self::$adjusting[ $item->get_id() ] ) ) {
			return;
		}
		$before = self::$adjusting[ $item->get_id() ];
		$after  = self::amount( $item->get_meta( '_reduced_stock', true ) );
		if ( $after === $before ) {
			return;
		}
		unset( self::$adjusting[ $item->get_id() ] );
		$order = wc_get_order( $item->get_order_id() );
		if ( $order instanceof \WC_Order ) {
			WebSales::follow( $item, $order, $after, $before );
		}
	}

	/**
	 * @param mixed $can                 Whether the items may be restocked.
	 * @param mixed $order               Order.
	 * @param mixed $refunded_line_items Item id → refund line (qty, refund_total, …).
	 * @return mixed
	 */
	public static function before_refund( $can, $order, $refunded_line_items ) {
		if ( ! $can || ! $order instanceof \WC_Order || ! is_array( $refunded_line_items ) ) {
			return $can;
		}
		foreach ( $order->get_items() as $item_id => $item ) {
			if ( isset( $refunded_line_items[ $item_id ]['qty'] ) && $item instanceof \WC_Order_Item_Product ) {
				self::$refunding[ $order->get_id() ][ (int) $item_id ] = self::amount( $item->get_meta( '_reduced_stock', true ) );
			}
		}
		return $can;
	}

	/**
	 * @param \WC_Order   $order   The order WooCommerce restocks.
	 * @return array{item: \WC_Order_Item_Product, before: int, after: int}|null
	 */
	public static function refunded_item( \WC_Order $order, \WC_Product $product ): ?array {
		$items = $order->get_items();
		foreach ( self::$refunding[ $order->get_id() ] ?? array() as $item_id => $before ) {
			$item = $items[ $item_id ] ?? null;
			if ( ! $item instanceof \WC_Order_Item_Product || ( $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id() ) !== $product->get_id() ) {
				continue;
			}
			$after = self::amount( $item->get_meta( '_reduced_stock', true ) );
			if ( $after === $before ) {
				continue;
			}
			unset( self::$refunding[ $order->get_id() ][ $item_id ] );
			return array(
				'item'   => $item,
				'before' => $before,
				'after'  => $after,
			);
		}
		return null;
	}

	/**
	 * @param mixed $value Meta value or quantity.
	 */
	private static function amount( $value ): int {
		return (int) wc_stock_amount( is_numeric( $value ) ? (float) $value : 0 );
	}
}
