<?php
/**
 * Door check-in screen: camera scanner (BarcodeDetector), manual lookup, live counts, recent entries.
 *
 * @package PlanIt_Event_Tickets
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned custom tables.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Staff with the PlanIt door capability can use this page without ticket-management rights.
 */
class TWTK_Admin_Checkin {

	const SLUG = 'twtk-checkin';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Capability the menu entry is registered with.
	 *
	 * @return string
	 */
	public static function menu_capability() {
		if ( TWTK_Caps::can_manage() ) {
			return TWTK_Caps::MANAGE;
		}
		$cap = (string) apply_filters( 'twec_door_scan_menu_cap', 'twec_door_checkin' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Intentionally the free plugin's door-scan filter, so one filter governs both scanners.
		return '' !== $cap ? $cap : TWTK_Caps::MANAGE;
	}

	/**
	 * Events that have ticket types, soonest first.
	 *
	 * @return array<int,string> Event ID => label.
	 */
	public static function events() {
		global $wpdb;
		$table = esc_sql( TWTK_DB::table( 'ticket_types' ) );
		$ids   = $wpdb->get_col( "SELECT DISTINCT event_id FROM {$table} WHERE kind = 'ticket' LIMIT 500" );
		$out   = array();
		foreach ( array_map( 'absint', (array) $ids ) as $id ) {
			if ( $id > 0 && get_post( $id ) ) {
				$out[ $id ] = get_the_title( $id );
			}
		}
		asort( $out, SORT_NATURAL | SORT_FLAG_CASE );
		return $out;
	}

	/**
	 * Scripts and styles for this screen only.
	 *
	 * @param string $hook Hook suffix.
	 * @return void
	 */
	public static function enqueue( $hook ) {
		if ( false === strpos( (string) $hook, self::SLUG ) ) {
			return;
		}
		$event_id = self::current_event();
		wp_enqueue_script( 'twtk-barcode-detector', TWTK_PLUGIN_URL . 'assets/lib/barcode-detector/barcode-detector-ponyfill.js', array(), '3.2.5', true );
		wp_enqueue_script( 'twtk-checkin', TWTK_PLUGIN_URL . 'assets/js/twtk-checkin.js', array( 'twtk-barcode-detector' ), TWTK_VERSION, true );
		wp_localize_script(
			'twtk-checkin',
			'twtkCheckin',
			array(
				'endpoint' => esc_url_raw( rest_url( TWTK_Rest::NAMESPACE_V1 . '/checkin' ) ),
				'nonce'    => wp_create_nonce( 'wp_rest' ),
				'eventId'  => $event_id,
				'canUndo'  => TWTK_Checkin::can_undo(),
				'wasmUrl'  => esc_url_raw( TWTK_PLUGIN_URL . 'assets/lib/barcode-detector/zxing_reader.wasm' ),
				'labels'   => array(
					'ok'          => __( 'ADMIT', 'planit-event-tickets' ),
					'duplicate'   => __( 'JUST SCANNED', 'planit-event-tickets' ),
					'void'        => __( 'NOT VALID', 'planit-event-tickets' ),
					'wrong_event' => __( 'WRONG EVENT', 'planit-event-tickets' ),
					'limit'       => __( 'ALREADY USED', 'planit-event-tickets' ),
					'invalid'     => __( 'UNKNOWN CODE', 'planit-event-tickets' ),
					'error'       => __( 'ERROR', 'planit-event-tickets' ),
				),
				'text'     => array(
					/* translators: 1: entries used, 2: entries allowed */
					'used'         => __( '%1$s of %2$s entries used', 'planit-event-tickets' ),
					'noCamera'     => __( 'The camera is not available here. The camera needs HTTPS and your permission. You can still type or paste a ticket code below.', 'planit-event-tickets' ),
					'cameraOn'     => __( 'Camera on. Hold a ticket QR code in view.', 'planit-event-tickets' ),
					'stop'         => __( 'Stop camera', 'planit-event-tickets' ),
					'start'        => __( 'Start camera', 'planit-event-tickets' ),
					'networkError' => __( 'Could not reach the server. Check your connection and scan again.', 'planit-event-tickets' ),
					'checkIn'      => __( 'Check in', 'planit-event-tickets' ),
					'noResults'    => __( 'No matching tickets.', 'planit-event-tickets' ),
					'reason'       => __( 'Reason for manual check-in (optional)', 'planit-event-tickets' ),
					/* translators: 1: checked-in tickets, 2: total tickets */
					'summary'      => __( '%1$s of %2$s tickets checked in', 'planit-event-tickets' ),
					'undo'         => __( 'Undo', 'planit-event-tickets' ),
					'undone'       => __( 'undone', 'planit-event-tickets' ),
				),
			)
		);
	}

	/**
	 * Event chosen on the screen (default: the first with tickets).
	 *
	 * @return int
	 */
	private static function current_event() {
		$events = self::events();
		$chosen = isset( $_GET['event'] ) ? absint( wp_unslash( $_GET['event'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation.
		if ( $chosen > 0 && isset( $events[ $chosen ] ) ) {
			return $chosen;
		}
		return 0;
	}

	/**
	 * Render.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! TWTK_Checkin::can_scan() ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'planit-event-tickets' ), '', array( 'response' => 403 ) );
		}
		$events   = self::events();
		$event_id = self::current_event();
		?>
		<div class="wrap twtk-admin twtk-checkin">
			<h1><?php esc_html_e( 'Ticket check-in', 'planit-event-tickets' ); ?></h1>

			<form method="get" class="twtk-ci-pick">
				<input type="hidden" name="post_type" value="twec_event">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
				<label for="twtk-ci-event"><?php esc_html_e( 'Event', 'planit-event-tickets' ); ?></label>
				<select id="twtk-ci-event" name="event">
					<option value="0"><?php esc_html_e( 'Choose an event…', 'planit-event-tickets' ); ?></option>
					<?php foreach ( $events as $id => $title ) : ?>
						<option value="<?php echo esc_attr( (string) $id ); ?>"<?php selected( $event_id, $id ); ?>><?php echo esc_html( $title ); ?></option>
					<?php endforeach; ?>
				</select>
				<button type="submit" class="button"><?php esc_html_e( 'Open', 'planit-event-tickets' ); ?></button>
			</form>

			<?php if ( $event_id < 1 ) : ?>
				<p><?php esc_html_e( 'Choose an event to start checking people in.', 'planit-event-tickets' ); ?></p>
			</div>
				<?php
				return;
			endif;
			$counts = TWTK_Checkin::counts( $event_id );
			?>

			<p class="twtk-ci-summary" id="twtk-ci-summary">
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: checked-in tickets, 2: total tickets */
						__( '%1$s of %2$s tickets checked in', 'planit-event-tickets' ),
						number_format_i18n( $counts['checked_in'] ),
						number_format_i18n( $counts['tickets'] )
					)
				);
				?>
			</p>

			<div id="twtk-ci-result" class="twtk-ci-result" role="status" aria-live="assertive" aria-atomic="true"></div>

			<div class="twtk-ci-grid">
				<section class="twtk-ci-scan" aria-labelledby="twtk-ci-scan-h">
					<h2 id="twtk-ci-scan-h"><?php esc_html_e( 'Scan', 'planit-event-tickets' ); ?></h2>
					<p><button type="button" class="button button-primary button-hero" id="twtk-ci-start"><?php esc_html_e( 'Start camera', 'planit-event-tickets' ); ?></button></p>
					<video id="twtk-ci-video" class="twtk-ci-video" playsinline muted hidden></video>
					<p class="description" id="twtk-ci-camera-note" role="status"></p>
				</section>

				<section class="twtk-ci-manual" aria-labelledby="twtk-ci-find-h">
					<h2 id="twtk-ci-find-h"><?php esc_html_e( 'Find a ticket', 'planit-event-tickets' ); ?></h2>
					<p>
						<label for="twtk-ci-q"><?php esc_html_e( 'Ticket code, name or email. A hardware scanner can type straight into this box.', 'planit-event-tickets' ); ?></label>
						<input type="search" id="twtk-ci-q" class="regular-text" autocomplete="off">
						<button type="button" class="button" id="twtk-ci-find"><?php esc_html_e( 'Search', 'planit-event-tickets' ); ?></button>
					</p>
					<ul id="twtk-ci-results" class="twtk-ci-results"></ul>
				</section>
			</div>

			<h2><?php esc_html_e( 'Recent activity', 'planit-event-tickets' ); ?></h2>
			<table class="widefat striped twtk-ci-recent">
				<thead><tr>
					<th><?php esc_html_e( 'Time', 'planit-event-tickets' ); ?></th>
					<th><?php esc_html_e( 'Attendee', 'planit-event-tickets' ); ?></th>
					<th><?php esc_html_e( 'Result', 'planit-event-tickets' ); ?></th>
					<th><?php esc_html_e( 'Source', 'planit-event-tickets' ); ?></th>
					<th><?php esc_html_e( 'Note', 'planit-event-tickets' ); ?></th>
					<?php if ( TWTK_Checkin::can_undo() ) : ?>
						<th><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'planit-event-tickets' ); ?></span></th>
					<?php endif; ?>
				</tr></thead>
				<tbody id="twtk-ci-recent">
				<?php foreach ( TWTK_Checkin::recent( $event_id, 15 ) as $row ) : ?>
					<?php $ts = TWTK_DB::to_ts( $row['scanned_gmt'] ); ?>
					<tr>
						<td><?php echo esc_html( $ts ? wp_date( get_option( 'time_format' ), $ts ) : '' ); ?></td>
						<td><?php echo esc_html( (string) $row['attendee_name'] ); ?> <code><?php echo esc_html( (string) $row['ticket_code'] ); ?></code></td>
						<td><?php echo esc_html( (string) $row['result'] ); ?></td>
						<td><?php echo esc_html( (string) $row['source'] ); ?></td>
						<td><?php echo esc_html( (string) $row['note'] ); ?></td>
						<?php if ( TWTK_Checkin::can_undo() ) : ?>
							<td>
								<?php if ( 'ok' === $row['result'] ) : ?>
									<button type="button" class="button-link twtk-ci-undo" data-checkin="<?php echo esc_attr( (string) (int) $row['id'] ); ?>"><?php esc_html_e( 'Undo', 'planit-event-tickets' ); ?></button>
								<?php endif; ?>
							</td>
						<?php endif; ?>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}
}
