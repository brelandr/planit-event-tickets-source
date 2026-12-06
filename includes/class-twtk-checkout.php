<?php
/**
 * Checkout: validate the cart, hold capacity, create the order and the gateway session.
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared by the front-end form and the REST route so both enforce the same rules (R-105).
 */
class TWTK_Checkout {

	/**
	 * Seconds added to the hold so Stripe's 30-minute minimum is always met.
	 */
	const HOLD_BUFFER = 90;

	/**
	 * Normalise raw cart input: ticket_type_id => qty, zero and junk removed.
	 *
	 * @param mixed $raw Raw items map.
	 * @return array<int,int>
	 */
	public static function clean_items( $raw ) {
		$out = array();
		if ( ! is_array( $raw ) ) {
			return $out;
		}
		foreach ( $raw as $type_id => $qty ) {
			$type_id = absint( $type_id );
			$qty     = is_scalar( $qty ) ? (int) $qty : 0;
			if ( $type_id > 0 && $qty > 0 && $qty <= 1000 ) {
				$out[ $type_id ] = $qty;
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Clean buyer fields.
	 *
	 * @param mixed $raw Raw buyer array.
	 * @return array{name:string,email:string,phone:string}
	 */
	public static function clean_buyer( $raw ) {
		$raw   = is_array( $raw ) ? $raw : array();
		$name  = isset( $raw['name'] ) ? sanitize_text_field( (string) $raw['name'] ) : '';
		$email = isset( $raw['email'] ) ? sanitize_email( (string) $raw['email'] ) : '';
		$phone = isset( $raw['phone'] ) ? preg_replace( '/[^0-9+()\-.\s]/', '', (string) $raw['phone'] ) : '';
		return array(
			'name'  => function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 190 ) : substr( $name, 0, 190 ),
			'email' => substr( $email, 0, 190 ),
			'phone' => substr( trim( (string) $phone ), 0, 50 ),
		);
	}

	/**
	 * Validate and price a cart. No side effects.
	 *
	 * @param array<string,mixed> $input event_id, items, buyer, attendees, same_as_buyer.
	 * @return array<string,mixed>|WP_Error {event_id, buyer, lines, currency, subtotal, total}
	 */
	public static function validate( array $input ) {
		$errors   = new WP_Error();
		$event_id = isset( $input['event_id'] ) ? absint( $input['event_id'] ) : 0;
		$items    = self::clean_items( isset( $input['items'] ) ? $input['items'] : array() );
		$buyer    = self::clean_buyer( isset( $input['buyer'] ) ? $input['buyer'] : array() );
		$preview  = ! empty( $input['preview'] ); // Step 1 of the form: prices and availability only.

		// A verified, approved application row (checked by the caller) lets an application-only type be bought.
		$application = isset( $input['application'] ) && is_array( $input['application'] ) ? $input['application'] : null;

		if ( ! TWTK_License::can_sell() ) {
			return new WP_Error( 'twtk_license', __( 'Ticket sales are not available right now.', 'planit-event-tickets' ), array( 'status' => 403 ) );
		}

		$event = $event_id > 0 ? get_post( $event_id ) : null;
		if ( ! $event || 'twec_event' !== $event->post_type ) {
			return new WP_Error( 'twtk_event', __( 'That event could not be found.', 'planit-event-tickets' ), array( 'status' => 404 ) );
		}
		if ( 'publish' !== $event->post_status && ! current_user_can( 'edit_post', $event_id ) ) {
			return new WP_Error( 'twtk_event', __( 'That event could not be found.', 'planit-event-tickets' ), array( 'status' => 404 ) );
		}

		/**
		 * Gate ticket sales (plan limits, maintenance, members only, ...). Applies to every public route.
		 *
		 * @param bool                $allowed  Whether checkout is allowed.
		 * @param int                 $event_id Event ID.
		 * @param array<int,int>      $cart     ticket_type_id => qty.
		 */
		if ( ! apply_filters( 'twtk_checkout_allowed', true, $event_id, $items ) ) {
			$message = (string) apply_filters( 'twtk_checkout_denied_message', __( 'Ticket sales are not available for this event.', 'planit-event-tickets' ), $event_id );
			return new WP_Error( 'twtk_not_allowed', $message, array( 'status' => 403 ) );
		}

		if ( empty( $items ) ) {
			return new WP_Error( 'twtk_empty', __( 'Choose at least one ticket.', 'planit-event-tickets' ), array( 'status' => 400 ) );
		}

		if ( ! $preview ) {
			if ( '' === $buyer['name'] ) {
				$errors->add( 'twtk_buyer_name', __( 'Please enter your name.', 'planit-event-tickets' ) );
			}
			if ( '' === $buyer['email'] || ! is_email( $buyer['email'] ) ) {
				$errors->add( 'twtk_buyer_email', __( 'Please enter a valid email address.', 'planit-event-tickets' ) );
			}
		}

		$types        = TWTK_Ticket_Types::get_many( array_keys( $items ) );
		$lines        = array();
		$currency     = '';
		$total_units  = 0;
		$ticket_kind  = 0;
		$addon_kind   = 0;
		$subtotal     = 0;
		$attendees_in = isset( $input['attendees'] ) && is_array( $input['attendees'] ) ? $input['attendees'] : array();
		$same         = ! empty( $input['same_as_buyer'] );
		$ticket_no    = 0;

		foreach ( $items as $type_id => $qty ) {
			if ( ! isset( $types[ $type_id ] ) || (int) $types[ $type_id ]['event_id'] !== $event_id ) {
				return new WP_Error( 'twtk_type', __( 'One of the selected tickets is no longer available.', 'planit-event-tickets' ), array( 'status' => 400 ) );
			}
			$type  = $types[ $type_id ];
			if ( ! empty( $type['application_mode'] ) && ! TWTK_Applications::covers( $application, $event_id, $type_id, $qty ) ) {
				$errors->add(
					'twtk_application_' . $type_id,
					sprintf(
						/* translators: %s: ticket name */
						__( '%s needs an approved application before it can be bought.', 'planit-event-tickets' ),
						$type['name']
					)
				);
				continue;
			}
			$state = TWTK_Ticket_Types::sale_state( $type );
			if ( 'on_sale' !== $state ) {
				$errors->add( 'twtk_state_' . $type_id, self::state_message( $state, $type ) );
				continue;
			}
			$min = max( 1, (int) $type['min_per_order'] );
			$max = max( $min, (int) $type['max_per_order'] );
			if ( $qty < $min || $qty > $max ) {
				$errors->add(
					'twtk_qty_' . $type_id,
					sprintf(
						/* translators: 1: ticket name, 2: minimum, 3: maximum */
						__( '%1$s: choose between %2$d and %3$d per order.', 'planit-event-tickets' ),
						$type['name'],
						$min,
						$max
					)
				);
				continue;
			}
			$currency_here = TWTK_Money::normalize_currency( $type['currency'] );
			if ( '' === $currency ) {
				$currency = $currency_here;
			} elseif ( $currency !== $currency_here ) {
				return new WP_Error( 'twtk_currency', __( 'These tickets cannot be bought together.', 'planit-event-tickets' ), array( 'status' => 400 ) );
			}

			$total_units += $qty;
			if ( 'addon' === $type['kind'] ) {
				$addon_kind += $qty;
			} else {
				$ticket_kind += $qty;
			}
			$unit      = TWTK_Ticket_Types::checkout_price( $type, $buyer );
			$subtotal += $unit * $qty;

			$people       = array();
			$given        = isset( $attendees_in[ $type_id ] ) && is_array( $attendees_in[ $type_id ] ) ? array_values( $attendees_in[ $type_id ] ) : array();
			$set          = ! empty( $type['question_set_id'] ) ? TWTK_Questions::get_set( (int) $type['question_set_id'] ) : null;
			$ticket_qs    = $set ? TWTK_Questions::for_scope( $set['questions'], 'ticket' ) : array();
			$ticket_qs_on = ! empty( TWTK_Questions::answerable( $ticket_qs ) );
			for ( $i = 0; $i < $qty; $i++ ) {
				$row   = isset( $given[ $i ] ) && is_array( $given[ $i ] ) ? $given[ $i ] : array();
				$name  = isset( $row['name'] ) ? sanitize_text_field( (string) $row['name'] ) : '';
				$email = isset( $row['email'] ) ? sanitize_email( (string) $row['email'] ) : '';
				if ( 'ticket' === $type['kind'] ) {
					++$ticket_no;
					if ( '' === $name && $same && 1 === $ticket_no ) {
						$name  = $buyer['name'];
						$email = '' === $email ? $buyer['email'] : $email;
					}
					if ( '' === $name && ! $preview ) {
						$errors->add(
							'twtk_attendee_' . $type_id . '_' . $i,
							sprintf(
								/* translators: 1: ticket name, 2: ticket number */
								__( 'Please enter a name for %1$s, ticket %2$d.', 'planit-event-tickets' ),
								$type['name'],
								$i + 1
							)
						);
					}
				} elseif ( '' === $name ) {
					$name = $buyer['name'];
				}
				if ( '' !== $email && ! is_email( $email ) ) {
					$errors->add( 'twtk_attendee_email_' . $type_id . '_' . $i, __( 'An attendee email address is not valid.', 'planit-event-tickets' ) );
					$email = '';
				}
				$person = array(
					'name'  => function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 190 ) : substr( $name, 0, 190 ),
					'email' => substr( $email, 0, 190 ),
				);
				if ( $ticket_qs_on && ! $preview ) {
					$answers = TWTK_Questions::validate_answers(
						$ticket_qs,
						isset( $row['answers'] ) ? $row['answers'] : array(),
						$errors,
						'twtk_q_' . $type_id . '_' . $i,
						sprintf(
							/* translators: 1: ticket name, 2: ticket number */
							__( '%1$s, ticket %2$d', 'planit-event-tickets' ),
							$type['name'],
							$i + 1
						)
					);
					if ( ! empty( $answers ) ) {
						$person['answers']              = $answers;
						$person['question_set_version'] = (int) $set['version'];
					}
				}
				$people[] = $person;
			}
			$lines[ $type_id ] = array(
				'type'             => $type,
				'qty'              => $qty,
				'unit_price_minor' => $unit,
				'attendees'        => $people,
			);
		}

		$cap = (int) TWTK_Settings::get( 'max_tickets_per_order', 20 );
		if ( $total_units > $cap ) {
			$errors->add(
				'twtk_cap',
				sprintf(
					/* translators: %d: maximum tickets per order */
					__( 'You can buy up to %d tickets in one order.', 'planit-event-tickets' ),
					$cap
				)
			);
		}
		if ( $addon_kind > 0 && 0 === $ticket_kind && 'yes' === TWTK_Settings::get( 'addons_require_ticket', 'yes' ) ) {
			$errors->add( 'twtk_addon_only', __( 'Add-ons can only be bought together with a ticket.', 'planit-event-tickets' ) );
		}

		$order_answers = array();
		$acceptances   = array();
		if ( ! $preview ) {
			$posted_order = isset( $input['answers'] ) && is_array( $input['answers'] ) ? $input['answers'] : array();
			foreach ( TWTK_Questions::order_questions_for_lines( $lines ) as $set_id => $group ) {
				$clean = TWTK_Questions::validate_answers(
					$group['questions'],
					isset( $posted_order[ $set_id ] ) ? $posted_order[ $set_id ] : array(),
					$errors,
					'twtk_oq_' . $set_id,
					''
				);
				if ( ! empty( $clean ) ) {
					$order_answers[ $set_id ] = array(
						'v' => (int) $group['set']['version'],
						'a' => $clean,
					);
				}
			}
			$acceptances = TWTK_Waivers::validate_acceptances( TWTK_Waivers::required_for_cart( $event_id, $lines ), $lines, $input, $errors );
		}

		// Promo code, then fee and tax on what is left.
		$discount    = 0;
		$promo_id    = 0;
		$promo_code  = '';
		$promo_error = '';
		$promo_typed = TWTK_Promo::normalize( isset( $input['promo_code'] ) ? $input['promo_code'] : '' );
		if ( '' !== $promo_typed && $subtotal > 0 ) {
			$promo = TWTK_Promo::check( $promo_typed, $event_id, $lines, $subtotal, $currency );
			if ( is_wp_error( $promo ) ) {
				if ( $preview ) {
					$promo_error = $promo->get_error_message(); // Shown next to the code field; does not block the step.
				} else {
					$errors->add( 'twtk_promo', $promo->get_error_message() );
				}
			} else {
				$discount   = min( $subtotal, (int) $promo['discount'] );
				$promo_id   = (int) $promo['id'];
				$promo_code = (string) $promo['code'];
			}
		}
		$net = max( 0, $subtotal - $discount );
		$adj = TWTK_Adjustments::for_net( $net, $currency );

		$total = (int) $adj['total'];
		if ( $total > 0 && 'stripe' === TWTK_Settings::active_gateway() && ! TWTK_Gateway_Stripe::is_configured() ) {
			return new WP_Error( 'twtk_stripe_config', __( 'Payments are not configured yet. Please contact the event organiser.', 'planit-event-tickets' ), array( 'status' => 503 ) );
		}
		if ( $total > 0 && 'paypal' === TWTK_Settings::active_gateway() && ( ! TWTK_Gateway_PayPal::is_configured() || ! TWTK_Gateway_PayPal::supports_currency( $currency ) ) ) {
			return new WP_Error( 'twtk_paypal_config', __( 'Payments are not configured yet. Please contact the event organiser.', 'planit-event-tickets' ), array( 'status' => 503 ) );
		}

		if ( $total > 0 && 'square' === TWTK_Settings::active_gateway() && ( ! TWTK_Gateway_Square::is_configured() || ! TWTK_Gateway_Square::supports_currency( $currency ) ) ) {
			return new WP_Error( 'twtk_square_config', __( 'Payments are not configured yet. Please contact the event organiser.', 'planit-event-tickets' ), array( 'status' => 503 ) );
		}

		/**
		 * Add extra validation errors (attendee questions, waivers).
		 *
		 * @param WP_Error            $errors Errors so far.
		 * @param array<string,mixed> $input  Raw checkout input.
		 * @param array<int,array>    $lines  Priced lines.
		 */
		if ( ! $preview ) {
			$errors = apply_filters( 'twtk_checkout_validation', $errors, $input, $lines );
		}

		if ( $errors->has_errors() ) {
			$errors->add_data( array( 'status' => 400 ) );
			return $errors;
		}

		return array(
			'event_id'      => $event_id,
			'buyer'         => $buyer,
			'lines'         => $lines,
			'currency'      => $currency,
			'subtotal'      => $subtotal,
			'discount'      => $discount,
			'fee'           => (int) $adj['fee'],
			'tax'           => (int) $adj['tax'],
			'tax_included'  => ! empty( $adj['tax_included'] ),
			'promo_id'      => $promo_id,
			'promo_code'    => $promo_code,
			'promo_error'   => $promo_error,
			'total'         => $total,
			'order_answers' => $order_answers,
			'acceptances'   => $acceptances,
		);
	}

	/**
	 * Buyer-facing message for a ticket type that cannot be sold.
	 *
	 * @param string              $state sale_state() value.
	 * @param array<string,mixed> $type  Ticket type row.
	 * @return string
	 */
	public static function state_message( $state, array $type ) {
		switch ( $state ) {
			case 'upcoming':
				return sprintf(
					/* translators: %s: ticket name */
					__( '%s is not on sale yet.', 'planit-event-tickets' ),
					$type['name']
				);
			case 'ended':
				return sprintf(
					/* translators: %s: ticket name */
					__( 'Sales for %s have ended.', 'planit-event-tickets' ),
					$type['name']
				);
			case 'sold_out':
				return sprintf(
					/* translators: %s: ticket name */
					__( '%s is sold out.', 'planit-event-tickets' ),
					$type['name']
				);
			default:
				return __( 'One of the selected tickets is no longer available.', 'planit-event-tickets' );
		}
	}

	/**
	 * Run a checkout.
	 *
	 * @param array<string,mixed> $input event_id, items, buyer, attendees, same_as_buyer, guard (honeypot/token/captcha params).
	 * @return array{order_id:int,order_key:string,redirect:string,free:bool}|WP_Error
	 */
	public static function process( array $input ) {
		$buyer_email = '';
		if ( isset( $input['buyer']['email'] ) ) {
			$buyer_email = sanitize_email( (string) $input['buyer']['email'] );
		}
		$guard = TWTK_Guard::check_checkout( isset( $input['guard'] ) && is_array( $input['guard'] ) ? $input['guard'] : array(), $buyer_email );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}

		$v = self::validate( $input );
		if ( is_wp_error( $v ) ) {
			return $v;
		}

		$ip_value = TWTK_Guard::ip_for_storage();
		if ( ! TWTK_Guard::holds_allowed( $v['buyer']['email'], $ip_value ) ) {
			return new WP_Error( 'twtk_holds', __( 'You already have tickets on hold. Please finish that checkout or wait for it to expire.', 'planit-event-tickets' ), array( 'status' => 429 ) );
		}

		// 1. Atomically reserve every line, or none. An approved application already holds its own spaces.
		$application = isset( $input['application'] ) && is_array( $input['application'] ) ? $input['application'] : null;
		$qty_by_type = array();
		$held_by_app = 0;
		foreach ( $v['lines'] as $type_id => $line ) {
			if ( $application && (int) $application['ticket_type_id'] === (int) $type_id && ! empty( $application['seats_held'] ) ) {
				$held_by_app = (int) $type_id;
				continue;
			}
			$qty_by_type[ $type_id ] = (int) $line['qty'];
		}
		if ( ! empty( $qty_by_type ) ) {
			$reserved = TWTK_Capacity::reserve_many( $qty_by_type );
			if ( true !== $reserved ) {
				return self::sold_out_error( (int) $reserved, $v['lines'] );
			}
		}

		// 1b. Claim a promo use (one conditional UPDATE), or give the seats back.
		if ( (int) $v['promo_id'] > 0 && ! TWTK_Promo::redeem( (int) $v['promo_id'] ) ) {
			foreach ( $qty_by_type as $type_id => $qty ) {
				TWTK_Capacity::release( $type_id, $qty );
			}
			return new WP_Error( 'twtk_promo', __( 'That promo code has been used up.', 'planit-event-tickets' ), array( 'status' => 409 ) );
		}

		// 2. Create the order (rolls back its own rows on failure).
		$free       = 0 === (int) $v['total'];
		$hold_until = time() + ( TWTK_Settings::hold_minutes() * MINUTE_IN_SECONDS ) + self::HOLD_BUFFER;
		$order_id   = TWTK_Orders::create(
			array(
				'event_id'         => (int) $v['event_id'],
				'buyer_name'       => $v['buyer']['name'],
				'buyer_email'      => $v['buyer']['email'],
				'buyer_phone'      => $v['buyer']['phone'],
				'currency'         => $v['currency'],
				'subtotal_minor'   => (int) $v['subtotal'],
				'discount_minor'   => (int) $v['discount'],
				'fee_minor'        => (int) $v['fee'],
				'tax_minor'        => (int) $v['tax'],
				'tax_included'     => ! empty( $v['tax_included'] ) ? 1 : 0,
				'promo_code'       => (string) $v['promo_code'],
				'promo_id'         => (int) $v['promo_id'],
				'total_minor'      => (int) $v['total'],
				'gateway'          => $free ? 'free' : TWTK_Settings::active_gateway(),
				'hold_expires_gmt' => TWTK_DB::now_gmt( $hold_until ),
				'ip_hash'          => $ip_value,
				'answers_json'     => empty( $v['order_answers'] ) ? null : wp_json_encode( array( 'sets' => $v['order_answers'] ) ),
			),
			array_values( $v['lines'] )
		);
		if ( is_wp_error( $order_id ) ) {
			foreach ( $qty_by_type as $type_id => $qty ) {
				TWTK_Capacity::release( $type_id, $qty );
			}
			TWTK_Promo::release( (int) $v['promo_id'] );
			return $order_id;
		}
		if ( $application && $held_by_app > 0 ) {
			// The hold now belongs to the order (and is released with it).
			TWTK_Applications::attach_order( (int) $application['id'], (int) $order_id );
		}
		$order = TWTK_Orders::get( $order_id );
		TWTK_Waivers::record_for_order( $order_id, $v['acceptances'], array_values( $v['lines'] ) );

		/**
		 * Fires after the hold and order exist, before payment. Extensions (answers, waivers) store their data here.
		 *
		 * @param int                 $order_id Order ID.
		 * @param array<string,mixed> $input    Raw checkout input.
		 * @param array<string,mixed> $validated Validated cart.
		 */
		do_action( 'twtk_checkout_order_ready', $order_id, $input, $v );

		// 3a. Free order: no gateway.
		if ( $free ) {
			TWTK_Orders::mark_paid( $order_id );
			return array(
				'order_id'  => $order_id,
				'order_key' => $order['order_key'],
				'redirect'  => add_query_arg( 'twtk_return', '1', TWTK_Orders::order_url( $order ) ),
				'free'      => true,
			);
		}

		// 3b. Paid order: PayPal, Square, or Stripe Checkout.
		if ( 'paypal' === $order['gateway'] ) {
			$session = TWTK_Gateway_PayPal::create_order( $order, TWTK_Orders::get_items( $order_id ) );
			$label   = __( 'Sent to PayPal.', 'planit-event-tickets' );
			$gateway = 'paypal';
		} elseif ( 'square' === $order['gateway'] ) {
			$session = TWTK_Gateway_Square::create_link( $order, TWTK_Orders::get_items( $order_id ) );
			$label   = __( 'Sent to Square.', 'planit-event-tickets' );
			$gateway = 'square';
		} else {
			$session = TWTK_Gateway_Stripe::create_session( $order, TWTK_Orders::get_items( $order_id ) );
			$label   = __( 'Sent to Stripe Checkout.', 'planit-event-tickets' );
			$gateway = 'stripe';
		}
		if ( is_wp_error( $session ) ) {
			TWTK_Orders::end_hold( $order_id, 'failed', __( 'Payment session could not be created; hold released.', 'planit-event-tickets' ) );
			return $session;
		}
		TWTK_Orders::set_gateway_session( $order_id, $session['id'], $gateway );
		TWTK_Orders::add_event( $order_id, 'session', $label, 0 );

		return array(
			'order_id'  => $order_id,
			'order_key' => $order['order_key'],
			'redirect'  => $session['url'],
			'free'      => false,
		);
	}

	/**
	 * "Only N left" error for the line that failed to reserve.
	 *
	 * @param int                            $type_id Failing ticket type.
	 * @param array<int,array<string,mixed>> $lines   Validated lines.
	 * @return WP_Error
	 */
	private static function sold_out_error( $type_id, array $lines ) {
		$fresh = TWTK_Ticket_Types::get( $type_id );
		$name  = isset( $lines[ $type_id ] ) ? $lines[ $type_id ]['type']['name'] : '';
		$left  = $fresh ? TWTK_Capacity::remaining_for( $fresh ) : 0;
		$left  = null === $left ? 0 : $left;
		$msg   = sprintf(
			/* translators: 1: ticket name, 2: number left */
			_n( 'Only %2$d left for %1$s. Please lower the quantity.', 'Only %2$d left for %1$s. Please lower the quantity.', max( 1, $left ), 'planit-event-tickets' ),
			$name,
			$left
		);
		if ( 0 === $left ) {
			$msg = sprintf(
				/* translators: %s: ticket name */
				__( 'Sorry, %s just sold out.', 'planit-event-tickets' ),
				$name
			);
		}
		return new WP_Error( 'twtk_sold_out', $msg, array( 'status' => 409 ) );
	}

	/**
	 * Buyer cancelled while pending: expire the Stripe session (PayPal has none; a Square link is closed), then release the hold.
	 *
	 * @param array<string,mixed> $order Order row.
	 * @return bool True when the hold was released.
	 */
	public static function cancel_pending( array $order ) {
		if ( 'pending' !== $order['status'] ) {
			return false;
		}
		// Square: close the payment link (best effort; a payment that still slips through is handled as a late payment).
		if ( 'square' === $order['gateway'] ) {
			TWTK_Gateway_Square::close_link( $order );
		}
		// A PayPal order has nothing to expire: with the hold released, a late approval is never captured.
		if ( ! in_array( $order['gateway'], array( 'paypal', 'square' ), true ) && '' !== (string) $order['gateway_session_id'] && ! TWTK_Gateway_Stripe::expire_session( $order['gateway_session_id'] ) ) {
			// Could not confirm the session is closed (it may have just been paid). Let the webhook or the sweep decide.
			return false;
		}
		return TWTK_Orders::end_hold( (int) $order['id'], 'cancelled', __( 'Buyer cancelled checkout; hold released.', 'planit-event-tickets' ) );
	}
}
