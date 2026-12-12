<?php

defined( 'ABSPATH' ) || exit;

class Ayopay_Channels {

	public static function get_qris_channels(): array {
		return array(
			'BNC_QRIS'  => 'QRIS (Bank Neo Commerce)',
			'NOBU_QRIS' => 'QRIS (Bank Nobu)',
			'BSS_QRIS'  => 'QRIS (Bank Sahabat Sampoerna)',
		);
	}

	public static function get_va_channels(): array {
		return array(
			'VIRTUAL_ACCOUNT_BCA'     => 'BCA Virtual Account',
			'VIRTUAL_ACCOUNT_BNI'     => 'BNI Virtual Account',
			'VIRTUAL_ACCOUNT_BRI'     => 'BRI Virtual Account',
			'VIRTUAL_ACCOUNT_MANDIRI' => 'Mandiri Virtual Account',
			'VIRTUAL_ACCOUNT_CIMB'    => 'CIMB Niaga Virtual Account',
			'VIRTUAL_ACCOUNT_BSS'     => 'BSS Virtual Account',
		);
	}

	public static function get_ewallet_channels(): array {
		return array(
			'EMONEY_DANA_SNAP' => 'DANA',
		);
	}

	public static function get_retail_channels(): array {
		return array(
			'RETAIL_ALFAMART'      => 'Alfamart',
			'RETAIL_ALFAMIDI'      => 'Alfamidi',
			'RETAIL_PEGADAIAN'     => 'Pegadaian',
			'RETAIL_POS_INDONESIA' => 'Pos Indonesia',
			'RETAIL_DANDAN'        => 'Dan+Dan',
		);
	}

	public static function get_all_channels(): array {
		return array_merge(
			self::get_qris_channels(),
			self::get_va_channels(),
			self::get_ewallet_channels(),
			self::get_retail_channels()
		);
	}

	public static function get_va_partner_service_id(
		string $channel,
		string $environment = 'sandbox',
		string $customer_no = '',
		string $va_type = 'C'
	): string {
		$is_prod = ( 'production' === $environment );
		$is_open = ( 'O' === strtoupper( $va_type ) );

		$map = array(
			'VIRTUAL_ACCOUNT_BNI'     => $is_prod ? '98828222' : '98829172',
			'VIRTUAL_ACCOUNT_CIMB'    => '2056',
			'VIRTUAL_ACCOUNT_MANDIRI' => $is_open ? '86140' : '87319',
			'VIRTUAL_ACCOUNT_BRI'     => $is_open ? '15572' : '15573',
			'VIRTUAL_ACCOUNT_BSS'     => $is_prod ? '01500' : '10415',
			'VIRTUAL_ACCOUNT_BCA'     => $customer_no,
		);

		return $map[ $channel ] ?? '';
	}
}
