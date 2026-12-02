<?php
/**
 * Bat Move shipping method: live delivery price from the rates endpoint.
 *
 * @package BatMove
 */

defined( 'ABSPATH' ) || exit;

class BatMove_Shipping_Method extends WC_Shipping_Method {

	const CACHE_SECONDS   = 600;
	const FAILURE_SECONDS = 60;
	const TIMEOUT         = 3;

	/**
	 * @param int $instance_id Shipping zone instance.
	 */
	public function __construct( $instance_id = 0 ) {
		$this->id                 = 'batmove';
		$this->instance_id        = absint( $instance_id );
		$this->method_title       = __( 'Bat Move', 'bat-move' );
		$this->method_description = __( 'Live Bat Move delivery price. Options are under WooCommerce > Settings > Bat Move.', 'bat-move' );
		$this->supports           = array( 'shipping-zones', 'instance-settings' );

		$this->instance_form_fields = array(
			'title' => array(
				'title'       => __( 'Title', 'bat-move' ),
				'type'        => 'text',
				'description' => __( 'Leave empty to use the title from the Bat Move settings.', 'bat-move' ),
				'default'     => '',
				'desc_tip'    => true,
			),
		);
		$this->init_instance_settings();
		$this->title = (string) $this->get_option( 'title' );
	}

	/**
	 * @param array $package Shipping package.
	 * @return bool
	 */
	public function is_available( $package ) {
		return parent::is_available( $package ) && BatMove_Settings::rates_config()['enabled'] && 'EGP' === get_woocommerce_currency() && ! BatMove_Settings::disconnected() && null !== BatMove_Settings::api();
	}

	/**
	 * @param array $package Shipping package.
	 */
	public function calculate_shipping( $package = array() ) {
		$dest = isset( $package['destination'] ) ? $package['destination'] : array();
		$city = isset( $dest['city'] ) ? trim( (string) $dest['city'] ) : '';
		$gov  = isset( $dest['state'] ) ? (string) $dest['state'] : '';
		if ( '' === $city || '' === $gov || ( isset( $dest['country'] ) && 'EG' !== $dest['country'] ) ) {
			return;
		}

		$lines = array();
		foreach ( $package['contents'] as $line ) {
			$lines[] = array(
				'weight_kg' => wc_get_weight( (float) $line['data']->get_weight(), 'kg' ),
				'quantity'  => $line['quantity'],
			);
		}
		$weight = BatMove_Logic::weight_kg( $lines );

		$quote = $this->quote( $gov, $city, isset( $dest['postcode'] ) ? (string) $dest['postcode'] : '', $weight );
		if ( ! $quote || ! $quote['available'] ) {
			return;
		}

		$cfg   = BatMove_Settings::rates_config();
		$fee   = BatMove_Logic::final_fee(
			$quote['fee'],
			array(
				'handling_type'  => $cfg['handling_type'],
				'handling_value' => $cfg['handling_value'],
				'free_threshold' => $cfg['free_threshold'],
				'cart_total'     => (float) $package['contents_cost'],
			)
		);
		$title = '' !== $this->title ? $this->title : $cfg['title'];

		$this->add_rate(
			array(
				'id'    => $this->get_rate_id(),
				'label' => BatMove_Logic::rate_label( $title, $quote['eta'] ),
				'cost'  => $fee,
			)
		);
	}

	/**
	 * Never throws and never waits longer than the timeout: no quote simply means no rate.
	 *
	 * @param string $gov      State code.
	 * @param string $city     City.
	 * @param string $postcode Postcode, may be empty.
	 * @param float  $weight   Parcel kg.
	 * @return array|null
	 */
	private function quote( $gov, $city, $postcode, $weight ) {
		$key    = BatMove_Logic::rates_cache_key( $gov, $city, $weight );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached['quote'];
		}

		$api = BatMove_Settings::api();
		if ( ! $api ) {
			return null;
		}
		$destination = array(
			'governorate' => $gov,
			'city'        => $city,
		);
		if ( '' !== $postcode ) {
			$destination['postcode'] = $postcode;
		}
		$result = $api->request(
			'POST',
			'/integrations/rates',
			array(
				'destination' => $destination,
				'weightKg'    => $weight,
			),
			array(),
			self::TIMEOUT
		);
		if ( 409 === $result['status'] && 'INTEGRATION_DISCONNECTED' === BatMove_Logic::error_code( $result['body'] ) ) {
			BatMove_Settings::mark_disconnected();
		}

		$quote = BatMove_Logic::map_rate( $result['status'], $result['body'] );
		set_transient( $key, array( 'quote' => $quote ), null === $quote ? self::FAILURE_SECONDS : self::CACHE_SECONDS );
		return $quote;
	}
}
