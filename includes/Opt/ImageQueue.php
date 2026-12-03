<?php
/**
 * Asynchronous multi-breakpoint WebP/AVIF image transcoding queue and cached
 * dimension registry.
 *
 * Key v2.0 invariants:
 *  - ZERO synchronous image transcoding during live HTML ob_start() requests
 *    (O(1) file_exists() lookup only; cold cache TTFB never blocks on GD/Imagick).
 *  - Real 4x4 magic-byte format capability self-test (defeats broken shared-host
 *    PHP builds where function_exists('imageavif') is true without libavif).
 *  - OOM protection: estimates decoded RGBA RAM (w * h * 5) and skips any source
 *    exceeding 60% of available PHP memory_limit.
 *  - Retry cap: blacklists failing source images after 2 failed attempts.
 *  - Batch budget: max 5 images / 8 seconds per cron tick; calls PurgeIndex soft
 *    SWR invalidation on affected pages once variants land.
 *  - Cached intrinsic dimensions for both raster images (getimagesize) and local
 *    SVGs (viewBox/width/height).
 *
 * @package FeatherCache
 */

namespace FeatherCache\Opt;

use FeatherCache\CacheStore;
use FeatherCache\PurgeIndex;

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

	/** Max images processed per background batch. */
	const BATCH_MAX_ITEMS = 5;

	/** Max wall-clock seconds per background batch. */
	const BATCH_MAX_SECONDS = 8.0;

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

	/**
	 * Register WP-Cron handler for background batch transcoding.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;
		if ( function_exists( 'add_action' ) ) {
			add_action( self::CRON_HOOK, array( __CLASS__, 'processBatch' ) );
		}
	}

	/**
	 * Reset in-memory caches (called on CacheStore::flush(true) and tests).
	 */
	public static function resetRuntimeCache(): void {
		self::$dimCache       = null;
		self::$dimDirty       = false;
		self::$queueMetaCache = null;
	}

	/**
	 * Telemetry summary for Admin UI Bento card and REST /status.
	 *
	 * @return array{webp:bool,avif:bool,queued:int,done:int,blacklisted:int,dims_cached:int}
	 */
	public static function status(): array {
		$q    = self::readJsonFile( self::queueFile() );
		$dims = is_array( self::$dimCache ) ? self::$dimCache : self::readJsonFile( self::dimsFile() );
		return array(
			'webp'        => self::supportsFormat( 'webp' ),
			'avif'        => self::supportsFormat( 'avif' ),
			'queued'      => ( isset( $q['items'] ) && is_array( $q['items'] ) ) ? count( $q['items'] ) : 0,
			'done'        => ( isset( $q['done'] ) && is_array( $q['done'] ) ) ? count( $q['done'] ) : 0,
			'blacklisted' => ( isset( $q['blacklist'] ) && is_array( $q['blacklist'] ) ) ? count( $q['blacklist'] ) : 0,
			'dims_cached' => count( $dims ),
		);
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
		$id     = substr( hash( 'sha256', $srcUrl . '|' . $size . '|' . $mtime . '|' . self::VARIANT_SIG ), 0, 20 );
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
				if ( file_exists( self::resolveAssetPath( $fname ) ) ) {
					$out['avif'][ $w ] = self::resolveAssetUrl( $fname );
				} else {
					$out['missing'] = true;
				}
			}
			if ( $wantWebp && ! ( 'webp' === $ext && $w >= $origWidth ) ) {
				$fname = $prefix . '-' . $w . 'w.webp';
				if ( file_exists( self::resolveAssetPath( $fname ) ) ) {
					$out['webp'][ $w ] = self::resolveAssetUrl( $fname );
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
		$id    = substr( hash( 'sha256', $srcUrl . '|' . $size . '|' . $mtime . '|' . self::VARIANT_SIG ), 0, 20 );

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
			if ( count( $queue['items'] ) >= 300 ) {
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

		if ( $scheduled && function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_single_event' ) ) {
			if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
				wp_schedule_single_event( time() + 5, self::CRON_HOOK );
			}
		}
	}

	/**
	 * Process up to BATCH_MAX_ITEMS within BATCH_MAX_SECONDS in WP-Cron / CLI.
	 * Only counts newly created files and only soft-purges affected pages when
	 * $newlyGenerated > 0 (eliminates infinite re-transcode / soft-purge loops).
	 *
	 * @return array{processed:int,generated:int,failed:int,remaining:int}
	 */
	public static function processBatch(): array {
		$stats = array(
			'processed' => 0,
			'generated' => 0,
			'failed'    => 0,
			'remaining' => 0,
		);

		$lockPath = self::locksDir() . 'img-queue.lock';
		@mkdir( dirname( $lockPath ), 0755, true );
		$lockFp = @fopen( $lockPath, 'c' );
		if ( false === $lockFp || ! @flock( $lockFp, LOCK_EX | LOCK_NB ) ) {
			if ( is_resource( $lockFp ) ) {
				@fclose( $lockFp );
			}
			return $stats;
		}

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
				if ( $stats['processed'] >= self::BATCH_MAX_ITEMS
					|| ( microtime( true ) - $startTime ) >= self::BATCH_MAX_SECONDS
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

				// Bound done & blacklist maps so .img-queue.json never grows unbounded.
				if ( count( $queue['done'] ) > 4000 ) {
					$queue['done'] = array_slice( $queue['done'], -2000, null, true );
				}
				if ( count( $queue['blacklist'] ) > 2000 ) {
					$queue['blacklist'] = array_slice( $queue['blacklist'], -1000, null, true );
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
		if ( file_exists( $target ) ) {
			return 'exists';
		}
		@mkdir( dirname( $target ), 0755, true );
		$tmp = $target . '.tmp.' . getmypid();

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
		$tmp = $path . '.tmp.' . getmypid();
		if ( false !== @file_put_contents( $tmp, $json, LOCK_EX ) ) {
			if ( ! @rename( $tmp, $path ) ) {
				@unlink( $tmp );
			}
		}
	}
}
