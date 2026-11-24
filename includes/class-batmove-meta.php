<?php
/**
 * Order meta keys and the one place that writes Bat Move data onto an order.
 *
 * @package BatMove
 */

defined( 'ABSPATH' ) || exit;

final class BatMove_Meta {

	const ORDER_ID      = '_batmove_order_id';
	const TRACKING_CODE = '_batmove_tracking_code';
	const PUBLIC_STATUS = '_batmove_public_status';
	const TRACKING_URL  = '_batmove_tracking_url';
	const LAST_ERROR    = '_batmove_last_error';
	const STATE         = '_batmove_state';
	const UPDATED_AT    = '_batmove_updated_at';
	const RETURN_ID     = '_batmove_return_id';
	const RETURN_STATUS = '_batmove_return_status';
	const RETURN_AT     = '_batmove_return_updated_at';

	/**
	 * Copies tracking fields from an API order or event payload. Caller saves.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $data  Payload with any of trackingCode, publicStatus, trackingUrl, updatedAt.
	 */
	public static function store_tracking( $order, array $data ) {
		$map = array(
			'trackingCode' => self::TRACKING_CODE,
			'publicStatus' => self::PUBLIC_STATUS,
			'updatedAt'    => self::UPDATED_AT,
		);
		foreach ( $map as $field => $key ) {
			if ( ! empty( $data[ $field ] ) && is_string( $data[ $field ] ) ) {
				$order->update_meta_data( $key, sanitize_text_field( $data[ $field ] ) );
			}
		}
		$url = ! empty( $data['trackingUrl'] ) && is_string( $data['trackingUrl'] ) ? esc_url_raw( $data['trackingUrl'], array( 'http', 'https' ) ) : '';
		if ( '' !== $url ) {
			$order->update_meta_data( self::TRACKING_URL, $url );
		}
	}
}
