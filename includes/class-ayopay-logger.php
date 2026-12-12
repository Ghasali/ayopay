<?php

defined( 'ABSPATH' ) || exit;

class Ayopay_Logger {

	public static function log( string $message, string $level = 'info', array $context = array() ): void {
		$settings = get_option( 'ayopay_settings', array() );
		$debug    = ! empty( $settings['debug_mode'] ) && 'yes' === $settings['debug_mode'];

		if ( ! $debug && ! in_array( $level, array( 'error', 'critical', 'alert', 'emergency' ), true ) ) {
			return;
		}

		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}

		if ( ! empty( $context ) ) {
			$message .= ' | ' . wp_json_encode( self::mask_sensitive( $context ) );
		}

		wc_get_logger()->log( $level, $message, array( 'source' => 'ayopay' ) );
	}

	private static function mask_sensitive( array $data ): array {
		$masked_keys = array( 'private_key', 'client_secret', 'accessToken', 'Authorization', 'X-SIGNATURE' );

		foreach ( $data as $key => $value ) {
			if ( in_array( $key, $masked_keys, true ) && is_string( $value ) ) {
				$data[ $key ] = '***';
			} elseif ( is_array( $value ) ) {
				$data[ $key ] = self::mask_sensitive( $value );
			}
		}

		return $data;
	}
}
