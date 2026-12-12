<?php

defined( 'ABSPATH' ) || exit;

class Ayopay_Admin {

	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_filter( 'woocommerce_order_actions', array( __CLASS__, 'add_order_action' ) );
		add_action( 'woocommerce_order_action_ayopay_sync_status', array( __CLASS__, 'handle_order_sync_action' ) );
		add_action( 'wp_ajax_ayopay_test_connection', array( __CLASS__, 'ajax_test_connection' ) );
	}

	public static function add_menu(): void {
		add_submenu_page(
			'woocommerce',
			__( 'Ayopay Settings', 'ayopay-payment-gateway' ),
			__( 'Ayopay (Ayolinx)', 'ayopay-payment-gateway' ),
			'manage_woocommerce',
			'ayopay-settings',
			array( __CLASS__, 'render_settings_page' )
		);
	}

	public static function register_settings(): void {
		register_setting( 'ayopay_settings_group', 'ayopay_settings', array( __CLASS__, 'sanitize_settings' ) );
	}

	public static function sanitize_settings( $input ): array {
		$input = is_array( $input ) ? $input : array();
		$clean = array(
			'environment'         => ( isset( $input['environment'] ) && 'production' === $input['environment'] ) ? 'production' : 'sandbox',
			'sandbox_base_url'    => esc_url_raw( $input['sandbox_base_url'] ?? Ayopay_Client::SANDBOX_URL ),
			'production_base_url' => esc_url_raw( $input['production_base_url'] ?? Ayopay_Client::PRODUCTION_URL ),
			'debug_mode'          => ! empty( $input['debug_mode'] ) ? 'yes' : 'no',
		);

		foreach ( array( 'sandbox', 'prod' ) as $prefix ) {
			$clean[ $prefix . '_client_key' ]    = sanitize_text_field( $input[ $prefix . '_client_key' ] ?? '' );
			$clean[ $prefix . '_client_secret' ] = sanitize_text_field( $input[ $prefix . '_client_secret' ] ?? '' );
			$clean[ $prefix . '_customer_no' ]   = sanitize_text_field( $input[ $prefix . '_customer_no' ] ?? '' );
			$clean[ $prefix . '_private_key' ]   = sanitize_textarea_field( $input[ $prefix . '_private_key' ] ?? '' );
			$clean[ $prefix . '_public_key' ]    = sanitize_textarea_field( $input[ $prefix . '_public_key' ] ?? '' );
		}

		// Clear cached access tokens so updated credentials take effect immediately.
		global $wpdb;
		if ( isset( $wpdb ) ) {
			$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_ayopay_token_%' OR option_name LIKE '_transient_timeout_ayopay_token_%'" );
		}

		return $clean;
	}

	private static function render_credential_fields( array $settings, string $prefix, string $default_url ): void {
		$url_key = ( 'prod' === $prefix ) ? 'production_base_url' : 'sandbox_base_url';
		$ck_hint = ( 'prod' === $prefix ) ? 'CK-...' : 'CKSandbox-...';
		$sk_hint = ( 'prod' === $prefix ) ? 'SK-...' : 'SKSandbox-...';
		?>
		<table class="form-table">
			<tr>
				<th scope="row"><?php esc_html_e( 'Base URL', 'ayopay-payment-gateway' ); ?></th>
				<td><input type="url" class="regular-text" name="ayopay_settings[<?php echo esc_attr( $url_key ); ?>]" value="<?php echo esc_attr( $settings[ $url_key ] ?? $default_url ); ?>" /></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Client Key', 'ayopay-payment-gateway' ); ?></th>
				<td><input type="text" class="regular-text" name="ayopay_settings[<?php echo esc_attr( $prefix ); ?>_client_key]" value="<?php echo esc_attr( $settings[ $prefix . '_client_key' ] ?? '' ); ?>" placeholder="<?php echo esc_attr( $ck_hint ); ?>" /></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Client Secret', 'ayopay-payment-gateway' ); ?></th>
				<td><input type="password" class="regular-text" name="ayopay_settings[<?php echo esc_attr( $prefix ); ?>_client_secret]" value="<?php echo esc_attr( $settings[ $prefix . '_client_secret' ] ?? '' ); ?>" placeholder="<?php echo esc_attr( $sk_hint ); ?>" /></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Customer No (VA)', 'ayopay-payment-gateway' ); ?></th>
				<td><input type="text" class="regular-text" name="ayopay_settings[<?php echo esc_attr( $prefix ); ?>_customer_no]" value="<?php echo esc_attr( $settings[ $prefix . '_customer_no' ] ?? '' ); ?>" /></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Merchant Private Key (PEM)', 'ayopay-payment-gateway' ); ?></th>
				<td><textarea rows="5" cols="65" class="large-text code" name="ayopay_settings[<?php echo esc_attr( $prefix ); ?>_private_key]" placeholder="-----BEGIN PRIVATE KEY-----"><?php echo esc_textarea( $settings[ $prefix . '_private_key' ] ?? '' ); ?></textarea></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Ayolinx Public Key (PEM)', 'ayopay-payment-gateway' ); ?></th>
				<td><textarea rows="5" cols="65" class="large-text code" name="ayopay_settings[<?php echo esc_attr( $prefix ); ?>_public_key]" placeholder="-----BEGIN PUBLIC KEY-----"><?php echo esc_textarea( $settings[ $prefix . '_public_key' ] ?? '' ); ?></textarea></td>
			</tr>
		</table>
		<?php
	}

	public static function render_settings_page(): void {
		$settings     = get_option( 'ayopay_settings', array() );
		$env          = $settings['environment'] ?? 'sandbox';
		$callback_url = Ayopay_Webhook::get_callback_url();
		$wc_api_url   = add_query_arg( 'wc-api', 'ayopay_notify', home_url( '/' ) );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Ayopay Payment Gateway (Ayolinx OpenAPI)', 'ayopay-payment-gateway' ); ?></h1>
			<p><?php esc_html_e( 'Configure your Ayolinx API credentials below. Enable individual payment methods in WooCommerce > Settings > Payments.', 'ayopay-payment-gateway' ); ?></p>

			<div class="notice notice-info inline">
				<p>
					<strong><?php esc_html_e( 'Callback URL (REST):', 'ayopay-payment-gateway' ); ?></strong>
					<code><?php echo esc_html( $callback_url ); ?></code><br/>
					<strong><?php esc_html_e( 'Fallback WC-API URL:', 'ayopay-payment-gateway' ); ?></strong>
					<code><?php echo esc_html( $wc_api_url ); ?></code>
				</p>
			</div>

			<form method="post" action="options.php">
				<?php settings_fields( 'ayopay_settings_group' ); ?>
				<table class="form-table">
					<tr>
						<th scope="row"><?php esc_html_e( 'Environment', 'ayopay-payment-gateway' ); ?></th>
						<td>
							<select name="ayopay_settings[environment]">
								<option value="sandbox" <?php selected( $env, 'sandbox' ); ?>><?php esc_html_e( 'Sandbox (Testing)', 'ayopay-payment-gateway' ); ?></option>
								<option value="production" <?php selected( $env, 'production' ); ?>><?php esc_html_e( 'Production (Live)', 'ayopay-payment-gateway' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Debug Logging', 'ayopay-payment-gateway' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="ayopay_settings[debug_mode]" value="yes" <?php checked( $settings['debug_mode'] ?? 'no', 'yes' ); ?> />
								<?php esc_html_e( 'Log API requests & callbacks to WooCommerce > Status > Logs (source: ayopay)', 'ayopay-payment-gateway' ); ?>
							</label>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Sandbox Credentials', 'ayopay-payment-gateway' ); ?></h2>
				<?php self::render_credential_fields( $settings, 'sandbox', Ayopay_Client::SANDBOX_URL ); ?>

				<h2><?php esc_html_e( 'Production Credentials', 'ayopay-payment-gateway' ); ?></h2>
				<?php self::render_credential_fields( $settings, 'prod', Ayopay_Client::PRODUCTION_URL ); ?>

				<?php submit_button(); ?>
			</form>

			<hr/>
			<h2><?php esc_html_e( 'Connection Test', 'ayopay-payment-gateway' ); ?></h2>
			<p>
				<button type="button" id="ayopay-test-conn-btn" class="button button-secondary"><?php esc_html_e( 'Test Access Token & Balance Inquiry', 'ayopay-payment-gateway' ); ?></button>
				<span id="ayopay-test-conn-result" style="margin-left:10px;"></span>
			</p>
			<script>
			document.getElementById('ayopay-test-conn-btn').addEventListener('click', function () {
				var resEl = document.getElementById('ayopay-test-conn-result');
				resEl.textContent = 'Testing...';
				fetch(ajaxurl, {
					method: 'POST',
					headers: {'Content-Type': 'application/x-www-form-urlencoded'},
					body: 'action=ayopay_test_connection&_wpnonce=<?php echo esc_js( wp_create_nonce( 'ayopay_test_connection' ) ); ?>'
				}).then(r => r.json()).then(data => {
					resEl.textContent = data.success ? ('OK: ' + data.data.message) : ('Error: ' + (data.data && data.data.message ? data.data.message : 'Failed'));
				}).catch(err => {
					resEl.textContent = 'Error: ' + err.message;
				});
			});
			</script>
		</div>
		<?php
	}

	public static function ajax_test_connection(): void {
		check_ajax_referer( 'ayopay_test_connection' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
		}

		$client = new Ayopay_Client();
		$token  = $client->get_access_token( true );
		if ( is_wp_error( $token ) ) {
			wp_send_json_error( array( 'message' => $token->get_error_message() ) );
		}

		$balance = $client->get_balance();
		if ( is_wp_error( $balance ) ) {
			wp_send_json_success( array( 'message' => 'Access Token OK. Balance inquiry: ' . $balance->get_error_message() ) );
		}

		$balance_info = isset( $balance['availableBalance'] ) ? ' | Balance: ' . $balance['availableBalance'] : '';
		wp_send_json_success( array(
			'message' => sprintf(
				'Access Token OK (%s). Response: %s%s',
				$client->get_environment(),
				$balance['responseMessage'] ?? wp_json_encode( $balance ),
				$balance_info
			),
		) );
	}

	public static function add_order_action( array $actions ): array {
		$actions['ayopay_sync_status'] = __( 'Sync Ayolinx Payment Status', 'ayopay-payment-gateway' );
		return $actions;
	}

	public static function handle_order_sync_action( WC_Order $order ): void {
		$gateway = wc_get_payment_gateway_by_order( $order );
		if ( $gateway instanceof Ayopay_Gateway_Base ) {
			$updated = $gateway->sync_order_status( $order );
			$order->add_order_note(
				$updated
					? __( 'Manual Ayolinx status sync completed.', 'ayopay-payment-gateway' )
					: __( 'Manual Ayolinx status sync did not return a status update.', 'ayopay-payment-gateway' )
			);
		}
	}
}
