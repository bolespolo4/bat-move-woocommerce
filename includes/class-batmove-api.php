<?php
/**
 * Bat Move HTTP client.
 *
 * @package BatMove
 */

defined( 'ABSPATH' ) || exit;

final class BatMove_Api {

	/**
	 * @var string
	 */
	private $base;

	/**
	 * @var string
	 */
	private $key;

	/**
	 * @param string $base API base URL.
	 * @param string $key  API key.
	 */
	public function __construct( $base, $key ) {
		$this->base = untrailingslashit( $base );
		$this->key  = $key;
	}

	/**
	 * @param string     $method  HTTP method.
	 * @param string     $path    Path under the base URL.
	 * @param array|null $body    JSON body.
	 * @param array      $headers Extra headers.
	 * @param int        $timeout Seconds.
	 * @return array{ok: bool, status: int|null, body: array|null, error: string}
	 */
	public function request( $method, $path, $body = null, array $headers = array(), $timeout = 15 ) {
		$args = array(
			'method'      => $method,
			'timeout'     => $timeout,
			'redirection' => 0,
			'headers'     => array_merge(
				array(
					'Authorization' => 'Bearer ' . $this->key,
					'Accept'        => 'application/json',
					'User-Agent'    => 'BatMoveWooCommerce/' . BATMOVE_VERSION,
				),
				$headers
			),
		);
		if ( null !== $body ) {
			$args['body']                    = wp_json_encode( $body );
			$args['headers']['Content-Type'] = 'application/json';
		}

		$response = wp_remote_request( $this->base . $path, $args );
		if ( is_wp_error( $response ) ) {
			return array(
				'ok'     => false,
				'status' => null,
				'body'   => null,
				'error'  => BatMove_Logic::describe_error( null, null ),
			);
		}

		$status  = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
		$decoded = is_array( $decoded ) ? $decoded : null;
		$ok      = $status >= 200 && $status < 300;

		return array(
			'ok'     => $ok,
			'status' => $status,
			'body'   => $decoded,
			'error'  => $ok ? '' : BatMove_Logic::describe_error( $status, $decoded ),
		);
	}
}
