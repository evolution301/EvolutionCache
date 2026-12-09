<?php
/**
 * Output pipeline: buffers the rendered page once per cache miss, orchestrates
 * v2.0 frontend optimization modules in strict deterministic order (each
 * independently fail-open), commits <head> Slot 1/2/3 injections, emits MISS
 * & LiteSpeed headers, and writes the cached page.
 *
 * Cache hits never reach WordPress at all (see advanced-cache.php).
 *
 * @package FeatherCache
 */

namespace FeatherCache;

use FeatherCache\Html\HeadInjector;
use FeatherCache\Html\HtmlContext;
use FeatherCache\Html\SafeScanner;

defined( 'ABSPATH' ) || exit;

final class HtmlPipeline {

	/** @var array<string,bool> */
	private static $logged = array();

	/**
	 * Lazily load v2.0 Html/* and Opt/* modules so bare `require` ordering in
	 * tests or legacy bootstraps can never trigger duplicate class declarations.
	 */
	private static function ensureModulesLoaded(): void {
		$map = array(
			'\\FeatherCache\\Html\\SafeScanner'  => __DIR__ . '/Html/SafeScanner.php',
			'\\FeatherCache\\Html\\HtmlContext'  => __DIR__ . '/Html/HtmlContext.php',
			'\\FeatherCache\\Html\\HeadInjector' => __DIR__ . '/Html/HeadInjector.php',
			'\\FeatherCache\\Opt\\CssMinifier'   => __DIR__ . '/Opt/CssMinifier.php',
			'\\FeatherCache\\Opt\\CssSplitter'   => __DIR__ . '/Opt/CssSplitter.php',
			'\\FeatherCache\\Opt\\Js'            => __DIR__ . '/Opt/Js.php',
			'\\FeatherCache\\Opt\\FontMetrics'   => __DIR__ . '/Opt/FontMetrics.php',
			'\\FeatherCache\\Opt\\Fonts'         => __DIR__ . '/Opt/Fonts.php',
			'\\FeatherCache\\Opt\\ImageQueue'    => __DIR__ . '/Opt/ImageQueue.php',
			'\\FeatherCache\\Opt\\Embeds'        => __DIR__ . '/Opt/Embeds.php',
			'\\FeatherCache\\Opt\\Sections'      => __DIR__ . '/Opt/Sections.php',
		);
		foreach ( $map as $class => $file ) {
			if ( ! class_exists( $class, false ) && is_file( $file ) ) {
				require_once $file;
			}
		}
	}

	public static function boot(): void {
		self::ensureModulesLoaded();

		// SWR background revalidator detaches after 50ms handoff; keep rendering to disk.
		if ( defined( 'FEATHERCACHE_REVALIDATE_BYPASS' ) && FEATHERCACHE_REVALIDATE_BYPASS ) {
			if ( function_exists( 'ignore_user_abort' ) ) {
				@ignore_user_abort( true );
			}
		}

		$sett     = Options::all();
		$safeMode = Options::isSafeMode();

		// Emit explicit diagnostic bypass headers for frontend GET/HEAD `?noec=1` requests
		// BEFORE anyModuleActive() so `?noec=1` always locks `no-store` even when all modules are off
		// (never on wp-admin, REST, AJAX, CLI, Cron, or mutating HTTP methods).
		$reqMethod = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';
		$isFront   = ( 'GET' === $reqMethod || 'HEAD' === $reqMethod )
			&& ! ( defined( 'WP_CLI' ) && WP_CLI )
			&& ! ( defined( 'DOING_CRON' ) && DOING_CRON )
			&& ! ( defined( 'DOING_AJAX' ) && DOING_AJAX )
			&& ! ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			&& ! ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST )
			&& ! ( defined( 'WP_IMPORTING' ) && WP_IMPORTING )
			&& ! ( function_exists( 'is_admin' ) && is_admin() );
		$reqParsed   = $isFront ? KeyNormalizer::parseRequestUri( isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '' ) : null;
		$allowNoecPb = ! empty( $sett['noec_public'] )
			|| ( function_exists( 'current_user_can' ) && current_user_can( 'manage_options' ) );
		if ( null !== $reqParsed && KeyNormalizer::isNoecQuery( $reqParsed['query'], Options::noecToken(), $allowNoecPb ) ) {
			$homeBase = class_exists( Dropin::class )
				? Dropin::homeBase()
				: KeyNormalizer::normalizeHomeBase( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
			if ( ! KeyNormalizer::isHardExcludedPath( $reqParsed['path'], '', $homeBase, false ) ) {
				$emitNoecHeaders = static function () use ( $sett ): void {
					if ( ! headers_sent() ) {
						header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0', true );
						header( 'CDN-Cache-Control: no-store', true );
						header( 'Pragma: no-cache', true );
						header( 'X-LiteSpeed-Cache-Control: no-cache', true );
						if ( ! empty( $sett['serve_header'] ) ) {
							header( 'X-FeatherCache: BYPASS (noec)', true );
						}
					}
				};
				$emitNoecHeaders();
				if ( function_exists( 'add_filter' ) ) {
					add_filter(
						'wp_headers',
						static function ( $headers ) use ( $sett ) {
							if ( ! is_array( $headers ) ) {
								$headers = array();
							}
							$headers['Cache-Control']             = 'no-store, no-cache, must-revalidate, max-age=0';
							$headers['CDN-Cache-Control']         = 'no-store';
							$headers['Pragma']                    = 'no-cache';
							$headers['X-LiteSpeed-Cache-Control'] = 'no-cache';
							if ( ! empty( $sett['serve_header'] ) ) {
								$headers['X-FeatherCache'] = 'BYPASS (noec)';
							} else {
								unset( $headers['X-FeatherCache'] );
							}
							return $headers;
						},
						999999
					);
				}
				if ( function_exists( 'add_action' ) ) {
					add_action( 'send_headers', $emitNoecHeaders, 999999 );
					add_action( 'template_redirect', $emitNoecHeaders, 999999 );
				}
			}
			return;
		}

		if ( ! self::anyModuleActive( $sett, $safeMode ) ) {
			return; // Every module disabled — do not buffer at all.
		}

		// v2.0 decouples frontend optimization from page_cache=0 via CacheRules::isOptimizableRequest().
		if ( method_exists( CacheRules::class, 'isOptimizableRequest' ) ) {
			if ( ! CacheRules::isOptimizableRequest( $sett ) ) {
				return;
			}
		} elseif ( ! CacheRules::isCacheableRequest( $sett ) ) {
			return;
		}

		// Recognize real WP script handles (and paired inline blocks) before WP Hide / obfuscators rewrite id/src in OB.
		if ( ! $safeMode
			&& 'delay' === (string) ( $sett['js_mode'] ?? 'delay' )
			&& function_exists( 'add_filter' )
			&& class_exists( Opt\Js::class )
		) {
			if ( method_exists( Opt\Js::class, 'tagScriptHandle' ) ) {
				add_filter( 'script_loader_tag', array( Opt\Js::class, 'tagScriptHandle' ), 1, 3 );
			}
			if ( method_exists( Opt\Js::class, 'tagInlineScriptAttrs' ) ) {
				add_filter( 'wp_inline_script_attributes', array( Opt\Js::class, 'tagInlineScriptAttrs' ), 1, 2 );
			}
		}

		ob_start( array( __CLASS__, 'process' ) );
	}

	/**
	 * ob_start callback. Runs once per cache-miss page render.
	 */
	public static function process( string $html ): string {
		try {
			// Guard against REST/AJAX/XML-RPC defined after plugins_loaded (-999999).
			if ( defined( 'REST_REQUEST' ) || defined( 'DOING_AJAX' ) || defined( 'XMLRPC_REQUEST' ) ) {
				return self::stripMarkersFailOpen( $html );
			}
			if ( function_exists( 'headers_list' ) ) {
				foreach ( headers_list() as $hdr ) {
					if ( 0 === stripos( $hdr, 'content-type:' ) && false === stripos( $hdr, 'text/html' ) ) {
						return self::stripMarkersFailOpen( $html );
					}
				}
			}

			self::ensureModulesLoaded();
			$sett = Options::all();

			// http_response_code() returns false in CLI / after output — normalize false/0 -> 200.
			$rc     = function_exists( 'http_response_code' ) ? http_response_code() : 200;
			$status = ( is_int( $rc ) && $rc > 0 ) ? $rc : 200;

			// Absurdly small or large pages are left untouched (CPU/memory guard).
			if ( strlen( $html ) < 500 || strlen( $html ) > 4 * 1024 * 1024 ) {
				return self::stripMarkersFailOpen( $html );
			}
			$trimmedStart = ltrim( $html, " \t\n\r\0\x0B\xEF\xBB\xBF" );
			if ( '' === $trimmedStart || '<' !== $trimmedStart[0] || false === stripos( $html, '<html' ) ) {
				return self::stripMarkersFailOpen( $html );
			}

			// Resolve full normalized key descriptor (returns null on invalid Host/URI/query -> never poisons homepage!).
			$desc = CacheKey::buildDetailed( $sett );

			// Determine cacheability separately from frontend optimization!
			$cacheable = ( null !== $desc )
				&& ! empty( $sett['page_cache'] )
				&& CacheRules::isCacheableRequest( $sett )
				&& CacheRules::isCacheableResponse( $status );

			if ( null !== $desc ) {
				$key           = (string) $desc['key'];
				$mobile        = (bool) $desc['mobile'];
				$hasLangCookie = (bool) $desc['trp_cookie'];
				$reqPath       = (string) $desc['path'];
				$reqUrl        = $desc['scheme'] . '://' . $desc['host'] . $desc['path']
					. ( '' !== $desc['query'] ? '?' . $desc['query'] : '' );
			} else {
				$key           = '';
				$mobile        = ! empty( $sett['mobile_cache'] ) && CacheKey::isMobile();
				$hasLangCookie = false;
				$reqUri        = (string) ( $_SERVER['REQUEST_URI'] ?? '/' );
				$reqPath       = (string) ( parse_url( $reqUri, PHP_URL_PATH ) ?: '/' );
				$reqUrl        = self::buildRequestUrl( $reqUri );
			}

			// Emergency Safe Mode guarantees TRUE zero HTML/CSS/JS/Image/Section rewrites
			// (even when manual critical_css or WP 6.8+ speculationrules are present),
			// storing only the untouched page HTML when page_cache is enabled.
			if ( Options::isSafeMode() ) {
				$out          = self::stripMarkersFailOpen( $html );
				$preloadLinks = array();
			} else {
				// Single-pass structural analysis & HeadInjector shared across all optimizers.
				$ctx  = HtmlContext::analyze( $html, $reqUrl, $reqPath, $mobile );
				$head = new HeadInjector( $ctx );

				$fontsActive = self::isFontsActive( $sett );
				$cssActive   = self::isCssActive( $sett );
				$imgActive   = self::isImagesActive( $sett );
				$embedActive = ! isset( $sett['embed_facade'] ) || ! empty( $sett['embed_facade'] );
				$secActive   = ( ! isset( $sett['section_cv_auto'] ) || ! empty( $sett['section_cv_auto'] ) )
					|| ! empty( $sett['speculation_rules'] )
					|| ( null !== $ctx && $ctx->hasSpeculationRules );
				$a11yActive  = ! isset( $sett['a11y_fix'] ) || ! empty( $sett['a11y_fix'] );
				$jsActive    = 'off' !== (string) ( $sett['js_mode'] ?? 'delay' );
				$minifyHtml  = ! empty( $sett['minify_html'] );

				// Strict deterministic v2.0 execution order (each step independently fail-open):
				// HtmlContext -> Fonts -> Css -> Images -> Embeds -> Sections -> A11y -> Js -> HeadInjector::commit -> minifyHtml
				$out = self::apply(
					function ( string $h ) use ( $sett, $ctx, $head ) {
						return Opt\Fonts::process( $h, $sett, $ctx, $head );
					},
					$html,
					$fontsActive,
					'fonts'
				);
				$out = self::apply(
					function ( string $h ) use ( $sett, $ctx, $head ) {
						return Opt\Css::process( $h, $sett, $ctx, $head );
					},
					$out,
					$cssActive,
					'css'
				);
				$out = self::apply(
					function ( string $h ) use ( $sett, $ctx, $head ) {
						return Opt\Images::process( $h, $sett, $ctx, $head );
					},
					$out,
					$imgActive,
					'images'
				);
				$out = self::apply(
					function ( string $h ) use ( $sett, $ctx ) {
						return Opt\Embeds::process( $h, $sett, $ctx );
					},
					$out,
					$embedActive,
					'embeds'
				);
				$out = self::apply(
					function ( string $h ) use ( $sett, $ctx ) {
						return Opt\Sections::process( $h, $sett, $ctx );
					},
					$out,
					$secActive,
					'sections'
				);
				$out = self::apply(
					function ( string $h ) use ( $sett ) {
						return Opt\A11y::process( $h, $sett );
					},
					$out,
					$a11yActive,
					'a11y'
				);
				$out = self::apply(
					function ( string $h ) use ( $sett ) {
						return Opt\Js::process( $h, $sett );
					},
					$out,
					$jsActive,
					'js'
				);
				if ( false !== stripos( $out, 'data-ec-h' ) ) {
					$out = self::stripMarkersFailOpen( $out );
				}
				$out = self::apply(
					function ( string $h ) use ( $head ) {
						return $head->commit( $h );
					},
					$out,
					true,
					'head'
				);
				$out = self::apply(
					function ( string $h ) use ( $sett ) {
						return self::minifyHtml( $h, $sett );
					},
					$out,
					$minifyHtml,
					'minifyHtml'
				);
				$preloadLinks = $head->httpLinkHeaders();
			}

			// Emit MISS/REVALIDATED headers & store cached page ONLY when cacheable and headers are clean.
			$isSwrRebuild = defined( 'FEATHERCACHE_REVALIDATE_BYPASS' ) && FEATHERCACHE_REVALIDATE_BYPASS;
			if ( $cacheable && ! headers_sent() ) {
				if ( class_exists( '\\FeatherCache\\ServerBridge' ) && method_exists( ServerBridge::class, 'emitCacheHeaders' ) ) {
					ServerBridge::emitCacheHeaders( (int) ( $sett['cache_ttl'] ?? 3600 ), $reqPath, $mobile, $hasLangCookie, $isSwrRebuild );
				} elseif ( ! empty( $sett['serve_header'] ) ) {
					@header( 'X-FeatherCache: ' . ( $isSwrRebuild ? 'REVALIDATED' : 'MISS' ) . ' (' . ( $mobile ? 'm' : 'd' ) . ')' );
				}
				foreach ( $preloadLinks as $linkHeader ) {
					@header( 'Link: ' . $linkHeader, false );
				}

				self::storePage( $out, $sett, $key, $mobile, $reqUrl, $reqPath, $preloadLinks, $hasLangCookie );
			} elseif ( $cacheable && ( 'cli' === PHP_SAPI || $isSwrRebuild ) ) {
				// Allow CLI test harness (tests/run-tests.php) and detached SWR rebuilds to write cache cleanly.
				self::storePage( $out, $sett, $key, $mobile, $reqUrl, $reqPath, $preloadLinks, $hasLangCookie );
			}

			return $out;
		} catch ( \Throwable $e ) {
			self::log( 'pipeline: ' . $e->getMessage() );
			return self::stripMarkersFailOpen( $html ); // Fail-open: serve original HTML cleanly.
		}
	}

	private static function stripMarkersFailOpen( string $html ): string {
		if ( false === stripos( $html, 'data-ec-h' ) ) {
			return $html;
		}
		try {
			if ( class_exists( Opt\Js::class ) && method_exists( Opt\Js::class, 'stripHandleMarkers' ) ) {
				return Opt\Js::stripHandleMarkers( $html );
			}
		} catch ( \Throwable $_ ) { // phpcs:ignore
			// Fall through to raw HTML.
		}
		return $html;
	}

	/**
	 * Conservative HTML minification using SafeScanner (O(N) zero-backtrack
	 * raw-block shielding): strips non-conditional comments and collapses
	 * redundant line whitespace without touching <pre>, <textarea>, <script>,
	 * <style>, <noscript>, <template>, or <svg>.
	 */
	public static function minifyHtml( string $html, array $sett ): string {
		self::ensureModulesLoaded();
		// Shield raw blocks (keep comments unshielded so we can strip non-IE ones cleanly).
		list( $protected, $vault ) = SafeScanner::shieldRawBlocks(
			$html,
			array( 'pre', 'textarea', 'script', 'style', 'noscript', 'template', 'svg' ),
			false
		);

		// Remove comments except IE/Outlook conditionals (possessive quantifier avoids quadratic backtracking).
		$minified = preg_replace( '/<!--(?!\s*(?:\[if [^\]]+]|<!\[endif|<\/?\[))(?:(?!-->).)*+-->/s', '', $protected );
		if ( is_string( $minified ) ) {
			$minified = preg_replace( '/[ \t]*\r?\n[ \t]*/', "\n", $minified );
		}
		if ( is_string( $minified ) ) {
			$minified = preg_replace( '/\n{2,}/', "\n", $minified );
		}
		if ( ! is_string( $minified ) ) {
			return $html;
		}

		return SafeScanner::restore( $minified, $vault );
	}

	public static function log( string $message ): void {
		if ( isset( self::$logged[ $message ] ) ) {
			return;
		}
		self::$logged[ $message ] = true;
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( '[FeatherCache] ' . $message ); // phpcs:ignore
		}
	}

	private static function apply( callable $fn, string $html, bool $enabled, string $label ): string {
		if ( ! $enabled ) {
			return $html;
		}
		try {
			$result = $fn( $html );
			return ( is_string( $result ) && '' !== $result ) ? $result : $html;
		} catch ( \Throwable $e ) {
			self::log( 'module[' . $label . '] failed: ' . $e->getMessage() );
			return $html;
		}
	}

	private static function anyModuleActive( array $sett, bool $safeMode = false ): bool {
		if ( $safeMode ) {
			return ! empty( $sett['page_cache'] );
		}
		return ! empty( $sett['page_cache'] )
			|| self::isFontsActive( $sett )
			|| self::isCssActive( $sett )
			|| self::isImagesActive( $sett )
			|| ( ! isset( $sett['embed_facade'] ) || ! empty( $sett['embed_facade'] ) )
			|| ( ! isset( $sett['section_cv_auto'] ) || ! empty( $sett['section_cv_auto'] ) )
			|| ! empty( $sett['speculation_rules'] )
			|| ( ! isset( $sett['a11y_fix'] ) || ! empty( $sett['a11y_fix'] ) )
			|| 'off' !== (string) ( $sett['js_mode'] ?? 'delay' )
			|| ! empty( $sett['minify_html'] );
	}

	private static function isFontsActive( array $sett ): bool {
		return ! empty( $sett['fonts_preconnect'] )
			|| ( ! isset( $sett['fonts_preload'] ) || ! empty( $sett['fonts_preload'] ) )
			|| ( ! isset( $sett['fonts_metric_override'] ) || ! empty( $sett['fonts_metric_override'] ) )
			|| ! empty( $sett['fonts_hero_optional'] );
	}

	private static function isCssActive( array $sett ): bool {
		return ! empty( $sett['css_minify'] )
			|| ! empty( $sett['css_defer'] )
			|| ( ! isset( $sett['css_inline_optimize'] ) || ! empty( $sett['css_inline_optimize'] ) )
			|| ( ! isset( $sett['css_auto_critical'] ) || ! empty( $sett['css_auto_critical'] ) )
			|| ( ! isset( $sett['css_rucss_core'] ) || ! empty( $sett['css_rucss_core'] ) )
			|| ( ! isset( $sett['css_font_display'] ) || ! empty( $sett['css_font_display'] ) )
			|| ! empty( $sett['no_trans_boot'] )
			|| '' !== trim( (string) ( $sett['critical_css'] ?? '' ) );
	}

	private static function isImagesActive( array $sett ): bool {
		return ! empty( $sett['img_lazy'] )
			|| ! empty( $sett['img_lcp'] )
			|| ! empty( $sett['img_lcp_preload'] )
			|| ! empty( $sett['img_resize'] )
			|| ( ! isset( $sett['img_dimensions'] ) || ! empty( $sett['img_dimensions'] ) )
			|| ( ! isset( $sett['img_sizes_fix'] ) || ! empty( $sett['img_sizes_fix'] ) )
			|| ( ! isset( $sett['img_avif_webp'] ) || ! empty( $sett['img_avif_webp'] ) );
	}

	private static function buildRequestUrl( string $reqUri ): string {
		$scheme = ( function_exists( 'is_ssl' ) && is_ssl() ) ? 'https' : 'http';
		$host   = (string) ( $_SERVER['HTTP_HOST'] ?? parse_url( function_exists( 'home_url' ) ? home_url() : 'https://localhost', PHP_URL_HOST ) );
		if ( '' === $host ) {
			$host = 'localhost';
		}
		return $scheme . '://' . $host . $reqUri;
	}

	private static function storePage(
		string $html,
		array $sett,
		string $key,
		bool $mobile,
		string $reqUrl,
		string $reqPath,
		array $preloadLinks,
		bool $hasTrpCookie
	): void {
		$contentType = 'text/html; charset=UTF-8';
		if ( function_exists( 'headers_list' ) ) {
			foreach ( headers_list() as $header ) {
				if ( 0 === stripos( $header, 'content-type:' ) ) {
					$contentType = trim( substr( $header, 13 ) );
					break;
				}
			}
		}

		$ttl       = (int) ( $sett['cache_ttl'] ?? 3600 );
		$extraMeta = array(
			'preload_links' => $preloadLinks,
			'url'           => $reqUrl,
			'trp_cookie'    => $hasTrpCookie,
		);

		// Support v2.0 signature CacheStore::writePage($key, $html, $ttl, $mobile, $contentType, $extraMeta)
		// while remaining fail-safe against v1.3.3 signature during concurrent upgrades.
		try {
			$ref    = new \ReflectionMethod( CacheStore::class, 'writePage' );
			$params = $ref->getParameters();
			$first  = isset( $params[0] ) ? $params[0]->getName() : '';

			if ( 'mobile' === $first ) {
				// Legacy v1.3.3 order: ($mobile, $key, $html, $contentType, $ttl, $gzip)
				CacheStore::writePage( $mobile, $key, $html, $contentType, $ttl, ! empty( $sett['gzip'] ) );
			} else {
				CacheStore::writePage( $key, $html, $ttl, $mobile, $contentType, $extraMeta );
			}
		} catch ( \Throwable $e ) {
			self::log( 'storePage: ' . $e->getMessage() );
		}
	}
}
