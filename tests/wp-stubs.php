<?php
/**
 * Minimal WordPress stubs so the EvolutionCache test harness runs anywhere:
 *   php tests/run-tests.php
 * No database, no web server. Paths are derived from this file's location.
 *
 * @package EvolutionCache
 */

// phpcs:ignoreFile

error_reporting( E_ALL );

$fc_root = dirname( __DIR__ );                       // repo root (= plugin root)
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', $fc_root . '/tests/tmp/wp/' );
}
if ( ! defined( 'WP_CONTENT_DIR' ) ) {
	define( 'WP_CONTENT_DIR', $fc_root . '/tests/tmp/wp/wp-content' );
}
@mkdir( WP_CONTENT_DIR, 0777, true );
@mkdir( ABSPATH, 0777, true );

function absint( $v ) { return abs( (int) $v ); }
function sanitize_textarea_field( $v ) {
	// Emulate WP core stripping %xx octets & HTML tags just like real sanitize_textarea_field().
	$s = strip_tags( (string) $v );
	$s = (string) preg_replace( '/%[a-f0-9]{2}/i', '', $s );
	return trim( $s );
}
function sanitize_key( $k ) { return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $k ) ); }
function wp_unslash( $v ) { return is_string( $v ) ? stripslashes( $v ) : $v; }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function wp_mkdir_p( $dir ) { return is_dir( $dir ) || mkdir( $dir, 0755, true ); }

$GLOBALS['__options']        = array();
$GLOBALS['__site_options']   = array();
$GLOBALS['__transients']     = array();
$GLOBALS['__site_transients'] = array();
$GLOBALS['__actions']        = array();
$GLOBALS['__scheduled']      = array();
$GLOBALS['__can_manage']     = true;
$GLOBALS['__admin_bar']      = false;
$GLOBALS['__home_base']      = 'https://example.test';
$GLOBALS['__filters']        = array();
$GLOBALS['__posts']          = array();
$GLOBALS['__post_types']     = array();
$GLOBALS['__permalinks']     = array();
$GLOBALS['__taxonomies']     = array();
$GLOBALS['__terms']          = array();

function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['__options'] ) ? $GLOBALS['__options'][ $k ] : $d; }
function update_option( $k, $v, $a = null ) {
	if ( ! empty( $GLOBALS['__option_sanitizers'][ $k ] ) && is_callable( $GLOBALS['__option_sanitizers'][ $k ] ) ) {
		$v = call_user_func( $GLOBALS['__option_sanitizers'][ $k ], $v );
	}
	$GLOBALS['__options'][ $k ] = $v;
	return true;
}
function delete_option( $k ) { unset( $GLOBALS['__options'][ $k ] ); return true; }
function get_transient( $k ) { return array_key_exists( $k, $GLOBALS['__transients'] ) ? $GLOBALS['__transients'][ $k ] : false; }
function set_transient( $k, $v, $e = 0 ) { $GLOBALS['__transients'][ $k ] = $v; return true; }
function delete_transient( $k ) { unset( $GLOBALS['__transients'][ $k ] ); return true; }
function get_site_transient( $k ) { return array_key_exists( $k, $GLOBALS['__site_transients'] ) ? $GLOBALS['__site_transients'][ $k ] : false; }
function set_site_transient( $k, $v, $e = 0 ) { $GLOBALS['__site_transients'][ $k ] = $v; return true; }
function delete_site_transient( $k ) { unset( $GLOBALS['__site_transients'][ $k ] ); return true; }
function get_site_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['__site_options'] ) ? $GLOBALS['__site_options'][ $k ] : $d; }
function update_site_option( $k, $v ) { $GLOBALS['__site_options'][ $k ] = $v; return true; }

function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
function home_url( $path = '' ) {
	$base = rtrim( (string) $GLOBALS['__home_base'], '/' );
	return $base . ( $path ? '/' . ltrim( (string) $path, '/' ) : '' );
}
function content_url( $path = '' ) { return 'https://example.test/wp-content' . ( $path ? '/' . ltrim( (string) $path, '/' ) : '' ); }
function admin_url( $path = '' ) { return 'https://example.test/wp-admin/' . ltrim( (string) $path, '/' ); }
function rest_url( $path = '' ) { return 'https://example.test/wp-json/' . ltrim( (string) $path, '/' ); }
function is_ssl() { return true; }

function esc_attr( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES, 'UTF-8', false ); }
function esc_html( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES, 'UTF-8', false ); }
function esc_html__( $v, $d = '' ) { return esc_html( $v ); }
function esc_url( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES, 'UTF-8', false ); }
function esc_textarea( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES, 'UTF-8', false ); }
function wp_kses( $s, $allowed = array() ) { return (string) $s; }
function wp_specialchars_decode( $v, $q = ENT_QUOTES ) { return htmlspecialchars_decode( (string) $v, $q ); }
function esc_url_raw( $v ) { return filter_var( (string) $v, FILTER_VALIDATE_URL ) ? (string) $v : ''; }

function add_action( $h, $c = null, $p = 10, $a = 1 ) { $GLOBALS['__actions'][ $h ][] = $c; }
function add_filter( $h, $c = null, $p = 10, $a = 1 ) {
	$GLOBALS['__filters'][ $h ][ (int) $p ][] = array(
		'cb'   => $c,
		'args' => (int) $a,
	);
}
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $tag, $value, ...$args ) {
		if ( empty( $GLOBALS['__filters'][ $tag ] ) || ! is_array( $GLOBALS['__filters'][ $tag ] ) ) {
			return $value;
		}
		ksort( $GLOBALS['__filters'][ $tag ] );
		foreach ( $GLOBALS['__filters'][ $tag ] as $callbacks ) {
			foreach ( $callbacks as $entry ) {
				if ( isset( $entry['cb'] ) && is_callable( $entry['cb'] ) ) {
					$allArgs = array_merge( array( $value ), $args );
					$slice   = array_slice( $allArgs, 0, max( 1, (int) $entry['args'] ) );
					$value   = call_user_func_array( $entry['cb'], $slice );
				}
			}
		}
		return $value;
	}
}
if ( ! function_exists( 'get_post' ) ) {
	function get_post( $post = null ) {
		$id = is_object( $post ) && isset( $post->ID ) ? (int) $post->ID : (int) $post;
		return $GLOBALS['__posts'][ $id ] ?? null;
	}
}
if ( ! function_exists( 'get_post_type_object' ) ) {
	function get_post_type_object( $post_type ) {
		return $GLOBALS['__post_types'][ (string) $post_type ] ?? null;
	}
}
if ( ! function_exists( 'get_permalink' ) ) {
	function get_permalink( $post = 0 ) {
		$id = is_object( $post ) && isset( $post->ID ) ? (int) $post->ID : (int) $post;
		return $GLOBALS['__permalinks'][ $id ] ?? false;
	}
}
if ( ! function_exists( 'taxonomy_exists' ) ) {
	function taxonomy_exists( $taxonomy ) {
		return ! empty( $GLOBALS['__taxonomies'][ (string) $taxonomy ] );
	}
}
if ( ! function_exists( 'get_terms' ) ) {
	function get_terms( $args = array() ) {
		$tax = is_array( $args ) && isset( $args['taxonomy'] ) ? (string) $args['taxonomy'] : '';
		return $GLOBALS['__terms'][ $tax ] ?? array();
	}
}
function remove_action( $h, $c = null, $p = 10 ) {}
function is_admin() { return false; }
function is_admin_bar_showing() { return ! empty( $GLOBALS['__admin_bar'] ); }
function wp_schedule_single_event( $ts, $hook, $args = array() ) { $GLOBALS['__scheduled'][] = array( 'ts' => (int) $ts, 'hook' => $hook, 'args' => $args ); return true; }
function wp_schedule_event( $ts, $recurrence, $hook, $args = array() ) { $GLOBALS['__scheduled'][] = array( 'ts' => (int) $ts, 'recurrence' => $recurrence, 'hook' => $hook, 'args' => $args ); return true; }
function wp_clear_scheduled_hook( $hook, $args = array() ) { return 0; }
function wp_next_scheduled( $hook, $args = array() ) { return false; }
function spawn_cron() { return true; }
function current_user_can( $cap ) { return ! empty( $GLOBALS['__can_manage'] ); }
function get_current_user_id() { return 1; }
function number_format_i18n( $n, $dec = 0 ) { return number_format( (float) $n, (int) $dec ); }
function size_format( $bytes ) {
	$bytes = (float) $bytes;
	if ( $bytes >= 1048576 ) { return round( $bytes / 1048576, 1 ) . ' MB'; }
	if ( $bytes >= 1024 ) { return round( $bytes / 1024, 1 ) . ' KB'; }
	return (int) $bytes . ' B';
}
function date_i18n( $fmt, $ts = null ) { return date( $fmt, null === $ts ? time() : (int) $ts ); }
function checked( $checked, $current = true, $display = true ) {
	$res = ( (string) $checked === (string) $current ) ? ' checked="checked"' : '';
	if ( $display ) { echo $res; }
	return $res;
}
function disabled( $disabled, $current = true, $display = true ) {
	$res = ( (string) $disabled === (string) $current ) ? ' disabled="disabled"' : '';
	if ( $display ) { echo $res; }
	return $res;
}
function add_query_arg( $key, $val = '', $url = '' ) {
	if ( is_array( $key ) ) {
		$target = (string) $val;
		$sep    = false === strpos( $target, '?' ) ? '?' : '&';
		return $target . $sep . http_build_query( $key );
	}
	$target = (string) $url;
	$sep    = false === strpos( $target, '?' ) ? '?' : '&';
	return $target . $sep . rawurlencode( (string) $key ) . '=' . rawurlencode( (string) $val );
}
function wp_nonce_field( $action = -1, $name = '_wpnonce', $referer = true, $display = true ) {
	$out = '<input type="hidden" name="' . esc_attr( $name ) . '" value="testnonce" />';
	if ( $referer ) {
		$out .= '<input type="hidden" name="_wp_http_referer" value="/wp-admin/admin.php?page=feathercache" />';
	}
	if ( $display ) { echo $out; }
	return $out;
}
function settings_fields( $group ) {
	echo '<input type="hidden" name="option_page" value="' . esc_attr( $group ) . '" />';
	echo '<input type="hidden" name="action" value="update" />';
	wp_nonce_field( $group . '-options' );
}
function settings_errors() {}
function rest_ensure_response( $data ) { return $data; }
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public $code;
		public $message;
		public $data;
		public function __construct( $code = '', $message = '', $data = array() ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}
	}
}
if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $thing ) { return $thing instanceof WP_Error; }
}
