<?php

defined( 'ABSPATH' ) || exit;

class Ayopay_Signature {

	/**
	 * RSA-SHA256 signature for /v1.0/access-token/b2b: base64(sign(clientKey|timestamp)).
	 *
	 * @return string|WP_Error
	 */
	public static function sign_access_token( string $client_key, string $timestamp, string $private_key ) {
		$private_key = trim( $private_key );
		if ( '' === $private_key ) {
			return new WP_Error( 'ayopay_missing_private_key', __( 'Merchant Private Key is not configured.', 'ayopay-payment-gateway' ) );
		}

		$pkey = openssl_pkey_get_private( $private_key );
		if ( false === $pkey ) {
			return new WP_Error( 'ayopay_invalid_private_key', __( 'Invalid Merchant Private Key PEM format.', 'ayopay-payment-gateway' ) );
		}

		$signature = '';
		if ( ! openssl_sign( $client_key . '|' . $timestamp, $signature, $pkey, OPENSSL_ALGO_SHA256 ) ) {
			return new WP_Error( 'ayopay_sign_failed', __( 'Failed to sign access token request.', 'ayopay-payment-gateway' ) );
		}

		return base64_encode( $signature );
	}

	/**
	 * HMAC-SHA512 signature for Ayolinx API calls.
	 */
	public static function sign_request(
		string $method,
		string $url_path,
		string $access_token,
		string $raw_body,
		string $timestamp,
		string $client_secret
	): string {
		$payload = implode( ':', array(
			strtoupper( $method ),
			$url_path,
			$access_token,
			hash( 'sha256', $raw_body ),
			$timestamp,
		) );

		return base64_encode( hash_hmac( 'sha512', $payload, $client_secret, true ) );
	}

	/**
	 * Verify incoming Ayolinx callback RSA-SHA256 signature.
	 */
	public static function verify_callback(
		string $method,
		string $url_path,
		string $raw_body,
		string $timestamp,
		string $header_sign,
		string $public_key
	): bool {
		$public_key = trim( $public_key );
		if ( '' === $public_key || '' === $header_sign || '' === $timestamp ) {
			return false;
		}

		$decoded_sig = base64_decode( $header_sign, true );
		$pkey        = openssl_pkey_get_public( $public_key );
		if ( false === $decoded_sig || false === $pkey ) {
			return false;
		}

		$payload = implode( ':', array(
			strtoupper( $method ),
			$url_path,
			hash( 'sha256', $raw_body ),
			$timestamp,
		) );

		return 1 === openssl_verify( $payload, $decoded_sig, $pkey, OPENSSL_ALGO_SHA256 );
	}
}
