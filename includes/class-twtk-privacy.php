<?php
/**
 * Privacy: personal-data exporter and eraser, policy text, and answer retention (R-090..R-092).
 *
 * The eraser anonymises identity but keeps the financial rows (amounts, currency, gateway references,
 * refunds) because accounting and dispute evidence must survive an erasure request.
 *
 * @package PlanIt_Event_Tickets
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Plugin-owned custom tables; names from $wpdb->prefix, values prepared.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Privacy tools.
 */
class TWTK_Privacy {

	const PER_PAGE       = 10;
	const RETENTION_FLAG = '_twtk_retention_done';
	const ERASED_NAME    = 'Anonymised';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		add_action( 'admin_init', array( __CLASS__, 'add_policy_content' ) );
	}

	/**
	 * Register the exporter.
	 *
	 * @param array<string,array<string,mixed>> $exporters Exporters.
	 * @return array<string,array<string,mixed>>
	 */
	public static function register_exporter( $exporters ) {
		$exporters['planit-event-tickets'] = array(
			'exporter_friendly_name' => __( 'PlanIt Event Tickets', 'planit-event-tickets' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		$exporters['planit-event-tickets-applications'] = array(
			'exporter_friendly_name' => __( 'PlanIt Event Tickets applications', 'planit-event-tickets' ),
			'callback'               => array( __CLASS__, 'export_applications' ),
		);
		return $exporters;
	}

	/**
	 * Register the eraser.
	 *
	 * @param array<string,array<string,mixed>> $erasers Erasers.
	 * @return array<string,array<string,mixed>>
	 */
	public static function register_eraser( $erasers ) {
		$erasers['planit-event-tickets'] = array(
			'eraser_friendly_name' => __( 'PlanIt Event Tickets', 'planit-event-tickets' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		$erasers['planit-event-tickets-applications'] = array(
			'eraser_friendly_name' => __( 'PlanIt Event Tickets applications', 'planit-event-tickets' ),
			'callback'             => array( __CLASS__, 'erase_applications' ),
		);
		return $erasers;
	}

	/**
	 * Suggested privacy policy text (R-091).
	 *
	 * @return void
	 */
	public static function add_policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$content  = '<h2>' . esc_html__( 'Ticket purchases', 'planit-event-tickets' ) . '</h2>';
		$content .= '<p>' . esc_html__( 'When you buy or reserve tickets we store your name, email address and optional phone number, the names and optional email addresses of the people the tickets are for, the answers you give to the registration questions, and a hashed (or, if the site owner chose, raw) IP address.', 'planit-event-tickets' ) . '</p>';
		$content .= '<p>' . esc_html__( 'If a waiver is shown, we also store the waiver version you accepted, the time, the name you typed and your IP address, as evidence of your agreement.', 'planit-event-tickets' ) . '</p>';
		$content .= '<p>' . esc_html__( 'Card payments are handled by Stripe. Your card details go directly to Stripe and are never stored on this site. Stripe receives your name, email address and the order amount; see Stripe\'s privacy policy for how it uses them.', 'planit-event-tickets' ) . '</p>';
		$content .= '<p>' . esc_html__( 'If you pay with PayPal, you are sent to PayPal to sign in and approve the payment. PayPal receives the order amount and a description of what you are buying, and tells us whether the payment succeeded; see PayPal\'s privacy statement for how it uses your information.', 'planit-event-tickets' ) . '</p>';
		$content .= '<p>' . esc_html__( 'If you pay with Square, you are sent to Square\'s secure checkout page. Square receives the order amount, a description of what you are buying and your email address, and tells us whether the payment succeeded; see Square\'s privacy policy for how it uses your information.', 'planit-event-tickets' ) . '</p>';
		$content .= '<p>' . esc_html__( 'If you apply for a vendor or sponsor space, we store your name, email address, optional phone number, organisation and the message you write, and a hashed IP address, so the organisers can review your application. You can ask us to export or erase them.', 'planit-event-tickets' ) . '</p>';
		$content .= '<p>' . esc_html__( 'We keep order and payment records for accounting purposes. If you ask us to erase your personal data, your name, email, phone, answers and waiver identity details are removed, while the amount, currency and payment references are kept. Registration answers may also be deleted automatically a set number of days after the event.', 'planit-event-tickets' ) . '</p>';
		$content .= '<p>' . esc_html__( 'At the event, staff scan your ticket QR code, which records the time of entry.', 'planit-event-tickets' ) . '</p>';
		wp_add_privacy_policy_content( 'PlanIt Event Tickets', wp_kses_post( $content ) );
	}

	/**
	 * Order IDs for an email: orders the person bought, plus orders where they are a named attendee.
	 *
	 * @param string $email Email address.
	 * @param int    $page  1-based page.
	 * @return array{ids:int[],more:bool}
	 */
	private static function order_ids_for( $email, $page ) {
		global $wpdb;
		$orders  = esc_sql( TWTK_DB::table( 'orders' ) );
		$tickets = esc_sql( TWTK_DB::table( 'tickets' ) );
		$offset  = max( 0, ( (int) $page - 1 ) * self::PER_PAGE );
		$ids     = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT o.id FROM {$orders} o WHERE o.buyer_email = %s
				UNION
				SELECT t.order_id FROM {$tickets} t WHERE t.attendee_email = %s
				ORDER BY id ASC LIMIT %d OFFSET %d",
				$email,
				$email,
				self::PER_PAGE + 1,
				$offset
			)
		);
		$ids     = array_map( 'intval', (array) $ids );
		$more    = count( $ids ) > self::PER_PAGE;
		return array(
			'ids'  => array_slice( $ids, 0, self::PER_PAGE ),
			'more' => $more,
		);
	}

	/**
	 * Exporter callback.
	 *
	 * @param string $email Email address.
	 * @param int    $page  1-based page.
	 * @return array{data:array<int,array<string,mixed>>,done:bool}
	 */
	public static function export( $email, $page = 1 ) {
		$email = sanitize_email( $email );
		$data  = array();
		if ( '' === $email ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		$batch = self::order_ids_for( $email, $page );
		foreach ( $batch['ids'] as $order_id ) {
			$order = TWTK_Orders::get( $order_id );
			if ( ! $order ) {
				continue;
			}
			$rows = array(
				array(
					'name'  => __( 'Order', 'planit-event-tickets' ),
					'value' => '#' . $order_id,
				),
				array(
					'name'  => __( 'Event', 'planit-event-tickets' ),
					'value' => get_the_title( (int) $order['event_id'] ),
				),
				array(
					'name'  => __( 'Status', 'planit-event-tickets' ),
					'value' => (string) $order['status'],
				),
				array(
					'name'  => __( 'Total', 'planit-event-tickets' ),
					'value' => TWTK_Money::format( (int) $order['total_minor'], $order['currency'], true ),
				),
				array(
					'name'  => __( 'Date', 'planit-event-tickets' ),
					'value' => (string) $order['created_gmt'] . ' UTC',
				),
			);
			if ( strtolower( (string) $order['buyer_email'] ) === strtolower( $email ) ) {
				$rows[] = array(
					'name'  => __( 'Buyer name', 'planit-event-tickets' ),
					'value' => (string) $order['buyer_name'],
				);
				$rows[] = array(
					'name'  => __( 'Buyer email', 'planit-event-tickets' ),
					'value' => (string) $order['buyer_email'],
				);
				$rows[] = array(
					'name'  => __( 'Buyer phone', 'planit-event-tickets' ),
					'value' => (string) $order['buyer_phone'],
				);
				$rows[] = array(
					'name'  => __( 'IP address (hash unless raw storage is on)', 'planit-event-tickets' ),
					'value' => (string) $order['ip_hash'],
				);
			}
			foreach ( TWTK_Tickets::get_by_order( $order_id ) as $ticket ) {
				$mine = strtolower( (string) $order['buyer_email'] ) === strtolower( $email ) || strtolower( (string) $ticket['attendee_email'] ) === strtolower( $email );
				if ( ! $mine || ( '' === (string) $ticket['attendee_name'] && '' === (string) $ticket['attendee_email'] ) ) {
					continue;
				}
				$rows[]  = array(
					/* translators: %s: ticket code */
					'name'  => sprintf( __( 'Ticket %s attendee', 'planit-event-tickets' ), $ticket['ticket_code'] ),
					'value' => trim( $ticket['attendee_name'] . ' ' . $ticket['attendee_email'] ),
				);
				$answers = json_decode( (string) $ticket['answers_json'], true );
				if ( is_array( $answers ) && ! empty( $answers ) ) {
					$type   = TWTK_Ticket_Types::get( (int) $ticket['ticket_type_id'] );
					$set_id = $type ? (int) $type['question_set_id'] : 0;
					foreach ( TWTK_Questions::describe_answers( $set_id, $answers ) as $label => $value ) {
						$rows[] = array(
							'name'  => (string) $label,
							'value' => (string) $value,
						);
					}
				}
			}
			foreach ( TWTK_Waivers::for_order( $order_id ) as $rec ) {
				$rows[] = array(
					'name'  => __( 'Waiver accepted', 'planit-event-tickets' ),
					'value' => sprintf(
						/* translators: 1: waiver title, 2: version, 3: time, 4: typed name */
						__( '%1$s (version %2$d) at %3$s UTC, signed as "%4$s"', 'planit-event-tickets' ),
						(string) $rec['waiver_title'],
						(int) $rec['version'],
						(string) $rec['accepted_gmt'],
						(string) $rec['typed_name']
					),
				);
			}
			$data[] = array(
				'group_id'          => 'planit-event-tickets-orders',
				'group_label'       => __( 'Ticket orders', 'planit-event-tickets' ),
				'group_description' => __( 'Tickets bought for or by this person.', 'planit-event-tickets' ),
				'item_id'           => 'twtk-order-' . $order_id,
				'data'              => $rows,
			);
		}
		return array(
			'data' => $data,
			'done' => ! $batch['more'],
		);
	}

	/**
	 * Eraser callback: anonymise identity, keep money (R-090).
	 *
	 * @param string $email Email address.
	 * @param int    $page  1-based page. Erasing shrinks the match set, so page 1 is always re-read.
	 * @return array{items_removed:bool,items_retained:bool,messages:string[],done:bool}
	 */
	public static function erase( $email, $page = 1 ) {
		global $wpdb;
		$email   = sanitize_email( $email );
		$removed = false;
		$kept    = false;
		if ( '' === $email ) {
			return array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			);
		}
		unset( $page ); // Anonymised rows no longer match, so every call reads the first batch.
		$batch = self::order_ids_for( $email, 1 );
		foreach ( $batch['ids'] as $order_id ) {
			$order = TWTK_Orders::get( $order_id );
			if ( ! $order ) {
				continue;
			}
			$is_buyer = strtolower( (string) $order['buyer_email'] ) === strtolower( $email );
			if ( $is_buyer ) {
				self::anonymise_order( $order_id );
				$removed = true;
				if ( (int) $order['total_minor'] > 0 ) {
					$kept = true;
				}
			} else {
				// Only a named attendee on someone else's order: blank just their own tickets.
				$tickets = esc_sql( TWTK_DB::table( 'tickets' ) );
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE {$tickets} SET attendee_name = %s, attendee_email = '', answers_json = NULL WHERE order_id = %d AND attendee_email = %s",
						self::ERASED_NAME,
						$order_id,
						$email
					)
				);
				$removed = $removed || $wpdb->rows_affected > 0;
			}
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => $kept,
			'messages'       => $kept ? array( __( 'Order amounts and payment references were kept for accounting; the person\'s identity was removed from them.', 'planit-event-tickets' ) ) : array(),
			'done'           => ! $batch['more'],
		);
	}

	/**
	 * Exporter callback for applications (vendor and sponsor spaces).
	 *
	 * @param string $email Email address.
	 * @param int    $page  1-based page (all of a person's applications fit in one page).
	 * @return array{data:array<int,array<string,mixed>>,done:bool}
	 */
	public static function export_applications( $email, $page = 1 ) {
		global $wpdb;
		unset( $page );
		$email = sanitize_email( $email );
		$data  = array();
		if ( '' === $email ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		$table = esc_sql( TWTK_DB::table( 'applications' ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE buyer_email = %s ORDER BY id ASC LIMIT 200", strtolower( $email ) ), ARRAY_A );
		foreach ( (array) $rows as $app ) {
			$type   = TWTK_Ticket_Types::get( (int) $app['ticket_type_id'] );
			$data[] = array(
				'group_id'    => 'planit-event-tickets-applications',
				'group_label' => __( 'Ticket applications', 'planit-event-tickets' ),
				'item_id'     => 'twtk-application-' . (int) $app['id'],
				'data'        => array(
					array(
						'name'  => __( 'Event', 'planit-event-tickets' ),
						'value' => get_the_title( (int) $app['event_id'] ),
					),
					array(
						'name'  => __( 'Requested', 'planit-event-tickets' ),
						'value' => (int) $app['qty'] . ' x ' . ( $type ? (string) $type['name'] : '' ),
					),
					array(
						'name'  => __( 'Name', 'planit-event-tickets' ),
						'value' => (string) $app['buyer_name'],
					),
					array(
						'name'  => __( 'Email', 'planit-event-tickets' ),
						'value' => (string) $app['buyer_email'],
					),
					array(
						'name'  => __( 'Phone', 'planit-event-tickets' ),
						'value' => (string) $app['buyer_phone'],
					),
					array(
						'name'  => __( 'Organisation', 'planit-event-tickets' ),
						'value' => (string) $app['organization'],
					),
					array(
						'name'  => __( 'Message', 'planit-event-tickets' ),
						'value' => (string) $app['message'],
					),
					array(
						'name'  => __( 'Status', 'planit-event-tickets' ),
						'value' => (string) $app['status'],
					),
					array(
						'name'  => __( 'Received (UTC)', 'planit-event-tickets' ),
						'value' => (string) $app['created_gmt'],
					),
				),
			);
		}
		return array(
			'data' => $data,
			'done' => true,
		);
	}

	/**
	 * Eraser callback for applications: remove identity, keep the decision record.
	 *
	 * @param string $email Email address.
	 * @param int    $page  1-based page.
	 * @return array{items_removed:bool,items_retained:bool,messages:string[],done:bool}
	 */
	public static function erase_applications( $email, $page = 1 ) {
		global $wpdb;
		unset( $page );
		$email = sanitize_email( $email );
		if ( '' === $email ) {
			return array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			);
		}
		$table = esc_sql( TWTK_DB::table( 'applications' ) );
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET buyer_name = %s, buyer_email = '', buyer_phone = '', organization = '', message = NULL, ip_hash = '' WHERE buyer_email = %s",
				self::ERASED_NAME,
				strtolower( $email )
			)
		);
		return array(
			'items_removed'  => $wpdb->rows_affected > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}

	/**
	 * Remove identity from one order and everything under it. Amounts, currency, status, gateway IDs, refunds
	 * and the check-in log (no personal data) stay.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public static function anonymise_order( $order_id ) {
		global $wpdb;
		$order_id = (int) $order_id;
		$wpdb->update(
			TWTK_DB::table( 'orders' ),
			array(
				'buyer_name'  => self::ERASED_NAME,
				'buyer_email' => '',
				'buyer_phone' => '',
				'ip_hash'     => '',
			),
			array( 'id' => $order_id )
		);
		$orders      = esc_sql( TWTK_DB::table( 'orders' ) );
		$tickets     = esc_sql( TWTK_DB::table( 'tickets' ) );
		$acceptances = esc_sql( TWTK_DB::table( 'acceptances' ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$orders} SET answers_json = NULL WHERE id = %d", $order_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; name escaped above; value bound.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$tickets} SET attendee_name = %s, attendee_email = %s, answers_json = NULL WHERE order_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name escaped above; values bound.
				self::ERASED_NAME,
				'',
				$order_id
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$acceptances} SET typed_name = '', ip_value = '', user_agent_hash = '' WHERE order_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name escaped above; value bound.
				$order_id
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		TWTK_Orders::add_event( $order_id, 'erased', __( 'Personal data erased on request. Amounts and payment references kept.', 'planit-event-tickets' ), 0 );
	}

	/**
	 * Blank attendee answers and waiver identity details N days after an event (R-092).
	 *
	 * @param int|null $now   Timestamp (tests).
	 * @param int      $limit Events per run.
	 * @return int Events processed.
	 */
	public static function run_retention( $now = null, $limit = 20 ) {
		global $wpdb;
		$days = (int) TWTK_Settings::get( 'retention_days', 0 );
		if ( $days <= 0 ) {
			return 0;
		}
		$now         = null === $now ? time() : (int) $now;
		$cutoff      = wp_date( 'Y-m-d', $now - $days * DAY_IN_SECONDS );
		$ids         = get_posts(
			array(
				'post_type'      => 'twec_event',
				'post_status'    => array( 'publish', 'private', 'draft', 'future' ),
				'posts_per_page' => max( 1, (int) $limit ),
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Small, capped, hourly query.
					'relation' => 'AND',
					array(
						'key'     => self::RETENTION_FLAG,
						'compare' => 'NOT EXISTS',
					),
					array(
						'relation' => 'OR',
						array(
							'key'     => '_twec_event_end_date',
							'value'   => $cutoff,
							'compare' => '<',
							'type'    => 'DATE',
						),
						array(
							'relation' => 'AND',
							array(
								'key'     => '_twec_event_start_date',
								'value'   => $cutoff,
								'compare' => '<',
								'type'    => 'DATE',
							),
							array(
								'relation' => 'OR',
								array(
									'key'     => '_twec_event_end_date',
									'compare' => 'NOT EXISTS',
								),
								array(
									'key'     => '_twec_event_end_date',
									'value'   => '',
									'compare' => '=',
								),
							),
						),
					),
				),
			)
		);
		$done        = 0;
		$tickets     = esc_sql( TWTK_DB::table( 'tickets' ) );
		$orders      = esc_sql( TWTK_DB::table( 'orders' ) );
		$acceptances = esc_sql( TWTK_DB::table( 'acceptances' ) );
		foreach ( (array) $ids as $event_id ) {
			$event_id = (int) $event_id;
			$wpdb->query( $wpdb->prepare( "UPDATE {$tickets} SET answers_json = NULL WHERE event_id = %d AND answers_json IS NOT NULL", $event_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; name escaped above; value bound.
			$wpdb->query( $wpdb->prepare( "UPDATE {$orders} SET answers_json = NULL WHERE event_id = %d AND answers_json IS NOT NULL", $event_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; name escaped above; value bound.
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$acceptances} SET typed_name = '', ip_value = '', user_agent_hash = '' WHERE order_id IN ( SELECT id FROM {$orders} WHERE event_id = %d )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names escaped above; value bound.
					$event_id
				)
			); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
			update_post_meta( $event_id, self::RETENTION_FLAG, 'yes' );
			++$done;
		}
		return $done;
	}
}
