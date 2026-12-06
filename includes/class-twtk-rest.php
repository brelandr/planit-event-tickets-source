<?php
/**
 * REST routes: planit-tickets/v1 (webhook, checkout, order status).
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Public routes are explicit named callbacks that document why they are public.
 */
class TWTK_Rest {

	const NAMESPACE_V1 = 'planit-tickets/v1';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Routes.
	 *
	 * @return void
	 */
	public static function register_routes() {
		register_rest_route(
			self::NAMESPACE_V1,
			'/stripe-webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( 'TWTK_Gateway_Stripe', 'rest_webhook' ),
				'permission_callback' => array( __CLASS__, 'permission_public_webhook' ),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/paypal-webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( 'TWTK_Gateway_PayPal', 'rest_webhook' ),
				'permission_callback' => array( __CLASS__, 'permission_public_webhook' ),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/square-webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( 'TWTK_Gateway_Square', 'rest_webhook' ),
				'permission_callback' => array( __CLASS__, 'permission_public_webhook' ),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/checkout',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_checkout' ),
				'permission_callback' => array( __CLASS__, 'permission_public_checkout' ),
				'args'                => array(
					'event_id'      => array(
						'required'          => true,
						'validate_callback' => static function ( $value ) {
							return is_numeric( $value ) && (int) $value > 0;
						},
						'sanitize_callback' => 'absint',
					),
					'items'         => array(
						'required'          => true,
						'validate_callback' => static function ( $value ) {
							return is_array( $value );
						},
					),
					'buyer'         => array(
						'required'          => true,
						'validate_callback' => static function ( $value ) {
							return is_array( $value );
						},
					),
					'attendees'     => array(
						'required'          => false,
						'validate_callback' => static function ( $value ) {
							return is_array( $value );
						},
					),
					'same_as_buyer' => array(
						'required'          => false,
						'sanitize_callback' => 'rest_sanitize_boolean',
					),
					'promo_code'    => array(
						'required'          => false,
						'validate_callback' => static function ( $value ) {
							return is_string( $value ) && strlen( $value ) <= 80;
						},
						'sanitize_callback' => array( 'TWTK_Promo', 'normalize' ),
					),
					'answers'       => array(
						'required'          => false,
						'validate_callback' => static function ( $value ) {
							return is_array( $value );
						},
					),
					'waivers'       => array(
						'required'          => false,
						'validate_callback' => static function ( $value ) {
							return is_array( $value );
						},
					),
					'waiver_names'  => array(
						'required'          => false,
						'validate_callback' => static function ( $value ) {
							return is_array( $value );
						},
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/order-status',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_order_status' ),
				'permission_callback' => array( __CLASS__, 'permission_public_order_status' ),
				'args'                => array(
					'order_key' => array(
						'required'          => true,
						'validate_callback' => static function ( $value ) {
							return TWTK_Orders::is_valid_key( (string) $value );
						},
					),
				),
			)
		);
	}

	/**
	 * Intentionally public: Stripe, PayPal and Square call these server-to-server and cannot log in.
	 * Authentication happens inside each callback: Stripe's signature header is verified against the
	 * raw body with the webhook signing secret (with a timestamp tolerance); PayPal's transmission
	 * headers are verified by PayPal's verify-webhook-signature API against our webhook ID; Square's HMAC-SHA256 signature is checked against our signature key.
	 *
	 * @return bool
	 */
	public static function permission_public_webhook() {
		return true;
	}

	/**
	 * Intentionally public: buyers are not logged in. Protection is the checkout guard
	 * (signed form token, honeypot, rate limits, hold caps, optional captcha) plus the
	 * `twtk_checkout_allowed` gate inside TWTK_Checkout::validate().
	 *
	 * @return bool
	 */
	public static function permission_public_checkout() {
		return true;
	}

	/**
	 * Intentionally public: the front-end ticket page polls this. It returns a status word only
	 * and requires the unguessable 32-character order key; requests are rate limited.
	 *
	 * @return bool
	 */
	public static function permission_public_order_status() {
		return true;
	}

	/**
	 * POST /checkout
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_checkout( $request ) {
		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			$params = $request->get_body_params();
		}
		$guard = array();
		foreach ( array( 'twtk_website', 'twtk_form_token', 'twec_captcha_token', 'cf-turnstile-response', 'g-recaptcha-response' ) as $key ) {
			if ( isset( $params[ $key ] ) && is_scalar( $params[ $key ] ) ) {
				$guard[ $key ] = (string) $params[ $key ];
			}
		}
		$result = TWTK_Checkout::process(
			array(
				'event_id'      => (int) $request->get_param( 'event_id' ),
				'items'         => (array) $request->get_param( 'items' ),
				'buyer'         => (array) $request->get_param( 'buyer' ),
				'attendees'     => (array) $request->get_param( 'attendees' ),
				'same_as_buyer' => (bool) $request->get_param( 'same_as_buyer' ),
				'promo_code'    => (string) $request->get_param( 'promo_code' ),
				'answers'       => (array) $request->get_param( 'answers' ),
				'waivers'       => (array) $request->get_param( 'waivers' ),
				'waiver_names'  => (array) $request->get_param( 'waiver_names' ),
				'guard'         => $guard,
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return new WP_REST_Response(
			array(
				'order_key'    => $result['order_key'],
				'checkout_url' => $result['redirect'],
				'free'         => $result['free'],
			),
			200
		);
	}

	/**
	 * GET /order-status
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_order_status( $request ) {
		if ( ! TWTK_Guard::throttle( 'status_' . TWTK_Guard::ip_hash(), 120, 10 * MINUTE_IN_SECONDS ) ) {
			return new WP_Error( 'twtk_rate_limited', __( 'Too many requests.', 'planit-event-tickets' ), array( 'status' => 429 ) );
		}
		$order    = TWTK_Orders::get_by_key( (string) $request->get_param( 'order_key' ) );
		$response = new WP_REST_Response(
			array( 'status' => $order ? $order['status'] : 'unknown' ),
			200
		);
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}
}
