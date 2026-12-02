<?php
use PHPUnit\Framework\TestCase;

final class LogicTest extends TestCase {

	/**
	 * @dataProvider phones
	 */
	public function test_phone_normalisation( $raw, $expected ) {
		$this->assertSame( $expected, BatMove_Logic::normalize_phone( $raw ) );
	}

	public function phones() {
		return array(
			'national'        => array( '01012345678', '+201012345678' ),
			'spaces dashes'   => array( '010 1234-5678', '+201012345678' ),
			'plus 20'         => array( '+20 101 234 5678', '+201012345678' ),
			'00 prefix'       => array( '00201112345678', '+201112345678' ),
			'no leading zero' => array( '1212345678', '+201212345678' ),
			'country no plus' => array( '201512345678', '+201512345678' ),
			'arabic digits'   => array( '٠١٠١٢٣٤٥٦٧٨', '+201012345678' ),
			'international'   => array( '+44 7700 900123', '+447700900123' ),
			'00 intl'         => array( '0044 7700 900123', '+447700900123' ),
			'landline'        => array( '0233456789', null ),
			'bad operator'    => array( '01312345678', null ),
			'too short'       => array( '0101234', null ),
			'empty'           => array( '', null ),
			'plus egypt bad'  => array( '+2023345678', null ),
		);
	}

	private function order( array $override = array() ) {
		return array_merge(
			array(
				'id'             => 77,
				'number'         => '77',
				'payment_method' => 'cod',
				'currency'       => 'EGP',
				'total'          => '349.50',
				'refunded'       => 0,
				'name'           => 'Mona Adel',
				'phone'          => '01012345678',
				'alt_phone'      => '',
				'street'         => '12 Nile St, Apt 4',
				'city'           => 'Giza',
				'state_code'     => 'EGGZ',
				'state_label'    => 'Giza',
				'country'        => 'EG',
				'note'           => '',
				'items'          => array( '2x Mug', '1x Plate' ),
				'postcode'       => '12511',
				'weight_kg'      => 1.5,
				'shipping_method_id' => 'flat_rate',
				'pickup_in_store'    => false,
				'status'         => 'processing',
				'created'        => '2026-12-01T10:00:00+02:00',
			),
			$override
		);
	}

	private function cfg( array $override = array() ) {
		return array_merge(
			array(
				'prefix'    => 'wc-ab12cd34',
				'store_url' => 'https://shop.example.com',
			),
			$override
		);
	}

	public function test_payload_for_cod_order() {
		$built = BatMove_Logic::build_payload( $this->order(), $this->cfg() );
		$p     = $built['payload'];

		$this->assertSame( 'woocommerce', $p['platform'] );
		$this->assertSame( 'https://shop.example.com', $p['storeUrl'] );
		$this->assertSame( 'wc-ab12cd34-77', $p['externalReference'] );
		$this->assertSame( '77', $p['platformOrderId'] );
		$this->assertSame( 'cod', $p['paymentType'] );
		$this->assertSame( 349.5, $p['total'] );
		$this->assertSame( 349.5, $p['codAmountEgp'] );
		$this->assertSame( 1.5, $p['weightKg'] );
		$this->assertSame( 'flat_rate', $p['shippingMethodId'] );
		$this->assertFalse( $p['pickupInStore'] );
		$this->assertSame( '+201012345678', $p['recipient']['phone'] );
		$this->assertSame( '2x Mug, 1x Plate', $p['itemsSummary'] );
		$this->assertSame( 'EGGZ', $p['destination']['governorate'] );
		$this->assertSame( 'Giza', $p['destination']['city'] );
		$this->assertSame( '12511', $p['destination']['postcode'] );
		$this->assertArrayNotHasKey( 'customerNote', $p );
		$this->assertArrayNotHasKey( 'pickupAddress', $p );
	}

	public function test_raw_is_a_fixed_subset_without_payment_details() {
		$order = $this->order( array( 'card_number' => '4242424242424242', 'payment_title' => 'Visa ending 4242' ) );
		$raw   = BatMove_Logic::build_payload( $order, $this->cfg() )['payload']['raw'];
		$this->assertSame( array( 'id', 'number', 'status', 'payment_method', 'currency', 'total', 'created' ), array_keys( $raw ) );
		$this->assertStringNotContainsString( '4242', json_encode( $raw ) );
	}

	public function test_pickup_flag_and_method_are_passed_and_street_is_not_required() {
		$p = BatMove_Logic::build_payload( $this->order( array( 'pickup_in_store' => true, 'shipping_method_id' => 'local_pickup', 'street' => '' ) ), $this->cfg() )['payload'];
		$this->assertTrue( $p['pickupInStore'] );
		$this->assertSame( 'local_pickup', $p['shippingMethodId'] );
	}

	public function test_weight_sums_lines_and_defaults_to_two_kg() {
		$this->assertSame( 2.5, BatMove_Logic::weight_kg( array( array( 'weight_kg' => 0.5, 'quantity' => 3 ), array( 'weight_kg' => 1, 'quantity' => 1 ) ) ) );
		$this->assertSame( 2.0, BatMove_Logic::weight_kg( array( array( 'weight_kg' => 0, 'quantity' => 2 ) ) ) );
		$this->assertSame( 2.0, BatMove_Logic::weight_kg( array() ) );
	}

	public function test_intake_outcomes() {
		$sent = BatMove_Logic::intake_outcome( 200, array( 'outcome' => 'imported', 'orderId' => 'ord_1', 'trackingCode' => 'BM1' ) );
		$this->assertSame( array( 'state' => 'sent', 'duplicate' => false, 'order_id' => 'ord_1' ), $sent );
		$this->assertTrue( BatMove_Logic::intake_outcome( 200, array( 'outcome' => 'duplicate', 'orderId' => 'ord_1' ) )['duplicate'] );
		$this->assertSame( 'error', BatMove_Logic::intake_outcome( 200, array( 'outcome' => 'imported' ) )['state'] );

		$review = BatMove_Logic::intake_outcome( 200, array( 'outcome' => 'review', 'reviewId' => 'r1', 'reason' => 'zone not matched' ) );
		$this->assertSame( array( 'state' => 'review', 'reason' => 'zone not matched' ), $review );
		$this->assertSame( array( 'state' => 'skipped', 'reason' => '' ), BatMove_Logic::intake_outcome( 200, array( 'outcome' => 'skipped' ) ) );

		$this->assertSame( 'disconnected', BatMove_Logic::intake_outcome( 409, array( 'error' => array( 'code' => 'INTEGRATION_DISCONNECTED' ) ) )['state'] );
		$this->assertSame( 'error', BatMove_Logic::intake_outcome( 409, array( 'code' => 'OTHER' ) )['state'] );
		$this->assertSame( 'error', BatMove_Logic::intake_outcome( 503, null )['state'] );
		$this->assertSame( 'error', BatMove_Logic::intake_outcome( null, null )['state'] );
		$this->assertSame( 'error', BatMove_Logic::intake_outcome( 200, array( 'outcome' => 'weird' ) )['state'] );
		$this->assertTrue( BatMove_Logic::retry_decision( 503, 1 )['retry'] );
	}

	public function test_rate_mapping() {
		$ok = BatMove_Logic::map_rate( 200, array( 'available' => true, 'deliveryFeeEgp' => 45, 'currency' => 'EGP', 'etaText' => 'Same day' ) );
		$this->assertSame( array( 'available' => true, 'fee' => 45.0, 'eta' => 'Same day' ), $ok );
		$this->assertSame( array( 'available' => false ), BatMove_Logic::map_rate( 200, array( 'available' => false, 'deliveryFeeEgp' => null, 'reason' => 'no zone' ) ) );
		$this->assertNull( BatMove_Logic::map_rate( 500, null ) );
		$this->assertNull( BatMove_Logic::map_rate( null, null ) );
		$this->assertNull( BatMove_Logic::map_rate( 200, array( 'available' => true, 'deliveryFeeEgp' => null ) ) );
		$this->assertNull( BatMove_Logic::map_rate( 200, array( 'available' => true, 'deliveryFeeEgp' => -5 ) ) );
		$this->assertNull( BatMove_Logic::map_rate( 200, array( 'foo' => 1 ) ) );
	}

	public function test_final_fee_handling_and_free_threshold() {
		$base = array( 'handling_type' => 'fixed', 'handling_value' => 0.0, 'free_threshold' => 0.0, 'cart_total' => 100.0 );
		$this->assertSame( 45.0, BatMove_Logic::final_fee( 45.0, $base ) );
		$this->assertSame( 55.0, BatMove_Logic::final_fee( 45.0, array_merge( $base, array( 'handling_value' => 10.0 ) ) ) );
		$this->assertSame( 49.5, BatMove_Logic::final_fee( 45.0, array_merge( $base, array( 'handling_type' => 'percent', 'handling_value' => 10.0 ) ) ) );
		$this->assertSame( 0.0, BatMove_Logic::final_fee( 45.0, array_merge( $base, array( 'free_threshold' => 100.0, 'handling_value' => 10.0 ) ) ) );
		$this->assertSame( 45.0, BatMove_Logic::final_fee( 45.0, array_merge( $base, array( 'free_threshold' => 101.0 ) ) ) );
	}

	public function test_rate_label() {
		$this->assertSame( 'Bat Move delivery (Same day)', BatMove_Logic::rate_label( 'Bat Move delivery', 'Same day' ) );
		$this->assertSame( 'Bat Move delivery', BatMove_Logic::rate_label( 'Bat Move delivery', '' ) );
	}

	public function test_rates_cache_key_buckets_weight_and_ignores_case() {
		$key = BatMove_Logic::rates_cache_key( 'EGC', 'Cairo', 1.2 );
		$this->assertSame( $key, BatMove_Logic::rates_cache_key( ' egc', 'cairo ', 1.5 ) );
		$this->assertNotSame( $key, BatMove_Logic::rates_cache_key( 'EGC', 'Cairo', 1.6 ) );
		$this->assertNotSame( $key, BatMove_Logic::rates_cache_key( 'EGGZ', 'Cairo', 1.2 ) );
		$this->assertNotSame( $key, BatMove_Logic::rates_cache_key( 'EGC', 'Nasr City', 1.2 ) );
		$this->assertLessThan( 172, strlen( $key ) );
	}

	public function test_prepaid_order_has_no_cod_even_in_other_currency() {
		$built = BatMove_Logic::build_payload( $this->order( array( 'payment_method' => 'stripe', 'currency' => 'USD' ) ), $this->cfg() );
		$this->assertSame( 'prepaid', $built['payload']['paymentType'] );
		$this->assertArrayNotHasKey( 'codAmountEgp', $built['payload'] );
	}

	public function test_cod_in_other_currency_is_refused() {
		$built = BatMove_Logic::build_payload( $this->order( array( 'currency' => 'USD' ) ), $this->cfg() );
		$this->assertSame( array( 'currency' ), $built['errors'] );
	}

	public function test_bad_phone_street_and_country_are_all_reported() {
		$built = BatMove_Logic::build_payload( $this->order( array( 'phone' => '123', 'street' => 'x', 'country' => 'SA' ) ), $this->cfg() );
		$this->assertSame( array( 'country', 'phone', 'street' ), $built['errors'] );
	}

	public function test_governorate_falls_back_to_label_without_a_state_code() {
		$built = BatMove_Logic::build_payload( $this->order( array( 'state_code' => '', 'state_label' => 'Giza' ) ), $this->cfg() );
		$this->assertSame( 'Giza', $built['payload']['destination']['governorate'] );
	}

	public function test_cod_is_total_minus_refunds_and_never_negative() {
		$this->assertSame( 300.0, BatMove_Logic::cod_amount( '349.50', '49.50' ) );
		$this->assertSame( 0, BatMove_Logic::cod_amount( '100', '100' ) );
		$this->assertSame( 0, BatMove_Logic::cod_amount( '100', '150' ) );
		$built = BatMove_Logic::build_payload( $this->order( array( 'refunded' => 49.5 ) ), $this->cfg() );
		$this->assertSame( 300.0, $built['payload']['codAmountEgp'] );
		$built = BatMove_Logic::build_payload( $this->order( array( 'refunded' => 349.5 ) ), $this->cfg() );
		$this->assertSame( 0, $built['payload']['codAmountEgp'] );
	}

	/**
	 * @dataProvider base_urls
	 */
	public function test_base_url_policy( $url, $debug, $allowed ) {
		$this->assertSame( $allowed, BatMove_Logic::is_allowed_base_url( $url, $debug ) );
	}

	public function base_urls() {
		return array(
			'https'                 => array( 'https://api.example.com/api/v1', false, true ),
			'https uppercase'       => array( 'HTTPS://api.example.com', false, true ),
			'http remote'           => array( 'http://api.example.com/api/v1', false, false ),
			'http remote debug'     => array( 'http://api.example.com/api/v1', true, false ),
			'http localhost'        => array( 'http://localhost:8080/api/v1', false, false ),
			'http localhost debug'  => array( 'http://localhost:8080/api/v1', true, true ),
			'http 127 debug'        => array( 'http://127.0.0.1:8080', true, true ),
			'lookalike host'        => array( 'http://localhost.evil.com', true, false ),
			'ftp'                   => array( 'ftp://localhost', true, false ),
			'no scheme'             => array( 'api.example.com', true, false ),
			'empty'                 => array( '', true, false ),
		);
	}

	public function test_error_code_extraction() {
		$this->assertSame( 'ZONE_UNRESOLVED', BatMove_Logic::error_code( array( 'code' => 'ZONE_UNRESOLVED' ) ) );
		$this->assertSame( 'ZONE_UNRESOLVED', BatMove_Logic::error_code( array( 'error' => array( 'code' => 'ZONE_UNRESOLVED' ) ) ) );
		$this->assertSame( '', BatMove_Logic::error_code( null ) );
	}

	public function test_cancel_retries_are_bounded() {
		$attempt = 1;
		while ( BatMove_Logic::retry_decision( 503, $attempt )['retry'] ) {
			++$attempt;
		}
		$this->assertSame( BatMove_Logic::MAX_ATTEMPTS, $attempt );
	}

	public function test_note_and_items_are_capped_at_500() {
		$built = BatMove_Logic::build_payload( $this->order( array( 'note' => str_repeat( 'a', 900 ), 'items' => array( str_repeat( 'b', 900 ) ) ) ), $this->cfg() );
		$this->assertSame( 500, strlen( $built['payload']['customerNote'] ) );
		$this->assertSame( 500, strlen( $built['payload']['itemsSummary'] ) );
	}

	public function test_alt_phone_only_when_different_and_valid() {
		$same = BatMove_Logic::build_payload( $this->order( array( 'alt_phone' => '+201012345678' ) ), $this->cfg() );
		$this->assertArrayNotHasKey( 'altPhone', $same['payload']['recipient'] );
		$other = BatMove_Logic::build_payload( $this->order( array( 'alt_phone' => '01112345678' ) ), $this->cfg() );
		$this->assertSame( '+201112345678', $other['payload']['recipient']['altPhone'] );
	}

	public function test_reference_round_trip_and_foreign_references() {
		$ref = BatMove_Logic::reference( 'wc-ab12cd34', 77 );
		$this->assertSame( 77, BatMove_Logic::order_id_from_reference( $ref, 'wc-ab12cd34' ) );
		$this->assertSame( 0, BatMove_Logic::order_id_from_reference( 'wc-other000-77', 'wc-ab12cd34' ) );
		$this->assertSame( 0, BatMove_Logic::order_id_from_reference( 'wc-ab12cd34-7x', 'wc-ab12cd34' ) );
		$this->assertSame( 0, BatMove_Logic::order_id_from_reference( '', 'wc-ab12cd34' ) );
	}

	/**
	 * @dataProvider retries
	 */
	public function test_retry_decision( $status, $attempt, $retry ) {
		$this->assertSame( $retry, BatMove_Logic::retry_decision( $status, $attempt )['retry'] );
	}

	public function retries() {
		return array(
			'network'          => array( null, 1, true ),
			'429'              => array( 429, 2, true ),
			'500'              => array( 500, 1, true ),
			'503'              => array( 503, 4, true ),
			'last attempt'     => array( 503, 5, false ),
			'validation'       => array( 422, 1, false ),
			'unauthorised'     => array( 401, 1, false ),
			'conflict'         => array( 409, 1, false ),
			'not found'        => array( 404, 1, false ),
		);
	}

	public function test_backoff_doubles_and_is_capped() {
		$this->assertSame( 60, BatMove_Logic::retry_decision( null, 1 )['delay'] );
		$this->assertSame( 240, BatMove_Logic::retry_decision( null, 3 )['delay'] );
		$this->assertSame( 0, BatMove_Logic::retry_decision( 422, 1 )['delay'] );
	}

	private function signed( $secret, $ts, $body ) {
		return 'v1=' . hash_hmac( 'sha256', $ts . '.' . $body, $secret );
	}

	public function test_signature_accepts_valid_and_rotated_pairs() {
		$body = '{"id":"evt_1"}';
		$now  = 1800000000;
		$sig  = $this->signed( 'whsec_a', (string) $now, $body );
		$this->assertTrue( BatMove_Logic::verify_signature( 'whsec_a', $sig, (string) $now, $body, $now ) );

		$dual = $this->signed( 'whsec_old', (string) $now, $body ) . ',' . $sig;
		$this->assertTrue( BatMove_Logic::verify_signature( 'whsec_a', $dual, (string) $now, $body, $now ) );
	}

	public function test_signature_rejections() {
		$body = '{"id":"evt_1"}';
		$now  = 1800000000;
		$ts   = (string) $now;
		$sig  = $this->signed( 'whsec_a', $ts, $body );

		$this->assertFalse( BatMove_Logic::verify_signature( 'whsec_b', $sig, $ts, $body, $now ), 'wrong secret' );
		$this->assertFalse( BatMove_Logic::verify_signature( 'whsec_a', $sig, $ts, $body . ' ', $now ), 'tampered body' );
		$this->assertFalse( BatMove_Logic::verify_signature( 'whsec_a', '', $ts, $body, $now ), 'missing header' );
		$this->assertFalse( BatMove_Logic::verify_signature( '', $sig, $ts, $body, $now ), 'no secret configured' );
		$this->assertFalse( BatMove_Logic::verify_signature( 'whsec_a', $sig, 'abc', $body, $now ), 'non numeric timestamp' );
		$this->assertFalse( BatMove_Logic::verify_signature( 'whsec_a', $sig, $ts, $body, $now + 301 ), 'too old' );
		$this->assertFalse( BatMove_Logic::verify_signature( 'whsec_a', $sig, $ts, $body, $now - 301 ), 'too far in the future' );
		$this->assertTrue( BatMove_Logic::verify_signature( 'whsec_a', $sig, $ts, $body, $now + 300 ), 'edge of tolerance' );
	}

	public function test_stale_event_rule() {
		$applied = '2026-11-24T10:00:00.500Z';
		$this->assertTrue( BatMove_Logic::is_stale( $applied, '2026-11-24T10:00:00.100Z' ) );
		$this->assertTrue( BatMove_Logic::is_stale( $applied, '2026-11-23T10:00:00Z' ) );
		$this->assertFalse( BatMove_Logic::is_stale( $applied, $applied ) );
		$this->assertFalse( BatMove_Logic::is_stale( $applied, '2026-11-24T10:00:01Z' ) );
		$this->assertFalse( BatMove_Logic::is_stale( '', '2026-11-24T10:00:01Z' ) );
		$this->assertFalse( BatMove_Logic::is_stale( $applied, '' ) );
		$this->assertFalse( BatMove_Logic::is_stale( $applied, 'not a date' ) );
	}

	public function test_error_description() {
		$body = array(
			'code'    => 'VALIDATION_FAILED',
			'message' => 'One or more fields are invalid.',
			'details' => array( array( 'field' => 'dropAddress.street', 'issue' => 'must be a real address' ) ),
		);
		$this->assertSame( 'VALIDATION_FAILED | One or more fields are invalid. | dropAddress.street: must be a real address', BatMove_Logic::describe_error( 422, $body ) );
		$this->assertSame( 'HTTP 502', BatMove_Logic::describe_error( 502, null ) );
		$this->assertSame( 'network error', BatMove_Logic::describe_error( null, null ) );
		$this->assertSame( 'X | boom', BatMove_Logic::describe_error( 500, array( 'error' => array( 'code' => 'X', 'message' => 'boom' ) ) ) );
	}
}
