<?php
/**
 * Asynchronous multi-breakpoint WebP/AVIF image transcoding queue and cached
 * dimension registry.
 *
 * Key v2.1.2 invariants:
 *  - ZERO synchronous image transcoding during live HTML ob_start() requests
 *    (O(1) file_exists() lookup only; cold cache TTFB never blocks on GD/Imagick).
 *  - Zero-SQL proactive uploads/ media scanner with persisted cursor & 1h TTL.
 *  - Autonomous self-driving tick() with 30s HMAC-signed non-blocking loopback
 *    chaining (15m -> 1h -> 6h failure cooldown) + zero-TTFB post-response slice.
 *  - Real 4x4 magic-byte format capability self-test (defeats broken shared-host
 *    PHP builds where function_exists('imageavif') is true without libavif).
 *  - OOM protection: estimates decoded RGBA RAM (w * h * 5) and skips any source
 *    exceeding 60% of available PHP memory_limit.
 *  - Retry cap: blacklists failing source images after 2 failed attempts.
 *  - Cached intrinsic dimensions for both raster images (getimagesize) and local
 *    SVGs (viewBox/width/height).
 *
 * @package FeatherCache
 */

namespace FeatherCache\Opt;

use FeatherCache\CacheStore;
use FeatherCache\Dropin;
use FeatherCache\KeyNormalizer;
use FeatherCache\Options;
use FeatherCache\PurgeIndex;
use FeatherCache\Warmer;

defined( 'ABSPATH' ) || exit;

final class ImageQueue {

	/** Responsive breakpoints generated asynchronously (768w covers Moto G Power 412x1.75=721px cleanly). */
	const BREAKPOINTS = array( 384, 480, 768, 1024 );

	/** Encoding quality targets (AVIF q45 ~= WebP q78 perceptual quality at ~half the bytes). */
	const WEBP_QUALITY = 78;
	const AVIF_QUALITY = 45;

	/** Variant cache version suffix so quality/breakpoint upgrades rebuild cleanly. */
	const VARIANT_SIG = 'v2q45';

	/** Cron hook name for background image processing. */
	const CRON_HOOK = 'evolutioncache_image_queue';

	/** Max images processed per default legacy background batch. */
	const BATCH_MAX_ITEMS = 5;

	/** Max wall-clock seconds per default legacy background batch. */
	const BATCH_MAX_SECONDS = 8.0;

	/** Max queued items persisted in .img-queue.json at once. */
	const QUEUE_MAX_ITEMS = 2500;

	/** Hard upper bound on files walked in uploads/ so huge sites never stall. */
	const SCAN_MAX_FILES_CAP = 4000;

	/** Minimum seconds between completed full uploads/ directory scans unless forced (6h). */
	const SCAN_TTL_SECONDS = 21600;

	/** Max attempts before blacklisting a problematic image. */
	const MAX_ATTEMPTS = 2;

	/** @var array<string,array{w:int,h:int}>|null In-memory dimension cache for current request. */
	private static $dimCache = null;

	/** @var bool Whether dimension cache has unsaved entries. */
	private static $dimDirty = false;

	/** @var array{webp:bool,avif:bool}|null Cached real codec capability probe. */
	private static $caps = null;

	/** @var array{done:array<string,mixed>,blacklist:array<string,int>}|null Per-request queue completion cache. */
	private static $queueMetaCache = null;

	/** @var bool Prevent duplicate cron hook registration. */
	private static $booted = false;

	/** @var bool Request-lifetime guard so a request that already ran a slice skips shutdown slice. */
	private static $ranSliceInRequest = false;

	/** @var bool Re-entrancy guard for tick(). */
	private static $inTick = false;

	/** @var bool True while this PHP process actively holds locks/img-queue.lock. */
	private static $holdingBatchLock = false;

	/** @var bool Whether the most recent processBatch() call skipped due to lock contention. */
	private static $lastBatchLockBusy = false;

	/** @var array{key:string,baseDir:string,baseNorm:string,baseUrl:string}|null Per-request uploads location cache. */
	private static $uploadsLocCache = null;

	/**
	 * Register WP-Cron handler for background batch transcoding.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;
		if ( function_exists( 'add_action' ) ) {
			add_action( self::CRON_HOOK, array( __CLASS__, 'runCronBatch' ) );
		}
	}

	/**
	 * WP-Cron entry point: runs proactive uploads/ discovery + 15-item slice.
	 */
	public static function runCronBatch(): void {
		try {
			self::tick( 15, 15.0, true );
		} catch ( \Throwable $e ) { // phpcs:ignore
			// Fail-open: never break WP-Cron execution.
		}
	}

	/**
	 * Schedule a near-immediate WP-Cron continuation event if none is queued.
	 */
	public static function scheduleAutoTick(): void {
		try {
			if ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_single_event' ) ) {
				if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
					wp_schedule_single_event( time() + 5, self::CRON_HOOK );
				}
			}
		} catch ( \Throwable $e ) { // phpcs:ignore
			// Fail-open.
		}
	}

	/**
	 * Reset in-memory caches (called on CacheStore::flush(true) and tests).
	 */
	public static function resetRuntimeCache(): void {
		self::$dimCache          = null;
		self::$dimDirty          = false;
		self::$queueMetaCache    = null;
		self::$ranSliceInRequest = false;
		self::$inTick            = false;
		self::$lastBatchLockBusy = false;
		self::$uploadsLocCache   = null;
	}

	/**
	 * Telemetry summary for Admin UI Bento card and REST /status, /warmer, /images/tick.
	 *
	 * @return array{webp:bool,avif:bool,queued:int,done:int,blacklisted:int,dims_cached:int,running:bool,scan_complete:bool,total:int,pct:int}
	 */
	public static function status(): array {
		try {
			$q            = self::readJsonFile( self::queueFile() );
			$dims         = is_array( self::$dimCache ) ? self::$dimCache : self::readJsonFile( self::dimsFile() );
			$webp         = self::supportsFormat( 'webp' );
			$avif         = self::supportsFormat( 'avif' );
			$queued       = ( isset( $q['items'] ) && is_array( $q['items'] ) ) ? count( $q['items'] ) : 0;
			$done         = ( isset( $q['done'] ) && is_array( $q['done'] ) ) ? count( $q['done'] ) : 0;
			$blacklisted  = ( isset( $q['blacklist'] ) && is_array( $q['blacklist'] ) ) ? count( $q['blacklist'] ) : 0;
			$inflightTil  = isset( $q['loopback_inflight_until'] ) ? (int) $q['loopback_inflight_until'] : 0;
			$running      = self::isBatchLockHeld() || ( $queued > 0 && $inflightTil > time() );
			$scanComplete = ! empty( $q['scan_complete'] ) || ! self::isImageOptEnabled();
			$total        = $done + $queued;
			$pct          = $total > 0
				? min( 100, max( 0, (int) round( ( $done / $total ) * 100 ) ) )
				: ( $scanComplete ? 100 : 0 );

			return array(
				'webp'          => $webp,
				'avif'          => $avif,
				'queued'        => $queued,
				'done'          => $done,
				'blacklisted'   => $blacklisted,
				'dims_cached'   => count( $dims ),
				'running'       => $running,
				'scan_complete' => $scanComplete,
				'total'         => $total,
				'pct'           => $pct,
			);
		} catch ( \Throwable $e ) { // phpcs:ignore
			return array(
				'webp'          => false,
				'avif'          => false,
				'queued'        => 0,
				'done'          => 0,
				'blacklisted'   => 0,
				'dims_cached'   => 0,
				'running'       => false,
				'scan_complete' => true,
				'total'         => 0,
				'pct'           => 0,
			);
		}
	}

	/**
	 * Real 4x4 magic-byte probe for WebP / AVIF encoding support.
	 * Result is cached on disk in cache root .img-caps.json so it runs once per PHP/GD setup.
	 */
	public static function supportsFormat( string $format ): bool {
		$format = strtolower( $format );
		if ( 'webp' !== $format && 'avif' !== $format ) {
			return false;
		}
		if ( null === self::$caps ) {
			self::$caps = self::loadOrProbeCapabilities();
		}
		return ! empty( self::$caps[ $format ] );
	}

	/**
	 * Retrieve cached intrinsic pixel dimensions for a local raster or SVG file.
	 *
	 * @return array{w:int,h:int}|null
	 */
	public static function getDimensions( string $path ): ?array {
		if ( '' === $path || ! is_file( $path ) || ! is_readable( $path ) ) {
			return null;
		}

		$mtime = (string) @filemtime( $path );
		$key   = hash( 'sha256', $path . '|' . $mtime );

		if ( null === self::$dimCache ) {
			self::$dimCache = self::readJsonFile( self::dimsFile() );
		}
		if ( isset( self::$dimCache[ $key ]['w'], self::$dimCache[ $key ]['h'] ) ) {
			$w = (int) self::$dimCache[ $key ]['w'];
			$h = (int) self::$dimCache[ $key ]['h'];
			return ( $w > 0 && $h > 0 ) ? array( 'w' => $w, 'h' => $h ) : null;
		}

		$dims = null;
		$ext  = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );
		if ( 'svg' === $ext || 'svgz' === $ext ) {
			$dims = self::parseSvgDimensions( $path );
		} else {
			$info = @getimagesize( $path );
			if ( is_array( $info ) && ! empty( $info[0] ) && ! empty( $info[1] ) ) {
				$dims = array(
					'w' => (int) $info[0],
					'h' => (int) $info[1],
				);
			}
		}

		if ( null !== $dims ) {
			// Cap stored map size so the JSON index stays tiny (<100KB).
			if ( count( self::$dimCache ) > 2000 ) {
				self::$dimCache = array_slice( self::$dimCache, -1000, null, true );
			}
			self::$dimCache[ $key ] = $dims;
			self::$dimDirty         = true;
		}

		return $dims;
	}

	/**
	 * Flush any newly discovered image dimensions to disk once per request.
	 */
	public static function flushDimensionCache(): void {
		if ( ! self::$dimDirty || ! is_array( self::$dimCache ) ) {
			return;
		}
		self::$dimDirty = false;
		self::writeJsonFile( self::dimsFile(), self::$dimCache );
	}

	/**
	 * O(1) lookup of already-generated multi-breakpoint AVIF/WebP variants.
	 * NEVER transcodes synchronously during page rendering.
	 *
	 * @return array{avif:array<int,string>,webp:array<int,string>,missing:bool}
	 */
	public static function lookupVariants( string $srcUrl, string $localPath, int $origWidth, bool $multiBreakpoint = true ): array {
		$out = array(
			'avif'    => array(),
			'webp'    => array(),
			'missing' => false,
		);

		$size = @filesize( $localPath );
		if ( false === $size || $size < 4096 ) {
			return $out; // Tiny icons (<4KB) are not worth transcoding.
		}

		$mtime  = (string) @filemtime( $localPath );
		$id     = self::canonicalVariantId( $srcUrl, $localPath, (int) $size, $mtime );
		$prefix = 'img-' . $id;

		$widths   = self::targetWidths( $origWidth, $multiBreakpoint );
		$wantAvif = self::supportsFormat( 'avif' );
		$wantWebp = self::supportsFormat( 'webp' );

		if ( ! $wantAvif && ! $wantWebp ) {
			return $out;
		}

		$ext = strtolower( (string) pathinfo( $localPath, PATHINFO_EXTENSION ) );

		foreach ( $widths as $w ) {
			if ( $wantAvif ) {
				$fname = $prefix . '-' . $w . 'w.avif';
				$found = self::findExistingAssetUrl( $fname );
				if ( null !== $found ) {
					$out['avif'][ $w ] = $found;
				} else {
					$out['missing'] = true;
				}
			}
			if ( $wantWebp && ! ( 'webp' === $ext && $w >= $origWidth ) ) {
				$fname = $prefix . '-' . $w . 'w.webp';
				$found = self::findExistingAssetUrl( $fname );
				if ( null !== $found ) {
					$out['webp'][ $w ] = $found;
				} else {
					$out['missing'] = true;
				}
			}
		}

		// Prevent infinite re-enqueue when an item already finished for this breakpoint mode or was blacklisted.
		if ( $out['missing'] && self::isFinishedOrBlacklisted( $id, $multiBreakpoint ) ) {
			$out['missing'] = false;
		}

		return $out;
	}

	/**
	 * Enqueue a local image for asynchronous background multi-breakpoint conversion.
	 * Guarded by short-held flock on locks/img-queue-io.lock to prevent lost-update races.
	 */
	public static function enqueue( string $srcUrl, string $localPath, string $pageUrl = '', bool $multiBreakpoint = true ): void {
		$size = @filesize( $localPath );
		if ( false === $size || $size < 4096 ) {
			return;
		}
		$ext = strtolower( (string) pathinfo( $localPath, PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, array( 'jpg', 'jpeg', 'png', 'webp' ), true ) ) {
			return;
		}

		$mtime = (string) @filemtime( $localPath );
		$id    = self::canonicalVariantId( $srcUrl, $localPath, (int) $size, $mtime );

		// Fast path: already settled for this breakpoint mode in this request.
		if ( self::isFinishedOrBlacklisted( $id, $multiBreakpoint ) ) {
			return;
		}

		$scheduled = false;
		$ioLock    = self::acquireIoLock();
		try {
			$queue      = self::readJsonFile( self::queueFile() );
			$doneMap    = ( isset( $queue['done'] ) && is_array( $queue['done'] ) ) ? $queue['done'] : array();
			$blackMap   = ( isset( $queue['blacklist'] ) && is_array( $queue['blacklist'] ) ) ? $queue['blacklist'] : array();
			$isDoneMode = isset( $doneMap[ $id ] ) && ( ! $multiBreakpoint || 's' !== $doneMap[ $id ] );
			if ( isset( $blackMap[ $id ] ) || $isDoneMode ) {
				self::$queueMetaCache = array(
					'done'      => $doneMap,
					'blacklist' => $blackMap,
				);
				return;
			}

			if ( ! isset( $queue['items'] ) || ! is_array( $queue['items'] ) ) {
				$queue['items'] = array();
			}

			if ( isset( $queue['items'][ $id ] ) ) {
				$changed = false;
				if ( '' !== $pageUrl && ! in_array( $pageUrl, $queue['items'][ $id ]['pages'], true ) && count( $queue['items'][ $id ]['pages'] ) < 10 ) {
					$queue['items'][ $id ]['pages'][] = $pageUrl;
					$changed                          = true;
				}
				if ( $multiBreakpoint && empty( $queue['items'][ $id ]['multi'] ) ) {
					$queue['items'][ $id ]['multi'] = true;
					$changed                        = true;
				}
				if ( $changed ) {
					self::writeJsonFile( self::queueFile(), $queue );
				}
				return;
			}

			// Bound queue size on large sites.
			if ( count( $queue['items'] ) >= self::QUEUE_MAX_ITEMS ) {
				return;
			}

			$queue['items'][ $id ] = array(
				'src'      => $srcUrl,
				'path'     => $localPath,
				'size'     => (int) $size,
				'mtime'    => $mtime,
				'attempts' => 0,
				'multi'    => $multiBreakpoint,
				'pages'    => '' !== $pageUrl ? array( $pageUrl ) : array(),
			);

			self::writeJsonFile( self::queueFile(), $queue );
			$scheduled = true;
		} finally {
			self::releaseLockHandle( $ioLock );
		}

		if ( $scheduled ) {
			self::scheduleAutoTick();
		}
	}

	/**
	 * Zero-SQL proactive media scanner: walks uploads/ safely (no symlinks, no dotfiles,
	 * no cache dirs), skips tiny WP square thumbnails (100x100/150x150/300x300), and
	 * enqueues content images >= 4KB using a persisted cursor in .img-queue.json.
	 *
	 * @return array{scanned:int,enqueued:int,scan_complete:bool}
	 */
	public static function discoverUploads( int $maxScanFiles = 600, int $maxEnqueue = 250, bool $force = false ): array {
		$out = array(
			'scanned'       => 0,
			'enqueued'      => 0,
			'scan_complete' => false,
		);

		try {
			$maxScanFiles = max( 1, min( self::SCAN_MAX_FILES_CAP, $maxScanFiles ) );
			$maxEnqueue   = max( 1, min( self::QUEUE_MAX_ITEMS, $maxEnqueue ) );

			$qSnap        = self::readJsonFile( self::queueFile() );
			$scanComplete = ! empty( $qSnap['scan_complete'] );
			$lastScanAt   = isset( $qSnap['last_scan_at'] ) ? (int) $qSnap['last_scan_at'] : 0;
			$now          = time();

			if ( $scanComplete && ! $force && $lastScanAt > 0 && ( $now - $lastScanAt ) < self::SCAN_TTL_SECONDS ) {
				$out['scan_complete'] = true;
				return $out;
			}

			$itemsSnap  = ( isset( $qSnap['items'] ) && is_array( $qSnap['items'] ) ) ? $qSnap['items'] : array();
			$doneSnap   = ( isset( $qSnap['done'] ) && is_array( $qSnap['done'] ) ) ? $qSnap['done'] : array();
			$blackSnap  = ( isset( $qSnap['blacklist'] ) && is_array( $qSnap['blacklist'] ) ) ? $qSnap['blacklist'] : array();
			$itemsCount = count( $itemsSnap );

			if ( ! $force && ! $scanComplete && $itemsCount >= self::QUEUE_MAX_ITEMS ) {
				return $out;
			}

			list( $baseDir, $baseUrl ) = self::resolveUploadsLocation();
			if ( '' === $baseDir || ! is_dir( $baseDir ) || ! is_readable( $baseDir ) ) {
				$ioLock = self::acquireIoLock();
				try {
					$queue                  = self::readJsonFile( self::queueFile() );
					$queue['scan_cursor']   = 0;
					$queue['scan_complete'] = true;
					$queue['last_scan_at']  = $now;
					self::writeJsonFile( self::queueFile(), $queue );
				} finally {
					self::releaseLockHandle( $ioLock );
				}
				$out['scan_complete'] = true;
				return $out;
			}

			$realBase = @realpath( $baseDir );
			$walkRoot = ( false !== $realBase && is_dir( $realBase ) ) ? $realBase : $baseDir;
			$baseNorm = rtrim( str_replace( '\\', '/', $walkRoot ), '/' );
			$basePref = $baseNorm . '/';

			$dirIter    = new \RecursiveDirectoryIterator( $walkRoot, \FilesystemIterator::SKIP_DOTS );
			$filterIter = new \RecursiveCallbackFilterIterator(
				$dirIter,
				function ( $current ): bool {
					if ( ! ( $current instanceof \SplFileInfo ) ) {
						return false;
					}
					if ( $current->isLink() ) {
						return false;
					}
					$name = $current->getFilename();
					if ( '' === $name || '.' === $name[0] ) {
						return false;
					}
					if ( $current->isDir() ) {
						$lower = strtolower( $name );
						if ( 'cache' === $lower || 'feathercache' === $lower ) {
							return false;
						}
						return true;
					}
					return $current->isFile();
				}
			);
			$iter = new \RecursiveIteratorIterator( $filterIter, \RecursiveIteratorIterator::LEAVES_ONLY );

			$relList = array();
			$walked  = 0;
			foreach ( $iter as $f ) {
				if ( $walked >= self::SCAN_MAX_FILES_CAP ) {
					break;
				}
				$walked++;

				$fname = $f->getFilename();
				$ext   = strtolower( (string) pathinfo( $fname, PATHINFO_EXTENSION ) );
				if ( ! in_array( $ext, array( 'jpg', 'jpeg', 'png', 'webp' ), true ) ) {
					continue;
				}
				if ( 1 === preg_match( '/-(?:100x100|150x150|300x300)\.(?:jpe?g|png|webp)$/i', $fname ) ) {
					continue;
				}

				$fullNorm = str_replace( '\\', '/', $f->getPathname() );
				if ( 0 !== strpos( $fullNorm, $basePref ) ) {
					continue;
				}
				$rel = substr( $fullNorm, strlen( $basePref ) );
				if ( '' === $rel || false !== strpos( $rel, '..' ) ) {
					continue;
				}
				$relList[] = $rel;
			}

			sort( $relList, SORT_STRING );

			$totalCandidates = count( $relList );
			$startCursor     = ( $force || $scanComplete ) ? 0 : max( 0, (int) ( $qSnap['scan_cursor'] ?? 0 ) );
			if ( $startCursor > $totalCandidates ) {
				$startCursor = 0;
			}

			$sett        = class_exists( '\\FeatherCache\\Options' ) ? Options::all() : array( 'img_resize' => 1 );
			$multi       = ! array_key_exists( 'img_resize', $sett ) || ! empty( $sett['img_resize'] );
			$toEnqueue   = array();
			$alreadyDone = array();
			$scanned     = 0;
			$idx         = $startCursor;

			while ( $idx < $totalCandidates && $scanned < $maxScanFiles ) {
				if ( count( $toEnqueue ) >= $maxEnqueue || ( $itemsCount + count( $toEnqueue ) ) >= self::QUEUE_MAX_ITEMS ) {
					break;
				}

				$rel = $relList[ $idx ];
				$idx++;
				$scanned++;

				$diskCandidate = $walkRoot . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $rel );
				$localPath     = @realpath( $diskCandidate );
				if ( false === $localPath || ! is_file( $localPath ) || ! is_readable( $localPath ) ) {
					continue;
				}

				$size = @filesize( $localPath );
				if ( false === $size || $size < 4096 ) {
					continue;
				}

				$mtime  = (string) @filemtime( $localPath );
				$srcUrl = rtrim( $baseUrl, '/' ) . '/' . self::encodeRelUrlPath( $rel );
				$id     = self::canonicalVariantId( $srcUrl, $localPath, (int) $size, $mtime );

				if ( isset( $blackSnap[ $id ] ) || isset( $itemsSnap[ $id ] ) || isset( $toEnqueue[ $id ] ) ) {
					continue;
				}
				if ( isset( $doneSnap[ $id ] ) && ( ! $multi || 's' !== $doneSnap[ $id ] ) ) {
					continue;
				}

				// Disk-truth guard: even if an older ID was evicted from $queue['done'] on huge libraries,
				// never re-enqueue files whose expected variants already exist on disk (kills infinite loops).
				$candDims = self::getDimensions( $localPath );
				if ( null !== $candDims && $candDims['w'] > 0 ) {
					$existingVars = self::lookupVariants( $srcUrl, $localPath, $candDims['w'], $multi );
					if ( ! $existingVars['missing'] && ( ! empty( $existingVars['avif'] ) || ! empty( $existingVars['webp'] ) ) ) {
						$alreadyDone[ $id ] = $multi ? 'm' : 's';
						continue;
					}
				}

				$toEnqueue[ $id ] = array(
					'src'      => $srcUrl,
					'path'     => $localPath,
					'size'     => (int) $size,
					'mtime'    => $mtime,
					'attempts' => 0,
					'multi'    => $multi,
					'pages'    => array(),
				);
			}

			self::flushDimensionCache();

			$reachedEnd     = ( $idx >= $totalCandidates );
			$actualEnqueued = 0;

			$ioLock = self::acquireIoLock();
			try {
				$queue = self::readJsonFile( self::queueFile() );
				if ( ! isset( $queue['items'] ) || ! is_array( $queue['items'] ) ) {
					$queue['items'] = array();
				}
				if ( ! isset( $queue['done'] ) || ! is_array( $queue['done'] ) ) {
					$queue['done'] = array();
				}
				$doneMap  = $queue['done'];
				$blackMap = ( isset( $queue['blacklist'] ) && is_array( $queue['blacklist'] ) ) ? $queue['blacklist'] : array();

				foreach ( $alreadyDone as $doneId => $modeFlag ) {
					$doneMap[ $doneId ] = $modeFlag;
				}
				if ( count( $doneMap ) > 20000 ) {
					$doneMap = array_slice( $doneMap, -15000, null, true );
				}
				$queue['done'] = $doneMap;

				foreach ( $toEnqueue as $id => $entry ) {
					if ( count( $queue['items'] ) >= self::QUEUE_MAX_ITEMS ) {
						$reachedEnd = false;
						break;
					}
					if ( isset( $blackMap[ $id ] ) || isset( $queue['items'][ $id ] ) ) {
						continue;
					}
					if ( isset( $doneMap[ $id ] ) && ( ! $multi || 's' !== $doneMap[ $id ] ) ) {
						continue;
					}
					$queue['items'][ $id ] = $entry;
					$actualEnqueued++;
				}

				$queue['scan_cursor']   = $idx;
				$queue['scan_complete'] = $reachedEnd;
				if ( $reachedEnd ) {
					$queue['last_scan_at'] = time();
				}

				self::$queueMetaCache = array(
					'done'      => $doneMap,
					'blacklist' => $blackMap,
				);
				self::writeJsonFile( self::queueFile(), $queue );
			} finally {
				self::releaseLockHandle( $ioLock );
			}

			$out['scanned']       = $scanned;
			$out['enqueued']      = $actualEnqueued;
			$out['scan_complete'] = $reachedEnd;
			return $out;
		} catch ( \Throwable $e ) { // phpcs:ignore
			return $out;
		}
	}

	/**
	 * Fast check whether proactive scan or queued image transcoding work remains.
	 */
	public static function hasPendingWork(): bool {
		try {
			if ( ! self::isImageOptEnabled() ) {
				return false;
			}
			$q = self::readJsonFile( self::queueFile() );
			if ( ! empty( $q['items'] ) && is_array( $q['items'] ) ) {
				return true;
			}
			return empty( $q['scan_complete'] );
		} catch ( \Throwable $e ) { // phpcs:ignore
			return false;
		}
	}

	/**
	 * Autonomous self-driving image transcoding slice:
	 *  1. Proactively discovers uploads/ when queue is low (<60) or scan is incomplete.
	 *  2. Processes up to $maxItems / $maxSeconds.
	 *  3. Self-chains via WP-Cron + non-blocking signed loopback POST if work remains.
	 *
	 * @return array{webp:bool,avif:bool,queued:int,done:int,blacklisted:int,dims_cached:int,running:bool,scan_complete:bool,total:int,pct:int}
	 */
	public static function tick( int $maxItems = 12, float $maxSeconds = 12.0, bool $autoDiscover = true ): array {
		self::$ranSliceInRequest = true;

		if ( self::$inTick ) {
			return self::status();
		}
		if ( ! self::isImageOptEnabled() ) {
			return self::status();
		}

		self::$inTick = true;
		try {
			self::acknowledgeLoopbackArrival();

			if ( $autoDiscover ) {
				$qSnap  = self::readJsonFile( self::queueFile() );
				$queued = ( isset( $qSnap['items'] ) && is_array( $qSnap['items'] ) ) ? count( $qSnap['items'] ) : 0;
				if ( $queued < 60 || empty( $qSnap['scan_complete'] ) ) {
					self::discoverUploads( 600, 250, false );
				}
			}

			self::processBatch( max( 1, $maxItems ), max( 0.5, $maxSeconds ) );

			if ( ! self::$lastBatchLockBusy && self::hasPendingWork() ) {
				self::scheduleAutoTick();
				self::dispatchSignedLoopbackTick();
			}
		} catch ( \Throwable $e ) { // phpcs:ignore
			// Fail-open.
		} finally {
			self::$inTick = false;
		}

		return self::status();
	}

	/**
	 * Validate 30-second HMAC-SHA256 loopback signature for POST /evolutioncache/v1/images/tick.
	 */
	public static function verifySignedLoopback( string $ts, string $sig ): bool {
		try {
			$ts  = trim( $ts );
			$sig = trim( $sig );
			if ( '' === $ts || '' === $sig || ! ctype_digit( $ts ) ) {
				return false;
			}
			if ( abs( time() - (int) $ts ) > 30 ) {
				return false;
			}
			$secret = self::loopbackSecret();
			if ( '' === $secret ) {
				return false;
			}
			$expected = hash_hmac( 'sha256', $ts . '|images_tick', $secret );
			return hash_equals( $expected, $sig );
		} catch ( \Throwable $e ) { // phpcs:ignore
			return false;
		}
	}

	/**
	 * Fire a non-blocking (0.01s) HMAC-signed loopback POST to /evolutioncache/v1/images/tick
	 * with 15s inflight dedupe and 15m -> 1h -> 6h failure cooldown.
	 */
	public static function dispatchSignedLoopbackTick(): bool {
		try {
			if ( 'cli-server' === PHP_SAPI ) {
				return false;
			}

			$secret = self::loopbackSecret();
			if ( '' === $secret ) {
				return false;
			}

			$tickUrl = self::resolveImagesTickUrl();
			if ( '' === $tickUrl || ! self::isAllowedLoopbackUrl( $tickUrl ) ) {
				return false;
			}

			$httpPost = function_exists( 'wp_safe_remote_post' )
				? 'wp_safe_remote_post'
				: ( function_exists( 'wp_remote_post' ) ? 'wp_remote_post' : '' );
			if ( '' === $httpPost ) {
				return false;
			}

			$now   = time();
			$qPeek = self::readJsonFile( self::queueFile() );
			if ( (int) ( $qPeek['img_loopback_blocked_until'] ?? 0 ) > $now
				|| (int) ( $qPeek['backoff_until'] ?? 0 ) > $now
				|| (int) ( $qPeek['loopback_inflight_until'] ?? 0 ) > $now
			) {
				return false;
			}

			$canSend = false;
			$ioLock  = self::acquireIoLock();
			try {
				$cur = self::readJsonFile( self::queueFile() );
				if ( (int) ( $cur['img_loopback_blocked_until'] ?? 0 ) > $now
					|| (int) ( $cur['backoff_until'] ?? 0 ) > $now
					|| (int) ( $cur['loopback_inflight_until'] ?? 0 ) > $now
				) {
					$canSend = false;
				} elseif ( (int) ( $cur['loopback_dispatched_at'] ?? 0 ) > 0 ) {
					// Previous non-blocking loopback never reached tick() within the 15s window (e.g. WAF 403 drop).
					$failures                    = (int) ( $cur['consecutive_failures'] ?? 0 ) + 1;
					$cur['consecutive_failures'] = $failures;
					if ( $failures >= 2 ) {
						$strikes                           = (int) ( $cur['loopback_block_strikes'] ?? 0 ) + 1;
						$cur['loopback_block_strikes']     = $strikes;
						$cur['img_loopback_blocked_until'] = $now + self::nextLoopbackCooldown( $strikes );
						$cur['loopback_dispatched_at']     = 0;
						$cur['loopback_inflight_until']    = 0;
						self::writeJsonFile( self::queueFile(), $cur );
						$canSend = false;
					} else {
						$cur['loopback_inflight_until'] = $now + 15;
						$cur['loopback_dispatched_at']  = $now;
						self::writeJsonFile( self::queueFile(), $cur );
						$canSend = true;
					}
				} else {
					$cur['loopback_inflight_until'] = $now + 15;
					$cur['loopback_dispatched_at']  = $now;
					self::writeJsonFile( self::queueFile(), $cur );
					$canSend = true;
				}
			} finally {
				self::releaseLockHandle( $ioLock );
			}

			if ( ! $canSend ) {
				return false;
			}

			$ts         = (string) $now;
			$sig        = hash_hmac( 'sha256', $ts . '|images_tick', $secret );
			$portFilter = self::attachHomePortFilter();
			$errored    = false;
			$code       = 0;

			try {
				$res = $httpPost(
					$tickUrl,
					array(
						'timeout'            => 0.01,
						'blocking'           => false,
						'redirection'        => 0,
						'reject_unsafe_urls' => true,
						'sslverify'          => true,
						'headers'            => array(
							'X-EC-Loopback-Ts'  => $ts,
							'X-EC-Loopback-Sig' => $sig,
							'Content-Type'      => 'application/json',
						),
						'body'               => (string) wp_json_encode(
							array(
								'async'  => true,
								'budget' => 12,
							)
						),
					)
				);
				if ( function_exists( 'is_wp_error' ) && is_wp_error( $res ) ) {
					$errored = true;
				} elseif ( function_exists( 'wp_remote_retrieve_response_code' ) ) {
					$code = (int) wp_remote_retrieve_response_code( $res );
				}
			} finally {
				self::detachHomePortFilter( $portFilter );
			}

			if ( $errored || ( $code > 0 && ( $code < 200 || $code >= 300 ) ) ) {
				$ioLock = self::acquireIoLock();
				try {
					$cur                            = self::readJsonFile( self::queueFile() );
					$nowFail                        = time();
					$failures                       = (int) ( $cur['consecutive_failures'] ?? 0 ) + 1;
					$delay                          = min( 300, 15 * (int) pow( 2, max( 0, $failures - 1 ) ) );
					$cur['consecutive_failures']    = $failures;
					$cur['backoff_until']           = $nowFail + $delay;
					$cur['loopback_inflight_until'] = 0;
					$cur['loopback_dispatched_at']  = 0;
					if ( 429 !== $code && ( 403 === $code || $failures >= 2 ) ) {
						$strikes                           = (int) ( $cur['loopback_block_strikes'] ?? 0 ) + 1;
						$cur['loopback_block_strikes']     = $strikes;
						$cur['img_loopback_blocked_until'] = $nowFail + self::nextLoopbackCooldown( $strikes );
					}
					self::writeJsonFile( self::queueFile(), $cur );
				} finally {
					self::releaseLockHandle( $ioLock );
				}
				return false;
			}

			return true;
		} catch ( \Throwable $e ) { // phpcs:ignore
			return false;
		}
	}

	/**
	 * Shutdown hook (priority 1000): zero-TTFB post-response image slice.
	 * Runs inline ONLY when FastCGI / LiteSpeed can detach the visitor socket first;
	 * otherwise dispatches a 0.01s non-blocking signed loopback POST so visitor TTFB
	 * is never delayed by even 1ms.
	 */
	public static function maybeRunPostResponseSlice(): void {
		try {
			if ( self::$inTick || self::$ranSliceInRequest ) {
				return;
			}
			$doingCron = defined( 'DOING_CRON' ) && (bool) constant( 'DOING_CRON' );
			if ( 'cli' === PHP_SAPI && ! $doingCron ) {
				return;
			}
			if ( 'cli-server' === PHP_SAPI ) {
				return;
			}
			if ( ( defined( 'WP_CLI' ) && constant( 'WP_CLI' ) )
				|| ( defined( 'WP_UNINSTALL_PLUGIN' ) && constant( 'WP_UNINSTALL_PLUGIN' ) )
				|| ( defined( 'REST_REQUEST' ) && constant( 'REST_REQUEST' ) )
				|| ( defined( 'DOING_AJAX' ) && constant( 'DOING_AJAX' ) )
				|| ( function_exists( 'is_admin' ) && is_admin() )
			) {
				return;
			}
			if ( ! self::hasPendingWork() ) {
				return;
			}

			if ( function_exists( 'litespeed_finish_request' ) || function_exists( 'fastcgi_finish_request' ) ) {
				if ( function_exists( 'ignore_user_abort' ) ) {
					@ignore_user_abort( true );
				}
				if ( function_exists( 'litespeed_finish_request' ) ) {
					@litespeed_finish_request();
				} elseif ( function_exists( 'fastcgi_finish_request' ) ) {
					@fastcgi_finish_request();
				}
				self::tick( 3, 3.0, true );
				return;
			}

			self::scheduleAutoTick();
			self::dispatchSignedLoopbackTick();
		} catch ( \Throwable $e ) { // phpcs:ignore
			// Fail-open.
		}
	}

	/**
	 * Process up to $maxItems within $maxSeconds from items already in $queue['items'].
	 * Preserves exact legacy behavior when called directly with default args (does NOT
	 * auto-scan uploads/). Only counts newly created files and only soft-purges affected
	 * pages when $newlyGenerated > 0.
	 *
	 * @return array{processed:int,generated:int,failed:int,remaining:int}
	 */
	public static function processBatch( int $maxItems = self::BATCH_MAX_ITEMS, float $maxSeconds = self::BATCH_MAX_SECONDS ): array {
		$stats = array(
			'processed' => 0,
			'generated' => 0,
			'failed'    => 0,
			'remaining' => 0,
		);
		self::$lastBatchLockBusy = false;

		$maxItems   = max( 1, $maxItems );
		$maxSeconds = $maxSeconds > 0.0 ? $maxSeconds : self::BATCH_MAX_SECONDS;

		$lockPath = self::locksDir() . 'img-queue.lock';
		@mkdir( dirname( $lockPath ), 0755, true );
		$lockFp = @fopen( $lockPath, 'c' );
		if ( false === $lockFp || ! @flock( $lockFp, LOCK_EX | LOCK_NB ) ) {
			self::$lastBatchLockBusy = true;
			if ( is_resource( $lockFp ) ) {
				@fclose( $lockFp );
			}
			return $stats;
		}
		self::$holdingBatchLock = true;

		try {
			// Snapshot work items briefly under IO lock so web requests are never blocked during GD transcoding.
			$ioLock = self::acquireIoLock();
			$items  = array();
			try {
				$snapshot = self::readJsonFile( self::queueFile() );
				if ( ! empty( $snapshot['items'] ) && is_array( $snapshot['items'] ) ) {
					$items = $snapshot['items'];
				}
			} finally {
				self::releaseLockHandle( $ioLock );
			}

			if ( empty( $items ) ) {
				return $stats;
			}

			$startTime      = microtime( true );
			$affectedPages  = array();
			$toRemove       = array();
			$toDone         = array();
			$toBlacklist    = array();
			$toBumpAttempts = array();

			foreach ( array_keys( $items ) as $id ) {
				if ( $stats['processed'] >= $maxItems
					|| ( microtime( true ) - $startTime ) >= $maxSeconds
				) {
					break;
				}

				$item  = $items[ $id ];
				$path  = (string) ( $item['path'] ?? '' );
				$src   = (string) ( $item['src'] ?? '' );
				$multi = ! array_key_exists( 'multi', $item ) || ! empty( $item['multi'] );

				if ( '' === $path || ! is_file( $path ) || ! is_readable( $path ) ) {
					$toRemove[ $id ] = true;
					continue;
				}

				$stats['processed']++;
				$result = self::transcodeItem( $id, $src, $path, (int) ( $item['size'] ?? 0 ), $multi );

				if ( $result['oom_or_fatal'] ) {
					$toBlacklist[ $id ] = time();
					$toRemove[ $id ]    = true;
					$stats['failed']++;
					continue;
				}

				if ( $result['newly_generated'] > 0 ) {
					$stats['generated'] += $result['newly_generated'];
					if ( ! empty( $item['pages'] ) && is_array( $item['pages'] ) ) {
						foreach ( $item['pages'] as $p ) {
							$affectedPages[ $p ] = true;
						}
					}
					$toDone[ $id ]   = $multi ? 'm' : 's';
					$toRemove[ $id ] = true;
				} elseif ( $result['existing'] > 0 ) {
					// All viable variants already existed; mark done without soft-purging pages again.
					$toDone[ $id ]   = $multi ? 'm' : 's';
					$toRemove[ $id ] = true;
				} else {
					$attempts = (int) ( $item['attempts'] ?? 0 ) + 1;
					if ( $attempts >= self::MAX_ATTEMPTS ) {
						$toBlacklist[ $id ] = time();
						$toRemove[ $id ]    = true;
						$stats['failed']++;
					} else {
						$toBumpAttempts[ $id ] = $attempts;
					}
				}
			}

			// Re-acquire short IO lock to merge batch results with any concurrently enqueued items.
			$ioLock = self::acquireIoLock();
			try {
				$queue = self::readJsonFile( self::queueFile() );
				if ( ! isset( $queue['items'] ) || ! is_array( $queue['items'] ) ) {
					$queue['items'] = array();
				}
				if ( ! isset( $queue['done'] ) || ! is_array( $queue['done'] ) ) {
					$queue['done'] = array();
				}
				if ( ! isset( $queue['blacklist'] ) || ! is_array( $queue['blacklist'] ) ) {
					$queue['blacklist'] = array();
				}

				foreach ( $toRemove as $id => $_ ) {
					unset( $queue['items'][ $id ] );
				}
				foreach ( $toDone as $id => $ts ) {
					$queue['done'][ $id ] = $ts;
				}
				foreach ( $toBlacklist as $id => $ts ) {
					$queue['blacklist'][ $id ] = $ts;
				}
				foreach ( $toBumpAttempts as $id => $att ) {
					if ( isset( $queue['items'][ $id ] ) ) {
						$queue['items'][ $id ]['attempts'] = $att;
					}
				}

				// Bound done & blacklist maps generously so large media libraries never thrash in re-enqueue loops.
				if ( count( $queue['done'] ) > 20000 ) {
					$queue['done'] = array_slice( $queue['done'], -15000, null, true );
				}
				if ( count( $queue['blacklist'] ) > 4000 ) {
					$queue['blacklist'] = array_slice( $queue['blacklist'], -3000, null, true );
				}

				$stats['remaining']   = count( $queue['items'] );
				self::$queueMetaCache = array(
					'done'      => $queue['done'],
					'blacklist' => $queue['blacklist'],
				);
				self::writeJsonFile( self::queueFile(), $queue );
			} finally {
				self::releaseLockHandle( $ioLock );
			}

			// Soft SWR refresh on affected pages ONLY when new variants were actually created!
			if ( $stats['generated'] > 0 && ! empty( $affectedPages ) && class_exists( '\\FeatherCache\\PurgeIndex' ) && method_exists( PurgeIndex::class, 'purgeUrls' ) ) {
				try {
					PurgeIndex::purgeUrls( array_keys( $affectedPages ), true );
				} catch ( \Throwable $e ) { // phpcs:ignore
					// Fail-open: never abort queue completion on purge index error.
				}
			}

			// Re-schedule immediately if more items remain.
			if ( $stats['remaining'] > 0 && function_exists( 'wp_schedule_single_event' ) && function_exists( 'wp_next_scheduled' ) ) {
				if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
					wp_schedule_single_event( time() + 10, self::CRON_HOOK );
				}
			}
		} finally {
			self::$holdingBatchLock = false;
			@flock( $lockFp, LOCK_UN );
			@fclose( $lockFp );
		}

		return $stats;
	}

	/**
	 * Determine which widths should be generated for an image of width $origWidth.
	 *
	 * @return array<int,int>
	 */
	public static function targetWidths( int $origWidth, bool $multiBreakpoint = true ): array {
		if ( $origWidth <= 0 ) {
			return array();
		}
		$top = min( $origWidth, 1400 );
		if ( ! $multiBreakpoint ) {
			return array( $top );
		}
		$widths = array();
		foreach ( self::BREAKPOINTS as $bp ) {
			if ( $bp < $origWidth ) {
				$widths[] = $bp;
			}
		}
		// Always include the capped native width (<= 1400px) so images under 800px still get AVIF/WebP!
		if ( empty( $widths ) || end( $widths ) < $top - 60 ) {
			$widths[] = $top;
		}
		return $widths;
	}

	/**
	 * Transcode one source image into WebP and AVIF responsive breakpoints with
	 * strict OOM guardrails.
	 *
	 * @return array{newly_generated:int,existing:int,oom_or_fatal:bool}
	 */
	private static function transcodeItem( string $id, string $srcUrl, string $path, int $origBytes, bool $multiBreakpoint = true ): array {
		$info = @getimagesize( $path );
		if ( ! is_array( $info ) || empty( $info[0] ) || empty( $info[1] ) ) {
			return array( 'newly_generated' => 0, 'existing' => 0, 'oom_or_fatal' => true );
		}

		$w = (int) $info[0];
		$h = (int) $info[1];

		// OOM Guardrail: estimate RGBA buffer (w * h * 5 bytes) vs 60% of available memory.
		$avail = self::availableMemoryBytes();
		if ( $avail > 0 && ( $w * $h * 5 ) > (int) ( $avail * 0.6 ) ) {
			return array( 'newly_generated' => 0, 'existing' => 0, 'oom_or_fatal' => true );
		}

		if ( ! function_exists( 'imagecreatetruecolor' ) ) {
			return array( 'newly_generated' => 0, 'existing' => 0, 'oom_or_fatal' => true );
		}

		$srcImg = self::loadGdImage( $path, (int) $info[2] );
		if ( null === $srcImg ) {
			return array( 'newly_generated' => 0, 'existing' => 0, 'oom_or_fatal' => true );
		}

		$wantAvif       = self::supportsFormat( 'avif' );
		$wantWebp       = self::supportsFormat( 'webp' );
		$ext            = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );
		$widths         = self::targetWidths( $w, $multiBreakpoint );
		$newlyGenerated = 0;
		$existing       = 0;

		foreach ( $widths as $tw ) {
			$th = max( 1, (int) round( $h * ( $tw / $w ) ) );
			if ( $tw === $w ) {
				$resized = $srcImg;
				$ownCopy = false;
			} else {
				$resized = @imagecreatetruecolor( $tw, $th );
				if ( false === $resized ) {
					continue;
				}
				@imagealphablending( $resized, false );
				@imagesavealpha( $resized, true );
				@imagecopyresampled( $resized, $srcImg, 0, 0, 0, 0, $tw, $th, $w, $h );
				$ownCopy = true;
			}

			if ( $wantWebp && ! ( 'webp' === $ext && $tw >= $w ) ) {
				$fname  = 'img-' . $id . '-' . $tw . 'w.webp';
				$status = self::saveGdVariant( $resized, 'webp', $fname, $origBytes );
				if ( 'created' === $status ) {
					$newlyGenerated++;
				} elseif ( 'exists' === $status ) {
					$existing++;
				}
			}

			if ( $wantAvif ) {
				$fname  = 'img-' . $id . '-' . $tw . 'w.avif';
				$status = self::saveGdVariant( $resized, 'avif', $fname, $origBytes );
				if ( 'created' === $status ) {
					$newlyGenerated++;
				} elseif ( 'exists' === $status ) {
					$existing++;
				}
			}

			if ( $ownCopy ) {
				@imagedestroy( $resized );
			}
		}

		@imagedestroy( $srcImg );

		return array(
			'newly_generated' => $newlyGenerated,
			'existing'        => $existing,
			'oom_or_fatal'    => false,
		);
	}

	/**
	 * Encode one variant atomically, distinguishing 'created', 'exists', and 'skipped'.
	 *
	 * @param resource|\GdImage $img
	 * @return string 'created'|'exists'|'skipped'
	 */
	private static function saveGdVariant( $img, string $fmt, string $filename, int $origBytes ): string {
		$target = self::resolveAssetPath( $filename );
		if ( file_exists( $target ) || file_exists( self::assetDir() . $filename ) ) {
			return 'exists';
		}
		$targetDir = dirname( $target );
		if ( ! is_dir( $targetDir ) ) {
			@mkdir( $targetDir, 0755, true );
			if ( class_exists( '\\FeatherCache\\CacheStore' ) && method_exists( CacheStore::class, 'ensureAssetDirGuard' ) ) {
				CacheStore::ensureAssetDirGuard( $targetDir );
			}
		}
		$pid = function_exists( 'getmypid' ) ? (string) getmypid() : '0';
		$tmp = $target . '.tmp.' . $pid . '.' . str_replace( '.', '', uniqid( '', true ) );

		$ok = false;
		if ( 'webp' === $fmt && function_exists( 'imagewebp' ) ) {
			$ok = (bool) @imagewebp( $img, $tmp, self::WEBP_QUALITY );
		} elseif ( 'avif' === $fmt && function_exists( 'imageavif' ) ) {
			$ok = (bool) @imageavif( $img, $tmp, self::AVIF_QUALITY );
		}

		if ( ! $ok || ! is_file( $tmp ) ) {
			@unlink( $tmp );
			return 'skipped';
		}

		$newSize = @filesize( $tmp );
		if ( false === $newSize || $newSize < 16 || ( $origBytes > 0 && $newSize >= $origBytes ) ) {
			@unlink( $tmp );
			return 'skipped';
		}

		// Verify magic bytes before committing!
		$head = @file_get_contents( $tmp, false, null, 0, 16 );
		if ( ! is_string( $head ) || ! self::hasValidMagic( $head, $fmt ) ) {
			@unlink( $tmp );
			return 'skipped';
		}

		if ( ! @rename( $tmp, $target ) ) {
			@unlink( $tmp );
			return 'skipped';
		}
		return 'created';
	}

	/**
	 * @return resource|\GdImage|null
	 */
	private static function loadGdImage( string $path, int $imageType ) {
		$img = false;
		if ( IMAGETYPE_JPEG === $imageType && function_exists( 'imagecreatefromjpeg' ) ) {
			$img = @imagecreatefromjpeg( $path );
		} elseif ( IMAGETYPE_PNG === $imageType && function_exists( 'imagecreatefrompng' ) ) {
			$img = @imagecreatefrompng( $path );
			if ( false !== $img ) {
				@imagepalettetotruecolor( $img );
				@imagealphablending( $img, true );
				@imagesavealpha( $img, true );
			}
		} elseif ( IMAGETYPE_WEBP === $imageType && function_exists( 'imagecreatefromwebp' ) ) {
			$img = @imagecreatefromwebp( $path );
		}
		return ( false !== $img ) ? $img : null;
	}

	/**
	 * Real 4x4 temp-file encode + magic-byte check for WebP and AVIF.
	 * Uses a temp file (NEVER ob_start()) because this may execute inside
	 * HtmlPipeline's ob_start() output buffer callback!
	 *
	 * @return array{webp:bool,avif:bool}
	 */
	private static function loadOrProbeCapabilities(): array {
		$capsFile = self::capsFile();
		$cached   = self::readJsonFile( $capsFile );
		$phpSig   = PHP_VERSION . '|' . ( defined( 'GD_VERSION' ) ? GD_VERSION : 'nogd' );
		if ( isset( $cached['sig'] ) && $cached['sig'] === $phpSig && isset( $cached['webp'], $cached['avif'] ) ) {
			return array(
				'webp' => (bool) $cached['webp'],
				'avif' => (bool) $cached['avif'],
			);
		}

		$webp = false;
		$avif = false;

		if ( function_exists( 'imagecreatetruecolor' ) ) {
			$probeDir = self::locksDir();
			@mkdir( $probeDir, 0755, true );
			$im = @imagecreatetruecolor( 4, 4 );
			if ( false !== $im ) {
				$pid = function_exists( 'getmypid' ) ? (string) getmypid() : '0';
				if ( function_exists( 'imagewebp' ) ) {
					$tmp = $probeDir . '.cap-webp-' . $pid . '.tmp';
					$ok  = (bool) @imagewebp( $im, $tmp, self::WEBP_QUALITY );
					$bin = ( $ok && is_file( $tmp ) ) ? @file_get_contents( $tmp, false, null, 0, 32 ) : false;
					@unlink( $tmp );
					$webp = is_string( $bin ) && strlen( $bin ) > 12 && self::hasValidMagic( $bin, 'webp' );
				}
				if ( function_exists( 'imageavif' ) ) {
					$tmp = $probeDir . '.cap-avif-' . $pid . '.tmp';
					$ok  = (bool) @imageavif( $im, $tmp, self::AVIF_QUALITY );
					$bin = ( $ok && is_file( $tmp ) ) ? @file_get_contents( $tmp, false, null, 0, 32 ) : false;
					@unlink( $tmp );
					$avif = is_string( $bin ) && strlen( $bin ) > 12 && self::hasValidMagic( $bin, 'avif' );
				}
				@imagedestroy( $im );
			}
		}

		self::writeJsonFile(
			$capsFile,
			array(
				'sig'  => $phpSig,
				'webp' => $webp,
				'avif' => $avif,
			)
		);

		return array(
			'webp' => $webp,
			'avif' => $avif,
		);
	}

	private static function hasValidMagic( string $bin, string $fmt ): bool {
		if ( 'webp' === $fmt ) {
			return 0 === substr_compare( $bin, 'RIFF', 0, 4 ) && 0 === substr_compare( $bin, 'WEBP', 8, 4 );
		}
		if ( 'avif' === $fmt ) {
			return false !== strpos( substr( $bin, 0, 16 ), 'ftyp' )
				&& ( false !== strpos( substr( $bin, 0, 16 ), 'avif' ) || false !== strpos( substr( $bin, 0, 16 ), 'avis' ) );
		}
		return false;
	}

	/**
	 * Lightweight local SVG width/height/viewBox reader (zero XML entity expansion risk).
	 *
	 * @return array{w:int,h:int}|null
	 */
	private static function parseSvgDimensions( string $path ): ?array {
		$head = @file_get_contents( $path, false, null, 0, 2048 );
		if ( ! is_string( $head ) || false === stripos( $head, '<svg' ) ) {
			return null;
		}
		if ( ! preg_match( '#<svg\b[^>]*>#is', $head, $m ) ) {
			return null;
		}
		$tag = $m[0];
		$w   = 0;
		$h   = 0;

		if ( preg_match( '/\bwidth\s*=\s*["\']\s*([0-9.]+)(?:px)?\s*["\']/i', $tag, $wm ) ) {
			$w = (int) round( (float) $wm[1] );
		}
		if ( preg_match( '/\bheight\s*=\s*["\']\s*([0-9.]+)(?:px)?\s*["\']/i', $tag, $hm ) ) {
			$h = (int) round( (float) $hm[1] );
		}
		if ( ( $w <= 0 || $h <= 0 ) && preg_match( '/\bviewBox\s*=\s*["\']\s*[0-9.+-]+[\s,]+[0-9.+-]+[\s,]+([0-9.]+)[\s,]+([0-9.]+)\s*["\']/i', $tag, $vm ) ) {
			$vw = (int) round( (float) $vm[1] );
			$vh = (int) round( (float) $vm[2] );
			if ( $vw > 0 && $vh > 0 ) {
				if ( $w > 0 && $h <= 0 ) {
					$h = max( 1, (int) round( $w * ( $vh / $vw ) ) );
				} elseif ( $h > 0 && $w <= 0 ) {
					$w = max( 1, (int) round( $h * ( $vw / $vh ) ) );
				} else {
					$w = $vw;
					$h = $vh;
				}
			}
		}

		return ( $w > 0 && $h > 0 ) ? array( 'w' => $w, 'h' => $h ) : null;
	}

	private static function availableMemoryBytes(): int {
		$limit = trim( (string) ini_get( 'memory_limit' ) );
		if ( '' === $limit || '-1' === $limit ) {
			return 0; // Unlimited.
		}
		$unit  = strtolower( substr( $limit, -1 ) );
		$bytes = (int) $limit;
		if ( 'g' === $unit ) {
			$bytes *= 1024 * 1024 * 1024;
		} elseif ( 'm' === $unit ) {
			$bytes *= 1024 * 1024;
		} elseif ( 'k' === $unit ) {
			$bytes *= 1024;
		}
		return max( 0, $bytes - memory_get_usage( true ) );
	}

	private static function cacheRoot(): string {
		$root = defined( 'FEATHERCACHE_CACHE_DIR' ) ? FEATHERCACHE_CACHE_DIR : ( WP_CONTENT_DIR . '/cache/feathercache/' );
		return rtrim( $root, '/\\' ) . '/';
	}

	private static function locksDir(): string {
		return self::cacheRoot() . 'locks/';
	}

	private static function assetDir(): string {
		return self::cacheRoot() . 'assets/';
	}

	private static function resolveAssetPath( string $filename ): string {
		if ( method_exists( CacheStore::class, 'assetPath' ) ) {
			return CacheStore::assetPath( $filename );
		}
		return self::assetDir() . $filename;
	}

	private static function resolveAssetUrl( string $filename ): string {
		if ( method_exists( CacheStore::class, 'assetUrl' ) ) {
			return CacheStore::assetUrl( $filename );
		}
		return content_url( 'cache/feathercache/assets/' . $filename );
	}

	/**
	 * Locate an already-generated variant across the sharded layout (`assets/img/{hh}/`)
	 * with transparent fallback to legacy flat `assets/` files from <= v2.1.8.
	 */
	private static function findExistingAssetUrl( string $filename ): ?string {
		$shardedPath = self::resolveAssetPath( $filename );
		if ( file_exists( $shardedPath ) ) {
			return self::resolveAssetUrl( $filename );
		}
		$legacyPath = self::assetDir() . $filename;
		if ( $legacyPath !== $shardedPath && file_exists( $legacyPath ) ) {
			return content_url( 'cache/feathercache/assets/' . $filename );
		}
		return null;
	}

	/**
	 * Compute a canonical 20-char SHA-256 variant ID from the canonical local file URL,
	 * file size, and mtime so root-relative paths, http/https, query strings (?ver=),
	 * and WP Hide aliases for the same file share ONE variant set with discoverUploads().
	 */
	public static function canonicalVariantId( string $srcUrl, string $localPath, int $size, string $mtime ): string {
		$canonUrl = $srcUrl;
		$cacheKey = ( defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : '' ) . '|' . ( function_exists( 'home_url' ) ? (string) home_url() : '' );
		if ( null === self::$uploadsLocCache || self::$uploadsLocCache['key'] !== $cacheKey ) {
			list( $uDir, $uUrl ) = self::resolveUploadsLocation();
			$uReal = @realpath( $uDir );
			$uNorm = rtrim( str_replace( '\\', '/', ( false !== $uReal && is_dir( $uReal ) ) ? $uReal : $uDir ), '/' );
			self::$uploadsLocCache = array(
				'key'      => $cacheKey,
				'baseDir'  => $uDir,
				'baseNorm' => $uNorm,
				'baseUrl'  => rtrim( $uUrl, '/' ),
			);
		}

		$realLocal = @realpath( $localPath );
		$localNorm = str_replace( '\\', '/', ( false !== $realLocal ) ? $realLocal : $localPath );
		$uPref     = self::$uploadsLocCache['baseNorm'] . '/';
		if ( '' !== self::$uploadsLocCache['baseNorm'] && 0 === strpos( $localNorm, $uPref ) ) {
			$rel      = substr( $localNorm, strlen( $uPref ) );
			$canonUrl = self::$uploadsLocCache['baseUrl'] . '/' . self::encodeRelUrlPath( $rel );
		} else {
			// Outside uploads/ (e.g. theme/plugin images, including WP Hide aliased paths):
			// prefer canonical on-disk relative path inside WP_CONTENT_DIR / ABSPATH so all
			// aliases, schemes, and ?ver= query strings resolve to ONE canonical variant ID.
			$contentReal = defined( 'WP_CONTENT_DIR' ) ? @realpath( WP_CONTENT_DIR ) : false;
			$absReal     = defined( 'ABSPATH' ) ? @realpath( ABSPATH ) : false;
			$contentNorm = ( false !== $contentReal ) ? rtrim( str_replace( '\\', '/', $contentReal ), '/' ) . '/' : '';
			$absNorm     = ( false !== $absReal ) ? rtrim( str_replace( '\\', '/', $absReal ), '/' ) . '/' : '';
			if ( '' !== $contentNorm && 0 === strpos( $localNorm, $contentNorm ) ) {
				$canonUrl = 'wp-content/' . substr( $localNorm, strlen( $contentNorm ) );
			} elseif ( '' !== $absNorm && 0 === strpos( $localNorm, $absNorm ) ) {
				$canonUrl = 'abspath/' . substr( $localNorm, strlen( $absNorm ) );
			} else {
				$qPos   = strcspn( $srcUrl, '?#' );
				$noFrag = substr( $srcUrl, 0, $qPos );
				if ( '' !== $noFrag ) {
					$parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $noFrag ) : parse_url( $noFrag );
					if ( is_array( $parts ) && ! empty( $parts['path'] ) && class_exists( '\\FeatherCache\\Dropin' ) ) {
						$canonUrl = Dropin::canonicalHomeUrl( (string) $parts['path'] );
					} else {
						$canonUrl = $noFrag;
					}
				}
			}
		}

		return substr( hash( 'sha256', $canonUrl . '|' . $size . '|' . $mtime . '|' . self::VARIANT_SIG ), 0, 20 );
	}

	/** Private metadata stored strictly under non-public cache root (NEVER inside public assets/). */
	private static function dimsFile(): string {
		return self::cacheRoot() . '.img-dims.json';
	}

	private static function queueFile(): string {
		return self::cacheRoot() . '.img-queue.json';
	}

	private static function capsFile(): string {
		return self::cacheRoot() . '.img-caps.json';
	}

	private static function isFinishedOrBlacklisted( string $id, bool $multiBreakpoint = true ): bool {
		if ( null === self::$queueMetaCache ) {
			$q                    = self::readJsonFile( self::queueFile() );
			self::$queueMetaCache = array(
				'done'      => ( isset( $q['done'] ) && is_array( $q['done'] ) ) ? $q['done'] : array(),
				'blacklist' => ( isset( $q['blacklist'] ) && is_array( $q['blacklist'] ) ) ? $q['blacklist'] : array(),
			);
		}
		if ( isset( self::$queueMetaCache['blacklist'][ $id ] ) ) {
			return true;
		}
		if ( isset( self::$queueMetaCache['done'][ $id ] ) ) {
			// Single-width completion ('s') upgrades cleanly if img_resize is later turned on ($multiBreakpoint=true).
			return ! $multiBreakpoint || 's' !== self::$queueMetaCache['done'][ $id ];
		}
		return false;
	}

	/**
	 * @return resource|null
	 */
	private static function acquireIoLock() {
		$lockPath = self::locksDir() . 'img-queue-io.lock';
		@mkdir( dirname( $lockPath ), 0755, true );
		$fp = @fopen( $lockPath, 'c' );
		if ( is_resource( $fp ) ) {
			@flock( $fp, LOCK_EX );
			return $fp;
		}
		return null;
	}

	/**
	 * @param mixed $fp
	 */
	private static function releaseLockHandle( $fp ): void {
		if ( is_resource( $fp ) ) {
			@flock( $fp, LOCK_UN );
			@fclose( $fp );
		}
	}

	private static function readJsonFile( string $path ): array {
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return array();
		}
		$raw = @file_get_contents( $path );
		if ( ! is_string( $raw ) || '' === $raw ) {
			return array();
		}
		$data = json_decode( $raw, true );
		return is_array( $data ) ? $data : array();
	}

	private static function writeJsonFile( string $path, array $data ): void {
		@mkdir( dirname( $path ), 0755, true );
		$json = json_encode( $data );
		if ( ! is_string( $json ) ) {
			return;
		}
		$pid = function_exists( 'getmypid' ) ? (string) getmypid() : '0';
		$tmp = $path . '.tmp.' . $pid . '.' . str_replace( '.', '', uniqid( '', true ) );
		if ( false !== @file_put_contents( $tmp, $json, LOCK_EX ) ) {
			if ( ! @rename( $tmp, $path ) ) {
				@unlink( $tmp );
			}
		}
	}

	/**
	 * Determine whether AVIF/WebP image optimization is enabled in settings & supported by GD.
	 * Supports canonical 'img_avif_webp' as well as optional 'img_opt'/'img_webp'/'img_avif' overrides.
	 */
	private static function isImageOptEnabled(): bool {
		$sett = class_exists( '\\FeatherCache\\Options' ) ? Options::all() : array( 'img_avif_webp' => 1 );
		if ( array_key_exists( 'img_opt', $sett ) && empty( $sett['img_opt'] ) ) {
			return false;
		}
		if ( array_key_exists( 'img_avif_webp', $sett ) && empty( $sett['img_avif_webp'] ) && empty( $sett['img_opt'] ) ) {
			return false;
		}
		$allowWebp = ! array_key_exists( 'img_webp', $sett ) || ! empty( $sett['img_webp'] );
		$allowAvif = ! array_key_exists( 'img_avif', $sett ) || ! empty( $sett['img_avif'] );
		return ( $allowWebp && self::supportsFormat( 'webp' ) )
			|| ( $allowAvif && self::supportsFormat( 'avif' ) );
	}

	/**
	 * Non-mutating check whether locks/img-queue.lock is currently held.
	 */
	private static function isBatchLockHeld(): bool {
		if ( self::$holdingBatchLock ) {
			return true;
		}
		$lockPath = self::locksDir() . 'img-queue.lock';
		if ( ! is_file( $lockPath ) ) {
			return false;
		}
		$fp = @fopen( $lockPath, 'r+' );
		if ( ! is_resource( $fp ) ) {
			return false;
		}
		if ( ! @flock( $fp, LOCK_EX | LOCK_NB ) ) {
			@fclose( $fp );
			return true;
		}
		@flock( $fp, LOCK_UN );
		@fclose( $fp );
		return false;
	}

	/**
	 * Resolve canonical uploads filesystem base directory and public base URL.
	 *
	 * @return array{0:string,1:string} [baseDir, baseUrl]
	 */
	private static function resolveUploadsLocation(): array {
		$baseDir = '';
		$baseUrl = '';

		if ( function_exists( 'wp_upload_dir' ) ) {
			$u = wp_upload_dir( null, false );
			if ( is_array( $u ) && empty( $u['error'] ) && ! empty( $u['basedir'] ) && ! empty( $u['baseurl'] ) ) {
				$baseDir = (string) $u['basedir'];
				$baseUrl = (string) $u['baseurl'];
			}
		}

		if ( '' === $baseDir ) {
			$baseDir = rtrim( WP_CONTENT_DIR, '/\\' ) . '/uploads';
		}
		if ( '' === $baseUrl ) {
			$baseUrl = class_exists( '\\FeatherCache\\Dropin' )
				? Dropin::canonicalHomeUrl( '/wp-content/uploads' )
				: content_url( 'uploads' );
		} elseif ( class_exists( '\\FeatherCache\\Dropin' ) ) {
			$uParts   = wp_parse_url( $baseUrl );
			$homeHost = strtolower( (string) wp_parse_url( Dropin::canonicalHomeUrl( '/' ), PHP_URL_HOST ) );
			$uHost    = is_array( $uParts ) && isset( $uParts['host'] ) ? strtolower( (string) $uParts['host'] ) : '';
			if ( '' === $uHost || ( '' !== $homeHost && $uHost === $homeHost ) ) {
				$uPath   = ( is_array( $uParts ) && ! empty( $uParts['path'] ) ) ? (string) $uParts['path'] : '/wp-content/uploads';
				$baseUrl = Dropin::canonicalHomeUrl( $uPath );
			}
		}

		return array( rtrim( $baseDir, '/\\' ), rtrim( $baseUrl, '/' ) );
	}

	/**
	 * RFC-3986 percent-encode non-URL-safe characters in a relative uploads path while preserving '/'.
	 */
	private static function encodeRelUrlPath( string $rel ): string {
		$encoded = preg_replace_callback(
			'/[^A-Za-z0-9\-._~:\/!$&\'()*+,;=@]/',
			function ( array $m ): string {
				return rawurlencode( $m[0] );
			},
			ltrim( str_replace( '\\', '/', $rel ), '/' )
		);
		return is_string( $encoded ) ? $encoded : ltrim( str_replace( '\\', '/', $rel ), '/' );
	}

	/**
	 * Read internal HMAC secret from Dropin::configPath() JSON ('rv_secret'), falling back to Options::ensureApiKey().
	 */
	private static function loopbackSecret(): string {
		if ( class_exists( '\\FeatherCache\\Dropin' ) && method_exists( Dropin::class, 'configPath' ) ) {
			$cfgPath = Dropin::configPath();
			if ( is_file( $cfgPath ) && is_readable( $cfgPath ) ) {
				$cfg = self::readJsonFile( $cfgPath );
				if ( ! empty( $cfg['rv_secret'] ) && is_string( $cfg['rv_secret'] ) ) {
					return $cfg['rv_secret'];
				}
			}
		}
		if ( class_exists( '\\FeatherCache\\Options' ) && method_exists( Options::class, 'ensureApiKey' ) ) {
			return Options::ensureApiKey();
		}
		return '';
	}

	/**
	 * Clear in-flight & failure loopback markers when tick() actually executes.
	 */
	private static function acknowledgeLoopbackArrival(): void {
		$qPeek = self::readJsonFile( self::queueFile() );
		if ( 0 === (int) ( $qPeek['loopback_inflight_until'] ?? 0 )
			&& 0 === (int) ( $qPeek['loopback_dispatched_at'] ?? 0 )
		) {
			return;
		}
		$ioLock = self::acquireIoLock();
		try {
			$cur                               = self::readJsonFile( self::queueFile() );
			$cur['loopback_inflight_until']    = 0;
			$cur['loopback_dispatched_at']     = 0;
			$cur['consecutive_failures']       = 0;
			$cur['backoff_until']              = 0;
			$cur['img_loopback_blocked_until'] = 0;
			$cur['loopback_block_strikes']     = 0;
			self::writeJsonFile( self::queueFile(), $cur );
		} finally {
			self::releaseLockHandle( $ioLock );
		}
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
	 * Build canonical same-origin URL for POST /evolutioncache/v1/images/tick (immune to language prefixes).
	 */
	private static function resolveImagesTickUrl(): string {
		if ( ! class_exists( '\\FeatherCache\\Dropin' ) ) {
			return '';
		}
		$rawTickUrl = function_exists( 'rest_url' )
			? rest_url( 'evolutioncache/v1/images/tick' )
			: Dropin::canonicalHomeUrl( '/wp-json/evolutioncache/v1/images/tick' );
		$tickParts  = wp_parse_url( $rawTickUrl );
		$rawPath    = ( is_array( $tickParts ) && ! empty( $tickParts['path'] ) )
			? (string) $tickParts['path']
			: '/wp-json/evolutioncache/v1/images/tick';
		$relPath    = class_exists( '\\FeatherCache\\KeyNormalizer' )
			? KeyNormalizer::stripHomeBase( $rawPath, Dropin::homeBase() )
			: $rawPath;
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
		return Dropin::canonicalHomeUrl( $relPath . $tickQuery );
	}

	/**
	 * Strict SSRF validation for loopback URL (delegates to Warmer::isOwnUrl when present + standalone check).
	 */
	private static function isAllowedLoopbackUrl( string $url ): bool {
		if ( class_exists( '\\FeatherCache\\Warmer' ) ) {
			if ( method_exists( Warmer::class, 'isAllowedUrl' ) ) {
				return (bool) Warmer::isAllowedUrl( $url );
			}
			if ( method_exists( Warmer::class, 'isOwnUrl' ) ) {
				return Warmer::isOwnUrl( $url );
			}
		}

		if ( '' === $url || false !== strpos( $url, '\\' ) || ! class_exists( '\\FeatherCache\\Dropin' ) ) {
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

	/**
	 * Temporarily allow canonical home_url()'s exact custom port in wp_safe_remote_post() when needed.
	 *
	 * @return callable|null
	 */
	private static function attachHomePortFilter() {
		if ( ! class_exists( '\\FeatherCache\\Dropin' ) || ! function_exists( 'add_filter' ) ) {
			return null;
		}
		$homeParts = wp_parse_url( Dropin::canonicalHomeUrl( '/' ) );
		if ( ! is_array( $homeParts ) ) {
			return null;
		}
		$homeHost = strtolower( (string) ( $homeParts['host'] ?? '' ) );
		$homePort = isset( $homeParts['port'] ) ? (int) $homeParts['port'] : null;
		if ( '' === $homeHost || null === $homePort || in_array( $homePort, array( 80, 443 ), true ) ) {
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
}
