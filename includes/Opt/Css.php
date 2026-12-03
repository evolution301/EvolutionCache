<?php
/**
 * CSS governance engine for modern AI-built WordPress sites:
 *  - Safe state-machine minification + relative url() rewrite + @font-face font-display
 *  - IN-PLACE governance of AI page-level inline <style> blocks (never hoists
 *    <body><style> into <head>, preserving cascade & RTL overrides)
 *  - Cross-block deduplication of repeated @font-face & @keyframes
 *  - Mode B (pushed) / manual / automatic lightweight Critical CSS extraction
 *    for <head> external stylesheets (incl. desktop media queries like min-width:901px)
 *  - Low-priority async deferral (media="print" onload="this.media='<orig>'")
 *    instead of bandwidth-stealing rel="preload" as="style"
 *  - Conservative RUCSS pruning for WordPress core bloat packages
 *  - Fail-open floor: never defers blocking styles without Critical CSS coverage
 *  - Optional 380B first-paint anti-transition boot guard (no_trans_boot)
 *
 * @package FeatherCache
 */

namespace FeatherCache\Opt;

use FeatherCache\CacheStore;
use FeatherCache\Html\HeadInjector;
use FeatherCache\Html\HtmlContext;
use FeatherCache\Html\SafeScanner;
use FeatherCache\Options;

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
if ( ! class_exists( '\\FeatherCache\\Opt\\CssMinifier' ) ) {
	require_once __DIR__ . '/CssMinifier.php';
}
if ( ! class_exists( '\\FeatherCache\\Opt\\CssSplitter' ) ) {
	require_once __DIR__ . '/CssSplitter.php';
}
if ( ! class_exists( '\\FeatherCache\\Opt\\FontMetrics' ) ) {
	require_once __DIR__ . '/FontMetrics.php';
}

final class Css {

	/** WP core/bloat stylesheet identifiers eligible for conservative RUCSS pruning. */
	const CORE_RUCSS_NEEDLES = array(
		'wp-block',
		'classic-theme-styles',
		'global-styles',
		'block-library/style',
		'block-library/theme',
	);

	/**
	 * Main pipeline entry point.
	 * Backwards-compatible with 2-argument calls Css::process( $html, $sett ).
	 */
	public static function process( string $html, array $sett, ?HtmlContext $ctx = null, ?HeadInjector $head = null ): string {
		$standalone = ( null === $ctx || null === $head );
		if ( null === $ctx ) {
			$ctx = HtmlContext::analyze( $html );
		}
		if ( null === $head ) {
			$head = new HeadInjector( $ctx );
		}

		$cssMinify     = ! empty( $sett['css_minify'] );
		$cssDefer      = ! empty( $sett['css_defer'] );
		$inlineOpt     = isset( $sett['css_inline_optimize'] ) ? ! empty( $sett['css_inline_optimize'] ) : true;
		$autoCritical  = isset( $sett['css_auto_critical'] ) ? ! empty( $sett['css_auto_critical'] ) : true;
		$rucssCore     = isset( $sett['css_rucss_core'] ) ? ! empty( $sett['css_rucss_core'] ) : true;
		$fontDisplayOn = isset( $sett['css_font_display'] ) ? ! empty( $sett['css_font_display'] ) : true;
		$noTransBoot   = isset( $sett['no_trans_boot'] ) ? ! empty( $sett['no_trans_boot'] ) : false;
		$excludes      = Options::parseLines( (string) ( $sett['css_exclude'] ?? '' ) );

		// 1. Resolve pre-supplied Critical CSS (Mode B per-URL pushed CSS > manual admin setting).
		$presetCritical = '';
		if ( method_exists( CacheStore::class, 'getCriticalCss' ) ) {
			$pushed = CacheStore::getCriticalCss( $ctx->requestPath, $ctx->isMobile );
			if ( is_string( $pushed ) && '' !== trim( $pushed ) ) {
				$presetCritical = $pushed;
			}
		}
		if ( '' === $presetCritical && '' !== trim( (string) ( $sett['critical_css'] ?? '' ) ) ) {
			$presetCritical = (string) $sett['critical_css'];
		}

		$hasExternalCritical = ( '' !== trim( $presetCritical ) );
		if ( $hasExternalCritical ) {
			$head->appendCriticalCss( $cssMinify ? CssMinifier::minify( $presetCritical ) : $presetCritical );
		}

		$budgetLeft    = CssSplitter::DEFAULT_BUDGET - strlen( $presetCritical );
		$seenFontFaces = array();
		$seenKeyframes = array();

		// 2. Process <link rel="stylesheet"> tags inside <head> ONLY (never inside comments/<noscript>/<script>).
		$headSpan = SafeScanner::findElementSpan( $html, 'head' );
		if ( null !== $headSpan ) {
			$headInner = substr( $html, $headSpan[1], $headSpan[2] - $headSpan[1] );
			$headInner = SafeScanner::replaceOpenTags(
				$headInner,
				array( 'link' ),
				function ( string $openTag ) use (
					$ctx,
					$head,
					$cssMinify,
					$cssDefer,
					$autoCritical,
					$rucssCore,
					$fontDisplayOn,
					$excludes,
					$hasExternalCritical,
					&$budgetLeft,
					&$seenFontFaces,
					&$seenKeyframes
				) {
					return self::processLinkTag(
						$openTag,
						$ctx,
						$head,
						$cssMinify,
						$cssDefer,
						$autoCritical,
						$rucssCore,
						$fontDisplayOn,
						$excludes,
						$hasExternalCritical,
						$budgetLeft,
						$seenFontFaces,
						$seenKeyframes
					);
				},
				array( 'script', 'style', 'noscript', 'template', 'textarea', 'pre', 'svg' )
			);

			$html = substr( $html, 0, $headSpan[1] ) . $headInner . substr( $html, $headSpan[2] );
		}

		// 3. IN-PLACE governance of AI-built inline <style> blocks across <head> AND <body>.
		//    RED-TEAM P0 #4: NEVER hoist <body> <style> into <head> (preserves cascade & RTL overrides!).
		if ( $inlineOpt || $fontDisplayOn || ! empty( $ctx->fontFallbackMap ) ) {
			$html = SafeScanner::replaceTagBlocks(
				$html,
				'style',
				function ( string $openTag, string $inner, string $full ) use (
					$ctx,
					$cssMinify,
					$inlineOpt,
					$rucssCore,
					$fontDisplayOn,
					&$seenFontFaces,
					&$seenKeyframes
				) {
					return self::processInlineStyle(
						$openTag,
						$inner,
						$full,
						$ctx,
						$cssMinify,
						$inlineOpt,
						$rucssCore,
						$fontDisplayOn,
						$seenFontFaces,
						$seenKeyframes
					);
				},
				array( 'script', 'noscript', 'template', 'textarea', 'pre', 'svg' ),
				false
			);
		}

		// 4. Optional first-paint anti-transition CLS guard (<=380B, idempotent).
		if ( $noTransBoot && ! $ctx->hasNoTransBoot ) {
			$ctx->addCriticalCssExtra(
				'no-trans',
				'.ec-no-trans,.ec-no-trans *{transition:none!important;animation-duration:0s!important}'
			);
			$head->setBootSnippet(
				'<script id="ec-no-trans-boot" data-ec-keep>(function(){var d=document.documentElement;d.classList.add("ec-no-trans");requestAnimationFrame(function(){requestAnimationFrame(function(){d.classList.remove("ec-no-trans")})})})();</script>'
			);
		}

		if ( $standalone ) {
			$html = $head->commit( $html );
		}

		return $html;
	}

	/**
	 * Backwards-compatible public minifier helper (delegates to state-machine CssMinifier).
	 */
	public static function minify( string $css ): string {
		return CssMinifier::minify( $css );
	}

	/**
	 * Backwards-compatible public font-display helper (delegates to fixed CssMinifier).
	 */
	public static function injectFontDisplay( string $css ): string {
		return CssMinifier::injectFontDisplay( $css, 'swap', array() );
	}

	private static function processLinkTag(
		string $tag,
		HtmlContext $ctx,
		HeadInjector $head,
		bool $cssMinify,
		bool $cssDefer,
		bool $autoCritical,
		bool $rucssCore,
		bool $fontDisplayOn,
		array $excludes,
		bool $hasExternalCritical,
		int &$budgetLeft,
		array &$seenFontFaces,
		array &$seenKeyframes
	): string {
		$parsed = SafeScanner::parseOpenTag( $tag );
		if ( 'link' !== $parsed['tag'] ) {
			return $tag;
		}

		$rel = strtolower( trim( (string) ( $parsed['attrs']['rel']['value'] ?? '' ) ) );
		if ( 'stylesheet' !== $rel ) {
			return $tag; // Already preload / icon / canonical / etc.
		}
		if ( isset( $parsed['attrs']['data-ec-keep'] ) || isset( $parsed['attrs']['data-feathercache-keep'] ) ) {
			return $tag;
		}

		$href = isset( $parsed['attrs']['href']['value'] ) ? trim( (string) $parsed['attrs']['href']['value'] ) : '';
		if ( '' === $href ) {
			return $tag;
		}

		$id    = strtolower( (string) ( $parsed['attrs']['id']['value'] ?? '' ) );
		$media = isset( $parsed['attrs']['media']['value'] ) ? trim( (string) $parsed['attrs']['media']['value'] ) : '';

		// Red-Team P2 #3: Any media other than print / speech / (max-width:0) can block Mobile or Desktop!
		$mediaLow        = strtolower( $media );
		$isBlockingMedia = ( '' === $mediaLow || ( 0 !== strpos( $mediaLow, 'print' ) && 0 !== strpos( $mediaLow, 'speech' ) && false === strpos( $mediaLow, 'max-width:0' ) && false === strpos( $mediaLow, 'max-width: 0' ) ) );

		$hrefLower  = strtolower( $href );
		$isExcluded = false;
		foreach ( $excludes as $needle ) {
			if ( '' !== $needle && ( false !== strpos( $hrefLower, strtolower( $needle ) ) || ( '' !== $id && false !== strpos( $id, strtolower( $needle ) ) ) ) ) {
				$isExcluded = true;
				break;
			}
		}

		$isGoogleFonts = ( false !== strpos( $hrefLower, 'fonts.googleapis.com' ) );
		$isCoreBloat   = self::isCoreBloatCss( $hrefLower, $id );

		// Resolve local stylesheet bytes once if same-site.
		$localPath = null;
		$rawCss    = null;
		$mtime     = '';
		$urlPath   = '';

		if ( ! $isGoogleFonts && preg_match( '#\.css(\?|$)#i', $href ) ) {
			$localPath = CacheStore::urlToPath( $href );
			if ( null !== $localPath ) {
				$mtime = (string) @filemtime( $localPath );
				$size  = @filesize( $localPath );
				if ( '' !== $mtime && false !== $size && $size > 0 && $size <= 3 * 1024 * 1024 ) {
					$content = @file_get_contents( $localPath );
					if ( is_string( $content ) && '' !== $content ) {
						$rawCss  = $content;
						$urlPath = (string) parse_url( $href, PHP_URL_PATH );
					}
				}
			}
		}

		// Step A: Transform local CSS bytes in memory (defer disk write until Step B chooses final URL
		// so splitting a stylesheet NEVER writes an orphaned full .css copy to assets/).
		$processedCss = null;
		$newHref      = $href;

		if ( null !== $rawCss && ( $cssMinify || $fontDisplayOn || ( $rucssCore && $isCoreBloat ) || ( $cssDefer && $autoCritical ) ) ) {
			$work = CssMinifier::rewriteUrls( $rawCss, $urlPath );
			if ( $fontDisplayOn ) {
				$work = CssMinifier::injectFontDisplay( $work, 'swap', $ctx->heroOptionalFamilies );
			}
			if ( ! empty( $ctx->fontFallbackMap ) ) {
				$work = FontMetrics::appendFallbackToFontFamily( $work, $ctx->fontFallbackMap );
			}
			if ( $cssMinify ) {
				$min = CssMinifier::minify( $work );
				if ( '' !== $min ) {
					$work = $min;
				}
			}
			if ( $rucssCore && $isCoreBloat ) {
				$work = CssSplitter::pruneCoreCss( $work, $ctx );
			}
			$processedCss = $work;
		}

		// Lazily materialize full content-addressed CSS asset ONLY when an external <link> needs it.
		$materializeFull = static function () use ( &$newHref, $href, $mtime, $processedCss, $cssMinify, $fontDisplayOn, $rucssCore, $isCoreBloat, $ctx ): string {
			if ( null !== $processedCss && '' !== $processedCss
				&& ( $cssMinify || $fontDisplayOn || ( $rucssCore && $isCoreBloat ) || ! empty( $ctx->fontFallbackMap ) )
			) {
				$seed      = $href . '|full|' . $mtime . '|' . hash( 'sha256', $processedCss );
				$cachedUrl = self::storeCssAsset( $seed, $processedCss );
				if ( null !== $cachedUrl ) {
					$newHref = $cachedUrl;
				}
			}
			return $newHref;
		};

		// Step B: Deferral decision (NEVER blindly defer without Critical CSS coverage!).
		if ( $cssDefer && $isBlockingMedia && ! $isExcluded ) {
			$targetMedia = '' !== $media ? $media : 'all';

			// Case 1: Google Fonts stylesheet — always safe to low-priority defer (fallback fonts paint immediately).
			if ( $isGoogleFonts ) {
				return self::buildLowPriorityDeferredLink( $parsed, $href, $targetMedia );
			}

			// Case 2: Mode B pushed Critical CSS or admin manual Critical CSS covers the page.
			if ( $hasExternalCritical ) {
				return self::buildLowPriorityDeferredLink( $parsed, $materializeFull(), $targetMedia );
			}

			// Case 3: Automatic lightweight Critical/Non-Critical split on local stylesheets.
			if ( $autoCritical && null !== $processedCss && $budgetLeft > 512 ) {
				// Wrap media-restricted stylesheets (e.g. media="(min-width:901px)") in @media inside Critical CSS
				// so desktop-only critical rules never bleed into mobile!
				$cssToSplit    = $processedCss;
				$isCustomMedia = ( '' !== $mediaLow && 'all' !== $mediaLow && 'screen' !== $mediaLow );

				// Small non-bloat local stylesheets (<=6KB, or <=10KB RTL stylesheet on RTL pages)
				// cost less than ~1.5KB compressed; deferring them via media="print" wastes a round-trip
				// and triggers a 200-400ms full-DOM Style & Layout recalc when flipping to media="all".
				$isRtlSheet    = $ctx->isRtl && ( false !== strpos( $hrefLower, 'rtl' ) || false !== strpos( $id, 'rtl' ) );
				$wholeInlineCap = $isRtlSheet ? 10240 : 6144;
				if ( ! $isCoreBloat && strlen( $cssToSplit ) <= $wholeInlineCap ) {
					$wholeDedup = CssMinifier::dedupeRules( $cssToSplit, $seenFontFaces, $seenKeyframes );
					$wholeWrap  = $isCustomMedia ? ( '@media ' . $media . '{' . $wholeDedup . '}' ) : $wholeDedup;
					if ( '' === trim( $wholeDedup ) ) {
						return '';
					}
					if ( strlen( $wholeWrap ) <= $budgetLeft ) {
						$budgetLeft -= strlen( $wholeWrap );
						$safeWhole   = str_ireplace( '</style', '<\\/style', $wholeWrap );
						return '<style data-ec-crit="1">' . $safeWhole . '</style>';
					}
				}

				$split = CssSplitter::splitStylesheet( $cssToSplit, $ctx, $budgetLeft );
				if ( $split['ok'] ) {
					$critChunk    = CssMinifier::dedupeRules( $split['critical'], $seenFontFaces, $seenKeyframes );
					$nonCritChunk = $split['non_critical'];

					if ( '' !== trim( $critChunk ) ) {
						// If the leftover non-critical tail is tiny (<=3KB) and fits budget, fold it in-place
						// rather than creating a tiny external media="print" link that causes a late layout reflow.
						if ( ! $isCoreBloat && '' !== trim( $nonCritChunk ) && strlen( $nonCritChunk ) <= 3072 ) {
							$merged = $critChunk . $nonCritChunk;
							$wrappedMerged = $isCustomMedia ? ( '@media ' . $media . '{' . $merged . '}' ) : $merged;
							if ( strlen( $wrappedMerged ) <= $budgetLeft ) {
								$budgetLeft -= strlen( $wrappedMerged );
								$safeInline  = str_ireplace( '</style', '<\\/style', $wrappedMerged );
								return '<style data-ec-crit="1">' . $safeInline . '</style>';
							}
						}

						$inlined = $isCustomMedia ? ( '@media ' . $media . '{' . $critChunk . '}' ) : $critChunk;
						if ( strlen( $inlined ) <= $budgetLeft ) {
							$budgetLeft -= strlen( $inlined );
							$safeInline  = str_ireplace( '</style', '<\\/style', $inlined );
							$critTag     = '<style data-ec-crit="1">' . $safeInline . '</style>';

							// If nothing left for non-critical, in-place inline replaced the entire stylesheet!
							if ( '' === trim( $nonCritChunk ) ) {
								return $critTag;
							}

							$ncUrl = self::storeCssAsset( $href . '|nc|' . $mtime . '|' . hash( 'sha256', $nonCritChunk ), $nonCritChunk );
							if ( null !== $ncUrl ) {
								// Emit Critical <style> IN-PLACE right before its deferred non-critical <link>
								// so cascade order against ALL earlier/later <head> & <body> <style> is mathematically invariant!
								return $critTag . self::buildLowPriorityDeferredLink( $parsed, $ncUrl, $targetMedia );
							}
						}
					} elseif ( '' === trim( $nonCritChunk ) ) {
						return ''; // 100% pruned empty core bloat stylesheet.
					} else {
						// Zero critical rules matched ATF (e.g. footer/below-fold-only plugin CSS) -> safe to defer!
						return self::buildLowPriorityDeferredLink( $parsed, $materializeFull(), $targetMedia );
					}
				}
			}
		}

		// Fail-open / non-deferred: keep synchronous <link>, pointing to minified copy if produced.
		$finalHref = $materializeFull();
		if ( $finalHref !== $href ) {
			$parsed['attrs']['href'] = array(
				'name'  => 'href',
				'value' => $finalHref,
			);
			return SafeScanner::buildOpenTag( $parsed );
		}

		return $tag;
	}

	/**
	 * Build a LOW-PRIORITY deferred stylesheet link (media="print" onload="this.media='<orig>'")
	 * plus <noscript> fallback. Never uses rel="preload" as="style" so it never
	 * competes with the LCP hero image on Slow 4G.
	 */
	private static function buildLowPriorityDeferredLink( array $parsed, string $href, string $targetMedia ): string {
		$targetMediaJs = str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), $targetMedia );

		$deferredAttrs = $parsed;
		$deferredAttrs['attrs']['rel']   = array( 'name' => 'rel', 'value' => 'stylesheet' );
		$deferredAttrs['attrs']['href']  = array( 'name' => 'href', 'value' => $href );
		$deferredAttrs['attrs']['media'] = array( 'name' => 'media', 'value' => 'print' );
		$deferredAttrs['attrs']['onload'] = array(
			'name'  => 'onload',
			'value' => "this.onload=null;this.media='" . $targetMediaJs . "'",
		);
		$deferredAttrs['attrs']['fetchpriority'] = array( 'name' => 'fetchpriority', 'value' => 'low' );

		$fallbackAttrs = $parsed;
		$fallbackAttrs['attrs']['rel']  = array( 'name' => 'rel', 'value' => 'stylesheet' );
		$fallbackAttrs['attrs']['href'] = array( 'name' => 'href', 'value' => $href );
		unset( $fallbackAttrs['attrs']['id'], $fallbackAttrs['attrs']['onload'], $fallbackAttrs['attrs']['fetchpriority'] );
		if ( 'all' === strtolower( $targetMedia ) ) {
			unset( $fallbackAttrs['attrs']['media'] );
		} else {
			$fallbackAttrs['attrs']['media'] = array( 'name' => 'media', 'value' => $targetMedia );
		}

		return SafeScanner::buildOpenTag( $deferredAttrs )
			. '<noscript>' . SafeScanner::buildOpenTag( $fallbackAttrs ) . '</noscript>';
	}

	/**
	 * Optimize an inline <style> block IN-PLACE (never changes DOM cascade order).
	 */
	private static function processInlineStyle(
		string $openTag,
		string $inner,
		string $full,
		HtmlContext $ctx,
		bool $cssMinify,
		bool $inlineOpt,
		bool $rucssCore,
		bool $fontDisplayOn,
		array &$seenFontFaces,
		array &$seenKeyframes
	): string {
		$parsed = SafeScanner::parseOpenTag( $openTag );
		if ( isset( $parsed['attrs']['data-ec-keep'] ) || isset( $parsed['attrs']['data-feathercache-keep'] ) || isset( $parsed['attrs']['data-ec-crit'] ) ) {
			return $full;
		}
		$id = strtolower( (string) ( $parsed['attrs']['id']['value'] ?? '' ) );
		if ( 'ec-critical' === $id || 'feathercache-critical' === $id ) {
			return $full;
		}

		$type = strtolower( trim( (string) ( $parsed['attrs']['type']['value'] ?? '' ) ) );
		if ( '' !== $type && 'text/css' !== $type ) {
			return $full;
		}

		if ( '' === trim( $inner ) ) {
			return $full;
		}

		$work = $inner;

		if ( $fontDisplayOn ) {
			$work = CssMinifier::injectFontDisplay( $work, 'swap', $ctx->heroOptionalFamilies );
		}
		if ( ! empty( $ctx->fontFallbackMap ) ) {
			$work = FontMetrics::appendFallbackToFontFamily( $work, $ctx->fontFallbackMap );
		}
		if ( $inlineOpt && $cssMinify ) {
			$min = CssMinifier::minify( $work );
			if ( '' !== $min ) {
				$work = $min;
			}
		}
		if ( $inlineOpt ) {
			$work = CssMinifier::dedupeRules( $work, $seenFontFaces, $seenKeyframes );
		}
		if ( $rucssCore && ( 'global-styles-inline-css' === $id || 'classic-theme-styles-inline-css' === $id || 'wp-block-library-inline-css' === $id ) ) {
			$work = CssSplitter::pruneCoreCss( $work, $ctx );
		}

		$work = trim( $work );
		if ( '' === $work ) {
			return ''; // Fully deduplicated/pruned empty style tag.
		}

		return $openTag . $work . '</style>';
	}

	private static function isCoreBloatCss( string $hrefLower, string $id ): bool {
		foreach ( self::CORE_RUCSS_NEEDLES as $needle ) {
			if ( false !== strpos( $hrefLower, $needle ) || ( '' !== $id && false !== strpos( $id, $needle ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Store a content-addressed CSS asset cleanly using v2.0 CacheStore::putAsset( $filename, $content )
	 * with backwards-compatible fallback if tested against v1.3.3 CacheStore stubs.
	 */
	private static function storeCssAsset( string $cacheKeySeed, string $content ): ?string {
		$hash     = hash( 'sha256', $cacheKeySeed );
		$filename = $hash . '.css';

		// v2.0 contract: CacheStore::putAsset( string $filename, string $content ): ?string
		if ( method_exists( CacheStore::class, 'assetPath' ) && method_exists( CacheStore::class, 'assetUrl' ) ) {
			$path = CacheStore::assetPath( $filename );
			if ( file_exists( $path ) ) {
				return CacheStore::assetUrl( $filename );
			}
			return CacheStore::putAsset( $filename, $content );
		}

		// Legacy v1.3.3 4-argument signature fallback (only hit before CacheStore is upgraded).
		try {
			$ref = new \ReflectionMethod( CacheStore::class, 'putAsset' );
			if ( $ref->getNumberOfParameters() >= 4 ) {
				return CacheStore::putAsset( $cacheKeySeed, 'css', $content, '1' );
			}
			return CacheStore::putAsset( $filename, $content );
		} catch ( \Throwable $e ) {
			return null;
		}
	}
}
