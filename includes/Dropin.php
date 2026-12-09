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

	const MARKER         = 'Managed by EvolutionCache';
	const LEGACY_MARKER  = 'Managed by FeatherCache';
	const CONFIG_VERSION = 3;
	const CONFIG_GUARD   = "<?php die(); ?>\n";

	/** @var int|null Cached generation counter for current request (reset on bump/write). */
	private static $gen = null;

	public static function dropinPath(): string {
		return WP_CONTENT_DIR . '/advanced-cache.php';
	}

	public static function pluginAdvancedPath(): string {
		return FEATHERCACHE_DIR . 'advanced-cache.php';
	}

	public static function configPath(): string {
		return CacheStore::root() . 'config.php';
	}

	/**
	 * Legacy plaintext config path removed automatically upon writing guarded config.php.
	 */
	public static function legacyConfigPath(): string {
		return CacheStore::root() . 'config.json';
	}

	/**
	 * Read & decode runtime config (supports guarded `config.php` and legacy `config.json`
	 * as pure data — NEVER uses include/eval on files inside wp-content/cache/).
	 *
	 * @return array<string,mixed>|null
	 */
	public static function readConfigFile( ?string $path = null ): ?array {
		$candidates = null !== $path ? array( $path ) : array( self::configPath(), self::legacyConfigPath() );
		foreach ( $candidates as $file ) {
			if ( ! is_readable( $file ) ) {
				continue;
			}
			$raw = @file_get_contents( $file );
			if ( ! is_string( $raw ) || '' === $raw ) {
				continue;
			}
			if ( 0 === strpos( $raw, '<?php' ) ) {
				$nl  = strpos( $raw, "\n" );
				$raw = ( false !== $nl ) ? substr( $raw, $nl + 1 ) : '';
			}
			$decoded = json_decode( $raw, true );
			if ( is_array( $decoded ) ) {
				return $decoded;
			}
		}
		return null;
	}

	/**
	 * Serialize runtime config with `<?php die(); ?>` guard header so direct web requests
	 * on unconfigured Nginx/OpenResty hosts return 0 bytes instead of leaking rv_secret.
	 *
	 * @param array<string,mixed> $cfg
	 */
	private static function persistConfigFile( string $path, array $cfg ): bool {
		$json = (string) wp_json_encode( $cfg );
		$ok   = CacheStore::atomicWrite( $path, self::CONFIG_GUARD . $json );
		if ( $ok ) {
			$legacy = self::legacyConfigPath();
			if ( $legacy !== $path && file_exists( $legacy ) ) {
				@unlink( $legacy );
			}
		}
		return $ok;
	}

	public static function isOurs(): bool {
		$path = self::dropinPath();
		if ( ! file_exists( $path ) ) {
			return false;
		}
		$c = (string) @file_get_contents( $path );
		return false !== strpos( $c, self::MARKER ) || false !== strpos( $c, self::LEGACY_MARKER );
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
			&& false === strpos( $c, self::LEGACY_MARKER )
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
	/**
	 * Single source of truth validating that a decoded config.json matches the current schema.
	 * Shared by ensureRuntime() and bumpGeneration() so upgrades never leave stale partial configs.
	 *
	 * @param mixed $decoded
	 */
	private static function isConfigFresh( $decoded ): bool {
		if ( ! is_array( $decoded ) || ! isset( $decoded['v'] ) || (int) $decoded['v'] < self::CONFIG_VERSION ) {
			return false;
		}
		foreach ( array( 'gen', 'home_base', 'hdr', 'lang_prefixes', 'noec_tok' ) as $reqKey ) {
			if ( ! array_key_exists( $reqKey, $decoded ) ) {
				return false;
			}
		}
		return true;
	}

	public static function ensureRuntime( bool $force = false ): void {
		$sett = Options::all();
		if ( empty( $sett['page_cache'] ) ) {
			self::remove();
			return;
		}

		$cfgValid = false;
		$cfgFile  = self::configPath();
		if ( is_readable( $cfgFile ) ) {
			$decoded = self::readConfigFile( $cfgFile );
			if ( self::isConfigFresh( $decoded ) ) {
				$cfgValid = true;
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
			$decoded = self::readConfigFile();
			if ( self::isConfigFresh( $decoded ) ) {
				$cfg = $decoded;
			}

			if ( null === $cfg ) {
				$prevGen  = ( is_array( $decoded ) && isset( $decoded['gen'] ) ) ? (int) $decoded['gen'] : 0;
				$prevIsLs = ( is_array( $decoded ) && array_key_exists( 'is_ls', $decoded ) ) ? $decoded['is_ls'] : null;
				$cfg      = self::buildConfigArray( $prevGen, $prevIsLs );
			}
			$cfg['gen'] = ( isset( $cfg['gen'] ) ? (int) $cfg['gen'] : 0 ) + 1;
			self::$gen  = (int) $cfg['gen'];

			self::persistConfigFile( $cfgFile, $cfg );
		} finally {
			self::releaseConfigLock( $lock );
		}
	}

	public static function currentGeneration(): int {
		if ( null !== self::$gen ) {
			return self::$gen;
		}
		$decoded   = self::readConfigFile();
		self::$gen = 0;
		if ( is_array( $decoded ) && isset( $decoded['gen'] ) ) {
			self::$gen = (int) $decoded['gen'];
		}
		return self::$gen;
	}

	/**
	 * Compile pure-data runtime config into guarded cache/feathercache/config.php (v3)
	 * under flock(config.lock), preserving the existing generation counter.
	 */
	public static function writeConfig(): void {
		CacheStore::initDirs();
		self::$gen = null;

		$lock = self::acquireConfigLock();
		try {
			$cfgFile  = self::configPath();
			$gen      = 0;
			$prevIsLs = null;
			$decoded  = self::readConfigFile();
			if ( is_array( $decoded ) ) {
				if ( isset( $decoded['gen'] ) ) {
					$gen = (int) $decoded['gen'];
				}
				if ( array_key_exists( 'is_ls', $decoded ) ) {
					$prevIsLs = $decoded['is_ls'];
				}
			}

			$cfg       = self::buildConfigArray( $gen, $prevIsLs );
			self::$gen = $gen;
			self::persistConfigFile( $cfgFile, $cfg );
		} finally {
			self::releaseConfigLock( $lock );
		}
	}

	/**
	 * Auto-discover EvolutionTranslate / TranslatePress / WPML / Polylang directory URL slug prefixes
	 * (e.g. es, fr, de, ru, ar, pt). Zero hard dependency — reads WP options if present.
	 *
	 * @return string[]
	 */
	public static function detectLangPrefixes(): array {
		$prefixes = array();

		// 1. EvolutionTranslate (native sibling plugin — zero TranslatePress dependency).
		$evot = get_option( 'evolution_translate_settings', array() );
		if ( is_array( $evot ) && ( ! array_key_exists( 'enabled', $evot ) || ! empty( $evot['enabled'] ) ) && ! empty( $evot['target_langs'] ) && is_array( $evot['target_langs'] ) ) {
			$srcLang = isset( $evot['source_lang'] ) ? trim( strtolower( (string) $evot['source_lang'] ), '/' ) : '';
			foreach ( $evot['target_langs'] as $langCode ) {
				if ( ! is_string( $langCode ) ) {
					continue;
				}
				$slug = trim( strtolower( $langCode ), '/' );
				if ( '' !== $srcLang && $slug === $srcLang ) {
					continue;
				}
				if ( '' !== $slug && 1 === preg_match( '/^[a-z0-9_-]{2,12}$/', $slug ) ) {
					$prefixes[] = $slug;
				}
			}
		}

		// 2. TranslatePress (directory slugs fallback).
		$trp = get_option( 'trp_settings', array() );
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

		// 3. WPML (only when URL format is directory: language_negotiation_type === 1).
		$wpml = get_option( 'icl_sitepress_settings', array() );
		if ( is_array( $wpml ) && 1 === (int) ( $wpml['language_negotiation_type'] ?? 0 ) ) {
			$defaultLang = isset( $wpml['default_language'] ) ? trim( strtolower( (string) $wpml['default_language'] ), '/' ) : '';
			$dirForDef   = isset( $wpml['urls'] ) && is_array( $wpml['urls'] ) && ! empty( $wpml['urls']['directory_for_default_language'] );
			$wpmlCodes   = array();

			if ( function_exists( 'apply_filters' ) ) {
				$filtered = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) );
				if ( is_array( $filtered ) && ! empty( $filtered ) ) {
					foreach ( $filtered as $k => $item ) {
						if ( is_array( $item ) && ! empty( $item['language_code'] ) ) {
							$wpmlCodes[] = (string) $item['language_code'];
						} elseif ( is_array( $item ) && ! empty( $item['code'] ) ) {
							$wpmlCodes[] = (string) $item['code'];
						} elseif ( is_string( $k ) && '' !== $k ) {
							$wpmlCodes[] = $k;
						}
					}
				}
			}
			if ( empty( $wpmlCodes ) && ! empty( $wpml['active_languages'] ) && is_array( $wpml['active_languages'] ) ) {
				foreach ( $wpml['active_languages'] as $k => $v ) {
					if ( is_string( $v ) && '' !== $v ) {
						$wpmlCodes[] = $v;
					} elseif ( is_array( $v ) && ! empty( $v['code'] ) ) {
						$wpmlCodes[] = (string) $v['code'];
					} elseif ( is_string( $k ) && '' !== $k ) {
						$wpmlCodes[] = $k;
					}
				}
			}

			foreach ( $wpmlCodes as $code ) {
				$slug = trim( strtolower( (string) $code ), '/' );
				if ( ! $dirForDef && '' !== $defaultLang && $slug === $defaultLang ) {
					continue;
				}
				if ( '' !== $slug && 1 === preg_match( '/^[a-z0-9_-]{2,12}$/', $slug ) ) {
					$prefixes[] = $slug;
				}
			}
		}

		// 4. Polylang (only when URL mode is directory: force_lang === 1).
		$pll = get_option( 'polylang', array() );
		if ( ( is_array( $pll ) || $pll instanceof \ArrayAccess ) && 1 === (int) ( $pll['force_lang'] ?? 0 ) ) {
			$defaultLang = isset( $pll['default_lang'] ) ? trim( strtolower( (string) $pll['default_lang'] ), '/' ) : '';
			$hideDefault = ! empty( $pll['hide_default'] );
			$pllSlugs    = array();

			if ( function_exists( 'pll_languages_list' ) ) {
				$res = pll_languages_list( array( 'fields' => 'slug', 'hide_empty' => 0 ) );
				if ( is_array( $res ) && ! empty( $res ) ) {
					$pllSlugs = $res;
				}
			}
			if ( empty( $pllSlugs ) && function_exists( 'taxonomy_exists' ) && taxonomy_exists( 'language' ) && function_exists( 'get_terms' ) ) {
				$terms = get_terms( array( 'taxonomy' => 'language', 'hide_empty' => false, 'fields' => 'slugs' ) );
				if ( is_array( $terms ) && ! empty( $terms ) ) {
					$pllSlugs = $terms;
				}
			}
			if ( empty( $pllSlugs ) && isset( $pll['languages'] ) && is_array( $pll['languages'] ) ) {
				$pllSlugs = $pll['languages'];
			}

			foreach ( $pllSlugs as $rawSlug ) {
				if ( is_object( $rawSlug ) && isset( $rawSlug->slug ) ) {
					$rawSlug = $rawSlug->slug;
				} elseif ( is_array( $rawSlug ) && isset( $rawSlug['slug'] ) ) {
					$rawSlug = $rawSlug['slug'];
				}
				if ( ! is_string( $rawSlug ) ) {
					continue;
				}
				$slug = trim( strtolower( $rawSlug ), '/' );
				if ( $hideDefault && '' !== $defaultLang && $slug === $defaultLang ) {
					continue;
				}
				if ( '' !== $slug && 1 === preg_match( '/^[a-z0-9_-]{2,12}$/', $slug ) ) {
					$prefixes[] = $slug;
				}
			}
		}

		return array_values( array_unique( $prefixes ) );
	}

	/**
	 * Normalized WordPress base path for subdirectory installs ('' for root,
	 * '/subblog' for subdirectory). Prefers raw 'home' option so multilingual
	 * home_url filters cannot inject a language slug into the base path.
	 */
	public static function homeBase(): string {
		$rawOpt  = function_exists( 'get_option' ) ? get_option( 'home', '' ) : '';
		$rawHome = ( is_string( $rawOpt ) && '' !== trim( $rawOpt ) ) ? $rawOpt : home_url( '/' );
		$path    = (string) wp_parse_url( $rawHome, PHP_URL_PATH );
		return KeyNormalizer::normalizeHomeBase( $path );
	}

	/**
	 * Canonical absolute site URL derived from the raw 'home' option (immune to
	 * multilingual home_url() filters such as TranslatePress/WPML/Polylang) and
	 * safe against subdirectory double-prefixing.
	 */
	public static function canonicalHomeUrl( string $relPath = '/' ): string {
		$rawOpt  = function_exists( 'get_option' ) ? get_option( 'home', '' ) : '';
		$rawHome = ( is_string( $rawOpt ) && '' !== trim( $rawOpt ) ) ? trim( $rawOpt ) : home_url( '/' );
		$base    = rtrim( $rawHome, '/' );
		if ( '' === $relPath || '/' === $relPath ) {
			return $base . '/';
		}
		$qpos     = strpos( $relPath, '?' );
		$pathPart = ( false === $qpos ) ? $relPath : substr( $relPath, 0, $qpos );
		$qPart    = ( false === $qpos ) ? '' : substr( $relPath, $qpos );
		$homeBase = self::homeBase();
		$normRel  = KeyNormalizer::stripHomeBase( '/' . ltrim( $pathPart, '/' ), $homeBase );
		if ( '/' === $normRel ) {
			return $base . '/' . $qPart;
		}
		return $base . $normRel . $qPart;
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
	 * @param mixed $prevIsLs Previously detected HTTP-context LiteSpeed flag (preserved across CLI/Cron writes).
	 * @return array<string,mixed>
	 */
	private static function buildConfigArray( int $gen, $prevIsLs = null ): array {
		$s = Options::all();

		$excludes = array();
		foreach ( Options::parseLines( (string) $s['exclude_urls'] ) as $line ) {
			if ( '#' === substr( $line, 0, 1 ) && false === @preg_match( $line, '' ) ) {
				continue;
			}
			$excludes[] = $line;
		}

		$homeHost = KeyNormalizer::normalizeHost( (string) wp_parse_url( self::canonicalHomeUrl( '/' ), PHP_URL_HOST ) );
		$apiKey   = Options::ensureApiKey();
		$rvSecret = hash_hmac( 'sha256', 'ec-revalidate-v3', $apiKey );
		$isHttp   = ! defined( 'WP_CLI' ) && ! defined( 'DOING_CRON' ) && 'cli' !== PHP_SAPI;
		$isLs     = $isHttp
			? ( ServerBridge::isLiteSpeed() ? 1 : 0 )
			: ( null !== $prevIsLs ? (int) $prevIsLs : null );

		$cfg = array(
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
			'home_base'     => self::homeBase(),
			'rv_secret'     => $rvSecret,
			'noec_pub'      => ! empty( $s['noec_public'] ) ? 1 : 0,
			'noec_tok'      => Options::noecToken(),
			'wl'            => Options::parseLines( (string) $s['query_whitelist'] ),
			'ign'           => Options::parseLines( (string) $s['query_ignore'] ),
			'ex'            => $excludes,
			'ck_ex'         => Options::parseLines( (string) $s['cookie_exclude'] ),
			'lang_prefixes' => self::detectLangPrefixes(),
			'ald'           => self::isTranslatePressAldEnabled(),
		);
		if ( null !== $isLs ) {
			$cfg['is_ls'] = $isLs;
		}
		return $cfg;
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
				"$1define( 'WP_CACHE', true ); // Enabled by EvolutionCache",
				$config,
				1
			);
		} elseif ( preg_match( "/^[ \t]*define\s*\(\s*(['\"])WP_CACHE\\1\s*,\s*true\s*\)\s*;/im", $config ) ) {
			// Already actively defined true on disk (e.g. just written in this request or cached in OPcache).
			if ( function_exists( 'opcache_invalidate' ) ) {
				@opcache_invalidate( $path, true );
			}
			return true;
		} elseif ( preg_match( "/^[ \t]*define\s*\(\s*['\"]WP_CACHE['\"]/im", $config ) ) {
			// Already actively defined elsewhere — do not fight other tooling.
			return defined( 'WP_CACHE' ) && constant( 'WP_CACHE' );
		} elseif ( 0 === strpos( ltrim( $config ), '<?php' ) ) {
			$snippet = "define( 'WP_CACHE', true ); // Added by EvolutionCache\n";
			$pos     = strpos( $config, '<?php' ) + 5;
			$updated = substr( $config, 0, $pos ) . "\n" . $snippet . substr( $config, $pos );
		}

		if ( ! is_string( $updated ) || '' === $updated || $updated === $config ) {
			return false;
		}

		$perms = @fileperms( $path );
		$tmp   = $path . '.evolutioncache.tmp';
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
		if ( $ok && function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( $path, true );
		}
		return $ok;
	}

	/**
	 * Whether WP_CACHE is effectively enabled (runtime constant OR already written
	 * to wp-config.php on disk awaiting OPcache/next-request reload).
	 */
	public static function isWpCacheActive(): bool {
		if ( defined( 'WP_CACHE' ) && true === constant( 'WP_CACHE' ) ) {
			return true;
		}
		$path = self::wpConfigPath();
		if ( null === $path || ! is_readable( $path ) ) {
			return false;
		}
		$config = @file_get_contents( $path );
		if ( is_string( $config ) && 1 === preg_match( "/^[ \t]*define\s*\(\s*(['\"])WP_CACHE\\1\s*,\s*true\s*\)\s*;/im", $config ) ) {
			if ( function_exists( 'opcache_invalidate' ) ) {
				@opcache_invalidate( $path, true );
			}
			return true;
		}
		return false;
	}

	/**
	 * Atomically remove or restore the WP_CACHE line added/modified by EvolutionCache (and legacy FeatherCache).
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
		if ( false !== strpos( $clean, 'Added by EvolutionCache' ) || false !== strpos( $clean, 'Added by FeatherCache' ) ) {
			$clean = (string) preg_replace(
				"/^[ \t]*define\(\s*'WP_CACHE',\s*true\s*\);\s*\/\/ Added by (?:EvolutionCache|FeatherCache)\r?\n/m",
				'',
				$clean
			);
		}
		if ( false !== strpos( $clean, 'Enabled by EvolutionCache' ) || false !== strpos( $clean, 'Enabled by FeatherCache' ) ) {
			$clean = (string) preg_replace(
				"/^([ \t]*)define\(\s*'WP_CACHE',\s*true\s*\);\s*\/\/ Enabled by (?:EvolutionCache|FeatherCache)/m",
				"$1define( 'WP_CACHE', false );",
				$clean
			);
		}

		if ( '' !== $clean && $clean !== $config ) {
			$perms = @fileperms( $path );
			$tmp   = $path . '.evolutioncache.tmp';
			if ( false !== @file_put_contents( $tmp, $clean, LOCK_EX ) ) {
				if ( false !== $perms ) {
					@chmod( $tmp, $perms & 0777 );
				}
				if ( @rename( $tmp, $path ) && function_exists( 'opcache_invalidate' ) ) {
					@opcache_invalidate( $path, true );
				}
			}
			@unlink( $tmp );
			@unlink( $path . '.feathercache.tmp' );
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
