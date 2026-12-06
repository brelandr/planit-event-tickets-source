<?php
/**
 * Waivers and acceptance records (SPEC §9).
 *
 * Waiver rows are immutable: an edit inserts a new version row in the same family. Acceptance rows are
 * insert-only. This class deliberately has no update or delete method for either table.
 *
 * @package PlanIt_Event_Tickets
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin-owned custom tables; table names from $wpdb->prefix, values prepared.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Versioned waivers and the immutable record of who accepted what.
 */
class TWTK_Waivers {

	const EVENT_META = '_twtk_default_waiver_id';

	/**
	 * Hash of a waiver's content: body plus the attached file, if any.
	 *
	 * @param string $body_html      Waiver body.
	 * @param int    $attachment_id  Optional PDF attachment ID.
	 * @return string SHA-256 hex.
	 */
	public static function content_hash( $body_html, $attachment_id = 0 ) {
		$file_hash     = '';
		$attachment_id = (int) $attachment_id;
		if ( $attachment_id > 0 && function_exists( 'get_attached_file' ) ) {
			$path = get_attached_file( $attachment_id );
			if ( is_string( $path ) && '' !== $path && is_readable( $path ) ) {
				$file_hash = (string) hash_file( 'sha256', $path );
			}
		}
		return hash( 'sha256', (string) wp_json_encode( array( (string) $body_html, $attachment_id, $file_hash ) ) );
	}

	/**
	 * Allowed HTML for waiver text.
	 *
	 * @return array<string,array<string,bool>>
	 */
	public static function allowed_html() {
		return wp_kses_allowed_html( 'post' );
	}

	/**
	 * One waiver row by ID.
	 *
	 * @param int $id Waiver row ID.
	 * @return array<string,mixed>|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$id = (int) $id;
		if ( $id < 1 ) {
			return null;
		}
		$table = esc_sql( TWTK_DB::table( 'waivers' ) );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * The newest version in the family of the given row.
	 *
	 * @param int $id Any row ID in the family.
	 * @return array<string,mixed>|null
	 */
	public static function current( $id ) {
		global $wpdb;
		$row = self::get( $id );
		if ( ! $row ) {
			return null;
		}
		$family = (int) $row['family_id'] > 0 ? (int) $row['family_id'] : (int) $row['id'];
		$table  = esc_sql( TWTK_DB::table( 'waivers' ) );
		$latest = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE family_id = %d ORDER BY version DESC, id DESC LIMIT 1", $family ), ARRAY_A );
		return is_array( $latest ) ? $latest : $row;
	}

	/**
	 * Newest version of every waiver family.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function all_current() {
		global $wpdb;
		$table = esc_sql( TWTK_DB::table( 'waivers' ) );
		$rows  = $wpdb->get_results(
			"SELECT w.* FROM {$table} w
			INNER JOIN ( SELECT family_id, MAX(version) AS v FROM {$table} GROUP BY family_id ) m
			ON m.family_id = w.family_id AND m.v = w.version
			ORDER BY w.title ASC LIMIT 500",
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Every version of a family, newest first.
	 *
	 * @param int $family_id Family ID.
	 * @return array<int,array<string,mixed>>
	 */
	public static function versions( $family_id ) {
		global $wpdb;
		$table = esc_sql( TWTK_DB::table( 'waivers' ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE family_id = %d ORDER BY version DESC", (int) $family_id ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Create a waiver (version 1) or, when $family_id is given, a new version of that waiver.
	 *
	 * An edit that changes nothing returns the existing newest row instead of creating a duplicate version.
	 *
	 * @param array<string,mixed> $data      title, body_html, attachment_id, checkbox_label, per_ticket, require_name.
	 * @param int                 $family_id Family to revise (0 for a new waiver).
	 * @return int|WP_Error New (or unchanged newest) row ID.
	 */
	public static function save( array $data, $family_id = 0 ) {
		global $wpdb;
		$title = isset( $data['title'] ) ? sanitize_text_field( (string) $data['title'] ) : '';
		if ( '' === $title ) {
			return new WP_Error( 'twtk_title', __( 'Please give the waiver a title.', 'planit-event-tickets' ) );
		}
		$body          = isset( $data['body_html'] ) ? wp_kses( (string) $data['body_html'], self::allowed_html() ) : '';
		$attachment_id = isset( $data['attachment_id'] ) ? absint( $data['attachment_id'] ) : 0;
		if ( '' === trim( wp_strip_all_tags( $body ) ) && 0 === $attachment_id ) {
			return new WP_Error( 'twtk_body', __( 'Add the waiver text, a PDF, or both.', 'planit-event-tickets' ) );
		}
		$label        = isset( $data['checkbox_label'] ) ? sanitize_text_field( (string) $data['checkbox_label'] ) : '';
		$per_ticket   = empty( $data['per_ticket'] ) ? 0 : 1;
		$require_name = empty( $data['require_name'] ) ? 0 : 1;
		$hash         = self::content_hash( $body, $attachment_id );
		$table        = esc_sql( TWTK_DB::table( 'waivers' ) );
		$family_id    = (int) $family_id;

		$version = 1;
		if ( $family_id > 0 ) {
			$latest = self::current( $family_id );
			if ( ! $latest ) {
				return new WP_Error( 'twtk_missing', __( 'That waiver no longer exists.', 'planit-event-tickets' ) );
			}
			$unchanged = (string) $latest['content_hash'] === $hash
				&& (string) $latest['title'] === $title
				&& (string) $latest['checkbox_label'] === $label
				&& (int) $latest['per_ticket'] === $per_ticket
				&& (int) $latest['require_name'] === $require_name;
			if ( $unchanged ) {
				return (int) $latest['id'];
			}
			$version   = (int) $latest['version'] + 1;
			$family_id = (int) $latest['family_id'] > 0 ? (int) $latest['family_id'] : (int) $latest['id'];
		}

		$ok = $wpdb->insert(
			$table,
			array(
				'family_id'      => $family_id,
				'title'          => substr( $title, 0, 190 ),
				'body_html'      => $body,
				'attachment_id'  => $attachment_id,
				'checkbox_label' => substr( $label, 0, 255 ),
				'content_hash'   => $hash,
				'version'        => $version,
				'per_ticket'     => $per_ticket,
				'require_name'   => $require_name,
				'created_gmt'    => TWTK_DB::now_gmt(),
			)
		);
		if ( false === $ok ) {
			return new WP_Error( 'twtk_db', __( 'Could not save the waiver.', 'planit-event-tickets' ) );
		}
		$id = (int) $wpdb->insert_id;
		if ( 0 === $family_id ) {
			$wpdb->update( $table, array( 'family_id' => $id ), array( 'id' => $id ) );
		}
		return $id;
	}

	/**
	 * Number of acceptances recorded against a family (any version).
	 *
	 * @param int $family_id Family ID.
	 * @return int
	 */
	public static function acceptance_count( $family_id ) {
		global $wpdb;
		$w = esc_sql( TWTK_DB::table( 'waivers' ) );
		$a = esc_sql( TWTK_DB::table( 'acceptances' ) );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$a} a INNER JOIN {$w} w ON w.id = a.waiver_id WHERE w.family_id = %d", (int) $family_id ) );
	}

	/**
	 * Waivers that apply to a cart, keyed by the current waiver row ID.
	 *
	 * A ticket type's own waiver wins over the event default. Waivers attach to people (ticket lines), so a
	 * cart of add-ons only never needs one.
	 *
	 * @param int                            $event_id Event ID.
	 * @param array<int,array<string,mixed>> $lines    Cart lines (type, qty, ...).
	 * @return array<int,array{waiver:array<string,mixed>,per_ticket:bool,type_ids:int[]}>
	 */
	public static function required_for_cart( $event_id, array $lines ) {
		$default_id = (int) get_post_meta( (int) $event_id, self::EVENT_META, true );
		$out        = array();
		foreach ( $lines as $type_id => $line ) {
			if ( 'ticket' !== ( $line['type']['kind'] ?? 'ticket' ) ) {
				continue;
			}
			$waiver_id = isset( $line['type']['waiver_id'] ) ? (int) $line['type']['waiver_id'] : 0;
			if ( $waiver_id < 1 ) {
				$waiver_id = $default_id;
			}
			if ( $waiver_id < 1 ) {
				continue;
			}
			$waiver = self::current( $waiver_id );
			if ( ! $waiver ) {
				continue;
			}
			$wid = (int) $waiver['id'];
			if ( ! isset( $out[ $wid ] ) ) {
				$out[ $wid ] = array(
					'waiver'     => $waiver,
					'per_ticket' => ! empty( $waiver['per_ticket'] ),
					'type_ids'   => array(),
				);
			}
			$out[ $wid ]['type_ids'][] = (int) $type_id;
		}
		return $out;
	}

	/**
	 * Check the posted acceptances for a cart.
	 *
	 * @param array<int,array{waiver:array<string,mixed>,per_ticket:bool,type_ids:int[]}> $required Result of required_for_cart().
	 * @param array<int,array<string,mixed>>                                              $lines    Cart lines.
	 * @param array<string,mixed>                                                         $input    Raw checkout input (waivers, waiver_names, attendees).
	 * @param WP_Error                                                                    $errors   Collects problems.
	 * @return array<int,array<string,mixed>> Acceptance records to store after the order exists.
	 */
	public static function validate_acceptances( array $required, array $lines, array $input, WP_Error $errors ) {
		$records = array();
		$given   = isset( $input['waivers'] ) && is_array( $input['waivers'] ) ? $input['waivers'] : array();
		$names   = isset( $input['waiver_names'] ) && is_array( $input['waiver_names'] ) ? $input['waiver_names'] : array();
		$people  = isset( $input['attendees'] ) && is_array( $input['attendees'] ) ? $input['attendees'] : array();

		foreach ( $required as $wid => $need ) {
			$waiver = $need['waiver'];
			$title  = (string) $waiver['title'];

			if ( ! $need['per_ticket'] ) {
				$accepted = ! empty( $given[ $wid ] ) && in_array( strtolower( (string) $given[ $wid ] ), array( '1', 'on', 'yes', 'true' ), true );
				$typed    = self::clean_typed_name( isset( $names[ $wid ] ) ? $names[ $wid ] : '' );
				if ( ! $accepted ) {
					$errors->add(
						'twtk_waiver_' . $wid,
						sprintf(
							/* translators: %s: waiver title */
							__( 'Please read and accept "%s" to continue.', 'planit-event-tickets' ),
							$title
						)
					);
					continue;
				}
				if ( ! empty( $waiver['require_name'] ) && '' === $typed ) {
					$errors->add(
						'twtk_waiver_name_' . $wid,
						sprintf(
							/* translators: %s: waiver title */
							__( 'Please type your full name to sign "%s".', 'planit-event-tickets' ),
							$title
						)
					);
					continue;
				}
				$records[] = array(
					'waiver'     => $waiver,
					'type_id'    => 0,
					'index'      => null,
					'typed_name' => $typed,
				);
				continue;
			}

			foreach ( $need['type_ids'] as $type_id ) {
				$qty  = (int) $lines[ $type_id ]['qty'];
				$rows = isset( $people[ $type_id ] ) && is_array( $people[ $type_id ] ) ? array_values( $people[ $type_id ] ) : array();
				for ( $i = 0; $i < $qty; $i++ ) {
					$row      = isset( $rows[ $i ] ) && is_array( $rows[ $i ] ) ? $rows[ $i ] : array();
					$flag     = isset( $row['waivers'][ $wid ] ) ? strtolower( (string) $row['waivers'][ $wid ] ) : '';
					$accepted = in_array( $flag, array( '1', 'on', 'yes', 'true' ), true );
					$typed    = self::clean_typed_name( isset( $row['waiver_names'][ $wid ] ) ? $row['waiver_names'][ $wid ] : '' );
					$who      = sprintf(
						/* translators: 1: ticket name, 2: ticket number */
						__( '%1$s, ticket %2$d', 'planit-event-tickets' ),
						$lines[ $type_id ]['type']['name'],
						$i + 1
					);
					if ( ! $accepted ) {
						$errors->add(
							'twtk_waiver_' . $wid . '_' . $type_id . '_' . $i,
							sprintf(
								/* translators: 1: ticket label, 2: waiver title */
								__( '%1$s: please accept "%2$s".', 'planit-event-tickets' ),
								$who,
								$title
							)
						);
						continue;
					}
					if ( ! empty( $waiver['require_name'] ) && '' === $typed ) {
						$errors->add(
							'twtk_waiver_name_' . $wid . '_' . $type_id . '_' . $i,
							sprintf(
								/* translators: 1: ticket label, 2: waiver title */
								__( '%1$s: please type a full name to sign "%2$s".', 'planit-event-tickets' ),
								$who,
								$title
							)
						);
						continue;
					}
					$records[] = array(
						'waiver'     => $waiver,
						'type_id'    => (int) $type_id,
						'index'      => $i,
						'typed_name' => $typed,
					);
				}
			}
		}
		return $records;
	}

	/**
	 * Clean a typed signature.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private static function clean_typed_name( $value ) {
		$name = is_scalar( $value ) ? trim( sanitize_text_field( (string) $value ) ) : '';
		$len  = function_exists( 'mb_strlen' ) ? mb_strlen( $name ) : strlen( $name );
		if ( $len < 2 ) {
			return '';
		}
		return function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 190 ) : substr( $name, 0, 190 );
	}

	/**
	 * Store acceptance records for a freshly created order (insert-only).
	 *
	 * @param int                            $order_id Order ID.
	 * @param array<int,array<string,mixed>> $records  From validate_acceptances().
	 * @param array<int,array<string,mixed>> $lines    Cart lines in the order they were passed to TWTK_Orders::create().
	 * @return int Number of rows stored.
	 */
	public static function record_for_order( $order_id, array $records, array $lines ) {
		global $wpdb;
		if ( empty( $records ) ) {
			return 0;
		}

		// Ticket IDs follow the line order, then unit order within each line.
		$tickets = TWTK_Tickets::get_by_order( $order_id );
		$map     = array();
		$cursor  = 0;
		foreach ( array_values( $lines ) as $line ) {
			$type_id = (int) $line['type']['id'];
			for ( $i = 0; $i < (int) $line['qty']; $i++ ) {
				if ( isset( $tickets[ $cursor ] ) ) {
					$map[ $type_id . ':' . $i ] = (int) $tickets[ $cursor ]['id'];
				}
				++$cursor;
			}
		}

		$user_agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		$ua_hash    = hash_hmac( 'sha256', $user_agent, wp_salt( 'auth' ) );
		$ip_value   = TWTK_Guard::ip_for_storage();
		$table      = esc_sql( TWTK_DB::table( 'acceptances' ) );
		$stored     = 0;

		foreach ( $records as $record ) {
			$waiver    = $record['waiver'];
			$ticket_id = null;
			if ( null !== $record['index'] ) {
				$key       = (int) $record['type_id'] . ':' . (int) $record['index'];
				$ticket_id = isset( $map[ $key ] ) ? $map[ $key ] : null;
			}
			$ok = $wpdb->insert(
				$table,
				array(
					'order_id'        => (int) $order_id,
					'ticket_id'       => $ticket_id,
					'waiver_id'       => (int) $waiver['id'],
					'content_hash'    => (string) $waiver['content_hash'],
					'version'         => (int) $waiver['version'],
					'accepted_gmt'    => TWTK_DB::now_gmt(),
					'typed_name'      => (string) $record['typed_name'],
					'ip_value'        => $ip_value,
					'user_agent_hash' => $ua_hash,
				)
			);
			if ( false !== $ok ) {
				++$stored;
			}
		}
		return $stored;
	}

	/**
	 * Acceptance records of an order, oldest first, joined to the waiver title.
	 *
	 * @param int $order_id Order ID.
	 * @return array<int,array<string,mixed>>
	 */
	public static function for_order( $order_id ) {
		global $wpdb;
		$a    = esc_sql( TWTK_DB::table( 'acceptances' ) );
		$w    = esc_sql( TWTK_DB::table( 'waivers' ) );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.*, w.title AS waiver_title FROM {$a} a LEFT JOIN {$w} w ON w.id = a.waiver_id WHERE a.order_id = %d ORDER BY a.id ASC",
				(int) $order_id
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Public URL of a waiver's attached PDF, or empty.
	 *
	 * @param array<string,mixed> $waiver Waiver row.
	 * @return string
	 */
	public static function attachment_url( array $waiver ) {
		$id = isset( $waiver['attachment_id'] ) ? (int) $waiver['attachment_id'] : 0;
		if ( $id < 1 ) {
			return '';
		}
		$url = wp_get_attachment_url( $id );
		return is_string( $url ) ? $url : '';
	}
}
