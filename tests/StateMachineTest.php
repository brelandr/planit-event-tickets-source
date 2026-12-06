<?php
use PHPUnit\Framework\TestCase;

class StateMachineTest extends TestCase {

	public function test_allowed_transitions() {
		$allowed = array(
			array( 'pending', 'paid' ),
			array( 'pending', 'expired' ),
			array( 'pending', 'cancelled' ),
			array( 'pending', 'failed' ),
			array( 'expired', 'paid' ),
			array( 'cancelled', 'paid' ),
			array( 'paid', 'refunded' ),
			array( 'paid', 'partially_refunded' ),
			array( 'paid', 'disputed' ),
			array( 'disputed', 'paid' ),
		);
		foreach ( $allowed as $pair ) {
			$this->assertTrue( TWTK_Orders::can_transition( $pair[0], $pair[1] ), implode( '->', $pair ) );
		}
	}

	public function test_forbidden_transitions() {
		$forbidden = array(
			array( 'paid', 'pending' ),
			array( 'paid', 'expired' ),
			array( 'paid', 'cancelled' ),
			array( 'failed', 'paid' ),
			array( 'refunded', 'paid' ),
			array( 'pending', 'refunded' ),
			array( 'pending', 'pending' ),
			array( 'nonsense', 'paid' ),
		);
		foreach ( $forbidden as $pair ) {
			$this->assertFalse( TWTK_Orders::can_transition( $pair[0], $pair[1] ), implode( '->', $pair ) );
		}
	}

	public function test_order_key_validation() {
		$key = TWTK_Orders::new_order_key();
		$this->assertTrue( TWTK_Orders::is_valid_key( $key ) );
		$this->assertFalse( TWTK_Orders::is_valid_key( 'short' ) );
		$this->assertFalse( TWTK_Orders::is_valid_key( str_repeat( '!', 32 ) ) );
		$this->assertNotSame( $key, TWTK_Orders::new_order_key() );
	}

	public function test_hold_minutes_clamped_to_stripe_safe_range() {
		$this->assertSame( 30, TWTK_Settings::clamp_hold( 5 ) );
		$this->assertSame( 30, TWTK_Settings::clamp_hold( 30 ) );
		$this->assertSame( 90, TWTK_Settings::clamp_hold( 90 ) );
		$this->assertSame( 120, TWTK_Settings::clamp_hold( 999 ) );
	}
}
