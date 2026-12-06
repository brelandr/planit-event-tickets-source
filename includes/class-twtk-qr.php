<?php
/**
 * QR code rendering (chillerlan/php-qrcode, MIT; bundled via Composer).
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * PNG (needs GD) for emails and SVG (no extension needed) for the web ticket page.
 */
class TWTK_QR {

	/**
	 * Is the QR library loaded?
	 *
	 * @return bool
	 */
	public static function available() {
		return class_exists( '\chillerlan\QRCode\QRCode' );
	}

	/**
	 * Can we produce PNG images (library + GD)?
	 *
	 * @return bool
	 */
	public static function png_available() {
		return self::available() && extension_loaded( 'gd' ) && function_exists( 'imagecreatetruecolor' );
	}

	/**
	 * PNG bytes for a payload, or an empty string when unavailable.
	 *
	 * @param string $payload Text to encode.
	 * @param int    $scale   Pixels per module.
	 * @return string
	 */
	public static function png( $payload, $scale = 6 ) {
		if ( ! self::png_available() ) {
			return '';
		}
		try {
			$options = new \chillerlan\QRCode\QROptions(
				array(
					'version'          => \chillerlan\QRCode\QRCode::VERSION_AUTO,
					'eccLevel'         => \chillerlan\QRCode\Common\EccLevel::M,
					'outputType'       => \chillerlan\QRCode\Output\QROutputInterface::GDIMAGE_PNG,
					'outputBase64'     => false,
					'scale'            => max( 3, (int) $scale ),
					'quietzoneSize'    => 2,
					'imageTransparent' => false,
				)
			);
			$out     = ( new \chillerlan\QRCode\QRCode( $options ) )->render( (string) $payload );
			return is_string( $out ) ? $out : '';
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/**
	 * Inline SVG markup (no XML header) for a payload, or empty string when unavailable.
	 *
	 * The markup is generated from a numeric matrix, so it contains only fixed SVG elements.
	 *
	 * @param string $payload Text to encode.
	 * @return string
	 */
	public static function svg( $payload ) {
		if ( ! self::available() ) {
			return '';
		}
		try {
			$options = new \chillerlan\QRCode\QROptions(
				array(
					'version'            => \chillerlan\QRCode\QRCode::VERSION_AUTO,
					'eccLevel'           => \chillerlan\QRCode\Common\EccLevel::M,
					'outputType'         => \chillerlan\QRCode\Output\QROutputInterface::MARKUP_SVG,
					'outputBase64'       => false,
					'quietzoneSize'      => 2,
					'drawLightModules'   => false,
					'svgAddXmlStructure' => false,
					'addQuietzone'       => true,
				)
			);
			$svg     = ( new \chillerlan\QRCode\QRCode( $options ) )->render( (string) $payload );
			$svg     = is_string( $svg ) ? preg_replace( '/^<\?xml[^>]*\?>\s*/', '', $svg ) : '';
			return is_string( $svg ) ? $svg : '';
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/**
	 * Allowed tags for printing the SVG through wp_kses().
	 *
	 * @return array<string,array<string,bool>>
	 */
	public static function svg_allowed_html() {
		$common = array(
			'class' => true,
			'fill'  => true,
			'style' => true,
		);
		return array(
			'svg'  => array_merge(
				$common,
				array(
					'xmlns'               => true,
					'viewbox'             => true,
					'preserveaspectratio' => true,
					'role'                => true,
					'aria-label'          => true,
					'width'               => true,
					'height'              => true,
				)
			),
			'g'    => $common,
			'path' => array_merge( $common, array( 'd' => true ) ),
			'rect' => array_merge(
				$common,
				array(
					'x'      => true,
					'y'      => true,
					'width'  => true,
					'height' => true,
				)
			),
		);
	}
}
