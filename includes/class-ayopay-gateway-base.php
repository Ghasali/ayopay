<?php

defined( 'ABSPATH' ) || exit;

abstract class Ayopay_Gateway_Base extends WC_Payment_Gateway {

	/** @var Ayopay_Client|null */
	protected $client = null;

	/** @var int */
	protected $expiry_minutes = 60;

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

	protected function get_client(): Ayopay_Client {
		if ( null === $this->client ) {
			$this->client = new Ayopay_Client();
		}
		return $this->client;
	}

	public function is_available(): bool {
		if ( ! parent::is_available() ) {
			return false;
		}
		$client = $this->get_client();
		return '' !== $client->get_client_key() && '' !== $client->get_client_secret();
	}

	protected function generate_partner_ref( WC_Order $order ): string {
		return 'AYO-' . $order->get_id() . '-' . gmdate( 'YmdHis' );
	}

	protected function format_amount( WC_Order $order ): string {
		return number_format( (float) $order->get_total(), 2, '.', '' );
	}

	protected function get_currency( WC_Order $order ): string {
		return $order->get_currency() ?: 'IDR';
	}

	protected function get_expiry_timestamp(): string {
		return Ayopay_Client::get_timestamp( $this->expiry_minutes * 60 );
	}

	protected function normalize_phone( string $phone ): array {
		$digits = preg_replace( '/\D+/', '', $phone );
		if ( 0 === strpos( $digits, '62' ) ) {
			$digits = substr( $digits, 2 );
		} elseif ( 0 === strpos( $digits, '0' ) ) {
			$digits = substr( $digits, 1 );
		}

		return array(
			'country_code' => '+62',
			'number'       => $digits ?: '81234567890',
		);
	}

	protected function render_channel_selector( array $channels, string $field_name, string $selected = '' ): void {
		if ( empty( $channels ) ) {
			return;
		}
		$first    = array_key_first( $channels );
		$selected = ( $selected && isset( $channels[ $selected ] ) ) ? $selected : $first;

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

	public function thankyou_page( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( $order ) {
			$this->render_payment_instructions( $order );
		}
	}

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

	protected function apply_inquiry_response( WC_Order $order, $res, ?string $nested_key = null ): bool {
		if ( is_wp_error( $res ) || ! Ayopay_Client::is_success( $res ) ) {
			return false;
		}

		$data = $nested_key ? ( $res[ $nested_key ] ?? array() ) : $res;
		if ( empty( $data['latestTransactionStatus'] ) ) {
			return false;
		}

		Ayopay_Webhook::apply_transaction_status(
			$order,
			(string) $data['latestTransactionStatus'],
			(string) ( $data['originalReferenceNo'] ?? '' ),
			$data
		);
		return true;
	}

	protected function render_payment_instructions( WC_Order $order ): void {}

	public function sync_order_status( WC_Order $order ): bool {
		return false;
	}
}
