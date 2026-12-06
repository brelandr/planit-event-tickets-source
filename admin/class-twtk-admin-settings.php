<?php
/**
 * Settings and licence screen.
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One page, settings saved via the Settings API (options.php), licence via admin-post.
 */
class TWTK_Admin_Settings {

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_post_twtk_license_action', array( __CLASS__, 'handle_license' ) );
	}

	/**
	 * Licence activate / deactivate / re-check.
	 *
	 * @return void
	 */
	public static function handle_license() {
		if ( ! isset( $_POST['twtk_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['twtk_nonce'] ) ), 'twtk_license_action' ) ) {
			TWTK_Admin::deny( __( 'Security check failed.', 'planit-event-tickets' ) );
		}
		TWTK_Admin::require_cap();
		$do = isset( $_POST['twtk_do'] ) ? sanitize_key( wp_unslash( $_POST['twtk_do'] ) ) : '';

		if ( 'activate' === $do ) {
			$key    = isset( $_POST['twtk_license_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['twtk_license_key'] ) ) ) : '';
			$result = TWTK_License::activate( $key );
		} elseif ( 'deactivate' === $do ) {
			$result = TWTK_License::deactivate();
		} else {
			$valid  = TWTK_License::validate();
			$result = array(
				'success' => (bool) $valid,
				'message' => null === $valid
					? __( 'Could not reach the licence server. Your current status is unchanged.', 'planit-event-tickets' )
					: ( $valid ? __( 'Licence is valid.', 'planit-event-tickets' ) : __( 'Licence is not valid.', 'planit-event-tickets' ) ),
			);
		}
		TWTK_Admin::redirect( 'twtk-settings', 'license_ok', array( 'twtk_detail' => $result['message'] ), $result['success'] ? 'success' : 'error' );
	}

	/**
	 * A masked secret row (Square token or signature key).
	 *
	 * @param string $option   Option name.
	 * @param string $id       Input ID.
	 * @param string $label    Label.
	 * @param string $constant wp-config.php constant that overrides it.
	 * @param string $current  Current effective value (only used to know whether one is saved).
	 * @param string $help     Help text.
	 * @return void
	 */
	private static function square_secret_row( $option, $id, $label, $constant, $current, $help ) {
		?>
		<tr>
			<th scope="row"><label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label></th>
			<td>
				<?php if ( defined( $constant ) && '' !== (string) constant( $constant ) ) : ?>
					<p>
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: constant name */
								__( 'Set by the %s constant in wp-config.php.', 'planit-event-tickets' ),
								$constant
							)
						);
						?>
					</p>
				<?php else : ?>
					<input type="password" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( '' !== $current ? TWTK_Settings::MASK_PLACEHOLD : '' ); ?>" class="regular-text" autocomplete="off">
					<p class="description"><?php echo esc_html( $help ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * A plain text row (Square location ID, notification URL).
	 *
	 * @param string $option   Option name.
	 * @param string $id       Input ID.
	 * @param string $label    Label.
	 * @param string $constant wp-config.php constant that overrides it.
	 * @param string $current  Current effective value.
	 * @param string $help     Help text.
	 * @return void
	 */
	private static function square_text_row( $option, $id, $label, $constant, $current, $help ) {
		?>
		<tr>
			<th scope="row"><label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label></th>
			<td>
				<?php if ( defined( $constant ) && '' !== (string) constant( $constant ) ) : ?>
					<p>
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: constant name */
								__( 'Set by the %s constant in wp-config.php.', 'planit-event-tickets' ),
								$constant
							)
						);
						?>
					</p>
				<?php else : ?>
					<input type="text" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( $current ); ?>" class="regular-text" autocomplete="off">
					<p class="description"><?php echo esc_html( $help ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Render the page.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! TWTK_Caps::can_manage() ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'planit-event-tickets' ), '', array( 'response' => 403 ) );
		}
		$s           = TWTK_Settings::all();
		$opt         = TWTK_Settings::OPTION;
		$secret_ok   = '' !== TWTK_Settings::webhook_secret();
		$secret_ro   = defined( 'TWTK_STRIPE_WEBHOOK_SECRET' ) && '' !== (string) constant( 'TWTK_STRIPE_WEBHOOK_SECRET' );
		$hook_url    = rest_url( TWTK_Rest::NAMESPACE_V1 . '/stripe-webhook' );
		$pp_hook_url = rest_url( TWTK_Rest::NAMESPACE_V1 . '/paypal-webhook' );
		$pp_id_ro    = defined( 'TWTK_PAYPAL_WEBHOOK_ID' ) && '' !== (string) constant( 'TWTK_PAYPAL_WEBHOOK_ID' );
		$sq_hook_url = rest_url( TWTK_Rest::NAMESPACE_V1 . '/square-webhook' );
		$status      = (string) get_option( TWTK_License::OPT_STATUS, '' );
		$message     = (string) get_option( TWTK_License::OPT_MESSAGE, '' );
		$key         = TWTK_License::get_key();
		$masked      = '' === $key ? '' : str_repeat( '*', max( 0, strlen( $key ) - 4 ) ) . substr( $key, -4 );
		?>
		<div class="wrap twtk-admin">
			<h1><?php esc_html_e( 'Ticket Settings', 'planit-event-tickets' ); ?></h1>

			<form method="post" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>">
				<?php settings_fields( 'twtk_settings_group' ); ?>

				<h2><?php esc_html_e( 'Payments', 'planit-event-tickets' ); ?></h2>
				<p class="description">
					<?php esc_html_e( 'Tickets use the Stripe or PayPal keys and the currency from PlanIt Event Manager (Events > Settings). Webhook details are entered here, and so are the Square credentials (Square has no keys in PlanIt).', 'planit-event-tickets' ); ?>
				</p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="twtk_gateway"><?php esc_html_e( 'Payment method', 'planit-event-tickets' ); ?></label></th>
						<td>
							<select id="twtk_gateway" name="<?php echo esc_attr( $opt ); ?>[gateway]">
								<option value="stripe" <?php selected( TWTK_Settings::active_gateway(), 'stripe' ); ?>><?php esc_html_e( 'Stripe (cards)', 'planit-event-tickets' ); ?></option>
								<option value="paypal" <?php selected( TWTK_Settings::active_gateway(), 'paypal' ); ?>><?php esc_html_e( 'PayPal', 'planit-event-tickets' ); ?></option>
								<option value="square" <?php selected( TWTK_Settings::active_gateway(), 'square' ); ?>><?php esc_html_e( 'Square', 'planit-event-tickets' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'How buyers pay for new orders. Orders already placed keep the method they used, so refunds still go to the right place. Free tickets never need a payment method.', 'planit-event-tickets' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Stripe status', 'planit-event-tickets' ); ?></th>
						<td>
							<?php if ( TWTK_Gateway_Stripe::is_configured() ) : ?>
								<?php
								echo esc_html(
									sprintf(
										/* translators: 1: mode (test/live), 2: currency code */
										__( 'Connected in %1$s mode, currency %2$s.', 'planit-event-tickets' ),
										TWTK_Gateway_Stripe::mode(),
										strtoupper( TWTK_Gateway_Stripe::currency() )
									)
								);
								?>
							<?php else : ?>
								<strong><?php esc_html_e( 'Not configured. Add your Stripe secret key in PlanIt Event Manager settings. Free tickets still work.', 'planit-event-tickets' ); ?></strong>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Webhook endpoint', 'planit-event-tickets' ); ?></th>
						<td>
							<code><?php echo esc_html( $hook_url ); ?></code>
							<p class="description"><?php esc_html_e( 'In Stripe, add this URL as a separate webhook endpoint and send these events: checkout.session.completed, checkout.session.async_payment_succeeded, checkout.session.async_payment_failed, checkout.session.expired, charge.refunded, charge.dispute.created, charge.dispute.closed.', 'planit-event-tickets' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="twtk_webhook_secret"><?php esc_html_e( 'Webhook signing secret', 'planit-event-tickets' ); ?></label></th>
						<td>
							<?php if ( $secret_ro ) : ?>
								<p><?php esc_html_e( 'Set by the TWTK_STRIPE_WEBHOOK_SECRET constant in wp-config.php.', 'planit-event-tickets' ); ?></p>
							<?php else : ?>
								<input type="password" id="twtk_webhook_secret" name="<?php echo esc_attr( TWTK_Settings::OPT_WEBHOOK ); ?>" value="<?php echo esc_attr( $secret_ok ? TWTK_Settings::MASK_PLACEHOLD : '' ); ?>" class="regular-text" autocomplete="off" placeholder="whsec_...">
								<p class="description"><?php esc_html_e( 'Starts with whsec_. Leave the masked value to keep the saved secret.', 'planit-event-tickets' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'PayPal status', 'planit-event-tickets' ); ?></th>
						<td>
							<?php if ( ! TWTK_Gateway_PayPal::is_configured() ) : ?>
								<strong><?php esc_html_e( 'Not configured. Add your PayPal client ID and secret in PlanIt Event Manager settings.', 'planit-event-tickets' ); ?></strong>
							<?php elseif ( ! TWTK_Gateway_PayPal::supports_currency( TWTK_Gateway_PayPal::currency() ) ) : ?>
								<strong>
									<?php
									echo esc_html(
										sprintf(
											/* translators: %s: currency code */
											__( 'PayPal cannot take payments in %s here. Choose another currency in PlanIt Event Manager settings.', 'planit-event-tickets' ),
											strtoupper( TWTK_Gateway_PayPal::currency() )
										)
									);
									?>
								</strong>
							<?php else : ?>
								<?php
								echo esc_html(
									sprintf(
										/* translators: 1: mode (test/live), 2: currency code */
										__( 'Credentials found for %1$s mode, currency %2$s. Tickets use the PayPal credentials and currency from PlanIt Event Manager.', 'planit-event-tickets' ),
										TWTK_Gateway_PayPal::mode(),
										strtoupper( TWTK_Gateway_PayPal::currency() )
									)
								);
								?>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'PayPal webhook endpoint', 'planit-event-tickets' ); ?></th>
						<td>
							<code><?php echo esc_html( $pp_hook_url ); ?></code>
							<p class="description"><?php esc_html_e( 'In the PayPal developer dashboard, add this URL as a separate webhook and send these events: Checkout order approved, Payment capture completed, pending, denied, declined, refunded and reversed, Customer dispute created and resolved. Then paste the webhook ID PayPal shows for it below. Do not reuse the ID of the PlanIt Event Manager webhook.', 'planit-event-tickets' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="twtk_paypal_webhook_id"><?php esc_html_e( 'PayPal webhook ID', 'planit-event-tickets' ); ?></label></th>
						<td>
							<?php if ( $pp_id_ro ) : ?>
								<p><?php esc_html_e( 'Set by the TWTK_PAYPAL_WEBHOOK_ID constant in wp-config.php.', 'planit-event-tickets' ); ?></p>
							<?php else : ?>
								<input type="text" id="twtk_paypal_webhook_id" name="<?php echo esc_attr( TWTK_Settings::OPT_PAYPAL_WH ); ?>" value="<?php echo esc_attr( TWTK_Settings::paypal_webhook_id() ); ?>" class="regular-text" autocomplete="off">
								<p class="description"><?php esc_html_e( 'Without it PayPal payments still complete when the buyer returns to your site, but refunds, disputes and buyers who close the window early are not picked up.', 'planit-event-tickets' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Square status', 'planit-event-tickets' ); ?></th>
						<td>
							<?php if ( ! TWTK_Gateway_Square::is_configured() ) : ?>
								<strong>
									<?php
									echo esc_html(
										sprintf(
											/* translators: %s: sandbox or production */
											__( 'Not configured for %s mode. Add an access token and location ID below.', 'planit-event-tickets' ),
											'live' === TWTK_Gateway_Square::mode() ? __( 'live (production)', 'planit-event-tickets' ) : __( 'test (sandbox)', 'planit-event-tickets' )
										)
									);
									?>
								</strong>
							<?php elseif ( ! TWTK_Gateway_Square::supports_currency( TWTK_Gateway_Square::currency() ) ) : ?>
								<strong>
									<?php
									echo esc_html(
										sprintf(
											/* translators: %s: currency code */
											__( 'Square cannot take payments in %s here. Choose another currency in PlanIt Event Manager settings.', 'planit-event-tickets' ),
											strtoupper( TWTK_Gateway_Square::currency() )
										)
									);
									?>
								</strong>
							<?php else : ?>
								<?php
								echo esc_html(
									sprintf(
										/* translators: 1: mode (test/live), 2: currency code */
										__( 'Credentials found for %1$s mode, currency %2$s. Test mode uses the Square sandbox, live mode uses production; the mode comes from PlanIt Event Manager.', 'planit-event-tickets' ),
										TWTK_Gateway_Square::mode(),
										strtoupper( TWTK_Gateway_Square::currency() )
									)
								);
								?>
							<?php endif; ?>
						</td>
					</tr>
					<?php
					self::square_secret_row( TWTK_Settings::OPT_SQ_TOKEN_TEST, 'twtk_square_sandbox_token', __( 'Square sandbox access token', 'planit-event-tickets' ), 'TWTK_SQUARE_SANDBOX_TOKEN', TWTK_Settings::square_token( 'test' ), __( 'From the Square Developer Dashboard, Credentials, Sandbox. Leave the masked value to keep the saved token.', 'planit-event-tickets' ) );
					self::square_text_row( TWTK_Settings::OPT_SQ_LOC_TEST, 'twtk_square_sandbox_location', __( 'Square sandbox location ID', 'planit-event-tickets' ), 'TWTK_SQUARE_SANDBOX_LOCATION', TWTK_Settings::square_location( 'test' ), __( 'Developer Dashboard, Locations (sandbox).', 'planit-event-tickets' ) );
					self::square_secret_row( TWTK_Settings::OPT_SQ_TOKEN_LIVE, 'twtk_square_live_token', __( 'Square live access token', 'planit-event-tickets' ), 'TWTK_SQUARE_LIVE_TOKEN', TWTK_Settings::square_token( 'live' ), __( 'From the Square Developer Dashboard, Credentials, Production. Leave the masked value to keep the saved token.', 'planit-event-tickets' ) );
					self::square_text_row( TWTK_Settings::OPT_SQ_LOC_LIVE, 'twtk_square_live_location', __( 'Square live location ID', 'planit-event-tickets' ), 'TWTK_SQUARE_LIVE_LOCATION', TWTK_Settings::square_location( 'live' ), __( 'Developer Dashboard, Locations (production).', 'planit-event-tickets' ) );
					?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Square webhook endpoint', 'planit-event-tickets' ); ?></th>
						<td>
							<code><?php echo esc_html( $sq_hook_url ); ?></code>
							<p class="description"><?php esc_html_e( 'In the Square Developer Dashboard, add this URL as a webhook subscription and send these events: payment.created, payment.updated, refund.created, refund.updated, dispute.created, dispute.state.changed. Then paste the signature key Square shows for it below.', 'planit-event-tickets' ); ?></p>
						</td>
					</tr>
					<?php
					self::square_secret_row( TWTK_Settings::OPT_SQ_WH_KEY, 'twtk_square_webhook_key', __( 'Square webhook signature key', 'planit-event-tickets' ), 'TWTK_SQUARE_WEBHOOK_KEY', TWTK_Settings::square_webhook_key(), __( 'Without it Square payments still complete when the buyer returns to your site, but refunds, disputes and buyers who close the window early are not picked up.', 'planit-event-tickets' ) );
					self::square_text_row( TWTK_Settings::OPT_SQ_WH_URL, 'twtk_square_webhook_url', __( 'Square notification URL (optional)', 'planit-event-tickets' ), 'TWTK_SQUARE_WEBHOOK_URL', TWTK_Settings::square_webhook_url(), __( 'Only if the URL you registered in Square is not exactly the endpoint above (for example a different domain or a plain-permalink address). Square signs the URL you registered, so the two must match.', 'planit-event-tickets' ) );
					?>
					<tr>
						<th scope="row"><label for="twtk_hold"><?php esc_html_e( 'Hold time (minutes)', 'planit-event-tickets' ); ?></label></th>
						<td>
							<input type="number" id="twtk_hold" name="<?php echo esc_attr( $opt ); ?>[hold_minutes]" value="<?php echo esc_attr( (string) (int) $s['hold_minutes'] ); ?>" min="<?php echo esc_attr( (string) TWTK_Settings::HOLD_MIN ); ?>" max="<?php echo esc_attr( (string) TWTK_Settings::HOLD_MAX ); ?>" class="small-text">
							<p class="description"><?php esc_html_e( 'How long tickets are held while the buyer pays (30 to 120). Stripe requires at least 30 minutes.', 'planit-event-tickets' ); ?></p>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Ticket pages', 'planit-event-tickets' ); ?></h2>
				<table class="form-table" role="presentation">
					<?php
					self::checkbox_row( $opt, 'auto_placement', $s, __( 'Show tickets on event pages', 'planit-event-tickets' ), __( 'Adds the ticket form below the content of single events that have ticket types. Turn off to place [planit_tickets] yourself.', 'planit-event-tickets' ) );
					self::checkbox_row( $opt, 'show_remaining', $s, __( 'Show "Only N left"', 'planit-event-tickets' ), __( 'Shown when 10 or fewer remain.', 'planit-event-tickets' ) );
					self::checkbox_row( $opt, 'addons_require_ticket', $s, __( 'Add-ons need a ticket', 'planit-event-tickets' ), __( 'An order that contains an add-on must also contain a ticket.', 'planit-event-tickets' ) );
					?>
					<tr>
						<th scope="row"><label for="twtk_max"><?php esc_html_e( 'Max tickets per order', 'planit-event-tickets' ); ?></label></th>
						<td><input type="number" id="twtk_max" name="<?php echo esc_attr( $opt ); ?>[max_tickets_per_order]" value="<?php echo esc_attr( (string) (int) $s['max_tickets_per_order'] ); ?>" min="1" max="100" class="small-text"></td>
					</tr>
					<tr>
						<th scope="row"><label for="twtk_order_page"><?php esc_html_e( 'Order page', 'planit-event-tickets' ); ?></label></th>
						<td>
							<?php
							wp_dropdown_pages(
								array(
									'name'              => esc_attr( $opt ) . '[order_page_id]',
									'id'                => 'twtk_order_page',
									'selected'          => (int) $s['order_page_id'],
									'show_option_none'  => esc_html__( 'The event page (default)', 'planit-event-tickets' ),
									'option_none_value' => '0',
								)
							);
							?>
							<p class="description"><?php esc_html_e( 'Optional page containing [planit_tickets_order]. Buyers land here after paying.', 'planit-event-tickets' ); ?></p>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Fees and tax', 'planit-event-tickets' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Optional. Passes a service fee and sales tax on to the buyer. They are shown as separate lines at checkout, on the order page and in emails. Free orders never carry either. Check your local tax rules; this is a calculator, not tax advice.', 'planit-event-tickets' ); ?></p>
				<table class="form-table" role="presentation">
					<?php
					self::text_row( $opt, 'fee_percent', $s, __( 'Service fee (%)', 'planit-event-tickets' ), __( 'Percentage of the amount after any discount, for example 3 or 2.9. Leave empty for none.', 'planit-event-tickets' ) );
					self::text_row( $opt, 'fee_fixed', $s, __( 'Service fee (fixed per order)', 'planit-event-tickets' ), __( 'Added to the percentage, for example 0.30. Leave empty for none.', 'planit-event-tickets' ) );
					self::text_row( $opt, 'fee_label', $s, __( 'Fee label', 'planit-event-tickets' ), __( 'Defaults to "Service fee".', 'planit-event-tickets' ) );
					?>
					<tr>
						<th scope="row"><label for="twtk_tax_mode"><?php esc_html_e( 'Tax', 'planit-event-tickets' ); ?></label></th>
						<td>
							<select id="twtk_tax_mode" name="<?php echo esc_attr( $opt ); ?>[tax_mode]">
								<option value="off" <?php selected( $s['tax_mode'], 'off' ); ?>><?php esc_html_e( 'Do not add tax', 'planit-event-tickets' ); ?></option>
								<option value="exclusive" <?php selected( $s['tax_mode'], 'exclusive' ); ?>><?php esc_html_e( 'Add tax on top of the prices', 'planit-event-tickets' ); ?></option>
								<option value="inclusive" <?php selected( $s['tax_mode'], 'inclusive' ); ?>><?php esc_html_e( 'Prices already include tax (show it on receipts)', 'planit-event-tickets' ); ?></option>
							</select>
						</td>
					</tr>
					<?php
					self::text_row( $opt, 'tax_percent', $s, __( 'Tax rate (%)', 'planit-event-tickets' ), __( 'For example 8.25.', 'planit-event-tickets' ) );
					self::text_row( $opt, 'tax_label', $s, __( 'Tax label', 'planit-event-tickets' ), __( 'Defaults to "Tax". Use VAT, GST or similar if you prefer.', 'planit-event-tickets' ) );
					self::checkbox_row( $opt, 'tax_on_fee', $s, __( 'Tax the service fee too', 'planit-event-tickets' ), __( 'When on, the fee is part of the taxable amount.', 'planit-event-tickets' ) );
					?>
				</table>

				<h2><?php esc_html_e( 'Applications', 'planit-event-tickets' ); ?></h2>
				<table class="form-table" role="presentation">
					<?php self::text_row( $opt, 'application_hold_hours', $s, __( 'Hold approved spaces for (hours)', 'planit-event-tickets' ), __( 'After you approve an application, its spaces are held this long while the applicant pays. Then they are released.', 'planit-event-tickets' ), 'number' ); ?>
				</table>

				<h2><?php esc_html_e( 'Emails', 'planit-event-tickets' ); ?></h2>
				<table class="form-table" role="presentation">
					<?php
					self::text_row( $opt, 'email_from_name', $s, __( 'From name', 'planit-event-tickets' ), '' );
					self::text_row( $opt, 'email_from_address', $s, __( 'From email', 'planit-event-tickets' ), __( 'Use an address on your own domain for best delivery.', 'planit-event-tickets' ), 'email' );
					self::text_row( $opt, 'email_subject', $s, __( 'Subject', 'planit-event-tickets' ), __( 'Placeholders: {event}, {order}.', 'planit-event-tickets' ) );
					self::text_row( $opt, 'notify_emails', $s, __( 'Notify on each sale', 'planit-event-tickets' ), __( 'Comma separated. Leave empty to notify the site admin address.', 'planit-event-tickets' ) );
					?>
					<tr>
						<th scope="row"><label for="twtk_intro"><?php esc_html_e( 'Intro text', 'planit-event-tickets' ); ?></label></th>
						<td><textarea id="twtk_intro" name="<?php echo esc_attr( $opt ); ?>[email_intro]" rows="3" class="large-text"><?php echo esc_textarea( (string) $s['email_intro'] ); ?></textarea></td>
					</tr>
					<tr>
						<th scope="row"><label for="twtk_footer"><?php esc_html_e( 'Footer text', 'planit-event-tickets' ); ?></label></th>
						<td><textarea id="twtk_footer" name="<?php echo esc_attr( $opt ); ?>[email_footer]" rows="3" class="large-text"><?php echo esc_textarea( (string) $s['email_footer'] ); ?></textarea></td>
					</tr>
					<?php
					self::checkbox_row( $opt, 'pdf_tickets', $s, __( 'PDF tickets', 'planit-event-tickets' ), __( 'Show a "Download PDF tickets" button on the order page. One printable page per ticket, with the QR code.', 'planit-event-tickets' ) );
					self::checkbox_row( $opt, 'pdf_attach', $s, __( 'Attach the PDF to the tickets email', 'planit-event-tickets' ), __( 'Off by default: attachments can hurt email delivery. The email always links to the order page.', 'planit-event-tickets' ) );
					?>
				</table>

				<h2><?php esc_html_e( 'Refunds, reminders and retention', 'planit-event-tickets' ); ?></h2>
				<table class="form-table" role="presentation">
					<?php self::checkbox_row( $opt, 'refund_email', $s, __( 'Email buyers about refunds', 'planit-event-tickets' ), __( 'Sends a short confirmation when you refund an order. You can still switch it off per refund.', 'planit-event-tickets' ) ); ?>
					<tr>
						<th scope="row"><label for="twtk_policy"><?php esc_html_e( 'Refund policy', 'planit-event-tickets' ); ?></label></th>
						<td>
							<textarea id="twtk_policy" name="<?php echo esc_attr( $opt ); ?>[refund_policy]" rows="3" class="large-text"><?php echo esc_textarea( (string) $s['refund_policy'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Shown at checkout and in the tickets email. An event can override it in its Tickets box.', 'planit-event-tickets' ); ?></p>
						</td>
					</tr>
					<?php
					self::text_row( $opt, 'reminder_days', $s, __( 'Reminder email (days before)', 'planit-event-tickets' ), __( '0 turns reminders off. Sent once per ticket holder, and can be skipped per event.', 'planit-event-tickets' ), 'number' );
					self::text_row( $opt, 'retention_days', $s, __( 'Erase attendee answers after (days)', 'planit-event-tickets' ), __( '0 keeps them forever. Otherwise answers and waiver typed names are blanked this many days after the event; orders and amounts stay.', 'planit-event-tickets' ), 'number' );
					?>
				</table>

				<h2><?php esc_html_e( 'Privacy and data', 'planit-event-tickets' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="twtk_ip"><?php esc_html_e( 'Visitor IP address', 'planit-event-tickets' ); ?></label></th>
						<td>
							<select id="twtk_ip" name="<?php echo esc_attr( $opt ); ?>[ip_mode]">
								<option value="hash" <?php selected( $s['ip_mode'], 'hash' ); ?>><?php esc_html_e( 'Store a one-way hash (recommended)', 'planit-event-tickets' ); ?></option>
								<option value="raw" <?php selected( $s['ip_mode'], 'raw' ); ?>><?php esc_html_e( 'Store the raw address (waiver evidence)', 'planit-event-tickets' ); ?></option>
							</select>
						</td>
					</tr>
					<?php self::checkbox_row( $opt, 'delete_on_uninstall', $s, __( 'Delete all data on uninstall', 'planit-event-tickets' ), __( 'Removes orders, tickets and settings when the plugin is deleted. Off by default: deactivating never deletes data.', 'planit-event-tickets' ) ); ?>
				</table>

				<?php submit_button(); ?>
			</form>

			<h2 id="twtk-license"><?php esc_html_e( 'Licence', 'planit-event-tickets' ); ?></h2>
			<?php if ( TWTK_License::is_forced() || TWTK_License::is_demo_environment() ) : ?>
				<p><?php esc_html_e( 'This site is running in a development or demo environment: ticket sales are enabled without a key.', 'planit-event-tickets' ); ?></p>
			<?php endif; ?>
			<p>
				<?php
				echo 'valid' === $status
					? '<strong>' . esc_html__( 'Status: active', 'planit-event-tickets' ) . '</strong>'
					: '<strong>' . esc_html__( 'Status: not active', 'planit-event-tickets' ) . '</strong>';
				?>
				<?php if ( '' !== $message ) : ?>
					- <?php echo esc_html( $message ); ?>
				<?php endif; ?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="twtk_license_action">
				<input type="hidden" name="twtk_nonce" value="<?php echo esc_attr( wp_create_nonce( 'twtk_license_action' ) ); ?>">
				<p>
					<label for="twtk_license_key" class="screen-reader-text"><?php esc_html_e( 'Licence key', 'planit-event-tickets' ); ?></label>
					<input type="text" id="twtk_license_key" name="twtk_license_key" class="regular-text" value="" placeholder="<?php echo esc_attr( '' !== $masked ? $masked : __( 'Licence key', 'planit-event-tickets' ) ); ?>" autocomplete="off">
				</p>
				<p>
					<button type="submit" name="twtk_do" value="activate" class="button button-primary"><?php esc_html_e( 'Activate', 'planit-event-tickets' ); ?></button>
					<button type="submit" name="twtk_do" value="validate" class="button"><?php esc_html_e( 'Re-check', 'planit-event-tickets' ); ?></button>
					<button type="submit" name="twtk_do" value="deactivate" class="button"><?php esc_html_e( 'Deactivate on this site', 'planit-event-tickets' ); ?></button>
				</p>
			</form>
		</div>
		<?php
	}

	/**
	 * Checkbox row with a hidden "no" so unchecked boxes are saved.
	 *
	 * @param string              $opt   Option name.
	 * @param string              $key   Setting key.
	 * @param array<string,mixed> $s     Settings.
	 * @param string              $label Label.
	 * @param string              $help  Help text.
	 * @return void
	 */
	private static function checkbox_row( $opt, $key, array $s, $label, $help ) {
		$name = $opt . '[' . $key . ']';
		?>
		<tr>
			<th scope="row"><?php echo esc_html( $label ); ?></th>
			<td>
				<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="no">
				<label>
					<input type="checkbox" name="<?php echo esc_attr( $name ); ?>" value="yes" <?php checked( 'yes', $s[ $key ] ); ?>>
					<?php echo esc_html( $help ); ?>
				</label>
			</td>
		</tr>
		<?php
	}

	/**
	 * Text input row.
	 *
	 * @param string              $opt   Option name.
	 * @param string              $key   Setting key.
	 * @param array<string,mixed> $s     Settings.
	 * @param string              $label Label.
	 * @param string              $help  Help text.
	 * @param string              $type  Input type.
	 * @return void
	 */
	private static function text_row( $opt, $key, array $s, $label, $help, $type = 'text' ) {
		$id = 'twtk_' . $key;
		?>
		<tr>
			<th scope="row"><label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label></th>
			<td>
				<input type="<?php echo esc_attr( $type ); ?>" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $opt . '[' . $key . ']' ); ?>" value="<?php echo esc_attr( (string) $s[ $key ] ); ?>" class="regular-text">
				<?php if ( '' !== $help ) : ?>
					<p class="description"><?php echo esc_html( $help ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}
}
