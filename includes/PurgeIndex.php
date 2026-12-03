<?php
/**
 * Zero-SQL reverse index mapping normalized URL paths to SHA-256 page cache
 * hashes (desktop/mobile, query & language variants). Enables O(1) targeted
 * URL purging without scanning the cache directory or touching the database.
 *
 * All filesystem paths are strictly SHA-256 derived (no user input in paths).
 *
 * @package FeatherCache
 */

namespace FeatherCache;

defined( 'ABSPATH' ) || exit;

final class PurgeIndex {

	const MAX_VARIANTS = 50;

	/**
	 * Record an association between a normalized URL path and a stored cache hash.
	 * Pagination suffixes (/page/2/) are collapsed into the parent archive path.
	 */
	public static function record( string $normalizedPath, string $hash, bool $mobile ): void {
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/', $hash ) ) {
			return;
		}
		$norm = KeyNormalizer::normalizePathForIndex( $normalizedPath );
		$file = self::indexFile( $norm );
		$dir  = dirname( $file );
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return;
		}

		$entry = ( $mobile ? 'm:' : 'd:' ) . $hash;
		$fp    = @fopen( $file, 'c+' );
		if ( ! is_resource( $fp ) ) {
			return;
		}
		if ( @flock( $fp, LOCK_EX ) ) {
			$raw  = stream_get_contents( $fp );
			$list = array();
			if ( is_string( $raw ) && '' !== $raw ) {
				$decoded = json_decode( $raw, true );
				if ( is_array( $decoded ) ) {
					$list = $decoded;
				}
			}
			if ( ! in_array( $entry, $list, true ) ) {
				$list[] = $entry;
				if ( count( $list ) > self::MAX_VARIANTS ) {
					$list = array_slice( $list, -self::MAX_VARIANTS );
				}
				ftruncate( $fp, 0 );
				rewind( $fp );
				fwrite( $fp, (string) wp_json_encode( array_values( $list ) ) );
				fflush( $fp );
			}
			@flock( $fp, LOCK_UN );
		}
		@fclose( $fp );
	}

	/**
	 * Purge (or soft-invalidate for SWR) a list of URLs/paths and all recorded
	 * variants (query params, pagination, language cookies, desktop/mobile views).
	 *
	 * @param string[] $urls Absolute URLs or root-relative paths.
	 * @param bool     $soft True = mark stale for SWR background refresh; false = hard delete.
	 * @return array{urls:string[],files:int,soft:bool}
	 */
	public static function purgeUrls( array $urls, bool $soft = false ): array {
		$paths = array();
		foreach ( $urls as $u ) {
			if ( ! is_string( $u ) || '' === trim( $u ) ) {
				continue;
			}
			$rawPath = ( false !== strpos( $u, '://' ) )
				? (string) wp_parse_url( $u, PHP_URL_PATH )
				: $u;
			$paths[] = KeyNormalizer::normalizePathForIndex( '' !== $rawPath ? $rawPath : '/' );
		}
		$paths = array_values( array_unique( $paths ) );
		if ( empty( $paths ) ) {
			return array(
				'urls'  => array(),
				'files' => 0,
				'soft'  => $soft,
			);
		}

		$targets  = array(); // "d:<hash>" or "m:<hash>" => true
		$homeHost = KeyNormalizer::normalizeHost( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

		foreach ( $paths as $normPath ) {
			// 1. Read all indexed variants under flock.
			$file = self::indexFile( $normPath );
			if ( is_file( $file ) ) {
				$fp = @fopen( $file, 'c+' );
				if ( is_resource( $fp ) ) {
					if ( @flock( $fp, LOCK_EX ) ) {
						$raw     = stream_get_contents( $fp );
						$decoded = ( is_string( $raw ) && '' !== $raw ) ? json_decode( $raw, true ) : array();
						if ( is_array( $decoded ) ) {
							foreach ( $decoded as $item ) {
								if ( is_string( $item ) && 1 === preg_match( '/^[dm]:[a-f0-9]{64}$/', $item ) ) {
									$targets[ $item ] = true;
								}
							}
						}
						if ( ! $soft ) {
							ftruncate( $fp, 0 );
							rewind( $fp );
							fwrite( $fp, '[]' );
							fflush( $fp );
						}
						@flock( $fp, LOCK_UN );
					}
					@fclose( $fp );
				}
				if ( ! $soft ) {
					@unlink( $file );
				}
			}

			// 2. Direct fallback keys for exact path (in case written before index existed).
			if ( null !== $homeHost ) {
				$variants = array( $normPath );
				if ( '/' !== $normPath && '/' === substr( $normPath, -1 ) ) {
					$variants[] = rtrim( $normPath, '/' );
				}
				foreach ( array( 'https', 'http' ) as $scheme ) {
					foreach ( $variants as $p ) {
						$h                  = hash( 'sha256', $scheme . '://' . $homeHost . $p );
						$targets[ 'd:' . $h ] = true;
						$targets[ 'm:' . $h ] = true;
					}
				}
			}
		}

		$affected = 0;
		foreach ( array_keys( $targets ) as $item ) {
			$mobile = ( 'm' === $item[0] );
			$hash   = substr( $item, 2 );
			if ( $soft ) {
				if ( CacheStore::softInvalidateByHash( $hash, $mobile ) ) {
					$affected++;
				}
			} else {
				$affected += CacheStore::deletePageByHash( $hash, $mobile );
			}
		}

		ServerBridge::purgeUrls( $paths );

		if ( function_exists( 'do_action' ) ) {
			do_action( 'evolutioncache_after_purge', $paths, $soft );
		}

		return array(
			'urls'  => $paths,
			'files' => $affected,
			'soft'  => $soft,
		);
	}

	private static function indexFile( string $normPath ): string {
		$h = hash( 'sha256', $normPath );
		return CacheStore::root() . 'index/' . substr( $h, 0, 2 ) . '/' . $h . '.json';
	}
}
