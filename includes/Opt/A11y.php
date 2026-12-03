<?php
/**
 * Multilingual WCAG 2.5.3 Accessibility micro-fixes applied to cached HTML.
 *
 * v2.0 upgrades:
 *  - Shielded via SafeScanner so <a> / <button> inside <script> string templates,
 *    <noscript>, <template>, and HTML comments are NEVER mutated.
 *  - Decodes percent-encoded non-ASCII slugs (rawurldecode) so Chinese/Arabic/
 *    Russian URLs never emit `%e6%b2%99...` gibberish.
 *  - WCAG 2.5.3 Label in Name compliant: prepends visible text (`$text: $title`,
 *    or `$text：$title` for CJK) instead of hardcoded English "Read more: ".
 *  - Expanded multilingual generic link lexicon (EN/ZH/FR/ES/DE/RU/AR/PT).
 *  - Labels empty icon-only <a href="..."><svg>...</svg></a> links from href/scheme.
 *  - Adds aria-hidden="true" to decorative <svg> inside labelled links/buttons.
 *  - Ensures rel="noopener" on target="_blank" links.
 *
 * @package FeatherCache
 */

namespace FeatherCache\Opt;

use FeatherCache\Html\SafeScanner;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\\FeatherCache\\Html\\SafeScanner' ) ) {
	require_once dirname( __DIR__ ) . '/Html/SafeScanner.php';
}

final class A11y {

	/** Multilingual generic link texts (lowercased, exact match after trimming). */
	const GENERIC_TEXTS = array(
		// English
		'read more', 'read the rest', 'continue reading', 'learn more',
		'more', 'more info', 'more information', 'details', 'view more',
		'view details', 'see more', 'click here', 'here', 'this page', 'link',
		// Chinese
		'阅读更多', '查看更多', '了解更多', '查看详情', '详情', '更多', '继续阅读',
		// French
		'en savoir plus', 'lire la suite', 'voir plus', 'plus d\'infos', 'détails',
		// Spanish
		'leer más', 'ver más', 'más información', 'saber más', 'detalles', 'más',
		// German
		'mehr erfahren', 'weiterlesen', 'mehr', 'details anzeigen',
		// Russian
		'подробнее', 'читать далее', 'узнать больше', 'детали', 'больше',
		// Arabic
		'اقرأ المزيد', 'عرض المزيد', 'المزيد', 'التفاصيل', 'اعرف المزيد',
		// Portuguese
		'saiba mais', 'leia mais', 'ver mais', 'mais informações', 'detalhes',
	);

	public static function process( string $html, array $sett ): string {
		if ( isset( $sett['a11y_fix'] ) && empty( $sett['a11y_fix'] ) ) {
			return $html;
		}

		// Shield raw-text blocks EXCEPT <svg> so we can inspect <svg> inside <a>/<button>.
		$shieldWithoutSvg = array( 'script', 'style', 'noscript', 'template', 'textarea', 'pre' );

		// 1. Process <a> elements (generic links, empty icon links, decorative SVG, target=_blank rel=noopener).
		if ( false !== stripos( $html, '<a' ) ) {
			$html = SafeScanner::replaceTagBlocks(
				$html,
				'a',
				function ( string $openTag, string $inner, string $full ) {
					return self::processLink( $openTag, $inner, $full );
				},
				$shieldWithoutSvg,
				false
			);
		}

		// 2. Ensure decorative <svg> inside labelled <button> elements carry aria-hidden="true".
		if ( false !== stripos( $html, '<button' ) && false !== stripos( $html, '<svg' ) ) {
			$html = SafeScanner::replaceTagBlocks(
				$html,
				'button',
				function ( string $openTag, string $inner, string $full ) {
					if ( false === stripos( $inner, '<svg' ) ) {
						return $full;
					}
					$parsed   = SafeScanner::parseOpenTag( $openTag );
					$hasLabel = isset( $parsed['attrs']['aria-label'] ) || isset( $parsed['attrs']['aria-labelledby'] );
					$text     = self::visibleText( $inner );
					if ( ! $hasLabel && '' === $text ) {
						return $full; // Button's only accessible name may live inside <svg><title>.
					}
					$newInner = self::hideDecorativeSvgs( $inner );
					return ( $newInner !== $inner ) ? ( $openTag . $newInner . '</button>' ) : $full;
				},
				$shieldWithoutSvg,
				false
			);
		}

		return $html;
	}

	private static function processLink( string $openTag, string $inner, string $full ): string {
		$parsed  = SafeScanner::parseOpenTag( $openTag );
		$changed = false;

		// A. Security & Best Practices: ensure rel="noopener" on target="_blank".
		$target = strtolower( trim( (string) ( $parsed['attrs']['target']['value'] ?? '' ) ) );
		if ( '_blank' === $target ) {
			$rel = trim( (string) ( $parsed['attrs']['rel']['value'] ?? '' ) );
			if ( ! preg_match( '/\bnoopener\b/i', $rel ) ) {
				$parsed['attrs']['rel'] = array(
					'name'  => 'rel',
					'value' => trim( $rel . ' noopener' ),
				);
				$changed = true;
			}
		}

		$hasAriaLabel  = isset( $parsed['attrs']['aria-label'] ) || isset( $parsed['attrs']['aria-labelledby'] );
		$isAriaHidden  = isset( $parsed['attrs']['aria-hidden'] ) && 'true' === strtolower( trim( (string) ( $parsed['attrs']['aria-hidden']['value'] ?? '' ) ) );
		$visible       = self::visibleText( $inner );
		$href          = trim( (string) ( $parsed['attrs']['href']['value'] ?? '' ) );

		// B. Accessible name for generic text links (WCAG 2.5.3 Label in Name) OR empty icon-only links.
		if ( ! $hasAriaLabel && ! $isAriaHidden && '' !== $href ) {
			if ( '' !== $visible ) {
				$lower = function_exists( 'mb_strtolower' ) ? mb_strtolower( $visible, 'UTF-8' ) : strtolower( $visible );
				if ( in_array( $lower, self::GENERIC_TEXTS, true ) ) {
					$title = self::titleFromHref( $href );
					if ( '' !== $title ) {
						$isCjk = (bool) preg_match( '/[\x{4e00}-\x{9fff}\x{3040}-\x{30ff}]/u', $visible );
						$sep   = $isCjk ? '：' : ': ';
						// WCAG 2.5.3: accessible name begins with the exact visible text!
						$parsed['attrs']['aria-label'] = array(
							'name'  => 'aria-label',
							'value' => $visible . $sep . $title,
						);
						$hasAriaLabel = true;
						$changed      = true;
					}
				}
			} elseif ( false === stripos( $inner, '<img' ) && ( false !== stripos( $inner, '<svg' ) || false !== stripos( $inner, '<i' ) || false !== stripos( $inner, '<span' ) ) ) {
				// Empty icon-only link (no visible text and no <img> alt): derive label from href/scheme.
				$titleAttr = trim( (string) ( $parsed['attrs']['title']['value'] ?? '' ) );
				if ( '' === $titleAttr ) {
					$derived = self::iconLabelFromHref( $href );
					if ( '' !== $derived ) {
						$parsed['attrs']['aria-label'] = array(
							'name'  => 'aria-label',
							'value' => $derived,
						);
						$hasAriaLabel = true;
						$changed      = true;
					}
				}
			}
		}

		// C. Mark decorative <svg> inside labelled links as aria-hidden="true".
		$newInner = $inner;
		if ( ( '' !== $visible || $hasAriaLabel ) && false !== stripos( $inner, '<svg' ) ) {
			$newInner = self::hideDecorativeSvgs( $inner );
		}

		if ( ! $changed && $newInner === $inner ) {
			return $full;
		}

		$newOpen = $changed ? SafeScanner::buildOpenTag( $parsed ) : $openTag;
		return $newOpen . $newInner . '</a>';
	}

	private static function visibleText( string $inner ): string {
		// Strip <svg>...</svg> first so inner <title> doesn't masquerade as visible text.
		$clean = (string) preg_replace( '#<svg\b[^>]*>.*?</svg>#is', ' ', $inner );
		$clean = (string) preg_replace( '/<[^>]*>/', ' ', $clean );
		$clean = html_entity_decode( (string) preg_replace( '/\s+/', ' ', $clean ), ENT_QUOTES, 'UTF-8' );
		return trim( $clean );
	}

	private static function hideDecorativeSvgs( string $inner ): string {
		return SafeScanner::replaceOpenTags(
			$inner,
			array( 'svg' ),
			function ( string $svgOpen ) {
				$sp = SafeScanner::parseOpenTag( $svgOpen );
				if ( isset( $sp['attrs']['aria-hidden'] ) || isset( $sp['attrs']['aria-label'] ) || isset( $sp['attrs']['aria-labelledby'] ) ) {
					return $svgOpen;
				}
				if ( isset( $sp['attrs']['role']['value'] ) && 'img' === strtolower( trim( (string) $sp['attrs']['role']['value'] ) ) ) {
					return $svgOpen;
				}
				$sp['attrs']['aria-hidden'] = array( 'name' => 'aria-hidden', 'value' => 'true' );
				return SafeScanner::buildOpenTag( $sp );
			},
			array()
		);
	}

	/**
	 * Convert a URL slug into a readable title, decoding percent-encoded UTF-8
	 * characters (Chinese / Arabic / Russian / accented Latin).
	 */
	private static function titleFromHref( string $href ): string {
		if ( 0 === stripos( $href, '#' ) || 0 === stripos( $href, 'javascript:' ) || 0 === stripos( $href, 'mailto:' ) || 0 === stripos( $href, 'tel:' ) ) {
			return '';
		}
		$path = rawurldecode( (string) parse_url( $href, PHP_URL_PATH ) );
		$slug = basename( trim( $path, '/' ) );
		if ( '' === $slug || false !== strpos( $slug, '.' ) ) {
			return '';
		}
		$slug  = (string) preg_replace( '/^\d+-/', '', $slug );
		$words = trim( (string) preg_replace( '/[-_]+/', ' ', $slug ) );
		if ( '' === $words ) {
			return '';
		}

		// Preserve non-Latin scripts (Chinese/Arabic/etc.) without mangling case.
		if ( preg_match( '/[\x{4e00}-\x{9fff}\x{0600}-\x{06ff}\x{3040}-\x{30ff}]/u', $words ) ) {
			return $words;
		}
		return function_exists( 'mb_convert_case' )
			? mb_convert_case( $words, MB_CASE_TITLE, 'UTF-8' )
			: ucwords( strtolower( $words ) );
	}

	/**
	 * Derive a clean aria-label for icon-only links (<a href="..."><svg/></a>).
	 */
	private static function iconLabelFromHref( string $href ): string {
		if ( 0 === stripos( $href, 'tel:' ) ) {
			return 'Call ' . trim( substr( $href, 4 ) );
		}
		if ( 0 === stripos( $href, 'mailto:' ) ) {
			$addr = strtok( trim( substr( $href, 7 ) ), '?' );
			return 'Email ' . ( $addr ?: '' );
		}
		$host = strtolower( (string) parse_url( $href, PHP_URL_HOST ) );
		$map  = array(
			'wa.me'           => 'WhatsApp',
			'api.whatsapp.com' => 'WhatsApp',
			'facebook.com'    => 'Facebook',
			'instagram.com'   => 'Instagram',
			'linkedin.com'    => 'LinkedIn',
			'youtube.com'     => 'YouTube',
			'youtu.be'        => 'YouTube',
			'x.com'           => 'X',
			'twitter.com'     => 'Twitter',
			'pinterest.com'   => 'Pinterest',
			'tiktok.com'      => 'TikTok',
		);
		foreach ( $map as $domain => $label ) {
			if ( $host === $domain || ( strlen( $host ) > strlen( $domain ) && substr( $host, -strlen( $domain ) - 1 ) === '.' . $domain ) ) {
				return $label;
			}
		}
		$slugTitle = self::titleFromHref( $href );
		if ( '' !== $slugTitle ) {
			return $slugTitle;
		}
		if ( '/' === $href ) {
			return 'Home';
		}
		return '';
	}
}
