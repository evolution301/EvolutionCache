<?php
/**
 * Safe, zero-dependency HTML scanner and attribute rewriter.
 *
 * Uses WordPress 6.2+ WP_HTML_Tag_Processor when available for pure attribute
 * mutations, and provides a deterministic O(N) finite-state scanner fallback
 * for WP 5.8-6.1, standalone CLI/stub tests, and paired-tag rewrites.
 *
 * Raw-text blocks (<script>, <style>, <noscript>, <template>, <textarea>,
 * <pre>, <svg>) and HTML comments are strictly shielded so optimizers never
 * corrupt JS string templates, CSS rules, or commented-out markup.
 *
 * @package FeatherCache
 */

namespace FeatherCache\Html;

defined( 'ABSPATH' ) || exit;

final class SafeScanner {

	/** Default raw/opaque regions shielded during HTML tag scans. */
	const DEFAULT_SHIELD_TAGS = array(
		'script',
		'style',
		'noscript',
		'template',
		'textarea',
		'pre',
		'svg',
	);

	/** Void HTML5 elements that never have a closing tag. */
	const VOID_TAGS = array(
		'area'   => true,
		'base'   => true,
		'br'     => true,
		'col'    => true,
		'embed'  => true,
		'hr'     => true,
		'img'    => true,
		'input'  => true,
		'link'   => true,
		'meta'   => true,
		'param'  => true,
		'source' => true,
		'track'  => true,
		'wbr'    => true,
	);

	/** Tags that can nest inside themselves and require depth tracking. */
	const NESTABLE_SHIELD_TAGS = array(
		'template' => true,
		'svg'      => true,
		'noscript' => true,
	);

	/**
	 * HTML5 raw-text / RCDATA tags whose contents cannot contain HTML elements,
	 * HTML comments, or CDATA delimiters outside their own closing tag.
	 */
	const RAWTEXT_TAGS = array(
		'script'   => true,
		'style'    => true,
		'textarea' => true,
		'title'    => true,
	);

	/**
	 * Shield HTML comments, CDATA sections, and specified tag blocks behind
	 * binary sentinels so downstream scans cannot touch their contents.
	 *
	 * Runs in a single O(N) pass with zero PCRE backtracking.
	 *
	 * @param string        $html            Input HTML.
	 * @param array<string> $tags            Lowercase tag names to shield.
	 * @param bool          $shieldComments  Whether to shield <!-- ... --> comments.
	 * @return array{0:string,1:array<string,string>} [shieldedHtml, vaultMap]
	 */
	public static function shieldRawBlocks(
		string $html,
		array $tags = self::DEFAULT_SHIELD_TAGS,
		bool $shieldComments = true
	): array {
		$tagSet = array();
		foreach ( $tags as $t ) {
			$tagSet[ strtolower( $t ) ] = true;
		}

		$len   = strlen( $html );
		$out   = '';
		$vault = array();
		$idx   = 0;
		$pos   = 0;
		$copy  = 0;

		while ( $pos < $len ) {
			$lt = strpos( $html, '<', $pos );
			if ( false === $lt ) {
				break;
			}

			// HTML comment <!-- ... -->
			if ( $lt + 4 <= $len && 0 === substr_compare( $html, '<!--', $lt, 4 ) ) {
				$end = strpos( $html, '-->', $lt + 4 );
				$end = ( false === $end ) ? $len : ( $end + 3 );

				if ( $shieldComments ) {
					$out .= substr( $html, $copy, $lt - $copy );
					$key  = "\x02ECV" . $idx++ . "\x02";
					$vault[ $key ] = substr( $html, $lt, $end - $lt );
					$out .= $key;
					$copy = $end;
				}
				$pos = $end;
				continue;
			}

			// CDATA <![CDATA[ ... ]]>
			if ( $lt + 9 <= $len && 0 === substr_compare( $html, '<![CDATA[', $lt, 9 ) ) {
				$end = strpos( $html, ']]>', $lt + 9 );
				$end = ( false === $end ) ? $len : ( $end + 3 );

				if ( $shieldComments ) {
					$out .= substr( $html, $copy, $lt - $copy );
					$key  = "\x02ECV" . $idx++ . "\x02";
					$vault[ $key ] = substr( $html, $lt, $end - $lt );
					$out .= $key;
					$copy = $end;
				}
				$pos = $end;
				continue;
			}

			// Parse opening tag name.
			$nameStart = $lt + 1;
			if ( $nameStart >= $len ) {
				break;
			}
			$ch = $html[ $nameStart ];
			if ( ! ctype_alpha( $ch ) ) {
				$pos = $lt + 1;
				continue;
			}

			$nameEnd = $nameStart + 1;
			while ( $nameEnd < $len && ( ctype_alnum( $html[ $nameEnd ] ) || '-' === $html[ $nameEnd ] ) ) {
				$nameEnd++;
			}

			// Must be followed by whitespace, '>', or '/'.
			if ( $nameEnd < $len ) {
				$after = $html[ $nameEnd ];
				if ( '>' !== $after && '/' !== $after && ! ctype_space( $after ) ) {
					$pos = $nameEnd;
					continue;
				}
			}

			$tagName = strtolower( substr( $html, $nameStart, $nameEnd - $nameStart ) );
			$openEnd = self::findTagEnd( $html, $nameEnd, $len );
			if ( false === $openEnd ) {
				break;
			}

			if ( ! isset( $tagSet[ $tagName ] ) ) {
				if ( isset( self::RAWTEXT_TAGS[ $tagName ] ) && ! self::isSelfClosingTag( $html, $lt, $openEnd ) ) {
					$pos = self::findClosingTagEnd( $html, $tagName, $openEnd + 1, $len, false );
				} else {
					$pos = $openEnd + 1;
				}
				continue;
			}

			// Check for self-closing tag (e.g. <svg ... />).
			$isSelfClosing = self::isSelfClosingTag( $html, $lt, $openEnd );
			if ( $isSelfClosing || isset( self::VOID_TAGS[ $tagName ] ) ) {
				$blockEnd = $openEnd + 1;
			} else {
				$blockEnd = self::findClosingTagEnd( $html, $tagName, $openEnd + 1, $len, isset( self::NESTABLE_SHIELD_TAGS[ $tagName ] ) );
			}

			$out .= substr( $html, $copy, $lt - $copy );
			$key  = "\x02ECV" . $idx++ . "\x02";
			$vault[ $key ] = substr( $html, $lt, $blockEnd - $lt );
			$out .= $key;
			$pos  = $blockEnd;
			$copy = $blockEnd;
		}

		if ( $copy < $len ) {
			$out .= substr( $html, $copy );
		}

		return array( $out, $vault );
	}

	/**
	 * Restore vaulted raw blocks back into HTML.
	 *
	 * @param string               $html  Shielded HTML.
	 * @param array<string,string> $vault Vault map returned by shieldRawBlocks().
	 */
	public static function restore( string $html, array $vault ): string {
		if ( empty( $vault ) ) {
			return $html;
		}
		return strtr( $html, $vault );
	}

	/**
	 * Find the closing '>' of an HTML opening tag while respecting single and
	 * double quoted attribute values (so '>' inside an attribute never terminates
	 * the tag prematurely).
	 *
	 * @return int|false Offset of '>' or false if unterminated.
	 */
	public static function findTagEnd( string $html, int $start, int $len = -1 ) {
		if ( $len < 0 ) {
			$len = strlen( $html );
		}
		$quote = '';
		for ( $i = $start; $i < $len; $i++ ) {
			$c = $html[ $i ];
			if ( '' !== $quote ) {
				if ( $c === $quote ) {
					$quote = '';
				}
				continue;
			}
			if ( '"' === $c || "'" === $c ) {
				$quote = $c;
			} elseif ( '>' === $c ) {
				return $i;
			}
		}
		return false;
	}

	/**
	 * Check whether an opening tag ending at $gtPos is self-closing (.../>).
	 */
	public static function isSelfClosingTag( string $html, int $ltPos, int $gtPos ): bool {
		$i = $gtPos - 1;
		while ( $i > $ltPos && ctype_space( $html[ $i ] ) ) {
			$i--;
		}
		return $i > $ltPos && '/' === $html[ $i ];
	}

	/**
	 * Find the end offset (byte immediately after '</tag>') of a matching closing
	 * tag. Supports nested depth tracking for nestable tags such as <template>,
	 * <svg>, <section>, and <noscript>.
	 */
	public static function findClosingTagEnd(
		string $html,
		string $tagName,
		int $searchFrom,
		int $len = -1,
		bool $nestable = false,
		bool &$foundClose = false,
		int &$closeStartOut = -1
	): int {
		if ( $len < 0 ) {
			$len = strlen( $html );
		}
		$foundClose    = false;
		$closeStartOut = $len;
		$tagLow        = strtolower( $tagName );
		$tagLen        = strlen( $tagLow );
		$isRawTarget   = isset( self::RAWTEXT_TAGS[ $tagLow ] );
		$depth         = 1;
		$pos           = $searchFrom;

		while ( $pos < $len ) {
			$lt = strpos( $html, '<', $pos );
			if ( false === $lt || $lt + 2 >= $len ) {
				return $len;
			}

			// Inside non-rawtext blocks, comments, CDATA, and rawtext elements cannot close the outer tag.
			if ( ! $isRawTarget ) {
				if ( $lt + 4 <= $len && 0 === substr_compare( $html, '<!--', $lt, 4 ) ) {
					$cEnd = strpos( $html, '-->', $lt + 4 );
					$pos  = ( false === $cEnd ) ? $len : ( $cEnd + 3 );
					continue;
				}
				if ( $lt + 9 <= $len && 0 === substr_compare( $html, '<![CDATA[', $lt, 9 ) ) {
					$cEnd = strpos( $html, ']]>', $lt + 9 );
					$pos  = ( false === $cEnd ) ? $len : ( $cEnd + 3 );
					continue;
				}
			}

			$next = $html[ $lt + 1 ];
			if ( '/' === $next ) {
				$afterPos = $lt + 2 + $tagLen;
				if ( $afterPos <= $len
					&& 0 === substr_compare( $html, $tagLow, $lt + 2, $tagLen, true )
					&& ( $afterPos === $len || '>' === $html[ $afterPos ] || ctype_space( $html[ $afterPos ] ) )
				) {
					$gt  = strpos( $html, '>', $afterPos );
					$end = ( false === $gt ) ? $len : ( $gt + 1 );
					$depth--;
					if ( $depth <= 0 ) {
						$foundClose    = true;
						$closeStartOut = $lt;
						return $end;
					}
					$pos = $end;
					continue;
				}
				$pos = $lt + 2;
				continue;
			}

			if ( ! $isRawTarget && ctype_alpha( $next ) ) {
				$nameStart = $lt + 1;
				$nameEnd   = $nameStart + 1;
				while ( $nameEnd < $len && ( ctype_alnum( $html[ $nameEnd ] ) || '-' === $html[ $nameEnd ] ) ) {
					$nameEnd++;
				}
				if ( $nameEnd < $len ) {
					$after = $html[ $nameEnd ];
					if ( '>' === $after || '/' === $after || ctype_space( $after ) ) {
						$innerTag = strtolower( substr( $html, $nameStart, $nameEnd - $nameStart ) );
						if ( isset( self::RAWTEXT_TAGS[ $innerTag ] ) ) {
							$gt = self::findTagEnd( $html, $nameEnd, $len );
							if ( false === $gt ) {
								return $len;
							}
							$pos = self::isSelfClosingTag( $html, $lt, $gt )
								? ( $gt + 1 )
								: self::findClosingTagEnd( $html, $innerTag, $gt + 1, $len, false );
							continue;
						}
						if ( $nestable && $innerTag === $tagLow ) {
							$gt = self::findTagEnd( $html, $nameEnd, $len );
							if ( false === $gt ) {
								return $len;
							}
							if ( ! self::isSelfClosingTag( $html, $lt, $gt ) ) {
								$depth++;
							}
							$pos = $gt + 1;
							continue;
						}
					}
				}
			}

			$pos = $lt + 1;
		}

		return $len;
	}

	/**
	 * Parse an opening tag's attributes deterministically without regex
	 * backtracking. Preserves attribute order and handles boolean attributes,
	 * unquoted values, single-quoted and double-quoted values.
	 *
	 * @return array{tag:string,self_closing:bool,attrs:array<string,array{name:string,value:?string}>}
	 */
	public static function parseOpenTag( string $openTag ): array {
		$len = strlen( $openTag );
		$res = array(
			'tag'          => '',
			'self_closing' => false,
			'attrs'        => array(),
		);
		if ( $len < 3 || '<' !== $openTag[0] ) {
			return $res;
		}

		$i = 1;
		while ( $i < $len && ( ctype_alnum( $openTag[ $i ] ) || '-' === $openTag[ $i ] || ':' === $openTag[ $i ] ) ) {
			$i++;
		}
		$res['tag'] = strtolower( substr( $openTag, 1, $i - 1 ) );

		// Strip trailing '>' only; detect self-closing '/' inside attribute loop so
		// unquoted URL attributes ending in '/' (e.g. <a href=https://example.com/>) are never corrupted.
		$end = $len;
		if ( '>' === $openTag[ $end - 1 ] ) {
			$end--;
		}

		while ( $i < $end ) {
			// Skip whitespace; treat trailing '/' before '>' as self-closing solidus.
			while ( $i < $end && ctype_space( $openTag[ $i ] ) ) {
				$i++;
			}
			if ( $i >= $end ) {
				break;
			}
			if ( '/' === $openTag[ $i ] ) {
				$afterSlash = trim( substr( $openTag, $i + 1, $end - $i - 1 ) );
				if ( '' === $afterSlash ) {
					$res['self_closing'] = true;
					break;
				}
				$i++;
				continue;
			}

			// Read attribute name.
			$nameStart = $i;
			while ( $i < $end && ! ctype_space( $openTag[ $i ] ) && '=' !== $openTag[ $i ] && '>' !== $openTag[ $i ] && '/' !== $openTag[ $i ] ) {
				$i++;
			}
			$rawName = substr( $openTag, $nameStart, $i - $nameStart );
			if ( '' === $rawName ) {
				$i++;
				continue;
			}
			$key = strtolower( $rawName );

			// Skip whitespace before '='.
			$j = $i;
			while ( $j < $end && ctype_space( $openTag[ $j ] ) ) {
				$j++;
			}

			if ( $j >= $end || '=' !== $openTag[ $j ] ) {
				// Boolean attribute.
				if ( ! isset( $res['attrs'][ $key ] ) ) {
					$res['attrs'][ $key ] = array(
						'name'  => $rawName,
						'value' => null,
					);
				}
				$i = $j;
				continue;
			}

			// Consume '=' and following whitespace.
			$i = $j + 1;
			while ( $i < $end && ctype_space( $openTag[ $i ] ) ) {
				$i++;
			}

			$val = '';
			if ( $i < $end && ( '"' === $openTag[ $i ] || "'" === $openTag[ $i ] ) ) {
				$q = $openTag[ $i ];
				$i++;
				$valStart = $i;
				$qEnd     = strpos( $openTag, $q, $valStart );
				if ( false === $qEnd || $qEnd > $end ) {
					$val = substr( $openTag, $valStart, $end - $valStart );
					$i   = $end;
				} else {
					$val = substr( $openTag, $valStart, $qEnd - $valStart );
					$i   = $qEnd + 1;
				}
			} else {
				$valStart = $i;
				while ( $i < $end && ! ctype_space( $openTag[ $i ] ) && '>' !== $openTag[ $i ] ) {
					$i++;
				}
				$val = substr( $openTag, $valStart, $i - $valStart );
			}

			if ( ! isset( $res['attrs'][ $key ] ) ) {
				$res['attrs'][ $key ] = array(
					'name'  => $rawName,
					'value' => html_entity_decode( $val, ENT_QUOTES, 'UTF-8' ),
				);
			}
		}

		return $res;
	}

	/**
	 * Rebuild a clean HTML5 opening tag from parsed tag data.
	 * Void elements never emit stray trailing slashes before attributes.
	 *
	 * @param array{tag:string,self_closing?:bool,attrs:array<string,array{name:string,value:?string}>} $parsed
	 */
	public static function buildOpenTag( array $parsed ): string {
		$tag = $parsed['tag'];
		$out = '<' . $tag;
		foreach ( $parsed['attrs'] as $entry ) {
			$name = $entry['name'];
			if ( null === $entry['value'] ) {
				$out .= ' ' . $name;
			} else {
				$out .= ' ' . $name . '="' . htmlspecialchars( (string) $entry['value'], ENT_COMPAT, 'UTF-8', true ) . '"';
			}
		}
		$isSelfClosing = ! empty( $parsed['self_closing'] ) && ! isset( self::VOID_TAGS[ strtolower( $tag ) ] );
		return $out . ( $isSelfClosing ? ' />' : '>' );
	}

	/**
	 * Read a single decoded attribute value from an opening tag (null if absent,
	 * '' if present as boolean or empty string).
	 */
	public static function getAttr( string $openTag, string $name ): ?string {
		$parsed = self::parseOpenTag( $openTag );
		$key    = strtolower( $name );
		if ( ! isset( $parsed['attrs'][ $key ] ) ) {
			return null;
		}
		return null === $parsed['attrs'][ $key ]['value'] ? '' : $parsed['attrs'][ $key ]['value'];
	}

	/**
	 * Check whether an attribute exists on an opening tag (including boolean attrs).
	 */
	public static function hasAttr( string $openTag, string $name ): bool {
		$parsed = self::parseOpenTag( $openTag );
		return isset( $parsed['attrs'][ strtolower( $name ) ] );
	}

	/**
	 * Set (or add) an attribute on an opening tag cleanly without corrupting
	 * XHTML self-closing tags. Pass null for $value to emit a boolean attribute.
	 */
	public static function setAttr( string $openTag, string $name, ?string $value ): string {
		$parsed = self::parseOpenTag( $openTag );
		if ( '' === $parsed['tag'] ) {
			return $openTag;
		}
		$key = strtolower( $name );
		$parsed['attrs'][ $key ] = array(
			'name'  => $name,
			'value' => $value,
		);
		return self::buildOpenTag( $parsed );
	}

	/**
	 * Remove an attribute from an opening tag.
	 */
	public static function removeAttr( string $openTag, string $name ): string {
		$parsed = self::parseOpenTag( $openTag );
		if ( '' === $parsed['tag'] ) {
			return $openTag;
		}
		unset( $parsed['attrs'][ strtolower( $name ) ] );
		return self::buildOpenTag( $parsed );
	}

	/**
	 * Replace opening tags matching any tag name in $targetTags while shielding
	 * raw-text blocks and comments.
	 *
	 * Callback signature: function( string $openTag, string $tagName, int $offset ): string
	 *
	 * @param string        $html       Input HTML.
	 * @param array<string> $targetTags Lowercase tag names to match.
	 * @param callable      $callback   Replacement callback.
	 * @param array<string> $shieldTags Raw/opaque tags to shield (excluding targets automatically).
	 */
	public static function replaceOpenTags(
		string $html,
		array $targetTags,
		callable $callback,
		array $shieldTags = self::DEFAULT_SHIELD_TAGS
	): string {
		$targetSet = array();
		foreach ( $targetTags as $t ) {
			$targetSet[ strtolower( $t ) ] = true;
		}

		// Never shield a tag we are explicitly targeting.
		$effectiveShield = array();
		foreach ( $shieldTags as $st ) {
			$low = strtolower( $st );
			if ( ! isset( $targetSet[ $low ] ) ) {
				$effectiveShield[] = $low;
			}
		}

		list( $work, $vault ) = self::shieldRawBlocks( $html, $effectiveShield, true );

		$len  = strlen( $work );
		$out  = '';
		$pos  = 0;
		$copy = 0;

		while ( $pos < $len ) {
			$lt = strpos( $work, '<', $pos );
			if ( false === $lt ) {
				break;
			}
			$nameStart = $lt + 1;
			if ( $nameStart >= $len || ! ctype_alpha( $work[ $nameStart ] ) ) {
				$pos = $lt + 1;
				continue;
			}
			$nameEnd = $nameStart + 1;
			while ( $nameEnd < $len && ( ctype_alnum( $work[ $nameEnd ] ) || '-' === $work[ $nameEnd ] ) ) {
				$nameEnd++;
			}
			if ( $nameEnd < $len ) {
				$after = $work[ $nameEnd ];
				if ( '>' !== $after && '/' !== $after && ! ctype_space( $after ) ) {
					$pos = $nameEnd;
					continue;
				}
			}

			$tagName = strtolower( substr( $work, $nameStart, $nameEnd - $nameStart ) );
			$gt      = self::findTagEnd( $work, $nameEnd, $len );
			if ( false === $gt ) {
				break;
			}

			if ( isset( $targetSet[ $tagName ] ) ) {
				$openTag     = substr( $work, $lt, $gt - $lt + 1 );
				$replacement = $callback( $openTag, $tagName, $lt );
				if ( is_string( $replacement ) && $replacement !== $openTag ) {
					$out .= substr( $work, $copy, $lt - $copy ) . $replacement;
					$copy = $gt + 1;
				}
			}

			if ( isset( self::RAWTEXT_TAGS[ $tagName ] ) && ! self::isSelfClosingTag( $work, $lt, $gt ) ) {
				$pos = self::findClosingTagEnd( $work, $tagName, $gt + 1, $len, false );
			} else {
				$pos = $gt + 1;
			}
		}

		if ( $copy < $len ) {
			$out .= substr( $work, $copy );
		}

		return self::restore( $out, $vault );
	}

	/**
	 * Replace full paired elements (<tag ...>inner</tag>) deterministically while
	 * shielding comments and other raw-text blocks.
	 *
	 * Callback signature: function( string $openTag, string $innerHtml, string $fullBlock ): string
	 *
	 * @param string        $html       Input HTML.
	 * @param string        $tagName    Lowercase target tag name.
	 * @param callable      $callback   Replacement callback.
	 * @param array<string> $shieldTags Other raw tags to shield.
	 * @param bool          $nestable   Whether the target tag can nest inside itself.
	 */
	public static function replaceTagBlocks(
		string $html,
		string $tagName,
		callable $callback,
		array $shieldTags = self::DEFAULT_SHIELD_TAGS,
		bool $nestable = false
	): string {
		$target = strtolower( $tagName );

		$effectiveShield = array();
		foreach ( $shieldTags as $st ) {
			$low = strtolower( $st );
			if ( $low !== $target ) {
				$effectiveShield[] = $low;
			}
		}

		list( $work, $vault ) = self::shieldRawBlocks( $html, $effectiveShield, true );

		$len  = strlen( $work );
		$out  = '';
		$pos  = 0;
		$copy = 0;

		while ( $pos < $len ) {
			$lt = strpos( $work, '<', $pos );
			if ( false === $lt ) {
				break;
			}
			$nameStart = $lt + 1;
			if ( $nameStart >= $len || ! ctype_alpha( $work[ $nameStart ] ) ) {
				$pos = $lt + 1;
				continue;
			}
			$nameEnd = $nameStart + 1;
			while ( $nameEnd < $len && ( ctype_alnum( $work[ $nameEnd ] ) || '-' === $work[ $nameEnd ] ) ) {
				$nameEnd++;
			}
			if ( $nameEnd < $len ) {
				$after = $work[ $nameEnd ];
				if ( '>' !== $after && '/' !== $after && ! ctype_space( $after ) ) {
					$pos = $nameEnd;
					continue;
				}
			}

			$found = strtolower( substr( $work, $nameStart, $nameEnd - $nameStart ) );
			$gt    = self::findTagEnd( $work, $nameEnd, $len );
			if ( false === $gt ) {
				break;
			}

			if ( $found !== $target ) {
				if ( isset( self::RAWTEXT_TAGS[ $found ] ) && ! self::isSelfClosingTag( $work, $lt, $gt ) ) {
					$pos = self::findClosingTagEnd( $work, $found, $gt + 1, $len, false );
				} else {
					$pos = $gt + 1;
				}
				continue;
			}

			if ( self::isSelfClosingTag( $work, $lt, $gt ) ) {
				$pos = $gt + 1;
				continue;
			}

			$blockEnd = self::findClosingTagEnd( $work, $target, $gt + 1, $len, $nestable );
			$full     = substr( $work, $lt, $blockEnd - $lt );
			$openTag  = substr( $work, $lt, $gt - $lt + 1 );

			// Locate the start of the closing tag at the tail of $full.
			$openLen    = strlen( $openTag );
			$closeStart = strripos( $full, '</' . $target );
			if ( false === $closeStart || $closeStart < $openLen ) {
				$pos = $blockEnd;
				continue;
			}
			$fullLen    = strlen( $full );
			$afterClose = $closeStart + 2 + strlen( $target );
			if ( $afterClose < $fullLen && '>' !== $full[ $afterClose ] && ! ctype_space( $full[ $afterClose ] ) ) {
				$pos = $blockEnd;
				continue;
			}
			$inner = substr( $full, $openLen, $closeStart - $openLen );

			$replacement = $callback( $openTag, $inner, $full );
			if ( is_string( $replacement ) && $replacement !== $full ) {
				$out .= substr( $work, $copy, $lt - $copy ) . $replacement;
				$copy = $blockEnd;
			}

			$pos = $blockEnd;
		}

		if ( $copy < $len ) {
			$out .= substr( $work, $copy );
		}

		return self::restore( $out, $vault );
	}

	/**
	 * Mutate attributes on all matching tags using WP 6.2+ WP_HTML_Tag_Processor
	 * when available, falling back seamlessly to replaceOpenTags() on WP 5.8-6.1
	 * or standalone stub tests.
	 *
	 * Callback for WP_HTML_Tag_Processor path receives a thin adapter exposing:
	 *   get( $name ), has( $name ), set( $name, $value ), remove( $name ), tagName()
	 *
	 * @param string        $html       Input HTML.
	 * @param string        $tagName    Lowercase tag name (e.g. 'img', 'link').
	 * @param callable      $mutator    function( TagMutator $tag ): void
	 * @param array<string> $shieldTags Shield tags for fallback path.
	 */
	public static function mutateTagAttributes(
		string $html,
		string $tagName,
		callable $mutator,
		array $shieldTags = self::DEFAULT_SHIELD_TAGS
	): string {
		$target = strtolower( $tagName );

		if ( class_exists( '\\WP_HTML_Tag_Processor' ) ) {
			// Shield <noscript>, <template>, <svg> even with Tag_Processor because
			// WP_HTML_Tag_Processor enters <noscript>/<template> in scripting-disabled mode.
			$extraShield = array();
			foreach ( array( 'noscript', 'template', 'svg' ) as $st ) {
				if ( $st !== $target && in_array( $st, $shieldTags, true ) ) {
					$extraShield[] = $st;
				}
			}
			list( $work, $vault ) = empty( $extraShield )
				? array( $html, array() )
				: self::shieldRawBlocks( $html, $extraShield, false );

			$processor = new \WP_HTML_Tag_Processor( $work );
			$adapter   = new TagMutator( $processor, null );
			while ( $processor->next_tag( array( 'tag_name' => strtoupper( $target ) ) ) ) {
				$mutator( $adapter );
			}
			return self::restore( $processor->get_updated_html(), $vault );
		}

		return self::replaceOpenTags(
			$html,
			array( $target ),
			function ( string $openTag ) use ( $mutator ) {
				$parsed  = self::parseOpenTag( $openTag );
				$adapter = new TagMutator( null, $parsed );
				$mutator( $adapter );
				if ( ! $adapter->isDirty() ) {
					return $openTag;
				}
				return self::buildOpenTag( $adapter->getParsed() );
			},
			$shieldTags
		);
	}

	/**
	 * Find the byte boundaries of a top-level landmark tag (<head> or <body>).
	 * Returns array( openStart, openEndExclusive, closeStart, closeEndExclusive ) or null.
	 *
	 * @return array{0:int,1:int,2:int,3:int}|null
	 */
	public static function findElementSpan( string $html, string $tagName ): ?array {
		$target = strtolower( $tagName );
		$len    = strlen( $html );
		$pos    = 0;

		while ( $pos < $len ) {
			$lt = strpos( $html, '<', $pos );
			if ( false === $lt ) {
				return null;
			}
			if ( $lt + 4 <= $len && 0 === substr_compare( $html, '<!--', $lt, 4 ) ) {
				$cEnd = strpos( $html, '-->', $lt + 4 );
				$pos  = ( false === $cEnd ) ? $len : ( $cEnd + 3 );
				continue;
			}
			if ( $lt + 9 <= $len && 0 === substr_compare( $html, '<![CDATA[', $lt, 9 ) ) {
				$cEnd = strpos( $html, ']]>', $lt + 9 );
				$pos  = ( false === $cEnd ) ? $len : ( $cEnd + 3 );
				continue;
			}
			$nameStart = $lt + 1;
			if ( $nameStart >= $len || ! ctype_alpha( $html[ $nameStart ] ) ) {
				$pos = $lt + 1;
				continue;
			}
			$nameEnd = $nameStart + 1;
			while ( $nameEnd < $len && ( ctype_alnum( $html[ $nameEnd ] ) || '-' === $html[ $nameEnd ] ) ) {
				$nameEnd++;
			}
			if ( $nameEnd < $len ) {
				$after = $html[ $nameEnd ];
				if ( '>' !== $after && '/' !== $after && ! ctype_space( $after ) ) {
					$pos = $nameEnd;
					continue;
				}
			}
			$gt = self::findTagEnd( $html, $nameEnd, $len );
			if ( false === $gt ) {
				return null;
			}

			$found = strtolower( substr( $html, $nameStart, $nameEnd - $nameStart ) );
			if ( $found === $target ) {
				$foundClose = false;
				$closeStart = $len;
				$closeEnd   = self::findClosingTagEnd( $html, $target, $gt + 1, $len, false, $foundClose, $closeStart );
				$closePos   = $foundClose ? $closeStart : $closeEnd;
				return array( $lt, $gt + 1, $closePos, $closeEnd );
			}

			// Skip raw-text blocks while searching for <head> / <body>.
			if ( isset( self::RAWTEXT_TAGS[ $found ] ) && ! self::isSelfClosingTag( $html, $lt, $gt ) ) {
				$pos = self::findClosingTagEnd( $html, $found, $gt + 1, $len, false );
			} else {
				$pos = $gt + 1;
			}
		}

		return null;
	}
}

/**
 * Thin adapter unifying WP_HTML_Tag_Processor (WP 6.2+) and SafeScanner's
 * fallback parsed-tag array under one clean API.
 */
final class TagMutator {

	/** @var object|null WP_HTML_Tag_Processor instance */
	private $processor;

	/** @var array|null Parsed tag array when running on fallback scanner */
	private $parsed;

	/** @var bool */
	private $dirty = false;

	/**
	 * @param object|null $processor WP_HTML_Tag_Processor instance or null.
	 * @param array|null  $parsed    Parsed open tag array or null.
	 */
	public function __construct( $processor, ?array $parsed ) {
		$this->processor = $processor;
		$this->parsed    = $parsed;
	}

	public function get( string $name ): ?string {
		if ( null !== $this->processor ) {
			$val = $this->processor->get_attribute( $name );
			if ( null === $val ) {
				return null;
			}
			return true === $val ? '' : (string) $val;
		}
		$key = strtolower( $name );
		if ( ! isset( $this->parsed['attrs'][ $key ] ) ) {
			return null;
		}
		return null === $this->parsed['attrs'][ $key ]['value'] ? '' : $this->parsed['attrs'][ $key ]['value'];
	}

	public function has( string $name ): bool {
		if ( null !== $this->processor ) {
			return null !== $this->processor->get_attribute( $name );
		}
		return isset( $this->parsed['attrs'][ strtolower( $name ) ] );
	}

	/**
	 * Set attribute value. Pass true or null for a boolean attribute.
	 *
	 * @param string           $name  Attribute name.
	 * @param string|bool|null $value Attribute value.
	 */
	public function set( string $name, $value ): void {
		$this->dirty = true;
		if ( null !== $this->processor ) {
			$this->processor->set_attribute( $name, null === $value ? true : $value );
			return;
		}
		$key = strtolower( $name );
		$this->parsed['attrs'][ $key ] = array(
			'name'  => $name,
			'value' => ( null === $value || true === $value ) ? null : (string) $value,
		);
	}

	public function remove( string $name ): void {
		$this->dirty = true;
		if ( null !== $this->processor ) {
			$this->processor->remove_attribute( $name );
			return;
		}
		unset( $this->parsed['attrs'][ strtolower( $name ) ] );
	}

	public function isDirty(): bool {
		return $this->dirty;
	}

	public function getParsed(): array {
		return is_array( $this->parsed ) ? $this->parsed : array();
	}
}
