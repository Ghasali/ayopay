<?php

defined( 'ABSPATH' ) || exit;

class Ayopay_Gateway_QRIS extends Ayopay_Gateway_Base {

	public function __construct() {
		$this->id                 = 'ayopay_qris';
		$this->method_title       = __( 'Ayopay - QRIS', 'ayopay-payment-gateway' );
		$this->method_description = __( 'Accept QRIS payments (BNC, NOBU, BSS) with instant QR code display.', 'ayopay-payment-gateway' );

		$this->init_gateway();
		$this->has_fields = true;
	}

	public function init_form_fields(): void {
		$this->form_fields = array(
			'enabled'         => array(
				'title'   => __( 'Enable/Disable', 'ayopay-payment-gateway' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable Ayopay QRIS', 'ayopay-payment-gateway' ),
				'default' => 'yes',
			),
			'title'           => array(
				'title'   => __( 'Title', 'ayopay-payment-gateway' ),
				'type'    => 'text',
				'default' => __( 'QRIS (E-Wallet & Mobile Banking)', 'ayopay-payment-gateway' ),
			),
			'description'     => array(
				'title'   => __( 'Description', 'ayopay-payment-gateway' ),
				'type'    => 'textarea',
				'default' => __( 'Scan the QRIS code using any supported e-wallet or mobile banking app.', 'ayopay-payment-gateway' ),
			),
			'channel'         => array(
				'title'   => __( 'QRIS Provider Channel', 'ayopay-payment-gateway' ),
				'type'    => 'select',
				'options' => Ayopay_Channels::get_qris_channels(),
				'default' => 'BNC_QRIS',
			),
			'sub_merchant_id' => array(
				'title' => __( 'Sub-Merchant ID (Optional)', 'ayopay-payment-gateway' ),
				'type'  => 'text',
			),
			'shop_id'         => array(
				'title' => __( 'Shop ID (Optional)', 'ayopay-payment-gateway' ),
				'type'  => 'text',
			),
			'expiry_minutes'  => array(
				'title'   => __( 'Expiry (Minutes)', 'ayopay-payment-gateway' ),
				'type'    => 'number',
				'default' => 30,
			),
		);
	}

	public function payment_fields(): void {
		if ( $this->description ) {
			echo '<p>' . esc_html( $this->description ) . '</p>';
		}
	}

	public function process_payment( $order_id ): array {
		$order       = wc_get_order( $order_id );
		$partner_ref = $this->generate_partner_ref( $order );
		$channel     = $this->get_option( 'channel', 'BNC_QRIS' );

		$additional_info = array( 'channel' => $channel );
		$sub_mid         = trim( (string) $this->get_option( 'sub_merchant_id', '' ) );
		$shop_id         = trim( (string) $this->get_option( 'shop_id', '' ) );
		if ( '' !== $sub_mid ) {
			$additional_info['subMerchantId'] = $sub_mid;
		}
		if ( '' !== $shop_id ) {
			$additional_info['shopId'] = $shop_id;
		}

		$response = $this->get_client()->generate_qris( array(
			'partnerReferenceNo' => $partner_ref,
			'amount'             => array(
				'currency' => $this->get_currency( $order ),
				'value'    => $this->format_amount( $order ),
			),
			'validUpTo'          => $this->get_expiry_timestamp(),
			'additionalInfo'     => $additional_info,
			'urlParams'          => array(
				array( 'type' => 'NOTIFICATION', 'url' => Ayopay_Webhook::get_callback_url() ),
			),
		) );

		if ( is_wp_error( $response ) ) {
			wc_add_notice( $response->get_error_message(), 'error' );
			return array( 'result' => 'failure' );
		}

		if ( ! Ayopay_Client::is_success( $response ) || empty( $response['qrContent'] ) ) {
			wc_add_notice( $response['responseMessage'] ?? __( 'Failed to generate QRIS code.', 'ayopay-payment-gateway' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$order->update_meta_data( '_ayopay_partner_ref', $partner_ref );
		$order->update_meta_data( '_ayopay_channel', $channel );
		$order->update_meta_data( '_ayopay_qr_content', (string) $response['qrContent'] );
		$order->update_meta_data( '_ayopay_expiry_date', sanitize_text_field( $response['expiredDate'] ?? '' ) );
		$order->update_status( 'on-hold', __( 'Awaiting QRIS payment.', 'ayopay-payment-gateway' ) );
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
		$qr_content = (string) $order->get_meta( '_ayopay_qr_content' );
		if ( '' === $qr_content ) {
			return;
		}
		?>
		<div class="ayopay-instructions-box" data-ayopay-order-id="<?php echo esc_attr( $order->get_id() ); ?>" data-ayopay-order-key="<?php echo esc_attr( $order->get_order_key() ); ?>" data-ayopay-paid="<?php echo $order->is_paid() ? '1' : '0'; ?>">
			<h3><?php esc_html_e( 'QRIS Payment', 'ayopay-payment-gateway' ); ?></h3>
			<?php if ( $order->is_paid() ) : ?>
				<p class="ayopay-status-paid"><?php esc_html_e( 'QRIS payment confirmed.', 'ayopay-payment-gateway' ); ?></p>
			<?php else : ?>
				<p><?php esc_html_e( 'Scan the QR code below using your e-wallet or mobile banking app:', 'ayopay-payment-gateway' ); ?></p>
				<div class="ayopay-qr-wrapper" data-qr-content="<?php echo esc_attr( $qr_content ); ?>"></div>
				<p class="ayopay-poll-status"><?php esc_html_e( 'Waiting for payment confirmation...', 'ayopay-payment-gateway' ); ?></p>
				<button type="button" class="button ayopay-check-status-btn"><?php esc_html_e( 'Check Payment Status', 'ayopay-payment-gateway' ); ?></button>
			<?php endif; ?>
		</div>
		<?php
	}

	public function sync_order_status( WC_Order $order ): bool {
		$partner_ref = (string) $order->get_meta( '_ayopay_partner_ref' );
		$channel     = (string) $order->get_meta( '_ayopay_channel' ) ?: $this->get_option( 'channel', 'BNC_QRIS' );
		if ( '' === $partner_ref ) {
			return false;
		}

		return $this->apply_inquiry_response( $order, $this->get_client()->query_qris( $partner_ref, $channel ) );
	}
}
