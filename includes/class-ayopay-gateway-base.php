<?php
/**
 * Abstract base class for all Ayopay WooCommerce Payment Gateways.
 */

defined( 'ABSPATH' ) || exit;

abstract class Ayopay_Gateway_Base extends WC_Payment_Gateway {

	/**
	 * Ayolinx API client instance.
	 *
	 * @var Ayopay_Client|null
	 */
	protected $client = null;

	/**
	 * Expiry minutes setting.
	 *
	 * @var int
	 */
	protected $expiry_minutes = 60;

	/**
	 * Common initialization.
	 */
	protected function init_gateway(): void {
		$this->has_fields = false;
		$this->init_form_fields();
		$this->init_settings();

		$this->title          = $this->get_option( 'title', $this->method_title );
		$this->description    = $this->get_option( 'description', '' );
		$this->expiry_minutes = max( 5, (int) $this->get_option( 'expiry_minutes', 60 ) );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'woocommerce_thankyou_' . $this->id, array( $this, 'thankyou_page' ) );
		add_action( 'woocommerce_email_before_order_table', array( $this, 'email_instructions' ), 10, 3 );
	}

	/**
	 * Get Ayolinx API client.
	 *
	 * @return Ayopay_Client
	 */
	protected function get_client(): Ayopay_Client {
		if ( null === $this->client ) {
			$this->client = new Ayopay_Client();
		}
		return $this->client;
	}

	/**
	 * Check if gateway is available for checkout.
	 *
	 * @return bool
	 */
	public function is_available(): bool {
		if ( ! parent::is_available() ) {
			return false;
		}
		$client = $this->get_client();
		if ( empty( $client->get_client_key() ) || empty( $client->get_client_secret() ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Generate unique partnerReferenceNo for an order.
	 *
	 * @param WC_Order $order Order object.
	 * @return string
	 */
	protected function generate_partner_ref( WC_Order $order ): string {
		return 'AYO-' . $order->get_id() . '-' . gmdate( 'YmdHis' );
	}

	/**
	 * Format order total as Ayolinx decimal string (e.g. "10000.00").
	 *
	 * @param WC_Order $order Order object.
	 * @return string
	 */
	protected function format_amount( WC_Order $order ): string {
		return number_format( (float) $order->get_total(), 2, '.', '' );
	}

	/**
	 * Get order currency (defaults to IDR).
	 *
	 * @param WC_Order $order Order object.
	 * @return string
	 */
	protected function get_currency( WC_Order $order ): string {
		return $order->get_currency() ?: 'IDR';
	}

	/**
	 * Get expiry timestamp in ISO-8601 +07:00 format.
	 *
	 * @return string
	 */
	protected function get_expiry_timestamp(): string {
		return Ayopay_Client::get_timestamp( $this->expiry_minutes * 60 );
	}

	/**
	 * Normalize Indonesian phone number into country code + local number.
	 *
	 * @param string $phone Raw phone number.
	 * @return array{country_code: string, number: string}
	 */
	protected function normalize_phone( string $phone ): array {
		$digits = preg_replace( '/\D+/', '', $phone );
		if ( 0 === strpos( $digits, '62' ) ) {
			$digits = substr( $digits, 2 );
		} elseif ( 0 === strpos( $digits, '0' ) ) {
			$digits = substr( $digits, 1 );
		}
		if ( empty( $digits ) ) {
			$digits = '81234567890';
		}
		return array(
			'country_code' => '+62',
			'number'       => $digits,
		);
	}

	/**
	 * Render radio channel selector on checkout.
	 *
	 * @param array  $channels   Channel code => label map.
	 * @param string $field_name Form field name.
	 * @param string $selected   Preselected channel.
	 */
	protected function render_channel_selector( array $channels, string $field_name, string $selected = '' ): void {
		if ( empty( $channels ) ) {
			return;
		}
		$first_key = array_key_first( $channels );
		$selected  = $selected && isset( $channels[ $selected ] ) ? $selected : $first_key;

		echo '<div class="ayopay-channel-list">';
		foreach ( $channels as $code => $label ) {
			printf(
				'<label class="ayopay-channel-item"><input type="radio" name="%1$s" value="%2$s" %3$s /> <span>%4$s</span></label>',
				esc_attr( $field_name ),
				esc_attr( $code ),
				checked( $selected, $code, false ),
				esc_html( $label )
			);
		}
		echo '</div>';
	}

	/**
	 * Render payment instructions on order-received page.
	 *
	 * @param int $order_id Order ID.
	 */
	public function thankyou_page( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$this->render_payment_instructions( $order );
	}

	/**
	 * Render payment instructions in customer emails.
	 *
	 * @param WC_Order $order         Order object.
	 * @param bool     $sent_to_admin Whether email is for admin.
	 * @param bool     $plain_text    Whether email is plain text.
	 */
	public function email_instructions( $order, $sent_to_admin, $plain_text = false ): void {
		if ( $sent_to_admin || ! $order instanceof WC_Order ) {
			return;
		}
		if ( $order->get_payment_method() !== $this->id || $order->is_paid() ) {
			return;
		}
		if ( $plain_text ) {
			$va_no       = $order->get_meta( '_ayopay_va_number' );
			$payment_url = $order->get_meta( '_ayopay_payment_url' );
			if ( $va_no ) {
				echo "\n" . esc_html__( 'Payment Code / Virtual Account:', 'ayopay-payment-gateway' ) . ' ' . esc_html( $va_no ) . "\n";
			}
			if ( $payment_url ) {
				echo "\n" . esc_html__( 'Payment Link:', 'ayopay-payment-gateway' ) . ' ' . esc_url( $payment_url ) . "\n";
			}
			return;
		}
		$this->render_payment_instructions( $order );
	}

	/**
	 * Output payment instructions HTML for an order (override in subclasses).
	 *
	 * @param WC_Order $order Order object.
	 */
	protected function render_payment_instructions( WC_Order $order ): void {}

	/**
	 * Sync order status with Ayolinx inquiry API (override in subclasses).
	 *
	 * @param WC_Order $order Order object.
	 * @return bool True if updated.
	 */
	public function sync_order_status( WC_Order $order ): bool {
		return false;
	}
}
