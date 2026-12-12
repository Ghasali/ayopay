<?php

defined( 'ABSPATH' ) || exit;

class Ayopay_Gateway_Retail extends Ayopay_Gateway_Base {

	public function __construct() {
		$this->id                 = 'ayopay_retail';
		$this->method_title       = __( 'Ayopay - Convenience Store / Retail', 'ayopay-payment-gateway' );
		$this->method_description = __( 'Accept over-the-counter payments at Alfamart, Alfamidi, Pegadaian, Pos Indonesia, and Dan+Dan.', 'ayopay-payment-gateway' );

		$this->init_gateway();
		$this->has_fields = true;
	}

	public function init_form_fields(): void {
		$this->form_fields = array(
			'enabled'        => array(
				'title'   => __( 'Enable/Disable', 'ayopay-payment-gateway' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable Ayopay Retail / Convenience Store', 'ayopay-payment-gateway' ),
				'default' => 'yes',
			),
			'title'          => array(
				'title'   => __( 'Title', 'ayopay-payment-gateway' ),
				'type'    => 'text',
				'default' => __( 'Convenience Store (Alfamart, Alfamidi, Pegadaian, Pos, Dan+Dan)', 'ayopay-payment-gateway' ),
			),
			'description'    => array(
				'title'   => __( 'Description', 'ayopay-payment-gateway' ),
				'type'    => 'textarea',
				'default' => __( 'Select a retail store to generate your payment code.', 'ayopay-payment-gateway' ),
			),
			'channels'       => array(
				'title'   => __( 'Enabled Retail Channels', 'ayopay-payment-gateway' ),
				'type'    => 'multiselect',
				'class'   => 'wc-enhanced-select',
				'options' => Ayopay_Channels::get_retail_channels(),
				'default' => array_keys( Ayopay_Channels::get_retail_channels() ),
			),
			'expiry_minutes' => array(
				'title'   => __( 'Expiry (Minutes)', 'ayopay-payment-gateway' ),
				'type'    => 'number',
				'default' => 1440,
			),
		);
	}

	public function payment_fields(): void {
		if ( $this->description ) {
			echo '<p>' . esc_html( $this->description ) . '</p>';
		}
		$all     = Ayopay_Channels::get_retail_channels();
		$enabled = (array) $this->get_option( 'channels', array_keys( $all ) );
		$this->render_channel_selector( array_intersect_key( $all, array_flip( $enabled ) ), 'ayopay_retail_channel' );
	}

	public function validate_fields(): bool {
		$channel = isset( $_POST['ayopay_retail_channel'] ) ? sanitize_text_field( wp_unslash( $_POST['ayopay_retail_channel'] ) ) : '';
		$allowed = (array) $this->get_option( 'channels', array_keys( Ayopay_Channels::get_retail_channels() ) );

		if ( '' === $channel || ! in_array( $channel, $allowed, true ) ) {
			wc_add_notice( __( 'Please select a retail store.', 'ayopay-payment-gateway' ), 'error' );
			return false;
		}
		return true;
	}

	public function process_payment( $order_id ): array {
		$order       = wc_get_order( $order_id );
		$channel     = isset( $_POST['ayopay_retail_channel'] ) ? sanitize_text_field( wp_unslash( $_POST['ayopay_retail_channel'] ) ) : 'RETAIL_ALFAMART';
		$partner_ref = $this->generate_partner_ref( $order );
		$phone       = $this->normalize_phone( $order->get_billing_phone() );

		$response = $this->get_client()->create_retail( array(
			'partnerReferenceNo' => $partner_ref,
			'validUpTo'          => $this->get_expiry_timestamp(),
			'customerName'       => trim( $order->get_formatted_billing_full_name() ) ?: 'Customer',
			'customerEmail'      => $order->get_billing_email() ?: 'customer@example.com',
			'customerPhone'      => '0' . $phone['number'],
			'amount'             => array(
				'currency' => $this->get_currency( $order ),
				'value'    => $this->format_amount( $order ),
			),
			'urlParams'          => array(
				array( 'type' => 'NOTIFICATION', 'url' => Ayopay_Webhook::get_callback_url() ),
				array( 'type' => 'PAY_RETURN', 'url' => $this->get_return_url( $order ) ),
			),
			'additionalInfo'     => array( 'channel' => $channel ),
		) );

		if ( is_wp_error( $response ) ) {
			wc_add_notice( $response->get_error_message(), 'error' );
			return array( 'result' => 'failure' );
		}

		if ( ! Ayopay_Client::is_success( $response ) || empty( $response['vaNumber'] ) ) {
			wc_add_notice( $response['responseMessage'] ?? __( 'Failed to create retail payment code.', 'ayopay-payment-gateway' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$order->update_meta_data( '_ayopay_partner_ref', $partner_ref );
		$order->update_meta_data( '_ayopay_channel', $channel );
		$order->update_meta_data( '_ayopay_va_number', sanitize_text_field( (string) $response['vaNumber'] ) );
		$order->update_meta_data( '_ayopay_payment_url', esc_url_raw( (string) ( $response['paymentUrl'] ?? '' ) ) );
		$order->update_meta_data( '_ayopay_expiry_date', sanitize_text_field( (string) ( $response['expiryDate'] ?? '' ) ) );
		$order->update_status( 'on-hold', sprintf( __( 'Awaiting retail payment (%s).', 'ayopay-payment-gateway' ), $channel ) );
		$order->save();

		if ( WC()->cart ) {
			WC()->cart->empty_cart();
		}

		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
	}

	protected function render_payment_instructions( WC_Order $order ): void {
		$pay_code = (string) $order->get_meta( '_ayopay_va_number' );
		$pay_url  = (string) $order->get_meta( '_ayopay_payment_url' );
		$channel  = (string) $order->get_meta( '_ayopay_channel' );
		$expiry   = (string) $order->get_meta( '_ayopay_expiry_date' );
		$stores   = Ayopay_Channels::get_retail_channels();
		$label    = $stores[ $channel ] ?? $channel;

		if ( '' === $pay_code ) {
			return;
		}
		?>
		<div class="ayopay-instructions-box" data-ayopay-order-id="<?php echo esc_attr( $order->get_id() ); ?>" data-ayopay-order-key="<?php echo esc_attr( $order->get_order_key() ); ?>" data-ayopay-paid="<?php echo $order->is_paid() ? '1' : '0'; ?>">
			<h3><?php echo esc_html( $label ); ?></h3>
			<?php if ( $order->is_paid() ) : ?>
				<p class="ayopay-status-paid"><?php esc_html_e( 'Retail payment received.', 'ayopay-payment-gateway' ); ?></p>
			<?php else : ?>
				<p><?php esc_html_e( 'Show this payment code to the cashier:', 'ayopay-payment-gateway' ); ?></p>
				<div class="ayopay-code-row">
					<code class="ayopay-code-value"><?php echo esc_html( $pay_code ); ?></code>
					<button type="button" class="button ayopay-copy-btn" data-copy-text="<?php echo esc_attr( $pay_code ); ?>"><?php esc_html_e( 'Copy', 'ayopay-payment-gateway' ); ?></button>
				</div>
				<?php if ( '' !== $pay_url ) : ?>
					<p><a href="<?php echo esc_url( $pay_url ); ?>" target="_blank" rel="noopener noreferrer" class="button"><?php esc_html_e( 'View Payment Instructions', 'ayopay-payment-gateway' ); ?></a></p>
				<?php endif; ?>
				<?php if ( '' !== $expiry ) : ?>
					<p class="ayopay-expiry"><?php echo esc_html( sprintf( __( 'Valid until: %s', 'ayopay-payment-gateway' ), $expiry ) ); ?></p>
				<?php endif; ?>
				<button type="button" class="button ayopay-check-status-btn"><?php esc_html_e( 'Check Payment Status', 'ayopay-payment-gateway' ); ?></button>
			<?php endif; ?>
		</div>
		<?php
	}

	public function sync_order_status( WC_Order $order ): bool {
		$partner_ref = (string) $order->get_meta( '_ayopay_partner_ref' );
		$channel     = (string) $order->get_meta( '_ayopay_channel' );
		if ( '' === $partner_ref || '' === $channel ) {
			return false;
		}

		return $this->apply_inquiry_response( $order, $this->get_client()->query_retail( $partner_ref, $channel ) );
	}
}
