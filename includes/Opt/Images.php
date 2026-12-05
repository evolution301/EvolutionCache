<?php
/**
 * Smart white-hat LCP, responsive multi-breakpoint image, and CLS dimension engine.
 *
 * Fixes all v1.3.3 structural defects:
 *  - Zero static mutable state across calls; zero Pass 3->4 byte-offset drift
 *    (LCP preload is emitted AFTER final src/srcset/sizes mutations, into
 *    HeadInjector Slot 1 — eliminating LCP double downloads permanently).
 *  - Uses SafeScanner so <script> string templates, <noscript>, <template>, and
 *    HTML comments are never touched; XHTML self-closing <img /> tags are never
 *    corrupted.
 *  - Smart LCP scoring skips <header>/<nav>/<footer>, logos, TranslatePress flags,
 *    and small icons; detects <img>, <picture>, <video poster>, and Hero CSS
 *    background-image; strips mistaken WP loading="lazy" from the Hero LCP image
 *    and emits fetchpriority="high" loading="eager" decoding="sync" + responsive
 *    imagesrcset/imagesizes preload.
 *  - Auto-corrects AI-hallucinated mobile sizes (e.g. (max-width:768px) 1400px -> 100vw).
 *  - Injects paired width+height for all local raster & SVG images (plus 18x12
 *    fallback for .trp-flag-image behind WP Hide) to lock CLS=0.
 *  - Uses O(1) ImageQueue::lookupVariants() + async background multi-breakpoint
 *    (384/480/768/1024w) AVIF/WebP generation (never blocks cold TTFB).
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
if ( ! class_exists( '\\FeatherCache\\Opt\\ImageQueue' ) ) {
	require_once __DIR__ . '/ImageQueue.php';
}

final class Images {

	/** Non-LCP class/URL hints (logos, language flags, UI icons, tracking pixels). */
	const NON_LCP_PATTERN = '/(?:site-logo|custom-logo|header-logo|navbar-brand|trp-flag|wp-smiley|emoji|avatar|gravatar|favicon|badge|icon-|social-icon|pixel\.gif)/i';

	/** Explicit lazy opt-out markers on <img> tags. */
	const LAZY_OPTOUT_PATTERN = '/(?:skip-lazy|no-lazy|data-lzl|lazyload|data-noptim|data-ec-keep|data-feathercache-keep)/i';

	/**
	 * Main pipeline entry point.
	 * Backwards-compatible with 2-argument calls Images::process( $html, $sett ).
	 */
	public static function process( string $html, array $sett, ?HtmlContext $ctx = null, ?HeadInjector $head = null ): string {
		$standalone = ( null === $ctx || null === $head );
		if ( null === $ctx ) {
			$ctx = HtmlContext::analyze( $html );
		}
		if ( null === $head ) {
			$head = new HeadInjector( $ctx );
		}

		$imgLazy       = ! empty( $sett['img_lazy'] );
		$imgLcp        = isset( $sett['img_lcp'] ) ? ! empty( $sett['img_lcp'] ) : ! empty( $sett['img_lcp_preload'] );
		$imgDimensions = isset( $sett['img_dimensions'] ) ? ! empty( $sett['img_dimensions'] ) : true;
		$imgSizesFix   = isset( $sett['img_sizes_fix'] ) ? ! empty( $sett['img_sizes_fix'] ) : true;
		$imgAvifWebp   = isset( $sett['img_avif_webp'] ) ? ! empty( $sett['img_avif_webp'] ) : true;
		$imgResize     = isset( $sett['img_resize'] ) ? ! empty( $sett['img_resize'] ) : true;
		$eagerCount    = isset( $sett['img_eager_count'] ) ? max( 0, (int) $sett['img_eager_count'] ) : 2;

		$bodySpan = SafeScanner::findElementSpan( $html, 'body' );
		if ( null === $bodySpan ) {
			return $html;
		}

		$bodyStart = $bodySpan[1];
		$bodyEnd   = $bodySpan[2];
		$bodyInner = substr( $html, $bodyStart, $bodyEnd - $bodyStart );

		// Shield raw-text blocks (<script>, <style>, <noscript>, <template>, <textarea>, <pre>, <svg>, comments).
		list( $work, $vault ) = SafeScanner::shieldRawBlocks( $bodyInner, SafeScanner::DEFAULT_SHIELD_TAGS, true );

		// Pass 1: Walk shielded <body> once to inventory all <img>, <picture>, <video poster>, and Hero CSS bg-images.
		$scan = self::inventoryBody( $work );

		// Pass 2: Pick white-hat LCP winner (img/picture > video poster > Hero CSS background-image).
		$lcpChoice = $imgLcp ? self::selectLcpCandidate( $scan, $imgDimensions ) : null;
		if ( null !== $lcpChoice && null !== $lcpChoice['section'] ) {
			$ctx->lcpSectionIndex = $lcpChoice['section'];
		}

		$lcpImgIdx = ( null !== $lcpChoice && 'img' === $lcpChoice['kind'] ) ? $lcpChoice['img_index'] : -1;

		// Pass 3: Transform every <img> in reverse-safe single pass (or linear copy), recording final LCP preload spec.
		$lcpPreloadSpec  = null;
		$eagerAssigned   = 0;
		$out             = '';
		$copy            = 0;
		$workLen         = strlen( $work );
		$wrappedPicCount = 0;

		foreach ( $scan['imgs'] as $idx => $info ) {
			$parsed  = $info['parsed'];
			$isLcp   = ( $idx === $lcpImgIdx );
			$inHead  = $info['in_header'];
			$inPic   = ( $info['picture_index'] >= 0 );
			$src     = trim( (string) ( $parsed['attrs']['src']['value'] ?? '' ) );
			$isData  = ( 0 === stripos( $src, 'data:' ) );
			$isTrack = self::isTrackingOrHidden( $parsed, $src );

			// 3a. Resolve local file & dimensions once.
			$localPath = ( '' !== $src && ! $isData ) ? CacheStore::urlToPath( $src ) : null;
			$dims      = ( null !== $localPath ) ? ImageQueue::getDimensions( $localPath ) : null;

			// 3b. Inject missing width / height pairs (CLS=0 lockdown), never corrupting non-pixel values like width="100%" or "auto".
			if ( $imgDimensions && ! $isTrack ) {
				$curW = self::parsePixelDim( $parsed, 'width' );
				$curH = self::parsePixelDim( $parsed, 'height' );

				if ( $curW >= 0 && $curH >= 0 && ( 0 === $curW || 0 === $curH ) ) {
					$useDims = $dims;
					// Fallback for TranslatePress flags hidden behind custom plugin URL paths (Red-Team P1 #7).
					if ( null === $useDims && self::isTrpFlag( $parsed, $src ) ) {
						$useDims = array( 'w' => 18, 'h' => 12 );
					}
					if ( null !== $useDims && $useDims['w'] > 0 && $useDims['h'] > 0 ) {
						if ( $curW > 0 && 0 === $curH ) {
							$curH = max( 1, (int) round( $curW * ( $useDims['h'] / $useDims['w'] ) ) );
						} elseif ( $curH > 0 && 0 === $curW ) {
							$curW = max( 1, (int) round( $curH * ( $useDims['w'] / $useDims['h'] ) ) );
						} else {
							$curW = $useDims['w'];
							$curH = $useDims['h'];
						}
						$parsed['attrs']['width']  = array( 'name' => 'width', 'value' => (string) $curW );
						$parsed['attrs']['height'] = array( 'name' => 'height', 'value' => (string) $curH );
					}
				}
			}

			// 3c. Fix AI-hallucinated sizes attribute (e.g. `(max-width:768px) 1400px` -> `(max-width:768px) 100vw`).
			if ( $imgSizesFix && isset( $parsed['attrs']['sizes']['value'] ) ) {
				$fixedSizes = self::fixSizesAttr( (string) $parsed['attrs']['sizes']['value'] );
				if ( $fixedSizes !== $parsed['attrs']['sizes']['value'] ) {
					$parsed['attrs']['sizes']['value'] = $fixedSizes;
				}
			}

			// 3d. Async multi-breakpoint AVIF/WebP lookup (O(1) file_exists, NEVER blocks TTFB).
			// Skip lookup/enqueue entirely for already-wrapped <picture>, <header>/<nav>, fragile containers, and explicit opt-outs.
			$pictureWrapAvif = '';
			$pictureWrapWebp = '';
			$skipPicture     = $inPic || $inHead || ! empty( $info['skip_picture'] ) || self::hasPictureOptOut( $parsed );
			if ( $imgAvifWebp && ! $skipPicture && null !== $localPath && null !== $dims && ! $isTrack && ! $isData ) {
				$ext = strtolower( (string) pathinfo( $localPath, PATHINFO_EXTENSION ) );
				if ( in_array( $ext, array( 'jpg', 'jpeg', 'png', 'webp' ), true ) ) {
					$variants = ImageQueue::lookupVariants( $src, $localPath, $dims['w'], $imgResize );
					if ( $variants['missing'] ) {
						ImageQueue::enqueue( $src, $localPath, $ctx->requestUrl, $imgResize );
					}

					$effectiveSizes = isset( $parsed['attrs']['sizes']['value'] ) && '' !== trim( (string) $parsed['attrs']['sizes']['value'] )
						? (string) $parsed['attrs']['sizes']['value']
						: '(max-width: 768px) 100vw, ' . min( $dims['w'], 1200 ) . 'px';

					// Wrap in <picture class="ec-pic"> whenever AVIF OR WebP variants exist
					// so WebP-only servers serve WebP even when WP core already populated <img srcset>.
					if ( ! empty( $variants['avif'] ) || ! empty( $variants['webp'] ) ) {
						if ( ! empty( $variants['avif'] ) ) {
							$pictureWrapAvif = self::formatSrcset( $variants['avif'] );
						}
						if ( ! empty( $variants['webp'] ) ) {
							$pictureWrapWebp = self::formatSrcset( $variants['webp'] );
						}
						if ( ! isset( $parsed['attrs']['sizes'] ) || '' === trim( (string) ( $parsed['attrs']['sizes']['value'] ?? '' ) ) ) {
							$parsed['attrs']['sizes'] = array( 'name' => 'sizes', 'value' => $effectiveSizes );
						}
					}
				}
			}

			// Add safe default sizes if srcset exists without sizes.
			if ( $imgSizesFix && isset( $parsed['attrs']['srcset']['value'] ) && '' !== trim( (string) $parsed['attrs']['srcset']['value'] )
				&& ( ! isset( $parsed['attrs']['sizes']['value'] ) || '' === trim( (string) $parsed['attrs']['sizes']['value'] ) )
			) {
				$maxW = ( null !== $dims && $dims['w'] > 0 ) ? min( $dims['w'], 1200 ) : 1200;
				$parsed['attrs']['sizes'] = array( 'name' => 'sizes', 'value' => '(max-width: 768px) 100vw, ' . $maxW . 'px' );
			}

			// 3e. Apply LCP / Eager / Lazy loading attributes cleanly.
			if ( $isLcp ) {
				// Always strip mistaken WP loading="lazy" on the Hero LCP image!
				$parsed['attrs']['loading']       = array( 'name' => 'loading', 'value' => 'eager' );
				$parsed['attrs']['fetchpriority'] = array( 'name' => 'fetchpriority', 'value' => 'high' );
				$parsed['attrs']['decoding']      = array( 'name' => 'decoding', 'value' => 'sync' );
				$eagerAssigned++;

				// Capture finalized preload spec AFTER all URL/srcset/sizes mutations!
				$lcpPreloadSpec = self::buildPreloadSpec(
					$parsed,
					$pictureWrapAvif,
					$pictureWrapWebp,
					$inPic ? ( $scan['pictures'][ $info['picture_index'] ] ?? array() ) : array()
				);
			} else {
				$isAriaHiddenImg = ! empty( $info['in_hidden'] ) || self::isImgAriaHidden( $parsed );
				if ( $inHead ) {
					// Header/nav logos & flags stay eager without consuming main-content $eagerAssigned slots.
				} elseif ( ! $isTrack && ! $info['in_footer'] && empty( $info['in_popup'] ) && ! $isAriaHiddenImg && $eagerAssigned < $eagerCount && ! self::isSmallIcon( $parsed, $dims, $src ) ) {
					$eagerAssigned++;
					// Keep eager (do NOT add loading="lazy").
				} elseif ( $imgLazy && ! $isTrack && '' !== $src && ! $isData ) {
					$hasLoading = isset( $parsed['attrs']['loading'] );
					$rawTag     = substr( $work, $info['start'], $info['end'] - $info['start'] );
					if ( ! $hasLoading && ! preg_match( self::LAZY_OPTOUT_PATTERN, $rawTag ) ) {
						$parsed['attrs']['loading']  = array( 'name' => 'loading', 'value' => 'lazy' );
						$parsed['attrs']['decoding'] = array( 'name' => 'decoding', 'value' => 'async' );
					}
				}
			}

			// Emit rebuilt tag (with zero-specificity :where(picture.ec-pic){display:contents} AVIF/WebP wrapper so author `picture {...}` rules always win!).
			$newTag = SafeScanner::buildOpenTag( $parsed );
			if ( '' !== $pictureWrapAvif || '' !== $pictureWrapWebp ) {
				$szAttr = htmlspecialchars( (string) ( $parsed['attrs']['sizes']['value'] ?? '100vw' ), ENT_QUOTES, 'UTF-8', true );
				$pic    = '<picture class="ec-pic">';
				if ( '' !== $pictureWrapAvif ) {
					$pic .= '<source type="image/avif" srcset="' . htmlspecialchars( $pictureWrapAvif, ENT_QUOTES, 'UTF-8', true ) . '" sizes="' . $szAttr . '">';
				}
				if ( '' !== $pictureWrapWebp ) {
					$pic .= '<source type="image/webp" srcset="' . htmlspecialchars( $pictureWrapWebp, ENT_QUOTES, 'UTF-8', true ) . '" sizes="' . $szAttr . '">';
				}
				$newTag = $pic . $newTag . '</picture>';
				$wrappedPicCount++;
			}

			$out .= substr( $work, $copy, $info['start'] - $copy ) . $newTag;
			$copy = $info['end'];
		}

		if ( $copy < $workLen ) {
			$out .= substr( $work, $copy );
		}

		// Also fix AI-hallucinated sizes on existing <picture><source> tags!
		if ( $imgSizesFix && false !== stripos( $out, '<source' ) ) {
			$out = SafeScanner::replaceOpenTags(
				$out,
				array( 'source' ),
				function ( string $openTag ) {
					$sp = SafeScanner::parseOpenTag( $openTag );
					if ( isset( $sp['attrs']['sizes']['value'] ) ) {
						$fixed = self::fixSizesAttr( (string) $sp['attrs']['sizes']['value'] );
						if ( $fixed !== $sp['attrs']['sizes']['value'] ) {
							$sp['attrs']['sizes']['value'] = $fixed;
							return SafeScanner::buildOpenTag( $sp );
						}
					}
					return $openTag;
				},
				array()
			);
		}

		// Also rewrite <video poster="..."> local images to an optimized WebP variant
		// (e.g. 768w.webp ~25-30KB instead of downloading a 494KB raw JPG poster!).
		$rewrittenPosterUrl = null;
		if ( $imgAvifWebp && false !== stripos( $out, '<video' ) ) {
			$out = SafeScanner::replaceOpenTags(
				$out,
				array( 'video' ),
				function ( string $openTag ) use ( $ctx, $imgResize, &$rewrittenPosterUrl ) {
					$vp     = SafeScanner::parseOpenTag( $openTag );
					$poster = trim( (string) ( $vp['attrs']['poster']['value'] ?? '' ) );
					if ( '' === $poster || 0 === stripos( $poster, 'data:' ) ) {
						return $openTag;
					}
					$pPath = CacheStore::urlToPath( $poster );
					if ( null === $pPath ) {
						return $openTag;
					}
					$ext = strtolower( (string) pathinfo( $pPath, PATHINFO_EXTENSION ) );
					if ( ! in_array( $ext, array( 'jpg', 'jpeg', 'png', 'webp' ), true ) ) {
						return $openTag;
					}
					$pDims = ImageQueue::getDimensions( $pPath );
					if ( null === $pDims || $pDims['w'] <= 0 ) {
						return $openTag;
					}
					$variants = ImageQueue::lookupVariants( $poster, $pPath, $pDims['w'], $imgResize );
					if ( $variants['missing'] ) {
						ImageQueue::enqueue( $poster, $pPath, $ctx->requestUrl, $imgResize );
					}
					$bestWebp = self::pickPosterWebp( $variants['webp'] );
					if ( null !== $bestWebp && $bestWebp !== $poster ) {
						$vp['attrs']['poster'] = array( 'name' => 'poster', 'value' => $bestWebp );
						if ( null === $rewrittenPosterUrl ) {
							$rewrittenPosterUrl = array( 'orig' => $poster, 'new' => $bestWebp );
						}
						return SafeScanner::buildOpenTag( $vp );
					}
					return $openTag;
				},
				array()
			);
		}

		// Handle non-<img> LCP candidates (Hero <video poster="..."> or Hero CSS background-image).
		if ( null === $lcpPreloadSpec && null !== $lcpChoice && ! empty( $lcpChoice['url'] ) ) {
			$lcpHref = $lcpChoice['url'];
			if ( 'poster' === $lcpChoice['kind'] && null !== $rewrittenPosterUrl && $rewrittenPosterUrl['orig'] === $lcpHref ) {
				$lcpHref = $rewrittenPosterUrl['new'];
			}
			$lcpPreloadSpec = array(
				'href'          => $lcpHref,
				'fetchpriority' => 'high',
			);
		}

		// Emit finalized LCP preload into HeadInjector Slot 1 (guaranteed synchronized!).
		if ( $imgLcp && null !== $lcpPreloadSpec ) {
			if ( isset( $lcpPreloadSpec['multi'] ) ) {
				foreach ( $lcpPreloadSpec['multi'] as $oneSpec ) {
					$head->addImagePreload( $oneSpec );
				}
			} else {
				$head->addImagePreload( $lcpPreloadSpec );
			}
		}

		// Persist any newly probed image dimensions once.
		ImageQueue::flushDimensionCache();

		// Restore vaulted blocks & stitch updated <body> back into full HTML.
		$restoredBody = SafeScanner::restore( $out, $vault );
		$html         = substr( $html, 0, $bodyStart ) . $restoredBody . substr( $html, $bodyEnd );

		if ( $wrappedPicCount > 0 && false === strpos( $html, 'id="ec-pic-css"' ) ) {
			// picture:where(.ec-pic) has specificity (0,0,1) — beats earlier global CSS resets like `picture{display:block}`
			// while still yielding to every contextual author rule (`.card picture` (0,1,1), `figure picture` (0,0,2), etc.).
			$picStyle = '<style id="ec-pic-css">:where(picture.ec-pic){display:contents}picture:where(.ec-pic){display:contents}</style>';
			$headSpan = SafeScanner::findElementSpan( $html, 'head' );
			if ( null !== $headSpan ) {
				$html = substr( $html, 0, $headSpan[2] ) . $picStyle . substr( $html, $headSpan[2] );
			} else {
				$html = substr( $html, 0, $bodyStart ) . $picStyle . substr( $html, $bodyStart );
			}
		}

		// Fail-safe runtime guard: if any theme/plugin JS dynamically swaps img.src or img.srcset
		// inside a generated <picture class="ec-pic">, drop stale <source> siblings immediately
		// so dynamic hover previews, WooCommerce variations, and color swatches never freeze.
		if ( $wrappedPicCount > 0 && false === strpos( $html, 'id="ec-pic-rt"' ) ) {
			$picRt   = '<script id="ec-pic-rt" data-ec-keep>!function(){if(!window.MutationObserver)return;var ps=document.querySelectorAll("picture.ec-pic");if(!ps.length)return;var mo=new MutationObserver(function(ms){for(var i=0;i<ms.length;i++){var m=ms[i],t=m.target,p=t&&t.parentNode;if(m.oldValue===t.getAttribute(m.attributeName))continue;if(p&&p.classList&&p.classList.contains("ec-pic")){var ss=p.querySelectorAll("source");for(var j=0;j<ss.length;j++)ss[j].remove()}}});for(var k=0;k<ps.length;k++){var im=ps[k].querySelector("img");if(im)mo.observe(im,{attributes:!0,attributeOldValue:!0,attributeFilter:["src","srcset"]})}}();</script>';
			$endSpan = SafeScanner::findElementSpan( $html, 'body' );
			if ( null !== $endSpan ) {
				$html = substr( $html, 0, $endSpan[2] ) . $picRt . substr( $html, $endSpan[2] );
			}
		}

		if ( $standalone ) {
			$html = $head->commit( $html );
		}

		return $html;
	}

	/**
	 * Fix AI-hallucinated mobile sizes clauses like `(max-width: 768px) 1400px`
	 * where the declared image slot width exceeds the viewport breakpoint itself.
	 */
	public static function fixSizesAttr( string $sizes ): string {
		$fixed = preg_replace_callback(
			'/\(\s*max-width\s*:\s*(\d+)px\s*\)\s*(\d+)px/i',
			function ( $m ) {
				$bp  = (int) $m[1];
				$val = (int) $m[2];
				if ( $bp > 0 && $val > $bp ) {
					return '(max-width: ' . $bp . 'px) 100vw';
				}
				return $m[0];
			},
			$sizes
		);
		return is_string( $fixed ) ? $fixed : $sizes;
	}

	/**
	 * Walk shielded <body> once and inventory all <img>, <picture><source>,
	 * Hero <video poster>, and Hero inline CSS background-image URLs.
	 *
	 * @return array{imgs:array,pictures:array,posters:array,bg_urls:array}
	 */
	private static function inventoryBody( string $work ): array {
		$imgs         = array();
		$pictures     = array();
		$posters      = array();
		$bgUrls       = array();

		$len          = strlen( $work );
		$pos          = 0;
		$headerDepth  = 0;
		$footerDepth  = 0;
		$popupDepth   = 0;
		$hiddenDepth  = 0;
		$respHidDepth = 0;
		$picSkipDepth = 0;
		$sectionDepth = 0;
		$topSection   = 0;
		$activePic    = -1;
		$tagStack     = array();
		$tagIndices   = array();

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
				$closeName = strtolower( trim( substr( $work, $lt + 2, $gt - $lt - 2 ) ) );
				if ( ! empty( $tagIndices[ $closeName ] ) ) {
					$matchIdx = $tagIndices[ $closeName ][ count( $tagIndices[ $closeName ] ) - 1 ];
					while ( count( $tagStack ) > $matchIdx ) {
						$frame = array_pop( $tagStack );
						$fTag  = $frame[0];
						$flags = $frame[1];
						array_pop( $tagIndices[ $fTag ] );
						if ( empty( $tagIndices[ $fTag ] ) ) {
							unset( $tagIndices[ $fTag ] );
						}
						if ( ( $flags & 1 ) && $headerDepth > 0 ) {
							$headerDepth--;
						}
						if ( ( $flags & 2 ) && $footerDepth > 0 ) {
							$footerDepth--;
						}
						if ( ( $flags & 4 ) && $popupDepth > 0 ) {
							$popupDepth--;
						}
						if ( ( $flags & 8 ) && $hiddenDepth > 0 ) {
							$hiddenDepth--;
						}
						if ( ( $flags & 16 ) && $respHidDepth > 0 ) {
							$respHidDepth--;
						}
						if ( ( $flags & 32 ) && $picSkipDepth > 0 ) {
							$picSkipDepth--;
						}
						if ( ( $flags & 64 ) && $sectionDepth > 0 ) {
							$sectionDepth--;
						}
						if ( $flags & 128 ) {
							$activePic = -1;
						}
					}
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

			$tag        = strtolower( substr( $work, $lt + 1, $nameEnd - $lt - 1 ) );
			$openTag    = substr( $work, $lt, $gt - $lt + 1 );
			$selfClose  = isset( SafeScanner::VOID_TAGS[ $tag ] ) || SafeScanner::isSelfClosingTag( $work, $lt, $gt );
			$curSection = ( 0 === $headerDepth && 0 === $footerDepth && 0 === $popupDepth && $sectionDepth > 0 ) ? $topSection : null;

			if ( ! $selfClose ) {
				$isHeader  = ( 'header' === $tag || 'nav' === $tag );
				$isFooter  = ( 'footer' === $tag );
				$isPopup   = self::isPopupOpenTag( $tag, $openTag );
				$isHidden  = self::isHiddenAncestorOpenTag( $openTag );
				$isRespHid = self::isRespHiddenOpenTag( $openTag );
				$isPicSkip = self::isFragilePicContainerOpenTag( $openTag );
				$isSection = ( 'section' === $tag );
				$isPicture = ( 'picture' === $tag );

				if ( $isHeader ) {
					$headerDepth++;
				} elseif ( $isFooter ) {
					$footerDepth++;
				} elseif ( $isSection ) {
					if ( 0 === $sectionDepth && 0 === $headerDepth && 0 === $footerDepth && 0 === $popupDepth && ! $isPopup ) {
						$topSection++;
					}
					$sectionDepth++;
					if ( 0 === $headerDepth && 0 === $footerDepth && 0 === $popupDepth && ! $isPopup ) {
						$curSection = $topSection;
					}
				} elseif ( $isPicture ) {
					$activePic              = count( $pictures );
					$pictures[ $activePic ] = array();
				}

				if ( $isPopup ) {
					$popupDepth++;
				}
				if ( $isHidden ) {
					$hiddenDepth++;
				}
				if ( $isRespHid ) {
					$respHidDepth++;
				}
				if ( $isPicSkip ) {
					$picSkipDepth++;
				}

				$flags = ( $isHeader ? 1 : 0 )
					| ( $isFooter ? 2 : 0 )
					| ( $isPopup ? 4 : 0 )
					| ( $isHidden ? 8 : 0 )
					| ( $isRespHid ? 16 : 0 )
					| ( $isPicSkip ? 32 : 0 )
					| ( $isSection ? 64 : 0 )
					| ( $isPicture ? 128 : 0 );
				$tagIndices[ $tag ][] = count( $tagStack );
				$tagStack[]           = array( $tag, $flags );
			}

			if ( 'source' === $tag && $activePic >= 0 ) {
				$sp = SafeScanner::parseOpenTag( $openTag );
				$pictures[ $activePic ][] = array(
					'srcset' => trim( (string) ( $sp['attrs']['srcset']['value'] ?? '' ) ),
					'sizes'  => self::fixSizesAttr( trim( (string) ( $sp['attrs']['sizes']['value'] ?? '' ) ) ),
					'type'   => strtolower( trim( (string) ( $sp['attrs']['type']['value'] ?? '' ) ) ),
					'media'  => trim( (string) ( $sp['attrs']['media']['value'] ?? '' ) ),
				);
			} elseif ( 'img' === $tag ) {
				$imgs[] = array(
					'start'          => $lt,
					'end'            => $gt + 1,
					'offset'         => $lt,
					'parsed'         => SafeScanner::parseOpenTag( $openTag ),
					'in_header'      => ( $headerDepth > 0 ),
					'in_footer'      => ( $footerDepth > 0 ),
					'in_popup'       => ( $popupDepth > 0 ),
					'in_hidden'      => ( $hiddenDepth > 0 ),
					'in_resp_hidden' => ( $respHidDepth > 0 ),
					'skip_picture'   => ( $picSkipDepth > 0 ),
					'section'        => $curSection,
					'picture_index'  => $activePic,
				);
			} elseif ( 'video' === $tag && 0 === $headerDepth && 0 === $footerDepth && 0 === $popupDepth && 0 === $hiddenDepth && 0 === $respHidDepth && ( null === $curSection || $curSection <= 2 ) ) {
				$poster = SafeScanner::getAttr( $openTag, 'poster' );
				if ( null !== $poster && '' !== trim( $poster ) && 0 !== stripos( $poster, 'data:' ) ) {
					$posters[] = array(
						'url'     => trim( $poster ),
						'section' => $curSection,
					);
				}
			}

			// Capture Hero inline CSS background-image in first 2 sections (or top of body), outside header/footer/popup/hidden.
			if ( 0 === $headerDepth && 0 === $footerDepth && 0 === $popupDepth && 0 === $hiddenDepth && 0 === $respHidDepth && ( null === $curSection || $curSection <= 2 ) && $lt < 20000 ) {
				if ( false !== stripos( $openTag, 'background' ) && false !== stripos( $openTag, 'url(' ) ) {
					$styleVal = (string) SafeScanner::getAttr( $openTag, 'style' );
					if ( preg_match( '/background(?:-image)?\s*:[^;]*url\(\s*["\']?([^"\')\s]+)["\']?\s*\)/i', $styleVal, $bm ) ) {
						$bg = trim( $bm[1] );
						if ( '' !== $bg && 0 !== stripos( $bg, 'data:' ) && ! preg_match( '/\.svg(\?|$)/i', $bg ) ) {
							$bgUrls[] = array(
								'url'     => $bg,
								'section' => $curSection,
							);
						}
					}
				}
			}

			$pos = $gt + 1;
		}

		return array(
			'imgs'     => $imgs,
			'pictures' => $pictures,
			'posters'  => $posters,
			'bg_urls'  => $bgUrls,
		);
	}

	/**
	 * Score visual candidates and select the true above-the-fold Hero LCP element.
	 *
	 * @return array{kind:string,img_index?:int,url?:string,section:?int}|null
	 */
	private static function selectLcpCandidate( array $scan, bool $probeDims ): ?array {
		$bestIdx     = -1;
		$bestScore   = -1;
		$bestSection = null;
		$mainImgPos  = 0;

		foreach ( $scan['imgs'] as $idx => $info ) {
			if ( $info['in_header'] || $info['in_footer'] || ! empty( $info['in_popup'] ) || ! empty( $info['in_hidden'] ) || ! empty( $info['in_resp_hidden'] ) ) {
				continue;
			}
			// Do not pick images buried deep in below-the-fold sections (section >= 3).
			if ( null !== $info['section'] && $info['section'] > 2 ) {
				continue;
			}

			$parsed = $info['parsed'];
			$src    = trim( (string) ( $parsed['attrs']['src']['value'] ?? '' ) );
			if ( '' === $src || 0 === stripos( $src, 'data:' ) || self::isTrackingOrHidden( $parsed, $src ) || self::hasSelfLcpExclusion( $parsed ) ) {
				continue;
			}

			$cls = (string) ( $parsed['attrs']['class']['value'] ?? '' );
			if ( preg_match( self::NON_LCP_PATTERN, $cls . ' ' . $src ) || preg_match( '/\.svg(\?|$)/i', $src ) ) {
				continue;
			}

			$w = self::parsePixelDim( $parsed, 'width' );
			$h = self::parsePixelDim( $parsed, 'height' );
			if ( $w < 0 ) {
				$w = 0;
			}
			if ( $h < 0 ) {
				$h = 0;
			}

			if ( ( $w <= 0 || $h <= 0 ) && $probeDims ) {
				$local = CacheStore::urlToPath( $src );
				if ( null !== $local ) {
					$d = ImageQueue::getDimensions( $local );
					if ( null !== $d ) {
						$w = $d['w'];
						$h = $d['h'];
					}
				}
			}

			// Reject small decorative icons/thumbnails when dimensions are known.
			if ( $w > 0 && $h > 0 && ( $w < 200 || $h < 120 || ( $w * $h ) < 40000 ) ) {
				continue;
			}

			$pos = $mainImgPos;
			$mainImgPos++;

			// Explicit developer/theme LCP hint wins immediately.
			$explicit = isset( $parsed['attrs']['data-ec-lcp'] )
				|| ( isset( $parsed['attrs']['fetchpriority']['value'] ) && 0 === strcasecmp( (string) $parsed['attrs']['fetchpriority']['value'], 'high' ) );

			// On <section>-less pages, avoid letting deep bottom banners overtake evaluated early candidates.
			if ( null === $info['section'] && ! $explicit && $pos >= 6 && $bestIdx >= 0 ) {
				continue;
			}

			$score = 100;
			if ( $explicit ) {
				$score += 10000;
			}

			// Strongly favor first hero section & earlier post-filter DOM position.
			if ( 1 === $info['section'] ) {
				$score += 300;
				$score -= $pos * 15;
			} elseif ( null === $info['section'] ) {
				if ( 0 === $pos ) {
					$score += 450;
				} elseif ( 1 === $pos ) {
					$score += 300;
				} elseif ( 2 === $pos ) {
					$score += 150;
				}
				$score -= $pos * 60;
			} else {
				$score -= $pos * 15;
			}

			// Area bonus (capped so giant offscreen images don't beat explicit hero).
			if ( $w > 0 && $h > 0 ) {
				$score += min( 500, (int) ( ( $w * $h ) / 2000 ) );
			}

			if ( ( 1 === $info['section'] || ( null === $info['section'] && $pos < 4 ) )
				&& preg_match( '/(?:hero|banner|poster|lcp|featured|cover)/i', $cls . ' ' . $src )
			) {
				$score += 150;
			}

			if ( $score > $bestScore ) {
				$bestScore   = $score;
				$bestIdx     = $idx;
				$bestSection = $info['section'];
			}
		}

		if ( $bestIdx >= 0 ) {
			return array(
				'kind'      => 'img',
				'img_index' => $bestIdx,
				'section'   => $bestSection,
			);
		}

		if ( ! empty( $scan['posters'] ) ) {
			return array(
				'kind'    => 'poster',
				'url'     => $scan['posters'][0]['url'],
				'section' => $scan['posters'][0]['section'],
			);
		}

		if ( ! empty( $scan['bg_urls'] ) ) {
			return array(
				'kind'    => 'bg',
				'url'     => $scan['bg_urls'][0]['url'],
				'section' => $scan['bg_urls'][0]['section'],
			);
		}

		return null;
	}

	/**
	 * Build an exact HeadInjector preload specification matching the finalized
	 * <picture> / <img> markup so Chrome NEVER double-downloads the LCP image.
	 */
	private static function buildPreloadSpec( array $parsed, string $wrapAvif, string $wrapWebp, array $pictureSources ): array {
		$sizes = trim( (string) ( $parsed['attrs']['sizes']['value'] ?? '' ) );

		// 1. If Images wrapped this LCP <img> in a newly generated AVIF/WebP <picture>:
		if ( '' !== $wrapAvif ) {
			return array(
				'imagesrcset'   => $wrapAvif,
				'imagesizes'    => '' !== $sizes ? $sizes : '100vw',
				'type'          => 'image/avif',
				'fetchpriority' => 'high',
			);
		}
		if ( '' !== $wrapWebp ) {
			return array(
				'imagesrcset'   => $wrapWebp,
				'imagesizes'    => '' !== $sizes ? $sizes : '100vw',
				'type'          => 'image/webp',
				'fetchpriority' => 'high',
			);
		}

		// 2. Existing <picture><source> elements (supports art-directed media queries & WebP/AVIF sources!):
		if ( ! empty( $pictureSources ) ) {
			$mediaSpecs = array();
			$bestPlain  = null;

			foreach ( $pictureSources as $s ) {
				if ( '' === $s['srcset'] ) {
					continue;
				}
				$spec = array(
					'imagesrcset'   => $s['srcset'],
					'imagesizes'    => '' !== $s['sizes'] ? $s['sizes'] : ( '' !== $sizes ? $sizes : '100vw' ),
					'type'          => $s['type'],
					'media'         => $s['media'],
					'fetchpriority' => 'high',
				);
				if ( '' !== $s['media'] ) {
					$mediaSpecs[] = $spec;
				} elseif ( null === $bestPlain ) {
					// First non-media <source> in <picture> is highest format priority (e.g. avif -> webp).
					$bestPlain = $spec;
				}
			}

			if ( ! empty( $mediaSpecs ) ) {
				return array( 'multi' => array_slice( $mediaSpecs, 0, 2 ) );
			}
			if ( null !== $bestPlain ) {
				return $bestPlain;
			}
		}

		// 3. Responsive <img srcset="..." sizes="...">:
		$srcset = trim( (string) ( $parsed['attrs']['srcset']['value'] ?? '' ) );
		if ( '' !== $srcset ) {
			return array(
				'imagesrcset'   => $srcset,
				'imagesizes'    => '' !== $sizes ? $sizes : '100vw',
				'fetchpriority' => 'high',
			);
		}

		// 4. Plain single-src <img>:
		$src = trim( (string) ( $parsed['attrs']['src']['value'] ?? '' ) );
		return array(
			'href'          => $src,
			'fetchpriority' => 'high',
		);
	}

	private static function formatSrcset( array $widthMap ): string {
		ksort( $widthMap );
		$parts = array();
		foreach ( $widthMap as $w => $url ) {
			$parts[] = $url . ' ' . (int) $w . 'w';
		}
		return implode( ', ', $parts );
	}

	/**
	 * Pick the ideal WebP variant for <video poster> (prefers 768w, else smallest >=480w, else largest available).
	 *
	 * @param array<int,string> $webpMap
	 */
	private static function pickPosterWebp( array $webpMap ): ?string {
		if ( empty( $webpMap ) ) {
			return null;
		}
		if ( isset( $webpMap[768] ) ) {
			return $webpMap[768];
		}
		ksort( $webpMap );
		foreach ( $webpMap as $w => $url ) {
			if ( $w >= 480 ) {
				return $url;
			}
		}
		return (string) end( $webpMap );
	}

	/**
	 * Parse an HTML width/height attribute strictly as pixel integer:
	 *  - 0  => absent or empty
	 *  - >0 => pure numeric / px value
	 *  - -1 => explicit non-pixel CSS unit (e.g. "100%", "auto", "50vw", "1em")
	 */
	private static function parsePixelDim( array $parsed, string $attr ): int {
		if ( ! isset( $parsed['attrs'][ $attr ]['value'] ) ) {
			return 0;
		}
		$raw = trim( (string) $parsed['attrs'][ $attr ]['value'] );
		if ( '' === $raw ) {
			return 0;
		}
		if ( 1 === preg_match( '/^(\d+(?:\.\d+)?)\s*(?:px)?$/i', $raw, $m ) ) {
			return (int) round( (float) $m[1] );
		}
		return -1;
	}

	private static function isTrackingOrHidden( array $parsed, string $src ): bool {
		$pw = self::parsePixelDim( $parsed, 'width' );
		if ( $pw > 0 && $pw <= 2 ) {
			return true;
		}
		$ph = self::parsePixelDim( $parsed, 'height' );
		if ( $ph > 0 && $ph <= 2 ) {
			return true;
		}
		if ( isset( $parsed['attrs']['style']['value'] ) && preg_match( '/display\s*:\s*none/i', (string) $parsed['attrs']['style']['value'] ) ) {
			return true;
		}
		if ( isset( $parsed['attrs']['hidden'] ) ) {
			return true;
		}
		return false;
	}

	private static function isTrpFlag( array $parsed, string $src ): bool {
		$cls = (string) ( $parsed['attrs']['class']['value'] ?? '' );
		return false !== stripos( $cls, 'trp-flag' ) || false !== stripos( $src, '/flags/' );
	}

	private static function isSmallIcon( array $parsed, ?array $dims, string $src ): bool {
		$cls = (string) ( $parsed['attrs']['class']['value'] ?? '' );
		if ( preg_match( self::NON_LCP_PATTERN, $cls . ' ' . $src ) ) {
			return true;
		}
		$pw = self::parsePixelDim( $parsed, 'width' );
		$ph = self::parsePixelDim( $parsed, 'height' );
		$w  = $pw > 0 ? $pw : ( null !== $dims ? $dims['w'] : 0 );
		$h  = $ph > 0 ? $ph : ( null !== $dims ? $dims['h'] : 0 );
		return $w > 0 && $h > 0 && $w <= 64 && $h <= 64;
	}

	private static function isPopupOpenTag( string $tag, string $openTag ): bool {
		if ( 'dialog' === $tag ) {
			return true;
		}
		if ( false === stripos( $openTag, 'popup' ) && false === stripos( $openTag, 'dialog' ) && false === stripos( $openTag, 'aria-modal' ) ) {
			return false;
		}
		$elType = SafeScanner::getAttr( $openTag, 'data-elementor-type' );
		if ( null !== $elType && 0 === strcasecmp( trim( $elType ), 'popup' ) ) {
			return true;
		}
		$role = SafeScanner::getAttr( $openTag, 'role' );
		if ( null !== $role ) {
			$roleLow = strtolower( trim( $role ) );
			if ( 'dialog' === $roleLow || 'alertdialog' === $roleLow ) {
				return true;
			}
		}
		$modal = SafeScanner::getAttr( $openTag, 'aria-modal' );
		if ( null !== $modal && 0 === strcasecmp( trim( $modal ), 'true' ) ) {
			return true;
		}
		$cls = (string) SafeScanner::getAttr( $openTag, 'class' );
		return '' !== $cls && 1 === preg_match( '/(?:^|\s)(?:elementor-location-popup|elementor-popup-modal)(?:\s|$)/i', $cls );
	}

	private static function isHiddenAncestorOpenTag( string $openTag ): bool {
		if ( false === stripos( $openTag, 'aria-hidden' )
			&& false === stripos( $openTag, 'hidden' )
			&& ( false === stripos( $openTag, 'display' ) || false === stripos( $openTag, 'none' ) )
		) {
			return false;
		}
		$ariaHidden = SafeScanner::getAttr( $openTag, 'aria-hidden' );
		if ( null !== $ariaHidden && 0 === strcasecmp( trim( $ariaHidden ), 'true' ) ) {
			return true;
		}
		if ( SafeScanner::hasAttr( $openTag, 'hidden' ) ) {
			return true;
		}
		$style = (string) SafeScanner::getAttr( $openTag, 'style' );
		return '' !== $style && 1 === preg_match( '/display\s*:\s*none/i', $style );
	}

	private static function isRespHiddenOpenTag( string $openTag ): bool {
		if ( false === stripos( $openTag, 'elementor-hidden-' ) ) {
			return false;
		}
		$cls = (string) SafeScanner::getAttr( $openTag, 'class' );
		return '' !== $cls && 1 === preg_match( '/(?:^|\s)elementor-hidden-(?:widescreen|desktop|laptop|tablet_extra|tablet|mobile_extra|mobile)(?:\s|$)/i', $cls );
	}

	private static function isFragilePicContainerOpenTag( string $openTag ): bool {
		if ( false === stripos( $openTag, 'wp-block-' )
			&& false === stripos( $openTag, 'woocommerce-product-gallery' )
			&& false === stripos( $openTag, 'swiper-slide' )
			&& false === stripos( $openTag, 'slick-slide' )
			&& false === stripos( $openTag, 'owl-item' )
			&& false === stripos( $openTag, 'splide__slide' )
			&& false === stripos( $openTag, 'mega-menu' )
			&& false === stripos( $openTag, 'megamenu' )
			&& false === stripos( $openTag, 'dropdown-menu' )
			&& false === stripos( $openTag, 'sub-menu' )
		) {
			return false;
		}
		$cls = (string) SafeScanner::getAttr( $openTag, 'class' );
		return '' !== $cls && 1 === preg_match( '/(?:^|\s)(?:wp-block-cover|wp-block-media-text__media|woocommerce-product-gallery(?:__image)?|swiper-slide|slick-slide|owl-item|splide__slide|mega-?menu|dropdown-menu|sub-menu)(?:\s|$)/i', $cls );
	}

	private static function isImgAriaHidden( array $parsed ): bool {
		return isset( $parsed['attrs']['aria-hidden']['value'] )
			&& 0 === strcasecmp( trim( (string) $parsed['attrs']['aria-hidden']['value'] ), 'true' );
	}

	private static function hasSelfLcpExclusion( array $parsed ): bool {
		if ( self::isImgAriaHidden( $parsed ) ) {
			return true;
		}
		$cls = (string) ( $parsed['attrs']['class']['value'] ?? '' );
		return '' !== $cls && 1 === preg_match( '/(?:^|\s)elementor-hidden-(?:widescreen|desktop|laptop|tablet_extra|tablet|mobile_extra|mobile)(?:\s|$)/i', $cls );
	}

	private static function hasPictureOptOut( array $parsed ): bool {
		if ( isset( $parsed['attrs']['data-ec-no-picture'] )
			|| isset( $parsed['attrs']['data-ec-keep'] )
			|| isset( $parsed['attrs']['data-feathercache-keep'] )
			|| isset( $parsed['attrs']['data-no-optimize'] )
			|| isset( $parsed['attrs']['data-large_image'] )
			|| isset( $parsed['attrs']['data-zoom-image'] )
			|| isset( $parsed['attrs']['data-hover-src'] )
			|| isset( $parsed['attrs']['data-swap-src'] )
		) {
			return true;
		}
		$id = (string) ( $parsed['attrs']['id']['value'] ?? '' );
		if ( '' !== $id && 1 === preg_match( '/(?:preview|swap|zoom|lightbox|variation|swatch)/i', $id ) ) {
			return true;
		}
		$cls = (string) ( $parsed['attrs']['class']['value'] ?? '' );
		if ( '' !== $cls && ( false !== stripos( $cls, 'wp-block-cover__image-background' )
			|| 1 === preg_match( '/(?:^|\s)(?:site-logo|custom-logo|header-logo|navbar-brand|brand-logo|trp-flag-image|preview-img|js-preview|swatch-img|variation-img)(?:\s|$)/i', $cls ) ) ) {
			return true;
		}
		return false;
	}
}
