<?php

namespace UPGeoSEO\Square\Admin;

use UPGeoSEO\Square\Sync\FailedWrites;
use UPGeoSEO\Square\Sync\Meta;
use UPGeoSEO\Square\Sync\Writer;

defined( 'ABSPATH' ) || exit;

final class OrderActions {

	const ACTION = 'upgeoseo_sq_settle';

	const NONCE_FIELD = 'woocommerce_meta_nonce';

	const NONCE_ACTION = 'woocommerce_save_data';

	public static function hook(): void {
		add_filter( 'woocommerce_order_actions', array( self::class, 'actions' ), 10, 2 );
		add_action( 'woocommerce_order_action_' . self::ACTION, array( self::class, 'run' ) );
		add_filter( 'woocommerce_order_item_display_meta_key', array( self::class, 'mark_key' ), 10, 2 );
		add_filter( 'woocommerce_order_item_display_meta_value', array( self::class, 'mark_value' ), 10, 2 );
	}

	/**
	 * @param mixed $display_key The label WooCommerce would show.
	 * @param mixed $meta        The meta (WC_Meta_Data: key, value).
	 * @return mixed
	 */
	public static function mark_key( $display_key, $meta = null ) {
		return self::is_mark( $meta ) ? __( 'Square', 'upgeoseo-inventory-sync-for-square' ) : $display_key;
	}

	/**
	 * @param mixed $display_value The value WooCommerce would show.
	 * @param mixed $meta          The meta (WC_Meta_Data: key, value).
	 * @return mixed
	 */
	public static function mark_value( $display_value, $meta = null ) {
		if ( ! self::is_mark( $meta ) ) {
			return $display_value;
		}
		switch ( is_scalar( $meta->value ) ? (string) $meta->value : '' ) {
			case Writer::SALE:
				return __( 'Sale not recorded', 'upgeoseo-inventory-sync-for-square' );
			case Writer::RESTOCK:
				return __( 'Restock not recorded', 'upgeoseo-inventory-sync-for-square' );
			default:
				return $display_value;
		}
	}

	/**
	 * @param mixed $meta The meta.
	 */
	private static function is_mark( $meta ): bool {
		return is_object( $meta ) && isset( $meta->key ) && Meta::WRITE_FAILED === $meta->key;
	}

	/**
	 * @param mixed $actions The order's actions: key => label.
	 * @param mixed $order   The order, or null.
	 * @return mixed
	 */
	public static function actions( $actions, $order = null ) {
		if ( ! is_array( $actions ) || ! $order instanceof \WC_Order || array() === FailedWrites::get( $order ) ) {
			return $actions;
		}
		$actions[ self::ACTION ] = __( 'Mark Square stock as fixed by hand', 'upgeoseo-inventory-sync-for-square' );
		return $actions;
	}

	/**
	 * @param mixed $order The order (WC_Order).
	 */
	public static function run( $order ): void {
		if ( ! $order instanceof \WC_Order || ! current_user_can( 'edit_shop_order', $order->get_id() ) ) {
			return;
		}
		$nonce = isset( $_POST[ self::NONCE_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return;
		}
		FailedWrites::settle( $order );
	}
}
