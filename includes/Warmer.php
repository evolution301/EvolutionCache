<?php
/**
 * Cursor-based, concurrency-controlled, multilingual async cache warmer (v2.0).
 *
 * Improvements over v1.x:
 *  - Mutex lock prevents overlapping cron / manual stampedes
 *  - Respects warmer_enabled on scheduled ticks
 *  - Discovers /sitemap_index.xml, /wp-sitemap.xml, /sitemap.xml (up to 100 child
 *    sitemaps), strips <![CDATA[...]]>, and parses <xhtml:link rel="alternate" hreflang>
 *    so TranslatePress SEO Pack multilingual URLs are 100% warmed
 *  - Supports prefix AND #regex# exclude_urls
 *  - Pre-checks .meta.json on disk and skips already-fresh pages with 0 HTTP calls
 *  - Persistent breakpoint cursor (warmer-queue.json) + automatic +15s continuation
 *    cron so 500-page sites finish completely instead of stalling at page 15
 *  - Controlled batch concurrency (3 -> degrades to 1 on 429/503/slow responses)
 *    using WP core Requests::request_multiple (zero external dependencies)
 *  - Dual-UA warming (Desktop + Mobile) automatically when mobile_cache=1
 *  - Strictly SSRF-hardened: own host, http/https, ports 80/443, no redirects,
 *    wp_safe_remote_get() DNS-level IP validation
 *
 * @package FeatherCache
 */

namespace FeatherCache;

defined( 'ABSPATH' ) || exit;

final class Warmer {

	const CRON_HOOK         = 'feathercache_warmer_tick';
	const CRON_NOW          = 'feathercache_warmer_now';
	const CRON_CONT         = 'feathercache_warmer_continue';
	const TIME_BUDGET       = 20; // seconds per web-cron slice.
	const TICK_BUDGET       = 6;  // seconds per autonomous tick slice.
	const CLIENT_BATCH_SIZE = 5;  // max desktop URLs emitted per client-assisted batch.
	const MAX_CHILD_MAPS    = 100;
	const MAX_RETRIES       = 2;
	const DEFAULT_BATCH     = 3;
	const QUEUE_FILE        = 'warmer-queue.json';
	const PRIORITY_FILE     = 'warmer-priority.json';
	const DESKTOP_UA        = 'EvolutionCache-Warmer/2.0 (Desktop)';
	const MOBILE_UA         = 'Mozilla/5.0 (Linux; Android 11; moto g power) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Mobile Safari/537.36 EvolutionCache-Warmer/2.0';

	/** @var bool Prevent re-entrant post-response ticks within the same PHP process. */
	private static $inTick = false;

	/** @var bool Request-lifetime guard so a request that already executed a slice never double-runs at shutdown. */
	private static $ranSliceInRequest = false;

	public static function boot(): void {
		add_action( self::CRON_HOOK, array( __CLASS__, 'runScheduled' ) );
		add_action( self::CRON_NOW, array( __CLASS__, 'runManual' ), 10, 2 );
		add_action( self::CRON_CONT, array( __CLASS__, 'runContinue' ) );
	}

	public static function schedule(): void {
		$sett = Options::all();
		if ( ! empty( $sett['warmer_enabled'] ) && function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 300, 'hourly', self::CRON_HOOK );
		}
	}

	public static function unschedule(): void {
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
			wp_clear_scheduled_hook( self::CRON_NOW );
			wp_clear_scheduled_hook( self::CRON_CONT );
		}
	}

	/**
	 * Sync cron registration whenever settings change.
	 */
	public static function syncSchedule(): void {
		$sett = Options::all();
		if ( ! empty( $sett['warmer_enabled'] ) ) {
			self::schedule();
		} else {
			self::unschedule();
		}
	}

	/**
	 * Default schema for unified persistent warmer queue & control state (warmer-queue.json).
	 *
	 * @return array<string,mixed>
	 */
	private static function defaultQueueData(): array {
		return array(
			'items'                => array(),
			'cursor'               => 0,
			'total'                => 0,
			'done'                 => 0,
			'skipped'              => 0,
			'failed'               => 0,
			'started_at'           => 0,
			'updated_at'           => 0,
			'running'              => false,
			'pending'              => false,
			'pending_limit'        => 0,
			'pending_reset'        => false,
			'pending_seq'          => 0,
			'last_cron_at'         => 0,
			'cron_heartbeat'       => 0,
			'backoff_until'           => 0,
			'consecutive_failures'    => 0,
			'loopback_blocked'        => false,
			'loopback_blocked_until'  => 0,
			'loopback_block_strikes'  => 0,
			'loopback_inflight_until' => 0,
		);
	}

	/**
	 * Determine whether server-side loopback is currently in cooldown.
	 * Supports timed cooldown (`loopback_blocked_until`) and legacy boolean latch.
	 *
	 * @param array<string,mixed> $q
	 */
	private static function isLoopbackBlocked( array $q, ?int $now = null ): bool {
		$now   = ( null === $now ) ? time() : $now;
		$until = (int) ( $q['loopback_blocked_until'] ?? 0 );
		if ( $until > 0 ) {
			return $until > $now;
		}
		return ! empty( $q['loopback_blocked'] );
	}

	/**
	 * Exponential loopback block cooldown: 15m -> 1h -> 6h cap.
	 */
	private static function nextLoopbackCooldown( int $strikes ): int {
		if ( $strikes <= 1 ) {
			return 900;
		}
		if ( 2 === $strikes ) {
			return 3600;
		}
		return 21600;
	}

	/**
	 * Read warmer-queue.json merged with default control keys.
	 *
	 * @return array<string,mixed>
	 */
	private static function readQueueRaw(): array {
		$file = CacheStore::root() . self::QUEUE_FILE;
		$base = self::defaultQueueData();
		if ( ! is_readable( $file ) ) {
			return $base;
		}
		$dec = json_decode( (string) @file_get_contents( $file ), true );
		if ( ! is_array( $dec ) ) {
			return $base;
		}
		$merged = array_merge( $base, $dec );
		if ( ! is_array( $merged['items'] ) ) {
			$merged['items'] = array();
		}
		return $merged;
	}

	/**
	 * Atomically read-modify-write warmer-queue.json under a microsecond flock(LOCK_EX)
	 * on locks/<sha256('warmer-queue')>.lock (never held across HTTP requests).
	 *
	 * @param callable $mutator Receives current queue array and returns updated array.
	 * @return array<string,mixed>
	 */
	private static function mutateQueue( callable $mutator ): array {
		CacheStore::initDirs();
		$lockFile = CacheStore::root() . 'locks/' . hash( 'sha256', 'warmer-queue' ) . '.lock';
		$fp       = @fopen( $lockFile, 'c+' );
		if ( is_resource( $fp ) ) {
			@flock( $fp, LOCK_EX );
		}
		try {
			$q   = self::readQueueRaw();
			$res = $mutator( $q );
			if ( is_array( $res ) ) {
				$q = array_merge( self::defaultQueueData(), $res );
				if ( ! is_array( $q['items'] ) ) {
					$q['items'] = array();
				}
				CacheStore::atomicWrite( CacheStore::root() . self::QUEUE_FILE, (string) wp_json_encode( $q ) );
			}
			return $q;
		} finally {
			if ( is_resource( $fp ) ) {
				@flock( $fp, LOCK_UN );
				@fclose( $fp );
			}
		}
	}

	/**
	 * Record a WP-Cron / config-guard execution heartbeat inside warmer-queue.json.
	 */
	public static function recordCronHeartbeat(): void {
		self::mutateQueue(
			function ( array $q ): array {
				$now                 = time();
				$q['last_cron_at']   = $now;
				$q['cron_heartbeat'] = $now;
				return $q;
			}
		);
	}

	/**
	 * Evaluate WP-Cron health and whether Admin UI should render a non-intrusive notice.
	 *
	 * @return array{disabled:bool,last_cron_at:int,overdue:bool,loopback_blocked:bool,needs_notice:bool}
	 */
	public static function cronHealth(): array {
		$q               = self::readQueueRaw();
		$sett            = Options::all();
		$disabled        = defined( 'DISABLE_WP_CRON' ) && (bool) constant( 'DISABLE_WP_CRON' );
		$lastCronAt      = max( (int) ( $q['last_cron_at'] ?? 0 ), (int) ( $q['cron_heartbeat'] ?? 0 ) );
		$loopbackBlocked = self::isLoopbackBlocked( $q );
		$warmerActive    = ! empty( $sett['warmer_enabled'] ) && ! empty( $sett['page_cache'] );
		$now             = time();
		$next            = function_exists( 'wp_next_scheduled' ) ? wp_next_scheduled( self::CRON_HOOK ) : false;

		$activatedAt     = (int) get_option( 'feathercache_activated_at', 0 );

		$staleOrMissing = ( 0 === $lastCronAt ) || ( ( $now - $lastCronAt ) > 4500 );
		$inGrace        = ( ! $disabled && ! $loopbackBlocked && 0 === $lastCronAt && $activatedAt > 0 && ( $now - $activatedAt ) < 4500 );
		$hookOverdue    = is_int( $next ) && $next > 0 && ( $now - $next ) > 900;
		$overdue        = $hookOverdue || ( $warmerActive && $staleOrMissing && ! $inGrace );
		$needsNotice    = $warmerActive && ( ( $disabled && $staleOrMissing ) || $overdue || $loopbackBlocked );

		return array(
			'disabled'         => $disabled,
			'last_cron_at'     => $lastCronAt,
			'overdue'          => $overdue,
			'loopback_blocked' => $loopbackBlocked,
			'needs_notice'     => $needsNotice,
		);
	}

	/**
	 * Persist a background warm-up intent (non-blocking, race-safe via pending_seq).
	 *
	 * @param int      $limit Optional URL cap (0 = use saved warmer_limit / default).
	 * @param bool     $reset True = reset queue & crawl from scratch; false = resume/splice.
	 * @param string[] $urls  Optional priority URLs to warm first.
	 * @param bool     $force        True = queue even when warmer_enabled=0 (manual/REST warm).
	 * @param bool     $scheduleTick True = schedule a CRON_NOW background tick when WP-Cron is active.
	 */
	public static function requestWarm( int $limit = 0, bool $reset = true, array $urls = array(), bool $force = false, bool $scheduleTick = true ): void {
		if ( ! $force ) {
			$sett = Options::all();
			if ( empty( $sett['warmer_enabled'] ) || empty( $sett['page_cache'] ) ) {
				return;
			}
		}

		if ( ! empty( $urls ) ) {
			self::enqueuePriority( $urls );
		}

		$limit = max( 0, $limit );
		self::mutateQueue(
			function ( array $q ) use ( $limit, $reset, $force ): array {
				$q['pending']       = true;
				$q['pending_seq']   = (int) ( $q['pending_seq'] ?? 0 ) + 1;
				$q['pending_reset'] = $reset ? true : ! empty( $q['pending_reset'] );
				if ( $limit > 0 ) {
					$q['pending_limit'] = $reset ? $limit : max( $limit, (int) ( $q['pending_limit'] ?? 0 ) );
				} elseif ( $reset ) {
					$q['pending_limit'] = 0;
				}
				if ( $reset ) {
					$q['items']      = array();
					$q['cursor']     = 0;
					$q['total']      = 0;
					$q['done']       = 0;
					$q['skipped']    = 0;
					$q['failed']     = 0;
					$q['running']    = false;
					$q['updated_at'] = time();
					if ( $force ) {
						// Explicit manual warm with reset=true allows a single fresh loopback probe.
						$q['loopback_verified']      = false;
						$q['loopback_blocked']       = false;
						$q['loopback_blocked_until'] = 0;
						$q['backoff_until']          = 0;
						$q['consecutive_failures']   = 0;
					}
				}
				return $q;
			}
		);

		if ( $scheduleTick ) {
			self::maybeScheduleBackgroundTick();
		}
	}

	/**
	 * Fast check whether any pending warm intent, unfinished cursor, or priority URLs exist.
	 */
	public static function hasPendingWork(): bool {
		$q            = self::readQueueRaw();
		$itemsCount   = is_array( $q['items'] ) ? count( $q['items'] ) : 0;
		$rawCursor    = (int) ( $q['cursor'] ?? 0 );
		$hasRemaining = $itemsCount > 0 && $rawCursor < $itemsCount;
		$hasPriority  = is_readable( CacheStore::root() . self::PRIORITY_FILE );
		$hasPending   = ! empty( $q['pending'] );

		if ( ! $hasPending && ! $hasRemaining && ! $hasPriority ) {
			return false;
		}
		if ( $hasPending ) {
			return true;
		}
		$sett = Options::all();
		return ! empty( $sett['warmer_enabled'] ) && ! empty( $sett['page_cache'] );
	}

	/**
	 * Schedule a ready WP-Cron single event when WP-Cron is active & not on cli-server.
	 */
	public static function maybeScheduleBackgroundTick(): void {
		if ( defined( 'DISABLE_WP_CRON' ) && constant( 'DISABLE_WP_CRON' ) ) {
			return;
		}
		if ( 'cli-server' === PHP_SAPI ) {
			return;
		}
		if ( function_exists( 'wp_schedule_single_event' ) ) {
			$alreadyScheduled = function_exists( 'wp_next_scheduled' )
				&& ( wp_next_scheduled( self::CRON_NOW, array( 0, false ) )
					|| wp_next_scheduled( self::CRON_NOW, array( 0, true ) )
					|| wp_next_scheduled( self::CRON_NOW ) );
			if ( ! $alreadyScheduled ) {
				wp_schedule_single_event( time(), self::CRON_NOW, array( 0, false ) );
			}
			if ( function_exists( 'spawn_cron' ) && 'cli' !== PHP_SAPI ) {
				@spawn_cron();
			}
		}
	}

	/**
	 * Build HMAC-SHA256 headers for signed internal loopback /warmer/tick calls.
	 *
	 * @return array<string,string>
	 */
	public static function signTickHeaders( ?int $timestamp = null ): array {
		$apiKey = (string) ( Options::all()['api_key'] ?? '' );
		if ( '' === $apiKey ) {
			return array();
		}
		$ts     = (string) ( null === $timestamp ? time() : $timestamp );
		$secret = hash_hmac( 'sha256', 'ec-warmer-tick-v1', $apiKey );
		$sig    = hash_hmac( 'sha256', $ts . '|warmer-tick', $secret );
		return array(
			'X-EvolutionCache-Warm-Ts'  => $ts,
			'X-EvolutionCache-Warm-Sig' => $sig,
		);
	}

	/**
	 * Verify HMAC-SHA256 headers with a 30-second replay window.
	 */
	public static function verifyTickHeaders( string $ts, string $sig ): bool {
		$ts  = trim( $ts );
		$sig = trim( $sig );
		if ( '' === $ts || '' === $sig || ! ctype_digit( $ts ) ) {
			return false;
		}
		if ( abs( time() - (int) $ts ) > 30 ) {
			return false;
		}
		$apiKey = (string) ( Options::all()['api_key'] ?? '' );
		if ( '' === $apiKey ) {
			return false;
		}
		$secret   = hash_hmac( 'sha256', 'ec-warmer-tick-v1', $apiKey );
		$expected = hash_hmac( 'sha256', $ts . '|warmer-tick', $secret );
		return hash_equals( $expected, $sig );
	}

	/**
	 * Determine whether a completed slice should chain a signed loopback tick.
	 * Never chains when the slice hit lock contention (lock_busy=true) or when loopback is blocked.
	 *
	 * @param array<string,mixed> $st Status array returned by Warmer::tick().
	 */
	public static function shouldChainLoopback( array $st ): bool {
		return empty( $st['lock_busy'] )
			&& empty( $st['loopback_blocked'] )
			&& ( ! empty( $st['pending'] ) || ! empty( $st['has_remaining'] ) );
	}

	/**
	 * Fire at most 1 non-blocking HMAC-signed loopback POST to /warmer/tick with backoff & lease guard.
	 */
	public static function dispatchSignedLoopbackTick(): void {
		$q   = self::readQueueRaw();
		$now = time();
		if ( self::isLoopbackBlocked( $q, $now )
			|| (int) ( $q['backoff_until'] ?? 0 ) > $now
			|| (int) ( $q['loopback_inflight_until'] ?? 0 ) > $now ) {
			return;
		}
		$headers = self::signTickHeaders();
		if ( empty( $headers ) ) {
			return;
		}
		$rawTickUrl = function_exists( 'rest_url' )
			? rest_url( 'evolutioncache/v1/warmer/tick' )
			: Dropin::canonicalHomeUrl( '/wp-json/evolutioncache/v1/warmer/tick' );
		$tickParts  = wp_parse_url( $rawTickUrl );
		$rawPath    = ( is_array( $tickParts ) && ! empty( $tickParts['path'] ) )
			? (string) $tickParts['path']
			: '/wp-json/evolutioncache/v1/warmer/tick';
		$relPath    = KeyNormalizer::stripHomeBase( $rawPath, Dropin::homeBase() );
		$prefixes   = Dropin::detectLangPrefixes();
		if ( ! empty( $prefixes ) ) {
			foreach ( $prefixes as $slug ) {
				$pref = '/' . $slug . '/';
				if ( $relPath === '/' . $slug || $relPath === $pref ) {
					$relPath = '/';
					break;
				}
				if ( 0 === strpos( $relPath, $pref ) ) {
					$relPath = substr( $relPath, strlen( $pref ) - 1 );
					break;
				}
			}
		}
		$tickQuery = ( is_array( $tickParts ) && isset( $tickParts['query'] ) && '' !== $tickParts['query'] )
			? ( '?' . $tickParts['query'] )
			: '';
		$tickUrl   = Dropin::canonicalHomeUrl( $relPath . $tickQuery );
		if ( ! self::isOwnUrl( $tickUrl ) ) {
			return;
		}

		$httpPost = function_exists( 'wp_safe_remote_post' )
			? 'wp_safe_remote_post'
			: ( function_exists( 'wp_remote_post' ) ? 'wp_remote_post' : '' );
		if ( '' === $httpPost ) {
			return;
		}

		$isVerified = false;
		$canSend    = false;
		self::mutateQueue(
			function ( array $cur ) use ( $now, &$canSend, &$isVerified ) {
				if ( self::isLoopbackBlocked( $cur, $now )
					|| (int) ( $cur['backoff_until'] ?? 0 ) > $now
					|| (int) ( $cur['loopback_inflight_until'] ?? 0 ) > $now ) {
					return null;
				}
				$cur['loopback_inflight_until'] = $now + 10;
				$isVerified                     = ! empty( $cur['loopback_verified'] );
				$canSend                        = true;
				return $cur;
			}
		);
		if ( ! $canSend ) {
			return;
		}

		$portFilter = self::attachHomePortFilter();
		$code       = 0;
		$errored    = false;
		try {
			// First probe runs blocking (timeout 12s, budget 2) to verify 2xx vs WAF 403/301/404;
			// subsequent hops run fire-and-forget (blocking=false, 0.01s) so Apache mod_php + reverse proxies never timeout!
			$res = $httpPost(
				$tickUrl,
				array(
					'timeout'     => $isVerified ? 0.01 : 12,
					'blocking'    => ! $isVerified,
					'redirection' => 0,
					'sslverify'   => true,
					'headers'     => array_merge( $headers, array( 'Content-Type' => 'application/json' ) ),
					'body'        => (string) wp_json_encode(
						array(
							'async'  => true,
							'budget' => $isVerified ? self::TICK_BUDGET : 2,
						)
					),
				)
			);
			if ( $isVerified ) {
				if ( function_exists( 'is_wp_error' ) && is_wp_error( $res ) ) {
					$msg = (string) $res->get_error_message();
					if ( false === stripos( $msg, 'timed out' ) && false === stripos( $msg, 'timeout' ) ) {
						$errored = true;
					} else {
						$code = 202;
					}
				} else {
					$code = 202;
				}
			} elseif ( function_exists( 'is_wp_error' ) && is_wp_error( $res ) ) {
				$errored = true;
			} elseif ( function_exists( 'wp_remote_retrieve_response_code' ) ) {
				$code = (int) wp_remote_retrieve_response_code( $res );
			}
		} finally {
			self::detachHomePortFilter( $portFilter );
		}

		if ( ! $errored && $code >= 200 && $code < 300 ) {
			self::mutateQueue(
				function ( array $cur ) {
					if ( ! empty( $cur['loopback_verified'] )
						&& 0 === (int) ( $cur['consecutive_failures'] ?? 0 )
						&& 0 === (int) ( $cur['backoff_until'] ?? 0 )
						&& empty( $cur['loopback_blocked'] )
						&& 0 === (int) ( $cur['loopback_blocked_until'] ?? 0 )
						&& 0 === (int) ( $cur['loopback_block_strikes'] ?? 0 ) ) {
						return null;
					}
					$cur['loopback_verified']       = true;
					$cur['consecutive_failures']    = 0;
					$cur['backoff_until']           = 0;
					$cur['loopback_blocked']        = false;
					$cur['loopback_blocked_until']  = 0;
					$cur['loopback_block_strikes']  = 0;
					return $cur;
				}
			);
		} else {
			self::mutateQueue(
				function ( array $cur ) use ( $code ): array {
					$now                            = time();
					$failures                       = (int) ( $cur['consecutive_failures'] ?? 0 ) + 1;
					$delay                          = min( 300, 15 * (int) pow( 2, max( 0, $failures - 1 ) ) );
					$cur['loopback_verified']       = false;
					$cur['consecutive_failures']    = $failures;
					$cur['backoff_until']           = $now + $delay;
					$cur['loopback_inflight_until'] = 0;
					// 429 is transient rate-limiting: apply pure exponential backoff without latching loopback_blocked.
					if ( 429 !== $code && ( 403 === $code || $failures >= 2 ) ) {
						$strikes                       = (int) ( $cur['loopback_block_strikes'] ?? 0 ) + 1;
						$cur['loopback_block_strikes'] = $strikes;
						$cur['loopback_blocked_until'] = $now + self::nextLoopbackCooldown( $strikes );
						$cur['loopback_blocked']       = true;
					}
					return $cur;
				}
			);
		}
	}

	/**
	 * Shutdown hook (priority 999): detach FastCGI/LiteSpeed client socket before
	 * running a short background warm slice — zero visitor TTFB impact.
	 */
	public static function maybeRunPostResponseTick(): void {
		if ( self::$inTick || self::$ranSliceInRequest ) {
			return;
		}
		if ( ( defined( 'WP_CLI' ) && constant( 'WP_CLI' ) )
			|| ( defined( 'DOING_CRON' ) && constant( 'DOING_CRON' ) )
			|| ( defined( 'WP_UNINSTALL_PLUGIN' ) && constant( 'WP_UNINSTALL_PLUGIN' ) )
			|| 'cli' === PHP_SAPI
			|| 'cli-server' === PHP_SAPI ) {
			return;
		}
		if ( ! self::hasPendingWork() ) {
			return;
		}
		$q   = self::readQueueRaw();
		$now = time();
		if ( self::isLoopbackBlocked( $q, $now ) || (int) ( $q['backoff_until'] ?? 0 ) > $now ) {
			return;
		}

		if ( ! function_exists( 'litespeed_finish_request' ) && ! function_exists( 'fastcgi_finish_request' ) ) {
			// Apache mod_php: never delay visitor response; kick off non-blocking loopback chain instead!
			self::dispatchSignedLoopbackTick();
			return;
		}

		if ( function_exists( 'ignore_user_abort' ) ) {
			@ignore_user_abort( true );
		}
		if ( function_exists( 'litespeed_finish_request' ) ) {
			@litespeed_finish_request();
		} elseif ( function_exists( 'fastcgi_finish_request' ) ) {
			@fastcgi_finish_request();
		}

		$st = self::tick( self::TICK_BUDGET );
		if ( self::shouldChainLoopback( $st ) ) {
			self::dispatchSignedLoopbackTick();
		}
	}

	/**
	 * Hourly scheduled entry: strictly honors warmer_enabled setting and chains
	 * remaining slices via loopback so Apache + DISABLE_WP_CRON finishes in minutes.
	 */
	public static function runScheduled(): void {
		self::recordCronHeartbeat();
		$sett = Options::all();
		if ( empty( $sett['warmer_enabled'] ) || empty( $sett['page_cache'] ) ) {
			return;
		}
		$st = self::run( 0, false, false );
		if ( self::shouldChainLoopback( $st ) ) {
			self::dispatchSignedLoopbackTick();
		}
	}

	/**
	 * Manual/REST single-event entry: accepts optional $limit & $reset without mutating DB.
	 * Falls back to 100 when saved warmer_limit is 0 so manual warming always runs.
	 *
	 * @param int  $limit
	 * @param bool $reset
	 */
	public static function runManual( $limit = 0, $reset = true ): void {
		self::recordCronHeartbeat();
		$effLimit = absint( $limit );
		if ( 0 === $effLimit ) {
			$saved    = (int) Options::all()['warmer_limit'];
			$effLimit = $saved > 0 ? $saved : 100;
		}
		$st = self::run( $effLimit, (bool) $reset, false );
		if ( self::shouldChainLoopback( $st ) ) {
			self::dispatchSignedLoopbackTick();
		}
	}

	/**
	 * Continuation tick to resume an unfinished cursor slice.
	 */
	public static function runContinue(): void {
		self::recordCronHeartbeat();
		$st = self::run( 0, false, true );
		if ( self::shouldChainLoopback( $st ) ) {
			self::dispatchSignedLoopbackTick();
		}
	}

	/**
	 * Push freshly purged URLs to the front of the next warm-up batch.
	 *
	 * @param string[] $urls
	 */
	public static function enqueuePriority( array $urls ): void {
		$clean = array();
		foreach ( $urls as $u ) {
			if ( is_string( $u ) && self::isOwnUrl( $u ) ) {
				$clean[] = $u;
			}
		}
		if ( empty( $clean ) ) {
			return;
		}
		CacheStore::initDirs();
		$lockFile = CacheStore::root() . 'locks/' . hash( 'sha256', 'warmer-priority' ) . '.lock';
		$fp       = @fopen( $lockFile, 'c+' );
		if ( is_resource( $fp ) ) {
			@flock( $fp, LOCK_EX );
		}
		try {
			$file = CacheStore::root() . self::PRIORITY_FILE;
			$prev = array();
			if ( is_readable( $file ) ) {
				$dec = json_decode( (string) @file_get_contents( $file ), true );
				if ( is_array( $dec ) ) {
					$prev = $dec;
				}
			}
			$merged = array_slice( array_values( array_unique( array_merge( $clean, $prev ) ) ), 0, 50 );
			CacheStore::atomicWrite( $file, (string) wp_json_encode( $merged ) );
		} finally {
			if ( is_resource( $fp ) ) {
				@flock( $fp, LOCK_UN );
				@fclose( $fp );
			}
		}
	}

	/**
	 * Atomically read & remove pending priority URLs.
	 *
	 * @return string[]
	 */
	private static function drainPriorityUrls(): array {
		$file = CacheStore::root() . self::PRIORITY_FILE;
		if ( ! is_readable( $file ) ) {
			return array();
		}
		CacheStore::initDirs();
		$lockFile = CacheStore::root() . 'locks/' . hash( 'sha256', 'warmer-priority' ) . '.lock';
		$fp       = @fopen( $lockFile, 'c+' );
		if ( is_resource( $fp ) ) {
			@flock( $fp, LOCK_EX );
		}
		try {
			if ( ! is_readable( $file ) ) {
				return array();
			}
			$prio = json_decode( (string) @file_get_contents( $file ), true );
			@unlink( $file );
			if ( ! is_array( $prio ) ) {
				return array();
			}
			$out = array();
			foreach ( $prio as $u ) {
				if ( is_string( $u ) && self::isOwnUrl( $u ) ) {
					$out[] = $u;
				}
			}
			return array_values( array_unique( $out ) );
		} finally {
			if ( is_resource( $fp ) ) {
				@flock( $fp, LOCK_UN );
				@fclose( $fp );
			}
		}
	}

	/**
	 * Read current warmer cursor status for Admin UI & REST /warmer.
	 *
	 * @return array<string,mixed>
	 */
	public static function status(): array {
		$q          = self::readQueueRaw();
		$itemsCount = is_array( $q['items'] ) ? count( $q['items'] ) : 0;
		$rawCursor  = (int) ( $q['cursor'] ?? 0 );
		$total      = (int) ( $q['total'] ?? 0 );
		$done       = (int) ( $q['done'] ?? 0 );
		$skipped    = (int) ( $q['skipped'] ?? 0 );
		$failed     = (int) ( $q['failed'] ?? 0 );
		$completed  = $done + $skipped + $failed;
		$hasRem     = $itemsCount > 0 && $rawCursor < $itemsCount;
		if ( ! $hasRem && $total > 0 && $completed < $total ) {
			$total = $completed;
		}
		return array(
			'running'          => ! empty( $q['running'] ) && ( time() - (int) ( $q['updated_at'] ?? 0 ) ) < 180,
			'pending'          => ! empty( $q['pending'] ),
			'has_remaining'    => $hasRem,
			'total'            => $total,
			'cursor'           => $total > 0 ? min( $completed, $total ) : 0,
			'done'             => $done,
			'skipped'          => $skipped,
			'failed'           => $failed,
			'started_at'       => (int) ( $q['started_at'] ?? 0 ),
			'updated_at'       => (int) ( $q['updated_at'] ?? 0 ),
			'last_warm'        => (int) get_option( 'feathercache_last_warm', 0 ),
			'loopback_blocked' => self::isLoopbackBlocked( $q ),
			'cron_health'      => self::cronHealth(),
			'client_batch'     => array(),
		);
	}

	/**
	 * Execute a warming pass (resumable via cursor).
	 *
	 * @param int      $limit          Max URLs to collect (0 = use setting / CLI default 200).
	 * @param bool     $reset          True = rebuild queue from scratch.
	 * @param bool     $isContinue     True = resume existing cursor queue.
	 * @param int|null $budgetOverride Time budget in seconds (0 = unlimited for WP-CLI).
	 * @return array<string,mixed>
	 */
	public static function run( int $limit = 0, bool $reset = false, bool $isContinue = false, ?int $budgetOverride = null ): array {
		return self::executeSlice( $limit, $reset, $isContinue, $budgetOverride, false, array() );
	}

	/**
	 * Execute a single autonomous warmer tick (safe for FPM post-response, REST /warmer/tick,
	 * and blocked-loopback/cli-server client-assisted batching).
	 *
	 * @param int      $budget       Time budget in seconds.
	 * @param string[] $clientWarmed Optional URLs fetched by Admin browser (always verified on disk).
	 * @return array<string,mixed>
	 */
	public static function tick( int $budget = self::TICK_BUDGET, array $clientWarmed = array() ): array {
		return self::executeSlice( 0, false, false, max( 1, $budget ), true, $clientWarmed );
	}

	/**
	 * Shared single-flight queue execution engine for run() and tick().
	 *
	 * @param string[] $clientWarmed
	 * @return array<string,mixed>
	 */
	private static function executeSlice(
		int $limit,
		bool $reset,
		bool $isContinue,
		?int $budgetOverride,
		bool $isTick,
		array $clientWarmed
	): array {
		self::$ranSliceInRequest = true;
		$isCli                   = defined( 'WP_CLI' ) && constant( 'WP_CLI' );
		$sett                    = Options::all();

		if ( ! $isTick && ! $isContinue && 0 === $limit ) {
			$qPeek = self::readQueueRaw();
			if ( (int) ( $qPeek['pending_limit'] ?? 0 ) > 0 ) {
				$limit = (int) $qPeek['pending_limit'];
			} else {
				$limit = $isCli ? 200 : (int) $sett['warmer_limit'];
				if ( $limit <= 0 && empty( $qPeek['pending'] ) ) {
					return self::status();
				}
			}
		}

		$lock = CacheStore::acquireLock( 'warmer', 90 );
		if ( null === $lock ) {
			$busy              = self::status();
			$busy['lock_busy'] = true;
			return $busy; // Another warmer is already running.
		}

		self::$inTick = true;
		try {
			$start      = microtime( true );
			$ttl        = max( 300, (int) $sett['cache_ttl'] );
			$gen        = Dropin::currentGeneration();
			$dualMobile = ! empty( $sett['mobile_cache'] );
			$wl         = Options::parseLines( (string) ( $sett['query_whitelist'] ?? '' ) );
			$ign        = Options::parseLines( (string) ( $sett['query_ignore'] ?? '' ) );
			$budget     = ( null !== $budgetOverride ) ? max( 0, $budgetOverride ) : ( $isCli ? 0 : self::TIME_BUDGET );

			$initialState = self::readQueueRaw();
			$startSeq     = (int) ( $initialState['pending_seq'] ?? 0 );
			$wantReset    = $reset || ! empty( $initialState['pending_reset'] );
			$wantLimit    = $limit > 0 ? $limit : (int) ( $initialState['pending_limit'] ?? 0 );
			$hasPending   = ! empty( $initialState['pending'] );
			$hasPriority  = is_readable( CacheStore::root() . self::PRIORITY_FILE );

			$queue = null;
			if ( ! $wantReset && isset( $initialState['items'], $initialState['cursor'] )
				&& is_array( $initialState['items'] ) && ! empty( $initialState['items'] )
				&& (int) $initialState['cursor'] < count( $initialState['items'] ) ) {
				$queue = $initialState;
			}

			if ( null === $queue ) {
				if ( $isContinue && ! $hasPending && ! $hasPriority ) {
					return self::status();
				}
				if ( $isTick && ! $hasPending && ! $hasPriority ) {
					return self::status();
				}
				$effLimit = $wantLimit > 0 ? $wantLimit : ( (int) $sett['warmer_limit'] ?: ( $isCli ? 200 : 100 ) );
				$urls     = self::collectUrls( $effLimit );
				$items    = array();
				foreach ( $urls as $u ) {
					$items[] = array( 'u' => $u, 'm' => false, 'r' => 0 );
					if ( $dualMobile ) {
						$items[] = array( 'u' => $u, 'm' => true, 'r' => 0 );
					}
				}
				$queue = array_merge(
					$initialState,
					array(
						'items'      => $items,
						'cursor'     => 0,
						'total'      => count( $items ),
						'done'       => 0,
						'skipped'    => 0,
						'failed'     => 0,
						'started_at' => time(),
						'updated_at' => time(),
						'running'    => true,
					)
				);
			} else {
				// Resuming mid-cursor: splice any newly purged priority URLs at the current cursor.
				$prioUrls = self::drainPriorityUrls();
				if ( ! empty( $prioUrls ) ) {
					$remaining = array();
					foreach ( array_slice( $queue['items'], (int) $queue['cursor'] ) as $remItem ) {
						$remaining[ ( (string) ( $remItem['u'] ?? '' ) ) . '|' . ( ! empty( $remItem['m'] ) ? '1' : '0' ) ] = true;
					}
					$insert = array();
					foreach ( $prioUrls as $pu ) {
						if ( ! isset( $remaining[ $pu . '|0' ] ) ) {
							$insert[] = array( 'u' => $pu, 'm' => false, 'r' => 0 );
						}
						if ( $dualMobile && ! isset( $remaining[ $pu . '|1' ] ) ) {
							$insert[] = array( 'u' => $pu, 'm' => true, 'r' => 0 );
						}
					}
					if ( ! empty( $insert ) ) {
						array_splice( $queue['items'], (int) $queue['cursor'], 0, $insert );
						$queue['total'] = (int) ( $queue['total'] ?? 0 ) + count( $insert );
					}
				}
				$queue['running']    = true;
				$queue['updated_at'] = time();
			}

			$loopbackBlocked      = self::isLoopbackBlocked( $initialState );
			$loopbackBlockedUntil = (int) ( $initialState['loopback_blocked_until'] ?? 0 );
			$loopbackBlockStrikes = (int) ( $initialState['loopback_block_strikes'] ?? 0 );

			$clientMode = ( 'cli-server' === PHP_SAPI )
				|| ( ! $isCli && $loopbackBlocked )
				|| ( ! function_exists( 'wp_safe_remote_get' ) && ! function_exists( 'wp_remote_get' ) );

			if ( $clientMode ) {
				$queue['running'] = false;
			}

			self::mutateQueue(
				function ( array $latest ) use ( $queue, $startSeq ): array {
					if ( (int) ( $latest['pending_seq'] ?? 0 ) !== $startSeq && ! empty( $latest['pending_reset'] ) ) {
						return $latest;
					}
					$latest['items']         = $queue['items'];
					$latest['cursor']        = (int) $queue['cursor'];
					$latest['total']         = (int) $queue['total'];
					$latest['done']          = (int) $queue['done'];
					$latest['skipped']       = (int) $queue['skipped'];
					$latest['failed']        = (int) $queue['failed'];
					$latest['started_at']    = (int) $queue['started_at'];
					$latest['updated_at']    = (int) $queue['updated_at'];
					$latest['running']       = ! empty( $queue['running'] );
					$latest['pending_reset'] = false;
					return $latest;
				}
			);

			// Build verified client-warmed lookup set (never trust client claims without disk check).
			$clientAckSet = array();
			foreach ( $clientWarmed as $cw ) {
				if ( is_string( $cw ) ) {
					$cw = trim( $cw );
					if ( '' !== $cw && self::isOwnUrl( $cw ) ) {
						$clientAckSet[ $cw ] = true;
					}
				}
			}

			$concurrency      = self::DEFAULT_BATCH;
			$timedOut         = false;
			$clientBatch      = array();
			$consecutiveFails = (int) ( $initialState['consecutive_failures'] ?? 0 );
			$backoffUntil     = (int) ( $initialState['backoff_until'] ?? 0 );
			$backoffChanged   = false;

			// Advance cursor past already-fresh, client-verified, invalid, or (in clientMode) mobile items.
			while ( $queue['cursor'] < count( $queue['items'] ) ) {
				$item   = $queue['items'][ $queue['cursor'] ];
				$u      = (string) ( $item['u'] ?? '' );
				$mobile = ! empty( $item['m'] );

				if ( ! self::isOwnUrl( $u ) ) {
					$queue['skipped']++;
					$queue['cursor']++;
					continue;
				}

				if ( $clientMode && $mobile ) {
					// Browser fetch() cannot spoof Mobile UA or Sec-CH-UA-Mobile headers.
					$queue['skipped']++;
					$queue['cursor']++;
					continue;
				}

				if ( self::isAlreadyFresh( $u, $mobile, $ttl, $gen, $wl, $ign ) ) {
					if ( ! $mobile && isset( $clientAckSet[ $u ] ) ) {
						$queue['done']++;
						unset( $clientAckSet[ $u ] );
					} else {
						$queue['skipped']++;
					}
					$queue['cursor']++;
					continue;
				}

				if ( ! $mobile && isset( $clientAckSet[ $u ] ) ) {
					unset( $clientAckSet[ $u ] );
					$retries = (int) ( $item['r'] ?? 0 );
					if ( $retries < self::MAX_RETRIES ) {
						$item['r']        = $retries + 1;
						$queue['items'][] = $item;
					} else {
						$queue['failed']++;
					}
					$queue['cursor']++;
					continue;
				}

				if ( $clientMode ) {
					// Stop advancing cursor at first uncached desktop item; emit client_batch below.
					break;
				}

				// Server-side loopback mode: assemble and fetch batch.
				if ( $budget > 0 && ( microtime( true ) - $start ) >= $budget ) {
					$timedOut = true;
					break;
				}

				$batch = array();
				while ( count( $batch ) < $concurrency && $queue['cursor'] < count( $queue['items'] ) ) {
					$bItem   = $queue['items'][ $queue['cursor'] ];
					$bUrl    = (string) ( $bItem['u'] ?? '' );
					$bMobile = ! empty( $bItem['m'] );

					if ( ! self::isOwnUrl( $bUrl ) ) {
						$queue['skipped']++;
						$queue['cursor']++;
						continue;
					}
					if ( self::isAlreadyFresh( $bUrl, $bMobile, $ttl, $gen, $wl, $ign ) ) {
						$queue['skipped']++;
						$queue['cursor']++;
						continue;
					}
					$queue['cursor']++;
					$batch[] = $bItem;
				}

				if ( empty( $batch ) ) {
					continue;
				}

				$t0      = microtime( true );
				$results = self::fetchBatch( $batch );
				$elapsed = microtime( true ) - $t0;

				$throttled       = false;
				$batchAllBlocked = true;
				$saw403          = false;

				foreach ( $batch as $idx => $bItem ) {
					$code = (int) ( $results[ $idx ] ?? 0 );
					if ( $code >= 200 && $code < 400 ) {
						$batchAllBlocked = false;
						$queue['done']++;
					} else {
						if ( 403 === $code ) {
							$saw403 = true;
						} elseif ( 0 !== $code ) {
							$batchAllBlocked = false;
						}
						if ( 429 === $code || 503 === $code ) {
							$throttled = true;
						}
						$retries = (int) ( $bItem['r'] ?? 0 );
						if ( $retries < self::MAX_RETRIES ) {
							$bItem['r']       = $retries + 1;
							$queue['items'][] = $bItem;
						} else {
							$queue['failed']++;
						}
					}
				}

				if ( $batchAllBlocked ) {
					$consecutiveFails++;
					$delay          = min( 300, 15 * (int) pow( 2, max( 0, $consecutiveFails - 1 ) ) );
					$backoffUntil   = time() + $delay;
					$backoffChanged = true;
					if ( $saw403 || $consecutiveFails >= 2 ) {
						$loopbackBlockStrikes++;
						$loopbackBlockedUntil = time() + self::nextLoopbackCooldown( $loopbackBlockStrikes );
						$loopbackBlocked      = true;
						$clientMode           = true;
					}
				} else {
					if ( $consecutiveFails > 0 || $backoffUntil > 0 || $loopbackBlocked || $loopbackBlockedUntil > 0 || $loopbackBlockStrikes > 0 ) {
						$consecutiveFails     = 0;
						$backoffUntil         = 0;
						$loopbackBlocked      = false;
						$loopbackBlockedUntil = 0;
						$loopbackBlockStrikes = 0;
						$backoffChanged       = true;
					}
				}

				if ( $throttled || $elapsed > 2.5 ) {
					$concurrency = 1;
					if ( $throttled ) {
						@usleep( 500000 ); // 500ms backoff on 429/503.
					}
				} elseif ( $elapsed < 1.0 && $concurrency < self::DEFAULT_BATCH ) {
					$concurrency++;
				}

				$queue['updated_at'] = time();
				self::mutateQueue(
					function ( array $latest ) use ( $queue, $startSeq, $backoffChanged, $consecutiveFails, $backoffUntil, $loopbackBlocked, $loopbackBlockedUntil, $loopbackBlockStrikes ): array {
						if ( $backoffChanged ) {
							$latest['consecutive_failures']   = $consecutiveFails;
							$latest['backoff_until']          = $backoffUntil;
							$latest['loopback_blocked']       = $loopbackBlocked;
							$latest['loopback_blocked_until'] = $loopbackBlockedUntil;
							$latest['loopback_block_strikes'] = $loopbackBlockStrikes;
						}
						if ( (int) ( $latest['pending_seq'] ?? 0 ) !== $startSeq && ! empty( $latest['pending_reset'] ) ) {
							return $latest;
						}
						$latest['items']      = $queue['items'];
						$latest['cursor']     = (int) $queue['cursor'];
						$latest['total']      = (int) $queue['total'];
						$latest['done']       = (int) $queue['done'];
						$latest['skipped']    = (int) $queue['skipped'];
						$latest['failed']     = (int) $queue['failed'];
						$latest['updated_at'] = (int) $queue['updated_at'];
						return $latest;
					}
				);

				if ( $clientMode ) {
					break;
				}
			}

			// In clientMode, collect up to CLIENT_BATCH_SIZE uncached desktop URLs starting from cursor.
			if ( $clientMode && $queue['cursor'] < count( $queue['items'] ) ) {
				$scan = (int) $queue['cursor'];
				$len  = count( $queue['items'] );
				while ( $scan < $len && count( $clientBatch ) < self::CLIENT_BATCH_SIZE ) {
					$sItem = $queue['items'][ $scan ];
					$sUrl  = (string) ( $sItem['u'] ?? '' );
					$scan++;
					if ( ! empty( $sItem['m'] ) || ! self::isOwnUrl( $sUrl ) ) {
						continue;
					}
					if ( self::isAlreadyFresh( $sUrl, false, $ttl, $gen, $wl, $ign ) ) {
						continue;
					}
					if ( ! in_array( $sUrl, $clientBatch, true ) ) {
						$clientBatch[] = $sUrl;
					}
				}
			}

			$finished = (int) $queue['cursor'] >= count( $queue['items'] );
			if ( $finished ) {
				$completedCount = (int) $queue['done'] + (int) $queue['skipped'] + (int) $queue['failed'];
				if ( (int) $queue['total'] > $completedCount ) {
					$queue['total'] = $completedCount;
				}
			}
			if ( $clientMode ) {
				$queue['running'] = false;
			} else {
				$queue['running'] = $timedOut && ! $finished;
			}
			$queue['updated_at'] = time();

			self::mutateQueue(
				function ( array $latest ) use ( $queue, $startSeq, $finished, $backoffChanged, $consecutiveFails, $backoffUntil, $loopbackBlocked, $loopbackBlockedUntil, $loopbackBlockStrikes ): array {
					if ( $backoffChanged ) {
						$latest['consecutive_failures']   = $consecutiveFails;
						$latest['backoff_until']          = $backoffUntil;
						$latest['loopback_blocked']       = $loopbackBlocked;
						$latest['loopback_blocked_until'] = $loopbackBlockedUntil;
						$latest['loopback_block_strikes'] = $loopbackBlockStrikes;
					}
					$seqMatches = ( (int) ( $latest['pending_seq'] ?? 0 ) === $startSeq );
					if ( ! $seqMatches && ! empty( $latest['pending_reset'] ) ) {
						// A newer flush/reset arrived mid-batch: preserve fresh pending reset state!
						return $latest;
					}
					$latest['items']      = $queue['items'];
					$latest['cursor']     = (int) $queue['cursor'];
					$latest['total']      = (int) $queue['total'];
					$latest['done']       = (int) $queue['done'];
					$latest['skipped']    = (int) $queue['skipped'];
					$latest['failed']     = (int) $queue['failed'];
					$latest['started_at'] = (int) $queue['started_at'];
					$latest['updated_at'] = (int) $queue['updated_at'];
					$latest['running']    = ! empty( $queue['running'] );
					if ( $finished && $seqMatches ) {
						$latest['pending']       = false;
						$latest['pending_reset'] = false;
						$latest['pending_limit'] = 0;
					}
					return $latest;
				}
			);

			if ( $finished ) {
				update_option( 'feathercache_last_warm', time(), false );
			} elseif ( ! $clientMode && $timedOut
				&& ! ( defined( 'DISABLE_WP_CRON' ) && constant( 'DISABLE_WP_CRON' ) )
				&& function_exists( 'wp_schedule_single_event' ) ) {
				if ( ! function_exists( 'wp_next_scheduled' ) || ! wp_next_scheduled( self::CRON_CONT ) ) {
					wp_schedule_single_event( time() + 15, self::CRON_CONT );
				}
			}

			$status                 = self::status();
			$status['client_batch'] = $clientBatch;
			return $status;
		} finally {
			self::$inTick = false;
			if ( is_readable( CacheStore::root() . self::QUEUE_FILE ) ) {
				self::mutateQueue(
					function ( array $latest ) {
						if ( empty( $latest['loopback_inflight_until'] ) ) {
							return null;
						}
						$latest['loopback_inflight_until'] = 0;
						return $latest;
					}
				);
			}
			CacheStore::releaseLock( $lock );
		}
	}

	/**
	 * Check disk .meta.json directly so already-fresh URLs consume 0 HTTP requests.
	 * Normalizes host & query string identically to KeyNormalizer::buildDescriptor().
	 */
	public static function isAlreadyFresh(
		string $url,
		bool $mobile,
		int $ttl,
		int $gen,
		?array $whitelist = null,
		?array $ignore = null
	): bool {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return false;
		}
		$host = KeyNormalizer::normalizeHost( (string) $parts['host'] );
		if ( null === $host ) {
			return false;
		}
		$scheme = strtolower( (string) ( $parts['scheme'] ?? 'https' ) );
		$path   = isset( $parts['path'] ) && '' !== $parts['path'] ? (string) $parts['path'] : '/';
		$query  = isset( $parts['query'] ) ? (string) $parts['query'] : '';

		if ( null === $whitelist || null === $ignore ) {
			$sett = Options::all();
			if ( null === $whitelist ) {
				$whitelist = Options::parseLines( (string) ( $sett['query_whitelist'] ?? '' ) );
			}
			if ( null === $ignore ) {
				$ignore = Options::parseLines( (string) ( $sett['query_ignore'] ?? '' ) );
			}
		}
		$normQuery = KeyNormalizer::normalizeQuery( $query, $whitelist, $ignore );
		if ( null === $normQuery ) {
			return false;
		}

		$key  = $scheme . '://' . $host . $path . ( '' !== $normQuery ? '?' . $normQuery : '' );
		$meta = CacheStore::readMeta( $mobile, $key );
		if ( null === $meta || empty( $meta['t'] ) || ! empty( $meta['soft'] ) ) {
			return false;
		}
		if ( isset( $meta['g'] ) && (int) $meta['g'] !== $gen ) {
			return false;
		}
		return ( time() - (int) $meta['t'] ) < (int) ( $ttl * 0.75 );
	}

	/**
	 * Temporarily allow home_url()'s exact custom port in wp_safe_remote_*() when needed.
	 *
	 * @return callable|null Filter callback to pass to detachHomePortFilter().
	 */
	private static function attachHomePortFilter() {
		$homeParts = wp_parse_url( Dropin::canonicalHomeUrl( '/' ) );
		if ( ! is_array( $homeParts ) ) {
			return null;
		}
		$homeHost = strtolower( (string) ( $homeParts['host'] ?? '' ) );
		$homePort = isset( $homeParts['port'] ) ? (int) $homeParts['port'] : null;
		if ( '' === $homeHost || null === $homePort || in_array( $homePort, array( 80, 443 ), true ) || ! function_exists( 'add_filter' ) ) {
			return null;
		}
		$cb = function ( $ports, $host = '' ) use ( $homeHost, $homePort ) {
			if ( strtolower( (string) $host ) === $homeHost && is_array( $ports ) ) {
				$ports[] = $homePort;
			}
			return $ports;
		};
		add_filter( 'http_allowed_safe_ports', $cb, 10, 2 );
		return $cb;
	}

	/**
	 * @param mixed $cb
	 */
	private static function detachHomePortFilter( $cb ): void {
		if ( null !== $cb && function_exists( 'remove_filter' ) ) {
			remove_filter( 'http_allowed_safe_ports', $cb, 10 );
		}
	}

	/**
	 * Fetch a small batch of own-site URLs with SSRF protection.
	 * Uses WP core Requests::request_multiple for concurrency when batch > 1.
	 *
	 * @param array<int,array<string,mixed>> $batch
	 * @return array<int,int> HTTP status codes indexed by batch position.
	 */
	private static function fetchBatch( array $batch ): array {
		$codes      = array();
		$portFilter = self::attachHomePortFilter();

		try {
			// Parallel path via WP-bundled Requests library (zero third-party deps).
			if ( count( $batch ) > 1 && ( class_exists( '\WpOrg\Requests\Requests' ) || class_exists( '\Requests' ) ) ) {
				$reqs = array();
				foreach ( $batch as $idx => $item ) {
					$reqs[ $idx ] = array(
						'url'     => (string) $item['u'],
						'type'    => 'GET',
						'headers' => array(
							'User-Agent'      => ! empty( $item['m'] ) ? self::MOBILE_UA : self::DESKTOP_UA,
							'Accept-Encoding' => 'br, gzip',
						),
					);
				}
				$opts = array(
					'timeout'          => 8,
					'connect_timeout'  => 5,
					'follow_redirects' => false,
					'verify'           => true,
				);
				try {
					$resList = class_exists( '\WpOrg\Requests\Requests' )
						? \WpOrg\Requests\Requests::request_multiple( $reqs, $opts )
						: \Requests::request_multiple( $reqs, $opts );
					foreach ( $batch as $idx => $item ) {
						$r             = $resList[ $idx ] ?? null;
						$codes[ $idx ] = ( is_object( $r ) && isset( $r->status_code ) ) ? (int) $r->status_code : 0;
					}
					return $codes;
				} catch ( \Throwable $e ) { // phpcs:ignore
					// Fall back to wp_safe_remote_get below.
				}
			}

			// Serial fallback (always uses wp_safe_remote_get for DNS-level SSRF protection).
			$httpFn = function_exists( 'wp_safe_remote_get' ) ? 'wp_safe_remote_get' : 'wp_remote_get';
			if ( ! function_exists( $httpFn ) ) {
				return $codes;
			}
			foreach ( $batch as $idx => $item ) {
				$res = $httpFn(
					(string) $item['u'],
					array(
						'timeout'     => 8,
						'user-agent'  => ! empty( $item['m'] ) ? self::MOBILE_UA : self::DESKTOP_UA,
						'headers'     => array( 'Accept-Encoding' => 'br, gzip' ),
						'sslverify'   => true,
						'blocking'    => true,
						'redirection' => 0,
					)
				);
				if ( function_exists( 'is_wp_error' ) && is_wp_error( $res ) ) {
					$codes[ $idx ] = 0;
				} else {
					$codes[ $idx ] = function_exists( 'wp_remote_retrieve_response_code' )
						? (int) wp_remote_retrieve_response_code( $res )
						: 0;
				}
			}
			return $codes;
		} finally {
			self::detachHomePortFilter( $portFilter );
		}
	}

	/**
	 * Priority purged URLs + Homepages (all languages) + Sitemap URLs (or DB fallback on cli-server/blocked loopback).
	 *
	 * @return string[]
	 */
	public static function collectUrls( int $limit ): array {
		$urls     = self::drainPriorityUrls();
		$prefixes = Dropin::detectLangPrefixes();
		$homeBase = Dropin::homeBase();

		// 2. Homepage + all multilingual language homepages.
		$urls[] = Dropin::canonicalHomeUrl( '/' );
		foreach ( $prefixes as $slug ) {
			$urls[] = Dropin::canonicalHomeUrl( '/' . $slug . '/' );
		}

		// 3. Discover sitemaps (skip HTTP self-requests on single-threaded cli-server or blocked loopback).
		$state            = self::readQueueRaw();
		$skipHttpSitemaps = ( 'cli-server' === PHP_SAPI ) || self::isLoopbackBlocked( $state );
		$sitemapPageUrls  = array();

		if ( ! $skipHttpSitemaps ) {
			$candidates = array(
				Dropin::canonicalHomeUrl( '/sitemap_index.xml' ),
				Dropin::canonicalHomeUrl( '/wp-sitemap.xml' ),
				Dropin::canonicalHomeUrl( '/sitemap.xml' ),
			);
			$httpFn     = function_exists( 'wp_safe_remote_get' ) ? 'wp_safe_remote_get' : 'wp_remote_get';
			$portFilter = self::attachHomePortFilter();

			try {
				foreach ( $candidates as $indexUrl ) {
					if ( ! self::isOwnUrl( $indexUrl ) ) {
						continue;
					}
					if ( ! function_exists( $httpFn ) ) {
						break;
					}
					$res = $httpFn( $indexUrl, array( 'timeout' => 5, 'redirection' => 0, 'sslverify' => true ) );
					if ( function_exists( 'is_wp_error' ) && is_wp_error( $res ) ) {
						break;
					}
					$code = function_exists( 'wp_remote_retrieve_response_code' ) ? (int) wp_remote_retrieve_response_code( $res ) : 0;
					if ( 0 === $code || 403 === $code ) {
						break;
					}
					if ( 200 !== $code ) {
						continue;
					}

					$xml = function_exists( 'wp_remote_retrieve_body' ) ? (string) wp_remote_retrieve_body( $res ) : '';
					list( $childMaps, $pageUrls ) = self::parseSitemapXml( $xml );

					foreach ( array_slice( $childMaps, 0, self::MAX_CHILD_MAPS ) as $child ) {
						if ( count( $pageUrls ) >= $limit * 3 ) {
							break;
						}
						if ( ! self::isOwnUrl( $child ) ) {
							continue;
						}
						$cres = $httpFn( $child, array( 'timeout' => 5, 'redirection' => 0, 'sslverify' => true ) );
						if ( function_exists( 'is_wp_error' ) && is_wp_error( $cres ) ) {
							break;
						}
						$ccode = function_exists( 'wp_remote_retrieve_response_code' ) ? (int) wp_remote_retrieve_response_code( $cres ) : 0;
						if ( 0 === $ccode || 403 === $ccode ) {
							break;
						}
						if ( 200 !== $ccode ) {
							continue;
						}
						list( , $childPages ) = self::parseSitemapXml( (string) wp_remote_retrieve_body( $cres ) );
						$pageUrls             = array_merge( $pageUrls, $childPages );
					}

					if ( ! empty( $pageUrls ) ) {
						$sitemapPageUrls = $pageUrls;
						$urls            = array_merge( $urls, $pageUrls );
						break;
					}
				}
			} finally {
				self::detachHomePortFilter( $portFilter );
			}
		}

		// 4. Local WordPress post/page discovery fallback when HTTP sitemaps were skipped or yielded no pages.
		if ( empty( $sitemapPageUrls ) && function_exists( 'get_posts' ) && function_exists( 'get_permalink' ) ) {
			$postTypes = array( 'post', 'page' );
			if ( function_exists( 'get_post_types' ) ) {
				$pts = get_post_types( array( 'public' => true ), 'names' );
				if ( is_array( $pts ) && ! empty( $pts ) ) {
					$postTypes = array_values( array_diff( $pts, array( 'attachment', 'elementor_library' ) ) );
					if ( empty( $postTypes ) ) {
						$postTypes = array( 'post', 'page' );
					}
				}
			}
			$posts = get_posts(
				array(
					'post_type'              => $postTypes,
					'post_status'            => 'publish',
					'numberposts'            => max( 1, min( 500, $limit ) ),
					'orderby'                => 'modified',
					'order'                  => 'DESC',
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			);
			if ( is_array( $posts ) ) {
				foreach ( $posts as $post ) {
					$link = get_permalink( $post );
					if ( ! is_string( $link ) || '' === $link ) {
						continue;
					}
					$urls[] = $link;
					if ( ! empty( $prefixes ) ) {
						$rawPath = (string) wp_parse_url( $link, PHP_URL_PATH );
						$relPath = KeyNormalizer::stripHomeBase( '' !== $rawPath ? $rawPath : '/', $homeBase );
						if ( ! KeyNormalizer::hasExplicitLangPrefix( $relPath, $prefixes, '' ) ) {
							foreach ( $prefixes as $slug ) {
								$urls[] = Dropin::canonicalHomeUrl( '/' . $slug . ( '/' === $relPath ? '/' : $relPath ) );
							}
						}
					}
				}
			}
		}

		$urls     = array_values( array_unique( $urls ) );
		$sett     = Options::all();
		$excludes = Options::parseLines( (string) $sett['exclude_urls'] );
		$out      = array();

		foreach ( $urls as $url ) {
			if ( count( $out ) >= $limit ) {
				break;
			}
			if ( ! self::isOwnUrl( $url ) ) {
				continue;
			}
			$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
			$path  = '' !== $path ? $path : '/';
			$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
			if ( KeyNormalizer::isHardExcludedPath( $path, $query, $homeBase )
				|| KeyNormalizer::isPathExcluded( $path, $excludes, $homeBase ) ) {
				continue;
			}
			$out[] = $url;
		}
		return $out;
	}

	/**
	 * Parse sitemap XML extracting both <loc> (with CDATA stripping) AND
	 * <xhtml:link rel="alternate" hreflang="..." href="..."> multilingual alternates.
	 *
	 * @return array{0:string[],1:string[]} [childSitemapUrls, pageUrls]
	 */
	public static function parseSitemapXml( string $xml ): array {
		$childSitemaps = array();
		$pageUrls      = array();

		if ( preg_match_all( '#<loc>\s*(?:<!\[CDATA\[)?\s*([^<\s\]]+)\s*(?:\]\]>)?\s*</loc>#i', $xml, $m ) ) {
			foreach ( $m[1] as $loc ) {
				$loc = esc_url_raw( html_entity_decode( trim( $loc ), ENT_QUOTES, 'UTF-8' ) );
				if ( '' === $loc ) {
					continue;
				}
				if ( 1 === preg_match( '#\.xml($|\?)#i', $loc ) ) {
					$childSitemaps[] = $loc;
				} else {
					$pageUrls[] = $loc;
				}
			}
		}

		// Multilingual <xhtml:link rel="alternate" hreflang="..." href="..."> (TranslatePress SEO Pack).
		if ( preg_match_all( '#<xhtml:link\b[^>]*\brel=["\']alternate["\'][^>]*>#i', $xml, $lm ) ) {
			foreach ( $lm[0] as $tag ) {
				if ( preg_match( '#\bhref=["\']([^"\']+)["\']#i', $tag, $hm ) ) {
					$href = esc_url_raw( html_entity_decode( trim( $hm[1] ), ENT_QUOTES, 'UTF-8' ) );
					if ( '' !== $href && 1 !== preg_match( '#\.xml($|\?)#i', $href ) ) {
						$pageUrls[] = $href;
					}
				}
			}
		}

		return array(
			array_values( array_unique( $childSitemaps ) ),
			array_values( array_unique( $pageUrls ) ),
		);
	}

	/**
	 * Strictly allow ONLY the site's own http(s) URLs.
	 * Permits non-80/443 ports and loopback hosts ONLY when home_url() itself
	 * configures that exact host and port. Always rejects RFC1918/link-local IPs.
	 */
	public static function isOwnUrl( string $url ): bool {
		if ( '' === $url || false !== strpos( $url, '\\' ) ) {
			return false;
		}

		$parts = wp_parse_url( $url );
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
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return false;
		}

		$homeParts = wp_parse_url( Dropin::canonicalHomeUrl( '/' ) );
		if ( ! is_array( $homeParts ) ) {
			return false;
		}

		$host = strtolower( (string) ( $parts['host'] ?? '' ) );
		$home = strtolower( (string) ( $homeParts['host'] ?? '' ) );

		if ( '' === $host || '' === $home || $host !== $home ) {
			return false;
		}

		$port     = isset( $parts['port'] ) ? (int) $parts['port'] : null;
		$homePort = isset( $homeParts['port'] ) ? (int) $homeParts['port'] : null;
		if ( null === $homePort ) {
			if ( null !== $port && ! in_array( $port, array( 80, 443 ), true ) ) {
				return false;
			}
		} elseif ( $port !== $homePort ) {
			return false;
		}

		if ( 1 === preg_match( '/^(10\.|192\.168\.|169\.254\.|172\.(1[6-9]|2[0-9]|3[01])\.)/', $host ) ) {
			return false;
		}

		return true;
	}
}
