<?php
/**
 * Stripe Checkout (mode=payment) and the ticket webhook (SPEC §7, R-031..R-036).
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stripe gateway. Reuses PlanIt's keys and test/live mode; has its own webhook route and secret.
 *
 * Money rule: never set `client_reference_id` or `metadata[twec_event_id]`. PlanIt's featured-fee
 * webhook reads both as "this event's featured listing was paid" (R-032).
 */
class TWTK_Gateway_Stripe {

	const API_BASE  = 'https://api.stripe.com/v1';
	const TOLERANCE = 300;

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'allow_stripe_redirect_host' ) );
	}

	/**
	 * Let wp_safe_redirect() send buyers to Stripe's hosted checkout.
	 *
	 * @param string[] $hosts Allowed hosts.
	 * @return string[]
	 */
	public static function allow_stripe_redirect_host( $hosts ) {
		$hosts[] = 'checkout.stripe.com';
		return $hosts;
	}

	/**
	 * PlanIt's Stripe settings (option twec_settings is shared by free and premium).
	 *
	 * @return array<string,mixed>
	 */
	private static function planit_settings() {
		$s = get_option( 'twec_settings', array() );
		return is_array( $s ) ? $s : array();
	}

	/**
	 * Test or live, from PlanIt's payment mode.
	 *
	 * @return string
	 */
	public static function mode() {
		$s = self::planit_settings();
		return ( isset( $s['payment_mode'] ) && 'live' === $s['payment_mode'] ) ? 'live' : 'test';
	}

	/**
	 * Secret key for the current mode (never logged, never output).
	 *
	 * @return string
	 */
	public static function secret_key() {
		$s   = self::planit_settings();
		$key = 'live' === self::mode() ? 'stripe_live_secret_key' : 'stripe_test_secret_key';
		return isset( $s[ $key ] ) ? trim( (string) $s[ $key ] ) : '';
	}

	/**
	 * Currency configured in PlanIt's payment settings.
	 *
	 * @return string
	 */
	public static function currency() {
		$s = self::planit_settings();
		return TWTK_Money::normalize_currency( isset( $s['stripe_currency'] ) ? (string) $s['stripe_currency'] : 'usd' );
	}

	/**
	 * Whether a plausible secret key exists.
	 *
	 * @return bool
	 */
	public static function is_configured() {
		return (bool) preg_match( '/^(sk|rk)_(test|live)_[A-Za-z0-9]+$/', self::secret_key() );
	}

	/**
	 * Truncate to Stripe's field limits without cutting a multibyte character.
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
	 * Build the Checkout Session request body (pure; unit tested for R-032).
	 *
	 * Lines priced at 0 are not sent to Stripe; they exist on the order and hold capacity.
	 *
	 * @param array<string,mixed>            $order       Order row.
	 * @param array<int,array<string,mixed>> $items       Order item rows.
	 * @param string                         $event_title Event title.
	 * @param string                         $success_url Return URL after payment.
	 * @param string                         $cancel_url  Return URL on cancel.
	 * @param int                            $expires_at  Unix timestamp the session expires.
	 * @return array<string,mixed>
	 */
	public static function build_session_params( array $order, array $items, $event_title, $success_url, $cancel_url, $expires_at ) {
		$lines    = array();
		$currency = TWTK_Money::normalize_currency( $order['currency'] );
		// Itemise (tickets, fee, tax) only when the lines add up to the total to the last cent; with a
		// discount applied, or when they do not, send one line for the whole amount.
		foreach ( TWTK_Adjustments::gateway_lines( $order, $items ) as $one ) {
			$lines[] = array(
				'quantity'   => (int) $one['qty'],
				'price_data' => array(
					'currency'     => $currency,
					'unit_amount'  => (int) $one['unit'],
					'product_data' => array(
						'name' => self::clip( $one['extra'] ? $one['name'] : $event_title . ' - ' . $one['name'], 240 ),
					),
				),
			);
		}
		if ( empty( $lines ) && isset( $order['total_minor'] ) && (int) $order['total_minor'] > 0 ) {
			$lines[] = array(
				'quantity'   => 1,
				'price_data' => array(
					'currency'     => $currency,
					'unit_amount'  => (int) $order['total_minor'],
					'product_data' => array(
						'name' => self::clip( $event_title, 240 ),
					),
				),
			);
		}
		$order_id = (string) (int) $order['id'];
		return array(
			'mode'                => 'payment',
			'success_url'         => $success_url,
			'cancel_url'          => $cancel_url,
			'customer_email'      => (string) $order['buyer_email'],
			'expires_at'          => (int) $expires_at,
			'line_items'          => $lines,
			'metadata'            => array(
				'twtk_order_id' => $order_id,
				'twtk_event_id' => (string) (int) $order['event_id'],
			),
			'payment_intent_data' => array(
				'description' => self::clip( $event_title, 200 ),
				'metadata'    => array(
					'twtk_order_id' => $order_id,
				),
			),
		);
	}

	/**
	 * Create the Checkout Session for an order.
	 *
	 * @param array<string,mixed>            $order Order row.
	 * @param array<int,array<string,mixed>> $items Order item rows.
	 * @return array{id:string,url:string}|WP_Error
	 */
	public static function create_session( array $order, array $items ) {
		if ( ! self::is_configured() ) {
			return new WP_Error( 'twtk_stripe_config', __( 'Payments are not configured yet. Please contact the event organiser.', 'planit-event-tickets' ), array( 'status' => 503 ) );
		}
		$event_title = get_the_title( (int) $order['event_id'] );
		$base        = TWTK_Orders::order_url( $order );
		$expires_at  = TWTK_DB::to_ts( $order['hold_expires_gmt'] );
		$params      = self::build_session_params(
			$order,
			$items,
			'' !== $event_title ? $event_title : __( 'Event tickets', 'planit-event-tickets' ),
			add_query_arg( 'twtk_return', '1', $base ),
			add_query_arg( 'twtk_cancelled', '1', $base ),
			$expires_at
		);
		if ( empty( $params['line_items'] ) ) {
			return new WP_Error( 'twtk_stripe_empty', __( 'Nothing to charge.', 'planit-event-tickets' ), array( 'status' => 400 ) );
		}

		$response = wp_safe_remote_post(
			self::API_BASE . '/checkout/sessions',
			array(
				'timeout' => 25,
				'headers' => array(
					'Authorization'   => 'Bearer ' . self::secret_key(),
					'Idempotency-Key' => 'twtk_order_' . (int) $order['id'] . '_' . substr( (string) $order['order_key'], 0, 8 ),
				),
				'body'    => $params,
			)
		);
		if ( is_wp_error( $response ) ) {
			TWTK_Orders::add_event( (int) $order['id'], 'gateway_error', __( 'Could not reach Stripe.', 'planit-event-tickets' ), 0 );
			return new WP_Error( 'twtk_stripe_http', __( 'We could not reach the payment processor. Please try again in a moment.', 'planit-event-tickets' ), array( 'status' => 502 ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || ! is_array( $body ) || empty( $body['id'] ) || empty( $body['url'] ) ) {
			$err_type = is_array( $body ) && isset( $body['error']['code'] ) ? sanitize_key( (string) $body['error']['code'] ) : (string) $code;
			TWTK_Orders::add_event(
				(int) $order['id'],
				'gateway_error',
				sprintf(
					/* translators: %s: Stripe error code */
					__( 'Stripe refused to create a checkout session (%s).', 'planit-event-tickets' ),
					$err_type
				),
				0
			);
			return new WP_Error( 'twtk_stripe_api', __( 'The payment processor rejected this checkout. Please check the amounts or try again later.', 'planit-event-tickets' ), array( 'status' => 502 ) );
		}
		return array(
			'id'  => (string) $body['id'],
			'url' => (string) $body['url'],
		);
	}

	/**
	 * Expire an open Checkout Session (buyer cancelled).
	 *
	 * @param string $session_id Session ID.
	 * @return bool True when Stripe confirmed the session is now expired.
	 */
	public static function expire_session( $session_id ) {
		if ( ! self::is_configured() || ! preg_match( '/^cs_[A-Za-z0-9_]+$/', (string) $session_id ) ) {
			return false;
		}
		$response = wp_safe_remote_post(
			self::API_BASE . '/checkout/sessions/' . rawurlencode( $session_id ) . '/expire',
			array(
				'timeout' => 20,
				'headers' => array( 'Authorization' => 'Bearer ' . self::secret_key() ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return false;
		}
		return 200 === (int) wp_remote_retrieve_response_code( $response );
	}

	/**
	 * Refund a payment (full or partial).
	 *
	 * @param string               $payment_intent PaymentIntent ID.
	 * @param int                  $amount         Minor units to refund.
	 * @param string               $reason         Reason code (requested_by_customer | duplicate | fraudulent | other).
	 * @param string               $idempotency    Idempotency key (one per refund row of ours).
	 * @param array<string,string> $metadata       Metadata to attach.
	 * @return array{id:string}|WP_Error
	 */
	public static function create_refund( $payment_intent, $amount, $reason, $idempotency, array $metadata = array() ) {
		if ( ! self::is_configured() ) {
			return new WP_Error( 'twtk_stripe_config', __( 'Stripe is not configured, so the refund could not be sent.', 'planit-event-tickets' ) );
		}
		if ( ! preg_match( '/^pi_[A-Za-z0-9_]+$/', (string) $payment_intent ) ) {
			return new WP_Error( 'twtk_refund_nopay', __( 'This order has no Stripe payment to refund.', 'planit-event-tickets' ) );
		}
		$body = array(
			'payment_intent' => $payment_intent,
			'amount'         => (int) $amount,
		);
		if ( in_array( $reason, array( 'requested_by_customer', 'duplicate', 'fraudulent' ), true ) ) {
			$body['reason'] = $reason;
		}
		foreach ( $metadata as $key => $value ) {
			$body['metadata'][ sanitize_key( $key ) ] = (string) $value;
		}
		$response = wp_safe_remote_post(
			self::API_BASE . '/refunds',
			array(
				'timeout' => 25,
				'headers' => array(
					'Authorization'   => 'Bearer ' . self::secret_key(),
					'Idempotency-Key' => substr( (string) $idempotency, 0, 200 ),
				),
				'body'    => $body,
			)
		);
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'twtk_refund_http', __( 'Could not reach Stripe. Nothing was refunded; try again.', 'planit-event-tickets' ) );
		}
		$code   = (int) wp_remote_retrieve_response_code( $response );
		$parsed = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || ! is_array( $parsed ) || empty( $parsed['id'] ) ) {
			$msg = is_array( $parsed ) && isset( $parsed['error']['message'] ) ? sanitize_text_field( (string) $parsed['error']['message'] ) : '';
			return new WP_Error(
				'twtk_refund_api',
				sprintf(
					/* translators: %s: Stripe's error message */
					__( 'Stripe refused the refund: %s', 'planit-event-tickets' ),
					'' !== $msg ? $msg : (string) $code
				)
			);
		}
		return array( 'id' => (string) $parsed['id'] );
	}

	/**
	 * Verify a Stripe-Signature header against the raw body.
	 *
	 * @param string   $payload   Raw request body.
	 * @param string   $header    Stripe-Signature header ("t=...,v1=...").
	 * @param string   $secret    Signing secret (whsec_...).
	 * @param int|null $now       Current time (tests).
	 * @param int      $tolerance Allowed clock skew in seconds.
	 * @return bool
	 */
	public static function verify_signature( $payload, $header, $secret, $now = null, $tolerance = self::TOLERANCE ) {
		if ( '' === (string) $secret || '' === (string) $header || '' === (string) $payload ) {
			return false;
		}
		$timestamp  = 0;
		$signatures = array();
		foreach ( explode( ',', (string) $header ) as $part ) {
			$kv = explode( '=', trim( $part ), 2 );
			if ( 2 !== count( $kv ) ) {
				continue;
			}
			if ( 't' === $kv[0] ) {
				$timestamp = (int) $kv[1];
			} elseif ( 'v1' === $kv[0] ) {
				$signatures[] = $kv[1];
			}
		}
		if ( $timestamp <= 0 || empty( $signatures ) ) {
			return false;
		}
		$now = null === $now ? time() : (int) $now;
		if ( abs( $now - $timestamp ) > (int) $tolerance ) {
			return false;
		}
		$expected = hash_hmac( 'sha256', $timestamp . '.' . $payload, (string) $secret );
		foreach ( $signatures as $sig ) {
			if ( hash_equals( $expected, $sig ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Webhook REST callback. Signature first, then idempotency claim, then the handler.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_webhook( $request ) {
		$secret = TWTK_Settings::webhook_secret();
		if ( '' === $secret ) {
			return new WP_Error( 'twtk_webhook_config', __( 'Webhook signing secret is not configured.', 'planit-event-tickets' ), array( 'status' => 500 ) );
		}
		$raw = (string) $request->get_body();
		$sig = (string) $request->get_header( 'stripe_signature' );
		if ( ! self::verify_signature( $raw, $sig, $secret ) ) {
			return new WP_Error( 'twtk_webhook_sig', __( 'Invalid signature.', 'planit-event-tickets' ), array( 'status' => 400 ) );
		}
		$event = json_decode( $raw, true );
		if ( ! is_array( $event ) || empty( $event['id'] ) || empty( $event['type'] ) ) {
			return new WP_REST_Response( array( 'received' => true ), 200 );
		}
		$event_id = sanitize_text_field( (string) $event['id'] );
		$type     = sanitize_text_field( (string) $event['type'] );

		$claim = TWTK_Webhooks::claim( 'stripe', $event_id, $type );
		if ( 'duplicate' === $claim ) {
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
			// A step that must not be lost failed (for example the automatic refund). Leave the ledger
			// entry unfinished and answer 500 so Stripe delivers the event again.
			return new WP_Error( 'twtk_webhook_retry', __( 'Temporary failure; please retry.', 'planit-event-tickets' ), array( 'status' => 500 ) );
		}
		TWTK_Webhooks::finish( 'stripe', $event_id, $result );
		return new WP_REST_Response(
			array(
				'received' => true,
				'result'   => $result,
			),
			200
		);
	}

	/**
	 * Dispatch a verified Stripe event. Unknown and non-ticket events are ignored (return 200).
	 *
	 * @param array<string,mixed> $event Decoded event.
	 * @return string Result code stored in the ledger.
	 */
	public static function handle_event( array $event ) {
		$type   = (string) $event['type'];
		$object = isset( $event['data']['object'] ) && is_array( $event['data']['object'] ) ? $event['data']['object'] : array();

		switch ( $type ) {
			case 'checkout.session.completed':
			case 'checkout.session.async_payment_succeeded':
				return self::handle_session_paid( $object, $type );
			case 'checkout.session.expired':
				return self::handle_session_ended( $object, 'expired' );
			case 'checkout.session.async_payment_failed':
				return self::handle_session_ended( $object, 'failed' );
			case 'charge.refunded':
				return 'refund_' . TWTK_Refunds::reconcile_charge( $object );
			case 'charge.dispute.created':
				return 'dispute_' . TWTK_Refunds::dispute_created( $object );
			case 'charge.dispute.closed':
				return 'dispute_closed_' . TWTK_Refunds::dispute_closed( $object );
			default:
				return 'ignored';
		}
	}

	/**
	 * Find the order a session belongs to, ignoring sessions that are not ours.
	 *
	 * @param array<string,mixed> $session Stripe session object.
	 * @return array<string,mixed>|null
	 */
	private static function order_for_session( array $session ) {
		if ( empty( $session['metadata']['twtk_order_id'] ) ) {
			return null;
		}
		$order = TWTK_Orders::get( (int) $session['metadata']['twtk_order_id'] );
		if ( ! $order ) {
			return null;
		}
		$session_id = isset( $session['id'] ) ? (string) $session['id'] : '';
		if ( '' !== (string) $order['gateway_session_id'] && $order['gateway_session_id'] !== $session_id ) {
			return null; // A session we did not create for this order.
		}
		return $order;
	}

	/**
	 * A session paid (or an async payment cleared).
	 *
	 * @param array<string,mixed> $session Stripe session object.
	 * @param string              $type    Event type.
	 * @return string
	 */
	private static function handle_session_paid( array $session, $type ) {
		$order = self::order_for_session( $session );
		if ( ! $order ) {
			return 'not_ticket';
		}
		$payment_status = isset( $session['payment_status'] ) ? (string) $session['payment_status'] : '';
		if ( 'checkout.session.completed' === $type && ! in_array( $payment_status, array( 'paid', 'no_payment_required' ), true ) ) {
			TWTK_Orders::add_event( (int) $order['id'], 'awaiting_payment', __( 'Checkout finished; waiting for the payment method to clear.', 'planit-event-tickets' ), 0 );
			return 'awaiting_async';
		}
		$amount         = isset( $session['amount_total'] ) ? (int) $session['amount_total'] : -1;
		$currency       = isset( $session['currency'] ) ? TWTK_Money::normalize_currency( (string) $session['currency'] ) : '';
		$order_total    = (int) $order['total_minor'];
		$order_currency = TWTK_Money::normalize_currency( $order['currency'] );
		if ( $order_total !== $amount || $order_currency !== $currency ) {
			TWTK_Orders::add_event( (int) $order['id'], 'amount_mismatch', __( 'Stripe reported a different amount or currency than the order. Not issuing tickets; review in Stripe.', 'planit-event-tickets' ), 0 );
			/**
			 * Fires when a paid session does not match the order total.
			 *
			 * @param int $order_id Order ID.
			 */
			do_action( 'twtk_payment_mismatch', (int) $order['id'] );
			return 'mismatch';
		}
		$payment_id = isset( $session['payment_intent'] ) && is_string( $session['payment_intent'] ) ? $session['payment_intent'] : '';
		if ( '' === (string) $order['gateway_session_id'] && ! empty( $session['id'] ) ) {
			TWTK_Orders::set_gateway_session( (int) $order['id'], (string) $session['id'] );
		}
		$result = TWTK_Orders::mark_paid( (int) $order['id'], array( 'gateway_payment_id' => $payment_id ) );
		if ( 'late_conflict' === $result && '' !== $payment_id ) {
			// R-023: the seats are gone, so give the money back automatically.
			TWTK_Orders::set_payment_id( (int) $order['id'], $payment_id );
			$refund = TWTK_Refunds::refund_late_payment( (int) $order['id'] );
			return 'failed' === $refund ? 'late_refund_retry' : 'late_' . $refund;
		}
		return 'order_' . $result;
	}

	/**
	 * A session expired or its async payment failed: release the hold.
	 *
	 * @param array<string,mixed> $session Stripe session object.
	 * @param string              $to      expired | failed.
	 * @return string
	 */
	private static function handle_session_ended( array $session, $to ) {
		$order = self::order_for_session( $session );
		if ( ! $order ) {
			return 'not_ticket';
		}
		$message = 'failed' === $to
			? __( 'Asynchronous payment failed; hold released.', 'planit-event-tickets' )
			: __( 'Checkout session expired; hold released.', 'planit-event-tickets' );
		return TWTK_Orders::end_hold( (int) $order['id'], $to, $message ) ? 'released' : 'no_change';
	}
}
