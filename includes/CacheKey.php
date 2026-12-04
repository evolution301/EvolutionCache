<?php
/**
 * Cache key construction (WP context).
 * Delegates all normalization to KeyNormalizer so WP-side writes and
 * advanced-cache.php reads ALWAYS produce identical SHA-256 keys.
 *
 * @package FeatherCache
 */

namespace FeatherCache;

defined( 'ABSPATH' ) || exit;

final class CacheKey {

	/**
	 * Backwards-compatible regex constant representing core ignored params.
	 */
	const IGNORED_PARAMS = '/^(utm_|mtm_|pk_|hsa_|fbclid|fb_action_|fb_source|fb_ref|fbadid|gclid|gclsrc|dclid|gbraid|wbraid|gad_source|gad_campaignid|srsltid|msclkid|ttclid|li_fat_id|epik|twclid|yclid|sclid|mc_cid|mc_eid|_ga|_gl|_gac|_hsenc|_hsmi|_kx|igshid|trk|si|vgo_ee)/i';

	/**
	 * @return array{0:string,1:bool} [normalized cache key, isMobile]
	 */
	public static function build( array $sett ): array {
		$desc = self::buildDetailed( $sett );
		if ( null === $desc ) {
			$scheme = KeyNormalizer::detectScheme( $_SERVER );
			$host   = KeyNormalizer::normalizeHost( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) ?? 'localhost';
			return array( $scheme . '://' . $host . '/', false );
		}
		return array( $desc['key'], (bool) $desc['mobile'] );
	}

	/**
	 * Full cache key descriptor including hash, path, mobile flag, and whether
	 * a language cookie was folded into the cache key (used to suppress s-maxage).
	 *
	 * @return array<string,mixed>|null
	 */
	public static function buildDetailed( array $sett ): ?array {
		$cfg = array(
			'mobile'        => ! empty( $sett['mobile_cache'] ) ? 1 : 0,
			'wl'            => Options::parseLines( (string) ( $sett['query_whitelist'] ?? '' ) ),
			'ign'           => Options::parseLines( (string) ( $sett['query_ignore'] ?? Options::defaultIgnoredParams() ) ),
			'lang_prefixes' => Dropin::detectLangPrefixes(),
			'home_base'     => Dropin::homeBase(),
		);
		$fallbackHost = (string) wp_parse_url( home_url(), PHP_URL_HOST );

		// If is_ssl() is true in WP but HTTPS/XFP not populated in test stubs, ensure https.
		$server = $_SERVER;
		if ( ! isset( $server['HTTPS'] ) && function_exists( 'is_ssl' ) && is_ssl() ) {
			$server['HTTPS'] = 'on';
		}

		return KeyNormalizer::buildDescriptor( $server, $_COOKIE, $cfg, $fallbackHost );
	}

	public static function isMobile(): bool {
		return KeyNormalizer::isMobileRequest( $_SERVER );
	}
}
