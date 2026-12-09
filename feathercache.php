<?php
/**
 * Plugin Name:       EvolutionCache
 * Description:       面向现代 AI 建站 WordPress 的轻量级整页缓存与双 100 前端加速引擎（纯体分离 Brotli/Gzip + SWR + LiteSpeed 联动 + CSS/JS/LCP/字体/Section 优化）。Fail-open 设计，零第三方依赖、零外网请求、零遥测。
 * Version:           2.4.0
 * Update URI:        https://github.com/evolution301/EvolutionCache
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Evolution301
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       feathercache
 */

namespace FeatherCache;

defined( 'ABSPATH' ) || exit;

define( 'FEATHERCACHE_VERSION', '2.4.0' );
define( 'FEATHERCACHE_FILE', __FILE__ );
define( 'FEATHERCACHE_DIR', __DIR__ . '/' );
define( 'FEATHERCACHE_CACHE_DIR', WP_CONTENT_DIR . '/cache/feathercache/' );

// Core caching & delivery layer.
require_once FEATHERCACHE_DIR . 'includes/KeyNormalizer.php';
require_once FEATHERCACHE_DIR . 'includes/Options.php';
require_once FEATHERCACHE_DIR . 'includes/ServerBridge.php';
require_once FEATHERCACHE_DIR . 'includes/PurgeIndex.php';
require_once FEATHERCACHE_DIR . 'includes/CacheStore.php';
require_once FEATHERCACHE_DIR . 'includes/CacheKey.php';
require_once FEATHERCACHE_DIR . 'includes/CacheRules.php';
require_once FEATHERCACHE_DIR . 'includes/Dropin.php';
require_once FEATHERCACHE_DIR . 'includes/HtmlPipeline.php';

// Safe HTML parsing helpers (loaded in dependency order when present).
foreach ( array(
	'includes/Html/SafeScanner.php',
	'includes/Html/HtmlContext.php',
	'includes/Html/HeadInjector.php',
) as $__fc_html_file ) {
	if ( file_exists( FEATHERCACHE_DIR . $__fc_html_file ) ) {
		require_once FEATHERCACHE_DIR . $__fc_html_file;
	}
}

// Frontend optimization modules (helpers first, orchestrators second).
foreach ( array(
	'includes/Opt/CssMinifier.php',
	'includes/Opt/CssSplitter.php',
	'includes/Opt/Css.php',
	'includes/Opt/Js.php',
	'includes/Opt/ImageQueue.php',
	'includes/Opt/Images.php',
	'includes/Opt/Embeds.php',
	'includes/Opt/FontMetrics.php',
	'includes/Opt/Fonts.php',
	'includes/Opt/Sections.php',
	'includes/Opt/A11y.php',
) as $__fc_opt_file ) {
	if ( file_exists( FEATHERCACHE_DIR . $__fc_opt_file ) ) {
		require_once FEATHERCACHE_DIR . $__fc_opt_file;
	}
}
unset( $__fc_html_file, $__fc_opt_file );

require_once FEATHERCACHE_DIR . 'includes/PurgeHooks.php';
require_once FEATHERCACHE_DIR . 'includes/Warmer.php';
require_once FEATHERCACHE_DIR . 'includes/Rest.php';
require_once FEATHERCACHE_DIR . 'includes/Updater.php';
require_once FEATHERCACHE_DIR . 'includes/Admin.php';
require_once FEATHERCACHE_DIR . 'includes/Cli.php';

/**
 * Bootstrap. All entry hooks are registered here; every feature module
 * independently fails open.
 */
final class Plugin {

	/**
	 * Invalidate ONLY this plugin's PHP files in OPcache once per version bump
	 * (never calls global opcache_reset() which would disturb sibling sites on
	 * shared Hostinger servers). Checks root .opc-<version> FIRST (1 stat call)
	 * before calling initDirs().
	 */
	public static function maybeClearOpcache(): void {
		if ( ! function_exists( 'opcache_invalidate' ) ) {
			return;
		}
		try {
			$marker = FEATHERCACHE_CACHE_DIR . '.opc-' . FEATHERCACHE_VERSION;
			if ( file_exists( $marker ) ) {
				return;
			}
			CacheStore::initDirs();
			$patterns = array(
				FEATHERCACHE_DIR . '*.php',
				FEATHERCACHE_DIR . 'includes/*.php',
				FEATHERCACHE_DIR . 'includes/Html/*.php',
				FEATHERCACHE_DIR . 'includes/Opt/*.php',
			);
			foreach ( $patterns as $pattern ) {
				foreach ( (array) glob( $pattern ) as $file ) {
					if ( is_string( $file ) && is_file( $file ) ) {
						@opcache_invalidate( $file, true );
					}
				}
			}
			$dropin = Dropin::dropinPath();
			if ( is_file( $dropin ) ) {
				@opcache_invalidate( $dropin, true );
			}
			@file_put_contents( $marker, (string) time() );
		} catch ( \Throwable $e ) { // phpcs:ignore
			// Fail-open: OPcache handling must never break the site.
		}
	}

	public static function boot(): void {
		// 1 stat check per request; invalidates only plugin bytecodes once per version.
		self::maybeClearOpcache();

		register_activation_hook( FEATHERCACHE_FILE, array( __CLASS__, 'activate' ) );
		register_deactivation_hook( FEATHERCACHE_FILE, array( __CLASS__, 'deactivate' ) );

		// Front-end output pipeline: hook at earliest plugins_loaded (-999999) so
		// our ob_start sits at the outermost LIFO layer — running AFTER TranslatePress
		// and WP Hide finish translating & rewriting the final HTML.
		add_action( 'plugins_loaded', array( HtmlPipeline::class, 'boot' ), -999999 );

		// Flush any CLI/Cron-queued LiteSpeed purge headers on the next HTTP request.
		add_action( 'init', array( ServerBridge::class, 'maybeFlushPendingPurge' ), 1 );

		// Font resource hints (legacy hook if present).
		if ( class_exists( Opt\Fonts_Hints::class ) && method_exists( Opt\Fonts_Hints::class, 'boot' ) ) {
			add_action( 'init', array( Opt\Fonts_Hints::class, 'boot' ) );
		}

		// Async responsive image queue cron hook (when ImageQueue module is loaded).
		if ( class_exists( Opt\ImageQueue::class ) && method_exists( Opt\ImageQueue::class, 'boot' ) ) {
			Opt\ImageQueue::boot();
		}

		// Cache invalidation & warmer hooks.
		PurgeHooks::boot();
		Warmer::boot();

		// Admin toolbar "Clear cache" button works on BOTH frontend and wp-admin.
		Admin::bootToolbar();

		// Recompile config.json whenever EvolutionTranslate settings change (admin, REST, or WP-CLI).
		add_action( 'add_option_evolution_translate_settings', array( Dropin::class, 'writeConfig' ) );
		add_action( 'update_option_evolution_translate_settings', array( Dropin::class, 'writeConfig' ) );

		// Admin-only UI, runtime self-heal & upgrade checks (off frontend init hot path).
		if ( is_admin() ) {
			Admin::boot();
			add_action( 'admin_init', array( __CLASS__, 'upgrade' ) );
			add_action( 'admin_init', array( Dropin::class, 'ensureRuntime' ) );
			add_action( 'admin_init', array( __CLASS__, 'ensureCronGuard' ) );
			add_action( 'update_option_trp_settings', array( Dropin::class, 'writeConfig' ) );
			add_action( 'update_option_icl_sitepress_settings', array( Dropin::class, 'writeConfig' ) );
			add_action( 'update_option_polylang', array( Dropin::class, 'writeConfig' ) );
		}

		// Native GitHub Releases updater (admin / WP-Cron / WP-CLI ONLY; zero frontend overhead).
		Updater::boot();

		// REST API for AI agent takeover.
		Rest::boot();

		// Cron guard handlers.
		add_action( 'feathercache_config_guard', array( Dropin::class, 'ensureRuntime' ) );
		add_action( 'feathercache_config_guard', array( CacheStore::class, 'gc' ) );
		add_action( 'feathercache_config_guard', array( Warmer::class, 'recordCronHeartbeat' ) );

		// Zero-TTFB post-response warmer slice after output buffer flush & PurgeHooks::dispatchShutdown().
		add_action( 'shutdown', array( Warmer::class, 'maybeRunPostResponseTick' ), 999 );
		if ( class_exists( Opt\ImageQueue::class ) && method_exists( Opt\ImageQueue::class, 'maybeRunPostResponseSlice' ) ) {
			add_action( 'shutdown', array( Opt\ImageQueue::class, 'maybeRunPostResponseSlice' ), 1000 );
		}
	}

	public static function ensureCronGuard(): void {
		if ( ! get_option( 'feathercache_activated_at', 0 ) ) {
			update_option( 'feathercache_activated_at', time(), false );
		}
		if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( 'feathercache_config_guard' ) ) {
			wp_schedule_event( time() + 600, 'hourly', 'feathercache_config_guard' );
		}
	}

	public static function activate(): void {
		Admin::$suppressAutoFlush = true;
		try {
			$s = Options::all();
			update_option( Options::OPT, $s, false );
			Options::ensureApiKey();
		} finally {
			Admin::$suppressAutoFlush = false;
		}

		CacheStore::initDirs( true );
		self::maybeClearOpcache();
		Dropin::install();
		Warmer::syncSchedule();
		self::ensureCronGuard();
		if ( class_exists( Opt\ImageQueue::class ) && method_exists( Opt\ImageQueue::class, 'scheduleAutoTick' ) ) {
			Opt\ImageQueue::scheduleAutoTick();
		}

		update_option( 'feathercache_activated_at', time(), false );
		update_option( 'feathercache_version', FEATHERCACHE_VERSION, false );
	}

	public static function deactivate(): void {
		Warmer::unschedule();
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( 'feathercache_config_guard' );
			wp_clear_scheduled_hook( 'evolutioncache_image_queue' );
			wp_clear_scheduled_hook( 'feathercache_image_queue' );
		}
		Dropin::remove();
		Dropin::removeWpCache();
		CacheStore::flush( false, false );
		delete_transient( 'feathercache_install_error' );
		delete_transient( 'feathercache_install_backoff' );
	}

	/**
	 * Idempotent upgrade routine (runs in admin until stored version matches).
	 */
	public static function upgrade(): void {
		$stored = get_option( 'feathercache_version' );
		if ( FEATHERCACHE_VERSION === $stored ) {
			return;
		}

		// Prevent Admin::onSettingsUpdated() from firing an unintended full page-cache flush
		// whenever an upgrade step migrates option values (e.g. cache_ttl 3600 -> 86400).
		Admin::$suppressAutoFlush = true;
		try {
			if ( ! is_string( $stored ) || version_compare( $stored, '1.1.0', '<' ) ) {
				Options::patch( array( 'mobile_cache' => 0 ) );
			}

			if ( ! is_string( $stored ) || version_compare( $stored, '1.3.1', '<' ) ) {
				Options::ensureApiKey();
			}

			if ( ! is_string( $stored ) || version_compare( $stored, '2.0.0', '<' ) ) {
				// Merge v2.0 defaults while preserving user custom exclusions/API key.
				$existing = get_option( Options::OPT, array() );
				if ( ! is_array( $existing ) ) {
					$existing = array();
				}
				$merged = array_merge( Options::defaults(), $existing );
				// Upgrade old 4000ms short timeout (which fired inside Lighthouse window) to 12000ms.
				if ( isset( $existing['js_delay_timeout'] ) && 4000 === (int) $existing['js_delay_timeout'] ) {
					$merged['js_delay_timeout'] = 12000;
				}
				// Preserve existing API key explicitly.
				$apiKey = Options::ensureApiKey();
				$clean  = Options::sanitize( $merged );
				$clean['api_key'] = $apiKey;
				update_option( Options::OPT, $clean, false );

				// Remove legacy assets/.opc-* markers (now stored at cache root).
				foreach ( (array) glob( FEATHERCACHE_CACHE_DIR . 'assets/.opc-*' ) as $oldOpc ) {
					if ( is_string( $oldOpc ) && is_file( $oldOpc ) ) {
						@unlink( $oldOpc );
					}
				}

				// Clear v1.x meta\x00body HTML files cleanly and install standalone v2.0 drop-in + config.json v3.
				CacheStore::flush( false );
				Dropin::install();
				Warmer::syncSchedule();
				self::ensureCronGuard();
			}

			if ( ! is_string( $stored ) || version_compare( $stored, '2.0.1', '<' ) ) {
				$cur = get_option( Options::OPT, array() );
				if ( is_array( $cur ) && ! array_key_exists( 'github_updates', $cur ) ) {
					Options::patch( array( 'github_updates' => 1 ) );
				}
				Dropin::install();
				Dropin::writeConfig();
			}

			if ( ! is_string( $stored ) || version_compare( $stored, '2.1.0', '<' ) ) {
				Dropin::install();
				Dropin::writeConfig();
				CacheStore::flush( false );
				Warmer::syncSchedule();
				self::ensureCronGuard();
			}

			if ( ! is_string( $stored ) || version_compare( $stored, '2.1.2', '<' ) ) {
				Dropin::install();
				Dropin::writeConfig();
				Warmer::syncSchedule();
				self::ensureCronGuard();
				if ( class_exists( Opt\ImageQueue::class ) && method_exists( Opt\ImageQueue::class, 'scheduleAutoTick' ) ) {
					Opt\ImageQueue::scheduleAutoTick();
				}
			}

			if ( ! is_string( $stored ) || version_compare( $stored, '2.1.3', '<' ) ) {
				$cur = get_option( Options::OPT, array() );
				if ( is_array( $cur ) && ( ! isset( $cur['cache_ttl'] ) || 3600 === (int) $cur['cache_ttl'] ) ) {
					Options::patch( array( 'cache_ttl' => 86400 ) );
				}
				Dropin::install();
				Dropin::writeConfig();
				Warmer::syncSchedule();
			}

			if ( ! is_string( $stored ) || version_compare( $stored, '2.1.9', '<' ) ) {
				Dropin::install();
				Dropin::writeConfig();
			}

			if ( ! is_string( $stored ) || version_compare( $stored, '2.2.1', '<' ) ) {
				Dropin::install();
				Dropin::writeConfig();
			}

			if ( ! is_string( $stored ) || version_compare( $stored, '2.3.0', '<' ) ) {
				Dropin::install();
				Dropin::writeConfig();
			}

			if ( ! is_string( $stored ) || version_compare( $stored, '2.4.0', '<' ) ) {
				Dropin::install();
				Dropin::writeConfig();
			}

			if ( ! get_option( 'feathercache_activated_at', 0 ) ) {
				update_option( 'feathercache_activated_at', time(), false );
			}
			update_option( 'feathercache_version', FEATHERCACHE_VERSION, false );
		} finally {
			Admin::$suppressAutoFlush = false;
		}
	}
}

Plugin::boot();
