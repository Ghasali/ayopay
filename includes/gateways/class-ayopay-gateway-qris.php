<?php
/**
 * Ayopay QRIS Gateway (/v1.0/qr/qr-mpm-generate, query, cancel).
 */

defined( 'ABSPATH' ) || exit;

class Ayopay_Gateway_QRIS extends Ayopay_Gateway_Base {

	public function __construct() {
		$this->id                 = 'ayopay_qris';
		$this->method_title       = __( 'Ayopay - QRIS', 'ayopay-payment-gateway' );
		$this->method_description = __( 'Accept QRIS payments (BNC, NOBU, BSS) directly on your checkout page with instant QR code display.', 'ayopay-payment-gateway' );

		$this->init_gateway();
		$this->has_fields = true;
	}

	public function init_form_fields(): void {
		$this->form_fields = array(
			'enabled'        => array(
				'title'   => __( 'Enable/Disable', 'ayopay-payment-gateway' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable Ayopay QRIS', 'ayopay-payment-gateway' ),
				'default' => 'yes',
			),
			'title'          => array(
				'title'   => __( 'Title', 'ayopay-payment-gateway' ),
				'type'    => 'text',
				'default' => __( 'QRIS (GoPay, OVO, DANA, ShopeePay, Mobile Banking)', 'ayopay-payment-gateway' ),
			),
			'description'    => array(
				'title'   => __( 'Description', 'ayopay-payment-gateway' ),
				'type'    => 'textarea',
				'default' => __( 'Scan QRIS menggunakan aplikasi e-wallet atau mobile banking favorit Anda.', 'ayopay-payment-gateway' ),
			),
			'channel'        => array(
				'title'   => __( 'QRIS Provider Channel', 'ayopay-payment-gateway' ),
				'type'    => 'select',
				'options' => Ayopay_Channels::get_qris_channels(),
				'default' => 'BNC_QRIS',
			),
			'sub_merchant_id' => array(
				'title'       => __( 'Sub-Merchant ID (Optional)', 'ayopay-payment-gateway' ),
				'type'        => 'text',
				'description' => __( 'Optional MID if using sub-merchant.', 'ayopay-payment-gateway' ),
			),
			'shop_id'        => array(
				'title'       => __( 'Shop ID (Optional)', 'ayopay-payment-gateway' ),
				'type'        => 'text',
				'description' => __( 'Optional ShopID under Sub-Merchant ID.', 'ayopay-payment-gateway' ),
			),
			'expiry_minutes' => array(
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

	/**
	 * Generate QRIS and redirect to thank-you page showing QR code.
	 *
	 * @param int $order_id Order ID.
	 * @return array
	 */
	public function process_payment( $order_id ): array {
		$order       = wc_get_order( $order_id );
		$partner_ref = $this->generate_partner_ref( $order );
		$channel     = $this->get_option( 'channel', 'BNC_QRIS' );

		$additional_info = array( 'channel' => $channel );
		$sub_mid         = trim( (string) $this->get_option( 'sub_merchant_id', '' ) );
		$shop_id         = trim( (string) $this->get_option( 'shop_id', '' ) );
		if ( $sub_mid ) {
			$additional_info['subMerchantId'] = $sub_mid;
		}
		if ( $shop_id ) {
			$additional_info['shopId'] = $shop_id;
		}

		$payload = array(
			'partnerReferenceNo' => $partner_ref,
			'amount'             => array(
				'currency' => $this->get_currency( $order ),
				'value'    => $this->format_amount( $order ),
			),
			'validUpTo'          => $this->get_expiry_timestamp(),
			'additionalInfo'     => $additional_info,
			'urlParams'          => array(
				array(
					'type' => 'NOTIFICATION',
					'url'  => Ayopay_Webhook::get_callback_url(),
				),
			),
		);

		$response = $this->get_client()->generate_qris( $payload );

		if ( is_wp_error( $response ) ) {
			wc_add_notice( $response->get_error_message(), 'error' );
			return array( 'result' => 'failure' );
		}

		if ( ! Ayopay_Client::is_success( $response ) || empty( $response['qrContent'] ) ) {
			$msg = $response['responseMessage'] ?? __( 'Failed to generate QRIS code.', 'ayopay-payment-gateway' );
			wc_add_notice( $msg, 'error' );
			return array( 'result' => 'failure' );
		}

		$order->update_meta_data( '_ayopay_partner_ref', $partner_ref );
		$order->update_meta_data( '_ayopay_channel', $channel );
		$order->update_meta_data( '_ayopay_qr_content', (string) $response['qrContent'] );
		$order->update_meta_data( '_ayopay_expiry_date', sanitize_text_field( $response['expiredDate'] ?? '' ) );
		$order->update_status( 'on-hold', __( 'Awaiting QRIS payment.', 'ayopay-payment-gateway' ) );
		$order->save();

		WC()->cart->empty_cart();

		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
	}

	/**
	 * Display QRIS code and auto-polling status on order-received page.
	 *
	 * @param WC_Order $order Order object.
	 */
	protected function render_payment_instructions( WC_Order $order ): void {
		$qr_content = (string) $order->get_meta( '_ayopay_qr_content' );
		if ( empty( $qr_content ) ) {
			return;
		}
		?>
		<div class="ayopay-instructions-box" data-ayopay-order-id="<?php echo esc_attr( $order->get_id() ); ?>" data-ayopay-order-key="<?php echo esc_attr( $order->get_order_key() ); ?>" data-ayopay-paid="<?php echo $order->is_paid() ? '1' : '0'; ?>">
			<h3><?php esc_html_e( 'Pembayaran QRIS', 'ayopay-payment-gateway' ); ?></h3>
			<?php if ( $order->is_paid() ) : ?>
				<p class="ayopay-status-paid"><?php esc_html_e( 'Pembayaran QRIS telah berhasil dikonfirmasi.', 'ayopay-payment-gateway' ); ?></p>
			<?php else : ?>
				<p><?php esc_html_e( 'Silakan scan kode QRIS di bawah ini menggunakan aplikasi e-wallet atau mobile banking Anda:', 'ayopay-payment-gateway' ); ?></p>
				<div class="ayopay-qr-wrapper" data-qr-content="<?php echo esc_attr( $qr_content ); ?>"></div>
				<p class="ayopay-poll-status"><?php esc_html_e( 'Menunggu konfirmasi pembayaran otomatis...', 'ayopay-payment-gateway' ); ?></p>
				<button type="button" class="button ayopay-check-status-btn"><?php esc_html_e( 'Cek Status Pembayaran', 'ayopay-payment-gateway' ); ?></button>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Sync QRIS status via /v1.0/qr/qr-mpm-query.
	 *
	 * @param WC_Order $order Order object.
	 * @return bool
	 */
	public function sync_order_status( WC_Order $order ): bool {
		$partner_ref = (string) $order->get_meta( '_ayopay_partner_ref' );
		$channel     = (string) $order->get_meta( '_ayopay_channel' ) ?: $this->get_option( 'channel', 'BNC_QRIS' );
		if ( ! $partner_ref ) {
			return false;
		}

		$res = $this->get_client()->query_qris( $partner_ref, $channel );
		if ( is_wp_error( $res ) || ! Ayopay_Client::is_success( $res ) || empty( $res['latestTransactionStatus'] ) ) {
			return false;
		}

		Ayopay_Webhook::apply_transaction_status(
			$order,
			(string) $res['latestTransactionStatus'],
			(string) ( $res['originalReferenceNo'] ?? '' ),
			$res
		);
		return true;
	}
}
