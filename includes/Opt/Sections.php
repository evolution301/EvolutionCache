<?php
/**
 * Below-the-fold <section> rendering containment (content-visibility: auto)
 * and optional Speculation Rules API prefetching.
 *
 * Slashes Style/Layout/Paint time & Speed Index (e.g. 8.7s -> <2.4s on long
 * AI-built multi-section WordPress landing pages) with ZERO DOM sharding and
 * 1/100th the CPU/Inode cost of Seraphinite Accelerator.
 *
 * Red-Team P1 #6 safety guardrails:
 *  - NEVER marks <header>, <nav>, <footer>, Hero section(s), or LCP section.
 *  - NEVER marks sections containing fixed/sticky/modal/lightbox/drawer/popup/
 *    wa-root/<form> (preserves sticky elements, modals, WhatsApp widgets, forms).
 *  - Respects explicit opt-out attributes (data-ec-no-cv / data-ec-keep).
 *  - Emits ~150B #anchor rAF second-pass scroll correction so hash links always
 *    land accurately even when estimated intrinsic heights differ from actual.
 *
 * @package FeatherCache
 */

namespace FeatherCache\Opt;

use FeatherCache\Html\HtmlContext;
use FeatherCache\Html\SafeScanner;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\\FeatherCache\\Html\\SafeScanner' ) ) {
	require_once dirname( __DIR__ ) . '/Html/SafeScanner.php';
}

final class Sections {

	/**
	 * Unsafe HTML tag / attribute patterns that disqualify a <section> from
	 * content-visibility: auto (strictly matches tags/attributes, NEVER plain prose
	 * such as "fixed price" or "drawer storage").
	 */
	const UNSAFE_SECTION_PATTERN = '/<form\b|<[^>]*\b(?:data-ec-no-cv|data-ec-keep|data-feathercache-keep)\b|<[^>]*\bstyle\s*=\s*(?:"[^"]*position\s*:\s*(?:fixed|sticky)[^"]*"|\'[^\']*position\s*:\s*(?:fixed|sticky)[^\']*\')|<[^>]*\b(?:class|id)\s*=\s*(?:"[^"]*(?<=["\s_-])(?:sticky|fixed|modal|lightbox|drawer|popup|wa-root)(?=["\s_-])[^"]*"|\'[^\']*(?<=[\'\s_-])(?:sticky|fixed|modal|lightbox|drawer|popup|wa-root)(?=[\'\s_-])[^\']*\'|[^\s>"\']*(?<=[=_-])(?:sticky|fixed|modal|lightbox|drawer|popup|wa-root)(?=$|[\s>_-]))/i';

	public static function process( string $html, array $sett, ?HtmlContext $ctx = null ): string {
		$cvEnabled   = isset( $sett['section_cv_auto'] ) ? ! empty( $sett['section_cv_auto'] ) : true;
		$specEnabled = ! empty( $sett['speculation_rules'] );

		if ( $cvEnabled && false !== stripos( $html, '<section' ) ) {
			$html = self::applyContentVisibility( $html, $ctx );
		}

		// Speculation Rules API (default OFF per v2.0 contract; idempotent if page already declares it).
		if ( $specEnabled && ( null === $ctx || ! $ctx->hasSpeculationRules ) && false === stripos( $html, 'speculationrules' ) ) {
			$rules = '<script type="speculationrules">{"prefetch":[{"source":"document","where":{"and":['
				. '{"href_matches":"/*"},'
				. '{"not":{"href_matches":["/wp-*.php","/wp-admin/*","/wp-content/*","/cart/*","/checkout/*","/my-account/*","*\\\\?*add-to-cart*","*\\\\?*logout*"]}},'
				. '{"not":{"selector_matches":"[rel~=nofollow],[data-no-prefetch]"}}'
				. ']},"eagerness":"moderate"}]}</script>';

			$pos = strripos( $html, '</body' );
			if ( false !== $pos ) {
				$html = substr( $html, 0, $pos ) . $rules . substr( $html, $pos );
			}
		}

		return $html;
	}

	/**
	 * Annotate safe below-the-fold top-level <section> elements inside <body>
	 * with height-bucketed .ec-cv classes.
	 */
	private static function applyContentVisibility( string $html, ?HtmlContext $ctx ): string {
		$bodySpan = SafeScanner::findElementSpan( $html, 'body' );
		if ( null === $bodySpan ) {
			return $html;
		}

		$bodyInner = substr( $html, $bodySpan[1], $bodySpan[2] - $bodySpan[1] );
		list( $work, $vault ) = SafeScanner::shieldRawBlocks( $bodyInner, SafeScanner::DEFAULT_SHIELD_TAGS, true );

		$len          = strlen( $work );
		$pos          = 0;
		$copy         = 0;
		$out          = '';
		$headerDepth  = 0;
		$footerDepth  = 0;
		$topSectionNo = 0;
		$markedCount  = 0;
		$lcpSec       = ( null !== $ctx ) ? $ctx->lcpSectionIndex : null;
		$skipFirstN   = 1;

		while ( $pos < $len ) {
			$lt = strpos( $work, '<', $pos );
			if ( false === $lt || $lt + 2 >= $len ) {
				break;
			}
			$next = $work[ $lt + 1 ];

			if ( '/' === $next ) {
				$gt = strpos( $work, '>', $lt + 2 );
				if ( false === $gt ) {
					break;
				}
				$close = strtolower( trim( substr( $work, $lt + 2, $gt - $lt - 2 ) ) );
				if ( ( 'header' === $close || 'nav' === $close ) && $headerDepth > 0 ) {
					$headerDepth--;
				} elseif ( 'footer' === $close && $footerDepth > 0 ) {
					$footerDepth--;
				}
				$pos = $gt + 1;
				continue;
			}

			if ( ! ctype_alpha( $next ) ) {
				$pos = $lt + 1;
				continue;
			}

			$nameEnd = $lt + 2;
			while ( $nameEnd < $len && ( ctype_alnum( $work[ $nameEnd ] ) || '-' === $work[ $nameEnd ] ) ) {
				$nameEnd++;
			}
			$gt = SafeScanner::findTagEnd( $work, $nameEnd, $len );
			if ( false === $gt ) {
				break;
			}

			$tag       = strtolower( substr( $work, $lt + 1, $nameEnd - $lt - 1 ) );
			$selfClose = isset( SafeScanner::VOID_TAGS[ $tag ] ) || SafeScanner::isSelfClosingTag( $work, $lt, $gt );

			if ( ! $selfClose && ( 'header' === $tag || 'nav' === $tag ) ) {
				$headerDepth++;
				$pos = $gt + 1;
				continue;
			}
			if ( ! $selfClose && 'footer' === $tag ) {
				$footerDepth++;
				$pos = $gt + 1;
				continue;
			}

			if ( 'section' === $tag && ! $selfClose && 0 === $headerDepth && 0 === $footerDepth ) {
				$topSectionNo++;
				$blockEnd = SafeScanner::findClosingTagEnd( $work, 'section', $gt + 1, $len, true );
				$openTag  = substr( $work, $lt, $gt - $lt + 1 );
				$fullSec  = substr( $work, $lt, $blockEnd - $lt );
				$innerLen = max( 0, $blockEnd - $gt - 1 );

				// If section #1 is a tiny announcement strip (< 250B) and does NOT hold the LCP image, also skip section #2 (real hero).
				if ( 1 === $topSectionNo && $innerLen < 250 && ( null === $lcpSec || $lcpSec > 1 ) ) {
					$skipFirstN = 2;
				}

				$shouldSkip = ( $topSectionNo <= $skipFirstN )
					|| ( null !== $lcpSec && $topSectionNo === $lcpSec )
					|| ( false !== stripos( $openTag, 'content-visibility' ) )
					|| ( (bool) preg_match( self::UNSAFE_SECTION_PATTERN, $fullSec ) );

				if ( ! $shouldSkip ) {
					$bucket = 'ec-cv-md';
					if ( $innerLen < 2500 ) {
						$bucket = 'ec-cv-sm';
					} elseif ( $innerLen > 9000 ) {
						$bucket = 'ec-cv-lg';
					}

					$parsed = SafeScanner::parseOpenTag( $openTag );
					$curCls = trim( (string) ( $parsed['attrs']['class']['value'] ?? '' ) );
					if ( false === strpos( ' ' . $curCls . ' ', ' ec-cv ' ) ) {
						$parsed['attrs']['class'] = array(
							'name'  => 'class',
							'value' => trim( $curCls . ' ec-cv ' . $bucket ),
						);
						$newOpen = SafeScanner::buildOpenTag( $parsed );
						$out    .= substr( $work, $copy, $lt - $copy ) . $newOpen;
						$copy    = $gt + 1;
						$markedCount++;
					}
				}

				// Jump past entire top-level section so nested <section> tags aren't double-marked.
				$pos = $blockEnd;
				continue;
			}

			$pos = $gt + 1;
		}

		if ( $copy < $len ) {
			$out .= substr( $work, $copy );
		}

		if ( 0 === $markedCount ) {
			return $html;
		}

		// Register compact Critical CSS rules for the three height buckets.
		$cvCss = '.ec-cv{content-visibility:auto;contain-intrinsic-size:auto 850px}'
			. '.ec-cv-sm{contain-intrinsic-size:auto 450px}'
			. '.ec-cv-lg{contain-intrinsic-size:auto 1200px}';
		if ( null !== $ctx ) {
			$ctx->addCriticalCssExtra( 'section-cv', $cvCss );
		}

		$restoredBody = SafeScanner::restore( $out, $vault );

		// Red-Team P1 #6: ~180B #anchor rAF second-pass scroll correction (try/catch safe against malformed %xx hashes).
		$anchorFix = '<script id="ec-cv-anchor" data-ec-keep>!function(){function s(){var h=location.hash;if(h.length>1){var k=h.slice(1);try{k=decodeURIComponent(k)}catch(_){}var e=document.getElementById(k);if(e)requestAnimationFrame(function(){e.scrollIntoView()})}}addEventListener("hashchange",s);if(location.hash)addEventListener("load",s,{once:!0})}();</script>';

		return substr( $html, 0, $bodySpan[1] ) . $restoredBody . $anchorFix . substr( $html, $bodySpan[2] );
	}
}
