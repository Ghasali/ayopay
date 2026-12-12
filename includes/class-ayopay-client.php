<?php
/**
 * Ayolinx HTTP API Client.
 */

defined( 'ABSPATH' ) || exit;

class Ayopay_Client {

	const SANDBOX_URL    = 'https://sandbox.ayolinx.id';
	const PRODUCTION_URL = 'https://api.ayolinx.id';

	/**
	 * Global plugin settings.
	 *
	 * @var array
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param array|null $settings Optional settings override.
	 */
	public function __construct( ?array $settings = null ) {
		$this->settings = is_array( $settings ) ? $settings : get_option( 'ayopay_settings', array() );
	}

	/**
	 * Current environment: sandbox or production.
	 *
	 * @return string
	 */
	public function get_environment(): string {
		return ( isset( $this->settings['environment'] ) && 'production' === $this->settings['environment'] )
			? 'production'
			: 'sandbox';
	}

	/**
	 * Base API URL for the active environment.
	 *
	 * @return string
	 */
	public function get_base_url(): string {
		if ( 'production' === $this->get_environment() ) {
			$custom = ! empty( $this->settings['production_base_url'] ) ? untrailingslashit( $this->settings['production_base_url'] ) : '';
			return $custom ?: self::PRODUCTION_URL;
		}
		$custom_sb = ! empty( $this->settings['sandbox_base_url'] ) ? untrailingslashit( $this->settings['sandbox_base_url'] ) : '';
		return $custom_sb ?: self::SANDBOX_URL;
	}

	/**
	 * Active Client Key (X-CLIENT-KEY / X-PARTNER-ID).
	 *
	 * @return string
	 */
	public function get_client_key(): string {
		$key = 'production' === $this->get_environment()
			? ( $this->settings['prod_client_key'] ?? '' )
			: ( $this->settings['sandbox_client_key'] ?? '' );
		return trim( (string) $key );
	}

	/**
	 * Active Client Secret (HMAC-SHA512 secret).
	 *
	 * @return string
	 */
	public function get_client_secret(): string {
		$key = 'production' === $this->get_environment()
			? ( $this->settings['prod_client_secret'] ?? '' )
			: ( $this->settings['sandbox_client_secret'] ?? '' );
		return trim( (string) $key );
	}

	/**
	 * Active Merchant Private Key (RSA PEM for Access Token).
	 *
	 * @return string
	 */
	public function get_private_key(): string {
		$key = 'production' === $this->get_environment()
			? ( $this->settings['prod_private_key'] ?? '' )
			: ( $this->settings['sandbox_private_key'] ?? '' );
		return trim( (string) $key );
	}

	/**
	 * Active Customer No (used for Virtual Account).
	 *
	 * @return string
	 */
	public function get_customer_no(): string {
		$val = 'production' === $this->get_environment()
			? ( $this->settings['prod_customer_no'] ?? '' )
			: ( $this->settings['sandbox_customer_no'] ?? '' );
		return trim( (string) $val );
	}

	/**
	 * Current Jakarta timestamp in ISO-8601 format: yyyy-MM-ddTHH:mm:ss+07:00.
	 *
	 * @param int $offset_seconds Optional offset in seconds.
	 * @return string
	 */
	public static function get_timestamp( int $offset_seconds = 0 ): string {
		$tz = new DateTimeZone( 'Asia/Jakarta' );
		$dt = new DateTimeImmutable( 'now', $tz );
		if ( 0 !== $offset_seconds ) {
			$dt = $dt->modify( ( $offset_seconds > 0 ? '+' : '' ) . $offset_seconds . ' seconds' );
		}
		return $dt->format( 'Y-m-d\TH:i:sP' );
	}

	/**
	 * Generate unique numeric X-EXTERNAL-ID (<= 36 chars).
	 *
	 * @return string
	 */
	public static function generate_external_id(): string {
		return gmdate( 'YmdHis' ) . (string) wp_rand( 100000, 999999 );
	}

	/**
	 * Retrieve B2B Access Token (cached in WordPress transient).
	 *
	 * @param bool $force_refresh Bypass transient cache.
	 * @return string|WP_Error
	 */
	public function get_access_token( bool $force_refresh = false ) {
		$client_key  = $this->get_client_key();
		$private_key = $this->get_private_key();

		if ( empty( $client_key ) || empty( $private_key ) ) {
			return new WP_Error(
				'ayopay_missing_credentials',
				__( 'Ayolinx Client Key or Private Key is not configured.', 'ayopay-payment-gateway' )
			);
		}

		$transient_key = 'ayopay_token_' . md5( $this->get_environment() . '|' . $client_key );
		if ( ! $force_refresh ) {
			$cached = get_transient( $transient_key );
			if ( is_string( $cached ) && '' !== $cached ) {
				return $cached;
			}
		}

		$timestamp = self::get_timestamp();
		$signature = Ayopay_Signature::sign_access_token( $client_key, $timestamp, $private_key );
		if ( is_wp_error( $signature ) ) {
			return $signature;
		}

		$path     = '/v1.0/access-token/b2b';
		$url      = $this->get_base_url() . $path;
		$raw_body = wp_json_encode( array( 'grantType' => 'client_credentials' ) );

		Ayopay_Logger::log( 'Requesting Ayolinx B2B Access Token', 'debug', array( 'url' => $url ) );

		$response = wp_remote_post( $url, array(
			'timeout' => 30,
			'headers' => array(
				'Content-Type' => 'application/json',
				'X-TIMESTAMP'  => $timestamp,
				'X-CLIENT-KEY' => $client_key,
				'X-SIGNATURE'  => $signature,
			),
			'body'    => $raw_body,
		) );

		if ( is_wp_error( $response ) ) {
			Ayopay_Logger::log( 'Access Token HTTP error: ' . $response->get_error_message(), 'error' );
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $body ) || empty( $body['accessToken'] ) ) {
			$msg = is_array( $body ) && ! empty( $body['responseMessage'] )
				? $body['responseMessage']
				: sprintf( __( 'Failed to obtain Ayolinx access token (HTTP %d).', 'ayopay-payment-gateway' ), $code );
			Ayopay_Logger::log( 'Access Token failed: ' . $msg, 'error', array( 'response' => $body ) );
			return new WP_Error( 'ayopay_token_failed', $msg );
		}

		$token      = (string) $body['accessToken'];
		$expires_in = isset( $body['expiresIn'] ) ? (int) $body['expiresIn'] : 3600;
		$ttl        = max( 60, $expires_in - 120 );

		set_transient( $transient_key, $token, $ttl );

		return $token;
	}

	/**
	 * Send signed API request to Ayolinx.
	 *
	 * @param string $path          Endpoint path starting with /.
	 * @param array  $body          Request body array.
	 * @param array  $extra_headers Additional headers (e.g. CHANNEL-ID).
	 * @param string $method        HTTP method.
	 * @param bool   $retry_token   Whether to retry once on token invalid (4017301).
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

		if ( empty( $client_key ) || empty( $client_secret ) ) {
			return new WP_Error(
				'ayopay_missing_credentials',
				__( 'Ayolinx Client Key or Client Secret is not configured.', 'ayopay-payment-gateway' )
			);
		}

		$token = $this->get_access_token( ! $retry_token );
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$timestamp   = self::get_timestamp();
		$external_id = self::generate_external_id();
		$raw_body    = wp_json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$signature   = Ayopay_Signature::sign_request( $method, $path, $token, $raw_body, $timestamp, $client_secret );
		$url         = $this->get_base_url() . $path;

		$headers = array_merge(
			array(
				'Content-Type'  => 'application/json',
				'X-TIMESTAMP'   => $timestamp,
				'X-SIGNATURE'   => $signature,
				'X-PARTNER-ID'  => $client_key,
				'X-EXTERNAL-ID' => $external_id,
				'Authorization' => 'Bearer ' . $token,
			),
			$extra_headers
		);

		Ayopay_Logger::log( "Ayolinx API Request: {$method} {$path}", 'debug', array( 'body' => $body ) );

		$response = wp_remote_request( $url, array(
			'method'  => strtoupper( $method ),
			'timeout' => 30,
			'headers' => $headers,
			'body'    => $raw_body,
		) );

		if ( is_wp_error( $response ) ) {
			Ayopay_Logger::log( "Ayolinx API HTTP Error ({$path}): " . $response->get_error_message(), 'error' );
			return $response;
		}

		$http_code = wp_remote_retrieve_response_code( $response );
		$raw_resp  = wp_remote_retrieve_body( $response );
		$data      = json_decode( $raw_resp, true );

		Ayopay_Logger::log( "Ayolinx API Response ({$path}) HTTP {$http_code}", 'debug', array( 'response' => $data ) );

		// Retry once if token is invalid/expired.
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

	/**
	 * Check whether Ayolinx responseCode indicates success (starts with "200").
	 *
	 * @param array $response Decoded response array.
	 * @return bool
	 */
	public static function is_success( array $response ): bool {
		return isset( $response['responseCode'] ) && 0 === strpos( (string) $response['responseCode'], '200' );
	}

	/**
	 * Create Payment Link (/v1.0/payment-link/create).
	 *
	 * @param array $payload Request payload.
	 * @return array|WP_Error
	 */
	public function create_payment_link( array $payload ) {
		return $this->request( '/v1.0/payment-link/create', $payload );
	}

	/**
	 * Generate QRIS (/v1.0/qr/qr-mpm-generate).
	 *
	 * @param array $payload Request payload.
	 * @return array|WP_Error
	 */
	public function generate_qris( array $payload ) {
		return $this->request( '/v1.0/qr/qr-mpm-generate', $payload );
	}

	/**
	 * Query QRIS status (/v1.0/qr/qr-mpm-query).
	 *
	 * @param string $partner_ref Original partnerReferenceNo.
	 * @param string $channel     QRIS channel.
	 * @return array|WP_Error
	 */
	public function query_qris( string $partner_ref, string $channel ) {
		return $this->request( '/v1.0/qr/qr-mpm-query', array(
			'originalPartnerReferenceNo' => $partner_ref,
			'serviceCode'                => '51',
			'additionalInfo'             => array( 'channel' => $channel ),
		) );
	}

	/**
	 * Cancel QRIS (/v1.0/qr/qr-mpm-cancel).
	 *
	 * @param string $partner_ref Original partnerReferenceNo.
	 * @param string $channel     QRIS channel.
	 * @return array|WP_Error
	 */
	public function cancel_qris( string $partner_ref, string $channel ) {
		return $this->request( '/v1.0/qr/qr-mpm-cancel', array(
			'originalPartnerReferenceNo' => $partner_ref,
			'additionalInfo'             => array( 'channel' => $channel ),
		) );
	}

	/**
	 * Create Virtual Account (/v1.0/transfer-va/create-va).
	 *
	 * @param array $payload Request payload.
	 * @return array|WP_Error
	 */
	public function create_va( array $payload ) {
		return $this->request( '/v1.0/transfer-va/create-va', $payload, array( 'CHANNEL-ID' => 'H2H' ) );
	}

	/**
	 * Inquiry Virtual Account status (/v1.0/transfer-va/inquiry-va).
	 *
	 * @param string $partner_ref Original partnerReferenceNo (trxId).
	 * @param string $channel     VA channel.
	 * @return array|WP_Error
	 */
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

	/**
	 * Create E-Wallet payment URL (/direct-debit/core/v1/debit/payment-host-to-host).
	 *
	 * @param array $payload Request payload.
	 * @return array|WP_Error
	 */
	public function create_ewallet( array $payload ) {
		return $this->request( '/direct-debit/core/v1/debit/payment-host-to-host', $payload );
	}

	/**
	 * Inquiry E-Wallet status (/direct-debit/core/v1/debit/status).
	 *
	 * @param string $partner_ref Original partnerReferenceNo.
	 * @param string $channel     E-Wallet channel.
	 * @return array|WP_Error
	 */
	public function inquiry_ewallet( string $partner_ref, string $channel ) {
		return $this->request( '/direct-debit/core/v1/debit/status', array(
			'originalPartnerReferenceNo' => $partner_ref,
			'additionalInfo'             => array( 'channel' => $channel ),
		) );
	}

	/**
	 * Create Retail / Convenience Store transaction (/v1.0/retail/create).
	 *
	 * @param array $payload Request payload.
	 * @return array|WP_Error
	 */
	public function create_retail( array $payload ) {
		return $this->request( '/v1.0/retail/create', $payload );
	}

	/**
	 * Query Retail / Convenience Store transaction (/v1.0/retail/query).
	 *
	 * @param string $partner_ref Original partnerReferenceNo.
	 * @param string $channel     Retail channel.
	 * @return array|WP_Error
	 */
	public function query_retail( string $partner_ref, string $channel ) {
		return $this->request( '/v1.0/retail/query', array(
			'originalPartnerReferenceNo' => $partner_ref,
			'additionalInfo'             => array( 'channel' => $channel ),
		) );
	}

	/**
	 * Account balance inquiry (/v1.0/account/balance-inquiry).
	 *
	 * @return array|WP_Error
	 */
	public function get_balance() {
		return $this->request( '/v1.0/account/balance-inquiry', array() );
	}

	/**
	 * Settlement daily summary (/v1.0/settlement/daily-summary).
	 *
	 * @param string $date Date in YYYY-MM-DD format.
	 * @return array|WP_Error
	 */
	public function get_daily_summary( string $date ) {
		return $this->request( '/v1.0/settlement/daily-summary', array( 'date' => $date ) );
	}
}
