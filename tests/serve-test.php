<?php
/**
 * EvolutionCache v2.0 Drop-in E2E HTTP Serve Tests (Phase B):
 *
 * Spawns an ephemeral local `php -S 127.0.0.1:<port>` server running the REAL
 * `advanced-cache.php` drop-in so HTTP status codes, response headers, ETag 304,
 * Gzip delivery, combined Vary, Early Hints `Link:`, TranslatePress cookie
 * s-maxage suppression, SWR strict no-store STALE headers, hard-flush MISS,
 * and `/feedback/` vs `/blog/feed/` are verified over real TCP HTTP!
 *
 * Always terminates its temporary server cleanly on exit.
 *
 * @package FeatherCache
 */

// phpcs:ignoreFile

define( 'ABSPATH', dirname( __DIR__ ) . '/tests/tmp/serve-wp/' );
define( 'WP_CONTENT_DIR', dirname( __DIR__ ) . '/tests/tmp/serve-wp/wp-content' );

require __DIR__ . '/wp-stubs.php';

define( 'FEATHERCACHE_CACHE_DIR', WP_CONTENT_DIR . '/cache/feathercache/' );
define( 'FEATHERCACHE_DIR', dirname( __DIR__ ) . '/' );

// Dynamically parse FEATHERCACHE_VERSION from feathercache.php so serve tests never drift.
$__serveMainSrc = (string) file_get_contents( FEATHERCACHE_DIR . 'feathercache.php' );
$__serveVer     = '2.1.0';
if ( preg_match( "/define\(\s*'FEATHERCACHE_VERSION',\s*'([^']+)'\s*\)/", $__serveMainSrc, $__svm ) ) {
	$__serveVer = $__svm[1];
}
define( 'FEATHERCACHE_VERSION', $__serveVer );

require FEATHERCACHE_DIR . 'includes/KeyNormalizer.php';
require FEATHERCACHE_DIR . 'includes/Options.php';
require FEATHERCACHE_DIR . 'includes/ServerBridge.php';
require FEATHERCACHE_DIR . 'includes/PurgeIndex.php';
require FEATHERCACHE_DIR . 'includes/CacheStore.php';
require FEATHERCACHE_DIR . 'includes/CacheKey.php';
require FEATHERCACHE_DIR . 'includes/CacheRules.php';
require FEATHERCACHE_DIR . 'includes/Dropin.php';

$pass = 0;
$fail = 0;
function check_serve( string $name, bool $cond ): void {
	global $pass, $fail;
	if ( $cond ) {
		$pass++;
		echo "PASS  {$name}\n";
	} else {
		$fail++;
		echo "FAIL  {$name}\n";
	}
}

// Pick an available loopback port cleanly.
$probe = @stream_socket_server( 'tcp://127.0.0.1:0', $errno, $errstr );
if ( ! is_resource( $probe ) ) {
	fwrite( STDERR, "Failed to allocate ephemeral loopback port: {$errstr}\n" );
	exit( 1 );
}
$addr = stream_socket_get_name( $probe, false );
fclose( $probe );
$port = (int) substr( (string) $addr, strrpos( (string) $addr, ':' ) + 1 );

// Seed deterministic cache entries matching host 127.0.0.1 (http) and example.test (https).
$sett = array_merge(
	\FeatherCache\Options::defaults(),
	array(
		'page_cache'   => 1,
		'cache_ttl'    => 3600,
		'cache_swr'    => 86400,
		'mobile_cache' => 0,
		'gzip'         => 1,
		'brotli'       => 1,
		'serve_header' => 1,
	)
);
$GLOBALS['__options']['feathercache_settings'] = $sett;
\FeatherCache\CacheStore::initDirs( true );
\FeatherCache\Dropin::install();

$expectedHtml = is_file( __DIR__ . '/expected.html' )
	? (string) file_get_contents( __DIR__ . '/expected.html' )
	: '<!DOCTYPE html><html><body><h1>EvolutionCache v2.0 Serve Test</h1></body></html>';

// 1. Fresh homepage (desktop) with Early Hints Link header.
$homeKey = 'http://127.0.0.1/';
\FeatherCache\CacheStore::writePage(
	$homeKey,
	$expectedHtml,
	3600,
	false,
	'text/html; charset=UTF-8',
	array(
		'url'           => '/',
		'preload_links' => array( '</wp-content/uploads/hero.webp>; rel=preload; as=image; fetchpriority=high' ),
	)
);

// 2. /feedback/ cached page (must HIT, NOT be excluded as /feed).
$fbKey = 'http://127.0.0.1/feedback/';
\FeatherCache\CacheStore::writePage( $fbKey, '<html><body>FEEDBACK_OK</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/feedback/' ) );

// 3. TranslatePress cookie-keyed root page (must suppress s-maxage!).
$trpKey = 'http://127.0.0.1/|trp:ar';
\FeatherCache\CacheStore::writePage(
	$trpKey,
	'<html lang="ar" dir="rtl"><body>AR_COOKIE_VIEW</body></html>',
	3600,
	false,
	'text/html; charset=UTF-8',
	array(
		'url'        => '/',
		'trp_cookie' => true,
	)
);

// 4. Stale page within SWR window (soft-purged + fresh lock cooldown so drop-in serves STALE).
$staleKey = 'http://127.0.0.1/stale-swr/';
\FeatherCache\CacheStore::writePage( $staleKey, '<html><body>STALE_BODY</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/stale-swr/' ) );
$staleHash = hash( 'sha256', $staleKey );
\FeatherCache\CacheStore::softInvalidateByHash( $staleHash, false );
// Simulate another worker already triggered revalidation 5s ago -> immediate STALE serve.
file_put_contents( \FeatherCache\CacheStore::root() . 'locks/' . $staleHash . '.lock', (string) ( time() - 5 ) );

// 5. Hard-flushed page (old generation) -> MUST return MISS, NEVER serve stale!
$oldGenKey = 'http://127.0.0.1/old-gen/';
\FeatherCache\CacheStore::writePage( $oldGenKey, '<html><body>OLD_GEN_BODY</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/old-gen/' ) );
$oldMetaPath         = \FeatherCache\CacheStore::metaPath( false, $oldGenKey );
$oldMeta             = json_decode( (string) file_get_contents( $oldMetaPath ), true );
$oldMeta['g']        = (int) $oldMeta['g'] - 1;
file_put_contents( $oldMetaPath, json_encode( $oldMeta ) );

// Write minimal router script inside isolated tests/tmp/serve-wp/ that loads the REAL installed drop-in.
$routerPath = ABSPATH . 'serve-router.php';
$routerCode = "<?php\n"
	. "define( 'ABSPATH', " . var_export( ABSPATH, true ) . " );\n"
	. "define( 'WP_CONTENT_DIR', " . var_export( WP_CONTENT_DIR, true ) . " );\n"
	. "include WP_CONTENT_DIR . '/advanced-cache.php';\n"
	. "http_response_code( 200 );\n"
	. "header( 'Content-Type: text/plain; charset=UTF-8' );\n"
	. "echo 'FC-MISS';\n";
file_put_contents( $routerPath, $routerCode );

// Spawn built-in PHP server directly (array form bypasses cmd.exe/sh so proc_terminate kills php -S cleanly).
// Capture stderr to a temporary log file so we assert ZERO PHP Warnings/Notices/Deprecations across every live drop-in request!
$devNull   = ( DIRECTORY_SEPARATOR === '\\' ) ? 'NUL' : '/dev/null';
$errLog    = WP_CONTENT_DIR . '/serve-stderr.log';
@unlink( $errLog );
$cmd       = array( PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_reporting=' . E_ALL, '-S', '127.0.0.1:' . $port, $routerPath );
$spec      = array(
	0 => array( 'file', $devNull, 'r' ),
	1 => array( 'file', $devNull, 'w' ),
	2 => array( 'file', $errLog, 'w' ),
);
$proc = proc_open( $cmd, $spec, $pipes );
if ( ! is_resource( $proc ) ) {
	fwrite( STDERR, "Failed to start php -S for serve-test.php\n" );
	exit( 1 );
}

register_shutdown_function(
	function () use ( $proc, $errLog ) {
		if ( is_resource( $proc ) ) {
			@proc_terminate( $proc, 9 );
			@proc_close( $proc );
		}
		@unlink( $errLog );
	}
);

// Wait up to 3s for server socket to listen.
$ready = false;
for ( $i = 0; $i < 60; $i++ ) {
	$s = @fsockopen( '127.0.0.1', $port, $e1, $e2, 0.1 );
	if ( is_resource( $s ) ) {
		fclose( $s );
		$ready = true;
		break;
	}
	usleep( 50000 );
}
if ( ! $ready ) {
	fwrite( STDERR, "Timed out waiting for php -S on port {$port}\n" );
	exit( 1 );
}

/**
 * Perform a raw TCP HTTP/1.1 request and return [status, headersMap(lowercased => string[]), body].
 *
 * @param array<string,string> $reqHeaders
 * @return array{status:int,headers:array<string,string[]>,body:string}
 */
function fc_http_req( int $port, string $method, string $path, array $reqHeaders = array() ): array {
	$sock = fsockopen( '127.0.0.1', $port, $e1, $e2, 2.0 );
	if ( ! is_resource( $sock ) ) {
		return array( 'status' => 0, 'headers' => array(), 'body' => '' );
	}
	stream_set_timeout( $sock, 3 );
	$raw  = "{$method} {$path} HTTP/1.1\r\n";
	$raw .= "Host: 127.0.0.1:{$port}\r\n";
	foreach ( $reqHeaders as $k => $v ) {
		$raw .= "{$k}: {$v}\r\n";
	}
	$raw .= "Connection: close\r\n\r\n";
	fwrite( $sock, $raw );

	$resp = '';
	while ( ! feof( $sock ) ) {
		$chunk = fread( $sock, 8192 );
		if ( false === $chunk || '' === $chunk ) {
			break;
		}
		$resp .= $chunk;
	}
	fclose( $sock );

	$sep = strpos( $resp, "\r\n\r\n" );
	if ( false === $sep ) {
		return array( 'status' => 0, 'headers' => array(), 'body' => $resp );
	}
	$headRaw = substr( $resp, 0, $sep );
	$body    = substr( $resp, $sep + 4 );
	$lines   = explode( "\r\n", $headRaw );
	$status  = 0;
	if ( preg_match( '/HTTP\/1\.[01]\s+(\d{3})/', (string) array_shift( $lines ), $m ) ) {
		$status = (int) $m[1];
	}
	$headers = array();
	foreach ( $lines as $line ) {
		$colon = strpos( $line, ':' );
		if ( false === $colon ) {
			continue;
		}
		$name               = strtolower( trim( substr( $line, 0, $colon ) ) );
		$val                = trim( substr( $line, $colon + 1 ) );
		$headers[ $name ][] = $val;
	}
	return array(
		'status'  => $status,
		'headers' => $headers,
		'body'    => $body,
	);
}

function fc_hdr( array $res, string $name ): string {
	$k = strtolower( $name );
	return isset( $res['headers'][ $k ] ) ? implode( ' | ', $res['headers'][ $k ] ) : '';
}

// --- Scenario A: Fresh plain HIT + Early Hints Link + headers ---
$r1 = fc_http_req( $port, 'GET', '/', array( 'Accept-Encoding' => 'identity' ) );
check_serve( 'serve: plain HIT returns 200 & exact expected HTML', 200 === $r1['status'] && $r1['body'] === $expectedHtml );
check_serve( 'serve: HIT emits X-FeatherCache: HIT (d)', 'HIT (d)' === fc_hdr( $r1, 'x-feathercache' ) );
check_serve( 'serve: HIT emits Cache-Control with s-maxage + stale-while-revalidate', false !== strpos( fc_hdr( $r1, 'cache-control' ), 's-maxage=' ) && false !== strpos( fc_hdr( $r1, 'cache-control' ), 'stale-while-revalidate=86400' ) );
check_serve( 'serve: HIT emits ETag, Age, Vary: Accept-Encoding', '' !== fc_hdr( $r1, 'etag' ) && '' !== fc_hdr( $r1, 'age' ) && 'Accept-Encoding' === fc_hdr( $r1, 'vary' ) );
check_serve( 'serve: HIT emits HTTP Link header for 103 Early Hints', false !== strpos( fc_hdr( $r1, 'link' ), 'hero.webp>; rel=preload; as=image' ) );

// --- Scenario B: Gzip HIT (pure-body sidecar, zero double-IO) ---
$rGz = fc_http_req( $port, 'GET', '/', array( 'Accept-Encoding' => 'gzip' ) );
check_serve( 'serve: Gzip HIT sends Content-Encoding: gzip', 200 === $rGz['status'] && 'gzip' === fc_hdr( $rGz, 'content-encoding' ) );
check_serve( 'serve: Gzip HIT body decompresses to exact expected HTML', @gzdecode( $rGz['body'] ) === $expectedHtml );

// --- Scenario C: Conditional GET (Weak W/"..." ETag + comma-separated If-None-Match -> 304) ---
$etag = fc_hdr( $r1, 'etag' );
check_serve( 'serve: emits RFC 9110 weak ETag W/"..."', 0 === strpos( $etag, 'W/"' ) );
$r304 = fc_http_req( $port, 'GET', '/', array( 'If-None-Match' => '"other-etag", ' . $etag, 'Accept-Encoding' => 'gzip' ) );
check_serve( 'serve: ETag 304 returns 304 with empty body', 304 === $r304['status'] && '' === $r304['body'] );
check_serve( 'serve: ETag 304 includes Vary + ETag + HIT-304', 'Accept-Encoding' === fc_hdr( $r304, 'vary' ) && $etag === fc_hdr( $r304, 'etag' ) && 'HIT-304 (d)' === fc_hdr( $r304, 'x-feathercache' ) );

// --- Scenario D: /feedback/ HIT vs /blog/feed/ & ?rest_route= MISS + 2026 marketing param HIT ---
$rFb = fc_http_req( $port, 'GET', '/feedback/?srsltid=xyz&gad_source=1', array( 'Accept-Encoding' => 'identity' ) );
check_serve( 'serve: /feedback/?srsltid=... hits cache', 200 === $rFb['status'] && '<html><body>FEEDBACK_OK</body></html>' === $rFb['body'] );
$rFeed = fc_http_req( $port, 'GET', '/blog/feed/', array( 'Accept-Encoding' => 'identity' ) );
check_serve( 'serve: /blog/feed/ bypasses cache (FC-MISS)', 'FC-MISS' === $rFeed['body'] );
$rRest = fc_http_req( $port, 'GET', '/?rest_route=/wp/v2/posts', array( 'Accept-Encoding' => 'identity' ) );
check_serve( 'serve: ?rest_route= bypasses cache (FC-MISS)', 'FC-MISS' === $rRest['body'] );

// --- Scenario E: TranslatePress Cookie-keyed response suppresses s-maxage & skips LS header on non-LS ---
$rTrp = fc_http_req( $port, 'GET', '/', array( 'Cookie' => 'trp_language=ar', 'Accept-Encoding' => 'identity' ) );
check_serve( 'serve: trp_language=ar serves Arabic view', 200 === $rTrp['status'] && '<html lang="ar" dir="rtl"><body>AR_COOKIE_VIEW</body></html>' === $rTrp['body'] );
check_serve( 'serve: trp_language cookie suppresses s-maxage & public', false !== strpos( fc_hdr( $rTrp, 'cache-control' ), 'private' ) && false === strpos( fc_hdr( $rTrp, 'cache-control' ), 's-maxage' ) );
check_serve( 'serve: non-LiteSpeed fresh trp cookie omits X-LiteSpeed-Cache-Control', '' === fc_hdr( $rTrp, 'x-litespeed-cache-control' ) );

// --- Scenario F: SWR STALE response emits STRICT no-store headers & HEAD does not consume SWR lock ---
$rStale = fc_http_req( $port, 'GET', '/stale-swr/', array( 'Accept-Encoding' => 'identity' ) );
$staleCc = fc_hdr( $rStale, 'cache-control' );
check_serve( 'serve: SWR STALE returns cached stale body', 200 === $rStale['status'] && '<html><body>STALE_BODY</body></html>' === $rStale['body'] );
check_serve( 'serve: SWR STALE emits strict private no-store (NO s-maxage/public)', false !== strpos( $staleCc, 'private' ) && false !== strpos( $staleCc, 'no-store' ) && false === strpos( $staleCc, 's-maxage' ) && false === strpos( $staleCc, 'public' ) );
check_serve( 'serve: SWR STALE emits CDN & LiteSpeed no-store headers', 'no-store' === fc_hdr( $rStale, 'cdn-cache-control' ) && 'no-cache' === fc_hdr( $rStale, 'x-litespeed-cache-control' ) && 'STALE (d)' === fc_hdr( $rStale, 'x-feathercache' ) );

$staleHeadKey  = 'http://127.0.0.1/stale-head/';
\FeatherCache\CacheStore::writePage( $staleHeadKey, '<html><body>STALE_HEAD</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/stale-head/' ) );
$staleHeadHash = hash( 'sha256', $staleHeadKey );
\FeatherCache\CacheStore::softInvalidateByHash( $staleHeadHash, false );
$staleHeadLock = \FeatherCache\CacheStore::root() . 'locks/' . $staleHeadHash . '.lock';
@unlink( $staleHeadLock );
$rStaleHead = fc_http_req( $port, 'HEAD', '/stale-head/', array( 'Accept-Encoding' => 'identity' ) );
check_serve( 'serve: HEAD on stale page does NOT consume 30s SWR lock', 200 === $rStaleHead['status'] && ! file_exists( $staleHeadLock ) );

// --- Scenario G: Hard-flushed generation mismatch MUST MISS ---
$rOldGen = fc_http_req( $port, 'GET', '/old-gen/', array( 'Accept-Encoding' => 'identity' ) );
check_serve( 'serve: hard-flushed old generation returns FC-MISS', 'FC-MISS' === $rOldGen['body'] );

// --- Scenario H: mobile_cache=1 emits single combined Vary header (no overwrite!) ---
$GLOBALS['__options']['feathercache_settings'] = array_merge( $sett, array( 'mobile_cache' => 1 ) );
\FeatherCache\Dropin::writeConfig();
\FeatherCache\CacheStore::writePage( $homeKey, '<html><body>MOBILE_HOME_VIEW</body></html>', 3600, true, 'text/html; charset=UTF-8', array( 'url' => '/' ) );
$rMob = fc_http_req( $port, 'GET', '/', array( 'Accept-Encoding' => 'identity', 'Sec-CH-UA-Mobile' => '?1' ) );
$mobVary = fc_hdr( $rMob, 'vary' );
check_serve( 'serve: mobile_cache=1 serves mobile view (HIT (m))', 200 === $rMob['status'] && '<html><body>MOBILE_HOME_VIEW</body></html>' === $rMob['body'] && 'HIT (m)' === fc_hdr( $rMob, 'x-feathercache' ) );
check_serve( 'serve: mobile_cache=1 combines Vary (Accept-Encoding + User-Agent)', false !== strpos( $mobVary, 'Accept-Encoding' ) && false !== strpos( $mobVary, 'User-Agent' ) );

// --- Scenario I: M1 Elementor / Builder / Customizer exclusions & non-false-positive ---
$GLOBALS['__options']['feathercache_settings'] = $sett;
\FeatherCache\Dropin::writeConfig();
\FeatherCache\CacheStore::writePage( 'http://127.0.0.1/elementor_library/header-tpl/', '<html><body>TPL_SHOULD_NOT_HIT</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/elementor_library/header-tpl/' ) );
\FeatherCache\CacheStore::writePage( 'http://127.0.0.1/?p=99&post_type=elementor_library', '<html><body>EL_LIB_SHOULD_NOT_HIT</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/' ) );
\FeatherCache\CacheStore::writePage( 'http://127.0.0.1/?p=99&post_type=product', '<html><body>PRODUCT_QUERY_OK</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/' ) );
\FeatherCache\CacheStore::writePage( 'http://127.0.0.1/guides/my-wp-admin-tutorial/', '<html><body>TUTORIAL_OK</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/guides/my-wp-admin-tutorial/' ) );

$m1ServeExcl = array(
	'/?elementor-preview=123',
	'/?elementor%2Dpreview=1',
	'/?%65lementor-preview=1',
	'/?fl_builder',
	'/?et_fb=1',
	'/?bricks=run',
	'/?vc_editable=true',
	'/?preview_id=5&preview_nonce=abc',
	'/?customize_theme=hello&customize_messenger_channel=preview-0',
	'/?wp_scrape_key=xyz',
	'/?wc-ajax=get_refreshed_fragments',
	'/?post_type=elementor_library&p=10',
	'/?post_type=elementor%5Flibrary&p=99',
	'/?post_type%5B%5D=elementor%5Flibrary&p=99',
	'/?action=elementor',
	'/?action=elementor_ajax',
	'/?action=elementor%5Fajax',
	'/elementor_library/header-tpl/',
);
$m1AllServeMiss = true;
foreach ( $m1ServeExcl as $m1Path ) {
	$res = fc_http_req( $port, 'GET', $m1Path, array( 'Accept-Encoding' => 'identity' ) );
	if ( 'FC-MISS' !== $res['body'] ) {
		$m1AllServeMiss = false;
	}
}
check_serve( 'serve/m1: builder/customizer/wc-ajax/elementor_library & percent-encoded requests bypass cache (FC-MISS)', $m1AllServeMiss );
$rProdQ = fc_http_req( $port, 'GET', '/?post_type=product&p=99', array( 'Accept-Encoding' => 'identity' ) );
check_serve( 'serve/m1: whitelisted ?post_type=product&p=99 stays cacheable (HIT (d))', 200 === $rProdQ['status'] && '<html><body>PRODUCT_QUERY_OK</body></html>' === $rProdQ['body'] && 'HIT (d)' === fc_hdr( $rProdQ, 'x-feathercache' ) );
$rTut = fc_http_req( $port, 'GET', '/guides/my-wp-admin-tutorial/', array( 'Accept-Encoding' => 'identity' ) );
check_serve( 'serve/m1: /guides/my-wp-admin-tutorial/ stays cacheable (HIT (d))', 200 === $rTut['status'] && '<html><body>TUTORIAL_OK</body></html>' === $rTut['body'] && 'HIT (d)' === fc_hdr( $rTut, 'x-feathercache' ) );

// --- Scenario J: M1 Subdirectory WP install (home_base=/subblog) + WPML/TRP + ALD ---
$GLOBALS['__home_base'] = 'http://127.0.0.1/subblog';
$GLOBALS['__options']['trp_settings'] = array(
	'default-language'                     => 'en_US',
	'add-subdirectory-to-default-language' => 'no',
	'url-slugs'                            => array( 'en_US' => 'en', 'ar' => 'ar' ),
);
$GLOBALS['__options']['icl_sitepress_settings'] = array(
	'language_negotiation_type' => 1,
	'default_language'          => 'en',
	'active_languages'          => array( 'en', 'fr' ),
	'urls'                      => array( 'directory_for_default_language' => 0 ),
);
$GLOBALS['__options']['trp_ald_settings'] = array( 'detection-method' => 'browser-and-ip' );
\FeatherCache\Dropin::writeConfig();

\FeatherCache\CacheStore::writePage( 'http://127.0.0.1/subblog/', '<html><body>SUBBLOG_HOME</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/subblog/' ) );
\FeatherCache\CacheStore::writePage( 'http://127.0.0.1/subblog/|trp:en_us', '<html><body>SUBBLOG_EN_COOKIE</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/subblog/', 'trp_cookie' => true ) );
\FeatherCache\CacheStore::writePage( 'http://127.0.0.1/subblog/ar/', '<html><body>SUBBLOG_AR</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/subblog/ar/' ) );
\FeatherCache\CacheStore::writePage( 'http://127.0.0.1/subblog/fr/page/', '<html><body>SUBBLOG_FR_PAGE</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/subblog/fr/page/' ) );
\FeatherCache\CacheStore::writePage( 'http://127.0.0.1/subblog/wp-login.php', '<html><body>TRAP_LOGIN</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/subblog/wp-login.php' ) );
\FeatherCache\CacheStore::writePage( 'http://127.0.0.1/subblog/wp-admin/', '<html><body>TRAP_ADMIN</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/subblog/wp-admin/' ) );
\FeatherCache\CacheStore::writePage( 'http://127.0.0.1/subblog/wp-json/wp/v2/posts', '<html><body>TRAP_REST</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/subblog/wp-json/wp/v2/posts' ) );
\FeatherCache\CacheStore::writePage( 'http://127.0.0.1/subblog/guides/my-wp-admin-tutorial/', '<html><body>SUBBLOG_TUTORIAL</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/subblog/guides/my-wp-admin-tutorial/' ) );

$rSubLogin = fc_http_req( $port, 'GET', '/subblog/wp-login.php', array( 'Accept-Encoding' => 'identity' ) );
$rSubAdmin = fc_http_req( $port, 'GET', '/subblog/wp-admin/', array( 'Accept-Encoding' => 'identity' ) );
$rSubRest  = fc_http_req( $port, 'GET', '/subblog/wp-json/wp/v2/posts', array( 'Accept-Encoding' => 'identity' ) );
check_serve( 'serve/m1: subdirectory /subblog/wp-login.php, /subblog/wp-admin/, /subblog/wp-json/... bypass cache', 'FC-MISS' === $rSubLogin['body'] && 'FC-MISS' === $rSubAdmin['body'] && 'FC-MISS' === $rSubRest['body'] );

$rSubTut = fc_http_req( $port, 'GET', '/subblog/guides/my-wp-admin-tutorial/', array( 'Accept-Encoding' => 'identity' ) );
check_serve( 'serve/m1: subdirectory /subblog/guides/my-wp-admin-tutorial/ hits cache', 200 === $rSubTut['status'] && '<html><body>SUBBLOG_TUTORIAL</body></html>' === $rSubTut['body'] && 'HIT (d)' === fc_hdr( $rSubTut, 'x-feathercache' ) );

$rSubAld = fc_http_req( $port, 'GET', '/subblog/', array( 'Accept-Encoding' => 'identity', 'Accept-Language' => 'ar' ) );
check_serve( 'serve/m1: subdirectory /subblog/ ALD with Accept-Language bypasses when no trp_language cookie', 'FC-MISS' === $rSubAld['body'] );

$rSubHome = fc_http_req( $port, 'GET', '/subblog/', array( 'Accept-Encoding' => 'identity' ) );
check_serve( 'serve/m1: subdirectory /subblog/ without Accept-Language serves cached SUBBLOG_HOME', 200 === $rSubHome['status'] && '<html><body>SUBBLOG_HOME</body></html>' === $rSubHome['body'] && 'HIT (d)' === fc_hdr( $rSubHome, 'x-feathercache' ) );

$rSubCookie = fc_http_req( $port, 'GET', '/subblog/', array( 'Accept-Encoding' => 'identity', 'Accept-Language' => 'ar', 'Cookie' => 'trp_language=en_US' ) );
check_serve( 'serve/m1: subdirectory /subblog/ with trp_language cookie serves private cookie variant', 200 === $rSubCookie['status'] && '<html><body>SUBBLOG_EN_COOKIE</body></html>' === $rSubCookie['body'] && false !== strpos( fc_hdr( $rSubCookie, 'cache-control' ), 'private' ) && false === strpos( fc_hdr( $rSubCookie, 'cache-control' ), 's-maxage' ) );

$rSubAr = fc_http_req( $port, 'GET', '/subblog/ar/', array( 'Accept-Encoding' => 'identity', 'Accept-Language' => 'es', 'Cookie' => 'trp_language=es_ES' ) );
check_serve( 'serve/m1: subdirectory /subblog/ar/ ignores foreign trp_language cookie & emits public s-maxage', 200 === $rSubAr['status'] && '<html><body>SUBBLOG_AR</body></html>' === $rSubAr['body'] && false !== strpos( fc_hdr( $rSubAr, 'cache-control' ), 'public' ) && false !== strpos( fc_hdr( $rSubAr, 'cache-control' ), 's-maxage=' ) );

$rSubFr = fc_http_req( $port, 'GET', '/subblog/fr/page/', array( 'Accept-Encoding' => 'identity', 'Cookie' => 'wp-wpml_current_language=en' ) );
check_serve( 'serve/m1: subdirectory WPML /subblog/fr/page/ ignores foreign wp-wpml_current_language cookie & emits public s-maxage', 200 === $rSubFr['status'] && '<html><body>SUBBLOG_FR_PAGE</body></html>' === $rSubFr['body'] && false !== strpos( fc_hdr( $rSubFr, 'cache-control' ), 'public' ) && false !== strpos( fc_hdr( $rSubFr, 'cache-control' ), 's-maxage=' ) );

// --- Scenario K: M5.5 GAP-04 (// and /./ admin/REST bypasses) & GAP-11 (invalid Sec-CH-UA-Mobile UA fallthrough) ---
$rSubDoubleLogin = fc_http_req( $port, 'GET', '/subblog//wp-login.php', array( 'Accept-Encoding' => 'identity' ) );
$rSubDotAdmin    = fc_http_req( $port, 'GET', '/subblog/./wp-admin/', array( 'Accept-Encoding' => 'identity' ) );
$rSubDoubleRest  = fc_http_req( $port, 'GET', '/subblog//wp-json/wp/v2/posts', array( 'Accept-Encoding' => 'identity' ) );
check_serve(
	'serve/m5.5/gap-04: subdirectory /subblog//wp-login.php, /subblog/./wp-admin/, /subblog//wp-json/... bypass cache',
	'FC-MISS' === $rSubDoubleLogin['body'] && 'FC-MISS' === $rSubDotAdmin['body'] && 'FC-MISS' === $rSubDoubleRest['body']
);

$GLOBALS['__home_base'] = 'http://127.0.0.1';
$GLOBALS['__options']['feathercache_settings'] = array_merge( $sett, array( 'mobile_cache' => 1 ) );
\FeatherCache\Dropin::writeConfig();
\FeatherCache\CacheStore::writePage( 'http://127.0.0.1/wp-login.php', '<html><body>TRAP_ROOT_LOGIN</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/wp-login.php' ) );
$rRootDotLogin = fc_http_req( $port, 'GET', '/./wp-login.php', array( 'Accept-Encoding' => 'identity' ) );
check_serve( 'serve/m5.5/gap-04: root /./wp-login.php bypasses cache (FC-MISS)', 'FC-MISS' === $rRootDotLogin['body'] );

\FeatherCache\CacheStore::writePage( 'http://127.0.0.1/gap11-page/', '<html><body>GAP11_DESKTOP</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/gap11-page/' ) );
\FeatherCache\CacheStore::writePage( 'http://127.0.0.1/gap11-page/', '<html><body>GAP11_MOBILE</body></html>', 3600, true, 'text/html; charset=UTF-8', array( 'url' => '/gap11-page/' ) );
$rGap11InvMob = fc_http_req(
	$port,
	'GET',
	'/gap11-page/',
	array(
		'Accept-Encoding'   => 'identity',
		'Sec-CH-UA-Mobile'  => 'invalid',
		'User-Agent'        => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) Mobile/15E148',
	)
);
$rGap11ChDesk = fc_http_req(
	$port,
	'GET',
	'/gap11-page/',
	array(
		'Accept-Encoding'   => 'identity',
		'Sec-CH-UA-Mobile'  => '?0',
		'User-Agent'        => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) Mobile/15E148',
	)
);
check_serve(
	'serve/m5.5/gap-11: invalid Sec-CH-UA-Mobile falls through to Mobile UA (HIT (m)), while ?0 keeps desktop (HIT (d))',
	200 === $rGap11InvMob['status'] && '<html><body>GAP11_MOBILE</body></html>' === $rGap11InvMob['body'] && 'HIT (m)' === fc_hdr( $rGap11InvMob, 'x-feathercache' )
	&& 200 === $rGap11ChDesk['status'] && '<html><body>GAP11_DESKTOP</body></html>' === $rGap11ChDesk['body'] && 'HIT (d)' === fc_hdr( $rGap11ChDesk, 'x-feathercache' )
);

// --- Scenario L: M5.5 R2-GAP-01 (// & /./ exclude_urls, lang_prefixes & ALD normalization) ---
$GLOBALS['__home_base'] = 'http://127.0.0.1/subblog';
$GLOBALS['__options']['feathercache_settings'] = $sett;
$GLOBALS['__options']['trp_settings'] = array(
	'default-language'                     => 'en_US',
	'add-subdirectory-to-default-language' => 'no',
	'url-slugs'                            => array( 'en_US' => 'en', 'es_ES' => 'es', 'ar' => 'ar' ),
);
$GLOBALS['__options']['trp_ald_settings'] = array( 'detection-method' => 'browser-and-ip' );
\FeatherCache\Dropin::writeConfig();

\FeatherCache\CacheStore::writePage( 'http://127.0.0.1/subblog//checkout/', '<html><body>TRAP_SUB_CHECKOUT</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/subblog//checkout/' ) );
\FeatherCache\CacheStore::writePage( 'http://127.0.0.1/subblog/./my-account/', '<html><body>TRAP_SUB_ACCOUNT</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/subblog/./my-account/' ) );
\FeatherCache\CacheStore::writePage( 'http://127.0.0.1/subblog/./', '<html><body>TRAP_SUB_DOT_ROOT</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/subblog/./' ) );
\FeatherCache\CacheStore::writePage( 'http://127.0.0.1/subblog//es/about/|trp:ar', '<html><body>TRAP_SUB_ES_COOKIE</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/subblog//es/about/', 'trp_cookie' => true ) );
\FeatherCache\CacheStore::writePage( 'http://127.0.0.1/subblog//es/about/', '<html><body>SUBBLOG_ES_ABOUT</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/subblog//es/about/' ) );

$rR2SubChk = fc_http_req( $port, 'GET', '/subblog//checkout/', array( 'Accept-Encoding' => 'identity' ) );
$rR2SubAcc = fc_http_req( $port, 'GET', '/subblog/./my-account/', array( 'Accept-Encoding' => 'identity' ) );
$rR2SubAld = fc_http_req( $port, 'GET', '/subblog/./', array( 'Accept-Encoding' => 'identity', 'Accept-Language' => 'ar' ) );
$rR2SubEs  = fc_http_req( $port, 'GET', '/subblog//es/about/', array( 'Accept-Encoding' => 'identity', 'Cookie' => 'trp_language=ar' ) );
check_serve(
	'serve/m5.5/r2-gap-01: subdirectory /subblog//checkout/, /subblog/./my-account/, and ALD /subblog/./ bypass cache (FC-MISS)',
	'FC-MISS' === $rR2SubChk['body'] && 'FC-MISS' === $rR2SubAcc['body'] && 'FC-MISS' === $rR2SubAld['body']
);
check_serve(
	'serve/m5.5/r2-gap-01: subdirectory /subblog//es/about/ ignores foreign trp_language cookie & emits public s-maxage',
	200 === $rR2SubEs['status'] && '<html><body>SUBBLOG_ES_ABOUT</body></html>' === $rR2SubEs['body']
	&& false !== strpos( fc_hdr( $rR2SubEs, 'cache-control' ), 'public' )
	&& false !== strpos( fc_hdr( $rR2SubEs, 'cache-control' ), 's-maxage=' )
);

$GLOBALS['__home_base'] = 'http://127.0.0.1';
unset( $GLOBALS['__options']['trp_ald_settings'] );
\FeatherCache\Dropin::writeConfig();
\FeatherCache\CacheStore::writePage( 'http://127.0.0.1/./checkout/', '<html><body>TRAP_ROOT_CHECKOUT</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/./checkout/' ) );
\FeatherCache\CacheStore::writePage( 'http://127.0.0.1/./es/about/|trp:ar', '<html><body>TRAP_ROOT_ES_COOKIE</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/./es/about/', 'trp_cookie' => true ) );
\FeatherCache\CacheStore::writePage( 'http://127.0.0.1/./es/about/', '<html><body>ROOT_ES_ABOUT</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/./es/about/' ) );

$rR2RootChk = fc_http_req( $port, 'GET', '/./checkout/', array( 'Accept-Encoding' => 'identity' ) );
$rR2RootEs  = fc_http_req( $port, 'GET', '/./es/about/', array( 'Accept-Encoding' => 'identity', 'Cookie' => 'trp_language=ar' ) );
check_serve(
	'serve/m5.5/r2-gap-01: root /./checkout/ bypasses cache (FC-MISS) and /./es/about/ isolates foreign cookie',
	'FC-MISS' === $rR2RootChk['body']
	&& 200 === $rR2RootEs['status'] && '<html><body>ROOT_ES_ABOUT</body></html>' === $rR2RootEs['body']
	&& false !== strpos( fc_hdr( $rR2RootEs, 'cache-control' ), 'public' )
	&& false !== strpos( fc_hdr( $rR2RootEs, 'cache-control' ), 's-maxage=' )
);

// --- Scenario M: v2.1.9 multilingual checkout/cart exclusion (/ar/checkout/, /es/cart/) in drop-in ---
\FeatherCache\CacheStore::writePage( 'http://127.0.0.1/ar/checkout/', '<html><body>TRAP_AR_CHECKOUT</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/ar/checkout/' ) );
\FeatherCache\CacheStore::writePage( 'http://127.0.0.1/es/cart/', '<html><body>TRAP_ES_CART</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/es/cart/' ) );
\FeatherCache\CacheStore::writePage( 'http://127.0.0.1/ar/', '<html><body>AR_HOME_OK</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/ar/' ) );
$rV219ArChk  = fc_http_req( $port, 'GET', '/ar/checkout/', array( 'Accept-Encoding' => 'identity' ) );
$rV219EsCart = fc_http_req( $port, 'GET', '/es/cart/', array( 'Accept-Encoding' => 'identity' ) );
$rV219ArHome = fc_http_req( $port, 'GET', '/ar/', array( 'Accept-Encoding' => 'identity' ) );
check_serve(
	'serve/v2.1.9: drop-in bypasses multilingual /ar/checkout/ and /es/cart/ (FC-MISS) while serving /ar/ homepage (HIT (d))',
	'FC-MISS' === $rV219ArChk['body']
	&& 'FC-MISS' === $rV219EsCart['body']
	&& 200 === $rV219ArHome['status'] && '<html><body>AR_HOME_OK</body></html>' === $rV219ArHome['body']
	&& 'HIT (d)' === fc_hdr( $rV219ArHome, 'x-feathercache' )
);

// --- Scenario N: v2.4.0 ?noec anti-DoS default (noec_public=0) vs tokenized ?noec=<token> & public mode ---
\FeatherCache\CacheStore::writePage( 'http://127.0.0.1/noec-test/', '<html><body>CACHED_NOEC_PAGE</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/noec-test/' ) );
$v240Tok     = \FeatherCache\Options::noecToken();
$rNoecHit    = fc_http_req( $port, 'GET', '/noec-test/', array( 'Accept-Encoding' => 'identity' ) );
// Default noec_public=0: anonymous ?noec=1 MUST hit static cache (anti-DoS), NOT bypass!
$rNoecAnon1  = fc_http_req( $port, 'GET', '/noec-test/?noec=1', array( 'Accept-Encoding' => 'identity' ) );
// Valid site-specific token ?noec=<token> MUST bypass with BYPASS (noec) + no-store!
$rNoecTokByp = fc_http_req( $port, 'GET', '/noec-test/?noec=' . $v240Tok, array( 'Accept-Encoding' => 'identity' ) );
// Logged-in WP admin cookie with ?noec=1 MUST bypass with BYPASS (noec)!
$rNoecAdmByp = fc_http_req( $port, 'GET', '/noec-test/?noec=1', array( 'Accept-Encoding' => 'identity', 'Cookie' => 'wordpress_logged_in_abc=1' ) );
check_serve(
	'serve/v2.4.0: default noec_public=0 serves HIT (d) to anonymous ?noec=1 (anti-DoS), while ?noec=<token> & logged-in admin ?noec=1 bypass with BYPASS (noec) + no-store',
	200 === $rNoecHit['status'] && 'HIT (d)' === fc_hdr( $rNoecHit, 'x-feathercache' )
	&& 200 === $rNoecAnon1['status'] && '<html><body>CACHED_NOEC_PAGE</body></html>' === $rNoecAnon1['body'] && 'HIT (d)' === fc_hdr( $rNoecAnon1, 'x-feathercache' )
	&& 'FC-MISS' === $rNoecTokByp['body']
	&& 'BYPASS (noec)' === fc_hdr( $rNoecTokByp, 'x-feathercache' )
	&& false !== strpos( fc_hdr( $rNoecTokByp, 'cache-control' ), 'no-store' )
	&& 'no-store' === fc_hdr( $rNoecTokByp, 'cdn-cache-control' )
	&& 'no-cache' === fc_hdr( $rNoecTokByp, 'x-litespeed-cache-control' )
	&& 'FC-MISS' === $rNoecAdmByp['body']
	&& 'BYPASS (noec)' === fc_hdr( $rNoecAdmByp, 'x-feathercache' )
);

// Explicit noec_public=1 mode: ?noec=1 and ?%6eoec=1 bypass while ?noec=0 still hits cache.
$GLOBALS['__options']['feathercache_settings'] = array_merge( $sett, array( 'noec_public' => 1 ) );
\FeatherCache\Dropin::writeConfig();
$rNoec0   = fc_http_req( $port, 'GET', '/noec-test/?noec=0', array( 'Accept-Encoding' => 'identity' ) );
$rNoecEnc = fc_http_req( $port, 'GET', '/noec-test/?%6eoec=1', array( 'Accept-Encoding' => 'identity' ) );
check_serve(
	'serve/v2.4.0: with noec_public=1, ?noec=0 stays HIT (d) while ?%6eoec=1 emits BYPASS (noec) + CDN/LiteSpeed no-store',
	200 === $rNoec0['status'] && '<html><body>CACHED_NOEC_PAGE</body></html>' === $rNoec0['body'] && 'HIT (d)' === fc_hdr( $rNoec0, 'x-feathercache' )
	&& 'FC-MISS' === $rNoecEnc['body']
	&& 'BYPASS (noec)' === fc_hdr( $rNoecEnc, 'x-feathercache' )
	&& 'no-store' === fc_hdr( $rNoecEnc, 'cdn-cache-control' )
	&& 'no-cache' === fc_hdr( $rNoecEnc, 'x-litespeed-cache-control' )
);

// serve_header=0 must suppress X-FeatherCache on ?noec=1 while still emitting no-store headers, and subdir /wp-json?noec=1 must NOT emit BYPASS (noec).
$GLOBALS['__home_base'] = 'http://127.0.0.1/subblog';
$GLOBALS['__options']['feathercache_settings'] = array_merge( $sett, array( 'serve_header' => 0, 'noec_public' => 1 ) );
\FeatherCache\Dropin::writeConfig();
$rNoecNoHdr  = fc_http_req( $port, 'GET', '/subblog/noec-test/?noec=1', array( 'Accept-Encoding' => 'identity' ) );
$GLOBALS['__options']['feathercache_settings'] = array_merge( $sett, array( 'serve_header' => 1, 'noec_public' => 1 ) );
\FeatherCache\Dropin::writeConfig();
$rNoecSubApi = fc_http_req( $port, 'GET', '/subblog/wp-json/wp/v2/posts?noec=1', array( 'Accept-Encoding' => 'identity' ) );
check_serve(
	'serve/v2.4.0: serve_header=0 suppresses X-FeatherCache on ?noec=1 (keeps no-store), and /subblog/wp-json/?noec=1 returns silently without BYPASS (noec)',
	'FC-MISS' === $rNoecNoHdr['body']
	&& '' === fc_hdr( $rNoecNoHdr, 'x-feathercache' )
	&& 'no-store' === fc_hdr( $rNoecNoHdr, 'cdn-cache-control' )
	&& 'FC-MISS' === $rNoecSubApi['body']
	&& '' === fc_hdr( $rNoecSubApi, 'x-feathercache' )
);

$GLOBALS['__home_base'] = 'https://example.test';
unset( $GLOBALS['__options']['trp_settings'], $GLOBALS['__options']['icl_sitepress_settings'], $GLOBALS['__options']['trp_ald_settings'] );
\FeatherCache\Dropin::writeConfig();

// Assert ZERO PHP Warnings / Notices / Errors / Deprecated emitted by advanced-cache.php across all 43+ real-HTTP requests.
$serveStderr = is_readable( $errLog ) ? (string) file_get_contents( $errLog ) : '';
$hasPhpWarn  = 1 === preg_match( '/PHP (?:Warning|Notice|Fatal error|Parse error|Deprecated)|Undefined (?:variable|array key)/i', $serveStderr );
check_serve(
	'serve/v2.4.1: zero PHP Warnings/Notices/Undefined variables across entire real-HTTP drop-in run',
	! $hasPhpWarn
);
if ( $hasPhpWarn ) {
	echo "STDERR_SNIPPET:\n" . substr( $serveStderr, 0, 800 ) . "\n";
}

echo "\nSERVE SUMMARY: {$pass} passed, {$fail} failed.\n";
echo ( $fail ? "SERVE FAILED: {$fail} assertion(s)\n" : "ALL SERVE TESTS PASSED\n" );
exit( $fail ? 1 : 0 );
