<?php
/**
 * Order screen box: shipment state and merchant-initiated returns or exchanges.
 *
 * @package BatMove
 */

defined( 'ABSPATH' ) || exit;

final class BatMove_Returns {

	const OPEN_STATUSES = array( 'requested', 'approved', 'picked_up', 'received_at_warehouse' );

	public static function register() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_box' ) );
		add_action( 'admin_post_batmove_return', array( __CLASS__, 'handle_request' ) );
	}

	public static function add_box() {
		add_meta_box( 'batmove', __( 'Bat Move', 'bat-move' ), array( __CLASS__, 'render' ), wc_get_page_screen_id( 'shop-order' ), 'side', 'default' );
	}

	/**
	 * @param WP_Post|WC_Order $screen_object Post or order being edited.
	 */
	public static function render( $screen_object ) {
		$order = $screen_object instanceof WC_Order ? $screen_object : wc_get_order( $screen_object->ID );
		if ( ! $order ) {
			return;
		}
		$state = (string) $order->get_meta( BatMove_Meta::STATE );
		$error = (string) $order->get_meta( BatMove_Meta::LAST_ERROR );

		if ( ! $order->get_meta( BatMove_Meta::ORDER_ID ) ) {
			echo '<p>' . esc_html( 'failed' === $state ? __( 'Not sent. The last attempt failed.', 'bat-move' ) : __( 'Not sent to Bat Move yet.', 'bat-move' ) ) . '</p>';
			if ( '' !== $error ) {
				echo '<p>' . esc_html( $error ) . '</p>';
			}
			return;
		}

		$status = (string) $order->get_meta( BatMove_Meta::PUBLIC_STATUS );
		$url    = (string) $order->get_meta( BatMove_Meta::TRACKING_URL );
		echo '<p><strong>' . esc_html( $order->get_meta( BatMove_Meta::TRACKING_CODE ) ) . '</strong><br>';
		echo esc_html( BatMove_Webhook::label( $status ) ) . '</p>';
		if ( '' !== $url ) {
			echo '<p><a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html__( 'Track shipment', 'bat-move' ) . '</a></p>';
		}

		if ( 'delivered' !== $status ) {
			return;
		}
		$return_status = (string) $order->get_meta( BatMove_Meta::RETURN_STATUS );
		if ( in_array( $return_status, self::OPEN_STATUSES, true ) ) {
			/* translators: %s: return request status. */
			echo '<p>' . esc_html( sprintf( __( 'Return request: %s', 'bat-move' ), str_replace( '_', ' ', $return_status ) ) ) . '</p>';
			return;
		}
		wp_nonce_field( 'batmove_return', 'batmove_return_nonce', false );
		?>
		<hr>
		<p>
			<label for="batmove_return_type"><strong><?php esc_html_e( 'Request a return', 'bat-move' ); ?></strong></label>
			<select name="batmove_return_type" id="batmove_return_type" class="widefat">
				<option value="return"><?php esc_html_e( 'Return', 'bat-move' ); ?></option>
				<option value="exchange"><?php esc_html_e( 'Exchange', 'bat-move' ); ?></option>
			</select>
		</p>
		<p>
			<label for="batmove_return_reason"><?php esc_html_e( 'Reason', 'bat-move' ); ?></label>
			<input type="text" name="batmove_return_reason" id="batmove_return_reason" class="widefat" maxlength="300">
		</p>
		<p>
			<button type="submit" class="button" formnovalidate formmethod="post" formaction="<?php echo esc_url( admin_url( 'admin-post.php?action=batmove_return&order_id=' . $order->get_id() ) ); ?>">
				<?php esc_html_e( 'Send request', 'bat-move' ); ?>
			</button>
		</p>
		<?php
	}

	public static function handle_request() {
		check_admin_referer( 'batmove_return', 'batmove_return_nonce' );
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'bat-move' ), '', array( 'response' => 403 ) );
		}

		$order = wc_get_order( absint( isset( $_GET['order_id'] ) ? $_GET['order_id'] : 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! $order ) {
			wp_die( esc_html__( 'Order not found.', 'bat-move' ), '', array( 'response' => 404 ) );
		}
		$type   = isset( $_POST['batmove_return_type'] ) && 'exchange' === $_POST['batmove_return_type'] ? 'exchange' : 'return';
		$reason = isset( $_POST['batmove_return_reason'] ) ? sanitize_text_field( wp_unslash( $_POST['batmove_return_reason'] ) ) : '';
		$api    = BatMove_Settings::api();
		$id     = (string) $order->get_meta( BatMove_Meta::ORDER_ID );

		if ( '' === $reason ) {
			$order->add_order_note( __( 'Return request not sent: a reason is required.', 'bat-move' ) );
		} elseif ( $api && '' !== $id ) {
			$result = $api->request(
				'POST',
				'/orders/' . rawurlencode( $id ) . '/returns',
				array(
					'type'   => $type,
					'reason' => $reason,
				)
			);
			if ( $result['ok'] && ! empty( $result['body']['id'] ) ) {
				$order->update_meta_data( BatMove_Meta::RETURN_ID, sanitize_text_field( (string) $result['body']['id'] ) );
				$order->update_meta_data( BatMove_Meta::RETURN_STATUS, isset( $result['body']['status'] ) ? sanitize_key( $result['body']['status'] ) : 'requested' );
				$order->save_meta_data();
				/* translators: %s: request type, return or exchange. */
				$order->add_order_note( sprintf( __( 'Bat Move %s requested.', 'bat-move' ), $type ) );
			} else {
				/* translators: %s: error reported by the API. */
				$order->add_order_note( sprintf( __( 'Bat Move rejected the return request: %s', 'bat-move' ), $result['error'] ) );
			}
		}

		wp_safe_redirect( $order->get_edit_order_url() );
		exit;
	}

	/**
	 * @param WC_Order $order Order.
	 * @param string   $type  Event type.
	 * @param array    $data  ReturnRequest payload.
	 */
	public static function apply_event( $order, $type, array $data ) {
		$updated = isset( $data['updatedAt'] ) ? (string) $data['updatedAt'] : '';
		if ( BatMove_Logic::is_stale( (string) $order->get_meta( BatMove_Meta::RETURN_AT ), $updated ) ) {
			return;
		}
		if ( ! empty( $data['id'] ) ) {
			$order->update_meta_data( BatMove_Meta::RETURN_ID, sanitize_text_field( (string) $data['id'] ) );
		}
		if ( ! empty( $data['status'] ) ) {
			$order->update_meta_data( BatMove_Meta::RETURN_STATUS, sanitize_key( $data['status'] ) );
		}
		if ( '' !== $updated ) {
			$order->update_meta_data( BatMove_Meta::RETURN_AT, sanitize_text_field( $updated ) );
		}
		$order->save_meta_data();

		$notes = array(
			'return.requested'             => __( 'Bat Move: return requested.', 'bat-move' ),
			'return.approved'              => __( 'Bat Move: return approved.', 'bat-move' ),
			'return.rejected'              => __( 'Bat Move: return rejected.', 'bat-move' ),
			'return.picked_up'             => __( 'Bat Move: return picked up from the customer.', 'bat-move' ),
			'return.received'              => __( 'Bat Move: return received at the warehouse.', 'bat-move' ),
			'return.completed'             => __( 'Bat Move: return completed. Refund the customer manually if needed.', 'bat-move' ),
			'return.cancelled'             => __( 'Bat Move: return cancelled.', 'bat-move' ),
			'exchange.replacement_created' => __( 'Bat Move: replacement shipment created.', 'bat-move' ),
		);
		if ( ! isset( $notes[ $type ] ) ) {
			return;
		}
		$note = $notes[ $type ];
		if ( 'return.rejected' === $type && ! empty( $data['rejectionReason'] ) && is_string( $data['rejectionReason'] ) ) {
			$note .= ' ' . sanitize_text_field( $data['rejectionReason'] );
		}
		$order->add_order_note( $note );
	}
}
