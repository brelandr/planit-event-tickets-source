<?php
/**
 * Reports screen, CSV downloads and the printable check-in roster (R-066, R-083, R-084).
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin side of reporting. Every download and the roster check a nonce first, then a capability.
 */
class TWTK_Admin_Reports {

	const SLUG = 'twtk-reports';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_post_twtk_export', array( __CLASS__, 'handle_export' ) );
		add_action( 'admin_post_twtk_roster', array( __CLASS__, 'handle_roster' ) );
	}

	/**
	 * Signed link to a CSV download.
	 *
	 * @param string $kind     `orders` or `attendees`.
	 * @param int    $event_id Event ID.
	 * @return string
	 */
	public static function export_url( $kind, $event_id ) {
		return add_query_arg(
			array(
				'action'   => 'twtk_export',
				'kind'     => $kind,
				'event'    => (int) $event_id,
				'_wpnonce' => wp_create_nonce( 'twtk_export_' . $kind . '_' . (int) $event_id ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Signed link to the printable roster.
	 *
	 * @param int $event_id Event ID.
	 * @return string
	 */
	public static function roster_url( $event_id ) {
		return add_query_arg(
			array(
				'action'   => 'twtk_roster',
				'event'    => (int) $event_id,
				'_wpnonce' => wp_create_nonce( 'twtk_roster_' . (int) $event_id ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * CSV download. Streams in batches, so large events do not load into memory.
	 *
	 * @return void
	 */
	public static function handle_export() {
		$kind     = isset( $_GET['kind'] ) ? sanitize_key( wp_unslash( $_GET['kind'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Builds the nonce action only; verified on the next line.
		$event_id = isset( $_GET['event'] ) ? absint( wp_unslash( $_GET['event'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Builds the nonce action only; verified on the next line.
		TWTK_Admin::authorize_get( '_wpnonce', 'twtk_export_' . $kind . '_' . $event_id );

		if ( ! in_array( $kind, array( 'orders', 'attendees' ), true ) || $event_id < 1 || ! get_post( $event_id ) ) {
			TWTK_Admin::deny( __( 'Choose an event to export.', 'planit-event-tickets' ) );
		}

		/**
		 * Fires when a CSV export starts (an audit point: exports contain personal data).
		 *
		 * @param string $kind     `orders` or `attendees`.
		 * @param int    $event_id Event ID.
		 * @param int    $user_id  Who is exporting.
		 */
		do_action( 'twtk_export_started', $kind, $event_id, get_current_user_id() );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: attachment; filename="' . TWTK_Export::filename( $event_id, $kind ) . '"' );

		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streams the download to the browser; not a filesystem write.
		if ( false === $out ) {
			wp_die( esc_html__( 'Could not start the download.', 'planit-event-tickets' ) );
		}
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- UTF-8 byte order mark so Excel reads accents correctly; output stream, not a file.
		if ( 'orders' === $kind ) {
			TWTK_Export::stream_orders( $event_id, $out );
		} else {
			TWTK_Export::stream_attendees( $event_id, $out );
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the output stream opened above.
		exit;
	}

	/**
	 * Printable roster: a stand-alone page, A to Z, with a tick box for each attendee.
	 *
	 * @return void
	 */
	public static function handle_roster() {
		$event_id = isset( $_GET['event'] ) ? absint( wp_unslash( $_GET['event'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Builds the nonce action only; verified on the next line.
		$nonce    = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This is the nonce check.
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'twtk_roster_' . $event_id ) ) {
			TWTK_Admin::deny( __( 'Security check failed.', 'planit-event-tickets' ) );
		}
		if ( ! TWTK_Checkin::can_scan() ) {
			TWTK_Admin::deny( __( 'You are not allowed to do that.', 'planit-event-tickets' ) );
		}
		if ( $event_id < 1 || ! get_post( $event_id ) ) {
			TWTK_Admin::deny( __( 'Choose an event.', 'planit-event-tickets' ) );
		}

		wp_register_style( 'twtk-roster', TWTK_PLUGIN_URL . 'assets/css/twtk-roster.css', array(), TWTK_VERSION );
		wp_register_script( 'twtk-roster', TWTK_PLUGIN_URL . 'assets/js/twtk-roster.js', array(), TWTK_VERSION, true );

		$qc     = TWTK_Export::question_columns( $event_id );
		$types  = TWTK_Export::type_names( $event_id );
		$counts = TWTK_Checkin::counts( $event_id );
		$title  = get_the_title( $event_id );

		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="utf-8">
<meta name="robots" content="noindex, nofollow">
<title>
		<?php
		/* translators: %s: event title */
		echo esc_html( sprintf( __( 'Roster: %s', 'planit-event-tickets' ), $title ) );
		?>
</title>
		<?php wp_print_styles( 'twtk-roster' ); ?>
</head>
<body class="twtk-roster">
<header>
	<h1><?php echo esc_html( $title ); ?></h1>
	<p>
		<?php
		echo esc_html(
			sprintf(
				/* translators: 1: valid tickets, 2: people admitted, 3: tickets already checked in, 4: date */
				__( '%1$s tickets, %2$s people, %3$s checked in so far. Printed %4$s.', 'planit-event-tickets' ),
				number_format_i18n( $counts['tickets'] ),
				number_format_i18n( $counts['people'] ),
				number_format_i18n( $counts['checked_in'] ),
				wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) )
			)
		);
		?>
	</p>
	<p class="twtk-noprint"><button type="button" id="twtk-print"><?php esc_html_e( 'Print', 'planit-event-tickets' ); ?></button></p>
</header>
<table>
	<thead>
		<tr>
			<th class="twtk-box"><span class="screen-reader-text"><?php esc_html_e( 'In', 'planit-event-tickets' ); ?></span></th>
			<th><?php esc_html_e( 'Name', 'planit-event-tickets' ); ?></th>
			<th><?php esc_html_e( 'Ticket', 'planit-event-tickets' ); ?></th>
			<th><?php esc_html_e( 'Code', 'planit-event-tickets' ); ?></th>
			<th><?php esc_html_e( 'Admits', 'planit-event-tickets' ); ?></th>
			<th><?php esc_html_e( 'Checked in', 'planit-event-tickets' ); ?></th>
			<th><?php esc_html_e( 'Notes', 'planit-event-tickets' ); ?></th>
		</tr>
	</thead>
	<tbody>
		<?php
		$offset = 0;
		$read   = 0;
		do {
			$page = TWTK_Export::roster_page( $event_id, $offset, TWTK_Export::BATCH, $qc, $types );
			foreach ( $page as $row ) {
				$notes = array();
				foreach ( $row['door'] as $label => $value ) {
					$notes[] = $label . ': ' . $value;
				}
				?>
		<tr>
			<td class="twtk-box"><?php echo esc_html( $row['used'] > 0 ? '✓' : '☐' ); ?></td>
			<td><?php echo esc_html( '' !== $row['name'] ? $row['name'] : '#' . $row['order'] ); ?></td>
			<td><?php echo esc_html( $row['type'] ); ?></td>
			<td><code><?php echo esc_html( $row['code'] ); ?></code></td>
			<td><?php echo esc_html( (string) $row['admits'] ); ?></td>
			<td><?php echo esc_html( $row['used'] . ' / ' . $row['allowed'] ); ?></td>
			<td><?php echo esc_html( implode( '; ', $notes ) ); ?></td>
		</tr>
				<?php
			}
			$offset += TWTK_Export::BATCH;
			$read    = count( $page );
		} while ( TWTK_Export::BATCH === $read );
		?>
	</tbody>
</table>
		<?php wp_print_scripts( 'twtk-roster' ); ?>
</body>
</html>
		<?php
		exit;
	}

	/**
	 * "20.00 USD" style amount for a table cell.
	 *
	 * @param int    $minor    Minor units.
	 * @param string $currency Currency.
	 * @return string
	 */
	private static function money( $minor, $currency ) {
		return TWTK_Money::format( (int) $minor, (string) $currency );
	}

	/**
	 * Render the reports screen.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! TWTK_Caps::can_manage() ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'planit-event-tickets' ), '', array( 'response' => 403 ) );
		}
		$events   = TWTK_Admin_Checkin::events();
		$event_id = isset( $_GET['event'] ) ? absint( wp_unslash( $_GET['event'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter.
		if ( ! isset( $events[ $event_id ] ) ) {
			$event_id = 0;
		}
		?>
		<div class="wrap twtk-admin">
			<h1><?php esc_html_e( 'Ticket Reports', 'planit-event-tickets' ); ?></h1>
			<form method="get" class="twtk-picker">
				<input type="hidden" name="post_type" value="twec_event">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
				<label for="twtk-rep-event"><?php esc_html_e( 'Event', 'planit-event-tickets' ); ?></label>
				<select id="twtk-rep-event" name="event">
					<option value="0"><?php esc_html_e( 'All events (overview)', 'planit-event-tickets' ); ?></option>
					<?php foreach ( $events as $id => $title ) : ?>
						<option value="<?php echo esc_attr( (string) $id ); ?>"<?php selected( $event_id, $id ); ?>><?php echo esc_html( $title ); ?></option>
					<?php endforeach; ?>
				</select>
				<button type="submit" class="button"><?php esc_html_e( 'Open', 'planit-event-tickets' ); ?></button>
			</form>
			<?php
			if ( $event_id < 1 ) {
				self::render_overview( $events );
			} else {
				self::render_event( $event_id );
			}
			?>
		</div>
		<?php
	}

	/**
	 * All-events overview.
	 *
	 * @param array<int,string> $events Event ID => title.
	 * @return void
	 */
	private static function render_overview( array $events ) {
		$rows = TWTK_Reports::overview();
		if ( empty( $rows ) ) {
			echo '<p>' . esc_html__( 'No sales yet.', 'planit-event-tickets' ) . '</p>';
			return;
		}
		?>
		<table class="widefat striped">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Event', 'planit-event-tickets' ); ?></th>
					<th><?php esc_html_e( 'Valid tickets', 'planit-event-tickets' ); ?></th>
					<th><?php esc_html_e( 'Orders', 'planit-event-tickets' ); ?></th>
					<th><?php esc_html_e( 'Gross', 'planit-event-tickets' ); ?></th>
					<th><?php esc_html_e( 'Refunded', 'planit-event-tickets' ); ?></th>
					<th><?php esc_html_e( 'Net', 'planit-event-tickets' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php
				foreach ( $rows as $row ) :
					$title = isset( $events[ $row['event_id'] ] ) ? $events[ $row['event_id'] ] : get_the_title( $row['event_id'] );
					$title = '' !== (string) $title ? $title : '#' . $row['event_id'];
					foreach ( $row['money'] as $currency => $m ) :
						?>
						<tr>
							<td><a href="<?php echo esc_url( add_query_arg( 'event', $row['event_id'], self::url() ) ); ?>"><?php echo esc_html( $title ); ?></a></td>
							<td><?php echo esc_html( number_format_i18n( $row['tickets'] ) ); ?></td>
							<td><?php echo esc_html( number_format_i18n( $m['orders'] ) ); ?></td>
							<td><?php echo esc_html( self::money( $m['gross'], $currency ) ); ?></td>
							<td><?php echo esc_html( self::money( $m['refunded'], $currency ) ); ?></td>
							<td><strong><?php echo esc_html( self::money( $m['net'], $currency ) ); ?></strong></td>
						</tr>
						<?php
					endforeach;
				endforeach;
				?>
			</tbody>
		</table>
		<p class="description"><?php esc_html_e( 'Gross is the total of paid orders, including ones refunded later. Net is gross minus refunds.', 'planit-event-tickets' ); ?></p>
		<?php
	}

	/**
	 * Report URL.
	 *
	 * @param array<string,mixed> $args Extra args.
	 * @return string
	 */
	public static function url( array $args = array() ) {
		return add_query_arg(
			array_merge(
				array(
					'post_type' => 'twec_event',
					'page'      => self::SLUG,
				),
				$args
			),
			admin_url( 'edit.php' )
		);
	}

	/**
	 * One event's report.
	 *
	 * @param int $event_id Event ID.
	 * @return void
	 */
	private static function render_event( $event_id ) {
		$totals    = TWTK_Reports::totals( $event_id );
		$attention = TWTK_Reports::attention( $event_id );
		$capacity  = TWTK_Reports::capacity( $event_id );
		$days      = TWTK_Reports::sales_by_day( $event_id );
		$counts    = TWTK_Checkin::counts( $event_id );

		if ( $attention['disputed'] > 0 || $attention['unmapped_refunds'] > 0 ) {
			echo '<div class="notice notice-warning inline"><p>';
			echo esc_html(
				sprintf(
					/* translators: 1: disputed orders, 2: dashboard refunds waiting for ticket selection */
					__( 'Needs attention: %1$s disputed orders, %2$s dashboard refunds not yet matched to tickets.', 'planit-event-tickets' ),
					number_format_i18n( $attention['disputed'] ),
					number_format_i18n( $attention['unmapped_refunds'] )
				)
			);
			echo ' <a href="' . esc_url(
				add_query_arg(
					array(
						'post_type' => 'twec_event',
						'page'      => 'twtk-orders',
					),
					admin_url( 'edit.php' )
				)
			) . '">' . esc_html__( 'Open orders', 'planit-event-tickets' ) . '</a>';
			echo '</p></div>';
		}
		?>
		<h2><?php esc_html_e( 'Money', 'planit-event-tickets' ); ?></h2>
		<?php if ( empty( $totals ) ) : ?>
			<p><?php esc_html_e( 'No paid orders yet.', 'planit-event-tickets' ); ?></p>
		<?php else : ?>
			<table class="widefat striped twtk-report">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Currency', 'planit-event-tickets' ); ?></th>
						<th><?php esc_html_e( 'Paid orders', 'planit-event-tickets' ); ?></th>
						<th><?php esc_html_e( 'Gross', 'planit-event-tickets' ); ?></th>
						<th><?php esc_html_e( 'Refunded', 'planit-event-tickets' ); ?></th>
						<th><?php esc_html_e( 'Net', 'planit-event-tickets' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $totals as $currency => $m ) : ?>
						<tr>
							<td><?php echo esc_html( strtoupper( $currency ) ); ?></td>
							<td><?php echo esc_html( number_format_i18n( $m['orders'] ) ); ?></td>
							<td><?php echo esc_html( self::money( $m['gross'], $currency ) ); ?></td>
							<td><?php echo esc_html( self::money( $m['refunded'], $currency ) ); ?></td>
							<td><strong><?php echo esc_html( self::money( $m['net'], $currency ) ); ?></strong></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>

		<h2><?php esc_html_e( 'Check-in progress', 'planit-event-tickets' ); ?></h2>
		<p>
			<progress max="<?php echo esc_attr( (string) max( 1, $counts['tickets'] ) ); ?>" value="<?php echo esc_attr( (string) $counts['checked_in'] ); ?>"></progress>
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: tickets checked in, 2: valid tickets, 3: people admitted by valid tickets */
					__( '%1$s of %2$s valid tickets checked in (%3$s people expected).', 'planit-event-tickets' ),
					number_format_i18n( $counts['checked_in'] ),
					number_format_i18n( $counts['tickets'] ),
					number_format_i18n( $counts['people'] )
				)
			);
			?>
		</p>

		<h2><?php esc_html_e( 'Capacity by ticket type', 'planit-event-tickets' ); ?></h2>
		<?php $twtk_limit = TWTK_Capacity::event_limit( $event_id ); ?>
		<?php if ( $twtk_limit ) : ?>
			<p>
				<progress max="<?php echo esc_attr( (string) $twtk_limit['capacity'] ); ?>" value="<?php echo esc_attr( (string) min( $twtk_limit['capacity'], $twtk_limit['held'] ) ); ?>"></progress>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: tickets sold or on hold, 2: overall limit, 3: left */
						__( 'Overall limit: %1$s of %2$s sold or on hold, %3$s left.', 'planit-event-tickets' ),
						number_format_i18n( $twtk_limit['held'] ),
						number_format_i18n( $twtk_limit['capacity'] ),
						number_format_i18n( $twtk_limit['remaining'] )
					)
				);
				?>
			</p>
		<?php endif; ?>
		<table class="widefat striped twtk-report">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Type', 'planit-event-tickets' ); ?></th>
					<th><?php esc_html_e( 'Status', 'planit-event-tickets' ); ?></th>
					<th><?php esc_html_e( 'Capacity', 'planit-event-tickets' ); ?></th>
					<th><?php esc_html_e( 'Sold', 'planit-event-tickets' ); ?></th>
					<th><?php esc_html_e( 'On hold', 'planit-event-tickets' ); ?></th>
					<th><?php esc_html_e( 'Remaining', 'planit-event-tickets' ); ?></th>
					<th><?php esc_html_e( 'Gross sales', 'planit-event-tickets' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $capacity as $row ) : ?>
					<tr>
						<td><?php echo esc_html( $row['name'] ); ?></td>
						<td><?php echo esc_html( $row['status'] ); ?></td>
						<td>
							<?php if ( $row['capacity'] > 0 ) : ?>
								<progress max="<?php echo esc_attr( (string) $row['capacity'] ); ?>" value="<?php echo esc_attr( (string) min( $row['capacity'], $row['sold'] + $row['reserved'] ) ); ?>"></progress>
								<?php echo esc_html( number_format_i18n( $row['capacity'] ) ); ?>
							<?php else : ?>
								<?php esc_html_e( 'Unlimited', 'planit-event-tickets' ); ?>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( number_format_i18n( $row['sold'] ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( $row['reserved'] ) ); ?></td>
						<td><?php echo null === $row['remaining'] ? esc_html__( 'Unlimited', 'planit-event-tickets' ) : esc_html( number_format_i18n( $row['remaining'] ) ); ?></td>
						<td><?php echo esc_html( self::money( $row['gross'], $row['currency'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

		<h2><?php esc_html_e( 'Sales by day (UTC)', 'planit-event-tickets' ); ?></h2>
		<?php if ( empty( $days ) ) : ?>
			<p><?php esc_html_e( 'No sales yet.', 'planit-event-tickets' ); ?></p>
		<?php else : ?>
			<table class="widefat striped twtk-report">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Day', 'planit-event-tickets' ); ?></th>
						<th><?php esc_html_e( 'Orders', 'planit-event-tickets' ); ?></th>
						<th><?php esc_html_e( 'Tickets', 'planit-event-tickets' ); ?></th>
						<th><?php esc_html_e( 'Gross', 'planit-event-tickets' ); ?></th>
						<th><?php esc_html_e( 'Refunded', 'planit-event-tickets' ); ?></th>
						<th><?php esc_html_e( 'Net', 'planit-event-tickets' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $days as $d ) : ?>
						<tr>
							<td><?php echo esc_html( $d['day'] ); ?></td>
							<td><?php echo esc_html( number_format_i18n( $d['orders'] ) ); ?></td>
							<td><?php echo esc_html( number_format_i18n( $d['tickets'] ) ); ?></td>
							<td><?php echo esc_html( self::money( $d['gross'], $d['currency'] ) ); ?></td>
							<td><?php echo esc_html( self::money( $d['refunded'], $d['currency'] ) ); ?></td>
							<td><?php echo esc_html( self::money( $d['net'], $d['currency'] ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>

		<h2><?php esc_html_e( 'Downloads and printouts', 'planit-event-tickets' ); ?></h2>
		<p>
			<a class="button" href="<?php echo esc_url( self::export_url( 'orders', $event_id ) ); ?>"><?php esc_html_e( 'Download orders (CSV)', 'planit-event-tickets' ); ?></a>
			<a class="button" href="<?php echo esc_url( self::export_url( 'attendees', $event_id ) ); ?>"><?php esc_html_e( 'Download attendees (CSV)', 'planit-event-tickets' ); ?></a>
			<a class="button" href="<?php echo esc_url( self::roster_url( $event_id ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Printable check-in roster', 'planit-event-tickets' ); ?></a>
		</p>
		<p class="description"><?php esc_html_e( 'CSV files contain personal data. Store them securely and delete them when you no longer need them.', 'planit-event-tickets' ); ?></p>
		<?php
	}
}
