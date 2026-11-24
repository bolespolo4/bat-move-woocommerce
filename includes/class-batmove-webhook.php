<?php
/**
 * Status write-back: signed webhook receiver and the polling fallback.
 *
 * @package BatMove
 */

defined( 'ABSPATH' ) || exit;

final class BatMove_Webhook {

	const POLL_SECONDS = 600;

	public static function register() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_route' ) );
		add_action( 'init', array( __CLASS__, 'schedule_poll' ) );
		add_action( 'batmove_poll', array( __CLASS__, 'poll' ) );
	}

	public static function register_route() {
		register_rest_route(
			'batmove/v1',
			'/webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'receive' ),
				'permission_callback' => '__return_true', // Authenticated by the BM-Signature check in receive().
			)
		);
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function receive( $request ) {
		$body   = $request->get_body();
		$secret = (string) BatMove_Settings::get( 'webhook_secret' );
		if ( '' === $secret ) {
			return new WP_Error( 'batmove_not_connected', 'Webhook not connected.', array( 'status' => 503 ) );
		}
		$valid = BatMove_Logic::verify_signature(
			$secret,
			(string) $request->get_header( 'bm_signature' ),
			(string) $request->get_header( 'bm_timestamp' ),
			$body,
			time()
		);
		if ( ! $valid ) {
			return new WP_Error( 'batmove_bad_signature', 'Invalid signature.', array( 'status' => 401 ) );
		}

		$event = json_decode( $body, true );
		if ( ! is_array( $event ) || empty( $event['id'] ) || empty( $event['type'] ) || ! isset( $event['data'] ) || ! is_array( $event['data'] ) ) {
			return new WP_Error( 'batmove_bad_event', 'Malformed event.', array( 'status' => 400 ) );
		}

		$seen = 'batmove_evt_' . md5( (string) $event['id'] );
		if ( false === get_transient( $seen ) ) {
			self::dispatch( (string) $event['type'], $event['data'] );
			set_transient( $seen, 1, 7 * DAY_IN_SECONDS );
		}
		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/**
	 * @param string $type Event type.
	 * @param array  $data Event data.
	 */
	private static function dispatch( $type, array $data ) {
		if ( 0 === strpos( $type, 'order.' ) ) {
			self::apply_order( $data );
			return;
		}
		$order = self::find_by_bat_move_id( isset( $data['orderId'] ) ? (string) $data['orderId'] : '' );
		if ( $order ) {
			BatMove_Returns::apply_event( $order, $type, $data );
		}
	}

	/**
	 * @param array $data Order event data or an order from the API.
	 */
	public static function apply_order( array $data ) {
		$reference = isset( $data['externalReference'] ) ? (string) $data['externalReference'] : '';
		$order_id  = BatMove_Logic::order_id_from_reference( $reference, BatMove_Settings::site_prefix() );
		$order     = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order ) {
			return;
		}

		$updated = isset( $data['updatedAt'] ) ? (string) $data['updatedAt'] : '';
		if ( BatMove_Logic::is_stale( (string) $order->get_meta( BatMove_Meta::UPDATED_AT ), $updated ) ) {
			return;
		}

		$previous = (string) $order->get_meta( BatMove_Meta::PUBLIC_STATUS );
		if ( ! $order->get_meta( BatMove_Meta::ORDER_ID ) && ! empty( $data['orderId'] ) ) {
			$order->update_meta_data( BatMove_Meta::ORDER_ID, sanitize_text_field( (string) $data['orderId'] ) );
		}
		$order->update_meta_data( BatMove_Meta::STATE, 'sent' );
		BatMove_Meta::store_tracking( $order, $data );
		$order->save();

		$status = isset( $data['publicStatus'] ) ? sanitize_key( $data['publicStatus'] ) : '';
		if ( '' === $status || $status === $previous ) {
			return;
		}
		/* translators: %s: Bat Move shipment status. */
		$note = sprintf( __( 'Bat Move status: %s', 'bat-move' ), self::label( $status ) );

		if ( 'delivered' === $status && 'yes' === BatMove_Settings::get( 'complete_on_delivered', 'yes' ) && $order->has_status( array( 'processing', 'on-hold' ) ) ) {
			$order->update_status( 'completed', $note . '.' );
			return;
		}
		if ( 'cancelled' === $status ) {
			$note .= '. ' . __( 'The WooCommerce order was left unchanged.', 'bat-move' );
		}
		$order->add_order_note( $note );
	}

	public static function schedule_poll() {
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! BatMove_Settings::api() ) {
			return;
		}
		if ( ! as_has_scheduled_action( 'batmove_poll', array(), BatMove_Push::GROUP ) ) {
			as_schedule_recurring_action( time() + 60, self::POLL_SECONDS, 'batmove_poll', array(), BatMove_Push::GROUP );
		}
	}

	public static function poll() {
		$api = BatMove_Settings::api();
		if ( ! $api ) {
			return;
		}
		$since = (string) BatMove_Settings::get( 'poll_cursor' );
		if ( '' === $since ) {
			$since = gmdate( 'c', time() - DAY_IN_SECONDS );
		}

		for ( $page = 1; $page <= 10; $page++ ) {
			$result = $api->request(
				'GET',
				'/orders?' . http_build_query(
					array(
						'updatedSince' => $since,
						'pageSize'     => 100,
						'page'         => $page,
					)
				)
			);
			if ( ! $result['ok'] || ! isset( $result['body']['items'] ) ) {
				return;
			}
			foreach ( $result['body']['items'] as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$item['orderId'] = isset( $item['id'] ) ? $item['id'] : '';
				self::apply_order( $item );
				if ( ! empty( $item['updatedAt'] ) && strcmp( (string) $item['updatedAt'], (string) BatMove_Settings::get( 'poll_cursor' ) ) > 0 ) {
					BatMove_Settings::set( 'poll_cursor', (string) $item['updatedAt'] );
				}
			}
			if ( empty( $result['body']['page']['hasNext'] ) ) {
				return;
			}
		}
	}

	/**
	 * @param string $bat_move_id Bat Move order id.
	 * @return WC_Order|null
	 */
	public static function find_by_bat_move_id( $bat_move_id ) {
		if ( '' === $bat_move_id ) {
			return null;
		}
		$found = wc_get_orders(
			array(
				'limit'      => 1,
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'   => BatMove_Meta::ORDER_ID,
						'value' => $bat_move_id,
					),
				),
			)
		);
		return $found ? $found[0] : null;
	}

	/**
	 * @param string $status publicStatus value.
	 * @return string
	 */
	public static function label( $status ) {
		$labels = array(
			'processing'              => __( 'Processing', 'bat-move' ),
			'out_for_delivery'        => __( 'Out for delivery', 'bat-move' ),
			'delivered'               => __( 'Delivered', 'bat-move' ),
			'delivery_attempt_failed' => __( 'Delivery attempt failed', 'bat-move' ),
			'cancelled'               => __( 'Cancelled', 'bat-move' ),
			'returned'                => __( 'Returned', 'bat-move' ),
		);
		return isset( $labels[ $status ] ) ? $labels[ $status ] : $status;
	}
}
