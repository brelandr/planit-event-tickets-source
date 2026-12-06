<?php
/**
 * Minimal WordPress function stubs for unit tests.
 *
 * @package PlanIt_Event_Tickets
 */

$GLOBALS['twtk_test_options'] = array();
$GLOBALS['twtk_test_filters'] = array();
$GLOBALS['twtk_test_actions'] = array();
$GLOBALS['twtk_test_mails']   = array();

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public $errors = array();
		public $error_data = array();
		public function __construct( $code = '', $message = '', $data = '' ) {
			if ( '' !== $code ) {
				$this->errors[ $code ][] = $message;
				if ( '' !== $data ) {
					$this->error_data[ $code ] = $data;
				}
			}
		}
		public function add( $code, $message, $data = '' ) {
			$this->errors[ $code ][] = $message;
			if ( '' !== $data ) {
				$this->error_data[ $code ] = $data;
			}
		}
		public function add_data( $data, $code = '' ) {
			$this->error_data[ '' === $code ? (string) key( $this->errors ) : $code ] = $data;
		}
		public function has_errors() {
			return ! empty( $this->errors );
		}
		public function get_error_code() {
			return (string) key( $this->errors );
		}
		public function get_error_message() {
			$all = $this->get_error_messages();
			return $all ? $all[0] : '';
		}
		public function get_error_data( $code = '' ) {
			$code = '' === $code ? (string) key( $this->errors ) : $code;
			return isset( $this->error_data[ $code ] ) ? $this->error_data[ $code ] : null;
		}
		public function get_error_codes() {
			return array_keys( $this->errors );
		}
		public function get_error_messages() {
			$out = array();
			foreach ( $this->errors as $messages ) {
				$out = array_merge( $out, $messages );
			}
			return $out;
		}
	}
}

function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}
function __( $text ) {
	return $text;
}
function esc_html__( $text ) {
	return $text;
}
function _n( $single, $plural, $number ) {
	return 1 === (int) $number ? $single : $plural;
}
function apply_filters( $hook, $value ) {
	if ( isset( $GLOBALS['twtk_test_filters'][ $hook ] ) ) {
		$args = func_get_args();
		array_shift( $args );
		foreach ( $GLOBALS['twtk_test_filters'][ $hook ] as $callback ) {
			$args[0] = $callback( ...$args );
		}
		return $args[0];
	}
	return $value;
}
function add_filter( $hook, $callback ) {
	$GLOBALS['twtk_test_filters'][ $hook ][] = $callback;
}
function add_action() {}
function do_action( $hook ) {
	$GLOBALS['twtk_test_actions'][] = $hook;
}
function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['twtk_test_options'] ) ? $GLOBALS['twtk_test_options'][ $name ] : $default;
}
function update_option( $name, $value ) {
	$GLOBALS['twtk_test_options'][ $name ] = $value;
	return true;
}
function add_option( $name, $value ) {
	if ( ! array_key_exists( $name, $GLOBALS['twtk_test_options'] ) ) {
		$GLOBALS['twtk_test_options'][ $name ] = $value;
	}
	return true;
}
function get_transient() {
	return false;
}
function set_transient() {
	return true;
}
function wp_salt() {
	return 'test-salt';
}
function wp_unslash( $value ) {
	return is_string( $value ) ? stripslashes( $value ) : $value;
}
function sanitize_text_field( $value ) {
	return trim( wp_strip_all_tags( (string) $value ) );
}
function sanitize_key( $value ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}
function sanitize_email( $value ) {
	return trim( (string) $value );
}
function is_email( $value ) {
	return false !== filter_var( $value, FILTER_VALIDATE_EMAIL ) ? $value : false;
}
function wp_strip_all_tags( $value ) {
	return strip_tags( (string) $value );
}
function wp_kses_post( $value ) {
	return (string) $value;
}
function sanitize_textarea_field( $value ) {
	return trim( strip_tags( (string) $value ) );
}
function wp_kses( $value ) {
	return (string) $value;
}
function get_post( $id ) {
	return isset( $GLOBALS['twtk_test_posts'][ (int) $id ] ) ? $GLOBALS['twtk_test_posts'][ (int) $id ] : null;
}
function current_user_can() {
	return false;
}
function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}
function wp_kses_allowed_html() {
	return array( 'p' => array() );
}
function get_post_meta( $post_id, $key = '', $single = false ) {
	$store = isset( $GLOBALS['twtk_test_post_meta'] ) ? $GLOBALS['twtk_test_post_meta'] : array();
	return isset( $store[ (int) $post_id ][ $key ] ) ? $store[ (int) $post_id ][ $key ] : '';
}
function get_userdata() {
	return false;
}
function has_block( $name, $content ) {
	// Same answer as core for block comments: "<!-- wp:name " or "<!-- wp:name -->".
	return (bool) preg_match( '/<!-- wp:' . preg_quote( $name, '/' ) . '[ \/\-]/', (string) $content );
}
function esc_sql( $data ) {
	return $data;
}
function absint( $value ) {
	return abs( (int) $value );
}
function wp_json_encode( $value ) {
	return json_encode( $value );
}
function get_current_user_id() {
	return 0;
}
function wp_timezone() {
	return new DateTimeZone( 'UTC' );
}
function wp_generate_password( $length = 12 ) {
	$chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
	$out   = '';
	for ( $i = 0; $i < $length; $i++ ) {
		$out .= $chars[ random_int( 0, strlen( $chars ) - 1 ) ];
	}
	return $out;
}
function get_the_title( $id ) {
	if ( isset( $GLOBALS['twtk_test_posts'][ (int) $id ] ) && '' !== $GLOBALS['twtk_test_posts'][ (int) $id ]->post_title ) {
		return $GLOBALS['twtk_test_posts'][ (int) $id ]->post_title;
	}
	return 'Event ' . (int) $id;
}
function get_permalink( $id ) {
	return 'https://example.test/event-' . (int) $id . '/';
}
function add_query_arg( $key, $value = null, $url = null ) {
	if ( is_array( $key ) ) {
		$url  = (string) $value;
		$args = $key;
	} else {
		$args = array( $key => $value );
	}
	$sep = false === strpos( (string) $url, '?' ) ? '?' : '&';
	return $url . $sep . http_build_query( $args );
}
function rest_url( $path = '' ) {
	return 'https://example.test/wp-json/' . ltrim( (string) $path, '/' );
}
function home_url( $path = '' ) {
	return 'https://example.test' . $path;
}
function wp_cache_delete() {}
function wp_mail( $to, $subject, $message = '' ) {
	if ( ! empty( $GLOBALS['twtk_test_mail_fail'] ) ) {
		--$GLOBALS['twtk_test_mail_fail'];
		$GLOBALS['twtk_test_mail_attempts'] = 1 + (int) ( $GLOBALS['twtk_test_mail_attempts'] ?? 0 );
		return false;
	}
	$GLOBALS['twtk_test_mail_attempts'] = 1 + (int) ( $GLOBALS['twtk_test_mail_attempts'] ?? 0 );
	$GLOBALS['twtk_test_mails'][] = array(
		'to'      => $to,
		'subject' => $subject,
		'message' => $message,
	);
	return true;
}
function admin_url( $path = '' ) {
	return 'https://example.test/wp-admin/' . $path;
}
function wp_date( $format, $timestamp = null ) {
	return gmdate( $format, null === $timestamp ? time() : $timestamp );
}
function wp_timezone_string() {
	return 'UTC';
}
function update_post_meta( $post_id, $key, $value ) {
	$GLOBALS['twtk_test_post_meta'][ (int) $post_id ][ $key ] = $value;
	return true;
}

/**
 * dbDelta stand-in: run the CREATE TABLE statements directly.
 *
 * @param string|string[] $queries Statements.
 * @return void
 */
function dbDelta( $queries ) {
	global $wpdb;
	foreach ( (array) $queries as $query ) {
		if ( false === $wpdb->raw( $query ) ) {
			throw new RuntimeException( 'Schema error (' . $wpdb->last_error . ') in: ' . substr( $query, 0, 80 ) );
		}
	}
}

if ( ! function_exists( 'sanitize_title' ) ) {
	function sanitize_title( $value ) {
		return trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $value ) ), '-' );
	}
}
if ( ! function_exists( 'sanitize_file_name' ) ) {
	function sanitize_file_name( $value ) {
		return preg_replace( '/[^A-Za-z0-9._-]+/', '-', (string) $value );
	}
}

if ( ! function_exists( 'get_posts' ) ) {
	/**
	 * Returns the IDs a test put in $GLOBALS['twtk_test_get_posts'], else looks in the in-memory post store
	 * (by `meta_key`/`meta_value`, or by `post_type` and `title`).
	 *
	 * @param array<string,mixed> $args Query args.
	 * @return array<int,int>
	 */
	function get_posts( $args = array() ) {
		if ( isset( $GLOBALS['twtk_test_get_posts'] ) ) {
			return $GLOBALS['twtk_test_get_posts'];
		}
		$found = array();
		foreach ( isset( $GLOBALS['twtk_test_posts'] ) ? $GLOBALS['twtk_test_posts'] : array() as $id => $post ) {
			if ( isset( $args['post_type'] ) && $post->post_type !== $args['post_type'] ) {
				continue;
			}
			if ( isset( $args['title'] ) && $post->post_title !== $args['title'] ) {
				continue;
			}
			if ( isset( $args['meta_key'] ) ) {
				$have = isset( $GLOBALS['twtk_test_post_meta'][ $id ][ $args['meta_key'] ] ) ? $GLOBALS['twtk_test_post_meta'][ $id ][ $args['meta_key'] ] : null;
				if ( (string) $have !== (string) $args['meta_value'] ) {
					continue;
				}
			}
			$found[] = (int) $id;
		}
		return $found;
	}
}

function wp_slash( $value ) {
	return $value;
}
function wp_insert_post( $postarr ) {
	$id = isset( $GLOBALS['twtk_test_next_post'] ) ? (int) $GLOBALS['twtk_test_next_post'] + 1 : 1000;
	$GLOBALS['twtk_test_next_post'] = $id;
	$post                           = (object) array_merge(
		array(
			'ID'           => $id,
			'post_type'    => 'post',
			'post_title'   => '',
			'post_content' => '',
			'post_status'  => 'draft',
		),
		$postarr
	);
	$post->ID                       = $id;
	$GLOBALS['twtk_test_posts'][ $id ] = $post;
	return $id;
}
function wp_update_post( $postarr ) {
	$id = (int) $postarr['ID'];
	if ( ! isset( $GLOBALS['twtk_test_posts'][ $id ] ) ) {
		return 0;
	}
	foreach ( $postarr as $key => $value ) {
		$GLOBALS['twtk_test_posts'][ $id ]->$key = $value;
	}
	return $id;
}

if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $value ) {
		return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' );
	}
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $value ) {
		return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' );
	}
}
if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $value ) {
		return (string) $value;
	}
}
if ( ! function_exists( 'wpautop' ) ) {
	function wpautop( $value ) {
		return '<p>' . str_replace( "\n", '<br>', (string) $value ) . '</p>';
	}
}
if ( ! function_exists( 'esc_html_e' ) ) {
	function esc_html_e( $text ) {
		echo esc_html( $text );
	}
}
if ( ! function_exists( 'get_bloginfo' ) ) {
	function get_bloginfo( $show = '' ) {
		return 'Test Site';
	}
}
if ( ! function_exists( 'number_format_i18n' ) ) {
	function number_format_i18n( $number ) {
		return number_format( (float) $number );
	}
}
if ( ! function_exists( 'remove_action' ) ) {
	function remove_action() {
		return true;
	}
}
