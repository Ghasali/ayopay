<?php
/**
 * Ayopay Virtual Account Gateway (/v1.0/transfer-va/create-va, inquiry-va).
 */

defined( 'ABSPATH' ) || exit;

class Ayopay_Gateway_VA extends Ayopay_Gateway_Base {

	public function __construct() {
		$this->id                 = 'ayopay_va';
		$this->method_title       = __( 'Ayopay - Virtual Account', 'ayopay-payment-gateway' );
		$this->method_description = __( 'Accept Bank Transfer via Virtual Account (BCA, BNI, BRI, Mandiri, CIMB Niaga, BSS).', 'ayopay-payment-gateway' );

		$this->init_gateway();
		$this->has_fields = true;
	}

	public function init_form_fields(): void {
		$this->form_fields = array(
			'enabled'        => array(
				'title'   => __( 'Enable/Disable', 'ayopay-payment-gateway' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable Ayopay Virtual Account', 'ayopay-payment-gateway' ),
				'default' => 'yes',
			),
			'title'          => array(
				'title'   => __( 'Title', 'ayopay-payment-gateway' ),
				'type'    => 'text',
				'default' => __( 'Virtual Account (BCA, BNI, BRI, Mandiri, CIMB, BSS)', 'ayopay-payment-gateway' ),
			),
			'description'    => array(
				'title'   => __( 'Description', 'ayopay-payment-gateway' ),
				'type'    => 'textarea',
				'default' => __( 'Pilih bank tujuan untuk mendapatkan nomor Virtual Account.', 'ayopay-payment-gateway' ),
			),
			'channels'       => array(
				'title'   => __( 'Enabled VA Banks', 'ayopay-payment-gateway' ),
				'type'    => 'multiselect',
				'class'   => 'wc-enhanced-select',
				'options' => Ayopay_Channels::get_va_channels(),
				'default' => array_keys( Ayopay_Channels::get_va_channels() ),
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
		$all     = Ayopay_Channels::get_va_channels();
		$enabled = (array) $this->get_option( 'channels', array_keys( $all ) );
		$options = array_intersect_key( $all, array_flip( $enabled ) );
		$this->render_channel_selector( $options, 'ayopay_va_channel' );
	}

	public function validate_fields(): bool {
		$channel = isset( $_POST['ayopay_va_channel'] ) ? sanitize_text_field( wp_unslash( $_POST['ayopay_va_channel'] ) ) : '';
		$allowed = (array) $this->get_option( 'channels', array_keys( Ayopay_Channels::get_va_channels() ) );
		if ( empty( $channel ) || ! in_array( $channel, $allowed, true ) ) {
			wc_add_notice( __( 'Silakan pilih bank Virtual Account terlebih dahulu.', 'ayopay-payment-gateway' ), 'error' );
			return false;
		}
		return true;
	}

	/**
	 * Create Virtual Account via /v1.0/transfer-va/create-va.
	 *
	 * @param int $order_id Order ID.
	 * @return array
	 */
	public function process_payment( $order_id ): array {
		$order       = wc_get_order( $order_id );
		$channel     = isset( $_POST['ayopay_va_channel'] ) ? sanitize_text_field( wp_unslash( $_POST['ayopay_va_channel'] ) ) : 'VIRTUAL_ACCOUNT_BNI';
		$partner_ref = 'AYOVA' . $order->get_id() . gmdate( 'His' );
		$client      = $this->get_client();
		$customer_no = $client->get_customer_no();

		if ( empty( $customer_no ) ) {
			wc_add_notice( __( 'Ayolinx Customer No is not configured in Ayopay Settings.', 'ayopay-payment-gateway' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$partner_service_id = Ayopay_Channels::get_va_partner_service_id(
			$channel,
			$client->get_environment(),
			$customer_no,
			'C'
		);

		$payload = array(
			'partnerServiceId'      => $partner_service_id,
			'customerNo'            => $customer_no,
			'virtualAccountName'    => substr( trim( $order->get_formatted_billing_full_name() ) ?: 'Customer', 0, 255 ),
			'trxId'                 => substr( $partner_ref, 0, 30 ),
			'virtualAccountTrxType' => 'C',
			'expiredDate'           => $this->get_expiry_timestamp(),
			'totalAmount'           => array(
				'value'    => $this->format_amount( $order ),
				'currency' => $this->get_currency( $order ),
			),
			'additionalInfo'        => array(
				'channel' => $channel,
			),
			'urlParams'             => array(
				array(
					'type' => 'NOTIFICATION',
					'url'  => Ayopay_Webhook::get_callback_url(),
				),
			),
		);

		$response = $client->create_va( $payload );

		if ( is_wp_error( $response ) ) {
			wc_add_notice( $response->get_error_message(), 'error' );
			return array( 'result' => 'failure' );
		}

		$va_data = $response['virtualAccountData'] ?? array();
		if ( ! Ayopay_Client::is_success( $response ) || empty( $va_data['virtualAccountNo'] ) ) {
			$msg = $response['responseMessage'] ?? __( 'Failed to create Virtual Account.', 'ayopay-payment-gateway' );
			wc_add_notice( $msg, 'error' );
			return array( 'result' => 'failure' );
		}

		$order->update_meta_data( '_ayopay_partner_ref', $payload['trxId'] );
		$order->update_meta_data( '_ayopay_channel', $channel );
		$order->update_meta_data( '_ayopay_va_number', sanitize_text_field( (string) $va_data['virtualAccountNo'] ) );
		$order->update_meta_data( '_ayopay_expiry_date', sanitize_text_field( (string) ( $va_data['expiredDate'] ?? $payload['expiredDate'] ) ) );
		$order->update_status( 'on-hold', sprintf( __( 'Awaiting Virtual Account payment (%s).', 'ayopay-payment-gateway' ), $channel ) );
		$order->save();

		WC()->cart->empty_cart();

		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
	}

	/**
	 * Display Virtual Account number & copy button.
	 *
	 * @param WC_Order $order Order object.
	 */
	protected function render_payment_instructions( WC_Order $order ): void {
		$va_no   = (string) $order->get_meta( '_ayopay_va_number' );
		$channel = (string) $order->get_meta( '_ayopay_channel' );
		$expiry  = (string) $order->get_meta( '_ayopay_expiry_date' );
		$banks   = Ayopay_Channels::get_va_channels();
		$label   = $banks[ $channel ] ?? $channel;

		if ( empty( $va_no ) ) {
			return;
		}
		?>
		<div class="ayopay-instructions-box" data-ayopay-order-id="<?php echo esc_attr( $order->get_id() ); ?>" data-ayopay-order-key="<?php echo esc_attr( $order->get_order_key() ); ?>" data-ayopay-paid="<?php echo $order->is_paid() ? '1' : '0'; ?>">
			<h3><?php echo esc_html( $label ); ?></h3>
			<?php if ( $order->is_paid() ) : ?>
				<p class="ayopay-status-paid"><?php esc_html_e( 'Pembayaran Virtual Account telah diterima.', 'ayopay-payment-gateway' ); ?></p>
			<?php else : ?>
				<p><?php esc_html_e( 'Silakan transfer sesuai nominal tagihan ke nomor Virtual Account berikut:', 'ayopay-payment-gateway' ); ?></p>
				<div class="ayopay-code-row">
					<code class="ayopay-code-value"><?php echo esc_html( $va_no ); ?></code>
					<button type="button" class="button ayopay-copy-btn" data-copy-text="<?php echo esc_attr( $va_no ); ?>"><?php esc_html_e( 'Salin', 'ayopay-payment-gateway' ); ?></button>
				</div>
				<?php if ( $expiry ) : ?>
					<p class="ayopay-expiry"><?php echo esc_html( sprintf( __( 'Berlaku hingga: %s', 'ayopay-payment-gateway' ), $expiry ) ); ?></p>
				<?php endif; ?>
				<button type="button" class="button ayopay-check-status-btn"><?php esc_html_e( 'Cek Status Pembayaran', 'ayopay-payment-gateway' ); ?></button>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Sync VA status via /v1.0/transfer-va/inquiry-va.
	 *
	 * @param WC_Order $order Order object.
	 * @return bool
	 */
	public function sync_order_status( WC_Order $order ): bool {
		$partner_ref = (string) $order->get_meta( '_ayopay_partner_ref' );
		$channel     = (string) $order->get_meta( '_ayopay_channel' );
		if ( ! $partner_ref || ! $channel ) {
			return false;
		}

		$res = $this->get_client()->inquiry_va( $partner_ref, $channel );
		if ( is_wp_error( $res ) || ! Ayopay_Client::is_success( $res ) ) {
			return false;
		}

		$va_data = $res['virtualAccountData'] ?? array();
		if ( empty( $va_data['latestTransactionStatus'] ) ) {
			return false;
		}

		Ayopay_Webhook::apply_transaction_status(
			$order,
			(string) $va_data['latestTransactionStatus'],
			(string) ( $va_data['originalReferenceNo'] ?? '' ),
			$va_data
		);
		return true;
	}
}
