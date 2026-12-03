<?php
/**
 * Manages the self-contained wp-content/advanced-cache.php drop-in, the
 * WP_CACHE constant in wp-config.php, and the pure-data config.json (v3)
 * consumed by the drop-in before WordPress boots.
 *
 * @package FeatherCache
 */

namespace FeatherCache;

defined( 'ABSPATH' ) || exit;

final class Dropin {

	const MARKER         = 'Managed by FeatherCache';
	const CONFIG_VERSION = 3;

	/** @var int|null Cached generation counter for current request (reset on bump/write). */
	private static $gen = null;

	public static function dropinPath(): string {
		return WP_CONTENT_DIR . '/advanced-cache.php';
	}

	public static function pluginAdvancedPath(): string {
		return FEATHERCACHE_DIR . 'advanced-cache.php';
	}

	public static function configPath(): string {
		return CacheStore::root() . 'config.json';
	}

	public static function isOurs(): bool {
		$path = self::dropinPath();
		if ( ! file_exists( $path ) ) {
			return false;
		}
		$c = (string) @file_get_contents( $path );
		return false !== strpos( $c, self::MARKER );
	}

	/**
	 * Verify installed drop-in matches current FEATHERCACHE_VERSION so plugin
	 * updates automatically refresh the standalone wp-content/advanced-cache.php.
	 */
	public static function isCurrentVersion(): bool {
		$path = self::dropinPath();
		if ( ! file_exists( $path ) ) {
			return false;
		}
		$c = (string) @file_get_contents( $path );
		return false !== strpos( $c, self::MARKER . ' ' . FEATHERCACHE_VERSION );
	}

	/**
	 * Seraphinite Accelerator leaves an inert stub ("Disabled by …") in the
	 * drop-in slot when it deactivates. Safe to replace on activation.
	 */
	public static function isSeraphStub(): bool {
		$path = self::dropinPath();
		if ( ! file_exists( $path ) ) {
			return false;
		}
		$c = (string) @file_get_contents( $path );
		return false === strpos( $c, self::MARKER )
			&& false !== strpos( $c, 'Disabled by seraphinite-accelerator' );
	}

	public static function foreignDropinExists(): bool {
		$path = self::dropinPath();
		if ( ! file_exists( $path ) ) {
			return false;
		}
		if ( self::isSeraphStub() ) {
			return false;
		}
		return ! self::isOurs();
	}

	/**
	 * Install / refresh the standalone single-file drop-in (zero external path
	 * dependencies) and compile config.json v3. Refuses to overwrite foreign drop-ins.
	 */
	public static function install(): bool {
		CacheStore::initDirs();
		self::writeConfig();

		if ( self::foreignDropinExists() ) {
			set_transient( 'feathercache_install_error', 'foreign_dropin', 300 );
			return false;
		}

		$srcPath = self::pluginAdvancedPath();
		$src     = is_readable( $srcPath ) ? (string) @file_get_contents( $srcPath ) : '';
		if ( '' === $src || 0 !== strpos( ltrim( $src ), '<?php' ) ) {
			set_transient( 'feathercache_install_error', 'dropin_write', 300 );
			set_transient( 'feathercache_install_backoff', 1, 300 );
			return false;
		}

		// Strip leading <?php tag from source and prepend our managed version marker.
		$body = preg_replace( '/^\s*<\?php\b/i', '', $src, 1 );
		$full = "<?php\n// " . self::MARKER . ' ' . FEATHERCACHE_VERSION . ". Do not edit.\n" . (string) $body;

		$ok = CacheStore::atomicWrite( self::dropinPath(), $full );
		if ( ! $ok ) {
			set_transient( 'feathercache_install_error', 'dropin_write', 300 );
			set_transient( 'feathercache_install_backoff', 1, 300 );
			return false;
		}

		if ( function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( self::dropinPath(), true );
		}

		delete_transient( 'feathercache_install_error' );
		delete_transient( 'feathercache_install_backoff' );
		self::ensureWpCache();
		return true;
	}

	public static function remove(): void {
		if ( self::isOurs() ) {
			@unlink( self::dropinPath() );
		}
	}

	/**
	 * Self-heal runtime files: rebuild config.json v3 or standalone drop-in if
	 * wiped, corrupted, or outdated. Removes drop-in when page_cache is off.
	 * Skips repeated install() writes when a foreign drop-in exists or backoff is active.
	 */
	public static function ensureRuntime( bool $force = false ): void {
		$sett = Options::all();
		if ( empty( $sett['page_cache'] ) ) {
			self::remove();
			return;
		}

		$cfgValid = false;
		$cfgFile  = self::configPath();
		if ( is_readable( $cfgFile ) ) {
			$raw = @file_get_contents( $cfgFile );
			if ( is_string( $raw ) && '' !== $raw ) {
				$decoded = json_decode( $raw, true );
				if ( is_array( $decoded ) && isset( $decoded['v'] ) && (int) $decoded['v'] >= self::CONFIG_VERSION ) {
					$cfgValid = true;
				}
			}
		}

		// Never hammer install() / DB transients when another caching plugin owns advanced-cache.php.
		if ( self::foreignDropinExists() ) {
			if ( ! $cfgValid ) {
				self::writeConfig();
			}
			return;
		}

		if ( ! $cfgValid || ! self::isCurrentVersion() ) {
			if ( ! $force && get_transient( 'feathercache_install_backoff' ) ) {
				if ( ! $cfgValid ) {
					self::writeConfig();
				}
				return;
			}
			self::install();
		}
	}

	/**
	 * Atomically bump the cache generation counter under flock(config.lock).
	 * If config.json is missing or outdated, builds a complete v3 config first
	 * so 'v' is NEVER lost (closes the silent cache-disable trap).
	 */
	public static function bumpGeneration(): void {
		CacheStore::initDirs();
		self::$gen = null;

		$lock = self::acquireConfigLock();
		try {
			$cfgFile = self::configPath();
			$cfg     = null;
			if ( is_readable( $cfgFile ) ) {
				$raw     = @file_get_contents( $cfgFile );
				$decoded = ( is_string( $raw ) && '' !== $raw ) ? json_decode( $raw, true ) : null;
				if ( is_array( $decoded ) && isset( $decoded['v'] ) && (int) $decoded['v'] >= self::CONFIG_VERSION ) {
					$cfg = $decoded;
				}
			}

			if ( null === $cfg ) {
				$cfg = self::buildConfigArray( 0 );
			}
			$cfg['gen'] = ( isset( $cfg['gen'] ) ? (int) $cfg['gen'] : 0 ) + 1;
			self::$gen  = (int) $cfg['gen'];

			CacheStore::atomicWrite( $cfgFile, (string) wp_json_encode( $cfg ) );
		} finally {
			self::releaseConfigLock( $lock );
		}
	}

	public static function currentGeneration(): int {
		if ( null !== self::$gen ) {
			return self::$gen;
		}
		$raw       = @file_get_contents( self::configPath() );
		self::$gen = 0;
		if ( is_string( $raw ) && '' !== $raw ) {
			$decoded = json_decode( $raw, true );
			if ( is_array( $decoded ) && isset( $decoded['gen'] ) ) {
				self::$gen = (int) $decoded['gen'];
			}
		}
		return self::$gen;
	}

	/**
	 * Compile pure-data runtime config into cache/feathercache/config.json (v3)
	 * under flock(config.lock), preserving the existing generation counter.
	 */
	public static function writeConfig(): void {
		CacheStore::initDirs();
		self::$gen = null;

		$lock = self::acquireConfigLock();
		try {
			$cfgFile = self::configPath();
			$gen     = 0;
			if ( is_readable( $cfgFile ) ) {
				$raw     = @file_get_contents( $cfgFile );
				$decoded = ( is_string( $raw ) && '' !== $raw ) ? json_decode( $raw, true ) : null;
				if ( is_array( $decoded ) && isset( $decoded['gen'] ) ) {
					$gen = (int) $decoded['gen'];
				}
			}

			$cfg       = self::buildConfigArray( $gen );
			self::$gen = $gen;
			CacheStore::atomicWrite( $cfgFile, (string) wp_json_encode( $cfg ) );
		} finally {
			self::releaseConfigLock( $lock );
		}
	}

	/**
	 * Auto-discover TranslatePress / multilingual URL slug prefixes (e.g. es, fr, de, ru, ar).
	 * Zero hard dependency — reads WP option if present.
	 *
	 * @return string[]
	 */
	public static function detectLangPrefixes(): array {
		$prefixes = array();
		$trp      = get_option( 'trp_settings', array() );
		if ( is_array( $trp ) && ! empty( $trp['url-slugs'] ) && is_array( $trp['url-slugs'] ) ) {
			$defaultLang = isset( $trp['default-language'] ) ? (string) $trp['default-language'] : '';
			$subForDef   = isset( $trp['add-subdirectory-to-default-language'] ) && 'yes' === $trp['add-subdirectory-to-default-language'];
			foreach ( $trp['url-slugs'] as $langCode => $slug ) {
				if ( ! $subForDef && $langCode === $defaultLang ) {
					continue;
				}
				$slug = trim( strtolower( (string) $slug ), '/' );
				if ( '' !== $slug && 1 === preg_match( '/^[a-z0-9_-]{2,12}$/', $slug ) ) {
					$prefixes[] = $slug;
				}
			}
		}
		return array_values( array_unique( $prefixes ) );
	}

	/**
	 * Detect whether TranslatePress Automatic User Language Detection is enabled.
	 */
	public static function isTranslatePressAldEnabled(): bool {
		$ald = get_option( 'trp_ald_settings', array() );
		if ( ! is_array( $ald ) ) {
			return false;
		}
		return ! empty( $ald['detection-method'] ) && 'no' !== $ald['detection-method'];
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function buildConfigArray( int $gen ): array {
		$s = Options::all();

		$excludes = array();
		foreach ( Options::parseLines( (string) $s['exclude_urls'] ) as $line ) {
			if ( '#' === substr( $line, 0, 1 ) && false === @preg_match( $line, '' ) ) {
				continue;
			}
			$excludes[] = $line;
		}

		$homeHost = KeyNormalizer::normalizeHost( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$apiKey   = Options::ensureApiKey();
		$rvSecret = hash_hmac( 'sha256', 'ec-revalidate-v3', $apiKey );

		return array(
			'v'             => self::CONFIG_VERSION,
			'ver'           => FEATHERCACHE_VERSION,
			'ttl'           => (int) $s['cache_ttl'],
			'swr'           => (int) $s['cache_swr'],
			'mobile'        => (int) $s['mobile_cache'],
			'gzip'          => (int) $s['gzip'],
			'br'            => (int) $s['brotli'],
			'hdr'           => (int) $s['serve_header'],
			'ls'            => (int) $s['litespeed_bridge'],
			'gen'           => $gen,
			'home_host'     => (string) ( $homeHost ?? '' ),
			'rv_secret'     => $rvSecret,
			'wl'            => Options::parseLines( (string) $s['query_whitelist'] ),
			'ign'           => Options::parseLines( (string) $s['query_ignore'] ),
			'ex'            => $excludes,
			'ck_ex'         => Options::parseLines( (string) $s['cookie_exclude'] ),
			'lang_prefixes' => self::detectLangPrefixes(),
			'ald'           => self::isTranslatePressAldEnabled(),
		);
	}

	/**
	 * @return resource|null
	 */
	private static function acquireConfigLock() {
		$fp = @fopen( CacheStore::root() . 'locks/config.lock', 'c+' );
		if ( is_resource( $fp ) ) {
			@flock( $fp, LOCK_EX );
			return $fp;
		}
		return null;
	}

	/**
	 * @param mixed $fp
	 */
	private static function releaseConfigLock( $fp ): void {
		if ( is_resource( $fp ) ) {
			@flock( $fp, LOCK_UN );
			@fclose( $fp );
		}
	}

	/**
	 * Ensure `WP_CACHE` is true in wp-config.php. Handles both missing constant
	 * and an existing `define( 'WP_CACHE', false );` safely via atomic rename.
	 */
	public static function ensureWpCache(): bool {
		if ( defined( 'WP_CACHE' ) && constant( 'WP_CACHE' ) ) {
			return true;
		}

		$path = self::wpConfigPath();
		if ( null === $path || ! is_writable( $path ) ) {
			return false;
		}

		$config = @file_get_contents( $path );
		if ( false === $config || '' === $config ) {
			return false;
		}

		$updated = false;
		if ( preg_match( "/^([ \t]*)define\s*\(\s*(['\"])WP_CACHE\\2\s*,\s*false\s*\)\s*;/im", $config ) ) {
			// Flip explicit active false -> true in-place (anchored to line start, ignores comments).
			$updated = preg_replace(
				"/^([ \t]*)define\s*\(\s*(['\"])WP_CACHE\\2\s*,\s*false\s*\)\s*;/im",
				"$1define( 'WP_CACHE', true ); // Enabled by FeatherCache",
				$config,
				1
			);
		} elseif ( preg_match( "/^[ \t]*define\s*\(\s*['\"]WP_CACHE['\"]/im", $config ) ) {
			// Already actively defined elsewhere — do not fight other tooling.
			return defined( 'WP_CACHE' ) && constant( 'WP_CACHE' );
		} elseif ( 0 === strpos( ltrim( $config ), '<?php' ) ) {
			$snippet = "define( 'WP_CACHE', true ); // Added by FeatherCache\n";
			$pos     = strpos( $config, '<?php' ) + 5;
			$updated = substr( $config, 0, $pos ) . "\n" . $snippet . substr( $config, $pos );
		}

		if ( ! is_string( $updated ) || '' === $updated || $updated === $config ) {
			return false;
		}

		$perms = @fileperms( $path );
		$tmp   = $path . '.feathercache.tmp';
		if ( false === @file_put_contents( $tmp, $updated, LOCK_EX ) ) {
			@unlink( $tmp );
			return false;
		}
		if ( false !== $perms ) {
			@chmod( $tmp, $perms & 0777 );
		}
		$ok = @rename( $tmp, $path );
		@unlink( $tmp );
		@unlink( $path . '.feathercache-backup' );
		return $ok;
	}

	/**
	 * Atomically remove or restore the WP_CACHE line added/modified by FeatherCache.
	 */
	public static function removeWpCache(): void {
		$path = self::wpConfigPath();
		if ( null === $path || ! is_writable( $path ) ) {
			return;
		}
		$config = @file_get_contents( $path );
		if ( false === $config ) {
			return;
		}

		$clean = $config;
		if ( false !== strpos( $clean, 'Added by FeatherCache' ) ) {
			$clean = (string) preg_replace(
				"/^[ \t]*define\(\s*'WP_CACHE',\s*true\s*\);\s*\/\/ Added by FeatherCache\r?\n/m",
				'',
				$clean
			);
		}
		if ( false !== strpos( $clean, 'Enabled by FeatherCache' ) ) {
			$clean = (string) preg_replace(
				"/^([ \t]*)define\(\s*'WP_CACHE',\s*true\s*\);\s*\/\/ Enabled by FeatherCache/m",
				"$1define( 'WP_CACHE', false );",
				$clean
			);
		}

		if ( '' !== $clean && $clean !== $config ) {
			$perms = @fileperms( $path );
			$tmp   = $path . '.feathercache.tmp';
			if ( false !== @file_put_contents( $tmp, $clean, LOCK_EX ) ) {
				if ( false !== $perms ) {
					@chmod( $tmp, $perms & 0777 );
				}
				@rename( $tmp, $path );
			}
			@unlink( $tmp );
		}
	}

	private static function wpConfigPath(): ?string {
		foreach ( array( ABSPATH . 'wp-config.php', dirname( ABSPATH ) . '/wp-config.php' ) as $candidate ) {
			if ( file_exists( $candidate ) ) {
				return $candidate;
			}
		}
		return null;
	}
}
