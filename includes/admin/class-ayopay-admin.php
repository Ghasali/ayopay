<?php
/**
 * Admin Settings Page & WooCommerce Order Actions for Ayopay.
 */

defined( 'ABSPATH' ) || exit;

class Ayopay_Admin {

	/**
	 * Register admin hooks.
	 */
	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_filter( 'woocommerce_order_actions', array( __CLASS__, 'add_order_action' ) );
		add_action( 'woocommerce_order_action_ayopay_sync_status', array( __CLASS__, 'handle_order_sync_action' ) );
		add_action( 'wp_ajax_ayopay_test_connection', array( __CLASS__, 'ajax_test_connection' ) );
	}

	/**
	 * Add Ayopay submenu under WooCommerce.
	 */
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

	/**
	 * Register WordPress settings option.
	 */
	public static function register_settings(): void {
		register_setting( 'ayopay_settings_group', 'ayopay_settings', array( __CLASS__, 'sanitize_settings' ) );
	}

	/**
	 * Sanitize settings fields.
	 *
	 * @param array $input Raw input.
	 * @return array
	 */
	public static function sanitize_settings( $input ): array {
		$input = is_array( $input ) ? $input : array();
		$clean = array();

		$clean['environment']         = ( isset( $input['environment'] ) && 'production' === $input['environment'] ) ? 'production' : 'sandbox';
		$clean['sandbox_base_url']    = esc_url_raw( $input['sandbox_base_url'] ?? Ayopay_Client::SANDBOX_URL );
		$clean['production_base_url'] = esc_url_raw( $input['production_base_url'] ?? Ayopay_Client::PRODUCTION_URL );
		$clean['debug_mode']          = ! empty( $input['debug_mode'] ) ? 'yes' : 'no';

		foreach ( array( 'sandbox', 'prod' ) as $prefix ) {
			$clean[ $prefix . '_client_key' ]    = sanitize_text_field( $input[ $prefix . '_client_key' ] ?? '' );
			$clean[ $prefix . '_client_secret' ] = sanitize_text_field( $input[ $prefix . '_client_secret' ] ?? '' );
			$clean[ $prefix . '_customer_no' ]   = sanitize_text_field( $input[ $prefix . '_customer_no' ] ?? '' );
			$clean[ $prefix . '_private_key' ]   = sanitize_textarea_field( $input[ $prefix . '_private_key' ] ?? '' );
			$clean[ $prefix . '_public_key' ]    = sanitize_textarea_field( $input[ $prefix . '_public_key' ] ?? '' );
		}

		return $clean;
	}

	/**
	 * Render global Ayopay settings page.
	 */
	public static function render_settings_page(): void {
		$settings     = get_option( 'ayopay_settings', array() );
		$env          = $settings['environment'] ?? 'sandbox';
		$callback_url = Ayopay_Webhook::get_callback_url();
		$wc_api_url   = add_query_arg( 'wc-api', 'ayopay_notify', home_url( '/' ) );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Ayopay Payment Gateway (Ayolinx OpenAPI)', 'ayopay-payment-gateway' ); ?></h1>
			<p><?php esc_html_e( 'Configure your Ayolinx API credentials here. Individual payment methods (Payment Link, QRIS, Virtual Account, E-Wallet, Retail) can be enabled in WooCommerce > Settings > Payments.', 'ayopay-payment-gateway' ); ?></p>

			<div class="notice notice-info inline">
				<p>
					<strong><?php esc_html_e( 'Callback / Notification URL (REST):', 'ayopay-payment-gateway' ); ?></strong>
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
				<table class="form-table">
					<tr>
						<th scope="row"><?php esc_html_e( 'Sandbox Base URL', 'ayopay-payment-gateway' ); ?></th>
						<td><input type="url" class="regular-text" name="ayopay_settings[sandbox_base_url]" value="<?php echo esc_attr( $settings['sandbox_base_url'] ?? Ayopay_Client::SANDBOX_URL ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Sandbox Client Key', 'ayopay-payment-gateway' ); ?></th>
						<td><input type="text" class="regular-text" name="ayopay_settings[sandbox_client_key]" value="<?php echo esc_attr( $settings['sandbox_client_key'] ?? '' ); ?>" placeholder="CKSandbox-..." /></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Sandbox Client Secret', 'ayopay-payment-gateway' ); ?></th>
						<td><input type="password" class="regular-text" name="ayopay_settings[sandbox_client_secret]" value="<?php echo esc_attr( $settings['sandbox_client_secret'] ?? '' ); ?>" placeholder="SKSandbox-..." /></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Sandbox Customer No (VA)', 'ayopay-payment-gateway' ); ?></th>
						<td><input type="text" class="regular-text" name="ayopay_settings[sandbox_customer_no]" value="<?php echo esc_attr( $settings['sandbox_customer_no'] ?? '' ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Sandbox Merchant Private Key (PEM)', 'ayopay-payment-gateway' ); ?></th>
						<td><textarea rows="5" cols="65" class="large-text code" name="ayopay_settings[sandbox_private_key]" placeholder="-----BEGIN PRIVATE KEY-----"><?php echo esc_textarea( $settings['sandbox_private_key'] ?? '' ); ?></textarea></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Sandbox Ayolinx Public Key (PEM)', 'ayopay-payment-gateway' ); ?></th>
						<td><textarea rows="5" cols="65" class="large-text code" name="ayopay_settings[sandbox_public_key]" placeholder="-----BEGIN PUBLIC KEY-----"><?php echo esc_textarea( $settings['sandbox_public_key'] ?? '' ); ?></textarea></td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Production Credentials', 'ayopay-payment-gateway' ); ?></h2>
				<table class="form-table">
					<tr>
						<th scope="row"><?php esc_html_e( 'Production Base URL', 'ayopay-payment-gateway' ); ?></th>
						<td><input type="url" class="regular-text" name="ayopay_settings[production_base_url]" value="<?php echo esc_attr( $settings['production_base_url'] ?? Ayopay_Client::PRODUCTION_URL ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Production Client Key', 'ayopay-payment-gateway' ); ?></th>
						<td><input type="text" class="regular-text" name="ayopay_settings[prod_client_key]" value="<?php echo esc_attr( $settings['prod_client_key'] ?? '' ); ?>" placeholder="CK-..." /></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Production Client Secret', 'ayopay-payment-gateway' ); ?></th>
						<td><input type="password" class="regular-text" name="ayopay_settings[prod_client_secret]" value="<?php echo esc_attr( $settings['prod_client_secret'] ?? '' ); ?>" placeholder="SK-..." /></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Production Customer No (VA)', 'ayopay-payment-gateway' ); ?></th>
						<td><input type="text" class="regular-text" name="ayopay_settings[prod_customer_no]" value="<?php echo esc_attr( $settings['prod_customer_no'] ?? '' ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Production Merchant Private Key (PEM)', 'ayopay-payment-gateway' ); ?></th>
						<td><textarea rows="5" cols="65" class="large-text code" name="ayopay_settings[prod_private_key]" placeholder="-----BEGIN PRIVATE KEY-----"><?php echo esc_textarea( $settings['prod_private_key'] ?? '' ); ?></textarea></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Production Ayolinx Public Key (PEM)', 'ayopay-payment-gateway' ); ?></th>
						<td><textarea rows="5" cols="65" class="large-text code" name="ayopay_settings[prod_public_key]" placeholder="-----BEGIN PUBLIC KEY-----"><?php echo esc_textarea( $settings['prod_public_key'] ?? '' ); ?></textarea></td>
					</tr>
				</table>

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

	/**
	 * AJAX handler to test Ayolinx B2B Access Token & Balance Inquiry.
	 */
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

		wp_send_json_success( array(
			'message' => sprintf(
				'Access Token OK (%s). Response: %s',
				$client->get_environment(),
				$balance['responseMessage'] ?? wp_json_encode( $balance )
			),
		) );
	}

	/**
	 * Add "Sync Ayolinx Payment Status" action to WooCommerce Order Actions dropdown.
	 *
	 * @param array $actions Existing actions.
	 * @return array
	 */
	public static function add_order_action( array $actions ): array {
		$actions['ayopay_sync_status'] = __( 'Sync Ayolinx Payment Status', 'ayopay-payment-gateway' );
		return $actions;
	}

	/**
	 * Handle manual order status sync from WooCommerce Admin.
	 *
	 * @param WC_Order $order Order object.
	 */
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
