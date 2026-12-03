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

require __DIR__ . '/wp-stubs.php';

define( 'FEATHERCACHE_CACHE_DIR', WP_CONTENT_DIR . '/cache/feathercache/' );
define( 'FEATHERCACHE_DIR', dirname( __DIR__ ) . '/' );
define( 'FEATHERCACHE_VERSION', '2.0.0' );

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

// Write minimal router script inside tests/tmp/ that loads the REAL installed drop-in.
$routerPath = __DIR__ . '/tmp/serve-router.php';
$routerCode = "<?php\n"
	. "define( 'ABSPATH', " . var_export( ABSPATH, true ) . " );\n"
	. "define( 'WP_CONTENT_DIR', " . var_export( WP_CONTENT_DIR, true ) . " );\n"
	. "include WP_CONTENT_DIR . '/advanced-cache.php';\n"
	. "http_response_code( 200 );\n"
	. "header( 'Content-Type: text/plain; charset=UTF-8' );\n"
	. "echo 'FC-MISS';\n";
file_put_contents( $routerPath, $routerCode );

// Spawn built-in PHP server directly (array form bypasses cmd.exe/sh so proc_terminate kills php -S cleanly).
// Redirect child stdio to NUL / /dev/null so parent stdout pipelines never hang waiting on child descriptors.
$devNull = ( DIRECTORY_SEPARATOR === '\\' ) ? 'NUL' : '/dev/null';
$cmd     = array( PHP_BINARY, '-S', '127.0.0.1:' . $port, $routerPath );
$spec    = array(
	0 => array( 'file', $devNull, 'r' ),
	1 => array( 'file', $devNull, 'w' ),
	2 => array( 'file', $devNull, 'w' ),
);
$proc = proc_open( $cmd, $spec, $pipes );
if ( ! is_resource( $proc ) ) {
	fwrite( STDERR, "Failed to start php -S for serve-test.php\n" );
	exit( 1 );
}

register_shutdown_function(
	function () use ( $proc ) {
		if ( is_resource( $proc ) ) {
			@proc_terminate( $proc, 9 );
			@proc_close( $proc );
		}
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

echo "\nSERVE SUMMARY: {$pass} passed, {$fail} failed.\n";
echo ( $fail ? "SERVE FAILED: {$fail} assertion(s)\n" : "ALL SERVE TESTS PASSED\n" );
exit( $fail ? 1 : 0 );
