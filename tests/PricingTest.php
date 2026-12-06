<?php
use PHPUnit\Framework\TestCase;

class PricingTest extends TestCase {

	public function test_base_price_when_no_tiers() {
		$this->assertSame( 5000, TWTK_Pricing::resolve( 5000, array(), time() ) );
	}

	public function test_early_bird_applies_until_cutoff_then_base() {
		$cutoff = strtotime( '2027-03-01 23:59:59 UTC' );
		$tiers  = array(
			array(
				'until'       => gmdate( 'Y-m-d\TH:i:s\Z', $cutoff ),
				'price_minor' => 4000,
			),
		);
		$this->assertSame( 4000, TWTK_Pricing::resolve( 5000, $tiers, $cutoff - 10 ) );
		$this->assertSame( 4000, TWTK_Pricing::resolve( 5000, $tiers, $cutoff ) );
		$this->assertSame( 5000, TWTK_Pricing::resolve( 5000, $tiers, $cutoff + 1 ) );
	}

	public function test_earliest_matching_tier_wins() {
		$tiers = array(
			array(
				'until'       => '2027-01-31T23:59:59Z',
				'price_minor' => 3000,
			),
			array(
				'until'       => '2027-02-28T23:59:59Z',
				'price_minor' => 4000,
			),
		);
		$this->assertSame( 3000, TWTK_Pricing::resolve( 5000, $tiers, strtotime( '2027-01-15 UTC' ) ) );
		$this->assertSame( 4000, TWTK_Pricing::resolve( 5000, $tiers, strtotime( '2027-02-15 UTC' ) ) );
		$this->assertSame( 5000, TWTK_Pricing::resolve( 5000, $tiers, strtotime( '2027-03-15 UTC' ) ) );
	}

	public function test_parse_text_date_only_means_end_of_day() {
		$parsed = TWTK_Pricing::parse_text( "2027-03-01 = 40\n", 'usd', new DateTimeZone( 'UTC' ) );
		$this->assertSame( array(), $parsed['errors'] );
		$this->assertCount( 1, $parsed['tiers'] );
		$this->assertSame( '2027-03-01T23:59:59Z', $parsed['tiers'][0]['until'] );
		$this->assertSame( 4000, $parsed['tiers'][0]['price_minor'] );
	}

	public function test_parse_text_reports_bad_lines() {
		$parsed = TWTK_Pricing::parse_text( "nonsense\n2027-03-01 = abc", 'usd', new DateTimeZone( 'UTC' ) );
		$this->assertCount( 2, $parsed['errors'] );
		$this->assertSame( array(), $parsed['tiers'] );
	}
}
