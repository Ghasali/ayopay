<?php
/**
 * Ayolinx signature generation and verification utilities.
 */

defined( 'ABSPATH' ) || exit;

class Ayopay_Signature {

	/**
	 * Generate RSA-SHA256 signature for /v1.0/access-token/b2b.
	 *
	 * Formula: base64(RSA_SHA256($clientKey . '|' . $timestamp, $privateKey))
	 *
	 * @param string $client_key  X-CLIENT-KEY.
	 * @param string $timestamp   X-TIMESTAMP in yyyy-MM-ddTHH:mm:ss+07:00.
	 * @param string $private_key PEM private key.
	 * @return string|WP_Error
	 */
	public static function sign_access_token( string $client_key, string $timestamp, string $private_key ) {
		$private_key = trim( $private_key );
		if ( empty( $private_key ) ) {
			return new WP_Error( 'ayopay_missing_private_key', __( 'Merchant Private Key is not configured.', 'ayopay-payment-gateway' ) );
		}

		$string_to_sign = $client_key . '|' . $timestamp;
		$signature      = '';
		$pkey           = openssl_pkey_get_private( $private_key );

		if ( false === $pkey ) {
			return new WP_Error( 'ayopay_invalid_private_key', __( 'Invalid Merchant Private Key PEM format.', 'ayopay-payment-gateway' ) );
		}

		$ok = openssl_sign( $string_to_sign, $signature, $pkey, OPENSSL_ALGO_SHA256 );
		if ( ! $ok ) {
			return new WP_Error( 'ayopay_sign_failed', __( 'Failed to sign access token request.', 'ayopay-payment-gateway' ) );
		}

		return base64_encode( $signature );
	}

	/**
	 * Generate HMAC-SHA512 signature for invoking Ayolinx APIs.
	 *
	 * Formula:
	 * $hashedBody = hash('sha256', $body)
	 * $data = "{$method}:{$urlPath}:{$token}:{$hashedBody}:{$timestamp}"
	 * $signature = base64_encode(hash_hmac('sha512', $data, $clientSecret, true))
	 *
	 * @param string $method        HTTP method (e.g. POST).
	 * @param string $url_path      Endpoint path (e.g. /v1.0/qr/qr-mpm-generate).
	 * @param string $access_token  Bearer token without prefix.
	 * @param string $raw_body      Raw JSON request body.
	 * @param string $timestamp     X-TIMESTAMP.
	 * @param string $client_secret Merchant Client Secret.
	 * @return string
	 */
	public static function sign_request(
		string $method,
		string $url_path,
		string $access_token,
		string $raw_body,
		string $timestamp,
		string $client_secret
	): string {
		$hashed_body = hash( 'sha256', $raw_body );
		$data        = sprintf(
			'%s:%s:%s:%s:%s',
			strtoupper( $method ),
			$url_path,
			$access_token,
			$hashed_body,
			$timestamp
		);

		return base64_encode( hash_hmac( 'sha512', $data, $client_secret, true ) );
	}

	/**
	 * Verify Ayolinx asynchronous callback RSA-SHA256 signature.
	 *
	 * Formula:
	 * $hash = hash('sha256', $rawBody)
	 * $data = "{$method}:{$urlPath}:{$hash}:{$timestamp}"
	 * openssl_verify($data, base64_decode($headerSign), $publicKey, OPENSSL_ALGO_SHA256)
	 *
	 * @param string $method      HTTP method (POST).
	 * @param string $url_path    Callback route path.
	 * @param string $raw_body    Raw request body.
	 * @param string $timestamp   X-TIMESTAMP header.
	 * @param string $header_sign X-SIGNATURE header.
	 * @param string $public_key  Ayolinx Public Key PEM.
	 * @return bool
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
		if ( empty( $public_key ) || empty( $header_sign ) || empty( $timestamp ) ) {
			return false;
		}

		$decoded_sig = base64_decode( $header_sign, true );
		if ( false === $decoded_sig ) {
			return false;
		}

		$pkey = openssl_pkey_get_public( $public_key );
		if ( false === $pkey ) {
			Ayopay_Logger::log( 'Invalid Ayolinx Public Key PEM configured for callback verification.', 'error' );
			return false;
		}

		$hash = hash( 'sha256', $raw_body );
		$data = sprintf( '%s:%s:%s:%s', strtoupper( $method ), $url_path, $hash, $timestamp );

		return 1 === openssl_verify( $data, $decoded_sig, $pkey, OPENSSL_ALGO_SHA256 );
	}
}
