<?php
/**
 * Single-pass page structural context shared across all v2.0 frontend
 * optimization modules.
 *
 * Extracts language/script family, RTL flag, above-the-fold and full-page
 * DOM selector fingerprints (tags, IDs, classes), existing preloads, and
 * cross-module coordination state (LCP section index, hero font families,
 * Critical CSS extras).
 *
 * @package FeatherCache
 */

namespace FeatherCache\Html;

defined( 'ABSPATH' ) || exit;

final class HtmlContext {

	/** @var string Normalized <html lang="..."> value (e.g. 'en', 'ar', 'zh-cn'). */
	public $lang = 'en';

	/** @var string Active script family: latin|cyrillic|arabic|hebrew|cjk|greek|other */
	public $scriptFamily = 'latin';

	/** @var bool Whether the document is RTL (<html dir="rtl">, body.rtl, or RTL lang). */
	public $isRtl = false;

	/** @var bool */
	public $hasHead = false;

	/** @var bool */
	public $hasBody = false;

	/** @var bool Whether page already declares <script type="speculationrules">. */
	public $hasSpeculationRules = false;

	/** @var bool Whether page already has a first-paint anti-transition boot guard. */
	public $hasNoTransBoot = false;

	/** @var string Current request URL (for async image queue & cache metadata). */
	public $requestUrl = '';

	/** @var string Normalized request path (for Mode B Critical CSS lookup). */
	public $requestPath = '/';

	/** @var bool Whether this render is for a separate mobile cache view. */
	public $isMobile = false;

	/** @var array<string,bool> Normalized URLs already preloaded in <head>. */
	public $existingPreloads = array();

	/** @var int Number of surviving font preload links in <head>. */
	public $existingFontPreloadCount = 0;

	/**
	 * Above-the-fold DOM fingerprint: header, nav, and first 1-2 hero sections.
	 *
	 * @var array{tags:array<string,bool>,ids:array<string,bool>,classes:array<string,bool>}
	 */
	public $atfTokens = array(
		'tags'    => array(),
		'ids'     => array(),
		'classes' => array(),
	);

	/**
	 * Full-page DOM fingerprint (for safe core RUCSS pruning).
	 *
	 * @var array{tags:array<string,bool>,ids:array<string,bool>,classes:array<string,bool>}
	 */
	public $allTokens = array(
		'tags'    => array(),
		'ids'     => array(),
		'classes' => array(),
	);

	/** @var int|null Top-level <section> index holding the winning LCP element (never CV-hidden). */
	public $lcpSectionIndex = null;

	/** @var array<string,bool> Font families eligible for font-display:optional (lowercased). */
	public $heroOptionalFamilies = array();

	/** @var array<string,string> Map of lowercased font family => generated fallback family name. */
	public $fontFallbackMap = array();

	/** @var array<string,string> Named extra CSS snippets merged into #ec-critical. */
	public $criticalCssExtras = array();

	/** @var bool Whether the page uses Google Fonts stylesheets. */
	public $usesGoogleFonts = false;

	/**
	 * Build structural context from raw HTML in a single linear pass.
	 */
	public static function analyze( string $html, string $requestUrl = '', string $requestPath = '/', bool $isMobile = false ): self {
		$ctx              = new self();
		$ctx->requestUrl  = $requestUrl;
		$ctx->requestPath = '' !== $requestPath ? $requestPath : '/';
		$ctx->isMobile    = $isMobile;

		// 1. Inspect <html> attributes (lang, dir).
		if ( preg_match( '#<html\b[^>]*>#i', $html, $hm ) ) {
			$lang = SafeScanner::getAttr( $hm[0], 'lang' );
			if ( null !== $lang && '' !== trim( $lang ) ) {
				$ctx->lang = strtolower( trim( $lang ) );
			}
			$dir = SafeScanner::getAttr( $hm[0], 'dir' );
			if ( null !== $dir && 0 === strcasecmp( trim( $dir ), 'rtl' ) ) {
				$ctx->isRtl = true;
			}
		}

		$ctx->scriptFamily = self::classifyScript( $ctx->lang );
		if ( 'arabic' === $ctx->scriptFamily || 'hebrew' === $ctx->scriptFamily ) {
			$ctx->isRtl = true;
		}

		// 2. Locate <head> and <body> spans cleanly.
		$headSpan = SafeScanner::findElementSpan( $html, 'head' );
		$bodySpan = SafeScanner::findElementSpan( $html, 'body' );

		$ctx->hasHead = null !== $headSpan;
		$ctx->hasBody = null !== $bodySpan;

		if ( null !== $headSpan ) {
			$headHtml = substr( $html, $headSpan[1], $headSpan[2] - $headSpan[1] );
			$ctx->scanHead( $headHtml );
		}

		// Check markers anywhere in document.
		$ctx->hasSpeculationRules = ( false !== stripos( $html, 'speculationrules' ) );
		$ctx->hasNoTransBoot      = ( false !== stripos( $html, 'evg-no-trans-boot' ) || false !== stripos( $html, 'ec-no-trans-boot' ) );
		$ctx->usesGoogleFonts     = ( false !== stripos( $html, 'fonts.googleapis.com' ) || false !== stripos( $html, 'fonts.gstatic.com' ) );

		if ( null !== $bodySpan ) {
			$bodyOpen = substr( $html, $bodySpan[0], $bodySpan[1] - $bodySpan[0] );
			$bodyCls  = (string) SafeScanner::getAttr( $bodyOpen, 'class' );
			if ( '' !== $bodyCls && preg_match( '/(^|\s)rtl(\s|$)/i', $bodyCls ) ) {
				$ctx->isRtl = true;
			}
			// Include <html> and <body> classes/IDs in both ATF and allTokens.
			$ctx->recordTagTokens( 'html', '', '', true );
			$ctx->recordTagTokens( 'body', (string) SafeScanner::getAttr( $bodyOpen, 'id' ), $bodyCls, true );

			$bodyInner = substr( $html, $bodySpan[1], $bodySpan[2] - $bodySpan[1] );
			$ctx->scanBodyTokens( $bodyInner );
		}

		return $ctx;
	}

	/**
	 * Append a named CSS snippet to be emitted inside #ec-critical.
	 */
	public function addCriticalCssExtra( string $key, string $css ): void {
		$css = trim( $css );
		if ( '' !== $css ) {
			$this->criticalCssExtras[ $key ] = $css;
		}
	}

	/**
	 * Map BCP-47 language tag to primary writing script family.
	 */
	public static function classifyScript( string $lang ): string {
		$primary = strtolower( strtok( $lang, '-_' ) ?: $lang );
		$arabic  = array( 'ar', 'fa', 'ur', 'ps', 'ku', 'sd' );
		$cyr     = array( 'ru', 'uk', 'bg', 'sr', 'mk', 'be', 'kk', 'ky', 'mn', 'tg' );
		$cjk     = array( 'zh', 'ja', 'ko' );

		if ( in_array( $primary, $arabic, true ) ) {
			return 'arabic';
		}
		if ( 'he' === $primary || 'iw' === $primary || 'yi' === $primary ) {
			return 'hebrew';
		}
		if ( in_array( $primary, $cyr, true ) ) {
			return 'cyrillic';
		}
		if ( in_array( $primary, $cjk, true ) ) {
			return 'cjk';
		}
		if ( 'el' === $primary ) {
			return 'greek';
		}
		if ( 'vi' === $primary ) {
			return 'vietnamese';
		}
		return 'latin';
	}

	/**
	 * Scan <head> for existing preloads so downstream injections stay idempotent.
	 */
	private function scanHead( string $headHtml ): void {
		list( $work ) = SafeScanner::shieldRawBlocks( $headHtml, array( 'script', 'style', 'noscript', 'template' ), true );
		$len = strlen( $work );
		$pos = 0;

		while ( $pos < $len ) {
			$lt = strpos( $work, '<', $pos );
			if ( false === $lt ) {
				break;
			}
			if ( $lt + 5 >= $len || 0 !== substr_compare( $work, '<link', $lt, 5, true ) ) {
				$pos = $lt + 1;
				continue;
			}
			$after = $work[ $lt + 5 ];
			if ( '>' !== $after && '/' !== $after && ! ctype_space( $after ) ) {
				$pos = $lt + 5;
				continue;
			}
			$gt = SafeScanner::findTagEnd( $work, $lt + 5, $len );
			if ( false === $gt ) {
				break;
			}
			$tag = substr( $work, $lt, $gt - $lt + 1 );
			$rel = strtolower( trim( (string) SafeScanner::getAttr( $tag, 'rel' ) ) );
			if ( 'preload' === $rel ) {
				$href = SafeScanner::getAttr( $tag, 'href' );
				$iset = SafeScanner::getAttr( $tag, 'imagesrcset' );
				$as   = strtolower( trim( (string) SafeScanner::getAttr( $tag, 'as' ) ) );
				if ( null !== $href && '' !== $href ) {
					$this->existingPreloads[ self::normalizeUrlKey( $href ) ] = true;
				}
				if ( null !== $iset && '' !== $iset ) {
					$this->existingPreloads[ 'srcset:' . md5( $iset ) ] = true;
					foreach ( explode( ',', $iset ) as $cand ) {
						$parts = preg_split( '/\s+/', trim( $cand ) );
						if ( ! empty( $parts[0] ) ) {
							$this->existingPreloads[ 'imgcand:' . self::normalizeUrlKey( $parts[0] ) ] = true;
						}
					}
				}
				if ( 'font' === $as ) {
					$this->existingFontPreloadCount++;
				}
			}
			$pos = $gt + 1;
		}
	}

	/**
	 * Walk <body> once (shielding raw-text blocks) to record above-the-fold and
	 * full-page tags, IDs, and classes for lightweight Critical CSS & RUCSS.
	 */
	private function scanBodyTokens( string $bodyInner ): void {
		list( $work ) = SafeScanner::shieldRawBlocks( $bodyInner, SafeScanner::DEFAULT_SHIELD_TAGS, true );

		$len            = strlen( $work );
		$pos            = 0;
		$lastOffset     = 0;
		$nonHeaderBytes = 0;
		$seenMain       = false;
		$sectionDepth   = 0;
		$topSections    = 0;
		$inHeaderNav    = 0;
		$inFooter       = 0;
		$inPopup        = 0;
		$tagStack       = array();
		$tagIndices     = array();
		// Fallback byte window of non-header/non-popup content when a page lacks <section> landmarks.
		$atfByteLimit = 24576;

		while ( $pos < $len ) {
			$lt = strpos( $work, '<', $pos );
			if ( false === $lt ) {
				break;
			}
			if ( $lt + 2 >= $len ) {
				break;
			}
			$next = $work[ $lt + 1 ];

			// Closing tag.
			if ( '/' === $next ) {
				$gt = strpos( $work, '>', $lt + 2 );
				if ( false === $gt ) {
					break;
				}
				if ( 0 === $inHeaderNav && 0 === $inFooter && 0 === $inPopup ) {
					$nonHeaderBytes += ( $gt + 1 - $lastOffset );
				}
				$lastOffset = $gt + 1;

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
						if ( ( $flags & 1 ) && $sectionDepth > 0 ) {
							$sectionDepth--;
						}
						if ( ( $flags & 2 ) && $inHeaderNav > 0 ) {
							$inHeaderNav--;
						}
						if ( ( $flags & 4 ) && $inFooter > 0 ) {
							$inFooter--;
						}
						if ( ( $flags & 8 ) && $inPopup > 0 ) {
							$inPopup--;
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

			if ( 0 === $inHeaderNav && 0 === $inFooter && 0 === $inPopup ) {
				$nonHeaderBytes += ( $lt - $lastOffset );
			}

			$tag           = strtolower( substr( $work, $lt + 1, $nameEnd - $lt - 1 ) );
			$openTag       = substr( $work, $lt, $gt - $lt + 1 );
			$isSelfClosing = isset( SafeScanner::VOID_TAGS[ $tag ] ) || SafeScanner::isSelfClosingTag( $work, $lt, $gt );

			$isHeader = ( 'header' === $tag || 'nav' === $tag );
			$isFooter = ( 'footer' === $tag );
			$isPopup  = self::isPopupContainerOpenTag( $tag, $openTag );

			// Reset byte counter once at the first main landmark outside header/footer/popup
			// so a large <div>-based Elementor/Block header does not consume the Hero ATF window.
			if ( ! $seenMain && 0 === $inHeaderNav && 0 === $inFooter && 0 === $inPopup && ! $isHeader && ! $isFooter && ! $isPopup ) {
				if ( self::isMainLandmarkOpenTag( $tag, $openTag ) ) {
					$seenMain       = true;
					$nonHeaderBytes = 0;
				}
			}

			if ( ! $isSelfClosing ) {
				$isSection = ( 'section' === $tag );
				if ( $isSection ) {
					if ( 0 === $sectionDepth && 0 === $inHeaderNav && 0 === $inFooter && 0 === $inPopup && ! $isPopup ) {
						$topSections++;
					}
					$sectionDepth++;
				} elseif ( $isHeader ) {
					$inHeaderNav++;
				} elseif ( $isFooter ) {
					$inFooter++;
				}
				if ( $isPopup ) {
					$inPopup++;
				}
				$flags = ( $isSection ? 1 : 0 )
					| ( $isHeader ? 2 : 0 )
					| ( $isFooter ? 4 : 0 )
					| ( $isPopup ? 8 : 0 );
				$tagIndices[ $tag ][] = count( $tagStack );
				$tagStack[]           = array( $tag, $flags );
			}

			// Above-the-fold heuristics:
			// - Everything inside <header>/<nav> (unless inside a popup/footer)
			// - Top-level hero sections #1 and #2 (outside <header>/<nav>/<footer>/popup)
			// - Or first ~24KB of post-header main content when page lacks <section> tags
			$isAtf = ( 0 === $inFooter && 0 === $inPopup && ! $isPopup ) && (
				$inHeaderNav > 0
				|| ( $topSections >= 1 && $topSections <= 2 )
				|| ( 0 === $topSections && $nonHeaderBytes < $atfByteLimit )
			);

			if ( 0 === $inHeaderNav && 0 === $inFooter && 0 === $inPopup ) {
				$nonHeaderBytes += ( $gt + 1 - $lt );
			}
			$lastOffset = $gt + 1;

			$id  = (string) SafeScanner::getAttr( $openTag, 'id' );
			$cls = (string) SafeScanner::getAttr( $openTag, 'class' );

			$this->recordTagTokens( $tag, $id, $cls, $isAtf );
			$pos = $gt + 1;
		}
	}

	private static function isPopupContainerOpenTag( string $tag, string $openTag ): bool {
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
		if ( '' !== $cls && 1 === preg_match( '/(?:^|\s)(?:elementor-location-popup|elementor-popup-modal)(?:\s|$)/i', $cls ) ) {
			return true;
		}
		return false;
	}

	private static function isMainLandmarkOpenTag( string $tag, string $openTag ): bool {
		if ( 'main' === $tag ) {
			return true;
		}
		if ( false !== stripos( $openTag, 'role' ) ) {
			$role = SafeScanner::getAttr( $openTag, 'role' );
			if ( null !== $role && 0 === strcasecmp( trim( $role ), 'main' ) ) {
				return true;
			}
		}
		if ( false !== stripos( $openTag, 'data-elementor-type' ) ) {
			$elType = SafeScanner::getAttr( $openTag, 'data-elementor-type' );
			if ( null !== $elType ) {
				$elLow = strtolower( trim( $elType ) );
				if ( 'wp-page' === $elLow
					|| 'wp-post' === $elLow
					|| 'single-post' === $elLow
					|| 'single-page' === $elLow
					|| 'archive' === $elLow
					|| 'product' === $elLow
					|| 'product-archive' === $elLow
				) {
					return true;
				}
			}
		}
		return false;
	}

	private function recordTagTokens( string $tag, string $id, string $classAttr, bool $isAtf ): void {
		$this->allTokens['tags'][ $tag ] = true;
		if ( $isAtf ) {
			$this->atfTokens['tags'][ $tag ] = true;
		}

		if ( '' !== $id ) {
			$idLow = strtolower( trim( $id ) );
			if ( '' !== $idLow ) {
				$this->allTokens['ids'][ $idLow ] = true;
				if ( $isAtf ) {
					$this->atfTokens['ids'][ $idLow ] = true;
				}
			}
		}

		if ( '' !== $classAttr ) {
			$parts = preg_split( '/\s+/', trim( $classAttr ) );
			if ( is_array( $parts ) ) {
				foreach ( $parts as $c ) {
					if ( '' === $c ) {
						continue;
					}
					$cLow = strtolower( $c );
					$this->allTokens['classes'][ $cLow ] = true;
					if ( $isAtf ) {
						$this->atfTokens['classes'][ $cLow ] = true;
					}
				}
			}
		}
	}

	public static function normalizeUrlKey( string $url ): string {
		$url = trim( html_entity_decode( $url, ENT_QUOTES, 'UTF-8' ) );
		// Strip scheme+host for same-site comparison when path-only vs absolute mix.
		$parts = parse_url( $url );
		if ( is_array( $parts ) && ! empty( $parts['path'] ) ) {
			$q = isset( $parts['query'] ) ? '?' . $parts['query'] : '';
			return strtolower( $parts['path'] . $q );
		}
		return strtolower( $url );
	}
}
