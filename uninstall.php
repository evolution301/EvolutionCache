<?php
/**
 * Uninstall: remove the drop-in, restore/remove the WP_CACHE line atomically,
 * delete all stored options & transients, clear all cron events, and wipe the
 * cache directory. Runs without the plugin loaded.
 *
 * @package FeatherCache
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/* 1. Remove our advanced-cache.php drop-in (never a foreign one). */
$__fc_dropin = WP_CONTENT_DIR . '/advanced-cache.php';
if ( file_exists( $__fc_dropin ) ) {
	$__fc_c = @file_get_contents( $__fc_dropin );
	if ( is_string( $__fc_c ) && ( false !== strpos( $__fc_c, 'Managed by EvolutionCache' ) || false !== strpos( $__fc_c, 'Managed by FeatherCache' ) ) ) {
		@unlink( $__fc_dropin );
	}
	unset( $__fc_c );
}

/* 2. Remove/restore the WP_CACHE line we touched (atomically) and clean temp files. */
foreach ( array( ABSPATH . 'wp-config.php', dirname( ABSPATH ) . '/wp-config.php' ) as $__fc_cfg ) {
	if ( ! file_exists( $__fc_cfg ) ) {
		continue;
	}
	@unlink( $__fc_cfg . '.feathercache-backup' );
	@unlink( $__fc_cfg . '.feathercache.tmp' );
	@unlink( $__fc_cfg . '.evolutioncache.tmp' );

	if ( ! is_writable( $__fc_cfg ) ) {
		continue;
	}
	$__fc_c = @file_get_contents( $__fc_cfg );
	if ( is_string( $__fc_c ) ) {
		$__fc_clean = $__fc_c;
		if ( false !== strpos( $__fc_clean, 'Added by EvolutionCache' ) || false !== strpos( $__fc_clean, 'Added by FeatherCache' ) ) {
			$__fc_clean = (string) preg_replace(
				"/^[ \t]*define\(\s*'WP_CACHE',\s*true\s*\);\s*\/\/ Added by (?:EvolutionCache|FeatherCache)\r?\n/m",
				'',
				$__fc_clean
			);
		}
		if ( false !== strpos( $__fc_clean, 'Enabled by EvolutionCache' ) || false !== strpos( $__fc_clean, 'Enabled by FeatherCache' ) ) {
			$__fc_clean = (string) preg_replace(
				"/^([ \t]*)define\(\s*'WP_CACHE',\s*true\s*\);\s*\/\/ Enabled by (?:EvolutionCache|FeatherCache)/m",
				"$1define( 'WP_CACHE', false );",
				$__fc_clean
			);
		}
		if ( '' !== $__fc_clean && $__fc_clean !== $__fc_c ) {
			$__fc_perms = @fileperms( $__fc_cfg );
			$__fc_tmp   = $__fc_cfg . '.evolutioncache.tmp';
			if ( false !== @file_put_contents( $__fc_tmp, $__fc_clean, LOCK_EX ) ) {
				if ( false !== $__fc_perms ) {
					@chmod( $__fc_tmp, $__fc_perms & 0777 );
				}
				if ( @rename( $__fc_tmp, $__fc_cfg ) && function_exists( 'opcache_invalidate' ) ) {
					@opcache_invalidate( $__fc_cfg, true );
				}
			}
			@unlink( $__fc_tmp );
		}
	}
	break;
}
unset( $__fc_c, $__fc_clean, $__fc_cfg );

/* 3. Options + transients (including feathercache_version). */
delete_option( 'feathercache_settings' );
delete_option( 'feathercache_settings_snapshot' );
delete_option( 'feathercache_safe_mode_snapshot' );
delete_option( 'feathercache_safe_mode' );
delete_option( 'feathercache_version' );
delete_option( 'feathercache_last_flush' );
delete_option( 'feathercache_last_warm' );
delete_option( 'feathercache_activated_at' );
delete_transient( 'feathercache_comment_flush' );
delete_transient( 'feathercache_install_error' );
delete_transient( 'feathercache_install_backoff' );
delete_site_transient( 'feathercache_github_release' );

/* 4. Cron hooks. */
wp_clear_scheduled_hook( 'feathercache_warmer_tick' );
wp_clear_scheduled_hook( 'feathercache_warmer_now' );
wp_clear_scheduled_hook( 'feathercache_warmer_continue' );
wp_clear_scheduled_hook( 'feathercache_config_guard' );
wp_clear_scheduled_hook( 'evolutioncache_image_queue' );
wp_clear_scheduled_hook( 'feathercache_image_queue' );

/* 5. Cache directory. */
$__fc_root = WP_CONTENT_DIR . '/cache/feathercache/';
if ( is_dir( $__fc_root ) ) {
	try {
		$__fc_it = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $__fc_root, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $__fc_it as $__fc_f ) {
			if ( $__fc_f->isDir() ) {
				@rmdir( $__fc_f->getPathname() );
			} else {
				@unlink( $__fc_f->getPathname() );
			}
		}
		@rmdir( $__fc_root );
	} catch ( Throwable $e ) { // phpcs:ignore
		// Best effort — never block uninstall.
	}
}
