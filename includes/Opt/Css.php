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
		$imgAvifWebp   = isset( $sett['img_avif_webp'] ) ? ! empty( $sett['img_avif_webp'] ) : true;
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
			$presetOut = $cssMinify ? CssMinifier::minify( $presetCritical ) : $presetCritical;
			if ( $imgAvifWebp ) {
				$presetOut = self::expandDirectImgSelectors( $presetOut );
			}
			$head->appendCriticalCss( $presetOut );
		}

		$budgetLeft        = CssSplitter::DEFAULT_BUDGET - strlen( $presetCritical );
		$seenFontFaces     = array();
		$seenKeyframes     = array();
		$deferredLinkCount = 0;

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
					$imgAvifWebp,
					$excludes,
					$hasExternalCritical,
					&$budgetLeft,
					&$seenFontFaces,
					&$seenKeyframes,
					&$deferredLinkCount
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
						$imgAvifWebp,
						$excludes,
						$hasExternalCritical,
						$budgetLeft,
						$seenFontFaces,
						$seenKeyframes,
						$deferredLinkCount
					);
				},
				array( 'script', 'style', 'noscript', 'template', 'textarea', 'pre', 'svg' )
			);

			$html = substr( $html, 0, $headSpan[1] ) . $headInner . substr( $html, $headSpan[2] );
		}

		// Emit compact CSP & cache-race resilient watcher for deferred media="print" stylesheets
		// so links activate reliably even if script-src-attr blocks inline onload="" or cached CSS finishes early.
		if ( $deferredLinkCount > 0 && false === strpos( $html, 'id="ec-css-rt"' ) ) {
			$head->addTailSnippet(
				'<script id="ec-css-rt" data-ec-keep>!function(){var ls=document.querySelectorAll("link[data-ec-media]");function ap(l){var m=l.getAttribute("data-ec-media");if(m&&l.media!==m)l.media=m;l.removeAttribute("data-ec-media")}for(var i=0;i<ls.length;i++)(function(l){if(l.sheet)ap(l);else{l.addEventListener("load",function(){ap(l)},{once:!0});l.addEventListener("error",function(){ap(l)},{once:!0})}})(ls[i]);window.addEventListener("load",function(){var r=document.querySelectorAll("link[data-ec-media]");for(var j=0;j<r.length;j++)ap(r[j])},{once:!0})}();</script>'
			);
		}

		// 3. IN-PLACE governance of AI-built inline <style> blocks across <head> AND <body>.
		//    RED-TEAM P0 #4: NEVER hoist <body> <style> into <head> (preserves cascade & RTL overrides!).
		if ( $inlineOpt || $fontDisplayOn || ! empty( $ctx->fontFallbackMap ) || $imgAvifWebp ) {
			$html = SafeScanner::replaceTagBlocks(
				$html,
				'style',
				function ( string $openTag, string $inner, string $full ) use (
					$ctx,
					$cssMinify,
					$inlineOpt,
					$rucssCore,
					$fontDisplayOn,
					$imgAvifWebp,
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
						$imgAvifWebp,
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
		bool $imgAvifWebp,
		array $excludes,
		bool $hasExternalCritical,
		int &$budgetLeft,
		array &$seenFontFaces,
		array &$seenKeyframes,
		int &$deferredLinkCount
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

		if ( null !== $rawCss && ( $cssMinify || $fontDisplayOn || ( $rucssCore && $isCoreBloat ) || ( $cssDefer && $autoCritical ) || $imgAvifWebp ) ) {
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
		$materializeFull = static function () use ( &$newHref, $href, $mtime, $processedCss, $cssMinify, $fontDisplayOn, $rucssCore, $isCoreBloat, $imgAvifWebp, $ctx ): string {
			$matCss = $processedCss;
			$didImg = false;
			if ( $imgAvifWebp && null !== $matCss && '' !== $matCss ) {
				$expanded = self::expandDirectImgSelectors( $matCss );
				if ( $expanded !== $matCss ) {
					$matCss = $expanded;
					$didImg = true;
				}
			}
			if ( null !== $matCss && '' !== $matCss
				&& ( $cssMinify || $fontDisplayOn || ( $rucssCore && $isCoreBloat ) || ! empty( $ctx->fontFallbackMap ) || $didImg )
			) {
				$seed      = $href . '|full|' . $mtime . '|' . hash( 'sha256', $matCss );
				$cachedUrl = self::storeCssAsset( $seed, $matCss );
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
				return self::buildLowPriorityDeferredLink( $parsed, $href, $targetMedia, $deferredLinkCount );
			}

			// Case 2: Mode B pushed Critical CSS or admin manual Critical CSS covers the page.
			if ( $hasExternalCritical ) {
				return self::buildLowPriorityDeferredLink( $parsed, $materializeFull(), $targetMedia, $deferredLinkCount );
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
				if ( ! $isCoreBloat && strlen( $cssToSplit ) <= $wholeInlineCap && false === stripos( $cssToSplit, '@import' ) ) {
					$wholeDedup = CssMinifier::dedupeRules( $cssToSplit, $seenFontFaces, $seenKeyframes );
					if ( $imgAvifWebp ) {
						$wholeDedup = self::expandDirectImgSelectors( $wholeDedup );
					}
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
						if ( $imgAvifWebp ) {
							$critChunk    = self::expandDirectImgSelectors( $critChunk );
							$nonCritChunk = self::expandDirectImgSelectors( $nonCritChunk );
						}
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
								return $critTag . self::buildLowPriorityDeferredLink( $parsed, $ncUrl, $targetMedia, $deferredLinkCount );
							}
						}
					} elseif ( '' === trim( $nonCritChunk ) ) {
						return ''; // 100% pruned empty core bloat stylesheet.
					} elseif ( $isCoreBloat || ! self::isCriticalLayoutStylesheet( $hrefLower, $id ) ) {
						// Zero critical rules matched ATF (e.g. core bloat, icon fonts, carousel/popup/footer plugin CSS) -> safe to defer!
						return self::buildLowPriorityDeferredLink( $parsed, $materializeFull(), $targetMedia, $deferredLinkCount );
					}
					// Fail open: keep Elementor post-*.css / theme / layout stylesheets synchronous when critChunk === '' to prevent FOUC.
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
	private static function buildLowPriorityDeferredLink( array $parsed, string $href, string $targetMedia, int &$deferredLinkCount ): string {
		$targetMediaJs = str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), $targetMedia );

		$deferredAttrs = $parsed;
		$deferredAttrs['attrs']['rel']   = array( 'name' => 'rel', 'value' => 'stylesheet' );
		$deferredAttrs['attrs']['href']  = array( 'name' => 'href', 'value' => $href );
		$deferredAttrs['attrs']['media'] = array( 'name' => 'media', 'value' => 'print' );
		$deferredAttrs['attrs']['data-ec-media'] = array( 'name' => 'data-ec-media', 'value' => $targetMedia );
		$deferredAttrs['attrs']['onload'] = array(
			'name'  => 'onload',
			'value' => "this.onload=null;this.media='" . $targetMediaJs . "'",
		);
		$deferredAttrs['attrs']['fetchpriority'] = array( 'name' => 'fetchpriority', 'value' => 'low' );
		$deferredLinkCount++;

		$fallbackAttrs = $parsed;
		$fallbackAttrs['attrs']['rel']  = array( 'name' => 'rel', 'value' => 'stylesheet' );
		$fallbackAttrs['attrs']['href'] = array( 'name' => 'href', 'value' => $href );
		unset( $fallbackAttrs['attrs']['id'], $fallbackAttrs['attrs']['onload'], $fallbackAttrs['attrs']['fetchpriority'], $fallbackAttrs['attrs']['data-ec-media'] );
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
		bool $imgAvifWebp,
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
		if ( $imgAvifWebp ) {
			$work = self::expandDirectImgSelectors( $work );
		}

		$work = trim( $work );
		if ( '' === $work ) {
			return ''; // Fully deduplicated/pruned empty style tag.
		}

		return $openTag . $work . '</style>';
	}

	private static function isCriticalLayoutStylesheet( string $hrefLower, string $id ): bool {
		$haystack = $hrefLower . ' ' . $id;
		if ( 1 === preg_match( '/(?:dashicons|font-?awesome|elementor-icons|eicons|icomoon|material-icons|bootstrap-icons|remixicon|lucide|swiper|slick|owl-carousel|splide|lightbox|photoswipe|fancybox|cookie|consent|gdpr|admin-bar|woocommerce-smallscreen|wc-blocks)/i', $haystack )
			|| 1 === preg_match( '/(?:^|[^a-z])(?:icons?|footer|popup)(?:$|[^a-z])/i', $haystack )
		) {
			return false;
		}
		if ( false !== strpos( $hrefLower, '/themes/' ) ) {
			return true;
		}
		if ( 1 === preg_match( '#(?:/elementor/css/post-|elementor-post-|elementor-global-|/elementor(?:-pro)?/assets/css/frontend|elementor-frontend|elementor-pro|fl-builder-layout|et-builder|bricks-frontend|generate-style|astra-theme|kadence-|hello-elementor)#i', $haystack ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Safely duplicate `> img` selectors to `> img, > picture > img` so layout-transparent
	 * `<picture style="display:contents">` wrappers preserve direct-child CSS styling.
	 */
	private static function expandDirectImgSelectors( string $css ): string {
		if ( 0 === preg_match( '/>\s*img\b/i', $css ) ) {
			return $css;
		}

		$statements = CssMinifier::splitTopLevel( $css );
		$out        = '';

		foreach ( $statements as $stmt ) {
			$trimmed = CssSplitter::ltrimComments( $stmt );
			if ( '' === $trimmed ) {
				$out .= $stmt;
				continue;
			}
			$leadOffset = strlen( $stmt ) - strlen( $trimmed );

			if ( '@' === $trimmed[0] ) {
				if ( 1 === preg_match( '/^@(?:media|supports|layer|container|document)\b/i', $trimmed ) ) {
					$brace = CssSplitter::findBraceOutsideComments( $stmt, $leadOffset );
					$last  = strrpos( $stmt, '}' );
					if ( null !== $brace && false !== $last && $last > $brace ) {
						$inner = substr( $stmt, $brace + 1, $last - $brace - 1 );
						$out  .= substr( $stmt, 0, $brace + 1 ) . self::expandDirectImgSelectors( $inner ) . substr( $stmt, $last );
						continue;
					}
				}
				$out .= $stmt;
				continue;
			}

			$brace = CssSplitter::findBraceOutsideComments( $stmt, $leadOffset );
			if ( null === $brace ) {
				$out .= $stmt;
				continue;
			}

			$prelude = substr( $stmt, 0, $brace );
			if ( false === strpos( $prelude, '>' ) || false === stripos( $prelude, 'img' ) ) {
				$out .= $stmt;
				continue;
			}

			$body      = substr( $stmt, $brace );
			$selectors = self::splitSelectorList( $prelude );
			$rebuilt   = array();
			$seenNorm  = array();
			$changed   = false;

			foreach ( $selectors as $existingSel ) {
				$key = self::normalizeSelectorForDedupe( $existingSel );
				if ( '' !== $key ) {
					$seenNorm[ $key ] = true;
				}
			}

			foreach ( $selectors as $rawSel ) {
				$rebuilt[] = $rawSel;
				$expanded  = self::expandSelectorDirectImg( $rawSel );
				if ( null !== $expanded ) {
					$expKey = self::normalizeSelectorForDedupe( $expanded );
					if ( '' === $expKey || ! isset( $seenNorm[ $expKey ] ) ) {
						$rebuilt[] = $expanded;
						if ( '' !== $expKey ) {
							$seenNorm[ $expKey ] = true;
						}
						$changed = true;
					}
				}
			}

			$out .= $changed ? ( implode( ',', $rebuilt ) . $body ) : $stmt;
		}

		return $out;
	}

	private static function normalizeSelectorForDedupe( string $sel ): string {
		$s = preg_replace( '#/\\*.*?\\*/#s', '', $sel );
		$s = is_string( $s ) ? trim( $s ) : '';
		if ( '' === $s ) {
			return '';
		}
		$s = preg_replace( '/\s*([>+~])\s*/', '$1', $s );
		$s = is_string( $s ) ? preg_replace( '/\s+/', ' ', $s ) : '';
		return is_string( $s ) ? strtolower( $s ) : '';
	}

	private static function expandSelectorDirectImg( string $rawSel ): ?string {
		$sel = CssSplitter::ltrimComments( $rawSel );
		if ( '' === $sel || false === strpos( $sel, '>' ) || false === stripos( $sel, 'img' ) ) {
			return null;
		}
		$noComments = preg_replace( '#/\\*.*?\\*/#s', '', $sel );
		if ( is_string( $noComments ) && 1 === preg_match( '/\bpicture\s*>\s*img\b/i', $noComments ) ) {
			return null;
		}

		$leadWs = '';
		$rawLen = strlen( $rawSel );
		$wsIdx  = 0;
		while ( $wsIdx < $rawLen && ( ' ' === $rawSel[ $wsIdx ] || "\t" === $rawSel[ $wsIdx ] || "\n" === $rawSel[ $wsIdx ] || "\r" === $rawSel[ $wsIdx ] ) ) {
			$leadWs .= $rawSel[ $wsIdx ];
			$wsIdx++;
		}

		$len       = strlen( $sel );
		$depth     = 0;
		$quote     = '';
		$topMatch  = null;
		$hasMatch  = null;

		for ( $i = 0; $i < $len; $i++ ) {
			$c = $sel[ $i ];
			if ( '\\' === $c && $i + 1 < $len ) {
				$i++;
				continue;
			}
			if ( '' !== $quote ) {
				if ( $c === $quote ) {
					$quote = '';
				}
				continue;
			}
			if ( '/' === $c && $i + 1 < $len && '*' === $sel[ $i + 1 ] ) {
				$end = strpos( $sel, '*/', $i + 2 );
				if ( false === $end ) {
					break;
				}
				$i = $end + 1;
				continue;
			}
			if ( '"' === $c || "'" === $c ) {
				$quote = $c;
				continue;
			}
			if ( '(' === $c || '[' === $c ) {
				$depth++;
				continue;
			}
			if ( ( ')' === $c || ']' === $c ) && $depth > 0 ) {
				$depth--;
				continue;
			}

			if ( '>' === $c && 0 === $depth ) {
				$cand = self::matchDirectImgOccurrence( $sel, $i, $len, false );
				if ( null !== $cand ) {
					$topMatch = $cand;
				}
			} elseif ( '>' === $c && 1 === $depth && null === $hasMatch ) {
				$before = substr( $sel, 0, $i );
				if ( 1 === preg_match( '/:has\([^)]*$/i', $before ) ) {
					$cand = self::matchDirectImgOccurrence( $sel, $i, $len, true );
					if ( null !== $cand ) {
						$hasMatch = $cand;
					}
				}
			}
		}

		$chosen = null !== $topMatch ? $topMatch : $hasMatch;
		if ( null === $chosen ) {
			return null;
		}

		return $leadWs . substr( $sel, 0, $chosen['start'] ) . $chosen['replacement'] . substr( $sel, $chosen['end'] );
	}

	/**
	 * Classify a single `> img...` occurrence (either top-level or inside `:has(...)`)
	 * and compute its exact layout-preserving `<picture>` replacement.
	 *
	 * @return array{start:int,end:int,replacement:string}|null
	 */
	private static function matchDirectImgOccurrence( string $sel, int $gtPos, int $len, bool $inHas ): ?array {
		$j = $gtPos + 1;
		while ( $j < $len && ( ' ' === $sel[ $j ] || "\t" === $sel[ $j ] || "\n" === $sel[ $j ] || "\r" === $sel[ $j ] ) ) {
			$j++;
		}
		if ( $j + 3 > $len || 0 !== substr_compare( $sel, 'img', $j, 3, true ) ) {
			return null;
		}
		$afterIdx = $j + 3;
		$delim    = $inHas ? " \t\n\r.:#[,+~)" : " \t\n\r.:#[,+~";
		if ( $afterIdx < $len && false === strpos( $delim, $sel[ $afterIdx ] ) ) {
			return null;
		}

		$tail = substr( $sel, $afterIdx );
		$sp   = $inHas
			? ( $j > $gtPos + 1 )
			: ( ( $gtPos > 0 && ( ' ' === $sel[ $gtPos - 1 ] || "\t" === $sel[ $gtPos - 1 ] ) ) || ( $j > $gtPos + 1 ) );

		// Case 1: `> img + .cap` / `> img ~ .cap` -> `> picture + .cap` (never `> picture > img + .cap`).
		if ( 1 === preg_match( '/^\s*[+~]/', $tail ) ) {
			return array(
				'start'       => $gtPos,
				'end'         => $afterIdx,
				'replacement' => $sp ? '> picture' : '>picture',
			);
		}

		// Case 2: `> img:first-child + .cap` (unqualified img + positional `-child` pseudo + sibling combinator)
		// -> `> picture:first-child + .cap`.
		if ( 1 === preg_match( '/^(:(?:first|last|only|nth|nth-last)-child(?:\([^)]*\))?)(\s*[+~])/i', $tail, $pm ) ) {
			return array(
				'start'       => $gtPos,
				'end'         => $afterIdx + strlen( $pm[1] ),
				'replacement' => ( $sp ? '> picture' : '>picture' ) . $pm[1],
			);
		}

		// Qualified `img.foo + .cap` cannot safely drop `.foo` onto `<picture>`; skip.
		if ( 1 === preg_match( '/^[^\s>+~)]*\s*[+~]/', $tail ) ) {
			return null;
		}

		// `*-of-type` structural pseudos cannot map cleanly onto `<picture>`; skip.
		if ( 1 === preg_match( '/^[^\s>+~)]*:(?:first|last|only|nth|nth-last)-of-type\b/i', $tail ) ) {
			return null;
		}

		// Case 3: `> img[:qualifiers]:first-child` (or `:last-child` / `:only-child` / `:nth-child(...)` / `:nth-last-child(...)`)
		// -> move positional `-child` pseudo onto `<picture>`, preserving qualifiers on `img`:
		//    `.card > img.thumb:first-child` -> `.card > picture:first-child > img.thumb`.
		if ( 1 === preg_match( '/^((?:\.[a-zA-Z0-9_-]+|#[a-zA-Z0-9_-]+|\[[^\]]*\])*)(:(?:first|last|only|nth|nth-last)-child(?:\([^)]*\))?)/i', $tail, $pm ) ) {
			$quals  = $pm[1];
			$pseudo = $pm[2];
			$insert = $sp ? ( '> picture' . $pseudo . ' > ' ) : ( '>picture' . $pseudo . '>' );
			return array(
				'start'       => $gtPos,
				'end'         => $afterIdx + strlen( $pm[0] ),
				'replacement' => $insert . 'img' . $quals,
			);
		}

		// Any other structural `-child` after complex pseudo-classes cannot map cleanly; skip.
		if ( 1 === preg_match( '/^[^\s>+~)]*:(?:first|last|only|nth|nth-last)-child\b/i', $tail ) ) {
			return null;
		}

		// Default: `> img...` -> `> picture > img...`.
		return array(
			'start'       => $gtPos,
			'end'         => $j,
			'replacement' => $sp ? '> picture > ' : '>picture>',
		);
	}

	/**
	 * @return array<int,string>
	 */
	private static function splitSelectorList( string $prelude ): array {
		$len   = strlen( $prelude );
		$out   = array();
		$depth = 0;
		$quote = '';
		$start = 0;

		for ( $i = 0; $i < $len; $i++ ) {
			$c = $prelude[ $i ];
			if ( '\\' === $c && $i + 1 < $len ) {
				$i++;
				continue;
			}
			if ( '' !== $quote ) {
				if ( $c === $quote ) {
					$quote = '';
				}
				continue;
			}
			if ( '/' === $c && $i + 1 < $len && '*' === $prelude[ $i + 1 ] ) {
				$end = strpos( $prelude, '*/', $i + 2 );
				if ( false === $end ) {
					break;
				}
				$i = $end + 1;
				continue;
			}
			if ( '"' === $c || "'" === $c ) {
				$quote = $c;
				continue;
			}
			if ( '(' === $c || '[' === $c ) {
				$depth++;
			} elseif ( ( ')' === $c || ']' === $c ) && $depth > 0 ) {
				$depth--;
			} elseif ( ',' === $c && 0 === $depth ) {
				$out[] = substr( $prelude, $start, $i - $start );
				$start = $i + 1;
			}
		}
		$out[] = substr( $prelude, $start );
		return $out;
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
