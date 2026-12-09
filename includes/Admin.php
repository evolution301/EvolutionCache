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
 *    (never disabling hidden inputs) so all 46 settings submit intact on every save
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
		'api_key_enabled',
		'noec_public',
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
		add_action( 'admin_post_feathercache_apply_preset', array( __CLASS__, 'handleApplyPreset' ) );
		add_action( 'admin_post_feathercache_safe_mode', array( __CLASS__, 'handleSafeMode' ) );
		add_action( 'admin_post_feathercache_restore_snapshot', array( __CLASS__, 'handleRestoreSnapshot' ) );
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
				. '#wpadminbar #wp-admin-bar-evolutioncache.ec-ab-safe > .ab-item{background:#D97706 !important;color:#FFFFFF !important}'
				. '#wpadminbar #wp-admin-bar-evolutioncache.ec-ab-safe > .ab-item .ab-icon::before{color:#FEF3C7 !important}'
				. '#wpadminbar #wp-admin-bar-evolutioncache-safe-mode > .ab-item{color:#FBBF24 !important;font-weight:600}'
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
		echo '<div id="ec-fe-toast" role="status" aria-live="polite" style="position:fixed;inset-block-end:20px;inset-inline-end:20px;z-index:100001;max-inline-size:380px;display:flex;align-items:center;gap:12px;padding:12px 16px;background:#09090B;color:#FFFFFF;border:1px solid rgba(255,255,255,0.12);border-inline-start:3px solid #0284C7;border-radius:10px;box-shadow:0 16px 36px rgba(9,9,11,0.24);font:500 13px/1.45 -apple-system,BlinkMacSystemFont,\'Inter\',\'Segoe UI\',sans-serif">'
			. '<span style="flex:1 1 auto">' . esc_html( $toast ) . '</span>'
			. '<button type="button" id="ec-fe-toast-close" aria-label="关闭提示" style="appearance:none;border:0;background:transparent;color:#A1A1AA;cursor:pointer;font-size:18px;line-height:1;padding:2px 6px;border-radius:4px">&times;</button>'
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

		// If the admin manually re-enabled any frontend optimization while Safe Mode was active, clear Safe Mode cleanly.
		if ( Options::isSafeMode() && Options::hasFrontendOptimizationsEnabled( $newValue ) ) {
			Options::clearSafeModeFlag();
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

		$isSafe = Options::isSafeMode();
		$bar->add_node(
			array(
				'id'    => 'evolutioncache',
				'title' => '<span class="ab-icon dashicons-before" aria-hidden="true"></span><span class="ab-label">' . ( $isSafe ? 'EvolutionCache · 安全模式' : 'EvolutionCache' ) . '</span>',
				'href'  => admin_url( 'admin.php?page=' . self::PAGE ),
				'meta'  => array(
					'title' => $isSafe ? 'EvolutionCache（当前处于紧急安全模式）' : 'EvolutionCache 缓存管理',
					'class' => $isSafe ? 'ec-ab-safe' : '',
				),
			)
		);

		// Emergency Safe Mode toggle (1-click pure-cache stopgap / snapshot restore).
		$bar->add_node(
			array(
				'id'     => 'evolutioncache-safe-mode',
				'parent' => 'evolutioncache',
				'title'  => $isSafe ? '退出安全模式（恢复原配置）' : '紧急安全模式（纯缓存止血）',
				'href'   => wp_nonce_url(
					admin_url( 'admin-post.php?action=feathercache_safe_mode&mode=' . ( $isSafe ? 'off' : 'on' ) ),
					'feathercache_safe_mode'
				),
			)
		);

		// Frontend-only: one-click purge for the current page + raw ?noec=1 comparison preview.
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

			$rawQuery = (string) wp_parse_url( $reqUri, PHP_URL_QUERY );
			$baseNoec = Dropin::canonicalHomeUrl( $path );
			if ( '' !== $rawQuery ) {
				$qParams = array();
				parse_str( $rawQuery, $qParams );
				foreach ( array_keys( $qParams ) as $qk ) {
					if ( 'noec' === strtolower( (string) $qk ) ) {
						unset( $qParams[ $qk ] );
					}
				}
				if ( ! empty( $qParams ) ) {
					$baseNoec .= ( false === strpos( $baseNoec, '?' ) ? '?' : '&' ) . http_build_query( $qParams );
				}
			}
			$noecParamVal = ! empty( Options::all()['noec_public'] ) ? '1' : Options::noecToken();
			$noecUrl      = add_query_arg( 'noec', $noecParamVal, $baseNoec );
			$bar->add_node(
				array(
					'id'     => 'evolutioncache-noec-preview',
					'parent' => 'evolutioncache',
					'title'  => '原样无优化对比 (?noec)',
					'href'   => $noecUrl,
					'meta'   => array(
						'target' => '_blank',
						'rel'    => 'noopener noreferrer',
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
	 * V5 Architectural Hairline Seal SVG (20x20 monochrome data-URI for WP Admin sidebar).
	 * Twin sibling to EvolutionTranslate's sidebar seal with subtle titanium-tinted partner stamp.
	 */
	private static function menuIconDataUri(): string {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="none">'
			. '<rect x="2" y="2" width="16" height="16" stroke="#a7aaad" stroke-width="1.5"/>'
			. '<path d="M5.5 6.5h9M5.5 10h5.5M5.5 13.5h9" stroke="#a7aaad" stroke-width="1.5"/>'
			. '<rect x="12.5" y="8.5" width="3" height="3" fill="#a7aaad" fill-opacity="0.55"/>'
			. '</svg>';
		return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore
	}

	/**
	 * V5 Architectural Hairline Seal SVG (38x38 Masthead emblem with Titanium #52525B partner square).
	 */
	public static function brandSealSvg( int $size = 38 ): string {
		return '<svg viewBox="0 0 36 36" width="' . $size . '" height="' . $size . '" fill="none" aria-hidden="true">'
			. '<rect x="1.5" y="1.5" width="33" height="33" rx="4" fill="#FFFFFF" stroke="#09090B" stroke-width="1.6"/>'
			. '<path d="M9.5 11.8h17M9.5 18h10.5M9.5 24.2h17" stroke="#09090B" stroke-width="1.85"/>'
			. '<rect x="22.5" y="15.4" width="5.2" height="5.2" fill="#52525B"/>'
			. '</svg>';
	}

	/**
	 * Register top-level WP Admin menu with the Evolution Suite V5 monochrome SVG seal.
	 */
	public static function menu(): void {
		add_menu_page(
			'EvolutionCache',
			'EvolutionCache',
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render' ),
			self::menuIconDataUri(),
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
	 * Apply one of the 3 curated presets (turbo | balanced | cache_only) with automatic pre-change snapshot.
	 */
	public static function handleApplyPreset(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'feathercache' ) );
		}
		if ( 'POST' !== strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
			wp_die( esc_html__( 'Method not allowed.', 'feathercache' ), '', array( 'response' => 405 ) );
		}
		check_admin_referer( 'feathercache_apply_preset' );

		$preset = isset( $_POST['ec_preset'] ) ? sanitize_key( wp_unslash( $_POST['ec_preset'] ) ) : '';
		$prev   = self::$suppressAutoFlush;
		self::$suppressAutoFlush = true;
		try {
			$applied = Options::applyPreset( $preset, true, 'admin_preset_' . $preset );
		} finally {
			self::$suppressAutoFlush = $prev;
		}

		if ( null === $applied ) {
			wp_safe_redirect(
				add_query_arg(
					array(
						'page'   => self::PAGE,
						'tab'    => self::requestedTabFromPost(),
						'fc-msg' => 'preset_invalid',
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
		}

		CacheStore::flush( false );
		Dropin::writeConfig();
		Dropin::ensureRuntime( true );
		Warmer::syncSchedule();

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'   => self::PAGE,
					'tab'    => self::requestedTabFromPost(),
					'fc-msg' => 'preset_' . $preset,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Toggle Emergency Safe Mode (1-click pure cache_only stopgap with snapshot restore).
	 * Supports both POST (dashboard) and nonce-guarded GET (WP Admin Bar dropdown).
	 */
	public static function handleSafeMode(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'feathercache' ) );
		}
		check_admin_referer( 'feathercache_safe_mode' );

		$mode = isset( $_REQUEST['mode'] ) ? sanitize_key( wp_unslash( $_REQUEST['mode'] ) ) : 'on';
		$prev = self::$suppressAutoFlush;
		self::$suppressAutoFlush = true;
		try {
			if ( 'off' === $mode ) {
				Options::exitSafeMode();
			} else {
				Options::enterSafeMode( 'safe_mode' );
			}
		} finally {
			self::$suppressAutoFlush = $prev;
		}

		CacheStore::flush( false );
		Dropin::writeConfig();
		Dropin::ensureRuntime( true );
		Warmer::syncSchedule();

		$referer = wp_get_referer();
		$isOwn   = is_string( $referer ) && false !== strpos( $referer, 'page=' . self::PAGE );
		if ( is_string( $referer ) && '' !== $referer && ! $isOwn ) {
			self::setUserToast(
				'off' === $mode
					? 'EvolutionCache：已退出安全模式，原优化配置已恢复并清空旧缓存。'
					: 'EvolutionCache：已进入紧急安全模式（纯静态缓存、零前端改写），旧缓存已清空。'
			);
			wp_safe_redirect( $referer );
			exit;
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'   => self::PAGE,
					'tab'    => self::requestedTabFromPost(),
					'fc-msg' => 'off' === $mode ? 'safe_off' : 'safe_on',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Restore the most recent saved settings snapshot (preserves current API key).
	 */
	public static function handleRestoreSnapshot(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'feathercache' ) );
		}
		if ( 'POST' !== strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
			wp_die( esc_html__( 'Method not allowed.', 'feathercache' ), '', array( 'response' => 405 ) );
		}
		check_admin_referer( 'feathercache_restore_snapshot' );

		$prev = self::$suppressAutoFlush;
		self::$suppressAutoFlush = true;
		try {
			$restored = Options::restoreSnapshot();
		} finally {
			self::$suppressAutoFlush = $prev;
		}

		if ( null === $restored ) {
			wp_safe_redirect(
				add_query_arg(
					array(
						'page'   => self::PAGE,
						'tab'    => self::requestedTabFromPost(),
						'fc-msg' => 'snapshot_empty',
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
		}

		CacheStore::flush( false );
		Dropin::writeConfig();
		Dropin::ensureRuntime( true );
		Warmer::syncSchedule();

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'   => self::PAGE,
					'tab'    => self::requestedTabFromPost(),
					'fc-msg' => 'snapshot_restored',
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
		Options::saveSnapshot( 'before_reset' );
		$defaults           = Options::defaults();
		$defaults['api_key'] = $apiKey;

		// Prevent duplicate toast from onSettingsUpdated; explicit fc-msg=reset banner handles it.
		remove_action( 'update_option_' . Options::OPT, array( __CLASS__, 'onSettingsUpdated' ), 10 );
		update_option( Options::OPT, $defaults, false );
		add_action( 'update_option_' . Options::OPT, array( __CLASS__, 'onSettingsUpdated' ), 10, 2 );
		Options::clearSafeModeFlag();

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
			$wpCache = Dropin::isWpCacheActive();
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
		$dropinOk     = Dropin::isOurs();
		$foreign      = Dropin::foreignDropinExists();
		$wpCache      = Dropin::isWpCacheActive();
		$brAvail      = function_exists( 'brotli_compress' );
		$lsDetect     = ServerBridge::isLiteSpeed();
		$activeTab    = self::currentTab();
		$activePreset = Options::detectPreset( $s );
		$presets      = Options::presets();
		$isSafeMode   = Options::isSafeMode();
		$snapshot     = Options::getSnapshot();
		$homeUrl      = Dropin::canonicalHomeUrl( '/' );
		$noecToken    = Options::noecToken();
		$noecParam    = ! empty( $s['noec_public'] ) ? 'noec=1' : ( 'noec=' . $noecToken );
		$noecHomeUrl  = add_query_arg( 'noec', ! empty( $s['noec_public'] ) ? '1' : $noecToken, $homeUrl );
		$langPrefixes = Dropin::detectLangPrefixes();
		$evotOpt      = get_option( 'evolution_translate_settings', array() );
		$evotActive   = defined( 'EVOT_VERSION' )
			|| class_exists( '\\EvolutionTranslate\\Options' )
			|| ( is_array( $evotOpt ) && ! empty( $evotOpt['target_langs'] ) && ( ! array_key_exists( 'enabled', $evotOpt ) || ! empty( $evotOpt['enabled'] ) ) );

		// 6-state live status pill.
		if ( $isSafeMode ) {
			$pillClass = 'ec-pill--warn';
			$pillLabel = '紧急安全模式 · 纯净缓存';
		} elseif ( $foreign ) {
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
			. "# 2. AI 增量追加排除白名单（自动快照、自动清缓、绝不覆盖原有名单）\n"
			. 'curl -s -X POST -H "X-EvolutionCache-Key: $KEY" -H "Content-Type: application/json" -d \'{"append":{"js_delay_exclude":["swiper"]}}\' ' . $restSett . "\n\n"
			. "# 3. 一键紧急安全模式 / 撤回上次修改\n"
			. 'curl -s -X POST -H "X-EvolutionCache-Key: $KEY" -H "Content-Type: application/json" -d \'{"safe_mode":true}\' ' . $restSett . "\n"
			. 'curl -s -X POST -H "X-EvolutionCache-Key: $KEY" -H "Content-Type: application/json" -d \'{"rollback":true}\' ' . $restSett . "\n\n"
			. "# 4. 精准清除指定页面（自动覆盖多语种与分页变体）\n"
			. 'curl -s -X POST -H "X-EvolutionCache-Key: $KEY" -H "Content-Type: application/json" -d \'{"urls":["/","/ar/"],"soft":false}\' ' . $restPurge;

		$cliSnippet = "wp evolutioncache status\n"
			. "wp evolutioncache preset balanced        # 一键切稳健兼容 (turbo|balanced|cache_only)\n"
			. "wp evolutioncache safe-mode on           # 紧急安全模式 (on|off)\n"
			. "wp evolutioncache rollback               # 撤销上次配置快照\n"
			. "wp evolutioncache purge / /ar/ [--soft]\n"
			. "wp evolutioncache flush [--assets]\n"
			. "wp evolutioncache warm --limit=200 --budget=0 --reset\n"
			. 'wp evolutioncache config';

		$aiNoecHint = ! empty( $s['noec_public'] ) ? 'noec=1' : 'noec=YOUR_NOEC_TOKEN';
		$aiPromptSnippet = "请帮我排查并修复 WordPress 站点（" . $homeUrl . "）在开启 EvolutionCache 缓存插件后的页面异常。\n\n"
			. "【问题现象】（请把你遇到的具体页面和故障写在这里，例如：产品页点击图片不弹画册 / 手机端首页排版错位）\n\n"
			. "【EvolutionCache 管理接口】\n"
			. "- 鉴权 Header: X-EvolutionCache-Key: YOUR_EVOLUTIONCACHE_API_KEY\n"
			. "- 查状态: GET " . $restStatus . "\n"
			. "- 读配置: GET " . $restSett . "\n"
			. "- 改配置: POST " . $restSett . " (支持 append/remove 增量白名单、preset: turbo|balanced|cache_only、safe_mode: true|false、rollback: true)\n"
			. "- 精准清缓: POST " . $restPurge . " (body: {\"urls\":[\"/问题路径/\"]})\n\n"
			. "【请严格按以下 4 步执行】\n"
			. "1. 先对比「问题页 URL」与「问题页 URL?" . $aiNoecHint . "」（该诊断参数会彻底跳过缓存与所有 JS/CSS/图片优化），确认是否是 EvolutionCache 引起的，并定位具体冲突的脚本/样式/标签。\n"
			. "2. 优先最小范围精准修复：用 POST /settings 的 append 仅将冲突关键词追加到 js_delay_exclude、css_exclude 或 exclude_urls，尽量保住整站极速双 100 配置。\n"
			. "3. 如需临时止血，可先发 {\"preset\":\"balanced\"} 或 {\"safe_mode\":true}；任何改动都会自动保留快照，发 {\"rollback\":true} 即可还原。\n"
			. "4. 修改后清缓并再次访问干净 URL 实测验证，最后用中文告诉我改了哪一项、验证结果如何。";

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

			<!-- Branded Masthead: V5 Seal + V1 Airy Dot Matrix + V2 Apple Segmented Pill Track (zero .notice inside) -->
			<header class="ec-masthead">
				<div class="ec-masthead__top">
					<div class="ec-brand">
						<span class="ec-brand-mark" aria-hidden="true">
							<?php echo self::brandSealSvg( 38 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						</span>
						<div class="ec-brand-copy">
							<div class="ec-brand-title-row">
								<h1 class="ec-title">EvolutionCache</h1>
								<span class="ec-ver-badge ec-num">v<?php echo esc_html( FEATHERCACHE_VERSION ); ?></span>
								<span class="ec-pill <?php echo esc_attr( $pillClass ); ?>">
									<span class="ec-pill-dot" aria-hidden="true"></span><?php echo esc_html( $pillLabel ); ?>
								</span>
								<?php if ( $evotActive ) : ?>
									<span class="ec-pill ec-pill--ok">
										<span class="ec-pill-dot" aria-hidden="true"></span>EvolutionTranslate 已握手
									</span>
								<?php endif; ?>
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
								<svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M13.5 8a5.5 5.5 0 1 1-1.4-3.65"/><path d="M13.5 2.5v2.9h-2.9"/></svg>
								<span>清空页面缓存</span>
							</button>
						</form>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ec-inline-form">
							<input type="hidden" name="action" value="feathercache_warm">
							<input type="hidden" name="ec_tab" value="<?php echo esc_attr( $activeTab ); ?>">
							<?php wp_nonce_field( 'feathercache_warm' ); ?>
							<button type="submit" class="button ec-btn">
								<svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8.8 1.8L3.6 9h4l-.6 5.2L12.4 7h-4l.4-5.2z"/></svg>
								<span>立即预热</span>
							</button>
						</form>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ec-inline-form">
							<input type="hidden" name="action" value="feathercache_safe_mode">
							<input type="hidden" name="mode" value="<?php echo $isSafeMode ? 'off' : 'on'; ?>">
							<input type="hidden" name="ec_tab" value="<?php echo esc_attr( $activeTab ); ?>">
							<?php wp_nonce_field( 'feathercache_safe_mode' ); ?>
							<button type="submit" class="button ec-btn <?php echo $isSafeMode ? 'ec-btn-ok' : 'ec-btn-warn'; ?>">
								<svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 2l5 2v3.8c0 3.1-2.1 5.3-5 6.2-2.9-.9-5-3.1-5-6.2V4l5-2z"/></svg>
								<span><?php echo $isSafeMode ? '退出安全模式' : '紧急安全模式'; ?></span>
							</button>
						</form>
					</div>
				</div>

				<!-- V2 Apple Segmented Pill Track (modern-web-guidance `tabs` compliant) -->
				<div class="ec-pill-scroller">
					<div class="ec-tablist" role="tablist" aria-label="EvolutionCache 功能导航" focusgroup="tablist nomemory">
						<button type="button" role="tab" id="ec-tab-overview" aria-controls="ec-panel-overview" class="ec-tab" data-ec-tab="overview" aria-selected="<?php echo 'overview' === $activeTab ? 'true' : 'false'; ?>" tabindex="<?php echo 'overview' === $activeTab ? '0' : '-1'; ?>"<?php echo 'overview' === $activeTab ? ' focusgroupstart' : ''; ?>>
							<svg width="15" height="15" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2.2" y="2.2" width="4.6" height="4.6" rx="1"/><rect x="9.2" y="2.2" width="4.6" height="4.6" rx="1"/><rect x="2.2" y="9.2" width="4.6" height="4.6" rx="1"/><rect x="9.2" y="9.2" width="4.6" height="4.6" rx="1"/></svg>
							<span>总览与快速控制</span>
						</button>
						<button type="button" role="tab" id="ec-tab-cache" aria-controls="ec-panel-cache" class="ec-tab" data-ec-tab="cache" aria-selected="<?php echo 'cache' === $activeTab ? 'true' : 'false'; ?>" tabindex="<?php echo 'cache' === $activeTab ? '0' : '-1'; ?>"<?php echo 'cache' === $activeTab ? ' focusgroupstart' : ''; ?>>
							<svg width="15" height="15" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><ellipse cx="8" cy="4" rx="5" ry="2"/><path d="M3 4v8c0 1.1 2.24 2 5 2s5-.9 5-2V4"/><path d="M3 8c0 1.1 2.24 2 5 2s5-.9 5-2"/></svg>
							<span>缓存与排除</span>
						</button>
						<button type="button" role="tab" id="ec-tab-frontend" aria-controls="ec-panel-frontend" class="ec-tab" data-ec-tab="frontend" aria-selected="<?php echo 'frontend' === $activeTab ? 'true' : 'false'; ?>" tabindex="<?php echo 'frontend' === $activeTab ? '0' : '-1'; ?>"<?php echo 'frontend' === $activeTab ? ' focusgroupstart' : ''; ?>>
							<svg width="15" height="15" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8.8 1.8L3.6 9h4l-.6 5.2L12.4 7h-4l.4-5.2z"/></svg>
							<span>加速开关与白名单</span>
						</button>
						<button type="button" role="tab" id="ec-tab-ai" aria-controls="ec-panel-ai" class="ec-tab" data-ec-tab="ai" aria-selected="<?php echo 'ai' === $activeTab ? 'true' : 'false'; ?>" tabindex="<?php echo 'ai' === $activeTab ? '0' : '-1'; ?>"<?php echo 'ai' === $activeTab ? ' focusgroupstart' : ''; ?>>
							<svg width="15" height="15" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5.2 4.5L1.8 8l3.4 3.5"/><path d="M10.8 4.5L14.2 8l-3.4 3.5"/><path d="M9.2 2.8L6.8 13.2"/></svg>
							<span>AI 接管与开发者</span>
						</button>
					</div>
				</div>
			</header>

			<hr class="wp-header-end">

			<?php
			if ( function_exists( 'settings_errors' ) ) {
				settings_errors();
			}
			?>

			<?php if ( $isSafeMode ) : ?>
				<div class="ec-safe-alert" role="alert">
					<div class="ec-safe-alert-copy">
						<strong>当前处于紧急安全模式（纯净缓存）</strong>
						<p>已暂停全部 JS / CSS / 图片前端改写，仅保留静态整页缓存与 Brotli/Gzip 加速，确保页面 100% 正常可用。排查完毕后可一键还原之前配置。</p>
					</div>
					<div class="ec-safe-alert-actions">
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ec-inline-form">
							<input type="hidden" name="action" value="feathercache_safe_mode">
							<input type="hidden" name="mode" value="off">
							<input type="hidden" name="ec_tab" value="<?php echo esc_attr( $activeTab ); ?>">
							<?php wp_nonce_field( 'feathercache_safe_mode' ); ?>
							<button type="submit" class="button button-primary ec-btn">一键恢复之前配置</button>
						</form>
						<button type="button" class="button ec-btn" data-ec-jump-tab="ai">交给 AI 精修</button>
					</div>
				</div>
			<?php endif; ?>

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
							<svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="8" cy="8" r="6"/><path d="M8 7.2v3.6"/><circle cx="8" cy="5" r="0.6" fill="currentColor" stroke="none"/></svg>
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

			<!-- P06=V1 Asymmetric Bento Telemetry Cockpit (1.55fr 1fr 1fr 1fr) -->
			<section class="ec-bento" aria-label="运行遥测概览">
				<!-- Card 1 (1.55fr Hero): Delivery, Compression & Multilingual Isolation -->
				<article class="ec-kpi">
					<div class="ec-kpi-head">
						<div class="ec-kpi-head-left">
							<span class="ec-icon-box" aria-hidden="true">
								<svg width="15" height="15" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round"><path d="M8 2.2L2 5.4 8 8.6l6-3.2L8 2.2z"/><path d="M2 8.2l6 3.2 6-3.2"/><path d="M2 11l6 3.2 6-3.2"/></svg>
							</span>
							<span class="ec-kpi-label">交付、压缩与多语种隔离</span>
						</div>
						<?php if ( ! empty( $langPrefixes ) ) : ?>
							<span class="ec-chip ec-chip--on ec-num">
								<span class="ec-chip-dot" aria-hidden="true"></span><?php echo esc_html( count( $langPrefixes ) . ' 语隔离' ); ?>
							</span>
						<?php endif; ?>
					</div>
					<div class="ec-kpi-chips">
						<span class="ec-chip <?php echo ( $brAvail && ! empty( $s['brotli'] ) ) ? 'ec-chip--on' : ''; ?>">
							<span class="ec-chip-dot" aria-hidden="true"></span>Brotli L9: <?php echo $brAvail ? ( ! empty( $s['brotli'] ) ? '就绪' : '关闭' ) : '未装扩展'; ?>
						</span>
						<span class="ec-chip <?php echo ! empty( $s['gzip'] ) ? 'ec-chip--on' : ''; ?>">
							<span class="ec-chip-dot" aria-hidden="true"></span>Gzip L9: <?php echo ! empty( $s['gzip'] ) ? '开启' : '关闭'; ?>
						</span>
						<span class="ec-chip <?php echo ( $lsDetect && ! empty( $s['litespeed_bridge'] ) ) ? 'ec-chip--info' : ''; ?>">
							<span class="ec-chip-dot" aria-hidden="true"></span>LiteSpeed: <?php echo $lsDetect ? ( ! empty( $s['litespeed_bridge'] ) ? '已联动' : '已关闭' ) : '未检测'; ?>
						</span>
					</div>
					<div class="ec-kpi-meta ec-num">
						TTL <?php echo esc_html( number_format_i18n( (int) $s['cache_ttl'] ) ); ?>s · SWR <?php echo esc_html( number_format_i18n( (int) $s['cache_swr'] ) ); ?>s<?php if ( ! empty( $langPrefixes ) ) : ?> · 前缀 <span class="ec-mono">/<?php echo esc_html( implode( '/, /', array_slice( $langPrefixes, 0, 6 ) ) ); ?>/</span><?php endif; ?>
					</div>
				</article>

				<!-- Card 2: Cache Storage Breakdown -->
				<article class="ec-kpi">
					<div class="ec-kpi-head">
						<div class="ec-kpi-head-left">
							<span class="ec-icon-box" aria-hidden="true">
								<svg width="15" height="15" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round"><ellipse cx="8" cy="4.2" rx="4.8" ry="2"/><path d="M3.2 4.2v7.6c0 1.1 2.15 2 4.8 2s4.8-.9 4.8-2V4.2"/><path d="M3.2 8c0 1.1 2.15 2 4.8 2s4.8-.9 4.8-2"/></svg>
							</span>
							<span class="ec-kpi-label">缓存磁盘占用</span>
						</div>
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
						<div class="ec-kpi-head-left">
							<span class="ec-icon-box" aria-hidden="true">
								<svg width="15" height="15" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round"><path d="M2.2 8.5h2.4l1.8-4.5 2.6 8 1.8-3.5h3"/></svg>
							</span>
							<span class="ec-kpi-label">断点游标预热</span>
						</div>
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
						<div class="ec-kpi-head-left">
							<span class="ec-icon-box" aria-hidden="true">
								<svg width="15" height="15" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round"><rect x="2.2" y="2.8" width="11.6" height="10.4" rx="1.6"/><circle cx="5.8" cy="6.2" r="1.1"/><path d="M13.8 10.6L10.6 7.4 5.2 13.2"/></svg>
							</span>
							<span class="ec-kpi-label">图片转码队列</span>
						</div>
						<span id="ec-img-pill" class="ec-pill <?php echo esc_attr( $imgPillClass ); ?>">
							<span class="ec-pill-dot" aria-hidden="true"></span>
							<span id="ec-img-pill-text"><?php echo esc_html( $imgPillLabel ); ?></span>
						</span>
					</div>
					<div class="ec-kpi-mid">
						<div class="ec-kpi-chips">
							<span class="ec-chip <?php echo ! empty( $imgStatus['avif'] ) ? 'ec-chip--on' : ''; ?>">
								<span class="ec-chip-dot" aria-hidden="true"></span>AVIF: <?php echo ! empty( $imgStatus['avif'] ) ? '可用' : '不支持'; ?>
							</span>
							<span class="ec-chip <?php echo ! empty( $imgStatus['webp'] ) ? 'ec-chip--on' : ''; ?>">
								<span class="ec-chip-dot" aria-hidden="true"></span>WebP: <?php echo ! empty( $imgStatus['webp'] ) ? '可用' : '不支持'; ?>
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

			<!-- ==================== TAB 1: OVERVIEW & QUICK CONTROL ==================== -->
			<section role="tabpanel" id="ec-panel-overview" aria-labelledby="ec-tab-overview" data-ec-panel="overview" aria-hidden="<?php echo 'overview' === $activeTab ? 'false' : 'true'; ?>" class="ec-tabpanel"<?php echo 'overview' === $activeTab ? '' : ' hidden="until-found"'; ?>>
				<div class="ec-panel-inner ec-stack">
				<!-- Card 1A: 3-Tier One-Click Presets & Emergency Stopgap -->
				<div class="ec-card">
					<div class="ec-card-head">
						<div>
							<h2 class="ec-card-title">一键性能档位与紧急止血</h2>
							<p class="ec-card-desc">不懂技术无需逐项点开关：直接按站点情况三选一；切换前自动保存快照，原有排除名单与 API 密钥绝不丢失。</p>
						</div>
						<span class="ec-pill <?php echo 'turbo' === $activePreset ? 'ec-pill--ok' : ( 'cache_only' === $activePreset ? 'ec-pill--warn' : 'ec-pill--info' ); ?>">
							<span class="ec-pill-dot" aria-hidden="true"></span>
							<?php
							$presetLabels = array(
								'turbo'      => '当前：极速双 100',
								'balanced'   => '当前：稳健兼容',
								'cache_only' => '当前：纯净缓存',
								'custom'     => '当前：自定义微调',
							);
							echo esc_html( $presetLabels[ $activePreset ] ?? '自定义微调' );
							?>
						</span>
					</div>
					<div class="ec-card-body">
						<div class="ec-preset-grid">
							<?php foreach ( $presets as $pSlug => $pMeta ) : ?>
								<?php $isCurrent = ( $activePreset === $pSlug ); ?>
								<div class="ec-preset-card <?php echo $isCurrent ? 'is-active' : ''; ?> ec-preset-card--<?php echo esc_attr( $pSlug ); ?>">
									<div class="ec-preset-head">
										<span class="ec-preset-title"><?php echo esc_html( $pMeta['label'] ); ?></span>
										<span class="ec-preset-badge <?php echo $isCurrent ? 'is-active' : ''; ?>">
											<?php echo esc_html( $isCurrent ? '当前生效' : $pMeta['badge'] ); ?>
										</span>
									</div>
									<p class="ec-preset-desc"><?php echo esc_html( $pMeta['desc'] ); ?></p>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ec-preset-form">
										<input type="hidden" name="action" value="feathercache_apply_preset">
										<input type="hidden" name="ec_preset" value="<?php echo esc_attr( $pSlug ); ?>">
										<input type="hidden" name="ec_tab" value="overview">
										<?php wp_nonce_field( 'feathercache_apply_preset' ); ?>
										<button type="submit" class="button <?php echo $isCurrent ? 'ec-btn' : ( 'turbo' === $pSlug ? 'button-primary ec-btn' : 'ec-btn' ); ?>" <?php disabled( $isCurrent ); ?>>
											<?php echo $isCurrent ? '正在使用此档位' : '切换为此档位'; ?>
										</button>
									</form>
								</div>
							<?php endforeach; ?>
						</div>

						<div class="ec-preset-footer">
							<div class="ec-action-bar">
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ec-inline-form">
									<input type="hidden" name="action" value="feathercache_safe_mode">
									<input type="hidden" name="mode" value="<?php echo $isSafeMode ? 'off' : 'on'; ?>">
									<input type="hidden" name="ec_tab" value="overview">
									<?php wp_nonce_field( 'feathercache_safe_mode' ); ?>
									<button type="submit" class="button ec-btn <?php echo $isSafeMode ? 'ec-btn-ok' : 'ec-btn-warn'; ?>">
										<?php echo $isSafeMode ? '退出紧急安全模式（恢复快照）' : '一键紧急安全模式（纯缓存止血）'; ?>
									</button>
								</form>

								<?php if ( null !== $snapshot ) : ?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ec-inline-form">
										<input type="hidden" name="action" value="feathercache_restore_snapshot">
										<input type="hidden" name="ec_tab" value="overview">
										<?php wp_nonce_field( 'feathercache_restore_snapshot' ); ?>
										<button type="submit" class="button ec-btn">
											撤销上次修改（恢复 <?php echo esc_html( ! empty( $snapshot['saved_at'] ) ? date_i18n( 'H:i', (int) $snapshot['saved_at'] ) : '快照' ); ?> 快照）
										</button>
									</form>
								<?php endif; ?>

								<a class="button ec-btn" href="<?php echo esc_url( $noecHomeUrl ); ?>" target="_blank" rel="noopener noreferrer">打开首页原样对比 (?noec=1)</a>
							</div>
						</div>
					</div>
				</div>

				<!-- Card 1B: 3-Step Troubleshooting Quick Card -->
				<div class="ec-card">
					<div class="ec-card-head">
						<div>
							<h2 class="ec-card-title">页面显示或按钮异常？3 步快速排查</h2>
							<p class="ec-card-desc">无需卸载插件，30 秒定位并保住整站高分。</p>
						</div>
						<button type="button" class="button button-small ec-btn" data-ec-jump-tab="ai">复制 AI 排障指令</button>
					</div>
					<div class="ec-card-body">
						<div class="ec-steps-grid">
							<div class="ec-step-box">
								<span class="ec-step-num">1</span>
								<div class="ec-step-title">3 秒分清是不是缓存插件引起</div>
								<p class="ec-step-desc">在异常页面网址末尾加上 <code>?noec=1</code> 打开（绕过全部缓存与 JS/CSS 优化）。加上后恢复正常 = 某项优化冲突；依然异常 = 主题或站点自身问题。</p>
							</div>
							<div class="ec-step-box">
								<span class="ec-step-num">2</span>
								<div class="ec-step-title">按症状 10 秒临时止血</div>
								<p class="ec-step-desc">仅单页异常 → 加进「缓存与排除」；按钮/弹窗点不动 → 切<strong>稳健兼容</strong>或加 JS 白名单；排版错位 → 关 Critical CSS；急保询盘 → 点顶部<strong>紧急安全模式</strong>。</p>
							</div>
							<div class="ec-step-box">
								<span class="ec-step-num">3</span>
								<div class="ec-step-title">交给你的 AI 自动精准修复</div>
								<p class="ec-step-desc">进入「AI 接管与开发者」一键复制排障提示词发给 Cursor / Claude / Codex，AI 会对比 <code>?noec=1</code> 自动写入精确白名单并清缓存验货，随时可一键撤销。</p>
							</div>
						</div>
					</div>
				</div>

				<div class="ec-grid-2">
					<!-- Precision URL Purge -->
					<div class="ec-card">
						<div class="ec-card-head">
							<div>
								<h2 class="ec-card-title">精准 URL 清除</h2>
								<p class="ec-card-desc">改了某个页面想立刻生效时用，仅清除指定路径及其多语种变体（每行一条，最多 100 条）。</p>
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

					<!-- Maintenance & GitHub Auto-Update (unified compact card) -->
					<div class="ec-card">
						<div class="ec-card-head">
							<div>
								<h2 class="ec-card-title">缓存维护与自动更新</h2>
								<p class="ec-card-desc">对接官方 GitHub Releases（零前台外连、零遥测）；任何优化异常自动 fail-open 回退原页面。</p>
							</div>
							<span class="ec-pill <?php echo ! empty( $updStatus['update_available'] ) ? 'ec-pill--warn' : ( ! empty( $updStatus['auto_update'] ) ? 'ec-pill--ok' : 'ec-pill--muted' ); ?>">
								<span class="ec-pill-dot" aria-hidden="true"></span>
								<?php
								if ( ! empty( $updStatus['update_available'] ) ) {
									echo esc_html( '发现新版 v' . $updStatus['latest'] );
								} elseif ( ! empty( $updStatus['auto_update'] ) ) {
									echo 'WP 自动更新开启';
								} else {
									echo '手动更新';
								}
								?>
							</span>
						</div>
						<div class="ec-card-body">
							<dl class="ec-meta-dl ec-num">
								<div>
									<dt>上次清空 / 上次预热</dt>
									<dd><?php echo esc_html( ( $lastFlsh ? date_i18n( 'm-d H:i', $lastFlsh ) : '未清空' ) . ' · ' . ( $lastWarm ? date_i18n( 'm-d H:i', $lastWarm ) : '未预热' ) ); ?></dd>
								</div>
								<div>
									<dt>版本与最新 Release</dt>
									<dd>
										v<?php echo esc_html( FEATHERCACHE_VERSION ); ?>
										<?php if ( '' !== $updStatus['latest'] ) : ?>
											/ 最新 v<?php echo esc_html( $updStatus['latest'] ); ?>
										<?php endif; ?>
									</dd>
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

								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ec-inline-form">
									<input type="hidden" name="action" value="feathercache_check_update">
									<input type="hidden" name="ec_tab" value="overview">
									<?php wp_nonce_field( 'feathercache_check_update' ); ?>
									<button type="submit" class="button ec-btn">检查更新</button>
								</form>

								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ec-inline-form">
									<input type="hidden" name="action" value="feathercache_toggle_autoupdate">
									<input type="hidden" name="ec_tab" value="overview">
									<input type="hidden" name="ec_autoupdate" value="<?php echo ! empty( $updStatus['auto_update'] ) ? '0' : '1'; ?>">
									<?php wp_nonce_field( 'feathercache_toggle_autoupdate' ); ?>
									<button type="submit" class="button <?php echo ! empty( $updStatus['auto_update'] ) ? 'ec-btn' : 'button-primary ec-btn'; ?>">
										<?php echo ! empty( $updStatus['auto_update'] ) ? '关闭自动更新' : '开启自动更新'; ?>
									</button>
								</form>

								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ec-inline-form" data-ec-confirm="reset">
									<input type="hidden" name="action" value="feathercache_reset">
									<?php wp_nonce_field( 'feathercache_reset' ); ?>
									<button type="submit" class="button ec-btn ec-btn-danger">恢复推荐默认</button>
								</form>

								<?php if ( ! empty( $updStatus['update_available'] ) ) : ?>
									<a class="button button-primary ec-btn" href="<?php echo esc_url( admin_url( 'update-core.php' ) ); ?>">前往 WP 一键更新</a>
								<?php endif; ?>
							</div>
						</div>
					</div>
				</div>

				<!-- Active Optimization Matrix (collapsible so Overview stays calm) -->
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
				$matrixOn = 0;
				foreach ( $matrix as $mRow ) {
					if ( ! empty( $mRow['on'] ) ) {
						++$matrixOn;
					}
				}
				?>
				<details class="ec-card ec-advanced">
					<summary class="ec-advanced-summary">
						<div>
							<span class="ec-card-title">双 100 优化管线明细（当前已开启 <?php echo esc_html( (string) $matrixOn ); ?> / 6 项）</span>
							<span class="ec-advanced-hint">点击展开查看 6 大引擎运行状态</span>
						</div>
						<span class="ec-advanced-chevron" aria-hidden="true"></span>
					</summary>
					<div class="ec-card-body">
						<div class="ec-matrix">
							<?php foreach ( $matrix as $row ) : ?>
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
						<div class="ec-action-bar" style="margin-top:14px">
							<button type="button" class="button button-small ec-btn" data-ec-jump-tab="cache">调整缓存与排除</button>
							<button type="button" class="button button-small ec-btn" data-ec-jump-tab="frontend">调整加速开关与白名单</button>
						</div>
					</div>
				</details>
				</div>
			</section>

			<!-- ==================== SINGLE SETTINGS FORM WRAPPING TAB 2 (CACHE) + TAB 3 (FRONTEND) ==================== -->
			<form id="ec-settings-form" method="post" action="options.php">
				<?php settings_fields( 'feathercache' ); ?>

				<!-- ==================== TAB 2: CACHE & EXCLUSIONS ==================== -->
				<section role="tabpanel" id="ec-panel-cache" aria-labelledby="ec-tab-cache" data-ec-panel="cache" aria-hidden="<?php echo 'cache' === $activeTab ? 'false' : 'true'; ?>" class="ec-tabpanel"<?php echo 'cache' === $activeTab ? '' : ' hidden="until-found"'; ?>>
					<div class="ec-panel-inner ec-stack">
					<div class="ec-guide-bar">
						<span><strong>小白提示：</strong>绝大多数站点保持默认即可；只有某个页面不想被缓存（或单独出兼容问题）时，才需要把它填进右侧「排除缓存 URL」。</span>
					</div>

					<div class="ec-grid-2">
						<!-- Card 2A: Everyday Cache Switches -->
						<div class="ec-card">
							<div class="ec-card-head">
								<div>
									<h2 class="ec-card-title">基础缓存开关（常用）</h2>
									<p class="ec-card-desc">控制全站静态加速、发文章自动清缓与后台自动预热。</p>
								</div>
							</div>
							<div class="ec-field-list">
								<?php
								self::renderSwitchRow( 'page_cache', '启用整页静态缓存', '把页面存成静态 HTML 极速直出（关闭后仅停用整页缓存，下方前端优化仍可独立运行）。', $s );
								self::renderSwitchRow( 'purge_on_save', '发文章 / 改页面时自动刷新缓存', '自动监听文章发布、页面编辑、评论、菜单与 WooCommerce 库存变更。', $s );
								self::renderSwitchRow( 'warmer_enabled', '后台自动预热（让首个访客也秒开）', '清缓存或到期后自动在后台无阻塞提前生成缓存，已缓存页面自动跳过。', $s );
								self::renderSwitchRow( 'github_updates', '启用 GitHub Releases 新版检测', '仅在后台/定时任务检测官方仓库更新（前台访客零外连）。', $s );
								?>
							</div>
						</div>

						<!-- Card 2B: Page Exclusions & Purge Mode -->
						<div class="ec-card">
							<div class="ec-card-head">
								<div>
									<h2 class="ec-card-title">不缓存哪些页面？（单页异常排除区）</h2>
									<p class="ec-card-desc">填入此处的路径将<strong>同时跳过整页缓存与全部 JS/CSS 优化</strong>，100% 原样直出。</p>
								</div>
							</div>
							<?php
							self::renderTextareaField( 'exclude_urls', '排除缓存 URL（每行一条）', '例如 <code>/checkout</code>、<code>/promo-page/</code> 或 <code>#正则#</code>。多语种站写 <code>/checkout</code> 会自动覆盖 <code>/ar/checkout/</code>。', $s, 4 );
							?>
							<div class="ec-radio-cards" role="radiogroup" aria-label="自动清除模式" style="border-block-start:1px solid var(--ec-border)">
								<label class="ec-radio-card <?php echo 'smart' === $s['purge_mode'] ? 'is-selected' : ''; ?>" for="ec-opt-purge_mode-smart">
									<input type="radio" id="ec-opt-purge_mode-smart" name="<?php echo esc_attr( $opt ); ?>[purge_mode]" value="smart" <?php checked( 'smart', $s['purge_mode'] ); ?>>
									<span>
										<span class="ec-radio-card-title">精准清除 <span class="ec-rec-tag">推荐</span></span>
										<span class="ec-radio-card-desc">改哪页只清哪页及关联归档/多语种，命中率最高。</span>
									</span>
								</label>
								<label class="ec-radio-card <?php echo 'full' === $s['purge_mode'] ? 'is-selected' : ''; ?>" for="ec-opt-purge_mode-full">
									<input type="radio" id="ec-opt-purge_mode-full" name="<?php echo esc_attr( $opt ); ?>[purge_mode]" value="full" <?php checked( 'full', $s['purge_mode'] ); ?>>
									<span>
										<span class="ec-radio-card-title">全站清空</span>
										<span class="ec-radio-card-desc">任意内容变更即清空全部页面缓存（适合强联动小站）。</span>
									</span>
								</label>
							</div>
						</div>
					</div>

					<!-- Advanced Cache & Server Settings (collapsed by default for beginners) -->
					<details class="ec-card ec-advanced">
						<summary class="ec-advanced-summary">
							<div>
								<span class="ec-card-title">高级底层设置（缓存时长 / 压缩 / 广告参数 / WP Hide 路径映射）</span>
								<span class="ec-advanced-hint">已按 2026 最佳实践预调完毕 · 懂技术或有特殊需求再展开（13 项）</span>
							</div>
							<span class="ec-advanced-chevron" aria-hidden="true"></span>
						</summary>
						<div class="ec-advanced-body">
							<div class="ec-grid-2">
								<div class="ec-subcard">
									<div class="ec-subcard-title">缓存时长与预热上限</div>
									<div class="ec-field-list">
										<?php
										self::renderNumberRow( 'cache_ttl', '缓存有效期 (TTL)', '默认 86,400 秒（24 小时）；内容变更会自动秒级清除，无需调短（300 – 2,592,000 秒）。', $s, 300, 2592000, '秒' );
										self::renderNumberRow( 'cache_swr', 'SWR 过期宽限期', 'TTL 过期后立即返回旧页并后台静默重建，消除冷缓存慢首字节（默认 86,400 秒；0 = 关闭）。', $s, 0, 604800, '秒' );
										self::renderNumberRow( 'warmer_limit', '单轮自动预热页数上限', '每轮从 Sitemap 收集的最大 URL 数（默认 150，范围 0 – 500）。', $s, 0, 500, '页' );
										self::renderSwitchRow( 'mobile_cache', '移动端独立缓存视图', '按设备拆分缓存。现代响应式站点请保持关闭以省一半磁盘与预热时间。', $s );
										?>
									</div>
								</div>
								<div class="ec-subcard">
									<div class="ec-subcard-title">预压缩、服务器协同与诊断</div>
									<div class="ec-field-list">
										<?php
										self::renderSwitchRow( 'gzip', 'Gzip (Level 9) 预压缩', '离线生成 <code>.html.gz</code> 纯体侧车文件，命中时零 CPU 直出。', $s );
										self::renderSwitchRow( 'brotli', 'Brotli (Level 9) 预压缩', '当 PHP 安装 <code>ext-brotli</code> 时自动生成 <code>.html.br</code>（未安装时无感回退 Gzip）。', $s );
										self::renderSwitchRow( 'litespeed_bridge', 'Hostinger / LiteSpeed 原生联动', '仅在 LiteSpeed 环境下输出 <code>X-LiteSpeed-Tag</code> 与按标签清除头。', $s );
										self::renderSwitchRow( 'minify_html', '安全压缩 HTML 空白与注释', '自动保护 <code>&lt;pre&gt;</code>、<code>&lt;textarea&gt;</code>、<code>&lt;script&gt;</code>、<code>&lt;style&gt;</code>。', $s );
										self::renderSwitchRow( 'serve_header', '输出 X-FeatherCache 诊断头', '在响应头中标记 <code>HIT</code> / <code>STALE</code> / <code>MISS</code> / <code>BYPASS (noec)</code>。', $s );
										self::renderSwitchRow( 'api_key_enabled', '启用外部 AI 接管 API 密钥 (X-EvolutionCache-Key)', '允许 AI 工具或脚本凭密钥调用 REST 接口（自带单 IP 防爆破限流）；若暂不使用外部 AI 接管可随时关闭，关闭后仅允许管理员登录态访问。', $s );
										self::renderSwitchRow( 'noec_public', '允许匿名访客使用公开 ?noec=1（关闭更防击穿）', '默认关闭以防恶意脚本用 <code>?noec=1</code> 绕过缓存打穿源站：已登录管理员仍可直接用 <code>?noec=1</code>，匿名/AI 排查请使用站点专属口令 <code>?' . esc_html( $noecParam ) . '</code>。', $s );
										?>
									</div>
								</div>
							</div>

							<div class="ec-subcard" style="margin-top:16px">
								<div class="ec-subcard-title">高级 Cookie、查询参数与路径映射规则</div>
								<div class="ec-grid-2 ec-grid-2--flush">
									<div>
										<?php
										self::renderTextareaField( 'cookie_exclude', '额外绕过 Cookie 前缀', '命中前缀的访客跳过整页缓存（已内置登录态与非空 WooCommerce 购物车检测）。', $s, 3 );
										self::renderTextareaField( 'custom_path_aliases', '自定义路径映射（WP Hide 等）', '格式：<code>/对外前缀/ =&gt; /wp-content/</code>，用于定位被隐藏路径改写的本地 CSS/图片。', $s, 3, '/assets/ => /wp-content/' );
										?>
									</div>
									<div class="ec-split-col">
										<?php
										self::renderTextareaField( 'query_whitelist', '允许分键缓存的查询参数', '白名单内参数归一化参与缓存键，未知参数走动态渲染。', $s, 4 );
										self::renderTextareaField( 'query_ignore', '忽略的营销 / 广告追踪参数', '支持尾缀 <code>*</code>（如 <code>utm_*</code>），已内置 Google/Meta/TikTok 全量广告参数。', $s, 5 );
										?>
									</div>
								</div>
							</div>
						</div>
					</details>
					</div>
				</section>

				<!-- ==================== TAB 3: FRONTEND SWITCHES & WHITELISTS ==================== -->
				<section role="tabpanel" id="ec-panel-frontend" aria-labelledby="ec-tab-frontend" data-ec-panel="frontend" aria-hidden="<?php echo 'frontend' === $activeTab ? 'false' : 'true'; ?>" class="ec-tabpanel"<?php echo 'frontend' === $activeTab ? '' : ' hidden="until-found"'; ?>>
					<div class="ec-panel-inner ec-stack">
					<div class="ec-guide-bar">
						<span><strong>按排查高频排序：</strong>先看 ① <strong>JS 交互</strong>（按钮/弹窗/轮播），再看 ② <strong>CSS 排版</strong>，再看 ③ <strong>图片</strong>；低频专家参数已自动折叠。想整套切换档位？</span>
						<button type="button" class="button button-small ec-btn" data-ec-jump-tab="overview">回总览一键选档</button>
					</div>

					<!-- Priority 1: JavaScript Execution & Whitelist -->
					<div class="ec-card">
						<div class="ec-card-head">
							<div>
								<h2 class="ec-card-title">1. JavaScript 脚本加速（按钮 / 弹窗 / 表单 / 轮播）</h2>
								<p class="ec-card-desc">交互异常时最先看这里：把出问题的脚本关键词放进白名单，或临时切换为「仅外链 Defer」。</p>
							</div>
						</div>
						<div class="ec-radio-cards" role="radiogroup" aria-label="JavaScript 加载模式">
							<label class="ec-radio-card <?php echo 'delay' === $s['js_mode'] ? 'is-selected' : ''; ?>" for="ec-opt-js_mode-delay">
								<input type="radio" id="ec-opt-js_mode-delay" name="<?php echo esc_attr( $opt ); ?>[js_mode]" value="delay" <?php checked( 'delay', $s['js_mode'] ); ?>>
								<span>
									<span class="ec-radio-card-title">交互后延迟执行 <span class="ec-rec-tag">极速推荐</span></span>
									<span class="ec-radio-card-desc">手机端分数最高（TBT 趋近 0ms）；用户首次滑动/点击即按序执行，自动保护常见菜单、切换器与 <code>onclick</code>。</span>
								</span>
							</label>
							<label class="ec-radio-card <?php echo 'defer' === $s['js_mode'] ? 'is-selected' : ''; ?>" for="ec-opt-js_mode-defer">
								<input type="radio" id="ec-opt-js_mode-defer" name="<?php echo esc_attr( $opt ); ?>[js_mode]" value="defer" <?php checked( 'defer', $s['js_mode'] ); ?>>
								<span>
									<span class="ec-radio-card-title">仅外链 Defer <span class="ec-rec-tag ec-rec-tag--info">稳健</span></span>
									<span class="ec-radio-card-desc">不延迟脚本执行，仅给阻塞外链补 <code>defer</code>；老插件多、交互复杂时最稳。</span>
								</span>
							</label>
							<label class="ec-radio-card <?php echo 'off' === $s['js_mode'] ? 'is-selected' : ''; ?>" for="ec-opt-js_mode-off">
								<input type="radio" id="ec-opt-js_mode-off" name="<?php echo esc_attr( $opt ); ?>[js_mode]" value="off" <?php checked( 'off', $s['js_mode'] ); ?>>
								<span>
									<span class="ec-radio-card-title">关闭 JS 优化</span>
									<span class="ec-radio-card-desc">100% 原样保留所有 <code>&lt;script&gt;</code> 标签不做修改。</span>
								</span>
							</label>
						</div>
						<div style="border-block-start:1px solid var(--ec-border)">
							<?php
							self::renderTextareaField( 'js_delay_exclude', 'JS 排除白名单（哪个插件交互失灵填这里）', '每行一个关键词（如 <code>swiper</code>、<code>wpforms</code>、<code>woocommerce</code>），支持匹配 <code>src</code> / <code>id</code> / 内联内容；命中的脚本自动降级 <code>defer</code> 并保护配套 <code>*-js-extra</code>。', $s, 3, "swiper\nwpforms" );
							?>
						</div>
						<details class="ec-sub-advanced">
							<summary class="ec-sub-advanced-summary">
								<span>高级微调：无交互超时兜底（默认 12000ms，一般无需修改）</span>
								<span class="ec-advanced-chevron" aria-hidden="true"></span>
							</summary>
							<div class="ec-field-list">
								<?php
								self::renderNumberRow( 'js_delay_timeout', '无交互超时兜底', '默认 12000ms（避开 Lighthouse 观测窗同时保障统计埋点上报）；设 <code>0</code> 为纯交互触发（不生成定时器）。', $s, 0, 30000, '毫秒', 100 );
								?>
							</div>
						</details>
					</div>

					<!-- Priority 2: CSS Rendering & Whitelist -->
					<div class="ec-card">
						<div class="ec-card-head">
							<div>
								<h2 class="ec-card-title">2. CSS 样式与首屏渲染（排版错位 / 闪屏看这里）</h2>
								<p class="ec-card-desc">常规只看左侧 3 个主开关与右侧白名单；如遇样式错位，优先关闭「自动 Critical CSS」或把样式名填进白名单。</p>
							</div>
						</div>
						<div class="ec-grid-2 ec-grid-2--flush">
							<div class="ec-field-list">
								<?php
								self::renderSwitchRow( 'css_minify', '压缩本地 CSS 样式表', '减小样式文件体积（词法安全保护 <code>calc()</code>、Tailwind 与相对路径）。', $s );
								self::renderSwitchRow( 'css_defer', '非首屏 CSS 异步加载', '避免大体积样式阻塞首屏显示；<strong>排查样式错位时可先关闭测试</strong>。', $s );
								self::renderSwitchRow( 'css_auto_critical', '自动提取首屏 Critical CSS', '把首屏样式内联进 <code>&lt;head&gt;</code> 防白屏；<strong>排查排版闪屏/错位时优先关闭</strong>。', $s );
								?>
							</div>
							<div class="ec-split-col">
								<?php
								self::renderTextareaField( 'css_exclude', 'CSS 排除白名单（保持同步加载）', '某套样式异步后错位？把样式文件名或 <code>id</code> 关键词填这里（每行一条）。', $s, 5, "elementor-post-\nwoocommerce" );
								?>
							</div>
						</div>
						<details class="ec-sub-advanced">
							<summary class="ec-sub-advanced-summary">
								<span>CSS 深度微调（内联去重 / 核心 RUCSS / 字体 swap / 防抖动 / 手工 Critical CSS · 5 项）</span>
								<span class="ec-advanced-chevron" aria-hidden="true"></span>
							</summary>
							<div class="ec-grid-2 ec-grid-2--flush">
								<div class="ec-field-list">
									<?php
									self::renderSwitchRow( 'css_inline_optimize', '原位压缩并去重内联 &lt;style&gt;', '保持 <code>&lt;body&gt;</code> 内联样式位置不变，跨块去除重复 <code>@font-face</code> 与 <code>@keyframes</code>。', $s );
									self::renderSwitchRow( 'css_rucss_core', '精简 WordPress 核心冗余样式', '按全页 DOM 指纹保守裁剪未用到的 <code>wp-block-library</code> / <code>classic-theme-styles</code>。', $s );
									self::renderSwitchRow( 'css_font_display', '补齐 @font-face font-display: swap', '消除字体下载期间文字白屏（FOIT）。', $s );
									self::renderSwitchRow( 'no_trans_boot', '首屏渲染期短时防过渡抖动 (380B)', '首两帧禁用 CSS transition/animation，杜绝异步样式就绪瞬间触发画面跳动。', $s );
									?>
								</div>
								<div class="ec-split-col">
									<?php
									self::renderTextareaField( 'critical_css', '手工全局 Critical CSS（可选）', '支持子代选择器 <code>&gt;</code> 与内联 SVG Data-URI（上限 64KB，留空即全自动）。', $s, 7 );
									?>
								</div>
							</div>
						</details>
					</div>

					<!-- Priority 3: Images, LCP & Video Embeds -->
					<div class="ec-card">
						<div class="ec-card-head">
							<div>
								<h2 class="ec-card-title">3. 图片、首屏主图 (LCP) 与视频占位</h2>
								<p class="ec-card-desc">后台全自动转 AVIF/WebP 并保护首屏主图秒开；如遇商品变体 JS 动态换图异常，可关闭第一项。</p>
							</div>
						</div>
						<div class="ec-field-list">
							<?php
							self::renderSwitchRow( 'img_avif_webp', '自动转码 AVIF / WebP 现代图片格式', '后台自动扫描媒体库无感转码，显著减重图片体积；若遇到特殊画册/换图脚本冲突可关闭。', $s );
							self::renderSwitchRow( 'img_lcp', '首屏主图 (LCP) 智能优先加载', '自动识别首屏大图（跳过 Logo/国旗），移除误加的懒加载并高优预加载。', $s );
							self::renderSwitchRow( 'img_lazy', '下方图片原生懒加载', '首屏外图片滚动到附近再下载，加快首屏打开速度。', $s );
							self::renderSwitchRow( 'embed_facade', 'YouTube / Vimeo 视频静态封面占位', '点击播放才加载第三方视频脚本，大幅减少无用流量。', $s );
							?>
						</div>
						<details class="ec-sub-advanced">
							<summary class="ec-sub-advanced-summary">
								<span>图片细节微调（补齐宽高防跳动 / sizes 纠偏 / 多断点宽度 / 急加载张数 · 4 项）</span>
								<span class="ec-advanced-chevron" aria-hidden="true"></span>
							</summary>
							<div class="ec-field-list">
								<?php
								self::renderSwitchRow( 'img_dimensions', '全站图片 / SVG / 国旗自动补齐宽高', '自动探测本地光栅图与 SVG <code>viewBox</code> 补齐成对 <code>width</code> + <code>height</code> 锁死 CLS=0。', $s );
								self::renderSwitchRow( 'img_sizes_fix', '自动纠偏异常 sizes 属性', '修正移动端误声明超大宽度（如 1400px）的问题，防止手机下载超大原图。', $s );
								self::renderSwitchRow( 'img_resize', '多断点响应式转码 (384/480/768/1024w)', '配合 AVIF/WebP 后台生成多尺寸变体；关闭时仅转码单张原宽图。', $s );
								self::renderNumberRow( 'img_eager_count', '正文首屏急加载图片数', '除页头与主 LCP 外，正文中不懒加载的图片张数（0 – 10；页头 Logo 不占用名额）。', $s, 0, 10, '张' );
								?>
							</div>
						</details>
					</div>

					<!-- Priority 4: Fonts, Sections & A11y (collapsed cleanly by default) -->
					<details class="ec-card ec-advanced">
						<summary class="ec-advanced-summary">
							<div>
								<span class="ec-card-title">4. 字体防闪烁、长页面提速与无障碍增强（7 项 · 默认已适配）</span>
								<span class="ec-advanced-hint">零外网请求，已自动识别多语种与长页面区块；如页面中下段固定弹窗被裁切可展开关闭「首屏外 Section 延迟渲染」</span>
							</div>
							<span class="ec-advanced-chevron" aria-hidden="true"></span>
						</summary>
						<div class="ec-field-list">
							<?php
							self::renderSwitchRow( 'fonts_preconnect', '按需 Google Fonts 预连接 (Preconnect)', '仅当页面实际加载 Google Fonts 时注入，并自动补齐 <code>crossorigin</code>。', $s );
							self::renderSwitchRow( 'fonts_preload', '按语种智能治理 WOFF2 字体预加载', '自动剥离跨语种误预加载（如阿语页上的拉丁字体），仅预加载 &le;32KB 主字体。', $s );
							self::renderSwitchRow( 'fonts_metric_override', '静态 Metric Override 字体防跳动回退', '内置 50 款常见字体度量表，降低网页字体加载时的文字抖动。', $s );
							self::renderSwitchRow( 'fonts_hero_optional', 'Hero 小字体使用 font-display: optional（实验性）', '可选激进项：对已预加载的 &le;32KB 主字体启用严格零闪烁策略。', $s );
							self::renderSwitchRow( 'section_cv_auto', '首屏外 &lt;section&gt; 延迟渲染 (content-visibility: auto)', '跳过前 3 屏、表单、fixed/sticky 与弹窗以加快长落地页渲染；<strong>如中下段固定浮层被裁切可关闭</strong>。', $s );
							self::renderSwitchRow( 'speculation_rules', 'Speculation Rules 站内预取（可选）', '为普通内链注入轻量文档预取，自动排除后台、购物车与退出链接。', $s );
							self::renderSwitchRow( 'a11y_fix', 'WCAG 2.5.3 多语种无障碍自动增强', '补全空图标链接标签、隐藏装饰 SVG 与安全 <code>rel="noopener"</code>，拉满 Accessibility 100 分。', $s );
							?>
						</div>
					</details>
					</div>
				</section>

				<!-- Flush Bottom-Docked Sticky Save Bar (visible on cache & frontend tabs) -->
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
			<section role="tabpanel" id="ec-panel-ai" aria-labelledby="ec-tab-ai" data-ec-panel="ai" aria-hidden="<?php echo 'ai' === $activeTab ? 'false' : 'true'; ?>" class="ec-tabpanel"<?php echo 'ai' === $activeTab ? '' : ' hidden="until-found"'; ?>>
				<div class="ec-panel-inner ec-stack">
				<!-- Card 4A: One-Click Copy AI Troubleshooting Prompt -->
				<div class="ec-card ec-card--highlight">
					<div class="ec-card-head">
						<div>
							<h2 class="ec-card-title">一键复制 AI 排障指令（站长最省心）</h2>
							<p class="ec-card-desc">哪个页面按钮点不动或排版异常？点右侧按钮复制指令，发给你的 AI（Cursor / Antigravity / Claude / Codex）并补充问题现象，AI 会自动对比 <code>?noec=1</code> 精准写入白名单并验货；每次改动自动存快照，随时可一键撤销。</p>
						</div>
						<div class="ec-action-bar">
							<button type="button" class="button button-primary ec-btn" data-ec-copy-ai-prompt="with-key">复制排障指令（含当前密钥）</button>
							<button type="button" class="button ec-btn" data-ec-copy-ai-prompt="masked">复制脱敏版</button>
						</div>
					</div>
					<div class="ec-card-body">
						<div class="ec-code-block">
							<div class="ec-code-head">
								<span>AI 接管排障模板 · 页面展示已脱敏防肩窥（点上方“含当前密钥”按钮自动填充到剪贴板）</span>
							</div>
							<pre id="ec-code-ai-prompt" class="ec-code-pre ec-code-pre--wrap"><?php echo esc_html( $aiPromptSnippet ); ?></pre>
						</div>
					</div>
				</div>

				<!-- Card 4B: API Key Vault -->
				<div class="ec-card">
					<div class="ec-card-head">
						<div>
							<h2 class="ec-card-title">AI 接管认证密钥 (X-EvolutionCache-Key)</h2>
							<p class="ec-card-desc">供外部 AI 代理、部署脚本与 CI/CD 安全调用全部管理端点（仅限操作插件自身白名单配置与缓存，自带防爆破限流，绝不暴露服务器权限）。</p>
						</div>
						<span class="ec-pill <?php echo ! empty( $s['api_key_enabled'] ) ? 'ec-pill--ok' : 'ec-pill--muted'; ?>">
							<span class="ec-pill-dot" aria-hidden="true"></span><?php echo ! empty( $s['api_key_enabled'] ) ? '密钥接入已开启' : '密钥接入已停用'; ?>
						</span>
					</div>
					<div class="ec-card-body">
						<div class="ec-key-box" data-ec-key-vault data-ec-key="<?php echo esc_attr( $rawKey ); ?>" data-ec-masked="<?php echo esc_attr( $maskedKey ); ?>" data-ec-noec-token="<?php echo esc_attr( $noecToken ); ?>">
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

				<!-- Card 4C: REST Endpoints Reference (10 operations) -->
				<div class="ec-card">
					<div class="ec-card-head">
						<div>
							<h2 class="ec-card-title">REST API 端点参考（含 AI 可写调优与回滚）</h2>
							<p class="ec-card-desc">支持 <code>X-EvolutionCache-Key</code>、WordPress Application Password 或登录态 Cookie + Nonce 鉴权；所有写配置请求均先自动保存快照。</p>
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
									<td>版本、当前档位、安全模式/快照状态、drop-in、缓存明细、图片队列与预热游标</td>
								</tr>
								<tr>
									<td><span class="ec-method ec-method--get">GET</span></td>
									<td><code><?php echo esc_html( $restSett ); ?></code></td>
									<td>获取当前配置、档位与快照信息（<code>api_key</code> 始终脱敏，绝不明文返回）</td>
								</tr>
								<tr>
									<td><span class="ec-method ec-method--post">POST</span></td>
									<td><code><?php echo esc_html( $restSett ); ?></code></td>
									<td>AI 写入调优：支持 <code>{"append":{"js_delay_exclude":["swiper"]}}</code>、<code>{"remove":{...}}</code>、<code>{"preset":"balanced"}</code>、<code>{"safe_mode":true}</code>、<code>{"rollback":true}</code> 或白名单局部 <code>{"settings":{...}}</code>（禁止改密钥，自动快照并清缓）</td>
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
									<td>实时读取预热进度，并同步返回缓存磁盘统计（<code>stats</code>）与图片转码进度（<code>images</code>）</td>
								</tr>
								<tr>
									<td><span class="ec-method ec-method--post">POST</span></td>
									<td><code><?php echo esc_html( $restTick ); ?></code></td>
									<td><code>{"budget":6,"clientWarmed":[]}</code> — 推进单次有界预热切片（预热空闲时协同推进图片队列）</td>
								</tr>
								<tr>
									<td><span class="ec-method ec-method--post">POST</span></td>
									<td><code><?php echo esc_html( $restImgTick ); ?></code></td>
									<td><code>{"budget":12,"async":false}</code> — 推进零 SQL 媒体库扫描与多断点 AVIF/WebP 转码切片</td>
								</tr>
								<tr>
									<td><span class="ec-method ec-method--post">POST</span></td>
									<td><code><?php echo esc_html( $restCrit ); ?></code></td>
									<td><code>{"path":"/","css":"...","mobile":false}</code> — 推送 Mode B 预计算关键 CSS 并软刷新</td>
								</tr>
							</tbody>
						</table>
					</div>
				</div>

				<!-- Card 4D: Collapsible Developer Snippets (cURL, WP-CLI, Nginx) -->
				<details class="ec-card ec-advanced">
					<summary class="ec-advanced-summary">
						<div>
							<span class="ec-card-title">开发者命令行与服务器参考（cURL / WP-CLI / Nginx）</span>
							<span class="ec-advanced-hint">点击展开复制 cURL、WP-CLI 快捷命令与 Nginx 静态资产防泄漏规则</span>
						</div>
						<span class="ec-advanced-chevron" aria-hidden="true"></span>
					</summary>
					<div class="ec-advanced-body ec-stack">
						<div class="ec-grid-2">
							<div class="ec-code-block">
								<div class="ec-code-head">
									<span>bash · REST API (cURL)</span>
									<button type="button" class="ec-code-copy" data-ec-copy-target="ec-code-curl">复制</button>
								</div>
								<pre id="ec-code-curl" class="ec-code-pre"><?php echo esc_html( $curlSnippet ); ?></pre>
							</div>

							<div class="ec-code-block">
								<div class="ec-code-head">
									<span>shell · WP-CLI</span>
									<button type="button" class="ec-code-copy" data-ec-copy-target="ec-code-cli">复制</button>
								</div>
								<pre id="ec-code-cli" class="ec-code-pre"><?php echo esc_html( $cliSnippet ); ?></pre>
							</div>
						</div>

						<div class="ec-code-block">
							<div class="ec-code-head">
								<span>nginx.conf · 静态资产与隐藏文件阻断</span>
								<button type="button" class="ec-code-copy" data-ec-copy-target="ec-code-nginx">复制</button>
							</div>
							<pre id="ec-code-nginx" class="ec-code-pre"><?php echo esc_html( $nginxSnippet ); ?></pre>
						</div>
					</div>
				</details>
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
				<label class="ec-field-label" for="<?php echo esc_attr( $id ); ?>"><?php echo wp_kses( $label, array( 'code' => array(), 'strong' => array() ) ); ?></label>
				<p class="ec-field-help"><?php echo wp_kses( $helpHtml, array( 'code' => array(), 'strong' => array() ) ); ?></p>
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
				<p class="ec-field-help"><?php echo wp_kses( $helpHtml, array( 'code' => array(), 'strong' => array() ) ); ?></p>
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
			<p class="ec-field-help"><?php echo wp_kses( $helpHtml, array( 'code' => array(), 'strong' => array() ) ); ?></p>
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
				return array( 'type' => 'ok', 'text' => '已恢复双 100 推荐默认配置（已自动保存旧快照并保留当前 API 密钥），旧页面缓存已清空。' );
			}
			if ( 'preset_turbo' === $msg ) {
				return array( 'type' => 'ok', 'text' => '已切换至「极速双 100」档位（切换前快照已保存），页面缓存已自动刷新。' );
			}
			if ( 'preset_balanced' === $msg ) {
				return array( 'type' => 'info', 'text' => '已切换至「稳健兼容模式」档位（已关闭激进延迟与 Critical CSS，保留整页缓存与 Defer），页面缓存已刷新。' );
			}
			if ( 'preset_cache_only' === $msg ) {
				return array( 'type' => 'warn', 'text' => '已切换至「纯净缓存」档位（零 JS/CSS/图片改写，仅保留静态缓存），页面缓存已刷新。' );
			}
			if ( 'preset_invalid' === $msg ) {
				return array( 'type' => 'warn', 'text' => '无效的档位名称，未修改当前配置。' );
			}
			if ( 'safe_on' === $msg ) {
				return array( 'type' => 'warn', 'text' => '已进入紧急安全模式（纯净缓存、零前端改写），原配置快照已备份，旧页面缓存已清空。' );
			}
			if ( 'safe_off' === $msg ) {
				return array( 'type' => 'ok', 'text' => '已退出紧急安全模式并还原之前的优化配置，页面缓存已刷新。' );
			}
			if ( 'snapshot_restored' === $msg ) {
				return array( 'type' => 'ok', 'text' => '已从最近一次快照还原配置（API 密钥保持不变），页面缓存已刷新。' );
			}
			if ( 'snapshot_empty' === $msg ) {
				return array( 'type' => 'warn', 'text' => '暂无可恢复的配置快照。' );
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
