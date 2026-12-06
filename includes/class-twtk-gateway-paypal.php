<?php
/**
 * PayPal Orders v2 gateway and the ticket PayPal webhook (SPEC section 7, R-039).
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * PayPal gateway. Reuses PlanIt's PayPal client ID/secret and test/live mode; has its own webhook route
 * and its own webhook ID (a PayPal webhook ID is only valid for the URL it was created for).
 *
 * Money rules:
 * - `custom_id` is `twtk-{order id}` and never an event ID. PlanIt reads a numeric `custom_id` (or an
 *   `invoice_id` of `twec-{event}`) as "this event's featured listing was paid", so ours must not look
 *   like either (R-032).
 * - The buyer returning from PayPal proves nothing. Tickets are issued only from PayPal's own capture
 *   response or a signature-verified webhook, and only when amount, currency and order match.
 * - Capture, create and refund calls carry a PayPal-Request-Id so a retry can never charge or refund twice.
 */
class TWTK_Gateway_PayPal {

	const ID_PATTERN = '/^[A-Za-z0-9_-]{5,64}$/';

	/**
	 * Currencies PayPal accepts that this plugin can format safely. HUF and TWD are left out: PayPal treats
	 * them as whole-unit currencies while Stripe (and so PlanIt's amount settings) treats them as two-decimal.
	 *
	 * @var string[]
	 */
	const SUPPORTED_CURRENCIES = array( 'aud', 'brl', 'cad', 'cny', 'czk', 'dkk', 'eur', 'hkd', 'ils', 'jpy', 'myr', 'mxn', 'nzd', 'nok', 'php', 'pln', 'gbp', 'sgd', 'sek', 'chf', 'thb', 'usd' );

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'allow_paypal_redirect_hosts' ) );
	}

	/**
	 * Let wp_safe_redirect() send buyers to PayPal's approval page.
	 *
	 * @param string[] $hosts Allowed hosts.
	 * @return string[]
	 */
	public static function allow_paypal_redirect_hosts( $hosts ) {
		$hosts[] = 'www.paypal.com';
		$hosts[] = 'www.sandbox.paypal.com';
		return $hosts;
	}

	/**
	 * PlanIt's settings (option twec_settings is shared by free and premium).
	 *
	 * @return array<string,mixed>
	 */
	private static function planit_settings() {
		$s = get_option( 'twec_settings', array() );
		return is_array( $s ) ? $s : array();
	}

	/**
	 * Test (sandbox) or live, from PlanIt's payment mode.
	 *
	 * @return string
	 */
	public static function mode() {
		return TWTK_Gateway_Stripe::mode();
	}

	/**
	 * API base URL for the current mode.
	 *
	 * @return string
	 */
	public static function api_base() {
		return 'live' === self::mode() ? 'https://api-m.paypal.com' : 'https://api-m.sandbox.paypal.com';
	}

	/**
	 * Client ID for the current mode.
	 *
	 * @return string
	 */
	public static function client_id() {
		$s   = self::planit_settings();
		$key = 'live' === self::mode() ? 'paypal_live_client_id' : 'paypal_test_client_id';
		return isset( $s[ $key ] ) ? trim( (string) $s[ $key ] ) : '';
	}

	/**
	 * Client secret for the current mode (never logged, never output).
	 *
	 * @return string
	 */
	private static function client_secret() {
		$s   = self::planit_settings();
		$key = 'live' === self::mode() ? 'paypal_live_client_secret' : 'paypal_test_client_secret';
		return isset( $s[ $key ] ) ? trim( (string) $s[ $key ] ) : '';
	}

	/**
	 * Currency configured in PlanIt's payment settings.
	 *
	 * @return string
	 */
	public static function currency() {
		return TWTK_Gateway_Stripe::currency();
	}

	/**
	 * Whether PayPal can charge in this currency.
	 *
	 * @param string $currency Currency code.
	 * @return bool
	 */
	public static function supports_currency( $currency ) {
		return in_array( TWTK_Money::normalize_currency( $currency ), self::SUPPORTED_CURRENCIES, true );
	}

	/**
	 * Whether credentials exist for the current mode.
	 *
	 * @return bool
	 */
	public static function is_configured() {
		return '' !== self::client_id() && '' !== self::client_secret();
	}

	/**
	 * Truncate to PayPal's field limits without cutting a multibyte character.
	 *
	 * @param string $text  Text.
	 * @param int    $limit Max characters.
	 * @return string
	 */
	private static function clip( $text, $limit ) {
		$text = wp_strip_all_tags( (string) $text );
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $limit ) : substr( $text, 0, $limit );
	}

	/**
	 * Order ID from a custom_id of the form twtk-{id}.
	 *
	 * @param mixed $custom_id Value from PayPal.
	 * @return int 0 when it is not one of ours.
	 */
	public static function order_id_from_custom_id( $custom_id ) {
		if ( is_string( $custom_id ) && preg_match( '/^twtk-(\d{1,12})$/', $custom_id, $m ) ) {
			return (int) $m[1];
		}
		return 0;
	}

	/**
	 * Cached OAuth access token.
	 *
	 * @return string|WP_Error
	 */
	private static function access_token() {
		$client_id = self::client_id();
		$secret    = self::client_secret();
		if ( '' === $client_id || '' === $secret ) {
			return new WP_Error( 'twtk_paypal_config', __( 'Payments are not configured yet. Please contact the event organiser.', 'planit-event-tickets' ), array( 'status' => 503 ) );
		}
		$cache_key = 'twtk_pp_at_' . md5( self::mode() . $client_id );
		$cached    = get_transient( $cache_key );
		if ( is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}
		$response = wp_safe_remote_post(
			self::api_base() . '/v1/oauth2/token',
			array(
				'timeout' => 25,
				'headers' => array(
					'Authorization' => 'Basic ' . base64_encode( $client_id . ':' . $secret ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic auth header, not obfuscation.
					'Content-Type'  => 'application/x-www-form-urlencoded',
				),
				'body'    => 'grant_type=client_credentials',
			)
		);
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'twtk_paypal_http', __( 'We could not reach the payment processor. Please try again in a moment.', 'planit-event-tickets' ), array( 'status' => 502 ) );
		}
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) || ! is_array( $body ) || empty( $body['access_token'] ) ) {
			return new WP_Error( 'twtk_paypal_auth', __( 'The payment processor rejected the saved credentials.', 'planit-event-tickets' ), array( 'status' => 502 ) );
		}
		$ttl = isset( $body['expires_in'] ) ? max( 60, (int) $body['expires_in'] - 120 ) : 600;
		set_transient( $cache_key, (string) $body['access_token'], $ttl );
		return (string) $body['access_token'];
	}

	/**
	 * One API call. Tests (and other code) can answer it through the twtk_paypal_pre_request filter.
	 *
	 * @param string                          $method  HTTP method.
	 * @param string                          $path    Path below the API base, starting with a slash.
	 * @param array<string,mixed>|string|null $body Request body (array is JSON encoded; a string is sent as is).
	 * @param array<string,string>            $headers Extra headers.
	 * @return array{code:int,body:array<string,mixed>|null}|WP_Error
	 */
	private static function request( $method, $path, $body = null, array $headers = array() ) {
		/**
		 * Short-circuit a PayPal API call (tests).
		 *
		 * @param array{code:int,body:array<string,mixed>|null}|WP_Error|null $result Null to make the real call.
		 * @param string                                                      $method Method.
		 * @param string                                                      $path   Path.
		 * @param array<string,mixed>|string|null                             $body   Body.
		 * @param array<string,string>                                        $headers Extra headers (PayPal-Request-Id and similar).
		 */
		$pre = apply_filters( 'twtk_paypal_pre_request', null, $method, $path, $body, $headers );
		if ( null !== $pre ) {
			return $pre;
		}
		$token = self::access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$args = array(
			'method'  => $method,
			'timeout' => 25,
			'headers' => array_merge(
				array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
				),
				$headers
			),
		);
		if ( null !== $body ) {
			$args['body'] = is_string( $body ) ? $body : wp_json_encode( $body );
		}
		$response = wp_safe_remote_request( self::api_base() . $path, $args );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'twtk_paypal_http', __( 'We could not reach the payment processor. Please try again in a moment.', 'planit-event-tickets' ), array( 'status' => 502 ) );
		}
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return array(
			'code' => (int) wp_remote_retrieve_response_code( $response ),
			'body' => is_array( $decoded ) ? $decoded : null,
		);
	}

	/**
	 * PayPal's error "issue" (for example INSTRUMENT_DECLINED) from an error body.
	 *
	 * @param array<string,mixed>|null $body Decoded body.
	 * @return string
	 */
	private static function error_issue( $body ) {
		if ( is_array( $body ) && isset( $body['details'][0]['issue'] ) && is_string( $body['details'][0]['issue'] ) ) {
			return strtoupper( preg_replace( '/[^A-Za-z0-9_]/', '', $body['details'][0]['issue'] ) );
		}
		if ( is_array( $body ) && isset( $body['name'] ) && is_string( $body['name'] ) ) {
			return strtoupper( preg_replace( '/[^A-Za-z0-9_]/', '', $body['name'] ) );
		}
		return '';
	}

	/**
	 * Build the create-order request body (pure; unit tested for R-032).
	 *
	 * Lines priced at 0 are not sent to PayPal; they exist on the order and hold capacity.
	 *
	 * @param array<string,mixed>            $order       Order row.
	 * @param array<int,array<string,mixed>> $items       Order item rows.
	 * @param string                         $event_title Event title.
	 * @param string                         $return_url  Where PayPal sends the buyer after approval.
	 * @param string                         $cancel_url  Where PayPal sends the buyer on cancel.
	 * @return array<string,mixed>
	 */
	public static function build_order_params( array $order, array $items, $event_title, $return_url, $cancel_url ) {
		$currency_lower = TWTK_Money::normalize_currency( $order['currency'] );
		$currency       = strtoupper( $currency_lower );
		$total          = (int) $order['total_minor'];
		$lines          = array();
		$item_total     = 0;
		foreach ( TWTK_Adjustments::gateway_lines( $order, $items ) as $one ) {
			$item_total += (int) $one['unit'] * (int) $one['qty'];
			$lines[]     = array(
				'name'        => self::clip( $one['extra'] ? $one['name'] : $event_title . ' - ' . $one['name'], 127 ),
				'quantity'    => (string) (int) $one['qty'],
				'category'    => 'DIGITAL_GOODS',
				'unit_amount' => array(
					'currency_code' => $currency,
					'value'         => TWTK_Money::to_decimal( (int) $one['unit'], $currency_lower ),
				),
			);
		}
		$amount = array(
			'currency_code' => $currency,
			'value'         => TWTK_Money::to_decimal( $total, $currency_lower ),
		);
		$unit   = array(
			'custom_id'   => 'twtk-' . (int) $order['id'],
			'invoice_id'  => 'twtk-' . (int) $order['id'] . '-' . substr( (string) $order['order_key'], 0, 8 ),
			'description' => self::clip( $event_title, 127 ),
			'amount'      => $amount,
		);
		// Itemise only when the lines add up to the total to the last cent; PayPal rejects an order that does not.
		if ( ! empty( $lines ) && $item_total === $total ) {
			$unit['amount']['breakdown'] = array( 'item_total' => $amount );
			$unit['items']               = $lines;
		}
		return array(
			'intent'         => 'CAPTURE',
			'purchase_units' => array( $unit ),
			'payment_source' => array(
				'paypal' => array(
					'experience_context' => array(
						'shipping_preference' => 'NO_SHIPPING',
						'user_action'         => 'PAY_NOW',
						'return_url'          => $return_url,
						'cancel_url'          => $cancel_url,
					),
				),
			),
		);
	}

	/**
	 * Create the PayPal order for one of our orders.
	 *
	 * @param array<string,mixed>            $order Order row.
	 * @param array<int,array<string,mixed>> $items Order item rows.
	 * @return array{id:string,url:string}|WP_Error
	 */
	public static function create_order( array $order, array $items ) {
		if ( ! self::is_configured() ) {
			return new WP_Error( 'twtk_paypal_config', __( 'Payments are not configured yet. Please contact the event organiser.', 'planit-event-tickets' ), array( 'status' => 503 ) );
		}
		if ( ! self::supports_currency( (string) $order['currency'] ) ) {
			return new WP_Error( 'twtk_paypal_currency', __( 'PayPal cannot take payments in this currency.', 'planit-event-tickets' ), array( 'status' => 400 ) );
		}
		$event_title = get_the_title( (int) $order['event_id'] );
		$base        = TWTK_Orders::order_url( $order );
		$params      = self::build_order_params(
			$order,
			$items,
			'' !== $event_title ? $event_title : __( 'Event tickets', 'planit-event-tickets' ),
			add_query_arg( 'twtk_return', '1', $base ),
			add_query_arg( 'twtk_cancelled', '1', $base )
		);
		$response    = self::request(
			'POST',
			'/v2/checkout/orders',
			$params,
			array(
				'PayPal-Request-Id' => 'twtk_order_' . (int) $order['id'] . '_' . substr( (string) $order['order_key'], 0, 8 ),
				'Prefer'            => 'return=representation',
			)
		);
		if ( is_wp_error( $response ) ) {
			TWTK_Orders::add_event( (int) $order['id'], 'gateway_error', __( 'Could not reach PayPal.', 'planit-event-tickets' ), 0 );
			return $response;
		}
		$body = $response['body'];
		$url  = '';
		if ( is_array( $body ) && isset( $body['links'] ) && is_array( $body['links'] ) ) {
			foreach ( $body['links'] as $link ) {
				if ( is_array( $link ) && isset( $link['rel'], $link['href'] ) && in_array( $link['rel'], array( 'payer-action', 'approve' ), true ) ) {
					$url = (string) $link['href'];
					break;
				}
			}
		}
		if ( $response['code'] < 200 || $response['code'] >= 300 || ! is_array( $body ) || empty( $body['id'] ) || ! preg_match( self::ID_PATTERN, (string) $body['id'] ) || ! self::is_paypal_url( $url ) ) {
			$issue = self::error_issue( $body );
			TWTK_Orders::add_event(
				(int) $order['id'],
				'gateway_error',
				sprintf(
					/* translators: %s: PayPal error code */
					__( 'PayPal refused to create an order (%s).', 'planit-event-tickets' ),
					'' !== $issue ? $issue : (string) $response['code']
				),
				0
			);
			return new WP_Error( 'twtk_paypal_api', __( 'The payment processor rejected this checkout. Please check the amounts or try again later.', 'planit-event-tickets' ), array( 'status' => 502 ) );
		}
		return array(
			'id'  => (string) $body['id'],
			'url' => $url,
		);
	}

	/**
	 * Only follow approval links that really point at PayPal.
	 *
	 * @param string $url URL from PayPal's response.
	 * @return bool
	 */
	public static function is_paypal_url( $url ) {
		$parts = wp_parse_url( (string) $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) || 'https' !== strtolower( $parts['scheme'] ) ) {
			return false;
		}
		$host = strtolower( (string) $parts['host'] );
		return 'paypal.com' === $host || '.paypal.com' === substr( $host, -11 );
	}

	/**
	 * Capture an approved PayPal order. Safe to call twice: PayPal answers a repeat with the same result.
	 *
	 * @param string $paypal_order_id PayPal order ID.
	 * @param int    $order_id        Our order ID (for the idempotency key).
	 * @return array<string,mixed>|WP_Error Decoded PayPal order. Error codes: twtk_paypal_declined (buyer's payment
	 *                                      was refused), twtk_paypal_not_approved (buyer has not approved), twtk_paypal_transient (try again).
	 */
	public static function capture_order( $paypal_order_id, $order_id ) {
		if ( ! preg_match( self::ID_PATTERN, (string) $paypal_order_id ) ) {
			return new WP_Error( 'twtk_paypal_not_approved', __( 'This is not a PayPal order.', 'planit-event-tickets' ) );
		}
		$path     = '/v2/checkout/orders/' . rawurlencode( $paypal_order_id );
		$response = self::request(
			'POST',
			$path . '/capture',
			'{}',
			array(
				'PayPal-Request-Id' => 'twtk_cap_' . (int) $order_id,
				'Prefer'            => 'return=representation',
			)
		);
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'twtk_paypal_transient', $response->get_error_message() );
		}
		if ( $response['code'] >= 200 && $response['code'] < 300 && is_array( $response['body'] ) ) {
			return $response['body'];
		}
		$issue = self::error_issue( $response['body'] );
		if ( 'ORDER_ALREADY_CAPTURED' === $issue ) {
			$again = self::request( 'GET', $path );
			if ( ! is_wp_error( $again ) && 200 === $again['code'] && is_array( $again['body'] ) ) {
				return $again['body'];
			}
			return new WP_Error( 'twtk_paypal_transient', __( 'Could not read the PayPal order.', 'planit-event-tickets' ) );
		}
		if ( in_array( $issue, array( 'INSTRUMENT_DECLINED', 'TRANSACTION_REFUSED', 'PAYER_ACCOUNT_RESTRICTED', 'PAYEE_ACCOUNT_RESTRICTED' ), true ) ) {
			return new WP_Error( 'twtk_paypal_declined', $issue );
		}
		if ( in_array( $issue, array( 'ORDER_NOT_APPROVED', 'PAYER_ACTION_REQUIRED' ), true ) ) {
			return new WP_Error( 'twtk_paypal_not_approved', $issue );
		}
		return new WP_Error( 'twtk_paypal_transient', '' !== $issue ? $issue : (string) $response['code'] );
	}

	/**
	 * First capture inside a PayPal order.
	 *
	 * @param array<string,mixed> $paypal_order Decoded PayPal order.
	 * @return array<string,mixed>|null
	 */
	public static function extract_capture( array $paypal_order ) {
		if ( isset( $paypal_order['purchase_units'][0]['payments']['captures'][0] ) && is_array( $paypal_order['purchase_units'][0]['payments']['captures'][0] ) ) {
			return $paypal_order['purchase_units'][0]['payments']['captures'][0];
		}
		return null;
	}

	/**
	 * Act on a capture: verify it, then issue the tickets, wait, or release the hold.
	 *
	 * @param array<string,mixed> $order   Our order row.
	 * @param array<string,mixed> $capture PayPal capture object.
	 * @return string Result code stored in the webhook ledger.
	 */
	public static function settle_capture( array $order, array $capture ) {
		$order_id   = (int) $order['id'];
		$status     = isset( $capture['status'] ) ? strtoupper( (string) $capture['status'] ) : '';
		$capture_id = isset( $capture['id'] ) && is_string( $capture['id'] ) && preg_match( self::ID_PATTERN, $capture['id'] ) ? $capture['id'] : '';

		if ( 'PENDING' === $status ) {
			TWTK_Orders::add_event( $order_id, 'awaiting_payment', __( 'PayPal is reviewing this payment; waiting for it to clear.', 'planit-event-tickets' ), 0 );
			return 'awaiting';
		}
		if ( in_array( $status, array( 'DECLINED', 'FAILED', 'DENIED' ), true ) ) {
			return TWTK_Orders::end_hold( $order_id, 'failed', __( 'PayPal declined the payment; hold released.', 'planit-event-tickets' ) ) ? 'released' : 'no_change';
		}
		if ( 'COMPLETED' !== $status || '' === $capture_id ) {
			return 'ignored';
		}

		$value          = isset( $capture['amount']['value'] ) ? (string) $capture['amount']['value'] : '';
		$currency       = isset( $capture['amount']['currency_code'] ) ? TWTK_Money::normalize_currency( (string) $capture['amount']['currency_code'] ) : '';
		$order_currency = TWTK_Money::normalize_currency( $order['currency'] );
		$amount         = '' === $value ? null : TWTK_Money::to_minor( $value, $order_currency );
		if ( null === $amount || (int) $order['total_minor'] !== $amount || $order_currency !== $currency ) {
			TWTK_Orders::set_payment_id( $order_id, $capture_id ); // So the money can be found and refunded.
			TWTK_Orders::add_event( $order_id, 'amount_mismatch', __( 'PayPal reported a different amount or currency than the order. Not issuing tickets; review in PayPal.', 'planit-event-tickets' ), 0 );
			/** This action is documented in includes/class-twtk-gateway-stripe.php. */
			do_action( 'twtk_payment_mismatch', $order_id );
			return 'mismatch';
		}

		$result = TWTK_Orders::mark_paid( $order_id, array( 'gateway_payment_id' => $capture_id ) );
		if ( 'late_conflict' === $result ) {
			// R-023: the seats are gone, so give the money back automatically.
			TWTK_Orders::set_payment_id( $order_id, $capture_id );
			$refund = TWTK_Refunds::refund_late_payment( $order_id );
			return 'failed' === $refund ? 'late_refund_retry' : 'late_' . $refund;
		}
		return 'order_' . $result;
	}

	/**
	 * The buyer came back from PayPal: capture the payment and settle the order.
	 *
	 * The return URL is only a prompt to ask PayPal. What decides the order is PayPal's own capture answer.
	 *
	 * @param array<string,mixed> $order Our order row.
	 * @param string              $token PayPal order ID from the return URL.
	 * @return string Result code.
	 */
	public static function handle_return( array $order, $token ) {
		if ( 'paypal' !== $order['gateway'] || 'pending' !== $order['status'] || '' === (string) $token || (string) $order['gateway_session_id'] !== (string) $token ) {
			return 'skip';
		}
		return self::capture_and_settle( $order );
	}

	/**
	 * Capture the order's PayPal order and settle it.
	 *
	 * @param array<string,mixed> $order Our order row (gateway_session_id is the PayPal order ID).
	 * @return string Result code. A result ending in _retry means "try again later".
	 */
	private static function capture_and_settle( array $order ) {
		$order_id = (int) $order['id'];
		$captured = self::capture_order( (string) $order['gateway_session_id'], $order_id );
		if ( is_wp_error( $captured ) ) {
			$code = $captured->get_error_code();
			if ( 'twtk_paypal_declined' === $code ) {
				TWTK_Orders::end_hold( $order_id, 'failed', __( 'PayPal declined the payment; hold released.', 'planit-event-tickets' ) );
				return 'declined';
			}
			if ( 'twtk_paypal_not_approved' === $code ) {
				return 'not_approved';
			}
			TWTK_Orders::add_event( $order_id, 'gateway_error', __( 'Could not confirm the PayPal payment yet. It will be checked again automatically.', 'planit-event-tickets' ), 0 );
			return 'capture_retry';
		}
		$capture = self::extract_capture( $captured );
		if ( ! $capture ) {
			return 'no_capture';
		}
		return self::settle_capture( $order, $capture );
	}

	/**
	 * Refund a captured payment (full or partial).
	 *
	 * @param string $capture_id    PayPal capture ID.
	 * @param int    $amount        Minor units to refund.
	 * @param string $currency      Currency code.
	 * @param string $idempotency   Idempotency key (one per refund row of ours).
	 * @param int    $refund_row_id Our refund row ID, sent back by PayPal as custom_id so the webhook can recognise our own refunds.
	 * @return array{id:string}|WP_Error
	 */
	public static function create_refund( $capture_id, $amount, $currency, $idempotency, $refund_row_id ) {
		if ( ! self::is_configured() ) {
			return new WP_Error( 'twtk_paypal_config', __( 'PayPal is not configured, so the refund could not be sent.', 'planit-event-tickets' ) );
		}
		if ( ! preg_match( self::ID_PATTERN, (string) $capture_id ) ) {
			return new WP_Error( 'twtk_refund_nopay', __( 'This order has no PayPal payment to refund.', 'planit-event-tickets' ) );
		}
		$currency_lower = TWTK_Money::normalize_currency( $currency );
		$response       = self::request(
			'POST',
			'/v2/payments/captures/' . rawurlencode( $capture_id ) . '/refund',
			array(
				'amount'    => array(
					'currency_code' => strtoupper( $currency_lower ),
					'value'         => TWTK_Money::to_decimal( (int) $amount, $currency_lower ),
				),
				'custom_id' => 'twtk-refund-' . (int) $refund_row_id,
			),
			array(
				'PayPal-Request-Id' => substr( (string) $idempotency, 0, 100 ),
				'Prefer'            => 'return=representation',
			)
		);
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'twtk_refund_http', __( 'Could not reach PayPal. Nothing was refunded; try again.', 'planit-event-tickets' ) );
		}
		$body = $response['body'];
		if ( $response['code'] >= 200 && $response['code'] < 300 && is_array( $body ) && ! empty( $body['id'] ) && in_array( strtoupper( (string) ( isset( $body['status'] ) ? $body['status'] : '' ) ), array( 'COMPLETED', 'PENDING' ), true ) ) {
			return array( 'id' => (string) $body['id'] );
		}
		$issue = self::error_issue( $body );
		return new WP_Error(
			'twtk_refund_api',
			sprintf(
				/* translators: %s: PayPal's error code */
				__( 'PayPal refused the refund: %s', 'planit-event-tickets' ),
				'' !== $issue ? $issue : (string) $response['code']
			)
		);
	}

	/**
	 * Ask PayPal whether a webhook delivery is genuine.
	 *
	 * The raw body is embedded as received: re-encoding the decoded event can change bytes and fail the check.
	 *
	 * @param array<string,string> $headers Lower-case transmission headers (id, time, sig, cert_url, auth_algo).
	 * @param string               $raw     Raw request body.
	 * @param string               $webhook_id Our webhook ID.
	 * @return bool
	 */
	public static function verify_webhook( array $headers, $raw, $webhook_id ) {
		foreach ( array( 'id', 'time', 'sig', 'cert_url', 'auth_algo' ) as $needed ) {
			if ( empty( $headers[ $needed ] ) ) {
				return false;
			}
		}
		if ( '' === (string) $webhook_id || ! is_array( json_decode( (string) $raw, true ) ) ) {
			return false;
		}
		$body     = '{"auth_algo":' . wp_json_encode( (string) $headers['auth_algo'] )
			. ',"cert_url":' . wp_json_encode( (string) $headers['cert_url'] )
			. ',"transmission_id":' . wp_json_encode( (string) $headers['id'] )
			. ',"transmission_sig":' . wp_json_encode( (string) $headers['sig'] )
			. ',"transmission_time":' . wp_json_encode( (string) $headers['time'] )
			. ',"webhook_id":' . wp_json_encode( (string) $webhook_id )
			. ',"webhook_event":' . (string) $raw . '}';
		$response = self::request( 'POST', '/v1/notifications/verify-webhook-signature', $body );
		if ( is_wp_error( $response ) || 200 !== $response['code'] || ! is_array( $response['body'] ) ) {
			return false;
		}
		return isset( $response['body']['verification_status'] ) && 'SUCCESS' === $response['body']['verification_status'];
	}

	/**
	 * Webhook REST callback. Signature first, then idempotency claim, then the handler.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_webhook( $request ) {
		$webhook_id = TWTK_Settings::paypal_webhook_id();
		if ( '' === $webhook_id ) {
			return new WP_Error( 'twtk_webhook_config', __( 'PayPal webhook ID is not configured.', 'planit-event-tickets' ), array( 'status' => 500 ) );
		}
		$raw     = (string) $request->get_body();
		$headers = array(
			'id'        => (string) $request->get_header( 'paypal_transmission_id' ),
			'time'      => (string) $request->get_header( 'paypal_transmission_time' ),
			'sig'       => (string) $request->get_header( 'paypal_transmission_sig' ),
			'cert_url'  => (string) $request->get_header( 'paypal_cert_url' ),
			'auth_algo' => (string) $request->get_header( 'paypal_auth_algo' ),
		);
		if ( ! self::verify_webhook( $headers, $raw, $webhook_id ) ) {
			return new WP_Error( 'twtk_webhook_sig', __( 'Invalid signature.', 'planit-event-tickets' ), array( 'status' => 400 ) );
		}
		$event = json_decode( $raw, true );
		if ( ! is_array( $event ) || empty( $event['id'] ) || empty( $event['event_type'] ) ) {
			return new WP_REST_Response( array( 'received' => true ), 200 );
		}
		$event_id = sanitize_text_field( (string) $event['id'] );
		$type     = sanitize_text_field( (string) $event['event_type'] );

		if ( 'duplicate' === TWTK_Webhooks::claim( 'paypal', $event_id, $type ) ) {
			return new WP_REST_Response(
				array(
					'received' => true,
					'result'   => 'duplicate',
				),
				200
			);
		}
		$result = self::handle_event( $event );
		if ( '_retry' === substr( $result, -6 ) ) {
			// A step that must not be lost failed (a capture, an automatic refund, an in-flight refund of ours).
			// Leave the ledger entry unfinished and answer 500 so PayPal delivers the event again.
			return new WP_Error( 'twtk_webhook_retry', __( 'Temporary failure; please retry.', 'planit-event-tickets' ), array( 'status' => 500 ) );
		}
		TWTK_Webhooks::finish( 'paypal', $event_id, $result );
		return new WP_REST_Response(
			array(
				'received' => true,
				'result'   => $result,
			),
			200
		);
	}

	/**
	 * Dispatch a verified PayPal event. Unknown and non-ticket events are ignored (return 200).
	 *
	 * @param array<string,mixed> $event Decoded event.
	 * @return string Result code stored in the ledger.
	 */
	public static function handle_event( array $event ) {
		$type     = isset( $event['event_type'] ) ? (string) $event['event_type'] : '';
		$resource = isset( $event['resource'] ) && is_array( $event['resource'] ) ? $event['resource'] : array();

		switch ( $type ) {
			case 'CHECKOUT.ORDER.APPROVED':
				return self::handle_approved( $resource );
			case 'PAYMENT.CAPTURE.COMPLETED':
			case 'PAYMENT.CAPTURE.PENDING':
			case 'PAYMENT.CAPTURE.DENIED':
			case 'PAYMENT.CAPTURE.DECLINED':
				return self::handle_capture_resource( $resource );
			case 'PAYMENT.CAPTURE.REFUNDED':
				return 'refund_' . TWTK_Refunds::reconcile_paypal_refund( $resource );
			case 'PAYMENT.CAPTURE.REVERSED':
				return self::handle_reversed( $resource );
			case 'CUSTOMER.DISPUTE.CREATED':
				return self::handle_dispute( $resource, '' );
			case 'CUSTOMER.DISPUTE.RESOLVED':
				return self::handle_dispute( $resource, self::dispute_outcome( $resource ) );
			default:
				return 'ignored';
		}
	}

	/**
	 * The buyer approved the payment. Capture it even if they never came back to the site.
	 *
	 * @param array<string,mixed> $paypal_order PayPal order resource.
	 * @return string
	 */
	private static function handle_approved( array $paypal_order ) {
		$custom   = isset( $paypal_order['purchase_units'][0]['custom_id'] ) ? $paypal_order['purchase_units'][0]['custom_id'] : '';
		$order_id = self::order_id_from_custom_id( $custom );
		$order    = $order_id > 0 ? TWTK_Orders::get( $order_id ) : null;
		if ( ! $order || 'paypal' !== $order['gateway'] ) {
			return 'not_ticket';
		}
		$paypal_id = isset( $paypal_order['id'] ) ? (string) $paypal_order['id'] : '';
		if ( '' === $paypal_id || (string) $order['gateway_session_id'] !== $paypal_id ) {
			return 'not_ticket';
		}
		if ( 'pending' !== $order['status'] ) {
			return 'no_change'; // Already settled, expired or cancelled: never capture money for an order that cannot hold seats.
		}
		return self::capture_and_settle( $order );
	}

	/**
	 * A PAYMENT.CAPTURE.* event: the resource is the capture.
	 *
	 * @param array<string,mixed> $capture Capture resource.
	 * @return string
	 */
	private static function handle_capture_resource( array $capture ) {
		$order = self::order_for_capture( $capture );
		if ( ! $order ) {
			return 'not_ticket';
		}
		return self::settle_capture( $order, $capture );
	}

	/**
	 * Find the order a capture belongs to, ignoring captures that are not ours.
	 *
	 * @param array<string,mixed> $capture Capture resource.
	 * @return array<string,mixed>|null
	 */
	private static function order_for_capture( array $capture ) {
		$order_id = self::order_id_from_custom_id( isset( $capture['custom_id'] ) ? $capture['custom_id'] : '' );
		$order    = $order_id > 0 ? TWTK_Orders::get( $order_id ) : null;
		if ( ! $order || 'paypal' !== $order['gateway'] ) {
			return null;
		}
		$related = isset( $capture['supplementary_data']['related_ids']['order_id'] ) ? (string) $capture['supplementary_data']['related_ids']['order_id'] : '';
		if ( '' !== $related && '' !== (string) $order['gateway_session_id'] && $related !== (string) $order['gateway_session_id'] ) {
			return null; // A PayPal order we did not create for this order.
		}
		return $order;
	}

	/**
	 * Funds were taken back by PayPal (chargeback finalised): treat as a lost dispute.
	 *
	 * @param array<string,mixed> $capture Capture resource.
	 * @return string
	 */
	private static function handle_reversed( array $capture ) {
		$capture_id = isset( $capture['id'] ) && is_string( $capture['id'] ) ? $capture['id'] : '';
		if ( '' === $capture_id ) {
			return 'ignored';
		}
		$dispute           = array( 'payment_intent' => $capture_id );
		$opened            = TWTK_Refunds::dispute_created( $dispute );
		$dispute['status'] = 'lost';
		return 'reversed_' . $opened . '_' . TWTK_Refunds::dispute_closed( $dispute );
	}

	/**
	 * Map PayPal's dispute outcome code to the won/lost vocabulary the refund code uses.
	 *
	 * @param array<string,mixed> $dispute Dispute resource.
	 * @return string won | lost | empty when undecided.
	 */
	public static function dispute_outcome( array $dispute ) {
		$code = isset( $dispute['dispute_outcome']['outcome_code'] ) ? strtoupper( (string) $dispute['dispute_outcome']['outcome_code'] ) : '';
		if ( in_array( $code, array( 'RESOLVED_SELLER_FAVOUR', 'CANCELED_BY_BUYER' ), true ) ) {
			return 'won';
		}
		if ( in_array( $code, array( 'RESOLVED_BUYER_FAVOUR', 'RESOLVED_WITH_PAYOUT' ), true ) ) {
			return 'lost';
		}
		return '';
	}

	/**
	 * A dispute was opened or resolved.
	 *
	 * @param array<string,mixed> $dispute Dispute resource.
	 * @param string              $outcome won | lost | empty (opened).
	 * @return string
	 */
	private static function handle_dispute( array $dispute, $outcome ) {
		$capture_id = '';
		if ( isset( $dispute['disputed_transactions'][0]['seller_transaction_id'] ) && is_string( $dispute['disputed_transactions'][0]['seller_transaction_id'] ) ) {
			$capture_id = $dispute['disputed_transactions'][0]['seller_transaction_id'];
		}
		if ( '' === $capture_id ) {
			return 'not_ticket';
		}
		$mapped = array( 'payment_intent' => $capture_id );
		if ( '' === $outcome && isset( $dispute['status'] ) && 'RESOLVED' === strtoupper( (string) $dispute['status'] ) ) {
			return 'dispute_undecided';
		}
		if ( 'won' === $outcome || 'lost' === $outcome ) {
			$mapped['status'] = $outcome;
			return 'dispute_closed_' . TWTK_Refunds::dispute_closed( $mapped );
		}
		return 'dispute_' . TWTK_Refunds::dispute_created( $mapped );
	}
}
