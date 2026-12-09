<?php
/**
 * File-based cache storage (v2.0 pure-body separated sidecar architecture).
 *
 * All filesystem paths are strictly derived from SHA-256 hashes or validated
 * basenames — no user input ever reaches a filesystem path.
 *
 * Page entry layout under wp-content/cache/feathercache/{d|m}/{h0..1}/:
 *   <sha256>.html       — pure HTML body (no JSON/NUL header)
 *   <sha256>.html.gz    — pre-compressed Gzip level 9 body
 *   <sha256>.html.br    — pre-compressed Brotli level 9 body (when ext-brotli exists)
 *   <sha256>.meta.json  — ~200B metadata (written LAST so readers never see half-writes)
 *
 * @package FeatherCache
 */

namespace FeatherCache;

defined( 'ABSPATH' ) || exit;

final class CacheStore {

	/** @var string|null Track initialized root to avoid repeated stat storms per request. */
	private static $initedRoot = null;

	public static function root(): string {
		return FEATHERCACHE_CACHE_DIR;
	}

	/**
	 * Create cache directories with defense-in-depth .htaccess + index.php guards.
	 * Root and private subdirs deny direct web access; assets/ grants public access
	 * with 1-year immutable Cache-Control headers.
	 */
	public static function initDirs( bool $force = false ): void {
		$root = self::root();
		if ( ! $force && self::$initedRoot === $root && is_dir( $root . 'd' ) && is_dir( $root . 'assets' ) ) {
			return;
		}

		if ( ! is_dir( $root ) ) {
			wp_mkdir_p( $root );
		}

		$deny = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n";

		$assetsHtaccess = "<IfModule mod_authz_core.c>\nRequire all granted\n</IfModule>\n"
			. "<IfModule !mod_authz_core.c>\nOrder allow,deny\nAllow from all\n</IfModule>\n"
			. "<FilesMatch \"^\\.\">\n"
			. "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n"
			. "<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n"
			. "</FilesMatch>\n"
			. "<IfModule mod_mime.c>\nAddType image/webp .webp\nAddType image/avif .avif\nAddType font/woff2 .woff2\n</IfModule>\n"
			. "<IfModule mod_headers.c>\nHeader set Cache-Control \"public, max-age=31536000, immutable\"\n</IfModule>\n"
			. "<IfModule mod_expires.c>\nExpiresActive On\nExpiresDefault \"access plus 1 year\"\n</IfModule>\n";

		$silence = "<?php // Silence is golden.\n";

		if ( is_dir( $root ) ) {
			if ( ! file_exists( $root . 'index.php' ) ) {
				@file_put_contents( $root . 'index.php', $silence );
			}
			if ( ! file_exists( $root . '.htaccess' ) ) {
				@file_put_contents( $root . '.htaccess', $deny );
			}
		}

		foreach ( array( 'd', 'm', 'locks', 'index', 'critical' ) as $sub ) {
			$dir = $root . $sub;
			if ( ! is_dir( $dir ) ) {
				wp_mkdir_p( $dir );
			}
			if ( is_dir( $dir ) ) {
				if ( ! file_exists( $dir . '/index.php' ) ) {
					@file_put_contents( $dir . '/index.php', $silence );
				}
				if ( ! file_exists( $dir . '/.htaccess' ) ) {
					@file_put_contents( $dir . '/.htaccess', $deny );
				}
			}
		}

		$assets = $root . 'assets';
		if ( ! is_dir( $assets ) ) {
			wp_mkdir_p( $assets );
		}
		if ( is_dir( $assets ) ) {
			if ( ! file_exists( $assets . '/index.php' ) ) {
				@file_put_contents( $assets . '/index.php', $silence );
			}
			// Always upgrade assets/.htaccess if it lacks immutable Cache-Control or dotfile deny.
			$existing = file_exists( $assets . '/.htaccess' ) ? (string) @file_get_contents( $assets . '/.htaccess' ) : '';
			if ( false === strpos( $existing, 'immutable' ) || false === strpos( $existing, 'FilesMatch' ) ) {
				@file_put_contents( $assets . '/.htaccess', $assetsHtaccess );
			}
		}

		self::$initedRoot = $root;
	}

	/**
	 * Atomic pure-body page write: .html -> .html.gz (lvl 9) -> .html.br (lvl 9) -> .meta.json (LAST).
	 *
	 * @param string              $key         Normalized cache key.
	 * @param string              $html        Optimized HTML document.
	 * @param int                 $ttl         Fresh TTL in seconds.
	 * @param bool                $mobile      True for mobile view (m/), false for desktop/shared (d/).
	 * @param string              $contentType Content-Type header value.
	 * @param array<string,mixed> $extraMeta   Optional metadata: preload_links (string[]), url (string), trp_cookie (bool).
	 */
	public static function writePage(
		string $key,
		string $html,
		int $ttl,
		bool $mobile,
		string $contentType = 'text/html; charset=UTF-8',
		array $extraMeta = array()
	): bool {
		self::initDirs();

		$hash = self::hashOf( $key );
		$dir  = self::pageDirByHash( $mobile, $hash );
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return false;
		}

		$sett = Options::all();
		$base = $dir . $hash;

		// 1. Write pure HTML body first.
		$htmlPath = $base . '.html';
		if ( ! self::atomicWrite( $htmlPath, $html ) ) {
			return false;
		}
		$htmlMtime = (int) @filemtime( $htmlPath );
		if ( $htmlMtime <= 0 ) {
			$htmlMtime = time();
		}

		// 2. Write Gzip level 9 sidecar (ensure mtime >= .html mtime).
		$gzPath = $base . '.html.gz';
		$gzLen  = 0;
		if ( ! empty( $sett['gzip'] ) && function_exists( 'gzencode' ) ) {
			$gz = @gzencode( $html, 9 );
			if ( is_string( $gz ) && '' !== $gz && self::atomicWrite( $gzPath, $gz ) ) {
				$gzLen = strlen( $gz );
				if ( (int) @filemtime( $gzPath ) < $htmlMtime ) {
					@touch( $gzPath, $htmlMtime );
				}
			}
		} elseif ( is_file( $gzPath ) ) {
			@unlink( $gzPath );
		}

		// 3. Write Brotli level 9 sidecar when ext-brotli is available.
		$brPath = $base . '.html.br';
		$brLen  = 0;
		if ( ! empty( $sett['brotli'] ) && function_exists( 'brotli_compress' ) ) {
			$mode = defined( 'BROTLI_TEXT' ) ? (int) constant( 'BROTLI_TEXT' ) : 1;
			$br   = @brotli_compress( $html, 9, $mode );
			if ( is_string( $br ) && '' !== $br && self::atomicWrite( $brPath, $br ) ) {
				$brLen = strlen( $br );
				if ( (int) @filemtime( $brPath ) < $htmlMtime ) {
					@touch( $brPath, $htmlMtime );
				}
			}
		} elseif ( is_file( $brPath ) ) {
			@unlink( $brPath );
		}

		// Sanitize optional Early Hints Link header values (prevent CRLF injection).
		$preloadLinks = array();
		if ( ! empty( $extraMeta['preload_links'] ) && is_array( $extraMeta['preload_links'] ) ) {
			foreach ( $extraMeta['preload_links'] as $link ) {
				if ( ! is_string( $link ) ) {
					continue;
				}
				$clean = trim( str_replace( array( "\r", "\n", "\x00" ), '', $link ) );
				if ( '' !== $clean && 0 === strpos( $clean, '<' ) ) {
					$preloadLinks[] = substr( $clean, 0, 512 );
					if ( count( $preloadLinks ) >= 6 ) {
						break;
					}
				}
			}
		}

		$urlPath = '';
		if ( isset( $extraMeta['url'] ) && is_string( $extraMeta['url'] ) && '' !== $extraMeta['url'] ) {
			$rawPath = ( false !== strpos( $extraMeta['url'], '://' ) )
				? (string) wp_parse_url( $extraMeta['url'], PHP_URL_PATH )
				: $extraMeta['url'];
			$urlPath = '' !== $rawPath ? $rawPath : '/';
		} else {
			$parsed  = wp_parse_url( $key );
			$urlPath = ( is_array( $parsed ) && isset( $parsed['path'] ) && '' !== $parsed['path'] ) ? (string) $parsed['path'] : '/';
		}

		// 4. Write metadata JSON LAST so concurrent readers never observe missing body files.
		$now        = time();
		$clampedTtl = max( 60, $ttl );
		$meta       = array(
			'v'             => 3,
			't'             => $now,
			'ttl'           => $clampedTtl,
			'exp'           => $now + $clampedTtl,
			'swr'           => max( 0, (int) $sett['cache_swr'] ),
			'g'             => Dropin::currentGeneration(),
			'ct'            => substr( str_replace( array( "\r", "\n" ), '', $contentType ), 0, 100 ),
			'etag'          => 'W/"' . substr( hash( 'sha256', $html ), 0, 16 ) . '"',
			'len'           => strlen( $html ),
			'gz_len'        => $gzLen,
			'br_len'        => $brLen,
			'url'           => substr( $urlPath, 0, 512 ),
			'trp_cookie'    => ! empty( $extraMeta['trp_cookie'] ),
			'preload_links' => $preloadLinks,
		);

		$metaJson = wp_json_encode( $meta );
		if ( ! is_string( $metaJson ) || ! self::atomicWrite( $base . '.meta.json', $metaJson ) ) {
			return false;
		}

		if ( class_exists( PurgeIndex::class ) ) {
			PurgeIndex::record( $urlPath, $hash, $mobile );
		}

		return true;
	}

	/**
	 * Delete a single cached page (all body + meta sidecars) by SHA-256 hash.
	 * Returns number of deleted files.
	 */
	public static function deletePageByHash( string $hash, bool $mobile ): int {
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/', $hash ) ) {
			return 0;
		}
		$base    = self::pageDirByHash( $mobile, $hash ) . $hash;
		$deleted = 0;
		foreach ( array( '.meta.json', '.html', '.html.gz', '.html.br' ) as $suffix ) {
			$f = $base . $suffix;
			if ( is_file( $f ) && @unlink( $f ) ) {
				$deleted++;
			}
		}
		return $deleted;
	}

	/**
	 * Soft-invalidate a cached page by setting "soft": true in .meta.json so the
	 * next request serves STALE immediately and triggers async SWR rebuild.
	 */
	public static function softInvalidateByHash( string $hash, bool $mobile ): bool {
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/', $hash ) ) {
			return false;
		}
		$metaFile = self::pageDirByHash( $mobile, $hash ) . $hash . '.meta.json';
		if ( ! is_file( $metaFile ) ) {
			return false;
		}
		$raw = @file_get_contents( $metaFile );
		if ( ! is_string( $raw ) || '' === $raw ) {
			return false;
		}
		$meta = json_decode( $raw, true );
		if ( ! is_array( $meta ) ) {
			return false;
		}
		$meta['exp']  = time() - 1;
		$meta['soft'] = true;
		$encoded      = wp_json_encode( $meta );
		return is_string( $encoded ) && self::atomicWrite( $metaFile, $encoded );
	}

	/**
	 * Soft-expire all cached pages in d/ and m/ by setting exp = time() - 1 (and soft = true)
	 * in .meta.json while keeping .html/.html.gz/.html.br intact on disk so visitors receive
	 * zero-downtime SWR hits and stats()['pages'] never drops to 0 during background refresh.
	 *
	 * Never bumps drop-in generation, deletes page body files, or resets warmer cursor.
	 */
	public static function softFlushAll(): int {
		$now     = time();
		$expired = 0;

		foreach ( array( 'd', 'm' ) as $view ) {
			$dir = self::root() . $view;
			if ( ! is_dir( $dir ) ) {
				continue;
			}
			try {
				$it = new \RecursiveIteratorIterator(
					new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS )
				);
				foreach ( $it as $f ) {
					if ( ! $f->isFile() || $f->isLink() ) {
						continue;
					}
					$base = $f->getFilename();
					if ( strlen( $base ) <= 10 || '.' === $base[0] || '.meta.json' !== substr( $base, -10 ) ) {
						continue;
					}
					$metaPath = $f->getPathname();
					$raw      = @file_get_contents( $metaPath );
					if ( ! is_string( $raw ) || '' === $raw ) {
						continue;
					}
					$meta = json_decode( $raw, true );
					if ( ! is_array( $meta ) ) {
						continue;
					}
					$curExp = isset( $meta['exp'] )
						? (int) $meta['exp']
						: ( (int) ( $meta['t'] ?? 0 ) + max( 60, (int) ( $meta['ttl'] ?? 3600 ) ) );
					if ( $curExp >= $now ) {
						$meta['exp']  = $now - 1;
						$meta['soft'] = true;
						$encoded      = wp_json_encode( $meta );
						if ( is_string( $encoded ) && self::atomicWrite( $metaPath, $encoded ) ) {
							$expired++;
						}
					}
				}
			} catch ( \Throwable $e ) { // phpcs:ignore
				continue;
			}
		}

		if ( class_exists( ServerBridge::class ) ) {
			ServerBridge::purgeAll();
		}

		return $expired;
	}

	/**
	 * Read page metadata JSON for a given key (used by Warmer to skip fresh URLs).
	 *
	 * @return array<string,mixed>|null
	 */
	public static function readMeta( bool $mobile, string $key ): ?array {
		$file = self::metaPath( $mobile, $key );
		if ( ! is_readable( $file ) ) {
			return null;
		}
		$raw = @file_get_contents( $file );
		if ( ! is_string( $raw ) || '' === $raw ) {
			return null;
		}
		$decoded = json_decode( $raw, true );
		return is_array( $decoded ) ? $decoded : null;
	}

	public static function pagePath( bool $mobile, string $key, bool $gz = false ): string {
		$h = self::hashOf( $key );
		return self::pageDirByHash( $mobile, $h ) . $h . ( $gz ? '.html.gz' : '.html' );
	}

	public static function metaPath( bool $mobile, string $key ): string {
		$h = self::hashOf( $key );
		return self::pageDirByHash( $mobile, $h ) . $h . '.meta.json';
	}

	public static function brotliPath( bool $mobile, string $key ): string {
		$h = self::hashOf( $key );
		return self::pageDirByHash( $mobile, $h ) . $h . '.html.br';
	}

	private static function pageDirByHash( bool $mobile, string $hash ): string {
		return self::root() . ( $mobile ? 'm' : 'd' ) . '/' . substr( $hash, 0, 2 ) . '/';
	}

	private static function hashOf( string $key ): string {
		return hash( 'sha256', $key );
	}

	/**
	 * Atomic write (unique tmp file + rename). Always cleans up temp file on failure.
	 */
	public static function atomicWrite( string $path, string $data ): bool {
		$pid = function_exists( 'getmypid' ) ? (string) getmypid() : '0';
		$tmp = $path . '.' . $pid . '.' . str_replace( '.', '', uniqid( '', true ) ) . '.tmp';
		if ( false === @file_put_contents( $tmp, $data, LOCK_EX ) ) {
			@unlink( $tmp );
			return false;
		}
		if ( ! @rename( $tmp, $path ) ) {
			@unlink( $tmp );
			return false;
		}
		return true;
	}

	/**
	 * Non-blocking single-flight lock stored under locks/<sha256>.lock.
	 *
	 * @return resource|null Lock handle on success, null if already locked.
	 */
	public static function acquireLock( string $name, int $staleSeconds = 60 ) {
		self::initDirs();
		$file = self::root() . 'locks/' . hash( 'sha256', $name ) . '.lock';
		$fp   = @fopen( $file, 'c+' );
		if ( ! is_resource( $fp ) ) {
			return null;
		}
		if ( ! @flock( $fp, LOCK_EX | LOCK_NB ) ) {
			@fclose( $fp );
			return null;
		}
		$ts = trim( (string) stream_get_contents( $fp ) );
		// Refresh lock timestamp.
		ftruncate( $fp, 0 );
		rewind( $fp );
		fwrite( $fp, (string) time() );
		fflush( $fp );
		return $fp;
	}

	/**
	 * Release a lock previously obtained from acquireLock().
	 *
	 * @param mixed $handle
	 */
	public static function releaseLock( $handle ): void {
		if ( is_resource( $handle ) ) {
			@flock( $handle, LOCK_UN );
			@fclose( $handle );
		}
	}

	/**
	 * Hard flush of all cached pages and purge indices (preserves locks/ for active flock safety).
	 * Optionally clears assets/ when $includeAssets is true.
	 *
	 * @param bool      $includeAssets Also delete generated assets/ and image queue metadata.
	 * @param bool|null $rewarm        Whether to request autonomous background re-warming after flush.
	 */
	public static function flush( bool $includeAssets = false, ?bool $rewarm = null ): void {
		self::rrmdir( self::root() . 'd' );
		self::rrmdir( self::root() . 'm' );
		self::rrmdir( self::root() . 'index' );
		if ( $includeAssets ) {
			self::rrmdir( self::root() . 'assets' );
			@unlink( self::root() . '.img-queue.json' );
			@unlink( self::root() . '.img-dims.json' );
			if ( class_exists( '\\FeatherCache\\Opt\\ImageQueue' ) && method_exists( Opt\ImageQueue::class, 'resetRuntimeCache' ) ) {
				Opt\ImageQueue::resetRuntimeCache();
			}
		}
		self::initDirs( true );
		update_option( 'feathercache_last_flush', time(), false );
		if ( class_exists( Dropin::class ) ) {
			Dropin::bumpGeneration();
		}
		if ( class_exists( ServerBridge::class ) ) {
			ServerBridge::purgeAll();
		}
		if ( function_exists( 'do_action' ) ) {
			do_action( 'evolutioncache_after_flush', $includeAssets );
		}

		$shouldRewarm = ( null === $rewarm )
			? ( ! defined( 'WP_UNINSTALL_PLUGIN' ) && ( 'cli' !== PHP_SAPI || defined( 'WP_CLI' ) ) )
			: (bool) $rewarm;
		if ( $shouldRewarm && ! defined( 'WP_UNINSTALL_PLUGIN' ) && class_exists( Warmer::class ) ) {
			Warmer::requestWarm( 0, true );
		}
	}

	/**
	 * Hourly GC: remove expired page files (beyond TTL + SWR grace), stale locks,
	 * and 30-day untouched public assets. NEVER deletes dotfiles (.htaccess, .opc-*).
	 */
	public static function gc(): void {
		$sett  = Options::all();
		$ttl   = (int) $sett['cache_ttl'];
		$swr   = (int) $sett['cache_swr'];
		$limit = max( $ttl + $swr, $ttl * 2 );
		$now   = time();

		foreach ( array( 'd', 'm' ) as $view ) {
			$dir = self::root() . $view;
			if ( ! is_dir( $dir ) ) {
				continue;
			}
			$count = 0;
			try {
				$it = new \RecursiveIteratorIterator(
					new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS )
				);
				foreach ( $it as $f ) {
					if ( $count > 2000 ) {
						break;
					}
					if ( ! $f->isFile() ) {
						continue;
					}
					$base = $f->getFilename();
					if ( '' === $base || '.' === $base[0] || 'index.php' === $base ) {
						continue;
					}
					if ( ( $now - $f->getMTime() ) > $limit ) {
						@unlink( $f->getPathname() );
						$count++;
					}
				}
			} catch ( \Throwable $e ) { // phpcs:ignore
				continue;
			}
		}

		// Clean stale lock files older than 5 minutes (skip any actively locked file).
		$locksDir = self::root() . 'locks';
		if ( is_dir( $locksDir ) ) {
			foreach ( (array) glob( $locksDir . '/*.lock' ) as $lf ) {
				if ( is_string( $lf ) && is_file( $lf ) && ( $now - (int) @filemtime( $lf ) ) > 300 ) {
					$fh = @fopen( $lf, 'c+' );
					if ( is_resource( $fh ) ) {
						$locked = @flock( $fh, LOCK_EX | LOCK_NB );
						if ( $locked ) {
							clearstatcache( true, $lf );
							$stale = is_file( $lf ) && ( $now - (int) @filemtime( $lf ) ) > 300;
							if ( $stale && ! @unlink( $lf ) ) {
								// Windows forbids unlinking an open file handle: release & close first, then unlink.
								@flock( $fh, LOCK_UN );
								@fclose( $fh );
								$fh = null;
								@unlink( $lf );
							}
						}
						if ( is_resource( $fh ) ) {
							if ( $locked ) {
								@flock( $fh, LOCK_UN );
							}
							@fclose( $fh );
						}
					}
				}
			}
		}

		// Public asset copies: GC only if untouched for 30 days, strictly skipping dotfiles & index.php.
		$assets = self::root() . 'assets';
		if ( is_dir( $assets ) ) {
			$assetMaxAge = max( 2592000, $limit );
			try {
				$it = new \RecursiveIteratorIterator(
					new \RecursiveDirectoryIterator( $assets, \FilesystemIterator::SKIP_DOTS )
				);
				foreach ( $it as $f ) {
					if ( ! $f->isFile() ) {
						continue;
					}
					$base = $f->getFilename();
					if ( '' === $base || '.' === $base[0] || 'index.php' === $base ) {
						continue;
					}
					if ( ( $now - $f->getMTime() ) > $assetMaxAge ) {
						@unlink( $f->getPathname() );
					}
				}
			} catch ( \Throwable $e ) { // phpcs:ignore
				// Best effort.
			}
		}
	}

	/**
	 * Recursively delete inside cache root only (realpath containment).
	 */
	private static function rrmdir( string $dir ): void {
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return;
		}
		$rootReal = realpath( self::root() );
		$dirReal  = realpath( $dir );
		if ( false === $rootReal || false === $dirReal
			|| 0 !== strpos( $dirReal . DIRECTORY_SEPARATOR, $rootReal . DIRECTORY_SEPARATOR )
			|| $dirReal === $rootReal ) {
			return;
		}
		try {
			$it = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $dirReal, \FilesystemIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::CHILD_FIRST
			);
			foreach ( $it as $f ) {
				if ( $f->isDir() ) {
					@rmdir( $f->getPathname() );
				} else {
					@unlink( $f->getPathname() );
				}
			}
			@rmdir( $dirReal );
		} catch ( \Throwable $e ) { // phpcs:ignore
			// Fail-open.
		}
	}

	/**
	 * Map a same-site asset URL to a verified local file path.
	 *
	 * Supports:
	 *  - evolutioncache_url_to_path filter
	 *  - custom_path_aliases (e.g. WP Hide rewritten prefixes: "/assets/ => /wp-content/")
	 *  - Dynamic theme/plugin/content URIs (custom WP_CONTENT_DIR safe)
	 *  - rawurldecode() for percent-encoded filenames
	 *  - Strict realpath containment within ABSPATH or WP_CONTENT_DIR
	 */
	public static function urlToPath( string $url ): ?string {
		$url = trim( $url );
		if ( '' === $url ) {
			return null;
		}

		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'evolutioncache_url_to_path', null, $url );
			if ( is_string( $filtered ) && '' !== $filtered ) {
				return self::verifyContainedFile( $filtered );
			}
		}

		// Protocol-relative URL support.
		if ( 0 === strpos( $url, '//' ) ) {
			$url = 'https:' . $url;
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['path'] ) ) {
			return null;
		}

		$host     = isset( $parts['host'] ) ? strtolower( (string) $parts['host'] ) : '';
		$homeUrl  = class_exists( Dropin::class ) ? Dropin::canonicalHomeUrl( '/' ) : home_url();
		$homeHost = strtolower( (string) wp_parse_url( $homeUrl, PHP_URL_HOST ) );
		if ( '' !== $host && '' !== $homeHost && $host !== $homeHost ) {
			return null; // External asset.
		}

		$path = rawurldecode( (string) $parts['path'] );
		if ( '' === $path || false !== strpos( $path, "\x00" ) || false !== strpos( $path, '..' ) ) {
			return null;
		}
		if ( '/' !== $path[0] ) {
			$path = '/' . $path;
		}

		// 1. User-configured path aliases (e.g. WP Hide: "/assets/ => /wp-content/").
		$sett    = Options::all();
		$aliases = Options::parseLines( (string) ( $sett['custom_path_aliases'] ?? '' ) );
		foreach ( $aliases as $line ) {
			$arrow = strpos( $line, '=>' );
			if ( false === $arrow ) {
				continue;
			}
			$from = '/' . ltrim( trim( substr( $line, 0, $arrow ) ), '/' );
			$to   = trim( substr( $line, $arrow + 2 ) );
			if ( '' === $from || '' === $to ) {
				continue;
			}
			if ( 0 === strpos( $path, $from ) ) {
				$rest = substr( $path, strlen( $from ) );
				if ( 0 === strpos( $to, '/' ) && is_dir( $to ) ) {
					$hit = self::verifyContainedFile( rtrim( $to, '/\\' ) . '/' . ltrim( $rest, '/' ) );
					if ( null !== $hit ) {
						return $hit;
					}
				} else {
					$path = '/' . ltrim( rtrim( $to, '/' ) . '/' . ltrim( $rest, '/' ), '/' );
				}
				break;
			}
		}

		// 2. Dynamic WordPress URI -> directory mappings (handles custom WP_CONTENT_DIR & WP Hide).
		$uriMap = array();
		if ( function_exists( 'get_stylesheet_directory_uri' ) && function_exists( 'get_stylesheet_directory' ) ) {
			$uriMap[ (string) wp_parse_url( get_stylesheet_directory_uri(), PHP_URL_PATH ) ] = get_stylesheet_directory();
		}
		if ( function_exists( 'get_template_directory_uri' ) && function_exists( 'get_template_directory' ) ) {
			$uriMap[ (string) wp_parse_url( get_template_directory_uri(), PHP_URL_PATH ) ] = get_template_directory();
		}
		if ( function_exists( 'plugins_url' ) && defined( 'WP_PLUGIN_DIR' ) ) {
			$uriMap[ (string) wp_parse_url( plugins_url(), PHP_URL_PATH ) ] = WP_PLUGIN_DIR;
		}
		if ( function_exists( 'includes_url' ) ) {
			$wpincDir = defined( 'WPINC' ) ? WPINC : 'wp-includes';
			$uriMap[ (string) wp_parse_url( includes_url(), PHP_URL_PATH ) ] = rtrim( ABSPATH, '/\\' ) . '/' . $wpincDir;
		}
		$contentUrlPath = (string) wp_parse_url( content_url(), PHP_URL_PATH );
		if ( '' !== $contentUrlPath ) {
			$uriMap[ $contentUrlPath ] = WP_CONTENT_DIR;
		}

		// Longest prefix match first.
		uksort(
			$uriMap,
			function ( $a, $b ) {
				return strlen( (string) $b ) - strlen( (string) $a );
			}
		);

		foreach ( $uriMap as $prefix => $dir ) {
			$prefix = '/' . trim( (string) $prefix, '/' );
			if ( '/' === $prefix || '' === $dir ) {
				continue;
			}
			if ( 0 === strpos( $path, $prefix . '/' ) ) {
				$rel = substr( $path, strlen( $prefix ) );
				$hit = self::verifyContainedFile( rtrim( (string) $dir, '/\\' ) . $rel );
				if ( null !== $hit ) {
					return $hit;
				}
			}
		}

		// 3. wp-includes and ABSPATH fallback (strip subdirectory home_base if present).
		$homeBase = class_exists( Dropin::class )
			? Dropin::homeBase()
			: KeyNormalizer::normalizeHomeBase( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		$relPath  = KeyNormalizer::stripHomeBase( $path, $homeBase );
		$wpinc    = defined( 'WPINC' ) ? WPINC : 'wp-includes';
		if ( 0 === strpos( $relPath, '/wp-includes/' ) ) {
			$hit = self::verifyContainedFile( rtrim( ABSPATH, '/\\' ) . '/' . $wpinc . substr( $relPath, 12 ) );
			if ( null !== $hit ) {
				return $hit;
			}
		}

		$hit = self::verifyContainedFile( rtrim( ABSPATH, '/\\' ) . $relPath );
		if ( null !== $hit ) {
			return $hit;
		}
		if ( $relPath !== $path ) {
			return self::verifyContainedFile( rtrim( ABSPATH, '/\\' ) . $path );
		}
		return null;
	}

	/** Static asset file extensions allowed to be read via urlToPath() (physically blocks .php/.env/.sql/.json/.log). */
	const ALLOWED_LOCAL_READ_EXTS = array(
		'css'   => true,
		'js'    => true,
		'mjs'   => true,
		'map'   => true,
		'png'   => true,
		'jpg'   => true,
		'jpeg'  => true,
		'gif'   => true,
		'webp'  => true,
		'avif'  => true,
		'svg'   => true,
		'ico'   => true,
		'woff'  => true,
		'woff2' => true,
		'ttf'   => true,
		'otf'   => true,
		'eot'   => true,
	);

	/**
	 * Verify candidate file exists, has an allowlisted static asset extension,
	 * and is strictly inside ABSPATH or WP_CONTENT_DIR.
	 */
	private static function verifyContainedFile( string $candidate ): ?string {
		$file = realpath( $candidate );
		if ( false === $file || ! is_file( $file ) ) {
			return null;
		}
		$baseName = basename( $file );
		if ( '' === $baseName || '.' === $baseName[0] ) {
			return null;
		}
		$ext = strtolower( (string) pathinfo( $baseName, PATHINFO_EXTENSION ) );
		if ( '' === $ext || ! isset( self::ALLOWED_LOCAL_READ_EXTS[ $ext ] ) ) {
			return null;
		}
		$roots = array( realpath( ABSPATH ), realpath( WP_CONTENT_DIR ) );
		foreach ( $roots as $base ) {
			if ( false !== $base && 0 === strpos( $file, $base . DIRECTORY_SEPARATOR ) ) {
				return $file;
			}
		}
		return null;
	}

	/**
	 * Validate a safe static asset filename: reject slashes, backslashes, '..',
	 * null bytes, dotfiles, and non-allowlisted extensions BEFORE basename().
	 */
	private static function sanitizeAssetFilename( string $filename ): string {
		$raw = trim( $filename );
		if ( '' === $raw || false !== strpos( $raw, "\x00" ) || false !== strpos( $raw, '/' )
			|| false !== strpos( $raw, '\\' ) || false !== strpos( $raw, '..' ) ) {
			return '';
		}
		$clean = basename( $raw );
		if ( $clean !== $raw || '.' === $clean[0] ) {
			return '';
		}
		if ( 1 !== preg_match( '/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,120}\.(css|js|webp|avif|jpg|jpeg|png|gif|svg|woff2|woff|json)$/i', $clean ) ) {
			return '';
		}
		return $clean;
	}

	/**
	 * Map a sanitized asset filename to its relative path inside assets/.
	 * Image variants (`img-<20hex>-...`) are sharded into 256 buckets (`img/{hh}/`)
	 * to prevent flat-directory inode bloat on large media libraries, while CSS/JS
	 * assets stay directly under assets/.
	 */
	public static function assetRelativePath( string $safeFilename ): string {
		if ( 1 === preg_match( '/^img-([0-9a-f]{2})[0-9a-f]{18}-/i', $safeFilename, $m ) ) {
			return 'img/' . strtolower( $m[1] ) . '/' . $safeFilename;
		}
		return $safeFilename;
	}

	/**
	 * Return full disk path for a public cached asset filename.
	 */
	public static function assetPath( string $filename ): string {
		$safe = self::sanitizeAssetFilename( $filename );
		if ( '' === $safe ) {
			return self::root() . 'assets/';
		}
		return self::root() . 'assets/' . self::assetRelativePath( $safe );
	}

	/**
	 * Return public URL for a cached asset filename.
	 */
	public static function assetUrl( string $filename ): string {
		$safe = self::sanitizeAssetFilename( $filename );
		if ( '' === $safe ) {
			return content_url( 'cache/feathercache/assets/' );
		}
		return content_url( 'cache/feathercache/assets/' . self::assetRelativePath( $safe ) );
	}

	/**
	 * Store a content-addressed public asset copy (CSS, WebP, AVIF, etc.).
	 * Short-circuits with ZERO disk write when the file already exists.
	 */
	public static function putAsset( string $filename, string $content ): ?string {
		$safe = self::sanitizeAssetFilename( $filename );
		if ( '' === $safe ) {
			return null;
		}
		self::initDirs();
		$path = self::root() . 'assets/' . self::assetRelativePath( $safe );
		$dir  = dirname( $path );
		if ( ! is_dir( $dir ) ) {
			if ( ! wp_mkdir_p( $dir ) ) {
				return null;
			}
			self::ensureAssetDirGuard( $dir );
		}
		if ( is_file( $path ) ) {
			return self::assetUrl( $safe );
		}
		if ( ! self::atomicWrite( $path, $content ) ) {
			return null;
		}
		return self::assetUrl( $safe );
	}

	/**
	 * Place silent index.php guards inside newly created sharded asset subdirectories
	 * (e.g. assets/img/ and assets/img/{hh}/) so servers with Options +Indexes never list files.
	 */
	public static function ensureAssetDirGuard( string $dir ): void {
		$silence = "<?php // Silence is golden.\n";
		if ( is_dir( $dir ) && ! file_exists( $dir . '/index.php' ) ) {
			@file_put_contents( $dir . '/index.php', $silence );
		}
		$imgRoot = self::root() . 'assets/img';
		if ( is_dir( $imgRoot ) && ! file_exists( $imgRoot . '/index.php' ) ) {
			@file_put_contents( $imgRoot . '/index.php', $silence );
		}
	}

	/**
	 * Retrieve Mode B externally pushed / precomputed Critical CSS for a URL path.
	 */
	public static function getCriticalCss( string $path, bool $mobile = false ): ?string {
		$norm = KeyNormalizer::normalizePathForIndex( $path );
		$file = self::criticalPath( $norm, $mobile );
		if ( ! is_readable( $file ) ) {
			return null;
		}
		$css = @file_get_contents( $file );
		return ( is_string( $css ) && '' !== trim( $css ) ) ? $css : null;
	}

	/**
	 * Store Mode B precomputed Critical CSS for a URL path (SHA-256 addressed).
	 */
	public static function putCriticalCss( string $path, string $css, bool $mobile = false ): bool {
		self::initDirs();
		$norm = KeyNormalizer::normalizePathForIndex( $path );
		$file = self::criticalPath( $norm, $mobile );
		$dir  = dirname( $file );
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		$clean = Options::sanitizeCss( $css );
		if ( '' === $clean ) {
			@unlink( $file );
			return true;
		}
		return self::atomicWrite( $file, $clean );
	}

	private static function criticalPath( string $normPath, bool $mobile ): string {
		$h = hash( 'sha256', $normPath );
		return self::root() . 'critical/' . ( $mobile ? 'm' : 'd' ) . '/' . substr( $h, 0, 2 ) . '/' . $h . '.css';
	}

	/**
	 * Cache storage breakdown for the admin status panel and REST /status.
	 * Preserves top-level 'files' and 'bytes' keys for full backwards compatibility.
	 *
	 * @return array{files:int,bytes:int,pages:int,page_files:int,page_bytes:int,assets:int,asset_bytes:int,critical:int}
	 */
	public static function stats(): array {
		$out = array(
			'files'       => 0,
			'bytes'       => 0,
			'pages'       => 0,
			'page_files'  => 0,
			'page_bytes'  => 0,
			'assets'      => 0,
			'asset_bytes' => 0,
			'critical'    => 0,
		);
		foreach ( array( 'd', 'm', 'assets', 'critical' ) as $sub ) {
			$dir = self::root() . $sub;
			if ( ! is_dir( $dir ) ) {
				continue;
			}
			try {
				$it = new \RecursiveIteratorIterator(
					new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS )
				);
				foreach ( $it as $f ) {
					if ( ! $f->isFile() ) {
						continue;
					}
					$base = $f->getFilename();
					if ( '' === $base || '.' === $base[0] || 'index.php' === $base ) {
						continue;
					}
					$sz            = $f->getSize();
					$out['files']++;
					$out['bytes'] += $sz;
					if ( 'd' === $sub || 'm' === $sub ) {
						$out['page_files']++;
						$out['page_bytes'] += $sz;
						if ( '.meta.json' === substr( $base, -10 ) ) {
							$out['pages']++;
						}
					} elseif ( 'assets' === $sub ) {
						$out['assets']++;
						$out['asset_bytes'] += $sz;
					} elseif ( 'critical' === $sub ) {
						$out['critical']++;
					}
				}
			} catch ( \Throwable $e ) { // phpcs:ignore
				continue;
			}
		}
		return $out;
	}
}
