<?php
/**
 * Ayolinx Webhook / Asynchronous Callback Handler.
 */

defined( 'ABSPATH' ) || exit;

class Ayopay_Webhook {

	/**
	 * Register REST API route, WC-API hook, and frontend AJAX polling endpoint.
	 */
	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_rest_routes' ) );
		add_action( 'woocommerce_api_ayopay_notify', array( __CLASS__, 'handle_wc_api_callback' ) );
		add_action( 'wp_ajax_ayopay_check_order_status', array( __CLASS__, 'ajax_check_order_status' ) );
		add_action( 'wp_ajax_nopriv_ayopay_check_order_status', array( __CLASS__, 'ajax_check_order_status' ) );
	}

	/**
	 * Return the primary callback URL for Ayolinx urlParams.
	 *
	 * @return string
	 */
	public static function get_callback_url(): string {
		return rest_url( 'ayopay/v1/notify' );
	}

	/**
	 * Register REST endpoint: POST /wp-json/ayopay/v1/notify.
	 */
	public static function register_rest_routes(): void {
		register_rest_route( 'ayopay/v1', '/notify', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'handle_rest_callback' ),
			'permission_callback' => '__return_true',
		) );
	}

	/**
	 * Handle REST API callback.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response
	 */
	public static function handle_rest_callback( WP_REST_Request $request ): WP_REST_Response {
		$raw_body  = $request->get_body();
		$signature = (string) $request->get_header( 'x-signature' );
		$timestamp = (string) $request->get_header( 'x-timestamp' );
		$url_path  = (string) wp_parse_url( self::get_callback_url(), PHP_URL_PATH );

		$result = self::process_callback( $raw_body, $signature, $timestamp, $url_path );
		return new WP_REST_Response( $result['body'], $result['status'] );
	}

	/**
	 * Handle legacy WC-API callback (?wc-api=ayopay_notify).
	 */
	public static function handle_wc_api_callback(): void {
		$raw_body  = (string) file_get_contents( 'php://input' );
		$signature = isset( $_SERVER['HTTP_X_SIGNATURE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_SIGNATURE'] ) ) : '';
		$timestamp = isset( $_SERVER['HTTP_X_TIMESTAMP'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_TIMESTAMP'] ) ) : '';
		$url_path  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : '/';

		$result = self::process_callback( $raw_body, $signature, $timestamp, $url_path );
		status_header( $result['status'] );
		header( 'Content-Type: application/json; charset=utf-8' );
		echo wp_json_encode( $result['body'] );
		exit;
	}

	/**
	 * Core callback processor.
	 *
	 * @param string $raw_body  Raw JSON body.
	 * @param string $signature X-SIGNATURE header.
	 * @param string $timestamp X-TIMESTAMP header.
	 * @param string $url_path  Callback route path.
	 * @return array{status: int, body: array}
	 */
	public static function process_callback( string $raw_body, string $signature, string $timestamp, string $url_path ): array {
		$settings   = get_option( 'ayopay_settings', array() );
		$env        = ( isset( $settings['environment'] ) && 'production' === $settings['environment'] ) ? 'production' : 'sandbox';
		$public_key = 'production' === $env
			? ( $settings['prod_public_key'] ?? '' )
			: ( $settings['sandbox_public_key'] ?? '' );

		Ayopay_Logger::log( 'Incoming Ayolinx callback', 'debug', array(
			'url_path' => $url_path,
			'body'     => json_decode( $raw_body, true ),
		) );

		if ( ! empty( trim( (string) $public_key ) ) ) {
			$verified = Ayopay_Signature::verify_callback( 'POST', $url_path, $raw_body, $timestamp, $signature, (string) $public_key );
			if ( ! $verified && isset( $_SERVER['REQUEST_URI'] ) ) {
				// Fallback to exact REQUEST_URI path in case of subdirectory / rewrite differences.
				$req_path = (string) wp_parse_url( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH );
				if ( $req_path && $req_path !== $url_path ) {
					$verified = Ayopay_Signature::verify_callback( 'POST', $req_path, $raw_body, $timestamp, $signature, (string) $public_key );
				}
			}

			if ( ! $verified ) {
				Ayopay_Logger::log( 'Ayolinx callback signature verification failed.', 'error' );
				return array(
					'status' => 401,
					'body'   => array(
						'responseCode'    => '4017300',
						'responseMessage' => 'Signature invalid',
					),
				);
			}
		} else {
			Ayopay_Logger::log( 'Ayolinx Public Key is empty; skipping callback signature verification.', 'warning' );
		}

		$data = json_decode( $raw_body, true );
		if ( ! is_array( $data ) ) {
			return array(
				'status' => 400,
				'body'   => array(
					'responseCode'    => '4005401',
					'responseMessage' => 'Invalid JSON payload',
				),
			);
		}

		$partner_ref = isset( $data['originalPartnerReferenceNo'] ) ? sanitize_text_field( (string) $data['originalPartnerReferenceNo'] ) : '';
		$ayolinx_ref = isset( $data['originalReferenceNo'] ) ? sanitize_text_field( (string) $data['originalReferenceNo'] ) : '';
		$status_code = isset( $data['latestTransactionStatus'] ) ? sanitize_text_field( (string) $data['latestTransactionStatus'] ) : '';

		if ( empty( $partner_ref ) ) {
			return array(
				'status' => 400,
				'body'   => array(
					'responseCode'    => '4007302',
					'responseMessage' => 'Missing originalPartnerReferenceNo',
				),
			);
		}

		$order = self::find_order_by_partner_ref( $partner_ref );
		if ( ! $order ) {
			Ayopay_Logger::log( "Order not found for partnerReferenceNo: {$partner_ref}", 'error' );
			return array(
				'status' => 404,
				'body'   => array(
					'responseCode'    => '4040001',
					'responseMessage' => 'Order not found',
				),
			);
		}

		self::apply_transaction_status( $order, $status_code, $ayolinx_ref, $data );

		return array(
			'status' => 200,
			'body'   => array(
				'responseCode'    => '2005600',
				'responseMessage' => 'Successful',
			),
		);
	}

	/**
	 * Locate WooCommerce order by Ayolinx partnerReferenceNo.
	 *
	 * @param string $partner_ref Partner reference no.
	 * @return WC_Order|false
	 */
	public static function find_order_by_partner_ref( string $partner_ref ) {
		$orders = wc_get_orders( array(
			'limit'      => 1,
			'meta_key'   => '_ayopay_partner_ref',
			'meta_value' => $partner_ref,
		) );

		if ( ! empty( $orders ) ) {
			return $orders[0];
		}

		// Fallback if partnerReferenceNo starts with order ID (e.g. AYO-123-timestamp).
		if ( preg_match( '/^AYO-(\d+)-/', $partner_ref, $matches ) ) {
			$order = wc_get_order( (int) $matches[1] );
			if ( $order ) {
				return $order;
			}
		}

		return false;
	}

	/**
	 * Map Ayolinx latestTransactionStatus to WooCommerce order status.
	 *
	 * Codes:
	 * 00 = Success
	 * 01 = Initiated, 02 = Paying, 03 = Pending
	 * 04 = Refunded
	 * 05 = Canceled
	 * 06 = Failed
	 *
	 * @param WC_Order $order       WooCommerce order.
	 * @param string   $status_code Ayolinx status code.
	 * @param string   $ayolinx_ref Ayolinx reference no.
	 * @param array    $payload     Full payload for metadata.
	 */
	public static function apply_transaction_status( WC_Order $order, string $status_code, string $ayolinx_ref = '', array $payload = array() ): void {
		if ( $ayolinx_ref ) {
			$order->update_meta_data( '_ayopay_reference_no', $ayolinx_ref );
		}
		if ( $status_code ) {
			$order->update_meta_data( '_ayopay_tx_status', $status_code );
		}
		if ( ! empty( $payload['finishedTime'] ) ) {
			$order->update_meta_data( '_ayopay_finished_time', sanitize_text_field( (string) $payload['finishedTime'] ) );
		}

		switch ( $status_code ) {
			case '00':
				if ( ! $order->is_paid() ) {
					$order->payment_complete( $ayolinx_ref );
					$order->add_order_note(
						sprintf(
							/* translators: %s: Ayolinx reference number */
							__( 'Ayolinx payment confirmed (Status: 00 Success). Reference: %s', 'ayopay-payment-gateway' ),
							$ayolinx_ref ?: '-'
						)
					);
				}
				break;

			case '01':
			case '02':
			case '03':
				if ( ! $order->is_paid() && 'on-hold' !== $order->get_status() ) {
					$order->update_status(
						'on-hold',
						sprintf(
							/* translators: %s: Ayolinx status code */
							__( 'Ayolinx payment is awaiting completion (Status: %s).', 'ayopay-payment-gateway' ),
							$status_code
						)
					);
				}
				break;

			case '04':
				if ( 'refunded' !== $order->get_status() ) {
					$order->update_status( 'refunded', __( 'Ayolinx transaction refunded (Status: 04).', 'ayopay-payment-gateway' ) );
				}
				break;

			case '05':
				if ( ! $order->is_paid() && 'cancelled' !== $order->get_status() ) {
					$order->update_status( 'cancelled', __( 'Ayolinx transaction cancelled (Status: 05).', 'ayopay-payment-gateway' ) );
				}
				break;

			case '06':
				if ( ! $order->is_paid() && 'failed' !== $order->get_status() ) {
					$order->update_status( 'failed', __( 'Ayolinx transaction failed (Status: 06).', 'ayopay-payment-gateway' ) );
				}
				break;
		}

		$order->save();
	}

	/**
	 * AJAX handler for order-received page auto-polling.
	 */
	public static function ajax_check_order_status(): void {
		check_ajax_referer( 'ayopay_status_check', 'nonce' );

		$order_id  = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$order_key = isset( $_POST['order_key'] ) ? sanitize_text_field( wp_unslash( $_POST['order_key'] ) ) : '';

		$order = wc_get_order( $order_id );
		if ( ! $order || $order->get_order_key() !== $order_key ) {
			wp_send_json_error( array( 'message' => 'Invalid order.' ), 403 );
		}

		if ( ! $order->is_paid() ) {
			$gateway = wc_get_payment_gateway_by_order( $order );
			if ( $gateway instanceof Ayopay_Gateway_Base ) {
				$gateway->sync_order_status( $order );
				$order = wc_get_order( $order_id );
			}
		}

		wp_send_json_success( array(
			'paid'   => $order->is_paid(),
			'status' => $order->get_status(),
		) );
	}
}
