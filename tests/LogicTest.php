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
			),
			$override
		);
	}

	private function cfg( array $override = array() ) {
		return array_merge(
			array(
				'prefix'       => 'wc-ab12cd34',
				'pickup'       => array(
					'street'  => '5 Tahrir Sq',
					'city'    => 'Cairo',
					'governorate' => 'EGC',
					'phone'   => '01234567890',
				),
			),
			$override
		);
	}

	public function test_payload_for_cod_order() {
		$built = BatMove_Logic::build_payload( $this->order(), $this->cfg() );
		$p     = $built['payload'];

		$this->assertSame( 'woocommerce', $p['source'] );
		$this->assertSame( 'wc-ab12cd34-77', $p['externalReference'] );
		$this->assertSame( '77', $p['platformOrderId'] );
		$this->assertSame( 349.5, $p['cashOnDeliveryEgp'] );
		$this->assertSame( '+201012345678', $p['recipientPhoneE164'] );
		$this->assertSame( '+201234567890', $p['supplierPhoneE164'] );
		$this->assertSame( '2x Mug, 1x Plate', $p['itemsSummary'] );
		$this->assertSame( 'EGGZ', $p['dropAddress']['governorate'] );
		$this->assertSame( 'Giza', $p['dropAddress']['city'] );
		$this->assertSame( 'EGC', $p['pickupAddress']['governorate'] );
		$this->assertArrayNotHasKey( 'zoneId', $p['dropAddress'] );
		$this->assertArrayNotHasKey( 'customerNote', $p );
	}

	public function test_prepaid_order_has_no_cod_even_in_other_currency() {
		$built = BatMove_Logic::build_payload( $this->order( array( 'payment_method' => 'stripe', 'currency' => 'USD' ) ), $this->cfg() );
		$this->assertSame( 0, $built['payload']['cashOnDeliveryEgp'] );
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
		$this->assertSame( 'Giza', $built['payload']['dropAddress']['governorate'] );
	}

	public function test_cod_is_total_minus_refunds_and_never_negative() {
		$this->assertSame( 300.0, BatMove_Logic::cod_amount( '349.50', '49.50' ) );
		$this->assertSame( 0, BatMove_Logic::cod_amount( '100', '100' ) );
		$this->assertSame( 0, BatMove_Logic::cod_amount( '100', '150' ) );
		$built = BatMove_Logic::build_payload( $this->order( array( 'refunded' => 49.5 ) ), $this->cfg() );
		$this->assertSame( 300.0, $built['payload']['cashOnDeliveryEgp'] );
		$built = BatMove_Logic::build_payload( $this->order( array( 'refunded' => 349.5 ) ), $this->cfg() );
		$this->assertSame( 0, $built['payload']['cashOnDeliveryEgp'] );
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

	public function test_idempotency_conflict_triggers_one_keyless_repeat() {
		$body = array( 'code' => 'IDEMPOTENCY_KEY_REUSED', 'message' => 'x' );
		$this->assertTrue( BatMove_Logic::should_retry_without_key( 409, $body ) );
		$this->assertTrue( BatMove_Logic::should_retry_without_key( 409, array( 'error' => $body ) ) );
		$this->assertFalse( BatMove_Logic::should_retry_without_key( 409, array( 'code' => 'REFERENCE_TAKEN' ) ) );
		$this->assertFalse( BatMove_Logic::should_retry_without_key( 409, null ) );
		$this->assertFalse( BatMove_Logic::should_retry_without_key( 422, $body ) );
		$this->assertFalse( BatMove_Logic::retry_decision( 409, 1 )['retry'] );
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
		$this->assertArrayNotHasKey( 'recipientAltPhoneE164', $same['payload'] );
		$other = BatMove_Logic::build_payload( $this->order( array( 'alt_phone' => '01112345678' ) ), $this->cfg() );
		$this->assertSame( '+201112345678', $other['payload']['recipientAltPhoneE164'] );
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
