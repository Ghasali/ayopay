<?php
/**
 * Ayolinx payment channels and PartnerServiceId mappings.
 */

defined( 'ABSPATH' ) || exit;

class Ayopay_Channels {

	/**
	 * QRIS channels.
	 *
	 * @return array<string, string>
	 */
	public static function get_qris_channels(): array {
		return array(
			'BNC_QRIS'  => 'QRIS (Bank Neo Commerce / BNC)',
			'NOBU_QRIS' => 'QRIS (Bank Nobu)',
			'BSS_QRIS'  => 'QRIS (Bank Sahabat Sampoerna / BSS)',
		);
	}

	/**
	 * Virtual Account channels.
	 *
	 * @return array<string, string>
	 */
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

	/**
	 * E-Wallet channels.
	 *
	 * @return array<string, string>
	 */
	public static function get_ewallet_channels(): array {
		return array(
			'EMONEY_DANA_SNAP' => 'DANA (SNAP)',
		);
	}

	/**
	 * Retail / Convenience Store channels.
	 *
	 * @return array<string, string>
	 */
	public static function get_retail_channels(): array {
		return array(
			'RETAIL_ALFAMART'      => 'Alfamart',
			'RETAIL_ALFAMIDI'      => 'Alfamidi',
			'RETAIL_PEGADAIAN'     => 'Pegadaian',
			'RETAIL_POS_INDONESIA' => 'Pos Indonesia',
			'RETAIL_DANDAN'        => 'Dan+Dan',
		);
	}

	/**
	 * All supported channels for Payment Link.
	 *
	 * @return array<string, string>
	 */
	public static function get_all_channels(): array {
		return array_merge(
			self::get_qris_channels(),
			self::get_va_channels(),
			self::get_ewallet_channels(),
			self::get_retail_channels()
		);
	}

	/**
	 * Default PartnerServiceId for Virtual Account channels per environment & VA type (C = Close, O = Open).
	 * Based on Ayolinx PartnerServiceId documentation.
	 *
	 * @param string $channel     Channel code (e.g. VIRTUAL_ACCOUNT_BNI).
	 * @param string $environment sandbox|production.
	 * @param string $customer_no Customer No (used for BCA).
	 * @param string $va_type     C (Close) or O (Open).
	 * @return string
	 */
	public static function get_va_partner_service_id(
		string $channel,
		string $environment = 'sandbox',
		string $customer_no = '',
		string $va_type = 'C'
	): string {
		$is_prod = ( 'production' === $environment );
		$is_open = ( 'O' === strtoupper( $va_type ) );

		switch ( $channel ) {
			case 'VIRTUAL_ACCOUNT_BNI':
				return $is_prod ? '98828222' : '98829172';
			case 'VIRTUAL_ACCOUNT_CIMB':
				return '2056';
			case 'VIRTUAL_ACCOUNT_MANDIRI':
				return $is_open ? '86140' : '87319';
			case 'VIRTUAL_ACCOUNT_BRI':
				return $is_open ? '15572' : '15573';
			case 'VIRTUAL_ACCOUNT_BSS':
				return $is_prod ? '01500' : '10415';
			case 'VIRTUAL_ACCOUNT_BCA':
				return $customer_no;
			default:
				return '';
		}
	}
}
