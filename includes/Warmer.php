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

	const CRON_HOOK        = 'feathercache_warmer_tick';
	const CRON_NOW         = 'feathercache_warmer_now';
	const CRON_CONT        = 'feathercache_warmer_continue';
	const TIME_BUDGET      = 20; // seconds per web-cron slice.
	const MAX_CHILD_MAPS   = 100;
	const MAX_RETRIES      = 2;
	const DEFAULT_BATCH    = 3;
	const QUEUE_FILE       = 'warmer-queue.json';
	const PRIORITY_FILE    = 'warmer-priority.json';
	const DESKTOP_UA       = 'EvolutionCache-Warmer/2.0 (Desktop)';
	const MOBILE_UA        = 'Mozilla/5.0 (Linux; Android 11; moto g power) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Mobile Safari/537.36 EvolutionCache-Warmer/2.0';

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
	 * Hourly scheduled entry: strictly honors warmer_enabled setting.
	 */
	public static function runScheduled(): void {
		$sett = Options::all();
		if ( empty( $sett['warmer_enabled'] ) || empty( $sett['page_cache'] ) ) {
			return;
		}
		self::run( 0, false, false );
	}

	/**
	 * Manual/REST single-event entry: accepts optional $limit & $reset without mutating DB.
	 * Falls back to 100 when saved warmer_limit is 0 so manual warming always runs.
	 *
	 * @param int  $limit
	 * @param bool $reset
	 */
	public static function runManual( $limit = 0, $reset = true ): void {
		$effLimit = absint( $limit );
		if ( 0 === $effLimit ) {
			$saved    = (int) Options::all()['warmer_limit'];
			$effLimit = $saved > 0 ? $saved : 100;
		}
		self::run( $effLimit, (bool) $reset, false );
	}

	/**
	 * Continuation tick to resume an unfinished cursor slice.
	 */
	public static function runContinue(): void {
		self::run( 0, false, true );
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
	}

	/**
	 * Read current warmer cursor status for Admin UI & REST /warmer.
	 *
	 * @return array<string,mixed>
	 */
	public static function status(): array {
		$file = CacheStore::root() . self::QUEUE_FILE;
		$base = array(
			'running'    => false,
			'total'      => 0,
			'cursor'     => 0,
			'done'       => 0,
			'skipped'    => 0,
			'failed'     => 0,
			'started_at' => 0,
			'updated_at' => 0,
			'last_warm'  => (int) get_option( 'feathercache_last_warm', 0 ),
		);
		if ( ! is_readable( $file ) ) {
			return $base;
		}
		$q = json_decode( (string) @file_get_contents( $file ), true );
		if ( ! is_array( $q ) ) {
			return $base;
		}
		$total     = (int) ( $q['total'] ?? 0 );
		$done      = (int) ( $q['done'] ?? 0 );
		$skipped   = (int) ( $q['skipped'] ?? 0 );
		$failed    = (int) ( $q['failed'] ?? 0 );
		$completed = $done + $skipped + $failed;
		return array(
			'running'    => ! empty( $q['running'] ) && ( time() - (int) ( $q['updated_at'] ?? 0 ) ) < 180,
			'total'      => $total,
			'cursor'     => $total > 0 ? min( $completed, $total ) : 0,
			'done'       => $done,
			'skipped'    => $skipped,
			'failed'     => $failed,
			'started_at' => (int) ( $q['started_at'] ?? 0 ),
			'updated_at' => (int) ( $q['updated_at'] ?? 0 ),
			'last_warm'  => (int) get_option( 'feathercache_last_warm', 0 ),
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
		$isCli = defined( 'WP_CLI' ) && WP_CLI;
		if ( ! $isContinue ) {
			if ( 0 === $limit ) {
				$sett  = Options::all();
				$limit = $isCli ? 200 : (int) $sett['warmer_limit'];
			}
			if ( $limit <= 0 ) {
				return self::status();
			}
		}

		$lock = CacheStore::acquireLock( 'warmer', 90 );
		if ( null === $lock ) {
			return self::status(); // Another warmer is already running.
		}

		try {
			$sett       = Options::all();
			$ttl        = max( 300, (int) $sett['cache_ttl'] );
			$gen        = Dropin::currentGeneration();
			$dualMobile = ! empty( $sett['mobile_cache'] );
			$budget     = ( null !== $budgetOverride ) ? max( 0, $budgetOverride ) : ( $isCli ? 0 : self::TIME_BUDGET );
			$queueFile  = CacheStore::root() . self::QUEUE_FILE;

			$queue = null;
			if ( ! $reset && is_readable( $queueFile ) ) {
				$dec = json_decode( (string) @file_get_contents( $queueFile ), true );
				if ( is_array( $dec ) && isset( $dec['items'], $dec['cursor'] ) && is_array( $dec['items'] )
					&& (int) $dec['cursor'] < count( $dec['items'] ) ) {
					$queue = $dec;
				}
			}

			if ( null === $queue ) {
				if ( $isContinue ) {
					return self::status(); // Queue already finished.
				}
				$urls  = self::collectUrls( $limit );
				$items = array();
				foreach ( $urls as $u ) {
					$items[] = array( 'u' => $u, 'm' => false, 'r' => 0 );
					if ( $dualMobile ) {
						$items[] = array( 'u' => $u, 'm' => true, 'r' => 0 );
					}
				}
				$queue = array(
					'items'      => $items,
					'cursor'     => 0,
					'total'      => count( $items ),
					'done'       => 0,
					'skipped'    => 0,
					'failed'     => 0,
					'started_at' => time(),
					'updated_at' => time(),
					'running'    => true,
				);
			} else {
				$queue['running']    = true;
				$queue['updated_at'] = time();
			}

			CacheStore::atomicWrite( $queueFile, (string) wp_json_encode( $queue ) );

			$start       = microtime( true );
			$concurrency = self::DEFAULT_BATCH;
			$timedOut    = false;

			while ( $queue['cursor'] < count( $queue['items'] ) ) {
				if ( $budget > 0 && ( microtime( true ) - $start ) >= $budget ) {
					$timedOut = true;
					break;
				}

				// Assemble next batch, skipping URLs whose disk cache is already fresh.
				$batch = array();
				while ( count( $batch ) < $concurrency && $queue['cursor'] < count( $queue['items'] ) ) {
					$item = $queue['items'][ $queue['cursor'] ];
					$queue['cursor']++;

					$u      = (string) ( $item['u'] ?? '' );
					$mobile = ! empty( $item['m'] );
					if ( ! self::isOwnUrl( $u ) ) {
						continue;
					}

					if ( self::isAlreadyFresh( $u, $mobile, $ttl, $gen ) ) {
						$queue['skipped']++;
						continue;
					}
					$batch[] = $item;
				}

				if ( empty( $batch ) ) {
					continue;
				}

				$t0      = microtime( true );
				$results = self::fetchBatch( $batch );
				$elapsed = microtime( true ) - $t0;

				$throttled = false;
				foreach ( $batch as $idx => $item ) {
					$code = (int) ( $results[ $idx ] ?? 0 );
					if ( $code >= 200 && $code < 400 ) {
						$queue['done']++;
					} else {
						if ( 429 === $code || 503 === $code ) {
							$throttled = true;
						}
						$retries = (int) ( $item['r'] ?? 0 );
						if ( $retries < self::MAX_RETRIES ) {
							$item['r']        = $retries + 1;
							$queue['items'][] = $item;
						} else {
							$queue['failed']++;
						}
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
				CacheStore::atomicWrite( $queueFile, (string) wp_json_encode( $queue ) );
			}

			$queue['running']    = $timedOut;
			$queue['updated_at'] = time();
			CacheStore::atomicWrite( $queueFile, (string) wp_json_encode( $queue ) );

			if ( $timedOut && function_exists( 'wp_schedule_single_event' ) ) {
				if ( ! function_exists( 'wp_next_scheduled' ) || ! wp_next_scheduled( self::CRON_CONT ) ) {
					wp_schedule_single_event( time() + 15, self::CRON_CONT );
				}
			} else {
				update_option( 'feathercache_last_warm', time(), false );
			}

			return self::status();
		} finally {
			CacheStore::releaseLock( $lock );
		}
	}

	/**
	 * Check disk .meta.json directly so already-fresh URLs consume 0 HTTP requests.
	 */
	private static function isAlreadyFresh( string $url, bool $mobile, int $ttl, int $gen ): bool {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return false;
		}
		$scheme = strtolower( (string) ( $parts['scheme'] ?? 'https' ) );
		$host   = strtolower( (string) $parts['host'] );
		$path   = isset( $parts['path'] ) && '' !== $parts['path'] ? (string) $parts['path'] : '/';
		$query  = isset( $parts['query'] ) ? (string) $parts['query'] : '';
		$key    = $scheme . '://' . $host . $path . ( '' !== $query ? '?' . $query : '' );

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
	 * Fetch a small batch of own-site URLs with SSRF protection.
	 * Uses WP core Requests::request_multiple for concurrency when batch > 1.
	 *
	 * @param array<int,array<string,mixed>> $batch
	 * @return array<int,int> HTTP status codes indexed by batch position.
	 */
	private static function fetchBatch( array $batch ): array {
		$codes = array();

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
	}

	/**
	 * Priority purged URLs + Homepages (all languages) + Sitemap URLs (incl. CDATA & hreflang).
	 *
	 * @return string[]
	 */
	public static function collectUrls( int $limit ): array {
		$urls = array();

		// 1. Drain priority queue (recently purged URLs warm first).
		$prioFile = CacheStore::root() . self::PRIORITY_FILE;
		if ( is_readable( $prioFile ) ) {
			$prio = json_decode( (string) @file_get_contents( $prioFile ), true );
			@unlink( $prioFile );
			if ( is_array( $prio ) ) {
				foreach ( $prio as $u ) {
					if ( is_string( $u ) && self::isOwnUrl( $u ) ) {
						$urls[] = $u;
					}
				}
			}
		}

		// 2. Homepage + all TranslatePress language homepages.
		$urls[] = home_url( '/' );
		foreach ( Dropin::detectLangPrefixes() as $slug ) {
			$urls[] = home_url( '/' . $slug . '/' );
		}

		// 3. Discover sitemaps (Rank Math / Yoast / WP Core / TranslatePress SEO Pack).
		$candidates = array(
			home_url( '/sitemap_index.xml' ),
			home_url( '/wp-sitemap.xml' ),
			home_url( '/sitemap.xml' ),
		);
		$httpFn = function_exists( 'wp_safe_remote_get' ) ? 'wp_safe_remote_get' : 'wp_remote_get';

		foreach ( $candidates as $indexUrl ) {
			if ( ! self::isOwnUrl( $indexUrl ) ) {
				continue;
			}
			if ( ! function_exists( $httpFn ) ) {
				break;
			}
			$res = $httpFn( $indexUrl, array( 'timeout' => 5, 'redirection' => 0, 'sslverify' => true ) );
			if ( ( function_exists( 'is_wp_error' ) && is_wp_error( $res ) )
				|| 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
				continue;
			}

			$xml = (string) wp_remote_retrieve_body( $res );
			list( $childMaps, $pageUrls ) = self::parseSitemapXml( $xml );

			foreach ( array_slice( $childMaps, 0, self::MAX_CHILD_MAPS ) as $child ) {
				if ( count( $pageUrls ) >= $limit * 3 ) {
					break;
				}
				if ( ! self::isOwnUrl( $child ) ) {
					continue;
				}
				$cres = $httpFn( $child, array( 'timeout' => 5, 'redirection' => 0, 'sslverify' => true ) );
				if ( ( function_exists( 'is_wp_error' ) && is_wp_error( $cres ) )
					|| 200 !== (int) wp_remote_retrieve_response_code( $cres ) ) {
					continue;
				}
				list( , $childPages ) = self::parseSitemapXml( (string) wp_remote_retrieve_body( $cres ) );
				$pageUrls             = array_merge( $pageUrls, $childPages );
			}

			if ( ! empty( $pageUrls ) ) {
				$urls = array_merge( $urls, $pageUrls );
				break;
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
			$path = (string) wp_parse_url( $url, PHP_URL_PATH );
			$path = '' !== $path ? $path : '/';
			if ( KeyNormalizer::isHardExcludedPath( $path ) || KeyNormalizer::isPathExcluded( $path, $excludes ) ) {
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
	 * Strictly allow ONLY the site's own http(s) URLs on ports 80/443.
	 * Rejects foreign hosts, non-http schemes, non-standard ports, and loopback/private IPs.
	 */
	public static function isOwnUrl( string $url ): bool {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return false;
		}

		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return false;
		}

		$host = strtolower( (string) ( $parts['host'] ?? '' ) );
		$home = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

		if ( '' === $host || '' === $home || $host !== $home ) {
			return false;
		}

		$port = $parts['port'] ?? null;
		if ( null !== $port && ! in_array( (int) $port, array( 80, 443 ), true ) ) {
			return false;
		}

		if ( 1 === preg_match( '/^(localhost|127\.|10\.|192\.168\.|169\.254\.|172\.(1[6-9]|2[0-9]|3[01])\.|\[?::1\]?$)/', $host ) ) {
			return false;
		}

		return true;
	}
}
