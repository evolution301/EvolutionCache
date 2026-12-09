<?php
/**
 * EvolutionCache — self-contained advanced-cache.php drop-in (v2.3).
 *
 * Loaded by WordPress (wp-settings.php) before plugins/themes boot whenever
 * WP_CACHE is true. Serves pure-body pre-compressed pages (.br / .gz / .html)
 * from metadata-separated cache entries with:
 *  - Zero WordPress function calls & zero external file dependencies
 *  - IIFE isolation (zero global variable pollution on cache miss)
 *  - Zero double-IO (~200B .meta.json read, direct readfile() on .br/.gz)
 *  - Combined Vary header, ETag + If-None-Match 304, Age & remaining s-maxage
 *  - HTTP Link: headers for Cloudflare 103 Early Hints
 *  - Strict no-store STALE headers + HMAC-signed same-origin SWR revalidation
 *  - Fail-open on any inconsistency -> silent return -> normal WordPress render
 *
 * @package FeatherCache
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( defined( 'WP_CLI' ) || defined( 'DOING_CRON' ) || ( 'cli' === PHP_SAPI && ! defined( 'FEATHERCACHE_SERVE_TEST' ) ) || defined( 'FEATHERCACHE_SKIP_SERVE' ) || defined( 'FEATHERCACHE_DROPIN_RAN' ) ) {
	return;
}
define( 'FEATHERCACHE_DROPIN_RAN', true );

( static function () {
	/* -----------------------------------------------------------------
	 * 1. Request method, host, scheme & strict URI parsing
	 * --------------------------------------------------------------- */

	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';
	if ( 'GET' !== $method && 'HEAD' !== $method ) {
		return;
	}

	$rawHost = isset( $_SERVER['HTTP_HOST'] ) ? strtolower( trim( (string) $_SERVER['HTTP_HOST'] ) ) : '';
	if ( '' === $rawHost || 1 !== preg_match( '/^[a-z0-9.\-]+(:[0-9]{1,5})?$/', $rawHost ) ) {
		return;
	}
	$host = preg_replace( '/:[0-9]+$/', '', $rawHost );
	if ( ! is_string( $host ) || '' === $host ) {
		return;
	}

	$https = ( ! empty( $_SERVER['HTTPS'] ) && 'off' !== strtolower( (string) $_SERVER['HTTPS'] ) )
		|| ( isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) && 'https' === strtolower( trim( explode( ',', (string) $_SERVER['HTTP_X_FORWARDED_PROTO'] )[0] ) ) )
		|| ( isset( $_SERVER['HTTP_CF_VISITOR'] ) && false !== stripos( (string) $_SERVER['HTTP_CF_VISITOR'], '"https"' ) )
		|| ( isset( $_SERVER['SERVER_PORT'] ) && 443 === (int) $_SERVER['SERVER_PORT'] );
	$scheme = $https ? 'https' : 'http';

	$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '';
	if ( '' === $uri || '/' !== $uri[0] || strlen( $uri ) > 2048
		|| 1 === preg_match( '/[\x00-\x1f\x7f]/', $uri )
		|| 0 === strpos( $uri, '//' ) ) {
		return;
	}

	$qpos  = strpos( $uri, '?' );
	$path  = ( false === $qpos ) ? $uri : substr( $uri, 0, $qpos );
	$query = ( false === $qpos ) ? '' : substr( $uri, $qpos + 1 );
	$hpos  = strpos( $path, '#' );
	if ( false !== $hpos ) {
		$path = substr( $path, 0, $hpos );
	}
	if ( '' === $path || '/' !== $path[0] ) {
		return;
	}

	/* -----------------------------------------------------------------
	 * 2. Hard exclusions (segment-aware: /feedback/ stays cacheable!)
	 * --------------------------------------------------------------- */

	$normPath = (string) preg_replace( '#/+#', '/', $path );
	while ( false !== strpos( $normPath, '/./' ) ) {
		$normPath = str_replace( '/./', '/', $normPath );
	}
	if ( strlen( $normPath ) >= 2 && '/.' === substr( $normPath, -2 ) ) {
		$normPath = substr( $normPath, 0, -1 );
	}
	if ( '' === $normPath ) {
		$normPath = '/';
	}

	$adminPattern = '#^/(wp-admin|wp-login\.php|wp-json|xmlrpc\.php|wp-cron\.php|wp-sitemap|elementor_library)(/|$|\.)#i';
	if ( 1 === preg_match( $adminPattern, $normPath ) ) {
		return;
	}
	if ( 1 === preg_match( '#/(feed|rdf|rss|rss2|atom)/?$#i', $normPath ) ) {
		return;
	}
	$noecParamFound = false;
	$noecRawVal     = null;
	if ( '' !== $query ) {
		if ( 1 === preg_match( '/(^|&)(?:feed|sitemap|preview|preview_id|preview_nonce|download_file|trp-edit-translation|customize_changeset_uuid|customize_theme|customize_messenger_channel|wp_scrape_key|rest_route|wc-ajax|elementor-preview|elementor_library|elementor_ajax|fl_builder|et_fb|bricks|vc_editable)(?:=|&|$)/i', $query ) ) {
			return;
		}
		if ( 1 === preg_match( '/(^|&)(?:post_type=elementor_library|action=elementor(?:_ajax)?)(?:&|$)/i', $query ) ) {
			return;
		}
		$excludedQueryKeys = array(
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
			if ( 'noec' === $kBase ) {
				$noecParamFound = true;
				$noecRawVal     = ( null === $rawV ) ? null : strtolower( trim( rawurldecode( $rawV ) ) );
				continue;
			}
			if ( isset( $excludedQueryKeys[ $kBase ] ) ) {
				return;
			}
			if ( 'post_type' === $kBase || 'action' === $kBase ) {
				$vDec = strtolower( rawurldecode( (string) $rawV ) );
				if ( ( 'post_type' === $kBase && 'elementor_library' === $vDec )
					|| ( 'action' === $kBase && ( 'elementor' === $vDec || 'elementor_ajax' === $vDec ) ) ) {
					return;
				}
			}
		}
		if ( ! $noecSeen ) {
			$isNoecActive = false;
		}
		$qp = array();
		@parse_str( $query, $qp );
		if ( is_array( $qp ) && ! empty( $qp ) ) {
			foreach ( $qp as $k => $v ) {
				$kl = strtolower( (string) $k );
				if ( isset( $excludedQueryKeys[ $kl ] ) ) {
					return;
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
							return;
						}
					}
				}
			}
		}
	}
	if ( 1 === preg_match( '#\.[a-z0-9]{1,8}$#i', $normPath ) && 1 !== preg_match( '#\.(php|html?)$#i', $normPath ) ) {
		return;
	}

	/* -----------------------------------------------------------------
	 * 3. Load guarded pure-data runtime config.php (v3, legacy config.json fallback)
	 * --------------------------------------------------------------- */

	$root = WP_CONTENT_DIR . '/cache/feathercache/';
	if ( ! is_dir( $root ) ) {
		return;
	}
	$cfgRaw = @file_get_contents( $root . 'config.php' );
	if ( ! is_string( $cfgRaw ) || '' === $cfgRaw ) {
		$cfgRaw = @file_get_contents( $root . 'config.json' );
	}
	if ( ! is_string( $cfgRaw ) || '' === $cfgRaw ) {
		return;
	}
	if ( 0 === strpos( $cfgRaw, '<?php' ) ) {
		$nlPos  = strpos( $cfgRaw, "\n" );
		$cfgRaw = ( false !== $nlPos ) ? substr( $cfgRaw, $nlPos + 1 ) : '';
	}
	$cfg = json_decode( $cfgRaw, true );
	if ( ! is_array( $cfg ) || empty( $cfg['v'] ) || (int) $cfg['v'] < 3 ) {
		return;
	}

	$homeBase = '';
	if ( isset( $cfg['home_base'] ) && is_string( $cfg['home_base'] ) ) {
		$hbTrim = trim( $cfg['home_base'], " \t\n\r\0\x0B/" );
		if ( '' !== $hbTrim ) {
			$homeBase = '/' . $hbTrim;
		}
	}
	$normRelPath = $normPath;
	if ( '' !== $homeBase ) {
		if ( $normPath === $homeBase ) {
			$normRelPath = '/';
		} elseif ( 0 === strpos( $normPath, $homeBase . '/' ) ) {
			$normSub     = substr( $normPath, strlen( $homeBase ) );
			$normRelPath = ( false !== $normSub && '' !== $normSub ) ? $normSub : '/';
		}
	}
	if ( $normRelPath !== $normPath && 1 === preg_match( $adminPattern, $normRelPath ) ) {
		return;
	}

	// Evaluate `?noec` authorization (v2.4.0 anti-DoS hardening):
	// Allowed ONLY when (a) noec_pub=1, (b) logged-in WP cookie present, OR (c) constant-time token match.
	// Unauthorized anonymous `?noec=1` is ignored and stripped below so attackers hit static cache (0 origin DoS).
	$isNoecActive = false;
	if ( $noecParamFound ) {
		$noecPub  = ! empty( $cfg['noec_pub'] );
		$noecTok  = ( isset( $cfg['noec_tok'] ) && is_string( $cfg['noec_tok'] ) ) ? strtolower( $cfg['noec_tok'] ) : '';
		$hasWpLog = false;
		if ( ! empty( $_COOKIE ) && is_array( $_COOKIE ) ) {
			foreach ( array_keys( $_COOKIE ) as $ck ) {
				if ( is_string( $ck ) && 0 === strpos( $ck, 'wordpress_logged_in_' ) ) {
					$hasWpLog = true;
					break;
				}
			}
		}
		if ( null === $noecRawVal ) {
			$isNoecActive = $noecPub || $hasWpLog;
		} elseif ( ! in_array( $noecRawVal, array( '0', 'false', 'off', 'no', '' ), true ) ) {
			if ( '' !== $noecTok && hash_equals( $noecTok, $noecRawVal ) ) {
				$isNoecActive = true;
			} elseif ( $noecPub || $hasWpLog ) {
				$isNoecActive = true;
			}
		}
	}

	// Emit diagnostic bypass headers ONLY for authorized frontend requests after subdirectory admin checks
	// and config load so `serve_header=0` is respected and CDN/LiteSpeed layers never cache diagnostic bypasses.
	if ( $isNoecActive ) {
		if ( ! headers_sent() ) {
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0', true );
			header( 'CDN-Cache-Control: no-store', true );
			header( 'Pragma: no-cache', true );
			header( 'X-LiteSpeed-Cache-Control: no-cache', true );
			if ( ! empty( $cfg['hdr'] ) ) {
				header( 'X-FeatherCache: BYPASS (noec)', true );
			}
		}
		return;
	}

	/* -----------------------------------------------------------------
	 * 4. Request cookies, query normalization & custom path exclusions
	 * --------------------------------------------------------------- */

	$extraCookiePrefixes = ( isset( $cfg['ck_ex'] ) && is_array( $cfg['ck_ex'] ) ) ? $cfg['ck_ex'] : array();
	$bypassPrefixes      = array(
		'wordpress_logged_in_',
		'wordpress_sec_',
		'wp-postpass_',
		'comment_author_',
		'edd_items_in_cart',
		'yith_wcwl_session_',
		'elementor_preview',
		'trp_edit_translation',
	);

	if ( ! empty( $_COOKIE ) && is_array( $_COOKIE ) ) {
		foreach ( $_COOKIE as $ckName => $ckVal ) {
			if ( ! is_string( $ckName ) || '' === $ckName ) {
				continue;
			}
			if ( 1 === preg_match( '/^wordpress_[0-9a-f]{32}$/', $ckName ) ) {
				return;
			}
			if ( 'woocommerce_items_in_cart' === $ckName ) {
				$v = trim( (string) $ckVal );
				if ( '' !== $v && '0' !== $v ) {
					return;
				}
				continue;
			}
			if ( 'woocommerce_cart_hash' === $ckName ) {
				if ( '' !== trim( (string) $ckVal ) ) {
					return;
				}
				continue;
			}
			foreach ( $bypassPrefixes as $pfx ) {
				if ( 0 === strpos( $ckName, $pfx ) ) {
					return;
				}
			}
			foreach ( $extraCookiePrefixes as $pfx ) {
				if ( is_string( $pfx ) && '' !== $pfx && 0 === strpos( $ckName, $pfx ) ) {
					return;
				}
			}
		}
	}

	$wl  = ( isset( $cfg['wl'] ) && is_array( $cfg['wl'] ) ) ? $cfg['wl'] : array();
	$ign = ( isset( $cfg['ign'] ) && is_array( $cfg['ign'] ) ) ? $cfg['ign'] : array(
		'utm_*', 'mtm_*', 'pk_*', 'hsa_*', 'gclid', 'gclsrc', 'dclid', 'gbraid', 'wbraid',
		'gad_source', 'gad_campaignid', 'srsltid', '_ga', '_gl', '_gac', 'fbclid',
		'fb_action_ids', 'fb_action_types', 'fb_source', 'fb_ref', 'fbadid', 'igshid',
		'ttclid', 'msclkid', 'li_fat_id', 'epik', 'twclid', 'yclid', 'sclid', 'mc_cid',
		'mc_eid', '_hsenc', '_hsmi', '_kx', 'trk', 'si', 'vgo_ee',
	);

	$normQuery = '';
	if ( '' !== $query ) {
		$params = array();
		parse_str( $query, $params );
		foreach ( $params as $k => $v ) {
			$ks    = (string) $k;
			$lower = strtolower( $ks );
			// Strip non-bypass `noec` params (falsy or unauthorized anonymous probes) so static cache hits cleanly.
			if ( 'noec' === $lower && ! is_array( $v ) ) {
				continue;
			}
			$ignored = false;
			foreach ( $ign as $rule ) {
				if ( ! is_string( $rule ) || '' === $rule ) {
					continue;
				}
				$r   = strtolower( $rule );
				$len = strlen( $r );
				if ( $len > 1 && '*' === $r[ $len - 1 ] ) {
					if ( 0 === strpos( $lower, substr( $r, 0, $len - 1 ) ) ) {
						$ignored = true;
						break;
					}
				} elseif ( $lower === $r ) {
					$ignored = true;
					break;
				}
			}
			if ( $ignored ) {
				continue;
			}
			if ( ! in_array( $ks, $wl, true ) ) {
				return; // Non-whitelisted parameter -> dynamic URL.
			}
		}
		$keep = array();
		foreach ( $wl as $k ) {
			if ( is_string( $k ) && array_key_exists( $k, $params ) ) {
				$keep[ $k ] = $params[ $k ];
			}
		}
		ksort( $keep );
		$normQuery = $keep ? http_build_query( $keep ) : '';
	}

	$langPrefixes   = ( isset( $cfg['lang_prefixes'] ) && is_array( $cfg['lang_prefixes'] ) ) ? $cfg['lang_prefixes'] : array();
	$hasExplicitPfx = false;
	$langStripped   = '';
	if ( '/' !== $normRelPath && ! empty( $langPrefixes ) ) {
		$lowerPath = strtolower( $normRelPath );
		foreach ( $langPrefixes as $slug ) {
			if ( ! is_string( $slug ) || '' === $slug ) {
				continue;
			}
			$s = '/' . trim( strtolower( $slug ), '/' );
			if ( $lowerPath === $s ) {
				$hasExplicitPfx = true;
				$langStripped   = '/';
				break;
			}
			if ( 0 === strpos( $lowerPath, $s . '/' ) ) {
				$hasExplicitPfx = true;
				$langStripped   = substr( $normRelPath, strlen( $s ) );
				break;
			}
		}
	}

	if ( isset( $cfg['ex'] ) && is_array( $cfg['ex'] ) ) {
		foreach ( $cfg['ex'] as $ex ) {
			if ( ! is_string( $ex ) || '' === $ex ) {
				continue;
			}
			if ( '#' === $ex[0] ) {
				if ( 1 === @preg_match( $ex, $normPath ) || ( $normRelPath !== $normPath && 1 === @preg_match( $ex, $normRelPath ) ) ) {
					return;
				}
			} elseif ( 0 === strpos( $normPath, $ex )
				|| ( $normRelPath !== $normPath && 0 === strpos( $normRelPath, $ex ) )
				|| ( '' !== $langStripped && '/' !== $ex && 0 === strpos( $langStripped, $ex ) )
			) {
				return;
			}
		}
	}

	/* -----------------------------------------------------------------
	 * 5. View detection (Client Hints -> UA) + Multilingual key
	 * --------------------------------------------------------------- */

	$view = 'd';
	if ( ! empty( $cfg['mobile'] ) ) {
		$isMobile  = false;
		$chDecided = false;
		if ( isset( $_SERVER['HTTP_SEC_CH_UA_MOBILE'] ) ) {
			$ch = trim( (string) $_SERVER['HTTP_SEC_CH_UA_MOBILE'] );
			if ( '?1' === $ch ) {
				$isMobile  = true;
				$chDecided = true;
			} elseif ( '?0' === $ch ) {
				$isMobile  = false;
				$chDecided = true;
			}
		}
		if ( ! $chDecided
			&& isset( $_SERVER['HTTP_USER_AGENT'] )
			&& 1 === preg_match( '/(iphone|ipod|blackberry|opera mini|opera mobi|iemobile|windows phone|mobile)/i', (string) $_SERVER['HTTP_USER_AGENT'] ) ) {
			$isMobile = true;
		}
		if ( $isMobile ) {
			$view = 'm';
		}
	}

	// TranslatePress Automatic Language Detection: let first-visit root '/'
	// without trp_language cookie reach WP so redirect logic can run.
	if ( ! empty( $cfg['ald'] ) && '/' === $normRelPath && empty( $_COOKIE['trp_language'] ) && ! empty( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) ) {
		return;
	}

	$langCookieName   = '';
	$langCookieVal    = '';
	$rawLangCookieVal = '';
	$langSuffix       = '';
	$usedLangCookie   = false;

	$langMap = array(
		'trp_language'             => 'trp',
		'wp-wpml_current_language' => 'wpml',
		'pll_language'             => 'pll',
	);
	foreach ( $langMap as $cName => $cPfx ) {
		if ( isset( $_COOKIE[ $cName ] ) && is_string( $_COOKIE[ $cName ] ) ) {
			$v = trim( $_COOKIE[ $cName ] );
			if ( 1 === preg_match( '/^[a-zA-Z]{2,3}([_-][a-zA-Z0-9]{2,8})?$/', $v ) ) {
				$langCookieName   = $cName;
				$rawLangCookieVal = $v;
				$langCookieVal    = strtolower( $v );
				if ( ! $hasExplicitPfx ) {
					$langSuffix     = '|' . $cPfx . ':' . $langCookieVal;
					$usedLangCookie = true;
				}
				break;
			}
		}
	}

	$key = $scheme . '://' . $host . $path . ( '' !== $normQuery ? '?' . $normQuery : '' ) . $langSuffix;

	/* -----------------------------------------------------------------
	 * 6. Authenticated SWR background revalidation bypass (HMAC check)
	 * --------------------------------------------------------------- */

	if ( isset( $_SERVER['HTTP_X_EVOLUTIONCACHE_REVALIDATE'] ) && ! empty( $cfg['rv_secret'] ) ) {
		$hdrVal = trim( (string) $_SERVER['HTTP_X_EVOLUTIONCACHE_REVALIDATE'] );
		$dot    = strpos( $hdrVal, '.' );
		if ( false !== $dot ) {
			$ts  = substr( $hdrVal, 0, $dot );
			$sig = substr( $hdrVal, $dot + 1 );
			if ( ctype_digit( $ts ) && abs( time() - (int) $ts ) <= 30 ) {
				$expected = hash_hmac( 'sha256', $ts . '|' . $key . '|' . $view, (string) $cfg['rv_secret'] );
				if ( hash_equals( $expected, $sig ) ) {
					if ( function_exists( 'ignore_user_abort' ) ) {
						@ignore_user_abort( true );
					}
					if ( ! defined( 'FEATHERCACHE_REVALIDATE_BYPASS' ) ) {
						define( 'FEATHERCACHE_REVALIDATE_BYPASS', true );
					}
					return; // Let a clean WP process rebuild and atomically overwrite cache.
				}
			}
		}
	}

	/* -----------------------------------------------------------------
	 * 7. Metadata-only lookup (~200B read — ZERO uncompressed HTML IO)
	 * --------------------------------------------------------------- */

	$hash     = hash( 'sha256', $key );
	$dir      = $root . $view . '/' . substr( $hash, 0, 2 ) . '/';
	$metaFile = $dir . $hash . '.meta.json';
	$htmlFile = $dir . $hash . '.html';

	if ( ! is_readable( $metaFile ) || ! is_readable( $htmlFile ) ) {
		return;
	}

	$metaRaw = @file_get_contents( $metaFile );
	if ( ! is_string( $metaRaw ) || '' === $metaRaw ) {
		return;
	}
	$meta = json_decode( $metaRaw, true );
	if ( ! is_array( $meta ) || empty( $meta['v'] ) || (int) $meta['v'] < 3 || ! isset( $meta['t'] ) ) {
		return;
	}

	// Hard flush generation check: NEVER serve stale across a hard flush.
	if ( isset( $cfg['gen'] ) && ( ! isset( $meta['g'] ) || (int) $meta['g'] !== (int) $cfg['gen'] ) ) {
		return;
	}

	$now = time();
	$age = max( 0, $now - (int) $meta['t'] );
	$ttl = isset( $meta['ttl'] ) ? (int) $meta['ttl'] : ( isset( $cfg['ttl'] ) ? (int) $cfg['ttl'] : 3600 );
	$swr = isset( $meta['swr'] ) ? (int) $meta['swr'] : ( isset( $cfg['swr'] ) ? (int) $cfg['swr'] : 86400 );

	$isSoft  = ! empty( $meta['soft'] );
	$isFresh = ( $age <= $ttl ) && ! $isSoft;
	$isStale = ! $isFresh && $swr > 0 && ( $age <= ( $ttl + $swr ) );

	if ( ! $isFresh && ! $isStale ) {
		return; // Hard expired.
	}

	/* -----------------------------------------------------------------
	 * 8. Negotiate best pure-body encoding (br -> gzip -> plain)
	 *    Verify sidecar mtime >= .html mtime to prevent stale mismatch.
	 * --------------------------------------------------------------- */

	$ae         = isset( $_SERVER['HTTP_ACCEPT_ENCODING'] ) ? strtolower( (string) $_SERVER['HTTP_ACCEPT_ENCODING'] ) : '';
	$htmlMtime  = (int) @filemtime( $htmlFile );
	$targetFile = $htmlFile;
	$encoding   = '';

	$brFile = $dir . $hash . '.html.br';
	$gzFile = $dir . $hash . '.html.gz';

	if ( ! empty( $cfg['br'] ) && false !== strpos( $ae, 'br' )
		&& is_readable( $brFile ) && (int) @filemtime( $brFile ) >= $htmlMtime ) {
		$targetFile = $brFile;
		$encoding   = 'br';
	} elseif ( ! empty( $cfg['gzip'] ) && false !== strpos( $ae, 'gzip' )
		&& is_readable( $gzFile ) && (int) @filemtime( $gzFile ) >= $htmlMtime ) {
		$targetFile = $gzFile;
		$encoding   = 'gzip';
	}

	$contentLen = @filesize( $targetFile );
	if ( false === $contentLen || $contentLen <= 0 ) {
		return;
	}

	// Prevent double-gzip/corrupt streams when PHP zlib.output_compression is on.
	if ( function_exists( 'ini_set' ) ) {
		@ini_set( 'zlib.output_compression', '0' );
	}

	$contentType = ( isset( $meta['ct'] ) && is_string( $meta['ct'] ) && '' !== $meta['ct'] )
		? $meta['ct']
		: 'text/html; charset=UTF-8';
	$etag        = ( isset( $meta['etag'] ) && is_string( $meta['etag'] ) ) ? $meta['etag'] : '';
	$varyHeader  = ! empty( $cfg['mobile'] ) ? 'Accept-Encoding, User-Agent, Sec-CH-UA-Mobile' : 'Accept-Encoding';
	$suppressPub = $usedLangCookie || ! empty( $meta['trp_cookie'] );

	/* -----------------------------------------------------------------
	 * 9A. FRESH HIT PATH (304 / Early Hints / LiteSpeed Tags / readfile)
	 * --------------------------------------------------------------- */

	if ( $isFresh ) {
		$remTtl = max( 0, $ttl - $age );
		if ( $suppressPub ) {
			$cacheControl = 'private, max-age=0, must-revalidate';
		} else {
			$cacheControl = 'public, max-age=0, must-revalidate, s-maxage=' . $remTtl
				. ( $swr > 0 ? ', stale-while-revalidate=' . $swr : '' );
		}

		// Conditional GET (ETag first, weak-comparison compliant with RFC 9110, then Last-Modified) -> 0 bytes body IO!
		$is304 = false;
		if ( '' !== $etag && isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) ) {
			$inm = trim( (string) $_SERVER['HTTP_IF_NONE_MATCH'] );
			if ( '*' === $inm ) {
				$is304 = true;
			} else {
				$normEtag = ( 0 === strpos( $etag, 'W/' ) ) ? substr( $etag, 2 ) : $etag;
				foreach ( explode( ',', $inm ) as $cand ) {
					$c = trim( $cand );
					if ( 0 === strpos( $c, 'W/' ) ) {
						$c = substr( $c, 2 );
					}
					if ( '' !== $c && $c === $normEtag ) {
						$is304 = true;
						break;
					}
				}
			}
		} elseif ( $htmlMtime > 0 && isset( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) ) {
			$ims = strtotime( (string) $_SERVER['HTTP_IF_MODIFIED_SINCE'] );
			if ( false !== $ims && $ims >= $htmlMtime ) {
				$is304 = true;
			}
		}

		if ( $is304 ) {
			header( 'Cache-Control: ' . $cacheControl );
			header( 'Vary: ' . $varyHeader );
			header( 'Age: ' . $age );
			if ( '' !== $etag ) {
				header( 'ETag: ' . $etag );
			}
			if ( $htmlMtime > 0 ) {
				header( 'Last-Modified: ' . gmdate( 'D, d M Y H:i:s', $htmlMtime ) . ' GMT' );
			}
			if ( ! empty( $cfg['hdr'] ) ) {
				header( 'X-FeatherCache: HIT-304 (' . $view . ')' );
			}
			http_response_code( 304 );
			exit;
		}

		header( 'Content-Type: ' . $contentType );
		header( 'Cache-Control: ' . $cacheControl );
		header( 'Vary: ' . $varyHeader );
		header( 'Age: ' . $age );
		if ( '' !== $etag ) {
			header( 'ETag: ' . $etag );
		}
		if ( $htmlMtime > 0 ) {
			header( 'Last-Modified: ' . gmdate( 'D, d M Y H:i:s', $htmlMtime ) . ' GMT' );
		}
		if ( '' !== $encoding ) {
			header( 'Content-Encoding: ' . $encoding );
		}
		header( 'Content-Length: ' . (string) $contentLen );

		// Cloudflare 103 Early Hints via HTTP Link: headers.
		if ( ! empty( $meta['preload_links'] ) && is_array( $meta['preload_links'] ) ) {
			foreach ( $meta['preload_links'] as $linkHdr ) {
				if ( is_string( $linkHdr ) && '' !== $linkHdr && false === strpos( $linkHdr, "\r" ) && false === strpos( $linkHdr, "\n" ) ) {
					header( 'Link: ' . $linkHdr, false );
				}
			}
		}

		// Hostinger / LiteSpeed server cache synergy (strictly gated to LiteSpeed environments).
		$isLsEnv = isset( $_SERVER['X-LSCACHE'] ) || isset( $_SERVER['LITESPEED_SERVER_TYPE'] )
			|| ( isset( $_SERVER['SERVER_SOFTWARE'] ) && false !== stripos( (string) $_SERVER['SERVER_SOFTWARE'], 'litespeed' ) );
		if ( ! empty( $cfg['ls'] ) && $isLsEnv ) {
			if ( ! $suppressPub ) {
				$normIdx = preg_replace( '#/page/[0-9]+/?$#i', '/', $path );
				$normIdx = ( is_string( $normIdx ) && '/' !== $normIdx ) ? '/' . trim( $normIdx, '/' ) . '/' : '/';
				$uTag    = 'ec_u_' . substr( hash( 'sha256', $normIdx ), 0, 12 );
				header( 'X-LiteSpeed-Cache-Control: public, max-age=' . $remTtl );
				header( 'X-LiteSpeed-Tag: ec_all, ' . $uTag );
				header( 'X-LiteSpeed-Vary: cookie=trp_language' . ( ! empty( $cfg['mobile'] ) ? ',ismobile' : '' ) );
			} else {
				header( 'X-LiteSpeed-Cache-Control: no-cache' );
			}
		}

		if ( ! empty( $cfg['hdr'] ) ) {
			header( 'X-FeatherCache: HIT (' . $view . ')' );
		}

		if ( 'HEAD' === $method ) {
			exit;
		}

		readfile( $targetFile );
		exit;
	}

	/* -----------------------------------------------------------------
	 * 9B. STALE-WHILE-REVALIDATE PATH (STRICT NO-STORE + ASYNC LOOPBACK)
	 * --------------------------------------------------------------- */

	$canAsyncFinish   = ( 'cli-server' !== PHP_SAPI )
		&& ( function_exists( 'litespeed_finish_request' ) || function_exists( 'fastcgi_finish_request' ) );
	$targetHost       = ! empty( $cfg['home_host'] ) ? strtolower( (string) $cfg['home_host'] ) : '';
	$loopbackEligible = $canAsyncFinish
		&& ! empty( $cfg['rv_secret'] )
		&& '' !== $targetHost
		&& $targetHost === $host
		&& 1 !== preg_match( '/^(localhost|127\.|10\.|192\.168\.|169\.254\.|172\.(1[6-9]|2[0-9]|3[01])\.|\[?::1\]?$)/', $targetHost );
	$canTriggerReval  = ( 'GET' === $method );

	// Single-flight non-blocking lock with 30s revalidation cooldown (ONLY consume on valid GET revalidation).
	$lockFile    = $root . 'locks/' . $hash . '.lock';
	$shouldReval = false;
	if ( $canTriggerReval ) {
		$lockFp = @fopen( $lockFile, 'c+' );
		if ( is_resource( $lockFp ) ) {
			if ( @flock( $lockFp, LOCK_EX | LOCK_NB ) ) {
				$lastReval = (int) trim( (string) stream_get_contents( $lockFp ) );
				if ( ( $now - $lastReval ) >= 30 ) {
					$shouldReval = true;
					ftruncate( $lockFp, 0 );
					rewind( $lockFp );
					fwrite( $lockFp, (string) $now );
					fflush( $lockFp );
				}
				@flock( $lockFp, LOCK_UN );
			}
			@fclose( $lockFp );
		}
	}

	// If we should revalidate AND cannot do an eligible async loopback (e.g. php -S, mod_php, or local/alias host),
	// fall through cleanly to WordPress so the single winning request refreshes the page without stalling stale.
	if ( $shouldReval && ! $loopbackEligible && 'GET' === $method ) {
		return;
	}

	// STRICT STALE HEADERS: NEVER emit public or s-maxage on a stale response!
	header( 'Content-Type: ' . $contentType );
	header( 'Cache-Control: private, no-store, no-cache, max-age=0' );
	header( 'CDN-Cache-Control: no-store' );
	header( 'X-LiteSpeed-Cache-Control: no-cache' );
	header( 'Vary: ' . $varyHeader );
	if ( '' !== $encoding ) {
		header( 'Content-Encoding: ' . $encoding );
	}
	header( 'Content-Length: ' . (string) $contentLen );

	$doLoopback = $shouldReval && $loopbackEligible && 'GET' === $method;
	if ( $doLoopback ) {
		header( 'Connection: close' );
	}
	if ( ! empty( $cfg['hdr'] ) ) {
		header( 'X-FeatherCache: ' . ( $doLoopback ? 'STALE-REVALIDATING' : 'STALE' ) . ' (' . $view . ')' );
	}

	if ( 'HEAD' === $method ) {
		exit;
	}

	readfile( $targetFile );

	if ( $doLoopback ) {
		if ( function_exists( 'ignore_user_abort' ) ) {
			@ignore_user_abort( true );
		}
		if ( function_exists( 'litespeed_finish_request' ) ) {
			@litespeed_finish_request();
		} elseif ( function_exists( 'fastcgi_finish_request' ) ) {
			@fastcgi_finish_request();
		}

		// Fire 1 ultra-short-timeout same-origin loopback GET to a fresh clean PHP process.
		// SSRF-hardened: strictly connects ONLY to verified non-private home_host on port 80 or 443.
		$port   = $https ? 443 : 80;
		$remote = ( $https ? 'ssl://' : 'tcp://' ) . $targetHost . ':' . $port;
		$ctx    = stream_context_create(
			array(
				'ssl' => array(
					'verify_peer'      => true,
					'verify_peer_name' => true,
					'SNI_enabled'      => true,
					'peer_name'        => $targetHost,
				),
			)
		);
		$errno  = 0;
		$errstr = '';
		$sock   = function_exists( 'stream_socket_client' )
			? @stream_socket_client( $remote, $errno, $errstr, 1.0, STREAM_CLIENT_CONNECT, $ctx )
			: false;
		if ( is_resource( $sock ) ) {
			@stream_set_timeout( $sock, 1 );
			$ts  = (string) time();
			$sig = hash_hmac( 'sha256', $ts . '|' . $key . '|' . $view, (string) $cfg['rv_secret'] );
			$ua  = ( 'm' === $view )
				? 'Mozilla/5.0 (Linux; Android 11; moto g power) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Mobile Safari/537.36 EvolutionCache-Revalidator/2.0'
				: 'EvolutionCache-Revalidator/2.0';
			$req = 'GET ' . $uri . " HTTP/1.1\r\n"
				. 'Host: ' . $targetHost . "\r\n"
				. 'User-Agent: ' . $ua . "\r\n"
				. "Accept-Encoding: identity\r\n"
				. 'X-EvolutionCache-Revalidate: ' . $ts . '.' . $sig . "\r\n";
			if ( $usedLangCookie && '' !== $langCookieName && '' !== $rawLangCookieVal ) {
				$req .= 'Cookie: ' . $langCookieName . '=' . $rawLangCookieVal . "\r\n";
			}
			$req .= "Connection: close\r\n\r\n";
			@fwrite( $sock, $req );
			@usleep( 50000 ); // 50ms handoff to upstream worker, then detach.
			@fclose( $sock );
		}
	}

	exit;
} )();
