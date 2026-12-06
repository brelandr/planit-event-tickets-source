<?php
use PHPUnit\Framework\TestCase;

class MoneyTest extends TestCase {

	public function test_to_minor_two_decimal_currency() {
		$this->assertSame( 4000, TWTK_Money::to_minor( '40', 'usd' ) );
		$this->assertSame( 1050, TWTK_Money::to_minor( '10.5', 'usd' ) );
		$this->assertSame( 1999, TWTK_Money::to_minor( '19.99', 'USD' ) );
		$this->assertSame( 0, TWTK_Money::to_minor( '0', 'usd' ) );
	}

	public function test_to_minor_rejects_extra_decimals_and_garbage() {
		$this->assertNull( TWTK_Money::to_minor( '1.234', 'usd' ) );
		$this->assertNull( TWTK_Money::to_minor( 'abc', 'usd' ) );
		$this->assertNull( TWTK_Money::to_minor( '-5', 'usd' ) );
	}

	public function test_zero_decimal_currency() {
		$this->assertSame( 500, TWTK_Money::to_minor( '500', 'jpy' ) );
		$this->assertNull( TWTK_Money::to_minor( '5.5', 'jpy' ) );
		$this->assertSame( '500', TWTK_Money::to_decimal( 500, 'jpy' ) );
	}

	public function test_to_decimal() {
		$this->assertSame( '19.99', TWTK_Money::to_decimal( 1999, 'usd' ) );
		$this->assertSame( '0.05', TWTK_Money::to_decimal( 5, 'usd' ) );
	}

	public function test_format_free_label() {
		$this->assertSame( 'Free', TWTK_Money::format( 0, 'usd', true ) );
		$this->assertStringContainsString( '10.00', TWTK_Money::format( 1000, 'usd' ) );
	}
}
