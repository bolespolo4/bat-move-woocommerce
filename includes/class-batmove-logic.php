<?php
/**
 * Pure helpers: no WordPress calls, so they can be unit tested on their own.
 *
 * @package BatMove
 */

defined( 'ABSPATH' ) || exit;

final class BatMove_Logic {

	const MAX_ATTEMPTS        = 5;
	const SIGNATURE_TOLERANCE = 300;

	/**
	 * Egyptian mobiles become +201XXXXXXXXX; other countries must already be international.
	 *
	 * @param mixed $raw Phone as typed at checkout.
	 * @return string|null E.164 number or null when it cannot be used.
	 */
	public static function normalize_phone( $raw ) {
		$text   = strtr(
			(string) $raw,
			array(
				'٠' => '0',
				'١' => '1',
				'٢' => '2',
				'٣' => '3',
				'٤' => '4',
				'٥' => '5',
				'٦' => '6',
				'٧' => '7',
				'٨' => '8',
				'٩' => '9',
				'۰' => '0',
				'۱' => '1',
				'۲' => '2',
				'۳' => '3',
				'۴' => '4',
				'۵' => '5',
				'۶' => '6',
				'۷' => '7',
				'۸' => '8',
				'۹' => '9',
			)
		);
		$intl   = (bool) preg_match( '/^\s*(\+|00)/', $text );
		$digits = preg_replace( '/\D+/', '', $text );

		if ( preg_match( '/^(?:0020|20|0)?(1[0125]\d{8})$/', $digits, $match ) ) {
			return '+20' . $match[1];
		}
		if ( $intl ) {
			$digits = preg_replace( '/^00/', '', $digits );
			if ( preg_match( '/^(?!20)[1-9]\d{7,14}$/', $digits ) ) {
				return '+' . $digits;
			}
		}
		return null;
	}

	/**
	 * @param string $prefix   Site-unique prefix.
	 * @param int    $order_id WooCommerce order id.
	 * @return string
	 */
	public static function reference( $prefix, $order_id ) {
		return $prefix . '-' . (int) $order_id;
	}

	/**
	 * @param string $reference externalReference as stored by Bat Move.
	 * @param string $prefix    Site-unique prefix.
	 * @return int WooCommerce order id, 0 when the reference belongs to another site.
	 */
	public static function order_id_from_reference( $reference, $prefix ) {
		$head = $prefix . '-';
		if ( '' === $prefix || 0 !== strpos( (string) $reference, $head ) ) {
			return 0;
		}
		$tail = substr( $reference, strlen( $head ) );
		return ctype_digit( $tail ) ? (int) $tail : 0;
	}

	/**
	 * @param array $order Order snapshot (see BatMove_Push::snapshot()).
	 * @param array $cfg   prefix and pickup (street, city, governorate, phone).
	 * @return array {payload: array} or {errors: string[]}
	 */
	public static function build_payload( array $order, array $cfg ) {
		$errors = array();

		if ( '' !== $order['country'] && 'EG' !== strtoupper( $order['country'] ) ) {
			$errors[] = 'country';
		}
		$phone = self::normalize_phone( $order['phone'] );
		if ( null === $phone ) {
			$errors[] = 'phone';
		}
		$street = trim( $order['street'] );
		if ( strlen( $street ) < 5 ) {
			$errors[] = 'street';
		}
		$is_cod = 'cod' === $order['payment_method'];
		if ( $is_cod && 'EGP' !== strtoupper( $order['currency'] ) ) {
			$errors[] = 'currency';
		}
		if ( $errors ) {
			return array( 'errors' => $errors );
		}

		$drop = array(
			'street'      => $street,
			'city'        => $order['city'],
			'governorate' => '' !== $order['state_code'] ? $order['state_code'] : $order['state_label'],
		);

		$pickup = array();
		foreach ( array( 'street', 'city', 'governorate' ) as $field ) {
			if ( ! empty( $cfg['pickup'][ $field ] ) ) {
				$pickup[ $field ] = $cfg['pickup'][ $field ];
			}
		}

		$payload = array(
			'source'              => 'woocommerce',
			'externalReference'   => self::reference( $cfg['prefix'], $order['id'] ),
			'platformOrderId'     => (string) $order['id'],
			'platformOrderNumber' => (string) $order['number'],
			'recipientName'       => $order['name'],
			'recipientPhoneE164'  => $phone,
			'pickupAddress'       => $pickup,
			'dropAddress'         => $drop,
			'cashOnDeliveryEgp'   => $is_cod ? self::cod_amount( $order['total'], $order['refunded'] ) : 0,
		);

		$alt = self::normalize_phone( $order['alt_phone'] );
		if ( null !== $alt && $alt !== $phone ) {
			$payload['recipientAltPhoneE164'] = $alt;
		}
		$supplier = self::normalize_phone( isset( $cfg['pickup']['phone'] ) ? $cfg['pickup']['phone'] : '' );
		if ( null !== $supplier ) {
			$payload['supplierPhoneE164'] = $supplier;
		}
		if ( '' !== trim( $order['note'] ) ) {
			$payload['customerNote'] = self::truncate( trim( $order['note'] ), 500 );
		}
		if ( $order['items'] ) {
			$payload['itemsSummary'] = self::truncate( implode( ', ', $order['items'] ), 500 );
		}

		return array( 'payload' => $payload );
	}

	/**
	 * @param int|null $status  HTTP status, null for a transport failure.
	 * @param int      $attempt Attempt that just failed, starting at 1.
	 * @return array{retry: bool, delay: int}
	 */
	public static function retry_decision( $status, $attempt ) {
		$transient = null === $status || 429 === $status || $status >= 500;
		if ( ! $transient || $attempt >= self::MAX_ATTEMPTS ) {
			return array(
				'retry' => false,
				'delay' => 0,
			);
		}
		return array(
			'retry' => true,
			'delay' => min( 3600, 60 * ( 2 ** ( $attempt - 1 ) ) ),
		);
	}

	/**
	 * @param string $secret    Webhook secret.
	 * @param string $header    BM-Signature header, one or more comma separated v1=... values.
	 * @param string $timestamp BM-Timestamp header, unix seconds.
	 * @param string $body      Raw request body.
	 * @param int    $now       Current unix time.
	 * @return bool
	 */
	public static function verify_signature( $secret, $header, $timestamp, $body, $now ) {
		if ( '' === $secret || '' === $header || ! ctype_digit( (string) $timestamp ) ) {
			return false;
		}
		if ( abs( $now - (int) $timestamp ) > self::SIGNATURE_TOLERANCE ) {
			return false;
		}
		$expected = 'v1=' . hash_hmac( 'sha256', $timestamp . '.' . $body, $secret );
		foreach ( explode( ',', $header ) as $candidate ) {
			if ( hash_equals( $expected, trim( $candidate ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * An event is stale when it is older than what was already applied.
	 *
	 * @param string $applied  updatedAt last applied, may be empty.
	 * @param string $incoming updatedAt carried by the event.
	 * @return bool
	 */
	public static function is_stale( $applied, $incoming ) {
		if ( '' === $applied || '' === $incoming ) {
			return false;
		}
		try {
			return new DateTimeImmutable( $incoming ) < new DateTimeImmutable( $applied );
		} catch ( Exception $e ) {
			return false;
		}
	}

	/**
	 * @param mixed $total    Order total.
	 * @param mixed $refunded Total refunded so far.
	 * @return float Amount to collect, never negative.
	 */
	public static function cod_amount( $total, $refunded ) {
		return max( 0, round( (float) $total - (float) $refunded, 2 ) );
	}

	/**
	 * @param array|null $body Decoded JSON error body.
	 * @return string API error code, empty when absent.
	 */
	public static function error_code( $body ) {
		$error = is_array( $body ) && isset( $body['error'] ) && is_array( $body['error'] ) ? $body['error'] : $body;
		return is_array( $error ) && ! empty( $error['code'] ) && is_string( $error['code'] ) ? $error['code'] : '';
	}

	/**
	 * A reused key with an edited order is answered 409; repeating without the key returns the existing order.
	 *
	 * @param int|null   $status HTTP status.
	 * @param array|null $body   Decoded JSON error body.
	 * @return bool
	 */
	public static function should_retry_without_key( $status, $body ) {
		return 409 === $status && 'IDEMPOTENCY_KEY_REUSED' === self::error_code( $body );
	}

	/**
	 * Only https, except plain http to a local host while debugging.
	 *
	 * @param string $url   API base URL.
	 * @param bool   $debug Whether WP_DEBUG is on.
	 * @return bool
	 */
	public static function is_allowed_base_url( $url, $debug ) {
		$parts = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- keeps this class free of WordPress calls.
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}
		if ( 'https' === strtolower( $parts['scheme'] ) ) {
			return true;
		}
		return $debug && 'http' === strtolower( $parts['scheme'] ) && in_array( strtolower( $parts['host'] ), array( 'localhost', '127.0.0.1' ), true );
	}

	/**
	 * @param int|null   $status HTTP status.
	 * @param array|null $body   Decoded JSON error body.
	 * @return string
	 */
	public static function describe_error( $status, $body ) {
		$error = is_array( $body ) && isset( $body['error'] ) && is_array( $body['error'] ) ? $body['error'] : $body;
		$parts = array();
		if ( is_array( $error ) ) {
			if ( ! empty( $error['code'] ) && is_string( $error['code'] ) ) {
				$parts[] = $error['code'];
			}
			if ( ! empty( $error['message'] ) && is_string( $error['message'] ) ) {
				$parts[] = $error['message'];
			}
			if ( ! empty( $error['details'] ) && is_array( $error['details'] ) ) {
				foreach ( $error['details'] as $detail ) {
					if ( is_array( $detail ) && isset( $detail['field'], $detail['issue'] ) ) {
						$parts[] = $detail['field'] . ': ' . $detail['issue'];
					}
				}
			}
		}
		if ( ! $parts ) {
			$parts[] = null === $status ? 'network error' : 'HTTP ' . $status;
		}
		return self::truncate( implode( ' | ', $parts ), 300 );
	}

	/**
	 * @param string $text  Text.
	 * @param int    $limit Maximum characters.
	 * @return string
	 */
	public static function truncate( $text, $limit ) {
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $text, 0, $limit );
		}
		return substr( $text, 0, $limit );
	}
}
