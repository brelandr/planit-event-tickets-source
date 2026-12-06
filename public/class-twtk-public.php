<?php
/**
 * Front end: shortcodes, form handling, caching headers, assets.
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The buyer-facing flow:
 *   1. choose tickets  -> POST twtk_action=details  (validate availability, show attendee form)
 *   2. attendee/buyer  -> POST twtk_action=checkout (hold capacity, create order, go to Stripe)
 *   3. order page      -> GET  ?twtk_order=KEY      (processing / tickets)
 * It works with JavaScript off; JavaScript only polls for the paid status and enables Print.
 */
class TWTK_Public {

	const NONCE_ACTION = 'twtk_checkout_form';

	/**
	 * Per-request UI state: step, errors, posted values, flash messages.
	 *
	 * @var array<string,mixed>
	 */
	private static $state = array();

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_shortcode( 'planit_tickets', array( __CLASS__, 'shortcode_tickets' ) );
		add_shortcode( 'planit_tickets_order', array( __CLASS__, 'shortcode_order' ) );
		add_action( 'template_redirect', array( __CLASS__, 'handle_request' ), 1 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'maybe_enqueue_assets' ) );
		add_filter( 'the_content', array( __CLASS__, 'auto_placement' ), 20 );
	}

	/**
	 * Order key from the query string (validated), or empty.
	 *
	 * @return string
	 */
	public static function requested_order_key() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only lookup of an unguessable key; no state change.
		$key = isset( $_GET['twtk_order'] ) ? sanitize_text_field( wp_unslash( $_GET['twtk_order'] ) ) : '';
		return TWTK_Orders::is_valid_key( $key ) ? $key : '';
	}

	/**
	 * Does the current singular view show tickets (shortcode or automatic placement)?
	 *
	 * @return bool
	 */
	public static function page_has_tickets() {
		if ( ! is_singular() ) {
			return false;
		}
		$post = get_queried_object();
		if ( ! $post instanceof WP_Post ) {
			return false;
		}
		if ( has_shortcode( (string) $post->post_content, 'planit_tickets' ) || has_shortcode( (string) $post->post_content, 'planit_tickets_order' ) || TWTK_Blocks::content_has_block( (string) $post->post_content ) ) {
			return true;
		}
		return 'twec_event' === $post->post_type
			&& 'yes' === TWTK_Settings::get( 'auto_placement', 'yes' )
			&& TWTK_Ticket_Types::event_has_types( (int) $post->ID );
	}

	/**
	 * Keep checkout and ticket pages out of page caches (R-114).
	 *
	 * @return void
	 */
	private static function send_nocache() {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Signal constant read by page-cache plugins; the name is fixed by them.
		}
		if ( ! headers_sent() ) {
			nocache_headers();
		}
	}

	/**
	 * Early request handler: caching headers, form posts, cancel link.
	 *
	 * @return void
	 */
	public static function handle_request() {
		if ( is_admin() || ! is_singular() ) {
			return;
		}
		$order_key = self::requested_order_key();
		$method    = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'GET';
		$is_post   = 'POST' === $method && isset( $_POST['twtk_action'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce is verified inside handle_post() before any data is used.

		if ( '' !== $order_key || $is_post || self::page_has_tickets() ) {
			self::send_nocache();
		}

		if ( $is_post ) {
			self::handle_post();
			return;
		}

		self::load_application_link();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The unguessable order key is the capability for this download; nothing is changed.
		if ( '' !== $order_key && isset( $_GET['twtk_pdf'] ) ) {
			TWTK_Ticket_Pdf::maybe_send( TWTK_Orders::get_by_key( $order_key ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The unguessable order key is the capability for this link; PayPal sends buyers here with their order ID as "token".
		$paypal_token = isset( $_GET['twtk_return'], $_GET['token'] ) ? preg_replace( '/[^A-Za-z0-9_-]/', '', sanitize_text_field( wp_unslash( $_GET['token'] ) ) ) : '';
		if ( '' !== $order_key && '' !== $paypal_token ) {
			$order = TWTK_Orders::get_by_key( $order_key );
			if ( $order && 'paypal' === $order['gateway'] && 'pending' === $order['status'] ) {
				// Ask PayPal to capture. What settles the order is PayPal's own answer, not this URL.
				TWTK_Gateway_PayPal::handle_return( $order, $paypal_token );
			}
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The unguessable order key is the capability for this link; Square sends buyers here after paying.
		if ( '' !== $order_key && isset( $_GET['twtk_return'] ) && '' === $paypal_token ) {
			$order = TWTK_Orders::get_by_key( $order_key );
			if ( $order && 'square' === $order['gateway'] && 'pending' === $order['status'] ) {
				// Ask Square what was paid. What settles the order is Square's own answer, not this URL.
				TWTK_Gateway_Square::handle_return( $order );
			}
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The unguessable order key is the capability for this link; Stripe sends buyers here.
		if ( '' !== $order_key && isset( $_GET['twtk_cancelled'] ) ) {
			$order = TWTK_Orders::get_by_key( $order_key );
			if ( $order && 'pending' === $order['status'] ) {
				$released                     = TWTK_Checkout::cancel_pending( $order );
				self::$state['cancel_notice'] = $released ? 'released' : 'processing';
			} elseif ( $order && 'cancelled' === $order['status'] ) {
				self::$state['cancel_notice'] = 'released';
			}
		}
	}

	/**
	 * The private pay link emailed after an application was approved (?twtk_application=KEY).
	 *
	 * The key is an unguessable capability, like the order key. Nothing is bought here: the buyer still goes
	 * through the normal details and payment steps, and the server re-checks the application on every step.
	 *
	 * @return void
	 */
	private static function load_application_link() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The unguessable application key is the capability for this link.
		if ( ! isset( $_GET['twtk_application'] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- See above.
		$key = preg_replace( '/[^a-f0-9]/', '', strtolower( sanitize_text_field( wp_unslash( $_GET['twtk_application'] ) ) ) );
		$app = TWTK_Applications::get_by_key( (string) $key );
		if ( ! $app || (int) get_queried_object_id() !== (int) $app['event_id'] ) {
			self::$state['application_notice'] = __( 'That application link is not valid.', 'planit-event-tickets' );
			return;
		}
		if ( 'paid' === $app['status'] || 'ordered' === $app['status'] ) {
			self::$state['application_notice'] = __( 'This application has already been used to pay. Check your email for your tickets.', 'planit-event-tickets' );
			return;
		}
		if ( 'pending' === $app['status'] ) {
			self::$state['application_notice'] = __( 'Your application has not been reviewed yet. We will email you when it has.', 'planit-event-tickets' );
			return;
		}
		if ( ! TWTK_Applications::covers( $app, (int) $app['event_id'], (int) $app['ticket_type_id'], (int) $app['qty'] ) ) {
			self::$state['application_notice'] = __( 'This application is no longer open. Please contact the organiser.', 'planit-event-tickets' );
			return;
		}
		$items   = array( (int) $app['ticket_type_id'] => (int) $app['qty'] );
		$preview = TWTK_Checkout::validate(
			array(
				'event_id'    => (int) $app['event_id'],
				'items'       => $items,
				'preview'     => true,
				'application' => $app,
			)
		);
		if ( is_wp_error( $preview ) ) {
			self::$state['errors'] = $preview;
			return;
		}
		self::$state['event_id']        = (int) $app['event_id'];
		self::$state['items']           = $items;
		self::$state['preview']         = $preview;
		self::$state['step']            = 'details';
		self::$state['application_key'] = (string) $app['app_key'];
		self::$state['buyer']           = array(
			'name'  => (string) $app['buyer_name'],
			'email' => (string) $app['buyer_email'],
			'phone' => (string) $app['buyer_phone'],
		);
	}

	/**
	 * Handle an application form post.
	 *
	 * @param int $event_id Event ID.
	 * @return void
	 */
	private static function handle_apply( $event_id ) {
		self::$state['step'] = 'select';
		$app                 = self::posted_array( 'twtk_app', 'sanitize_textarea_field' );
		$buyer_raw           = self::posted_array( 'twtk_buyer' );
		$guard               = array();
		foreach ( array( 'twtk_website', 'twtk_form_token', 'twec_captcha_token', 'cf-turnstile-response', 'g-recaptcha-response' ) as $key ) {
			if ( isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in handle_post().
				$guard[ $key ] = sanitize_text_field( wp_unslash( (string) $_POST[ $key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in handle_post().
			}
		}
		$clean_buyer = TWTK_Checkout::clean_buyer( $buyer_raw );
		$result      = TWTK_Applications::submit(
			array(
				'event_id'       => $event_id,
				'ticket_type_id' => isset( $app['type'] ) ? absint( $app['type'] ) : 0,
				'qty'            => isset( $app['qty'] ) ? (int) $app['qty'] : 1,
				'buyer'          => $buyer_raw,
				'organization'   => isset( $app['organization'] ) ? (string) $app['organization'] : '',
				'message'        => isset( $app['message'] ) ? (string) $app['message'] : '',
				'guard'          => $guard,
			)
		);
		if ( is_wp_error( $result ) ) {
			self::$state['errors']             = $result;
			self::$state['posted_application'] = array(
				'type'         => isset( $app['type'] ) ? absint( $app['type'] ) : 0,
				'qty'          => isset( $app['qty'] ) ? (int) $app['qty'] : 1,
				'name'         => $clean_buyer['name'],
				'email'        => $clean_buyer['email'],
				'phone'        => $clean_buyer['phone'],
				'organization' => isset( $app['organization'] ) ? (string) $app['organization'] : '',
				'message'      => isset( $app['message'] ) ? (string) $app['message'] : '',
			);
			return;
		}
		self::$state['application_received'] = true;
	}

	/**
	 * Handle a POSTed form step. The nonce is the very first thing checked.
	 *
	 * @return void
	 */
	private static function handle_post() {
		if ( ! isset( $_POST['twtk_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['twtk_nonce'] ) ), self::NONCE_ACTION ) ) {
			self::$state['errors'] = new WP_Error( 'twtk_nonce', __( 'Your session expired. Please reload the page and try again.', 'planit-event-tickets' ) );
			self::$state['step']   = 'select';
			return;
		}

		$action   = isset( $_POST['twtk_action'] ) ? sanitize_key( wp_unslash( $_POST['twtk_action'] ) ) : '';
		$event_id = isset( $_POST['twtk_event_id'] ) ? absint( wp_unslash( $_POST['twtk_event_id'] ) ) : 0;
		$items    = TWTK_Checkout::clean_items( self::posted_array( 'twtk_items' ) );

		self::$state['event_id'] = $event_id;
		self::$state['items']    = $items;

		if ( 'resend' === $action ) {
			self::handle_resend( $event_id );
			return;
		}
		if ( 'apply' === $action ) {
			self::handle_apply( $event_id );
			return;
		}

		// An approved application is read from the database by its private key; nothing in the request is trusted.
		$application = null;
		$app_key     = isset( $_POST['twtk_application'] ) ? preg_replace( '/[^a-f0-9]/', '', strtolower( sanitize_text_field( wp_unslash( $_POST['twtk_application'] ) ) ) ) : '';
		if ( '' !== $app_key ) {
			$application                    = TWTK_Applications::get_by_key( (string) $app_key );
			self::$state['application_key'] = (string) $app_key;
		}
		$promo_code                = isset( $_POST['twtk_promo'] ) ? TWTK_Promo::normalize( sanitize_text_field( wp_unslash( $_POST['twtk_promo'] ) ) ) : '';
		self::$state['promo_code'] = $promo_code;

		$preview = TWTK_Checkout::validate(
			array(
				'event_id'    => $event_id,
				'items'       => $items,
				'preview'     => true,
				'promo_code'  => $promo_code,
				'application' => $application,
			)
		);
		if ( is_wp_error( $preview ) ) {
			self::$state['errors'] = $preview;
			self::$state['step']   = 'select';
			return;
		}

		if ( 'details' === $action ) {
			self::$state['step']    = 'details';
			self::$state['preview'] = $preview;
			return;
		}

		if ( 'checkout' === $action && isset( $_POST['twtk_apply_promo'] ) ) {
			// "Apply" next to the promo code: show the new totals and keep everything typed so far.
			self::$state['step']                = 'details';
			self::$state['preview']             = $preview;
			self::$state['buyer']               = TWTK_Checkout::clean_buyer( self::posted_array( 'twtk_buyer' ) );
			self::$state['posted_attendees']    = self::posted_array( 'twtk_attendees', 'sanitize_textarea_field' );
			self::$state['posted_answers']      = self::posted_array( 'twtk_answers', 'sanitize_textarea_field' );
			self::$state['posted_waivers']      = self::posted_array( 'twtk_waiver' );
			self::$state['posted_waiver_names'] = self::posted_array( 'twtk_waiver_name' );
			return;
		}

		if ( 'checkout' === $action ) {
			$buyer_raw = self::posted_array( 'twtk_buyer' );
			$guard     = array();
			foreach ( array( 'twtk_website', 'twtk_form_token', 'twec_captcha_token', 'cf-turnstile-response', 'g-recaptcha-response' ) as $key ) {
				if ( isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ) {
					$guard[ $key ] = sanitize_text_field( wp_unslash( (string) $_POST[ $key ] ) );
				}
			}
			$result = TWTK_Checkout::process(
				array(
					'event_id'      => $event_id,
					'items'         => $items,
					'buyer'         => $buyer_raw,
					'attendees'     => self::posted_array( 'twtk_attendees', 'sanitize_textarea_field' ),
					'same_as_buyer' => isset( $_POST['twtk_same_as_buyer'] ),
					'guard'         => $guard,
					'answers'       => self::posted_array( 'twtk_answers', 'sanitize_textarea_field' ),
					'waivers'       => self::posted_array( 'twtk_waiver' ),
					'waiver_names'  => self::posted_array( 'twtk_waiver_name' ),
					'promo_code'    => $promo_code,
					'application'   => $application,
				)
			);
			if ( is_wp_error( $result ) ) {
				self::$state['errors']              = $result;
				self::$state['step']                = 'details';
				self::$state['preview']             = $preview;
				self::$state['buyer']               = TWTK_Checkout::clean_buyer( $buyer_raw );
				self::$state['posted_attendees']    = self::posted_array( 'twtk_attendees', 'sanitize_textarea_field' );
				self::$state['posted_answers']      = self::posted_array( 'twtk_answers', 'sanitize_textarea_field' );
				self::$state['posted_waivers']      = self::posted_array( 'twtk_waiver' );
				self::$state['posted_waiver_names'] = self::posted_array( 'twtk_waiver_name' );
				return;
			}
			wp_safe_redirect( esc_url_raw( $result['redirect'] ) );
			exit;
		}
	}

	/**
	 * "Email me my tickets again". The response never reveals whether the address has orders.
	 *
	 * @param int $event_id Event ID.
	 * @return void
	 */
	private static function handle_resend( $event_id ) {
		self::$state['step']         = 'select';
		self::$state['resend_shown'] = true;
		$email                       = isset( $_POST['twtk_resend_email'] ) ? sanitize_email( wp_unslash( $_POST['twtk_resend_email'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in handle_post().
		if ( '' !== $email && is_email( $email ) ) {
			$ip_ok    = TWTK_Guard::throttle( 'resend_ip_' . TWTK_Guard::ip_hash(), 5, HOUR_IN_SECONDS );
			$email_ok = TWTK_Guard::throttle( 'resend_em_' . strtolower( $email ), 3, HOUR_IN_SECONDS );
			if ( $ip_ok && $email_ok ) {
				TWTK_Email::send_resend_links( $email, (int) $event_id );
			}
		}
		self::$state['resent'] = true;
	}

	/**
	 * Sanitised nested array from POST (caller has verified the nonce).
	 *
	 * @param string $key      POST key.
	 * @param string $callback Sanitiser applied to every leaf (use sanitize_textarea_field to keep line breaks).
	 * @return array<mixed>
	 */
	private static function posted_array( $key, $callback = 'sanitize_text_field' ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in handle_post() before this is called.
		if ( ! isset( $_POST[ $key ] ) || ! is_array( $_POST[ $key ] ) ) {
			return array();
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Verified above; sanitised recursively here.
		return map_deep( wp_unslash( $_POST[ $key ] ), $callback );
	}

	/**
	 * Register and enqueue front-end assets only where tickets render (R-110).
	 *
	 * @return void
	 */
	public static function maybe_enqueue_assets() {
		if ( ! self::page_has_tickets() && '' === self::requested_order_key() ) {
			return;
		}
		self::enqueue_assets();
	}

	/**
	 * Enqueue CSS/JS (safe to call more than once).
	 *
	 * @return void
	 */
	public static function enqueue_assets() {
		wp_enqueue_style( 'twtk-public', TWTK_PLUGIN_URL . 'assets/css/twtk-public.css', array(), TWTK_VERSION );
		wp_enqueue_script( 'twtk-public', TWTK_PLUGIN_URL . 'assets/js/twtk-public.js', array(), TWTK_VERSION, true );
		wp_localize_script(
			'twtk-public',
			'twtkPublic',
			array(
				'statusUrl' => esc_url_raw( rest_url( TWTK_Rest::NAMESPACE_V1 . '/order-status' ) ),
				'strings'   => array(
					'stillProcessing' => __( 'Your payment is taking longer than usual to confirm. You do not need to stay on this page: we will email your tickets as soon as the payment clears.', 'planit-event-tickets' ),
				),
			)
		);
	}

	/**
	 * Render a template with variables.
	 *
	 * @param string              $name Template file name without .php.
	 * @param array<string,mixed> $vars Variables.
	 * @return string
	 */
	public static function render_template( $name, array $vars ) {
		$file = TWTK_PLUGIN_DIR . 'templates/' . sanitize_file_name( $name ) . '.php';
		if ( ! is_readable( $file ) ) {
			return '';
		}
		ob_start();
		include $file;
		return (string) ob_get_clean();
	}

	/**
	 * Shortcode: [planit_tickets event="123"]
	 *
	 * @param array<string,string>|string $atts Attributes.
	 * @return string
	 */
	public static function shortcode_tickets( $atts ) {
		$atts     = shortcode_atts( array( 'event' => 0 ), (array) $atts, 'planit_tickets' );
		$event_id = absint( $atts['event'] );
		if ( 0 === $event_id ) {
			$event_id = (int) get_the_ID();
		}
		return self::render_for_event( $event_id );
	}

	/**
	 * Shortcode: [planit_tickets_order] shows the order page for ?twtk_order=KEY.
	 *
	 * @return string
	 */
	public static function shortcode_order() {
		self::enqueue_assets();
		$key = self::requested_order_key();
		if ( '' === $key ) {
			return '<div class="twtk twtk-order"><p>' . esc_html__( 'Open the link in your tickets email to see your order.', 'planit-event-tickets' ) . '</p></div>';
		}
		return TWTK_Ticket_Page::render( $key, self::$state );
	}

	/**
	 * Append the ticket widget to single event pages (setting, default on).
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public static function auto_placement( $content ) {
		static $done = false;
		if ( $done || is_admin() || ! is_singular( 'twec_event' ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		if ( 'yes' !== TWTK_Settings::get( 'auto_placement', 'yes' ) ) {
			return $content;
		}
		$event_id = (int) get_the_ID();
		if ( has_shortcode( (string) $content, 'planit_tickets' ) || TWTK_Blocks::content_has_tickets_block( (string) $content ) ) {
			return $content;
		}
		if ( '' === self::requested_order_key() && ! TWTK_Ticket_Types::event_has_types( $event_id ) ) {
			return $content;
		}
		$done = true;
		return $content . self::render_for_event( $event_id );
	}

	/**
	 * Purchase UI, or the order view when ?twtk_order=KEY is present.
	 *
	 * @param int $event_id Event ID.
	 * @return string
	 */
	public static function render_for_event( $event_id ) {
		self::enqueue_assets();

		$key = self::requested_order_key();
		if ( '' !== $key ) {
			return TWTK_Ticket_Page::render( $key, self::$state );
		}
		if ( $event_id <= 0 || 'twec_event' !== get_post_type( $event_id ) ) {
			return '';
		}

		$state = self::$state;
		if ( ! TWTK_License::can_sell() ) {
			return '<div class="twtk"><p class="twtk-notice">' . esc_html__( 'Ticket sales are not available right now.', 'planit-event-tickets' ) . '</p></div>';
		}
		/** This filter is documented in includes/class-twtk-checkout.php */
		if ( ! apply_filters( 'twtk_checkout_allowed', true, $event_id, array() ) ) {
			$message = (string) apply_filters( 'twtk_checkout_denied_message', __( 'Ticket sales are not available for this event.', 'planit-event-tickets' ), $event_id );
			return '<div class="twtk"><p class="twtk-notice">' . esc_html( $message ) . '</p></div>';
		}

		$types = TWTK_Ticket_Types::get_for_event( $event_id, array( 'active' ), true );
		if ( empty( $types ) ) {
			return '';
		}

		$posted_event = isset( $state['event_id'] ) ? (int) $state['event_id'] : 0;
		$step         = ( $posted_event === $event_id && isset( $state['step'] ) ) ? (string) $state['step'] : 'select';
		$vars         = array(
			'event_id' => $event_id,
			'types'    => $types,
			'state'    => ( $posted_event === $event_id ) ? $state : array(),
			'step'     => $step,
			'nonce'    => wp_create_nonce( self::NONCE_ACTION ),
			'token'    => TWTK_Guard::form_token(),
			'captcha'  => self::captcha_config(),
		);
		return self::render_template( 'checkout', $vars );
	}

	/**
	 * Captcha widget config from PlanIt Premium's spam guard, when ready.
	 *
	 * @return array{provider:string,siteKey:string}|null
	 */
	private static function captcha_config() {
		if ( ! class_exists( 'TWEC_Spam_Guard', false ) || ! is_callable( array( 'TWEC_Spam_Guard', 'get_shortcode_spam_config' ) ) ) {
			return null;
		}
		$config = TWEC_Spam_Guard::get_shortcode_spam_config( 'rsvp' );
		return is_array( $config ) && ! empty( $config['provider'] ) && ! empty( $config['siteKey'] ) ? $config : null;
	}
}
