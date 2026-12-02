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
	 * @param array $cfg   prefix and store_url.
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
		if ( ! $order['pickup_in_store'] && strlen( $street ) < 5 ) {
			$errors[] = 'street';
		}
		$is_cod = 'cod' === $order['payment_method'];
		if ( $is_cod && 'EGP' !== strtoupper( $order['currency'] ) ) {
			$errors[] = 'currency';
		}
		if ( $errors ) {
			return array( 'errors' => $errors );
		}

		$recipient = array(
			'name'  => $order['name'],
			'phone' => $phone,
		);
		$alt       = self::normalize_phone( $order['alt_phone'] );
		if ( null !== $alt && $alt !== $phone ) {
			$recipient['altPhone'] = $alt;
		}

		$destination = array(
			'street'      => $street,
			'governorate' => '' !== $order['state_code'] ? $order['state_code'] : $order['state_label'],
			'city'        => $order['city'],
		);
		if ( '' !== $order['postcode'] ) {
			$destination['postcode'] = $order['postcode'];
		}

		$payload = array(
			'platform'            => 'woocommerce',
			'storeUrl'            => $cfg['store_url'],
			'platformOrderId'     => (string) $order['id'],
			'platformOrderNumber' => (string) $order['number'],
			'externalReference'   => self::reference( $cfg['prefix'], $order['id'] ),
			'paymentType'         => $is_cod ? 'cod' : 'prepaid',
			'shippingMethodId'    => $order['shipping_method_id'],
			'pickupInStore'       => (bool) $order['pickup_in_store'],
			'total'               => round( (float) $order['total'], 2 ),
			'currency'            => strtoupper( $order['currency'] ),
			'recipient'           => $recipient,
			'destination'         => $destination,
			'weightKg'            => $order['weight_kg'],
			'raw'                 => array(
				'id'             => (int) $order['id'],
				'number'         => (string) $order['number'],
				'status'         => $order['status'],
				'payment_method' => $order['payment_method'],
				'currency'       => strtoupper( $order['currency'] ),
				'total'          => (string) $order['total'],
				'created'        => $order['created'],
			),
		);
		if ( $is_cod ) {
			$payload['codAmountEgp'] = self::cod_amount( $order['total'], $order['refunded'] );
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
	 * @param array $lines   Each with weight_kg (one unit) and quantity.
	 * @param float $fallback Used when no line has a weight.
	 * @return float
	 */
	public static function weight_kg( array $lines, $fallback = 2.0 ) {
		$sum = 0.0;
		foreach ( $lines as $line ) {
			$sum += max( 0, (float) $line['weight_kg'] ) * max( 1, (int) $line['quantity'] );
		}
		return $sum > 0 ? round( $sum, 3 ) : (float) $fallback;
	}

	/**
	 * The intake endpoint always answers 200, so the outcome field decides.
	 *
	 * @param int|null   $status HTTP status, null for a transport failure.
	 * @param array|null $body   Decoded JSON body.
	 * @return array state: sent|review|skipped|disconnected|error, plus order_id, duplicate or reason.
	 */
	public static function intake_outcome( $status, $body ) {
		if ( 409 === $status && 'INTEGRATION_DISCONNECTED' === self::error_code( $body ) ) {
			return array( 'state' => 'disconnected' );
		}
		if ( 200 !== $status || ! is_array( $body ) || empty( $body['outcome'] ) ) {
			return array( 'state' => 'error' );
		}
		$reason = isset( $body['reason'] ) && is_string( $body['reason'] ) ? self::truncate( trim( $body['reason'] ), 200 ) : '';
		switch ( $body['outcome'] ) {
			case 'imported':
			case 'duplicate':
				if ( empty( $body['orderId'] ) || ! is_scalar( $body['orderId'] ) ) {
					return array( 'state' => 'error' );
				}
				return array(
					'state'     => 'sent',
					'duplicate' => 'duplicate' === $body['outcome'],
					'order_id'  => (string) $body['orderId'],
				);
			case 'review':
			case 'skipped':
				return array(
					'state'  => $body['outcome'],
					'reason' => $reason,
				);
		}
		return array( 'state' => 'error' );
	}

	/**
	 * @param string $governorate State code or name.
	 * @param string $city        City.
	 * @param float  $weight_kg   Parcel weight.
	 * @return string Transient key; weights share a key per half kilo.
	 */
	public static function rates_cache_key( $governorate, $city, $weight_kg ) {
		$bucket = ceil( max( 0, (float) $weight_kg ) * 2 ) / 2;
		return 'batmove_rate_' . md5( strtolower( trim( $governorate ) ) . '|' . strtolower( trim( $city ) ) . '|' . $bucket );
	}

	/**
	 * @param int|null   $status HTTP status, null for a transport failure.
	 * @param array|null $body   Decoded JSON body.
	 * @return array|null null on any error, otherwise available plus fee and eta when available.
	 */
	public static function map_rate( $status, $body ) {
		if ( 200 !== $status || ! is_array( $body ) || ! array_key_exists( 'available', $body ) ) {
			return null;
		}
		if ( true !== $body['available'] ) {
			return array( 'available' => false );
		}
		if ( ! isset( $body['deliveryFeeEgp'] ) || ! is_numeric( $body['deliveryFeeEgp'] ) || $body['deliveryFeeEgp'] < 0 ) {
			return null;
		}
		return array(
			'available' => true,
			'fee'       => round( (float) $body['deliveryFeeEgp'], 2 ),
			'eta'       => isset( $body['etaText'] ) && is_string( $body['etaText'] ) ? self::truncate( trim( $body['etaText'] ), 60 ) : '',
		);
	}

	/**
	 * @param float $fee  Fee from Bat Move.
	 * @param array $opts handling_type (fixed|percent), handling_value, free_threshold (0 = off), cart_total.
	 * @return float
	 */
	public static function final_fee( $fee, array $opts ) {
		if ( $opts['free_threshold'] > 0 && $opts['cart_total'] >= $opts['free_threshold'] ) {
			return 0.0;
		}
		$handling = 'percent' === $opts['handling_type'] ? $fee * $opts['handling_value'] / 100 : $opts['handling_value'];
		return round( $fee + max( 0, $handling ), 2 );
	}

	/**
	 * @param string $title Method title.
	 * @param string $eta   etaText from the API, may be empty.
	 * @return string
	 */
	public static function rate_label( $title, $eta ) {
		return '' !== $eta ? $title . ' (' . $eta . ')' : $title;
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
