<?php

defined( 'ABSPATH' ) || exit;

class Ayopay_Client {

	const SANDBOX_URL    = 'https://sandbox.ayolinx.id';
	const PRODUCTION_URL = 'https://api.ayolinx.id';

	/** @var array */
	private $settings;

	public function __construct( ?array $settings = null ) {
		$this->settings = is_array( $settings ) ? $settings : get_option( 'ayopay_settings', array() );
	}

	public function get_environment(): string {
		return ( isset( $this->settings['environment'] ) && 'production' === $this->settings['environment'] )
			? 'production'
			: 'sandbox';
	}

	public function get_base_url(): string {
		$is_prod = ( 'production' === $this->get_environment() );
		$key     = $is_prod ? 'production_base_url' : 'sandbox_base_url';
		$default = $is_prod ? self::PRODUCTION_URL : self::SANDBOX_URL;
		$custom  = ! empty( $this->settings[ $key ] ) ? untrailingslashit( $this->settings[ $key ] ) : '';

		return $custom ?: $default;
	}

	public function get_client_key(): string {
		return $this->get_env_setting( 'client_key' );
	}

	public function get_client_secret(): string {
		return $this->get_env_setting( 'client_secret' );
	}

	public function get_private_key(): string {
		return $this->get_env_setting( 'private_key' );
	}

	public function get_customer_no(): string {
		return $this->get_env_setting( 'customer_no' );
	}

	private function get_env_setting( string $field ): string {
		$prefix = ( 'production' === $this->get_environment() ) ? 'prod_' : 'sandbox_';
		return trim( (string) ( $this->settings[ $prefix . $field ] ?? '' ) );
	}

	public static function get_timestamp( int $offset_seconds = 0 ): string {
		$dt = new DateTimeImmutable( 'now', new DateTimeZone( 'Asia/Jakarta' ) );
		if ( 0 !== $offset_seconds ) {
			$dt = $dt->modify( ( $offset_seconds > 0 ? '+' : '' ) . $offset_seconds . ' seconds' );
		}
		return $dt->format( 'Y-m-d\TH:i:sP' );
	}

	public static function generate_external_id(): string {
		return gmdate( 'YmdHis' ) . (string) wp_rand( 100000, 999999 );
	}

	/**
	 * Fetch and cache B2B access token.
	 *
	 * @return string|WP_Error
	 */
	public function get_access_token( bool $force_refresh = false ) {
		$client_key  = $this->get_client_key();
		$private_key = $this->get_private_key();

		if ( '' === $client_key || '' === $private_key ) {
			return new WP_Error( 'ayopay_missing_credentials', __( 'Ayolinx Client Key or Private Key is not configured.', 'ayopay-payment-gateway' ) );
		}

		$cache_key = 'ayopay_token_' . md5( $this->get_environment() . '|' . $client_key );
		if ( ! $force_refresh ) {
			$cached = get_transient( $cache_key );
			if ( is_string( $cached ) && '' !== $cached ) {
				return $cached;
			}
		}

		$timestamp = self::get_timestamp();
		$signature = Ayopay_Signature::sign_access_token( $client_key, $timestamp, $private_key );
		if ( is_wp_error( $signature ) ) {
			return $signature;
		}

		$url      = $this->get_base_url() . '/v1.0/access-token/b2b';
		$response = wp_remote_post( $url, array(
			'timeout' => 30,
			'headers' => array(
				'Content-Type' => 'application/json',
				'X-TIMESTAMP'  => $timestamp,
				'X-CLIENT-KEY' => $client_key,
				'X-SIGNATURE'  => $signature,
			),
			'body'    => wp_json_encode( array( 'grantType' => 'client_credentials' ) ),
		) );

		if ( is_wp_error( $response ) ) {
			Ayopay_Logger::log( 'Access Token HTTP error: ' . $response->get_error_message(), 'error' );
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $body ) || empty( $body['accessToken'] ) ) {
			$msg = ( is_array( $body ) && ! empty( $body['responseMessage'] ) )
				? $body['responseMessage']
				: sprintf( __( 'Failed to obtain Ayolinx access token (HTTP %d).', 'ayopay-payment-gateway' ), $code );
			Ayopay_Logger::log( 'Access Token failed: ' . $msg, 'error', array( 'response' => $body ) );
			return new WP_Error( 'ayopay_token_failed', $msg );
		}

		$token = (string) $body['accessToken'];
		$ttl   = max( 60, (int) ( $body['expiresIn'] ?? 3600 ) - 120 );
		set_transient( $cache_key, $token, $ttl );

		return $token;
	}

	/**
	 * Send signed request to Ayolinx OpenAPI.
	 *
	 * @return array|WP_Error
	 */
	public function request(
		string $path,
		array $body = array(),
		array $extra_headers = array(),
		string $method = 'POST',
		bool $retry_token = true
	) {
		$client_key    = $this->get_client_key();
		$client_secret = $this->get_client_secret();

		if ( '' === $client_key || '' === $client_secret ) {
			return new WP_Error( 'ayopay_missing_credentials', __( 'Ayolinx Client Key or Client Secret is not configured.', 'ayopay-payment-gateway' ) );
		}

		$token = $this->get_access_token( ! $retry_token );
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$timestamp = self::get_timestamp();
		$raw_body  = empty( $body ) ? '{}' : wp_json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$signature = Ayopay_Signature::sign_request( $method, $path, $token, $raw_body, $timestamp, $client_secret );

		$headers = array_merge( array(
			'Content-Type'  => 'application/json',
			'X-TIMESTAMP'   => $timestamp,
			'X-SIGNATURE'   => $signature,
			'X-PARTNER-ID'  => $client_key,
			'X-EXTERNAL-ID' => self::generate_external_id(),
			'Authorization' => 'Bearer ' . $token,
		), $extra_headers );

		Ayopay_Logger::log( "{$method} {$path}", 'debug', array( 'body' => $body ) );

		$response = wp_remote_request( $this->get_base_url() . $path, array(
			'method'  => strtoupper( $method ),
			'timeout' => 30,
			'headers' => $headers,
			'body'    => $raw_body,
		) );

		if ( is_wp_error( $response ) ) {
			Ayopay_Logger::log( "HTTP error ({$path}): " . $response->get_error_message(), 'error' );
			return $response;
		}

		$http_code = wp_remote_retrieve_response_code( $response );
		$data      = json_decode( wp_remote_retrieve_body( $response ), true );

		Ayopay_Logger::log( "Response ({$path}) HTTP {$http_code}", 'debug', array( 'response' => $data ) );

		// Token expired or invalidated on Ayolinx side; refresh once and retry.
		if ( $retry_token && is_array( $data ) && isset( $data['responseCode'] ) && '4017301' === (string) $data['responseCode'] ) {
			return $this->request( $path, $body, $extra_headers, $method, false );
		}

		if ( ! is_array( $data ) ) {
			return new WP_Error(
				'ayopay_invalid_response',
				sprintf( __( 'Invalid JSON response from Ayolinx (HTTP %d).', 'ayopay-payment-gateway' ), $http_code )
			);
		}

		return $data;
	}

	public static function is_success( array $response ): bool {
		return isset( $response['responseCode'] ) && 0 === strpos( (string) $response['responseCode'], '200' );
	}

	public function create_payment_link( array $payload ) {
		return $this->request( '/v1.0/payment-link/create', $payload );
	}

	public function generate_qris( array $payload ) {
		return $this->request( '/v1.0/qr/qr-mpm-generate', $payload );
	}

	public function query_qris( string $partner_ref, string $channel ) {
		return $this->request( '/v1.0/qr/qr-mpm-query', array(
			'originalPartnerReferenceNo' => $partner_ref,
			'serviceCode'                => '51',
			'additionalInfo'             => array( 'channel' => $channel ),
		) );
	}

	public function cancel_qris( string $partner_ref, string $channel ) {
		return $this->request( '/v1.0/qr/qr-mpm-cancel', array(
			'originalPartnerReferenceNo' => $partner_ref,
			'additionalInfo'             => array( 'channel' => $channel ),
		) );
	}

	public function create_va( array $payload ) {
		return $this->request( '/v1.0/transfer-va/create-va', $payload, array( 'CHANNEL-ID' => 'H2H' ) );
	}

	public function inquiry_va( string $partner_ref, string $channel ) {
		return $this->request(
			'/v1.0/transfer-va/inquiry-va',
			array(
				'originalPartnerReferenceNo' => $partner_ref,
				'additionalInfo'             => array( 'channel' => $channel ),
			),
			array( 'CHANNEL-ID' => 'H2H' )
		);
	}

	public function create_ewallet( array $payload ) {
		return $this->request( '/direct-debit/core/v1/debit/payment-host-to-host', $payload );
	}

	public function inquiry_ewallet( string $partner_ref, string $channel ) {
		return $this->request( '/direct-debit/core/v1/debit/status', array(
			'originalPartnerReferenceNo' => $partner_ref,
			'additionalInfo'             => array( 'channel' => $channel ),
		) );
	}

	public function create_retail( array $payload ) {
		return $this->request( '/v1.0/retail/create', $payload );
	}

	public function query_retail( string $partner_ref, string $channel ) {
		return $this->request( '/v1.0/retail/query', array(
			'originalPartnerReferenceNo' => $partner_ref,
			'additionalInfo'             => array( 'channel' => $channel ),
		) );
	}

	public function get_balance() {
		return $this->request( '/v1.0/account/balance-inquiry', array() );
	}

	public function get_daily_summary( string $date ) {
		return $this->request( '/v1.0/settlement/daily-summary', array( 'date' => $date ) );
	}
}
