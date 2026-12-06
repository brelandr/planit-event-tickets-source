<?php
/**
 * Orders list table.
 *
 * @package PlanIt_Event_Tickets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loaded only after WP_List_Table is available (see TWTK_Admin_Orders::render_list()).
 */
class TWTK_Admin_Orders_Table extends WP_List_Table {

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'order',
				'plural'   => 'orders',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Statuses shown as filters.
	 *
	 * @return array<string,string>
	 */
	public static function statuses() {
		return array(
			'pending'            => __( 'Pending', 'planit-event-tickets' ),
			'paid'               => __( 'Paid', 'planit-event-tickets' ),
			'expired'            => __( 'Expired', 'planit-event-tickets' ),
			'cancelled'          => __( 'Cancelled', 'planit-event-tickets' ),
			'failed'             => __( 'Failed', 'planit-event-tickets' ),
			'partially_refunded' => __( 'Partially refunded', 'planit-event-tickets' ),
			'refunded'           => __( 'Refunded', 'planit-event-tickets' ),
			'disputed'           => __( 'Disputed', 'planit-event-tickets' ),
		);
	}

	/**
	 * Columns.
	 *
	 * @return array<string,string>
	 */
	public function get_columns() {
		return array(
			'cb'      => '<input type="checkbox">',
			'order'   => __( 'Order', 'planit-event-tickets' ),
			'event'   => __( 'Event', 'planit-event-tickets' ),
			'status'  => __( 'Status', 'planit-event-tickets' ),
			'total'   => __( 'Total', 'planit-event-tickets' ),
			'created' => __( 'Date', 'planit-event-tickets' ),
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @return array<string,array<int,mixed>>
	 */
	protected function get_sortable_columns() {
		return array(
			'order'   => array( 'id', true ),
			'total'   => array( 'total_minor', false ),
			'created' => array( 'created_gmt', true ),
		);
	}

	/**
	 * Bulk actions.
	 *
	 * @return array<string,string>
	 */
	protected function get_bulk_actions() {
		return array(
			'resend'        => __( 'Resend tickets email', 'planit-event-tickets' ),
			'release_holds' => __( 'Release pending holds', 'planit-event-tickets' ),
		);
	}

	/**
	 * Status filter links.
	 *
	 * @return array<string,string>
	 */
	protected function get_views() {
		global $wpdb;
		$table  = esc_sql( TWTK_DB::table( 'orders' ) );
		$counts = array();
		$rows   = $wpdb->get_results( "SELECT status, COUNT(*) AS c FROM {$table} GROUP BY status", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; table name from TWTK_DB::table(); no user input; live counts, not cached.
		foreach ( (array) $rows as $row ) {
			$counts[ $row['status'] ] = (int) $row['c'];
		}
		$current = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter.
		$base    = add_query_arg(
			array(
				'post_type' => 'twec_event',
				'page'      => 'twtk-orders',
			),
			admin_url( 'edit.php' )
		);
		$views   = array(
			'all' => sprintf(
				'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
				esc_url( $base ),
				'' === $current ? ' class="current"' : '',
				esc_html__( 'All', 'planit-event-tickets' ),
				array_sum( $counts )
			),
		);
		$review  = TWTK_Refunds::unmapped_count();
		if ( $review > 0 ) {
			$views['needs_review'] = sprintf(
				'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
				esc_url( add_query_arg( 'status', 'needs_review', $base ) ),
				'needs_review' === $current ? ' class="current"' : '',
				esc_html__( 'Needs review', 'planit-event-tickets' ),
				$review
			);
		}
		foreach ( self::statuses() as $key => $label ) {
			if ( empty( $counts[ $key ] ) ) {
				continue;
			}
			$views[ $key ] = sprintf(
				'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
				esc_url( add_query_arg( 'status', $key, $base ) ),
				$current === $key ? ' class="current"' : '',
				esc_html( $label ),
				$counts[ $key ]
			);
		}
		return $views;
	}

	/**
	 * Build and run the query.
	 *
	 * @return void
	 */
	public function prepare_items() {
		global $wpdb;
		$orders  = esc_sql( TWTK_DB::table( 'orders' ) );
		$tickets = esc_sql( TWTK_DB::table( 'tickets' ) );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only list filters.
		$status   = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$event_id = isset( $_GET['event'] ) ? absint( wp_unslash( $_GET['event'] ) ) : 0;
		$search   = isset( $_GET['s'] ) ? trim( sanitize_text_field( wp_unslash( $_GET['s'] ) ) ) : '';
		$orderby  = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'id';
		$dir      = isset( $_GET['order'] ) && 'asc' === strtolower( sanitize_key( wp_unslash( $_GET['order'] ) ) ) ? 'ASC' : 'DESC';
		// phpcs:enable

		$allowed_sort = array( 'id', 'total_minor', 'created_gmt' );
		$orderby      = in_array( $orderby, $allowed_sort, true ) ? $orderby : 'id';

		$where = array( '1=1' );
		$args  = array();
		if ( '' !== $status && isset( self::statuses()[ $status ] ) ) {
			$where[] = 'o.status = %s';
			$args[]  = $status;
		}
		if ( 'needs_review' === $status ) {
			$where[] = 'EXISTS (SELECT 1 FROM ' . TWTK_DB::table( 'refunds' ) . " r WHERE r.order_id = o.id AND r.mapped = 0 AND r.status = 'succeeded')";
		}
		if ( $event_id > 0 ) {
			$where[] = 'o.event_id = %d';
			$args[]  = $event_id;
		}
		if ( '' !== $search ) {
			$like    = '%' . $wpdb->esc_like( $search ) . '%';
			$where[] = '(o.buyer_name LIKE %s OR o.buyer_email LIKE %s OR o.id = %d OR EXISTS (SELECT 1 FROM ' . $tickets . ' t WHERE t.order_id = o.id AND (t.ticket_code LIKE %s OR t.attendee_name LIKE %s OR t.attendee_email LIKE %s)))';
			$args[]  = $like;
			$args[]  = $like;
			$args[]  = absint( $search );
			$args[]  = $like;
			$args[]  = $like;
			$args[]  = $like;
		}
		$where_sql = implode( ' AND ', $where );

		$per_page = 20;
		$page     = $this->get_pagenum();
		$offset   = ( $page - 1 ) * $per_page;

		$count_sql = "SELECT COUNT(*) FROM {$orders} o WHERE {$where_sql}";
		$total     = (int) ( empty( $args ) ? $wpdb->get_var( $count_sql ) : $wpdb->get_var( $wpdb->prepare( $count_sql, $args ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; fragments are fixed strings with %s/%d placeholders; values bound; live admin list, not cached.

		$sql         = "SELECT o.* FROM {$orders} o WHERE {$where_sql} ORDER BY o.{$orderby} {$dir} LIMIT %d OFFSET %d";
		$all_args    = array_merge( $args, array( $per_page, $offset ) );
		$this->items = (array) $wpdb->get_results( $wpdb->prepare( $sql, $all_args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; orderby/dir come from allow-lists; values bound; live admin list, not cached.

		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns() );
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
			)
		);
	}

	/**
	 * Checkbox column.
	 *
	 * @param array<string,mixed> $item Row.
	 * @return string
	 */
	protected function column_cb( $item ) {
		return '<input type="checkbox" name="order_ids[]" value="' . esc_attr( (string) (int) $item['id'] ) . '">';
	}

	/**
	 * Order column with buyer details and row actions.
	 *
	 * @param array<string,mixed> $item Row.
	 * @return string
	 */
	protected function column_order( $item ) {
		$url  = add_query_arg(
			array(
				'post_type' => 'twec_event',
				'page'      => 'twtk-orders',
				'view'      => (int) $item['id'],
			),
			admin_url( 'edit.php' )
		);
		$out  = '<strong><a href="' . esc_url( $url ) . '">#' . (int) $item['id'] . '</a></strong> ';
		$out .= esc_html( $item['buyer_name'] ) . '<br><span class="description">' . esc_html( $item['buyer_email'] ) . '</span>';
		return $out . $this->row_actions( array( 'view' => '<a href="' . esc_url( $url ) . '">' . esc_html__( 'View', 'planit-event-tickets' ) . '</a>' ) );
	}

	/**
	 * Event column.
	 *
	 * @param array<string,mixed> $item Row.
	 * @return string
	 */
	protected function column_event( $item ) {
		return esc_html( get_the_title( (int) $item['event_id'] ) );
	}

	/**
	 * Status column.
	 *
	 * @param array<string,mixed> $item Row.
	 * @return string
	 */
	protected function column_status( $item ) {
		$labels = self::statuses();
		$label  = isset( $labels[ $item['status'] ] ) ? $labels[ $item['status'] ] : $item['status'];
		return '<span class="twtk-status twtk-status-' . esc_attr( $item['status'] ) . '">' . esc_html( $label ) . '</span>';
	}

	/**
	 * Total column.
	 *
	 * @param array<string,mixed> $item Row.
	 * @return string
	 */
	protected function column_total( $item ) {
		return esc_html( TWTK_Money::format( (int) $item['total_minor'], $item['currency'], true ) );
	}

	/**
	 * Date column.
	 *
	 * @param array<string,mixed> $item Row.
	 * @return string
	 */
	protected function column_created( $item ) {
		$ts = TWTK_DB::to_ts( $item['created_gmt'] );
		return $ts ? esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts ) ) : '';
	}

	/**
	 * Event filter above the table.
	 *
	 * @param string $which top|bottom.
	 * @return void
	 */
	protected function extra_tablenav( $which ) {
		if ( 'top' !== $which ) {
			return;
		}
		$event_id = isset( $_GET['event'] ) ? absint( wp_unslash( $_GET['event'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter.
		echo '<div class="alignleft actions"><label class="screen-reader-text" for="twtk-filter-event">' . esc_html__( 'Filter by event', 'planit-event-tickets' ) . '</label>';
		echo '<select name="event" id="twtk-filter-event"><option value="0">' . esc_html__( 'All events', 'planit-event-tickets' ) . '</option>';
		foreach ( TWTK_Events::pick_list( 200 ) as $id => $title ) {
			echo '<option value="' . esc_attr( (string) $id ) . '"' . selected( $event_id, $id, false ) . '>' . esc_html( $title ) . '</option>';
		}
		echo '</select> ';
		submit_button( __( 'Filter', 'planit-event-tickets' ), '', 'filter_action', false );
		echo '</div>';
	}
}
