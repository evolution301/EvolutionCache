<?php
/**
 * Native WordPress GitHub Releases updater & auto-update integration.
 *
 * Security & Architecture contract:
 *  - NEVER runs on visitor/frontend requests (hooked only in wp-admin / WP-Cron / WP-CLI).
 *  - Zero telemetry: sends no site URL, IP, or user data (only User-Agent + Accept).
 *  - Strict HTTPS + GitHub host/repo allowlist on API & package download URLs.
 *  - Populates both `response` (when newer) and `no_update` (when current) so
 *    WordPress 5.5+'s native "Enable auto-updates" toggle is always available.
 *  - Normalizes extracted folder name via `upgrader_source_selection` so fallback
 *    GitHub zipballs never deactivate the plugin on upgrade.
 *  - Invalidates plugin OPcache and refreshes standalone drop-in & schedules
 *    seamlessly upon `upgrader_process_complete` without wiping cached pages.
 *
 * @package FeatherCache
 */

namespace FeatherCache;

defined( 'ABSPATH' ) || exit;

final class Updater {

	const REPO       = 'evolution301/EvolutionCache';
	const REPO_URL   = 'https://github.com/evolution301/EvolutionCache';
	const API_URL    = 'https://api.github.com/repos/evolution301/EvolutionCache/releases/latest';
	const SLUG       = 'feathercache';
	const CACHE_KEY  = 'feathercache_github_release';
	const CACHE_TTL  = 21600; // 6 hours.
	const ERROR_TTL  = 900;   // 15 min backoff on transient failure / rate limit.

	const ALLOWED_HOSTS = array(
		'github.com',
		'api.github.com',
		'objects.githubusercontent.com',
		'release-assets.githubusercontent.com',
		'codeload.github.com',
	);

	/**
	 * Register native WordPress update hooks (admin, WP-Cron, and WP-CLI ONLY).
	 */
	public static function boot(): void {
		if ( ! is_admin() && ! ( defined( 'DOING_CRON' ) && DOING_CRON ) && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}

		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'injectUpdate' ) );
		add_filter( 'plugins_api', array( __CLASS__, 'pluginInfo' ), 10, 3 );
		add_filter( 'upgrader_source_selection', array( __CLASS__, 'normalizeSourceDir' ), 10, 4 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'afterUpgrade' ), 10, 2 );
		add_filter( 'http_request_args', array( __CLASS__, 'attachOptionalAuth' ), 10, 2 );
	}

	/**
	 * Canonical plugin basename (e.g. `feathercache/feathercache.php`).
	 */
	public static function pluginBasename(): string {
		if ( function_exists( 'plugin_basename' ) && defined( 'FEATHERCACHE_FILE' ) ) {
			return plugin_basename( FEATHERCACHE_FILE );
		}
		return 'feathercache/feathercache.php';
	}

	/**
	 * Whether GitHub update checks are enabled in plugin settings.
	 */
	public static function isEnabled(): bool {
		$s = Options::all();
		return ! array_key_exists( 'github_updates', $s ) || ! empty( $s['github_updates'] );
	}

	/**
	 * Whether WordPress native auto-updates are enabled for EvolutionCache.
	 */
	public static function isAutoUpdateEnabled(): bool {
		if ( ! function_exists( 'get_site_option' ) ) {
			return false;
		}
		$list = get_site_option( 'auto_update_plugins', array() );
		return is_array( $list ) && in_array( self::pluginBasename(), $list, true );
	}

	/**
	 * Enable or disable WordPress native auto-updates for EvolutionCache.
	 */
	public static function setAutoUpdate( bool $enable ): bool {
		if ( ! function_exists( 'get_site_option' ) || ! function_exists( 'update_site_option' ) ) {
			return false;
		}
		$list = get_site_option( 'auto_update_plugins', array() );
		if ( ! is_array( $list ) ) {
			$list = array();
		}
		$base = self::pluginBasename();
		if ( $enable ) {
			if ( ! in_array( $base, $list, true ) ) {
				$list[] = $base;
			}
		} else {
			$list = array_values(
				array_filter(
					$list,
					static function ( $item ) use ( $base ) {
						return $item !== $base;
					}
				)
			);
		}
		update_site_option( 'auto_update_plugins', $list );
		return self::isAutoUpdateEnabled();
	}

	/**
	 * Validate that a release download URL is strictly HTTPS on GitHub's official
	 * domains (and scoped to this repository when on github.com / api.github.com / codeload).
	 */
	public static function isAllowedPackageUrl( string $url ): bool {
		if ( '' === $url || false !== strpos( $url, '\\' ) ) {
			return false;
		}
		$parts = parse_url( $url );
		if ( ! is_array( $parts ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}
		$schemeEnd = strpos( $url, '://' );
		if ( false === $schemeEnd ) {
			return false;
		}
		$afterScheme = substr( $url, $schemeEnd + 3 );
		$authority   = substr( $afterScheme, 0, strcspn( $afterScheme, '/?#' ) );
		if ( false !== strpos( $authority, '@' ) ) {
			return false;
		}

		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$host   = strtolower( (string) ( $parts['host'] ?? '' ) );
		$port   = isset( $parts['port'] ) ? (int) $parts['port'] : 443;
		$path   = (string) ( $parts['path'] ?? '' );

		if ( 'https' !== $scheme || 443 !== $port || ! in_array( $host, self::ALLOWED_HOSTS, true ) ) {
			return false;
		}
		if ( 1 === preg_match( '#(^|/)\.\.(?:/|$)#', $path ) || 1 === preg_match( '#(^|/)\.\.(?:/|$)#', rawurldecode( $path ) ) ) {
			return false;
		}
		if ( 'github.com' === $host || 'codeload.github.com' === $host ) {
			return 0 === stripos( $path, '/' . self::REPO . '/' );
		}
		if ( 'api.github.com' === $host ) {
			return 0 === stripos( $path, '/repos/' . self::REPO . '/' );
		}
		return '' !== $path && '/' === $path[0];
	}

	/**
	 * Parse a GitHub `/releases/latest` JSON payload into normalized update metadata.
	 *
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>|null
	 */
	public static function parseReleasePayload( array $data ): ?array {
		if ( ! empty( $data['draft'] ) || ! empty( $data['prerelease'] ) ) {
			return null;
		}
		$tag = trim( (string) ( $data['tag_name'] ?? '' ) );
		$ver = ltrim( $tag, "vV \t\n\r" );
		if ( ! preg_match( '/^\d+\.\d+(?:\.\d+)?(?:-[0-9A-Za-z.-]+)?$/', $ver ) ) {
			return null;
		}

		// Prefer the CI-built clean `evolutioncache.zip` release asset (exact `feathercache/` root).
		$package = '';
		if ( isset( $data['assets'] ) && is_array( $data['assets'] ) ) {
			foreach ( $data['assets'] as $asset ) {
				if ( ! is_array( $asset ) ) {
					continue;
				}
				$name = strtolower( (string) ( $asset['name'] ?? '' ) );
				$dl   = trim( (string) ( $asset['browser_download_url'] ?? '' ) );
				if ( 'evolutioncache.zip' === $name && self::isAllowedPackageUrl( $dl ) ) {
					$package = $dl;
					break;
				}
			}
			if ( '' === $package ) {
				foreach ( $data['assets'] as $asset ) {
					if ( ! is_array( $asset ) ) {
						continue;
					}
					$name = strtolower( (string) ( $asset['name'] ?? '' ) );
					$dl   = trim( (string) ( $asset['browser_download_url'] ?? '' ) );
					if ( '.zip' === substr( $name, -4 ) && self::isAllowedPackageUrl( $dl ) ) {
						$package = $dl;
						break;
					}
				}
			}
		}

		// Fallback to GitHub zipball only if no .zip asset was attached.
		if ( '' === $package && ! empty( $data['zipball_url'] ) ) {
			$zb = trim( (string) $data['zipball_url'] );
			if ( self::isAllowedPackageUrl( $zb ) ) {
				$package = $zb;
			}
		}

		if ( '' === $package ) {
			return null;
		}

		$htmlUrl = trim( (string) ( $data['html_url'] ?? self::REPO_URL . '/releases' ) );
		if ( 0 !== stripos( $htmlUrl, self::REPO_URL ) ) {
			$htmlUrl = self::REPO_URL . '/releases';
		}

		return array(
			'version'      => $ver,
			'tag'          => $tag,
			'package'      => $package,
			'url'          => $htmlUrl,
			'published_at' => (string) ( $data['published_at'] ?? '' ),
			'notes'        => substr( (string) ( $data['body'] ?? '' ), 0, 16384 ),
			'requires'     => '5.8',
			'requires_php' => '7.4',
			'tested'       => '7.1.5',
			'checked_at'   => time(),
		);
	}

	/**
	 * Fetch latest GitHub Release metadata (cached for 6h; 15m backoff on failure).
	 *
	 * @return array<string,mixed>|null
	 */
	public static function fetchLatestRelease( bool $force = false ): ?array {
		if ( ! self::isEnabled() ) {
			return null;
		}

		if ( ! $force && function_exists( 'get_site_transient' ) ) {
			$cached = get_site_transient( self::CACHE_KEY );
			if ( is_array( $cached ) ) {
				if ( ! empty( $cached['_error'] ) ) {
					return null;
				}
				if ( ! empty( $cached['version'] ) && ! empty( $cached['package'] ) ) {
					return $cached;
				}
			}
		}

		if ( ! function_exists( 'wp_safe_remote_get' ) ) {
			return null;
		}

		$headers = array(
			'Accept'               => 'application/vnd.github+json',
			'X-GitHub-Api-Version' => '2022-11-28',
			'User-Agent'           => 'EvolutionCache/' . ( defined( 'FEATHERCACHE_VERSION' ) ? FEATHERCACHE_VERSION : '2.1.0' ),
		);
		$token = self::optionalToken();
		if ( '' !== $token ) {
			$headers['Authorization'] = 'Bearer ' . $token;
		}

		$resp = wp_safe_remote_get(
			self::API_URL,
			array(
				'timeout'     => 10,
				'redirection' => 2,
				'headers'     => $headers,
			)
		);

		$code = ( ! is_wp_error( $resp ) && function_exists( 'wp_remote_retrieve_response_code' ) )
			? (int) wp_remote_retrieve_response_code( $resp )
			: 0;
		$body = ( ! is_wp_error( $resp ) && function_exists( 'wp_remote_retrieve_body' ) )
			? (string) wp_remote_retrieve_body( $resp )
			: '';

		if ( 200 !== $code || '' === $body ) {
			if ( function_exists( 'set_site_transient' ) ) {
				set_site_transient(
					self::CACHE_KEY,
					array(
						'_error'     => true,
						'http_code'  => $code,
						'checked_at' => time(),
					),
					self::ERROR_TTL
				);
			}
			return null;
		}

		$decoded = json_decode( $body, true );
		$parsed  = is_array( $decoded ) ? self::parseReleasePayload( $decoded ) : null;
		if ( null === $parsed ) {
			if ( function_exists( 'set_site_transient' ) ) {
				set_site_transient(
					self::CACHE_KEY,
					array(
						'_error'     => true,
						'http_code'  => $code,
						'checked_at' => time(),
					),
					self::ERROR_TTL
				);
			}
			return null;
		}

		if ( function_exists( 'set_site_transient' ) ) {
			set_site_transient( self::CACHE_KEY, $parsed, self::CACHE_TTL );
		}
		return $parsed;
	}

	/**
	 * Force a fresh GitHub Release check and refresh WordPress's native `update_plugins` transient.
	 *
	 * @return array{ok:bool,current:string,latest:string,update_available:bool,url:string,auto_update:bool}
	 */
	public static function forceCheck(): array {
		if ( function_exists( 'delete_site_transient' ) ) {
			delete_site_transient( self::CACHE_KEY );
		}
		$release = self::fetchLatestRelease( true );
		if ( function_exists( 'wp_update_plugins' ) ) {
			// Clear WP's update_plugins throttle timestamp so wp_update_plugins runs right now.
			if ( function_exists( 'get_site_transient' ) && function_exists( 'set_site_transient' ) ) {
				$t = get_site_transient( 'update_plugins' );
				if ( is_object( $t ) ) {
					$t->last_checked = 0;
					set_site_transient( 'update_plugins', $t );
				}
			}
			wp_update_plugins();
		}

		$current = defined( 'FEATHERCACHE_VERSION' ) ? FEATHERCACHE_VERSION : '2.1.0';
		$latest  = is_array( $release ) ? (string) $release['version'] : '';
		return array(
			'ok'               => is_array( $release ),
			'current'          => $current,
			'latest'           => $latest,
			'update_available' => '' !== $latest && version_compare( $latest, $current, '>' ),
			'url'              => is_array( $release ) ? (string) $release['url'] : self::REPO_URL . '/releases',
			'auto_update'      => self::isAutoUpdateEnabled(),
		);
	}

	/**
	 * Read cached update summary without blocking page render (no network call).
	 *
	 * @return array{enabled:bool,current:string,latest:string,update_available:bool,checked_at:int,url:string,auto_update:bool,error:bool}
	 */
	public static function status(): array {
		$current = defined( 'FEATHERCACHE_VERSION' ) ? FEATHERCACHE_VERSION : '2.1.0';
		$cached  = function_exists( 'get_site_transient' ) ? get_site_transient( self::CACHE_KEY ) : false;
		$hasData = is_array( $cached ) && empty( $cached['_error'] ) && ! empty( $cached['version'] );
		$latest  = $hasData ? (string) $cached['version'] : '';

		return array(
			'enabled'          => self::isEnabled(),
			'current'          => $current,
			'latest'           => $latest,
			'update_available' => '' !== $latest && version_compare( $latest, $current, '>' ),
			'checked_at'       => is_array( $cached ) ? (int) ( $cached['checked_at'] ?? 0 ) : 0,
			'url'              => $hasData ? (string) $cached['url'] : self::REPO_URL . '/releases',
			'auto_update'      => self::isAutoUpdateEnabled(),
			'error'            => is_array( $cached ) && ! empty( $cached['_error'] ),
		);
	}

	/**
	 * Hook: `pre_set_site_transient_update_plugins`.
	 *
	 * @param mixed $transient
	 * @return mixed
	 */
	public static function injectUpdate( $transient ) {
		if ( ! is_object( $transient ) || empty( $transient->checked ) || ! self::isEnabled() ) {
			return $transient;
		}

		$release = self::fetchLatestRelease( false );
		if ( null === $release ) {
			return $transient;
		}

		$base    = self::pluginBasename();
		$current = defined( 'FEATHERCACHE_VERSION' ) ? FEATHERCACHE_VERSION : '2.1.0';

		$item               = new \stdClass();
		$item->id           = self::REPO_URL;
		$item->slug         = self::SLUG;
		$item->plugin       = $base;
		$item->new_version  = (string) $release['version'];
		$item->url          = (string) $release['url'];
		$item->package      = (string) $release['package'];
		$item->tested       = (string) $release['tested'];
		$item->requires     = (string) $release['requires'];
		$item->requires_php = (string) $release['requires_php'];

		if ( version_compare( $item->new_version, $current, '>' ) && version_compare( PHP_VERSION, $item->requires_php, '>=' ) ) {
			if ( ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
				$transient->response = array();
			}
			$transient->response[ $base ] = $item;
			if ( isset( $transient->no_update[ $base ] ) ) {
				unset( $transient->no_update[ $base ] );
			}
		} else {
			// Populating `no_update` ensures WordPress 5.5+ always displays the native
			// "Enable auto-updates" toggle on wp-admin/plugins.php even when up to date.
			if ( ! isset( $transient->no_update ) || ! is_array( $transient->no_update ) ) {
				$transient->no_update = array();
			}
			$transient->no_update[ $base ] = $item;
			if ( isset( $transient->response[ $base ] ) ) {
				unset( $transient->response[ $base ] );
			}
		}

		return $transient;
	}

	/**
	 * Hook: `plugins_api` — supplies the native WP Admin "View version X.Y.Z details" modal.
	 *
	 * @param mixed  $result
	 * @param string $action
	 * @param object $args
	 * @return mixed
	 */
	public static function pluginInfo( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ! is_object( $args ) || self::SLUG !== ( $args->slug ?? '' ) ) {
			return $result;
		}
		if ( ! self::isEnabled() ) {
			return $result;
		}

		$release = self::fetchLatestRelease( false );
		if ( null === $release ) {
			return $result;
		}

		$info                = new \stdClass();
		$info->name          = 'EvolutionCache';
		$info->slug          = self::SLUG;
		$info->version       = (string) $release['version'];
		$info->author        = '<a href="https://github.com/evolution301">Evolution301</a>';
		$info->homepage      = self::REPO_URL;
		$info->requires      = (string) $release['requires'];
		$info->tested        = (string) $release['tested'];
		$info->requires_php  = (string) $release['requires_php'];
		$info->last_updated  = (string) $release['published_at'];
		$info->download_link = (string) $release['package'];
		$info->sections      = array(
			'description' => '<p>面向现代 AI 建站 WordPress 的轻量级整页缓存与双 100 前端加速引擎（纯体分离 Brotli/Gzip + 零投毒 SWR + LiteSpeed 联动 + CSS/JS/LCP/AVIF/字体/Section 优化）。</p>',
			'changelog'   => self::formatReleaseNotesHtml( (string) $release['notes'] ),
		);

		return $info;
	}

	/**
	 * Hook: `upgrader_source_selection` — ensures any fallback GitHub zipball
	 * (`evolution301-EvolutionCache-<sha>/`) is renamed to `feathercache/` before
	 * WordPress swaps the plugin directory.
	 *
	 * @param string|\WP_Error $source
	 * @param string           $remoteSource
	 * @param object           $upgrader
	 * @param array            $hookExtra
	 * @return string|\WP_Error
	 */
	public static function normalizeSourceDir( $source, $remoteSource, $upgrader, $hookExtra = array() ) {
		if ( ( function_exists( 'is_wp_error' ) && is_wp_error( $source ) ) || $source instanceof \WP_Error || ! is_string( $source ) ) {
			return $source;
		}

		$base     = self::pluginBasename();
		$isTarget = ( isset( $hookExtra['plugin'] ) && $hookExtra['plugin'] === $base )
			|| ( is_file( rtrim( $source, '/\\' ) . '/feathercache.php' ) && false !== stripos( basename( rtrim( $source, '/\\' ) ), 'evolutioncache' ) );

		if ( ! $isTarget ) {
			return $source;
		}

		$trimmed = rtrim( $source, '/\\' );
		if ( self::SLUG === basename( $trimmed ) ) {
			return $source;
		}

		$corrected = dirname( $trimmed ) . '/' . self::SLUG . '/';
		global $wp_filesystem;
		if ( is_object( $wp_filesystem ) && method_exists( $wp_filesystem, 'move' ) ) {
			if ( $wp_filesystem->move( $source, $corrected, true ) ) {
				return $corrected;
			}
		} elseif ( @rename( $trimmed, rtrim( $corrected, '/' ) ) ) {
			return $corrected;
		}

		return $source;
	}

	/**
	 * Hook: `upgrader_process_complete` — post-update OPcache clear, drop-in/config
	 * refresh, and cron schedule sync while keeping cached pages & warmer cursor intact.
	 *
	 * @param object $upgrader
	 * @param array  $options
	 */
	public static function afterUpgrade( $upgrader, $options ): void {
		if ( ! is_array( $options ) || 'update' !== ( $options['action'] ?? '' ) || 'plugin' !== ( $options['type'] ?? '' ) ) {
			return;
		}
		$base    = self::pluginBasename();
		$touched = false;
		if ( isset( $options['plugins'] ) && is_array( $options['plugins'] ) && in_array( $base, $options['plugins'], true ) ) {
			$touched = true;
		} elseif ( isset( $options['plugin'] ) && $base === $options['plugin'] ) {
			$touched = true;
		}
		if ( ! $touched ) {
			return;
		}

		if ( function_exists( 'delete_site_transient' ) ) {
			delete_site_transient( self::CACHE_KEY );
		}

		// Clear OPcache for the newly extracted PHP files & drop-in.
		if ( function_exists( 'opcache_invalidate' ) ) {
			foreach ( array(
				FEATHERCACHE_DIR . '*.php',
				FEATHERCACHE_DIR . 'includes/*.php',
				FEATHERCACHE_DIR . 'includes/Html/*.php',
				FEATHERCACHE_DIR . 'includes/Opt/*.php',
			) as $pattern ) {
				foreach ( (array) glob( $pattern ) as $file ) {
					if ( is_string( $file ) && is_file( $file ) ) {
						@opcache_invalidate( $file, true );
					}
				}
			}
		}

		try {
			Dropin::install();
			Dropin::writeConfig();
			if ( class_exists( Warmer::class ) ) {
				Warmer::syncSchedule();
			}
			if ( class_exists( '\\FeatherCache\\Opt\\ImageQueue' ) && method_exists( '\\FeatherCache\\Opt\\ImageQueue', 'scheduleAutoTick' ) ) {
				Opt\ImageQueue::scheduleAutoTick();
			}
		} catch ( \Throwable $e ) { // phpcs:ignore
			// Fail-open: never break WordPress upgrader completion.
		}
	}

	/**
	 * Attach optional Bearer token (if EVOLUTIONCACHE_GITHUB_TOKEN is defined in wp-config.php)
	 * ONLY to requests targeting our official GitHub repository API/download endpoints.
	 *
	 * @param array  $args
	 * @param string $url
	 * @return array
	 */
	public static function attachOptionalAuth( array $args, string $url ): array {
		$token = self::optionalToken();
		if ( '' === $token || '' === $url || false !== strpos( $url, '\\' ) ) {
			return $args;
		}
		$parts = parse_url( $url );
		if ( ! is_array( $parts ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return $args;
		}
		$schemeEnd = strpos( $url, '://' );
		if ( false === $schemeEnd ) {
			return $args;
		}
		$afterScheme = substr( $url, $schemeEnd + 3 );
		$authority   = substr( $afterScheme, 0, strcspn( $afterScheme, '/?#' ) );
		if ( false !== strpos( $authority, '@' ) ) {
			return $args;
		}

		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$host   = strtolower( (string) ( $parts['host'] ?? '' ) );
		$port   = isset( $parts['port'] ) ? (int) $parts['port'] : 443;
		$path   = (string) ( $parts['path'] ?? '' );

		if ( 'https' !== $scheme || 443 !== $port ) {
			return $args;
		}
		if ( 1 === preg_match( '#(^|/)\.\.(?:/|$)#', $path ) || 1 === preg_match( '#(^|/)\.\.(?:/|$)#', rawurldecode( $path ) ) ) {
			return $args;
		}

		$match = ( 'api.github.com' === $host && 0 === stripos( $path, '/repos/' . self::REPO . '/' ) )
			|| ( 'github.com' === $host && 0 === stripos( $path, '/' . self::REPO . '/' ) );

		if ( $match ) {
			if ( ! isset( $args['headers'] ) || ! is_array( $args['headers'] ) ) {
				$args['headers'] = array();
			}
			if ( empty( $args['headers']['Authorization'] ) ) {
				$args['headers']['Authorization'] = 'Bearer ' . $token;
			}
		}
		return $args;
	}

	private static function optionalToken(): string {
		if ( defined( 'EVOLUTIONCACHE_GITHUB_TOKEN' ) && is_string( constant( 'EVOLUTIONCACHE_GITHUB_TOKEN' ) ) ) {
			return trim( (string) constant( 'EVOLUTIONCACHE_GITHUB_TOKEN' ) );
		}
		return '';
	}

	/**
	 * Safely convert plain GitHub Release Markdown to simple HTML for the WP details modal.
	 */
	public static function formatReleaseNotesHtml( string $markdown ): string {
		$markdown = trim( $markdown );
		if ( '' === $markdown ) {
			return '<p>查看 GitHub Release 获取完整更新说明。</p>';
		}
		$lines = preg_split( '/\r\n|\r|\n/', $markdown );
		if ( ! is_array( $lines ) ) {
			return '<p>' . esc_html( $markdown ) . '</p>';
		}

		$out    = array();
		$inList = false;
		foreach ( $lines as $line ) {
			$t = trim( $line );
			if ( '' === $t ) {
				if ( $inList ) {
					$out[]  = '</ul>';
					$inList = false;
				}
				continue;
			}
			if ( preg_match( '/^#{1,3}\s+(.+)$/', $t, $m ) ) {
				if ( $inList ) {
					$out[]  = '</ul>';
					$inList = false;
				}
				$out[] = '<h4>' . esc_html( $m[1] ) . '</h4>';
			} elseif ( preg_match( '/^[-*]\s+(.+)$/', $t, $m ) ) {
				if ( ! $inList ) {
					$out[]  = '<ul>';
					$inList = true;
				}
				$out[] = '<li>' . esc_html( $m[1] ) . '</li>';
			} else {
				if ( $inList ) {
					$out[]  = '</ul>';
					$inList = false;
				}
				$out[] = '<p>' . esc_html( $t ) . '</p>';
			}
		}
		if ( $inList ) {
			$out[] = '</ul>';
		}
		return implode( "\n", $out );
	}
}
