<?php
/**
 * Logger helper using WooCommerce WC_Logger.
 */

defined( 'ABSPATH' ) || exit;

class Ayopay_Logger {

	/**
	 * Log a message if debug mode is enabled or level is error/critical.
	 *
	 * @param string $message Log message.
	 * @param string $level   emergency|alert|critical|error|warning|notice|info|debug.
	 * @param array  $context Optional context data.
	 */
	public static function log( string $message, string $level = 'info', array $context = array() ): void {
		$settings = get_option( 'ayopay_settings', array() );
		$debug    = ! empty( $settings['debug_mode'] ) && 'yes' === $settings['debug_mode'];

		if ( ! $debug && ! in_array( $level, array( 'error', 'critical', 'alert', 'emergency' ), true ) ) {
			return;
		}

		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}

		$logger = wc_get_logger();
		if ( ! empty( $context ) ) {
			$message .= ' | Context: ' . wp_json_encode( self::mask_sensitive( $context ) );
		}

		$logger->log( $level, $message, array( 'source' => 'ayopay' ) );
	}

	/**
	 * Mask sensitive keys in log context.
	 *
	 * @param array $data Context array.
	 * @return array
	 */
	private static function mask_sensitive( array $data ): array {
		$sensitive_keys = array( 'private_key', 'client_secret', 'accessToken', 'Authorization', 'X-SIGNATURE' );
		foreach ( $data as $key => $value ) {
			if ( in_array( $key, $sensitive_keys, true ) && is_string( $value ) ) {
				$data[ $key ] = '***MASKED***';
			} elseif ( is_array( $value ) ) {
				$data[ $key ] = self::mask_sensitive( $value );
			}
		}
		return $data;
	}
}
