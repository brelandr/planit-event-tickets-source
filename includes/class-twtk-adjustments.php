<?php
/**
 * Order-level service fee and tax. Integer minor units only, half-up rounding, no floats.
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pass-through fee and tax.
 *
 * Total = (subtotal - discount) + fee + tax, where tax is added on top (exclusive) or already inside the
 * prices (inclusive, only reported). Percentages are stored as basis points (825 = 8.25%).
 */
class TWTK_Adjustments {

	const MAX_BPS = 5000;

	/**
	 * Parse a percentage typed by an admin ("8.25") into basis points. Null when invalid.
	 *
	 * @param mixed $text Raw text.
	 * @return int|null
	 */
	public static function percent_to_bps( $text ) {
		$text = trim( str_replace( ',', '.', (string) $text ) );
		if ( '' === $text ) {
			return 0;
		}
		if ( ! preg_match( '/^\d{1,3}(\.\d{1,2})?$/', $text ) ) {
			return null;
		}
		$parts = explode( '.', $text );
		$frac  = isset( $parts[1] ) ? str_pad( $parts[1], 2, '0' ) : '00';
		$bps   = ( (int) $parts[0] * 100 ) + (int) $frac;
		return $bps > self::MAX_BPS ? null : $bps;
	}

	/**
	 * Basis points as a percentage string for an input field.
	 *
	 * @param int $bps Basis points.
	 * @return string
	 */
	public static function bps_to_percent( $bps ) {
		$bps = (int) $bps;
		if ( 0 === $bps ) {
			return '';
		}
		$text = intdiv( $bps, 100 ) . '.' . str_pad( (string) ( $bps % 100 ), 2, '0', STR_PAD_LEFT );
		return rtrim( rtrim( $text, '0' ), '.' );
	}

	/**
	 * Active configuration for a currency.
	 *
	 * @param string $currency Currency code.
	 * @return array{fee_bps:int,fee_fixed:int,fee_label:string,tax_mode:string,tax_bps:int,tax_label:string,tax_on_fee:bool}
	 */
	public static function config( $currency ) {
		$fixed = TWTK_Money::to_minor( (string) TWTK_Settings::get( 'fee_fixed', '' ), $currency );
		$mode  = (string) TWTK_Settings::get( 'tax_mode', 'off' );
		$fee_l = trim( (string) TWTK_Settings::get( 'fee_label', '' ) );
		$tax_l = trim( (string) TWTK_Settings::get( 'tax_label', '' ) );
		$cfg   = array(
			'fee_bps'   => (int) self::percent_to_bps( TWTK_Settings::get( 'fee_percent', '' ) ),
			'fee_fixed' => null === $fixed ? 0 : (int) $fixed,
			'fee_label' => '' === $fee_l ? __( 'Service fee', 'planit-event-tickets' ) : $fee_l,
			'tax_mode'  => in_array( $mode, array( 'exclusive', 'inclusive' ), true ) ? $mode : 'off',
			'tax_bps'   => (int) self::percent_to_bps( TWTK_Settings::get( 'tax_percent', '' ) ),
			'tax_label' => '' === $tax_l ? __( 'Tax', 'planit-event-tickets' ) : $tax_l,
			'tax_on_fee' => 'no' !== TWTK_Settings::get( 'tax_on_fee', 'yes' ),
		);
		/**
		 * Filter the fee and tax configuration (per currency, per site).
		 *
		 * @param array<string,mixed> $cfg      Configuration.
		 * @param string              $currency Currency code.
		 */
		return (array) apply_filters( 'twtk_adjustments_config', $cfg, $currency );
	}

	/**
	 * Round a * bps / 10000 half up, integers only.
	 *
	 * @param int $amount Amount in minor units.
	 * @param int $bps    Basis points.
	 * @return int
	 */
	public static function percent_of( $amount, $bps ) {
		$amount = (int) $amount;
		$bps    = (int) $bps;
		if ( $amount <= 0 || $bps <= 0 ) {
			return 0;
		}
		return intdiv( ( $amount * $bps ) + 5000, 10000 );
	}

	/**
	 * Compute fee, tax and the amount to charge. Pure: pass the configuration in.
	 *
	 * @param int                 $net Amount after discount, in minor units.
	 * @param array<string,mixed> $cfg Configuration from config().
	 * @return array{net:int,fee:int,tax:int,tax_included:bool,total:int}
	 */
	public static function compute( $net, array $cfg ) {
		$net = max( 0, (int) $net );
		$out = array(
			'net'          => $net,
			'fee'          => 0,
			'tax'          => 0,
			'tax_included' => false,
			'total'        => $net,
		);
		if ( 0 === $net ) {
			return $out; // Free orders never carry a fee or tax.
		}
		$fee_bps = isset( $cfg['fee_bps'] ) ? (int) $cfg['fee_bps'] : 0;
		$fixed   = isset( $cfg['fee_fixed'] ) ? max( 0, (int) $cfg['fee_fixed'] ) : 0;
		$fee     = self::percent_of( $net, $fee_bps ) + $fixed;

		$mode    = isset( $cfg['tax_mode'] ) ? (string) $cfg['tax_mode'] : 'off';
		$tax_bps = isset( $cfg['tax_bps'] ) ? (int) $cfg['tax_bps'] : 0;
		$taxable = $net + ( ! empty( $cfg['tax_on_fee'] ) ? $fee : 0 );
		$tax     = 0;
		if ( 'exclusive' === $mode && $tax_bps > 0 ) {
			$tax = self::percent_of( $taxable, $tax_bps );
		} elseif ( 'inclusive' === $mode && $tax_bps > 0 ) {
			// Tax already inside the gross amount: gross * rate / (1 + rate).
			$tax                = intdiv( ( $taxable * $tax_bps ) + intdiv( 10000 + $tax_bps, 2 ), 10000 + $tax_bps );
			$out['tax_included'] = true;
		}
		$out['fee'] = $fee;
		$out['tax'] = $tax;
		$out['total'] = $net + $fee + ( $out['tax_included'] ? 0 : $tax );
		return $out;
	}

	/**
	 * Compute for an order currency using the saved settings.
	 *
	 * @param int    $net      Amount after discount.
	 * @param string $currency Currency code.
	 * @return array{net:int,fee:int,tax:int,tax_included:bool,total:int}
	 */
	public static function for_net( $net, $currency ) {
		$cfg = self::config( $currency );
		/**
		 * Filter the computed fee/tax for an order.
		 *
		 * @param array<string,mixed> $result Result of compute().
		 * @param int                 $net    Amount after discount.
		 */
		return (array) apply_filters( 'twtk_adjustments_result', self::compute( $net, $cfg ), (int) $net );
	}

	/**
	 * Lines to send to a payment gateway so the itemised amounts add up to the order total.
	 *
	 * Returns an empty array when the order cannot be itemised exactly (a discount is applied, or the lines
	 * do not sum to the total); gateways then send one line for the whole amount.
	 *
	 * @param array<string,mixed>            $order Order row.
	 * @param array<int,array<string,mixed>> $items Order item rows.
	 * @return array<int,array{name:string,qty:int,unit:int,extra:bool}>
	 */
	public static function gateway_lines( array $order, array $items ) {
		if ( (int) ( isset( $order['discount_minor'] ) ? $order['discount_minor'] : 0 ) > 0 ) {
			return array();
		}
		$lines = array();
		$sum   = 0;
		foreach ( $items as $item ) {
			$unit = (int) $item['unit_price_minor'];
			$qty  = (int) $item['qty'];
			if ( $unit <= 0 || $qty <= 0 ) {
				continue;
			}
			$sum    += $unit * $qty;
			$lines[] = array(
				'name'  => (string) $item['name_snapshot'],
				'qty'   => $qty,
				'unit'  => $unit,
				'extra' => false,
			);
		}
		$fee = (int) ( isset( $order['fee_minor'] ) ? $order['fee_minor'] : 0 );
		if ( $fee > 0 ) {
			$sum    += $fee;
			$lines[] = array(
				'name'  => self::fee_label(),
				'qty'   => 1,
				'unit'  => $fee,
				'extra' => true,
			);
		}
		$tax = (int) ( isset( $order['tax_minor'] ) ? $order['tax_minor'] : 0 );
		if ( $tax > 0 && empty( $order['tax_included'] ) ) {
			$sum    += $tax;
			$lines[] = array(
				'name'  => self::tax_label(),
				'qty'   => 1,
				'unit'  => $tax,
				'extra' => true,
			);
		}
		if ( empty( $lines ) || ( isset( $order['total_minor'] ) && $sum !== (int) $order['total_minor'] ) ) {
			return array();
		}
		return $lines;
	}

	/**
	 * Fee label.
	 *
	 * @return string
	 */
	public static function fee_label() {
		$label = trim( (string) TWTK_Settings::get( 'fee_label', '' ) );
		return '' === $label ? __( 'Service fee', 'planit-event-tickets' ) : $label;
	}

	/**
	 * Tax label.
	 *
	 * @return string
	 */
	public static function tax_label() {
		$label = trim( (string) TWTK_Settings::get( 'tax_label', '' ) );
		return '' === $label ? __( 'Tax', 'planit-event-tickets' ) : $label;
	}

	/**
	 * Breakdown rows for display (checkout, order page, emails). Each: label, amount (signed minor), key.
	 *
	 * @param array<string,mixed> $order Order row or a validated cart (keys subtotal_minor|subtotal, etc.).
	 * @return array<int,array{key:string,label:string,minor:int,note:string}>
	 */
	public static function breakdown( array $order ) {
		$rows     = array();
		$discount = (int) ( isset( $order['discount_minor'] ) ? $order['discount_minor'] : 0 );
		$fee      = (int) ( isset( $order['fee_minor'] ) ? $order['fee_minor'] : 0 );
		$tax      = (int) ( isset( $order['tax_minor'] ) ? $order['tax_minor'] : 0 );
		if ( $discount > 0 ) {
			$code   = isset( $order['promo_code'] ) ? (string) $order['promo_code'] : '';
			$rows[] = array(
				'key'   => 'discount',
				'label' => '' === $code ? __( 'Discount', 'planit-event-tickets' ) : sprintf(
					/* translators: %s: promo code */
					__( 'Discount (%s)', 'planit-event-tickets' ),
					$code
				),
				'minor' => -$discount,
				'note'  => '',
			);
		}
		if ( $fee > 0 ) {
			$rows[] = array(
				'key'   => 'fee',
				'label' => self::fee_label(),
				'minor' => $fee,
				'note'  => '',
			);
		}
		if ( $tax > 0 ) {
			$included = ! empty( $order['tax_included'] );
			$rows[]   = array(
				'key'   => 'tax',
				'label' => self::tax_label(),
				'minor' => $tax,
				'note'  => $included ? __( 'included in the total', 'planit-event-tickets' ) : '',
			);
		}
		return $rows;
	}
}
