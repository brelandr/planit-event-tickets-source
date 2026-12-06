<?php
/**
 * Plugin settings.
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings storage, defaults and sanitisation.
 */
class TWTK_Settings {

	const OPTION         = 'twtk_settings';
	const OPT_WEBHOOK    = 'twtk_stripe_webhook_secret';
	const OPT_PAYPAL_WH  = 'twtk_paypal_webhook_id';

	// Square credentials (Square has no keys in PlanIt Event Manager, so they live here).
	const OPT_SQ_TOKEN_TEST = 'twtk_square_sandbox_token';
	const OPT_SQ_TOKEN_LIVE = 'twtk_square_live_token';
	const OPT_SQ_LOC_TEST   = 'twtk_square_sandbox_location';
	const OPT_SQ_LOC_LIVE   = 'twtk_square_live_location';
	const OPT_SQ_WH_KEY     = 'twtk_square_webhook_key';
	const OPT_SQ_WH_URL     = 'twtk_square_webhook_url';
	const HOLD_MIN       = 30;
	const HOLD_MAX       = 120;
	const MASK_PLACEHOLD = '••••••••';

	/**
	 * Event meta: organiser emails for this event (comma separated). Set by recipes.
	 */
	const EVENT_NOTIFY_META = '_twtk_notify_emails';

	/**
	 * Event meta: plain-text intro for this event's ticket email. Set by recipes.
	 */
	const EVENT_INTRO_META = '_twtk_email_intro';

	/**
	 * Cached merged settings.
	 *
	 * @var array<string,mixed>|null
	 */
	private static $cache = null;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'update_option_' . self::OPTION, array( __CLASS__, 'flush_cache' ) );
		add_action( 'add_option_' . self::OPTION, array( __CLASS__, 'flush_cache' ) );
	}

	/**
	 * Clear the settings cache.
	 *
	 * @return void
	 */
	public static function flush_cache() {
		self::$cache = null;
	}

	/**
	 * Default values.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults() {
		$defaults = array(
			'gateway'               => 'stripe',
			'hold_minutes'          => 30,
			'order_page_id'         => 0,
			'auto_placement'        => 'yes',
			'show_remaining'        => 'yes',
			'sold_out_text'         => '',
			'addons_require_ticket' => 'yes',
			'max_tickets_per_order' => 20,
			'email_from_name'       => '',
			'email_from_address'    => '',
			'email_subject'         => '',
			'email_intro'           => '',
			'email_footer'          => '',
			'pdf_tickets'           => 'yes',
			'pdf_attach'            => 'no',
			'email_logo_id'         => 0,
			'notify_emails'         => '',
			'ip_mode'               => 'hash',
			'refund_email'          => 'yes',
			'refund_policy'         => '',
			'reminder_days'         => 2,
			'retention_days'        => 0,
			'delete_on_uninstall'   => 'no',
			'fee_percent'           => '',
			'fee_fixed'             => '',
			'fee_label'             => '',
			'tax_mode'              => 'off',
			'tax_percent'           => '',
			'tax_label'             => '',
			'tax_on_fee'            => 'yes',
			'application_hold_hours' => 72,
		);
		/**
		 * Filter the default settings.
		 *
		 * @param array<string,mixed> $defaults Defaults.
		 */
		return (array) apply_filters( 'twtk_settings_defaults', $defaults );
	}

	/**
	 * All settings merged over defaults.
	 *
	 * @return array<string,mixed>
	 */
	public static function all() {
		if ( null === self::$cache ) {
			$stored      = get_option( self::OPTION, array() );
			self::$cache = array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
		}
		return self::$cache;
	}

	/**
	 * One setting.
	 *
	 * @param string $key     Key.
	 * @param mixed  $default Fallback when the key is unknown.
	 * @return mixed
	 */
	public static function get( $key, $default = '' ) {
		$all = self::all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	/**
	 * Hold duration in minutes, clamped to the Stripe-safe range.
	 *
	 * @return int
	 */
	public static function hold_minutes() {
		return self::clamp_hold( (int) self::get( 'hold_minutes', 30 ) );
	}

	/**
	 * Clamp a hold value (Stripe sessions must live at least 30 minutes).
	 *
	 * @param int $minutes Minutes.
	 * @return int
	 */
	public static function clamp_hold( $minutes ) {
		return max( self::HOLD_MIN, min( self::HOLD_MAX, (int) $minutes ) );
	}

	/**
	 * Stripe webhook signing secret (constant overrides the option).
	 *
	 * @return string
	 */
	public static function webhook_secret() {
		if ( defined( 'TWTK_STRIPE_WEBHOOK_SECRET' ) && '' !== (string) constant( 'TWTK_STRIPE_WEBHOOK_SECRET' ) ) {
			return trim( (string) constant( 'TWTK_STRIPE_WEBHOOK_SECRET' ) );
		}
		return trim( (string) get_option( self::OPT_WEBHOOK, '' ) );
	}

	/**
	 * Gateway used for paid orders: stripe (default), paypal or square.
	 *
	 * @return string
	 */
	public static function active_gateway() {
		$gateway = self::get( 'gateway', 'stripe' );
		return in_array( $gateway, array( 'paypal', 'square' ), true ) ? $gateway : 'stripe';
	}

	/**
	 * Value of a Square setting: a wp-config.php constant (when defined) wins over the saved option.
	 *
	 * @param string $constant Constant name.
	 * @param string $option   Option name.
	 * @return string
	 */
	private static function square_value( $constant, $option ) {
		if ( defined( $constant ) && '' !== (string) constant( $constant ) ) {
			return trim( (string) constant( $constant ) );
		}
		return trim( (string) get_option( $option, '' ) );
	}

	/**
	 * Square access token for a mode (never logged, never output).
	 *
	 * @param string $mode test | live.
	 * @return string
	 */
	public static function square_token( $mode ) {
		return 'live' === $mode
			? self::square_value( 'TWTK_SQUARE_LIVE_TOKEN', self::OPT_SQ_TOKEN_LIVE )
			: self::square_value( 'TWTK_SQUARE_SANDBOX_TOKEN', self::OPT_SQ_TOKEN_TEST );
	}

	/**
	 * Square location ID for a mode.
	 *
	 * @param string $mode test | live.
	 * @return string
	 */
	public static function square_location( $mode ) {
		return 'live' === $mode
			? self::square_value( 'TWTK_SQUARE_LIVE_LOCATION', self::OPT_SQ_LOC_LIVE )
			: self::square_value( 'TWTK_SQUARE_SANDBOX_LOCATION', self::OPT_SQ_LOC_TEST );
	}

	/**
	 * Square webhook signature key.
	 *
	 * @return string
	 */
	public static function square_webhook_key() {
		return self::square_value( 'TWTK_SQUARE_WEBHOOK_KEY', self::OPT_SQ_WH_KEY );
	}

	/**
	 * Notification URL registered in Square, when it differs from this site's REST route (optional).
	 *
	 * @return string
	 */
	public static function square_webhook_url() {
		return self::square_value( 'TWTK_SQUARE_WEBHOOK_URL', self::OPT_SQ_WH_URL );
	}

	/**
	 * PayPal webhook ID for this plugin's own endpoint (constant overrides the option).
	 * It is an identifier, not a secret, but it is only valid for the URL it was created for, so
	 * PlanIt Event Manager's PayPal webhook ID cannot be reused.
	 *
	 * @return string
	 */
	public static function paypal_webhook_id() {
		if ( defined( 'TWTK_PAYPAL_WEBHOOK_ID' ) && '' !== (string) constant( 'TWTK_PAYPAL_WEBHOOK_ID' ) ) {
			return trim( (string) constant( 'TWTK_PAYPAL_WEBHOOK_ID' ) );
		}
		return trim( (string) get_option( self::OPT_PAYPAL_WH, '' ) );
	}

	/**
	 * Register settings with sanitisers.
	 *
	 * @return void
	 */
	public static function register() {
		register_setting(
			'twtk_settings_group',
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => array(),
			)
		);
		register_setting(
			'twtk_settings_group',
			self::OPT_WEBHOOK,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( __CLASS__, 'sanitize_webhook_secret' ),
				'default'           => '',
			)
		);
		register_setting(
			'twtk_settings_group',
			self::OPT_PAYPAL_WH,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( __CLASS__, 'sanitize_paypal_webhook_id' ),
				'default'           => '',
			)
		);
		foreach ( array( self::OPT_SQ_TOKEN_TEST, self::OPT_SQ_TOKEN_LIVE, self::OPT_SQ_WH_KEY ) as $option ) {
			register_setting(
				'twtk_settings_group',
				$option,
				array(
					'type'              => 'string',
					'sanitize_callback' => static function ( $value ) use ( $option ) {
						return TWTK_Settings::sanitize_square_secret( $value, $option );
					},
					'default'           => '',
					'show_in_rest'      => false,
				)
			);
		}
		foreach ( array( self::OPT_SQ_LOC_TEST, self::OPT_SQ_LOC_LIVE ) as $option ) {
			register_setting(
				'twtk_settings_group',
				$option,
				array(
					'type'              => 'string',
					'sanitize_callback' => static function ( $value ) use ( $option ) {
						return TWTK_Settings::sanitize_square_location( $value, $option );
					},
					'default'           => '',
				)
			);
		}
		register_setting(
			'twtk_settings_group',
			self::OPT_SQ_WH_URL,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( __CLASS__, 'sanitize_square_webhook_url' ),
				'default'           => '',
			)
		);
	}

	/**
	 * Sanitise the settings array.
	 *
	 * @param mixed $input Raw input.
	 * @return array<string,mixed>
	 */
	public static function sanitize( $input ) {
		$input    = is_array( $input ) ? $input : array();
		$existing = (array) get_option( self::OPTION, array() );
		$base     = array_merge( self::defaults(), $existing );
		$out      = $base;

		$yes_no = array( 'auto_placement', 'show_remaining', 'addons_require_ticket', 'delete_on_uninstall', 'refund_email', 'tax_on_fee', 'pdf_tickets', 'pdf_attach' );
		foreach ( $yes_no as $key ) {
			// Checkbox style: a posted hidden "no" plus optional "yes".
			if ( array_key_exists( $key, $input ) ) {
				$out[ $key ] = 'yes' === $input[ $key ] ? 'yes' : 'no';
			}
		}

		if ( isset( $input['hold_minutes'] ) ) {
			$out['hold_minutes'] = self::clamp_hold( (int) $input['hold_minutes'] );
		}
		if ( isset( $input['max_tickets_per_order'] ) ) {
			$out['max_tickets_per_order'] = max( 1, min( 100, (int) $input['max_tickets_per_order'] ) );
		}
		if ( isset( $input['reminder_days'] ) ) {
			$out['reminder_days'] = max( 0, min( 30, (int) $input['reminder_days'] ) );
		}
		if ( isset( $input['retention_days'] ) ) {
			$out['retention_days'] = max( 0, min( 3650, (int) $input['retention_days'] ) );
		}
		if ( isset( $input['refund_policy'] ) ) {
			$out['refund_policy'] = sanitize_textarea_field( wp_unslash( (string) $input['refund_policy'] ) );
		}
		if ( isset( $input['application_hold_hours'] ) ) {
			$out['application_hold_hours'] = max( 1, min( 720, (int) $input['application_hold_hours'] ) );
		}
		foreach ( array( 'fee_percent', 'tax_percent' ) as $key ) {
			if ( isset( $input[ $key ] ) ) {
				$bps = TWTK_Adjustments::percent_to_bps( wp_unslash( (string) $input[ $key ] ) );
				if ( null === $bps ) {
					add_settings_error( self::OPTION, 'twtk_bad_' . $key, __( 'A percentage must be a number from 0 to 50 with at most two decimals. The previous value was kept.', 'planit-event-tickets' ) );
				} else {
					$out[ $key ] = TWTK_Adjustments::bps_to_percent( $bps );
				}
			}
		}
		if ( isset( $input['fee_fixed'] ) ) {
			$raw   = trim( wp_unslash( (string) $input['fee_fixed'] ) );
			$minor = TWTK_Money::to_minor( $raw, TWTK_Gateway_Stripe::currency() );
			if ( null === $minor ) {
				add_settings_error( self::OPTION, 'twtk_bad_fee_fixed', __( 'The fixed fee must be a plain amount such as 0.30. The previous value was kept.', 'planit-event-tickets' ) );
			} else {
				$out['fee_fixed'] = 0 === $minor ? '' : TWTK_Money::to_decimal( $minor, TWTK_Gateway_Stripe::currency() );
			}
		}
		if ( isset( $input['tax_mode'] ) ) {
			$out['tax_mode'] = in_array( $input['tax_mode'], array( 'off', 'exclusive', 'inclusive' ), true ) ? $input['tax_mode'] : 'off';
		}
		foreach ( array( 'fee_label', 'tax_label' ) as $key ) {
			if ( isset( $input[ $key ] ) ) {
				$label       = sanitize_text_field( wp_unslash( (string) $input[ $key ] ) );
				$out[ $key ] = function_exists( 'mb_substr' ) ? mb_substr( $label, 0, 60 ) : substr( $label, 0, 60 );
			}
		}
		if ( isset( $input['order_page_id'] ) ) {
			$out['order_page_id'] = absint( $input['order_page_id'] );
		}
		if ( isset( $input['email_logo_id'] ) ) {
			$out['email_logo_id'] = absint( $input['email_logo_id'] );
		}
		if ( isset( $input['gateway'] ) ) {
			$out['gateway'] = in_array( $input['gateway'], array( 'stripe', 'paypal', 'square' ), true ) ? $input['gateway'] : 'stripe';
		}
		if ( isset( $input['ip_mode'] ) ) {
			$out['ip_mode'] = in_array( $input['ip_mode'], array( 'hash', 'raw' ), true ) ? $input['ip_mode'] : 'hash';
		}
		foreach ( array( 'sold_out_text', 'email_from_name', 'email_subject' ) as $key ) {
			if ( isset( $input[ $key ] ) ) {
				$out[ $key ] = sanitize_text_field( wp_unslash( (string) $input[ $key ] ) );
			}
		}
		if ( isset( $input['email_from_address'] ) ) {
			$addr                      = sanitize_email( wp_unslash( (string) $input['email_from_address'] ) );
			$out['email_from_address'] = is_email( $addr ) ? $addr : '';
		}
		foreach ( array( 'email_intro', 'email_footer' ) as $key ) {
			if ( isset( $input[ $key ] ) ) {
				$out[ $key ] = wp_kses_post( wp_unslash( (string) $input[ $key ] ) );
			}
		}
		if ( isset( $input['notify_emails'] ) ) {
			$out['notify_emails'] = self::sanitize_email_list( (string) wp_unslash( $input['notify_emails'] ) );
		}

		self::$cache = null;
		return $out;
	}

	/**
	 * Clean a comma/space separated list of emails.
	 *
	 * @param string $raw Raw text.
	 * @return string Comma separated valid emails.
	 */
	public static function sanitize_email_list( $raw ) {
		$parts = preg_split( '/[\s,;]+/', (string) $raw );
		$good  = array();
		foreach ( (array) $parts as $part ) {
			$email = sanitize_email( $part );
			if ( '' !== $email && is_email( $email ) ) {
				$good[] = $email;
			}
		}
		return implode( ',', array_values( array_unique( $good ) ) );
	}

	/**
	 * Recipient list for admin notifications. An event can set its own list (recipes do); it replaces the global one.
	 *
	 * @param int $event_id Optional event ID.
	 * @return string[]
	 */
	public static function notify_recipients( $event_id = 0 ) {
		$list = (string) self::get( 'notify_emails', '' );
		if ( (int) $event_id > 0 ) {
			$event_list = trim( (string) get_post_meta( (int) $event_id, self::EVENT_NOTIFY_META, true ) );
			if ( '' !== $event_list ) {
				$list = $event_list;
			}
		}
		$out = '' === $list ? array() : explode( ',', $list );
		if ( empty( $out ) ) {
			$out = array( (string) get_option( 'admin_email' ) );
		}
		return array_values( array_filter( $out ) );
	}

	/**
	 * Sanitise the webhook secret. Blank or the mask keeps the stored value.
	 *
	 * @param mixed $value Posted value.
	 * @return string
	 */
	public static function sanitize_webhook_secret( $value ) {
		$value = trim( (string) wp_unslash( $value ) );
		if ( '' === $value || self::MASK_PLACEHOLD === $value ) {
			return (string) get_option( self::OPT_WEBHOOK, '' );
		}
		if ( 0 !== strpos( $value, 'whsec_' ) || ! preg_match( '/^whsec_[A-Za-z0-9]+$/', $value ) ) {
			add_settings_error(
				self::OPT_WEBHOOK,
				'twtk_bad_webhook_secret',
				__( 'The Stripe webhook signing secret must start with whsec_ and contain only letters and numbers. The previous value was kept.', 'planit-event-tickets' )
			);
			return (string) get_option( self::OPT_WEBHOOK, '' );
		}
		return $value;
	}

	/**
	 * Sanitise the PayPal webhook ID. Blank clears it; anything that is not letters, numbers, dashes or underscores keeps the old value.
	 *
	 * @param mixed $value Posted value.
	 * @return string
	 */
	public static function sanitize_paypal_webhook_id( $value ) {
		$value = trim( (string) wp_unslash( $value ) );
		if ( '' === $value ) {
			return '';
		}
		if ( ! preg_match( '/^[A-Za-z0-9_-]{8,64}$/', $value ) ) {
			add_settings_error(
				self::OPT_PAYPAL_WH,
				'twtk_bad_paypal_webhook_id',
				__( 'The PayPal webhook ID should be letters and numbers only (it is shown next to the webhook in the PayPal developer dashboard). The previous value was kept.', 'planit-event-tickets' )
			);
			return (string) get_option( self::OPT_PAYPAL_WH, '' );
		}
		return $value;
	}

	/**
	 * Sanitise a Square secret (access token or webhook signature key). Blank or the mask keeps the stored value.
	 * Not sanitize_text_field(): that can alter a secret.
	 *
	 * @param mixed  $value  Posted value.
	 * @param string $option Option name.
	 * @return string
	 */
	public static function sanitize_square_secret( $value, $option ) {
		$value = trim( (string) wp_unslash( $value ) );
		if ( '' === $value || self::MASK_PLACEHOLD === $value ) {
			return (string) get_option( $option, '' );
		}
		if ( ! preg_match( '/^[A-Za-z0-9_-]{10,255}$/', $value ) ) {
			add_settings_error(
				$option,
				'twtk_bad_square_secret',
				__( 'A Square access token or signature key should be letters, numbers, dashes and underscores only. The previous value was kept.', 'planit-event-tickets' )
			);
			return (string) get_option( $option, '' );
		}
		return $value;
	}

	/**
	 * Sanitise a Square location ID. Blank clears it.
	 *
	 * @param mixed  $value  Posted value.
	 * @param string $option Option name.
	 * @return string
	 */
	public static function sanitize_square_location( $value, $option ) {
		$value = trim( (string) wp_unslash( $value ) );
		if ( '' === $value ) {
			return '';
		}
		if ( ! preg_match( '/^[A-Za-z0-9_-]{5,64}$/', $value ) ) {
			add_settings_error(
				$option,
				'twtk_bad_square_location',
				__( 'A Square location ID should be letters and numbers only (find it in the Square Developer Dashboard under Locations). The previous value was kept.', 'planit-event-tickets' )
			);
			return (string) get_option( $option, '' );
		}
		return $value;
	}

	/**
	 * Sanitise the optional Square notification URL. Blank clears it.
	 *
	 * @param mixed $value Posted value.
	 * @return string
	 */
	public static function sanitize_square_webhook_url( $value ) {
		$value = trim( (string) wp_unslash( $value ) );
		return '' === $value ? '' : esc_url_raw( $value, array( 'https', 'http' ) );
	}
}
