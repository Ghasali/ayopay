<?php
/**
 * Ayopay E-Wallet Gateway (/direct-debit/core/v1/debit/payment-host-to-host, status).
 */

defined( 'ABSPATH' ) || exit;

class Ayopay_Gateway_Ewallet extends Ayopay_Gateway_Base {

	public function __construct() {
		$this->id                 = 'ayopay_ewallet';
		$this->method_title       = __( 'Ayopay - E-Wallet (DANA)', 'ayopay-payment-gateway' );
		$this->method_description = __( 'Accept E-Wallet payments via DANA SNAP (redirect to DANA payment page).', 'ayopay-payment-gateway' );

		$this->init_gateway();
		$this->has_fields = true;
	}

	public function init_form_fields(): void {
		$this->form_fields = array(
			'enabled'           => array(
				'title'   => __( 'Enable/Disable', 'ayopay-payment-gateway' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable Ayopay E-Wallet (DANA)', 'ayopay-payment-gateway' ),
				'default' => 'yes',
			),
			'title'             => array(
				'title'   => __( 'Title', 'ayopay-payment-gateway' ),
				'type'    => 'text',
				'default' => __( 'E-Wallet (DANA)', 'ayopay-payment-gateway' ),
			),
			'description'       => array(
				'title'   => __( 'Description', 'ayopay-payment-gateway' ),
				'type'    => 'textarea',
				'default' => __( 'Anda akan diarahkan ke halaman DANA untuk menyelesaikan pembayaran.', 'ayopay-payment-gateway' ),
			),
			'sub_merchant_id'   => array(
				'title' => __( 'Sub-Merchant ID (Optional)', 'ayopay-payment-gateway' ),
				'type'  => 'text',
			),
			'external_store_id' => array(
				'title' => __( 'External Store ID (Optional)', 'ayopay-payment-gateway' ),
				'type'  => 'text',
			),
			'expiry_minutes'    => array(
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
		$this->render_channel_selector( Ayopay_Channels::get_ewallet_channels(), 'ayopay_ewallet_channel', 'EMONEY_DANA_SNAP' );
	}

	/**
	 * Process E-Wallet payment and redirect to webRedirectUrl.
	 *
	 * @param int $order_id Order ID.
	 * @return array
	 */
	public function process_payment( $order_id ): array {
		$order       = wc_get_order( $order_id );
		$partner_ref = $this->generate_partner_ref( $order );
		$channel     = isset( $_POST['ayopay_ewallet_channel'] )
			? sanitize_text_field( wp_unslash( $_POST['ayopay_ewallet_channel'] ) )
			: 'EMONEY_DANA_SNAP';

		$payload = array(
			'partnerReferenceNo' => $partner_ref,
			'validUpTo'          => $this->get_expiry_timestamp(),
			'amount'             => array(
				'currency' => $this->get_currency( $order ),
				'value'    => $this->format_amount( $order ),
			),
			'urlParams'          => array(
				array(
					'type' => 'PAY_RETURN',
					'url'  => $this->get_return_url( $order ),
				),
				array(
					'type' => 'NOTIFICATION',
					'url'  => Ayopay_Webhook::get_callback_url(),
				),
			),
			'additionalInfo'     => array(
				'channel' => $channel,
			),
			'orderTitle'         => sprintf( 'Order #%s', $order->get_order_number() ),
		);

		$sub_mid   = trim( (string) $this->get_option( 'sub_merchant_id', '' ) );
		$store_id  = trim( (string) $this->get_option( 'external_store_id', '' ) );
		if ( $sub_mid ) {
			$payload['subMerchantId'] = $sub_mid;
		}
		if ( $store_id ) {
			$payload['externalStoreId'] = $store_id;
		}

		$response = $this->get_client()->create_ewallet( $payload );

		if ( is_wp_error( $response ) ) {
			wc_add_notice( $response->get_error_message(), 'error' );
			return array( 'result' => 'failure' );
		}

		if ( ! Ayopay_Client::is_success( $response ) || empty( $response['webRedirectUrl'] ) ) {
			$msg = $response['responseMessage'] ?? __( 'Failed to initiate E-Wallet payment.', 'ayopay-payment-gateway' );
			wc_add_notice( $msg, 'error' );
			return array( 'result' => 'failure' );
		}

		$order->update_meta_data( '_ayopay_partner_ref', $partner_ref );
		$order->update_meta_data( '_ayopay_channel', $channel );
		$order->update_meta_data( '_ayopay_payment_url', esc_url_raw( $response['webRedirectUrl'] ) );
		$order->update_status( 'pending', __( 'Awaiting E-Wallet payment.', 'ayopay-payment-gateway' ) );
		$order->save();

		WC()->cart->empty_cart();

		return array(
			'result'   => 'success',
			'redirect' => $response['webRedirectUrl'],
		);
	}

	/**
	 * Sync E-Wallet status via /direct-debit/core/v1/debit/status.
	 *
	 * @param WC_Order $order Order object.
	 * @return bool
	 */
	public function sync_order_status( WC_Order $order ): bool {
		$partner_ref = (string) $order->get_meta( '_ayopay_partner_ref' );
		$channel     = (string) $order->get_meta( '_ayopay_channel' ) ?: 'EMONEY_DANA_SNAP';
		if ( ! $partner_ref ) {
			return false;
		}

		$res = $this->get_client()->inquiry_ewallet( $partner_ref, $channel );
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
