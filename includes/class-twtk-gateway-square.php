<?php
/**
 * Square gateway: Online Checkout payment links, refunds and the Square webhook.
 *
 * @package PlanIt_Event_Tickets
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned custom tables; names from $wpdb->prefix, values prepared.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Square gateway.
 *
 * Unlike Stripe and PayPal, Square has no credentials in PlanIt Event Manager, so this gateway keeps its own
 * (an access token and a location ID per mode, and the webhook signature key). Test or live mode still follows
 * PlanIt's payment mode: test uses the Square sandbox, live uses production.
 *
 * Money rules (same as the other gateways):
 * - Square order `reference_id` is `twtk-{order id}` and never an event ID. PlanIt reads a numeric reference as
 *   "this event's featured listing was paid", so ours must not look like one.
 * - The buyer returning from Square proves nothing. Tickets are issued only from a payment that Square itself
 *   reports as COMPLETED (fetched from the API, or in a signature-verified webhook) and only when amount, currency
 *   and order match.
 * - Create and refund calls carry an idempotency key so a retry can never charge or refund twice.
 *
 * Our order stores `gateway_session_id` as `{payment link ID}:{Square order ID}`: the link ID lets us close the link
 * when the buyer cancels or the hold expires, the Square order ID is what payment webhooks carry.
 */
class TWTK_Gateway_Square {

	const ID_PATTERN = '/^[A-Za-z0-9_-]{5,192}$/';

	/**
	 * Square API version sent with every call.
	 */
	const API_VERSION = '2025-01-23';

	/**
	 * Currencies Square can charge (it depends on the seller's country; the seller's location decides which one applies).
	 *
	 * @var string[]
	 */
	const SUPPORTED_CURRENCIES = array( 'usd', 'cad', 'gbp', 'aud', 'jpy', 'eur' );

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'allow_square_redirect_hosts' ) );
		add_action( 'twtk_order_expired', array( __CLASS__, 'on_order_expired' ) );
	}

	/**
	 * Let wp_safe_redirect() send buyers to Square's hosted checkout.
	 *
	 * @param string[] $hosts Allowed hosts.
	 * @return string[]
	 */
	public static function allow_square_redirect_hosts( $hosts ) {
		$hosts[] = 'checkout.square.site';
		$hosts[] = 'square.link';
		$hosts[] = 'connect.squareup.com';
		$hosts[] = 'connect.squareupsandbox.com';
		$hosts[] = 'sandbox.square.link';
		$hosts[] = 'checkout.squareupsandbox.com';
		return $hosts;
	}

	/**
	 * Sandbox in test mode, production in live mode (PlanIt's payment mode).
	 *
	 * @return string test | live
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
		return 'live' === self::mode() ? 'https://connect.squareup.com' : 'https://connect.squareupsandbox.com';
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
	 * Whether Square can charge in this currency.
	 *
	 * @param string $currency Currency code.
	 * @return bool
	 */
	public static function supports_currency( $currency ) {
		return in_array( TWTK_Money::normalize_currency( $currency ), self::SUPPORTED_CURRENCIES, true );
	}

	/**
	 * Whether an access token and location exist for the current mode.
	 *
	 * @return bool
	 */
	public static function is_configured() {
		return '' !== TWTK_Settings::square_token( self::mode() ) && '' !== TWTK_Settings::square_location( self::mode() );
	}

	/**
	 * Truncate to Square's field limits without cutting a multibyte character.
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
	 * Split a stored session ID into the payment link ID and the Square order ID.
	 *
	 * @param string $session Value of gateway_session_id.
	 * @return array{link:string,order:string}
	 */
	public static function split_session( $session ) {
		$parts = explode( ':', (string) $session, 2 );
		if ( 2 === count( $parts ) && preg_match( self::ID_PATTERN, $parts[0] ) && preg_match( self::ID_PATTERN, $parts[1] ) ) {
			return array(
				'link'  => $parts[0],
				'order' => $parts[1],
			);
		}
		return array(
			'link'  => '',
			'order' => '',
		);
	}

	/**
	 * Our order for a Square order ID.
	 *
	 * @param string $square_order_id Square order ID.
	 * @return array<string,mixed>|null
	 */
	public static function order_by_square_order( $square_order_id ) {
		global $wpdb;
		if ( ! preg_match( self::ID_PATTERN, (string) $square_order_id ) ) {
			return null;
		}
		$table = esc_sql( TWTK_DB::table( 'orders' ) );
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE gateway = %s AND gateway_session_id LIKE %s LIMIT 1",
				'square',
				'%:' . $wpdb->esc_like( (string) $square_order_id )
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return null;
		}
		$split = self::split_session( (string) $row['gateway_session_id'] );
		return $split['order'] === (string) $square_order_id ? $row : null;
	}

	/**
	 * One API call. Tests (and other code) can answer it through the twtk_square_pre_request filter.
	 *
	 * @param string                          $method  HTTP method.
	 * @param string                          $path    Path below the API base, starting with a slash.
	 * @param array<string,mixed>|string|null $body    Request body (an array is JSON encoded).
	 * @param array<string,string>            $headers Extra headers.
	 * @return array{code:int,body:array<string,mixed>|null}|WP_Error
	 */
	private static function request( $method, $path, $body = null, array $headers = array() ) {
		/**
		 * Short-circuit a Square API call (tests).
		 *
		 * @param array{code:int,body:array<string,mixed>|null}|WP_Error|null $result  Null to make the real call.
		 * @param string                                                      $method  Method.
		 * @param string                                                      $path    Path.
		 * @param array<string,mixed>|string|null                             $body    Body.
		 * @param array<string,string>                                        $headers Extra headers.
		 */
		$pre = apply_filters( 'twtk_square_pre_request', null, $method, $path, $body, $headers );
		if ( null !== $pre ) {
			return $pre;
		}
		$token = TWTK_Settings::square_token( self::mode() );
		if ( '' === $token ) {
			return new WP_Error( 'twtk_square_config', __( 'Payments are not configured yet. Please contact the event organiser.', 'planit-event-tickets' ), array( 'status' => 503 ) );
		}
		$args = array(
			'method'  => $method,
			'timeout' => 25,
			'headers' => array_merge(
				array(
					'Authorization'  => 'Bearer ' . $token,
					'Content-Type'   => 'application/json',
					'Square-Version' => self::API_VERSION,
				),
				$headers
			),
		);
		if ( null !== $body ) {
			$args['body'] = is_string( $body ) ? $body : wp_json_encode( $body );
		}
		$response = wp_safe_remote_request( self::api_base() . $path, $args );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'twtk_square_http', __( 'We could not reach the payment processor. Please try again in a moment.', 'planit-event-tickets' ), array( 'status' => 502 ) );
		}
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return array(
			'code' => (int) wp_remote_retrieve_response_code( $response ),
			'body' => is_array( $decoded ) ? $decoded : null,
		);
	}

	/**
	 * Square's first error code (for example CARD_DECLINED) from an error body.
	 *
	 * @param array<string,mixed>|null $body Decoded body.
	 * @return string
	 */
	private static function error_code( $body ) {
		if ( is_array( $body ) && isset( $body['errors'][0]['code'] ) && is_string( $body['errors'][0]['code'] ) ) {
			return strtoupper( preg_replace( '/[^A-Za-z0-9_]/', '', $body['errors'][0]['code'] ) );
		}
		return '';
	}

	/**
	 * Build the create-payment-link request body (pure; unit tested).
	 *
	 * Lines priced at 0 are not sent to Square; they exist on the order and hold capacity.
	 *
	 * @param array<string,mixed>            $order       Order row.
	 * @param array<int,array<string,mixed>> $items       Order item rows.
	 * @param string                         $event_title Event title.
	 * @param string                         $redirect_url Where Square sends the buyer after paying.
	 * @return array<string,mixed>
	 */
	public static function build_link_params( array $order, array $items, $event_title, $redirect_url ) {
		$currency       = strtoupper( TWTK_Money::normalize_currency( $order['currency'] ) );
		$total          = (int) $order['total_minor'];
		$lines          = array();
		$item_total     = 0;
		foreach ( TWTK_Adjustments::gateway_lines( $order, $items ) as $one ) {
			$item_total += (int) $one['unit'] * (int) $one['qty'];
			$lines[]     = array(
				'name'             => self::clip( $one['extra'] ? $one['name'] : $event_title . ' - ' . $one['name'], 500 ),
				'quantity'         => (string) (int) $one['qty'],
				'base_price_money' => array(
					'amount'   => (int) $one['unit'],
					'currency' => $currency,
				),
			);
		}
		// Itemise only when the lines add up to the total to the last cent; otherwise send one line for the whole amount.
		if ( empty( $lines ) || $item_total !== $total ) {
			$lines = array(
				array(
					'name'             => self::clip( $event_title, 500 ),
					'quantity'         => '1',
					'base_price_money' => array(
						'amount'   => $total,
						'currency' => $currency,
					),
				),
			);
		}
		$params = array(
			'idempotency_key'  => 'twtk_order_' . (int) $order['id'] . '_' . substr( (string) $order['order_key'], 0, 8 ),
			'order'            => array(
				'location_id' => TWTK_Settings::square_location( self::mode() ),
				'reference_id' => 'twtk-' . (int) $order['id'],
				'line_items'  => $lines,
			),
			'checkout_options' => array(
				'redirect_url'            => $redirect_url,
				'ask_for_shipping_address' => false,
			),
		);
		$email  = isset( $order['buyer_email'] ) ? sanitize_email( (string) $order['buyer_email'] ) : '';
		if ( '' !== $email ) {
			$params['pre_populated_data'] = array( 'buyer_email' => $email );
		}
		return $params;
	}

	/**
	 * Create the Square payment link for one of our orders.
	 *
	 * @param array<string,mixed>            $order Order row.
	 * @param array<int,array<string,mixed>> $items Order item rows.
	 * @return array{id:string,url:string}|WP_Error id is the value to store as gateway_session_id.
	 */
	public static function create_link( array $order, array $items ) {
		if ( ! self::is_configured() ) {
			return new WP_Error( 'twtk_square_config', __( 'Payments are not configured yet. Please contact the event organiser.', 'planit-event-tickets' ), array( 'status' => 503 ) );
		}
		if ( ! self::supports_currency( (string) $order['currency'] ) ) {
			return new WP_Error( 'twtk_square_currency', __( 'Square cannot take payments in this currency.', 'planit-event-tickets' ), array( 'status' => 400 ) );
		}
		$event_title = get_the_title( (int) $order['event_id'] );
		$params      = self::build_link_params(
			$order,
			$items,
			'' !== $event_title ? $event_title : __( 'Event tickets', 'planit-event-tickets' ),
			add_query_arg( 'twtk_return', '1', TWTK_Orders::order_url( $order ) )
		);
		$response    = self::request( 'POST', '/v2/online-checkout/payment-links', $params );
		if ( is_wp_error( $response ) ) {
			TWTK_Orders::add_event( (int) $order['id'], 'gateway_error', __( 'Could not reach Square.', 'planit-event-tickets' ), 0 );
			return $response;
		}
		$body = $response['body'];
		$link = is_array( $body ) && isset( $body['payment_link'] ) && is_array( $body['payment_link'] ) ? $body['payment_link'] : array();
		$url  = isset( $link['url'] ) ? (string) $link['url'] : '';
		if ( '' === $url && isset( $link['long_url'] ) ) {
			$url = (string) $link['long_url'];
		}
		if ( $response['code'] < 200 || $response['code'] >= 300 || empty( $link['id'] ) || empty( $link['order_id'] ) || ! preg_match( self::ID_PATTERN, (string) $link['id'] ) || ! preg_match( self::ID_PATTERN, (string) $link['order_id'] ) || ! self::is_square_url( $url ) ) {
			$code = self::error_code( $body );
			TWTK_Orders::add_event(
				(int) $order['id'],
				'gateway_error',
				sprintf(
					/* translators: %s: Square error code */
					__( 'Square refused to create a payment link (%s).', 'planit-event-tickets' ),
					'' !== $code ? $code : (string) $response['code']
				),
				0
			);
			return new WP_Error( 'twtk_square_api', __( 'The payment processor rejected this checkout. Please check the amounts or try again later.', 'planit-event-tickets' ), array( 'status' => 502 ) );
		}
		return array(
			'id'  => (string) $link['id'] . ':' . (string) $link['order_id'],
			'url' => $url,
		);
	}

	/**
	 * Only follow checkout links that really point at Square.
	 *
	 * @param string $url URL from Square's response.
	 * @return bool
	 */
	public static function is_square_url( $url ) {
		$parts = wp_parse_url( (string) $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) || 'https' !== strtolower( $parts['scheme'] ) ) {
			return false;
		}
		$host = strtolower( (string) $parts['host'] );
		foreach ( array( 'square.link', 'square.site', 'squareup.com', 'squareupsandbox.com' ) as $domain ) {
			$suffix = '.' . $domain;
			if ( $domain === $host || substr( $host, -strlen( $suffix ) ) === $suffix ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Close the payment link so nobody can pay for a released hold. Best effort: a payment that still slips through
	 * is handled by the late-payment path (honoured if the seats are free, refunded if not).
	 *
	 * @param array<string,mixed> $order Order row.
	 * @return bool True when Square confirmed the link is gone.
	 */
	public static function close_link( array $order ) {
		if ( 'square' !== $order['gateway'] ) {
			return false;
		}
		$split = self::split_session( (string) $order['gateway_session_id'] );
		if ( '' === $split['link'] || ! self::is_configured() ) {
			return false;
		}
		$response = self::request( 'DELETE', '/v2/online-checkout/payment-links/' . rawurlencode( $split['link'] ) );
		return ! is_wp_error( $response ) && ( ( $response['code'] >= 200 && $response['code'] < 300 ) || 404 === $response['code'] );
	}

	/**
	 * A hold expired: close that order's Square link.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public static function on_order_expired( $order_id ) {
		$order = TWTK_Orders::get( (int) $order_id );
		if ( $order && 'square' === $order['gateway'] ) {
			self::close_link( $order );
		}
	}

	/**
	 * Act on a Square payment: verify it, then issue the tickets, wait, or note a failed attempt.
	 *
	 * @param array<string,mixed> $order   Our order row.
	 * @param array<string,mixed> $payment Square payment object.
	 * @return string Result code stored in the webhook ledger.
	 */
	public static function settle_payment( array $order, array $payment ) {
		$order_id   = (int) $order['id'];
		$status     = isset( $payment['status'] ) ? strtoupper( (string) $payment['status'] ) : '';
		$payment_id = isset( $payment['id'] ) && is_string( $payment['id'] ) && preg_match( self::ID_PATTERN, $payment['id'] ) ? $payment['id'] : '';

		if ( in_array( $status, array( 'PENDING', 'APPROVED' ), true ) ) {
			TWTK_Orders::add_event( $order_id, 'awaiting_payment', __( 'Square is processing this payment; waiting for it to clear.', 'planit-event-tickets' ), 0 );
			return 'awaiting';
		}
		if ( in_array( $status, array( 'FAILED', 'CANCELED' ), true ) ) {
			// The buyer can try another card on the same link, so a failed attempt does not release the hold.
			TWTK_Orders::add_event( $order_id, 'gateway_error', __( 'A Square payment attempt failed. The buyer can try again until the hold expires.', 'planit-event-tickets' ), 0 );
			return 'attempt_failed';
		}
		if ( 'COMPLETED' !== $status || '' === $payment_id ) {
			return 'ignored';
		}

		// Square amounts are already integer minor units.
		$money          = isset( $payment['total_money'] ) && is_array( $payment['total_money'] ) ? $payment['total_money'] : ( isset( $payment['amount_money'] ) && is_array( $payment['amount_money'] ) ? $payment['amount_money'] : array() );
		$amount         = isset( $money['amount'] ) && is_numeric( $money['amount'] ) ? (int) $money['amount'] : null;
		$currency       = isset( $money['currency'] ) ? TWTK_Money::normalize_currency( (string) $money['currency'] ) : '';
		$order_currency = TWTK_Money::normalize_currency( $order['currency'] );
		if ( null === $amount || (int) $order['total_minor'] !== $amount || $order_currency !== $currency ) {
			TWTK_Orders::set_payment_id( $order_id, $payment_id ); // So the money can be found and refunded.
			TWTK_Orders::add_event( $order_id, 'amount_mismatch', __( 'Square reported a different amount or currency than the order. Not issuing tickets; review in Square.', 'planit-event-tickets' ), 0 );
			/** This action is documented in includes/class-twtk-gateway-stripe.php. */
			do_action( 'twtk_payment_mismatch', $order_id );
			return 'mismatch';
		}

		$result = TWTK_Orders::mark_paid( $order_id, array( 'gateway_payment_id' => $payment_id ) );
		if ( 'late_conflict' === $result ) {
			// The seats are gone, so give the money back automatically.
			TWTK_Orders::set_payment_id( $order_id, $payment_id );
			$refund = TWTK_Refunds::refund_late_payment( $order_id );
			return 'failed' === $refund ? 'late_refund_retry' : 'late_' . $refund;
		}
		return 'order_' . $result;
	}

	/**
	 * The buyer came back from Square: ask Square what was paid and settle the order.
	 *
	 * The return URL is only a prompt to ask Square. What decides the order is Square's own answer.
	 *
	 * @param array<string,mixed> $order Our order row.
	 * @return string Result code.
	 */
	public static function handle_return( array $order ) {
		if ( 'square' !== $order['gateway'] || 'pending' !== $order['status'] ) {
			return 'skip';
		}
		return self::fetch_and_settle( $order );
	}

	/**
	 * Fetch the Square order, find its payment and settle our order.
	 *
	 * @param array<string,mixed> $order Our order row.
	 * @return string Result code. A result ending in _retry means "try again later".
	 */
	private static function fetch_and_settle( array $order ) {
		$order_id = (int) $order['id'];
		$split    = self::split_session( (string) $order['gateway_session_id'] );
		if ( '' === $split['order'] ) {
			return 'no_session';
		}
		$response = self::request( 'GET', '/v2/orders/' . rawurlencode( $split['order'] ) );
		if ( is_wp_error( $response ) || 200 !== $response['code'] || ! is_array( $response['body'] ) || empty( $response['body']['order'] ) || ! is_array( $response['body']['order'] ) ) {
			TWTK_Orders::add_event( $order_id, 'gateway_error', __( 'Could not confirm the Square payment yet. It will be checked again automatically.', 'planit-event-tickets' ), 0 );
			return 'verify_retry';
		}
		$square_order = $response['body']['order'];
		if ( empty( $square_order['tenders'] ) || ! is_array( $square_order['tenders'] ) ) {
			return 'not_paid';
		}
		$result = 'not_paid';
		foreach ( $square_order['tenders'] as $tender ) {
			if ( ! is_array( $tender ) ) {
				continue;
			}
			$payment_id = isset( $tender['payment_id'] ) ? (string) $tender['payment_id'] : ( isset( $tender['id'] ) ? (string) $tender['id'] : '' );
			if ( ! preg_match( self::ID_PATTERN, $payment_id ) ) {
				continue;
			}
			$payment_response = self::request( 'GET', '/v2/payments/' . rawurlencode( $payment_id ) );
			if ( is_wp_error( $payment_response ) || 200 !== $payment_response['code'] || ! is_array( $payment_response['body'] ) || empty( $payment_response['body']['payment'] ) || ! is_array( $payment_response['body']['payment'] ) ) {
				return 'verify_retry';
			}
			$payment = $payment_response['body']['payment'];
			if ( isset( $payment['order_id'] ) && (string) $payment['order_id'] !== $split['order'] ) {
				continue; // A payment that is not for this order.
			}
			$result = self::settle_payment( $order, $payment );
			if ( 0 === strpos( $result, 'order_' ) ) {
				return $result;
			}
		}
		return $result;
	}

	/**
	 * Refund a payment (full or partial).
	 *
	 * @param string $payment_id    Square payment ID.
	 * @param int    $amount        Minor units to refund.
	 * @param string $currency      Currency code.
	 * @param string $idempotency   Idempotency key (one per refund row of ours).
	 * @param int    $refund_row_id Our refund row ID, put in the refund reason so the webhook can recognise our own refunds.
	 * @return array{id:string}|WP_Error
	 */
	public static function create_refund( $payment_id, $amount, $currency, $idempotency, $refund_row_id ) {
		if ( ! self::is_configured() ) {
			return new WP_Error( 'twtk_square_config', __( 'Square is not configured, so the refund could not be sent.', 'planit-event-tickets' ) );
		}
		if ( ! preg_match( self::ID_PATTERN, (string) $payment_id ) ) {
			return new WP_Error( 'twtk_refund_nopay', __( 'This order has no Square payment to refund.', 'planit-event-tickets' ) );
		}
		$response = self::request(
			'POST',
			'/v2/refunds',
			array(
				// Square limits idempotency keys to 45 characters.
				'idempotency_key' => 'twtk_' . substr( md5( (string) $idempotency ), 0, 32 ),
				'payment_id'      => (string) $payment_id,
				'amount_money'    => array(
					'amount'   => (int) $amount,
					'currency' => strtoupper( TWTK_Money::normalize_currency( $currency ) ),
				),
				'reason'          => 'twtk-refund-' . (int) $refund_row_id,
			)
		);
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'twtk_refund_http', __( 'Could not reach Square. Nothing was refunded; try again.', 'planit-event-tickets' ) );
		}
		$body   = $response['body'];
		$refund = is_array( $body ) && isset( $body['refund'] ) && is_array( $body['refund'] ) ? $body['refund'] : array();
		if ( $response['code'] >= 200 && $response['code'] < 300 && ! empty( $refund['id'] ) && in_array( strtoupper( (string) ( isset( $refund['status'] ) ? $refund['status'] : '' ) ), array( 'COMPLETED', 'PENDING' ), true ) ) {
			return array( 'id' => (string) $refund['id'] );
		}
		$code = self::error_code( $body );
		return new WP_Error(
			'twtk_refund_api',
			sprintf(
				/* translators: %s: Square's error code */
				__( 'Square refused the refund: %s', 'planit-event-tickets' ),
				'' !== $code ? $code : (string) $response['code']
			)
		);
	}

	/**
	 * Whether a webhook delivery is genuine: base64 HMAC-SHA256 of the notification URL followed by the raw body.
	 *
	 * @param string   $raw        Raw request body.
	 * @param string   $signature  Value of the x-square-hmacsha256-signature header.
	 * @param string   $key        Signature key.
	 * @param string[] $urls       Notification URLs Square may have signed (the URL registered in the Square dashboard).
	 * @return bool
	 */
	public static function verify_signature( $raw, $signature, $key, array $urls ) {
		if ( '' === (string) $signature || '' === (string) $key || empty( $urls ) ) {
			return false;
		}
		foreach ( $urls as $url ) {
			if ( '' === (string) $url ) {
				continue;
			}
			$expected = base64_encode( hash_hmac( 'sha256', $url . $raw, $key, true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Signature encoding required by Square, not obfuscation.
			if ( hash_equals( $expected, (string) $signature ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * URLs Square may have signed: the one saved in settings (if any) and this site's REST route.
	 *
	 * @return string[]
	 */
	public static function notification_urls() {
		$urls   = array();
		$saved  = TWTK_Settings::square_webhook_url();
		$route  = rest_url( TWTK_Rest::NAMESPACE_V1 . '/square-webhook' );
		if ( '' !== $saved ) {
			$urls[] = $saved;
		}
		$urls[] = $route;
		return array_values( array_unique( $urls ) );
	}

	/**
	 * Webhook REST callback. Signature first, then idempotency claim, then the handler.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_webhook( $request ) {
		$key = TWTK_Settings::square_webhook_key();
		if ( '' === $key ) {
			return new WP_Error( 'twtk_webhook_config', __( 'Square webhook signature key is not configured.', 'planit-event-tickets' ), array( 'status' => 500 ) );
		}
		$raw = (string) $request->get_body();
		if ( ! self::verify_signature( $raw, (string) $request->get_header( 'x_square_hmacsha256_signature' ), $key, self::notification_urls() ) ) {
			return new WP_Error( 'twtk_webhook_sig', __( 'Invalid signature.', 'planit-event-tickets' ), array( 'status' => 400 ) );
		}
		$event = json_decode( $raw, true );
		if ( ! is_array( $event ) || empty( $event['event_id'] ) || empty( $event['type'] ) ) {
			return new WP_REST_Response( array( 'received' => true ), 200 );
		}
		$event_id = sanitize_text_field( (string) $event['event_id'] );
		$type     = sanitize_text_field( (string) $event['type'] );

		if ( 'duplicate' === TWTK_Webhooks::claim( 'square', $event_id, $type ) ) {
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
			// A step that must not be lost failed (an automatic refund, an in-flight refund of ours).
			// Leave the ledger entry unfinished and answer 500 so Square delivers the event again.
			return new WP_Error( 'twtk_webhook_retry', __( 'Temporary failure; please retry.', 'planit-event-tickets' ), array( 'status' => 500 ) );
		}
		TWTK_Webhooks::finish( 'square', $event_id, $result );
		return new WP_REST_Response(
			array(
				'received' => true,
				'result'   => $result,
			),
			200
		);
	}

	/**
	 * Dispatch a verified Square event. Unknown and non-ticket events are ignored (return 200).
	 *
	 * @param array<string,mixed> $event Decoded event.
	 * @return string Result code stored in the ledger.
	 */
	public static function handle_event( array $event ) {
		$type   = isset( $event['type'] ) ? (string) $event['type'] : '';
		$object = isset( $event['data']['object'] ) && is_array( $event['data']['object'] ) ? $event['data']['object'] : array();

		switch ( $type ) {
			case 'payment.created':
			case 'payment.updated':
				return isset( $object['payment'] ) && is_array( $object['payment'] ) ? self::handle_payment( $object['payment'] ) : 'ignored';
			case 'refund.created':
			case 'refund.updated':
				return isset( $object['refund'] ) && is_array( $object['refund'] ) ? self::handle_refund( $object['refund'] ) : 'ignored';
			case 'dispute.created':
			case 'dispute.state.changed':
			case 'dispute.state.updated':
				return isset( $object['dispute'] ) && is_array( $object['dispute'] ) ? self::handle_dispute( $object['dispute'] ) : 'ignored';
			default:
				return 'ignored';
		}
	}

	/**
	 * A payment event: the resource is the payment.
	 *
	 * @param array<string,mixed> $payment Square payment.
	 * @return string
	 */
	private static function handle_payment( array $payment ) {
		$square_order = isset( $payment['order_id'] ) ? (string) $payment['order_id'] : '';
		$order        = '' !== $square_order ? self::order_by_square_order( $square_order ) : null;
		if ( ! $order ) {
			return 'not_ticket';
		}
		$location = isset( $payment['location_id'] ) ? (string) $payment['location_id'] : '';
		if ( '' !== $location && TWTK_Settings::square_location( self::mode() ) !== $location ) {
			return 'not_ticket';
		}
		return self::settle_payment( $order, $payment );
	}

	/**
	 * A refund event. Refunds made in the Square dashboard are applied to the order; our own are recognised and skipped.
	 *
	 * @param array<string,mixed> $refund Square refund.
	 * @return string
	 */
	private static function handle_refund( array $refund ) {
		$refund_id  = isset( $refund['id'] ) && is_string( $refund['id'] ) ? $refund['id'] : '';
		$payment_id = isset( $refund['payment_id'] ) && is_string( $refund['payment_id'] ) ? $refund['payment_id'] : '';
		if ( '' === $refund_id || '' === $payment_id ) {
			return 'ignored';
		}
		if ( 'COMPLETED' !== strtoupper( isset( $refund['status'] ) ? (string) $refund['status'] : '' ) ) {
			return 'refund_noop';
		}
		$reason = isset( $refund['reason'] ) ? (string) $refund['reason'] : '';
		$own_id = preg_match( '/^twtk-refund-(\d{1,12})$/', $reason, $m ) ? (int) $m[1] : 0;
		$amount = isset( $refund['amount_money']['amount'] ) && is_numeric( $refund['amount_money']['amount'] ) ? (int) $refund['amount_money']['amount'] : null;
		return 'refund_' . TWTK_Refunds::reconcile_external_refund(
			'square',
			$refund_id,
			$payment_id,
			$amount,
			isset( $refund['amount_money']['currency'] ) ? (string) $refund['amount_money']['currency'] : '',
			$own_id
		);
	}

	/**
	 * Square dispute state to the won/lost vocabulary the refund code uses.
	 *
	 * @param string $state Square dispute state.
	 * @return string won | lost | empty when still open.
	 */
	public static function dispute_outcome( $state ) {
		$state = strtoupper( (string) $state );
		if ( in_array( $state, array( 'WON', 'INQUIRY_CLOSED' ), true ) ) {
			return 'won';
		}
		if ( in_array( $state, array( 'LOST', 'ACCEPTED' ), true ) ) {
			return 'lost';
		}
		return '';
	}

	/**
	 * A dispute was opened or its state changed.
	 *
	 * @param array<string,mixed> $dispute Square dispute.
	 * @return string
	 */
	private static function handle_dispute( array $dispute ) {
		$payment_id = isset( $dispute['disputed_payment']['payment_id'] ) && is_string( $dispute['disputed_payment']['payment_id'] ) ? $dispute['disputed_payment']['payment_id'] : '';
		if ( '' === $payment_id ) {
			return 'not_ticket';
		}
		$mapped  = array( 'payment_intent' => $payment_id );
		$outcome = self::dispute_outcome( isset( $dispute['state'] ) ? (string) $dispute['state'] : '' );
		if ( '' !== $outcome ) {
			$mapped['status'] = $outcome;
			return 'dispute_closed_' . TWTK_Refunds::dispute_closed( $mapped );
		}
		return 'dispute_' . TWTK_Refunds::dispute_created( $mapped );
	}
}
