<?php
/**
 * WP-CLI commands:
 *   wp evolutioncache status
 *   wp evolutioncache flush [--assets]
 *   wp evolutioncache purge <url>... [--soft]
 *   wp evolutioncache warm [--limit=200] [--budget=0] [--reset]
 *   wp evolutioncache preset <turbo|balanced|cache_only>
 *   wp evolutioncache safe-mode <on|off>
 *   wp evolutioncache rollback
 *   wp evolutioncache config
 *
 * (`wp feathercache ...` works as a legacy alias.)
 *
 * @package FeatherCache
 */

namespace FeatherCache;

defined( 'ABSPATH' ) || exit;

final class Cli {

	public static function register(): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			return;
		}
		\WP_CLI::add_command( 'evolutioncache', array( __CLASS__, 'dispatch' ) );
		\WP_CLI::add_command( 'feathercache', array( __CLASS__, 'dispatch' ) );
	}

	/**
	 * Manage EvolutionCache.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : status | flush | purge | warm | preset | safe-mode | rollback | config | check-update
	 *
	 * [<urls>...]
	 * : URLs/paths for `purge`, preset name for `preset`, or on/off for `safe-mode`.
	 *
	 * [--assets]
	 * : Also clear generated assets/ directory on `flush`.
	 *
	 * [--soft]
	 * : Mark purged URLs stale for SWR rebuild instead of hard deleting.
	 *
	 * [--limit=<n>]
	 * : Max URLs to warm (default 200 in CLI).
	 *
	 * [--budget=<seconds>]
	 * : Time budget in seconds for `warm` (0 = unlimited in CLI).
	 *
	 * [--reset]
	 * : Reset warmer cursor and rebuild queue from scratch.
	 *
	 * @param array<int,string>   $args      Positional args.
	 * @param array<string,mixed> $assocArgs Flags.
	 */
	public static function dispatch( array $args, array $assocArgs = array() ): void {
		$action = isset( $args[0] ) ? sanitize_key( $args[0] ) : 'status';

		switch ( $action ) {
			case 'flush':
				$includeAssets = ! empty( $assocArgs['assets'] );
				CacheStore::flush( $includeAssets );
				Dropin::writeConfig();
				\WP_CLI::success( $includeAssets ? 'Cache and assets flushed.' : 'Cache flushed.' );
				break;

			case 'purge':
				$urls = array_slice( $args, 1 );
				if ( empty( $urls ) ) {
					\WP_CLI::error( 'Usage: wp evolutioncache purge <url-or-path> [...] [--soft]' );
				}
				$soft = ! empty( $assocArgs['soft'] );
				$res  = PurgeIndex::purgeUrls( $urls, $soft );
				\WP_CLI::success(
					sprintf(
						'%s %d URL(s) (%d file(s) affected).',
						$soft ? 'Soft-purged' : 'Purged',
						count( $res['urls'] ),
						(int) $res['files']
					)
				);
				break;

			case 'warm':
				$limit  = isset( $assocArgs['limit'] ) ? absint( $assocArgs['limit'] ) : 0;
				$budget = isset( $assocArgs['budget'] ) ? absint( $assocArgs['budget'] ) : 0;
				$reset  = ! empty( $assocArgs['reset'] );
				$st     = Warmer::run( $limit, $reset, false, $budget );
				\WP_CLI::success(
					sprintf(
						'Warm-up %s: total=%d, done=%d, skipped=%d, failed=%d.',
						! empty( $st['running'] ) ? 'paused (cursor saved)' : 'finished',
						(int) $st['total'],
						(int) $st['done'],
						(int) $st['skipped'],
						(int) $st['failed']
					)
				);
				break;

			case 'config':
				Dropin::writeConfig();
				Dropin::ensureRuntime( true );
				\WP_CLI::success( 'Runtime config & drop-in refreshed.' );
				break;

			case 'preset':
				$slug         = isset( $args[1] ) ? sanitize_key( $args[1] ) : '';
				$prevSuppress = Admin::$suppressAutoFlush;
				Admin::$suppressAutoFlush = true;
				try {
					$applied = Options::applyPreset( $slug, true, 'cli_preset_' . $slug );
				} finally {
					Admin::$suppressAutoFlush = $prevSuppress;
				}
				if ( null === $applied ) {
					\WP_CLI::error( 'Usage: wp evolutioncache preset <turbo|balanced|cache_only>' );
				}
				CacheStore::flush( false );
				Dropin::writeConfig();
				Dropin::ensureRuntime( true );
				Warmer::syncSchedule();
				\WP_CLI::success( 'Preset applied: ' . $slug . ' (snapshot saved, cache flushed).' );
				break;

			case 'safe-mode':
				$mode = isset( $args[1] ) ? strtolower( trim( (string) $args[1] ) ) : '';
				if ( 'on' === $mode || '1' === $mode || 'enable' === $mode ) {
					$prevSuppress             = Admin::$suppressAutoFlush;
					Admin::$suppressAutoFlush = true;
					try {
						Options::enterSafeMode( 'cli_safe_mode' );
					} finally {
						Admin::$suppressAutoFlush = $prevSuppress;
					}
					CacheStore::flush( false );
					Dropin::writeConfig();
					Dropin::ensureRuntime( true );
					Warmer::syncSchedule();
					\WP_CLI::success( 'Emergency Safe Mode ENABLED (zero frontend rewrites, isolated snapshot saved, cache flushed).' );
				} elseif ( 'off' === $mode || '0' === $mode || 'disable' === $mode ) {
					if ( ! Options::isSafeMode() ) {
						\WP_CLI::success( 'Emergency Safe Mode is already OFF (no changes made).' );
						break;
					}
					$prevSuppress             = Admin::$suppressAutoFlush;
					Admin::$suppressAutoFlush = true;
					try {
						Options::exitSafeMode();
					} finally {
						Admin::$suppressAutoFlush = $prevSuppress;
					}
					CacheStore::flush( false );
					Dropin::writeConfig();
					Dropin::ensureRuntime( true );
					Warmer::syncSchedule();
					\WP_CLI::success( 'Emergency Safe Mode DISABLED (pre-emergency snapshot restored, cache flushed).' );
				} else {
					\WP_CLI::error( 'Usage: wp evolutioncache safe-mode <on|off>' );
				}
				break;

			case 'rollback':
				$prevSuppress             = Admin::$suppressAutoFlush;
				Admin::$suppressAutoFlush = true;
				try {
					$restored = Options::restoreSnapshot();
				} finally {
					Admin::$suppressAutoFlush = $prevSuppress;
				}
				if ( null === $restored ) {
					\WP_CLI::error( 'No saved settings snapshot available to restore.' );
				}
				CacheStore::flush( false );
				Dropin::writeConfig();
				Dropin::ensureRuntime( true );
				Warmer::syncSchedule();
				\WP_CLI::success( 'Previous settings snapshot restored and cache flushed.' );
				break;

			case 'check-update':
				$u = Updater::forceCheck();
				if ( ! $u['ok'] ) {
					\WP_CLI::warning( 'Could not reach GitHub Releases API (current v' . $u['current'] . ').' );
				} elseif ( $u['update_available'] ) {
					\WP_CLI::success( 'Update available: v' . $u['current'] . ' -> v' . $u['latest'] . ' (' . $u['url'] . '). Run: wp plugin update feathercache' );
				} else {
					\WP_CLI::success( 'EvolutionCache is up to date (v' . $u['current'] . ', latest GitHub release v' . $u['latest'] . ').' );
				}
				break;

			case 'status':
			default:
				$s     = Options::all();
				$stats = CacheStore::stats();
				$w     = Warmer::status();
				\WP_CLI::line( 'version:      ' . FEATHERCACHE_VERSION );
				\WP_CLI::line( 'preset:       ' . Options::detectPreset( $s ) );
				\WP_CLI::line( 'safe_mode:    ' . ( Options::isSafeMode() ? 'ON' : 'off' ) );
				\WP_CLI::line( 'page_cache:   ' . ( ! empty( $s['page_cache'] ) ? 'on' : 'off' ) );
				\WP_CLI::line( 'dropin:       ' . ( Dropin::isOurs() ? ( Dropin::isCurrentVersion() ? 'ok (v' . FEATHERCACHE_VERSION . ')' : 'outdated' ) : ( Dropin::foreignDropinExists() ? 'CONFLICT (foreign advanced-cache.php)' : 'missing' ) ) );
				\WP_CLI::line( 'WP_CACHE:     ' . ( defined( 'WP_CACHE' ) && constant( 'WP_CACHE' ) ? 'true' : 'false' ) );
				\WP_CLI::line( 'brotli:       ' . ( function_exists( 'brotli_compress' ) ? 'available' : 'unavailable (gzip fallback)' ) );
				\WP_CLI::line( 'litespeed:    ' . ( ServerBridge::isLiteSpeed() ? 'detected' : 'no' ) );
				\WP_CLI::line( 'purge_mode:   ' . $s['purge_mode'] );
				\WP_CLI::line( 'cache_swr:    ' . (int) $s['cache_swr'] . 's' );
				\WP_CLI::line( 'files:        ' . $stats['files'] . ' (' . size_format( $stats['bytes'] ) . ')' );
				\WP_CLI::line( 'last_flush:   ' . ( get_option( 'feathercache_last_flush' ) ? date_i18n( 'Y-m-d H:i:s', (int) get_option( 'feathercache_last_flush' ) ) : 'never' ) );
				\WP_CLI::line( 'last_warm:    ' . ( get_option( 'feathercache_last_warm' ) ? date_i18n( 'Y-m-d H:i:s', (int) get_option( 'feathercache_last_warm' ) ) : 'never' ) );
				\WP_CLI::line( 'warmer_queue: ' . $w['done'] . '/' . $w['total'] . ' done, ' . $w['skipped'] . ' skipped, ' . $w['failed'] . ' failed' );
				break;
		}
	}
}

Cli::register();
