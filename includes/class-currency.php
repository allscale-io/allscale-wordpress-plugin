<?php
/**
 * ISO ↔ AllScale currency-enum mapping.
 *
 * Source of truth: the AllScale checkout skill currency table.
 *
 * @package Allscale\Checkout
 */

namespace Allscale\Checkout;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Currency {

	const STABLE_COIN_USDT = 1;

	/**
	 * ISO 4217 → AllScale enum integer.
	 *
	 * @var array<string,int>
	 */
	private static $map = array(
		'USD' => 1,
		'AUD' => 9,
		'CAD' => 27,
		'CNY' => 31,
		'EUR' => 44,
		'GBP' => 48,
		'HKD' => 57,
		'JPY' => 72,
		'SGD' => 126,
	);

	/**
	 * Look up the AllScale enum integer for an ISO 4217 code.
	 *
	 * @param string $iso ISO 4217 code (case insensitive).
	 * @return int|null Null when unsupported.
	 */
	public static function to_enum( $iso ) {
		$iso = strtoupper( (string) $iso );
		return isset( self::$map[ $iso ] ) ? self::$map[ $iso ] : null;
	}

	/**
	 * Whether the ISO 4217 code is supported by AllScale.
	 *
	 * @param string $iso ISO 4217 code.
	 * @return bool
	 */
	public static function is_supported( $iso ) {
		return self::to_enum( $iso ) !== null;
	}

	/**
	 * List of supported ISO 4217 codes.
	 *
	 * @return string[]
	 */
	public static function supported_codes() {
		return array_keys( self::$map );
	}

	/**
	 * Trim insignificant trailing zeros (and any dangling decimal point) from a
	 * decimal amount string, for display only. On-chain amounts are stored at full
	 * token precision (e.g. "9.910611000000000000"); this renders them as "9.910611".
	 * Non-numeric or integer-form strings are returned unchanged.
	 *
	 * @param string $amount Decimal amount as stored.
	 * @return string        Display-friendly amount.
	 */
	public static function trim_amount( $amount ) {
		$amount = (string) $amount;
		if ( ! is_numeric( $amount ) || strpos( $amount, '.' ) === false ) {
			return $amount;
		}
		$amount = rtrim( $amount, '0' );
		$amount = rtrim( $amount, '.' );
		return '' === $amount ? '0' : $amount;
	}
}
