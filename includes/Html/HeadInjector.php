<?php
/**
 * Priority-ordered <head> injector respecting the 14KB first-packet golden
 * window and the HTML specification (<meta charset> + <meta viewport> always
 * stay first).
 *
 * Slot 1 (top of <head>, right after charset/viewport):
 *   1. preconnect hints (with crossorigin where needed)
 *   2. LCP image preload (fetchpriority="high", imagesrcset/imagesizes aware)
 *   3. Core WOFF2 font preloads (hard cap: max 2 across entire <head>)
 *
 * Slot 2 (immediately after Slot 1):
 *   1. Unified Critical CSS (<style id="ec-critical">)
 *   2. Optional first-paint anti-transition boot guard
 *
 * Slot 3 (just before </head>):
 *   Additional deferred/low-priority head snippets.
 *
 * Also builds RFC 8288 HTTP Link headers for 103 Early Hints pass-through.
 *
 * @package FeatherCache
 */

namespace FeatherCache\Html;

defined( 'ABSPATH' ) || exit;

final class HeadInjector {

	/** Hard cap on total font preloads in <head> (prevents Slow 4G saturation). */
	const MAX_FONT_PRELOADS = 2;

	/** @var array<string,string> Deduped preconnect tags (Slot 1a). */
	private $preconnects = array();

	/** @var array<string,string> Deduped image preload tags (Slot 1b). */
	private $imagePreloads = array();

	/** @var array<string,string> Deduped font preload tags (Slot 1c). */
	private $fontPreloads = array();

	/** @var array<int,string> RFC 8288 Link header values for Early Hints. */
	private $httpLinks = array();

	/** @var string Unified Critical CSS payload (Slot 2a). */
	private $criticalCss = '';

	/** @var string Optional tiny boot snippet (Slot 2b, e.g. no-trans-boot). */
	private $bootSnippet = '';

	/** @var array<int,string> End-of-head snippets (Slot 3). */
	private $tailSnippets = array();

	/** @var HtmlContext */
	private $ctx;

	public function __construct( HtmlContext $ctx ) {
		$this->ctx = $ctx;
	}

	/**
	 * Queue a <link rel="preconnect"> in Slot 1a (idempotent).
	 */
	public function addPreconnect( string $origin, bool $crossorigin = false ): void {
		$origin = rtrim( trim( $origin ), '/' );
		if ( '' === $origin ) {
			return;
		}
		$key = strtolower( $origin ) . ( $crossorigin ? '|cors' : '' );
		if ( isset( $this->preconnects[ $key ] ) ) {
			return;
		}
		$attr = $crossorigin ? ' crossorigin="anonymous"' : '';
		$this->preconnects[ $key ] = '<link rel="preconnect" href="' . htmlspecialchars( $origin, ENT_QUOTES, 'UTF-8', false ) . '"' . $attr . '>';
	}

	/**
	 * Queue an LCP image preload in Slot 1b (supports single href OR responsive
	 * imagesrcset/imagesizes + type + media, deduplicated against existing head).
	 *
	 * @param array{href?:string,imagesrcset?:string,imagesizes?:string,type?:string,media?:string,fetchpriority?:string} $spec
	 */
	public function addImagePreload( array $spec ): void {
		$href   = isset( $spec['href'] ) ? trim( (string) $spec['href'] ) : '';
		$srcset = isset( $spec['imagesrcset'] ) ? trim( (string) $spec['imagesrcset'] ) : '';
		$sizes  = isset( $spec['imagesizes'] ) ? trim( (string) $spec['imagesizes'] ) : '';
		$type   = isset( $spec['type'] ) ? trim( (string) $spec['type'] ) : '';
		$media  = isset( $spec['media'] ) ? trim( (string) $spec['media'] ) : '';
		$prio   = isset( $spec['fetchpriority'] ) ? trim( (string) $spec['fetchpriority'] ) : 'high';

		if ( '' === $href && '' === $srcset ) {
			return;
		}

		// Idempotency against pre-existing page preloads.
		$dedupeKey = '' !== $srcset
			? ( 'srcset:' . md5( $srcset . '|' . $media ) )
			: HtmlContext::normalizeUrlKey( $href );

		if ( isset( $this->imagePreloads[ $dedupeKey ] ) || isset( $this->ctx->existingPreloads[ $dedupeKey ] ) ) {
			return;
		}
		if ( '' !== $href && isset( $this->ctx->existingPreloads[ HtmlContext::normalizeUrlKey( $href ) ] ) ) {
			return;
		}
		if ( '' !== $srcset ) {
			foreach ( explode( ',', $srcset ) as $cand ) {
				$parts = preg_split( '/\s+/', trim( $cand ) );
				if ( ! empty( $parts[0] ) ) {
					$ckey = HtmlContext::normalizeUrlKey( $parts[0] );
					if ( isset( $this->ctx->existingPreloads[ 'imgcand:' . $ckey ] ) || isset( $this->ctx->existingPreloads[ $ckey ] ) ) {
						return;
					}
				}
			}
		}

		$tag = '<link rel="preload" as="image"';
		if ( '' !== $srcset ) {
			$tag .= ' imagesrcset="' . htmlspecialchars( $srcset, ENT_QUOTES, 'UTF-8', false ) . '"';
			if ( '' !== $sizes ) {
				$tag .= ' imagesizes="' . htmlspecialchars( $sizes, ENT_QUOTES, 'UTF-8', false ) . '"';
			}
		} else {
			$tag .= ' href="' . htmlspecialchars( $href, ENT_QUOTES, 'UTF-8', false ) . '"';
		}
		if ( '' !== $type ) {
			$tag .= ' type="' . htmlspecialchars( $type, ENT_QUOTES, 'UTF-8', false ) . '"';
		}
		if ( '' !== $media ) {
			$tag .= ' media="' . htmlspecialchars( $media, ENT_QUOTES, 'UTF-8', false ) . '"';
		}
		if ( '' !== $prio ) {
			$tag .= ' fetchpriority="' . htmlspecialchars( $prio, ENT_QUOTES, 'UTF-8', false ) . '"';
		}
		$tag .= '>';

		$this->imagePreloads[ $dedupeKey ] = $tag;

		// Only emit HTTP Link header for simple non-media single-href preloads (safe for 103 Early Hints).
		if ( '' !== $href && '' === $srcset && '' === $media && count( $this->httpLinks ) < 3 ) {
			$safeHref = str_replace( array( "\r", "\n", '<', '>' ), '', $href );
			$linkVal  = '<' . $safeHref . '>; rel=preload; as=image';
			if ( '' !== $prio ) {
				$linkVal .= '; fetchpriority=' . $prio;
			}
			$this->httpLinks[] = $linkVal;
		}
	}

	/**
	 * Queue a WOFF2 font preload in Slot 1c, honoring the global max-2 cap
	 * (including surviving pre-existing font preloads).
	 */
	public function addFontPreload( string $href, string $type = 'font/woff2' ): bool {
		$href = trim( $href );
		if ( '' === $href ) {
			return false;
		}
		$totalNow = $this->ctx->existingFontPreloadCount + count( $this->fontPreloads );
		if ( $totalNow >= self::MAX_FONT_PRELOADS ) {
			return false;
		}
		$key = HtmlContext::normalizeUrlKey( $href );
		if ( isset( $this->fontPreloads[ $key ] ) || isset( $this->ctx->existingPreloads[ $key ] ) ) {
			return false;
		}

		$this->fontPreloads[ $key ] = '<link rel="preload" as="font" type="'
			. htmlspecialchars( $type, ENT_QUOTES, 'UTF-8', false )
			. '" href="' . htmlspecialchars( $href, ENT_QUOTES, 'UTF-8', false )
			. '" crossorigin>';

		if ( count( $this->httpLinks ) < 3 ) {
			$safeHref = str_replace( array( "\r", "\n", '<', '>' ), '', $href );
			$this->httpLinks[] = '<' . $safeHref . '>; rel=preload; as=font; type=' . $type . '; crossorigin';
		}

		return true;
	}

	/**
	 * Append Critical CSS into Slot 2a (unified into a single #ec-critical tag).
	 */
	public function appendCriticalCss( string $css ): void {
		$css = trim( $css );
		if ( '' === $css ) {
			return;
		}
		$this->criticalCss .= ( '' !== $this->criticalCss ? "\n" : '' ) . $css;
	}

	/**
	 * Set tiny first-paint boot script/style snippet in Slot 2b.
	 */
	public function setBootSnippet( string $snippet ): void {
		$this->bootSnippet = $snippet;
	}

	/**
	 * Queue a snippet right before </head> (Slot 3).
	 */
	public function addTailSnippet( string $snippet ): void {
		if ( '' !== trim( $snippet ) ) {
			$this->tailSnippets[] = $snippet;
		}
	}

	/**
	 * Return RFC 8288 Link header values collected during pipeline run.
	 *
	 * @return array<int,string>
	 */
	public function httpLinkHeaders(): array {
		return $this->httpLinks;
	}

	/**
	 * Commit all queued Slot 1, Slot 2, and Slot 3 payloads into the document.
	 */
	public function commit( string $html ): string {
		$headSpan = SafeScanner::findElementSpan( $html, 'head' );
		if ( null === $headSpan ) {
			return $html;
		}

		// Merge any module-contributed critical CSS extras (Sections, FontMetrics, Embeds).
		foreach ( $this->ctx->criticalCssExtras as $extraCss ) {
			$this->appendCriticalCss( $extraCss );
		}

		// Build Slot 1 (top of <head>, right after <meta charset> & <meta viewport>).
		$slot1 = implode( '', $this->preconnects )
			. implode( '', $this->imagePreloads )
			. implode( '', $this->fontPreloads );

		// Build Slot 2 (Critical CSS + boot guard).
		$slot2 = '';
		if ( '' !== $this->criticalCss && false === stripos( $html, 'id="ec-critical"' ) ) {
			$safeCss = str_ireplace( '</style', '<\\/style', $this->criticalCss );
			$slot2  .= '<style id="ec-critical">' . $safeCss . '</style>';
		}
		if ( '' !== $this->bootSnippet ) {
			$slot2 .= $this->bootSnippet;
		}

		$topPayload  = $slot1 . $slot2;
		$tailPayload = implode( '', $this->tailSnippets );

		if ( '' === $topPayload && '' === $tailPayload ) {
			return $html;
		}

		// Insert Slot 3 first (higher offset, won't shift Slot 1/2 offset!).
		if ( '' !== $tailPayload ) {
			$html = substr_replace( $html, $tailPayload, $headSpan[2], 0 );
		}

		if ( '' !== $topPayload ) {
			$insertPos = self::findTopAnchor( $html, $headSpan[1], $headSpan[2] );
			$html      = substr_replace( $html, $topPayload, $insertPos, 0 );
		}

		return $html;
	}

	/**
	 * Locate the exact byte offset inside <head> strictly AFTER <meta charset>,
	 * <meta http-equiv="Content-Type">, and <meta name="viewport">.
	 */
	private static function findTopAnchor( string $html, int $headContentStart, int $headClosePos ): int {
		$anchor = $headContentStart;
		$pos    = $headContentStart;

		while ( $pos < $headClosePos ) {
			$lt = strpos( $html, '<', $pos );
			if ( false === $lt || $lt >= $headClosePos ) {
				break;
			}
			// Skip comments.
			if ( 0 === substr_compare( $html, '<!--', $lt, 4 ) ) {
				$cEnd = strpos( $html, '-->', $lt + 4 );
				$pos  = ( false === $cEnd || $cEnd >= $headClosePos ) ? $headClosePos : ( $cEnd + 3 );
				continue;
			}
			// Stop scanning past <meta> / <title> / <base> if we hit <link>/<style>/<script> AFTER finding viewport.
			$nameStart = $lt + 1;
			if ( $nameStart >= $headClosePos || ! ctype_alpha( $html[ $nameStart ] ) ) {
				$pos = $lt + 1;
				continue;
			}
			$nameEnd = $nameStart + 1;
			while ( $nameEnd < $headClosePos && ( ctype_alnum( $html[ $nameEnd ] ) || '-' === $html[ $nameEnd ] ) ) {
				$nameEnd++;
			}
			$gt = SafeScanner::findTagEnd( $html, $nameEnd, $headClosePos );
			if ( false === $gt ) {
				break;
			}

			$tag = strtolower( substr( $html, $nameStart, $nameEnd - $nameStart ) );
			if ( 'base' === $tag ) {
				$anchor = $gt + 1;
			} elseif ( 'meta' === $tag ) {
				$openTag   = substr( $html, $lt, $gt - $lt + 1 );
				$hasChar   = SafeScanner::hasAttr( $openTag, 'charset' );
				$httpEquiv = strtolower( trim( (string) SafeScanner::getAttr( $openTag, 'http-equiv' ) ) );
				$name      = strtolower( trim( (string) SafeScanner::getAttr( $openTag, 'name' ) ) );

				if ( $hasChar || 'content-type' === $httpEquiv || 'x-ua-compatible' === $httpEquiv || 'viewport' === $name ) {
					$anchor = $gt + 1;
				}
			} elseif ( 'link' === $tag || 'style' === $tag || 'script' === $tag ) {
				break;
			}

			$pos = $gt + 1;
		}

		return $anchor;
	}
}
