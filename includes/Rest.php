<?php
/**
 * REST API endpoints for AI agent takeover (Codex, ZCode, WorkBuddy, …).
 *
 * Auth: WordPress Application Passwords (Basic), cookie+nonce, or dedicated
 * X-EvolutionCache-Key header. Every route requires manage_options.
 *
 * @package FeatherCache
 */

namespace FeatherCache;

defined( 'ABSPATH' ) || exit;

final class Rest {

	public static function boot(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes(): void {
		register_rest_route(
			'evolutioncache/v1',
			'/status',
			array(
				'methods'             => 'GET',
				'permission_callback' => array( __CLASS__, 'canManage' ),
				'callback'            => array( __CLASS__, 'status' ),
			)
		);

		register_rest_route(
			'evolutioncache/v1',
			'/flush',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( __CLASS__, 'canManage' ),
				'callback'            => array( __CLASS__, 'flush' ),
			)
		);

		register_rest_route(
			'evolutioncache/v1',
			'/purge',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( __CLASS__, 'canManage' ),
				'callback'            => array( __CLASS__, 'purge' ),
			)
		);

		register_rest_route(
			'evolutioncache/v1',
			'/warm',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( __CLASS__, 'canManage' ),
				'callback'            => array( __CLASS__, 'warm' ),
			)
		);

		register_rest_route(
			'evolutioncache/v1',
			'/warmer',
			array(
				'methods'             => 'GET',
				'permission_callback' => array( __CLASS__, 'canManage' ),
				'callback'            => array( __CLASS__, 'warmer' ),
			)
		);

		register_rest_route(
			'evolutioncache/v1',
			'/warmer/tick',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( __CLASS__, 'canManageOrSignedTick' ),
				'callback'            => array( __CLASS__, 'warmerTick' ),
			)
		);

		register_rest_route(
			'evolutioncache/v1',
			'/images/tick',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( __CLASS__, 'checkImagesTickPermission' ),
				'callback'            => array( __CLASS__, 'imagesTick' ),
			)
		);

		register_rest_route(
			'evolutioncache/v1',
			'/critical-css',
			array(
				'methods'             => 'POST',
				'permission_callback' => array( __CLASS__, 'canManage' ),
				'callback'            => array( __CLASS__, 'criticalCss' ),
			)
		);

		register_rest_route(
			'evolutioncache/v1',
			'/settings',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => array( __CLASS__, 'canManage' ),
					'callback'            => array( __CLASS__, 'settings' ),
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => array( __CLASS__, 'canManage' ),
					'callback'            => array( __CLASS__, 'updateSettings' ),
				),
			)
		);
	}

	/** Max failed X-EvolutionCache-Key attempts per hashed IP within the rate-limit window. */
	const AUTH_FAIL_LIMIT  = 10;
	const AUTH_FAIL_WINDOW = 900; // 15 minutes.

	/**
	 * @param \WP_REST_Request|null $request
	 * @return bool|\WP_Error
	 */
	public static function canManage( $request = null ) {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		$provided = '';
		if ( is_object( $request ) && method_exists( $request, 'get_header' ) ) {
			$provided = (string) $request->get_header( 'x-evolutioncache-key' );
		}
		if ( '' === $provided && isset( $_SERVER['HTTP_X_EVOLUTIONCACHE_KEY'] ) ) {
			$provided = (string) $_SERVER['HTTP_X_EVOLUTIONCACHE_KEY'];
		}
		if ( '' === $provided ) {
			return false;
		}

		$s = Options::all();
		if ( array_key_exists( 'api_key_enabled', $s ) && empty( $s['api_key_enabled'] ) ) {
			return new \WP_Error(
				'ec_api_key_disabled',
				'External X-EvolutionCache-Key authentication is disabled in EvolutionCache settings.',
				array( 'status' => 403 )
			);
		}

		$rlKey = self::authRateLimitKey();
		$fails = ( '' !== $rlKey && function_exists( 'get_transient' ) ) ? (int) get_transient( $rlKey ) : 0;
		if ( $fails >= self::AUTH_FAIL_LIMIT ) {
			return new \WP_Error(
				'ec_rate_limited',
				'Too many invalid X-EvolutionCache-Key attempts. Please retry later.',
				array( 'status' => 429 )
			);
		}

		$stored = (string) ( $s['api_key'] ?? '' );
		if ( '' !== $stored && hash_equals( $stored, $provided ) ) {
			if ( $fails > 0 && '' !== $rlKey && function_exists( 'delete_transient' ) ) {
				delete_transient( $rlKey );
			}
			return true;
		}

		if ( '' !== $rlKey && function_exists( 'set_transient' ) ) {
			set_transient( $rlKey, $fails + 1, self::AUTH_FAIL_WINDOW );
		}
		return false;
	}

	/**
	 * Compute an anonymized per-IP transient key for API-key brute-force throttling.
	 */
	private static function authRateLimitKey(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? trim( (string) $_SERVER['REMOTE_ADDR'] ) : '';
		if ( '' === $ip ) {
			$ip = 'unknown';
		}
		return 'fc_auth_fail_' . substr( hash( 'sha256', $ip ), 0, 16 );
	}

	/**
	 * Authorize /warmer/tick via manage_options / X-EvolutionCache-Key OR a valid
	 * HMAC-SHA256 signed loopback header pair within a 30s replay window.
	 *
	 * @param \WP_REST_Request|null $request
	 */
	public static function canManageOrSignedTick( $request = null ): bool {
		if ( true === self::canManage( $request ) ) {
			return true;
		}
		$ts  = '';
		$sig = '';
		if ( is_object( $request ) && method_exists( $request, 'get_header' ) ) {
			$ts  = (string) $request->get_header( 'x-evolutioncache-warm-ts' );
			if ( '' === $ts ) {
				$ts = (string) $request->get_header( 'x-evolutioncache-warm-timestamp' );
			}
			$sig = (string) $request->get_header( 'x-evolutioncache-warm-sig' );
		}
		if ( '' === $ts && isset( $_SERVER['HTTP_X_EVOLUTIONCACHE_WARM_TS'] ) ) {
			$ts = (string) $_SERVER['HTTP_X_EVOLUTIONCACHE_WARM_TS'];
		} elseif ( '' === $ts && isset( $_SERVER['HTTP_X_EVOLUTIONCACHE_WARM_TIMESTAMP'] ) ) {
			$ts = (string) $_SERVER['HTTP_X_EVOLUTIONCACHE_WARM_TIMESTAMP'];
		}
		if ( '' === $sig && isset( $_SERVER['HTTP_X_EVOLUTIONCACHE_WARM_SIG'] ) ) {
			$sig = (string) $_SERVER['HTTP_X_EVOLUTIONCACHE_WARM_SIG'];
		}
		return Warmer::verifyTickHeaders( $ts, $sig );
	}

	/**
	 * Authorize /images/tick via manage_options / X-EvolutionCache-Key OR a valid
	 * HMAC-SHA256 signed loopback header pair within a 30s replay window.
	 *
	 * @param \WP_REST_Request|null $request
	 */
	public static function checkImagesTickPermission( $request = null ): bool {
		if ( true === self::canManage( $request ) ) {
			return true;
		}
		$ts  = '';
		$sig = '';
		if ( is_object( $request ) && method_exists( $request, 'get_header' ) ) {
			$ts  = (string) $request->get_header( 'x-ec-loopback-ts' );
			$sig = (string) $request->get_header( 'x-ec-loopback-sig' );
		}
		if ( '' === $ts && isset( $_SERVER['HTTP_X_EC_LOOPBACK_TS'] ) ) {
			$ts = (string) $_SERVER['HTTP_X_EC_LOOPBACK_TS'];
		}
		if ( '' === $sig && isset( $_SERVER['HTTP_X_EC_LOOPBACK_SIG'] ) ) {
			$sig = (string) $_SERVER['HTTP_X_EC_LOOPBACK_SIG'];
		}
		return class_exists( '\\FeatherCache\\Opt\\ImageQueue' )
			&& method_exists( Opt\ImageQueue::class, 'verifySignedLoopback' )
			&& Opt\ImageQueue::verifySignedLoopback( $ts, $sig );
	}

	/**
	 * Enrich warmer telemetry with live cache storage breakdown and image queue state
	 * while keeping 100% of existing top-level warmer keys intact.
	 *
	 * @param array<string,mixed> $warmerStatus
	 * @return array<string,mixed>
	 */
	private static function attachLiveTelemetry( array $warmerStatus ): array {
		$warmerStatus['stats']  = CacheStore::stats();
		$warmerStatus['images'] = ( class_exists( '\\FeatherCache\\Opt\\ImageQueue' ) && method_exists( Opt\ImageQueue::class, 'status' ) )
			? Opt\ImageQueue::status()
			: array();
		return $warmerStatus;
	}

	/**
	 * GET /evolutioncache/v1/status
	 */
	public static function status() {
		$sett   = Options::all();
		$stats  = CacheStore::stats();
		$warmer = Warmer::status();
		$dropin = 'missing';
		if ( Dropin::foreignDropinExists() ) {
			$dropin = 'conflict';
		} elseif ( Dropin::isOurs() ) {
			$dropin = ( defined( 'WP_CACHE' ) && constant( 'WP_CACHE' ) ) ? 'active' : 'no-wp-cache';
		}

		$snap = Options::getSnapshot();

		return rest_ensure_response(
			array(
				'plugin'             => 'EvolutionCache',
				'version'            => FEATHERCACHE_VERSION,
				'update'             => class_exists( __NAMESPACE__ . '\\Updater' ) ? Updater::status() : array(),
				'preset'             => Options::detectPreset( $sett ),
				'safe_mode'          => Options::isSafeMode(),
				'has_snapshot'       => null !== $snap,
				'snapshot_saved_at'  => null !== $snap ? (int) $snap['saved_at'] : 0,
				'api_key_enabled'    => ! empty( $sett['api_key_enabled'] ),
				'noec_public'        => ! empty( $sett['noec_public'] ),
				'noec_param'         => ! empty( $sett['noec_public'] ) ? 'noec=1' : ( 'noec=' . Options::noecToken() ),
				'page_cache'         => empty( $sett['page_cache'] ) ? 'off' : 'on',
				'dropin'             => $dropin,
				'js_mode'            => $sett['js_mode'],
				'mobile_cache'       => empty( $sett['mobile_cache'] ) ? 'off' : 'on',
				'purge_mode'         => $sett['purge_mode'],
				'cache_ttl'          => (int) $sett['cache_ttl'],
				'cache_swr'          => (int) $sett['cache_swr'],
				'brotli_available'   => function_exists( 'brotli_compress' ),
				'litespeed_detected' => ServerBridge::isLiteSpeed(),
				'files'              => $stats['files'],
				'bytes'              => $stats['bytes'],
				'pages'              => $stats['pages'],
				'page_bytes'         => $stats['page_bytes'],
				'assets'             => $stats['assets'],
				'asset_bytes'        => $stats['asset_bytes'],
				'critical'           => $stats['critical'],
				'images'             => ( class_exists( '\\FeatherCache\\Opt\\ImageQueue' ) && method_exists( Opt\ImageQueue::class, 'status' ) ) ? Opt\ImageQueue::status() : array(),
				'last_flush'         => (int) get_option( 'feathercache_last_flush' ),
				'last_warm'          => (int) get_option( 'feathercache_last_warm' ),
				'pending'            => ! empty( $warmer['pending'] ),
				'loopback_blocked'   => ! empty( $warmer['loopback_blocked'] ),
				'cron_health'        => $warmer['cron_health'] ?? Warmer::cronHealth(),
				'warmer'             => $warmer,
				'endpoints'          => array(
					'status'          => rest_url( 'evolutioncache/v1/status' ),
					'flush'           => rest_url( 'evolutioncache/v1/flush' ),
					'purge'           => rest_url( 'evolutioncache/v1/purge' ),
					'warm'            => rest_url( 'evolutioncache/v1/warm' ),
					'warmer'          => rest_url( 'evolutioncache/v1/warmer' ),
					'warmer_tick'     => rest_url( 'evolutioncache/v1/warmer/tick' ),
					'images_tick'     => rest_url( 'evolutioncache/v1/images/tick' ),
					'critical_css'    => rest_url( 'evolutioncache/v1/critical-css' ),
					'settings'        => rest_url( 'evolutioncache/v1/settings' ),
					'settings_update' => 'POST ' . rest_url( 'evolutioncache/v1/settings' ),
				),
			)
		);
	}

	/**
	 * POST /evolutioncache/v1/flush — hard purge all cached pages (optional {"assets":true}).
	 *
	 * @param \WP_REST_Request $request
	 */
	public static function flush( $request ) {
		$includeAssets = is_object( $request ) && method_exists( $request, 'get_param' )
			? (bool) $request->get_param( 'assets' )
			: false;

		CacheStore::flush( $includeAssets );
		Dropin::writeConfig();

		return rest_ensure_response(
			array(
				'ok'      => true,
				'action'  => 'flush',
				'assets'  => $includeAssets,
				'time'    => time(),
				'message' => $includeAssets ? 'Cache and generated assets flushed.' : 'Cache flushed.',
			)
		);
	}

	/**
	 * POST /evolutioncache/v1/purge — targeted URL purge {"urls":["/path/"],"soft":false}.
	 *
	 * @param \WP_REST_Request $request
	 */
	public static function purge( $request ) {
		$rawUrls = $request->get_param( 'urls' );
		if ( is_string( $rawUrls ) ) {
			$rawUrls = array( $rawUrls );
		}
		if ( ! is_array( $rawUrls ) || empty( $rawUrls ) ) {
			return new \WP_Error( 'ec_invalid_urls', 'Provide a non-empty "urls" array.', array( 'status' => 400 ) );
		}

		$soft  = (bool) $request->get_param( 'soft' );
		$clean = array();
		foreach ( array_slice( $rawUrls, 0, 100 ) as $u ) {
			if ( ! is_string( $u ) ) {
				continue;
			}
			$u = trim( $u );
			if ( '' === $u ) {
				continue;
			}
			if ( '/' === $u[0] && 0 !== strpos( $u, '//' ) ) {
				$clean[] = $u;
			} elseif ( Warmer::isOwnUrl( $u ) ) {
				$clean[] = $u;
			}
		}

		if ( empty( $clean ) ) {
			return new \WP_Error( 'ec_no_valid_urls', 'No valid same-site URLs or paths provided.', array( 'status' => 400 ) );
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

		return rest_ensure_response(
			array(
				'ok'           => true,
				'action'       => 'purge',
				'soft'         => $soft,
				'purged_urls'  => $res['urls'],
				'purged_files' => $res['files'],
				'time'         => time(),
			)
		);
	}

	/**
	 * POST /evolutioncache/v1/warm — queue a warm-up crawl via single cron event args
	 * (does NOT mutate saved warmer_limit in DB).
	 *
	 * @param \WP_REST_Request $request
	 */
	public static function warm( $request ) {
		$limit = absint( $request->get_param( 'limit' ) );
		if ( $limit > 500 ) {
			$limit = 500;
		}
		$reset = $request->get_param( 'reset' );
		$reset = ( null === $reset ) ? true : (bool) $reset;

		// Persist pending/reset state BEFORE scheduling WP-Cron / spawn_cron so the spawned worker never races stale state.
		Warmer::requestWarm( $limit, $reset, array(), true, false );

		// Schedule at time() (<= microtime(true)) so WP-Cron / system cron immediately picks up the ready event!
		wp_schedule_single_event( time(), Warmer::CRON_NOW, array( $limit, $reset ) );
		if ( ! ( defined( 'DISABLE_WP_CRON' ) && constant( 'DISABLE_WP_CRON' ) )
			&& 'cli-server' !== PHP_SAPI
			&& 'cli' !== PHP_SAPI
			&& function_exists( 'spawn_cron' ) ) {
			@spawn_cron();
		}
		$wStatus        = Warmer::status();
		$effectiveLimit = $limit > 0 ? $limit : ( (int) Options::all()['warmer_limit'] ?: 100 );

		return rest_ensure_response(
			array(
				'ok'               => true,
				'action'           => 'warm',
				'limit'            => $effectiveLimit,
				'reset'            => $reset,
				'pending'          => ! empty( $wStatus['pending'] ),
				'loopback_blocked' => ! empty( $wStatus['loopback_blocked'] ),
				'cron_health'      => $wStatus['cron_health'] ?? Warmer::cronHealth(),
				'warmer'           => $wStatus,
				'message'          => 'Warm-up scheduled (spawned asynchronously via WP-Cron / autonomous background queue).',
			)
		);
	}

	/**
	 * GET /evolutioncache/v1/warmer — live cursor progress + storage & image telemetry.
	 */
	public static function warmer() {
		return rest_ensure_response( self::attachLiveTelemetry( Warmer::status() ) );
	}

	/**
	 * POST /evolutioncache/v1/warmer/tick — execute one bounded warmer slice
	 * or verify client-warmed URLs and emit the next client batch when loopback is blocked.
	 *
	 * @param \WP_REST_Request|null $request
	 */
	public static function warmerTick( $request = null ) {
		$budget       = Warmer::TICK_BUDGET;
		$clientWarmed = array();
		$async        = false;

		if ( is_object( $request ) && method_exists( $request, 'get_param' ) ) {
			$rawBudget = $request->get_param( 'budget' );
			if ( null !== $rawBudget && '' !== $rawBudget ) {
				$budget = min( 15, max( 1, absint( $rawBudget ) ) );
			}
			$rawCw = $request->get_param( 'clientWarmed' );
			if ( null === $rawCw ) {
				$rawCw = $request->get_param( 'client_warmed' );
			}
			if ( is_array( $rawCw ) ) {
				foreach ( array_slice( $rawCw, 0, 20 ) as $cw ) {
					if ( is_string( $cw ) && '' !== trim( $cw ) ) {
						$clientWarmed[] = trim( $cw );
					}
				}
			}
			$async = (bool) $request->get_param( 'async' );
		}

		if ( $async && 'cli-server' !== PHP_SAPI && 'cli' !== PHP_SAPI ) {
			if ( function_exists( 'ignore_user_abort' ) ) {
				@ignore_user_abort( true );
			}
			$payload = (string) wp_json_encode( array( 'ok' => true, 'accepted' => true ) );
			if ( ! headers_sent() ) {
				if ( function_exists( 'status_header' ) ) {
					status_header( 200 );
				}
				header( 'Content-Type: application/json; charset=utf-8' );
				header( 'Content-Length: ' . strlen( $payload ) );
				header( 'Connection: close' );
				header( 'X-Accel-Buffering: no' );
			}
			echo $payload;
			if ( function_exists( 'ob_get_level' ) ) {
				while ( ob_get_level() > 0 ) {
					@ob_end_flush();
				}
			}
			@flush();
			if ( function_exists( 'litespeed_finish_request' ) ) {
				@litespeed_finish_request();
			} elseif ( function_exists( 'fastcgi_finish_request' ) ) {
				@fastcgi_finish_request();
			}
			$st = Warmer::tick( $budget, $clientWarmed );
			if ( Warmer::shouldChainLoopback( $st ) ) {
				Warmer::dispatchSignedLoopbackTick();
			}
			exit;
		}

		$st = Warmer::tick( $budget, $clientWarmed );
		unset( $st['lock_busy'] );

		if ( is_object( $request )
			&& empty( $st['has_remaining'] )
			&& empty( $st['pending'] )
			&& empty( $st['running'] )
			&& class_exists( '\\FeatherCache\\Opt\\ImageQueue' )
			&& method_exists( Opt\ImageQueue::class, 'hasPendingWork' )
			&& Opt\ImageQueue::hasPendingWork()
			&& method_exists( Opt\ImageQueue::class, 'tick' ) ) {
			Opt\ImageQueue::tick( 3, 3.0, true );
			return rest_ensure_response( self::attachLiveTelemetry( Warmer::status() ) );
		}

		return rest_ensure_response( self::attachLiveTelemetry( $st ) );
	}

	/**
	 * POST /evolutioncache/v1/images/tick — execute one bounded proactive uploads
	 * discovery + multi-breakpoint AVIF/WebP transcoding slice.
	 *
	 * @param \WP_REST_Request|null $request
	 */
	public static function imagesTick( $request = null ) {
		$budget = 12;
		$async  = false;

		if ( is_object( $request ) && method_exists( $request, 'get_param' ) ) {
			$rawBudget = $request->get_param( 'budget' );
			if ( null !== $rawBudget && '' !== $rawBudget ) {
				$budget = min( 20, max( 1, absint( $rawBudget ) ) );
			}
			$async = (bool) $request->get_param( 'async' );
		}

		if ( $async && 'cli-server' !== PHP_SAPI && 'cli' !== PHP_SAPI ) {
			if ( function_exists( 'ignore_user_abort' ) ) {
				@ignore_user_abort( true );
			}
			$payload = (string) wp_json_encode( array( 'accepted' => true ) );
			if ( ! headers_sent() ) {
				if ( function_exists( 'status_header' ) ) {
					status_header( 200 );
				}
				header( 'Content-Type: application/json; charset=utf-8' );
				header( 'Content-Length: ' . strlen( $payload ) );
				header( 'Connection: close' );
				header( 'X-Accel-Buffering: no' );
			}
			echo $payload;
			if ( function_exists( 'ob_get_level' ) ) {
				while ( ob_get_level() > 0 ) {
					@ob_end_flush();
				}
			}
			@flush();
			if ( function_exists( 'litespeed_finish_request' ) ) {
				@litespeed_finish_request();
			} elseif ( function_exists( 'fastcgi_finish_request' ) ) {
				@fastcgi_finish_request();
			}
			if ( class_exists( '\\FeatherCache\\Opt\\ImageQueue' ) && method_exists( Opt\ImageQueue::class, 'tick' ) ) {
				Opt\ImageQueue::tick( $budget, 12.0, true );
			}
			exit;
		}

		if ( class_exists( '\\FeatherCache\\Opt\\ImageQueue' ) && method_exists( Opt\ImageQueue::class, 'tick' ) ) {
			Opt\ImageQueue::tick( $budget, 8.0, true );
		} elseif ( class_exists( '\\FeatherCache\\Opt\\ImageQueue' ) && method_exists( Opt\ImageQueue::class, 'processBatch' ) ) {
			Opt\ImageQueue::processBatch( $budget, 8.0 );
		}

		return rest_ensure_response(
			array(
				'images' => ( class_exists( '\\FeatherCache\\Opt\\ImageQueue' ) && method_exists( Opt\ImageQueue::class, 'status' ) ) ? Opt\ImageQueue::status() : array(),
				'stats'  => CacheStore::stats(),
			)
		);
	}

	/**
	 * POST /evolutioncache/v1/critical-css — push precomputed Mode B Critical CSS
	 * for a specific URL path: {"path":"/","css":"...","mobile":false}.
	 *
	 * @param \WP_REST_Request $request
	 */
	public static function criticalCss( $request ) {
		$path = trim( (string) $request->get_param( 'path' ) );
		$css  = (string) $request->get_param( 'css' );
		$mob  = (bool) $request->get_param( 'mobile' );

		if ( '' === $path || '/' !== $path[0] || 0 === strpos( $path, '//' ) || strlen( $path ) > 1024 ) {
			return new \WP_Error( 'ec_invalid_path', 'Provide a valid root-relative "path" starting with "/".', array( 'status' => 400 ) );
		}

		$ok = CacheStore::putCriticalCss( $path, $css, $mob );
		if ( ! $ok ) {
			return new \WP_Error( 'ec_write_failed', 'Failed to store Critical CSS.', array( 'status' => 500 ) );
		}

		// Soft-invalidate the path so the next visit picks up the updated Critical CSS seamlessly.
		PurgeIndex::purgeUrls( array( $path ), true );

		return rest_ensure_response(
			array(
				'ok'     => true,
				'action' => 'critical-css',
				'path'   => KeyNormalizer::normalizePathForIndex( $path ),
				'mobile' => $mob,
				'bytes'  => strlen( Options::sanitizeCss( $css ) ),
			)
		);
	}

	/**
	 * GET /evolutioncache/v1/settings — current settings (API key masked) + preset/safe-mode/snapshot state.
	 */
	public static function settings() {
		$s    = Options::all();
		$snap = Options::getSnapshot();
		unset( $s['api_key'] );
		$s['api_key_configured'] = '' !== Options::maskedApiKey();
		$s['api_key_masked']     = Options::maskedApiKey();

		return rest_ensure_response(
			array(
				'preset'            => Options::detectPreset(),
				'safe_mode'         => Options::isSafeMode(),
				'has_snapshot'      => null !== $snap,
				'snapshot_saved_at' => null !== $snap ? (int) $snap['saved_at'] : 0,
				'snapshot_reason'   => null !== $snap ? (string) $snap['reason'] : '',
				'settings'          => $s,
			)
		);
	}

	/**
	 * Strict boolean parser for REST JSON/form inputs (rejects arrays/objects/garbage;
	 * properly maps "false"/"0"/"off"/"no" to false rather than PHP truthy string).
	 *
	 * @param mixed $val
	 */
	private static function parseStrictBool( $val ): ?bool {
		if ( is_bool( $val ) ) {
			return $val;
		}
		if ( is_int( $val ) ) {
			if ( 0 === $val ) {
				return false;
			}
			if ( 1 === $val ) {
				return true;
			}
			return null;
		}
		if ( is_string( $val ) ) {
			$low = strtolower( trim( $val ) );
			if ( in_array( $low, array( '1', 'true', 'yes', 'on' ), true ) ) {
				return true;
			}
			if ( in_array( $low, array( '0', 'false', 'no', 'off' ), true ) ) {
				return false;
			}
		}
		return null;
	}

	/**
	 * Validate a rule-map payload for `append` / `remove` before mutating options.
	 * Rejects unknown keys and nested non-scalar values (zero PHP warnings).
	 *
	 * @param mixed $map
	 * @return array<string,string[]>|\WP_Error
	 */
	private static function validateRuleMap( $map, string $fieldName ) {
		if ( ! is_array( $map ) ) {
			return new \WP_Error( 'ec_invalid_rule_map', '"' . $fieldName . '" must be a JSON object mapping rule keys to string or string[].', array( 'status' => 400 ) );
		}
		$clean = array();
		foreach ( $map as $k => $v ) {
			$ks = (string) $k;
			if ( ! in_array( $ks, Options::APPENDABLE_RULE_KEYS, true ) ) {
				return new \WP_Error(
					'ec_invalid_rule_key',
					'Invalid rule key "' . $ks . '" in "' . $fieldName . '". Allowed: ' . implode( ', ', Options::APPENDABLE_RULE_KEYS ) . '.',
					array( 'status' => 400 )
				);
			}
			if ( is_string( $v ) ) {
				$clean[ $ks ] = array( $v );
			} elseif ( is_array( $v ) ) {
				$items = array();
				foreach ( $v as $item ) {
					if ( ! is_scalar( $item ) || is_bool( $item ) ) {
						return new \WP_Error( 'ec_invalid_rule_value', 'Every item in "' . $fieldName . '.' . $ks . '" must be a string.', array( 'status' => 400 ) );
					}
					$items[] = (string) $item;
				}
				$clean[ $ks ] = $items;
			} else {
				return new \WP_Error( 'ec_invalid_rule_value', 'Value for "' . $fieldName . '.' . $ks . '" must be a string or string[].', array( 'status' => 400 ) );
			}
		}
		return $clean;
	}

	/**
	 * POST /evolutioncache/v1/settings — AI-safe whitelist settings patch, preset switcher,
	 * emergency safe-mode toggle, rule-line append/remove, and snapshot rollback.
	 *
	 * Never allows mutating `api_key`. Strictly validates types, booleans, integers, and enums
	 * before applying changes. Automatically snapshots pre-change settings ONLY when a real
	 * change occurs (no-op requests never overwrite valid rollback snapshots).
	 *
	 * Supported JSON body fields:
	 *  - safe_mode  (bool)   : true -> isolated emergency snapshot + zero-rewrite safe mode; false -> restore (idempotent)
	 *  - rollback   (bool)   : true -> restore latest snapshot
	 *  - preset     (string) : "turbo" | "balanced" | "cache_only"
	 *  - settings   (object) : partial whitelist of Options::defaults() keys (never api_key)
	 *  - append     (object) : deduplicated line append for rule keys (js_delay_exclude, css_exclude, exclude_urls, ...)
	 *  - remove     (object) : line removal for rule keys
	 *  - flush      (bool)   : auto-flush page cache when rendering settings change (default true)
	 *  - purge_urls (array)  : optional precision URL purge when flush is explicitly false
	 *
	 * @param \WP_REST_Request $request
	 */
	public static function updateSettings( $request ) {
		if ( ! is_object( $request ) || ! method_exists( $request, 'get_param' ) ) {
			return new \WP_Error( 'ec_invalid_request', 'Invalid REST request.', array( 'status' => 400 ) );
		}

		$before        = Options::all();
		$beforeSafe    = Options::isSafeMode();
		$validDefaults = Options::defaults();
		unset( $validDefaults['api_key'] );

		$rawRollback = $request->get_param( 'rollback' );
		$rawSafeMode = $request->get_param( 'safe_mode' );
		$rawPreset   = $request->get_param( 'preset' );
		$rawSettings = $request->get_param( 'settings' );
		$rawAppend   = $request->get_param( 'append' );
		$rawRemove   = $request->get_param( 'remove' );
		$rawFlush    = $request->get_param( 'flush' );
		$rawPurge    = $request->get_param( 'purge_urls' );

		// Parse strict boolean controls first so "false" strings are NEVER treated as true.
		$hasRollback = false;
		if ( null !== $rawRollback && '' !== $rawRollback ) {
			$parsedRollback = self::parseStrictBool( $rawRollback );
			if ( null === $parsedRollback ) {
				return new \WP_Error( 'ec_invalid_rollback', '"rollback" must be a boolean.', array( 'status' => 400 ) );
			}
			$hasRollback = $parsedRollback;
		}

		$hasSafeMode = false;
		$wantSafe    = false;
		if ( null !== $rawSafeMode && '' !== $rawSafeMode ) {
			$parsedSafe = self::parseStrictBool( $rawSafeMode );
			if ( null === $parsedSafe ) {
				return new \WP_Error( 'ec_invalid_safe_mode', '"safe_mode" must be a boolean.', array( 'status' => 400 ) );
			}
			$hasSafeMode = true;
			$wantSafe    = $parsedSafe;
		}

		$explicitFlush = null;
		if ( null !== $rawFlush && '' !== $rawFlush ) {
			$parsedFlush = self::parseStrictBool( $rawFlush );
			if ( null === $parsedFlush ) {
				return new \WP_Error( 'ec_invalid_flush', '"flush" must be a boolean.', array( 'status' => 400 ) );
			}
			$explicitFlush = $parsedFlush;
		}

		$hasPreset  = false;
		$presetSlug = '';
		if ( null !== $rawPreset && '' !== $rawPreset ) {
			if ( ! is_string( $rawPreset ) ) {
				return new \WP_Error( 'ec_invalid_preset', '"preset" must be a string (turbo, balanced, cache_only).', array( 'status' => 400 ) );
			}
			$presetSlug = sanitize_key( $rawPreset );
			$allPresets = Options::presets();
			if ( ! isset( $allPresets[ $presetSlug ] ) ) {
				return new \WP_Error(
					'ec_invalid_preset',
					'Invalid preset. Allowed: turbo, balanced, cache_only.',
					array( 'status' => 400 )
				);
			}
			$hasPreset = true;
		}

		// Reject contradictory action combinations instead of silently dropping fields.
		if ( $hasRollback && ( $hasSafeMode || $hasPreset ) ) {
			return new \WP_Error( 'ec_conflicting_actions', '"rollback" cannot be combined with "safe_mode" or "preset".', array( 'status' => 400 ) );
		}
		if ( $hasSafeMode && $wantSafe && $hasPreset && 'cache_only' !== $presetSlug ) {
			return new \WP_Error( 'ec_conflicting_actions', '"safe_mode": true cannot be combined with preset "' . $presetSlug . '".', array( 'status' => 400 ) );
		}

		// Validate `append` and `remove` maps upfront.
		$cleanAppend = array();
		if ( null !== $rawAppend ) {
			$vApp = self::validateRuleMap( $rawAppend, 'append' );
			if ( is_wp_error( $vApp ) ) {
				return $vApp;
			}
			$cleanAppend = $vApp;
		}
		$cleanRemove = array();
		if ( null !== $rawRemove ) {
			$vRem = self::validateRuleMap( $rawRemove, 'remove' );
			if ( is_wp_error( $vRem ) ) {
				return $vRem;
			}
			$cleanRemove = $vRem;
		}

		// Collect & strictly validate raw settings fields (from `settings` object and top-level whitelist keys).
		$rawPatchMap    = array();
		$hasUnknownOnly = false;
		if ( method_exists( $request, 'get_json_params' ) ) {
			$jsonBody = $request->get_json_params();
			if ( is_array( $jsonBody ) ) {
				$controlKeys = array( 'rollback', 'safe_mode', 'preset', 'settings', 'append', 'remove', 'flush', 'purge_urls' );
				foreach ( $jsonBody as $k => $v ) {
					$ks = (string) $k;
					if ( in_array( $ks, $controlKeys, true ) ) {
						continue;
					}
					if ( 'api_key' === $ks ) {
						$hasUnknownOnly = true;
						continue;
					}
					if ( array_key_exists( $ks, $validDefaults ) ) {
						$rawPatchMap[ $ks ] = $v;
					} else {
						$hasUnknownOnly = true;
					}
				}
			}
		}

		if ( null !== $rawSettings ) {
			if ( ! is_array( $rawSettings ) ) {
				return new \WP_Error( 'ec_invalid_settings', '"settings" must be a JSON object.', array( 'status' => 400 ) );
			}
			foreach ( $rawSettings as $k => $v ) {
				$ks = (string) $k;
				if ( 'api_key' === $ks ) {
					$hasUnknownOnly = true;
					continue; // Never mutate api_key via REST settings.
				}
				if ( ! array_key_exists( $ks, $validDefaults ) ) {
					return new \WP_Error( 'ec_unknown_setting', 'Unknown setting key: "' . $ks . '".', array( 'status' => 400 ) );
				}
				$rawPatchMap[ $ks ] = $v;
			}
		}

		// Strictly validate every value in $rawPatchMap (no PHP Array-to-string warnings, no silent enum fallback).
		$validatedPatch = array();
		foreach ( $rawPatchMap as $k => $v ) {
			if ( in_array( $k, Options::BOOL_KEYS, true ) ) {
				$b = self::parseStrictBool( $v );
				if ( null === $b ) {
					return new \WP_Error( 'ec_invalid_bool', 'Setting "' . $k . '" must be a boolean (true/false/1/0).', array( 'status' => 400 ) );
				}
				$validatedPatch[ $k ] = $b ? 1 : 0;
			} elseif ( isset( Options::INT_RANGES[ $k ] ) ) {
				if ( is_bool( $v ) || ! is_scalar( $v ) || ! is_numeric( trim( (string) $v ) ) ) {
					return new \WP_Error( 'ec_invalid_int', 'Setting "' . $k . '" must be an integer.', array( 'status' => 400 ) );
				}
				$validatedPatch[ $k ] = (int) $v;
			} elseif ( isset( Options::ENUM_KEYS[ $k ] ) ) {
				if ( ! is_string( $v ) || ! in_array( $v, Options::ENUM_KEYS[ $k ], true ) ) {
					return new \WP_Error(
						'ec_invalid_enum',
						'Invalid value for "' . $k . '". Allowed: ' . implode( ', ', Options::ENUM_KEYS[ $k ] ) . '.',
						array( 'status' => 400 )
					);
				}
				$validatedPatch[ $k ] = $v;
			} else {
				if ( ! is_scalar( $v ) || is_bool( $v ) ) {
					return new \WP_Error( 'ec_invalid_string', 'Setting "' . $k . '" must be a string.', array( 'status' => 400 ) );
				}
				$validatedPatch[ $k ] = (string) $v;
			}
		}

		$hasSettings = ! empty( $validatedPatch );
		$hasAppend   = ! empty( $cleanAppend );
		$hasRemove   = ! empty( $cleanRemove );

		if ( ! $hasRollback && ! $hasSafeMode && ! $hasPreset && ! $hasSettings && ! $hasAppend && ! $hasRemove ) {
			return new \WP_Error(
				$hasUnknownOnly ? 'ec_no_valid_fields' : 'ec_empty_update',
				$hasUnknownOnly
					? 'No valid writable settings provided (api_key is immutable via /settings).'
					: 'Provide at least one of: safe_mode, rollback, preset, settings, append, or remove.',
				array( 'status' => 400 )
			);
		}

		$prevSuppress = class_exists( Admin::class ) ? Admin::$suppressAutoFlush : false;
		if ( class_exists( Admin::class ) ) {
			Admin::$suppressAutoFlush = true;
		}

		$snapSaved = false;
		try {
			if ( $hasRollback ) {
				$restored = Options::restoreSnapshot();
				if ( null === $restored ) {
					return new \WP_Error( 'ec_no_snapshot', 'No saved settings snapshot available to restore.', array( 'status' => 400 ) );
				}
				$snapSaved = true;
			} else {
				if ( $hasSafeMode ) {
					if ( $wantSafe ) {
						Options::enterSafeMode( 'rest_api' );
						$snapSaved = true;
					} elseif ( $beforeSafe ) {
						Options::exitSafeMode();
						$snapSaved = true;
					}
					// If wantSafe === false and site was NOT in safe mode, treat as clean idempotent no-op!
				}
				if ( $hasPreset && ! ( $hasSafeMode && $wantSafe ) ) {
					$presetTarget = Options::presets()[ $presetSlug ]['settings'];
					$curNow       = Options::all();
					$presetDiff   = false;
					foreach ( $presetTarget as $pk => $pv ) {
						if ( ( $curNow[ $pk ] ?? null ) !== $pv ) {
							$presetDiff = true;
							break;
						}
					}
					if ( $presetDiff || ( 'cache_only' !== $presetSlug && Options::isSafeMode() ) ) {
						Options::applyPreset( $presetSlug, ! $snapSaved, 'rest_preset_' . $presetSlug );
						$snapSaved = true;
					}
				}
			}

			if ( $hasSettings || $hasAppend || $hasRemove ) {
				$patch   = $validatedPatch;
				$working = array_merge( Options::all(), $patch );
				if ( $hasAppend ) {
					$appended = Options::buildAppendedRules( $cleanAppend, $working );
					$patch    = array_merge( $patch, $appended );
					$working  = array_merge( $working, $appended );
				}
				if ( $hasRemove ) {
					$removed = Options::buildRemovedRules( $cleanRemove, $working );
					$patch   = array_merge( $patch, $removed );
				}

				if ( ! empty( $patch ) ) {
					$curNow    = Options::all();
					$candidate = Options::sanitize( array_merge( $curNow, $patch ) );
					$hasDiff   = false;
					foreach ( array_keys( $validDefaults ) as $dk ) {
						if ( ( $curNow[ $dk ] ?? null ) !== ( $candidate[ $dk ] ?? null ) ) {
							$hasDiff = true;
							break;
						}
					}
					if ( $hasDiff ) {
						if ( ! $snapSaved && ! Options::isSafeMode() ) {
							Options::saveSnapshot( 'rest_patch', $before );
						}
						$updated = Options::patch( $patch );
						if ( Options::isSafeMode() && Options::hasFrontendOptimizationsEnabled( $updated ) ) {
							Options::clearSafeModeFlag();
						}
					}
				}
			}
		} finally {
			if ( class_exists( Admin::class ) ) {
				Admin::$suppressAutoFlush = $prevSuppress;
			}
		}

		$after       = Options::all();
		$afterSafe   = Options::isSafeMode();
		$changedKeys = array();
		$needsFlush  = ( $beforeSafe !== $afterSafe );
		$nonFlush    = class_exists( Admin::class ) ? Admin::NON_FLUSH_KEYS : array( 'api_key', 'warmer_enabled', 'warmer_limit', 'purge_mode', 'purge_on_save', 'github_updates' );
		foreach ( array_keys( $validDefaults ) as $k ) {
			if ( ( $before[ $k ] ?? null ) !== ( $after[ $k ] ?? null ) ) {
				$changedKeys[] = $k;
				if ( ! in_array( $k, $nonFlush, true ) ) {
					$needsFlush = true;
				}
			}
		}

		if ( ! empty( $changedKeys ) || $beforeSafe !== $afterSafe ) {
			Dropin::writeConfig();
			Dropin::ensureRuntime( true );
			Warmer::syncSchedule();
		}

		$didFlush   = false;
		$purgedUrls = array();

		if ( true === $explicitFlush || ( null === $explicitFlush && $needsFlush ) ) {
			CacheStore::flush( false );
			$didFlush = true;
		} elseif ( is_array( $rawPurge ) && ! empty( $rawPurge ) ) {
			$cleanUrls = array();
			foreach ( array_slice( $rawPurge, 0, 100 ) as $u ) {
				if ( is_string( $u ) ) {
					$u = trim( $u );
					if ( '' !== $u && ( ( '/' === $u[0] && 0 !== strpos( $u, '//' ) ) || Warmer::isOwnUrl( $u ) ) ) {
						$cleanUrls[] = $u;
					}
				}
			}
			if ( ! empty( $cleanUrls ) ) {
				$pRes       = PurgeIndex::purgeUrls( $cleanUrls, false );
				$purgedUrls = (array) ( $pRes['urls'] ?? array() );
			}
		}

		$snap = Options::getSnapshot();
		unset( $after['api_key'] );
		$after['api_key_configured'] = '' !== Options::maskedApiKey();
		$after['api_key_masked']     = Options::maskedApiKey();

		return rest_ensure_response(
			array(
				'ok'                => true,
				'action'            => 'settings_update',
				'preset'            => Options::detectPreset(),
				'safe_mode'         => $afterSafe,
				'has_snapshot'      => null !== $snap,
				'snapshot_saved_at' => null !== $snap ? (int) $snap['saved_at'] : 0,
				'changed_keys'      => $changedKeys,
				'flushed'           => $didFlush,
				'purged_urls'       => $purgedUrls,
				'settings'          => $after,
			)
		);
	}
}
