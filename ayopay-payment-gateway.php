<?php
/**
 * Plugin Name: Ayopay Payment Gateway for WooCommerce
 * Plugin URI:  https://ayolinx.id
 * Description: Payment gateway plugin for WooCommerce powered by Ayolinx OpenAPI (Payment Link, QRIS, Virtual Account, E-Wallet, and Convenience Store).
 * Version:     1.0.0
 * Author:      Ghasali
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: ayopay-payment-gateway
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * WC requires at least: 7.0
 * WC tested up to: 9.5
 */

defined( 'ABSPATH' ) || exit;

define( 'AYOPAY_VERSION', '1.0.0' );
define( 'AYOPAY_PLUGIN_FILE', __FILE__ );
define( 'AYOPAY_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'AYOPAY_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

/**
 * Declare WooCommerce HPOS (High-Performance Order Storage) compatibility.
 */
add_action( 'before_woocommerce_init', function () {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
	}
} );

/**
 * Initialize plugin after all plugins are loaded.
 */
add_action( 'plugins_loaded', function () {
	if ( ! class_exists( 'WooCommerce' ) || ! class_exists( 'WC_Payment_Gateway' ) ) {
		add_action( 'admin_notices', function () {
			echo '<div class="notice notice-error"><p>';
			echo esc_html__( 'Ayopay Payment Gateway requires WooCommerce to be installed and active.', 'ayopay-payment-gateway' );
			echo '</p></div>';
		} );
		return;
	}

	require_once AYOPAY_PLUGIN_DIR . 'includes/class-ayopay-logger.php';
	require_once AYOPAY_PLUGIN_DIR . 'includes/class-ayopay-signature.php';
	require_once AYOPAY_PLUGIN_DIR . 'includes/class-ayopay-channels.php';
	require_once AYOPAY_PLUGIN_DIR . 'includes/class-ayopay-client.php';
	require_once AYOPAY_PLUGIN_DIR . 'includes/class-ayopay-webhook.php';
	require_once AYOPAY_PLUGIN_DIR . 'includes/class-ayopay-gateway-base.php';
	require_once AYOPAY_PLUGIN_DIR . 'includes/gateways/class-ayopay-gateway-payment-link.php';
	require_once AYOPAY_PLUGIN_DIR . 'includes/gateways/class-ayopay-gateway-qris.php';
	require_once AYOPAY_PLUGIN_DIR . 'includes/gateways/class-ayopay-gateway-va.php';
	require_once AYOPAY_PLUGIN_DIR . 'includes/gateways/class-ayopay-gateway-ewallet.php';
	require_once AYOPAY_PLUGIN_DIR . 'includes/gateways/class-ayopay-gateway-retail.php';
	require_once AYOPAY_PLUGIN_DIR . 'includes/admin/class-ayopay-admin.php';

	Ayopay_Webhook::init();
	Ayopay_Admin::init();

	add_filter( 'woocommerce_payment_gateways', function ( $gateways ) {
		$gateways[] = 'Ayopay_Gateway_Payment_Link';
		$gateways[] = 'Ayopay_Gateway_QRIS';
		$gateways[] = 'Ayopay_Gateway_VA';
		$gateways[] = 'Ayopay_Gateway_Ewallet';
		$gateways[] = 'Ayopay_Gateway_Retail';
		return $gateways;
	} );
}, 11 );

/**
 * Enqueue frontend assets on checkout and order-received pages.
 */
add_action( 'wp_enqueue_scripts', function () {
	if ( ! function_exists( 'is_checkout' ) ) {
		return;
	}
	if ( is_checkout() || is_wc_endpoint_url( 'order-received' ) || is_wc_endpoint_url( 'order-pay' ) ) {
		wp_enqueue_style(
			'ayopay-frontend',
			AYOPAY_PLUGIN_URL . 'assets/css/ayopay.css',
			array(),
			AYOPAY_VERSION
		);
		wp_enqueue_script(
			'ayopay-qrcode',
			AYOPAY_PLUGIN_URL . 'assets/js/qrcode.min.js',
			array(),
			AYOPAY_VERSION,
			true
		);
		wp_enqueue_script(
			'ayopay-frontend',
			AYOPAY_PLUGIN_URL . 'assets/js/ayopay.js',
			array( 'jquery', 'ayopay-qrcode' ),
			AYOPAY_VERSION,
			true
		);
		wp_localize_script( 'ayopay-frontend', 'ayopayData', array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'ayopay_status_check' ),
		) );
	}
} );

/**
 * Add quick settings link on Plugins list page.
 */
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), function ( $links ) {
	$settings_url = admin_url( 'admin.php?page=ayopay-settings' );
	array_unshift(
		$links,
		'<a href="' . esc_url( $settings_url ) . '">' . esc_html__( 'Settings', 'ayopay-payment-gateway' ) . '</a>'
	);
	return $links;
} );
