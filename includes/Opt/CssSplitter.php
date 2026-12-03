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
		if ( strlen( $css ) <= 1536 && strlen( $css ) <= $budgetBytes ) {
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

	/**
	 * Conservatively prune unused selectors from WordPress core stylesheets
	 * (wp-block-library, classic-theme-styles, global-styles-inline-css) based
	 * on full-page DOM tokens. Never drops :root, @font-face, or dynamic states.
	 */
	public static function pruneCoreCss( string $css, HtmlContext $ctx ): string {
		$statements = CssMinifier::splitTopLevel( $css );
		$out        = '';

		foreach ( $statements as $stmt ) {
			$trimmed = ltrim( $stmt );
			if ( '' === $trimmed ) {
				continue;
			}

			// Always preserve @charset, @import, @font-face, @keyframes, @layer declarations.
			if ( '@' === $trimmed[0] ) {
				if ( 0 === stripos( $trimmed, '@media' ) || 0 === stripos( $trimmed, '@supports' ) ) {
					$brace = strpos( $stmt, '{' );
					$last  = strrpos( $stmt, '}' );
					if ( false !== $brace && false !== $last && $last > $brace ) {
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

			$brace = strpos( $stmt, '{' );
			if ( false === $brace ) {
				$out .= $stmt;
				continue;
			}
			$prelude = trim( substr( $stmt, 0, $brace ) );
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
		$statements  = CssMinifier::splitTopLevel( $css );
		$crit        = '';
		$nonCrit     = '';
		$critLen     = 0;

		foreach ( $statements as $stmt ) {
			$trimmed = ltrim( $stmt );
			if ( '' === $trimmed ) {
				continue;
			}

			// At-rules.
			if ( '@' === $trimmed[0] ) {
				// @import or @charset must stay safe — if @import exists, fail-open on splitting.
				if ( 0 === stripos( $trimmed, '@import' ) ) {
					return array( 'ok' => false, 'critical' => '', 'non_critical' => $css );
				}
				if ( 0 === stripos( $trimmed, '@charset' ) ) {
					continue; // Inline <style> does not use @charset.
				}
				if ( 0 === stripos( $trimmed, '@font-face' ) ) {
					$crit    .= $stmt;
					$critLen += strlen( $stmt );
					if ( $critLen > $budgetBytes ) {
						return array( 'ok' => false, 'critical' => '', 'non_critical' => $css );
					}
					continue;
				}
				if ( 0 === stripos( $trimmed, '@keyframes' ) || 0 === stripos( $trimmed, '@-webkit-keyframes' ) ) {
					// Keyframes can safely live in non-critical unless tiny.
					if ( strlen( $stmt ) <= 256 ) {
						$crit    .= $stmt;
						$critLen += strlen( $stmt );
					} else {
						$nonCrit .= $stmt;
					}
					continue;
				}

				// @media / @supports / @container: split inside while keeping @media wrapper (incl. Desktop min-width:901px!).
				if ( 0 === stripos( $trimmed, '@media' ) || 0 === stripos( $trimmed, '@supports' ) || 0 === stripos( $trimmed, '@container' ) ) {
					$brace = strpos( $stmt, '{' );
					$last  = strrpos( $stmt, '}' );
					if ( false !== $brace && false !== $last && $last > $brace ) {
						$header = substr( $stmt, 0, $brace + 1 );
						// Print-only media never belongs in critical CSS.
						if ( preg_match( '/^@media\s+print\b/i', trim( $header ) ) ) {
							$nonCrit .= $stmt;
							continue;
						}
						$inner = substr( $stmt, $brace + 1, $last - $brace - 1 );
						$sub   = self::splitBlockList( $inner, $ctx, $budgetBytes - $critLen, $criticalKeys );
						if ( ! $sub['ok'] ) {
							return array( 'ok' => false, 'critical' => '', 'non_critical' => $css );
						}
						if ( '' !== $sub['critical'] ) {
							$wrapped  = $header . $sub['critical'] . '}';
							$crit    .= $wrapped;
							$critLen += strlen( $wrapped );
						}
						if ( '' !== $sub['non_critical'] ) {
							$nonCrit .= $header . $sub['non_critical'] . '}';
						}
						if ( $critLen > $budgetBytes ) {
							return array( 'ok' => false, 'critical' => '', 'non_critical' => $css );
						}
						continue;
					}
				}

				// @layer ordering / unknown at-rules stay critical to preserve cascade layers.
				$crit    .= $stmt;
				$critLen += strlen( $stmt );
				if ( $critLen > $budgetBytes ) {
					return array( 'ok' => false, 'critical' => '', 'non_critical' => $css );
				}
				continue;
			}

			// Standard CSS rule: selector { declarations }
			$brace = strpos( $stmt, '{' );
			if ( false === $brace ) {
				$nonCrit .= $stmt;
				continue;
			}
			$prelude = trim( substr( $stmt, 0, $brace ) );
			$body    = substr( $stmt, $brace );

			$isCritical = false;

			// 1. Global base rules / CSS variables.
			if ( self::isGlobalBaseSelector( $prelude ) || false !== strpos( $body, '--' ) && false !== stripos( $prelude, ':root' ) ) {
				$isCritical = true;
			}

			// 2. Red-Team P0 #4 RTL protection: on RTL pages, keep .rtl / [dir*=rtl] overrides paired with critical layer.
			if ( ! $isCritical && $ctx->isRtl && self::isRtlSelector( $prelude ) ) {
				$isCritical = true;
			}

			// 3. Above-the-fold DOM match.
			if ( ! $isCritical && self::selectorMatchesTokens( $prelude, $ctx->atfTokens, false ) ) {
				$isCritical = true;
			}

			// 4. Cascade collision protection: if any selector key in this rule collides with
			//    a selector already placed in Critical CSS, keep it in Critical CSS so the
			//    deferred non-critical sheet CANNOT overwrite Critical rules when loaded!
			$ruleKeys = self::extractCollisionKeys( $prelude );
			if ( ! $isCritical ) {
				foreach ( $ruleKeys as $rk ) {
					if ( isset( $criticalKeys[ $rk ] ) ) {
						$isCritical = true;
						break;
					}
				}
			}

			if ( $isCritical ) {
				$crit    .= $stmt;
				$critLen += strlen( $stmt );
				foreach ( $ruleKeys as $rk ) {
					$criticalKeys[ $rk ] = true;
				}
				if ( $critLen > $budgetBytes ) {
					return array( 'ok' => false, 'critical' => '', 'non_critical' => $css );
				}
			} else {
				$nonCrit .= $stmt;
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
			$sel = trim( $rawSel );
			if ( '' === $sel ) {
				continue;
			}

			// Strip ONLY unescaped attribute selectors [...] and pseudo-classes/elements :...(...)
			// so Tailwind escaped classes like `.md\:grid-cols-2`, `.w-1\/2`, `.bg-\[\#fff\]` stay intact!
			$clean = (string) preg_replace( '/(?<!\\\\)\[(?:\\\\.|[^\]])*\]/', '', $sel );
			$clean = (string) preg_replace( '/(?<!\\\\)::?[a-zA-Z-]+(?:\([^)]*\))?/', '', $clean );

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
	 *
	 * @return array<int,string>
	 */
	private static function extractCollisionKeys( string $prelude ): array {
		$keys = array();
		foreach ( self::splitSelectorList( $prelude ) as $sel ) {
			$sel = trim( $sel );
			if ( '' === $sel ) {
				continue;
			}
			// Take the rightmost compound selector (subject).
			$parts = preg_split( '/[\s>+~]+/', $sel );
			$subj  = is_array( $parts ) && ! empty( $parts ) ? end( $parts ) : $sel;
			$subj  = strtolower( (string) preg_replace( '/(?<!\\\\)::?[a-zA-Z-]+(?:\([^)]*\))?/', '', (string) $subj ) );
			$subj  = trim( $subj );
			if ( '' !== $subj ) {
				$keys[] = $subj;
			}
		}
		return $keys;
	}

	/**
	 * Split comma-separated selector list while respecting commas inside :is(...)/:not(...).
	 *
	 * @return array<int,string>
	 */
	private static function splitSelectorList( string $prelude ): array {
		$len   = strlen( $prelude );
		$out   = array();
		$depth = 0;
		$start = 0;

		for ( $i = 0; $i < $len; $i++ ) {
			$c = $prelude[ $i ];
			if ( '\\' === $c && $i + 1 < $len ) {
				$i++;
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
