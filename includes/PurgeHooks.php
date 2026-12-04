<?php
/**
 * Smart content-change invalidation hooks (v2.0).
 *
 * Replaces blind full-site flushes with per-request deduplicated, shutdown-batched
 * targeted URL purging (post + TranslatePress language variants + homepages +
 * term/post-type archives + adjacent posts) while reserving full hard flushes
 * strictly for global structural changes (theme/plugin/customizer upgrades).
 *
 * @package FeatherCache
 */

namespace FeatherCache;

defined( 'ABSPATH' ) || exit;

final class PurgeHooks {

	/** @var bool */
	private static $shutdownBound = false;

	/** @var bool */
	private static $pendingFull = false;

	/** @var bool */
	private static $pendingSoftAll = false;

	/** @var string[] */
	private static $pendingUrls = array();

	public static function boot(): void {
		$sett = Options::all();
		if ( empty( $sett['page_cache'] ) || empty( $sett['purge_on_save'] ) ) {
			return;
		}

		add_action( 'transition_post_status', array( __CLASS__, 'onPostTransition' ), 10, 3 );
		add_action( 'before_delete_post', array( __CLASS__, 'onBeforeDeletePost' ), 10, 1 );
		add_action( 'comment_post', array( __CLASS__, 'onComment' ), 10, 2 );
		add_action( 'transition_comment_status', array( __CLASS__, 'onCommentStatusTransition' ), 10, 3 );
		add_action( 'edited_term', array( __CLASS__, 'onTermChange' ), 10, 3 );
		add_action( 'pre_delete_term', array( __CLASS__, 'onPreDeleteTerm' ), 10, 2 );
		add_action( 'wp_update_nav_menu', array( __CLASS__, 'queueFullFlush' ) );

		// Global storefront / structural changes -> full hard flush.
		add_action( 'switch_theme', array( __CLASS__, 'queueFullFlush' ) );
		add_action( 'activated_plugin', array( __CLASS__, 'queueFullFlush' ) );
		add_action( 'deactivated_plugin', array( __CLASS__, 'queueFullFlush' ) );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'onUpgraderComplete' ), 10, 2 );
		add_action( 'customize_save_after', array( __CLASS__, 'queueFullFlush' ) );

		// Elementor CSS/data clear & editor save invalidation.
		add_action( 'elementor/core/files/clear_cache', array( __CLASS__, 'queueFullFlush' ) );
		add_action( 'elementor/editor/after_save', array( __CLASS__, 'onElementorSave' ), 10, 2 );

		// WooCommerce: targeted product/stock invalidation ONLY (never nuke whole site on every order!).
		add_action( 'woocommerce_update_product', array( __CLASS__, 'onProductChange' ), 10, 1 );
		add_action( 'woocommerce_product_set_stock', array( __CLASS__, 'onProductChange' ), 10, 1 );
		add_action( 'woocommerce_variation_set_stock', array( __CLASS__, 'onProductChange' ), 10, 1 );
	}

	public static function onPostTransition( string $newStatus, string $oldStatus, object $post ): void {
		if ( 'publish' !== $newStatus && 'publish' !== $oldStatus ) {
			return;
		}
		if ( ! isset( $post->post_type ) ) {
			return;
		}
		if ( 'elementor_library' === $post->post_type ) {
			self::queueFullFlush();
			return;
		}
		$type = function_exists( 'get_post_type_object' ) ? get_post_type_object( $post->post_type ) : null;
		if ( $type && empty( $type->public ) ) {
			return;
		}

		if ( self::isFullMode() ) {
			self::queueFullFlush();
			return;
		}

		$urls = self::collectRelatedPostUrls( $post );
		self::queueUrls( $urls );
	}

	/**
	 * Elementor editor save: global templates/kits/popups (`elementor_library`)
	 * trigger a full flush; published public posts/pages purge targeted URLs.
	 *
	 * @param int|string $postId
	 * @param mixed      $editorData
	 */
	public static function onElementorSave( $postId, $editorData = array() ): void {
		$id = (int) $postId;
		if ( $id <= 0 || ! function_exists( 'get_post' ) ) {
			return;
		}
		$post = get_post( $id );
		if ( ! is_object( $post ) || ! isset( $post->post_type, $post->post_status ) ) {
			return;
		}
		if ( 'publish' !== $post->post_status ) {
			return;
		}
		if ( 'elementor_library' === $post->post_type ) {
			self::queueFullFlush();
			return;
		}
		$type = function_exists( 'get_post_type_object' ) ? get_post_type_object( $post->post_type ) : null;
		if ( $type && empty( $type->public ) ) {
			return;
		}
		if ( self::isFullMode() ) {
			self::queueFullFlush();
			return;
		}
		self::queueUrls( self::collectRelatedPostUrls( $post ) );
	}

	/**
	 * Only approved comments invalidate the post + homepage, throttled to 1/60s.
	 *
	 * @param int|string $commentId
	 * @param int|string $approved
	 */
	public static function onComment( $commentId, $approved ): void {
		if ( 1 !== (int) $approved && '1' !== $approved ) {
			return;
		}
		if ( get_transient( 'feathercache_comment_flush' ) ) {
			return;
		}
		set_transient( 'feathercache_comment_flush', 1, 60 );

		if ( self::isFullMode() ) {
			self::queueFullFlush();
			return;
		}

		$urls = self::homeUrls();
		if ( function_exists( 'get_comment' ) && function_exists( 'get_permalink' ) ) {
			$c = get_comment( (int) $commentId );
			if ( is_object( $c ) && ! empty( $c->comment_post_ID ) ) {
				$link = get_permalink( (int) $c->comment_post_ID );
				if ( is_string( $link ) && '' !== $link ) {
					$urls[] = $link;
				}
			}
		}
		self::queueUrls( self::expandMultilingualUrls( $urls ) );
	}

	/**
	 * Force-deleted published posts bypass transition_post_status; capture before deletion.
	 *
	 * @param int $postId
	 */
	public static function onBeforeDeletePost( $postId ): void {
		if ( ! function_exists( 'get_post' ) ) {
			return;
		}
		$post = get_post( (int) $postId );
		if ( is_object( $post ) && isset( $post->post_status ) && 'publish' === $post->post_status ) {
			self::onPostTransition( 'trash', 'publish', $post );
		}
	}

	/**
	 * Comment approved/unapproved/trashed in wp-admin.
	 *
	 * @param string $newStatus
	 * @param string $oldStatus
	 * @param object $comment
	 */
	public static function onCommentStatusTransition( $newStatus, $oldStatus, $comment ): void {
		if ( 'approved' !== $newStatus && 'approved' !== $oldStatus ) {
			return;
		}
		if ( self::isFullMode() ) {
			self::queueFullFlush();
			return;
		}
		$urls = self::homeUrls();
		if ( is_object( $comment ) && ! empty( $comment->comment_post_ID ) && function_exists( 'get_permalink' ) ) {
			$link = get_permalink( (int) $comment->comment_post_ID );
			if ( is_string( $link ) && '' !== $link ) {
				$urls[] = $link;
			}
		}
		self::queueUrls( self::expandMultilingualUrls( $urls ) );
	}

	/**
	 * Term deleted: pre_delete_term fires BEFORE DB deletion so get_term_link() still resolves.
	 *
	 * @param int    $termId
	 * @param string $taxonomy
	 */
	public static function onPreDeleteTerm( $termId = 0, $taxonomy = '' ): void {
		self::onTermChange( $termId, 0, $taxonomy );
	}

	/**
	 * Term edited/deleted: purge that term archive + homepages.
	 *
	 * @param int    $termId
	 * @param int    $ttId
	 * @param string $taxonomy
	 */
	public static function onTermChange( $termId = 0, $ttId = 0, $taxonomy = '' ): void {
		if ( self::isFullMode() ) {
			self::queueFullFlush();
			return;
		}

		$urls = self::homeUrls();
		if ( $termId && '' !== $taxonomy && function_exists( 'get_term_link' ) ) {
			$link = get_term_link( (int) $termId, (string) $taxonomy );
			if ( is_string( $link ) && '' !== $link ) {
				$urls[] = $link;
			}
		}
		self::queueUrls( self::expandMultilingualUrls( $urls ) );
	}

	/**
	 * WooCommerce product or stock change: purge only that product, its parent
	 * (for variations), its category archives, and the shop page.
	 *
	 * @param int|object $productOrId
	 */
	public static function onProductChange( $productOrId ): void {
		if ( self::isFullMode() ) {
			self::queueFullFlush();
			return;
		}

		$postId = 0;
		if ( is_numeric( $productOrId ) ) {
			$postId = (int) $productOrId;
		} elseif ( is_object( $productOrId ) ) {
			if ( method_exists( $productOrId, 'get_parent_id' ) && (int) $productOrId->get_parent_id() > 0 ) {
				$postId = (int) $productOrId->get_parent_id();
			} elseif ( method_exists( $productOrId, 'get_id' ) ) {
				$postId = (int) $productOrId->get_id();
			}
		}

		$urls = self::homeUrls();
		if ( function_exists( 'wc_get_page_permalink' ) ) {
			$shop = wc_get_page_permalink( 'shop' );
			if ( is_string( $shop ) && '' !== $shop ) {
				$urls[] = $shop;
			}
		}
		if ( $postId > 0 && function_exists( 'get_post' ) ) {
			$post = get_post( $postId );
			if ( is_object( $post ) ) {
				$urls = array_merge( $urls, self::collectRelatedPostUrls( $post ) );
			}
		}
		self::queueUrls( $urls );
	}

	/**
	 * Handle WordPress upgrader completion without destructive cache wipes:
	 *  - Ignore non-update actions and translation-only updates.
	 *  - Skip EvolutionCache self-updates (`feathercache/feathercache.php` alone).
	 *  - Soft-expire all cached pages for SWR refresh when smart mode + SWR > 0;
	 *    fall back to hard full flush when purge_mode=full or cache_swr=0.
	 *
	 * @param mixed $upgrader
	 * @param mixed $options
	 */
	public static function onUpgraderComplete( $upgrader = null, $options = array() ): void {
		if ( is_array( $options ) ) {
			if ( 'update' !== ( $options['action'] ?? '' ) || 'translation' === ( $options['type'] ?? '' ) ) {
				return;
			}
			if ( 'plugin' === ( $options['type'] ?? '' ) ) {
				$updated = array();
				if ( isset( $options['plugins'] ) && is_array( $options['plugins'] ) ) {
					foreach ( $options['plugins'] as $p ) {
						if ( is_string( $p ) && '' !== trim( $p ) ) {
							$updated[] = trim( $p );
						}
					}
				} elseif ( isset( $options['plugin'] ) && is_string( $options['plugin'] ) && '' !== trim( $options['plugin'] ) ) {
					$updated[] = trim( $options['plugin'] );
				}
				$updated  = array_values( array_unique( $updated ) );
				$selfBase = class_exists( Updater::class ) ? Updater::pluginBasename() : 'feathercache/feathercache.php';
				if ( 1 === count( $updated ) && $selfBase === $updated[0] ) {
					return;
				}
			}
		}

		$sett = Options::all();
		if ( ! self::isFullMode() && (int) ( $sett['cache_swr'] ?? 0 ) > 0 ) {
			self::queueSoftFlushAll();
			return;
		}

		self::queueFullFlush();
	}

	public static function queueSoftFlushAll(): void {
		self::$pendingSoftAll = true;
		self::bindShutdown();
	}

	public static function queueFullFlush(): void {
		self::$pendingFull = true;
		self::bindShutdown();
	}

	/**
	 * @param string[] $urls
	 */
	public static function queueUrls( array $urls ): void {
		foreach ( $urls as $u ) {
			if ( is_string( $u ) && '' !== trim( $u ) ) {
				self::$pendingUrls[] = $u;
			}
		}
		if ( ! empty( self::$pendingUrls ) ) {
			self::bindShutdown();
		}
	}

	/**
	 * Execute deduplicated purge once at shutdown.
	 */
	public static function dispatchShutdown(): void {
		$full    = self::$pendingFull;
		$softAll = self::$pendingSoftAll;
		$urls    = array_values( array_unique( self::$pendingUrls ) );

		self::$pendingFull    = false;
		self::$pendingSoftAll = false;
		self::$pendingUrls    = array();

		if ( $full ) {
			CacheStore::flush( false, ! defined( 'WP_UNINSTALL_PLUGIN' ) );
			return;
		}

		if ( $softAll ) {
			$expiredCount = CacheStore::softFlushAll();
			if ( $expiredCount > 0 && ! defined( 'WP_UNINSTALL_PLUGIN' ) && class_exists( Warmer::class ) ) {
				Warmer::requestWarm( 0, true );
			}
			return;
		}

		if ( ! empty( $urls ) ) {
			$res = PurgeIndex::purgeUrls( $urls, false );
			if ( ! empty( $res['urls'] ) && class_exists( Warmer::class ) ) {
				$abs = array();
				foreach ( $res['urls'] as $p ) {
					$abs[] = self::pathToHomeUrl( $p );
				}
				Warmer::enqueuePriority( $abs );
				Warmer::requestWarm( 0, false );
			}
		}
	}

	/**
	 * Backwards-compatible immediate flush helper.
	 */
	public static function flush(): void {
		CacheStore::flush( false );
	}

	private static function bindShutdown(): void {
		if ( ! self::$shutdownBound ) {
			self::$shutdownBound = true;
			add_action( 'shutdown', array( __CLASS__, 'dispatchShutdown' ), 20 );
		}
	}

	private static function isFullMode(): bool {
		$sett = Options::all();
		return isset( $sett['purge_mode'] ) && 'full' === $sett['purge_mode'];
	}

	/**
	 * Gather post permalink, homepages, posts page, taxonomy archives, post type
	 * archive, adjacent posts, and TranslatePress language variants.
	 *
	 * @return string[]
	 */
	private static function collectRelatedPostUrls( object $post ): array {
		$urls   = self::homeUrls();
		$postId = isset( $post->ID ) ? (int) $post->ID : 0;

		if ( $postId > 0 && function_exists( 'get_permalink' ) ) {
			$link = get_permalink( $postId );
			if ( is_string( $link ) && '' !== $link ) {
				$urls[] = $link;
			}
		}

		// Posts (blog) page.
		$postsPage = (int) get_option( 'page_for_posts', 0 );
		if ( $postsPage > 0 && function_exists( 'get_permalink' ) ) {
			$blog = get_permalink( $postsPage );
			if ( is_string( $blog ) && '' !== $blog ) {
				$urls[] = $blog;
			}
		}

		// Post type archive.
		if ( isset( $post->post_type ) && function_exists( 'get_post_type_archive_link' ) ) {
			$archive = get_post_type_archive_link( (string) $post->post_type );
			if ( is_string( $archive ) && '' !== $archive ) {
				$urls[] = $archive;
			}
		}

		// Public taxonomy term archives (capped at 15 terms to avoid pathological fan-out).
		if ( $postId > 0 && isset( $post->post_type ) && function_exists( 'get_object_taxonomies' ) && function_exists( 'wp_get_post_terms' ) && function_exists( 'get_term_link' ) ) {
			$taxes = get_object_taxonomies( (string) $post->post_type, 'objects' );
			$added = 0;
			if ( is_array( $taxes ) ) {
				foreach ( $taxes as $tax ) {
					if ( empty( $tax->public ) || $added >= 15 ) {
						continue;
					}
					$terms = wp_get_post_terms( $postId, $tax->name );
					if ( is_array( $terms ) ) {
						foreach ( $terms as $term ) {
							if ( $added >= 15 ) {
								break;
							}
							$tlink = get_term_link( $term );
							if ( is_string( $tlink ) && '' !== $tlink ) {
								$urls[] = $tlink;
								$added++;
							}
						}
					}
				}
			}
		}

		// Expand TranslatePress language prefixes for every related URL.
		$urls = self::expandMultilingualUrls( $urls );

		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'evolutioncache_purge_related_urls', $urls, $postId );
			if ( is_array( $filtered ) ) {
				$urls = $filtered;
			}
		}

		return array_values( array_unique( $urls ) );
	}

	/**
	 * Homepage + all TranslatePress language homepages.
	 *
	 * @return string[]
	 */
	private static function homeUrls(): array {
		$urls = array( Dropin::canonicalHomeUrl( '/' ) );
		foreach ( Dropin::detectLangPrefixes() as $slug ) {
			$urls[] = Dropin::canonicalHomeUrl( '/' . $slug . '/' );
		}
		return $urls;
	}

	/**
	 * Strip WordPress subdirectory base path (if any) from a full URL path so
	 * canonicalHomeUrl() never produces doubled `/subdir/subdir/...` URLs.
	 */
	private static function stripHomeBasePath( string $absPath ): string {
		$absPath  = '' !== $absPath ? $absPath : '/';
		$homeBase = Dropin::homeBase();
		if ( '' !== $homeBase ) {
			if ( $absPath === $homeBase ) {
				return '/';
			}
			if ( 0 === strpos( $absPath, $homeBase . '/' ) ) {
				$rel = substr( $absPath, strlen( $homeBase ) );
				return '' !== $rel ? $rel : '/';
			}
		}
		return $absPath;
	}

	/**
	 * Convert a full URL path (potentially already including a WP subdirectory base)
	 * back into a canonical absolute site URL without doubling the subdirectory.
	 */
	private static function pathToHomeUrl( string $absPath ): string {
		return Dropin::canonicalHomeUrl( $absPath );
	}

	/**
	 * Given a set of site URLs, add translated prefix variants (e.g. /es/..., /ar/...).
	 *
	 * @param string[] $urls
	 * @return string[]
	 */
	private static function expandMultilingualUrls( array $urls ): array {
		$prefixes = Dropin::detectLangPrefixes();
		if ( empty( $prefixes ) ) {
			return $urls;
		}
		$out = $urls;
		foreach ( $urls as $u ) {
			$rawPath = ( false !== strpos( $u, '://' ) ) ? (string) wp_parse_url( $u, PHP_URL_PATH ) : $u;
			$relPath = self::stripHomeBasePath( '' !== $rawPath ? $rawPath : '/' );
			if ( KeyNormalizer::hasExplicitLangPrefix( $relPath, $prefixes ) ) {
				continue;
			}
			foreach ( $prefixes as $slug ) {
				$out[] = Dropin::canonicalHomeUrl( '/' . $slug . ( '/' === $relPath ? '/' : $relPath ) );
			}
		}
		return array_values( array_unique( $out ) );
	}
}
