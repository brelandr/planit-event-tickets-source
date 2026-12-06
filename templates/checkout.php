<?php
/**
 * Ticket purchase form (step 1: choose tickets, step 2: details).
 *
 * @package PlanIt_Event_Tickets
 *
 * @var array<string,mixed> $vars Provided by TWTK_Public::render_for_event().
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$twtk_event_id  = (int) $vars['event_id'];
$twtk_types     = $vars['types'];
$twtk_state     = (array) $vars['state'];
$twtk_step      = (string) $vars['step'];
$twtk_nonce     = (string) $vars['nonce'];
$twtk_token     = (string) $vars['token'];
$twtk_captcha   = $vars['captcha'];
$twtk_errors    = isset( $twtk_state['errors'] ) && is_wp_error( $twtk_state['errors'] ) ? $twtk_state['errors'] : null;
$twtk_items     = isset( $twtk_state['items'] ) && is_array( $twtk_state['items'] ) ? $twtk_state['items'] : array();
$twtk_preview   = isset( $twtk_state['preview'] ) && is_array( $twtk_state['preview'] ) ? $twtk_state['preview'] : null;
$twtk_show_left = 'yes' === TWTK_Settings::get( 'show_remaining', 'yes' );
$twtk_form_id   = 'twtk-form-' . $twtk_event_id;
$twtk_action_url = isset( $vars['action_url'] ) ? (string) $vars['action_url'] : ''; // Empty posts back to the current URL.
$twtk_app_key   = isset( $twtk_state['application_key'] ) ? (string) $twtk_state['application_key'] : '';
$twtk_promo_in  = isset( $twtk_state['promo_code'] ) ? (string) $twtk_state['promo_code'] : '';

if ( 'details' === $twtk_step && null === $twtk_preview ) {
	$twtk_step = 'select';
}
?>
<div class="twtk twtk-checkout" id="<?php echo esc_attr( 'twtk-' . $twtk_event_id ); ?>">
	<h2 class="twtk-heading"><?php esc_html_e( 'Tickets', 'planit-event-tickets' ); ?></h2>

	<?php if ( $twtk_errors ) : ?>
		<div class="twtk-errors" role="alert">
			<ul>
				<?php foreach ( $twtk_errors->get_error_messages() as $twtk_message ) : ?>
					<li><?php echo esc_html( $twtk_message ); ?></li>
				<?php endforeach; ?>
			</ul>
		</div>
	<?php endif; ?>

	<?php if ( ! empty( $twtk_state['application_received'] ) ) : ?>
		<div class="twtk-notice" role="status">
			<?php esc_html_e( 'Thank you. Your application was sent. Nothing has been charged. We will email you when it has been reviewed.', 'planit-event-tickets' ); ?>
		</div>
	<?php endif; ?>

	<?php if ( ! empty( $twtk_state['application_notice'] ) ) : ?>
		<div class="twtk-errors" role="alert"><p><?php echo esc_html( (string) $twtk_state['application_notice'] ); ?></p></div>
	<?php endif; ?>

	<?php if ( ! empty( $twtk_state['resent'] ) ) : ?>
		<div class="twtk-notice" role="status">
			<?php esc_html_e( 'If we found tickets for that email address, we have sent you a link to them.', 'planit-event-tickets' ); ?>
		</div>
	<?php endif; ?>

	<?php if ( 'details' === $twtk_step && $twtk_preview ) : ?>

		<?php
		$twtk_currency         = (string) $twtk_preview['currency'];
		$twtk_buyer            = isset( $twtk_state['buyer'] ) && is_array( $twtk_state['buyer'] ) ? $twtk_state['buyer'] : array(
			'name'  => '',
			'email' => '',
			'phone' => '',
		);
		$twtk_posted_attendees = isset( $twtk_state['posted_attendees'] ) && is_array( $twtk_state['posted_attendees'] ) ? $twtk_state['posted_attendees'] : array();
		$twtk_is_free          = 0 === (int) $twtk_preview['total'];
		?>
		<form method="post" action="<?php echo esc_url( $twtk_action_url ); ?>" class="twtk-form twtk-details" id="<?php echo esc_attr( $twtk_form_id ); ?>">
			<input type="hidden" name="twtk_action" value="checkout">
			<input type="hidden" name="twtk_event_id" value="<?php echo esc_attr( (string) $twtk_event_id ); ?>">
			<input type="hidden" name="twtk_nonce" value="<?php echo esc_attr( $twtk_nonce ); ?>">
			<input type="hidden" name="twtk_form_token" value="<?php echo esc_attr( $twtk_token ); ?>">
			<?php if ( '' !== $twtk_app_key ) : ?>
				<input type="hidden" name="twtk_application" value="<?php echo esc_attr( $twtk_app_key ); ?>">
			<?php endif; ?>
			<?php /* First submit button in the form: pressing Enter in a field pays, it never applies a promo code by accident. */ ?>
			<button type="submit" class="twtk-default-submit" tabindex="-1" aria-hidden="true"><?php esc_html_e( 'Continue', 'planit-event-tickets' ); ?></button>
			<?php foreach ( $twtk_preview['lines'] as $twtk_type_id => $twtk_line ) : ?>
				<input type="hidden" name="<?php echo esc_attr( 'twtk_items[' . (int) $twtk_type_id . ']' ); ?>" value="<?php echo esc_attr( (string) (int) $twtk_line['qty'] ); ?>">
			<?php endforeach; ?>

			<div class="twtk-summary">
				<h3><?php esc_html_e( 'Your order', 'planit-event-tickets' ); ?></h3>
				<table class="twtk-table">
					<tbody>
					<?php foreach ( $twtk_preview['lines'] as $twtk_line ) : ?>
						<tr>
							<td><?php echo esc_html( (int) $twtk_line['qty'] . ' x ' . $twtk_line['type']['name'] ); ?></td>
							<td class="twtk-amount"><?php echo esc_html( TWTK_Money::format( (int) $twtk_line['unit_price_minor'] * (int) $twtk_line['qty'], $twtk_currency, true ) ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
					<tfoot>
						<?php
						$twtk_rows = TWTK_Adjustments::breakdown(
							array(
								'discount_minor' => (int) $twtk_preview['discount'],
								'promo_code'     => (string) $twtk_preview['promo_code'],
								'fee_minor'      => (int) $twtk_preview['fee'],
								'tax_minor'      => (int) $twtk_preview['tax'],
								'tax_included'   => ! empty( $twtk_preview['tax_included'] ),
							)
						);
						?>
						<?php if ( ! empty( $twtk_rows ) ) : ?>
							<tr>
								<th scope="row"><?php esc_html_e( 'Subtotal', 'planit-event-tickets' ); ?></th>
								<td class="twtk-amount"><?php echo esc_html( TWTK_Money::format( (int) $twtk_preview['subtotal'], $twtk_currency, true ) ); ?></td>
							</tr>
							<?php foreach ( $twtk_rows as $twtk_row ) : ?>
								<tr class="<?php echo esc_attr( 'twtk-row-' . $twtk_row['key'] ); ?>">
									<th scope="row">
										<?php echo esc_html( $twtk_row['label'] ); ?>
										<?php if ( '' !== $twtk_row['note'] ) : ?>
											<small>(<?php echo esc_html( $twtk_row['note'] ); ?>)</small>
										<?php endif; ?>
									</th>
									<td class="twtk-amount"><?php echo esc_html( TWTK_Money::format( (int) $twtk_row['minor'], $twtk_currency ) ); ?></td>
								</tr>
							<?php endforeach; ?>
						<?php endif; ?>
						<tr>
							<th scope="row"><?php esc_html_e( 'Total', 'planit-event-tickets' ); ?></th>
							<td class="twtk-amount"><strong><?php echo esc_html( TWTK_Money::format( (int) $twtk_preview['total'], $twtk_currency, true ) ); ?></strong></td>
						</tr>
					</tfoot>
				</table>
				<?php if ( '' === $twtk_app_key && ( (int) $twtk_preview['subtotal'] > 0 ) ) : ?>
					<div class="twtk-promo">
						<label for="<?php echo esc_attr( $twtk_form_id . '-promo' ); ?>"><?php esc_html_e( 'Promo code', 'planit-event-tickets' ); ?></label>
						<input type="text" id="<?php echo esc_attr( $twtk_form_id . '-promo' ); ?>" name="twtk_promo" value="<?php echo esc_attr( $twtk_promo_in ); ?>" autocomplete="off" maxlength="40">
						<button type="submit" name="twtk_apply_promo" value="1" class="twtk-button" formnovalidate><?php esc_html_e( 'Apply', 'planit-event-tickets' ); ?></button>
						<?php if ( '' !== (string) $twtk_preview['promo_error'] ) : ?>
							<p class="twtk-promo-error" role="alert"><?php echo esc_html( (string) $twtk_preview['promo_error'] ); ?></p>
						<?php elseif ( (int) $twtk_preview['discount'] > 0 ) : ?>
							<p class="twtk-promo-ok" role="status">
								<?php
								echo esc_html(
									sprintf(
										/* translators: %s: promo code */
										__( 'Code %s applied.', 'planit-event-tickets' ),
										(string) $twtk_preview['promo_code']
									)
								);
								?>
							</p>
						<?php endif; ?>
					</div>
				<?php endif; ?>
			</div>

			<fieldset class="twtk-buyer">
				<legend><?php esc_html_e( 'Your details', 'planit-event-tickets' ); ?></legend>
				<p>
					<label for="<?php echo esc_attr( $twtk_form_id . '-name' ); ?>"><?php esc_html_e( 'Full name', 'planit-event-tickets' ); ?></label>
					<input type="text" id="<?php echo esc_attr( $twtk_form_id . '-name' ); ?>" name="twtk_buyer[name]" value="<?php echo esc_attr( (string) $twtk_buyer['name'] ); ?>" required autocomplete="name">
				</p>
				<p>
					<label for="<?php echo esc_attr( $twtk_form_id . '-email' ); ?>"><?php esc_html_e( 'Email (we send your tickets here)', 'planit-event-tickets' ); ?></label>
					<input type="email" id="<?php echo esc_attr( $twtk_form_id . '-email' ); ?>" name="twtk_buyer[email]" value="<?php echo esc_attr( (string) $twtk_buyer['email'] ); ?>" required autocomplete="email">
				</p>
				<p>
					<label for="<?php echo esc_attr( $twtk_form_id . '-phone' ); ?>"><?php esc_html_e( 'Phone (optional)', 'planit-event-tickets' ); ?></label>
					<input type="tel" id="<?php echo esc_attr( $twtk_form_id . '-phone' ); ?>" name="twtk_buyer[phone]" value="<?php echo esc_attr( (string) $twtk_buyer['phone'] ); ?>" autocomplete="tel">
				</p>
			</fieldset>

			<?php
			$twtk_posted_answers = isset( $twtk_state['posted_answers'] ) && is_array( $twtk_state['posted_answers'] ) ? $twtk_state['posted_answers'] : array();
			$twtk_posted_waivers = isset( $twtk_state['posted_waivers'] ) && is_array( $twtk_state['posted_waivers'] ) ? $twtk_state['posted_waivers'] : array();
			$twtk_posted_wnames  = isset( $twtk_state['posted_waiver_names'] ) && is_array( $twtk_state['posted_waiver_names'] ) ? $twtk_state['posted_waiver_names'] : array();
			$twtk_waivers_needed = TWTK_Waivers::required_for_cart( $twtk_event_id, $twtk_preview['lines'] );
			$twtk_first_ticket   = true;
			foreach ( $twtk_preview['lines'] as $twtk_type_id => $twtk_line ) :
				$twtk_is_ticket = 'ticket' === $twtk_line['type']['kind'];
				$twtk_set       = ! empty( $twtk_line['type']['question_set_id'] ) ? TWTK_Questions::get_set( (int) $twtk_line['type']['question_set_id'] ) : null;
				$twtk_tq        = $twtk_set ? TWTK_Questions::for_scope( $twtk_set['questions'], 'ticket' ) : array();
				$twtk_has_q     = ! empty( TWTK_Questions::answerable( $twtk_tq ) );
				$twtk_line_wvs  = array();
				foreach ( $twtk_waivers_needed as $twtk_wid => $twtk_need ) {
					if ( $twtk_need['per_ticket'] && in_array( (int) $twtk_type_id, $twtk_need['type_ids'], true ) ) {
						$twtk_line_wvs[ $twtk_wid ] = $twtk_need['waiver'];
					}
				}
				if ( ! $twtk_is_ticket && ! $twtk_has_q ) {
					continue;
				}
				?>
				<fieldset class="twtk-attendees">
					<legend>
						<?php
						echo $twtk_is_ticket
							? esc_html( sprintf( /* translators: %s: ticket name */ __( 'Who is each %s for?', 'planit-event-tickets' ), $twtk_line['type']['name'] ) )
							: esc_html( sprintf( /* translators: %s: add-on name */ __( 'Details for %s', 'planit-event-tickets' ), $twtk_line['type']['name'] ) );
						?>
					</legend>
					<?php for ( $twtk_i = 0; $twtk_i < (int) $twtk_line['qty']; $twtk_i++ ) : ?>
						<?php
						$twtk_posted = isset( $twtk_posted_attendees[ $twtk_type_id ][ $twtk_i ] ) && is_array( $twtk_posted_attendees[ $twtk_type_id ][ $twtk_i ] ) ? $twtk_posted_attendees[ $twtk_type_id ][ $twtk_i ] : array();
						$twtk_pname  = isset( $twtk_posted['name'] ) ? (string) $twtk_posted['name'] : '';
						$twtk_pemail = isset( $twtk_posted['email'] ) ? (string) $twtk_posted['email'] : '';
						$twtk_pans   = isset( $twtk_posted['answers'] ) && is_array( $twtk_posted['answers'] ) ? $twtk_posted['answers'] : array();
						$twtk_base   = 'twtk_attendees[' . (int) $twtk_type_id . '][' . $twtk_i . ']';
						$twtk_fid    = $twtk_form_id . '-a-' . (int) $twtk_type_id . '-' . $twtk_i;
						?>
						<div class="twtk-attendee">
							<p class="twtk-attendee-title">
								<?php
								echo $twtk_is_ticket
									? esc_html( sprintf( /* translators: %d: ticket number */ __( 'Ticket %d', 'planit-event-tickets' ), $twtk_i + 1 ) )
									: esc_html( sprintf( /* translators: 1: add-on name, 2: number */ __( '%1$s %2$d', 'planit-event-tickets' ), $twtk_line['type']['name'], $twtk_i + 1 ) );
								?>
								<?php if ( $twtk_is_ticket && $twtk_first_ticket ) : ?>
									<label class="twtk-same">
										<input type="checkbox" name="twtk_same_as_buyer" value="1" data-twtk-same="<?php echo esc_attr( $twtk_fid ); ?>">
										<?php esc_html_e( 'Same as buyer', 'planit-event-tickets' ); ?>
									</label>
								<?php endif; ?>
							</p>
							<?php if ( $twtk_is_ticket ) : ?>
								<p>
									<label for="<?php echo esc_attr( $twtk_fid . '-name' ); ?>"><?php esc_html_e( 'Name', 'planit-event-tickets' ); ?></label>
									<input type="text" id="<?php echo esc_attr( $twtk_fid . '-name' ); ?>" name="<?php echo esc_attr( $twtk_base . '[name]' ); ?>" value="<?php echo esc_attr( $twtk_pname ); ?>"<?php echo $twtk_first_ticket ? '' : ' required'; ?>>
								</p>
								<p>
									<label for="<?php echo esc_attr( $twtk_fid . '-email' ); ?>"><?php esc_html_e( 'Email (optional, we send them a copy)', 'planit-event-tickets' ); ?></label>
									<input type="email" id="<?php echo esc_attr( $twtk_fid . '-email' ); ?>" name="<?php echo esc_attr( $twtk_base . '[email]' ); ?>" value="<?php echo esc_attr( $twtk_pemail ); ?>">
								</p>
							<?php endif; ?>
							<?php if ( $twtk_has_q ) : ?>
								<div class="twtk-questions" data-twtk-questions>
									<?php TWTK_Form::questions( $twtk_tq, $twtk_base . '[answers]', $twtk_fid . '-q', $twtk_pans ); ?>
								</div>
							<?php endif; ?>
							<?php foreach ( $twtk_line_wvs as $twtk_wid => $twtk_waiver ) : ?>
								<?php
								TWTK_Form::waiver(
									$twtk_waiver,
									$twtk_base . '[waivers][' . (int) $twtk_wid . ']',
									$twtk_base . '[waiver_names][' . (int) $twtk_wid . ']',
									$twtk_fid . '-w-' . (int) $twtk_wid,
									! empty( $twtk_posted['waivers'][ $twtk_wid ] ),
									isset( $twtk_posted['waiver_names'][ $twtk_wid ] ) ? (string) $twtk_posted['waiver_names'][ $twtk_wid ] : ''
								);
								?>
							<?php endforeach; ?>
						</div>
						<?php
						if ( $twtk_is_ticket ) {
							$twtk_first_ticket = false;
						}
						?>
					<?php endfor; ?>
				</fieldset>
			<?php endforeach; ?>

			<?php foreach ( TWTK_Questions::order_questions_for_lines( $twtk_preview['lines'] ) as $twtk_set_id => $twtk_group ) : ?>
				<fieldset class="twtk-order-questions">
					<legend><?php esc_html_e( 'About your order', 'planit-event-tickets' ); ?></legend>
					<div class="twtk-questions" data-twtk-questions>
						<?php
						TWTK_Form::questions(
							$twtk_group['questions'],
							'twtk_answers[' . (int) $twtk_set_id . ']',
							$twtk_form_id . '-oq-' . (int) $twtk_set_id,
							isset( $twtk_posted_answers[ $twtk_set_id ] ) && is_array( $twtk_posted_answers[ $twtk_set_id ] ) ? $twtk_posted_answers[ $twtk_set_id ] : array()
						);
						?>
					</div>
				</fieldset>
			<?php endforeach; ?>

			<?php foreach ( $twtk_waivers_needed as $twtk_wid => $twtk_need ) : ?>
				<?php
				if ( $twtk_need['per_ticket'] ) {
					continue;
				}
				TWTK_Form::waiver(
					$twtk_need['waiver'],
					'twtk_waiver[' . (int) $twtk_wid . ']',
					'twtk_waiver_name[' . (int) $twtk_wid . ']',
					$twtk_form_id . '-w-' . (int) $twtk_wid,
					! empty( $twtk_posted_waivers[ $twtk_wid ] ),
					isset( $twtk_posted_wnames[ $twtk_wid ] ) ? (string) $twtk_posted_wnames[ $twtk_wid ] : ''
				);
				?>
			<?php endforeach; ?>

			<?php
			/**
			 * Add fields to the details step (attendee questions, waivers).
			 *
			 * @param array<string,mixed> $twtk_preview Validated cart preview.
			 * @param int                 $twtk_event_id Event ID.
			 */
			do_action( 'twtk_checkout_details_fields', $twtk_preview, $twtk_event_id );
			?>

			<?php /* Honeypot: hidden from people, visible to naive bots. */ ?>
			<div class="twtk-hp" aria-hidden="true">
				<label for="<?php echo esc_attr( $twtk_form_id . '-website' ); ?>"><?php esc_html_e( 'Leave this field empty', 'planit-event-tickets' ); ?></label>
				<input type="text" id="<?php echo esc_attr( $twtk_form_id . '-website' ); ?>" name="twtk_website" value="" tabindex="-1" autocomplete="off">
			</div>

			<?php if ( is_array( $twtk_captcha ) ) : ?>
				<?php
				if ( class_exists( 'TWEC_Spam_Guard', false ) ) {
					TWEC_Spam_Guard::print_vendor_script_tag_once( $twtk_captcha['provider'], $twtk_captcha['siteKey'] );
				}
				?>
				<?php if ( 'turnstile' === $twtk_captcha['provider'] ) : ?>
					<div class="cf-turnstile" data-sitekey="<?php echo esc_attr( $twtk_captcha['siteKey'] ); ?>"></div>
				<?php else : ?>
					<input type="hidden" name="twec_captcha_token" value="" data-twtk-recaptcha="<?php echo esc_attr( $twtk_captcha['siteKey'] ); ?>">
				<?php endif; ?>
			<?php endif; ?>

			<?php $twtk_policy = TWTK_Refunds::policy_for_event( $twtk_event_id ); ?>
			<?php if ( '' !== $twtk_policy ) : ?>
				<p class="twtk-policy"><strong><?php esc_html_e( 'Refund policy', 'planit-event-tickets' ); ?>:</strong> <?php echo esc_html( $twtk_policy ); ?></p>
			<?php endif; ?>

			<p class="twtk-actions">
				<button type="submit" class="twtk-button twtk-button-primary" data-twtk-submit>
					<?php echo $twtk_is_free ? esc_html__( 'Reserve free tickets', 'planit-event-tickets' ) : esc_html__( 'Continue to payment', 'planit-event-tickets' ); ?>
				</button>
				<?php if ( '' === $twtk_app_key ) : ?>
					<a class="twtk-back" href="<?php echo esc_url( $twtk_action_url ); ?>"><?php esc_html_e( 'Change tickets', 'planit-event-tickets' ); ?></a>
				<?php endif; ?>
			</p>
			<?php if ( ! $twtk_is_free ) : ?>
				<p class="twtk-hold-note">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %d: minutes the tickets are held */
							__( 'We hold your tickets for %d minutes while you pay.', 'planit-event-tickets' ),
							TWTK_Settings::hold_minutes()
						)
					);
					?>
				</p>
			<?php endif; ?>
		</form>

	<?php else : ?>

		<form method="post" action="<?php echo esc_url( $twtk_action_url ); ?>" class="twtk-form twtk-select" id="<?php echo esc_attr( $twtk_form_id ); ?>">
			<input type="hidden" name="twtk_action" value="details">
			<input type="hidden" name="twtk_event_id" value="<?php echo esc_attr( (string) $twtk_event_id ); ?>">
			<input type="hidden" name="twtk_nonce" value="<?php echo esc_attr( $twtk_nonce ); ?>">

			<ul class="twtk-types">
				<?php foreach ( $twtk_types as $twtk_type ) : ?>
					<?php
					$twtk_type_id = (int) $twtk_type['id'];
					$twtk_cur     = (string) $twtk_type['currency'];
					$twtk_sale    = TWTK_Ticket_Types::sale_state( $twtk_type );
					$twtk_price   = TWTK_Ticket_Types::checkout_price( $twtk_type );
					$twtk_left    = TWTK_Capacity::remaining_for( $twtk_type );
					$twtk_max     = max( 1, (int) $twtk_type['max_per_order'] );
					if ( null !== $twtk_left ) {
						$twtk_max = min( $twtk_max, max( 0, $twtk_left ) );
					}
					$twtk_chosen = isset( $twtk_items[ $twtk_type_id ] ) ? (int) $twtk_items[ $twtk_type_id ] : 0;
					?>
					<li class="twtk-type">
						<div class="twtk-type-info">
							<strong class="twtk-type-name"><?php echo esc_html( $twtk_type['name'] ); ?></strong>
							<?php if ( 'addon' === $twtk_type['kind'] ) : ?>
								<span class="twtk-badge"><?php esc_html_e( 'Add-on', 'planit-event-tickets' ); ?></span>
							<?php endif; ?>
							<?php if ( '' !== trim( (string) $twtk_type['description'] ) ) : ?>
								<div class="twtk-type-desc"><?php echo wp_kses_post( wpautop( (string) $twtk_type['description'] ) ); ?></div>
							<?php endif; ?>
							<?php if ( 'on_sale' === $twtk_sale && $twtk_show_left && null !== $twtk_left && $twtk_left <= 10 ) : ?>
								<div class="twtk-left">
									<?php
									echo esc_html(
										sprintf(
											/* translators: %d: number of tickets left */
											_n( 'Only %d left', 'Only %d left', $twtk_left, 'planit-event-tickets' ),
											$twtk_left
										)
									);
									?>
								</div>
							<?php endif; ?>
						</div>
						<div class="twtk-type-buy">
							<span class="twtk-price"><?php echo esc_html( TWTK_Money::format( $twtk_price, $twtk_cur, true ) ); ?></span>
							<?php if ( ! empty( $twtk_type['application_mode'] ) ) : ?>
								<span class="twtk-state"><?php echo 'on_sale' === $twtk_sale ? esc_html__( 'By application', 'planit-event-tickets' ) : esc_html( TWTK_Checkout::state_message( $twtk_sale, $twtk_type ) ); ?></span>
							<?php elseif ( 'on_sale' === $twtk_sale && $twtk_max > 0 ) : ?>
								<label class="screen-reader-text" for="<?php echo esc_attr( $twtk_form_id . '-q-' . $twtk_type_id ); ?>">
									<?php echo esc_html( sprintf( /* translators: %s: ticket name */ __( 'Quantity for %s', 'planit-event-tickets' ), $twtk_type['name'] ) ); ?>
								</label>
								<input type="number" class="twtk-qty" id="<?php echo esc_attr( $twtk_form_id . '-q-' . $twtk_type_id ); ?>" name="<?php echo esc_attr( 'twtk_items[' . $twtk_type_id . ']' ); ?>" value="<?php echo esc_attr( (string) $twtk_chosen ); ?>" min="0" max="<?php echo esc_attr( (string) $twtk_max ); ?>" inputmode="numeric">
							<?php else : ?>
								<span class="twtk-state"><?php echo esc_html( TWTK_Checkout::state_message( 'on_sale' === $twtk_sale ? 'sold_out' : $twtk_sale, $twtk_type ) ); ?></span>
							<?php endif; ?>
						</div>
					</li>
				<?php endforeach; ?>
			</ul>

			<p class="twtk-actions">
				<button type="submit" class="twtk-button twtk-button-primary"><?php esc_html_e( 'Continue', 'planit-event-tickets' ); ?></button>
			</p>
		</form>

		<?php
		$twtk_apply_types = array();
		foreach ( $twtk_types as $twtk_type ) {
			if ( ! empty( $twtk_type['application_mode'] ) && 'ticket' === $twtk_type['kind'] && 'on_sale' === TWTK_Ticket_Types::sale_state( $twtk_type ) ) {
				$twtk_apply_types[] = $twtk_type;
			}
		}
		$twtk_posted_app = isset( $twtk_state['posted_application'] ) && is_array( $twtk_state['posted_application'] ) ? $twtk_state['posted_application'] : array();
		?>
		<?php if ( ! empty( $twtk_apply_types ) ) : ?>
			<details class="twtk-apply"<?php echo ( ! empty( $twtk_posted_app ) || ! empty( $twtk_state['application_received'] ) ) ? ' open' : ''; ?>>
				<summary><?php esc_html_e( 'Apply for a space', 'planit-event-tickets' ); ?></summary>
				<form method="post" action="<?php echo esc_url( $twtk_action_url ); ?>" class="twtk-form twtk-apply-form" id="<?php echo esc_attr( $twtk_form_id . '-apply' ); ?>">
					<input type="hidden" name="twtk_action" value="apply">
					<input type="hidden" name="twtk_event_id" value="<?php echo esc_attr( (string) $twtk_event_id ); ?>">
					<input type="hidden" name="twtk_nonce" value="<?php echo esc_attr( $twtk_nonce ); ?>">
					<input type="hidden" name="twtk_form_token" value="<?php echo esc_attr( $twtk_token ); ?>">
					<p class="description"><?php esc_html_e( 'Send us a short application. Nothing is charged now. If you are approved, we email you a private link to pay.', 'planit-event-tickets' ); ?></p>
					<p>
						<label for="<?php echo esc_attr( $twtk_form_id . '-apply-type' ); ?>"><?php esc_html_e( 'What are you applying for?', 'planit-event-tickets' ); ?></label>
						<select id="<?php echo esc_attr( $twtk_form_id . '-apply-type' ); ?>" name="twtk_app[type]">
							<?php foreach ( $twtk_apply_types as $twtk_type ) : ?>
								<option value="<?php echo esc_attr( (string) (int) $twtk_type['id'] ); ?>" <?php selected( isset( $twtk_posted_app['type'] ) ? (int) $twtk_posted_app['type'] : 0, (int) $twtk_type['id'] ); ?>>
									<?php echo esc_html( $twtk_type['name'] . ' - ' . TWTK_Money::format( TWTK_Ticket_Types::checkout_price( $twtk_type ), (string) $twtk_type['currency'], true ) ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</p>
					<p>
						<label for="<?php echo esc_attr( $twtk_form_id . '-apply-qty' ); ?>"><?php esc_html_e( 'How many?', 'planit-event-tickets' ); ?></label>
						<input type="number" id="<?php echo esc_attr( $twtk_form_id . '-apply-qty' ); ?>" name="twtk_app[qty]" value="<?php echo esc_attr( isset( $twtk_posted_app['qty'] ) ? (string) (int) $twtk_posted_app['qty'] : '1' ); ?>" min="1" max="100" inputmode="numeric" required>
					</p>
					<p>
						<label for="<?php echo esc_attr( $twtk_form_id . '-apply-name' ); ?>"><?php esc_html_e( 'Your name', 'planit-event-tickets' ); ?></label>
						<input type="text" id="<?php echo esc_attr( $twtk_form_id . '-apply-name' ); ?>" name="twtk_buyer[name]" value="<?php echo esc_attr( isset( $twtk_posted_app['name'] ) ? (string) $twtk_posted_app['name'] : '' ); ?>" required autocomplete="name">
					</p>
					<p>
						<label for="<?php echo esc_attr( $twtk_form_id . '-apply-email' ); ?>"><?php esc_html_e( 'Email', 'planit-event-tickets' ); ?></label>
						<input type="email" id="<?php echo esc_attr( $twtk_form_id . '-apply-email' ); ?>" name="twtk_buyer[email]" value="<?php echo esc_attr( isset( $twtk_posted_app['email'] ) ? (string) $twtk_posted_app['email'] : '' ); ?>" required autocomplete="email">
					</p>
					<p>
						<label for="<?php echo esc_attr( $twtk_form_id . '-apply-phone' ); ?>"><?php esc_html_e( 'Phone (optional)', 'planit-event-tickets' ); ?></label>
						<input type="tel" id="<?php echo esc_attr( $twtk_form_id . '-apply-phone' ); ?>" name="twtk_buyer[phone]" value="<?php echo esc_attr( isset( $twtk_posted_app['phone'] ) ? (string) $twtk_posted_app['phone'] : '' ); ?>" autocomplete="tel">
					</p>
					<p>
						<label for="<?php echo esc_attr( $twtk_form_id . '-apply-org' ); ?>"><?php esc_html_e( 'Business or organisation (optional)', 'planit-event-tickets' ); ?></label>
						<input type="text" id="<?php echo esc_attr( $twtk_form_id . '-apply-org' ); ?>" name="twtk_app[organization]" value="<?php echo esc_attr( isset( $twtk_posted_app['organization'] ) ? (string) $twtk_posted_app['organization'] : '' ); ?>" autocomplete="organization">
					</p>
					<p>
						<label for="<?php echo esc_attr( $twtk_form_id . '-apply-msg' ); ?>"><?php esc_html_e( 'Tell us about what you plan to offer', 'planit-event-tickets' ); ?></label>
						<textarea id="<?php echo esc_attr( $twtk_form_id . '-apply-msg' ); ?>" name="twtk_app[message]" rows="4"><?php echo esc_textarea( isset( $twtk_posted_app['message'] ) ? (string) $twtk_posted_app['message'] : '' ); ?></textarea>
					</p>
					<div class="twtk-hp" aria-hidden="true">
						<label for="<?php echo esc_attr( $twtk_form_id . '-apply-website' ); ?>"><?php esc_html_e( 'Leave this field empty', 'planit-event-tickets' ); ?></label>
						<input type="text" id="<?php echo esc_attr( $twtk_form_id . '-apply-website' ); ?>" name="twtk_website" value="" tabindex="-1" autocomplete="off">
					</div>
					<?php if ( is_array( $twtk_captcha ) ) : ?>
						<?php
						if ( class_exists( 'TWEC_Spam_Guard', false ) ) {
							TWEC_Spam_Guard::print_vendor_script_tag_once( $twtk_captcha['provider'], $twtk_captcha['siteKey'] );
						}
						?>
						<?php if ( 'turnstile' === $twtk_captcha['provider'] ) : ?>
							<div class="cf-turnstile" data-sitekey="<?php echo esc_attr( $twtk_captcha['siteKey'] ); ?>"></div>
						<?php else : ?>
							<input type="hidden" name="twec_captcha_token" value="" data-twtk-recaptcha="<?php echo esc_attr( $twtk_captcha['siteKey'] ); ?>">
						<?php endif; ?>
					<?php endif; ?>
					<p><button type="submit" class="twtk-button twtk-button-primary"><?php esc_html_e( 'Send application', 'planit-event-tickets' ); ?></button></p>
				</form>
			</details>
		<?php endif; ?>

		<details class="twtk-resend"<?php echo ! empty( $twtk_state['resend_shown'] ) ? ' open' : ''; ?>>
			<summary><?php esc_html_e( 'Already bought tickets? Email me my tickets again', 'planit-event-tickets' ); ?></summary>
			<form method="post" action="<?php echo esc_url( $twtk_action_url ); ?>" class="twtk-form">
				<input type="hidden" name="twtk_action" value="resend">
				<input type="hidden" name="twtk_event_id" value="<?php echo esc_attr( (string) $twtk_event_id ); ?>">
				<input type="hidden" name="twtk_nonce" value="<?php echo esc_attr( $twtk_nonce ); ?>">
				<p>
					<label for="<?php echo esc_attr( $twtk_form_id . '-resend' ); ?>"><?php esc_html_e( 'Email address you used', 'planit-event-tickets' ); ?></label>
					<input type="email" id="<?php echo esc_attr( $twtk_form_id . '-resend' ); ?>" name="twtk_resend_email" required autocomplete="email">
				</p>
				<p><button type="submit" class="twtk-button"><?php esc_html_e( 'Send link', 'planit-event-tickets' ); ?></button></p>
			</form>
		</details>

	<?php endif; ?>
</div>
