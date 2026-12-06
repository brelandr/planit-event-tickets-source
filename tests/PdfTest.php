<?php
use PHPUnit\Framework\TestCase;

class PdfTest extends TestCase {

	protected function setUp(): void {
		if ( ! class_exists( 'TWTK_Pdf' ) || ! TWTK_Pdf::available() ) {
			$this->markTestSkipped( 'QR library not loadable.' );
		}
	}

	private function ticket( array $over = array() ): array {
		return array_merge(
			array(
				'event_title' => 'Spring Gala',
				'when'        => 'Sat 9 May 2026, 7:00 pm',
				'where'       => 'Town Hall, 1 Main St',
				'type'        => 'General admission',
				'attendee'    => 'Jane Doe',
				'code'        => 'ABCD2345',
				'payload'     => 'planit1t:abc',
				'order_ref'   => 'Order #123',
				'footer'      => "Doors open at 6:30.\nNo refunds.",
			),
			$over
		);
	}

	/**
	 * Returns the content streams, one per page, in document order.
	 */
	private function streams( string $pdf ): array {
		preg_match_all( '/stream\n(.*?)\nendstream/s', $pdf, $m );
		return $m[1];
	}

	public function test_header_and_trailer() {
		$pdf = TWTK_Pdf::build( array( $this->ticket() ) );
		$this->assertStringStartsWith( '%PDF-1.4', $pdf );
		$this->assertStringEndsWith( '%%EOF', $pdf );
		$this->assertStringContainsString( '/BaseFont /Helvetica ', $pdf );
		$this->assertStringContainsString( '/BaseFont /Helvetica-Bold ', $pdf );
		$this->assertStringContainsString( '/WinAnsiEncoding', $pdf );
		$this->assertStringContainsString( '/Producer (PlanIt Event Tickets)', $pdf );
		$this->assertStringContainsString( '/Title (Spring Gala)', $pdf );
	}

	public function test_page_count_matches_ticket_count() {
		foreach ( array( 1, 3 ) as $count ) {
			$tickets = array();
			for ( $i = 0; $i < $count; $i++ ) {
				$tickets[] = $this->ticket( array( 'code' => 'CODE000' . $i, 'payload' => 'planit1t:' . $i ) );
			}
			$pdf = TWTK_Pdf::build( $tickets );
			$this->assertSame( $count, preg_match_all( '/\/Type \/Page /', $pdf ) );
			$this->assertStringContainsString( '/Count ' . $count . ' ', $pdf );
		}
	}

	public function test_xref_offsets_point_at_object_markers() {
		$pdf = TWTK_Pdf::build( array( $this->ticket(), $this->ticket( array( 'code' => 'ZZZZ9999' ) ) ) );
		$this->assertSame( 1, preg_match( '/startxref\n(\d+)\n%%EOF$/', $pdf, $m ) );
		$xref_pos = (int) $m[1];
		$this->assertSame( 'xref', substr( $pdf, $xref_pos, 4 ) );

		$this->assertSame( 1, preg_match( '/^xref\n0 (\d+)\n/', substr( $pdf, $xref_pos ), $head ) );
		$size = (int) $head[1];
		$this->assertStringContainsString( '/Size ' . $size . ' /Root 1 0 R', $pdf );

		$table = substr( $pdf, $xref_pos + strlen( $head[0] ) );
		$this->assertSame( $size, preg_match_all( '/^(\d{10}) (\d{5}) ([nf]) \n/m', $table, $entries, PREG_SET_ORDER ) );
		$this->assertCount( $size, $entries );
		$this->assertSame( 'f', $entries[0][3] );
		for ( $n = 1; $n < $size; $n++ ) {
			$this->assertSame( 'n', $entries[ $n ][3] );
			$offset = (int) $entries[ $n ][1];
			$this->assertSame( $n . ' 0 obj', substr( $pdf, $offset, strlen( $n . ' 0 obj' ) ), 'object ' . $n );
		}
		// Every entry is exactly 20 bytes.
		$this->assertSame( 20 * $size, strlen( substr( $pdf, $xref_pos + strlen( $head[0] ), 20 * $size ) ) );
		$this->assertSame( 'trailer', substr( $pdf, $xref_pos + strlen( $head[0] ) + ( 20 * $size ), 7 ) );
	}

	public function test_content_stream_length_is_exact() {
		$pdf = TWTK_Pdf::build( array( $this->ticket() ) );
		$this->assertSame( 1, preg_match( '/\/Length (\d+) >>\nstream\n/', $pdf, $m, PREG_OFFSET_CAPTURE ) );
		$start = $m[0][1] + strlen( $m[0][0] );
		$this->assertSame( "\nendstream", substr( $pdf, $start + (int) $m[1][0], 10 ) );
	}

	public function test_special_characters_are_escaped_and_encoded() {
		$pdf = TWTK_Pdf::build(
			array(
				$this->ticket(
					array(
						'event_title' => 'Café (VIP) \\ test',
						'attendee'    => "Evil) Tj ET\n(injected",
						'footer'      => 'Paren ( and ) and \\ slash',
					)
				),
			)
		);
		$this->assertNotSame( '', $pdf );
		$stream = $this->streams( $pdf )[0];
		// "é" is byte 0xE9 in Windows-1252.
		$this->assertStringContainsString( "(Caf\xE9 \\(VIP\\) \\\\ test) Tj", $stream );
		$this->assertStringContainsString( '(Evil\\) Tj ET \\(injected) Tj', $stream );
		$this->assertStringContainsString( '(Paren \\( and \\) and \\\\ slash) Tj', $stream );
		$this->assertStringNotContainsString( "\xC3\xA9", $stream );
		$this->assertStringContainsString( "/Title (Caf\xE9 \\(VIP\\) \\\\ test)", $pdf );

		// Still structurally sound.
		$this->assertSame( preg_match_all( '/^\d+ 0 obj$/m', $pdf ), preg_match_all( '/^endobj$/m', $pdf ) );
		$this->assertSame( substr_count( $pdf, "\nendstream" ), substr_count( $pdf, "stream\n" ) - substr_count( $pdf, "endstream\n" ) );
	}

	public function test_unrepresentable_characters_become_question_marks() {
		$pdf    = TWTK_Pdf::build( array( $this->ticket( array( 'attendee' => "Ann \u{1F600} Lee" ) ) ) );
		$stream = $this->streams( $pdf )[0];
		$this->assertMatchesRegularExpression( '/\(Ann \?+ Lee\) Tj/', $stream );
	}

	public function test_object_markers_balanced() {
		$pdf     = TWTK_Pdf::build( array( $this->ticket(), $this->ticket(), $this->ticket() ) );
		$objects = preg_match_all( '/^\d+ 0 obj$/m', $pdf );
		$this->assertSame( 5 + ( 2 * 3 ), $objects );
		$this->assertSame( $objects, preg_match_all( '/^endobj$/m', $pdf ) );
		$this->assertSame( 3, substr_count( $pdf, "\nendstream\nendobj" ) );
	}

	public function test_qr_is_drawn_as_filled_rectangles() {
		$pdf    = TWTK_Pdf::build( array( $this->ticket( array( 'payload' => 'planit1t:abc' ) ) ) );
		$stream = $this->streams( $pdf )[0];
		$this->assertGreaterThan( 20, preg_match_all( '/^[\d.]+ [\d.]+ [\d.]+ [\d.]+ re$/m', $stream ) );
		$this->assertMatchesRegularExpression( '/^f$/m', $stream );
		$this->assertStringContainsString( "0 g\n", $stream );
		// Runs are merged, so far fewer rectangles than modules (version 1-3 = at most 29x29 modules).
		$this->assertLessThan( 29 * 29 / 2, preg_match_all( '/ re$/m', $stream ) );
	}

	public function test_human_code_and_hint_are_printed() {
		$stream = $this->streams( TWTK_Pdf::build( array( $this->ticket() ) ) )[0];
		$this->assertStringContainsString( '/F2 20 Tf', $stream );
		$this->assertStringContainsString( '(ABCD2345) Tj', $stream );
		$this->assertStringContainsString( '(Show this code at the door) Tj', $stream );
		$this->assertStringContainsString( '/F1 9 Tf', $stream );
	}

	public function test_output_is_deterministic() {
		$this->assertSame( TWTK_Pdf::build( array( $this->ticket() ) ), TWTK_Pdf::build( array( $this->ticket() ) ) );
		$this->assertStringNotContainsString( '/CreationDate', TWTK_Pdf::build( array( $this->ticket() ) ) );
	}

	public function test_empty_or_invalid_input_returns_empty_string() {
		$this->assertSame( '', TWTK_Pdf::build( array() ) );
		$this->assertSame( '', TWTK_Pdf::build( array( $this->ticket( array( 'payload' => '' ) ) ) ) );
		$this->assertSame( '', TWTK_Pdf::build( array( $this->ticket( array( 'code' => '' ) ) ) ) );
		$this->assertSame( '', TWTK_Pdf::build( array( array( 'event_title' => 'No QR' ) ) ) );
	}

	public function test_long_title_wraps_to_at_most_three_lines() {
		$title  = str_repeat( 'Extraordinarily Long Festival Name ', 30 );
		$pdf    = TWTK_Pdf::build( array( $this->ticket( array( 'event_title' => $title ) ) ) );
		$stream = $this->streams( $pdf )[0];
		$this->assertSame( 3, substr_count( $stream, '/F2 22 Tf' ) );
		$this->assertStringContainsString( '...) Tj', $stream );

		$short = $this->streams( TWTK_Pdf::build( array( $this->ticket() ) ) )[0];
		$this->assertSame( 1, substr_count( $short, '/F2 22 Tf' ) );

		$unbroken = $this->streams( TWTK_Pdf::build( array( $this->ticket( array( 'event_title' => str_repeat( 'W', 180 ) ) ) ) ) )[0];
		$this->assertLessThanOrEqual( 3, substr_count( $unbroken, '/F2 22 Tf' ) );
	}

	public function test_text_stays_inside_the_page() {
		$title  = str_repeat( 'Wide WWWW ', 40 );
		$stream = $this->streams( TWTK_Pdf::build( array( $this->ticket( array( 'event_title' => $title, 'footer' => str_repeat( 'wide words ', 80 ) ) ) ) ) )[0];
		preg_match_all( '/(-?[\d.]+) (-?[\d.]+) Td /', $stream, $pos, PREG_SET_ORDER );
		$this->assertNotEmpty( $pos );
		foreach ( $pos as $p ) {
			$this->assertGreaterThanOrEqual( 0, (float) $p[1] );
			$this->assertLessThan( 595, (float) $p[1] );
			$this->assertGreaterThan( 0, (float) $p[2] );
			$this->assertLessThan( 842, (float) $p[2] );
		}
	}

	public function test_footer_is_wrapped() {
		$footer = str_repeat( 'Please arrive early and bring photo ID. ', 8 );
		$stream = $this->streams( TWTK_Pdf::build( array( $this->ticket( array( 'footer' => $footer ) ) ) ) )[0];
		$this->assertGreaterThan( 2, substr_count( $stream, '/F1 9 Tf' ) );
	}

	public function test_filename_is_safe() {
		$name = TWTK_Pdf::filename( 'Spring Gala 2026!', 'ABCD2345' );
		$this->assertSame( 'ticket-spring-gala-2026-ABCD2345.pdf', $name );

		foreach ( array( '../../etc/passwd', 'a/b\\c', "x\0y", '', '<script>' ) as $title ) {
			$name = TWTK_Pdf::filename( $title, '../CODE/9' );
			$this->assertStringEndsWith( '.pdf', $name );
			$this->assertDoesNotMatchRegularExpression( '#[/\\\\\x00]#', $name );
			$this->assertStringNotContainsString( '..', $name );
			$this->assertMatchesRegularExpression( '/^[A-Za-z0-9._-]+$/', $name );
		}
		$this->assertSame( 'ticket.pdf', TWTK_Pdf::filename( '', '' ) );
	}
}
