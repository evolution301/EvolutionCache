<?php
/**
 * Admin control surface & frontend/backend admin toolbar (v2.0).
 *
 * Security & Architecture contract:
 *  - Every mutating action is capability-gated (manage_options) + nonce-checked
 *  - Dashboard actions (Flush, Warm, Precision Purge, Reset, Rotate API Key) use POST <form>
 *  - Zero inline JS handlers (CSP-safe); CSS/JS assets loaded ONLY on toplevel_page_feathercache
 *  - Pure-fill black SVG sidebar icon compatible with all 9 WP admin color schemes
 *  - Single <form action="options.php"> wraps both Cache & Frontend tabs via CSS visibility
 *    (never disabling hidden inputs) so all 45 settings submit intact on every save
 *  - Diff-aware update_option hook auto-flushes cached pages when rendering settings change
 *    (skipping api_key, warmer_enabled, warmer_limit, purge_mode, purge_on_save)
 *
 * @package FeatherCache
 */

namespace FeatherCache;

defined( 'ABSPATH' ) || exit;

final class Admin {

	const PAGE       = 'feathercache';
	const VALID_TABS = array( 'overview', 'cache', 'frontend', 'ai' );

	/**
	 * Settings whose change does NOT alter rendered HTML or page-cache delivery keys,
	 * so updating them should NOT trigger an automatic full page-cache flush.
	 */
	const NON_FLUSH_KEYS = array(
		'api_key',
		'warmer_enabled',
		'warmer_limit',
		'purge_mode',
		'purge_on_save',
		'github_updates',
	);

	/**
	 * Internal guard set by Plugin::upgrade() / Plugin::activate() so non-destructive
	 * programmatic option migrations never trigger an unintended full page-cache flush.
	 *
	 * @var bool
	 */
	public static $suppressAutoFlush = false;

	/**
	 * Mount the toolbar dropdown on BOTH frontend and wp-admin.
	 * Called unconditionally from Plugin::boot() (never gated behind is_admin()).
	 */
	public static function bootToolbar(): void {
		add_action( 'admin_bar_menu', array( __CLASS__, 'adminBar' ), 99999999 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'adminBarStyle' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'adminBarStyle' ) );
		add_action( 'wp_footer', array( __CLASS__, 'renderFrontendToast' ), 999 );
	}

	/**
	 * Admin-only hooks (menu, assets, settings API, POST handlers, notices).
	 */
	public static function boot(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueueAssets' ) );

		// Diff-aware runtime sync + auto page-cache flush when rendering/delivery settings change.
		add_action( 'update_option_' . Options::OPT, array( __CLASS__, 'onSettingsUpdated' ), 10, 2 );

		add_action( 'admin_post_feathercache_flush', array( __CLASS__, 'handleFlush' ) );
		add_action( 'admin_post_feathercache_warm', array( __CLASS__, 'handleWarm' ) );
		add_action( 'admin_post_feathercache_purge', array( __CLASS__, 'handlePurge' ) );
		add_action( 'admin_post_feathercache_purge_current', array( __CLASS__, 'handlePurgeCurrent' ) );
		add_action( 'admin_post_feathercache_regen_key', array( __CLASS__, 'handleRegenKey' ) );
		add_action( 'admin_post_feathercache_reset', array( __CLASS__, 'handleReset' ) );
		add_action( 'admin_post_feathercache_check_update', array( __CLASS__, 'handleCheckUpdate' ) );
		add_action( 'admin_post_feathercache_toggle_autoupdate', array( __CLASS__, 'handleToggleAutoUpdate' ) );

		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( FEATHERCACHE_FILE ), array( __CLASS__, 'actionLinks' ) );
	}

	/**
	 * Enqueue native admin-bar dashicon glyph rule only when toolbar is visible to admins.
	 */
	public static function adminBarStyle(): void {
		if ( ! function_exists( 'is_admin_bar_showing' ) || ! is_admin_bar_showing() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( function_exists( 'wp_add_inline_style' ) ) {
			wp_add_inline_style(
				'admin-bar',
				'#wpadminbar #wp-admin-bar-evolutioncache > .ab-item .ab-icon::before{content:"\\f311";top:2px}'
			);
		}
	}

	/**
	 * Render & immediately consume a user-scoped toast on frontend pages for logged-in
	 * admins (e.g. after clicking "清除当前页缓存" / "清空页面缓存" in the frontend toolbar).
	 * Logged-in admins never enter page cache, so this markup is strictly uncached.
	 */
	public static function renderFrontendToast(): void {
		if ( is_admin() || ! function_exists( 'is_admin_bar_showing' ) || ! is_admin_bar_showing() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$toast = self::consumeUserToast();
		if ( '' === $toast ) {
			return;
		}
		echo '<div id="ec-fe-toast" role="status" aria-live="polite" style="position:fixed;inset-block-end:20px;inset-inline-end:20px;z-index:100001;max-inline-size:380px;display:flex;align-items:center;gap:12px;padding:12px 16px;background:#ffffff;color:#1d2327;border:1px solid #b8e3c7;border-inline-start:4px solid #00a32a;border-radius:8px;box-shadow:0 12px 30px rgba(16,24,40,.14);font:500 13px/1.45 -apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,sans-serif">'
			. '<span style="flex:1 1 auto">' . esc_html( $toast ) . '</span>'
			. '<button type="button" id="ec-fe-toast-close" aria-label="关闭提示" style="appearance:none;border:0;background:transparent;color:#50575e;cursor:pointer;font-size:18px;line-height:1;padding:2px 6px;border-radius:4px">&times;</button>'
			. '</div>'
			. '<script id="ec-fe-toast-js" data-ec-keep>(function(){var t=document.getElementById("ec-fe-toast"),b=document.getElementById("ec-fe-toast-close");if(!t)return;var rm=function(){if(t&&t.parentNode)t.parentNode.removeChild(t)};if(b)b.addEventListener("click",rm);window.setTimeout(rm,5000)})();</script>';
	}

	/**
	 * Enqueue EvolutionCache Admin UI CSS & JS strictly on our own settings screen.
	 */
	public static function enqueueAssets( string $hook ): void {
		if ( 'toplevel_page_' . self::PAGE !== $hook ) {
			return;
		}
		$base = plugins_url( 'includes/Assets/', FEATHERCACHE_FILE );
		wp_enqueue_style( 'evolutioncache-admin', $base . 'admin.css', array(), FEATHERCACHE_VERSION );
		wp_enqueue_script( 'evolutioncache-admin', $base . 'admin.js', array(), FEATHERCACHE_VERSION, true );

		$s           = Options::all();
		$warmer      = Warmer::status();
		$hasRem      = ! empty( $warmer['has_remaining'] );
		$imgStatus   = ( class_exists( '\\FeatherCache\\Opt\\ImageQueue' ) && method_exists( Opt\ImageQueue::class, 'status' ) )
			? Opt\ImageQueue::status()
			: array();
		$imgOptOn    = ! empty( $s['img_avif_webp'] ) || ! empty( $s['img_opt'] );
		$imgCodecOk  = ! empty( $imgStatus['webp'] ) || ! empty( $imgStatus['avif'] );
		$imgScanDone = ! array_key_exists( 'scan_complete', $imgStatus ) || ! empty( $imgStatus['scan_complete'] );
		$imgActive   = ( (int) ( $imgStatus['queued'] ?? 0 ) > 0 )
			|| ! empty( $imgStatus['running'] )
			|| ( $imgOptOn && $imgCodecOk && ! $imgScanDone );

		wp_localize_script(
			'evolutioncache-admin',
			'ecAdminConfig',
			array(
				'warmerUrl'             => rest_url( 'evolutioncache/v1/warmer' ),
				'warmerTickUrl'         => rest_url( 'evolutioncache/v1/warmer/tick' ),
				'imagesTickUrl'         => rest_url( 'evolutioncache/v1/images/tick' ),
				'restNonce'             => wp_create_nonce( 'wp_rest' ),
				'warmerRunning'         => ! empty( $warmer['running'] ),
				'warmerPending'         => ! empty( $warmer['pending'] ),
				'warmerHasRemaining'    => $hasRem,
				'warmerLoopbackBlocked' => ! empty( $warmer['loopback_blocked'] ),
				'imagesActive'          => $imgActive,
				'imgOptEnabled'         => ( $imgOptOn && $imgCodecOk ),
				'cliServer'             => ( 'cli-server' === PHP_SAPI ),
				'warmerUpdatedAt'       => (int) ( $warmer['updated_at'] ?? 0 ),
				'fcMsg'                 => isset( $_GET['fc-msg'] ) ? sanitize_key( wp_unslash( $_GET['fc-msg'] ) ) : '',
				'i18n'          => array(
					'copied'         => '已复制',
					'copy'           => '复制',
					'reveal'         => '显示密钥',
					'hide'           => '隐藏密钥',
					'confirmRotate'  => '重新生成后，旧的 API 密钥和内部 SWR 签名将立即失效。确定继续吗？',
					'confirmReset'   => '确定恢复双 100 推荐默认配置吗？（当前 API 密钥会被保留）',
					'unsaved'        => '有未保存的设置更改',
					'saved'          => '所有设置已同步',
					'running'        => '预热运行中',
					'idle'           => '预热空闲',
					'doneLabel'      => '已暖',
					'skippedLabel'   => '跳过已热',
					'failedLabel'    => '失败',
					'totalLabel'     => '总计',
					'filesUnit'      => '文件',
					'pagesLabel'     => '页面变体',
					'assetsLabel'    => '资产',
					'criticalLabel'  => 'Critical',
					'imgRunning'     => '转码运行中',
					'imgReady'       => '转码就绪',
					'imgIdle'        => '空闲',
					'imgDoneLabel'   => '已完成',
					'imgQueuedLabel' => '待转',
					'imgDimsLabel'   => '尺寸索引',
					'imgIdleMeta'    => '队列空闲',
				),
			)
		);
	}

	/**
	 * Diff-aware option update hook:
	 *  - Always recompiles config.json v3, refreshes drop-in, and syncs warmer cron.
	 *  - Auto-flushes page cache ONLY when rendering/caching keys change
	 *    (skips api_key, warmer_enabled, warmer_limit, purge_mode, purge_on_save).
	 *
	 * @param mixed $oldValue
	 * @param mixed $newValue
	 */
	public static function onSettingsUpdated( $oldValue, $newValue ): void {
		Dropin::writeConfig();
		Dropin::ensureRuntime( true );
		Warmer::syncSchedule();

		if ( self::$suppressAutoFlush || ! is_array( $oldValue ) || ! is_array( $newValue ) ) {
			return;
		}

		// Compare effective values against Options::defaults() so legacy installs missing newly added
		// option keys never suffer a false-positive full cache flush when saving unrelated settings.
		$defaults = Options::defaults();
		$keys     = array_unique( array_merge( array_keys( $oldValue ), array_keys( $newValue ) ) );
		$changed  = false;
		foreach ( $keys as $k ) {
			if ( in_array( $k, self::NON_FLUSH_KEYS, true ) ) {
				continue;
			}
			$prev = array_key_exists( $k, $oldValue ) ? $oldValue[ $k ] : ( $defaults[ $k ] ?? null );
			$next = array_key_exists( $k, $newValue ) ? $newValue[ $k ] : ( $defaults[ $k ] ?? null );
			if ( in_array( $k, Options::BOOL_KEYS, true ) ) {
				$prev = empty( $prev ) ? 0 : 1;
				$next = empty( $next ) ? 0 : 1;
			} elseif ( isset( Options::INT_RANGES[ $k ] ) ) {
				$prev = (int) $prev;
				$next = (int) $next;
			}
			if ( $prev !== $next ) {
				$changed = true;
				break;
			}
		}

		if ( $changed ) {
			CacheStore::flush( false );
			self::setUserToast( '已自动清空旧页面缓存，最新配置将在下次访问时立即生效。' );
		}
	}

	/**
	 * Frontend & wp-admin toolbar dropdown with native .ab-icon::before glyph.
	 *
	 * @param mixed $bar
	 */
	public static function adminBar( $bar ): void {
		if ( ! current_user_can( 'manage_options' ) || ! ( $bar instanceof \WP_Admin_Bar ) ) {
			return;
		}

		$bar->add_node(
			array(
				'id'    => 'evolutioncache',
				'title' => '<span class="ab-icon dashicons-before" aria-hidden="true"></span><span class="ab-label">EvolutionCache</span>',
				'href'  => admin_url( 'admin.php?page=' . self::PAGE ),
				'meta'  => array(
					'title' => 'EvolutionCache 缓存管理',
				),
			)
		);

		// Frontend-only: one-click purge for the current page.
		if ( ! is_admin() ) {
			$reqUri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '/';
			$path   = (string) wp_parse_url( $reqUri, PHP_URL_PATH );
			$path   = ( '' !== $path && '/' === $path[0] && 0 !== strpos( $path, '//' ) ) ? $path : '/';

			$bar->add_node(
				array(
					'id'     => 'evolutioncache-purge-current',
					'parent' => 'evolutioncache',
					'title'  => '清除当前页缓存',
					'href'   => wp_nonce_url(
						add_query_arg(
							array(
								'action'  => 'feathercache_purge_current',
								'ec_path' => $path,
							),
							admin_url( 'admin-post.php' )
						),
						'feathercache_purge_current'
					),
				)
			);
		}

		$bar->add_node(
			array(
				'id'     => 'evolutioncache-flush',
				'parent' => 'evolutioncache',
				'title'  => '清空页面缓存',
				'href'   => wp_nonce_url( admin_url( 'admin-post.php?action=feathercache_flush' ), 'feathercache_flush' ),
			)
		);

		$bar->add_node(
			array(
				'id'     => 'evolutioncache-flush-all',
				'parent' => 'evolutioncache',
				'title'  => '清空缓存 + 优化资产',
				'href'   => wp_nonce_url( admin_url( 'admin-post.php?action=feathercache_flush&include_assets=1' ), 'feathercache_flush' ),
			)
		);

		$bar->add_node(
			array(
				'id'     => 'evolutioncache-settings',
				'parent' => 'evolutioncache',
				'title'  => '打开插件设置',
				'href'   => admin_url( 'admin.php?page=' . self::PAGE ),
			)
		);
	}

	/**
	 * Register top-level WP Admin menu with a pure-fill black SVG data-URI icon
	 * (compatible with WP svg-painter.js across all 9 admin color schemes).
	 */
	public static function menu(): void {
		$svg  = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="black" d="M11.6 1.5L4.2 10.6h4.9L7.9 18.5l7.9-9.7h-4.9l.7-7.3z"/></svg>';
		$icon = 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore

		add_menu_page(
			'EvolutionCache',
			'EvolutionCache',
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render' ),
			$icon,
			81
		);
	}

	public static function register(): void {
		register_setting(
			'feathercache',
			Options::OPT,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( Options::class, 'sanitize' ),
				'default'           => Options::defaults(),
			)
		);
	}

	public static function actionLinks( array $links ): array {
		array_unshift(
			$links,
			'<a href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ) . '">' . esc_html__( 'Settings', 'feathercache' ) . '</a>'
		);
		return $links;
	}

	public static function handleFlush(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'feathercache' ) );
		}
		check_admin_referer( 'feathercache_flush' );

		$includeAssets = ! empty( $_REQUEST['include_assets'] );
		CacheStore::flush( $includeAssets );
		Dropin::writeConfig();

		$referer = wp_get_referer();
		$isOwn   = is_string( $referer ) && false !== strpos( $referer, 'page=' . self::PAGE );

		// Preserve referer seamlessly when triggered from toolbar on frontend or other wp-admin pages.
		if ( is_string( $referer ) && '' !== $referer && ! $isOwn ) {
			self::setUserToast( $includeAssets ? 'EvolutionCache：页面缓存与静态优化资产已全部清空。' : 'EvolutionCache：页面缓存已清空。' );
			wp_safe_redirect( $referer );
			exit;
		}

		$tab = self::requestedTabFromPost();
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'   => self::PAGE,
					'tab'    => $tab,
					'fc-msg' => $includeAssets ? 'flushed_all' : 'flushed',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	public static function handleWarm(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'feathercache' ) );
		}
		if ( 'POST' !== strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
			wp_die( esc_html__( 'Method not allowed.', 'feathercache' ), '', array( 'response' => 405 ) );
		}
		check_admin_referer( 'feathercache_warm' );

		// Persist pending/reset state BEFORE scheduling WP-Cron / spawn_cron so the spawned worker never races stale state.
		Warmer::requestWarm( 0, true, array(), true, false );

		// Schedule at time() (<= microtime(true)) so WP-Cron / system cron immediately picks up the ready event!
		wp_schedule_single_event( time(), Warmer::CRON_NOW, array( 0, true ) );
		if ( ! ( defined( 'DISABLE_WP_CRON' ) && constant( 'DISABLE_WP_CRON' ) )
			&& 'cli-server' !== PHP_SAPI
			&& 'cli' !== PHP_SAPI
			&& function_exists( 'spawn_cron' ) ) {
			@spawn_cron();
		}

		$tab = self::requestedTabFromPost();
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'   => self::PAGE,
					'tab'    => $tab,
					'fc-msg' => 'warming',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Precision URL purge POST handler (Overview tab).
	 */
	public static function handlePurge(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'feathercache' ) );
		}
		if ( 'POST' !== strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
			wp_die( esc_html__( 'Method not allowed.', 'feathercache' ), '', array( 'response' => 405 ) );
		}
		check_admin_referer( 'feathercache_purge' );

		$raw   = isset( $_POST['purge_urls'] ) ? (string) wp_unslash( $_POST['purge_urls'] ) : '';
		$soft  = ! empty( $_POST['soft_purge'] );
		$lines = Options::parseLines( $raw );
		$clean = array();

		foreach ( array_slice( $lines, 0, 100 ) as $u ) {
			if ( '/' === $u[0] && 0 !== strpos( $u, '//' ) ) {
				$clean[] = $u;
			} elseif ( Warmer::isOwnUrl( $u ) ) {
				$clean[] = $u;
			}
		}

		if ( empty( $clean ) ) {
			wp_safe_redirect(
				add_query_arg(
					array(
						'page'   => self::PAGE,
						'tab'    => 'overview',
						'fc-msg' => 'purge_empty',
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
		}

		$res = PurgeIndex::purgeUrls( $clean, $soft );

		if ( ! $soft && ! empty( $res['urls'] ) && class_exists( Warmer::class ) ) {
			$abs = array();
			foreach ( $res['urls'] as $p ) {
				$abs[] = Dropin::canonicalHomeUrl( (string) $p );
			}
			Warmer::enqueuePriority( $abs );
			Warmer::requestWarm( 0, false );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'     => self::PAGE,
					'tab'      => 'overview',
					'fc-msg'   => $soft ? 'purged_soft' : 'purged',
					'fc-count' => count( $res['urls'] ),
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Frontend toolbar "清除当前页缓存" handler — stays on referer with user-scoped toast.
	 */
	public static function handlePurgeCurrent(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'feathercache' ) );
		}
		check_admin_referer( 'feathercache_purge_current' );

		$referer = wp_get_referer();
		$path    = isset( $_REQUEST['ec_path'] ) ? trim( (string) wp_unslash( $_REQUEST['ec_path'] ) ) : '';
		if ( '' === $path || '/' !== $path[0] || 0 === strpos( $path, '//' ) || strlen( $path ) > 1024 ) {
			$path = ( is_string( $referer ) && '' !== $referer ) ? (string) wp_parse_url( $referer, PHP_URL_PATH ) : '/';
		}
		if ( '' === $path || '/' !== $path[0] || 0 === strpos( $path, '//' ) ) {
			$path = '/';
		}

		$res = PurgeIndex::purgeUrls( array( $path ), false );
		if ( ! empty( $res['urls'] ) && class_exists( Warmer::class ) ) {
			$abs = array();
			foreach ( $res['urls'] as $p ) {
				$abs[] = Dropin::canonicalHomeUrl( (string) $p );
			}
			Warmer::enqueuePriority( $abs );
			Warmer::requestWarm( 0, false );
		}
		self::setUserToast( 'EvolutionCache：已精准清除当前页缓存（' . $path . '）。' );

		if ( is_string( $referer ) && '' !== $referer ) {
			wp_safe_redirect( $referer );
			exit;
		}
		wp_safe_redirect( Dropin::canonicalHomeUrl( $path ) );
		exit;
	}

	/**
	 * Atomically rotate the AI takeover API secret (also rotates SWR HMAC secret).
	 */
	public static function handleRegenKey(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'feathercache' ) );
		}
		if ( 'POST' !== strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
			wp_die( esc_html__( 'Method not allowed.', 'feathercache' ), '', array( 'response' => 405 ) );
		}
		check_admin_referer( 'feathercache_regen_key' );

		Options::rotateApiKey();
		Dropin::writeConfig();

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'   => self::PAGE,
					'tab'    => 'ai',
					'fc-msg' => 'key',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Reset settings to v2.0 dual-100 defaults while preserving the existing API key.
	 */
	public static function handleReset(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'feathercache' ) );
		}
		if ( 'POST' !== strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
			wp_die( esc_html__( 'Method not allowed.', 'feathercache' ), '', array( 'response' => 405 ) );
		}
		check_admin_referer( 'feathercache_reset' );

		$apiKey             = Options::ensureApiKey();
		$defaults           = Options::defaults();
		$defaults['api_key'] = $apiKey;

		// Prevent duplicate toast from onSettingsUpdated; explicit fc-msg=reset banner handles it.
		remove_action( 'update_option_' . Options::OPT, array( __CLASS__, 'onSettingsUpdated' ), 10 );
		update_option( Options::OPT, $defaults, false );
		add_action( 'update_option_' . Options::OPT, array( __CLASS__, 'onSettingsUpdated' ), 10, 2 );

		CacheStore::flush( false );
		Dropin::writeConfig();
		Dropin::ensureRuntime( true );
		Warmer::syncSchedule();

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'   => self::PAGE,
					'tab'    => 'overview',
					'fc-msg' => 'reset',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Force a fresh GitHub Releases check & refresh WP native update_plugins transient.
	 */
	public static function handleCheckUpdate(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'feathercache' ) );
		}
		if ( 'POST' !== strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
			wp_die( esc_html__( 'Method not allowed.', 'feathercache' ), '', array( 'response' => 405 ) );
		}
		check_admin_referer( 'feathercache_check_update' );

		$res = Updater::forceCheck();
		$msg = ! $res['ok']
			? 'update_error'
			: ( $res['update_available'] ? 'update_found' : 'update_latest' );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'   => self::PAGE,
					'tab'    => self::requestedTabFromPost(),
					'fc-msg' => $msg,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Toggle WordPress native auto-updates (`auto_update_plugins`) for EvolutionCache.
	 */
	public static function handleToggleAutoUpdate(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'feathercache' ) );
		}
		if ( 'POST' !== strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
			wp_die( esc_html__( 'Method not allowed.', 'feathercache' ), '', array( 'response' => 405 ) );
		}
		check_admin_referer( 'feathercache_toggle_autoupdate' );

		$enable = ! empty( $_POST['ec_autoupdate'] );
		$state  = Updater::setAutoUpdate( $enable );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'   => self::PAGE,
					'tab'    => self::requestedTabFromPost(),
					'fc-msg' => $state ? 'autoupdate_on' : 'autoupdate_off',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Capability-gated global admin notices (foreign drop-in, write errors, toast on other admin pages).
	 */
	public static function notices(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$isOwnPage = isset( $_GET['page'] ) && self::PAGE === $_GET['page'];

		// On non-EvolutionCache wp-admin screens, display and clear any user-scoped toast.
		if ( ! $isOwnPage ) {
			$toast = self::consumeUserToast();
			if ( '' !== $toast ) {
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $toast ) . '</p></div>';
			}
		}

		$foreign = Dropin::foreignDropinExists();
		$err     = get_transient( 'feathercache_install_error' );

		if ( $foreign ) {
			echo '<div class="notice notice-error"><p><strong>EvolutionCache：</strong>' . esc_html__( '检测到其他缓存插件占用了 advanced-cache.php，EvolutionCache 未接管页面缓存（其余前端优化正常）。请先停用冲突插件再激活 EvolutionCache。', 'feathercache' ) . '</p></div>';
			return;
		}

		if ( 'dropin_write' === $err ) {
			echo '<div class="notice notice-error"><p><strong>EvolutionCache：</strong>' . esc_html__( '无法写入 wp-content/advanced-cache.php（目录权限不足），页面缓存未启用。', 'feathercache' ) . '</p></div>';
			return;
		}

		if ( ! defined( 'WP_CLI' ) ) {
			$s       = Options::all();
			$wpCache = defined( 'WP_CACHE' ) && true === constant( 'WP_CACHE' );
			if ( ! empty( $s['page_cache'] ) && ( ! Dropin::isOurs() || ! $wpCache ) ) {
				$reason = ! Dropin::isOurs()
					? 'wp-content/advanced-cache.php 未安装'
					: 'wp-config.php 中 WP_CACHE 未设为 true';
				echo '<div class="notice notice-warning"><p><strong>EvolutionCache：</strong>' . esc_html( '页面缓存 drop-in 未完全生效（' . $reason . '）。请停用再重新激活插件，或检查 wp-config.php 写权限。' ) . '</p></div>';
			}
		}
	}

	/**
	 * Render the EvolutionCache v2.0 Control Surface.
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$s         = Options::all();
		$stats     = CacheStore::stats();
		$warmer    = Warmer::status();
		$imgStatus = ( class_exists( '\\FeatherCache\\Opt\\ImageQueue' ) && method_exists( Opt\ImageQueue::class, 'status' ) )
			? Opt\ImageQueue::status()
			: array( 'webp' => false, 'avif' => false, 'queued' => 0, 'done' => 0, 'blacklisted' => 0, 'dims_cached' => 0 );
		$updStatus = class_exists( __NAMESPACE__ . '\\Updater' )
			? Updater::status()
			: array( 'enabled' => true, 'current' => FEATHERCACHE_VERSION, 'latest' => '', 'update_available' => false, 'checked_at' => 0, 'url' => '', 'auto_update' => false, 'error' => false );

		$lastFlsh  = (int) get_option( 'feathercache_last_flush' );
		$lastWarm  = (int) get_option( 'feathercache_last_warm' );
		$dropinOk  = Dropin::isOurs();
		$foreign   = Dropin::foreignDropinExists();
		$wpCache   = defined( 'WP_CACHE' ) && true === constant( 'WP_CACHE' );
		$brAvail   = function_exists( 'brotli_compress' );
		$lsDetect  = ServerBridge::isLiteSpeed();
		$activeTab = self::currentTab();

		// 5-state live status pill.
		if ( $foreign ) {
			$pillClass = 'ec-pill--err';
			$pillLabel = 'Drop-in 冲突';
		} elseif ( empty( $s['page_cache'] ) ) {
			$pillClass = 'ec-pill--info';
			$pillLabel = '仅前端优化模式';
		} elseif ( $dropinOk && $wpCache ) {
			$pillClass = 'ec-pill--ok';
			$pillLabel = '运行中 · Drop-in + WP_CACHE';
		} elseif ( $dropinOk && ! $wpCache ) {
			$pillClass = 'ec-pill--warn';
			$pillLabel = 'WP_CACHE 未开启';
		} else {
			$pillClass = 'ec-pill--warn';
			$pillLabel = 'Drop-in 未安装';
		}

		// Warmer percentage & cron health.
		$wTotal     = (int) $warmer['total'];
		$wCompleted = $wTotal > 0 ? min( (int) $warmer['done'] + (int) $warmer['skipped'] + (int) $warmer['failed'], $wTotal ) : 0;
		$wPct       = $wTotal > 0 ? (int) round( ( $wCompleted / $wTotal ) * 100 ) : 0;
		$wActive    = ! empty( $warmer['running'] ) || ! empty( $warmer['pending'] ) || ! empty( $warmer['has_remaining'] );
		$cronHealth = ( isset( $warmer['cron_health'] ) && is_array( $warmer['cron_health'] ) ) ? $warmer['cron_health'] : Warmer::cronHealth();

		// Image queue telemetry & progress.
		$imgOptOn    = ! empty( $s['img_avif_webp'] ) || ! empty( $s['img_opt'] );
		$imgCodecOk  = ! empty( $imgStatus['webp'] ) || ! empty( $imgStatus['avif'] );
		$imgQueued   = (int) ( $imgStatus['queued'] ?? 0 );
		$imgDone     = (int) ( $imgStatus['done'] ?? 0 );
		$imgTotal    = (int) ( $imgStatus['total'] ?? ( $imgDone + $imgQueued ) );
		$imgDims     = (int) ( $imgStatus['dims_cached'] ?? 0 );
		$imgScanDone = ! array_key_exists( 'scan_complete', $imgStatus ) || ! empty( $imgStatus['scan_complete'] );
		$imgActive   = ( $imgQueued > 0 || ! empty( $imgStatus['running'] ) || ( $imgOptOn && $imgCodecOk && ! $imgScanDone ) );
		$imgBarPct   = $imgTotal > 0 ? max( 0, min( 100, (int) round( ( $imgDone / $imgTotal ) * 100 ) ) ) : 0;
		if ( $imgActive ) {
			$imgPillClass = 'ec-pill--info';
			$imgPillLabel = '转码运行中';
		} elseif ( $imgTotal > 0 ) {
			$imgPillClass = 'ec-pill--ok';
			$imgPillLabel = '转码就绪';
		} else {
			$imgPillClass = 'ec-pill--muted';
			$imgPillLabel = '空闲';
		}

		// Action banner text (from fc-msg or user toast transient).
		$banner = self::resolveActionBanner();

		// API key (masked by default; full value placed in data attribute for reveal/copy).
		$rawKey    = Options::ensureApiKey();
		$maskedKey = Options::maskedApiKey();
		if ( '' === $maskedKey && '' !== $rawKey ) {
			$maskedKey = str_repeat( '*', 12 ) . substr( $rawKey, -4 );
		}

		$restStatus  = rest_url( 'evolutioncache/v1/status' );
		$restPurge   = rest_url( 'evolutioncache/v1/purge' );
		$restFlush   = rest_url( 'evolutioncache/v1/flush' );
		$restWarm    = rest_url( 'evolutioncache/v1/warm' );
		$restWarmer  = rest_url( 'evolutioncache/v1/warmer' );
		$restTick    = rest_url( 'evolutioncache/v1/warmer/tick' );
		$restImgTick = rest_url( 'evolutioncache/v1/images/tick' );
		$restCrit    = rest_url( 'evolutioncache/v1/critical-css' );
		$restSett    = rest_url( 'evolutioncache/v1/settings' );

		$curlSnippet = "KEY=\"YOUR_EVOLUTIONCACHE_API_KEY\"\n"
			. "# 1. 健康状态体检\n"
			. 'curl -s -H "X-EvolutionCache-Key: $KEY" ' . $restStatus . "\n\n"
			. "# 2. 精准清除指定页面（自动覆盖多语种与分页变体）\n"
			. 'curl -s -X POST -H "X-EvolutionCache-Key: $KEY" -H "Content-Type: application/json" -d \'{"urls":["/","/ar/"],"soft":false}\' ' . $restPurge . "\n\n"
			. "# 3. 启动断点游标预热\n"
			. 'curl -s -X POST -H "X-EvolutionCache-Key: $KEY" -H "Content-Type: application/json" -d \'{"limit":100,"reset":true}\' ' . $restWarm;

		$cliSnippet = "wp evolutioncache status\n"
			. "wp evolutioncache purge / /ar/ [--soft]\n"
			. "wp evolutioncache flush [--assets]\n"
			. "wp evolutioncache warm --limit=200 --budget=0 --reset\n"
			. 'wp evolutioncache config';

		$nginxSnippet = "# 阻止直接访问缓存目录；assets/ 内嵌正则阻断隐藏文件(.htaccess)与 .php 源码泄漏\n"
			. "location ^~ /wp-content/cache/feathercache/assets/ {\n"
			. "    location ~ (?:/\\.|\\.php$) {\n"
			. "        deny all;\n"
			. "    }\n"
			. "    add_header Cache-Control \"public, max-age=31536000, immutable\";\n"
			. "    try_files \$uri =404;\n"
			. "}\n"
			. "location ^~ /wp-content/cache/feathercache/ {\n"
			. "    deny all;\n"
			. '}';

		$opt = Options::OPT;
		?>
		<div class="wrap ec-wrap">
			<div id="ec-sr-live" class="ec-sr-live" aria-live="polite" aria-atomic="true"></div>

			<!-- Branded Masthead (zero .notice elements inside so WP common.js never relocates notices here) -->
			<header class="ec-masthead">
				<div class="ec-brand">
					<span class="ec-brand-mark" aria-hidden="true">
						<svg width="22" height="22" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M11.6 1.5L4.2 10.6h4.9L7.9 18.5l7.9-9.7h-4.9l.7-7.3z"/></svg>
					</span>
					<div class="ec-brand-copy">
						<div class="ec-brand-title-row">
							<h1 class="ec-title">EvolutionCache</h1>
							<span class="ec-ver-badge ec-num">v<?php echo esc_html( FEATHERCACHE_VERSION ); ?></span>
							<span class="ec-pill <?php echo esc_attr( $pillClass ); ?>">
								<span class="ec-pill-dot" aria-hidden="true"></span><?php echo esc_html( $pillLabel ); ?>
							</span>
						</div>
						<p class="ec-brand-sub">面向现代 AI 建站 WordPress 的整页缓存与双 100 前端引擎 · 零外网请求 · 全链路 Fail-Open</p>
					</div>
				</div>

				<div class="ec-masthead-actions">
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ec-inline-form">
						<input type="hidden" name="action" value="feathercache_flush">
						<input type="hidden" name="ec_tab" value="<?php echo esc_attr( $activeTab ); ?>">
						<?php wp_nonce_field( 'feathercache_flush' ); ?>
						<button type="submit" class="button button-primary ec-btn">
							<svg width="15" height="15" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M10 3a7 7 0 1 0 6.32 10.02l-1.8-.86A5 5 0 1 1 10 5v2.5l4-3.5L10 .5V3z"/></svg>
							<span>清空页面缓存</span>
						</button>
					</form>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ec-inline-form">
						<input type="hidden" name="action" value="feathercache_warm">
						<input type="hidden" name="ec_tab" value="<?php echo esc_attr( $activeTab ); ?>">
						<?php wp_nonce_field( 'feathercache_warm' ); ?>
						<button type="submit" class="button ec-btn">
							<svg width="15" height="15" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M10.8 2.2c.2 2.4-1.3 3.8-2.3 5-1.1 1.3-2 2.4-2 4.3a3.5 3.5 0 0 0 7 0c0-1.6-.8-2.8-1.6-3.7-.3 1.2-1.1 1.8-1.9 1.8.8-1.6 1.5-4.3.8-7.4z"/></svg>
							<span>立即预热</span>
						</button>
					</form>
				</div>
			</header>

			<hr class="wp-header-end">

			<?php
			if ( function_exists( 'settings_errors' ) ) {
				settings_errors();
			}
			?>

			<?php if ( null !== $banner ) : ?>
				<div class="ec-banner ec-banner--<?php echo esc_attr( $banner['type'] ); ?>" role="status">
					<p><?php echo esc_html( $banner['text'] ); ?></p>
					<button type="button" class="ec-banner-close" data-ec-dismiss aria-label="关闭提示">&times;</button>
				</div>
			<?php endif; ?>

			<?php if ( ! empty( $cronHealth['needs_notice'] ) ) : ?>
				<?php
				$cronSnippet = '* * * * * curl -s "' . Dropin::canonicalHomeUrl( '/wp-cron.php?doing_wp_cron' ) . "\" >/dev/null 2>&1\n"
					. '# 或通过 REST 触发：curl -s -X POST -H "X-EvolutionCache-Key: YOUR_API_KEY" "' . $restWarm . '"';
				if ( ! empty( $cronHealth['disabled'] ) ) {
					$cronTitle = '检测到 DISABLE_WP_CRON 已开启（WP-Cron 未自动运行）';
					$cronBody  = '当前未检测到近期 WP-Cron 心跳。EvolutionCache 已开启后台自动预热（访客请求结束或打开本面板时将自动推进队列，零前台 TTFB 阻塞）；如需无人值守定时巡检，建议配置系统 Cron。';
				} elseif ( ! empty( $cronHealth['loopback_blocked'] ) ) {
					$cronTitle = '检测到服务器回环请求受限（已自动切换无阻塞协同预热）';
					$cronBody  = '站点回环抓取 WP-Cron / Sitemap 受阻（如 WAF 403 或本地单线程服务）。打开本管理页时将自动协同推进预热，亦可使用系统 Cron 或 WP-CLI 定时运行。';
				} else {
					$cronTitle = 'WP-Cron 近期未检测到运行心跳';
					$cronBody  = 'WP-Cron 调度已逾期或尚未触发。EvolutionCache 仍会在后台自动推进待预热队列，您也可以配置系统 Cron 保障每小时准时巡检。';
				}
				?>
				<div class="ec-cron-notice" role="status">
					<div class="ec-cron-notice-main">
						<div class="ec-cron-notice-title">
							<svg width="16" height="16" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M10 2a8 8 0 1 0 0 16 8 8 0 0 0 0-16zm1 11H9V9h2v4zm0-6H9V5h2v2z"/></svg>
							<span><?php echo esc_html( $cronTitle ); ?></span>
						</div>
						<p class="ec-cron-notice-desc"><?php echo esc_html( $cronBody ); ?></p>
					</div>
					<details class="ec-cron-notice-details">
						<summary>查看推荐系统 Cron / REST 命令</summary>
						<div class="ec-code-block" style="margin-top:8px">
							<div class="ec-code-head">
								<span>crontab · WP-Cron / REST 触发</span>
								<button type="button" class="ec-code-copy" data-ec-copy-target="ec-code-cron">复制</button>
							</div>
							<pre id="ec-code-cron" class="ec-code-pre"><?php echo esc_html( $cronSnippet ); ?></pre>
						</div>
					</details>
				</div>
			<?php endif; ?>

			<!-- 4-Column Bento Telemetry Strip -->
			<section class="ec-bento" aria-label="运行遥测概览">
				<!-- Card 1: Delivery & Compression -->
				<article class="ec-kpi">
					<div class="ec-kpi-head">
						<span class="ec-kpi-label">交付与压缩层</span>
					</div>
					<div class="ec-kpi-chips">
						<span class="ec-chip <?php echo ( $brAvail && ! empty( $s['brotli'] ) ) ? 'ec-chip--on' : ''; ?>">
							Brotli L9: <?php echo $brAvail ? ( ! empty( $s['brotli'] ) ? '就绪' : '关闭' ) : '未装扩展'; ?>
						</span>
						<span class="ec-chip <?php echo ! empty( $s['gzip'] ) ? 'ec-chip--on' : ''; ?>">
							Gzip L9: <?php echo ! empty( $s['gzip'] ) ? '开启' : '关闭'; ?>
						</span>
						<span class="ec-chip <?php echo ( $lsDetect && ! empty( $s['litespeed_bridge'] ) ) ? 'ec-chip--info' : ''; ?>">
							LiteSpeed: <?php echo $lsDetect ? ( ! empty( $s['litespeed_bridge'] ) ? '已联动' : '已关闭' ) : '未检测'; ?>
						</span>
					</div>
					<div class="ec-kpi-meta ec-num">
						TTL <?php echo esc_html( number_format_i18n( (int) $s['cache_ttl'] ) ); ?>s · SWR <?php echo esc_html( number_format_i18n( (int) $s['cache_swr'] ) ); ?>s
					</div>
				</article>

				<!-- Card 2: Cache Storage Breakdown -->
				<article class="ec-kpi">
					<div class="ec-kpi-head">
						<span class="ec-kpi-label">缓存磁盘占用</span>
						<span id="ec-stat-files" class="ec-chip ec-num"><?php echo esc_html( number_format_i18n( $stats['files'] ) ); ?> 文件</span>
					</div>
					<div id="ec-stat-bytes" class="ec-kpi-value ec-num"><?php echo esc_html( (string) size_format( (int) $stats['bytes'] ) ?: '0 B' ); ?></div>
					<div id="ec-stat-meta" class="ec-kpi-meta ec-num">
						页面变体 <?php echo esc_html( number_format_i18n( $stats['pages'] ) ); ?> (<?php echo esc_html( (string) size_format( (int) $stats['page_bytes'] ) ?: '0 B' ); ?>) · 资产 <?php echo esc_html( number_format_i18n( $stats['assets'] ) ); ?> · Critical <?php echo esc_html( number_format_i18n( $stats['critical'] ) ); ?>
					</div>
				</article>

				<!-- Card 3: Live Cursor Warmer Progress -->
				<article class="ec-kpi">
					<div class="ec-kpi-head">
						<span class="ec-kpi-label">断点游标预热</span>
						<span id="ec-warmer-pill" class="ec-pill <?php echo $wActive ? 'ec-pill--info' : 'ec-pill--muted'; ?>">
							<span class="ec-pill-dot" aria-hidden="true"></span>
							<span id="ec-warmer-pill-text"><?php echo $wActive ? '预热运行中' : '预热空闲'; ?></span>
						</span>
					</div>
					<div>
						<div class="ec-kpi-value ec-num" id="ec-warmer-pct"><?php echo $wTotal > 0 ? esc_html( $wPct . '%' ) : '—'; ?></div>
						<div class="ec-progress" role="progressbar" aria-label="预热进度" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?php echo esc_attr( (string) $wPct ); ?>" style="margin-top:8px">
							<div id="ec-warmer-bar" class="ec-progress-bar <?php echo ( ! $wActive && $wTotal > 0 && $wPct >= 100 ) ? 'ec-progress-bar--ok' : ''; ?>" style="inline-size:<?php echo esc_attr( (string) $wPct ); ?>%"></div>
						</div>
					</div>
					<div class="ec-kpi-meta ec-num" id="ec-warmer-meta">
						<?php if ( $wTotal > 0 ) : ?>
							已暖 <?php echo esc_html( (string) $warmer['done'] ); ?> · 跳过已热 <?php echo esc_html( (string) $warmer['skipped'] ); ?> · 失败 <?php echo esc_html( (string) $warmer['failed'] ); ?> / 总计 <?php echo esc_html( (string) $wTotal ); ?>
						<?php elseif ( $wActive ) : ?>
							后台预热队列已就绪，正在自动推进…
						<?php else : ?>
							上次预热：<?php echo esc_html( $lastWarm ? date_i18n( 'Y-m-d H:i', $lastWarm ) : '尚未执行' ); ?>
						<?php endif; ?>
					</div>
				</article>

				<!-- Card 4: Image Codecs & Async Queue -->
				<article class="ec-kpi">
					<div class="ec-kpi-head">
						<span class="ec-kpi-label">图片编解码与队列</span>
						<span id="ec-img-pill" class="ec-pill <?php echo esc_attr( $imgPillClass ); ?>">
							<span class="ec-pill-dot" aria-hidden="true"></span>
							<span id="ec-img-pill-text"><?php echo esc_html( $imgPillLabel ); ?></span>
						</span>
					</div>
					<div class="ec-kpi-mid">
						<div class="ec-kpi-chips">
							<span class="ec-chip <?php echo ! empty( $imgStatus['avif'] ) ? 'ec-chip--on' : ''; ?>">
								AVIF: <?php echo ! empty( $imgStatus['avif'] ) ? '可用' : '不支持'; ?>
							</span>
							<span class="ec-chip <?php echo ! empty( $imgStatus['webp'] ) ? 'ec-chip--on' : ''; ?>">
								WebP: <?php echo ! empty( $imgStatus['webp'] ) ? '可用' : '不支持'; ?>
							</span>
						</div>
						<div class="ec-progress" role="progressbar" aria-label="图片转码进度" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?php echo esc_attr( (string) $imgBarPct ); ?>">
							<div id="ec-img-bar" class="ec-progress-bar <?php echo ( ! $imgActive && $imgTotal > 0 && $imgBarPct >= 100 ) ? 'ec-progress-bar--ok' : ''; ?>" style="inline-size:<?php echo esc_attr( (string) $imgBarPct ); ?>%"></div>
						</div>
					</div>
					<div class="ec-kpi-meta ec-num" id="ec-img-meta">
						<?php if ( $imgTotal > 0 ) : ?>
							已完成 <?php echo esc_html( number_format_i18n( $imgDone ) ); ?> / <?php echo esc_html( number_format_i18n( $imgTotal ) ); ?> (<?php echo esc_html( (string) $imgBarPct ); ?>%) · 待转 <?php echo esc_html( number_format_i18n( $imgQueued ) ); ?> · 尺寸索引 <?php echo esc_html( number_format_i18n( $imgDims ) ); ?>
						<?php else : ?>
							队列空闲 · 尺寸索引 <?php echo esc_html( number_format_i18n( $imgDims ) ); ?>
						<?php endif; ?>
					</div>
				</article>
			</section>

			<!-- 4 Semantic Tabs -->
			<div class="ec-tabs-shell">
				<div class="ec-tablist" role="tablist" aria-label="EvolutionCache 功能导航">
					<button type="button" role="tab" id="ec-tab-overview" aria-controls="ec-panel-overview" class="ec-tab" data-ec-tab="overview" aria-selected="<?php echo 'overview' === $activeTab ? 'true' : 'false'; ?>" tabindex="<?php echo 'overview' === $activeTab ? '0' : '-1'; ?>">
						<svg width="15" height="15" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M3 3h6v6H3V3zm8 0h6v6h-6V3zM3 11h6v6H3v-6zm8 0h6v6h-6v-6z"/></svg>
						<span>总览与维护</span>
					</button>
					<button type="button" role="tab" id="ec-tab-cache" aria-controls="ec-panel-cache" class="ec-tab" data-ec-tab="cache" aria-selected="<?php echo 'cache' === $activeTab ? 'true' : 'false'; ?>" tabindex="<?php echo 'cache' === $activeTab ? '0' : '-1'; ?>">
						<svg width="15" height="15" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M10 2C5.6 2 2 3.6 2 5.5v9C2 16.4 5.6 18 10 18s8-1.6 8-3.5v-9C18 3.6 14.4 2 10 2zm0 2c3.5 0 6 1.1 6 1.5S13.5 7 10 7 4 5.9 4 5.5 6.5 4 10 4zm0 12c-3.5 0-6-1.1-6-1.5V12c1.5.9 3.6 1.3 6 1.3s4.5-.4 6-1.3v2.5c0 .4-2.5 1.5-6 1.5z"/></svg>
						<span>缓存与交付</span>
					</button>
					<button type="button" role="tab" id="ec-tab-frontend" aria-controls="ec-panel-frontend" class="ec-tab" data-ec-tab="frontend" aria-selected="<?php echo 'frontend' === $activeTab ? 'true' : 'false'; ?>" tabindex="<?php echo 'frontend' === $activeTab ? '0' : '-1'; ?>">
						<svg width="15" height="15" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M11.6 1.5L4.2 10.6h4.9L7.9 18.5l7.9-9.7h-4.9l.7-7.3z"/></svg>
						<span>前端双 100 优化</span>
					</button>
					<button type="button" role="tab" id="ec-tab-ai" aria-controls="ec-panel-ai" class="ec-tab" data-ec-tab="ai" aria-selected="<?php echo 'ai' === $activeTab ? 'true' : 'false'; ?>" tabindex="<?php echo 'ai' === $activeTab ? '0' : '-1'; ?>">
						<svg width="15" height="15" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M6.3 5.3L1.6 10l4.7 4.7 1.4-1.4L4.4 10l3.3-3.3-1.4-1.4zm7.4 0l-1.4 1.4L15.6 10l-3.3 3.3 1.4 1.4 4.7-4.7-4.7-4.7zM11.4 3l-2.8 14h2l2.8-14h-2z"/></svg>
						<span>AI 接管与开发者</span>
					</button>
				</div>
			</div>

			<!-- ==================== TAB 1: OVERVIEW ==================== -->
			<section role="tabpanel" id="ec-panel-overview" aria-labelledby="ec-tab-overview" data-ec-panel="overview" aria-hidden="<?php echo 'overview' === $activeTab ? 'false' : 'true'; ?>" class="ec-stack <?php echo 'overview' === $activeTab ? '' : 'ec-panel-hidden'; ?>">
				<div class="ec-grid-2">
					<!-- Precision URL Purge -->
					<div class="ec-card">
						<div class="ec-card-head">
							<div>
								<h2 class="ec-card-title">精准 URL 清除</h2>
								<p class="ec-card-desc">仅失效指定路径及其分页 / 语种变体，避免误伤全站缓存（每行一条，最多 100 条）。</p>
							</div>
						</div>
						<div class="ec-card-body">
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="feathercache_purge">
								<?php wp_nonce_field( 'feathercache_purge' ); ?>
								<label for="ec-purge-urls" class="ec-field-label">目标路径或本站 URL</label>
								<textarea id="ec-purge-urls" name="purge_urls" rows="4" class="ec-textarea" placeholder="/&#10;/ar/&#10;/leather-sofa-manufacturer/"></textarea>
								<div class="ec-purge-footer">
									<label class="ec-check-inline" for="ec-soft-purge">
										<input type="checkbox" id="ec-soft-purge" name="soft_purge" value="1">
										<span>软失效（SWR 后台静默重建）</span>
									</label>
									<button type="submit" class="button button-primary ec-btn">执行精准清除</button>
								</div>
							</form>
						</div>
					</div>

					<!-- Maintenance & Timestamps -->
					<div class="ec-card">
						<div class="ec-card-head">
							<div>
								<h2 class="ec-card-title">缓存维护与默认配置</h2>
								<p class="ec-card-desc">开箱即双 100 推荐配置；任何优化模块异常均自动回退原始 HTML。</p>
							</div>
						</div>
						<div class="ec-card-body">
							<dl class="ec-meta-dl ec-num">
								<div>
									<dt>上次清空时间</dt>
									<dd><?php echo esc_html( $lastFlsh ? date_i18n( 'Y-m-d H:i:s', $lastFlsh ) : '尚未清空' ); ?></dd>
								</div>
								<div>
									<dt>上次预热完成</dt>
									<dd><?php echo esc_html( $lastWarm ? date_i18n( 'Y-m-d H:i:s', $lastWarm ) : '尚未预热' ); ?></dd>
								</div>
							</dl>

							<div class="ec-action-bar">
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ec-inline-form">
									<input type="hidden" name="action" value="feathercache_flush">
									<input type="hidden" name="include_assets" value="1">
									<input type="hidden" name="ec_tab" value="overview">
									<?php wp_nonce_field( 'feathercache_flush' ); ?>
									<button type="submit" class="button ec-btn">清空缓存 + 优化资产</button>
								</form>

								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ec-inline-form" data-ec-confirm="reset">
									<input type="hidden" name="action" value="feathercache_reset">
									<?php wp_nonce_field( 'feathercache_reset' ); ?>
									<button type="submit" class="button ec-btn ec-btn-danger">恢复推荐默认配置</button>
								</form>
							</div>
							<p class="ec-field-help" style="margin-top:10px">「重置默认」会恢复所有缓存与前端优化参数为推荐值，并保留当前的 API 密钥。</p>
						</div>
					</div>
				</div>

				<!-- GitHub Releases Auto-Update Card -->
				<div class="ec-card">
					<div class="ec-card-head">
						<div>
							<h2 class="ec-card-title">GitHub 自动更新通道</h2>
							<p class="ec-card-desc">直接对接官方 GitHub Releases（仅后台/定时任务检查，零前台外连、零遥测）；更新后自动清 OPcache、刷新 Drop-in 与页面缓存。</p>
						</div>
						<span class="ec-pill <?php echo ! empty( $updStatus['update_available'] ) ? 'ec-pill--warn' : ( ! empty( $updStatus['auto_update'] ) ? 'ec-pill--ok' : 'ec-pill--muted' ); ?>">
							<span class="ec-pill-dot" aria-hidden="true"></span>
							<?php
							if ( ! empty( $updStatus['update_available'] ) ) {
								echo esc_html( '发现新版本 v' . $updStatus['latest'] );
							} elseif ( ! empty( $updStatus['auto_update'] ) ) {
								echo 'WP 自动更新已开启';
							} else {
								echo '手动更新模式';
							}
							?>
						</span>
					</div>
					<div class="ec-card-body">
						<dl class="ec-meta-dl ec-num">
							<div>
								<dt>当前安装版本</dt>
								<dd>v<?php echo esc_html( FEATHERCACHE_VERSION ); ?></dd>
							</div>
							<div>
								<dt>GitHub 最新 Release</dt>
								<dd>
									<?php if ( '' !== $updStatus['latest'] ) : ?>
										v<?php echo esc_html( $updStatus['latest'] ); ?>
									<?php elseif ( ! empty( $updStatus['error'] ) ) : ?>
										检查暂不可达（稍后自动重试）
									<?php else : ?>
										尚未检查
									<?php endif; ?>
								</dd>
							</div>
							<div>
								<dt>上次检查时间</dt>
								<dd><?php echo esc_html( ! empty( $updStatus['checked_at'] ) ? date_i18n( 'Y-m-d H:i', (int) $updStatus['checked_at'] ) : '尚未执行' ); ?></dd>
							</div>
						</dl>

						<div class="ec-action-bar">
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ec-inline-form">
								<input type="hidden" name="action" value="feathercache_check_update">
								<input type="hidden" name="ec_tab" value="overview">
								<?php wp_nonce_field( 'feathercache_check_update' ); ?>
								<button type="submit" class="button ec-btn">立即检查更新</button>
							</form>

							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ec-inline-form">
								<input type="hidden" name="action" value="feathercache_toggle_autoupdate">
								<input type="hidden" name="ec_tab" value="overview">
								<input type="hidden" name="ec_autoupdate" value="<?php echo ! empty( $updStatus['auto_update'] ) ? '0' : '1'; ?>">
								<?php wp_nonce_field( 'feathercache_toggle_autoupdate' ); ?>
								<button type="submit" class="button <?php echo ! empty( $updStatus['auto_update'] ) ? 'ec-btn' : 'button-primary ec-btn-primary'; ?>">
									<?php echo ! empty( $updStatus['auto_update'] ) ? '关闭 WP 自动更新' : '开启 WP 自动更新'; ?>
								</button>
							</form>

							<?php if ( ! empty( $updStatus['update_available'] ) ) : ?>
								<a class="button button-primary ec-btn-primary" href="<?php echo esc_url( admin_url( 'update-core.php' ) ); ?>">前往 WP 一键更新</a>
							<?php endif; ?>
						</div>
					</div>
				</div>

				<!-- Active Optimization Matrix -->
				<div class="ec-card">
					<div class="ec-card-head">
						<div>
							<h2 class="ec-card-title">双 100 优化管线状态</h2>
							<p class="ec-card-desc">按确定性顺序执行：HtmlContext → Fonts → CSS → Images → Embeds → Sections → A11y → JS → Head Slot 1/2/3。</p>
						</div>
						<div class="ec-action-bar">
							<button type="button" class="button button-small" data-ec-jump-tab="cache">调整缓存规则</button>
							<button type="button" class="button button-small" data-ec-jump-tab="frontend">调整前端优化</button>
						</div>
					</div>
					<div class="ec-card-body">
						<div class="ec-matrix">
							<?php
							$matrix = array(
								array(
									'name' => '整页静态缓存 + SWR',
									'sub'  => '纯体分离 .br / .gz / .html · ' . ( 'smart' === $s['purge_mode'] ? '精准清除' : '全站清空' ),
									'on'   => ! empty( $s['page_cache'] ),
								),
								array(
									'name' => 'CSS Critical & 低优先级延迟',
									'sub'  => '原位内联治理 · media="print" 异步 · 核心 RUCSS',
									'on'   => ! empty( $s['css_minify'] ) || ! empty( $s['css_defer'] ) || ! empty( $s['css_auto_critical'] ),
								),
								array(
									'name' => 'JavaScript 延迟执行引擎',
									'sub'  => 'delay' === $s['js_mode'] ? '交互后按序重放（超时 ' . (int) $s['js_delay_timeout'] . 'ms）' : ( 'defer' === $s['js_mode'] ? '外链自动 Defer 模式' : '已关闭' ),
									'on'   => 'off' !== $s['js_mode'],
								),
								array(
									'name' => '智能 LCP 与 AVIF/WebP 队列',
									'sub'  => 'Slot 1 Preload · 尺寸补齐 CLS=0 · 异步多断点转码',
									'on'   => ! empty( $s['img_lcp'] ) || ! empty( $s['img_avif_webp'] ) || ! empty( $s['img_dimensions'] ),
								),
								array(
									'name' => '字体治理与 Metric Override',
									'sub'  => '按语种脚本过滤 Preload · 50 常用字体零请求回退表',
									'on'   => ! empty( $s['fonts_preload'] ) || ! empty( $s['fonts_metric_override'] ),
								),
								array(
									'name' => '首屏外 Section CV & WCAG 2.5.3',
									'sub'  => 'content-visibility:auto 降 SI · 多语种无障碍标签补全',
									'on'   => ! empty( $s['section_cv_auto'] ) || ! empty( $s['a11y_fix'] ),
								),
							);
							foreach ( $matrix as $row ) :
								?>
								<div class="ec-matrix-item">
									<div>
										<div class="ec-matrix-name"><?php echo esc_html( $row['name'] ); ?></div>
										<div class="ec-matrix-sub"><?php echo esc_html( $row['sub'] ); ?></div>
									</div>
									<span class="ec-pill <?php echo $row['on'] ? 'ec-pill--ok' : 'ec-pill--muted'; ?>">
										<span class="ec-pill-dot" aria-hidden="true"></span><?php echo $row['on'] ? '已启用' : '已关闭'; ?>
									</span>
								</div>
							<?php endforeach; ?>
						</div>
					</div>
				</div>
			</section>

			<!-- ==================== SINGLE SETTINGS FORM WRAPPING TAB 2 (CACHE) + TAB 3 (FRONTEND) ==================== -->
			<form id="ec-settings-form" method="post" action="options.php">
				<?php settings_fields( 'feathercache' ); ?>

				<!-- ==================== TAB 2: CACHE & DELIVERY ==================== -->
				<section role="tabpanel" id="ec-panel-cache" aria-labelledby="ec-tab-cache" data-ec-panel="cache" aria-hidden="<?php echo 'cache' === $activeTab ? 'false' : 'true'; ?>" class="ec-stack <?php echo 'cache' === $activeTab ? '' : 'ec-panel-hidden'; ?>">
					<div class="ec-grid-2">
						<!-- Card 2A: Core Cache & TTL -->
						<div class="ec-card">
							<div class="ec-card-head">
								<div>
									<h2 class="ec-card-title">核心缓存与生命周期</h2>
									<p class="ec-card-desc">匿名访客经由独立 <code>advanced-cache.php</code> 直出，零 WordPress 启动开销。</p>
								</div>
							</div>
							<div class="ec-field-list">
								<?php
								self::renderSwitchRow( 'page_cache', '启用整页静态缓存', '关闭时仅停用整页缓存，前端 CSS / JS / 图片优化仍独立运行。', $s );
								self::renderNumberRow( 'cache_ttl', '缓存有效期 (TTL)', '默认 86,400 秒（24 小时）；发文章或改页面时会自动秒级精准清除，无需调短（300 – 2,592,000 秒）。', $s, 300, 2592000, '秒' );
								self::renderNumberRow( 'cache_swr', 'SWR 过期宽限期', 'TTL 过期后立即返回旧页并后台静默重建，消除冷缓存 TTFB 尖峰（默认 86,400 秒；0 = 关闭）。', $s, 0, 604800, '秒' );
								self::renderSwitchRow( 'mobile_cache', '移动端独立缓存视图', '按 <code>Sec-CH-UA-Mobile</code> / UA 拆分缓存。纯响应式站点建议保持关闭以节省一半磁盘与预热成本。', $s );
								?>
							</div>
						</div>

						<!-- Card 2B: Compression & Server Synergy -->
						<div class="ec-card">
							<div class="ec-card-head">
								<div>
									<h2 class="ec-card-title">预压缩与服务器协同</h2>
									<p class="ec-card-desc">写入时离线压缩至最高等级，命中时直接 <code>readfile()</code> 零 CPU 输出。</p>
								</div>
							</div>
							<div class="ec-field-list">
								<?php
								self::renderSwitchRow( 'gzip', 'Gzip (Level 9) 预压缩', '为每个缓存页面生成独立 <code>.html.gz</code> 纯体侧车文件。', $s );
								self::renderSwitchRow( 'brotli', 'Brotli (Level 9) 预压缩', '当 PHP 安装 <code>ext-brotli</code> 时自动生成 <code>.html.br</code>（未安装时无感回退 Gzip）。', $s );
								self::renderSwitchRow( 'litespeed_bridge', 'Hostinger / LiteSpeed 原生联动', '仅在 LiteSpeed 环境下输出 <code>X-LiteSpeed-Tag</code> 与按标签精准清除头。', $s );
								self::renderSwitchRow( 'serve_header', '输出 X-FeatherCache 诊断头', '在响应头中标记 <code>HIT</code> / <code>HIT-304</code> / <code>STALE</code> / <code>MISS</code> 方便排查。', $s );
								self::renderSwitchRow( 'minify_html', '安全压缩 HTML 空白与注释', '自动保护 <code>&lt;pre&gt;</code>、<code>&lt;textarea&gt;</code>、<code>&lt;script&gt;</code>、<code>&lt;style&gt;</code> 与 IE 条件注释。', $s );
								?>
							</div>
						</div>
					</div>

					<div class="ec-grid-2">
						<!-- Card 2C: Purge Strategy -->
						<div class="ec-card">
							<div class="ec-card-head">
								<div>
									<h2 class="ec-card-title">自动失效策略</h2>
									<p class="ec-card-desc">文章、商品、评论或菜单变更时的缓存更新模式。</p>
								</div>
							</div>
							<div class="ec-field-list">
								<?php self::renderSwitchRow( 'purge_on_save', '内容更新时自动清缓存', '监听文章发布/删除、评论审核、分类变更、导航更新及 WooCommerce 库存变动。', $s ); ?>
							</div>
							<div class="ec-radio-cards" role="radiogroup" aria-label="自动清除模式">
								<label class="ec-radio-card <?php echo 'smart' === $s['purge_mode'] ? 'is-selected' : ''; ?>" for="ec-opt-purge_mode-smart">
									<input type="radio" id="ec-opt-purge_mode-smart" name="<?php echo esc_attr( $opt ); ?>[purge_mode]" value="smart" <?php checked( 'smart', $s['purge_mode'] ); ?>>
									<span>
										<span class="ec-radio-card-title">精准清除 <span class="ec-rec-tag">推荐</span></span>
										<span class="ec-radio-card-desc">仅清除受影响 URL、分页、归档与多语种前缀变体，命中率最大化。</span>
									</span>
								</label>
								<label class="ec-radio-card <?php echo 'full' === $s['purge_mode'] ? 'is-selected' : ''; ?>" for="ec-opt-purge_mode-full">
									<input type="radio" id="ec-opt-purge_mode-full" name="<?php echo esc_attr( $opt ); ?>[purge_mode]" value="full" <?php checked( 'full', $s['purge_mode'] ); ?>>
									<span>
										<span class="ec-radio-card-title">全站清空</span>
										<span class="ec-radio-card-desc">任意内容变更即清空全部页面缓存（适合强联动的小站点）。</span>
									</span>
								</label>
							</div>
						</div>

						<!-- Card 2D: Warmer Schedule -->
						<div class="ec-card">
							<div class="ec-card-head">
								<div>
									<h2 class="ec-card-title">定时断点游标预热</h2>
									<p class="ec-card-desc">支持 100 子 Sitemap、CDATA 与 <code>hreflang</code> 多语种，跳过磁盘已热页面。</p>
								</div>
							</div>
							<div class="ec-field-list">
								<?php
								self::renderSwitchRow( 'warmer_enabled', '启用后台自动预热与到期续热', '安装、清缓存或到期后自动在后台无阻塞连跑预热，未过期的页面秒跳不重爬。', $s );
								self::renderNumberRow( 'warmer_limit', '单轮预热页数上限', '自动预热收集的最大 URL 数（默认 150，范围 0 – 500；手动触发在设为 0 时按 150 执行）。', $s, 0, 500, '页' );
								self::renderSwitchRow( 'github_updates', '启用 GitHub Releases 更新检查', '每 6 小时仅在后台/定时任务检测官方仓库新版本并接入 WP 原生自动更新（前台请求零外连）。', $s );
								?>
							</div>
						</div>
					</div>

					<!-- Card 2E: URL, Query, Cookie & Path Alias Rules -->
					<div class="ec-card">
						<div class="ec-card-head">
							<div>
								<h2 class="ec-card-title">URL 排除、参数归一化与路径映射</h2>
								<p class="ec-card-desc">所有规则每行一条；规则字段完整保留 <code>%xx</code> 编码与 <code>=&gt;</code> 映射箭头。</p>
							</div>
						</div>
						<div class="ec-grid-2 ec-grid-2--flush">
							<div>
								<?php
								self::renderTextareaField( 'exclude_urls', '排除缓存 URL', '支持路径前缀（如 <code>/checkout</code>）或 <code>#正则#</code>，每行一条。', $s, 4 );
								self::renderTextareaField( 'cookie_exclude', '额外绕过 Cookie 前缀', '命中前缀的访客跳过整页缓存（已内置登录态与非空 WooCommerce 购物车检测）。', $s, 3 );
								self::renderTextareaField( 'custom_path_aliases', '自定义路径映射（WP Hide 等）', '格式：<code>/对外前缀/ =&gt; /wp-content/</code>，用于定位被隐藏路径改写的本地 CSS/图片文件。', $s, 3, '/assets/ => /wp-content/' );
								?>
							</div>
							<div class="ec-split-col">
								<?php
								self::renderTextareaField( 'query_whitelist', '允许分键缓存的查询参数', '白名单内的参数会归一化排序参与缓存键，未知参数自动走动态渲染。', $s, 5 );
								self::renderTextareaField( 'query_ignore', '忽略的营销 / 广告追踪参数', '支持尾缀 <code>*</code>（如 <code>utm_*</code>）。已内置 2026 Google / Meta / TikTok / LinkedIn 全量追踪参数。', $s, 6 );
								?>
							</div>
						</div>
					</div>
				</section>

				<!-- ==================== TAB 3: FRONTEND DUAL-100 ==================== -->
				<section role="tabpanel" id="ec-panel-frontend" aria-labelledby="ec-tab-frontend" data-ec-panel="frontend" aria-hidden="<?php echo 'frontend' === $activeTab ? 'false' : 'true'; ?>" class="ec-stack <?php echo 'frontend' === $activeTab ? '' : 'ec-panel-hidden'; ?>">
					<!-- Card 3A: CSS Engine -->
					<div class="ec-card">
						<div class="ec-card-head">
							<div>
								<h2 class="ec-card-title">CSS 治理引擎</h2>
								<p class="ec-card-desc">词法级 O(N) 压缩（完整保护 <code>calc()</code> / 原生嵌套 / <code>--tw-*: ;</code>），原位治理绝不破坏层叠与 RTL。</p>
							</div>
						</div>
						<div class="ec-grid-2 ec-grid-2--flush">
							<div class="ec-field-list">
								<?php
								self::renderSwitchRow( 'css_minify', '词法安全压缩本地样式表', '重写相对 <code>url()</code> 与 <code>@import</code> 路径，按内容哈希落盘至 <code>assets/</code>。', $s );
								self::renderSwitchRow( 'css_defer', '非关键 CSS 低优先级异步加载', '使用 <code>media="print"</code> 切回原 media，不与 LCP 首屏图抢占慢速 4G 带宽。', $s );
								self::renderSwitchRow( 'css_inline_optimize', '原位压缩并去重内联 &lt;style&gt;', '保持 <code>&lt;body&gt;</code> 内联样式原地位置不变，跨块去除重复 <code>@font-face</code> 与 <code>@keyframes</code>。', $s );
								self::renderSwitchRow( 'css_auto_critical', '自动提取首屏 Critical CSS', '优先采用 REST 推送的 Mode B 关键 CSS；支持 Tailwind 转义类与桌面端 <code>@media</code>，超 20KB 自动 fail-open。', $s );
								self::renderSwitchRow( 'css_rucss_core', '精简 WordPress 核心冗余样式', '按全页 DOM 指纹保守裁剪 <code>wp-block-library</code> / <code>classic-theme-styles</code> / <code>global-styles</code>。', $s );
								self::renderSwitchRow( 'css_font_display', '补齐 @font-face font-display: swap', '消除 FOIT 白屏文字阻塞，自动补全前导分号防语法破损。', $s );
								self::renderSwitchRow( 'no_trans_boot', '首屏渲染期短时防过渡抖动 (380B)', '首两帧禁用 CSS transition/animation，杜绝异步样式就绪瞬间触发 CLS 偏移。', $s );
								?>
							</div>
							<div class="ec-split-col">
								<?php
								self::renderTextareaField( 'css_exclude', 'CSS 排除名单（保持同步阻塞加载）', '按 href 或 id 关键词匹配，每行一条。', $s, 4 );
								self::renderTextareaField( 'critical_css', '手工全局 Critical CSS', '支持子代选择器 <code>&gt;</code> 与内联 SVG Data-URI（专用清洗器仅防护 <code>&lt;/style</code> 闭合注入，上限 64KB）。', $s, 9 );
								?>
							</div>
						</div>
					</div>

					<!-- Card 3B: JavaScript Delay Engine -->
					<div class="ec-card">
						<div class="ec-card-head">
							<div>
								<h2 class="ec-card-title">JavaScript 延迟执行引擎</h2>
								<p class="ec-card-desc">原位改写 <code>type="text/ec-delay"</code>（零 <code>&lt;template&gt;</code>/<code>&lt;div&gt;</code> 包裹），跳过 <code>nomodule</code>，带单脚本防挂死超时保护。</p>
							</div>
						</div>
						<div class="ec-radio-cards" role="radiogroup" aria-label="JavaScript 加载模式">
							<label class="ec-radio-card <?php echo 'delay' === $s['js_mode'] ? 'is-selected' : ''; ?>" for="ec-opt-js_mode-delay">
								<input type="radio" id="ec-opt-js_mode-delay" name="<?php echo esc_attr( $opt ); ?>[js_mode]" value="delay" <?php checked( 'delay', $s['js_mode'] ); ?>>
								<span>
									<span class="ec-radio-card-title">交互后延迟执行 <span class="ec-rec-tag">推荐</span></span>
									<span class="ec-radio-card-desc">TBT 直冲 0ms；按序执行并重放 <code>DOMContentLoaded</code> / <code>load</code> / 首次交互点击，排除脚本自动降级 <code>defer</code>。</span>
								</span>
							</label>
							<label class="ec-radio-card <?php echo 'defer' === $s['js_mode'] ? 'is-selected' : ''; ?>" for="ec-opt-js_mode-defer">
								<input type="radio" id="ec-opt-js_mode-defer" name="<?php echo esc_attr( $opt ); ?>[js_mode]" value="defer" <?php checked( 'defer', $s['js_mode'] ); ?>>
								<span>
									<span class="ec-radio-card-title">仅外链 Defer</span>
									<span class="ec-radio-card-desc">为阻塞外链脚本补加 <code>defer</code>，尊重 <code>data-ec-keep</code> 与 <code>nomodule</code>。</span>
								</span>
							</label>
							<label class="ec-radio-card <?php echo 'off' === $s['js_mode'] ? 'is-selected' : ''; ?>" for="ec-opt-js_mode-off">
								<input type="radio" id="ec-opt-js_mode-off" name="<?php echo esc_attr( $opt ); ?>[js_mode]" value="off" <?php checked( 'off', $s['js_mode'] ); ?>>
								<span>
									<span class="ec-radio-card-title">关闭 JS 处理</span>
									<span class="ec-radio-card-desc">原样保留所有 <code>&lt;script&gt;</code> 标签不做修改。</span>
								</span>
							</label>
						</div>
						<div class="ec-field-list" style="border-block-start:1px solid #f0f0f1">
							<?php
							self::renderNumberRow( 'js_delay_timeout', '无交互超时兜底', '默认 12000ms（避开 Lighthouse 观测窗同时保障埋点上报）；设 <code>0</code> 为纯交互触发（不生成自动定时器）。', $s, 0, 30000, '毫秒', 100 );
							?>
						</div>
						<div style="border-block-start:1px solid #f0f0f1">
							<?php
							self::renderTextareaField( 'js_delay_exclude', 'JS 延迟排除名单', '留空即所有非关键及统计脚本均延迟；支持匹配 <code>src</code> / <code>id</code> / 内联内容，命中的外链自动降级 <code>defer</code> 并连带保护 <code>*-js-extra</code>。', $s, 3 );
							?>
						</div>
					</div>

					<div class="ec-grid-2">
						<!-- Card 3C: Images / LCP / Media -->
						<div class="ec-card">
							<div class="ec-card-head">
								<div>
									<h2 class="ec-card-title">图片、LCP 与媒体嵌入</h2>
									<p class="ec-card-desc">智能跳过页头 Logo / 国旗识别真正 Hero LCP，异步后台转码零阻塞冷 TTFB。</p>
								</div>
							</div>
							<div class="ec-field-list">
								<?php
								self::renderSwitchRow( 'img_lcp', '智能 LCP 识别与 Slot 1 预加载', '自动移除 Hero 误加的 <code>loading="lazy"</code>，注入 <code>fetchpriority="high"</code> 与同步 <code>imagesrcset</code> Preload。', $s );
								self::renderSwitchRow( 'img_lazy', '首屏外图片原生懒加载', '为首屏外图片添加 <code>loading="lazy" decoding="async"</code>，尊重 <code>skip-lazy</code> / <code>data-ec-keep</code>。', $s );
								self::renderSwitchRow( 'img_dimensions', '全站图片 / SVG / 国旗补齐宽高', '自动探测本地光栅图与 SVG <code>viewBox</code> 补齐成对 <code>width</code> + <code>height</code> 锁死 CLS=0。', $s );
								self::renderSwitchRow( 'img_sizes_fix', '自动纠偏异常 sizes 属性', '修正如 <code>(max-width:768px) 1400px</code> 等错误声明，防止移动端误下超大原图。', $s );
								self::renderSwitchRow( 'img_avif_webp', '启用 AVIF / WebP 自动转码与交付', '后台自动扫描媒体库异步生成 AVIF/WebP（无需等访客访问、零阻塞 TTFB），就绪后通过零权重 <code>&lt;picture class="ec-pic"&gt;</code> 透明交付。', $s );
								self::renderSwitchRow( 'img_resize', '多断点响应式转码 (384/480/768/1024w)', '配合 AVIF/WebP 后台队列生成多宽度变体；关闭时仅转码单张原宽图。', $s );
								self::renderSwitchRow( 'embed_facade', 'YouTube/Vimeo 静态 Facade 与视频延载', '点击时才加载第三方 iframe（含 <code>referrerPolicy</code>），非 LCP 自动播放视频交互后挂载。', $s );
								self::renderNumberRow( 'img_eager_count', '正文首屏急加载图片数', '除页头与主 LCP 外，正文中保留不懒加载的图片数量（0 – 10；页头 Logo 不占用名额）。', $s, 0, 10, '张' );
								?>
							</div>
						</div>

						<!-- Card 3D: Fonts / Sections / A11y -->
						<div class="ec-card">
							<div class="ec-card-head">
								<div>
									<h2 class="ec-card-title">字体、现代渲染与无障碍</h2>
									<p class="ec-card-desc">严格零外网请求：内置 50 款常用 WebFont 度量回退表与多语种脚本识别。</p>
								</div>
							</div>
							<div class="ec-field-list">
								<?php
								self::renderSwitchRow( 'fonts_preconnect', '按需 Google Fonts Preconnect', '仅当页面实际加载 Google Fonts 时注入，并强制为 <code>fonts.gstatic.com</code> 补齐 <code>crossorigin</code>。', $s );
								self::renderSwitchRow( 'fonts_preload', '按语种文字系统治理 WOFF2 Preload', '自动剥离跨语种误预加载（如阿语页上的 Latin 字体），仅预加载 &le;32KB 匹配主字体（上限 2 个）。', $s );
								self::renderSwitchRow( 'fonts_metric_override', '静态 Metric Override 回退字体', '为检测到的常见 WebFont 生成 <code>size-adjust</code> / <code>ascent-override</code> 回退规则防排版跳动。', $s );
								self::renderSwitchRow( 'fonts_hero_optional', 'Hero 小字体使用 font-display: optional', '可选激进模式：对已预加载的 &le;32KB 主字体启用 <code>optional</code> 实现严格零闪烁。', $s );
								self::renderSwitchRow( 'section_cv_auto', '首屏外 &lt;section&gt; content-visibility: auto', '跳过 Hero/LCP/表单/fixed/sticky/弹窗，大幅压低长落地页 Speed Index，内置锚点滚动校准。', $s );
								self::renderSwitchRow( 'speculation_rules', 'Speculation Rules 站内预取（可选）', '为普通内链注入 <code>moderate</code> 级别文档预取，自动排除后台、购物车与退出链接。', $s );
								self::renderSwitchRow( 'a11y_fix', 'WCAG 2.5.3 多语种无障碍自动增强', '解码中文/阿语 URL slug 补全通用链接 <code>aria-label</code>、空图标链接标签、装饰 SVG 隐藏与 <code>rel="noopener"</code>。', $s );
								?>
							</div>
						</div>
					</div>
				</section>

				<!-- Sticky Save Bar (visible on cache & frontend tabs) -->
				<div id="ec-save-bar" class="ec-save-bar <?php echo ( 'cache' === $activeTab || 'frontend' === $activeTab ) ? '' : 'ec-panel-hidden'; ?>">
					<div class="ec-save-status">
						<span class="ec-save-dot" aria-hidden="true"></span>
						<span id="ec-save-status-text">所有设置已同步</span>
					</div>
					<div>
						<button type="submit" class="button button-primary button-large ec-btn">保存设置</button>
					</div>
				</div>
			</form>

			<!-- ==================== TAB 4: AI & DEVELOPER ==================== -->
			<section role="tabpanel" id="ec-panel-ai" aria-labelledby="ec-tab-ai" data-ec-panel="ai" aria-hidden="<?php echo 'ai' === $activeTab ? 'false' : 'true'; ?>" class="ec-stack <?php echo 'ai' === $activeTab ? '' : 'ec-panel-hidden'; ?>">
				<!-- Card 4A: API Key Vault -->
				<div class="ec-card">
					<div class="ec-card-head">
						<div>
							<h2 class="ec-card-title">AI 接管认证密钥 (X-EvolutionCache-Key)</h2>
							<p class="ec-card-desc">供外部 AI 代理、部署脚本与 CI/CD 无需 Cookie 即可安全调用全部 9 个管理端点。</p>
						</div>
					</div>
					<div class="ec-card-body">
						<div class="ec-key-box" data-ec-key-vault data-ec-key="<?php echo esc_attr( $rawKey ); ?>" data-ec-masked="<?php echo esc_attr( $maskedKey ); ?>">
							<code class="ec-key-display" data-ec-key-display><?php echo esc_html( $maskedKey ); ?></code>
							<button type="button" class="button ec-btn" data-ec-reveal-key aria-pressed="false">显示密钥</button>
							<button type="button" class="button ec-btn" data-ec-copy-key>复制密钥</button>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ec-inline-form" data-ec-confirm="rotate">
								<input type="hidden" name="action" value="feathercache_regen_key">
								<?php wp_nonce_field( 'feathercache_regen_key' ); ?>
								<button type="submit" class="button ec-btn ec-btn-danger">重新生成</button>
							</form>
						</div>
						<p class="ec-field-help" style="margin-top:10px">默认掩码隐藏防肩窥；轮换后旧密钥与内部 SWR 重验证 HMAC 密钥会同步立即失效。</p>
					</div>
				</div>

				<!-- Card 4B: Copyable cURL & WP-CLI Snippets -->
				<div class="ec-grid-2">
					<div class="ec-card">
						<div class="ec-card-head">
							<div>
								<h2 class="ec-card-title">cURL 快速调用示例</h2>
								<p class="ec-card-desc">已自动填入当前站点的 REST API 真实地址。</p>
							</div>
						</div>
						<div class="ec-card-body">
							<div class="ec-code-block">
								<div class="ec-code-head">
									<span>bash · REST API</span>
									<button type="button" class="ec-code-copy" data-ec-copy-target="ec-code-curl">复制</button>
								</div>
								<pre id="ec-code-curl" class="ec-code-pre"><?php echo esc_html( $curlSnippet ); ?></pre>
							</div>
						</div>
					</div>

					<div class="ec-card">
						<div class="ec-card-head">
							<div>
								<h2 class="ec-card-title">WP-CLI 常用命令</h2>
								<p class="ec-card-desc">适合 SSH 或服务器定时任务直接操作（兼容旧别名 <code>wp feathercache</code>）。</p>
							</div>
						</div>
						<div class="ec-card-body">
							<div class="ec-code-block">
								<div class="ec-code-head">
									<span>shell · WP-CLI</span>
									<button type="button" class="ec-code-copy" data-ec-copy-target="ec-code-cli">复制</button>
								</div>
								<pre id="ec-code-cli" class="ec-code-pre"><?php echo esc_html( $cliSnippet ); ?></pre>
							</div>
						</div>
					</div>
				</div>

				<!-- Card 4C: 9 REST Endpoints Reference -->
				<div class="ec-card">
					<div class="ec-card-head">
						<div>
							<h2 class="ec-card-title">REST API 端点参考（9 个接口）</h2>
							<p class="ec-card-desc">支持 <code>X-EvolutionCache-Key</code>、WordPress Application Password 或登录态 Cookie + Nonce 鉴权。</p>
						</div>
					</div>
					<div class="ec-table-scroll">
						<table class="ec-api-table">
							<thead>
								<tr>
									<th>方法</th>
									<th>完整端点 URL</th>
									<th>请求体 / 说明</th>
								</tr>
							</thead>
							<tbody>
								<tr>
									<td><span class="ec-method ec-method--get">GET</span></td>
									<td><code><?php echo esc_html( $restStatus ); ?></code></td>
									<td>版本、drop-in 状态、Brotli/LiteSpeed 探测、缓存明细、图片队列与预热游标</td>
								</tr>
								<tr>
									<td><span class="ec-method ec-method--post">POST</span></td>
									<td><code><?php echo esc_html( $restPurge ); ?></code></td>
									<td><code>{"urls":["/path/"],"soft":false}</code> — 精准清除最多 100 条同源 URL/路径</td>
								</tr>
								<tr>
									<td><span class="ec-method ec-method--post">POST</span></td>
									<td><code><?php echo esc_html( $restFlush ); ?></code></td>
									<td><code>{"assets":false}</code> — 清空全部页面缓存（可选联动清空 <code>assets/</code>）</td>
								</tr>
								<tr>
									<td><span class="ec-method ec-method--post">POST</span></td>
									<td><code><?php echo esc_html( $restWarm ); ?></code></td>
									<td><code>{"limit":100,"reset":true}</code> — 触发断点游标预热（不改写已保存上限）</td>
								</tr>
								<tr>
									<td><span class="ec-method ec-method--get">GET</span></td>
									<td><code><?php echo esc_html( $restWarmer ); ?></code></td>
									<td>实时读取预热队列进度，并同步返回最新缓存磁盘统计（<code>stats</code>）与图片转码进度（<code>images</code>）</td>
								</tr>
								<tr>
									<td><span class="ec-method ec-method--post">POST</span></td>
									<td><code><?php echo esc_html( $restTick ); ?></code></td>
									<td><code>{"budget":6,"clientWarmed":[]}</code> — 推进单次有界预热切片（预热空闲时协同推进图片队列，支持签名回环）</td>
								</tr>
								<tr>
									<td><span class="ec-method ec-method--post">POST</span></td>
									<td><code><?php echo esc_html( $restImgTick ); ?></code></td>
									<td><code>{"budget":12,"async":false}</code> — 推进零 SQL 媒体库扫描与多断点 AVIF/WebP 转码切片（支持 30s HMAC 签名回环）</td>
								</tr>
								<tr>
									<td><span class="ec-method ec-method--post">POST</span></td>
									<td><code><?php echo esc_html( $restCrit ); ?></code></td>
									<td><code>{"path":"/","css":"...","mobile":false}</code> — 推送 Mode B 预计算关键 CSS 并软刷新</td>
								</tr>
								<tr>
									<td><span class="ec-method ec-method--get">GET</span></td>
									<td><code><?php echo esc_html( $restSett ); ?></code></td>
									<td>只读获取当前配置（<code>api_key</code> 始终脱敏，绝不明文返回）</td>
								</tr>
							</tbody>
						</table>
					</div>
				</div>

				<!-- Card 4D: Hardened Nginx Snippet -->
				<div class="ec-card">
					<div class="ec-card-head">
						<div>
							<h2 class="ec-card-title">Nginx 静态资产与防泄漏参考配置（只读）</h2>
							<p class="ec-card-desc">Apache / LiteSpeed 已自动通过 <code>.htaccess</code> 生效；若使用 Nginx 可将以下片段加入站点 server 块。</p>
						</div>
					</div>
					<div class="ec-card-body">
						<div class="ec-code-block">
							<div class="ec-code-head">
								<span>nginx.conf · 含隐藏文件阻断</span>
								<button type="button" class="ec-code-copy" data-ec-copy-target="ec-code-nginx">复制</button>
							</div>
							<pre id="ec-code-nginx" class="ec-code-pre"><?php echo esc_html( $nginxSnippet ); ?></pre>
						</div>
					</div>
				</div>
			</section>
		</div>
		<?php
	}

	/* -----------------------------------------------------------------
	 * Private Form Control & State Helpers
	 * --------------------------------------------------------------- */

	private static function renderSwitchRow( string $key, string $label, string $helpHtml, array $s ): void {
		$id  = 'ec-opt-' . $key;
		$opt = Options::OPT;
		?>
		<div class="ec-field-row">
			<div class="ec-field-info">
				<label class="ec-field-label" for="<?php echo esc_attr( $id ); ?>"><?php echo wp_kses( $label, array( 'code' => array() ) ); ?></label>
				<p class="ec-field-help"><?php echo wp_kses( $helpHtml, array( 'code' => array() ) ); ?></p>
			</div>
			<div class="ec-field-control">
				<input
					type="checkbox"
					role="switch"
					id="<?php echo esc_attr( $id ); ?>"
					class="ec-switch"
					name="<?php echo esc_attr( $opt . '[' . $key . ']' ); ?>"
					value="1"
					<?php checked( ! empty( $s[ $key ] ) ); ?>
				>
			</div>
		</div>
		<?php
	}

	private static function renderNumberRow(
		string $key,
		string $label,
		string $helpHtml,
		array $s,
		int $min,
		int $max,
		string $unit = '',
		int $step = 1
	): void {
		$id  = 'ec-opt-' . $key;
		$opt = Options::OPT;
		?>
		<div class="ec-field-row">
			<div class="ec-field-info">
				<label class="ec-field-label" for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
				<p class="ec-field-help"><?php echo wp_kses( $helpHtml, array( 'code' => array() ) ); ?></p>
			</div>
			<div class="ec-field-control">
				<input
					type="number"
					id="<?php echo esc_attr( $id ); ?>"
					class="ec-num-input"
					name="<?php echo esc_attr( $opt . '[' . $key . ']' ); ?>"
					min="<?php echo esc_attr( (string) $min ); ?>"
					max="<?php echo esc_attr( (string) $max ); ?>"
					step="<?php echo esc_attr( (string) $step ); ?>"
					value="<?php echo esc_attr( (string) ( $s[ $key ] ?? '' ) ); ?>"
				>
				<?php if ( '' !== $unit ) : ?>
					<span class="ec-num-unit"><?php echo esc_html( $unit ); ?></span>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	private static function renderTextareaField(
		string $key,
		string $label,
		string $helpHtml,
		array $s,
		int $rows = 3,
		string $placeholder = ''
	): void {
		$id  = 'ec-opt-' . $key;
		$opt = Options::OPT;
		?>
		<div class="ec-textarea-field">
			<label class="ec-field-label" for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
			<p class="ec-field-help"><?php echo wp_kses( $helpHtml, array( 'code' => array() ) ); ?></p>
			<textarea
				id="<?php echo esc_attr( $id ); ?>"
				name="<?php echo esc_attr( $opt . '[' . $key . ']' ); ?>"
				rows="<?php echo esc_attr( (string) $rows ); ?>"
				class="ec-textarea"
				<?php if ( '' !== $placeholder ) : ?>
					placeholder="<?php echo esc_attr( $placeholder ); ?>"
				<?php endif; ?>
			><?php echo esc_textarea( (string) ( $s[ $key ] ?? '' ) ); ?></textarea>
		</div>
		<?php
	}

	private static function currentTab(): string {
		$raw = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview';
		return in_array( $raw, self::VALID_TABS, true ) ? $raw : 'overview';
	}

	private static function requestedTabFromPost(): string {
		$raw = isset( $_POST['ec_tab'] ) ? sanitize_key( wp_unslash( $_POST['ec_tab'] ) ) : 'overview';
		return in_array( $raw, self::VALID_TABS, true ) ? $raw : 'overview';
	}

	/**
	 * @return array{type:string,text:string}|null
	 */
	private static function resolveActionBanner(): ?array {
		$toast = self::consumeUserToast();
		if ( isset( $_GET['fc-msg'] ) ) {
			$msg   = sanitize_key( wp_unslash( $_GET['fc-msg'] ) );
			$count = isset( $_GET['fc-count'] ) ? absint( $_GET['fc-count'] ) : 0;

			if ( 'flushed' === $msg ) {
				return array( 'type' => 'ok', 'text' => '页面缓存已清空。' );
			}
			if ( 'flushed_all' === $msg ) {
				return array( 'type' => 'ok', 'text' => '页面缓存与静态优化资产（含图片转码索引）已全部清空。' );
			}
			if ( 'warming' === $msg ) {
				return array( 'type' => 'info', 'text' => '断点游标预热任务已启动，上方进度卡片将自动轮询刷新。' );
			}
			if ( 'purged' === $msg ) {
				return array( 'type' => 'ok', 'text' => '已精准清除 ' . $count . ' 个目标路径及其关联缓存变体。' );
			}
			if ( 'purged_soft' === $msg ) {
				return array( 'type' => 'info', 'text' => '已对 ' . $count . ' 个目标路径执行软失效（SWR 下次访问后台静默重建）。' );
			}
			if ( 'purge_empty' === $msg ) {
				return array( 'type' => 'warn', 'text' => '未找到有效的本站 URL 或以 / 开头的根相对路径，请检查输入。' );
			}
			if ( 'key' === $msg ) {
				return array( 'type' => 'ok', 'text' => 'API 密钥已重新生成，旧密钥与内部 SWR 签名已立即失效。' );
			}
			if ( 'reset' === $msg ) {
				return array( 'type' => 'ok', 'text' => '已恢复双 100 推荐默认配置（现有 API 密钥已保留），并已刷新页面缓存。' );
			}
			if ( 'update_found' === $msg ) {
				return array( 'type' => 'warn', 'text' => '检测到 GitHub 新版本！可点击「前往 WP 一键更新」或等待 WordPress 自动更新完成。' );
			}
			if ( 'update_latest' === $msg ) {
				return array( 'type' => 'ok', 'text' => '当前已是最新 GitHub Release 版本（v' . FEATHERCACHE_VERSION . '）。' );
			}
			if ( 'update_error' === $msg ) {
				return array( 'type' => 'warn', 'text' => '暂时无法连接 GitHub Releases API（可能遇网络波动或限流），15 分钟后将自动重试。' );
			}
			if ( 'autoupdate_on' === $msg ) {
				return array( 'type' => 'ok', 'text' => '已开启 WordPress 原生自动更新：GitHub 发布新 Release 后站点将自动升级并刷新缓存。' );
			}
			if ( 'autoupdate_off' === $msg ) {
				return array( 'type' => 'info', 'text' => '已关闭自动更新，仍会在检测到新版本时显示更新提示。' );
			}
		}

		if ( '' !== $toast ) {
			return array( 'type' => 'ok', 'text' => $toast );
		}

		return null;
	}

	private static function setUserToast( string $message ): void {
		$uid = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( $uid > 0 && function_exists( 'set_transient' ) ) {
			set_transient( 'feathercache_toast_' . $uid, $message, 60 );
		}
	}

	private static function consumeUserToast(): string {
		$uid = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( $uid <= 0 || ! function_exists( 'get_transient' ) ) {
			return '';
		}
		$key = 'feathercache_toast_' . $uid;
		$val = get_transient( $key );
		if ( is_string( $val ) && '' !== $val ) {
			delete_transient( $key );
			return $val;
		}
		return '';
	}
}
