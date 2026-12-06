<?php
/**
 * Attendees list table.
 *
 * @package PlanIt_Event_Tickets
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned custom tables.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loaded only after WP_List_Table is available (see TWTK_Admin_Attendees::render()).
 */
class TWTK_Admin_Attendees_Table extends WP_List_Table {

	/**
	 * Event shown.
	 *
	 * @var int
	 */
	private $event_id;

	/**
	 * Ticket type names by ID, for the filter and the column.
	 *
	 * @var array<int,string>
	 */
	private $type_names = array();

	/**
	 * Constructor.
	 *
	 * @param int $event_id Event ID.
	 */
	public function __construct( $event_id ) {
		parent::__construct(
			array(
				'singular' => 'attendee',
				'plural'   => 'attendees',
				'ajax'     => false,
			)
		);
		$this->event_id = (int) $event_id;
		foreach ( TWTK_Ticket_Types::get_for_event( $this->event_id, array( 'active', 'hidden', 'archived' ) ) as $type ) {
			if ( 'ticket' === $type['kind'] ) {
				$this->type_names[ (int) $type['id'] ] = (string) $type['name'];
			}
		}
	}

	/**
	 * Ticket statuses shown in the filter.
	 *
	 * @return array<string,string>
	 */
	private static function statuses() {
		return array(
			'valid'    => __( 'Valid', 'planit-event-tickets' ),
			'refunded' => __( 'Refunded', 'planit-event-tickets' ),
			'void'     => __( 'Void', 'planit-event-tickets' ),
			'pending'  => __( 'Unpaid (on hold)', 'planit-event-tickets' ),
		);
	}

	/**
	 * Columns.
	 *
	 * @return array<string,string>
	 */
	public function get_columns() {
		return array(
			'attendee' => __( 'Attendee', 'planit-event-tickets' ),
			'type'     => __( 'Ticket', 'planit-event-tickets' ),
			'code'     => __( 'Code', 'planit-event-tickets' ),
			'status'   => __( 'Status', 'planit-event-tickets' ),
			'checkins' => __( 'Check-ins', 'planit-event-tickets' ),
			'order'    => __( 'Order', 'planit-event-tickets' ),
			'answers'  => __( 'At the door', 'planit-event-tickets' ),
			'actions'  => __( 'Action', 'planit-event-tickets' ),
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @return array<string,array<int,mixed>>
	 */
	protected function get_sortable_columns() {
		return array(
			'attendee' => array( 'attendee_name', true ),
			'status'   => array( 'status', false ),
		);
	}

	/**
	 * Filter controls (type, status, checked-in).
	 *
	 * @return void
	 */
	public function filters_form() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filters.
		$type    = isset( $_GET['type'] ) ? absint( wp_unslash( $_GET['type'] ) ) : 0;
		$status  = isset( $_GET['tstatus'] ) ? sanitize_key( wp_unslash( $_GET['tstatus'] ) ) : '';
		$checked = isset( $_GET['checked'] ) ? sanitize_key( wp_unslash( $_GET['checked'] ) ) : '';
		// phpcs:enable
		?>
		<p class="twtk-filters">
			<label for="twtk-f-type" class="screen-reader-text"><?php esc_html_e( 'Ticket type', 'planit-event-tickets' ); ?></label>
			<select id="twtk-f-type" name="type">
				<option value="0"><?php esc_html_e( 'All ticket types', 'planit-event-tickets' ); ?></option>
				<?php foreach ( $this->type_names as $id => $name ) : ?>
					<option value="<?php echo esc_attr( (string) $id ); ?>"<?php selected( $type, $id ); ?>><?php echo esc_html( $name ); ?></option>
				<?php endforeach; ?>
			</select>
			<label for="twtk-f-status" class="screen-reader-text"><?php esc_html_e( 'Ticket status', 'planit-event-tickets' ); ?></label>
			<select id="twtk-f-status" name="tstatus">
				<option value=""><?php esc_html_e( 'Valid and refunded', 'planit-event-tickets' ); ?></option>
				<?php foreach ( self::statuses() as $key => $label ) : ?>
					<option value="<?php echo esc_attr( $key ); ?>"<?php selected( $status, $key ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<label for="twtk-f-checked" class="screen-reader-text"><?php esc_html_e( 'Checked in', 'planit-event-tickets' ); ?></label>
			<select id="twtk-f-checked" name="checked">
				<option value=""><?php esc_html_e( 'Checked in or not', 'planit-event-tickets' ); ?></option>
				<option value="yes"<?php selected( $checked, 'yes' ); ?>><?php esc_html_e( 'Checked in', 'planit-event-tickets' ); ?></option>
				<option value="no"<?php selected( $checked, 'no' ); ?>><?php esc_html_e( 'Not yet checked in', 'planit-event-tickets' ); ?></option>
			</select>
			<button type="submit" class="button"><?php esc_html_e( 'Filter', 'planit-event-tickets' ); ?></button>
		</p>
		<?php
	}

	/**
	 * Query.
	 *
	 * @return void
	 */
	public function prepare_items() {
		global $wpdb;
		$tickets = esc_sql( TWTK_DB::table( 'tickets' ) );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only list filters.
		$type    = isset( $_GET['type'] ) ? absint( wp_unslash( $_GET['type'] ) ) : 0;
		$status  = isset( $_GET['tstatus'] ) ? sanitize_key( wp_unslash( $_GET['tstatus'] ) ) : '';
		$checked = isset( $_GET['checked'] ) ? sanitize_key( wp_unslash( $_GET['checked'] ) ) : '';
		$search  = isset( $_GET['s'] ) ? trim( sanitize_text_field( wp_unslash( $_GET['s'] ) ) ) : '';
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'attendee_name';
		$dir     = isset( $_GET['order'] ) && 'desc' === strtolower( sanitize_key( wp_unslash( $_GET['order'] ) ) ) ? 'DESC' : 'ASC';
		// phpcs:enable

		$orderby = in_array( $orderby, array( 'attendee_name', 'status' ), true ) ? $orderby : 'attendee_name';

		$where = array( 't.event_id = %d', 't.admits > 0' );
		$args  = array( $this->event_id );
		if ( isset( self::statuses()[ $status ] ) ) {
			$where[] = 't.status = %s';
			$args[]  = $status;
		} else {
			$where[] = "t.status IN ('valid','refunded')";
		}
		if ( $type > 0 ) {
			$where[] = 't.ticket_type_id = %d';
			$args[]  = $type;
		}
		if ( 'yes' === $checked ) {
			$where[] = 't.checkins_used > 0';
		} elseif ( 'no' === $checked ) {
			$where[] = 't.checkins_used = 0';
		}
		if ( '' !== $search ) {
			$like    = '%' . $wpdb->esc_like( $search ) . '%';
			$where[] = '(t.attendee_name LIKE %s OR t.attendee_email LIKE %s OR t.ticket_code LIKE %s OR t.order_id = %d)';
			$args[]  = $like;
			$args[]  = $like;
			$args[]  = $like;
			$args[]  = absint( $search );
		}
		$where_sql = implode( ' AND ', $where );

		$per_page = 50;
		$offset   = ( $this->get_pagenum() - 1 ) * $per_page;

		$count_sql = "SELECT COUNT(*) FROM {$tickets} t WHERE {$where_sql}";
		$total     = (int) $wpdb->get_var( $wpdb->prepare( $count_sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; fixed fragments with bound placeholders; live admin list, not cached.

		$sql         = "SELECT t.* FROM {$tickets} t WHERE {$where_sql} ORDER BY t.{$orderby} {$dir}, t.id ASC LIMIT %d OFFSET %d";
		$all_args    = array_merge( $args, array( $per_page, $offset ) );
		$this->items = (array) $wpdb->get_results( $wpdb->prepare( $sql, $all_args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; order column from an allow-list; values bound; live admin list, not cached.

		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns() );
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
			)
		);
	}

	/**
	 * Attendee cell.
	 *
	 * @param array<string,mixed> $item Row.
	 * @return string
	 */
	protected function column_attendee( $item ) {
		$out = '<strong>' . esc_html( (string) $item['attendee_name'] ) . '</strong>';
		if ( '' !== (string) $item['attendee_email'] ) {
			$out .= '<br><span class="description">' . esc_html( (string) $item['attendee_email'] ) . '</span>';
		}
		return $out;
	}

	/**
	 * Ticket type cell.
	 *
	 * @param array<string,mixed> $item Row.
	 * @return string
	 */
	protected function column_type( $item ) {
		$id = (int) $item['ticket_type_id'];
		return esc_html( isset( $this->type_names[ $id ] ) ? $this->type_names[ $id ] : '#' . $id );
	}

	/**
	 * Code cell.
	 *
	 * @param array<string,mixed> $item Row.
	 * @return string
	 */
	protected function column_code( $item ) {
		return '<code>' . esc_html( (string) $item['ticket_code'] ) . '</code>';
	}

	/**
	 * Status cell.
	 *
	 * @param array<string,mixed> $item Row.
	 * @return string
	 */
	protected function column_status( $item ) {
		$labels = self::statuses();
		return esc_html( isset( $labels[ $item['status'] ] ) ? $labels[ $item['status'] ] : (string) $item['status'] );
	}

	/**
	 * Check-ins cell.
	 *
	 * @param array<string,mixed> $item Row.
	 * @return string
	 */
	protected function column_checkins( $item ) {
		return esc_html( (int) $item['checkins_used'] . ' / ' . (int) $item['checkins_allowed'] );
	}

	/**
	 * Order cell.
	 *
	 * @param array<string,mixed> $item Row.
	 * @return string
	 */
	protected function column_order( $item ) {
		$url = add_query_arg(
			array(
				'post_type' => 'twec_event',
				'page'      => 'twtk-orders',
				'view'      => (int) $item['order_id'],
			),
			admin_url( 'edit.php' )
		);
		return '<a href="' . esc_url( $url ) . '">#' . (int) $item['order_id'] . '</a>';
	}

	/**
	 * Door answers cell.
	 *
	 * @param array<string,mixed> $item Row.
	 * @return string
	 */
	protected function column_answers( $item ) {
		$parts = array();
		foreach ( TWTK_Checkin::door_answers( $item ) as $label => $value ) {
			$parts[] = esc_html( (string) $label ) . ': ' . esc_html( $value );
		}
		return implode( '<br>', $parts );
	}

	/**
	 * Manual check-in link.
	 *
	 * @param array<string,mixed> $item Row.
	 * @return string
	 */
	protected function column_actions( $item ) {
		if ( 'valid' !== $item['status'] || (int) $item['checkins_used'] >= (int) $item['checkins_allowed'] ) {
			return '';
		}
		$id  = (int) $item['id'];
		$url = wp_nonce_url( admin_url( 'admin-post.php?action=twtk_manual_checkin&ticket=' . $id ), 'twtk_manual_checkin_' . $id );
		return '<a class="button button-small" href="' . esc_url( $url ) . '" data-twtk-reason="' . esc_attr__( 'Reason for checking this person in by hand (optional):', 'planit-event-tickets' ) . '">' . esc_html__( 'Check in', 'planit-event-tickets' ) . '</a>';
	}

	/**
	 * Fallback cell.
	 *
	 * @param array<string,mixed> $item        Row.
	 * @param string              $column_name Column.
	 * @return string
	 */
	protected function column_default( $item, $column_name ) {
		return isset( $item[ $column_name ] ) ? esc_html( (string) $item[ $column_name ] ) : '';
	}
}
