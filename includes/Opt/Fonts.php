<?php
/**
 * Font optimization engine (strictly zero outbound requests — 1A compliant):
 *  - On-demand Google Fonts preconnect ONLY when the page actually loads
 *    Google Fonts, with mandatory crossorigin="anonymous" on fonts.gstatic.com
 *  - Bidirectional font preload governance:
 *      1) Strips mismatched-script existing <link rel="preload" as="font">
 *         (e.g. removes -latin.woff2 preloads on /ar/ RTL pages!)
 *      2) Preloads up to max 2 core local WOFF2 fonts matching active <html lang>
 *         script family in HeadInjector Slot 1
 *  - Appends &display=swap to Google Fonts URLs lacking display=
 *  - Optional fonts_hero_optional: marks preloaded <=35KB hero fonts as
 *    font-display:optional for mathematical CLS=0
 *  - Automatic static metric-override fallback @font-face generation (FontMetrics)
 *
 * Keeps Fonts_Hints compatibility shim for legacy feathercache.php bootstrap.
 *
 * @package FeatherCache
 */

namespace FeatherCache\Opt;

use FeatherCache\CacheStore;
use FeatherCache\Html\HeadInjector;
use FeatherCache\Html\HtmlContext;
use FeatherCache\Html\SafeScanner;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\\FeatherCache\\Html\\SafeScanner' ) ) {
	require_once dirname( __DIR__ ) . '/Html/SafeScanner.php';
}
if ( ! class_exists( '\\FeatherCache\\Html\\HtmlContext' ) ) {
	require_once dirname( __DIR__ ) . '/Html/HtmlContext.php';
}
if ( ! class_exists( '\\FeatherCache\\Html\\HeadInjector' ) ) {
	require_once dirname( __DIR__ ) . '/Html/HeadInjector.php';
}
if ( ! class_exists( '\\FeatherCache\\Opt\\FontMetrics' ) ) {
	require_once __DIR__ . '/FontMetrics.php';
}
if ( ! class_exists( '\\FeatherCache\\Opt\\CssMinifier' ) ) {
	require_once __DIR__ . '/CssMinifier.php';
}

final class Fonts {

	/** Strict max local WOFF2 file size (32KB) eligible for Slot 1 preload (prevents LCP bandwidth theft on Slow 4G). */
	const MAX_PRELOAD_FONT_BYTES = 32768;

	/** Max local WOFF2 file size (bytes) eligible for hero font-display:optional. */
	const MAX_OPTIONAL_FONT_BYTES = 32768;

	/**
	 * Bootstrap hook (intentionally no longer injects unconditional global
	 * preconnects via wp_resource_hints — Fonts::process() handles preconnect
	 * strictly on pages that actually reference Google Fonts).
	 */
	public static function boot(): void {
		// No-op: handled per-page inside HtmlPipeline via Fonts::process().
	}

	/**
	 * Backwards-compatible wp_resource_hints callback if invoked externally.
	 * Always includes crossorigin on fonts.gstatic.com.
	 */
	public static function hints( array $hints, string $relation_type ): array {
		if ( 'preconnect' === $relation_type ) {
			$hints[] = 'https://fonts.googleapis.com';
			$hints[] = array(
				'href'        => 'https://fonts.gstatic.com',
				'crossorigin' => 'anonymous',
			);
		}
		return $hints;
	}

	/**
	 * Run font governance against the rendered page HTML.
	 */
	public static function process( string $html, array $sett, ?HtmlContext $ctx = null, ?HeadInjector $head = null ): string {
		$standalone = ( null === $ctx || null === $head );
		if ( null === $ctx ) {
			$ctx = HtmlContext::analyze( $html );
		}
		if ( null === $head ) {
			$head = new HeadInjector( $ctx );
		}

		$preconnectOn    = isset( $sett['fonts_preconnect'] ) ? ! empty( $sett['fonts_preconnect'] ) : true;
		$preloadOn       = isset( $sett['fonts_preload'] ) ? ! empty( $sett['fonts_preload'] ) : true;
		$metricOn        = isset( $sett['fonts_metric_override'] ) ? ! empty( $sett['fonts_metric_override'] ) : true;
		$heroOptionalOn  = ! empty( $sett['fonts_hero_optional'] );

		// 1. On-demand Google Fonts preconnect (with mandatory crossorigin on gstatic!).
		if ( $preconnectOn && $ctx->usesGoogleFonts ) {
			$head->addPreconnect( 'https://fonts.googleapis.com', false );
			$head->addPreconnect( 'https://fonts.gstatic.com', true );
		}

		// 2. Normalize Google Fonts stylesheet links (&display=swap) AND strip
		//    mismatched-script existing font preloads inside <head> (Red-Team P2 #1).
		$headSpan = SafeScanner::findElementSpan( $html, 'head' );
		if ( null !== $headSpan ) {
			$headInner = substr( $html, $headSpan[1], $headSpan[2] - $headSpan[1] );
			$strippedCount = 0;

			$headInner = SafeScanner::replaceOpenTags(
				$headInner,
				array( 'link' ),
				function ( string $openTag ) use ( $ctx, $preloadOn, &$strippedCount ) {
					$parsed = SafeScanner::parseOpenTag( $openTag );
					$rel    = strtolower( trim( (string) ( $parsed['attrs']['rel']['value'] ?? '' ) ) );
					$as     = strtolower( trim( (string) ( $parsed['attrs']['as']['value'] ?? '' ) ) );
					$href   = trim( (string) ( $parsed['attrs']['href']['value'] ?? '' ) );

					if ( '' === $href ) {
						return $openTag;
					}

					// Fix existing Google Fonts preconnect missing crossorigin on fonts.gstatic.com.
					if ( 'preconnect' === $rel && false !== stripos( $href, 'fonts.gstatic.com' ) && ! isset( $parsed['attrs']['crossorigin'] ) ) {
						$parsed['attrs']['crossorigin'] = array( 'name' => 'crossorigin', 'value' => 'anonymous' );
						return SafeScanner::buildOpenTag( $parsed );
					}

					// Append display=swap to Google Fonts CSS links missing display=.
					if ( 'stylesheet' === $rel && false !== stripos( $href, 'fonts.googleapis.com/css' ) && false === stripos( $href, 'display=' ) ) {
						$sep = ( false !== strpos( $href, '?' ) ) ? '&' : '?';
						$parsed['attrs']['href'] = array( 'name' => 'href', 'value' => $href . $sep . 'display=swap' );
						return SafeScanner::buildOpenTag( $parsed );
					}

					// Bidirectional preload governance: strip mismatched-script font preloads
					// (e.g. latin-only WOFF2 preloaded on /ar/ Arabic or /ru/ Cyrillic pages!).
					if ( $preloadOn && 'preload' === $rel && 'font' === $as ) {
						if ( self::isMismatchedScriptFontUrl( $href, $ctx->scriptFamily ) ) {
							$strippedCount++;
							unset( $ctx->existingPreloads[ HtmlContext::normalizeUrlKey( $href ) ] );
							return '';
						}
					}

					return $openTag;
				},
				array( 'script', 'style', 'noscript', 'template', 'textarea', 'pre', 'svg' )
			);

			if ( $strippedCount > 0 ) {
				$ctx->existingFontPreloadCount = max( 0, $ctx->existingFontPreloadCount - $strippedCount );
			}
			$html = substr( $html, 0, $headSpan[1] ) . $headInner . substr( $html, $headSpan[2] );
		}

		// 3. Discover @font-face declarations and CSS usage roles (h1 -> body vs secondary-only h2).
		$discovered = self::discoverFontsAndRoles( $html );
		$fontFaces  = $discovered['faces'];
		$fontRoles  = $discovered['roles'];

		// 4. Select up to 2 primary WOFF2 fonts matching active script family & h1/body priority for Slot 1 preload.
		if ( $preloadOn && 'cjk' !== $ctx->scriptFamily && ! empty( $fontFaces ) ) {
			$candidates = array();
			foreach ( $fontFaces as $ff ) {
				if ( '' === $ff['woff2'] ) {
					continue;
				}
				if ( self::isMismatchedScriptFont( $ff['woff2'], $ff['unicode_range'], $ctx->scriptFamily ) ) {
					continue;
				}

				$localPath = CacheStore::urlToPath( $ff['woff2'] );
				$bytes     = ( null !== $localPath ) ? @filesize( $localPath ) : false;
				if ( null === $localPath || false === $bytes || $bytes <= 0 || $bytes > self::MAX_PRELOAD_FONT_BYTES ) {
					continue; // Strictly preload verified local WOFF2 files <= 32KB (never starve Slow 4G LCP).
				}

				$famKey = strtolower( $ff['family'] );
				$role   = ( '' !== $famKey && isset( $fontRoles[ $famKey ] ) ) ? $fontRoles[ $famKey ] : '';
				// Never preload fonts used ONLY by below-fold secondary headings (h2/h3/h4) and not h1/body!
				if ( 'secondary' === $role ) {
					continue;
				}

				// Score: h1 -> body priority > normal style > weight 400/700 > local > script match.
				$score = 100;
				if ( 'h1' === $role ) {
					$score += 80;
				} elseif ( 'body' === $role ) {
					$score += 60;
				}
				if ( 'italic' === $ff['style'] ) {
					$score -= 40;
				}
				if ( '400' === $ff['weight'] || 'normal' === $ff['weight'] || false !== strpos( $ff['weight'], '400' ) ) {
					$score += 30;
				} elseif ( '700' === $ff['weight'] || '600' === $ff['weight'] ) {
					$score += 15;
				}
				if ( null !== $localPath ) {
					$score += 20;
				}
				if ( self::matchesActiveScriptHint( $ff['woff2'], $ff['unicode_range'], $ctx->scriptFamily ) ) {
					$score += 25;
				}

				$candidates[] = array(
					'url'    => $ff['woff2'],
					'family' => $ff['family'],
					'bytes'  => ( false !== $bytes ) ? (int) $bytes : 0,
					'score'  => $score,
				);
			}

			usort(
				$candidates,
				function ( array $a, array $b ) {
					return $b['score'] <=> $a['score'];
				}
			);

			$seenFam = array();
			foreach ( $candidates as $cand ) {
				$famKey = strtolower( $cand['family'] );
				if ( '' !== $famKey && isset( $seenFam[ $famKey ] ) ) {
					continue; // Prefer 1 primary weight per distinct family (e.g. heading + body).
				}
				if ( $head->addFontPreload( $cand['url'], 'font/woff2' ) ) {
					if ( '' !== $famKey ) {
						$seenFam[ $famKey ] = true;
						if ( $heroOptionalOn && $cand['bytes'] > 0 && $cand['bytes'] <= self::MAX_OPTIONAL_FONT_BYTES ) {
							$ctx->heroOptionalFamilies[ $famKey ] = true;
						}
					}
				}
			}
		}

		// 5. Generate idempotent static Metric-Override Fallback @font-face rules (CLS=0).
		if ( $metricOn ) {
			$families = array();
			foreach ( $fontFaces as $ff ) {
				if ( '' !== $ff['family'] ) {
					$families[] = $ff['family'];
				}
			}
			// Also extract family names from Google Fonts CSS URLs.
			if ( preg_match_all( '#fonts\.googleapis\.com/css2?\?[^"\'>]+#i', $html, $gfMatches ) ) {
				foreach ( $gfMatches[0] as $gfUrl ) {
					$decoded = html_entity_decode( $gfUrl, ENT_QUOTES, 'UTF-8' );
					if ( preg_match_all( '/family=([^&:]+)/i', $decoded, $fms ) ) {
						foreach ( $fms[1] as $rawFam ) {
							$families[] = urldecode( str_replace( '+', ' ', $rawFam ) );
						}
					}
				}
			}

			if ( ! empty( $families ) ) {
				$fb = FontMetrics::buildFallbacks( array_unique( $families ), $html );
				if ( '' !== $fb['css'] ) {
					$ctx->addCriticalCssExtra( 'font-metrics', $fb['css'] );
					$ctx->fontFallbackMap = $fb['map'];
				}
			}
		}

		if ( $standalone ) {
			$html = $head->commit( $html );
		}

		return $html;
	}

	/**
	 * Extract @font-face declarations AND CSS selector usage roles (h1 / body / secondary)
	 * from inline <style> tags and local linked stylesheets (strictly local disk, zero outbound HTTP).
	 *
	 * @return array{faces:array<int,array{family:string,woff2:string,weight:string,style:string,unicode_range:string}>,roles:array<string,string>}
	 */
	private static function discoverFontsAndRoles( string $html ): array {
		$results   = array();
		$roleFlags = array(); // family => ['h1'=>bool,'body'=>bool,'secondary'=>bool]

		// 1. Scan inline <style> blocks.
		if ( false !== stripos( $html, '<style' ) ) {
			SafeScanner::replaceTagBlocks(
				$html,
				'style',
				function ( string $openTag, string $inner, string $full ) use ( &$results, &$roleFlags ) {
					self::collectFontFacesFromCss( $inner, '', $results );
					self::collectFontRolesFromCss( $inner, $roleFlags );
					return $full;
				},
				array( 'script', 'noscript', 'template', 'textarea', 'pre', 'svg' ),
				false
			);
		}

		// 2. Scan local <link rel="stylesheet"> files (strictly local disk read, zero outbound HTTP).
		$headSpan = SafeScanner::findElementSpan( $html, 'head' );
		if ( null !== $headSpan ) {
			$headInner = substr( $html, $headSpan[1], $headSpan[2] - $headSpan[1] );
			SafeScanner::replaceOpenTags(
				$headInner,
				array( 'link' ),
				function ( string $openTag ) use ( &$results, &$roleFlags ) {
					$parsed = SafeScanner::parseOpenTag( $openTag );
					$rel    = strtolower( trim( (string) ( $parsed['attrs']['rel']['value'] ?? '' ) ) );
					$href   = trim( (string) ( $parsed['attrs']['href']['value'] ?? '' ) );
					if ( 'stylesheet' !== $rel || '' === $href || false !== stripos( $href, 'fonts.googleapis.com' ) ) {
						return $openTag;
					}
					$path = CacheStore::urlToPath( $href );
					if ( null === $path ) {
						return $openTag;
					}
					$sz = @filesize( $path );
					if ( false === $sz || $sz <= 0 || $sz > 262144 ) {
						return $openTag;
					}
					$raw = @file_get_contents( $path );
					if ( is_string( $raw ) ) {
						$urlPath = (string) parse_url( $href, PHP_URL_PATH );
						self::collectFontFacesFromCss( $raw, $urlPath, $results );
						self::collectFontRolesFromCss( $raw, $roleFlags );
					}
					return $openTag;
				},
				array( 'script', 'style', 'noscript', 'template', 'textarea', 'pre', 'svg' )
			);
		}

		$roles = array();
		foreach ( $roleFlags as $fam => $f ) {
			if ( ! empty( $f['h1'] ) ) {
				$roles[ $fam ] = 'h1';
			} elseif ( ! empty( $f['body'] ) ) {
				$roles[ $fam ] = 'body';
			} elseif ( ! empty( $f['secondary'] ) ) {
				$roles[ $fam ] = 'secondary';
			}
		}

		return array(
			'faces' => $results,
			'roles' => $roles,
		);
	}

	/**
	 * Classify which font families are used by h1/hero, body/root, or secondary h2/h3/h4 selectors.
	 */
	private static function collectFontRolesFromCss( string $css, array &$roleFlags ): void {
		if ( false === stripos( $css, 'font-family' ) && false === stripos( $css, '--font' ) ) {
			return;
		}
		// Match simple non-@font-face rules with font-family declarations.
		if ( ! preg_match_all( '#([^{}@]+)\{([^{}]*font-family\s*:[^}]*)\}#is', $css, $matches, PREG_SET_ORDER ) ) {
			return;
		}
		foreach ( $matches as $m ) {
			$sel  = strtolower( trim( $m[1] ) );
			$body = $m[2];
			if ( '' === $sel ) {
				continue;
			}
			if ( ! preg_match_all( '/font-family\s*:\s*([^;]+)/i', $body, $fms ) ) {
				continue;
			}

			$isH1   = (bool) preg_match( '/(?:^|[\s,>+~])(h1\b|\.hero|\.blaze-|\.p5-hero)/i', $sel );
			$isBody = (bool) preg_match( '/(?:^|[\s,>+~])(body\b|html\b|:root\b)/i', $sel );
			$isSec  = ! $isH1 && ! $isBody && (bool) preg_match( '/(?:^|[\s,>+~])(h[2-6]\b|\.section-title|\.sec-title|\.card-title|blockquote\b)/i', $sel );

			if ( ! $isH1 && ! $isBody && ! $isSec ) {
				continue;
			}

			foreach ( $fms[1] as $famList ) {
				// First family in font-family stack is the primary webfont requested by this selector.
				$first = strtok( $famList, ',' );
				if ( ! is_string( $first ) ) {
					continue;
				}
				$fam = strtolower( trim( trim( $first ), "\"' \t\r\n" ) );
				if ( '' === $fam || in_array( $fam, array( 'serif', 'sans-serif', 'monospace', 'system-ui', 'inherit', 'initial' ), true ) || 0 === strpos( $fam, 'var(' ) ) {
					continue;
				}
				if ( ! isset( $roleFlags[ $fam ] ) ) {
					$roleFlags[ $fam ] = array( 'h1' => false, 'body' => false, 'secondary' => false );
				}
				if ( $isH1 ) {
					$roleFlags[ $fam ]['h1'] = true;
				}
				if ( $isBody ) {
					$roleFlags[ $fam ]['body'] = true;
				}
				if ( $isSec ) {
					$roleFlags[ $fam ]['secondary'] = true;
				}
			}
		}
	}

	private static function collectFontFacesFromCss( string $css, string $sourceUrlPath, array &$results ): void {
		if ( false === stripos( $css, '@font-face' ) ) {
			return;
		}
		$baseDir = '';
		if ( '' !== $sourceUrlPath ) {
			$baseDir = str_replace( '\\', '/', dirname( $sourceUrlPath ) );
			if ( '.' === $baseDir || '' === $baseDir ) {
				$baseDir = '/';
			}
			if ( '/' !== substr( $baseDir, -1 ) ) {
				$baseDir .= '/';
			}
		}

		if ( preg_match_all( '#@font-face\s*\{([^}]*)\}#is', $css, $blocks ) ) {
			foreach ( $blocks[1] as $body ) {
				$fam = '';
				if ( preg_match( '/font-family\s*:\s*([^;]+)/i', $body, $fm ) ) {
					$fam = trim( trim( $fm[1] ), "\"' \t\r\n" );
				}
				if ( false !== stripos( $fam, 'fallback' ) ) {
					continue;
				}
				$woff2 = '';
				if ( preg_match( '/url\(\s*["\']?([^"\')\s]+\.woff2(?:\?[^"\')\s]*)?)["\']?\s*\)/i', $body, $wm ) ) {
					$woff2 = trim( $wm[1] );
					if ( '' !== $baseDir && class_exists( '\\FeatherCache\\Opt\\CssMinifier' ) ) {
						$woff2 = CssMinifier::resolveRelativeUrl( $woff2, $baseDir );
					}
				}
				$weight = '400';
				if ( preg_match( '/font-weight\s*:\s*([^;]+)/i', $body, $wgm ) ) {
					$weight = strtolower( trim( $wgm[1] ) );
				}
				$style = 'normal';
				if ( preg_match( '/font-style\s*:\s*([^;]+)/i', $body, $sm ) ) {
					$style = strtolower( trim( $sm[1] ) );
				}
				$urange = '';
				if ( preg_match( '/unicode-range\s*:\s*([^;]+)/i', $body, $um ) ) {
					$urange = strtolower( trim( $um[1] ) );
				}

				$results[] = array(
					'family'        => $fam,
					'woff2'         => $woff2,
					'weight'        => $weight,
					'style'         => $style,
					'unicode_range' => $urange,
				);
			}
		}
	}

	/**
	 * Determine whether a font URL clearly targets a different writing script
	 * than the active page language (e.g. `-latin.woff2` on an `arabic` page).
	 */
	public static function isMismatchedScriptFontUrl( string $url, string $activeScript ): bool {
		$path = strtolower( (string) parse_url( $url, PHP_URL_PATH ) );
		if ( '' === $path ) {
			return false;
		}
		$markers = array(
			'latin'      => '#(?:^|[-_./])latin(?:-ext)?(?:[-_.]|$)#',
			'arabic'     => '#(?:^|[-_./])arabic(?:[-_.]|$)#',
			'cyrillic'   => '#(?:^|[-_./])cyrillic(?:-ext)?(?:[-_.]|$)#',
			'hebrew'     => '#(?:^|[-_./])hebrew(?:[-_.]|$)#',
			'greek'      => '#(?:^|[-_./])greek(?:-ext)?(?:[-_.]|$)#',
			'vietnamese' => '#(?:^|[-_./])vietnamese(?:[-_.]|$)#',
		);

		$found = array();
		foreach ( $markers as $script => $re ) {
			if ( preg_match( $re, $path ) ) {
				$found[] = $script;
			}
		}
		if ( empty( $found ) ) {
			return false; // Generic/unlabelled font filename — keep safe.
		}
		// Vietnamese pages require BOTH vietnamese diacritic subset AND base latin subset!
		if ( 'vietnamese' === $activeScript ) {
			return ! in_array( 'vietnamese', $found, true ) && ! in_array( 'latin', $found, true );
		}
		// Match if any tagged script equals activeScript (or latin-ext on latin).
		return ! in_array( $activeScript, $found, true );
	}

	private static function isMismatchedScriptFont( string $url, string $unicodeRange, string $activeScript ): bool {
		if ( self::isMismatchedScriptFontUrl( $url, $activeScript ) ) {
			return true;
		}
		if ( '' === $unicodeRange ) {
			return false;
		}
		// Quick unicode-range check for Cyrillic / Arabic / Latin / Vietnamese mismatch.
		$hasArabic   = ( false !== strpos( $unicodeRange, 'u+06' ) || false !== strpos( $unicodeRange, 'u+6' ) );
		$hasCyrillic = ( false !== strpos( $unicodeRange, 'u+04' ) || false !== strpos( $unicodeRange, 'u+4' ) );
		$hasLatin    = ( false !== strpos( $unicodeRange, 'u+0000-00ff' ) || false !== strpos( $unicodeRange, 'u+0020' ) );

		if ( 'arabic' === $activeScript && $hasLatin && ! $hasArabic ) {
			return true;
		}
		if ( 'cyrillic' === $activeScript && $hasLatin && ! $hasCyrillic ) {
			return true;
		}
		if ( ( 'latin' === $activeScript || 'vietnamese' === $activeScript ) && ( $hasArabic || $hasCyrillic ) && ! $hasLatin ) {
			return true;
		}
		return false;
	}

	private static function matchesActiveScriptHint( string $url, string $unicodeRange, string $activeScript ): bool {
		$low = strtolower( $url );
		if ( false !== strpos( $low, $activeScript ) ) {
			return true;
		}
		if ( 'vietnamese' === $activeScript && ( false !== strpos( $unicodeRange, 'u+0102' ) || false !== strpos( $unicodeRange, 'u+1ea0' ) ) ) {
			return true;
		}
		if ( ( 'latin' === $activeScript || 'vietnamese' === $activeScript ) && false !== strpos( $unicodeRange, 'u+0000-00ff' ) ) {
			return true;
		}
		if ( 'arabic' === $activeScript && false !== strpos( $unicodeRange, 'u+06' ) ) {
			return true;
		}
		if ( 'cyrillic' === $activeScript && false !== strpos( $unicodeRange, 'u+04' ) ) {
			return true;
		}
		return false;
	}
}

/**
 * Legacy v1.x class name compatibility shim so feathercache.php can boot either
 * Opt\Fonts or Opt\Fonts_Hints without breakage.
 */
final class Fonts_Hints {

	public static function boot(): void {
		Fonts::boot();
	}

	public static function hints( array $hints, string $relation_type ): array {
		return Fonts::hints( $hints, $relation_type );
	}
}
