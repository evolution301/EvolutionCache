<?php
/**
 * Server-layer cache synergy (Hostinger / LiteSpeed / OpenLiteSpeed) and
 * extensibility hooks for external CDN bridges — strictly ZERO outbound HTTP
 * requests (pure HTTP response headers + WordPress actions only).
 *
 * @package FeatherCache
 */

namespace FeatherCache;

defined( 'ABSPATH' ) || exit;

final class ServerBridge {

	const PENDING_FILE = '.ls-purge-pending';

	/**
	 * Detect LiteSpeed / OpenLiteSpeed web server environment.
	 */
	public static function isLiteSpeed(): bool {
		if ( isset( $_SERVER['X-LSCACHE'] ) || isset( $_SERVER['LITESPEED_SERVER_TYPE'] ) ) {
			return true;
		}
		$sw = isset( $_SERVER['SERVER_SOFTWARE'] ) ? (string) $_SERVER['SERVER_SOFTWARE'] : '';
		return '' !== $sw && false !== stripos( $sw, 'litespeed' );
	}

	/**
	 * Deterministic SHA-256 tag for a normalized URL path (no user input in header).
	 */
	public static function pathTag( string $normalizedPath ): string {
		$norm = KeyNormalizer::normalizePathForIndex( $normalizedPath );
		return 'ec_u_' . substr( hash( 'sha256', $norm ), 0, 12 );
	}

	/**
	 * Emit cache-control, diagnostic MISS/REVALIDATED header, and LiteSpeed cache/tag headers
	 * on cache-miss responses rendered by WordPress.
	 */
	public static function emitCacheHeaders( int $ttl, string $normalizedPath, bool $mobile, bool $suppressPublicEdge = false, bool $isRevalidated = false ): void {
		if ( headers_sent() ) {
			return;
		}

		$sett = Options::all();

		if ( ! empty( $sett['serve_header'] ) ) {
			$reval = $isRevalidated || ( defined( 'FEATHERCACHE_REVALIDATE_BYPASS' ) && FEATHERCACHE_REVALIDATE_BYPASS );
			header( 'X-FeatherCache: ' . ( $reval ? 'REVALIDATED' : 'MISS' ) . ' (' . ( $mobile ? 'm' : 'd' ) . ')' );
		}

		$lsOn = ! empty( $sett['litespeed_bridge'] ) && self::isLiteSpeed();

		if ( $suppressPublicEdge || $ttl <= 0 ) {
			header( 'Cache-Control: private, max-age=0, must-revalidate' );
			if ( $lsOn ) {
				header( 'X-LiteSpeed-Cache-Control: no-cache' );
			}
			return;
		}

		$swr = max( 0, (int) $sett['cache_swr'] );
		$cc  = 'public, max-age=0, must-revalidate, s-maxage=' . $ttl;
		if ( $swr > 0 ) {
			$cc .= ', stale-while-revalidate=' . $swr;
		}
		header( 'Cache-Control: ' . $cc );

		$vary = 'Accept-Encoding';
		if ( ! empty( $sett['mobile_cache'] ) ) {
			$vary .= ', User-Agent, Sec-CH-UA-Mobile';
		}
		header( 'Vary: ' . $vary );

		if ( $lsOn ) {
			header( 'X-LiteSpeed-Cache-Control: public, max-age=' . $ttl );
			header( 'X-LiteSpeed-Tag: ec_all, ' . self::pathTag( $normalizedPath ) );
			$lsVary = 'cookie=trp_language';
			if ( ! empty( $sett['mobile_cache'] ) ) {
				$lsVary .= ',ismobile';
			}
			header( 'X-LiteSpeed-Vary: ' . $lsVary );
		}
	}

	/**
	 * Signal LiteSpeed server cache to purge all EvolutionCache-tagged pages.
	 * In CLI/Cron or when headers are already sent, queues a pending marker
	 * flushed on the next HTTP request.
	 */
	public static function purgeAll(): void {
		$sett = Options::all();
		if ( empty( $sett['litespeed_bridge'] ) ) {
			return;
		}

		$isBg = defined( 'WP_CLI' ) || defined( 'DOING_CRON' );
		if ( ! $isBg && ! self::isLiteSpeed() ) {
			return; // Non-LiteSpeed HTTP request: never leave orphaned .ls-purge-pending files.
		}
		if ( $isBg && self::isKnownNonLiteSpeed() ) {
			return; // CLI/Cron on a verified non-LiteSpeed server (Nginx/Apache): skip orphaned pending file.
		}

		if ( ! $isBg && self::isLiteSpeed() && ! headers_sent() ) {
			header( 'X-LiteSpeed-Purge: tag=ec_all', false );
			return;
		}

		self::queuePendingPurge( array( 'tag=ec_all' ) );
	}

	/**
	 * Signal LiteSpeed server cache to purge specific URL tags.
	 *
	 * @param string[] $urls Normalized paths or URLs.
	 */
	public static function purgeUrls( array $urls ): void {
		$sett = Options::all();
		if ( empty( $sett['litespeed_bridge'] ) || empty( $urls ) ) {
			return;
		}

		$tags = array();
		foreach ( $urls as $u ) {
			if ( ! is_string( $u ) || '' === $u ) {
				continue;
			}
			$path   = ( false !== strpos( $u, '://' ) ) ? (string) wp_parse_url( $u, PHP_URL_PATH ) : $u;
			$tags[] = 'tag=' . self::pathTag( '' !== $path ? $path : '/' );
		}
		$tags = array_values( array_unique( $tags ) );
		if ( empty( $tags ) ) {
			return;
		}

		// Collapse oversized tag lists into a single global tag purge.
		if ( count( $tags ) > 40 ) {
			$tags = array( 'tag=ec_all' );
		}

		$isBg = defined( 'WP_CLI' ) || defined( 'DOING_CRON' );
		if ( ! $isBg && ! self::isLiteSpeed() ) {
			return; // Non-LiteSpeed HTTP request: never leave orphaned .ls-purge-pending files.
		}
		if ( $isBg && self::isKnownNonLiteSpeed() ) {
			return; // CLI/Cron on a verified non-LiteSpeed server (Nginx/Apache): skip orphaned pending file.
		}

		if ( ! $isBg && self::isLiteSpeed() && ! headers_sent() ) {
			header( 'X-LiteSpeed-Purge: ' . implode( ',', $tags ), false );
			return;
		}

		self::queuePendingPurge( $tags );
	}

	/**
	 * Flush any pending LiteSpeed purges queued by WP-CLI or WP-Cron on the
	 * next HTTP request (hooked on init priority 1). Also cleans up any orphaned
	 * pending file on verified non-LiteSpeed HTTP servers.
	 */
	public static function maybeFlushPendingPurge(): void {
		if ( defined( 'WP_CLI' ) || defined( 'DOING_CRON' ) ) {
			return;
		}
		$file = CacheStore::root() . self::PENDING_FILE;
		if ( ! self::isLiteSpeed() ) {
			if ( is_file( $file ) ) {
				@unlink( $file );
			}
			return;
		}
		if ( headers_sent() ) {
			return;
		}
		if ( ! is_file( $file ) || 0 === (int) @filesize( $file ) ) {
			return;
		}
		$raw = '';
		$fp  = @fopen( $file, 'c+' );
		if ( ! is_resource( $fp ) ) {
			return;
		}
		if ( @flock( $fp, LOCK_EX ) ) {
			$raw = (string) stream_get_contents( $fp );
			ftruncate( $fp, 0 );
			rewind( $fp );
			fflush( $fp );
			@flock( $fp, LOCK_UN );
		}
		@fclose( $fp );
		if ( '' === trim( $raw ) ) {
			return;
		}
		$lines = array_values( array_unique( array_filter( array_map( 'trim', explode( "\n", $raw ) ) ) ) );
		if ( empty( $lines ) ) {
			return;
		}
		if ( in_array( 'tag=ec_all', $lines, true ) || count( $lines ) > 40 ) {
			header( 'X-LiteSpeed-Purge: tag=ec_all', false );
			return;
		}
		$safe = array();
		foreach ( $lines as $tag ) {
			if ( 1 === preg_match( '/^tag=ec_[a-z0-9_]+$/', $tag ) ) {
				$safe[] = $tag;
			}
		}
		if ( ! empty( $safe ) ) {
			header( 'X-LiteSpeed-Purge: ' . implode( ',', $safe ), false );
		}
	}

	/**
	 * Check whether config.json previously recorded a verified non-LiteSpeed HTTP server (`is_ls === 0`).
	 */
	private static function isKnownNonLiteSpeed(): bool {
		if ( ! class_exists( Dropin::class ) ) {
			return false;
		}
		$cfgFile = Dropin::configPath();
		if ( ! is_readable( $cfgFile ) ) {
			return false;
		}
		$raw = @file_get_contents( $cfgFile );
		if ( ! is_string( $raw ) || '' === $raw ) {
			return false;
		}
		$cfg = json_decode( $raw, true );
		return is_array( $cfg ) && array_key_exists( 'is_ls', $cfg ) && 0 === (int) $cfg['is_ls'];
	}

	/**
	 * Persist pending purge tags atomically for next HTTP request.
	 *
	 * @param string[] $tags
	 */
	private static function queuePendingPurge( array $tags ): void {
		CacheStore::initDirs();
		$file = CacheStore::root() . self::PENDING_FILE;
		$fp   = @fopen( $file, 'c+' );
		if ( ! is_resource( $fp ) ) {
			return;
		}
		if ( @flock( $fp, LOCK_EX ) ) {
			$existing = stream_get_contents( $fp );
			$merged   = array_filter( array_map( 'trim', explode( "\n", (string) $existing ) ) );
			foreach ( $tags as $t ) {
				$merged[] = $t;
			}
			$merged = array_values( array_unique( $merged ) );
			if ( in_array( 'tag=ec_all', $merged, true ) || count( $merged ) > 40 ) {
				$merged = array( 'tag=ec_all' );
			}
			ftruncate( $fp, 0 );
			rewind( $fp );
			fwrite( $fp, implode( "\n", $merged ) . "\n" );
			fflush( $fp );
			@flock( $fp, LOCK_UN );
		}
		@fclose( $fp );
	}
}
