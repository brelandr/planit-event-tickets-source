<?php
/**
 * Money helpers (integer minor units only, R-019).
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Convert between decimal strings and integer minor units, and format for display.
 */
class TWTK_Money {

	/**
	 * Zero-decimal currencies (Stripe list).
	 *
	 * @var string[]
	 */
	const ZERO_DECIMAL = array( 'bif', 'clp', 'djf', 'gnf', 'jpy', 'kmf', 'krw', 'mga', 'pyg', 'rwf', 'ugx', 'vnd', 'vuv', 'xaf', 'xof', 'xpf' );

	/**
	 * Currency symbols for display.
	 *
	 * @var array<string,string>
	 */
	const SYMBOLS = array(
		'usd' => '$',
		'cad' => 'CA$',
		'aud' => 'A$',
		'eur' => '€',
		'gbp' => '£',
		'jpy' => '¥',
		'mxn' => 'MX$',
	);

	/**
	 * Normalise a currency code to 3 lowercase letters.
	 *
	 * @param string $currency Raw code.
	 * @return string
	 */
	public static function normalize_currency( $currency ) {
		$currency = strtolower( preg_replace( '/[^a-zA-Z]/', '', (string) $currency ) );
		return 3 === strlen( $currency ) ? $currency : 'usd';
	}

	/**
	 * Number of decimal places for a currency.
	 *
	 * @param string $currency Currency code.
	 * @return int
	 */
	public static function exponent( $currency ) {
		return in_array( self::normalize_currency( $currency ), self::ZERO_DECIMAL, true ) ? 0 : 2;
	}

	/**
	 * Convert a decimal string ("40", "40.5", "1,200.00") to minor units without floats.
	 *
	 * @param string $decimal  Decimal amount typed by an admin.
	 * @param string $currency Currency code.
	 * @return int|null Null when the text is not a valid non-negative amount.
	 */
	public static function to_minor( $decimal, $currency = 'usd' ) {
		$decimal = trim( str_replace( array( ',', ' ' ), '', (string) $decimal ) );
		if ( '' === $decimal ) {
			return 0;
		}
		if ( ! preg_match( '/^\d+(\.\d+)?$/', $decimal ) ) {
			return null;
		}
		$exp   = self::exponent( $currency );
		$parts = explode( '.', $decimal );
		$whole = $parts[0];
		$frac  = isset( $parts[1] ) ? $parts[1] : '';
		if ( strlen( $frac ) > $exp ) {
			// More decimals than the currency allows: reject instead of silently rounding money.
			if ( '' !== rtrim( substr( $frac, $exp ), '0' ) ) {
				return null;
			}
			$frac = substr( $frac, 0, $exp );
		}
		$frac   = str_pad( $frac, $exp, '0' );
		$digits = $whole . $frac;
		if ( strlen( ltrim( $digits, '0' ) ) > 12 ) {
			return null; // Absurdly large; also keeps us far from integer overflow.
		}
		return (int) $digits;
	}

	/**
	 * Decimal string for an input field (no symbol, no thousands separator).
	 *
	 * @param int    $minor    Minor units.
	 * @param string $currency Currency code.
	 * @return string
	 */
	public static function to_decimal( $minor, $currency = 'usd' ) {
		$minor = (int) $minor;
		$exp   = self::exponent( $currency );
		if ( 0 === $exp ) {
			return (string) $minor;
		}
		$neg   = $minor < 0 ? '-' : '';
		$abs   = abs( $minor );
		$whole = intdiv( $abs, 100 );
		return $neg . $whole . '.' . str_pad( (string) ( $abs % 100 ), 2, '0', STR_PAD_LEFT );
	}

	/**
	 * Human readable amount, e.g. "$40.00" or "Free".
	 *
	 * @param int    $minor      Minor units.
	 * @param string $currency   Currency code.
	 * @param bool   $free_label Return "Free" for zero.
	 * @return string
	 */
	public static function format( $minor, $currency = 'usd', $free_label = false ) {
		$minor = (int) $minor;
		if ( $free_label && 0 === $minor ) {
			return function_exists( '__' ) ? __( 'Free', 'planit-event-tickets' ) : 'Free';
		}
		$cur    = self::normalize_currency( $currency );
		$symbol = isset( self::SYMBOLS[ $cur ] ) ? self::SYMBOLS[ $cur ] : strtoupper( $cur ) . ' ';
		$exp    = self::exponent( $cur );
		$abs    = abs( $minor );
		if ( 0 === $exp ) {
			$text = number_format( $abs, 0, '.', ',' );
		} else {
			$text = number_format( intdiv( $abs, 100 ), 0, '.', ',' ) . '.' . str_pad( (string) ( $abs % 100 ), 2, '0', STR_PAD_LEFT );
		}
		return ( $minor < 0 ? '-' : '' ) . $symbol . $text;
	}
}
