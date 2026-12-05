<?php
/**
 * Zero-headless lightweight Critical CSS splitter & conservative WP core RUCSS.
 *
 * Uses the above-the-fold and full-page DOM fingerprints from HtmlContext to:
 *   1. Extract Critical CSS from <head> external stylesheets (including desktop
 *      media queries like (min-width:901px)) within a strict 20KB budget.
 *   2. Preserve cascade order & RTL overrides (Red-Team P0 #4):
 *      - Never separates .rtl / [dir*=rtl] overrides from base LTR rules.
 *      - Never puts a later rule into the deferred bucket if its selector
 *        collides with an earlier rule kept in Critical CSS.
 *      - Fails open (canDefer = false) whenever budget is exceeded so zero
 *        FOUC/CLS ever occurs.
 *   3. Conservatively prune unused rules from WordPress core bloat packages
 *      (wp-block-library, classic-theme-styles, global-styles).
 *
 * @package FeatherCache
 */

namespace FeatherCache\Opt;

use FeatherCache\Html\HtmlContext;

defined( 'ABSPATH' ) || exit;

final class CssSplitter {

	/** Default inline Critical CSS budget in bytes (uncompressed; ~4-5KB Brotli). */
	const DEFAULT_BUDGET = 20480;

	/**
	 * Dynamic / interactive class prefixes that must NEVER be pruned by core RUCSS
	 * because they are often toggled at runtime by JS or browser state.
	 */
	const DYNAMIC_SAFELIST = array(
		'is-',
		'has-',
		'active',
		'open',
		'show',
		'hide',
		'hidden',
		'visible',
		'scrolled',
		'sticky',
		'fixed',
		'current-',
		'menu-',
		'nav-',
		'trp-',
		'ec-',
		'evg-',
		'rtl',
		'ltr',
		'align',
		'screen-reader',
		'skip-link',
		'focus',
		'hover',
		'wp-lightbox-',
		'wp-elements-',
		'wp-container-',
		'wp-duotone-',
		'is-root-container',
		'customize-support',
		'elementor-',
		'e-',
		'animated',
		'swiper-',
		'slick-',
		'owl-',
	);

	/**
	 * Split a minified <head> stylesheet into Critical and Non-Critical parts.
	 *
	 * @return array{ok:bool,critical:string,non_critical:string}
	 */
	public static function splitStylesheet( string $css, HtmlContext $ctx, int $budgetBytes = self::DEFAULT_BUDGET ): array {
		$css = trim( $css );
		if ( '' === $css ) {
			return array(
				'ok'           => true,
				'critical'     => '',
				'non_critical' => '',
			);
		}

		// Tiny stylesheets (<= 1.5KB) are cheaper to inline directly than pay an extra request.
		// Never inline @import stylesheets because callers may wrap output in @media (invalid CSS).
		if ( strlen( $css ) <= 1536 && strlen( $css ) <= $budgetBytes && false === stripos( $css, '@import' ) ) {
			return array(
				'ok'           => true,
				'critical'     => $css,
				'non_critical' => '',
			);
		}

		$criticalKeys = array();
		$res          = self::splitBlockList( $css, $ctx, $budgetBytes, $criticalKeys );

		if ( ! $res['ok'] || strlen( $res['critical'] ) > $budgetBytes ) {
			return array(
				'ok'           => false,
				'critical'     => '',
				'non_critical' => $css,
			);
		}

		return $res;
	}

	public static function ltrimComments( string $stmt ): string {
		$s = ltrim( $stmt );
		while ( 0 === strpos( $s, '/*' ) ) {
			$end = strpos( $s, '*/', 2 );
			if ( false === $end ) {
				return '';
			}
			$s = ltrim( substr( $s, $end + 2 ) );
		}
		return $s;
	}

	/**
	 * Find the first `{` in a CSS statement starting at $offset, ignoring
	 * CSS block comments and quoted strings.
	 */
	public static function findBraceOutsideComments( string $stmt, int $offset = 0 ): ?int {
		$len = strlen( $stmt );
		for ( $i = $offset; $i < $len; $i++ ) {
			$c = $stmt[ $i ];
			if ( '/' === $c && $i + 1 < $len && '*' === $stmt[ $i + 1 ] ) {
				$end = strpos( $stmt, '*/', $i + 2 );
				if ( false === $end ) {
					return null;
				}
				$i = $end + 1;
				continue;
			}
			if ( '"' === $c || "'" === $c ) {
				$q = $c;
				$i++;
				while ( $i < $len ) {
					if ( '\\' === $stmt[ $i ] && $i + 1 < $len ) {
						$i += 2;
						continue;
					}
					if ( $stmt[ $i ] === $q ) {
						break;
					}
					$i++;
				}
				continue;
			}
			if ( '{' === $c ) {
				return $i;
			}
		}
		return null;
	}

	/**
	 * Conservatively prune unused selectors from WordPress core stylesheets
	 * (wp-block-library, classic-theme-styles, global-styles-inline-css) based
	 * on full-page DOM tokens. Never drops :root, @font-face, or dynamic states.
	 */
	public static function pruneCoreCss( string $css, HtmlContext $ctx ): string {
		$statements = CssMinifier::splitTopLevel( $css );
		$out        = '';

		foreach ( $statements as $stmt ) {
			$trimmed = self::ltrimComments( $stmt );
			if ( '' === $trimmed ) {
				continue;
			}
			$leadOffset = strlen( $stmt ) - strlen( $trimmed );

			// Always preserve @charset, @import, @font-face, @keyframes, @layer declarations.
			if ( '@' === $trimmed[0] ) {
				if ( 0 === stripos( $trimmed, '@media' ) || 0 === stripos( $trimmed, '@supports' ) ) {
					$brace = self::findBraceOutsideComments( $stmt, $leadOffset );
					$last  = strrpos( $stmt, '}' );
					if ( null !== $brace && false !== $last && $last > $brace ) {
						$inner  = substr( $stmt, $brace + 1, $last - $brace - 1 );
						$pruned = self::pruneCoreCss( $inner, $ctx );
						if ( '' !== trim( $pruned ) ) {
							$out .= substr( $stmt, 0, $brace + 1 ) . $pruned . '}';
						}
						continue;
					}
				}
				$out .= $stmt;
				continue;
			}

			$brace = self::findBraceOutsideComments( $stmt, $leadOffset );
			if ( null === $brace ) {
				$out .= $stmt;
				continue;
			}
			$prelude = trim( substr( $stmt, $leadOffset, $brace - $leadOffset ) );
			$body    = substr( $stmt, $brace );

			// Keep :root / html / body / * / CSS variable rules unconditionally.
			if ( self::isGlobalBaseSelector( $prelude ) ) {
				$out .= $stmt;
				continue;
			}

			// Keep if ANY selector in comma list matches full-page DOM or dynamic safelist.
			if ( self::selectorMatchesTokens( $prelude, $ctx->allTokens, true ) ) {
				$out .= $stmt;
			}
		}

		return $out;
	}

	/**
	 * Recursive block splitter handling nested @media / @supports containers.
	 *
	 * @param array<string,bool> $criticalKeys Selector tokens already placed in Critical bucket.
	 * @return array{ok:bool,critical:string,non_critical:string}
	 */
	private static function splitBlockList( string $css, HtmlContext $ctx, int $budgetBytes, array &$criticalKeys ): array {
		$statements = CssMinifier::splitTopLevel( $css );
		$items      = array();

		// Pass 1: Classify each statement & capture collision keys without splitting colliding rules prematurely.
		foreach ( $statements as $stmt ) {
			$trimmed = self::ltrimComments( $stmt );
			if ( '' === $trimmed ) {
				continue;
			}
			$leadOffset = strlen( $stmt ) - strlen( $trimmed );

			// At-rules.
			if ( '@' === $trimmed[0] ) {
				if ( 0 === stripos( $trimmed, '@import' ) ) {
					return array( 'ok' => false, 'critical' => '', 'non_critical' => $css );
				}
				if ( 0 === stripos( $trimmed, '@charset' ) ) {
					continue;
				}
				if ( 0 === stripos( $trimmed, '@font-face' ) ) {
					$items[] = array( 'kind' => 'raw', 'stmt' => $stmt, 'crit' => true, 'keys' => array() );
					continue;
				}
				if ( 0 === stripos( $trimmed, '@keyframes' ) || 0 === stripos( $trimmed, '@-webkit-keyframes' ) ) {
					$items[] = array( 'kind' => 'raw', 'stmt' => $stmt, 'crit' => ( strlen( $stmt ) <= 256 ), 'keys' => array() );
					continue;
				}

				if ( 0 === stripos( $trimmed, '@media' ) || 0 === stripos( $trimmed, '@supports' ) || 0 === stripos( $trimmed, '@container' ) ) {
					$brace = self::findBraceOutsideComments( $stmt, $leadOffset );
					$last  = strrpos( $stmt, '}' );
					if ( null !== $brace && false !== $last && $last > $brace ) {
						$header      = substr( $stmt, 0, $brace + 1 );
						$headerClean = substr( $stmt, $leadOffset, $brace + 1 - $leadOffset );
						if ( preg_match( '/^@media\s+print\b/i', trim( $headerClean ) ) ) {
							$items[] = array( 'kind' => 'raw', 'stmt' => $stmt, 'crit' => false, 'keys' => array() );
							continue;
						}
						$inner   = substr( $stmt, $brace + 1, $last - $brace - 1 );
						$subKeys = $criticalKeys;
						$sub     = self::splitBlockList( $inner, $ctx, $budgetBytes, $subKeys );
						if ( ! $sub['ok'] ) {
							return array( 'ok' => false, 'critical' => '', 'non_critical' => $css );
						}
						foreach ( $subKeys as $sk => $_ ) {
							$criticalKeys[ $sk ] = true;
						}
						$items[] = array(
							'kind'       => 'container',
							'header'     => $header,
							'inner'      => $inner,
							'sub_crit'   => $sub['critical'],
							'sub_nc'     => $sub['non_critical'],
							'crit'       => '' !== $sub['critical'],
							'keys'       => array_keys( $subKeys ),
							'has_nc'     => '' !== $sub['non_critical'],
							'keys_count' => count( $criticalKeys ),
						);
						continue;
					}
				}

				// @layer ordering / unknown at-rules stay critical to preserve cascade layers.
				$items[] = array( 'kind' => 'raw', 'stmt' => $stmt, 'crit' => true, 'keys' => array() );
				continue;
			}

			// Standard CSS rule: selector { declarations }
			$brace = self::findBraceOutsideComments( $stmt, $leadOffset );
			if ( null === $brace ) {
				$items[] = array( 'kind' => 'raw', 'stmt' => $stmt, 'crit' => false, 'keys' => array() );
				continue;
			}
			$prelude  = trim( substr( $stmt, $leadOffset, $brace - $leadOffset ) );
			$body     = substr( $stmt, $brace );
			$ruleKeys = self::extractCollisionKeys( $prelude );

			$isCritical = false;

			// 1. Global base rules / CSS variables.
			if ( self::isGlobalBaseSelector( $prelude ) || ( false !== strpos( $body, '--' ) && false !== stripos( $prelude, ':root' ) ) ) {
				$isCritical = true;
			}

			// 2. Above-the-fold DOM match.
			if ( ! $isCritical && self::selectorMatchesTokens( $prelude, $ctx->atfTokens, false ) ) {
				$isCritical = true;
			}

			// 3. RTL protection (cascade-safe): on RTL pages, only promote an RTL selector if its
			//    subject is global/body/html OR already in criticalKeys (below-fold `.rtl .card`
			//    stays paired with its below-fold `.grid .card` in Non-Critical so later LTR rules
			//    can NEVER overwrite earlier RTL rules!).
			if ( ! $isCritical && $ctx->isRtl && self::isRtlSelector( $prelude ) ) {
				if ( empty( $ruleKeys ) ) {
					$isCritical = true;
				} else {
					foreach ( $ruleKeys as $rk ) {
						if ( 'body' === $rk || 'html' === $rk || '.rtl' === $rk || isset( $criticalKeys[ $rk ] ) ) {
							$isCritical = true;
							break;
						}
					}
				}
			}

			// 4. Forward cascade collision check against earlier critical keys.
			if ( ! $isCritical ) {
				foreach ( $ruleKeys as $rk ) {
					if ( isset( $criticalKeys[ $rk ] ) ) {
						$isCritical = true;
						break;
					}
				}
			}

			if ( $isCritical ) {
				foreach ( $ruleKeys as $rk ) {
					$criticalKeys[ $rk ] = true;
				}
			}

			$items[] = array(
				'kind' => 'rule',
				'stmt' => $stmt,
				'crit' => $isCritical,
				'keys' => $ruleKeys,
			);
		}

		// Pass 2: Bidirectional cascade-integrity fixed-point closure across BOTH top-level rules
		// and nested @media/@supports/@container blocks. Guarantees that NO earlier non-critical rule
		// (top-level or nested) shares a collision key with ANY later critical rule.
		$changed = true;
		while ( $changed ) {
			$changed = false;
			foreach ( $items as $idx => $it ) {
				if ( 'rule' === $it['kind'] && ! $it['crit'] && ! empty( $it['keys'] ) ) {
					foreach ( $it['keys'] as $rk ) {
						if ( isset( $criticalKeys[ $rk ] ) ) {
							$items[ $idx ]['crit'] = true;
							foreach ( $it['keys'] as $addKey ) {
								$criticalKeys[ $addKey ] = true;
							}
							$changed = true;
							break;
						}
					}
				} elseif ( 'container' === $it['kind'] && '' !== $it['sub_nc'] ) {
					$curCount = count( $criticalKeys );
					if ( $curCount > (int) ( $it['keys_count'] ?? 0 ) ) {
						$beforeKeys = $curCount;
						$reSplit    = self::splitBlockList( $it['inner'], $ctx, $budgetBytes, $criticalKeys );
						if ( ! $reSplit['ok'] ) {
							return array( 'ok' => false, 'critical' => '', 'non_critical' => $css );
						}
						$items[ $idx ]['sub_crit']   = $reSplit['critical'];
						$items[ $idx ]['sub_nc']     = $reSplit['non_critical'];
						$items[ $idx ]['keys_count'] = count( $criticalKeys );
						if ( count( $criticalKeys ) > $beforeKeys ) {
							$changed = true;
						}
					}
				}
			}
		}

		// Pass 3: Pure ordered emission of finalized Critical & Non-Critical CSS within strict budget.
		$crit    = '';
		$nonCrit = '';
		$critLen = 0;

		foreach ( $items as $it ) {
			if ( 'container' === $it['kind'] ) {
				$subCrit = $it['sub_crit'];
				$subNc   = $it['sub_nc'];
				if ( '' !== $subCrit ) {
					$wrapped  = $it['header'] . $subCrit . '}';
					$crit    .= $wrapped;
					$critLen += strlen( $wrapped );
					if ( $critLen > $budgetBytes ) {
						return array( 'ok' => false, 'critical' => '', 'non_critical' => $css );
					}
				}
				if ( '' !== $subNc ) {
					$nonCrit .= $it['header'] . $subNc . '}';
				}
				continue;
			}

			if ( $it['crit'] ) {
				$crit    .= $it['stmt'];
				$critLen += strlen( $it['stmt'] );
				if ( $critLen > $budgetBytes ) {
					return array( 'ok' => false, 'critical' => '', 'non_critical' => $css );
				}
			} else {
				$nonCrit .= $it['stmt'];
			}
		}

		return array(
			'ok'           => true,
			'critical'     => $crit,
			'non_critical' => $nonCrit,
		);
	}

	private static function isGlobalBaseSelector( string $prelude ): bool {
		if ( false !== stripos( $prelude, ':root' ) ) {
			return true;
		}
		foreach ( explode( ',', $prelude ) as $sel ) {
			$s = strtolower( trim( $sel ) );
			if ( '' === $s ) {
				continue;
			}
			if ( '*' === $s || 'html' === $s || 'body' === $s || 0 === strpos( $s, 'html ' ) || 0 === strpos( $s, 'html.' ) || 0 === strpos( $s, '*:' ) ) {
				return true;
			}
		}
		return false;
	}

	private static function isRtlSelector( string $prelude ): bool {
		return (bool) preg_match( '/(\.rtl\b|\[dir\s*[*^~|]?=\s*["\']?rtl)/i', $prelude );
	}

	/**
	 * Test whether a comma-separated CSS selector list matches the provided
	 * DOM token inventory (tags, ids, classes).
	 *
	 * @param array{tags:array<string,bool>,ids:array<string,bool>,classes:array<string,bool>} $tokens
	 * @param bool $allowDynamicSafelist Whether dynamic runtime class prefixes count as matched.
	 */
	private static function selectorMatchesTokens( string $prelude, array $tokens, bool $allowDynamicSafelist ): bool {
		$selectors = self::splitSelectorList( $prelude );

		foreach ( $selectors as $rawSel ) {
			$trimmedSel = trim( $rawSel );
			if ( '' === $trimmedSel ) {
				continue;
			}
			foreach ( self::expandFunctionalSelectorLists( $trimmedSel ) as $sel ) {
				$sel = trim( $sel );
				if ( '' === $sel ) {
					continue;
				}

				// Strip ONLY unescaped attribute selectors [...] and (nested) pseudo-classes/elements :...(...)
				// so Tailwind escaped classes like `.md\:grid-cols-2`, `.w-1\/2`, `.bg-\[\#fff\]` stay intact!
				$clean = self::stripAttributesAndPseudos( $sel );

				// Extract explicit #ids and .classes (supporting CSS backslash & hex-digit escapes like .\32 xl\:grid-cols-2).
				$hasExplicit = false;
				$allMatched  = true;

				if ( preg_match_all( '/(?<!\\\\)#((?:\\\\[0-9a-fA-F]{1,6}[ \t\r\n\f]?|\\\\.|[a-zA-Z0-9_-])+)/', $clean, $idMatches ) ) {
					$hasExplicit = true;
					foreach ( $idMatches[1] as $id ) {
						$idLow = strtolower( self::unescapeCssIdent( $id ) );
						if ( ! isset( $tokens['ids'][ $idLow ] ) ) {
							$allMatched = false;
							break;
						}
					}
				}

				if ( $allMatched && preg_match_all( '/(?<!\\\\)\.((?:\\\\[0-9a-fA-F]{1,6}[ \t\r\n\f]?|\\\\.|[a-zA-Z0-9_-])+)/', $clean, $clsMatches ) ) {
					$hasExplicit = true;
					foreach ( $clsMatches[1] as $cls ) {
						$clsLow = strtolower( self::unescapeCssIdent( $cls ) );
						if ( isset( $tokens['classes'][ $clsLow ] ) ) {
							continue;
						}
						if ( $allowDynamicSafelist && self::isDynamicSafeClass( $clsLow ) ) {
							continue;
						}
						$allMatched = false;
						break;
					}
				}

				if ( $hasExplicit ) {
					if ( $allMatched ) {
						return true;
					}
					continue;
				}

				// Pure element selector (e.g. `h1`, `header nav a`, `img`, `p`): check tag tokens.
				if ( preg_match_all( '/\b([a-zA-Z][a-zA-Z0-9-]*)\b/', $clean, $tagMatches ) ) {
					$tagsOk = true;
					foreach ( $tagMatches[1] as $t ) {
						$tLow = strtolower( $t );
						if ( ! isset( $tokens['tags'][ $tLow ] ) ) {
							$tagsOk = false;
							break;
						}
					}
					if ( $tagsOk ) {
						return true;
					}
				} else {
					// Universal or attribute-only selector: keep safe.
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Decode CSS identifier backslash escapes (e.g. `md\:grid-cols-2` -> `md:grid-cols-2`,
	 * `w-1\/2` -> `w-1/2`, `bg-\[\#fff\]` -> `bg-[#fff]`).
	 */
	private static function unescapeCssIdent( string $raw ): string {
		if ( false === strpos( $raw, '\\' ) ) {
			return $raw;
		}
		$res = preg_replace_callback(
			'/\\\\(?:([0-9a-fA-F]{1,6})[ \t\r\n\f]?|(.))/',
			function ( $m ) {
				if ( '' !== $m[1] ) {
					$cp = hexdec( $m[1] );
					if ( $cp > 0 && $cp <= 0x10FFFF && function_exists( 'mb_chr' ) ) {
						return (string) mb_chr( $cp, 'UTF-8' );
					}
					return ( $cp >= 32 && $cp < 127 ) ? chr( $cp ) : '';
				}
				return $m[2];
			},
			$raw
		);
		return is_string( $res ) ? $res : $raw;
	}

	private static function isDynamicSafeClass( string $clsLow ): bool {
		foreach ( self::DYNAMIC_SAFELIST as $prefix ) {
			if ( 0 === strpos( $clsLow, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Extract normalized key tokens representing the target subject of each
	 * selector for cascade collision detection.
	 * Unwraps `:where(...)` / `:is(...)` anywhere in a selector (e.g. `.rtl :where(.card)`)
	 * and decomposes compound subjects (`div.card.featured` -> `.card`, `.featured`) so
	 * colliding rules never split across Critical and Deferred buckets.
	 *
	 * @return array<int,string>
	 */
	private static function extractCollisionKeys( string $prelude ): array {
		$keys = array();
		foreach ( self::splitSelectorList( $prelude ) as $rawSel ) {
			$trimmedSel = trim( $rawSel );
			if ( '' === $trimmedSel ) {
				continue;
			}
			foreach ( self::expandFunctionalSelectorLists( $trimmedSel ) as $sel ) {
				$sel = trim( $sel );
				if ( '' === $sel ) {
					continue;
				}
				// Strip attributes and remaining functional pseudo-classes (:not, :has, :nth-child)
				// BEFORE splitting combinators so `.card:has(> .img)` resolves its subject to `.card`.
				$clean = trim( self::stripAttributesAndPseudos( $sel ), " \t\r\n>+~" );
				if ( '' === $clean ) {
					continue;
				}
				// Take the rightmost compound selector (subject).
				$parts = preg_split( '/[\s>+~]+/', $clean );
				$subj  = is_array( $parts ) && ! empty( $parts ) ? (string) end( $parts ) : $clean;
				$subj  = trim( $subj );
				if ( '' === $subj || '*' === $subj ) {
					continue;
				}

				$addedExplicit = false;
				if ( preg_match_all( '/(?<!\\\\)#((?:\\\\[0-9a-fA-F]{1,6}[ \t\r\n\f]?|\\\\.|[a-zA-Z0-9_-])+)/', $subj, $idM ) ) {
					foreach ( $idM[1] as $id ) {
						$k = '#' . strtolower( self::unescapeCssIdent( $id ) );
						$keys[ $k ]    = true;
						$addedExplicit = true;
					}
				}
				if ( preg_match_all( '/(?<!\\\\)\.((?:\\\\[0-9a-fA-F]{1,6}[ \t\r\n\f]?|\\\\.|[a-zA-Z0-9_-])+)/', $subj, $clM ) ) {
					foreach ( $clM[1] as $cls ) {
						$k = '.' . strtolower( self::unescapeCssIdent( $cls ) );
						$keys[ $k ]    = true;
						$addedExplicit = true;
					}
				}
				if ( ! $addedExplicit ) {
					$keys[ strtolower( $subj ) ] = true;
				}
			}
		}
		return array_keys( $keys );
	}

	/**
	 * Bounded expansion of CSS `:where(...)` and `:is(...)` selector-list pseudo-classes
	 * anywhere inside a single selector (e.g. `.rtl :where(.card, .box)` -> `[".rtl .card", ".rtl .box"]`).
	 * Respects quotes, backslash escapes, and nested parentheses.
	 *
	 * @return array<int,string>
	 */
	private static function expandFunctionalSelectorLists( string $sel, int $depth = 0 ): array {
		if ( $depth >= 4 || ( false === stripos( $sel, ':where(' ) && false === stripos( $sel, ':is(' ) ) ) {
			return array( $sel );
		}

		$len      = strlen( $sel );
		$quote    = '';
		$bDepth   = 0;
		$matchPos = -1;
		$openPos  = -1;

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
			if ( '"' === $c || "'" === $c ) {
				$quote = $c;
				continue;
			}
			if ( '[' === $c ) {
				$bDepth++;
				continue;
			}
			if ( ']' === $c && $bDepth > 0 ) {
				$bDepth--;
				continue;
			}
			if ( 0 === $bDepth && ':' === $c ) {
				if ( $i + 7 <= $len && 0 === substr_compare( $sel, ':where(', $i, 7, true ) ) {
					$matchPos = $i;
					$openPos  = $i + 6;
					break;
				}
				if ( $i + 4 <= $len && 0 === substr_compare( $sel, ':is(', $i, 4, true ) ) {
					$matchPos = $i;
					$openPos  = $i + 3;
					break;
				}
			}
		}

		if ( $matchPos < 0 || $openPos < 0 ) {
			return array( $sel );
		}

		// Find matching ')' for the opening '(' at $openPos.
		$pDepth   = 1;
		$pQuote   = '';
		$closePos = -1;
		for ( $j = $openPos + 1; $j < $len; $j++ ) {
			$pc = $sel[ $j ];
			if ( '\\' === $pc && $j + 1 < $len ) {
				$j++;
				continue;
			}
			if ( '' !== $pQuote ) {
				if ( $pc === $pQuote ) {
					$pQuote = '';
				}
				continue;
			}
			if ( '"' === $pc || "'" === $pc ) {
				$pQuote = $pc;
			} elseif ( '(' === $pc ) {
				$pDepth++;
			} elseif ( ')' === $pc ) {
				$pDepth--;
				if ( 0 === $pDepth ) {
					$closePos = $j;
					break;
				}
			}
		}

		if ( $closePos < 0 ) {
			return array( $sel );
		}

		$prefix   = substr( $sel, 0, $matchPos );
		$inner    = substr( $sel, $openPos + 1, $closePos - $openPos - 1 );
		$suffix   = substr( $sel, $closePos + 1 );
		$branches = self::splitSelectorList( $inner );
		$expanded = array();

		foreach ( $branches as $branch ) {
			$branch = trim( $branch );
			if ( '' === $branch ) {
				continue;
			}
			$candidate = $prefix . $branch . $suffix;
			foreach ( self::expandFunctionalSelectorLists( $candidate, $depth + 1 ) as $sub ) {
				$expanded[] = $sub;
				if ( count( $expanded ) >= 32 ) {
					return $expanded;
				}
			}
		}

		return ! empty( $expanded ) ? $expanded : array( $sel );
	}

	/**
	 * O(N) balanced-parenthesis & bracket stripper for attribute selectors [...] and
	 * nested functional pseudo-classes (:where(:not(...)), :is(...), :has(...)),
	 * preserving CSS backslash escapes (e.g. Tailwind `.md\:grid-cols-2`, `.bg-\[\#fff\]`).
	 */
	private static function stripAttributesAndPseudos( string $sel ): string {
		$len = strlen( $sel );
		$out = '';

		for ( $i = 0; $i < $len; $i++ ) {
			$c = $sel[ $i ];

			// Preserve CSS backslash escapes verbatim.
			if ( '\\' === $c && $i + 1 < $len ) {
				$out .= $c . $sel[ $i + 1 ];
				$i++;
				continue;
			}

			// Strip unescaped attribute selector [...] respecting quotes and backslash escapes.
			if ( '[' === $c ) {
				$i++;
				$quote = '';
				while ( $i < $len ) {
					$ac = $sel[ $i ];
					if ( '\\' === $ac && $i + 1 < $len ) {
						$i += 2;
						continue;
					}
					if ( '' !== $quote ) {
						if ( $ac === $quote ) {
							$quote = '';
						}
						$i++;
						continue;
					}
					if ( '"' === $ac || "'" === $ac ) {
						$quote = $ac;
					} elseif ( ']' === $ac ) {
						break;
					}
					$i++;
				}
				continue;
			}

			// Strip unescaped pseudo-classes / pseudo-elements `:?ident` and balanced `(...)`.
			if ( ':' === $c ) {
				$j = $i + 1;
				if ( $j < $len && ':' === $sel[ $j ] ) {
					$j++;
				}
				if ( $j < $len && ( ctype_alpha( $sel[ $j ] ) || '_' === $sel[ $j ] || '-' === $sel[ $j ] ) ) {
					$j++;
					while ( $j < $len && ( ctype_alnum( $sel[ $j ] ) || '-' === $sel[ $j ] || '_' === $sel[ $j ] ) ) {
						$j++;
					}
					if ( $j < $len && '(' === $sel[ $j ] ) {
						$j++;
						$pDepth = 1;
						$pQuote = '';
						while ( $j < $len && $pDepth > 0 ) {
							$pc = $sel[ $j ];
							if ( '\\' === $pc && $j + 1 < $len ) {
								$j += 2;
								continue;
							}
							if ( '' !== $pQuote ) {
								if ( $pc === $pQuote ) {
									$pQuote = '';
								}
								$j++;
								continue;
							}
							if ( '"' === $pc || "'" === $pc ) {
								$pQuote = $pc;
							} elseif ( '(' === $pc ) {
								$pDepth++;
							} elseif ( ')' === $pc ) {
								$pDepth--;
							}
							$j++;
						}
					}
					$i = $j - 1;
					continue;
				}
			}

			$out .= $c;
		}

		return $out;
	}

	/**
	 * Split comma-separated selector list while respecting commas inside :is(...)/:not(...),
	 * attribute selectors [...], and quoted strings.
	 *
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
}
