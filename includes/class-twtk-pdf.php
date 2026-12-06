<?php
/**
 * Dependency-free PDF writer for printable tickets.
 *
 * Produces a PDF 1.4 document (one A4 portrait page per ticket) using only the core Helvetica and
 * Helvetica-Bold fonts. The QR code is drawn as vector rectangles from the chillerlan/php-qrcode matrix
 * (MIT; bundled via Composer, see TWTK_QR). No external PDF library and no embedded timestamp, so the
 * output is deterministic for the same input.
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds printable ticket PDFs.
 */
class TWTK_Pdf {

	const PAGE_WIDTH  = 595;
	const PAGE_HEIGHT = 842;
	const MARGIN      = 50;

	const MAX_FIELD     = 200;
	const MAX_FOOTER    = 600;
	const MAX_PAYLOAD   = 1000;
	const QR_SIZE       = 260;
	const QR_QUIET      = 4;
	const QR_MIN_BOTTOM = 190;

	/**
	 * Can PDFs be built (is the QR library loaded)?
	 *
	 * @return bool
	 */
	public static function available(): bool {
		return TWTK_QR::available();
	}

	/**
	 * Build a PDF with one A4 page per ticket.
	 *
	 * Each ticket is an array of strings: event_title, when, where, type, attendee, code (required),
	 * payload (required, encoded in the QR), order_ref, footer. Returns '' when there are no tickets,
	 * the QR library is unavailable, or a ticket lacks a code or payload.
	 *
	 * @param array $tickets List of ticket arrays.
	 * @return string PDF bytes, or ''.
	 */
	public static function build( array $tickets ): string {
		$tickets = array_values( $tickets );
		if ( array() === $tickets || ! self::available() ) {
			return '';
		}
		try {
			$streams = array();
			foreach ( $tickets as $ticket ) {
				if ( ! is_array( $ticket ) ) {
					return '';
				}
				$stream = self::page_stream( $ticket );
				if ( '' === $stream ) {
					return '';
				}
				$streams[] = $stream;
			}
			$first = isset( $tickets[0]['event_title'] ) ? (string) $tickets[0]['event_title'] : '';
			return self::assemble( $streams, self::pdf_text( self::clip( $first, self::MAX_FIELD ) ) );
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/**
	 * Safe download file name: ticket-<slug>-<code>.pdf.
	 *
	 * @param string $event_title Event title.
	 * @param string $code        Human ticket code.
	 * @return string
	 */
	public static function filename( string $event_title, string $code ): string {
		$title = $event_title;
		if ( function_exists( 'remove_accents' ) ) {
			$title = remove_accents( $title );
		}
		if ( function_exists( 'sanitize_title' ) ) {
			$slug = sanitize_title( $title );
		} else {
			$slug = trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( $title ) ), '-' );
		}
		$slug = trim( preg_replace( '/[^A-Za-z0-9-]+/', '', (string) $slug ), '-' );
		$slug = trim( substr( $slug, 0, 40 ), '-' );
		$code = preg_replace( '/[^A-Za-z0-9]+/', '', (string) $code );
		$code = substr( (string) $code, 0, 32 );

		$name = 'ticket';
		if ( '' !== $slug ) {
			$name .= '-' . $slug;
		}
		if ( '' !== $code ) {
			$name .= '-' . $code;
		}
		$name .= '.pdf';

		if ( function_exists( 'sanitize_file_name' ) ) {
			$name = sanitize_file_name( $name );
		} else {
			$name = preg_replace( '/[^A-Za-z0-9._-]+/', '-', $name );
		}
		// Belt and braces: only a flat, plain name may leave this method.
		$name = preg_replace( '/[^A-Za-z0-9._-]+/', '', (string) $name );
		if ( ! preg_match( '/\.pdf$/', $name ) ) {
			$name = 'ticket.pdf';
		}
		return $name;
	}

	/**
	 * Assemble the document from page content streams.
	 *
	 * @param string[] $streams Page content streams (binary strings).
	 * @param string   $title   Escaped Windows-1252 title for /Info.
	 * @return string
	 */
	private static function assemble( array $streams, $title ) {
		$objects    = array();
		$objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
		$objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
		$objects[5] = '<< /Producer (PlanIt Event Tickets) /Title (' . $title . ') >>';

		$kids = array();
		$next = 6;
		foreach ( $streams as $stream ) {
			$page_id    = $next++;
			$content_id = $next++;
			$kids[]     = $page_id . ' 0 R';

			$objects[ $page_id ]    = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . self::PAGE_WIDTH . ' ' . self::PAGE_HEIGHT . '] '
				. '/Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ' . $content_id . ' 0 R >>';
			$objects[ $content_id ] = '<< /Length ' . strlen( $stream ) . " >>\nstream\n" . $stream . "\nendstream";
		}
		$objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
		$objects[2] = '<< /Type /Pages /Kids [' . implode( ' ', $kids ) . '] /Count ' . count( $kids ) . ' >>';
		ksort( $objects );

		$pdf     = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
		$offsets = array();
		foreach ( $objects as $id => $body ) {
			$offsets[ $id ] = strlen( $pdf );
			$pdf           .= $id . " 0 obj\n" . $body . "\nendobj\n";
		}
		$count    = count( $objects ) + 1;
		$xref_pos = strlen( $pdf );
		$pdf     .= "xref\n0 " . $count . "\n";
		$pdf     .= "0000000000 65535 f \n";
		foreach ( $offsets as $offset ) {
			$pdf .= sprintf( "%010d 00000 n \n", $offset );
		}
		$pdf .= 'trailer
<< /Size ' . $count . ' /Root 1 0 R /Info 5 0 R >>
startxref
' . $xref_pos . "\n%%EOF";
		return $pdf;
	}

	/**
	 * Content stream for one ticket page ('' when the ticket is unusable).
	 *
	 * @param array $ticket Ticket fields.
	 * @return string
	 */
	private static function page_stream( array $ticket ) {
		$payload = isset( $ticket['payload'] ) ? (string) $ticket['payload'] : '';
		$code    = self::clip( isset( $ticket['code'] ) ? (string) $ticket['code'] : '', 40 );
		if ( '' === $payload || strlen( $payload ) > self::MAX_PAYLOAD || '' === trim( $code ) ) {
			return '';
		}
		$matrix = self::qr_matrix( $payload );
		if ( array() === $matrix ) {
			return '';
		}

		$field = static function ( $key ) use ( $ticket ) {
			return self::clip( isset( $ticket[ $key ] ) ? (string) $ticket[ $key ] : '', self::MAX_FIELD );
		};

		$left  = self::MARGIN;
		$width = self::PAGE_WIDTH - ( 2 * self::MARGIN );
		$out   = "0 g\n";

		// Title: up to three wrapped lines, then a thin rule.
		$y     = self::PAGE_HEIGHT - 60;
		$title = $field( 'event_title' );
		if ( '' === $title ) {
			$title = __( 'Event ticket', 'planit-event-tickets' );
		}
		foreach ( self::wrap( self::to_win1252( $title ), 22, true, $width, 3 ) as $line ) {
			$out .= self::text( $left, $y, true, 22, $line );
			$y   -= 27;
		}
		$y   += 27 - 14;
		$out .= '0.6 G 0.75 w ' . self::num( $left ) . ' ' . self::num( $y ) . ' m ' . self::num( $left + $width ) . ' ' . self::num( $y ) . " l S\n";
		$y   -= 26;

		// Labelled detail lines.
		$rows = array(
			array( __( 'When', 'planit-event-tickets' ), $field( 'when' ) ),
			array( __( 'Where', 'planit-event-tickets' ), $field( 'where' ) ),
			array( __( 'Ticket', 'planit-event-tickets' ), $field( 'type' ) ),
			array( __( 'Attendee', 'planit-event-tickets' ), $field( 'attendee' ) ),
			array( __( 'Order', 'planit-event-tickets' ), $field( 'order_ref' ) ),
		);
		foreach ( $rows as $row ) {
			if ( '' === trim( $row[1] ) ) {
				continue;
			}
			$out  .= self::text( $left, $y, true, 11, self::to_win1252( self::clip( $row[0], 30 ) ) );
			$lines = self::wrap( self::to_win1252( $row[1] ), 12, false, $width - 85, 2 );
			foreach ( $lines as $line ) {
				$out .= self::text( $left + 85, $y, false, 12, $line );
				$y   -= 15;
			}
			$y -= 6;
		}

		// QR code: white quiet zone box, black modules merged into horizontal runs.
		$modules = count( $matrix );
		$top     = $y - 8;
		$max_box = $top - self::QR_MIN_BOTTOM;
		$size    = min( (float) self::QR_SIZE, $max_box * $modules / ( $modules + ( 2 * self::QR_QUIET ) ) );
		$size    = max( 100.0, $size );
		$module  = $size / $modules;
		$quiet   = self::QR_QUIET * $module;
		$box     = $size + ( 2 * $quiet );
		$box_x   = ( self::PAGE_WIDTH - $box ) / 2;
		$qr_x    = $box_x + $quiet;
		$qr_top  = $top - $quiet;
		$out    .= "1 g\n" . self::num( $box_x ) . ' ' . self::num( $top - $box ) . ' ' . self::num( $box ) . ' ' . self::num( $box ) . " re f\n0 g\n";
		foreach ( $matrix as $row_index => $row ) {
			$col = 0;
			while ( $col < $modules ) {
				if ( empty( $row[ $col ] ) ) {
					++$col;
					continue;
				}
				$start = $col;
				while ( $col < $modules && ! empty( $row[ $col ] ) ) {
					++$col;
				}
				$out .= self::num( $qr_x + ( $start * $module ) ) . ' '
					. self::num( $qr_top - ( ( $row_index + 1 ) * $module ) ) . ' '
					. self::num( ( $col - $start ) * $module ) . ' '
					. self::num( $module ) . " re\n";
			}
		}
		$out .= "f\n";

		// Human code and hint, centred under the QR box.
		$bottom   = $top - $box;
		$code_pdf = self::to_win1252( $code );
		$out     .= self::text( ( self::PAGE_WIDTH - self::text_width( $code_pdf, 20, true ) ) / 2, $bottom - 22, true, 20, $code_pdf );
		$hint     = self::to_win1252( __( 'Show this code at the door', 'planit-event-tickets' ) );
		$out     .= '0.35 g ' . self::text( ( self::PAGE_WIDTH - self::text_width( $hint, 10, false ) ) / 2, $bottom - 40, false, 10, $hint ) . "0 g\n";

		// Footer: grey 9pt text at the bottom, wrapped.
		$footer = isset( $ticket['footer'] ) ? self::clip( (string) $ticket['footer'], self::MAX_FOOTER, true ) : '';
		if ( '' !== trim( $footer ) ) {
			$lines = array();
			foreach ( explode( "\n", $footer ) as $paragraph ) {
				$wrapped = self::wrap( self::to_win1252( $paragraph ), 9, false, $width, 8 );
				$lines   = array_merge( $lines, $wrapped ? $wrapped : array( '' ) );
			}
			$lines = array_slice( $lines, 0, 8 );
			$fy    = 50 + ( ( count( $lines ) - 1 ) * 11 );
			$out  .= '0.4 g ';
			foreach ( $lines as $line ) {
				if ( '' !== $line ) {
					$out .= self::text( $left, $fy, false, 9, $line );
				}
				$fy -= 11;
			}
		}
		return $out;
	}

	/**
	 * QR matrix as rows of booleans (dark = true), no quiet zone; empty array on failure.
	 *
	 * @param string $payload Text to encode.
	 * @return array<int,array<int,bool>>
	 */
	private static function qr_matrix( $payload ) {
		try {
			$options = new \chillerlan\QRCode\QROptions(
				array(
					'version'      => \chillerlan\QRCode\QRCode::VERSION_AUTO,
					'eccLevel'     => \chillerlan\QRCode\Common\EccLevel::M,
					'addQuietzone' => false,
				)
			);
			$qrcode  = new \chillerlan\QRCode\QRCode( $options );
			$qrcode->addByteSegment( $payload );
			$rows = $qrcode->getQRMatrix()->getMatrix( true );
			return array_values( array_map( 'array_values', $rows ) );
		} catch ( \Throwable $e ) {
			return array();
		}
	}

	/**
	 * One text-showing operation. $text is already Windows-1252 and unescaped.
	 *
	 * @param float  $x    X position.
	 * @param float  $y    Baseline Y position.
	 * @param bool   $bold Bold font.
	 * @param int    $size Font size in points.
	 * @param string $text Windows-1252 text.
	 * @return string
	 */
	private static function text( $x, $y, $bold, $size, $text ) {
		return 'BT /' . ( $bold ? 'F2' : 'F1' ) . ' ' . (int) $size . ' Tf ' . self::num( $x ) . ' ' . self::num( $y ) . ' Td (' . self::escape( $text ) . ") Tj ET\n";
	}

	/**
	 * Escape a Windows-1252 string for a PDF literal string object.
	 *
	 * @param string $text Windows-1252 text.
	 * @return string
	 */
	private static function escape( $text ) {
		$text = preg_replace( '/[\x00-\x1F\x7F]+/', ' ', (string) $text );
		return str_replace( array( '\\', '(', ')' ), array( '\\\\', '\\(', '\\)' ), $text );
	}

	/**
	 * UTF-8 text to an escaped Windows-1252 PDF string body.
	 *
	 * @param string $utf8 Text.
	 * @return string
	 */
	private static function pdf_text( $utf8 ) {
		return self::escape( self::to_win1252( $utf8 ) );
	}

	/**
	 * Locale-independent number for PDF content.
	 *
	 * @param float $value Number.
	 * @return string
	 */
	private static function num( $value ) {
		$out = rtrim( rtrim( sprintf( '%.2F', (float) $value ), '0' ), '.' );
		return ( '' === $out || '-0' === $out ) ? '0' : $out;
	}

	/**
	 * Normalise, strip control characters and clip to a number of characters (UTF-8 in, UTF-8 out).
	 *
	 * @param string $text       Text.
	 * @param int    $max        Maximum characters.
	 * @param bool   $keep_lines Keep newlines (footer).
	 * @return string
	 */
	private static function clip( $text, $max, $keep_lines = false ) {
		$text = (string) $text;
		if ( ! preg_match( '//u', $text ) ) {
			if ( function_exists( 'mb_convert_encoding' ) ) {
				$text = mb_convert_encoding( $text, 'UTF-8', 'UTF-8' );
			} elseif ( function_exists( 'iconv' ) ) {
				$text = iconv( 'UTF-8', 'UTF-8//IGNORE', $text );
			} else {
				$text = preg_replace( '/[^\x00-\x7F]/', '?', $text );
			}
			$text = is_string( $text ) ? $text : '';
		}
		if ( $keep_lines ) {
			$text = str_replace( array( "\r\n", "\r" ), "\n", $text );
			$text = preg_replace( '/[\x00-\x09\x0B-\x1F\x7F]|[\x{0080}-\x{009F}]/u', ' ', $text );
		} else {
			$text = preg_replace( '/[\x00-\x1F\x7F]|[\x{0080}-\x{009F}]/u', ' ', $text );
		}
		$text  = is_string( $text ) ? trim( $text ) : '';
		$chars = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );
		if ( is_array( $chars ) && count( $chars ) > $max ) {
			$text = implode( '', array_slice( $chars, 0, $max ) );
		}
		return $text;
	}

	/**
	 * UTF-8 to Windows-1252 bytes; unrepresentable characters become '?'.
	 *
	 * @param string $utf8 Clean UTF-8 text.
	 * @return string
	 */
	private static function to_win1252( $utf8 ) {
		$utf8  = (string) $utf8;
		$chars = preg_split( '//u', $utf8, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $chars ) ) {
			return preg_replace( '/[^\x20-\x7E]/', '?', $utf8 );
		}
		$out = '';
		foreach ( $chars as $char ) {
			if ( 1 === strlen( $char ) ) {
				$out .= $char;
				continue;
			}
			$converted = '';
			if ( function_exists( 'iconv' ) ) {
				$result    = iconv( 'UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $char );
				$converted = is_string( $result ) ? $result : '';
			} elseif ( function_exists( 'mb_convert_encoding' ) ) {
				$converted = (string) mb_convert_encoding( $char, 'Windows-1252', 'UTF-8' );
			}
			$converted = preg_replace( '/[\x00-\x1F\x7F]+/', '', $converted );
			$out      .= ( is_string( $converted ) && '' !== $converted ) ? $converted : '?';
		}
		return preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $out );
	}

	/**
	 * Wrap Windows-1252 text to a width; excess lines are cut with "...".
	 *
	 * @param string $text      Windows-1252 text.
	 * @param int    $size      Font size.
	 * @param bool   $bold      Bold font.
	 * @param float  $max_width Available width in points.
	 * @param int    $max_lines Maximum lines.
	 * @return string[]
	 */
	private static function wrap( $text, $size, $bold, $max_width, $max_lines ) {
		$words = preg_split( '/ +/', trim( (string) $text ), -1, PREG_SPLIT_NO_EMPTY );
		$lines = array();
		$line  = '';
		foreach ( (array) $words as $word ) {
			// Hard-break words wider than a whole line.
			while ( self::text_width( $word, $size, $bold ) > $max_width ) {
				$fit      = 1;
				$word_len = strlen( $word );
				while ( $fit < $word_len && self::text_width( substr( $word, 0, $fit + 1 ), $size, $bold ) <= $max_width ) {
					++$fit;
				}
				if ( '' !== $line ) {
					$lines[] = $line;
					$line    = '';
				}
				$lines[] = substr( $word, 0, $fit );
				$word    = (string) substr( $word, $fit );
			}
			if ( '' === $word ) {
				continue;
			}
			$try = ( '' === $line ) ? $word : $line . ' ' . $word;
			if ( '' !== $line && self::text_width( $try, $size, $bold ) > $max_width ) {
				$lines[] = $line;
				$line    = $word;
			} else {
				$line = $try;
			}
		}
		if ( '' !== $line ) {
			$lines[] = $line;
		}
		if ( count( $lines ) > $max_lines ) {
			$lines = array_slice( $lines, 0, $max_lines );
			$last  = rtrim( $lines[ $max_lines - 1 ] );
			while ( '' !== $last && self::text_width( $last . '...', $size, $bold ) > $max_width ) {
				$last = rtrim( substr( $last, 0, -1 ) );
			}
			$lines[ $max_lines - 1 ] = $last . '...';
		}
		return $lines;
	}

	/**
	 * Width of Windows-1252 text in points (Helvetica AFM widths for ASCII, an average for the rest).
	 *
	 * @param string $text Windows-1252 text.
	 * @param int    $size Font size.
	 * @param bool   $bold Bold font.
	 * @return float
	 */
	private static function text_width( $text, $size, $bold ) {
		$table = $bold ? self::widths_bold() : self::widths_regular();
		$other = $bold ? 611 : 556;
		$sum   = 0;
		$len   = strlen( $text );
		for ( $i = 0; $i < $len; $i++ ) {
			$ord  = ord( $text[ $i ] );
			$sum += ( $ord >= 32 && $ord <= 126 ) ? $table[ $ord - 32 ] : $other;
		}
		return $sum * $size / 1000;
	}

	/**
	 * Helvetica glyph widths for ASCII 32..126 (1/1000 em).
	 *
	 * @return int[]
	 */
	private static function widths_regular() {
		return array(
			278,
			278,
			355,
			556,
			556,
			889,
			667,
			191,
			333,
			333,
			389,
			584,
			278,
			333,
			278,
			278,
			556,
			556,
			556,
			556,
			556,
			556,
			556,
			556,
			556,
			556,
			278,
			278,
			584,
			584,
			584,
			556,
			1015,
			667,
			667,
			722,
			722,
			667,
			611,
			778,
			722,
			278,
			500,
			667,
			556,
			833,
			722,
			778,
			667,
			778,
			722,
			667,
			611,
			722,
			667,
			944,
			667,
			667,
			611,
			278,
			278,
			278,
			469,
			556,
			333,
			556,
			556,
			500,
			556,
			556,
			278,
			556,
			556,
			222,
			222,
			500,
			222,
			833,
			556,
			556,
			556,
			556,
			333,
			500,
			278,
			556,
			500,
			722,
			500,
			500,
			500,
			334,
			260,
			334,
			584,
		);
	}

	/**
	 * Helvetica-Bold glyph widths for ASCII 32..126 (1/1000 em).
	 *
	 * @return int[]
	 */
	private static function widths_bold() {
		return array(
			278,
			333,
			474,
			556,
			556,
			889,
			722,
			238,
			333,
			333,
			389,
			584,
			278,
			333,
			278,
			278,
			556,
			556,
			556,
			556,
			556,
			556,
			556,
			556,
			556,
			556,
			333,
			333,
			584,
			584,
			584,
			611,
			975,
			722,
			722,
			722,
			722,
			667,
			611,
			778,
			722,
			278,
			556,
			722,
			611,
			833,
			722,
			778,
			667,
			778,
			722,
			667,
			611,
			722,
			667,
			944,
			667,
			667,
			611,
			333,
			278,
			333,
			584,
			556,
			333,
			556,
			611,
			556,
			611,
			556,
			333,
			611,
			611,
			278,
			278,
			556,
			278,
			889,
			611,
			611,
			611,
			611,
			389,
			556,
			333,
			611,
			556,
			778,
			556,
			556,
			500,
			389,
			280,
			389,
			584,
		);
	}
}
