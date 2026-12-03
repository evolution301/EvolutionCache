<?php
/**
 * State-machine CSS minifier, relative URL rewriter, @font-face injector,
 * and cross-block rule deduplicator.
 *
 * Replaces fragile v1.3.3 regex minification to preserve:
 *   - calc() / min() / max() / clamp() spaces around '+' and '-'
 *   - Descendant selectors before pseudo-classes (.nav :hover, .card :first-child)
 *   - Escaped quotes inside CSS strings and apostrophes inside comments
 *   - Guaranteed semicolon before injected font-display declarations
 *   - Relative url(...) and @import paths when CSS is copied to cache/assets/
 *
 * @package FeatherCache
 */

namespace FeatherCache\Opt;

defined( 'ABSPATH' ) || exit;

final class CssMinifier {

	/**
	 * Safe single-pass O(N) lexical CSS minifier.
	 */
	public static function minify( string $css ): string {
		$len = strlen( $css );
		if ( 0 === $len ) {
			return '';
		}

		$out                   = '';
		$i                     = 0;
		$parenDepth            = 0;
		$braceDepth            = 0;
		$stmtStart             = true;
		$stmtIsSelector        = true;
		$inCustomProp          = false;
		$afterCustomColon      = false;
		$hadWsAfterCustomColon = false;
		$lastWasEmptyCustom    = false;
		$pendingWs             = false;
		$pendingRealWs         = false;
		$lastChar              = '';

		while ( $i < $len ) {
			$c = $css[ $i ];

			// 1. Comments /* ... */ (handled FIRST so apostrophes inside comments never corrupt strings).
			if ( '/' === $c && $i + 1 < $len && '*' === $css[ $i + 1 ] ) {
				$keep = ( $i + 2 < $len && '!' === $css[ $i + 2 ] );
				$end  = strpos( $css, '*/', $i + 2 );
				if ( false === $end ) {
					if ( $keep ) {
						$out .= substr( $css, $i );
					}
					break;
				}
				if ( $keep ) {
					$out     .= substr( $css, $i, $end + 2 - $i );
					$lastChar = '/';
				} else {
					// Treat stripped comment as a token separator if needed.
					$pendingWs = true;
				}
				$i = $end + 2;
				continue;
			}

			// 2. Whitespace runs (processed before statement-start classification).
			if ( ' ' === $c || "\t" === $c || "\n" === $c || "\r" === $c || "\f" === $c ) {
				$pendingWs     = true;
				$pendingRealWs = true;
				if ( $afterCustomColon ) {
					$hadWsAfterCustomColon = true;
				}
				$i++;
				continue;
			}

			// Classify start of each statement inside blocks (handles Native CSS Nesting + custom properties in O(N)).
			if ( $stmtStart && '}' !== $c && ';' !== $c ) {
				$stmtStart             = false;
				$inCustomProp          = false;
				$afterCustomColon      = false;
				$hadWsAfterCustomColon = false;
				$lastWasEmptyCustom    = false;
				if ( $braceDepth > 0 ) {
					$stmtIsSelector = self::isNestedRuleAhead( $css, $i, $len );
					if ( ! $stmtIsSelector && $i + 1 < $len && '-' === $c && '-' === $css[ $i + 1 ] ) {
						$inCustomProp = true;
					}
				} else {
					$stmtIsSelector = true;
				}
			}

			// 3. Quoted strings "..." or '...' with backslash escape handling.
			if ( '"' === $c || "'" === $c ) {
				$afterCustomColon = false;
				if ( $pendingWs && '' !== $out && self::needsSpaceBefore( $lastChar, $c, ! $stmtIsSelector, $parenDepth ) ) {
					$out .= ' ';
				}
				$pendingWs     = false;
				$pendingRealWs = false;
				$q             = $c;
				$start     = $i;
				$i++;
				while ( $i < $len ) {
					if ( '\\' === $css[ $i ] && $i + 1 < $len ) {
						$i += 2;
						continue;
					}
					if ( $css[ $i ] === $q ) {
						$i++;
						break;
					}
					$i++;
				}
				$out     .= substr( $css, $start, $i - $start );
				$lastChar = $q;
				continue;
			}

			// 4. url(...) verbatim protection (avoids mangling unquoted data:image/svg+xml,...).
			if ( ( 'u' === $c || 'U' === $c )
				&& $i + 4 <= $len
				&& 0 === substr_compare( $css, 'url(', $i, 4, true )
				&& ( '' === $lastChar || ! ( ctype_alnum( $lastChar ) || '-' === $lastChar || '_' === $lastChar ) )
			) {
				$afterCustomColon = false;
				if ( $pendingWs && '' !== $out && self::needsSpaceBefore( $lastChar, 'u', ! $stmtIsSelector, $parenDepth ) ) {
					$out .= ' ';
				}
				$pendingWs     = false;
				$pendingRealWs = false;
				$uStart        = $i;
				$i        += 4;
				$uQuote    = '';
				while ( $i < $len ) {
					$uc = $css[ $i ];
					if ( '' !== $uQuote ) {
						if ( '\\' === $uc && $i + 1 < $len ) {
							$i += 2;
							continue;
						}
						if ( $uc === $uQuote ) {
							$uQuote = '';
						}
						$i++;
						continue;
					}
					if ( '"' === $uc || "'" === $uc ) {
						$uQuote = $uc;
						$i++;
						continue;
					}
					if ( ')' === $uc ) {
						$i++;
						break;
					}
					$i++;
				}
				$rawUrl = substr( $css, $uStart, $i - $uStart );
				// Trim whitespace immediately inside url( ... ).
				$inner  = trim( substr( $rawUrl, 4, -1 ) );
				$out   .= 'url(' . $inner . ')';
				$lastChar = ')';
				continue;
			}

			// 5. Parentheses (protect spaces around +/- inside calc(), min(), max(), clamp(), :nth-child()).
			if ( '(' === $c ) {
				$afterCustomColon = false;
				if ( $pendingWs && '' !== $out && self::needsSpaceBefore( $lastChar, '(', ! $stmtIsSelector, $parenDepth ) ) {
					$out .= ' ';
				}
				$pendingWs     = false;
				$pendingRealWs = false;
				$parenDepth++;
				$out     .= '(';
				$lastChar = '(';
				$i++;
				continue;
			}
			if ( ')' === $c ) {
				$pendingWs     = false;
				$pendingRealWs = false;
				if ( $parenDepth > 0 ) {
					$parenDepth--;
				}
				$out     .= ')';
				$lastChar = ')';
				$i++;
				continue;
			}

			// 6. Braces.
			if ( '{' === $c ) {
				$pendingWs             = false;
				$pendingRealWs         = false;
				$inCustomProp          = false;
				$afterCustomColon      = false;
				$hadWsAfterCustomColon = false;
				$lastWasEmptyCustom    = false;
				$braceDepth++;
				$stmtStart             = true;
				$out                  .= '{';
				$lastChar              = '{';
				$i++;
				continue;
			}
			if ( '}' === $c ) {
				$pendingWs     = false;
				$pendingRealWs = false;
				if ( $afterCustomColon && $hadWsAfterCustomColon ) {
					// Preserve single space value on custom property space-toggle (`--tw-var: ` before `}`).
					$out .= ' ';
				} elseif ( ! $lastWasEmptyCustom && '' !== $out && ';' === $out[ strlen( $out ) - 1 ] ) {
					// Drop redundant trailing semicolon right before '}' (never strip `--empty:;`).
					$out = substr( $out, 0, -1 );
				}
				if ( $braceDepth > 0 ) {
					$braceDepth--;
				}
				$stmtStart             = true;
				$stmtIsSelector        = ( 0 === $braceDepth );
				$inCustomProp          = false;
				$afterCustomColon      = false;
				$hadWsAfterCustomColon = false;
				$lastWasEmptyCustom    = false;
				$out                  .= '}';
				$lastChar              = '}';
				$i++;
				continue;
			}

			// 7. Punctuation tokens with context-aware whitespace handling.
			if ( ';' === $c ) {
				$pendingWs     = false;
				$pendingRealWs = false;
				if ( $afterCustomColon ) {
					if ( $hadWsAfterCustomColon ) {
						// Preserve Tailwind/CSS space-toggle custom property `--tw-ring-inset: ;`.
						$out .= ' ';
					} else {
						// Truly empty custom property `--empty:;` — keep its semicolon before `}`.
						$lastWasEmptyCustom = true;
					}
				} else {
					$lastWasEmptyCustom = false;
				}
				if ( ';' !== $lastChar ) {
					$out     .= ';';
					$lastChar = ';';
				}
				$stmtStart             = true;
				$inCustomProp          = false;
				$afterCustomColon      = false;
				$hadWsAfterCustomColon = false;
				$i++;
				continue;
			}

			if ( ',' === $c ) {
				$afterCustomColon = false;
				$pendingWs        = false;
				$pendingRealWs    = false;
				$out             .= ',';
				$lastChar         = ',';
				$i++;
				continue;
			}

			if ( ':' === $c ) {
				// CRITICAL: Only emit space BEFORE ':' in selector context on REAL whitespace
				// (so `.nav :hover` / `& :hover` keep their descendant combinator, while `.btn/*x*/:hover` stays `.btn:hover`).
				if ( $pendingRealWs && $stmtIsSelector && 0 === $parenDepth && '' !== $out && self::needsSpaceBeforePseudo( $lastChar ) ) {
					$out .= ' ';
				}
				$pendingWs     = false;
				$pendingRealWs = false;
				$out          .= ':';
				$lastChar  = ':';
				if ( $inCustomProp && ! $afterCustomColon && 0 === $parenDepth ) {
					$afterCustomColon      = true;
					$hadWsAfterCustomColon = false;
				}
				$i++;
				continue;
			}

			if ( '>' === $c || '~' === $c ) {
				if ( 0 === $parenDepth && $stmtIsSelector ) {
					$pendingWs     = false;
					$pendingRealWs = false;
					$out          .= $c;
					$lastChar  = $c;
					$i++;
					continue;
				}
			}

			if ( '+' === $c ) {
				// CRITICAL: Inside parens — e.g. calc(100% + 20px) or :nth-child(2n + 1) — preserve surrounding spaces!
				if ( 0 === $parenDepth && $stmtIsSelector ) {
					$pendingWs     = false;
					$pendingRealWs = false;
					$out          .= '+';
					$lastChar  = '+';
					$i++;
					continue;
				}
			}

			// Default character: emit pending space if needed.
			$afterCustomColon = false;
			if ( $pendingWs && '' !== $out && self::needsSpaceBefore( $lastChar, $c, ! $stmtIsSelector, $parenDepth ) ) {
				$out .= ' ';
			}
			$pendingWs     = false;
			$pendingRealWs = false;
			$out          .= $c;
			$lastChar  = $c;
			$i++;
		}

		return trim( $out );
	}

	/**
	 * Safely inject or override font-display inside every @font-face block.
	 * Guarantees a preceding semicolon so minified blocks without trailing ';'
	 * never produce invalid `url('x.woff2')font-display:swap;` syntax.
	 *
	 * @param string             $css              CSS text (raw or minified).
	 * @param string             $defaultDisplay   Default display value ('swap' or 'optional').
	 * @param array<string,bool> $optionalFamilies Lowercased font families forced to 'optional'.
	 */
	public static function injectFontDisplay(
		string $css,
		string $defaultDisplay = 'swap',
		array $optionalFamilies = array()
	): string {
		if ( false === stripos( $css, '@font-face' ) ) {
			return $css;
		}

		$statements = self::splitTopLevel( $css );
		$out        = '';

		foreach ( $statements as $stmt ) {
			$trimmed = self::ltrimComments( $stmt );
			if ( 0 === stripos( $trimmed, '@font-face' ) ) {
				$out .= self::patchSingleFontFace( $stmt, $defaultDisplay, $optionalFamilies );
			} elseif ( 0 === stripos( $trimmed, '@media' ) || 0 === stripos( $trimmed, '@supports' ) || 0 === stripos( $trimmed, '@layer' ) ) {
				// Recurse into nested container blocks if they contain @font-face.
				if ( false !== stripos( $stmt, '@font-face' ) ) {
					$bracePos = strpos( $stmt, '{' );
					$lastBrace = strrpos( $stmt, '}' );
					if ( false !== $bracePos && false !== $lastBrace && $lastBrace > $bracePos ) {
						$prefix = substr( $stmt, 0, $bracePos + 1 );
						$inner  = substr( $stmt, $bracePos + 1, $lastBrace - $bracePos - 1 );
						$suffix = substr( $stmt, $lastBrace );
						$out   .= $prefix . self::injectFontDisplay( $inner, $defaultDisplay, $optionalFamilies ) . $suffix;
						continue;
					}
				}
				$out .= $stmt;
			} else {
				$out .= $stmt;
			}
		}

		return $out;
	}

	/**
	 * Rewrite relative url(...) and @import paths inside CSS relative to the
	 * stylesheet's original URL path (e.g. '/wp-content/themes/gp/css/style.css')
	 * so cached copies under /wp-content/cache/feathercache/assets/ never 404.
	 */
	public static function rewriteUrls( string $css, string $sourceUrlPath ): string {
		if ( '' === $sourceUrlPath || ( false === stripos( $css, 'url(' ) && false === stripos( $css, '@import' ) ) ) {
			return $css;
		}

		$baseDir = str_replace( '\\', '/', dirname( $sourceUrlPath ) );
		if ( '.' === $baseDir || '' === $baseDir ) {
			$baseDir = '/';
		}
		if ( '/' !== substr( $baseDir, -1 ) ) {
			$baseDir .= '/';
		}

		// Protect comments before rewriting URLs.
		$comments = array();
		$work     = preg_replace_callback(
			'#/\*.*?\*/#s',
			function ( $m ) use ( &$comments ) {
				$key              = "\x03CMT" . count( $comments ) . "\x03";
				$comments[ $key ] = $m[0];
				return $key;
			},
			$css
		);
		if ( ! is_string( $work ) ) {
			return $css;
		}

		// 1. Rewrite url(...)
		$work = preg_replace_callback(
			'#url\(\s*(["\']?)([^)"\']+)\1\s*\)#i',
			function ( $m ) use ( $baseDir ) {
				$quote = $m[1];
				$raw   = trim( $m[2] );
				$abs   = self::resolveRelativeUrl( $raw, $baseDir );
				if ( $abs === $raw ) {
					return $m[0];
				}
				$q = '' !== $quote ? $quote : '"';
				return 'url(' . $q . $abs . $q . ')';
			},
			$work
		);
		if ( ! is_string( $work ) ) {
			return $css;
		}

		// 2. Rewrite @import "..." / @import '...' (non-url() form).
		$work = preg_replace_callback(
			'#@import\s+(["\'])([^"\']+)\1#i',
			function ( $m ) use ( $baseDir ) {
				$quote = $m[1];
				$raw   = trim( $m[2] );
				$abs   = self::resolveRelativeUrl( $raw, $baseDir );
				if ( $abs === $raw ) {
					return $m[0];
				}
				return '@import ' . $quote . $abs . $quote;
			},
			$work
		);
		if ( ! is_string( $work ) ) {
			return $css;
		}

		if ( ! empty( $comments ) ) {
			$work = strtr( $work, $comments );
		}

		return $work;
	}

	/**
	 * Deduplicate identical @font-face and @keyframes blocks across multiple
	 * <style> tags on the same page. Keeps the FIRST occurrence intact so
	 * cascade order is never disturbed.
	 *
	 * @param string             $css           CSS block (usually already minified).
	 * @param array<string,bool> $seenFontFaces Shared set across page <style> tags.
	 * @param array<string,bool> $seenKeyframes Shared set across page <style> tags.
	 */
	public static function dedupeRules( string $css, array &$seenFontFaces, array &$seenKeyframes ): string {
		if ( false === stripos( $css, '@font-face' ) && false === stripos( $css, '@keyframes' ) && false === stripos( $css, '@-webkit-keyframes' ) ) {
			return $css;
		}

		$statements = self::splitTopLevel( $css );
		$out        = '';

		foreach ( $statements as $stmt ) {
			$trimmed = self::ltrimComments( $stmt );
			if ( 0 === stripos( $trimmed, '@font-face' ) ) {
				$sig = self::fontFaceSignature( $trimmed );
				if ( '' !== $sig ) {
					if ( isset( $seenFontFaces[ $sig ] ) ) {
						continue; // Exact duplicate @font-face — drop.
					}
					$seenFontFaces[ $sig ] = true;
				}
			} elseif ( preg_match( '/^@(?:-(?:webkit|moz|o)-)?keyframes\s+([^\s{]+)/i', $trimmed, $km ) ) {
				$sig = strtolower( $km[1] ) . '|' . md5( preg_replace( '/\s+/', '', $trimmed ) );
				if ( isset( $seenKeyframes[ $sig ] ) ) {
					continue; // Exact duplicate @keyframes — drop.
				}
				$seenKeyframes[ $sig ] = true;
			}
			$out .= $stmt;
		}

		return $out;
	}

	/**
	 * Split CSS text into top-level statements/blocks in O(N) time while
	 * respecting comments, quoted strings, and balanced braces.
	 *
	 * @return array<int,string>
	 */
	public static function splitTopLevel( string $css ): array {
		$len   = strlen( $css );
		$parts = array();
		$start = 0;
		$depth = 0;
		$i     = 0;

		while ( $i < $len ) {
			$c = $css[ $i ];

			// Comment.
			if ( '/' === $c && $i + 1 < $len && '*' === $css[ $i + 1 ] ) {
				$end = strpos( $css, '*/', $i + 2 );
				$i   = ( false === $end ) ? $len : ( $end + 2 );
				continue;
			}

			// Quoted string.
			if ( '"' === $c || "'" === $c ) {
				$q = $c;
				$i++;
				while ( $i < $len ) {
					if ( '\\' === $css[ $i ] && $i + 1 < $len ) {
						$i += 2;
						continue;
					}
					if ( $css[ $i ] === $q ) {
						$i++;
						break;
					}
					$i++;
				}
				continue;
			}

			if ( '{' === $c ) {
				$depth++;
				$i++;
				continue;
			}

			if ( '}' === $c ) {
				if ( $depth > 0 ) {
					$depth--;
				}
				$i++;
				if ( 0 === $depth ) {
					$chunk = substr( $css, $start, $i - $start );
					if ( '' !== trim( $chunk ) ) {
						$parts[] = $chunk;
					}
					$start = $i;
				}
				continue;
			}

			if ( ';' === $c && 0 === $depth ) {
				$i++;
				$chunk = substr( $css, $start, $i - $start );
				if ( '' !== trim( $chunk ) ) {
					$parts[] = $chunk;
				}
				$start = $i;
				continue;
			}

			$i++;
		}

		if ( $start < $len ) {
			$tail = substr( $css, $start );
			if ( '' !== trim( $tail ) ) {
				$parts[] = $tail;
			}
		}

		return $parts;
	}

	/**
	 * Resolve a relative asset path against a root-relative stylesheet directory.
	 */
	public static function resolveRelativeUrl( string $raw, string $baseDir ): string {
		if ( '' === $raw ) {
			return $raw;
		}
		$first = $raw[0];
		if ( '/' === $first || '#' === $first ) {
			return $raw;
		}
		if ( preg_match( '#^(?:https?:|data:|blob:|mailto:|tel:)#i', $raw ) ) {
			return $raw;
		}

		// Preserve query/hash suffix.
		$suffix = '';
		$qPos   = strcspn( $raw, '?#' );
		if ( $qPos < strlen( $raw ) ) {
			$suffix = substr( $raw, $qPos );
			$raw    = substr( $raw, 0, $qPos );
		}

		$combined = $baseDir . $raw;
		$segments = explode( '/', $combined );
		$stack    = array();
		foreach ( $segments as $seg ) {
			if ( '' === $seg || '.' === $seg ) {
				continue;
			}
			if ( '..' === $seg ) {
				array_pop( $stack );
			} else {
				$stack[] = $seg;
			}
		}

		return '/' . implode( '/', $stack ) . $suffix;
	}

	private static function patchSingleFontFace( string $block, string $defaultDisplay, array $optionalFamilies ): string {
		$open  = strpos( $block, '{' );
		$close = strrpos( $block, '}' );
		if ( false === $open || false === $close || $close <= $open ) {
			return $block;
		}

		$head  = substr( $block, 0, $open + 1 );
		$inner = substr( $block, $open + 1, $close - $open - 1 );
		$tail  = substr( $block, $close );

		// Determine if this @font-face belongs to an explicitly optional hero family.
		$targetDisplay = $defaultDisplay;
		$forceOverride = false;
		if ( ! empty( $optionalFamilies ) && preg_match( '/font-family\s*:\s*([^;]+)/i', $inner, $fm ) ) {
			$fam = strtolower( trim( trim( $fm[1] ), "\"' \t\r\n" ) );
			if ( isset( $optionalFamilies[ $fam ] ) ) {
				$targetDisplay = 'optional';
				$forceOverride = true;
			}
		}

		if ( false !== stripos( $inner, 'font-display' ) ) {
			if ( $forceOverride ) {
				$inner = (string) preg_replace( '/font-display\s*:\s*[a-z-]+/i', 'font-display:' . $targetDisplay, $inner, 1 );
			}
			return $head . $inner . $tail;
		}

		// Always ensure a semicolon separates the prior declaration from font-display!
		$cleanInner = rtrim( $inner );
		$cleanInner = rtrim( $cleanInner, ';' );
		$sep        = ( '' !== $cleanInner ) ? ';' : '';

		return $head . $cleanInner . $sep . 'font-display:' . $targetDisplay . $tail;
	}

	private static function fontFaceSignature( string $block ): string {
		$norm = preg_replace( '/\s+/', ' ', strtolower( trim( $block ) ) );
		return is_string( $norm ) ? md5( $norm ) : '';
	}

	/**
	 * Trim leading whitespace and /* ... * / comments before inspecting a statement's keyword.
	 */
	private static function ltrimComments( string $stmt ): string {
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
	 * O(statement-length) lookahead distinguishing a nested CSS rule / nested at-rule
	 * (terminates in `{`) from a property declaration (terminates in `;` or `}`).
	 * Total work across an entire stylesheet is strictly O(N).
	 */
	private static function isNestedRuleAhead( string $css, int $pos, int $len ): bool {
		$pDepth = 0;
		for ( $j = $pos; $j < $len; $j++ ) {
			$ch = $css[ $j ];
			if ( '/' === $ch && $j + 1 < $len && '*' === $css[ $j + 1 ] ) {
				$end = strpos( $css, '*/', $j + 2 );
				if ( false === $end ) {
					return false;
				}
				$j = $end + 1;
				continue;
			}
			if ( '"' === $ch || "'" === $ch ) {
				$q = $ch;
				$j++;
				while ( $j < $len ) {
					if ( '\\' === $css[ $j ] && $j + 1 < $len ) {
						$j += 2;
						continue;
					}
					if ( $css[ $j ] === $q ) {
						break;
					}
					$j++;
				}
				continue;
			}
			if ( '(' === $ch || '[' === $ch ) {
				$pDepth++;
			} elseif ( ( ')' === $ch || ']' === $ch ) && $pDepth > 0 ) {
				$pDepth--;
			} elseif ( 0 === $pDepth ) {
				if ( '{' === $ch ) {
					return true;
				}
				if ( ';' === $ch || '}' === $ch ) {
					return false;
				}
			}
		}
		return false;
	}

	private static function needsSpaceBeforePseudo( string $lastChar ): bool {
		// Keep space before ':' in selectors like `.nav :hover`, `& :hover`, `div :first-child`, `) :is(...)`, `* :focus`.
		return ctype_alnum( $lastChar ) || '&' === $lastChar || ')' === $lastChar || ']' === $lastChar || '*' === $lastChar || '_' === $lastChar || '-' === $lastChar;
	}

	private static function needsSpaceBefore( string $lastChar, string $nextChar, bool $inDecl, int $parenDepth ): bool {
		if ( '' === $lastChar ) {
			return false;
		}
		// Never emit space right after structural delimiters (except inside parens before +/-).
		if ( '{' === $lastChar || '}' === $lastChar || ';' === $lastChar || ',' === $lastChar ) {
			return false;
		}
		if ( '(' === $lastChar ) {
			return false;
		}
		if ( ':' === $lastChar && ( $inDecl || $parenDepth > 0 ) ) {
			return false;
		}
		if ( ( '>' === $lastChar || '~' === $lastChar || '+' === $lastChar ) && 0 === $parenDepth && ! $inDecl ) {
			return false;
		}
		// Inside parens (e.g. calc(100% + 20px), calc(100% - 1rem)), ALWAYS keep space around + and -!
		if ( $parenDepth > 0 && ( '+' === $lastChar || '-' === $lastChar || '+' === $nextChar || '-' === $nextChar ) ) {
			return true;
		}
		return true;
	}
}
