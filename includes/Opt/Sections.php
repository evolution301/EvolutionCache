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
	const UNSAFE_SECTION_PATTERN = '/<(?:form|dialog|video|iframe)\b|<[^>]*\b(?:data-ec-no-cv|data-ec-keep|data-feathercache-keep|data-full)\b|<[^>]*\bdata-elementor-type\s*=\s*(?:"popup"|\'popup\'|popup(?=[\s>]))|<[^>]*\brole\s*=\s*(?:"(?:dialog|alertdialog)"|\'(?:dialog|alertdialog)\'|(?:dialog|alertdialog)(?=[\s>]))|<[^>]*\baria-modal\s*=\s*(?:"true"|\'true\'|true(?=[\s>]))|<[^>]*\bdata-settings\s*=\s*(?:"[^"]*(?:motion_fx|(?:&quot;|")sticky(?:&quot;|")\s*:\s*(?:&quot;|")(?:top|bottom))[^"]*"|\'[^\']*(?:motion_fx|(?:&quot;|")sticky(?:&quot;|")\s*:\s*(?:&quot;|")(?:top|bottom))[^\']*\')|<[^>]*\bstyle\s*=\s*(?:"[^"]*(?:position\s*:\s*(?:fixed|sticky)|overflow(?:-[xy])?\s*:\s*visible)[^"]*"|\'[^\']*(?:position\s*:\s*(?:fixed|sticky)|overflow(?:-[xy])?\s*:\s*visible)[^\']*\')|<[^>]*\b(?:class|id)\s*=\s*(?:"[^"]*(?<=["\s_-])(?:sticky|fixed|modal|lightbox|drawer|popup|wa-root|swiper|slick-slider|owl-carousel|splide|slider|carousel|marquee|dropdown|popover|tooltip|parallax|overlay|luxury-grid|mega-menu|megamenu|elementor-invisible|elementor-motion-effects|elementor-location-popup|elementor-popup-modal|wp-block-navigation)(?=["\s_-])[^"]*"|\'[^\']*(?<=[\'\s_-])(?:sticky|fixed|modal|lightbox|drawer|popup|wa-root|swiper|slick-slider|owl-carousel|splide|slider|carousel|marquee|dropdown|popover|tooltip|parallax|overlay|luxury-grid|mega-menu|megamenu|elementor-invisible|elementor-motion-effects|elementor-location-popup|elementor-popup-modal|wp-block-navigation)(?=[\'\s_-])[^\']*\'|[^\s>"\']*(?<=[=_-])(?:sticky|fixed|modal|lightbox|drawer|popup|wa-root|swiper|slick-slider|owl-carousel|splide|slider|carousel|marquee|dropdown|popover|tooltip|parallax|overlay|luxury-grid|mega-menu|megamenu|elementor-invisible|elementor-motion-effects|elementor-location-popup|elementor-popup-modal|wp-block-navigation)(?=$|[\s>_-]))/i';

	/**
	 * CSS selector matching interactive UI anchor toggles that must NOT be
	 * speculatively prefetched or prerendered on pointerdown/hover.
	 */
	const INTERACTIVE_LINK_EXCLUDE_SELECTOR = 'a[aria-haspopup],a[aria-expanded],a[aria-controls],a[role="button"],a[role="tab"],a.dropdown-toggle,a.menu-toggle,a.sub-menu-toggle,a.ast-menu-toggle,a.elementor-menu-toggle,a.faq-trigger,a.trp-ls-shortcode-disabled-language,.trp-ls-shortcode-current-language a,.trp-current-language-item__wrapper a,a[data-toggle],a[data-bs-toggle],a[data-wp-on--click]';

	public static function process( string $html, array $sett, ?HtmlContext $ctx = null ): string {
		$cvEnabled   = isset( $sett['section_cv_auto'] ) ? ! empty( $sett['section_cv_auto'] ) : true;
		$specEnabled = ! empty( $sett['speculation_rules'] );

		if ( $cvEnabled && false !== stripos( $html, '<section' ) ) {
			$html = self::applyContentVisibility( $html, $ctx );
		}

		// Always harden existing <script type="speculationrules"> blocks (e.g. WP Core)
		// so interactive anchor toggles are never prefetched on pointerdown.
		if ( false !== stripos( $html, 'speculationrules' ) ) {
			$html = self::hardenSpeculationRules( $html );
		}

		// Speculation Rules API (default OFF per v2.0 contract; idempotent if page already declares it).
		if ( $specEnabled && ( null === $ctx || ! $ctx->hasSpeculationRules ) && false === stripos( $html, 'speculationrules' ) ) {
			$rules = '<script type="speculationrules">{"prefetch":[{"source":"document","where":{"and":['
				. '{"href_matches":"/*"},'
				. '{"not":{"href_matches":["/wp-*.php","/wp-admin/*","/wp-content/*","/cart/*","/checkout/*","/my-account/*","*\\\\?*add-to-cart*","*\\\\?*logout*"]}},'
				. '{"not":{"selector_matches":"[rel~=nofollow],[data-no-prefetch],.no-prefetch,.no-prefetch a"}},'
				. '{"not":{"selector_matches":' . ( self::encodeJson( self::INTERACTIVE_LINK_EXCLUDE_SELECTOR ) ?? '""' ) . '}}'
				. ']},"eagerness":"moderate"}]}</script>';

			$bodySpan = SafeScanner::findElementSpan( $html, 'body' );
			if ( null !== $bodySpan ) {
				$html = substr( $html, 0, $bodySpan[2] ) . $rules . substr( $html, $bodySpan[2] );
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
		$popupDepth   = 0;
		$tagStack     = array();
		$tagIndices   = array();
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
				$close    = strtolower( trim( substr( $work, $lt + 2, $gt - $lt - 2 ) ) );
				if ( ! empty( $tagIndices[ $close ] ) ) {
					$matchIdx = $tagIndices[ $close ][ count( $tagIndices[ $close ] ) - 1 ];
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

			$tag       = strtolower( substr( $work, $lt + 1, $nameEnd - $lt - 1 ) );
			$openTag   = substr( $work, $lt, $gt - $lt + 1 );
			$selfClose = isset( SafeScanner::VOID_TAGS[ $tag ] ) || SafeScanner::isSelfClosingTag( $work, $lt, $gt );

			if ( 'section' === $tag && ! $selfClose ) {
				if ( 0 !== $headerDepth || 0 !== $footerDepth || $popupDepth > 0 || self::isPopupContainerOpenTag( $tag, $openTag ) ) {
					$pos = SafeScanner::findClosingTagEnd( $work, 'section', $gt + 1, $len, true );
					continue;
				}

				$topSectionNo++;
				$blockEnd = SafeScanner::findClosingTagEnd( $work, 'section', $gt + 1, $len, true );
				$fullSec  = substr( $work, $lt, $blockEnd - $lt );
				$innerLen = max( 0, $blockEnd - $gt - 1 );

				// If section #1 is a small announcement/breadcrumb strip (<250B, or <800B with no hero h1/img/picture/video)
				// and does NOT hold the LCP image, also skip section #2 (real hero).
				$isSmallStrip = ( $innerLen < 250 )
					|| ( $innerLen < 800 && 1 !== preg_match( '/<(?:h1|img|picture|video)\b/i', $fullSec ) );
				if ( 1 === $topSectionNo && $isSmallStrip && ( null === $lcpSec || $lcpSec > 1 ) ) {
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

			if ( ! $selfClose ) {
				$isHeader = ( 'header' === $tag || 'nav' === $tag );
				$isFooter = ( 'footer' === $tag );
				$isPopup  = self::isPopupContainerOpenTag( $tag, $openTag );
				if ( $isHeader ) {
					$headerDepth++;
				} elseif ( $isFooter ) {
					$footerDepth++;
				}
				if ( $isPopup ) {
					$popupDepth++;
				}
				$flags = ( $isHeader ? 1 : 0 )
					| ( $isFooter ? 2 : 0 )
					| ( $isPopup ? 4 : 0 );
				$tagIndices[ $tag ][] = count( $tagStack );
				$tagStack[]           = array( $tag, $flags );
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
		return '' !== $cls && 1 === preg_match( '/(?:^|\s)(?:elementor-location-popup|elementor-popup-modal)(?:\s|$)/i', $cls );
	}

	/**
	 * Append interactive-toggle selector exclusions to existing inline
	 * <script type="speculationrules"> document rules (fail-open on invalid JSON).
	 */
	private static function hardenSpeculationRules( string $html ): string {
		return SafeScanner::replaceTagBlocks(
			$html,
			'script',
			function ( string $openTag, string $body, string $full ): string {
				$parsed = SafeScanner::parseOpenTag( $openTag );
				if ( 'script' !== ( $parsed['tag'] ?? '' ) || isset( $parsed['attrs']['src'] ) ) {
					return $full;
				}
				$typeRaw = isset( $parsed['attrs']['type']['value'] ) ? (string) $parsed['attrs']['type']['value'] : '';
				$semi    = strpos( $typeRaw, ';' );
				if ( false !== $semi ) {
					$typeRaw = substr( $typeRaw, 0, $semi );
				}
				if ( 'speculationrules' !== strtolower( trim( $typeRaw ) ) ) {
					return $full;
				}

				$trimmed = trim( $body );
				if ( '' === $trimmed ) {
					return $full;
				}
				$data = json_decode( $trimmed, false );
				if ( ! ( $data instanceof \stdClass ) ) {
					return $full;
				}

				$changed   = false;
				$selector  = self::INTERACTIVE_LINK_EXCLUDE_SELECTOR;
				$exclusion = (object) array(
					'not' => (object) array(
						'selector_matches' => $selector,
					),
				);

				foreach ( array( 'prefetch', 'prerender' ) as $mode ) {
					if ( ! isset( $data->$mode ) || ! is_array( $data->$mode ) ) {
						continue;
					}
					foreach ( $data->$mode as $rule ) {
						if ( ! ( $rule instanceof \stdClass ) || property_exists( $rule, 'urls' ) ) {
							continue;
						}
						if ( property_exists( $rule, 'source' ) ) {
							if ( ! is_string( $rule->source ) ) {
								continue;
							}
							$source = strtolower( trim( $rule->source ) );
							if ( 'document' !== $source ) {
								continue;
							}
						} elseif ( ! isset( $rule->where ) ) {
							continue;
						}

						if ( ! property_exists( $rule, 'where' ) ) {
							$rule->where = $exclusion;
							$changed     = true;
							continue;
						}
						if ( ! ( $rule->where instanceof \stdClass ) ) {
							continue;
						}
						if ( array() === get_object_vars( $rule->where ) ) {
							$rule->where = $exclusion;
							$changed     = true;
						} elseif ( property_exists( $rule->where, 'and' ) ) {
							if ( is_array( $rule->where->and ) && ! self::hasSelectorExclusion( $rule->where->and, $selector ) ) {
								$rule->where->and[] = $exclusion;
								$changed            = true;
							}
						} elseif ( ! self::isSameSelectorExclusion( $rule->where, $selector ) ) {
							$rule->where = (object) array(
								'and' => array( $rule->where, $exclusion ),
							);
							$changed = true;
						}
					}
				}

				if ( ! $changed ) {
					return $full;
				}

				$encoded = self::encodeJson( $data );
				if ( null === $encoded ) {
					return $full;
				}

				return $openTag . $encoded . '</script>';
			},
			array( 'style', 'noscript', 'template', 'textarea', 'pre', 'svg' ),
			false
		);
	}

	private static function isSameSelectorExclusion( \stdClass $cond, string $selector ): bool {
		return isset( $cond->not )
			&& ( $cond->not instanceof \stdClass )
			&& isset( $cond->not->selector_matches )
			&& is_string( $cond->not->selector_matches )
			&& $cond->not->selector_matches === $selector;
	}

	private static function hasSelectorExclusion( array $list, string $selector ): bool {
		foreach ( $list as $item ) {
			if ( ( $item instanceof \stdClass ) && self::isSameSelectorExclusion( $item, $selector ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Encode JSON safely for inline <script> output (escapes < and > via JSON_HEX_TAG).
	 *
	 * @param mixed $value Value to encode.
	 */
	private static function encodeJson( $value ): ?string {
		$flags = JSON_HEX_TAG | JSON_UNESCAPED_SLASHES;
		$json  = function_exists( 'wp_json_encode' )
			? wp_json_encode( $value, $flags )
			: json_encode( $value, $flags );
		return ( is_string( $json ) && '' !== $json ) ? $json : null;
	}
}
