# PlanIt Event Tickets hooks (current)

Actions: `twtk_loaded`, `twtk_order_created`, `twtk_order_paid`, `twtk_order_expired`,
`twtk_ticket_checked_in`, `twtk_checkout_details_fields`, `twtk_checkout_order_ready`,
`twtk_late_payment_conflict`, `twtk_payment_mismatch`,
`twtk_order_refunded( $order_id, $refund_row )`,
`twtk_ticket_voided( $ticket_id, $order_id, $new_status )`,
`twtk_order_disputed( $order_id )`, `twtk_order_dispute_won( $order_id )`, `twtk_order_dispute_lost( $order_id )`,
`twtk_export_started( $kind, $event_id, $user_id )` (audit point: exports hold personal data),
`twtk_recipe_applied( $event_id, $recipe, $result )` (after the recipe builder creates or updates an event).

Filters: `twtk_checkout_allowed`, `twtk_checkout_denied_message`, `twtk_checkout_validation`,
`twtk_ticket_price_minor`, `twtk_ticket_types_for_event`, `twtk_question_presets`,
`twtk_email_args`, `twtk_settings_defaults`, `twtk_max_pending_holds`,
`twtk_checkin_dedupe_seconds` (default 3), `twtk_client_ip`, `twtk_is_licensed`,
`twtk_is_demo_environment`, `twtk_license_store_url`, `twtk_manage_capability_fallbacks`,
`twtk_pre_gateway_refund( $pre, $order, $amount_minor, $idempotency_key )` (return an array with `id`, or a
`WP_Error`, to handle the gateway call yourself or in tests), `twtk_block_event_id( $event_id, $attributes )` (change which event an Event Tickets block shows),
`twtk_paypal_pre_request( $pre, $method, $path, $body, $headers )` (return `array( 'code' => int, 'body' => array )` or a
`WP_Error` to answer a PayPal API call yourself or in tests),
`twtk_send_reminder( $send, $order )`,
`twtk_mail_args( $args, $order_id )`,
`twtk_recipe_before_apply( $recipe, $args )` (last chance to change a recipe before it is applied),
`twtk_recipe_templates( $templates )` (add or change the built-in event templates).

Added in 0.8.0:
Actions: `twtk_order_hold_ended( $order_id, $to )` (an unpaid order's hold ended: cancelled, expired or failed),
`twtk_application_received( $id, $app )`, `twtk_application_approved( $id, $app )`,
`twtk_application_declined( $id, $app )`, `twtk_application_expired( $id )`.
Filters: `twtk_adjustments_config( $cfg, $currency )` (fee and tax settings used at checkout),
`twtk_adjustments_result( $result, $net_minor )` (the computed discount-adjusted `fee`, `tax`, `total`, `tax_included`),
`twtk_square_pre_request( $pre, $method, $path, $body, $headers )` (answer a Square API call yourself or in tests,
same shape as the PayPal filter).

Hooks are never removed or renamed; new ones may be added. See SPEC.md section 12 for the
free/premium core hooks this plugin relies on.

## Plan gating (R-105)

`twtk_checkout_allowed( $allowed, $event_id, $items )` is applied in `TWTK_Checkout::validate()`, which every
public checkout route (the shortcode form and the REST route) goes through. Return false to refuse
checkout with a 403 `twtk_not_allowed`; change the message with `twtk_checkout_denied_message`. The shortcode
shows that message instead of the form. A club plugin maps it like this:

```php
add_filter( 'twtk_checkout_allowed', static function ( $allowed, $event_id, $items ) {
	return $allowed && jeeps_club_can( 'ticketing' );
}, 10, 3 );
```

## Member pricing (R-018)

`twtk_ticket_price_minor( $price, $ticket_type, $buyer )` receives the price in integer minor units (cents)
and must return an integer in the same unit. It runs for every priced line at checkout, so the amount the
buyer sees and the amount Stripe charges both come from it. `$buyer` holds the checkout buyer data (name
and email). A membership plugin can look the buyer up and return a lower price:

```php
add_filter( 'twtk_ticket_price_minor', static function ( $price, $type, $buyer ) {
	if ( ! empty( $buyer['email'] ) && my_is_member_email( $buyer['email'] ) ) {
		return (int) round( $price * 0.8 );
	}
	return $price;
}, 10, 3 );
```

## Event recipes (R-100 to R-103)

Recipes are JSON files describing an event, its ticket types, question sets and waivers.
`wp planit-tickets recipe validate|apply|export|duplicate|templates` and Events > Event Templates use the
same `TWTK_Builder` class. Apply is idempotent (matched on the recipe key) and creates drafts unless you pass
`--publish` and the recipe asks for it. Duplicate shifts the dates (default +1 year) and resets counters.

## PlanIt Premium door scan (R-065)

PlanIt Event Manager Premium offers unknown scan strings to `twec_resolve_scan_payload`. This plugin answers
for strings beginning `planit1t:` and checks the ticket in. Premium re-checks that the scanner may check in
for the event. Unified scanning needs Premium active.
