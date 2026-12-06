<?php
/**
 * Early-bird price tiers (pure logic, R-013).
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Price tier resolution. Tiers look like `[{"until":"2027-03-01T05:59:59Z","price_minor":3000}]`.
 */
class TWTK_Pricing {

	/**
	 * Price in effect at a moment: the earliest tier whose `until` has not passed (the `until` second itself is still included) wins,
	 * otherwise the base price.
	 *
	 * @param int                            $base_minor Base price.
	 * @param array<int,array<string,mixed>> $tiers      Tiers with ISO `until` and `price_minor`.
	 * @param int                            $ts         Unix timestamp to price at.
	 * @return int
	 */
	public static function resolve( $base_minor, array $tiers, $ts ) {
		$ts      = (int) $ts;
		$best    = null;
		$best_ts = null;
		foreach ( $tiers as $tier ) {
			if ( ! is_array( $tier ) || ! isset( $tier['until'], $tier['price_minor'] ) ) {
				continue;
			}
			$until = strtotime( (string) $tier['until'] );
			if ( false === $until || $until < $ts ) {
				continue;
			}
			if ( null === $best_ts || $until < $best_ts ) {
				$best_ts = $until;
				$best    = max( 0, (int) $tier['price_minor'] );
			}
		}
		return null === $best ? max( 0, (int) $base_minor ) : $best;
	}

	/**
	 * Parse admin text, one tier per line: `2027-03-01 18:00 = 30.00`, into normalised tiers.
	 *
	 * A date without a time means the end of that day in the given timezone.
	 *
	 * @param string       $text     Raw textarea content.
	 * @param string       $currency Currency code.
	 * @param DateTimeZone $tz       Site timezone.
	 * @return array{tiers:array<int,array<string,mixed>>,errors:string[]}
	 */
	public static function parse_text( $text, $currency, DateTimeZone $tz ) {
		$tiers  = array();
		$errors = array();
		$lines  = preg_split( '/\r\n|\r|\n/', (string) $text );
		foreach ( (array) $lines as $i => $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$bits = explode( '=', $line );
			if ( 2 !== count( $bits ) ) {
				$errors[] = sprintf( /* translators: %d: line number */ __( 'Line %d: use "date = price".', 'planit-event-tickets' ), $i + 1 );
				continue;
			}
			$when  = trim( $bits[0] );
			$price = TWTK_Money::to_minor( trim( $bits[1] ), $currency );
			if ( null === $price ) {
				$errors[] = sprintf( /* translators: %d: line number */ __( 'Line %d: invalid price.', 'planit-event-tickets' ), $i + 1 );
				continue;
			}
			$date_only = (bool) preg_match( '/^\d{4}-\d{2}-\d{2}$/', $when );
			try {
				$dt = new DateTimeImmutable( $when . ( $date_only ? ' 23:59:59' : '' ), $tz );
			} catch ( Exception $e ) {
				$errors[] = sprintf( /* translators: %d: line number */ __( 'Line %d: invalid date.', 'planit-event-tickets' ), $i + 1 );
				continue;
			}
			$tiers[] = array(
				'until'       => $dt->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' ),
				'price_minor' => $price,
			);
		}
		usort(
			$tiers,
			static function ( $a, $b ) {
				return strcmp( $a['until'], $b['until'] );
			}
		);
		return array(
			'tiers'  => $tiers,
			'errors' => $errors,
		);
	}

	/**
	 * Render tiers back to the admin text format in the given timezone.
	 *
	 * @param array<int,array<string,mixed>> $tiers    Tiers.
	 * @param string                         $currency Currency.
	 * @param DateTimeZone                   $tz       Timezone.
	 * @return string
	 */
	public static function to_text( array $tiers, $currency, DateTimeZone $tz ) {
		$lines = array();
		foreach ( $tiers as $tier ) {
			if ( ! isset( $tier['until'], $tier['price_minor'] ) ) {
				continue;
			}
			try {
				$dt = new DateTimeImmutable( (string) $tier['until'] );
			} catch ( Exception $e ) {
				continue;
			}
			$lines[] = $dt->setTimezone( $tz )->format( 'Y-m-d H:i' ) . ' = ' . TWTK_Money::to_decimal( (int) $tier['price_minor'], $currency );
		}
		return implode( "\n", $lines );
	}
}
