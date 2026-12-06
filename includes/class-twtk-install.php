<?php
/**
 * Schema installer.
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates and upgrades the plugin tables (dbDelta, version gated).
 */
class TWTK_Install {

	const OPT_DB_VERSION = 'twtk_db_version';
	const OPT_QR_KEY     = 'twtk_qr_key';

	/**
	 * Hook the version gate.
	 *
	 * @return void
	 */
	public static function init() {
		self::maybe_upgrade();
	}

	/**
	 * Run dbDelta only when the stored schema version differs.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		if ( get_option( self::OPT_DB_VERSION ) === TWTK_DB_VERSION ) {
			return;
		}
		self::create_tables();
		self::ensure_qr_key();
		update_option( self::OPT_DB_VERSION, TWTK_DB_VERSION, false );
	}

	/**
	 * Activation entry point.
	 *
	 * @return void
	 */
	public static function activate() {
		self::create_tables();
		self::ensure_qr_key();
		update_option( self::OPT_DB_VERSION, TWTK_DB_VERSION, false );
		TWTK_Caps::grant_default_caps();
	}

	/**
	 * Per-site secret used to sign ticket QR payloads. Independent of WP salts so rotating
	 * salts never invalidates tickets already sent.
	 *
	 * @return void
	 */
	private static function ensure_qr_key() {
		add_option( self::OPT_QR_KEY, bin2hex( random_bytes( 32 ) ), '', 'no' );
	}

	/**
	 * Create/upgrade all tables.
	 *
	 * @return void
	 */
	public static function create_tables() {
		global $wpdb;

		$c = $wpdb->get_charset_collate();

		$t_types    = TWTK_DB::table( 'ticket_types' );
		$t_orders   = TWTK_DB::table( 'orders' );
		$t_items    = TWTK_DB::table( 'order_items' );
		$t_tickets  = TWTK_DB::table( 'tickets' );
		$t_checkins = TWTK_DB::table( 'checkins' );
		$t_qsets    = TWTK_DB::table( 'question_sets' );
		$t_waivers  = TWTK_DB::table( 'waivers' );
		$t_accept   = TWTK_DB::table( 'acceptances' );
		$t_webhooks = TWTK_DB::table( 'webhook_events' );
		$t_events   = TWTK_DB::table( 'order_events' );
		$t_refunds  = TWTK_DB::table( 'refunds' );
		$t_evcap    = TWTK_DB::table( 'event_capacity' );
		$t_promos   = TWTK_DB::table( 'promo_codes' );
		$t_apps     = TWTK_DB::table( 'applications' );

		$sql = array();

		$sql[] = "CREATE TABLE {$t_types} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  event_id bigint(20) unsigned NOT NULL,
  kind varchar(10) NOT NULL DEFAULT 'ticket',
  name varchar(190) NOT NULL,
  description text NULL,
  price_minor bigint(20) NOT NULL DEFAULT 0,
  currency char(3) NOT NULL DEFAULT 'usd',
  price_tiers_json longtext NULL,
  capacity int(11) NOT NULL DEFAULT 0,
  reserved int(11) NOT NULL DEFAULT 0,
  sold int(11) NOT NULL DEFAULT 0,
  min_per_order int(11) NOT NULL DEFAULT 1,
  max_per_order int(11) NOT NULL DEFAULT 10,
  admits int(11) NOT NULL DEFAULT 1,
  checkins_allowed int(11) NOT NULL DEFAULT 1,
  sale_start_gmt datetime NULL,
  sale_end_gmt datetime NULL,
  status varchar(10) NOT NULL DEFAULT 'active',
  question_set_id bigint(20) unsigned NOT NULL DEFAULT 0,
  waiver_id bigint(20) unsigned NOT NULL DEFAULT 0,
  application_mode tinyint(1) NOT NULL DEFAULT 0,
  sort_order int(11) NOT NULL DEFAULT 0,
  created_gmt datetime NOT NULL,
  updated_gmt datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY event_id (event_id),
  KEY event_status (event_id,status)
) {$c};";

		$sql[] = "CREATE TABLE {$t_orders} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  order_key char(32) NOT NULL,
  event_id bigint(20) unsigned NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'pending',
  buyer_name varchar(190) NOT NULL DEFAULT '',
  buyer_email varchar(190) NOT NULL DEFAULT '',
  buyer_phone varchar(50) NOT NULL DEFAULT '',
  currency char(3) NOT NULL DEFAULT 'usd',
  subtotal_minor bigint(20) NOT NULL DEFAULT 0,
  discount_minor bigint(20) NOT NULL DEFAULT 0,
  fee_minor bigint(20) NOT NULL DEFAULT 0,
  tax_minor bigint(20) NOT NULL DEFAULT 0,
  tax_included tinyint(1) NOT NULL DEFAULT 0,
  promo_code varchar(40) NOT NULL DEFAULT '',
  promo_id bigint(20) unsigned NOT NULL DEFAULT 0,
  total_minor bigint(20) NOT NULL DEFAULT 0,
  refunded_minor bigint(20) NOT NULL DEFAULT 0,
  gateway varchar(20) NOT NULL DEFAULT '',
  gateway_session_id varchar(255) NOT NULL DEFAULT '',
  gateway_payment_id varchar(255) NOT NULL DEFAULT '',
  hold_expires_gmt datetime NULL,
  paid_at_gmt datetime NULL,
  reminder_sent_gmt datetime NULL,
  answers_json longtext NULL,
  ip_hash varchar(64) NOT NULL DEFAULT '',
  created_gmt datetime NOT NULL,
  updated_gmt datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY order_key (order_key),
  KEY event_id (event_id),
  KEY buyer_email (buyer_email(100)),
  KEY status (status),
  KEY gateway_session_id (gateway_session_id(64)),
  KEY gateway_payment_id (gateway_payment_id(64)),
  KEY status_hold (status,hold_expires_gmt)
) {$c};";

		$sql[] = "CREATE TABLE {$t_items} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  order_id bigint(20) unsigned NOT NULL,
  ticket_type_id bigint(20) unsigned NOT NULL,
  name_snapshot varchar(190) NOT NULL DEFAULT '',
  qty int(11) NOT NULL DEFAULT 1,
  unit_price_minor bigint(20) NOT NULL DEFAULT 0,
  line_total_minor bigint(20) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY order_id (order_id),
  KEY ticket_type_id (ticket_type_id)
) {$c};";

		$sql[] = "CREATE TABLE {$t_tickets} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  order_id bigint(20) unsigned NOT NULL,
  item_id bigint(20) unsigned NOT NULL DEFAULT 0,
  event_id bigint(20) unsigned NOT NULL,
  ticket_type_id bigint(20) unsigned NOT NULL,
  ticket_code varchar(16) NOT NULL,
  secret varchar(32) NOT NULL,
  status varchar(10) NOT NULL DEFAULT 'pending',
  attendee_name varchar(190) NOT NULL DEFAULT '',
  attendee_email varchar(190) NOT NULL DEFAULT '',
  answers_json longtext NULL,
  question_set_version int(11) NOT NULL DEFAULT 0,
  admits int(11) NOT NULL DEFAULT 1,
  checkins_allowed int(11) NOT NULL DEFAULT 1,
  checkins_used int(11) NOT NULL DEFAULT 0,
  created_gmt datetime NOT NULL,
  voided_gmt datetime NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY ticket_code (ticket_code),
  KEY order_id (order_id),
  KEY event_status (event_id,status),
  KEY ticket_type_id (ticket_type_id),
  KEY attendee_email (attendee_email(100))
) {$c};";

		$sql[] = "CREATE TABLE {$t_checkins} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  ticket_id bigint(20) unsigned NOT NULL DEFAULT 0,
  event_id bigint(20) unsigned NOT NULL DEFAULT 0,
  scanned_gmt datetime NOT NULL,
  scanned_by bigint(20) unsigned NOT NULL DEFAULT 0,
  source varchar(10) NOT NULL DEFAULT 'scan',
  result varchar(12) NOT NULL DEFAULT 'ok',
  note varchar(190) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  KEY ticket_id (ticket_id),
  KEY event_id (event_id),
  KEY event_result (event_id,result)
) {$c};";

		$sql[] = "CREATE TABLE {$t_qsets} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(190) NOT NULL,
  version int(11) NOT NULL DEFAULT 1,
  questions_json longtext NULL,
  created_gmt datetime NOT NULL,
  updated_gmt datetime NOT NULL,
  PRIMARY KEY  (id)
) {$c};";

		$sql[] = "CREATE TABLE {$t_waivers} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  family_id bigint(20) unsigned NOT NULL DEFAULT 0,
  title varchar(190) NOT NULL,
  body_html longtext NULL,
  attachment_id bigint(20) unsigned NOT NULL DEFAULT 0,
  checkbox_label varchar(255) NOT NULL DEFAULT '',
  content_hash char(64) NOT NULL DEFAULT '',
  version int(11) NOT NULL DEFAULT 1,
  per_ticket tinyint(1) NOT NULL DEFAULT 0,
  require_name tinyint(1) NOT NULL DEFAULT 0,
  created_gmt datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY family_id (family_id)
) {$c};";

		$sql[] = "CREATE TABLE {$t_accept} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  order_id bigint(20) unsigned NOT NULL,
  ticket_id bigint(20) unsigned NULL,
  waiver_id bigint(20) unsigned NOT NULL,
  content_hash char(64) NOT NULL DEFAULT '',
  version int(11) NOT NULL DEFAULT 1,
  accepted_gmt datetime NOT NULL,
  typed_name varchar(190) NOT NULL DEFAULT '',
  ip_value varchar(64) NOT NULL DEFAULT '',
  user_agent_hash char(64) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  KEY order_id (order_id),
  KEY ticket_id (ticket_id),
  KEY waiver_id (waiver_id)
) {$c};";

		$sql[] = "CREATE TABLE {$t_webhooks} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  gateway varchar(20) NOT NULL,
  gateway_event_id varchar(100) NOT NULL,
  event_type varchar(80) NOT NULL DEFAULT '',
  received_gmt datetime NOT NULL,
  processed_gmt datetime NULL,
  result varchar(60) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  UNIQUE KEY gateway_event (gateway,gateway_event_id)
) {$c};";

		$sql[] = "CREATE TABLE {$t_events} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  order_id bigint(20) unsigned NOT NULL,
  type varchar(30) NOT NULL DEFAULT 'note',
  message text NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created_gmt datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY order_id (order_id)
) {$c};";

		$sql[] = "CREATE TABLE {$t_refunds} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  order_id bigint(20) unsigned NOT NULL,
  gateway varchar(20) NOT NULL DEFAULT '',
  gateway_refund_id varchar(100) NULL,
  amount_minor bigint(20) NOT NULL DEFAULT 0,
  currency char(3) NOT NULL DEFAULT 'usd',
  reason varchar(190) NOT NULL DEFAULT '',
  source varchar(12) NOT NULL DEFAULT 'admin',
  status varchar(12) NOT NULL DEFAULT 'pending',
  ticket_ids varchar(500) NOT NULL DEFAULT '',
  mapped tinyint(1) NOT NULL DEFAULT 1,
  release_capacity tinyint(1) NOT NULL DEFAULT 1,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_gmt datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY gateway_refund (gateway_refund_id),
  KEY order_id (order_id),
  KEY unmapped (mapped,status)
) {$c};";

		$sql[] = "CREATE TABLE {$t_evcap} (
  event_id bigint(20) unsigned NOT NULL,
  capacity int(11) NOT NULL DEFAULT 0,
  held int(11) NOT NULL DEFAULT 0,
  updated_gmt datetime NOT NULL,
  PRIMARY KEY  (event_id)
) {$c};";

		$sql[] = "CREATE TABLE {$t_promos} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  code varchar(40) NOT NULL,
  event_id bigint(20) unsigned NOT NULL DEFAULT 0,
  discount_type varchar(8) NOT NULL DEFAULT 'percent',
  amount bigint(20) NOT NULL DEFAULT 0,
  currency char(3) NOT NULL DEFAULT '',
  max_uses int(11) NOT NULL DEFAULT 0,
  used_count int(11) NOT NULL DEFAULT 0,
  min_subtotal_minor bigint(20) NOT NULL DEFAULT 0,
  valid_from_gmt datetime NULL,
  valid_to_gmt datetime NULL,
  type_ids varchar(190) NOT NULL DEFAULT '',
  status varchar(10) NOT NULL DEFAULT 'active',
  created_gmt datetime NOT NULL,
  updated_gmt datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY code (code),
  KEY event_id (event_id)
) {$c};";

		$sql[] = "CREATE TABLE {$t_apps} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  app_key char(32) NOT NULL,
  event_id bigint(20) unsigned NOT NULL,
  ticket_type_id bigint(20) unsigned NOT NULL,
  qty int(11) NOT NULL DEFAULT 1,
  buyer_name varchar(190) NOT NULL DEFAULT '',
  buyer_email varchar(190) NOT NULL DEFAULT '',
  buyer_phone varchar(50) NOT NULL DEFAULT '',
  organization varchar(190) NOT NULL DEFAULT '',
  message text NULL,
  status varchar(12) NOT NULL DEFAULT 'pending',
  admin_note text NULL,
  seats_held tinyint(1) NOT NULL DEFAULT 0,
  order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  decided_by bigint(20) unsigned NOT NULL DEFAULT 0,
  decided_gmt datetime NULL,
  expires_gmt datetime NULL,
  ip_hash varchar(64) NOT NULL DEFAULT '',
  created_gmt datetime NOT NULL,
  updated_gmt datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY app_key (app_key),
  KEY event_status (event_id,status),
  KEY buyer_email (buyer_email(100)),
  KEY status_expires (status,expires_gmt)
) {$c};";

		// dbDelta() lives in a core admin file and is the very next call (WP.org pattern). It accepts an array of statements.
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		dbDelta( $sql );
	}

	/**
	 * Names of all plugin tables (short names), used by uninstall.
	 *
	 * @return string[]
	 */
	public static function table_names() {
		return array(
			'ticket_types',
			'orders',
			'order_items',
			'tickets',
			'checkins',
			'question_sets',
			'waivers',
			'acceptances',
			'webhook_events',
			'order_events',
			'refunds',
			'event_capacity',
			'promo_codes',
			'applications',
		);
	}
}
