<?php
/**
 * Request & response eligibility rules.
 *
 * Splits frontend HTML optimization eligibility (isOptimizableRequest, decoupled
 * from page_cache=0) from full-page cache storage eligibility (isCacheableRequest
 * + isCacheableResponse).
 *
 * @package FeatherCache
 */

namespace FeatherCache;

defined( 'ABSPATH' ) || exit;

final class CacheRules {

	/**
	 * Backwards-compatible regex constant for logged-in / editor cookies.
	 */
	const COOKIE_SKIP = '/^(wordpress_[0-9a-f]{32}|wordpress_logged_in_|wordpress_sec_|wp-postpass_|comment_author_|edd_items_in_cart|yith_wcwl_session_|elementor_preview|trp_edit_translation)/';

	/**
	 * Decide whether the front-end HTML optimization pipeline (CSS/JS/Images/Fonts/A11y)
	 * should buffer and optimize this request. Deliberately does NOT require page_cache=1.
	 */
	public static function isOptimizableRequest( array $sett ): bool {
		if ( defined( 'WP_CLI' ) || defined( 'DOING_CRON' ) || defined( 'DOING_AJAX' )
			|| defined( 'REST_REQUEST' ) || defined( 'XMLRPC_REQUEST' ) || defined( 'WP_IMPORTING' ) ) {
			return false;
		}

		if ( function_exists( 'is_admin' ) && is_admin() ) {
			return false;
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';
		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			return false;
		}

		$parsed = KeyNormalizer::parseRequestUri( isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '' );
		if ( null === $parsed ) {
			return false;
		}

		$homeBase = class_exists( Dropin::class )
			? Dropin::homeBase()
			: KeyNormalizer::normalizeHomeBase( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );

		if ( KeyNormalizer::isHardExcludedPath( $parsed['path'], $parsed['query'], $homeBase, false ) ) {
			return false;
		}
		$allowNoecPub = ! empty( $sett['noec_public'] )
			|| ( function_exists( 'current_user_can' ) && current_user_can( 'manage_options' ) );
		if ( KeyNormalizer::isNoecQuery( $parsed['query'], Options::noecToken(), $allowNoecPub ) ) {
			return false;
		}

		// Guard Elementor editor/AJAX action parameters independently across superglobals
		// even when cookies and DOING_AJAX are absent.
		foreach ( array( $_GET, $_POST, $_REQUEST ) as $bag ) {
			if ( ! is_array( $bag ) ) {
				continue;
			}
			if ( isset( $bag['elementor_ajax'] ) ) {
				return false;
			}
			if ( isset( $bag['action'] ) && is_string( $bag['action'] ) ) {
				$act = strtolower( trim( $bag['action'] ) );
				if ( 'elementor' === $act || 'elementor_ajax' === $act ) {
					return false;
				}
			}
		}

		// Do not transform HTML for logged-in editors, password-protected sessions, or page-builder / TranslatePress preview sessions.
		if ( ! empty( $_COOKIE ) && is_array( $_COOKIE ) ) {
			foreach ( array_keys( $_COOKIE ) as $name ) {
				if ( is_string( $name ) && 1 === preg_match( '/^(wordpress_[0-9a-f]{32}$|wordpress_logged_in_|wordpress_sec_|wp-postpass_|elementor_preview|trp_edit_translation)/', $name ) ) {
					return false;
				}
			}
		}

		$excludes     = Options::parseLines( (string) ( $sett['exclude_urls'] ?? '' ) );
		$langPrefixes = class_exists( Dropin::class ) ? Dropin::detectLangPrefixes() : array();
		if ( KeyNormalizer::isPathExcluded( $parsed['path'], $excludes, $homeBase, $langPrefixes ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Decide whether this request is eligible to read/write the full-page cache.
	 */
	public static function isCacheableRequest( array $sett ): bool {
		if ( empty( $sett['page_cache'] ) ) {
			return false;
		}

		if ( ! self::isOptimizableRequest( $sett ) ) {
			return false;
		}

		// Validate HTTP_HOST strictly (rejects malformed Host headers that could poison keys).
		$rawHost = isset( $_SERVER['HTTP_HOST'] ) && '' !== trim( (string) $_SERVER['HTTP_HOST'] )
			? (string) $_SERVER['HTTP_HOST']
			: (string) wp_parse_url( home_url(), PHP_URL_HOST );
		if ( null === KeyNormalizer::normalizeHost( $rawHost ) ) {
			return false;
		}

		// Bypass cookies (value-aware WooCommerce cart check + user-defined prefixes).
		$extraCookies = Options::parseLines( (string) ( $sett['cookie_exclude'] ?? '' ) );
		if ( ! empty( $_COOKIE ) && is_array( $_COOKIE ) && KeyNormalizer::hasBypassCookie( $_COOKIE, $extraCookies ) ) {
			return false;
		}

		// Query string policy: strip 2026 ignored params; non-whitelisted params stay dynamic.
		$parsed    = KeyNormalizer::parseRequestUri( isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '' );
		$whitelist = Options::parseLines( (string) ( $sett['query_whitelist'] ?? '' ) );
		$ignored   = Options::parseLines( (string) ( $sett['query_ignore'] ?? Options::defaultIgnoredParams() ) );
		if ( null === $parsed || null === KeyNormalizer::normalizeQuery( $parsed['query'], $whitelist, $ignored ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Decide whether the rendered HTTP response may be stored in public page cache.
	 * Strictly blocks PHPSESSID / cart / auth Set-Cookie and private/no-store headers
	 * to prevent cross-visitor session or nonce leakage.
	 */
	public static function isCacheableResponse( int $status ): bool {
		if ( 200 !== $status ) {
			return false;
		}
		if ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) {
			return false;
		}

		foreach ( headers_list() as $header ) {
			$lower = strtolower( $header );

			if ( 0 === strpos( $lower, 'content-type:' ) && false === strpos( $lower, 'text/html' ) ) {
				return false;
			}

			if ( 0 === strpos( $lower, 'cache-control:' ) ) {
				if ( false !== strpos( $lower, 'no-store' ) || false !== strpos( $lower, 'private' ) ) {
					return false;
				}
			}

			if ( 0 === strpos( $lower, 'set-cookie:' ) ) {
				$pair = trim( substr( $header, 11 ) );
				$eq   = strpos( $pair, '=' );
				$name = false === $eq ? $pair : trim( substr( $pair, 0, $eq ) );
				// ONLY purely stateless language/test cookies are safe to cache through.
				// PHPSESSID, woocommerce_cart_hash, auth cookies MUST NOT enter public cache.
				if ( 1 !== preg_match( '/^(trp_language|wp-wpml_current_language|pll_language|wordpress_test_cookie)$/i', $name ) ) {
					return false;
				}
			}
		}

		return true;
	}
}
