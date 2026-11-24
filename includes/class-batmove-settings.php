<?php
/**
 * Options access and the admin-post actions behind the settings buttons.
 *
 * @package BatMove
 */

defined( 'ABSPATH' ) || exit;

final class BatMove_Settings {

	const DEFAULT_URL = 'https://batmove-backend.savvytonic.com/api/v1';

	const WEBHOOK_EVENTS = array(
		'order.status_changed',
		'order.delivered',
		'order.cancelled',
		'order.attempt_failed',
		'order.returned',
		'return.requested',
		'return.approved',
		'return.rejected',
		'return.picked_up',
		'return.received',
		'return.completed',
		'return.cancelled',
		'exchange.replacement_created',
	);

	public static function register() {
		add_action( 'admin_post_batmove_test', array( __CLASS__, 'handle_test' ) );
		add_action( 'admin_post_batmove_connect', array( __CLASS__, 'handle_connect' ) );
		add_action( 'admin_notices', array( __CLASS__, 'show_notice' ) );
	}

	/**
	 * @param string $name    Option name without the plugin prefix.
	 * @param mixed  $fallback Fallback.
	 * @return mixed
	 */
	public static function get( $name, $fallback = '' ) {
		return get_option( 'batmove_' . $name, $fallback );
	}

	/**
	 * @param string $name  Option name without the plugin prefix.
	 * @param mixed  $value Value.
	 */
	public static function set( $name, $value ) {
		update_option( 'batmove_' . $name, $value, false );
	}

	/**
	 * @return string
	 */
	public static function site_prefix() {
		$prefix = (string) self::get( 'site_prefix' );
		if ( '' === $prefix ) {
			$prefix = 'wc-' . strtolower( wp_generate_password( 8, false ) );
			self::set( 'site_prefix', $prefix );
		}
		return $prefix;
	}

	/**
	 * @return BatMove_Api|null Null while no API key is saved.
	 */
	public static function api() {
		$key = (string) self::get( 'api_key' );
		if ( '' === $key ) {
			return null;
		}
		$base = (string) self::get( 'api_base_url', self::DEFAULT_URL );
		$base = '' !== $base ? $base : self::DEFAULT_URL;
		return BatMove_Logic::is_allowed_base_url( $base, defined( 'WP_DEBUG' ) && WP_DEBUG ) ? new BatMove_Api( $base, $key ) : null;
	}

	/**
	 * @return array Config for BatMove_Logic::build_payload().
	 */
	public static function payload_config() {
		return array(
			'prefix' => self::site_prefix(),
			'pickup' => array(
				'street'      => (string) self::get( 'pickup_street' ),
				'city'        => (string) self::get( 'pickup_city' ),
				'governorate' => (string) self::get( 'pickup_governorate' ),
				'phone'       => (string) self::get( 'pickup_phone' ),
			),
		);
	}

	public static function settings_url() {
		return admin_url( 'admin.php?page=wc-settings&tab=batmove' );
	}

	public static function handle_test() {
		self::guard();
		$api = self::api();
		if ( ! $api ) {
			self::finish( 'error', __( 'Save an API key first.', 'bat-move' ) );
		}
		$result = $api->request( 'GET', '/integration/me' );
		if ( ! $result['ok'] ) {
			/* translators: %s: error reported by the API. */
			self::finish( 'error', sprintf( __( 'Connection failed: %s', 'bat-move' ), $result['error'] ) );
		}
		$name = isset( $result['body']['merchantName'] ) ? (string) $result['body']['merchantName'] : '';
		$env  = isset( $result['body']['environment'] ) ? (string) $result['body']['environment'] : '';
		/* translators: 1: merchant name, 2: environment such as live or test. */
		self::finish( 'success', sprintf( __( 'Connected as %1$s (%2$s).', 'bat-move' ), $name, $env ) );
	}

	public static function handle_connect() {
		self::guard();
		$api = self::api();
		if ( ! $api ) {
			self::finish( 'error', __( 'Save an API key first.', 'bat-move' ) );
		}
		$me = $api->request( 'GET', '/integration/me' );
		if ( ! $me['ok'] || empty( $me['body']['merchantId'] ) ) {
			/* translators: %s: error reported by the API. */
			self::finish( 'error', sprintf( __( 'Connection failed: %s', 'bat-move' ), $me['error'] ) );
		}
		$merchant = rawurlencode( (string) $me['body']['merchantId'] );

		$created = $api->request(
			'POST',
			'/clients/' . $merchant . '/webhooks',
			array(
				'url'    => rest_url( 'batmove/v1/webhook' ),
				'events' => self::WEBHOOK_EVENTS,
			)
		);
		if ( ! $created['ok'] || empty( $created['body']['secret'] ) || empty( $created['body']['id'] ) ) {
			/* translators: %s: error reported by the API. */
			self::finish( 'error', sprintf( __( 'Could not register the webhook: %s', 'bat-move' ), $created['error'] ) );
		}
		$previous = (string) self::get( 'webhook_id' );
		self::set( 'webhook_secret', (string) $created['body']['secret'] );
		self::set( 'webhook_id', (string) $created['body']['id'] );
		if ( '' !== $previous && $previous !== (string) $created['body']['id'] ) {
			$api->request( 'DELETE', '/clients/' . $merchant . '/webhooks/' . rawurlencode( $previous ) );
		}
		self::finish( 'success', __( 'Webhook connected. Status updates will arrive instantly.', 'bat-move' ) );
	}

	public static function show_notice() {
		$key    = 'batmove_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! $notice ) {
			return;
		}
		delete_transient( $key );
		printf(
			'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
			esc_attr( $notice['type'] ),
			esc_html( $notice['text'] )
		);
	}

	private static function guard() {
		check_admin_referer( 'batmove_admin', 'batmove_nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'bat-move' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * @param string $type success|error.
	 * @param string $text Message.
	 */
	private static function finish( $type, $text ) {
		set_transient(
			'batmove_notice_' . get_current_user_id(),
			array(
				'type' => $type,
				'text' => $text,
			),
			60
		);
		wp_safe_redirect( self::settings_url() );
		exit;
	}
}
