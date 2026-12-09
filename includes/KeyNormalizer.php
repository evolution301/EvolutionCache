<?php
/**
 * Pure-PHP request/key normalization & cacheability helpers.
 *
 * ZERO WordPress function dependencies on purpose — shared by WP-context
 * classes (CacheKey, CacheRules, PurgeIndex, Warmer) and kept strictly in sync
 * with the self-contained advanced-cache.php drop-in.
 *
 * @package FeatherCache
 */

namespace FeatherCache;

final class KeyNormalizer {

	/**
	 * 2026 marketing/ad/analytics query parameters stripped before cacheability
	 * checks so paid & organic tracking clicks share one cached entry.
	 * Trailing '*' denotes prefix match; otherwise exact case-insensitive match.
	 */
	const DEFAULT_IGNORED_PARAMS = array(
		'utm_*',
		'mtm_*',
		'pk_*',
		'hsa_*',
		'gclid',
		'gclsrc',
		'dclid',
		'gbraid',
		'wbraid',
		'gad_source',
		'gad_campaignid',
		'srsltid',
		'_ga',
		'_gl',
		'_gac',
		'fbclid',
		'fb_action_ids',
		'fb_action_types',
		'fb_source',
		'fb_ref',
		'fbadid',
		'igshid',
		'ttclid',
		'msclkid',
		'li_fat_id',
		'epik',
		'twclid',
		'yclid',
		'sclid',
		'mc_cid',
		'mc_eid',
		'_hsenc',
		'_hsmi',
		'_kx',
		'trk',
		'si',
		'vgo_ee',
	);

	/**
	 * Request cookies whose mere presence disables page caching.
	 * WooCommerce cart cookies are handled separately with value checks so an
	 * empty cart (woocommerce_items_in_cart=0) or bare session cookie never
	 * defeats caching.
	 */
	const BYPASS_COOKIE_PREFIXES = array(
		'wordpress_logged_in_',
		'wordpress_sec_',
		'wp-postpass_',
		'comment_author_',
		'edd_items_in_cart',
		'yith_wcwl_session_',
		'elementor_preview',
		'trp_edit_translation',
	);

	/**
	 * Query parameter names that unconditionally bypass optimization and page caching
	 * (wordPress system endpoints, preview/customizer modes, and page builders).
	 */
	const HARD_EXCLUDED_QUERY_KEYS = array(
		'feed'                        => true,
		'sitemap'                     => true,
		'preview'                     => true,
		'preview_id'                  => true,
		'preview_nonce'               => true,
		'download_file'               => true,
		'trp-edit-translation'        => true,
		'customize_changeset_uuid'    => true,
		'customize_theme'             => true,
		'customize_messenger_channel' => true,
		'wp_scrape_key'               => true,
		'rest_route'                  => true,
		'wc-ajax'                     => true,
		'elementor-preview'           => true,
		'elementor_library'           => true,
		'elementor_ajax'              => true,
		'fl_builder'                  => true,
		'et_fb'                       => true,
		'bricks'                      => true,
		'vc_editable'                 => true,
	);

	/**
	 * Check whether a query string explicitly requests raw uncached/unoptimized
	 * diagnostic passthrough via `?noec=...`.
	 *
	 * Security model (v2.4.0):
	 *  - Explicit falsy values (`0`, `false`, `off`, `no`) NEVER bypass.
	 *  - When `$allowPublic` is true (public diagnostic mode or logged-in admin),
	 *    truthy `?noec=1` / bare `?noec` bypasses.
	 *  - When `$allowPublic` is false (default anonymous anti-DoS mode), ONLY a
	 *    constant-time match against the site's 12-hex `$token` (`?noec=<token>`)
	 *    bypasses; unauthorized `?noec=1` is ignored so attackers cannot bust cache.
	 */
	public static function isNoecQuery( string $query, string $token = '', bool $allowPublic = true ): bool {
		if ( '' === $query ) {
			return false;
		}
		$found  = false;
		$active = false;
		foreach ( explode( '&', $query ) as $pair ) {
			if ( '' === $pair ) {
				continue;
			}
			$eqPos = strpos( $pair, '=' );
			$rawK  = ( false === $eqPos ) ? $pair : substr( $pair, 0, $eqPos );
			$rawV  = ( false === $eqPos ) ? null : substr( $pair, $eqPos + 1 );
			$kDec  = strtolower( rawurldecode( $rawK ) );
			$brPos = strpos( $kDec, '[' );
			$kBase = ( false === $brPos ) ? $kDec : substr( $kDec, 0, $brPos );
			if ( 'noec' !== $kBase ) {
				continue;
			}
			$found = true;
			if ( null === $rawV ) {
				$active = $allowPublic;
			} else {
				$vDec = strtolower( trim( rawurldecode( $rawV ) ) );
				if ( in_array( $vDec, array( '0', 'false', 'off', 'no', '' ), true ) ) {
					$active = false;
				} elseif ( '' !== $token && hash_equals( strtolower( $token ), $vDec ) ) {
					$active = true;
				} else {
					$active = $allowPublic;
				}
			}
		}
		return $found && $active;
	}

	/**
	 * Detect scheme consistently behind reverse proxies & Cloudflare Flexible SSL.
	 */
	public static function detectScheme( array $server ): string {
		if ( ! empty( $server['HTTPS'] ) && 'off' !== strtolower( (string) $server['HTTPS'] ) ) {
			return 'https';
		}
		if ( isset( $server['HTTP_X_FORWARDED_PROTO'] ) ) {
			$xfp = strtolower( trim( explode( ',', (string) $server['HTTP_X_FORWARDED_PROTO'] )[0] ) );
			if ( 'https' === $xfp ) {
				return 'https';
			}
		}
		if ( isset( $server['HTTP_CF_VISITOR'] ) && false !== stripos( (string) $server['HTTP_CF_VISITOR'], '"https"' ) ) {
			return 'https';
		}
		if ( isset( $server['SERVER_PORT'] ) && 443 === (int) $server['SERVER_PORT'] ) {
			return 'https';
		}
		return 'http';
	}

	/**
	 * Validate and normalize HTTP host (lowercased, port stripped).
	 * Returns null on invalid host header.
	 */
	public static function normalizeHost( string $rawHost ): ?string {
		$host = strtolower( trim( $rawHost ) );
		if ( '' === $host || ! preg_match( '/^[a-z0-9.\-]+(:[0-9]{1,5})?$/', $host ) ) {
			return null;
		}
		$host = preg_replace( '/:[0-9]+$/', '', $host );
		if ( ! is_string( $host ) || '' === $host ) {
			return null;
		}
		return $host;
	}

	/**
	 * Strictly parse REQUEST_URI into path + query without falling back to '/'
	 * on malformed input (prevents cache poisoning of the homepage key).
	 *
	 * @return array{path:string,query:string}|null
	 */
	public static function parseRequestUri( string $uri ): ?array {
		if ( '' === $uri || '/' !== $uri[0] || strlen( $uri ) > 2048 ) {
			return null;
		}
		// Reject control characters and protocol-relative '//' confusion.
		if ( preg_match( '/[\x00-\x1f\x7f]/', $uri ) || 0 === strpos( $uri, '//' ) ) {
			return null;
		}
		$qpos  = strpos( $uri, '?' );
		$path  = ( false === $qpos ) ? $uri : substr( $uri, 0, $qpos );
		$query = ( false === $qpos ) ? '' : substr( $uri, $qpos + 1 );

		// Strip any fragment if a misbehaving client sent one.
		$hpos = strpos( $path, '#' );
		if ( false !== $hpos ) {
			$path = substr( $path, 0, $hpos );
		}
		if ( '' === $path || '/' !== $path[0] ) {
			return null;
		}
		return array(
			'path'  => $path,
			'query' => $query,
		);
	}

	/**
	 * Normalize a WordPress installation base path ('' for root, '/subblog'
	 * for subdirectory). Pure PHP, zero WordPress dependencies.
	 */
	public static function normalizeHomeBase( string $homeBase ): string {
		$trimmed = trim( $homeBase, " \t\n\r\0\x0B/" );
		return '' !== $trimmed ? '/' . $trimmed : '';
	}

	/**
	 * Strip a normalized home_base prefix from an absolute URL path on segment
	 * boundaries (so '/subblog-other/...' is never stripped by '/subblog').
	 */
	public static function stripHomeBase( string $path, string $homeBase = '' ): string {
		$path = '' !== $path ? $path : '/';
		$base = self::normalizeHomeBase( $homeBase );
		if ( '' === $base ) {
			return $path;
		}
		if ( $path === $base ) {
			return '/';
		}
		if ( 0 === strpos( $path, $base . '/' ) ) {
			$rel = substr( $path, strlen( $base ) );
			return ( false !== $rel && '' !== $rel ) ? $rel : '/';
		}
		return $path;
	}

	/**
	 * Collapse consecutive slashes and '/./' (including trailing '/.') segments
	 * for exclusion matching without mutating cache key paths.
	 */
	private static function collapseSlashDotSegments( string $path ): string {
		$norm = (string) preg_replace( '#/+#', '/', $path );
		while ( false !== strpos( $norm, '/./' ) ) {
			$norm = str_replace( '/./', '/', $norm );
		}
		if ( strlen( $norm ) >= 2 && '/.' === substr( $norm, -2 ) ) {
			$norm = substr( $norm, 0, -1 );
		}
		return '' !== $norm ? $norm : '/';
	}

	/**
	 * Hard exclusions: admin, login, REST, XML-RPC, cron, sitemaps, feeds,
	 * page builders/customizer preview queries, and static asset extensions.
	 * Segment-aware for feeds and subdirectory installs so '/feedback/' and
	 * '/subblog/guides/my-wp-admin-tutorial/' are NOT falsely excluded.
	 */
	public static function isHardExcludedPath( string $path, string $query = '', string $homeBase = '', bool $checkNoec = true ): bool {
		$normPath     = self::collapseSlashDotSegments( $path );
		$adminPattern = '#^/(wp-admin|wp-login\.php|wp-json|xmlrpc\.php|wp-cron\.php|wp-sitemap|elementor_library)(/|$|\.)#i';
		if ( 1 === preg_match( $adminPattern, $normPath ) ) {
			return true;
		}
		$relPath = self::stripHomeBase( $normPath, $homeBase );
		if ( $relPath !== $normPath && 1 === preg_match( $adminPattern, $relPath ) ) {
			return true;
		}
		// Match /feed, /feed/, /blog/feed/, /comments/feed/, /rss2/ etc. — never /feedback/.
		if ( 1 === preg_match( '#/(feed|rdf|rss|rss2|atom)/?$#i', $normPath ) ) {
			return true;
		}
		if ( '' !== $query ) {
			if ( $checkNoec && self::isNoecQuery( $query ) ) {
				return true;
			}
			if ( 1 === preg_match( '/(^|&)(?:feed|sitemap|preview|preview_id|preview_nonce|download_file|trp-edit-translation|customize_changeset_uuid|customize_theme|customize_messenger_channel|wp_scrape_key|rest_route|wc-ajax|elementor-preview|elementor_library|elementor_ajax|fl_builder|et_fb|bricks|vc_editable)(?:=|&|$)/i', $query ) ) {
				return true;
			}
			if ( 1 === preg_match( '/(^|&)(?:post_type=elementor_library|action=elementor(?:_ajax)?)(?:&|$)/i', $query ) ) {
				return true;
			}
			// Decode per key=value pair without cross-pair %26/%3D delimiter injection.
			foreach ( explode( '&', $query ) as $pair ) {
				if ( '' === $pair ) {
					continue;
				}
				$eqPos = strpos( $pair, '=' );
				$rawK  = ( false === $eqPos ) ? $pair : substr( $pair, 0, $eqPos );
				$rawV  = ( false === $eqPos ) ? '' : substr( $pair, $eqPos + 1 );
				$kDec  = strtolower( rawurldecode( $rawK ) );
				$brPos = strpos( $kDec, '[' );
				$kBase = ( false === $brPos ) ? $kDec : substr( $kDec, 0, $brPos );
				if ( isset( self::HARD_EXCLUDED_QUERY_KEYS[ $kBase ] ) ) {
					return true;
				}
				if ( 'post_type' === $kBase || 'action' === $kBase ) {
					$vDec = strtolower( rawurldecode( $rawV ) );
					if ( ( 'post_type' === $kBase && 'elementor_library' === $vDec )
						|| ( 'action' === $kBase && ( 'elementor' === $vDec || 'elementor_ajax' === $vDec ) ) ) {
						return true;
					}
				}
			}
			// Also evaluate PHP parse_str() semantics (dots/spaces -> '_', array syntax, '+' decoding)
			// so exclusion matches normalizeQuery() and $_GET identically.
			$qp = array();
			@parse_str( $query, $qp );
			if ( is_array( $qp ) && ! empty( $qp ) ) {
				foreach ( $qp as $k => $v ) {
					$kl = strtolower( (string) $k );
					if ( isset( self::HARD_EXCLUDED_QUERY_KEYS[ $kl ] ) ) {
						return true;
					}
					if ( 'post_type' === $kl || 'action' === $kl ) {
						$stack = is_array( $v ) ? array_values( $v ) : array( $v );
						while ( ! empty( $stack ) ) {
							$item = array_pop( $stack );
							if ( is_array( $item ) ) {
								foreach ( $item as $sub ) {
									$stack[] = $sub;
								}
								continue;
							}
							$vl = strtolower( (string) $item );
							if ( ( 'post_type' === $kl && 'elementor_library' === $vl )
								|| ( 'action' === $kl && ( 'elementor' === $vl || 'elementor_ajax' === $vl ) ) ) {
								return true;
							}
						}
					}
				}
			}
		}
		// Static-looking paths (images, css, js, fonts, xml, etc.) are never page-cached.
		if ( 1 === preg_match( '#\.[a-z0-9]{1,8}$#i', $normPath ) && 1 !== preg_match( '#\.(php|html?)$#i', $normPath ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Match path against user-configured exclusion lines (prefix or #regex#).
	 * Checks full path, home_base-stripped path (subdirectory installs), and
	 * language-prefix-stripped path (for prefix rules like /cart, /checkout, /my-account
	 * on multilingual sites such as /ar/checkout/ or /es/cart/).
	 *
	 * @param string   $path         Normalized URL path.
	 * @param string[] $excludes     Exclusion rules.
	 * @param string   $homeBase     Normalized home base path ('' or '/subblog').
	 * @param string[] $langPrefixes Optional configured language directory slugs (e.g. ['ar','es']).
	 */
	public static function isPathExcluded( string $path, array $excludes, string $homeBase = '', array $langPrefixes = array() ): bool {
		$normPath     = self::collapseSlashDotSegments( $path );
		$relPath      = self::stripHomeBase( $normPath, $homeBase );
		$langStripped = '';
		if ( ! empty( $langPrefixes ) && '/' !== $relPath ) {
			$lowerRel = strtolower( $relPath );
			foreach ( $langPrefixes as $slug ) {
				if ( ! is_string( $slug ) || '' === $slug ) {
					continue;
				}
				$s = '/' . trim( strtolower( $slug ), '/' );
				if ( $lowerRel === $s ) {
					$langStripped = '/';
					break;
				}
				if ( 0 === strpos( $lowerRel, $s . '/' ) ) {
					$langStripped = substr( $relPath, strlen( $s ) );
					break;
				}
			}
		}

		foreach ( $excludes as $ex ) {
			if ( ! is_string( $ex ) || '' === $ex ) {
				continue;
			}
			if ( '#' === $ex[0] ) {
				if ( 1 === @preg_match( $ex, $normPath ) ) {
					return true;
				}
				if ( $relPath !== $normPath && 1 === @preg_match( $ex, $relPath ) ) {
					return true;
				}
			} elseif ( 0 === strpos( $normPath, $ex )
				|| ( $relPath !== $normPath && 0 === strpos( $relPath, $ex ) )
				|| ( '' !== $langStripped && '/' !== $ex && 0 === strpos( $langStripped, $ex ) )
			) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Check whether any request cookie forces bypassing the page cache.
	 *
	 * @param array<string,mixed> $cookies       $_COOKIE map.
	 * @param string[]            $extraPrefixes User-defined cookie prefixes.
	 */
	public static function hasBypassCookie( array $cookies, array $extraPrefixes = array() ): bool {
		if ( empty( $cookies ) ) {
			return false;
		}
		foreach ( $cookies as $name => $value ) {
			if ( ! is_string( $name ) || '' === $name ) {
				continue;
			}
			// WordPress auth cookie (wordpress_<32-hex>).
			if ( 1 === preg_match( '/^wordpress_[0-9a-f]{32}$/', $name ) ) {
				return true;
			}
			// Value-aware WooCommerce cart cookies: empty cart stays cacheable.
			if ( 'woocommerce_items_in_cart' === $name ) {
				$v = trim( (string) $value );
				if ( '' !== $v && '0' !== $v ) {
					return true;
				}
				continue;
			}
			if ( 'woocommerce_cart_hash' === $name ) {
				if ( '' !== trim( (string) $value ) ) {
					return true;
				}
				continue;
			}
			foreach ( self::BYPASS_COOKIE_PREFIXES as $prefix ) {
				if ( 0 === strpos( $name, $prefix ) ) {
					return true;
				}
			}
			foreach ( $extraPrefixes as $prefix ) {
				if ( is_string( $prefix ) && '' !== $prefix && 0 === strpos( $name, $prefix ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Check whether a query parameter matches the ignored marketing list.
	 *
	 * @param string   $param        Query parameter name.
	 * @param string[] $ignoredRules Exact names or prefix* patterns.
	 */
	public static function isIgnoredParam( string $param, array $ignoredRules ): bool {
		$lower = strtolower( $param );
		foreach ( $ignoredRules as $rule ) {
			if ( ! is_string( $rule ) || '' === $rule ) {
				continue;
			}
			$r   = strtolower( $rule );
			$len = strlen( $r );
			if ( $len > 1 && '*' === $r[ $len - 1 ] ) {
				$prefix = substr( $r, 0, $len - 1 );
				if ( 0 === strpos( $lower, $prefix ) ) {
					return true;
				}
			} elseif ( $lower === $r ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Normalize query string: strip ignored tracking params, reject any
	 * unknown non-whitelisted param (returns null), sort remaining whitelisted params.
	 *
	 * @param string   $query        Raw query string (without leading '?').
	 * @param string[] $whitelist    Allowed cache-varying parameter names.
	 * @param string[] $ignoredRules Ignored marketing parameter rules.
	 */
	public static function normalizeQuery( string $query, array $whitelist, array $ignoredRules ): ?string {
		if ( '' === $query ) {
			return '';
		}
		$params = array();
		parse_str( $query, $params );
		if ( empty( $params ) ) {
			return '';
		}
		foreach ( $params as $k => $v ) {
			$ks = (string) $k;
			// Strip non-bypass `noec` values (falsy or unauthorized anonymous probes) so normal cache hits cleanly.
			if ( 'noec' === strtolower( $ks ) && ! is_array( $v ) ) {
				continue;
			}
			if ( self::isIgnoredParam( $ks, $ignoredRules ) ) {
				continue;
			}
			if ( ! in_array( $ks, $whitelist, true ) ) {
				return null; // Dynamic unknown query parameter.
			}
		}
		$keep = array();
		foreach ( $whitelist as $k ) {
			if ( is_string( $k ) && array_key_exists( $k, $params ) ) {
				$keep[ $k ] = $params[ $k ];
			}
		}
		ksort( $keep );
		return $keep ? http_build_query( $keep ) : '';
	}

	/**
	 * Detect mobile phone request using Client Hints first, falling back to
	 * User-Agent (Android tablets without "Mobile" stay desktop).
	 */
	public static function isMobileRequest( array $server ): bool {
		if ( isset( $server['HTTP_SEC_CH_UA_MOBILE'] ) ) {
			$ch = trim( (string) $server['HTTP_SEC_CH_UA_MOBILE'] );
			if ( '?1' === $ch ) {
				return true;
			}
			if ( '?0' === $ch ) {
				return false;
			}
		}
		$ua = isset( $server['HTTP_USER_AGENT'] ) ? (string) $server['HTTP_USER_AGENT'] : '';
		if ( '' === $ua ) {
			return false;
		}
		return 1 === preg_match( '/(iphone|ipod|blackberry|opera mini|opera mobi|iemobile|windows phone|mobile)/i', $ua );
	}

	/**
	 * Determine if a URL path already begins with an explicit language slug
	 * (e.g. /es/, /fr/, /ar/, /de/, /ru/) after stripping subdirectory home_base.
	 * Prevents N*N cookie fragmentation.
	 *
	 * @param string   $path         URL path.
	 * @param string[] $langPrefixes Configured language URL slugs.
	 * @param string   $homeBase     Normalized home base path ('' or '/subblog').
	 */
	public static function hasExplicitLangPrefix( string $path, array $langPrefixes, string $homeBase = '' ): bool {
		$normPath = self::collapseSlashDotSegments( $path );
		$relPath  = self::stripHomeBase( $normPath, $homeBase );
		if ( empty( $langPrefixes ) || '/' === $relPath ) {
			return false;
		}
		$p = strtolower( $relPath );
		foreach ( $langPrefixes as $slug ) {
			if ( ! is_string( $slug ) || '' === $slug ) {
				continue;
			}
			$s = '/' . trim( strtolower( $slug ), '/' );
			if ( $p === $s || 0 === strpos( $p, $s . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Extract validated language cookie (TranslatePress, WPML, Polylang).
	 * Supports underscore AND hyphen locales (e.g. zh_CN, pt-br, ar).
	 *
	 * @return array{key:string,name:string,val:string}
	 */
	public static function extractLangCookie( array $cookies ): array {
		$map = array(
			'trp_language'             => 'trp',
			'wp-wpml_current_language' => 'wpml',
			'pll_language'             => 'pll',
		);
		foreach ( $map as $cookieName => $prefix ) {
			if ( isset( $cookies[ $cookieName ] ) && is_string( $cookies[ $cookieName ] ) ) {
				$v = trim( $cookies[ $cookieName ] );
				if ( 1 === preg_match( '/^[a-zA-Z]{2,3}([_-][a-zA-Z0-9]{2,8})?$/', $v ) ) {
					return array(
						'key'  => $prefix,
						'name' => $cookieName,
						'val'  => strtolower( $v ),
					);
				}
			}
		}
		return array(
			'key'  => '',
			'name' => '',
			'val'  => '',
		);
	}

	/**
	 * Collapse pagination suffixes (/page/2/) for PurgeIndex grouping so
	 * purging /blog/ invalidates /blog/page/2/, /blog/page/3/ in O(1).
	 */
	public static function normalizePathForIndex( string $path ): string {
		$p = trim( $path );
		if ( '' === $p ) {
			return '/';
		}
		$q = strpos( $p, '?' );
		if ( false !== $q ) {
			$p = substr( $p, 0, $q );
		}
		if ( '' === $p || '/' !== $p[0] ) {
			$p = '/' . ltrim( $p, '/' );
		}
		$collapsed = preg_replace( '#/page/[0-9]+/?$#i', '/', $p );
		if ( is_string( $collapsed ) && '' !== $collapsed ) {
			$p = $collapsed;
		}
		if ( '/' !== $p ) {
			$p = '/' . trim( $p, '/' ) . '/';
		}
		return $p;
	}

	/**
	 * Build the complete normalized cache descriptor from raw PHP superglobals
	 * and runtime config. Returns null if the request is not cacheable.
	 *
	 * @param array<string,mixed> $server       $_SERVER
	 * @param array<string,mixed> $cookies      $_COOKIE
	 * @param array<string,mixed> $cfg          Runtime config array (v3 shape)
	 * @param string              $fallbackHost Fallback host (e.g. site domain)
	 * @return array<string,mixed>|null
	 */
	public static function buildDescriptor( array $server, array $cookies, array $cfg, string $fallbackHost = '' ): ?array {
		$rawHost = isset( $server['HTTP_HOST'] ) && '' !== trim( (string) $server['HTTP_HOST'] )
			? (string) $server['HTTP_HOST']
			: $fallbackHost;
		$host = self::normalizeHost( $rawHost );
		if ( null === $host ) {
			return null;
		}

		$scheme = self::detectScheme( $server );
		$parsed = self::parseRequestUri( isset( $server['REQUEST_URI'] ) ? (string) $server['REQUEST_URI'] : '' );
		if ( null === $parsed ) {
			return null;
		}

		$path  = $parsed['path'];
		$query = $parsed['query'];

		$wl  = isset( $cfg['wl'] ) && is_array( $cfg['wl'] ) ? $cfg['wl'] : array();
		$ign = isset( $cfg['ign'] ) && is_array( $cfg['ign'] ) ? $cfg['ign'] : self::DEFAULT_IGNORED_PARAMS;

		$normQuery = self::normalizeQuery( $query, $wl, $ign );
		if ( null === $normQuery ) {
			return null;
		}

		$isMobile = ! empty( $cfg['mobile'] ) && self::isMobileRequest( $server );
		$view     = $isMobile ? 'm' : 'd';

		$homeBase     = isset( $cfg['home_base'] ) && is_string( $cfg['home_base'] ) ? self::normalizeHomeBase( $cfg['home_base'] ) : '';
		$langPrefixes = isset( $cfg['lang_prefixes'] ) && is_array( $cfg['lang_prefixes'] ) ? $cfg['lang_prefixes'] : array();
		$langCookie   = self::extractLangCookie( $cookies );
		$usedLangKey  = false;
		$langSuffix   = '';

		// Only fold language cookie into key when path has NO explicit language prefix
		// (prevents N*N fragmentation on /es/, /fr/, /ar/ URLs).
		if ( '' !== $langCookie['key'] && ! self::hasExplicitLangPrefix( $path, $langPrefixes, $homeBase ) ) {
			$langSuffix  = '|' . $langCookie['key'] . ':' . $langCookie['val'];
			$usedLangKey = true;
		}

		$key  = $scheme . '://' . $host . $path . ( '' !== $normQuery ? '?' . $normQuery : '' ) . $langSuffix;
		$hash = hash( 'sha256', $key );

		return array(
			'key'              => $key,
			'hash'             => $hash,
			'scheme'           => $scheme,
			'host'             => $host,
			'path'             => $path,
			'query'            => $normQuery,
			'mobile'           => $isMobile,
			'view'             => $view,
			'trp_cookie'       => $usedLangKey,
			'lang_cookie_name' => $langCookie['name'],
			'lang_cookie_val'  => $langCookie['val'],
		);
	}
}
