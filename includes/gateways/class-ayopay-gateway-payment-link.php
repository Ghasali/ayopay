<?php
/**
 * Ayopay Payment Link Gateway (/v1.0/payment-link/create).
 */

defined( 'ABSPATH' ) || exit;

class Ayopay_Gateway_Payment_Link extends Ayopay_Gateway_Base {

	public function __construct() {
		$this->id                 = 'ayopay_payment_link';
		$this->method_title       = __( 'Ayopay - Payment Link (All Channels)', 'ayopay-payment-gateway' );
		$this->method_description = __( 'Redirect customers to Ayolinx hosted Payment Link supporting QRIS, Virtual Account, E-Wallet, and Retail.', 'ayopay-payment-gateway' );

		$this->init_gateway();
	}

	public function init_form_fields(): void {
		$this->form_fields = array(
			'enabled'        => array(
				'title'   => __( 'Enable/Disable', 'ayopay-payment-gateway' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable Ayopay Payment Link', 'ayopay-payment-gateway' ),
				'default' => 'yes',
			),
			'title'          => array(
				'title'   => __( 'Title', 'ayopay-payment-gateway' ),
				'type'    => 'text',
				'default' => __( 'Ayopay Online Payment (QRIS, VA, E-Wallet, Retail)', 'ayopay-payment-gateway' ),
			),
			'description'    => array(
				'title'   => __( 'Description', 'ayopay-payment-gateway' ),
				'type'    => 'textarea',
				'default' => __( 'Bayar mudah menggunakan QRIS, Virtual Account, E-Wallet, atau Gerai Retail melalui Ayolinx.', 'ayopay-payment-gateway' ),
			),
			'channels'       => array(
				'title'   => __( 'Enabled Payment Link Channels', 'ayopay-payment-gateway' ),
				'type'    => 'multiselect',
				'class'   => 'wc-enhanced-select',
				'options' => Ayopay_Channels::get_all_channels(),
				'default' => array( 'BNC_QRIS', 'VIRTUAL_ACCOUNT_BCA', 'VIRTUAL_ACCOUNT_BNI', 'VIRTUAL_ACCOUNT_MANDIRI', 'EMONEY_DANA_SNAP' ),
			),
			'expiry_minutes' => array(
				'title'   => __( 'Expiry (Minutes)', 'ayopay-payment-gateway' ),
				'type'    => 'number',
				'default' => 60,
			),
		);
	}

	/**
	 * Process WooCommerce payment and redirect to Ayolinx Payment Link.
	 *
	 * @param int $order_id Order ID.
	 * @return array
	 */
	public function process_payment( $order_id ): array {
		$order       = wc_get_order( $order_id );
		$partner_ref = $this->generate_partner_ref( $order );
		$phone       = $this->normalize_phone( $order->get_billing_phone() );
		$channels    = (array) $this->get_option( 'channels', array( 'BNC_QRIS', 'VIRTUAL_ACCOUNT_BNI' ) );

		$items = array();
		foreach ( $order->get_items() as $item ) {
			$qty     = max( 1, (int) $item->get_quantity() );
			$price   = (string) round( (float) $item->get_total() / $qty );
			$items[] = array(
				'name'  => substr( $item->get_name(), 0, 100 ),
				'price' => $price,
				'qty'   => (string) $qty,
			);
		}
		if ( empty( $items ) ) {
			$items[] = array(
				'name'  => sprintf( 'Order #%s', $order->get_order_number() ),
				'price' => (string) round( (float) $order->get_total() ),
				'qty'   => '1',
			);
		}

		$payload = array(
			'partnerReferenceNo'             => $partner_ref,
			'customerName'                   => trim( $order->get_formatted_billing_full_name() ) ?: 'Customer',
			'customerEmail'                  => $order->get_billing_email() ?: 'customer@example.com',
			'customerPhoneNumber'            => $phone['number'],
			'customerPhoneNumberCountryCode' => $phone['country_code'],
			'listItem'                       => $items,
			'listPaymentChannel'             => array_values( $channels ),
			'description'                    => sprintf( 'WooCommerce Order #%s', $order->get_order_number() ),
			'expiryTime'                     => $this->get_expiry_timestamp(),
			'urlParams'                      => array(
				array(
					'type' => 'NOTIFICATION',
					'url'  => Ayopay_Webhook::get_callback_url(),
				),
				array(
					'type' => 'PAY_RETURN',
					'url'  => $this->get_return_url( $order ),
				),
			),
		);

		$response = $this->get_client()->create_payment_link( $payload );

		if ( is_wp_error( $response ) ) {
			wc_add_notice( $response->get_error_message(), 'error' );
			return array( 'result' => 'failure' );
		}

		if ( ! Ayopay_Client::is_success( $response ) || empty( $response['paymentLink'] ) ) {
			$msg = $response['responseMessage'] ?? __( 'Failed to create Ayolinx Payment Link.', 'ayopay-payment-gateway' );
			wc_add_notice( $msg, 'error' );
			return array( 'result' => 'failure' );
		}

		$order->update_meta_data( '_ayopay_partner_ref', $partner_ref );
		$order->update_meta_data( '_ayopay_payment_url', esc_url_raw( $response['paymentLink'] ) );
		$order->update_meta_data( '_ayopay_expiry_date', sanitize_text_field( $response['expiryDate'] ?? '' ) );
		$order->update_status( 'pending', __( 'Awaiting payment via Ayolinx Payment Link.', 'ayopay-payment-gateway' ) );
		$order->save();

		WC()->cart->empty_cart();

		return array(
			'result'   => 'success',
			'redirect' => $response['paymentLink'],
		);
	}
}
