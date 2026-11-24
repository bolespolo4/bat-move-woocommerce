<?php
/**
 * WooCommerce > Settings > Bat Move.
 *
 * @package BatMove
 */

defined( 'ABSPATH' ) || exit;

class BatMove_Settings_Tab extends WC_Settings_Page {

	public function __construct() {
		$this->id    = 'batmove';
		$this->label = __( 'Bat Move', 'bat-move' );
		parent::__construct();

		add_action( 'woocommerce_admin_field_batmove_secret', array( $this, 'render_secret' ) );
		add_action( 'woocommerce_admin_field_batmove_actions', array( $this, 'render_actions' ) );
		add_filter( 'woocommerce_admin_settings_sanitize_option_batmove_api_key', array( $this, 'keep_saved_key' ) );
		add_filter( 'woocommerce_admin_settings_sanitize_option_batmove_api_base_url', array( $this, 'check_base_url' ) );
	}

	/**
	 * @return array
	 */
	protected function get_settings_for_default_section() {
		return $this->fields();
	}

	/**
	 * @param string $section Section id.
	 * @return array
	 */
	public function get_settings( $section = '' ) {
		return $this->fields();
	}

	/**
	 * @return array
	 */
	private function fields() {
		return array(
			array(
				'title' => __( 'Connection', 'bat-move' ),
				'type'  => 'title',
				'id'    => 'batmove_connection',
			),
			array(
				'title'    => __( 'API base URL', 'bat-move' ),
				'id'       => 'batmove_api_base_url',
				'type'     => 'text',
				'default'  => BatMove_Settings::DEFAULT_URL,
				'css'      => 'min-width:350px;',
				'autoload' => false,
			),
			array(
				'title'    => __( 'API key', 'bat-move' ),
				'id'       => 'batmove_api_key',
				'type'     => 'batmove_secret',
				'desc_tip' => __( 'Create a key in your Bat Move dashboard. It needs the orders, returns and webhooks scopes.', 'bat-move' ),
				'autoload' => false,
			),
			array(
				'title' => __( 'Actions', 'bat-move' ),
				'id'    => 'batmove_buttons',
				'type'  => 'batmove_actions',
			),
			array(
				'type' => 'sectionend',
				'id'   => 'batmove_connection',
			),
			array(
				'title' => __( 'Orders', 'bat-move' ),
				'type'  => 'title',
				'id'    => 'batmove_orders',
			),
			array(
				'title'   => __( 'Auto-send', 'bat-move' ),
				'desc'    => __( 'Send orders to Bat Move when they reach Processing', 'bat-move' ),
				'id'      => 'batmove_auto_send',
				'type'    => 'checkbox',
				'default' => 'yes',
			),
			array(
				'title'   => __( 'On delivery', 'bat-move' ),
				'desc'    => __( 'Mark the WooCommerce order Completed when Bat Move delivers it', 'bat-move' ),
				'id'      => 'batmove_complete_on_delivered',
				'type'    => 'checkbox',
				'default' => 'yes',
			),
			array(
				'type' => 'sectionend',
				'id'   => 'batmove_orders',
			),
			array(
				'title' => __( 'Pickup address', 'bat-move' ),
				'type'  => 'title',
				'id'    => 'batmove_pickup',
			),
			array(
				'title' => __( 'Street', 'bat-move' ),
				'id'    => 'batmove_pickup_street',
				'type'  => 'text',
			),
			array(
				'title' => __( 'City', 'bat-move' ),
				'id'    => 'batmove_pickup_city',
				'type'  => 'text',
			),
			array(
				'title'   => __( 'Governorate', 'bat-move' ),
				'id'      => 'batmove_pickup_governorate',
				'type'    => 'select',
				'class'   => 'wc-enhanced-select',
				'options' => array( '' => __( 'Select a governorate', 'bat-move' ) ) + (array) WC()->countries->get_states( 'EG' ),
			),
			array(
				'title' => __( 'Phone', 'bat-move' ),
				'id'    => 'batmove_pickup_phone',
				'type'  => 'text',
			),
			array(
				'type' => 'sectionend',
				'id'   => 'batmove_pickup',
			),
		);
	}

	/**
	 * @param string $value Submitted URL.
	 * @return string The URL, or the saved one when the submitted one is not allowed.
	 */
	public function check_base_url( $value ) {
		$value = untrailingslashit( esc_url_raw( trim( (string) $value ) ) );
		if ( '' === $value || BatMove_Logic::is_allowed_base_url( $value, defined( 'WP_DEBUG' ) && WP_DEBUG ) ) {
			return $value;
		}
		WC_Admin_Settings::add_error( __( 'The API base URL must use https. The previous value was kept.', 'bat-move' ) );
		return (string) get_option( 'batmove_api_base_url', BatMove_Settings::DEFAULT_URL );
	}

	/**
	 * @param string $value Submitted key.
	 * @return string
	 */
	public function keep_saved_key( $value ) {
		return '' === trim( (string) $value ) ? (string) get_option( 'batmove_api_key', '' ) : trim( (string) $value );
	}

	/**
	 * @param array $field Field definition.
	 */
	public function render_secret( $field ) {
		$saved = '' !== (string) get_option( 'batmove_api_key', '' );
		?>
		<tr valign="top">
			<th scope="row" class="titledesc">
				<label for="<?php echo esc_attr( $field['id'] ); ?>"><?php echo esc_html( $field['title'] ); ?></label>
				<?php echo wp_kses_post( wc_help_tip( $field['desc_tip'] ) ); ?>
			</th>
			<td class="forminp">
				<input
					type="password"
					name="<?php echo esc_attr( $field['id'] ); ?>"
					id="<?php echo esc_attr( $field['id'] ); ?>"
					value=""
					autocomplete="new-password"
					class="regular-text"
					dir="ltr"
					placeholder="<?php echo $saved ? esc_attr__( 'Saved. Leave empty to keep it.', 'bat-move' ) : ''; ?>"
				/>
			</td>
		</tr>
		<?php
	}

	public function render_actions() {
		$connected = '' !== (string) get_option( 'batmove_webhook_id', '' );
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php esc_html_e( 'Actions', 'bat-move' ); ?></th>
			<td class="forminp">
				<?php wp_nonce_field( 'batmove_admin', 'batmove_nonce', false ); ?>
				<button type="submit" class="button" formnovalidate formmethod="post" formaction="<?php echo esc_url( admin_url( 'admin-post.php?action=batmove_test' ) ); ?>">
					<?php esc_html_e( 'Test connection', 'bat-move' ); ?>
				</button>
				<button type="submit" class="button" formnovalidate formmethod="post" formaction="<?php echo esc_url( admin_url( 'admin-post.php?action=batmove_connect' ) ); ?>">
					<?php esc_html_e( 'Connect webhook', 'bat-move' ); ?>
				</button>
				<p class="description">
					<?php esc_html_e( 'Save your changes first: both buttons use the saved key. The webhook needs a public HTTPS site.', 'bat-move' ); ?>
					<strong>
						<?php echo $connected ? esc_html__( 'Webhook: connected.', 'bat-move' ) : esc_html__( 'Webhook: not connected. Orders sync every 10 minutes meanwhile.', 'bat-move' ); ?>
					</strong>
				</p>
			</td>
		</tr>
		<?php
	}
}
