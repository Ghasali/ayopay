<?php

defined( 'ABSPATH' ) || exit;

class Ayopay_Webhook {

	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_rest_routes' ) );
		add_action( 'woocommerce_api_ayopay_notify', array( __CLASS__, 'handle_wc_api_callback' ) );
		add_action( 'wp_ajax_ayopay_check_order_status', array( __CLASS__, 'ajax_check_order_status' ) );
		add_action( 'wp_ajax_nopriv_ayopay_check_order_status', array( __CLASS__, 'ajax_check_order_status' ) );
	}

	public static function get_callback_url(): string {
		return rest_url( 'ayopay/v1/notify' );
	}

	public static function register_rest_routes(): void {
		register_rest_route( 'ayopay/v1', '/notify', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'handle_rest_callback' ),
			'permission_callback' => '__return_true',
		) );
	}

	public static function handle_rest_callback( WP_REST_Request $request ): WP_REST_Response {
		$raw_body  = $request->get_body();
		$signature = (string) $request->get_header( 'x-signature' );
		$timestamp = (string) $request->get_header( 'x-timestamp' );
		$url_path  = (string) wp_parse_url( self::get_callback_url(), PHP_URL_PATH );

		$result = self::process_callback( $raw_body, $signature, $timestamp, $url_path );
		return new WP_REST_Response( $result['body'], $result['status'] );
	}

	public static function handle_wc_api_callback(): void {
		$raw_body  = (string) file_get_contents( 'php://input' );
		$signature = isset( $_SERVER['HTTP_X_SIGNATURE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_SIGNATURE'] ) ) : '';
		$timestamp = isset( $_SERVER['HTTP_X_TIMESTAMP'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_TIMESTAMP'] ) ) : '';
		$url_path  = isset( $_SERVER['REQUEST_URI'] )
			? (string) wp_parse_url( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH )
			: '/';

		$result = self::process_callback( $raw_body, $signature, $timestamp, $url_path );
		status_header( $result['status'] );
		header( 'Content-Type: application/json; charset=utf-8' );
		echo wp_json_encode( $result['body'] );
		exit;
	}

	public static function process_callback( string $raw_body, string $signature, string $timestamp, string $url_path ): array {
		$settings   = get_option( 'ayopay_settings', array() );
		$is_prod    = isset( $settings['environment'] ) && 'production' === $settings['environment'];
		$public_key = trim( (string) ( $is_prod ? ( $settings['prod_public_key'] ?? '' ) : ( $settings['sandbox_public_key'] ?? '' ) ) );

		Ayopay_Logger::log( 'Incoming callback', 'debug', array(
			'url_path' => $url_path,
			'body'     => json_decode( $raw_body, true ),
		) );

		if ( '' !== $public_key ) {
			$verified = Ayopay_Signature::verify_callback( 'POST', $url_path, $raw_body, $timestamp, $signature, $public_key );

			// Some reverse proxies or subdirectory installs alter REQUEST_URI vs rest_url() path.
			if ( ! $verified && isset( $_SERVER['REQUEST_URI'] ) ) {
				$req_path = (string) wp_parse_url( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH );
				if ( $req_path && $req_path !== $url_path ) {
					$verified = Ayopay_Signature::verify_callback( 'POST', $req_path, $raw_body, $timestamp, $signature, $public_key );
				}
			}

			if ( ! $verified ) {
				Ayopay_Logger::log( 'Callback signature verification failed.', 'error' );
				return array(
					'status' => 401,
					'body'   => array( 'responseCode' => '4017300', 'responseMessage' => 'Signature invalid' ),
				);
			}
		} else {
			Ayopay_Logger::log( 'Ayolinx Public Key not set; skipping signature check.', 'warning' );
		}

		$data = json_decode( $raw_body, true );
		if ( ! is_array( $data ) ) {
			return array(
				'status' => 400,
				'body'   => array( 'responseCode' => '4005401', 'responseMessage' => 'Invalid JSON payload' ),
			);
		}

		$partner_ref = isset( $data['originalPartnerReferenceNo'] ) ? sanitize_text_field( (string) $data['originalPartnerReferenceNo'] ) : '';
		$ayolinx_ref = isset( $data['originalReferenceNo'] ) ? sanitize_text_field( (string) $data['originalReferenceNo'] ) : '';
		$status_code = isset( $data['latestTransactionStatus'] ) ? sanitize_text_field( (string) $data['latestTransactionStatus'] ) : '';

		if ( '' === $partner_ref ) {
			return array(
				'status' => 400,
				'body'   => array( 'responseCode' => '4007302', 'responseMessage' => 'Missing originalPartnerReferenceNo' ),
			);
		}

		$order = self::find_order_by_partner_ref( $partner_ref );
		if ( ! $order ) {
			Ayopay_Logger::log( "Order not found for partnerReferenceNo: {$partner_ref}", 'error' );
			return array(
				'status' => 404,
				'body'   => array( 'responseCode' => '4040001', 'responseMessage' => 'Order not found' ),
			);
		}

		self::apply_transaction_status( $order, $status_code, $ayolinx_ref, $data );

		return array(
			'status' => 200,
			'body'   => array( 'responseCode' => '2005600', 'responseMessage' => 'Successful' ),
		);
	}

	/**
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

		if ( preg_match( '/^AYO-(\d+)-/', $partner_ref, $matches ) ) {
			$order = wc_get_order( (int) $matches[1] );
			if ( $order ) {
				return $order;
			}
		}

		return false;
	}

	/**
	 * Map Ayolinx latestTransactionStatus (00=Success, 01-03=Pending, 04=Refunded, 05=Canceled, 06=Failed).
	 */
	public static function apply_transaction_status( WC_Order $order, string $status_code, string $ayolinx_ref = '', array $payload = array() ): void {
		if ( '' !== $ayolinx_ref ) {
			$order->update_meta_data( '_ayopay_reference_no', $ayolinx_ref );
		}
		if ( '' !== $status_code ) {
			$order->update_meta_data( '_ayopay_tx_status', $status_code );
		}
		if ( ! empty( $payload['finishedTime'] ) ) {
			$order->update_meta_data( '_ayopay_finished_time', sanitize_text_field( (string) $payload['finishedTime'] ) );
		}

		switch ( $status_code ) {
			case '00':
				if ( ! $order->is_paid() ) {
					$order->payment_complete( $ayolinx_ref );
					$order->add_order_note( sprintf( __( 'Ayolinx payment confirmed (Reference: %s).', 'ayopay-payment-gateway' ), $ayolinx_ref ?: '-' ) );
				}
				break;
			case '01':
			case '02':
			case '03':
				if ( ! $order->is_paid() && 'on-hold' !== $order->get_status() ) {
					$order->update_status( 'on-hold', sprintf( __( 'Ayolinx payment awaiting completion (Status: %s).', 'ayopay-payment-gateway' ), $status_code ) );
				}
				break;
			case '04':
				if ( 'refunded' !== $order->get_status() ) {
					$order->update_status( 'refunded', __( 'Ayolinx transaction refunded.', 'ayopay-payment-gateway' ) );
				}
				break;
			case '05':
				if ( ! $order->is_paid() && 'cancelled' !== $order->get_status() ) {
					$order->update_status( 'cancelled', __( 'Ayolinx transaction cancelled.', 'ayopay-payment-gateway' ) );
				}
				break;
			case '06':
				if ( ! $order->is_paid() && 'failed' !== $order->get_status() ) {
					$order->update_status( 'failed', __( 'Ayolinx transaction failed.', 'ayopay-payment-gateway' ) );
				}
				break;
		}

		$order->save();
	}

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
