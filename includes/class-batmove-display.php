<?php
/**
 * Tracking link for customers: emails and the My Account order view.
 *
 * @package BatMove
 */

defined( 'ABSPATH' ) || exit;

final class BatMove_Display {

	public static function register() {
		add_action( 'woocommerce_email_after_order_table', array( __CLASS__, 'email' ), 10, 3 );
		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'account' ) );
	}

	/**
	 * @param WC_Order $order         Order.
	 * @param bool     $sent_to_admin Whether the email goes to staff.
	 * @param bool     $plain_text    Plain text email.
	 */
	public static function email( $order, $sent_to_admin, $plain_text ) {
		$url = self::url( $order );
		if ( $sent_to_admin || '' === $url ) {
			return;
		}
		$label = __( 'Track your delivery:', 'bat-move' );
		if ( $plain_text ) {
			echo esc_html( $label ) . ' ' . esc_url_raw( $url ) . "\n\n";
			return;
		}
		echo '<p>' . esc_html( $label ) . ' <a href="' . esc_url( $url ) . '">' . esc_html( $order->get_meta( BatMove_Meta::TRACKING_CODE ) ) . '</a></p>';
	}

	/**
	 * @param WC_Order $order Order.
	 */
	public static function account( $order ) {
		$url = self::url( $order );
		if ( '' === $url ) {
			return;
		}
		echo '<p class="batmove-tracking">' . esc_html__( 'Track your delivery:', 'bat-move' ) . ' <a href="' . esc_url( $url ) . '">' . esc_html( $order->get_meta( BatMove_Meta::TRACKING_CODE ) ) . '</a></p>';
	}

	/**
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private static function url( $order ) {
		return $order instanceof WC_Order ? (string) $order->get_meta( BatMove_Meta::TRACKING_URL ) : '';
	}
}
