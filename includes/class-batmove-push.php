<?php
/**
 * Sends WooCommerce orders to Bat Move and cancels them there.
 *
 * @package BatMove
 */

defined( 'ABSPATH' ) || exit;

final class BatMove_Push {

	const GROUP = 'batmove';

	public static function register() {
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'on_processing' ) );
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'on_cancelled' ) );
		add_action( 'batmove_push_order', array( __CLASS__, 'run' ), 10, 2 );
		add_action( 'batmove_cancel_order', array( __CLASS__, 'run_cancel' ), 10, 2 );

		add_filter( 'woocommerce_order_actions', array( __CLASS__, 'add_order_action' ) );
		add_action( 'woocommerce_order_action_batmove_send', array( __CLASS__, 'order_action' ) );

		foreach ( array( 'woocommerce_page_wc-orders', 'edit-shop_order' ) as $screen ) {
			add_filter( 'bulk_actions-' . $screen, array( __CLASS__, 'add_bulk_action' ) );
			add_filter( 'handle_bulk_actions-' . $screen, array( __CLASS__, 'handle_bulk_action' ), 10, 3 );
		}
		add_action( 'admin_notices', array( __CLASS__, 'bulk_notice' ) );
	}

	/**
	 * @param int $order_id Order id.
	 */
	public static function on_processing( $order_id ) {
		if ( 'yes' !== BatMove_Settings::get( 'auto_send', 'yes' ) || ! BatMove_Settings::api() || BatMove_Settings::disconnected() ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( $order && ! $order->get_meta( BatMove_Meta::ORDER_ID ) && ! in_array( $order->get_meta( BatMove_Meta::STATE ), array( 'review', 'skipped' ), true ) ) {
			self::queue( $order_id );
		}
	}

	/**
	 * Only a shipment nobody has picked up yet can be cancelled.
	 *
	 * @param int $order_id Order id.
	 */
	public static function on_cancelled( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! $order->get_meta( BatMove_Meta::ORDER_ID ) || 'processing' !== $order->get_meta( BatMove_Meta::PUBLIC_STATUS ) ) {
			return;
		}
		as_enqueue_async_action( 'batmove_cancel_order', array( (int) $order_id, 1 ), self::GROUP, true );
	}

	/**
	 * @param int $order_id Order id.
	 */
	public static function queue( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$order->update_meta_data( BatMove_Meta::STATE, 'queued' );
		$order->save_meta_data();
		as_enqueue_async_action( 'batmove_push_order', array( (int) $order_id, 1 ), self::GROUP, true );
	}

	/**
	 * Action Scheduler callback. Failures are recorded on the order, never thrown.
	 *
	 * @param int $order_id Order id.
	 * @param int $attempt  Attempt number, starting at 1.
	 */
	public static function run( $order_id, $attempt = 1 ) {
		$order = wc_get_order( $order_id );
		$api   = BatMove_Settings::api();
		if ( ! $order || ! $api || $order->get_meta( BatMove_Meta::ORDER_ID ) ) {
			return;
		}
		if ( $order->has_status( array( 'cancelled', 'refunded', 'failed', 'trash' ) ) ) {
			return;
		}

		if ( BatMove_Settings::disconnected() ) {
			self::fail( $order, __( 'the integration is disconnected in Bat Move', 'bat-move' ) );
			return;
		}

		$built = BatMove_Logic::build_payload( self::snapshot( $order ), BatMove_Settings::payload_config() );
		if ( isset( $built['errors'] ) ) {
			self::fail( $order, self::explain( $built['errors'] ) );
			return;
		}

		$result  = $api->request( 'POST', '/integrations/intake', $built['payload'] );
		$outcome = BatMove_Logic::intake_outcome( $result['status'], $result['body'] );

		if ( 'sent' === $outcome['state'] ) {
			$order->update_meta_data( BatMove_Meta::ORDER_ID, $outcome['order_id'] );
			$order->update_meta_data( BatMove_Meta::STATE, 'sent' );
			$order->delete_meta_data( BatMove_Meta::LAST_ERROR );
			BatMove_Meta::store_tracking( $order, $result['body'] );
			$order->save();
			/* translators: %s: Bat Move tracking code. */
			$order->add_order_note( sprintf( __( 'Sent to Bat Move. Tracking code: %s', 'bat-move' ), $order->get_meta( BatMove_Meta::TRACKING_CODE ) ) );
			if ( $outcome['duplicate'] ) {
				$order->add_order_note( __( 'Bat Move already had this shipment. Edits made to the order since the first send were not sent.', 'bat-move' ) );
			}
			return;
		}
		if ( 'review' === $outcome['state'] || 'skipped' === $outcome['state'] ) {
			$reason = '' !== $outcome['reason'] ? $outcome['reason'] : __( 'no reason given', 'bat-move' );
			$order->update_meta_data( BatMove_Meta::STATE, $outcome['state'] );
			$order->delete_meta_data( BatMove_Meta::LAST_ERROR );
			$order->save_meta_data();
			if ( 'review' === $outcome['state'] ) {
				/* translators: %s: reason given by Bat Move. */
				$note = __( 'Bat Move: needs review in your Bat Move dashboard (%s)', 'bat-move' );
			} else {
				/* translators: %s: reason given by Bat Move. */
				$note = __( 'Bat Move: order skipped (%s)', 'bat-move' );
			}
			$order->add_order_note( sprintf( $note, $reason ) );
			return;
		}
		if ( 'disconnected' === $outcome['state'] ) {
			BatMove_Settings::mark_disconnected();
			self::fail( $order, __( 'the integration is disconnected in Bat Move', 'bat-move' ) );
			return;
		}

		$decision = BatMove_Logic::retry_decision( $result['status'], (int) $attempt );
		if ( $decision['retry'] ) {
			$order->update_meta_data( BatMove_Meta::STATE, 'queued' );
			$order->update_meta_data( BatMove_Meta::LAST_ERROR, $result['error'] );
			$order->save_meta_data();
			as_schedule_single_action( time() + $decision['delay'], 'batmove_push_order', array( (int) $order_id, (int) $attempt + 1 ), self::GROUP );
			return;
		}
		self::fail( $order, '' !== $result['error'] ? $result['error'] : 'invalid response' );
	}

	/**
	 * @param int $order_id Order id.
	 * @param int $attempt  Attempt number, starting at 1.
	 */
	public static function run_cancel( $order_id, $attempt = 1 ) {
		$order = wc_get_order( $order_id );
		$api   = BatMove_Settings::api();
		$id    = $order ? (string) $order->get_meta( BatMove_Meta::ORDER_ID ) : '';
		if ( '' === $id || ! $api ) {
			return;
		}
		$result = $api->request( 'POST', '/orders/' . rawurlencode( $id ) . '/cancel', array( 'reason' => 'Cancelled in WooCommerce' ) );
		if ( $result['ok'] ) {
			$order->add_order_note( __( 'Cancelled in Bat Move.', 'bat-move' ) );
			return;
		}
		$decision = BatMove_Logic::retry_decision( $result['status'], (int) $attempt );
		if ( $decision['retry'] ) {
			as_schedule_single_action( time() + $decision['delay'], 'batmove_cancel_order', array( (int) $order_id, (int) $attempt + 1 ), self::GROUP );
			return;
		}
		/* translators: %s: error reported by the API. */
		$order->add_order_note( sprintf( __( 'Bat Move could not cancel the shipment: %s', 'bat-move' ), $result['error'] ) );
	}

	/**
	 * @param array $actions Order actions.
	 * @return array
	 */
	public static function add_order_action( $actions ) {
		$actions['batmove_send'] = __( 'Send to Bat Move', 'bat-move' );
		return $actions;
	}

	/**
	 * @param WC_Order $order Order.
	 */
	public static function order_action( $order ) {
		if ( current_user_can( 'edit_shop_orders' ) && ! $order->get_meta( BatMove_Meta::ORDER_ID ) ) {
			self::queue( $order->get_id() );
			$order->add_order_note( __( 'Queued for Bat Move.', 'bat-move' ) );
		}
	}

	/**
	 * @param array $actions Bulk actions.
	 * @return array
	 */
	public static function add_bulk_action( $actions ) {
		$actions['batmove_send'] = __( 'Send to Bat Move', 'bat-move' );
		return $actions;
	}

	/**
	 * @param string $redirect Redirect URL.
	 * @param string $action   Bulk action.
	 * @param array  $ids      Selected ids.
	 * @return string
	 */
	public static function handle_bulk_action( $redirect, $action, $ids ) {
		if ( 'batmove_send' !== $action || ! current_user_can( 'edit_shop_orders' ) ) {
			return $redirect;
		}
		$queued = 0;
		foreach ( array_map( 'absint', (array) $ids ) as $id ) {
			$order = wc_get_order( $id );
			if ( $order && ! $order->get_meta( BatMove_Meta::ORDER_ID ) ) {
				self::queue( $id );
				++$queued;
			}
		}
		return add_query_arg( 'batmove_queued', $queued, $redirect );
	}

	public static function bulk_notice() {
		if ( ! isset( $_GET['batmove_queued'] ) || ! current_user_can( 'edit_shop_orders' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$count = absint( $_GET['batmove_queued'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		/* translators: %d: number of orders. */
		$text = sprintf( _n( '%d order queued for Bat Move.', '%d orders queued for Bat Move.', $count, 'bat-move' ), $count );
		printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html( $text ) );
	}

	/**
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function snapshot( $order ) {
		$shipping = $order->has_shipping_address();
		$pick     = static function ( $field ) use ( $order, $shipping ) {
			$getter = ( $shipping ? 'get_shipping_' : 'get_billing_' ) . $field;
			return (string) $order->$getter();
		};

		$state_code  = $pick( 'state' );
		$country     = $pick( 'country' );
		$states      = WC()->countries->get_states( $country );
		$state_label = is_array( $states ) && isset( $states[ $state_code ] ) ? $states[ $state_code ] : $state_code;

		$name = trim( $pick( 'first_name' ) . ' ' . $pick( 'last_name' ) );
		if ( '' === $name ) {
			$name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		}

		$items = array();
		$lines = array();
		foreach ( $order->get_items() as $item ) {
			$items[] = $item->get_quantity() . 'x ' . $item->get_name();
			$product = $item->get_product();
			if ( $product ) {
				$lines[] = array(
					'weight_kg' => wc_get_weight( (float) $product->get_weight(), 'kg' ),
					'quantity'  => $item->get_quantity(),
				);
			}
		}

		$method_id = '';
		$pickup    = false;
		foreach ( $order->get_shipping_methods() as $method ) {
			$method_id = '' !== $method_id ? $method_id : $method->get_method_id();
			$pickup    = $pickup || 0 === strpos( $method->get_method_id(), 'local_pickup' ) || 'pickup_location' === $method->get_method_id();
		}

		return array(
			'id'                 => $order->get_id(),
			'number'             => $order->get_order_number(),
			'payment_method'     => $order->get_payment_method(),
			'currency'           => $order->get_currency(),
			'total'              => $order->get_total(),
			'refunded'           => $order->get_total_refunded(),
			'name'               => $name,
			'phone'              => $order->get_billing_phone(),
			'alt_phone'          => method_exists( $order, 'get_shipping_phone' ) ? (string) $order->get_shipping_phone() : '',
			'street'             => trim( $pick( 'address_1' ) . ' ' . $pick( 'address_2' ) ),
			'city'               => $pick( 'city' ),
			'state_code'         => $state_code,
			'state_label'        => $state_label,
			'country'            => $country,
			'note'               => $order->get_customer_note(),
			'items'              => $items,
			'postcode'           => $pick( 'postcode' ),
			'weight_kg'          => BatMove_Logic::weight_kg( $lines ),
			'shipping_method_id' => $method_id,
			'pickup_in_store'    => $pickup,
			'status'             => $order->get_status(),
			'created'            => $order->get_date_created() ? $order->get_date_created()->date( 'c' ) : '',
		);
	}

	/**
	 * @param string[] $codes Error codes from BatMove_Logic::build_payload().
	 * @return string
	 */
	private static function explain( array $codes ) {
		$messages = array(
			'phone'    => __( 'the customer phone is not a valid Egyptian mobile number', 'bat-move' ),
			'street'   => __( 'the delivery address is missing or too short', 'bat-move' ),
			'currency' => __( 'cash on delivery is only supported in EGP', 'bat-move' ),
			'country'  => __( 'Bat Move delivers inside Egypt only', 'bat-move' ),
		);
		return implode( '; ', array_intersect_key( $messages, array_flip( $codes ) ) );
	}

	/**
	 * @param WC_Order $order  Order.
	 * @param string   $reason Why it failed.
	 */
	private static function fail( $order, $reason ) {
		$order->update_meta_data( BatMove_Meta::STATE, 'failed' );
		$order->update_meta_data( BatMove_Meta::LAST_ERROR, $reason );
		$order->save_meta_data();
		/* translators: %s: reason. */
		$order->add_order_note( sprintf( __( 'Bat Move shipment not created: %s. Fix the order and use "Send to Bat Move" to try again.', 'bat-move' ), $reason ) );
	}
}
