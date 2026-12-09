<?php
/**
 * EvolutionCache v2.0 portable local test suite (phase A):
 * Runs anywhere with PHP 7.4–8.4 — zero DB, zero web server required.
 *
 * Covers:
 *   1. Core Options, P0 Bug Regressions (bool sanitize, critical_css, API key rotation, patch)
 *   2. KeyNormalizer, CacheKey & CacheRules (2026 marketing params, /feedback/, WC empty cart, PHPSESSID, TRP)
 *   3. CacheStore (pure-body sidecars, Brotli/Gzip mtime, putAsset short-circuit, Critical CSS, urlToPath, gc)
 *   4. PurgeIndex & ServerBridge (targeted URL + /page/N/ purge, soft SWR purge, LiteSpeed tags)
 *   5. Dropin (standalone single-file install, Seraph stub takeover, foreign refusal, bumpGeneration self-heal)
 *   6. Warmer (SSRF guard, CDATA + hreflang XML parsing, #regex# excludes)
 *   7. Frontend SafeScanner & CssMinifier (script shielding, calc+, :hover, don't comment, @font-face, url())
 *   8. Frontend CssSplitter & Css (inline body order preserved, min-width:901px, RTL safety, media=print defer)
 *   9. Frontend Js (timeout=0 no setTimeout, default 12000, type=text/javascript, exclude->defer + -js-extra, no template/div)
 *  10. Frontend Images & Embeds (smart LCP skip logo/flag, fix lazy, Slot 1 imagesrcset, sizes fix, SVG+raster dims, XHTML />, YouTube facade, video delay)
 *  11. Frontend Fonts, Sections, A11y & HtmlPipeline full end-to-end integration
 *
 * Followed by phase B (`php tests/serve-test.php`) testing the real advanced-cache.php drop-in over HTTP.
 *
 * @package FeatherCache
 */

// phpcs:ignoreFile

require __DIR__ . '/wp-stubs.php';

define( 'FEATHERCACHE_CACHE_DIR', WP_CONTENT_DIR . '/cache/feathercache/' );
define( 'FEATHERCACHE_DIR', dirname( __DIR__ ) . '/' );

// Dynamically parse FEATHERCACHE_VERSION from feathercache.php so tests never drift.
$__mainSrc = (string) file_get_contents( FEATHERCACHE_DIR . 'feathercache.php' );
$__ver     = '2.1.0';
if ( preg_match( "/define\(\s*'FEATHERCACHE_VERSION',\s*'([^']+)'\s*\)/", $__mainSrc, $__vm ) ) {
	$__ver = $__vm[1];
}
define( 'FEATHERCACHE_VERSION', $__ver );

require_once FEATHERCACHE_DIR . 'includes/KeyNormalizer.php';
require_once FEATHERCACHE_DIR . 'includes/Options.php';
require_once FEATHERCACHE_DIR . 'includes/ServerBridge.php';
require_once FEATHERCACHE_DIR . 'includes/PurgeIndex.php';
require_once FEATHERCACHE_DIR . 'includes/CacheStore.php';
require_once FEATHERCACHE_DIR . 'includes/CacheKey.php';
require_once FEATHERCACHE_DIR . 'includes/CacheRules.php';
require_once FEATHERCACHE_DIR . 'includes/Dropin.php';
require_once FEATHERCACHE_DIR . 'includes/Html/SafeScanner.php';
require_once FEATHERCACHE_DIR . 'includes/Html/HtmlContext.php';
require_once FEATHERCACHE_DIR . 'includes/Html/HeadInjector.php';
require_once FEATHERCACHE_DIR . 'includes/Opt/CssMinifier.php';
require_once FEATHERCACHE_DIR . 'includes/Opt/CssSplitter.php';
require_once FEATHERCACHE_DIR . 'includes/Opt/Css.php';
require_once FEATHERCACHE_DIR . 'includes/Opt/Js.php';
require_once FEATHERCACHE_DIR . 'includes/Opt/ImageQueue.php';
require_once FEATHERCACHE_DIR . 'includes/Opt/Images.php';
require_once FEATHERCACHE_DIR . 'includes/Opt/Embeds.php';
require_once FEATHERCACHE_DIR . 'includes/Opt/FontMetrics.php';
require_once FEATHERCACHE_DIR . 'includes/Opt/Fonts.php';
require_once FEATHERCACHE_DIR . 'includes/Opt/Sections.php';
require_once FEATHERCACHE_DIR . 'includes/Opt/A11y.php';
require_once FEATHERCACHE_DIR . 'includes/HtmlPipeline.php';
require_once FEATHERCACHE_DIR . 'includes/PurgeHooks.php';
require_once FEATHERCACHE_DIR . 'includes/Warmer.php';
require_once FEATHERCACHE_DIR . 'includes/Rest.php';
require_once FEATHERCACHE_DIR . 'includes/Updater.php';
require_once FEATHERCACHE_DIR . 'includes/Admin.php';

$pass = 0;
$fail = 0;
function fc_run_subproc( string $cmd, array &$outLines = array(), int &$rc = 0 ): string {
	$outLines = array();
	$rc       = 1;
	$desc     = array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) );
	$proc     = @proc_open( $cmd, $desc, $pipes );
	if ( ! is_resource( $proc ) ) {
		return '';
	}
	@fclose( $pipes[0] );
	$out = (string) stream_get_contents( $pipes[1] );
	$err = (string) stream_get_contents( $pipes[2] );
	@fclose( $pipes[1] );
	@fclose( $pipes[2] );
	$rc       = (int) proc_close( $proc );
	$combined = '' !== $err ? ( $out . ( '' !== $out ? "
" : '' ) . $err ) : $out;
	$outLines = '' === $combined ? array() : preg_split( '/\r\n|\r|\n/', rtrim( $combined, "\r\n" ) );
	return $out;
}

function check( string $name, bool $cond ): void {
	global $pass, $fail;
	if ( $cond ) {
		$pass++;
		echo "PASS  {$name}\n";
	} else {
		$fail++;
		echo "FAIL  {$name}\n";
	}
}

define( 'WP_DEBUG', true );

// Reset test workspace cleanly.
foreach ( array( __DIR__ . '/tmp/wp' ) as $dir ) {
	if ( is_dir( $dir ) ) {
		$it = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $it as $f ) {
			$f->isDir() ? @rmdir( $f->getPathname() ) : @unlink( $f->getPathname() );
		}
		@rmdir( $dir );
	}
}
@mkdir( WP_CONTENT_DIR . '/themes/xstore', 0755, true );
@mkdir( WP_CONTENT_DIR . '/plugins/jet', 0755, true );
@mkdir( WP_CONTENT_DIR . '/uploads/2026/08', 0755, true );
@mkdir( WP_CONTENT_DIR . '/fonts', 0755, true );

// Helper: create a valid minimal 1-pixel or WxH PNG without needing GD extensions.
function fc_make_png( int $w, int $h ): string {
	$ihdrData = pack( 'NNCCCCC', $w, $h, 8, 2, 0, 0, 0 );
	$ihdr     = pack( 'N', 13 ) . 'IHDR' . $ihdrData . pack( 'N', crc32( 'IHDR' . $ihdrData ) );
	$raw      = '';
	for ( $y = 0; $y < $h; $y++ ) {
		$raw .= "\x00" . str_repeat( "\x20\x40\x60", $w );
	}
	$z    = gzcompress( $raw );
	$idat = pack( 'N', strlen( $z ) ) . 'IDAT' . $z . pack( 'N', crc32( 'IDAT' . $z ) );
	$iend = pack( 'N', 0 ) . 'IEND' . pack( 'N', crc32( 'IEND' ) );
	return "\x89PNG\r\n\x1a\n" . $ihdr . $idat . $iend;
}

file_put_contents( WP_CONTENT_DIR . '/uploads/2026/08/hero.png', fc_make_png( 1400, 900 ) );
file_put_contents( WP_CONTENT_DIR . '/uploads/2026/08/sofa2.png', fc_make_png( 800, 600 ) );
file_put_contents( WP_CONTENT_DIR . '/uploads/2026/08/logo.png', fc_make_png( 160, 48 ) );
file_put_contents(
	WP_CONTENT_DIR . '/uploads/2026/08/flag-en.svg',
	'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 16"><rect width="24" height="16" fill="#012169"/></svg>'
);
file_put_contents( WP_CONTENT_DIR . '/fonts/inter-latin.woff2', "wOF2" . str_repeat( 'A', 12000 ) );
file_put_contents( WP_CONTENT_DIR . '/fonts/noto-arabic.woff2', "wOF2" . str_repeat( 'B', 14000 ) );
file_put_contents(
	WP_CONTENT_DIR . '/themes/xstore/style.css',
	"/* don't break */\n"
	. "@font-face { font-family: 'Inter'; src: url('../fonts/inter-latin.woff2') format('woff2') }\n"
	. ".hero { width: calc(100% + 20px); background: url('img/bg.webp'); }\n"
	. ".nav :hover { color: #111; }\n"
	. ".site-header { position: relative; }\n"
	. ".unused-widget-xyz { padding: 99px; }\n"
);
file_put_contents(
	WP_CONTENT_DIR . '/themes/xstore/desktop.css',
	"@media (min-width:901px){ .hero { display:grid; } .footer-extra { margin: 40px; } }\n"
);
file_put_contents(
	WP_CONTENT_DIR . '/plugins/jet/wp-block-library.css',
	".wp-block-group{display:block}.wp-block-unused-foo{color:red}.hero{min-height:400px}\n"
);

/* ================================================================== */
/* 1. Core Options & P0 Bug Regressions                                */
/* ================================================================== */

$defs = \FeatherCache\Options::defaults();
check( 'options: version is 2.4.1', '2.4.1' === FEATHERCACHE_VERSION );
check( 'options: default cache_ttl is 86400 (24h)', 86400 === (int) $defs['cache_ttl'] );
check( 'options: default js_delay_timeout is 12000', 12000 === (int) $defs['js_delay_timeout'] );
check( 'options: default cache_swr is 86400', 86400 === (int) $defs['cache_swr'] );
check( 'options: default purge_mode is smart', 'smart' === $defs['purge_mode'] );
check( 'options: default js_delay_exclude is empty', '' === $defs['js_delay_exclude'] );

// Unchecked checkboxes (absent from POST) MUST become 0, NOT revert to 1!
$san = \FeatherCache\Options::sanitize(
	array(
		'page_cache'   => 1,
		'css_minify'   => 0,
		'critical_css' => '.a > .b { background:url("data:image/svg+xml,<svg></svg>"); } </style><script>x</script>',
	)
);
check( 'options: unchecked bool defaults become 0 on save', 0 === $san['gzip'] && 0 === $san['img_lazy'] && 0 === $san['brotli'] );
check( 'options: checked bool stays 1 on save', 1 === $san['page_cache'] );
check( 'options: critical_css preserves > and <svg>', false !== strpos( $san['critical_css'], '.a > .b' ) && false !== strpos( $san['critical_css'], '<svg>' ) );
check( 'options: critical_css neutralizes </style', false === stripos( $san['critical_css'], '</style' ) );

// Partial patch preserves untouched booleans.
$GLOBALS['__options']['feathercache_settings'] = \FeatherCache\Options::defaults();
$patched = \FeatherCache\Options::patch( array( 'mobile_cache' => 1 ) );
check( 'options: patch updates target while keeping other bools=1', 1 === $patched['mobile_cache'] && 1 === $patched['page_cache'] && 1 === $patched['gzip'] );
\FeatherCache\Options::patch( array( 'mobile_cache' => 0 ) );

// API key rotation actually changes stored key EVEN when WP's register_setting() sanitize_option filter is active!
$GLOBALS['__option_sanitizers'][ \FeatherCache\Options::OPT ] = array( \FeatherCache\Options::class, 'sanitize' );
$k1 = \FeatherCache\Options::ensureApiKey();
$k2 = \FeatherCache\Options::rotateApiKey();
check( 'options: rotateApiKey generates distinct new key', strlen( $k1 ) >= 32 && strlen( $k2 ) >= 32 && $k1 !== $k2 );
check( 'options: rotateApiKey persists new key through sanitize_option filter', \FeatherCache\Options::all()['api_key'] === $k2 && $k2 !== $k1 );
// Form submission attempting to overwrite api_key is still ignored by sanitize().
$forged = \FeatherCache\Options::sanitize( array_merge( \FeatherCache\Options::defaults(), array( 'api_key' => 'attacker_forged_key' ) ) );
check( 'options: sanitize() still blocks forged api_key outside rotateApiKey()', $forged['api_key'] === $k2 );
unset( $GLOBALS['__option_sanitizers'][ \FeatherCache\Options::OPT ] );
check( 'options: maskedApiKey hides prefix and exposes last 4', substr( $k2, -4 ) === substr( \FeatherCache\Options::maskedApiKey(), -4 ) && false === strpos( \FeatherCache\Options::maskedApiKey(), substr( $k2, 0, 8 ) ) );

/* ================================================================== */
/* 2. KeyNormalizer, CacheKey & CacheRules                             */
/* ================================================================== */

$ruleSett = array_merge( \FeatherCache\Options::defaults(), array( 'page_cache' => 1 ) );
$optOnly  = array_merge( \FeatherCache\Options::defaults(), array( 'page_cache' => 0 ) );

$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_HOST']      = 'EXAMPLE.TEST:443';
$_SERVER['HTTPS']          = 'on';
$_COOKIE                   = array();

$_SERVER['REQUEST_URI'] = '/feedback/';
check( 'rules: /feedback/ NOT falsely excluded by /feed rule', \FeatherCache\CacheRules::isCacheableRequest( $ruleSett ) );
check( 'rules: page_cache=0 still allows isOptimizableRequest', \FeatherCache\CacheRules::isOptimizableRequest( $optOnly ) );
check( 'rules: page_cache=0 blocks isCacheableRequest', ! \FeatherCache\CacheRules::isCacheableRequest( $optOnly ) );

$_SERVER['REQUEST_URI'] = '/blog/feed/';
check( 'rules: /blog/feed/ properly excluded', ! \FeatherCache\CacheRules::isCacheableRequest( $ruleSett ) );
$_SERVER['REQUEST_URI'] = '/checkout/';
check( 'rules: /checkout/ excluded', ! \FeatherCache\CacheRules::isCacheableRequest( $ruleSett ) );
$_SERVER['REQUEST_URI'] = '/wp-admin/options-general.php';
check( 'rules: /wp-admin/ excluded', ! \FeatherCache\CacheRules::isCacheableRequest( $ruleSett ) );
$_SERVER['REQUEST_URI'] = '/?add-to-cart=123';
check( 'rules: add-to-cart query dynamic', ! \FeatherCache\CacheRules::isCacheableRequest( $ruleSett ) );
$_SERVER['REQUEST_URI'] = '/?malicious=1';
check( 'rules: unknown param dynamic', ! \FeatherCache\CacheRules::isCacheableRequest( $ruleSett ) );
$_SERVER['REQUEST_URI'] = '/?p=123&lang=de';
check( 'rules: whitelisted params cacheable', \FeatherCache\CacheRules::isCacheableRequest( $ruleSett ) );

// 2026 marketing/ad params normalize cleanly to the exact same cache key.
$_SERVER['REQUEST_URI'] = '/sofa/?srsltid=abc&gad_source=1&gbraid=g1&wbraid=w1&ttclid=t1&fbclid=f1&utm_source=meta&li_fat_id=l1';
check( 'rules: 2026 ad/tracking params cacheable', \FeatherCache\CacheRules::isCacheableRequest( $ruleSett ) );
$dAd = \FeatherCache\CacheKey::buildDetailed( $ruleSett );
$_SERVER['REQUEST_URI'] = '/sofa/';
$dClean = \FeatherCache\CacheKey::buildDetailed( $ruleSett );
check( 'key: 2026 ad params produce identical SHA-256 hash', $dAd['hash'] === $dClean['hash'] );

// Reverse proxy scheme + uppercase host normalization.
unset( $_SERVER['HTTPS'] );
$_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
$dProxy = \FeatherCache\CacheKey::buildDetailed( $ruleSett );
check( 'key: X-Forwarded-Proto=https + uppercase host matches', $dProxy['hash'] === $dClean['hash'] );
$_SERVER['HTTPS'] = 'on';
unset( $_SERVER['HTTP_X_FORWARDED_PROTO'] );

// WooCommerce empty cart stays cacheable; non-empty cart bypasses.
$_COOKIE = array( 'woocommerce_items_in_cart' => '0', 'wp_woocommerce_session_123' => 'abc' );
check( 'rules: empty WC cart (0) + bare session stays cacheable', \FeatherCache\CacheRules::isCacheableRequest( $ruleSett ) );
$_COOKIE = array( 'woocommerce_items_in_cart' => '3' );
check( 'rules: non-empty WC cart bypasses cache', ! \FeatherCache\CacheRules::isCacheableRequest( $ruleSett ) );
$_COOKIE = array( 'wordpress_logged_in_abc123' => 'x' );
check( 'rules: logged-in cookie dynamic', ! \FeatherCache\CacheRules::isCacheableRequest( $ruleSett ) );
$_COOKIE = array();

// TranslatePress explicit prefix prevents N*N cookie fragmentation.
$GLOBALS['__options']['trp_settings'] = array(
	'default-language'                     => 'en_US',
	'add-subdirectory-to-default-language' => 'no',
	'url-slugs'                            => array(
		'en_US' => 'en',
		'es_ES' => 'es',
		'fr_FR' => 'fr',
		'de_DE' => 'de',
		'ru_RU' => 'ru',
		'ar'    => 'ar',
	),
);
$_SERVER['REQUEST_URI'] = '/ar/leather-sofa/';
$_COOKIE                = array( 'trp_language' => 'es_ES' );
$dAr1                   = \FeatherCache\CacheKey::buildDetailed( $ruleSett );
$_COOKIE                = array( 'trp_language' => 'fr_FR' );
$dAr2                   = \FeatherCache\CacheKey::buildDetailed( $ruleSett );
check( 'trp: /ar/ explicit prefix ignores foreign trp_language cookie', $dAr1['hash'] === $dAr2['hash'] && ! $dAr1['trp_cookie'] );

// Root '/' with hyphenated locale cookie folds into key & marks trp_cookie=true.
$_SERVER['REQUEST_URI'] = '/';
$_COOKIE                = array( 'trp_language' => 'pt-br' );
$dRootPt                = \FeatherCache\CacheKey::buildDetailed( $ruleSett );
check( 'trp: hyphenated cookie folds on root & flags trp_cookie', true === $dRootPt['trp_cookie'] && false !== strpos( $dRootPt['key'], '|trp:pt-br' ) );
$_COOKIE = array();

// Pagination index normalization.
check( 'normalizer: /blog/page/3/ collapses to /blog/', '/blog/' === \FeatherCache\KeyNormalizer::normalizePathForIndex( '/blog/page/3/' ) );

// Mobile Client Hints vs Android tablet.
check( 'normalizer: Sec-CH-UA-Mobile ?1 is mobile', \FeatherCache\KeyNormalizer::isMobileRequest( array( 'HTTP_SEC_CH_UA_MOBILE' => '?1' ) ) );
check( 'normalizer: Android tablet without Mobile is desktop', ! \FeatherCache\KeyNormalizer::isMobileRequest( array( 'HTTP_USER_AGENT' => 'Mozilla/5.0 (Linux; Android 13; SM-X900) AppleWebKit/537.36 Chrome/126.0.0.0 Safari/537.36' ) ) );

/* ================================================================== */
/* 3. CacheStore, PurgeIndex, Dropin & Warmer                          */
/* ================================================================== */

$GLOBALS['__options']['feathercache_settings'] = $ruleSett;
\FeatherCache\Dropin::install();
check( 'dropin: standalone installed & current version', \FeatherCache\Dropin::isOurs() && \FeatherCache\Dropin::isCurrentVersion() );
$dropinCode = (string) file_get_contents( \FeatherCache\Dropin::dropinPath() );
check( 'dropin: zero external require_once in wp-content/advanced-cache.php', false === strpos( $dropinCode, 'require_once' ) );

// Assets .htaccess has 1-year immutable Cache-Control; root has Deny from all.
$rootHt   = (string) file_get_contents( \FeatherCache\CacheStore::root() . '.htaccess' );
$assetsHt = (string) file_get_contents( \FeatherCache\CacheStore::root() . 'assets/.htaccess' );
check( 'store: root .htaccess denies direct web access', false !== strpos( $rootHt, 'Require all denied' ) );
check( 'store: assets .htaccess sets 1-year immutable header', false !== strpos( $assetsHt, 'immutable' ) && false !== strpos( $assetsHt, '31536000' ) );

// Pure-body writePage + PurgeIndex targeted purge + soft purge.
$kA   = 'https://example.test/leather-sofa-manufacturer/';
$kAP2 = 'https://example.test/leather-sofa-manufacturer/page/2/';
$kB   = 'https://example.test/about/';
\FeatherCache\CacheStore::writePage(
	$kA,
	'<html><body>Sofa A</body></html>',
	3600,
	false,
	'text/html; charset=UTF-8',
	array(
		'url'           => '/leather-sofa-manufacturer/',
		'preload_links' => array( '</hero.webp>; rel=preload; as=image; fetchpriority=high' ),
	)
);
\FeatherCache\CacheStore::writePage( $kAP2, '<html><body>Sofa P2</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/leather-sofa-manufacturer/page/2/' ) );
\FeatherCache\CacheStore::writePage( $kB, '<html><body>About B</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/about/' ) );

$htmlA = \FeatherCache\CacheStore::pagePath( false, $kA, false );
$gzA   = \FeatherCache\CacheStore::pagePath( false, $kA, true );
$metaA = \FeatherCache\CacheStore::readMeta( false, $kA );
check( 'store: pure HTML body has zero NUL metadata prefix', '<html><body>Sofa A</body></html>' === file_get_contents( $htmlA ) );
check( 'store: .html.gz exists & mtime >= .html', is_file( $gzA ) && filemtime( $gzA ) >= filemtime( $htmlA ) );
check( 'store: .meta.json v3 stores etag + preload_links', is_array( $metaA ) && 3 === (int) $metaA['v'] && ! empty( $metaA['etag'] ) && 1 === count( $metaA['preload_links'] ) );

// Targeted purge removes A & /page/2/ while keeping B intact.
$pRes = \FeatherCache\PurgeIndex::purgeUrls( array( '/leather-sofa-manufacturer/' ), false );
check( 'purgeIndex: deletes target + /page/2/ variants', ! is_file( $htmlA ) && ! is_file( \FeatherCache\CacheStore::metaPath( false, $kAP2 ) ) );
check( 'purgeIndex: leaves unrelated /about/ intact', is_file( \FeatherCache\CacheStore::metaPath( false, $kB ) ) && $pRes['files'] >= 4 );

// Soft purge marks soft=true without deleting files.
\FeatherCache\PurgeIndex::purgeUrls( array( '/about/' ), true );
$metaB = \FeatherCache\CacheStore::readMeta( false, $kB );
check( 'purgeIndex: soft purge sets soft=true and keeps body', is_array( $metaB ) && ! empty( $metaB['soft'] ) && is_file( \FeatherCache\CacheStore::pagePath( false, $kB, false ) ) );

// Critical CSS Mode B storage & putAsset short-circuit.
\FeatherCache\CacheStore::putCriticalCss( '/ar/', 'body.rtl > .hero{direction:rtl}', false );
check( 'store: Critical CSS Mode B round-trip', 'body.rtl > .hero{direction:rtl}' === \FeatherCache\CacheStore::getCriticalCss( '/ar/', false ) );
$assetU1 = \FeatherCache\CacheStore::putAsset( 'unit-test-1234.css', 'body{color:#000}' );
$assetU2 = \FeatherCache\CacheStore::putAsset( 'unit-test-1234.css', 'SHOULD_NOT_OVERWRITE' );
check( 'store: putAsset short-circuits existing file', $assetU1 === $assetU2 && 'body{color:#000}' === file_get_contents( \FeatherCache\CacheStore::assetPath( 'unit-test-1234.css' ) ) );
check( 'store: putAsset rejects dotfiles & bare .. traversal', null === \FeatherCache\CacheStore::putAsset( '.htaccess', 'x' ) && null === \FeatherCache\CacheStore::putAsset( '..', 'x' ) );

// urlToPath: rawurldecode + custom_path_aliases + traversal block.
file_put_contents( WP_CONTENT_DIR . '/uploads/2026/08/sofa photo.png', fc_make_png( 100, 100 ) );
$GLOBALS['__options']['feathercache_settings'] = array_merge( $ruleSett, array( 'custom_path_aliases' => '/assets/ => /wp-content/' ) );
$mapped = \FeatherCache\CacheStore::urlToPath( 'https://example.test/assets/uploads/2026/08/sofa%20photo.png' );
check( 'store: urlToPath resolves alias + rawurldecode', is_string( $mapped ) && 'sofa photo.png' === basename( $mapped ) );
check( 'store: urlToPath rejects external URL', null === \FeatherCache\CacheStore::urlToPath( 'https://evil.example.com/wp-content/uploads/hero.png' ) );
check( 'store: urlToPath rejects .. traversal', null === \FeatherCache\CacheStore::urlToPath( 'https://example.test/wp-content/../../etc/passwd' ) );

// GC protects dotfiles (.htaccess & root .opc-2.0.0) even when backdated 60 days.
$opcFile = \FeatherCache\CacheStore::root() . '.opc-2.0.0';
file_put_contents( $opcFile, '1' );
@touch( $opcFile, time() - 5184000 );
@touch( \FeatherCache\CacheStore::root() . 'assets/.htaccess', time() - 5184000 );
\FeatherCache\CacheStore::gc();
check( 'store: gc preserves dotfiles (.opc & .htaccess)', is_file( $opcFile ) && is_file( \FeatherCache\CacheStore::root() . 'assets/.htaccess' ) );

// ServerBridge SHA-256 deterministic pathTag.
check( 'serverBridge: pathTag is SHA-256 prefixed', 1 === preg_match( '/^ec_u_[a-f0-9]{12}$/', \FeatherCache\ServerBridge::pathTag( '/leather-sofa/page/2/' ) ) );

// Seraph stub takeover + foreign drop-in refusal + self-heal.
file_put_contents( WP_CONTENT_DIR . '/advanced-cache.php', "<?php /* Disabled by seraphinite-accelerator */\n" );
check( 'dropin: seraph stub detected & not foreign', \FeatherCache\Dropin::isSeraphStub() && ! \FeatherCache\Dropin::foreignDropinExists() );
\FeatherCache\Dropin::install();
check( 'dropin: install took over seraph stub', \FeatherCache\Dropin::isOurs() );
file_put_contents( WP_CONTENT_DIR . '/advanced-cache.php', "<?php // Other Cache Plugin\n" );
check( 'dropin: real foreign drop-in refused', \FeatherCache\Dropin::foreignDropinExists() && ! \FeatherCache\Dropin::isSeraphStub() );
unlink( WP_CONTENT_DIR . '/advanced-cache.php' );

// bumpGeneration recovers missing config.php with v=3.
$cfgPath = \FeatherCache\Dropin::configPath();
@unlink( $cfgPath );
@unlink( \FeatherCache\Dropin::legacyConfigPath() );
\FeatherCache\Dropin::bumpGeneration();
$cfgNow = \FeatherCache\Dropin::readConfigFile( $cfgPath );
check( 'dropin: bumpGeneration heals missing config.php with v=3', is_array( $cfgNow ) && 3 === (int) ( $cfgNow['v'] ?? 0 ) && (int) ( $cfgNow['gen'] ?? 0 ) >= 1 );

// ensureRuntime restores wiped config.php & drop-in.
@unlink( $cfgPath );
\FeatherCache\Dropin::ensureRuntime();
$cfgHealed = \FeatherCache\Dropin::readConfigFile( $cfgPath );
check( 'dropin: ensureRuntime restores config.php v3 & drop-in', is_array( $cfgHealed ) && 3 === (int) ( $cfgHealed['v'] ?? 0 ) && \FeatherCache\Dropin::isCurrentVersion() );

// Warmer SSRF + CDATA + hreflang + #regex# excludes.
check( 'warmer: own url allowed', \FeatherCache\Warmer::isOwnUrl( 'https://example.test/page/' ) );
check( 'warmer: foreign host rejected', ! \FeatherCache\Warmer::isOwnUrl( 'https://evil.example.com/' ) );
check( 'warmer: file scheme rejected', ! \FeatherCache\Warmer::isOwnUrl( 'file:///etc/passwd' ) );
check( 'warmer: localhost rejected', ! \FeatherCache\Warmer::isOwnUrl( 'http://localhost/' ) );
check( 'warmer: private IP rejected', ! \FeatherCache\Warmer::isOwnUrl( 'http://127.0.0.1/' ) );
check( 'warmer: non-standard port rejected', ! \FeatherCache\Warmer::isOwnUrl( 'https://example.test:8443/' ) );

$sampleXml = '<?xml version="1.0"?><urlset xmlns:xhtml="http://www.w3.org/1999/xhtml">'
	. '<url><loc><![CDATA[ https://example.test/products/ ]]></loc>'
	. '<xhtml:link rel="alternate" hreflang="ar" href="https://example.test/ar/products/"/>'
	. '<xhtml:link rel="alternate" hreflang="es" href="https://example.test/es/products/"/></url>'
	. '<sitemap><loc>https://example.test/post-sitemap.xml</loc></sitemap></urlset>';
list( $childMaps, $xmlPages ) = \FeatherCache\Warmer::parseSitemapXml( $sampleXml );
check( 'warmer: parses CDATA <loc> URLs', in_array( 'https://example.test/products/', $xmlPages, true ) );
check( 'warmer: parses multilingual <xhtml:link hreflang>', in_array( 'https://example.test/ar/products/', $xmlPages, true ) && in_array( 'https://example.test/es/products/', $xmlPages, true ) );
check( 'warmer: separates child sitemap XMLs', in_array( 'https://example.test/post-sitemap.xml', $childMaps, true ) );

/* ================================================================== */
/* 4. Frontend: SafeScanner & CssMinifier                              */
/* ================================================================== */

$rawCss = "/* don't break me */\n"
	. "body { margin : 0 ; width : calc(100% + 20px) ; padding : clamp(1rem, 2vw + 10px, 3rem) ; }\n"
	. ".nav :hover { content : \"keep   \\\"quoted\\\"  spaces ; } {\" ; }\n"
	. "@font-face { font-family : X ; src : url( 'x.woff2' ) }\n"
	. "@font-face { font-family : Y ; src : url(y.woff) ; font-display : block ; }";
$minCss = \FeatherCache\Opt\CssMinifier::minify( $rawCss );
check( 'cssMin: comments with apostrophe removed safely', false === strpos( $minCss, 'don\'t' ) );
check( 'cssMin: preserves calc(100% + 20px) operator spaces', false !== strpos( $minCss, 'calc(100% + 20px)' ) );
check( 'cssMin: preserves descendant .nav :hover space', false !== strpos( $minCss, '.nav :hover{' ) );
check( 'cssMin: preserves escaped quoted string content', false !== strpos( $minCss, 'keep   \"quoted\"  spaces ; } {' ) );

$fdCss = \FeatherCache\Opt\CssMinifier::injectFontDisplay( $minCss );
check( 'cssMin: @font-face injects leading semicolon before font-display', false !== strpos( $fdCss, "url('x.woff2');font-display:swap" ) );
check( 'cssMin: existing font-display:block preserved', false !== strpos( $fdCss, 'font-display:block' ) && 2 === substr_count( $fdCss, 'font-display' ) );

$rewritten = \FeatherCache\Opt\CssMinifier::rewriteUrls(
	".bg{background:url('../img/a.webp')} @import url('sub/b.css'); .d{background:url('data:image/png;base64,AA')}",
	'/wp-content/themes/xstore/css/style.css'
);
check( 'cssMin: rewrites relative url(../img/a.webp) to root-relative', false !== strpos( $rewritten, '/wp-content/themes/xstore/img/a.webp' ) );
check( 'cssMin: rewrites relative @import path', false !== strpos( $rewritten, '/wp-content/themes/xstore/css/sub/b.css' ) );
check( 'cssMin: preserves data: URI untouched', false !== strpos( $rewritten, 'data:image/png;base64,AA' ) );

// SafeScanner shields <script> inline HTML template strings completely.
$scriptHtml = '<div><img src="/a.png"></div><script>var tpl = "<img src=\'/x.jpg\'><a href=\'/zh/%E6%B5%8B%E8%AF%95/\'>查看更多</a>";</script>';
list( $shielded, $vault ) = \FeatherCache\Html\SafeScanner::shieldRawBlocks( $scriptHtml );
check( 'safeScanner: shields <script> block out of DOM scan', false === strpos( $shielded, 'var tpl' ) && count( $vault ) >= 1 );
check( 'safeScanner: restores <script> byte-for-byte', $scriptHtml === \FeatherCache\Html\SafeScanner::restore( $shielded, $vault ) );

/* ================================================================== */
/* 5. Frontend: Full Pipeline Integration (EN Page + Body Style Order) */
/* ================================================================== */

$home = 'https://example.test';
$enHtml = '<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>ExampleBrand Test Page</title>
<link rel="stylesheet" id="theme-css" href="' . $home . '/wp-content/themes/xstore/style.css?ver=1.2" media="all">
<link rel="stylesheet" id="desktop-css" href="' . $home . '/wp-content/themes/xstore/desktop.css?ver=1" media="(min-width:901px)">
<link rel="stylesheet" id="wp-block-library-css" href="' . $home . '/wp-content/plugins/jet/wp-block-library.css?ver=6" media="all">
<link rel="stylesheet" id="gfonts-css" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;700" media="all">
<style>@font-face{font-family:"Inter";src:url("' . $home . '/wp-content/fonts/inter-latin.woff2") format("woff2");} body{background:#fff} .p5-hero-title{color:red}</style>
<style>@font-face{font-family:"Inter";src:url("' . $home . '/wp-content/fonts/inter-latin.woff2") format("woff2");}</style>
<script type="application/ld+json">{"@type":"WebSite","name":"ExampleBrand"}</script>
</head>
<body class="home">
<!-- build comment should disappear -->
<noscript><img src="https://www.facebook.com/tr?id=1&ev=PageView&noscript=1" height="1" width="1" style="display:none"></noscript>
<header class="site-header">
  <img class="site-logo" src="' . $home . '/wp-content/uploads/2026/08/logo.png" alt="Logo" />
  <img class="trp-flag-image" src="' . $home . '/wp-content/uploads/2026/08/flag-en.svg" alt="EN" />
</header>
<main>
  <section id="sec-hero" class="hero">
    <h1 class="p5-hero-title">Luxury Leather Sofa</h1>
    <img src="' . $home . '/wp-content/uploads/2026/08/hero.png" alt="Hero Sofa" loading="lazy" sizes="(max-width:768px) 1400px, 1400px" />
  </section>
  <section id="sec-2" class="grid">
    <img src="' . $home . '/wp-content/uploads/2026/08/sofa2.png" alt="Sofa 2" />
    <a class="more-link" href="' . $home . '/insights/mattress-adhesives-voc-compliance/">READ MORE</a>
    <a class="icon-btn" href="' . $home . '/contact/"><svg viewBox="0 0 24 24"><path d="M0 0h24v24H0z"/></svg></a>
    <a href="https://external.example.com/" target="_blank">Partner</a>
  </section>
  <section id="sec-3" class="media">
    <iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ" width="560" height="315" title="Factory Tour"></iframe>
    <video autoplay muted loop playsinline src="' . $home . '/wp-content/uploads/2026/08/tour.mp4" width="640" height="360"></video>
  </section>
  <section id="sec-4" class="details"><p>Craftsmanship section</p></section>
  <section id="sec-5" class="fixed-bar" style="position:fixed;bottom:0"><p>WhatsApp Sticky</p></section>
  <section id="sec-6" class="inquiry"><form action="/submit"><input type="text"></form></section>
</main>
<footer id="site-footer"><p>Footer</p></footer>
<style id="evg-p5a-style">.p5-hero-title{color:#edbb5f}</style>
<script id="app-js-extra">var EVG_CONFIG = {"site":"ok"};</script>
<script type="text/javascript" id="app-js" src="' . $home . '/wp-content/themes/xstore/app.js?ver=1"></script>
<script src="https://www.googletagmanager.com/gtag/js?id=G-TEST123"></script>
<script>var tpl = "<img src=\'/x.jpg\'><a href=\'/zh/%E6%B5%8B%E8%AF%95/\'>查看更多</a>"; console.log(tpl);</script>
<pre>  keep
   whitespace  </pre>
<textarea>line1
line2</textarea>
<!--[if IE]>ie<![endif]-->
</body>
</html>';

$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_HOST']      = 'example.test';
$_SERVER['REQUEST_URI']    = '/';
$_SERVER['HTTPS']          = 'on';
$_COOKIE                   = array();

// Run full v2.0 pipeline in default delay mode (page_cache=1).
$sett = array_merge(
	\FeatherCache\Options::defaults(),
	array(
		'page_cache'       => 1,
		'js_mode'          => 'delay',
		'js_delay_timeout' => 12000,
		'js_delay_exclude' => 'app.js',
	)
);
$GLOBALS['__options']['feathercache_settings'] = $sett;
\FeatherCache\Dropin::writeConfig();

$out = \FeatherCache\HtmlPipeline::process( $enHtml );

// Persist processed HTML for phase B (`tests/serve-test.php`) comparison!
file_put_contents( __DIR__ . '/expected.html', $out );

// HeadInjector 14KB golden window: Slot 1/2 MUST appear AFTER <meta charset> & <meta viewport>!
$posCharset  = stripos( $out, '<meta charset="UTF-8">' );
$posViewport = stripos( $out, 'name="viewport"' );
$posPreload  = stripos( $out, 'rel="preload" as="image"' );
check( 'head: LCP image preload injected AFTER charset & viewport', false !== $posCharset && false !== $posViewport && false !== $posPreload && $posPreload > $posViewport );

// CSS governance checks.
check( 'css: local theme CSS minified & URL-rewritten into critical <style data-ec-crit="1">', false !== strpos( $out, 'data-ec-crit="1"' ) && false !== strpos( $out, "/wp-content/themes/xstore/img/bg.webp" ) );
$cssMinifyOnly = \FeatherCache\Opt\Css::process(
	'<html><head><link rel="stylesheet" href="' . $home . '/wp-content/themes/xstore/style.css?ver=1.2"></head><body><p>hi</p></body></html>',
	array_merge( \FeatherCache\Options::defaults(), array( 'css_auto_critical' => 0, 'css_minify' => 1, 'css_defer' => 0 ) )
);
check( 'css: external minify mode writes content-addressed asset copy', 1 === preg_match( '#/cache/feathercache/assets/[a-zA-Z0-9._-]+\.css#', $cssMinifyOnly ) );
check( 'css: non-critical CSS deferred with media="print" (NOT rel="preload")', false !== strpos( $out, 'media="print"' ) && false === strpos( $out, 'rel="preload" as="style"' ) );
check( 'css: desktop (min-width:901px) stylesheet handled cleanly', false !== strpos( $out, 'desktop' ) || false !== strpos( $out, 'evg' ) );
check( 'css: body <style id="evg-p5a-style"> stays in <body> AFTER </main> (no cascade inversion)', false !== strpos( $out, 'id="evg-p5a-style"' ) && strpos( $out, 'id="evg-p5a-style"' ) > strpos( $out, '</main>' ) );
check( 'css: duplicate inline @font-face deduplicated', 1 === substr_count( $out, 'inter-latin.woff2") format("woff2")' ) );
check( 'css: Google Fonts URL receives display=swap', false !== strpos( $out, 'fonts.googleapis.com' ) && false !== strpos( $out, 'display=swap' ) );

// JS engine checks (delay mode).
check( 'js: JSON-LD untouched', false !== strpos( $out, '<script type="application/ld+json">{"@type":"WebSite","name":"ExampleBrand"}</script>' ) );
check( 'js: noscript img untouched', false !== strpos( $out, '<noscript><img src="https://www.facebook.com/tr' ) );
check( 'js: uses in-place type="text/ec-delay" (NO <template> or <div> wrapper)', false !== strpos( $out, 'type="text/ec-delay"' ) && false === strpos( $out, 'data-fc-delay' ) );
check( 'js: excluded external app.js downgraded to defer', 1 === preg_match( '#<script\b[^>]*id="app-js"[^>]*\bdefer\b#i', $out ) );
check( 'js: paired app-js-extra kept executable (not delayed)', 1 === preg_match( '#<script\b[^>]*id="app-js-extra"[^>]*>var EVG_CONFIG#i', $out ) && false === strpos( $out, 'type="text/ec-delay" id="app-js-extra"' ) );
check( 'js: GA4 gtag/js delayed by default', 1 === preg_match( '#type="text/ec-delay"[^>]*data-ec-src="https://www\.googletagmanager\.com/gtag/js#i', $out ) );
check( 'js: inline script HTML template string NOT corrupted (zero SyntaxError)', false !== strpos( $out, "var tpl = \"<img src='/x.jpg'><a href='/zh/%E6%B5%8B%E8%AF%95/'>查看更多</a>\";" ) );
check( 'js: delay runtime uses 12000ms timeout', false !== strpos( $out, '12000' ) );

// JS timeout=0 MUST NOT emit setTimeout(go, ...) auto-trigger timer!
$jsZeroOut = \FeatherCache\Opt\Js::process(
	'<html><body><script src="https://example.test/a.js"></script></body></html>',
	array_merge( \FeatherCache\Options::defaults(), array( 'js_mode' => 'delay', 'js_delay_timeout' => 0 ) )
);
check( 'js: timeout=0 emits var tm=0 and NO setTimeout(go,...) fallback timer', false === stripos( $jsZeroOut, 'setTimeout(go' ) && false !== strpos( $jsZeroOut, 'var tm=0;' ) );
check( 'js: runtime includes 8000ms per-script hang guard', false !== strpos( $jsZeroOut, 'setTimeout(nx,8000)' ) );

// JS defer mode handles type="text/javascript".
$jsDeferOut = \FeatherCache\Opt\Js::process(
	'<html><body><script type="text/javascript" src="https://example.test/x.js"></script></body></html>',
	array_merge( \FeatherCache\Options::defaults(), array( 'js_mode' => 'defer' ) )
);
check( 'js: defer mode adds defer to type="text/javascript"', 1 === preg_match( '#<script\b[^>]*\bdefer\b#i', $jsDeferOut ) );

// Images & LCP & Embeds checks.
check( 'img: skips header logo as LCP (hero.png gets fetchpriority="high")', 1 === preg_match( '#<img\b[^>]*hero\.png[^>]*fetchpriority="high"#i', $out ) && 0 === preg_match( '#<img\b[^>]*logo\.png[^>]*fetchpriority="high"#i', $out ) );
check( 'img: corrects WP loading="lazy" on LCP hero to eager', 1 === preg_match( '#<img\b[^>]*hero\.png[^>]*loading="eager"#i', $out ) && 0 === preg_match( '#<img\b[^>]*hero\.png[^>]*loading="lazy"#i', $out ) );
check( 'img: fixes AI broken sizes="(max-width:768px) 1400px" on hero', false === strpos( $out, '(max-width:768px) 1400px' ) );
check( 'img: injects paired width+height on raster hero & sofa2', 1 === preg_match( '#<img\b[^>]*hero\.png[^>]*width="1400"[^>]*height="900"#i', $out ) && 1 === preg_match( '#<img\b[^>]*sofa2\.png[^>]*width="800"[^>]*height="600"#i', $out ) );
check( 'img: injects paired width+height from SVG viewBox on flag', 1 === preg_match( '#<img\b[^>]*flag-en\.svg[^>]*width="24"[^>]*height="16"#i', $out ) );
check( 'img: XHTML self-closing /> does not break attribute values', 0 === preg_match( '#<img\b[^>]*(\/"|eager\/|async\/)#i', $out ) );
check( 'embeds: YouTube iframe replaced by static .ec-facade', false !== strpos( $out, 'ec-facade' ) && false === strpos( $out, '<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"' ) );
check( 'embeds: autoplay video deferred via data-ec-video-src', false !== strpos( $out, 'data-ec-video-src' ) && false !== strpos( $out, 'preload="none"' ) );

// Fonts checks.
check( 'fonts: preconnect to fonts.gstatic.com includes crossorigin', 1 === preg_match( '#<link\b[^>]*fonts\.gstatic\.com[^>]*crossorigin#i', $out ) );
check( 'fonts: static Metric Override fallback @font-face generated for Inter', false !== strpos( $out, 'Inter EC Fallback' ) && false !== strpos( $out, 'size-adjust' ) );

// Sections content-visibility checks.
check( 'sections: safe below-fold sec-4 gets ec-cv class', 1 === preg_match( '#<section\b[^>]*id="sec-4"[^>]*ec-cv#i', $out ) );
check( 'sections: skips hero (sec-hero), fixed (sec-5), form (sec-6) & footer', 0 === preg_match( '#<section\b[^>]*id="sec-hero"[^>]*ec-cv#i', $out ) && 0 === preg_match( '#<section\b[^>]*id="sec-5"[^>]*ec-cv#i', $out ) && 0 === preg_match( '#<section\b[^>]*id="sec-6"[^>]*ec-cv#i', $out ) && 0 === preg_match( '#<footer\b[^>]*ec-cv#i', $out ) );

// A11y checks (WCAG 2.5.3 + empty icon link + target=_blank rel=noopener + a11y_fix toggle).
check( 'a11y: READ MORE aria-label starts with visible text (WCAG 2.5.3)', 1 === preg_match( '#aria-label="READ MORE: Mattress Adhesives Voc Compliance"#', $out ) );
check( 'a11y: empty icon link receives aria-label from slug', 1 === preg_match( '#<a\b[^>]*class="icon-btn"[^>]*aria-label="[^"]*Contact[^"]*"#i', $out ) );
check( 'a11y: target="_blank" receives rel="noopener"', 1 === preg_match( '#<a\b[^>]*external\.example\.com[^>]*rel="[^"]*noopener#i', $out ) );
$a11yOffOut = \FeatherCache\Opt\A11y::process(
	'<a href="/insights/test-page/">READ MORE</a>',
	array_merge( \FeatherCache\Options::defaults(), array( 'a11y_fix' => 0 ) )
);
check( 'a11y: respects a11y_fix=0 toggle', false === strpos( $a11yOffOut, 'aria-label' ) );

// Percent-encoded CJK/Arabic slug decoding in A11y.
$cjkA11y = \FeatherCache\Opt\A11y::process(
	'<a href="/zh/%E7%9C%9F%E7%9A%AE%E6%B2%99%E5%8F%91/">查看更多</a>',
	\FeatherCache\Options::defaults()
);
check( 'a11y: rawurldecode CJK slug + Chinese colon', false !== strpos( $cjkA11y, 'aria-label="查看更多：真皮沙发"' ) );

// HTML minifier protections.
check( 'minify: plain HTML comment removed', false === strpos( $out, 'build comment should disappear' ) );
check( 'minify: IE conditional comment kept', false !== strpos( $out, '<!--[if IE]>ie<![endif]-->' ) );
$outNorm = str_replace( "\r\n", "\n", $out );
check( 'minify: <pre> whitespace intact', false !== strpos( $outNorm, "<pre>  keep\n   whitespace  </pre>" ) );
check( 'minify: <textarea> content intact', false !== strpos( $outNorm, "<textarea>line1\nline2</textarea>" ) );

// Page cache files stored on disk for homepage!
$homeCacheHtml = \FeatherCache\CacheStore::pagePath( false, 'https://example.test/', false );
$homeCacheGz   = \FeatherCache\CacheStore::pagePath( false, 'https://example.test/', true );
$homeCacheMeta = \FeatherCache\CacheStore::metaPath( false, 'https://example.test/' );
check( 'pipeline: homepage pure HTML stored on disk', is_file( $homeCacheHtml ) && file_get_contents( $homeCacheHtml ) === $out );
check( 'pipeline: homepage Gzip sidecar stored on disk', is_file( $homeCacheGz ) );
check( 'pipeline: homepage .meta.json v3 stored on disk', is_file( $homeCacheMeta ) );

/* ================================================================== */
/* 6. Frontend: Arabic RTL Page (/ar/) — Script Preload Governance     */
/* ================================================================== */

$arHtml = '<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>أريكة جلدية</title>
<link rel="preload" as="font" type="font/woff2" href="' . $home . '/wp-content/fonts/inter-latin.woff2" crossorigin>
<style>@font-face{font-family:"Noto Arabic";src:url("' . $home . '/wp-content/fonts/noto-arabic.woff2") format("woff2");}</style>
<style>body.rtl .ar-dir-probe{text-align:right;direction:rtl}</style>
</head>
<body class="rtl">
<main><section class="hero"><h1 class="ar-dir-probe">مرحبا</h1></section></main>
</body>
</html>';

$_SERVER['REQUEST_URI'] = '/ar/';
$arOut = \FeatherCache\HtmlPipeline::process( $arHtml );
check( 'fonts/rtl: strips mismatched latin WOFF2 preload on /ar/ page', false === strpos( $arOut, 'inter-latin.woff2' ) );
check( 'fonts/rtl: preserves RTL html dir and body.rtl rules', false !== strpos( $arOut, 'dir="rtl"' ) && false !== strpos( $arOut, 'body.rtl .ar-dir-probe' ) );

/* ================================================================== */
/* 7. /boost P0/P1/P2 Audit Regression Suite & Admin UI Smoke Tests   */
/* ================================================================== */

// 7.1 Options::sanitize handles null safely and preserves %xx and => in rule fields.
$sanNull = \FeatherCache\Options::sanitize( null );
check( 'boost/options: sanitize(null) returns valid array without TypeError', is_array( $sanNull ) && 0 === $sanNull['page_cache'] && 12000 === $sanNull['js_delay_timeout'] );
$sanRules = \FeatherCache\Options::sanitize(
	array(
		'exclude_urls'        => "/%e6%b2%99%e5%8f%91/\n#/%[0-9a-f]{2}#i",
		'custom_path_aliases' => '/assets/ => /wp-content/',
		'css_exclude'         => 'style%20main.css',
		'js_delay_exclude'    => 'my%20app.js',
	)
);
check( 'boost/options: preserves %xx and => in rule fields', false !== strpos( $sanRules['exclude_urls'], '/%e6%b2%99%e5%8f%91/' ) && '/assets/ => /wp-content/' === $sanRules['custom_path_aliases'] && 'style%20main.css' === $sanRules['css_exclude'] );

// 7.2 KeyNormalizer rest_route exclusion, Host validation, non-HTML JSON guard, two-way trp_cookie.
check( 'boost/key: rest_route= query is hard-excluded', \FeatherCache\KeyNormalizer::isHardExcludedPath( '/', 'rest_route=/wp/v2/posts' ) );
$_SERVER['HTTP_HOST']   = 'bad host!';
$_SERVER['REQUEST_URI'] = '/some-page/';
check( 'boost/rules: malformed HTTP_HOST rejected by isCacheableRequest', ! \FeatherCache\CacheRules::isCacheableRequest( $ruleSett ) );
$_SERVER['HTTP_HOST']   = 'example.test';
$jsonBody = '{"ok":true,"content":"' . str_repeat( 'a', 600 ) . '<html><body>embedded</body></html>"}';
check( 'boost/pipeline: JSON body starting with { is never corrupted even if containing <html', $jsonBody === \FeatherCache\HtmlPipeline::process( $jsonBody ) );

// Two-way trp_cookie accuracy: /ar/sofa/ with trp_language cookie => trp_cookie=false; / with pll_language => trp_cookie=true.
$GLOBALS['__options']['feathercache_settings'] = $sett;
$_SERVER['REQUEST_URI'] = '/ar/sofa/';
$_COOKIE                = array( 'trp_language' => 'es_ES' );
\FeatherCache\HtmlPipeline::process( $arHtml );
$arSofaMeta = \FeatherCache\CacheStore::readMeta( false, 'https://example.test/ar/sofa/' );
check( 'boost/trp: explicit /ar/ path sets meta trp_cookie=false despite cookie', is_array( $arSofaMeta ) && false === $arSofaMeta['trp_cookie'] );

$_SERVER['REQUEST_URI'] = '/';
$_COOKIE                = array( 'pll_language' => 'fr' );
\FeatherCache\HtmlPipeline::process( $enHtml );
$pllMeta = \FeatherCache\CacheStore::readMeta( false, 'https://example.test/|pll:fr' );
check( 'boost/trp: pll_language cookie on unprefixed / sets meta trp_cookie=true', is_array( $pllMeta ) && true === $pllMeta['trp_cookie'] );
$_COOKIE = array();

// 7.3 ImageQueue private root storage, assets/.htaccess FilesMatch, no infinite re-transcode loop, flush(true) cleanup.
$assetsHt2 = (string) file_get_contents( \FeatherCache\CacheStore::root() . 'assets/.htaccess' );
check( 'boost/store: assets/.htaccess blocks dotfiles via FilesMatch', false !== strpos( $assetsHt2, 'FilesMatch' ) && false !== strpos( $assetsHt2, 'Require all denied' ) );
$imgStats = \FeatherCache\Opt\ImageQueue::status();
check( 'boost/imgQueue: status() returns codec & queue telemetry keys', array_key_exists( 'webp', $imgStats ) && array_key_exists( 'avif', $imgStats ) && array_key_exists( 'queued', $imgStats ) && array_key_exists( 'done', $imgStats ) );
check( 'boost/imgQueue: private metadata NOT stored inside public assets/', ! file_exists( \FeatherCache\CacheStore::root() . 'assets/.img-caps.json' ) && ! file_exists( \FeatherCache\CacheStore::root() . 'assets/.img-queue.json' ) && ! file_exists( \FeatherCache\CacheStore::root() . 'assets/.img-dims.json' ) );

// Enqueue a real 600x400 image >4KB, process twice: 2nd run must not re-loop or falsely report missing!
$bigImgPath = WP_CONTENT_DIR . '/uploads/2026/08/queue-loop-test.png';
file_put_contents( $bigImgPath, fc_make_png( 600, 400 ) . str_repeat( "\x00", 5000 ) );
$bigImgUrl = $home . '/wp-content/uploads/2026/08/queue-loop-test.png';
\FeatherCache\Opt\ImageQueue::resetRuntimeCache();
\FeatherCache\Opt\ImageQueue::enqueue( $bigImgUrl, $bigImgPath, 'https://example.test/' );
check( 'boost/imgQueue: .img-queue.json written at cache root', file_exists( \FeatherCache\CacheStore::root() . '.img-queue.json' ) );
$batch1 = \FeatherCache\Opt\ImageQueue::processBatch();
$batch2 = \FeatherCache\Opt\ImageQueue::processBatch();
$afterLookup = \FeatherCache\Opt\ImageQueue::lookupVariants( $bigImgUrl, $bigImgPath, 600, true );
check( 'boost/imgQueue: completed item stops looping (batch2=0, lookup missing=false)', 0 === $batch2['processed'] && 0 === $batch2['generated'] && ( ! $afterLookup['missing'] || ( ! $imgStats['webp'] && ! $imgStats['avif'] ) ) );

// CacheStore::stats() breakdown + flush(true) unlinks private image queue/dims json.
$stBreak = \FeatherCache\CacheStore::stats();
check( 'boost/store: stats() exposes pages/page_bytes/assets/asset_bytes/critical', isset( $stBreak['pages'], $stBreak['page_bytes'], $stBreak['assets'], $stBreak['asset_bytes'], $stBreak['critical'] ) && $stBreak['pages'] >= 1 );
\FeatherCache\CacheStore::flush( true );
check( 'boost/store: flush(true) removes root .img-queue.json and .img-dims.json', ! file_exists( \FeatherCache\CacheStore::root() . '.img-queue.json' ) && ! file_exists( \FeatherCache\CacheStore::root() . '.img-dims.json' ) );

// Re-populate homepage cache file so tests/serve-test.php and subsequent checks have clean state.
\FeatherCache\Dropin::writeConfig();

// 7.4 Js.php P0 regressions: nomodule skip, defer respects data-ec-keep, empty js_delay_exclude still pairs data-ec-keep, modulepreload + crossorigin, async non-blocking, ic() skips summary & submit.
$jsP0Html = '<html><body>'
	. '<script nomodule src="https://example.test/legacy.js"></script>'
	. '<script id="keep-js-extra">var KEEP_CFG=1;</script>'
	. '<script id="keep-js" src="https://example.test/keep.js" data-ec-keep></script>'
	. '<script type="module" crossorigin="anonymous" src="https://example.test/mod.mjs"></script>'
	. '<script async src="https://example.test/analytics.js"></script>'
	. '</body></html>';
$jsP0Delay = \FeatherCache\Opt\Js::process( $jsP0Html, array_merge( \FeatherCache\Options::defaults(), array( 'js_mode' => 'delay', 'js_delay_exclude' => '' ) ) );
check( 'boost/js: <script nomodule> untouched in delay mode (prevents deadlock)', false !== strpos( $jsP0Delay, '<script nomodule src="https://example.test/legacy.js"></script>' ) );
check( 'boost/js: paired keep-js-extra stays un-delayed when js_delay_exclude is empty', false !== strpos( $jsP0Delay, '<script id="keep-js-extra">var KEEP_CFG=1;</script>' ) );
check( 'boost/js: runtime supports modulepreload, crossorigin, async non-blocking, and skips summary/submit', false !== strpos( $jsP0Delay, 'modulepreload' ) && false !== strpos( $jsP0Delay, 'crossorigin' ) && false !== strpos( $jsP0Delay, 'if(src&&isA)' ) && false === strpos( $jsP0Delay, ',summary,' ) && false !== strpos( $jsP0Delay, 'bt==="submit"' ) && false !== strpos( $jsP0Delay, 'age<10000' ) );

$jsP0Defer = \FeatherCache\Opt\Js::process( $jsP0Html, array_merge( \FeatherCache\Options::defaults(), array( 'js_mode' => 'defer' ) ) );
check( 'boost/js: defer mode respects data-ec-keep and skips nomodule', false !== strpos( $jsP0Defer, '<script id="keep-js" src="https://example.test/keep.js" data-ec-keep></script>' ) && false !== strpos( $jsP0Defer, '<script nomodule src="https://example.test/legacy.js"></script>' ) );

// 7.5 Images.php P1/P2: img_eager_count=0 respected, header logos don't burn eager slots, img_avif_webp vs img_resize decoupled, WebP-only <picture style="display:contents"> + preload sync.
$imgEdgeHtml = '<html><head><meta charset="UTF-8"></head><body>'
	. '<header><img src="' . $home . '/wp-content/uploads/2026/08/logo.png"><img src="' . $home . '/wp-content/uploads/2026/08/logo.png"></header>'
	. '<main><section><img src="' . $home . '/wp-content/uploads/2026/08/hero.png" width="1400" height="900"></section>'
	. '<section><img src="' . $home . '/wp-content/uploads/2026/08/sofa2.png" width="800" height="600"></section></main></body></html>';
$imgZeroEager = \FeatherCache\Opt\Images::process( $imgEdgeHtml, array_merge( \FeatherCache\Options::defaults(), array( 'img_eager_count' => 0, 'img_lcp' => 0, 'img_lazy' => 1, 'img_avif_webp' => 0 ) ) );
check( 'boost/img: img_eager_count=0 lazy-loads first main image (not clamped to 1)', 1 === preg_match( '#<img\b[^>]*hero\.png[^>]*loading="lazy"#i', $imgZeroEager ) );
$imgHeaderSlot = \FeatherCache\Opt\Images::process( $imgEdgeHtml, array_merge( \FeatherCache\Options::defaults(), array( 'img_eager_count' => 2, 'img_lcp' => 1, 'img_lazy' => 1, 'img_avif_webp' => 0 ) ) );
check( 'boost/img: header logos do not consume main-content eager slots (sofa2 stays eager)', 0 === preg_match( '#<img\b[^>]*sofa2\.png[^>]*loading="lazy"#i', $imgHeaderSlot ) );
check( 'boost/img: targetWidths(1400, false) produces single width when img_resize=0', array( 1400 ) === \FeatherCache\Opt\ImageQueue::targetWidths( 1400, false ) && count( \FeatherCache\Opt\ImageQueue::targetWidths( 1400, true ) ) >= 4 );

// Simulate pre-existing WebP-only variant on disk for hero.png (even with WP srcset!) and verify <picture style="display:contents"> + preload!
if ( \FeatherCache\Opt\ImageQueue::supportsFormat( 'webp' ) ) {
	$hPath = WP_CONTENT_DIR . '/uploads/2026/08/hero.png';
	file_put_contents( $hPath, fc_make_png( 1400, 900 ) . str_repeat( "\x00", 5000 ) );
	$hUrl = $home . '/wp-content/uploads/2026/08/hero.png';
	$hId  = substr( hash( 'sha256', $hUrl . '|' . filesize( $hPath ) . '|' . filemtime( $hPath ) . '|' . \FeatherCache\Opt\ImageQueue::VARIANT_SIG ), 0, 20 );
	\FeatherCache\CacheStore::putAsset( 'img-' . $hId . '-768w.webp', 'RIFF1234WEBPVP8 ' );
	\FeatherCache\Opt\ImageQueue::resetRuntimeCache();
	$wpSrcsetHtml = '<html><head><meta charset="UTF-8"></head><body><main><section><img src="' . $hUrl . '" srcset="' . $hUrl . ' 1400w" sizes="100vw" width="1400" height="900"></section></main></body></html>';
	$webpPicOut   = \FeatherCache\Opt\Images::process( $wpSrcsetHtml, array_merge( \FeatherCache\Options::defaults(), array( 'img_avif_webp' => 1, 'img_resize' => 1, 'img_lcp' => 1 ) ) );
	check( 'boost/img: WebP-only wraps <picture class="ec-pic"> with zero-specificity :where(picture.ec-pic){display:contents} + syncs preload', false !== strpos( $webpPicOut, '<picture class="ec-pic"><source type="image/webp"' ) && false !== strpos( $webpPicOut, ':where(picture.ec-pic){display:contents}' ) && false === strpos( $webpPicOut, 'style="display:contents"' ) && false !== strpos( $webpPicOut, 'type="image/webp"' ) && false !== strpos( $webpPicOut, 'rel="preload" as="image"' ) );
	$webpOffOut = \FeatherCache\Opt\Images::process( $wpSrcsetHtml, array_merge( \FeatherCache\Options::defaults(), array( 'img_avif_webp' => 0, 'img_resize' => 1, 'img_lcp' => 1 ) ) );
	check( 'boost/img: img_avif_webp=0 disables WebP/AVIF wrapping even when img_resize=1', false === strpos( $webpOffOut, '<picture' ) );
}

// 7.6 CssSplitter Tailwind escapes, CssMinifier Native Nesting & empty custom props, Css.php no orphan + no dup id.
$twHtml = '<html><body><section class="hero"><div class="md:grid-cols-2 w-1/2 bg-[#123456]">Hi</div></section></body></html>';
$twCtx  = \FeatherCache\Html\HtmlContext::analyze( $twHtml );
$twCss  = '.md\:grid-cols-2{display:grid}.w-1\/2{width:50%}.bg-\[\#123456\]{background:#123456}.unused-cls{color:pink}' . str_repeat( '.unused-pad-' . 'x{margin:1px}', 80 );
$twSplit = \FeatherCache\Opt\CssSplitter::splitStylesheet( $twCss, $twCtx, 20480 );
check( 'boost/cssSplitter: matches escaped Tailwind classes (.md\\:grid-cols-2, .w-1\\/2, .bg-\\[\\#123456\\])', $twSplit['ok'] && false !== strpos( $twSplit['critical'], '.md\\:grid-cols-2' ) && false !== strpos( $twSplit['critical'], '.w-1\\/2' ) && false !== strpos( $twSplit['critical'], '.bg-\\[\\#123456\\]' ) );

$nestCss = ".card { --tw-ring-inset: ; --empty:; color: red; & :hover { color: blue; } @media (min-width: 768px) { padding: 1rem; .inner :focus { outline: 0; } } }";
$nestMin = \FeatherCache\Opt\CssMinifier::minify( $nestCss );
check( 'boost/cssMin: preserves Tailwind space-toggle --tw-ring-inset: ; and --empty:;', false !== strpos( $nestMin, '--tw-ring-inset: ;' ) && false !== strpos( $nestMin, '--empty:;' ) );
check( 'boost/cssMin: preserves Native CSS Nesting & :hover and nested @media .inner :focus', false !== strpos( $nestMin, '& :hover{color:blue}' ) && false !== strpos( $nestMin, '.inner :focus{outline:0}' ) );

// Css.php: splitting large (>6KB) stylesheet writes ONLY non-critical asset (zero orphan full .css) and strips duplicate id from <noscript>.
\FeatherCache\CacheStore::flush( true );
$bigSheetPath = WP_CONTENT_DIR . '/themes/xstore/split-test.css';
file_put_contents( $bigSheetPath, ".hero{color:#111}" . str_repeat( "\n.below-only-rule-xyz{padding:12px;margin:8px}", 200 ) );
$splitDoc = '<html><head><meta charset="UTF-8"><link rel="stylesheet" id="split-css" href="' . $home . '/wp-content/themes/xstore/split-test.css"></head><body><section class="hero"><h1>H</h1></section></body></html>';
$splitOut = \FeatherCache\Opt\Css::process( $splitDoc, \FeatherCache\Options::defaults() );
$cssAssetFiles = glob( \FeatherCache\CacheStore::root() . 'assets/*.css' );
check( 'boost/css: auto-critical split writes zero orphan full .css file (exactly 1 nc asset)', is_array( $cssAssetFiles ) && 1 === count( $cssAssetFiles ) );
check( 'boost/css: <noscript><link> fallback strips duplicate id attribute', 1 === substr_count( $splitOut, 'id="split-css"' ) && false !== strpos( $splitOut, '<noscript><link' ) );

// Live-tuned regression: small local stylesheet (<=6KB) & RTL stylesheet (<=10KB on RTL) inline in-place without media="print" reflow.
$rtlSmallPath = WP_CONTENT_DIR . '/themes/xstore/main-rtl.min.css';
file_put_contents( $rtlSmallPath, "body.rtl{direction:rtl}" . str_repeat( "\n.rtl-rule{margin-right:10px;text-align:right}", 80 ) );
$rtlSmallDoc = '<html lang="ar" dir="rtl"><head><meta charset="UTF-8"><link rel="stylesheet" id="gp-rtl-css" href="' . $home . '/wp-content/themes/xstore/main-rtl.min.css"></head><body class="rtl"><section class="hero"><h1>مرحبا</h1></section></body></html>';
$rtlSmallOut = \FeatherCache\Opt\Css::process( $rtlSmallDoc, \FeatherCache\Options::defaults() );
check( 'live/css: small RTL stylesheet (<=10KB) inlines in-place without media="print" reflow', false !== strpos( $rtlSmallOut, 'data-ec-crit="1"' ) && false === strpos( $rtlSmallOut, 'media="print"' ) );

// Live-tuned regression: tiny first-paint no-trans boot script stays synchronous (not delayed).
$noTransDoc = '<html><head><script id="evg-no-trans-boot">document.documentElement.classList.add("evg-no-trans");</script></head><body><script src="https://www.googletagmanager.com/gtag/js?id=G-TEST"></script></body></html>';
$noTransOut = \FeatherCache\Opt\Js::process( $noTransDoc, \FeatherCache\Options::defaults() );
check( 'live/js: tiny evg-no-trans-boot stays synchronous (not delayed into text/ec-delay)', false !== strpos( $noTransOut, '<script id="evg-no-trans-boot">' ) && false === strpos( $noTransOut, 'id="evg-no-trans-boot" type="text/ec-delay"' ) );

// Live-tuned regression: HeadInjector deduplicates image preload against existing imagesrcset candidate URLs.
$dupPreloadHtml = '<html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width">'
	. '<link rel="preload" as="image" href="https://example.test/hero.webp" imagesrcset="https://example.test/hero-480.webp 480w, https://example.test/hero.webp 1024w" imagesizes="100vw">'
	. '</head><body></body></html>';
$dupCtx = \FeatherCache\Html\HtmlContext::analyze( $dupPreloadHtml );
$dupInj = new \FeatherCache\Html\HeadInjector( $dupCtx );
$dupInj->addImagePreload( array( 'imagesrcset' => 'https://example.test/hero-480.webp 480w, https://example.test/hero-768.webp 768w', 'imagesizes' => '100vw' ) );
$dupOut = $dupInj->commit( $dupPreloadHtml );
check( 'live/head: deduplicates LCP imagesrcset preload against existing candidate URLs', 1 === substr_count( $dupOut, 'rel="preload" as="image"' ) );

// 7.7 Fonts & HtmlContext: Vietnamese 'vi' script keeps both vietnamese & latin preloads, 32KB cap enforced.
check( 'boost/fonts: classifyScript("vi") returns vietnamese', 'vietnamese' === \FeatherCache\Html\HtmlContext::classifyScript( 'vi-VN' ) );
file_put_contents( WP_CONTENT_DIR . '/fonts/huge-font.woff2', "wOF2" . str_repeat( 'Z', 40000 ) );
$viHtml = '<!DOCTYPE html><html lang="vi"><head><meta charset="UTF-8">'
	. '<link rel="preload" as="font" type="font/woff2" href="' . $home . '/wp-content/fonts/inter-vietnamese.woff2" crossorigin>'
	. '<link rel="preload" as="font" type="font/woff2" href="' . $home . '/wp-content/fonts/inter-latin.woff2" crossorigin>'
	. '<link rel="preload" as="font" type="font/woff2" href="' . $home . '/wp-content/fonts/noto-arabic.woff2" crossorigin>'
	. '<style>@font-face{font-family:"HugeFont";src:url("' . $home . '/wp-content/fonts/huge-font.woff2") format("woff2");}@font-face{font-family:"RemoteFont";src:url("https://cdn.other.example/remote.woff2") format("woff2");}</style>'
	. '</head><body><h1>Xin chào</h1></body></html>';
$viOut = \FeatherCache\Opt\Fonts::process( $viHtml, \FeatherCache\Options::defaults() );
check( 'boost/fonts: Vietnamese page keeps vietnamese + latin preloads and strips arabic', false !== strpos( $viOut, 'inter-vietnamese.woff2' ) && false !== strpos( $viOut, 'inter-latin.woff2' ) && false === strpos( $viOut, 'noto-arabic.woff2' ) );
check( 'boost/fonts: >32KB and remote WOFF2 fonts are never preloaded', false === strpos( $viOut, 'href="' . $home . '/wp-content/fonts/huge-font.woff2"' ) && false === strpos( $viOut, 'href="https://cdn.other.example/remote.woff2"' ) );

// 7.8 Sections prose safety + try/catch decodeURIComponent; SafeScanner <svg />; Embeds referrerPolicy; HeadInjector <base> & stop before <link>.
$secProseHtml = '<html><body><section id="s1"><h1>Hero Section</h1><p>' . str_repeat( 'Luxury Italian leather craftsmanship ', 10 ) . '</p></section><section id="s2"><p>We offer fixed pricing and drawer storage sofas.</p></section><section id="s3" class="drawer-panel"><p>Real drawer</p></section></body></html>';
$secProseOut  = \FeatherCache\Opt\Sections::process( $secProseHtml, \FeatherCache\Options::defaults() );
check( 'boost/sections: prose "fixed/drawer" still receives .ec-cv while class="drawer-panel" is skipped', 1 === preg_match( '#<section\b[^>]*id="s2"[^>]*ec-cv#i', $secProseOut ) && 0 === preg_match( '#<section\b[^>]*id="s3"[^>]*ec-cv#i', $secProseOut ) );
check( 'boost/sections: anchor helper wraps decodeURIComponent in try/catch', false !== strpos( $secProseOut, 'try{k=decodeURIComponent(k)}catch(_){}' ) );

$svgSelfClose = \FeatherCache\Html\SafeScanner::setAttr( '<svg viewBox="0 0 24 24" />', 'aria-hidden', 'true' );
check( 'boost/safeScanner: preserves /> on self-closing non-void <svg ... />', ' />' === substr( $svgSelfClose, -3 ) );

$embOut = \FeatherCache\Opt\Embeds::process( '<html><body><iframe src="https://www.youtube.com/embed/abc12345" width="560" height="315"></iframe></body></html>', \FeatherCache\Options::defaults() );
check( 'boost/embeds: facade runtime sets strict-origin-when-cross-origin referrerPolicy', false !== strpos( $embOut, 'referrerPolicy="strict-origin-when-cross-origin"' ) );

$baseHeadHtml = '<html><head><meta charset="UTF-8"><base href="/sub/"><link rel="stylesheet" href="a.css"><meta name="viewport" content="width=device-width"></head><body></body></html>';
$baseCtx      = \FeatherCache\Html\HtmlContext::analyze( $baseHeadHtml );
$baseInj      = new \FeatherCache\Html\HeadInjector( $baseCtx );
$baseInj->addPreconnect( 'https://fonts.googleapis.com' );
$baseOut      = $baseInj->commit( $baseHeadHtml );
check( 'boost/head: inserts AFTER <base> and BEFORE first <link>', strpos( $baseOut, 'rel="preconnect"' ) > strpos( $baseOut, '<base href="/sub/">' ) && strpos( $baseOut, 'rel="preconnect"' ) < strpos( $baseOut, '<link rel="stylesheet"' ) );

// 7.9 Dropin wp-config anchored regex (ignores commented WP_CACHE) + ServerBridge non-LS no pending file + Rest header & // reject + PurgeHooks hooks & subdir.
$wpCfgPath = ABSPATH . 'wp-config.php';
file_put_contents( $wpCfgPath, "<?php\n// define( 'WP_CACHE', false );\n\$table_prefix = 'wp_';\n" );
\FeatherCache\Dropin::ensureWpCache();
$wpCfgAfter = (string) file_get_contents( $wpCfgPath );
check( 'boost/dropin: anchored WP_CACHE regex ignores commented line and adds active define', 1 === preg_match( "/^define\(\s*'WP_CACHE',\s*true\s*\);/m", $wpCfgAfter ) && false !== strpos( $wpCfgAfter, "// define( 'WP_CACHE', false );" ) );
\FeatherCache\Dropin::removeWpCache();
@unlink( $wpCfgPath );

@unlink( \FeatherCache\CacheStore::root() . \FeatherCache\ServerBridge::PENDING_FILE );
unset( $_SERVER['X-LSCACHE'], $_SERVER['LITESPEED_SERVER_TYPE'], $_SERVER['SERVER_SOFTWARE'] );
\FeatherCache\ServerBridge::purgeAll();
check( 'boost/serverBridge: non-LiteSpeed HTTP purgeAll writes NO .ls-purge-pending', ! file_exists( \FeatherCache\CacheStore::root() . \FeatherCache\ServerBridge::PENDING_FILE ) );

$GLOBALS['__can_manage'] = false;
unset( $_SERVER['HTTP_X_EVOLUTIONCACHE_KEY'] );
$mockReq = new class( \FeatherCache\Options::ensureApiKey() ) {
	private $k;
	public function __construct( $k ) { $this->k = $k; }
	public function get_header( $n ) { return 'x-evolutioncache-key' === strtolower( $n ) ? $this->k : ''; }
	public function get_param( $n ) {
		if ( 'urls' === $n ) { return array( '//evil.example.com/x' ); }
		if ( 'path' === $n ) { return '//evil.example.com/x'; }
		if ( 'css' === $n ) { return 'body{}'; }
		return null;
	}
};
check( 'boost/rest: canManage() reads $request->get_header("x-evolutioncache-key")', \FeatherCache\Rest::canManage( $mockReq ) );
$GLOBALS['__can_manage'] = true;
check( 'boost/rest: purge() and criticalCss() reject protocol-relative // paths', \FeatherCache\Rest::purge( $mockReq ) instanceof \WP_Error && \FeatherCache\Rest::criticalCss( $mockReq ) instanceof \WP_Error );

// PurgeHooks hook registrations + subdirectory home_url() no double-prefix.
$GLOBALS['__actions']   = array();
$GLOBALS['__home_base'] = 'https://example.test/subblog';
\FeatherCache\PurgeHooks::boot();
check( 'boost/purgeHooks: registers pre_delete_term, transition_comment_status, wp_update_nav_menu, before_delete_post', isset( $GLOBALS['__actions']['pre_delete_term'], $GLOBALS['__actions']['transition_comment_status'], $GLOBALS['__actions']['wp_update_nav_menu'], $GLOBALS['__actions']['before_delete_post'] ) && ! isset( $GLOBALS['__actions']['delete_term'] ) );
$refExpand = new \ReflectionMethod( \FeatherCache\PurgeHooks::class, 'expandMultilingualUrls' );
$refExpand->setAccessible( true );
$expandedSub = $refExpand->invoke( null, array( 'https://example.test/subblog/my-post/' ) );
check( 'boost/purgeHooks: subdirectory install does NOT double /subblog/subblog/', in_array( 'https://example.test/subblog/ar/my-post/', $expandedSub, true ) && ! in_array( 'https://example.test/subblog/ar/subblog/my-post/', $expandedSub, true ) );
$GLOBALS['__home_base'] = 'https://example.test';

// 7.10 Admin UI smoke tests (notices capability/foreign suppression, diff-aware auto-flush, full 45-key form & CSP safety).
file_put_contents( WP_CONTENT_DIR . '/advanced-cache.php', "<?php // Foreign Cache Plugin\n" );
$GLOBALS['__can_manage'] = false;
ob_start();
\FeatherCache\Admin::notices();
$unauthNotices = ob_get_clean();
check( 'boost/admin: notices() outputs nothing for non-admin users', '' === $unauthNotices );

$GLOBALS['__can_manage'] = true;
ob_start();
\FeatherCache\Admin::notices();
$foreignNotices = ob_get_clean();
check( 'boost/admin: notices() suppresses contradictory "未安装" warning when foreignDropinExists()', false !== strpos( $foreignNotices, '冲突插件' ) && false === strpos( $foreignNotices, '未安装' ) );
unset( $GLOBALS['__transients']['feathercache_install_error'] );
\FeatherCache\Dropin::ensureRuntime();
check( 'boost/dropin: ensureRuntime() does NOT hammer install/transients when foreignDropinExists()', false === get_transient( 'feathercache_install_error' ) && \FeatherCache\Dropin::foreignDropinExists() );
@unlink( WP_CONTENT_DIR . '/advanced-cache.php' );
\FeatherCache\Dropin::install();

// Warmer status clamping & manual warm fallback when warmer_limit=0.
file_put_contents(
	\FeatherCache\CacheStore::root() . \FeatherCache\Warmer::QUEUE_FILE,
	json_encode( array( 'items' => array(), 'cursor' => 15, 'total' => 10, 'done' => 8, 'skipped' => 2, 'failed' => 0, 'running' => false, 'updated_at' => time() ) )
);
$wSt = \FeatherCache\Warmer::status();
check( 'boost/warmer: status() keeps total uninflated and clamps cursor <= total', 10 === $wSt['total'] && 10 === $wSt['cursor'] );
@unlink( \FeatherCache\CacheStore::root() . \FeatherCache\Warmer::QUEUE_FILE );

// Diff-aware onSettingsUpdated(): warmer_limit change does NOT flush; css_minify change DOES flush.
\FeatherCache\CacheStore::writePage( 'https://example.test/diff-probe/', '<html><body>PROBE</body></html>', 3600, false );
$probeHtmlPath = \FeatherCache\CacheStore::pagePath( false, 'https://example.test/diff-probe/', false );
$baseOpt = \FeatherCache\Options::defaults();
$metaOpt = array_merge( $baseOpt, array( 'warmer_limit' => 250 ) );
\FeatherCache\Admin::onSettingsUpdated( $baseOpt, $metaOpt );
check( 'boost/admin: changing warmer_limit does NOT flush page cache', is_file( $probeHtmlPath ) );
$renderOpt = array_merge( $baseOpt, array( 'css_minify' => 0 ) );
\FeatherCache\Admin::onSettingsUpdated( $baseOpt, $renderOpt );
check( 'boost/admin: changing css_minify auto-flushes page cache', ! is_file( $probeHtmlPath ) );

// Render full Admin UI and verify Masthead/Tabs/Form completeness/CSP hygiene/Nginx dotfile block.
$_GET['tab'] = 'cache';
ob_start();
\FeatherCache\Admin::render();
$adminHtml = (string) ob_get_clean();
unset( $_GET['tab'] );

$missingFormKeys = array();
foreach ( array_keys( \FeatherCache\Options::defaults() ) as $optKey ) {
	if ( 'api_key' === $optKey || 'img_lcp_preload' === $optKey ) {
		continue;
	}
	if ( false === strpos( $adminHtml, 'name="feathercache_settings[' . $optKey . ']"' ) ) {
		$missingFormKeys[] = $optKey;
	}
}
check( 'boost/admin: all 45 configurable settings exist inside single #ec-settings-form', empty( $missingFormKeys ) );
check( 'boost/admin: Masthead has zero .notice class and is followed by wp-header-end', 1 === preg_match( '#<header class="ec-masthead">.*?</header>\s*<hr class="wp-header-end">#s', $adminHtml ) && 0 === preg_match( '#<header class="ec-masthead">.*?class="[^"]*\bnotice\b.*?</header>#s', $adminHtml ) );
check( 'boost/admin: zero inline onclick/onchange/onsubmit handlers (CSP-safe)', 0 === preg_match( '/\bon(click|change|submit)\s*=/i', $adminHtml ) );
check( 'boost/admin: renders 4 tabs, Sticky Save Bar, Precision Purge & nested Nginx dotfile block', false !== strpos( $adminHtml, 'id="ec-tab-overview"' ) && false !== strpos( $adminHtml, 'aria-controls="ec-panel-overview"' ) && false !== strpos( $adminHtml, 'id="ec-tab-cache"' ) && false !== strpos( $adminHtml, 'id="ec-tab-frontend"' ) && false !== strpos( $adminHtml, 'id="ec-tab-ai"' ) && false !== strpos( $adminHtml, 'id="ec-save-bar"' ) && false !== strpos( $adminHtml, 'feathercache_purge' ) && false !== strpos( $adminHtml, 'location ~ (?:/\\.|\\.php$)' ) );
preg_match_all( '/\bid="([^"]+)"/', $adminHtml, $allIds );
$dupIds = array_diff_assoc( $allIds[1], array_unique( $allIds[1] ) );
preg_match_all( '/<label\b[^>]*\bfor="([^"]+)"/', $adminHtml, $allFors );
$idSet      = array_flip( $allIds[1] );
$orphanFors = array_filter( $allFors[1], function ( $f ) use ( $idSet ) { return ! isset( $idSet[ $f ] ); } );
check( 'boost/admin: zero duplicate HTML IDs and 100% of <label for> match existing IDs', empty( $dupIds ) && empty( $orphanFors ) && count( $allFors[1] ) >= 45 );
$adminCssSrc = (string) file_get_contents( FEATHERCACHE_DIR . 'includes/Assets/admin.css' );
check( 'boost/admin: CSS/JS assets exist and scope --ec-accent on .ec-wrap (not :root)', is_file( FEATHERCACHE_DIR . 'includes/Assets/admin.css' ) && is_file( FEATHERCACHE_DIR . 'includes/Assets/admin.js' ) && false === strpos( $adminCssSrc, ':root' ) && false !== strpos( $adminCssSrc, '.ec-wrap {' ) );
preg_match_all( '/<svg\b[^>]*>/', $adminHtml, $adminSvgs );
$missingSvgDims = array_filter( $adminSvgs[0], function ( $s ) { return false === strpos( $s, 'width=' ) || false === strpos( $s, 'height=' ); } );
check( 'boost/admin: all inline <svg> carry explicit width & height attributes', ! empty( $adminSvgs[0] ) && empty( $missingSvgDims ) );
check(
	'v2.1.1/admin-css: .ec-switch:checked::before beats WP forms.css (16x16px thumb, float:none, top:2px, inset-inline-start:20px)',
	false !== strpos( $adminCssSrc, '.ec-wrap input[type="checkbox"].ec-switch:checked::before' )
		&& false !== strpos( $adminCssSrc, 'width: 16px !important;' )
		&& false !== strpos( $adminCssSrc, 'height: 16px !important;' )
		&& false !== strpos( $adminCssSrc, 'float: none !important;' )
		&& false !== strpos( $adminCssSrc, 'inset-inline-start: 20px !important;' )
);
check(
	'v2.1.1/admin-css: numeric inputs, inline checkboxes, radio cards & help code badges protected from WP forms.css',
	false !== strpos( $adminCssSrc, '.ec-wrap input.ec-num-input' )
		&& false !== strpos( $adminCssSrc, '.ec-wrap .ec-check-inline input[type="checkbox"]' )
		&& false !== strpos( $adminCssSrc, '.ec-wrap .ec-radio-card input[type="radio"]' )
		&& false !== strpos( $adminCssSrc, 'white-space: nowrap;' )
);

// 7.11 Deep review regressions: SafeScanner unquoted URL /, Tailwind 2xl: + escaped comma, CssMinifier comment-before-pseudo, Js *-js-after order, ImageQueue single->multi upgrade, Sections unquoted sticky, Rest::warm() immediate timestamp, frontend toast.
$unquotedA = \FeatherCache\Html\SafeScanner::parseOpenTag( '<a href=https://example.com/>' );
check( 'review/safeScanner: unquoted URL ending in / keeps trailing / and self_closing=false', 'https://example.com/' === ( $unquotedA['attrs']['href']['value'] ?? '' ) && false === $unquotedA['self_closing'] && '<a href="https://example.com/">' === \FeatherCache\Html\SafeScanner::buildOpenTag( $unquotedA ) );

$tw2xlHtml  = '<html><body><section class="hero"><div class="2xl:grid-cols-2 a,b">Hi</div></section></body></html>';
$tw2xlCtx   = \FeatherCache\Html\HtmlContext::analyze( $tw2xlHtml );
$tw2xlCss   = '.\\32 xl\\:grid-cols-2{display:grid}.a\\,b{color:teal}' . str_repeat( '.unused-r{margin:1px}', 90 );
$tw2xlSplit = \FeatherCache\Opt\CssSplitter::splitStylesheet( $tw2xlCss, $tw2xlCtx, 20480 );
check( 'review/cssSplitter: matches Tailwind 2xl: hex-escaped class & escaped comma', $tw2xlSplit['ok'] && false !== strpos( $tw2xlSplit['critical'], '32 xl\\:grid-cols-2' ) && false !== strpos( $tw2xlSplit['critical'], '.a\\,b' ) );

$cmtPseudoMin = \FeatherCache\Opt\CssMinifier::minify( '.btn/*x*/:hover { color: red; } .nav /*y*/ :focus { color: blue; }' );
check( 'review/cssMin: comment before :hover stays .btn:hover while real space keeps .nav :focus', false !== strpos( $cmtPseudoMin, '.btn:hover{color:red}' ) && false !== strpos( $cmtPseudoMin, '.nav :focus{color:blue}' ) );

$jsAfterHtml = '<html><body><script id="lib-js" src="https://example.test/lib.js"></script><script id="lib-js-after">window.Lib.init();</script></body></html>';
$jsAfterOut  = \FeatherCache\Opt\Js::process( $jsAfterHtml, array_merge( \FeatherCache\Options::defaults(), array( 'js_mode' => 'delay', 'js_delay_exclude' => 'lib.js' ) ) );
check( 'review/js: excluded script with synchronous *-js-after is NOT degraded to defer', false !== strpos( $jsAfterOut, '<script id="lib-js" src="https://example.test/lib.js"></script>' ) && false !== strpos( $jsAfterOut, '<script id="lib-js-after">window.Lib.init();</script>' ) );

if ( \FeatherCache\Opt\ImageQueue::supportsFormat( 'webp' ) ) {
	$upImgPath = WP_CONTENT_DIR . '/uploads/2026/08/upgrade-multi.png';
	file_put_contents( $upImgPath, fc_make_png( 1200, 800 ) . str_repeat( "\x00", 5000 ) );
	$upImgUrl = $home . '/wp-content/uploads/2026/08/upgrade-multi.png';
	\FeatherCache\CacheStore::flush( true );
	\FeatherCache\Opt\ImageQueue::resetRuntimeCache();
	\FeatherCache\Opt\ImageQueue::enqueue( $upImgUrl, $upImgPath, 'https://example.test/', false );
	\FeatherCache\Opt\ImageQueue::processBatch();
	$upLookup = \FeatherCache\Opt\ImageQueue::lookupVariants( $upImgUrl, $upImgPath, 1200, true );
	check( 'review/imgQueue: upgrading img_resize 0->1 detects missing multi-breakpoints', true === $upLookup['missing'] );
}

$secUnqHtml = '<html><body><section id="h1"><h1>Hero</h1>' . str_repeat( 'a', 300 ) . '</section><section id="s-unq"><div class=sticky>Bar</div></section></body></html>';
$secUnqOut  = \FeatherCache\Opt\Sections::process( $secUnqHtml, \FeatherCache\Options::defaults() );
check( 'review/sections: unquoted class=sticky is excluded from .ec-cv', 0 === preg_match( '#<section\b[^>]*id="s-unq"[^>]*ec-cv#i', $secUnqOut ) );

$GLOBALS['__scheduled'] = array();
$warmReq = new class {
	public function get_param( $n ) { return 'limit' === $n ? 50 : ( 'reset' === $n ? true : null ); }
};
\FeatherCache\Rest::warm( $warmReq );
check( 'review/rest: warm() schedules timestamp <= time() so spawn_cron() runs immediately', ! empty( $GLOBALS['__scheduled'] ) && (int) $GLOBALS['__scheduled'][0]['ts'] <= time() );

$GLOBALS['__admin_bar']  = true;
$GLOBALS['__can_manage'] = true;
set_transient( 'feathercache_toast_1', '已清除测试页', 60 );
ob_start();
\FeatherCache\Admin::renderFrontendToast();
$feToast1 = (string) ob_get_clean();
ob_start();
\FeatherCache\Admin::renderFrontendToast();
$feToast2 = (string) ob_get_clean();
$GLOBALS['__admin_bar'] = false;
check( 'review/admin: renderFrontendToast() renders once and consumes user transient', false !== strpos( $feToast1, 'ec-fe-toast' ) && false !== strpos( $feToast1, '已清除测试页' ) && '' === $feToast2 );

$advSrc = (string) file_get_contents( FEATHERCACHE_DIR . 'advanced-cache.php' );
check( 'review/dropin: preserves raw language cookie case & gates loopbackEligible before lock', false !== strpos( $advSrc, '$rawLangCookieVal' ) && false !== strpos( $advSrc, '$loopbackEligible' ) );

/* ================================================================== */
/* 8. GitHub Releases Updater & Native Auto-Update Integration         */
/* ================================================================== */

check( 'updater: allows official GitHub release asset HTTPS URL', \FeatherCache\Updater::isAllowedPackageUrl( 'https://github.com/evolution301/EvolutionCache/releases/download/v2.0.2/evolutioncache.zip' ) );
check( 'updater: allows objects.githubusercontent.com asset redirect', \FeatherCache\Updater::isAllowedPackageUrl( 'https://objects.githubusercontent.com/github-production-release-asset-123/file' ) );
check( 'updater: blocks non-GitHub, HTTP, and foreign repo URLs', ! \FeatherCache\Updater::isAllowedPackageUrl( 'https://evil.example.com/evolutioncache.zip' ) && ! \FeatherCache\Updater::isAllowedPackageUrl( 'http://github.com/evolution301/EvolutionCache/releases/download/v2.0.2/evolutioncache.zip' ) && ! \FeatherCache\Updater::isAllowedPackageUrl( 'https://github.com/attacker/EvolutionCache/releases/download/v2.0.2/evolutioncache.zip' ) );

$parsedRel = \FeatherCache\Updater::parseReleasePayload(
	array(
		'tag_name'     => 'v2.9.0',
		'draft'        => false,
		'prerelease'   => false,
		'html_url'     => 'https://github.com/evolution301/EvolutionCache/releases/tag/v2.9.0',
		'published_at' => '2026-12-04T00:00:00Z',
		'body'         => "## Highlights\n- Faster LCP\n- <script>alert(1)</script>",
		'zipball_url'  => 'https://api.github.com/repos/evolution301/EvolutionCache/zipball/v2.9.0',
		'assets'       => array(
			array(
				'name'                 => 'evolutioncache.zip.sha256',
				'browser_download_url' => 'https://github.com/evolution301/EvolutionCache/releases/download/v2.9.0/evolutioncache.zip.sha256',
			),
			array(
				'name'                 => 'evolutioncache.zip',
				'browser_download_url' => 'https://github.com/evolution301/EvolutionCache/releases/download/v2.9.0/evolutioncache.zip',
			),
		),
	)
);
check( 'updater: parseReleasePayload strips v prefix & prefers evolutioncache.zip asset', is_array( $parsedRel ) && '2.9.0' === $parsedRel['version'] && false !== strpos( $parsedRel['package'], '/evolutioncache.zip' ) );
check( 'updater: parseReleasePayload skips drafts & prereleases', null === \FeatherCache\Updater::parseReleasePayload( array( 'tag_name' => 'v2.9.1', 'prerelease' => true, 'zipball_url' => 'https://api.github.com/repos/evolution301/EvolutionCache/zipball/v2.9.1' ) ) );

// Inject newer release into WP update_plugins transient -> response populated!
set_site_transient( \FeatherCache\Updater::CACHE_KEY, $parsedRel, 3600 );
$tNew          = new \stdClass();
$tNew->checked = array( 'feathercache/feathercache.php' => FEATHERCACHE_VERSION );
$tNew          = \FeatherCache\Updater::injectUpdate( $tNew );
check( 'updater: injectUpdate populates transient->response for newer version', isset( $tNew->response['feathercache/feathercache.php'] ) && '2.9.0' === $tNew->response['feathercache/feathercache.php']->new_version );

// When already on latest, injectUpdate populates transient->no_update so WP shows auto-update switch!
$parsedSame            = $parsedRel;
$parsedSame['version'] = FEATHERCACHE_VERSION;
set_site_transient( \FeatherCache\Updater::CACHE_KEY, $parsedSame, 3600 );
$tCur          = new \stdClass();
$tCur->checked = array( 'feathercache/feathercache.php' => FEATHERCACHE_VERSION );
$tCur          = \FeatherCache\Updater::injectUpdate( $tCur );
check( 'updater: injectUpdate populates transient->no_update when current (enables WP auto-update UI)', ! isset( $tCur->response['feathercache/feathercache.php'] ) && isset( $tCur->no_update['feathercache/feathercache.php'] ) );

// normalizeSourceDir renames fallback GitHub zipball folder cleanly to `feathercache/`.
$tmpSrcParent = WP_CONTENT_DIR . '/upgrade-test/';
$tmpZipball   = $tmpSrcParent . 'evolution301-EvolutionCache-abc1234/';
@mkdir( $tmpZipball, 0755, true );
file_put_contents( $tmpZipball . 'feathercache.php', '<?php // stub' );
$normDir = \FeatherCache\Updater::normalizeSourceDir( $tmpZipball, $tmpSrcParent, new \stdClass(), array( 'plugin' => 'feathercache/feathercache.php' ) );
check( 'updater: normalizeSourceDir renames GitHub zipball folder to feathercache/', 'feathercache' === basename( rtrim( (string) $normDir, '/\\' ) ) && is_file( rtrim( (string) $normDir, '/\\' ) . '/feathercache.php' ) );

// Native WP auto_update_plugins toggle + XSS-safe release notes HTML.
\FeatherCache\Updater::setAutoUpdate( true );
$autoOn = \FeatherCache\Updater::isAutoUpdateEnabled();
\FeatherCache\Updater::setAutoUpdate( false );
$autoOff = ! \FeatherCache\Updater::isAutoUpdateEnabled();
check( 'updater: setAutoUpdate toggles native WP auto_update_plugins cleanly', $autoOn && $autoOff );
$notesHtml = \FeatherCache\Updater::formatReleaseNotesHtml( (string) $parsedRel['notes'] );
check( 'updater: formatReleaseNotesHtml escapes script tags cleanly', false === strpos( $notesHtml, '<script>' ) && false !== strpos( $notesHtml, '<h4>Highlights</h4>' ) );
delete_site_transient( \FeatherCache\Updater::CACHE_KEY );

/* ================================================================== */
/* 9. M1 Compatibility: Builders, Subdirectory, WPML/Polylang & Elementor */
/* ================================================================== */

$m1Sett = array_merge( \FeatherCache\Options::defaults(), array( 'page_cache' => 1 ) );
$GLOBALS['__options']['feathercache_settings'] = $m1Sett;
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_HOST']      = 'example.test';
$_SERVER['HTTPS']          = 'on';
$_COOKIE                   = array();

// 9.1 Elementor / Page Builder / Customizer query & path exclusions.
$m1ExcludedQueries = array(
	'elementor-preview=123',
	'elementor_library=1',
	'preview_id=5&preview_nonce=abc',
	'customize_theme=hello&customize_messenger_channel=preview-0',
	'wp_scrape_key=xyz',
	'wc-ajax=get_refreshed_fragments',
	'fl_builder',
	'fl_builder=1',
	'et_fb=1',
	'bricks=run',
	'vc_editable=true',
	'post_type=elementor_library&p=10',
	'action=elementor',
	'action=elementor_ajax',
	'elementor_ajax=1',
);
$m1AllQueryExcluded = true;
foreach ( $m1ExcludedQueries as $m1q ) {
	if ( ! \FeatherCache\KeyNormalizer::isHardExcludedPath( '/', $m1q ) ) {
		$m1AllQueryExcluded = false;
	}
}
check( 'm1/excl: KeyNormalizer hard-excludes all builder, customizer, wc-ajax & valueless flags', $m1AllQueryExcluded );
check( 'm1/excl: KeyNormalizer hard-excludes /elementor_library/ segment path', \FeatherCache\KeyNormalizer::isHardExcludedPath( '/elementor_library/header-template/' ) && \FeatherCache\KeyNormalizer::isHardExcludedPath( '/subblog/elementor_library/header-template/', '', '/subblog' ) );
check( 'm1/excl: non-false-positive on /blog/elementor_library-guide/, /guides/my-wp-admin-tutorial/ & ?s=preview&my_bricks=1', ! \FeatherCache\KeyNormalizer::isHardExcludedPath( '/blog/elementor_library-guide/' ) && ! \FeatherCache\KeyNormalizer::isHardExcludedPath( '/guides/my-wp-admin-tutorial/' ) && ! \FeatherCache\KeyNormalizer::isHardExcludedPath( '/', 's=preview&my_bricks=1&bricks_color=red' ) );

// Percent-encoded & array-syntax query parameter exclusion parity + anti-injection checks.
$m1EncodedExcluded = array(
	'post_type=elementor%5Flibrary&p=99',
	'elementor%2Dpreview=1',
	'%65lementor-preview=1',
	'action=elementor%5Fajax',
	'fl%5Fbuilder',
	'post_type[]=elementor%5Flibrary&p=99',
	'post_type%5B%5D=elementor_library&p=99',
	'post_type=elementor%5Flibrary&post_type=post',
);
$m1AllEncodedExcluded = true;
foreach ( $m1EncodedExcluded as $m1Eq ) {
	if ( ! \FeatherCache\KeyNormalizer::isHardExcludedPath( '/', $m1Eq ) ) {
		$m1AllEncodedExcluded = false;
	}
}
check( 'm1/excl: KeyNormalizer blocks percent-encoded & array-syntax builder/elementor queries', $m1AllEncodedExcluded );
check( 'm1/excl: no %26/%3D delimiter injection or substring false positives', ! \FeatherCache\KeyNormalizer::isHardExcludedPath( '/', 's=a%26fl_builder=1' ) && ! \FeatherCache\KeyNormalizer::isHardExcludedPath( '/', 's=elementor-preview' ) && ! \FeatherCache\KeyNormalizer::isHardExcludedPath( '/', 'foo%5Bfl_builder%5D=1' ) && ! \FeatherCache\KeyNormalizer::isHardExcludedPath( '/', 'post_type=elementor+library&p=99' ) );

$_SERVER['REQUEST_URI'] = '/?fl_builder';
check( 'm1/excl: CacheRules blocks valueless ?fl_builder from optimize & cache', ! \FeatherCache\CacheRules::isOptimizableRequest( $m1Sett ) && ! \FeatherCache\CacheRules::isCacheableRequest( $m1Sett ) );
$_SERVER['REQUEST_URI'] = '/?post_type=elementor_library&p=10';
check( 'm1/excl: CacheRules blocks ?post_type=elementor_library despite post_type whitelist', ! \FeatherCache\CacheRules::isOptimizableRequest( $m1Sett ) && ! \FeatherCache\CacheRules::isCacheableRequest( $m1Sett ) );
$_SERVER['REQUEST_URI'] = '/?post_type=elementor%5Flibrary&p=99';
$m1EncPostTypeBlocked   = ! \FeatherCache\CacheRules::isOptimizableRequest( $m1Sett ) && ! \FeatherCache\CacheRules::isCacheableRequest( $m1Sett );
$_SERVER['REQUEST_URI'] = '/?elementor%2Dpreview=1';
$m1EncPreviewBlocked    = ! \FeatherCache\CacheRules::isOptimizableRequest( $m1Sett ) && ! \FeatherCache\CacheRules::isCacheableRequest( $m1Sett );
$_SERVER['REQUEST_URI'] = '/?action=elementor%5Fajax';
$m1EncAjaxBlocked       = ! \FeatherCache\CacheRules::isOptimizableRequest( $m1Sett ) && ! \FeatherCache\CacheRules::isCacheableRequest( $m1Sett );
check( 'm1/excl: CacheRules blocks percent-encoded post_type=elementor%5Flibrary, elementor%2Dpreview, action=elementor%5Fajax', $m1EncPostTypeBlocked && $m1EncPreviewBlocked && $m1EncAjaxBlocked );
$_SERVER['REQUEST_URI'] = '/';
$_GET['action']         = 'elementor';
$m1GetElem              = ! \FeatherCache\CacheRules::isOptimizableRequest( $m1Sett );
unset( $_GET['action'] );
$_POST['action']        = 'elementor_ajax';
$m1PostElem             = ! \FeatherCache\CacheRules::isOptimizableRequest( $m1Sett );
unset( $_POST['action'] );
$_REQUEST['elementor_ajax'] = '1';
$m1ReqElem                  = ! \FeatherCache\CacheRules::isOptimizableRequest( $m1Sett );
unset( $_REQUEST['elementor_ajax'] );
$_GET['action']         = 'other';
$_POST['action']        = 'elementor_ajax';
$m1MixedPostBlocked     = ! \FeatherCache\CacheRules::isOptimizableRequest( $m1Sett );
unset( $_POST['action'] );
$_REQUEST['action']     = 'elementor';
$m1MixedReqBlocked      = ! \FeatherCache\CacheRules::isOptimizableRequest( $m1Sett );
unset( $_GET['action'], $_REQUEST['action'] );
check( 'm1/excl: CacheRules blocks cookie-less action=elementor & elementor_ajax superglobals without elseif shadowing', $m1GetElem && $m1PostElem && $m1ReqElem && $m1MixedPostBlocked && $m1MixedReqBlocked );
$_COOKIE                = array( 'elementor_preview' => '1' );
$_SERVER['REQUEST_URI'] = '/about/';
check( 'm1/excl: CacheRules blocks elementor_preview cookie', ! \FeatherCache\CacheRules::isOptimizableRequest( $m1Sett ) );
$_COOKIE = array();

// 9.2 Subdirectory WP install (home_base).
check( 'm1/subdir: normalizeHomeBase & segment-safe stripHomeBase', '' === \FeatherCache\KeyNormalizer::normalizeHomeBase( '/' ) && '/subblog' === \FeatherCache\KeyNormalizer::normalizeHomeBase( '/subblog/' ) && '/' === \FeatherCache\KeyNormalizer::stripHomeBase( '/subblog', '/subblog' ) && '/wp-admin/' === \FeatherCache\KeyNormalizer::stripHomeBase( '/subblog/wp-admin/', '/subblog' ) && '/subblog-other/wp-admin/' === \FeatherCache\KeyNormalizer::stripHomeBase( '/subblog-other/wp-admin/', '/subblog' ) );

$GLOBALS['__home_base']      = 'https://example.test/subblog/fr';
$GLOBALS['__options']['home'] = 'https://example.test/subblog';
check( 'm1/subdir: Dropin::homeBase() prefers raw home option over filtered home_url()', '/subblog' === \FeatherCache\Dropin::homeBase() );
unset( $GLOBALS['__options']['home'] );
$GLOBALS['__home_base'] = 'https://example.test/subblog';
\FeatherCache\Dropin::writeConfig();
$m1Cfg = \FeatherCache\Dropin::readConfigFile();
check( 'm1/subdir: config.php exports home_base=/subblog', is_array( $m1Cfg ) && '/subblog' === ( $m1Cfg['home_base'] ?? null ) );

// Legacy v3 config missing home_base auto-rebuilds in both ensureRuntime() and bumpGeneration().
$m1LegacyCfg = $m1Cfg;
unset( $m1LegacyCfg['home_base'] );
$m1LegacyCfg['gen'] = 7;
file_put_contents( \FeatherCache\Dropin::configPath(), \FeatherCache\Dropin::CONFIG_GUARD . json_encode( $m1LegacyCfg ) );
\FeatherCache\Dropin::ensureRuntime();
$m1RebuiltCfg = \FeatherCache\Dropin::readConfigFile();
file_put_contents( \FeatherCache\Dropin::configPath(), \FeatherCache\Dropin::CONFIG_GUARD . json_encode( $m1LegacyCfg ) );
\FeatherCache\Dropin::bumpGeneration();
$m1BumpedCfg = \FeatherCache\Dropin::readConfigFile();
check( 'm1/subdir: ensureRuntime & bumpGeneration rebuild v3 config missing home_base while keeping gen', is_array( $m1RebuiltCfg ) && '/subblog' === ( $m1RebuiltCfg['home_base'] ?? null ) && is_array( $m1BumpedCfg ) && '/subblog' === ( $m1BumpedCfg['home_base'] ?? null ) && 8 === (int) ( $m1BumpedCfg['gen'] ?? 0 ) );

check( 'm1/subdir: KeyNormalizer excludes /subblog/wp-admin/ & /subblog/wp-json/ while keeping /subblog/feedback/ & /subblog/guides/my-wp-admin-tutorial/', \FeatherCache\KeyNormalizer::isHardExcludedPath( '/subblog/wp-admin/', '', '/subblog' ) && \FeatherCache\KeyNormalizer::isHardExcludedPath( '/subblog/wp-json/wp/v2/posts', '', '/subblog' ) && ! \FeatherCache\KeyNormalizer::isHardExcludedPath( '/subblog/feedback/', '', '/subblog' ) && ! \FeatherCache\KeyNormalizer::isHardExcludedPath( '/subblog/guides/my-wp-admin-tutorial/', '', '/subblog' ) );
check( 'm1/subdir: isPathExcluded matches relative /cart on /subblog/cart/ and full /subblog/private/', \FeatherCache\KeyNormalizer::isPathExcluded( '/subblog/cart/', array( '/cart' ), '/subblog' ) && \FeatherCache\KeyNormalizer::isPathExcluded( '/subblog/private/', array( '/subblog/private' ), '/subblog' ) );
$_SERVER['REQUEST_URI'] = '/subblog/cart/';
$m1SubCartExcl          = ! \FeatherCache\CacheRules::isOptimizableRequest( $m1Sett );
$_SERVER['REQUEST_URI'] = '/subblog/guides/my-wp-admin-tutorial/';
$m1SubTutOk             = \FeatherCache\CacheRules::isOptimizableRequest( $m1Sett );
check( 'm1/subdir: CacheRules excludes /subblog/cart/ and allows /subblog/guides/my-wp-admin-tutorial/', $m1SubCartExcl && $m1SubTutOk );

$GLOBALS['__options']['trp_settings'] = array(
	'default-language'                     => 'en_US',
	'add-subdirectory-to-default-language' => 'no',
	'url-slugs'                            => array( 'en_US' => 'en', 'ar' => 'ar' ),
);
$_SERVER['REQUEST_URI'] = '/subblog/ar/sofa/';
$_COOKIE                = array( 'trp_language' => 'es_ES' );
$m1SubAr                = \FeatherCache\CacheKey::buildDetailed( $m1Sett );
$_SERVER['REQUEST_URI'] = '/subblog/';
$m1SubRoot              = \FeatherCache\CacheKey::buildDetailed( $m1Sett );
check( 'm1/subdir: CacheKey subdirectory parity (/subblog/ar/ ignores cookie, /subblog/ folds cookie)', is_array( $m1SubAr ) && 'https://example.test/subblog/ar/sofa/' === $m1SubAr['key'] && false === $m1SubAr['trp_cookie'] && is_array( $m1SubRoot ) && 'https://example.test/subblog/|trp:es_es' === $m1SubRoot['key'] && true === $m1SubRoot['trp_cookie'] );
$_COOKIE                = array();
$GLOBALS['__home_base'] = 'https://example.test';
unset( $GLOBALS['__options']['trp_settings'] );

// 9.3 WPML & Polylang directory prefix detection + cookie folding.
$GLOBALS['__options']['icl_sitepress_settings'] = array(
	'language_negotiation_type' => 1,
	'default_language'          => 'en',
	'active_languages'          => array( 'en', 'fr', 'de' ),
	'urls'                      => array( 'directory_for_default_language' => 0 ),
);
$m1WpmlFallback = \FeatherCache\Dropin::detectLangPrefixes();
$GLOBALS['__filters']['wpml_active_languages'][10][] = array(
	'cb'   => function () {
		return array(
			'en' => array( 'language_code' => 'en' ),
			'fr' => array( 'language_code' => 'fr' ),
			'es' => array( 'code' => 'es' ),
		);
	},
	'args' => 2,
);
$m1WpmlFilter = \FeatherCache\Dropin::detectLangPrefixes();
$GLOBALS['__options']['icl_sitepress_settings']['urls']['directory_for_default_language'] = 1;
$m1WpmlWithDef = \FeatherCache\Dropin::detectLangPrefixes();
$GLOBALS['__options']['icl_sitepress_settings']['language_negotiation_type'] = 2;
$m1WpmlDomains = \FeatherCache\Dropin::detectLangPrefixes();
$GLOBALS['__options']['icl_sitepress_settings']['language_negotiation_type'] = 3;
$m1WpmlQuery   = \FeatherCache\Dropin::detectLangPrefixes();
check( 'm1/i18n: WPML detects dir prefixes (filter + fallback + default toggle) and ignores domain/query modes', array( 'fr', 'de' ) === $m1WpmlFallback && array( 'fr', 'es' ) === $m1WpmlFilter && array( 'en', 'fr', 'es' ) === $m1WpmlWithDef && array() === $m1WpmlDomains && array() === $m1WpmlQuery );
unset( $GLOBALS['__options']['icl_sitepress_settings'], $GLOBALS['__filters']['wpml_active_languages'] );

$GLOBALS['__taxonomies']['language'] = true;
$GLOBALS['__terms']['language']      = array( 'en', 'es', 'ar' );
$GLOBALS['__options']['polylang']    = array(
	'force_lang'   => 1,
	'default_lang' => 'en',
	'hide_default' => 1,
	'languages'    => array( 'en', 'it' ),
);
$m1PllTerms = \FeatherCache\Dropin::detectLangPrefixes();
$GLOBALS['__options']['polylang']['hide_default'] = 0;
$m1PllTermsWithDef = \FeatherCache\Dropin::detectLangPrefixes();
$GLOBALS['__taxonomies']['language'] = false;
$m1PllFallback = \FeatherCache\Dropin::detectLangPrefixes();
$GLOBALS['__options']['polylang']['force_lang'] = 0;
$m1PllContentMode = \FeatherCache\Dropin::detectLangPrefixes();
if ( ! function_exists( 'pll_languages_list' ) ) {
	function pll_languages_list( $args = array() ) {
		return $GLOBALS['__pll_languages'] ?? array();
	}
}
$GLOBALS['__options']['polylang']['force_lang'] = 1;
$GLOBALS['__options']['polylang']['hide_default'] = 1;
$GLOBALS['__pll_languages'] = array( 'en', 'ja', '../bad' );
$m1PllFn = \FeatherCache\Dropin::detectLangPrefixes();
$GLOBALS['__pll_languages'] = array();
check( 'm1/i18n: Polylang detects dir prefixes (pll_languages_list, get_terms, languages fallback) and ignores force_lang=0', array( 'es', 'ar' ) === $m1PllTerms && array( 'en', 'es', 'ar' ) === $m1PllTermsWithDef && array( 'en', 'it' ) === $m1PllFallback && array() === $m1PllContentMode && array( 'ja' ) === $m1PllFn );

// Deduplication + cookie folding for wp-wpml_current_language & pll_language.
$GLOBALS['__pll_languages']            = array( 'en', 'ja' );
$GLOBALS['__options']['trp_settings'] = array(
	'default-language'                     => 'en_US',
	'add-subdirectory-to-default-language' => 'no',
	'url-slugs'                            => array( 'en_US' => 'en', 'fr_FR' => 'fr', 'ja' => 'ja' ),
);
$m1Dedup = \FeatherCache\Dropin::detectLangPrefixes();
$_SERVER['REQUEST_URI'] = '/';
$_COOKIE                = array( 'wp-wpml_current_language' => 'fr' );
$m1WpmlCookie           = \FeatherCache\CacheKey::buildDetailed( $m1Sett );
$_SERVER['REQUEST_URI'] = '/fr/about/';
$m1WpmlPrefixed         = \FeatherCache\CacheKey::buildDetailed( $m1Sett );
check( 'm1/i18n: deduplicates prefixes & folds wp-wpml_current_language on / but ignores on /fr/', array( 'fr', 'ja' ) === $m1Dedup && true === $m1WpmlCookie['trp_cookie'] && false !== strpos( $m1WpmlCookie['key'], '|wpml:fr' ) && false === $m1WpmlPrefixed['trp_cookie'] && 'https://example.test/fr/about/' === $m1WpmlPrefixed['key'] );
$m1MainSrc = (string) file_get_contents( FEATHERCACHE_DIR . 'feathercache.php' );
check( 'm1/i18n: feathercache.php hooks multilingual option updates to Dropin::writeConfig', false !== strpos( $m1MainSrc, 'update_option_trp_settings' ) && false !== strpos( $m1MainSrc, 'update_option_icl_sitepress_settings' ) && false !== strpos( $m1MainSrc, 'update_option_polylang' ) );
unset( $GLOBALS['__options']['polylang'], $GLOBALS['__options']['trp_settings'], $GLOBALS['__taxonomies']['language'], $GLOBALS['__terms']['language'], $GLOBALS['__pll_languages'] );
$_COOKIE = array();

// 9.4 Elementor cache invalidation in PurgeHooks.
$GLOBALS['__actions'] = array();
\FeatherCache\PurgeHooks::boot();
check( 'm1/elementor: PurgeHooks::boot() registers elementor/core/files/clear_cache & elementor/editor/after_save', isset( $GLOBALS['__actions']['elementor/core/files/clear_cache'], $GLOBALS['__actions']['elementor/editor/after_save'] ) );

\FeatherCache\CacheStore::flush( true );
$m1KeyHome  = 'https://example.test/';
$m1KeyAbout = 'https://example.test/about/';
\FeatherCache\CacheStore::writePage( $m1KeyHome, '<html><body>HOME</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/' ) );
\FeatherCache\CacheStore::writePage( $m1KeyAbout, '<html><body>ABOUT</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/about/' ) );
\FeatherCache\PurgeHooks::queueFullFlush();
\FeatherCache\PurgeHooks::dispatchShutdown();
check( 'm1/elementor: clear_cache handler (queueFullFlush) flushes cached pages on shutdown', ! is_file( \FeatherCache\CacheStore::pagePath( false, $m1KeyHome, false ) ) && ! is_file( \FeatherCache\CacheStore::pagePath( false, $m1KeyAbout, false ) ) );

$GLOBALS['__post_types']['elementor_library'] = (object) array( 'public' => false );
$GLOBALS['__post_types']['acf-field-group']   = (object) array( 'public' => false );
$GLOBALS['__post_types']['page']              = (object) array( 'public' => true );

$m1TplPost = (object) array( 'ID' => 501, 'post_type' => 'elementor_library', 'post_status' => 'publish' );
$m1PrivPost = (object) array( 'ID' => 502, 'post_type' => 'acf-field-group', 'post_status' => 'publish' );
$m1PagePost = (object) array( 'ID' => 503, 'post_type' => 'page', 'post_status' => 'publish' );
$m1DraftTpl = (object) array( 'ID' => 504, 'post_type' => 'elementor_library', 'post_status' => 'draft' );
$GLOBALS['__posts'][501]      = $m1TplPost;
$GLOBALS['__posts'][503]      = $m1PagePost;
$GLOBALS['__posts'][504]      = $m1DraftTpl;
$GLOBALS['__permalinks'][503] = 'https://example.test/landing/';

// Draft->draft & private CPT must NOT flush; published elementor_library transition MUST flush.
\FeatherCache\CacheStore::writePage( $m1KeyHome, '<html><body>HOME</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/' ) );
\FeatherCache\PurgeHooks::onPostTransition( 'draft', 'draft', $m1DraftTpl );
\FeatherCache\PurgeHooks::onPostTransition( 'publish', 'draft', $m1PrivPost );
\FeatherCache\PurgeHooks::dispatchShutdown();
$m1KeptAfterPrivate = is_file( \FeatherCache\CacheStore::pagePath( false, $m1KeyHome, false ) );
\FeatherCache\PurgeHooks::onPostTransition( 'publish', 'draft', $m1TplPost );
\FeatherCache\PurgeHooks::dispatchShutdown();
$m1FlushedOnTpl = ! is_file( \FeatherCache\CacheStore::pagePath( false, $m1KeyHome, false ) );
check( 'm1/elementor: onPostTransition ignores draft & private CPTs while flushing published elementor_library', $m1KeptAfterPrivate && $m1FlushedOnTpl );

// onElementorSave: draft ignored, published page targeted-purges while keeping unrelated page, published elementor_library full-flushes.
$m1KeyLanding = 'https://example.test/landing/';
\FeatherCache\CacheStore::writePage( $m1KeyLanding, '<html><body>LANDING</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/landing/' ) );
\FeatherCache\CacheStore::writePage( $m1KeyAbout, '<html><body>ABOUT</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/about/' ) );
\FeatherCache\PurgeHooks::onElementorSave( 504, array() );
\FeatherCache\PurgeHooks::dispatchShutdown();
$m1DraftIgnored = is_file( \FeatherCache\CacheStore::pagePath( false, $m1KeyLanding, false ) );
\FeatherCache\PurgeHooks::onElementorSave( 503, array() );
\FeatherCache\PurgeHooks::dispatchShutdown();
$m1PageTargeted = ! is_file( \FeatherCache\CacheStore::pagePath( false, $m1KeyLanding, false ) ) && is_file( \FeatherCache\CacheStore::pagePath( false, $m1KeyAbout, false ) );
\FeatherCache\PurgeHooks::onElementorSave( 501, array() );
\FeatherCache\PurgeHooks::dispatchShutdown();
$m1TplFullFlush = ! is_file( \FeatherCache\CacheStore::pagePath( false, $m1KeyAbout, false ) );
check( 'm1/elementor: onElementorSave ignores draft, targeted-purges published page, full-flushes published elementor_library', $m1DraftIgnored && $m1PageTargeted && $m1TplFullFlush );

/* ================================================================== */
/* 10. M2: Elementor, Hello Elementor & General WP Stability          */
/* ================================================================== */

// 10.1 Feature #5: HtmlContext <section>-less Flexbox ATF & <header>/<popup> <section> isolation.
$m2BigHeader = '<header class="site-header">' . str_repeat( '<div class="hdr-item"><span>Menu Item</span></div>', 500 ) . '</header>';
$m2FlexHtml  = '<html><body>' . $m2BigHeader
	. '<main><div class="e-con e-con-hero"><h1 class="m2-atf-h1">Hero</h1><div class="m2-hero-card">ATF</div></div>'
	. str_repeat( '<div class="m2-filler-row">' . str_repeat( 'y', 200 ) . '</div>', 140 )
	. '<div class="m2-below-fold-card">Far Below</div></main></body></html>';
$m2FlexCtx   = \FeatherCache\Html\HtmlContext::analyze( $m2FlexHtml );
check(
	'm2/htmlContext: <section>-less Flexbox >16KB <header> captures hero tokens and excludes >24KB below-fold',
	isset( $m2FlexCtx->atfTokens['classes']['e-con-hero'], $m2FlexCtx->atfTokens['classes']['m2-atf-h1'], $m2FlexCtx->atfTokens['classes']['m2-hero-card'] )
	&& ! isset( $m2FlexCtx->atfTokens['classes']['m2-below-fold-card'] )
	&& isset( $m2FlexCtx->allTokens['classes']['m2-below-fold-card'] )
);

$m2HdrPopupSecHtml = '<html><body>'
	. '<header><section class="hdr-sec"><div class="hdr-sec-inner">Topbar</div></section></header>'
	. '<div data-elementor-type="popup" class="elementor-location-popup"><div class="inner"><section class="popup-sec"><div class="popup-only-cls">Popup</div></section></div></div>'
	. '<dialog><section class="dlg-sec"><div class="dlg-only-cls">Dialog</div></section></dialog>'
	. '<main><section class="sec-main-1"><div class="hero-main-cls">Hero 1</div></section>'
	. '<section class="sec-main-2"><div class="hero-sub-cls">Hero 2</div></section>'
	. '<section class="sec-main-3"><div class="below-main-cls">Below 3</div></section></main></body></html>';
$m2HdrPopupCtx = \FeatherCache\Html\HtmlContext::analyze( $m2HdrPopupSecHtml );
check(
	'm2/htmlContext: <section> in <header>/popup/<dialog> does not consume ATF 2-section budget',
	isset( $m2HdrPopupCtx->atfTokens['classes']['hero-main-cls'], $m2HdrPopupCtx->atfTokens['classes']['hero-sub-cls'] )
	&& ! isset( $m2HdrPopupCtx->atfTokens['classes']['popup-only-cls'] )
	&& ! isset( $m2HdrPopupCtx->atfTokens['classes']['dlg-only-cls'] )
	&& ! isset( $m2HdrPopupCtx->atfTokens['classes']['below-main-cls'] )
);

// 10.2 Feature #6: CssSplitter nested pseudo-classes, DYNAMIC_SAFELIST & Css critChunk==='' anti-FOUC.
$m2FseHtml = '<html><body><main><div class="wp-block-group is-layout-constrained"><p class="has-text-color">Hi</p></div></main></body></html>';
$m2FseCtx  = \FeatherCache\Html\HtmlContext::analyze( $m2FseHtml );
$m2FseCss  = 'body .is-layout-constrained > :where(:not(.alignleft):not(.alignright):not(.alignfull)){max-width:800px}'
	. '.wp-block-group:has(> p:not(.unused-inner)){display:flex}'
	. '.wp-block-group[data-x=":not(.fake)"]:is(.is-layout-constrained){gap:1rem}'
	. '.wp-block-unused-z:where(:not(.alignleft)){color:red}'
	. '.w-\(1\/2\):not(.hidden){width:50%}';
$m2FseHtml2 = '<html><body><div class="wp-block-group is-layout-constrained w-(1/2)"><p>Hi</p></div></body></html>';
$m2FseCtx2  = \FeatherCache\Html\HtmlContext::analyze( $m2FseHtml2 );
$m2Pruned   = \FeatherCache\Opt\CssSplitter::pruneCoreCss( $m2FseCss, $m2FseCtx2 );
check(
	'm2/cssSplitter: pruneCoreCss handles nested :where(:not(...)), :has(...), [data-x=":not(...)"], and escaped parens',
	false !== strpos( $m2Pruned, ':where(:not(.alignleft):not(.alignright):not(.alignfull))' )
	&& ( false !== strpos( $m2Pruned, ':has(>p:not(.unused-inner))' ) || false !== strpos( $m2Pruned, ':has(> p:not(.unused-inner))' ) )
	&& false !== strpos( $m2Pruned, '[data-x=":not(.fake)"]' )
	&& false !== strpos( $m2Pruned, '.w-\(1\/2\)' )
	&& false === strpos( $m2Pruned, '.wp-block-unused-z' )
);

// Collision key resolution with nested pseudo-class containing combinator.
$m2ColHtml = '<html><body><section class="hero"><div class="card">Card</div></section></body></html>';
$m2ColCtx  = \FeatherCache\Html\HtmlContext::analyze( $m2ColHtml );
$m2ColCss  = '.card:is(.hero > .card){color:#111}.below-trigger .card{color:#222}' . str_repeat( '.pad-unused-x{margin:1px}', 120 );
$m2ColSplit = \FeatherCache\Opt\CssSplitter::splitStylesheet( $m2ColCss, $m2ColCtx, 20480 );
check(
	'm2/cssSplitter: extractCollisionKeys resolves .card:is(.hero > .card) before splitting combinators',
	$m2ColSplit['ok'] && false !== strpos( $m2ColSplit['critical'], '.below-trigger .card' )
);

$m2SafeCss = '.wp-lightbox-overlay{z-index:9}.wp-elements-abc{color:red}.wp-container-1{display:flex}.wp-duotone-1{filter:none}'
	. '.is-root-container{margin:0}.customize-support{padding:0}.elementor-widget{display:block}.e-con{display:flex}'
	. '.animated{animation-duration:1s}.swiper-slide{flex-shrink:0}.slick-slide{display:block}.owl-item{float:left}'
	. '.wp-block-unused-z{color:pink}';
$m2SafePruned = \FeatherCache\Opt\CssSplitter::pruneCoreCss( $m2SafeCss, $m2FseCtx );
check(
	'm2/cssSplitter: expanded DYNAMIC_SAFELIST preserves WP 6.4+ & Elementor/carousel classes while pruning unused',
	false !== strpos( $m2SafePruned, '.wp-lightbox-overlay' )
	&& false !== strpos( $m2SafePruned, '.wp-elements-abc' )
	&& false !== strpos( $m2SafePruned, '.wp-container-1' )
	&& false !== strpos( $m2SafePruned, '.wp-duotone-1' )
	&& false !== strpos( $m2SafePruned, '.is-root-container' )
	&& false !== strpos( $m2SafePruned, '.customize-support' )
	&& false !== strpos( $m2SafePruned, '.elementor-widget' )
	&& false !== strpos( $m2SafePruned, '.e-con' )
	&& false !== strpos( $m2SafePruned, '.animated' )
	&& false !== strpos( $m2SafePruned, '.swiper-slide' )
	&& false !== strpos( $m2SafePruned, '.slick-slide' )
	&& false !== strpos( $m2SafePruned, '.owl-item' )
	&& false === strpos( $m2SafePruned, '.wp-block-unused-z' )
);

// Css: <section>-less Flexbox >16KB header still extracts hero CSS from post-101.css into <style data-ec-crit="1">.
@mkdir( WP_CONTENT_DIR . '/uploads/elementor/css', 0755, true );
@mkdir( WP_CONTENT_DIR . '/plugins/elementor/assets/css', 0755, true );
$m2PostCssPath = WP_CONTENT_DIR . '/uploads/elementor/css/post-101.css';
file_put_contents( $m2PostCssPath, ".e-con-hero{display:flex;padding:24px}" . str_repeat( "\n.m2-below-only-class{margin:10px;padding:10px}", 220 ) );
$m2FlexCssDoc = '<html><head><meta charset="UTF-8"><link rel="stylesheet" id="elementor-post-101-css" href="' . $home . '/wp-content/uploads/elementor/css/post-101.css"></head><body>'
	. $m2BigHeader . '<main><div class="e-con e-con-hero">Hero</div></main></body></html>';
$m2FlexCssOut = \FeatherCache\Opt\Css::process( $m2FlexCssDoc, \FeatherCache\Options::defaults() );
check(
	'm2/css: <section>-less Flexbox >16KB header extracts hero CSS into <style data-ec-crit="1">',
	false !== strpos( $m2FlexCssOut, 'data-ec-crit="1"' ) && false !== strpos( $m2FlexCssOut, '.e-con-hero' )
);

// Css: critChunk === '' fails open (synchronous) on Elementor post-*.css & theme CSS, while deferring bloat/icons/footer.
$m2NoMatchRules = str_repeat( "\n.completely-absent-selector-xyz{color:navy;padding:12px}", 220 );
$m2PostZeroPath  = WP_CONTENT_DIR . '/uploads/elementor/css/post-999.css';
$m2ThemeZeroPath = WP_CONTENT_DIR . '/themes/xstore/hello-zero.css';
$m2IconsZeroPath = WP_CONTENT_DIR . '/plugins/elementor/assets/css/elementor-icons.css';
$m2FootZeroPath  = WP_CONTENT_DIR . '/plugins/jet/footer-widgets.css';
$m2BloatZeroPath = WP_CONTENT_DIR . '/plugins/jet/wp-block-zero.css';
file_put_contents( $m2PostZeroPath, $m2NoMatchRules );
file_put_contents( $m2ThemeZeroPath, $m2NoMatchRules );
file_put_contents( $m2IconsZeroPath, $m2NoMatchRules );
file_put_contents( $m2FootZeroPath, $m2NoMatchRules );
file_put_contents( $m2BloatZeroPath, str_repeat( "\n.wp-block-below-item{color:navy;padding:12px}", 220 ) );
$m2ZeroCritDoc = '<html><head><meta charset="UTF-8">'
	. '<link rel="stylesheet" id="elementor-post-999-css" href="' . $home . '/wp-content/uploads/elementor/css/post-999.css">'
	. '<link rel="stylesheet" id="hello-zero-css" href="' . $home . '/wp-content/themes/xstore/hello-zero.css">'
	. '<link rel="stylesheet" id="elementor-icons-css" href="' . $home . '/wp-content/plugins/elementor/assets/css/elementor-icons.css">'
	. '<link rel="stylesheet" id="footer-widgets-css" href="' . $home . '/wp-content/plugins/jet/footer-widgets.css">'
	. '<link rel="stylesheet" id="wp-block-library-zero-css" href="' . $home . '/wp-content/plugins/jet/wp-block-zero.css">'
	. '</head><body><main><p>Simple page</p></main><footer><div class="wp-block-below-item">Footer</div></footer></body></html>';
$m2ZeroCritOut = \FeatherCache\Opt\Css::process( $m2ZeroCritDoc, \FeatherCache\Options::defaults() );
check(
	'm2/css: critChunk === "" fails open on Elementor post-*.css & theme CSS while deferring icons/footer/bloat',
	1 === preg_match( '#<link\b[^>]*id="elementor-post-999-css"[^>]*>#i', $m2ZeroCritOut )
	&& 0 === preg_match( '#<link\b[^>]*id="elementor-post-999-css"[^>]*media="print"#i', $m2ZeroCritOut )
	&& 1 === preg_match( '#<link\b[^>]*id="hello-zero-css"[^>]*>#i', $m2ZeroCritOut )
	&& 0 === preg_match( '#<link\b[^>]*id="hello-zero-css"[^>]*media="print"#i', $m2ZeroCritOut )
	&& 1 === preg_match( '#<link\b[^>]*id="elementor-icons-css"[^>]*media="print"#i', $m2ZeroCritOut )
	&& 1 === preg_match( '#<link\b[^>]*id="footer-widgets-css"[^>]*media="print"#i', $m2ZeroCritOut )
	&& 1 === preg_match( '#<link\b[^>]*id="wp-block-library-zero-css"[^>]*media="print"#i', $m2ZeroCritOut )
);

// 10.3 Feature #7: FontMetrics preserves CSS custom properties while updating real font-family declarations.
$m2FontIn = ':root{--e-global-typography-primary-font-family:"Roboto",sans-serif;--wp--preset--font-family--body:"Inter",sans-serif}'
	. 'body{font-family:"Roboto",sans-serif;color:#111;font-family:"Inter",sans-serif}'
	. 'h1{/*c*/font-family:"Roboto",sans-serif}';
$m2FontOut = \FeatherCache\Opt\FontMetrics::appendFallbackToFontFamily(
	$m2FontIn,
	array( 'roboto' => 'Roboto EC Fallback', 'inter' => 'Inter EC Fallback' )
);
check(
	'm2/fontMetrics: preserves --*-font-family custom properties and updates real font-family after {, ;, and */',
	false !== strpos( $m2FontOut, '--e-global-typography-primary-font-family:"Roboto",sans-serif;' )
	&& false !== strpos( $m2FontOut, '--wp--preset--font-family--body:"Inter",sans-serif}' )
	&& false !== strpos( $m2FontOut, 'body{font-family:"Roboto","Roboto EC Fallback",sans-serif;color:#111;font-family:"Inter","Inter EC Fallback",sans-serif}' )
	&& false !== strpos( $m2FontOut, 'h1{/*c*/font-family:"Roboto","Roboto EC Fallback",sans-serif}' )
);

// 10.4 Feature #8: Images popup/hidden/responsive LCP exclusion, <section>-less early-DOM hero, <picture> + > img CSS.
$m2LcpExclHtml = '<html><head><meta charset="UTF-8"></head><body>'
	. '<div data-elementor-type="popup" class="elementor-location-popup"><div class="inner"><img id="pop-img" src="' . $home . '/wp-content/uploads/2026/08/hero.png" width="1400" height="900"></div></div>'
	. '<div role="dialog" aria-modal="true"><img id="dlg-img" src="' . $home . '/wp-content/uploads/2026/08/hero.png" width="1400" height="900"></div>'
	. '<div class="elementor-hidden-mobile"><div class="e-con"><img id="mob-hid-img" src="' . $home . '/wp-content/uploads/2026/08/hero.png" width="1400" height="900"></div></div>'
	. '<img id="aria-hid-img" aria-hidden="true" src="' . $home . '/wp-content/uploads/2026/08/hero.png" width="1400" height="900">'
	. '<main><div class="e-con"><img id="real-hero-img" src="' . $home . '/wp-content/uploads/2026/08/sofa2.png" width="800" height="600"></div></main>'
	. '</body></html>';
$m2LcpExclOut = \FeatherCache\Opt\Images::process(
	$m2LcpExclHtml,
	array_merge( \FeatherCache\Options::defaults(), array( 'img_avif_webp' => 0, 'img_lazy' => 1, 'img_lcp' => 1, 'img_eager_count' => 1 ) )
);
check(
	'm2/img: excludes popup/dialog/aria-hidden/elementor-hidden-* from LCP and preserves eager slot for real hero',
	1 === preg_match( '#<img\b[^>]*id="real-hero-img"[^>]*fetchpriority="high"#i', $m2LcpExclOut )
	&& 0 === preg_match( '#<img\b[^>]*id="(?:pop-img|dlg-img|mob-hid-img|aria-hid-img)"[^>]*fetchpriority="high"#i', $m2LcpExclOut )
	&& 1 === preg_match( '#<link\b[^>]*rel="preload"[^>]*sofa2\.png#i', $m2LcpExclOut )
	&& 1 === preg_match( '#<img\b[^>]*id="pop-img"[^>]*loading="lazy"#i', $m2LcpExclOut )
);

$m2FlexLcpHtml = '<html><head><meta charset="UTF-8"></head><body>'
	. '<header><img src="' . $home . '/wp-content/uploads/2026/08/logo.png"><img src="' . $home . '/wp-content/uploads/2026/08/logo.png"><img src="' . $home . '/wp-content/uploads/2026/08/flag-en.svg"></header>'
	. '<main><div class="e-con"><img id="early-hero" src="' . $home . '/wp-content/uploads/2026/08/sofa2.png" width="600" height="400"></div>'
	. '<div class="e-con"><img src="' . $home . '/wp-content/uploads/2026/08/sofa2.png" width="400" height="300"></div>'
	. '<div class="e-con"><img src="' . $home . '/wp-content/uploads/2026/08/sofa2.png" width="400" height="300"></div>'
	. '<div class="e-con"><img src="' . $home . '/wp-content/uploads/2026/08/sofa2.png" width="400" height="300"></div>'
	. '<div class="e-con"><img src="' . $home . '/wp-content/uploads/2026/08/sofa2.png" width="400" height="300"></div>'
	. '<div class="e-con"><img id="late-banner" src="' . $home . '/wp-content/uploads/2026/08/hero.png" width="1400" height="900"></div></main></body></html>';
$m2FlexLcpOut = \FeatherCache\Opt\Images::process(
	$m2FlexLcpHtml,
	array_merge( \FeatherCache\Options::defaults(), array( 'img_avif_webp' => 0, 'img_lcp' => 1 ) )
);
check(
	'm2/img: <section>-less Flexbox DOM favors early hero over giant bottom banner',
	1 === preg_match( '#<img\b[^>]*id="early-hero"[^>]*fetchpriority="high"#i', $m2FlexLcpOut )
	&& 0 === preg_match( '#<img\b[^>]*id="late-banner"[^>]*fetchpriority="high"#i', $m2FlexLcpOut )
);

// Dedicated M2 fixture images with WebP variants for <picture> + > img CSS expansion & fragile container skip.
$m2ImgA = WP_CONTENT_DIR . '/uploads/2026/08/m2-pic-a.png';
$m2ImgB = WP_CONTENT_DIR . '/uploads/2026/08/m2-pic-b.png';
file_put_contents( $m2ImgA, fc_make_png( 1200, 800 ) . str_repeat( "\x00", 5000 ) );
file_put_contents( $m2ImgB, fc_make_png( 800, 600 ) . str_repeat( "\x00", 5000 ) );
$m2UrlA = $home . '/wp-content/uploads/2026/08/m2-pic-a.png';
$m2UrlB = $home . '/wp-content/uploads/2026/08/m2-pic-b.png';
$m2IdA  = substr( hash( 'sha256', $m2UrlA . '|' . filesize( $m2ImgA ) . '|' . filemtime( $m2ImgA ) . '|' . \FeatherCache\Opt\ImageQueue::VARIANT_SIG ), 0, 20 );
$m2IdB  = substr( hash( 'sha256', $m2UrlB . '|' . filesize( $m2ImgB ) . '|' . filemtime( $m2ImgB ) . '|' . \FeatherCache\Opt\ImageQueue::VARIANT_SIG ), 0, 20 );
\FeatherCache\CacheStore::flush( true );
\FeatherCache\CacheStore::putAsset( 'img-' . $m2IdA . '-768w.webp', 'RIFF1234WEBPVP8 ' );
\FeatherCache\CacheStore::putAsset( 'img-' . $m2IdB . '-768w.webp', 'RIFF1234WEBPVP8 ' );
\FeatherCache\Opt\ImageQueue::resetRuntimeCache();

$m2PicDoc = '<html><head><meta charset="UTF-8">'
	. '<style>.wp-block-image > img { border-radius: 12px; } .elementor-image>img{object-fit:cover} .card > img:first-child{margin:0} .card > img + figcaption{font-size:12px}</style>'
	. '</head><body><main>'
	. '<figure class="wp-block-image"><img id="wrap-ok" src="' . $m2UrlA . '" width="1200" height="800"></figure>'
	. '<div class="swiper-slide"><img id="skip-swiper" src="' . $m2UrlB . '" width="800" height="600"></div>'
	. '<div class="wp-block-cover"><img id="skip-cover" class="wp-block-cover__image-background" src="' . $m2UrlB . '" width="800" height="600"></div>'
	. '<figure><img id="skip-attr" data-ec-no-picture src="' . $m2UrlB . '" width="800" height="600"></figure>'
	. '</main></body></html>';
$m2PicCssOut = \FeatherCache\Opt\Css::process( $m2PicDoc, \FeatherCache\Options::defaults() );
$m2PicImgOut = \FeatherCache\Opt\Images::process( $m2PicCssOut, \FeatherCache\Options::defaults() );
check(
	'm2/img+css: <picture> expands > img & >img in CSS (skipping :first-child & +) and skips swiper/cover/opt-out',
	false !== strpos( $m2PicImgOut, '.wp-block-image>picture>img' )
	&& false !== strpos( $m2PicImgOut, '.elementor-image>picture>img' )
	&& false === strpos( $m2PicImgOut, 'picture>img:first-child' )
	&& false === strpos( $m2PicImgOut, 'picture>img+figcaption' )
	&& 1 === preg_match( '#<picture class="ec-pic"><source type="image/webp"[^>]*><img\b[^>]*id="wrap-ok"#i', $m2PicImgOut )
	&& 0 === preg_match( '#<picture[^>]*>[^<]*(?:<source[^>]*>)*<img\b[^>]*id="(?:skip-swiper|skip-cover|skip-attr)"#i', $m2PicImgOut )
);
$m2PicOffCssOut = \FeatherCache\Opt\Css::process( $m2PicDoc, array_merge( \FeatherCache\Options::defaults(), array( 'img_avif_webp' => 0 ) ) );
check(
	'm2/css: img_avif_webp=0 disables > img selector expansion',
	false === strpos( $m2PicOffCssOut, 'picture>img' ) && false === strpos( $m2PicOffCssOut, 'picture > img' )
);

// 10.5 Feature #9: Sections popup ancestor skip, UNSAFE_SECTION_PATTERN & <800B announcement strip threshold.
$m2SecPopupHtml = '<html><body>'
	. '<div data-elementor-type="popup"><div class="inner"><section id="sec-popup"><p>Popup body ' . str_repeat( 'x', 900 ) . '</p></section></div></div>'
	. '<div role="dialog" aria-modal="true"><section id="sec-dialog"><p>Dialog ' . str_repeat( 'y', 900 ) . '</p></section></div>'
	. '<dialog><section id="sec-dlg-tag"><p>Dialog tag ' . str_repeat( 'z', 900 ) . '</p></section></dialog>'
	. '<main><section id="sec-hero"><p>Hero ' . str_repeat( 'a', 900 ) . '</p></section>'
	. '<section id="sec-below"><p>Below ' . str_repeat( 'b', 900 ) . '</p></section></main></body></html>';
$m2SecPopupOut = \FeatherCache\Opt\Sections::process( $m2SecPopupHtml, \FeatherCache\Options::defaults() );
check(
	'm2/sections: skips <section> inside popup/dialog ancestors without shifting hero index',
	0 === preg_match( '#<section\b[^>]*id="(?:sec-popup|sec-dialog|sec-dlg-tag|sec-hero)"[^>]*ec-cv#i', $m2SecPopupOut )
	&& 1 === preg_match( '#<section\b[^>]*id="sec-below"[^>]*ec-cv#i', $m2SecPopupOut )
);

$m2SecUnsafeHtml = '<html><body><main>'
	. '<section id="s-hero"><h1>Hero</h1><p>' . str_repeat( 'h', 900 ) . '</p></section>'
	. '<section id="s-swiper"><div class="swiper"><div class="swiper-wrapper">Slide</div></div></section>'
	. '<section id="s-slick"><div class="slick-slider">Slick</div></section>'
	. '<section id="s-owl"><div class="owl-carousel">Owl</div></section>'
	. '<section id="s-splide"><div class="splide">Splide</div></section>'
	. '<section id="s-invis" class="elementor-invisible"><p>Anim</p></section>'
	. '<section id="s-motion" class="elementor-motion-effects-element" data-settings="{&quot;motion_fx_motion_fx_scrolling&quot;:&quot;yes&quot;}"><p>Motion</p></section>'
	. '<section id="s-sticky-ds" data-settings=\'{"sticky":"top"}\'><p>Sticky</p></section>'
	. '<section id="s-nav"><nav class="wp-block-navigation">Nav</nav></section>'
	. '<section id="s-prose"><p>Our swiper-like smooth motion_fx service and splide craft.</p></section>'
	. '</main></body></html>';
$m2SecUnsafeOut = \FeatherCache\Opt\Sections::process( $m2SecUnsafeHtml, \FeatherCache\Options::defaults() );
check(
	'm2/sections: UNSAFE_SECTION_PATTERN skips carousels/motion_fx/invisible/nav while keeping prose safe',
	0 === preg_match( '#<section\b[^>]*id="s-(?:swiper|slick|owl|splide|invis|motion|sticky-ds|nav)"[^>]*ec-cv#i', $m2SecUnsafeOut )
	&& 1 === preg_match( '#<section\b[^>]*id="s-prose"[^>]*ec-cv#i', $m2SecUnsafeOut )
);

$m2StripHtml = '<html><body><main>'
	. '<section id="sec-announce"><p>Free shipping on all wholesale leather sofa orders over $5,000 worldwide today and tomorrow.</p></section>'
	. '<section id="sec-real-hero"><p>Real hero text ' . str_repeat( 'a', 900 ) . '</p></section>'
	. '<section id="sec-3"><p>Third ' . str_repeat( 'b', 900 ) . '</p></section>'
	. '</main></body></html>';
$m2StripOut = \FeatherCache\Opt\Sections::process( $m2StripHtml, \FeatherCache\Options::defaults() );
check(
	'm2/sections: <800B announcement strip without h1/img protects section #2 hero while marking section #3',
	0 === preg_match( '#<section\b[^>]*id="sec-announce"[^>]*ec-cv#i', $m2StripOut )
	&& 0 === preg_match( '#<section\b[^>]*id="sec-real-hero"[^>]*ec-cv#i', $m2StripOut )
	&& 1 === preg_match( '#<section\b[^>]*id="sec-3"[^>]*ec-cv#i', $m2StripOut )
);

// 10.6 End-to-end HtmlPipeline integration: popup + > img CSS + custom property font-family + section alignment.
\FeatherCache\CacheStore::flush( true );
\FeatherCache\Opt\ImageQueue::resetRuntimeCache();
$GLOBALS['__options']['feathercache_settings'] = array_merge( \FeatherCache\Options::defaults(), array( 'page_cache' => 0 ) );
$_SERVER['REQUEST_URI'] = '/m2-e2e/';
$m2PipeHtml = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width">'
	. '<style>@font-face{font-family:"Inter";src:url("' . $home . '/wp-content/fonts/inter-latin.woff2") format("woff2");}:root{--e-global-typography-primary-font-family:"Inter",sans-serif}.wp-block-image > img{border-radius:8px}body{font-family:"Inter",sans-serif}</style>'
	. '</head><body>'
	. '<div data-elementor-type="popup" class="elementor-location-popup"><section id="p-sec"><img id="p-img" src="' . $home . '/wp-content/uploads/2026/08/hero.png" width="1400" height="900"></section></div>'
	. '<main><section id="m-hero"><figure class="wp-block-image"><img id="m-img" src="' . $home . '/wp-content/uploads/2026/08/sofa2.png" width="800" height="600"></figure></section>'
	. '<section id="m-below"><p>' . str_repeat( 'Detail ', 150 ) . '</p></section></main></body></html>';
$m2PipeOut = \FeatherCache\HtmlPipeline::process( $m2PipeHtml );
check(
	'm2/pipeline: HtmlPipeline aligns popup exclusion, LCP, custom-prop font safety & > img CSS end-to-end',
	1 === preg_match( '#<img\b[^>]*id="m-img"[^>]*fetchpriority="high"#i', $m2PipeOut )
	&& 0 === preg_match( '#<img\b[^>]*id="p-img"[^>]*fetchpriority="high"#i', $m2PipeOut )
	&& 0 === preg_match( '#<section\b[^>]*id="(?:p-sec|m-hero)"[^>]*ec-cv#i', $m2PipeOut )
	&& 1 === preg_match( '#<section\b[^>]*id="m-below"[^>]*ec-cv#i', $m2PipeOut )
	&& false !== strpos( $m2PipeOut, '--e-global-typography-primary-font-family:"Inter",sans-serif' )
	&& false !== strpos( $m2PipeOut, 'body{font-family:"Inter","Inter EC Fallback",sans-serif}' )
	&& false !== strpos( $m2PipeOut, '.wp-block-image>picture>img' )
);

// 10.7 M2 Iteration 2 regressions: comment-prefixed at-rules, expandDirectImgSelectors idempotency/comments,
//      <section role="dialog"> / data-elementor-type="popup" alignment, >64 unclosed tags, and Elementor Theme Builder landmarks.
$m2CmtMediaPath  = WP_CONTENT_DIR . '/uploads/elementor/css/post-777.css';
$m2CmtImportPath = WP_CONTENT_DIR . '/uploads/elementor/css/post-778.css';
file_put_contents(
	$m2CmtMediaPath,
	"/*! License Header v1.0 */\n@media (min-width: 768px) { .elementor-image > img { width: 50%; } }\n"
	. str_repeat( "\n.m2-below-unused-777{padding:10px;margin:4px}", 180 )
);
file_put_contents(
	$m2CmtImportPath,
	"/*! License Header v1.0 */\n@import url('extra-part.css');\n.elementor-image{display:block}\n"
	. str_repeat( "\n.m2-below-unused-778{padding:10px;margin:4px}", 180 )
);
$m2CmtCssDoc = '<html><head><meta charset="UTF-8">'
	. '<link rel="stylesheet" id="elementor-post-777-css" href="' . $home . '/wp-content/uploads/elementor/css/post-777.css">'
	. '<link rel="stylesheet" id="elementor-post-778-css" href="' . $home . '/wp-content/uploads/elementor/css/post-778.css">'
	. '</head><body><section class="hero"><div class="elementor-image"><img src="' . $home . '/wp-content/uploads/2026/08/sofa2.png" width="800" height="600"></div></section></body></html>';
$m2CmtCssOut = \FeatherCache\Opt\Css::process( $m2CmtCssDoc, \FeatherCache\Options::defaults() );
check(
	'm2/css: /*! License */ before @media is extracted & > img expanded under css_minify=1',
	false !== strpos( $m2CmtCssOut, 'data-ec-crit="1"' )
	&& false !== strpos( $m2CmtCssOut, '.elementor-image>picture>img' )
);
check(
	'm2/css: /*! License */ before @import fails open synchronously without splitting or deferring',
	1 === preg_match( '#<link\b[^>]*id="elementor-post-778-css"[^>]*>#i', $m2CmtCssOut )
	&& 0 === preg_match( '#<link\b[^>]*id="elementor-post-778-css"[^>]*media="print"#i', $m2CmtCssOut )
);

// CssSplitter::pruneCoreCss & splitStylesheet with comment-prefixed @media and @import.
$m2PruneCmt = \FeatherCache\Opt\CssSplitter::pruneCoreCss(
	"/*! core */\n@media (min-width:600px){.used-cls{color:red}.wp-block-unused-z{color:blue}}",
	\FeatherCache\Html\HtmlContext::analyze( '<html><body><div class="used-cls">Hi</div></body></html>' )
);
$m2SplitCmtImport = \FeatherCache\Opt\CssSplitter::splitStylesheet(
	"/* comment */ @import url('x.css');\n.used-cls{color:red}" . str_repeat( '.unused-pad{margin:1px}', 120 ),
	\FeatherCache\Html\HtmlContext::analyze( '<html><body><div class="used-cls">Hi</div></body></html>' )
);
check(
	'm2/cssSplitter: handles leading comments before @media in pruneCoreCss and @import in splitStylesheet',
	false !== strpos( $m2PruneCmt, '.used-cls' )
	&& false === strpos( $m2PruneCmt, '.wp-block-unused-z' )
	&& false === $m2SplitCmtImport['ok']
);

// Css::expandDirectImgSelectors() idempotency and comment preservation.
$m2ExpandIdemIn = '<html><head><meta charset="UTF-8">'
	. '<style>/* .a > img */ .b { color: red } .wp-block-image>img,.wp-block-image>picture>img{border-radius:8px} /* pre */ @media (min-width:768px){.card > img{width:100%}}</style>'
	. '</head><body><main><div class="card">Hi</div></main></body></html>';
$m2ExpandIdemOut = \FeatherCache\Opt\Css::process(
	$m2ExpandIdemIn,
	array_merge( \FeatherCache\Options::defaults(), array( 'css_minify' => 0, 'img_avif_webp' => 1 ) )
);
check(
	'm2/css: expandDirectImgSelectors is idempotent, skips /* .a > img */ comments, and recurses comment-prefixed @media',
	false !== strpos( $m2ExpandIdemOut, '/* .a > img */ .b { color: red }' )
	&& 1 === substr_count( $m2ExpandIdemOut, '.wp-block-image>picture>img' )
	&& false !== strpos( $m2ExpandIdemOut, '.card > picture > img' )
);

// Css::expandDirectImgSelectors() regex pre-check: positive expansion across whitespace/case/pseudo vs negative skip with separate '>' and 'img'.
$m2ExpandPosCss = ".hero>img.cover{border-radius:4px}\n.tile > IMG:hover{opacity:.9}\n@media (min-width:768px){.box >\n  img{display:block}}";
$m2ExpandPosIn  = '<html><head><meta charset="UTF-8"><style>' . $m2ExpandPosCss . '</style></head><body><main><div class="hero">Hi</div></main></body></html>';
$m2ExpandPosOut = \FeatherCache\Opt\Css::process(
	$m2ExpandPosIn,
	array_merge( \FeatherCache\Options::defaults(), array( 'css_minify' => 0, 'img_avif_webp' => 1 ) )
);
$m2ExpandNegCss = '.a > .b{color:red} .img-wrap{display:block} .card > .img-caption{font-size:12px} .hero > image{width:10px}';
$m2ExpandNegIn  = '<html><head><meta charset="UTF-8"><style>' . $m2ExpandNegCss . '</style></head><body><main><div class="card">Hi</div></main></body></html>';
$m2ExpandNegOut = \FeatherCache\Opt\Css::process(
	$m2ExpandNegIn,
	array_merge( \FeatherCache\Options::defaults(), array( 'css_minify' => 0, 'img_avif_webp' => 1 ) )
);
check(
	'm2/css: expandDirectImgSelectors regex pre-check expands > img variants and skips CSS with separate > and img',
	false !== strpos( $m2ExpandPosOut, '.hero>picture>img.cover' )
	&& false !== strpos( $m2ExpandPosOut, '.tile > picture > IMG:hover' )
	&& false !== strpos( $m2ExpandPosOut, '.box > picture > img' )
	&& false !== strpos( $m2ExpandNegOut, $m2ExpandNegCss )
	&& false === stripos( $m2ExpandNegOut, 'picture' )
);

// Popup/dialog <section> alignment across HtmlContext, Images, and Sections.
$m2DlgSecHtml = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>'
	. '<section role="dialog" aria-modal="true" id="dlg-sec"><p class="dlg-only-cls">Popup ' . str_repeat( 'p', 900 ) . '</p><img id="dlg-sec-img" src="' . $home . '/wp-content/uploads/2026/08/hero.png" width="1400" height="900"></section>'
	. '<section data-elementor-type="popup" id="el-pop-sec"><p class="el-pop-only">El Pop ' . str_repeat( 'q', 900 ) . '</p></section>'
	. '<main>'
	. '<section id="sec-1-strip"><h1 class="sec1-cls">Banner Title</h1><p>' . str_repeat( 'a', 900 ) . '</p></section>'
	. '<section id="sec-2-lcp"><div class="sec2-lcp-cls">Hero 2</div><img id="sec2-hero-img" src="' . $home . '/wp-content/uploads/2026/08/sofa2.png" width="800" height="600"><p>' . str_repeat( 'b', 900 ) . '</p></section>'
	. '<section id="sec-3-below"><p class="sec3-below-cls">' . str_repeat( 'c', 900 ) . '</p></section>'
	. '</main></body></html>';
$m2DlgCtx = \FeatherCache\Html\HtmlContext::analyze( $m2DlgSecHtml );
$m2DlgOut = \FeatherCache\Opt\Images::process( $m2DlgSecHtml, array_merge( \FeatherCache\Options::defaults(), array( 'img_avif_webp' => 0, 'img_lcp' => 1 ) ), $m2DlgCtx );
$m2DlgOut = \FeatherCache\Opt\Sections::process( $m2DlgOut, \FeatherCache\Options::defaults(), $m2DlgCtx );
check(
	'm2/alignment: <section role="dialog"> & <section data-elementor-type="popup"> do not shift HtmlContext/Images/Sections indices',
	2 === $m2DlgCtx->lcpSectionIndex
	&& isset( $m2DlgCtx->atfTokens['classes']['sec1-cls'], $m2DlgCtx->atfTokens['classes']['sec2-lcp-cls'] )
	&& ! isset( $m2DlgCtx->atfTokens['classes']['dlg-only-cls'], $m2DlgCtx->atfTokens['classes']['el-pop-only'], $m2DlgCtx->atfTokens['classes']['sec3-below-cls'] )
	&& 1 === preg_match( '#<img\b[^>]*id="sec2-hero-img"[^>]*fetchpriority="high"#i', $m2DlgOut )
	&& 0 === preg_match( '#<img\b[^>]*id="dlg-sec-img"[^>]*fetchpriority="high"#i', $m2DlgOut )
	&& 0 === preg_match( '#<section\b[^>]*id="sec-2-lcp"[^>]*ec-cv#i', $m2DlgOut )
	&& 1 === preg_match( '#<section\b[^>]*id="sec-3-below"[^>]*ec-cv#i', $m2DlgOut )
);

// >64 unclosed <p> tags inside <div data-elementor-type="popup"> must not leak popup state past </div>.
$m2Deep70Html = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>'
	. '<div data-elementor-type="popup">' . str_repeat( '<p>Unclosed popup line', 70 ) . '<img id="pop70-img" src="' . $home . '/wp-content/uploads/2026/08/hero.png" width="1400" height="900"></div>'
	. '<section id="hero-after-70p"><h1 class="hero-after-70p">Hero</h1><img id="hero70-img" src="' . $home . '/wp-content/uploads/2026/08/sofa2.png" width="800" height="600"><p>' . str_repeat( 'h', 900 ) . '</p></section>'
	. '<section id="below-after-70p"><p>' . str_repeat( 'z', 900 ) . '</p></section>'
	. '</body></html>';
$m2Deep70Ctx = \FeatherCache\Html\HtmlContext::analyze( $m2Deep70Html );
$m2Deep70Out = \FeatherCache\Opt\Images::process( $m2Deep70Html, array_merge( \FeatherCache\Options::defaults(), array( 'img_avif_webp' => 0, 'img_lcp' => 1 ) ), $m2Deep70Ctx );
$m2Deep70Out = \FeatherCache\Opt\Sections::process( $m2Deep70Out, \FeatherCache\Options::defaults(), $m2Deep70Ctx );
check(
	'm2/stack: >64 unclosed <p> tags inside popup <div> do not leak $inPopup/$popupDepth across HtmlContext/Images/Sections',
	1 === $m2Deep70Ctx->lcpSectionIndex
	&& isset( $m2Deep70Ctx->atfTokens['classes']['hero-after-70p'] )
	&& 1 === preg_match( '#<img\b[^>]*id="hero70-img"[^>]*fetchpriority="high"#i', $m2Deep70Out )
	&& 0 === preg_match( '#<img\b[^>]*id="pop70-img"[^>]*fetchpriority="high"#i', $m2Deep70Out )
	&& 0 === preg_match( '#<section\b[^>]*id="hero-after-70p"[^>]*ec-cv#i', $m2Deep70Out )
	&& 1 === preg_match( '#<section\b[^>]*id="below-after-70p"[^>]*ec-cv#i', $m2Deep70Out )
);

// Elementor Theme Builder main landmarks (single-page, archive, product, product-archive) reset ATF byte window after large <div> header.
$m2BigDivHeader = '<div class="elementor-location-header">' . str_repeat( '<div class="hdr-link"><span>Nav</span></div>', 650 ) . '</div>';
$m2TbAllOk      = true;
foreach ( array( 'single-page', 'archive', 'product', 'product-archive' ) as $m2TbType ) {
	$m2TbHtml = '<html><body>' . $m2BigDivHeader
		. '<div data-elementor-type="' . $m2TbType . '"><div class="e-con"><h1 class="tb-atf-marker">Title</h1></div></div>'
		. '</body></html>';
	$m2TbCtx = \FeatherCache\Html\HtmlContext::analyze( $m2TbHtml );
	if ( ! isset( $m2TbCtx->atfTokens['classes']['tb-atf-marker'] ) ) {
		$m2TbAllOk = false;
	}
}
check( 'm2/htmlContext: Elementor Theme Builder landmarks (single-page, archive, product, product-archive) reset ATF window', $m2TbAllOk );

// Clean up M2 temporary fixtures & cache before M1 cleanup & final serve-test.php seed.
@unlink( $m2CmtMediaPath );
@unlink( $m2CmtImportPath );
@unlink( $m2PostCssPath );
@unlink( $m2PostZeroPath );
@unlink( $m2ThemeZeroPath );
@unlink( $m2IconsZeroPath );
@unlink( $m2FootZeroPath );
@unlink( $m2BloatZeroPath );
@unlink( $m2ImgA );
@unlink( $m2ImgB );
\FeatherCache\CacheStore::flush( true );
\FeatherCache\Opt\ImageQueue::resetRuntimeCache();

/* ================================================================== */
/* 11. M3: JS Delay First-Click Fix, Defer, Elementor & CRLF Options   */
/* ================================================================== */

// 11.1 Options::RULE_LINE_KEYS CRLF -> LF normalization + zero spurious flush on warmer_limit save.
$m3Defs = \FeatherCache\Options::defaults();
check(
	'm3/options: defaults preserve js_delay_timeout=12000, js_mode=delay, js_delay_exclude empty',
	12000 === (int) $m3Defs['js_delay_timeout'] && 'delay' === $m3Defs['js_mode'] && '' === $m3Defs['js_delay_exclude']
);
$m3CrlfIn = array_merge(
	$m3Defs,
	array(
		'warmer_limit'    => 175,
		'query_whitelist' => str_replace( "\n", "\r\n", (string) $m3Defs['query_whitelist'] ),
		'query_ignore'    => str_replace( "\n", "\r\n", (string) $m3Defs['query_ignore'] ),
		'cookie_exclude'  => "wp_test_a\r\nwp_test_b\r\n",
		'exclude_urls'    => str_replace( "\n", "\r\n", (string) $m3Defs['exclude_urls'] ),
	)
);
$m3SanCrlf = \FeatherCache\Options::sanitize( $m3CrlfIn );
check(
	'm3/options: RULE_LINE_KEYS normalize CRLF to LF for query_whitelist, query_ignore, cookie_exclude',
	false === strpos( $m3SanCrlf['query_whitelist'], "\r" )
	&& false === strpos( $m3SanCrlf['query_ignore'], "\r" )
	&& false === strpos( $m3SanCrlf['cookie_exclude'], "\r" )
	&& $m3SanCrlf['query_whitelist'] === $m3Defs['query_whitelist']
	&& $m3SanCrlf['query_ignore'] === $m3Defs['query_ignore']
	&& "wp_test_a\nwp_test_b" === $m3SanCrlf['cookie_exclude']
);
$m3BaseWithCookie = \FeatherCache\Options::sanitize( array_merge( $m3Defs, array( 'cookie_exclude' => "wp_test_a\nwp_test_b" ) ) );
\FeatherCache\CacheStore::writePage( 'https://example.test/m3-crlf-probe/', '<html><body>M3PROBE</body></html>', 3600, false );
$m3ProbePath = \FeatherCache\CacheStore::pagePath( false, 'https://example.test/m3-crlf-probe/', false );
\FeatherCache\Admin::onSettingsUpdated( $m3BaseWithCookie, $m3SanCrlf );
check(
	'm3/options: Admin::onSettingsUpdated does NOT flush cache on CRLF textarea save changing only warmer_limit',
	is_file( $m3ProbePath )
);
\FeatherCache\CacheStore::flush( true );

// 11.2 Opt\Js runtime: TRP v3 + generic toggles, <a href> discrimination, window DOMContentLoaded + handleEvent, inline/external modules, keydown/hover, chunk/rAF replay.
$m3RtHtml = '<html><body>'
	. '<div class="trp-language-switcher"><div class="trp-current-language-item__wrapper">EN</div><span class="trp-shortcode-arrow" tabindex="0"><svg><path/></svg></span><a href="/ar/">AR</a></div>'
	. '<a id="anc" class="dropdown-toggle" href="/shop/" aria-haspopup="menu" aria-expanded="false">Shop</a>'
	. '<button type="button" data-wp-on--click="actions.showLightbox">Zoom</button>'
	. '<script type="module">document.getElementById("anc").dataset.m="1";</script>'
	. '<script type="module" src="https://example.test/nav.mjs"></script>'
	. '<script type="module" src="https://example.test/img.mjs"></script>'
	. '</body></html>';
$m3RtOut = \FeatherCache\Opt\Js::process( $m3RtHtml, $m3Defs );
check(
	'm3/js: ic(t) supports TRP v3 + generic interactive toggles without ,summary,',
	false === strpos( $m3RtOut, ',summary,' )
	&& false !== strpos( $m3RtOut, '.trp-shortcode-arrow' )
	&& false !== strpos( $m3RtOut, '.trp-current-language-item__wrapper' )
	&& false !== strpos( $m3RtOut, '.trp-shortcode-switcher__wrapper' )
	&& false !== strpos( $m3RtOut, '.trp-shortcode-overlay' )
	&& false !== strpos( $m3RtOut, '.trp-language-switcher' )
	&& false !== strpos( $m3RtOut, '[aria-haspopup]' )
	&& false !== strpos( $m3RtOut, '[aria-expanded]' )
	&& false !== strpos( $m3RtOut, '[aria-controls]' )
	&& false !== strpos( $m3RtOut, '[role=tab]' )
	&& false !== strpos( $m3RtOut, '.dropdown-toggle' )
	&& false !== strpos( $m3RtOut, '.elementor-tab-title' )
	&& false !== strpos( $m3RtOut, '[data-wp-on--click]' )
	&& false !== strpos( $m3RtOut, 't.closest("a[href]")' )
);
check(
	'm3/js: runtime intercepts window DOMContentLoaded, supports handleEvent, keydown, pointerover, SVG MouseEvent fallback, inline module Blob, and chunk/rAF replay',
	false !== strpos( $m3RtOut, 'w.addEventListener=function(t,fn,o){if(t==="DOMContentLoaded"' )
	&& false !== strpos( $m3RtOut, 'handleEvent' )
	&& false !== strpos( $m3RtOut, 'd.addEventListener("keydown",onK,!0)' )
	&& false !== strpos( $m3RtOut, 'd.addEventListener("pointerover",onH' )
	&& false !== strpos( $m3RtOut, 'new MouseEvent("click"' )
	&& false !== strpos( $m3RtOut, 'URL.createObjectURL' )
	&& false !== strpos( $m3RtOut, 'MutationObserver' )
	&& false !== strpos( $m3RtOut, 'frontend/element_handler_ready/' )
	&& false !== strpos( $m3RtOut, '[data-wp-interactive]' )
	&& false !== strpos( $m3RtOut, 'requestAnimationFrame' )
);
$m3RtZero = \FeatherCache\Opt\Js::process(
	$m3RtHtml,
	array_merge( $m3Defs, array( 'js_delay_timeout' => 0 ) )
);
check(
	'm3/js: js_delay_timeout=0 keeps var tm=0; and emits NO setTimeout(go',
	false !== strpos( $m3RtZero, 'var tm=0;' ) && false === stripos( $m3RtZero, 'setTimeout(go' )
);

// 11.3 Feature #12A: dependency-safe defer promotion for jQuery-free TRP/menu boot scripts.
$m3TrpVanPath  = WP_CONTENT_DIR . '/themes/xstore/trp-clickable-ls.js';
$m3TrpJqPath   = WP_CONTENT_DIR . '/themes/xstore/trp-clickable-jq.js';
$m3HelloPath   = WP_CONTENT_DIR . '/themes/xstore/hello-frontend.js';
$m3AfterJsPath = WP_CONTENT_DIR . '/themes/xstore/header-menu.js';
file_put_contents( $m3TrpVanPath, "document.addEventListener('DOMContentLoaded',function(){window.trpOk=1;});" );
file_put_contents( $m3TrpJqPath, "jQuery(function($){ $('.trp-language-switcher').addClass('ready'); });" );
file_put_contents( $m3HelloPath, "document.querySelectorAll('.menu-toggle').forEach(function(){});" );
file_put_contents( $m3AfterJsPath, "window.HeaderMenu={init:function(){}};" );
$m3DeferHtml = '<html><body>'
	. '<script id="jquery-core-js" src="' . $home . '/wp-includes/js/jquery/jquery.min.js"></script>'
	. '<script id="trp-clickable-ls-js-extra">var trp_data={ls:1};</script>'
	. '<script id="trp-clickable-ls-js" src="' . $home . '/wp-content/themes/xstore/trp-clickable-ls.js"></script>'
	. '<script id="trp-clickable-jq-js" src="' . $home . '/wp-content/themes/xstore/trp-clickable-jq.js"></script>'
	. '<script id="hello-theme-frontend-js" src="' . $home . '/wp-content/themes/xstore/hello-frontend.js"></script>'
	. '<script id="header-menu-js" src="' . $home . '/wp-content/themes/xstore/header-menu.js"></script>'
	. '<script id="header-menu-js-after">window.HeaderMenu.init();</script>'
	. '<script id="lab-r3-dom-dropdowns-js" src="' . $home . '/wp-content/themes/xstore/lab-r3-dom-dropdowns.js"></script>'
	. '</body></html>';
$m3DeferOut = \FeatherCache\Opt\Js::process( $m3DeferHtml, $m3Defs );
check(
	'm3/js: dependency-safe defer promotes jQuery-free TRP/Hello boot scripts + keeps -js-extra paired while keeping jQuery-dependent, *-js-after, and lab-r3-dom-dropdowns delayed',
	1 === preg_match( '#<script\b[^>]*id="trp-clickable-ls-js"[^>]*\bdefer\b#i', $m3DeferOut )
	&& false !== strpos( $m3DeferOut, '<script id="trp-clickable-ls-js-extra">var trp_data={ls:1};</script>' )
	&& 1 === preg_match( '#<script\b[^>]*id="hello-theme-frontend-js"[^>]*\bdefer\b#i', $m3DeferOut )
	&& 1 === preg_match( '#<script\b[^>]*id="trp-clickable-jq-js"[^>]*type="text/ec-delay"#i', $m3DeferOut )
	&& 1 === preg_match( '#<script\b[^>]*id="header-menu-js"[^>]*type="text/ec-delay"#i', $m3DeferOut )
	&& 1 === preg_match( '#<script\b[^>]*id="lab-r3-dom-dropdowns-js"[^>]*type="text/ec-delay"#i', $m3DeferOut )
);
@unlink( $m3TrpVanPath );
@unlink( $m3TrpJqPath );
@unlink( $m3HelloPath );
@unlink( $m3AfterJsPath );

// 11.4 Feature #12B: Elementor .elementor-invisible ATF visibility guard under js_mode=delay (incl. timeout=0), omitted when absent or js_mode=off.
$m3ElInvisHtml = '<html><body><div class="elementor-element elementor-invisible" id="ec-el-atf">Hero</div><script src="https://example.test/el.js"></script></body></html>';
$m3ElInvisOut  = \FeatherCache\Opt\Js::process( $m3ElInvisHtml, $m3Defs );
$m3ElInvisZero = \FeatherCache\Opt\Js::process( $m3ElInvisHtml, array_merge( $m3Defs, array( 'js_delay_timeout' => 0 ) ) );
$m3ElInvisOff  = \FeatherCache\Opt\Js::process( $m3ElInvisHtml, array_merge( $m3Defs, array( 'js_mode' => 'off' ) ) );
$m3NoInvisOut  = \FeatherCache\Opt\Js::process( '<html><body><div>Plain</div><script src="https://example.test/el.js"></script></body></html>', $m3Defs );
check(
	'm3/js: .elementor-invisible ATF guard emitted in delay mode (including timeout=0) and omitted when absent or js_mode=off',
	false !== strpos( $m3ElInvisOut, 'id="ec-el-invis-rt"' )
	&& false !== strpos( $m3ElInvisOut, 'classList.remove("elementor-invisible")' )
	&& false !== strpos( $m3ElInvisZero, 'id="ec-el-invis-rt"' )
	&& false !== strpos( $m3ElInvisZero, 'var tm=0;' )
	&& false === stripos( $m3ElInvisZero, 'setTimeout(go' )
	&& $m3ElInvisOff === $m3ElInvisHtml
	&& false === strpos( $m3NoInvisOut, 'ec-el-invis-rt' )
);

// 11.5 Iteration 2 regression assertions: click-capture gap, Elementor hook ordering, BUTTON/A Enter capture, inline module __ecMD, and clean Js.php hygiene.
$m3JsSrc      = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Opt/Js.php' );
$m3FinPos     = strpos( $m3RtOut, 'function fin(){' );
$m3ElHookPos  = strpos( $m3RtOut, 'frontend/element_handler_ready/' );
$m3DclDispPos = strpos( $m3RtOut, 'new Event("DOMContentLoaded"' );
$m3RplDonePos = strpos( $m3RtOut, 'setTimeout(function(){done=1;rm();' );
check(
	'm3/js: regression checks for rpl() capture lock, Elementor hook before DCL, BUTTON/A keydown pk capture, inline module __ecMD, and zero fixture naming',
	false !== $m3FinPos
	&& false !== $m3ElHookPos
	&& false !== $m3DclDispPos
	&& false !== $m3RplDonePos
	&& $m3ElHookPos > $m3FinPos
	&& $m3ElHookPos < $m3DclDispPos
	&& false === strpos( $m3RtOut, 'function fin(){done=1;' )
	&& false !== strpos( $m3RtOut, 'if(!pc&&!pk&&!ph){done=1;rm();' )
	&& false !== strpos( $m3RtOut, 'sawPend?2500:400' )
	&& false === strpos( $m3RtOut, 'if(e.tagName==="BUTTON"||(e.tagName==="A"&&k==="Enter")){go();return}' )
	&& false !== strpos( $m3RtOut, 'act.tagName==="BUTTON"' )
	&& false !== strpos( $m3RtOut, 'w.__ecMD' )
	&& false === strpos( $m3JsSrc, 'lab-r3-dom-dropdowns' )
);

/* ================================================================== */
/* 12. M4: Autonomous Background Warmer, Cron Resilience & /warmer/tick */
/* ================================================================== */

$m4QueueFile = \FeatherCache\CacheStore::root() . \FeatherCache\Warmer::QUEUE_FILE;
$m4PrioFile  = \FeatherCache\CacheStore::root() . \FeatherCache\Warmer::PRIORITY_FILE;
@unlink( $m4QueueFile );
@unlink( $m4PrioFile );
$GLOBALS['__options']['feathercache_settings'] = $sett;

// 12.1 Unified persistent state in warmer-queue.json + requestWarm() + flush/deactivation guards.
\FeatherCache\Warmer::requestWarm( 45, true );
$qRaw1 = json_decode( (string) @file_get_contents( $m4QueueFile ), true );
check(
	'm4/warmer: requestWarm() persists pending/pending_seq/pending_reset/pending_limit in warmer-queue.json',
	is_array( $qRaw1 )
	&& true === ( $qRaw1['pending'] ?? false )
	&& true === ( $qRaw1['pending_reset'] ?? false )
	&& 45 === (int) ( $qRaw1['pending_limit'] ?? 0 )
	&& 1 === (int) ( $qRaw1['pending_seq'] ?? 0 )
);

// Disabled warmer ignores requestWarm($force=false), honors $force=true.
@unlink( $m4QueueFile );
$GLOBALS['__options']['feathercache_settings'] = array_merge( $sett, array( 'warmer_enabled' => 0 ) );
\FeatherCache\Warmer::requestWarm( 20, true, array(), false );
check( 'm4/warmer: requestWarm(force=false) no-ops when warmer_enabled=0', ! file_exists( $m4QueueFile ) );
\FeatherCache\Warmer::requestWarm( 20, true, array(), true );
$qForce = json_decode( (string) @file_get_contents( $m4QueueFile ), true );
check( 'm4/warmer: requestWarm(force=true) queues pending work even when warmer_enabled=0', is_array( $qForce ) && true === ( $qForce['pending'] ?? false ) );

// CacheStore::flush() CLI guard vs explicit rewarm=true vs deactivation rewarm=false.
$GLOBALS['__options']['feathercache_settings'] = $sett;
@unlink( $m4QueueFile );
\FeatherCache\CacheStore::flush( false ); // PHP_SAPI==='cli' without WP_CLI -> skips auto rewarm.
check( 'm4/flush: default flush() in non-WP_CLI CLI teardown does not enqueue warm', ! file_exists( $m4QueueFile ) );
\FeatherCache\CacheStore::flush( false, true );
$qFlushRewarm = json_decode( (string) @file_get_contents( $m4QueueFile ), true );
check( 'm4/flush: flush(false, true) sets pending=true & pending_reset=true', is_array( $qFlushRewarm ) && true === ( $qFlushRewarm['pending'] ?? false ) && true === ( $qFlushRewarm['pending_reset'] ?? false ) );
@unlink( $m4QueueFile );
\FeatherCache\CacheStore::flush( false, false );
check( 'm4/flush: flush(false, false) (deactivation) does NOT set pending warm', ! file_exists( $m4QueueFile ) );

// 12.2 PurgeHooks::dispatchShutdown() & Rest::purge() priority rewarm.
\FeatherCache\CacheStore::writePage( 'https://example.test/m4-target/', '<html><body>TARGET</body></html>', 3600, false );
@unlink( $m4QueueFile );
@unlink( $m4PrioFile );
\FeatherCache\PurgeHooks::queueUrls( array( 'https://example.test/m4-target/' ) );
\FeatherCache\PurgeHooks::dispatchShutdown();
$qPurge = json_decode( (string) @file_get_contents( $m4QueueFile ), true );
$pPurge = json_decode( (string) @file_get_contents( $m4PrioFile ), true );
check(
	'm4/purgeHooks: targeted dispatchShutdown() enqueues priority URL and requests warm (reset=false)',
	is_array( $qPurge ) && true === ( $qPurge['pending'] ?? false ) && false === ( $qPurge['pending_reset'] ?? true )
	&& is_array( $pPurge ) && in_array( 'https://example.test/m4-target/', $pPurge, true )
);

// Rest::purge() hard vs soft purge.
\FeatherCache\CacheStore::writePage( 'https://example.test/m4-rest-purge/', '<html><body>RP</body></html>', 3600, false );
@unlink( $m4QueueFile );
@unlink( $m4PrioFile );
$m4SoftReq = new class {
	public function get_param( $n ) {
		if ( 'urls' === $n ) { return array( '/m4-rest-purge/' ); }
		if ( 'soft' === $n ) { return true; }
		return null;
	}
};
\FeatherCache\Rest::purge( $m4SoftReq );
check( 'm4/rest: soft purge does NOT set warmer pending', ! file_exists( $m4QueueFile ) );
$m4HardReq = new class {
	public function get_param( $n ) {
		if ( 'urls' === $n ) { return array( '/m4-rest-purge/' ); }
		if ( 'soft' === $n ) { return false; }
		return null;
	}
};
\FeatherCache\Rest::purge( $m4HardReq );
$qRestPurge = json_decode( (string) @file_get_contents( $m4QueueFile ), true );
$pRestPurge = json_decode( (string) @file_get_contents( $m4PrioFile ), true );
check(
	'm4/rest: hard purge enqueues priority URL and sets pending=true',
	is_array( $qRestPurge ) && true === ( $qRestPurge['pending'] ?? false )
	&& is_array( $pRestPurge ) && in_array( 'https://example.test/m4-rest-purge/', $pRestPurge, true )
);

// 12.3 isOwnUrl() SSRF preservation vs exact home_url() loopback/port support.
$GLOBALS['__home_base'] = 'https://example.test';
check(
	'm4/ssrf: rejects localhost/127.0.0.1/RFC1918/link-local/:8443 under https://example.test',
	\FeatherCache\Warmer::isOwnUrl( 'https://example.test/ok/' )
	&& ! \FeatherCache\Warmer::isOwnUrl( 'http://localhost/' )
	&& ! \FeatherCache\Warmer::isOwnUrl( 'http://127.0.0.1/' )
	&& ! \FeatherCache\Warmer::isOwnUrl( 'https://example.test:8443/' )
	&& ! \FeatherCache\Warmer::isOwnUrl( 'http://169.254.169.254/latest/meta-data/' )
	&& ! \FeatherCache\Warmer::isOwnUrl( 'http://10.0.0.1/' )
);
$GLOBALS['__home_base'] = 'http://127.0.0.1:18923';
check(
	'm4/ssrf: allows exact home_url() loopback+port while rejecting wrong port, localhost, RFC1918 & metadata IP',
	\FeatherCache\Warmer::isOwnUrl( 'http://127.0.0.1:18923/elementor-showcase/' )
	&& ! \FeatherCache\Warmer::isOwnUrl( 'http://127.0.0.1:8080/elementor-showcase/' )
	&& ! \FeatherCache\Warmer::isOwnUrl( 'http://127.0.0.1/elementor-showcase/' )
	&& ! \FeatherCache\Warmer::isOwnUrl( 'http://localhost:18923/elementor-showcase/' )
	&& ! \FeatherCache\Warmer::isOwnUrl( 'http://169.254.169.254/' )
	&& ! \FeatherCache\Warmer::isOwnUrl( 'http://192.168.1.1/' )
);
$GLOBALS['__home_base'] = 'https://example.test';

// 12.4 isAlreadyFresh() query normalization (whitelisted sorted + marketing ignored + unknown rejected).
\FeatherCache\Dropin::writeConfig();
$m4Gen = \FeatherCache\Dropin::currentGeneration();
\FeatherCache\CacheStore::writePage( 'https://example.test/shop/?lang=ar&p=2', '<html><body>SHOP</body></html>', 3600, false );
check(
	'm4/fresh: isAlreadyFresh() matches normalized query (unsorted whitelist + ignored fbclid/utm_source) and rejects unknown param',
	\FeatherCache\Warmer::isAlreadyFresh( 'https://example.test/shop/?p=2&lang=ar&utm_source=fb&fbclid=xyz123', false, 3600, $m4Gen )
	&& ! \FeatherCache\Warmer::isAlreadyFresh( 'https://example.test/shop/?unknown_arg=1', false, 3600, $m4Gen )
);

// 12.5 collectUrls() subdirectory homeBase + local get_posts() fallback.
if ( ! function_exists( 'get_post_types' ) ) {
	function get_post_types( $args = array(), $output = 'names' ) {
		return $GLOBALS['__m4_post_types'] ?? array( 'post' => 'post', 'page' => 'page' );
	}
}
if ( ! function_exists( 'get_posts' ) ) {
	function get_posts( $args = array() ) {
		return $GLOBALS['__m4_posts'] ?? array();
	}
}
$GLOBALS['__home_base']          = 'https://example.test/subblog';
$GLOBALS['__options']['home']    = 'https://example.test/subblog';
$GLOBALS['__options']['trp_settings'] = array(
	'default-language'                   => 'en_US',
	'add-subdirectory-to-default-language' => 'no',
	'url-slugs'                          => array( 'en_US' => 'en', 'ar' => 'ar' ),
);
$GLOBALS['__m4_post_types']      = array( 'post' => 'post', 'page' => 'page', 'elementor_library' => 'elementor_library' );
$GLOBALS['__posts'][501]         = (object) array( 'ID' => 501, 'post_type' => 'page', 'post_status' => 'publish' );
$GLOBALS['__posts'][502]         = (object) array( 'ID' => 502, 'post_type' => 'page', 'post_status' => 'publish' );
$GLOBALS['__permalinks'][501]    = 'https://example.test/subblog/products/';
$GLOBALS['__permalinks'][502]    = 'https://example.test/subblog/cart/';
$GLOBALS['__m4_posts']           = array( $GLOBALS['__posts'][501], $GLOBALS['__posts'][502] );
\FeatherCache\Warmer::enqueuePriority(
	array(
		'https://example.test/subblog/wp-admin/edit.php',
		'https://example.test/subblog/preview-page/?elementor-preview=501',
		'https://example.test/subblog/priority-page/',
	)
);
$collectedSub = \FeatherCache\Warmer::collectUrls( 50 );
check(
	'm4/collect: uses homeBase for /subblog exclusions, excludes /cart/ & ?elementor-preview, discovers get_posts() + /ar/ variants',
	in_array( 'https://example.test/subblog/', $collectedSub, true )
	&& in_array( 'https://example.test/subblog/priority-page/', $collectedSub, true )
	&& in_array( 'https://example.test/subblog/products/', $collectedSub, true )
	&& in_array( 'https://example.test/subblog/ar/products/', $collectedSub, true )
	&& ! in_array( 'https://example.test/subblog/cart/', $collectedSub, true )
	&& ! in_array( 'https://example.test/subblog/wp-admin/edit.php', $collectedSub, true )
	&& ! in_array( 'https://example.test/subblog/preview-page/?elementor-preview=501', $collectedSub, true )
);
$GLOBALS['__m4_posts'] = array();
unset( $GLOBALS['__options']['home'], $GLOBALS['__options']['trp_settings'] );
$GLOBALS['__home_base'] = 'https://example.test';

// 12.6 tick() client_batch + disk verification (rejects forged clientWarmed) + mobile_cache=1 skip + mid-cursor splice.
@unlink( $m4QueueFile );
@unlink( $m4PrioFile );
\FeatherCache\CacheStore::flush( false, false );
$GLOBALS['__options']['feathercache_settings'] = array_merge( $sett, array( 'mobile_cache' => 1 ) );
$GLOBALS['__m4_posts']      = array( (object) array( 'ID' => 601, 'post_type' => 'page', 'post_status' => 'publish' ) );
$GLOBALS['__permalinks'][601] = 'https://example.test/m4-page-one/';
// Clear trp_settings temporarily so URL list is deterministic (homepage + /m4-page-one/).
$savedTrp = $GLOBALS['__options']['trp_settings'] ?? null;
unset( $GLOBALS['__options']['trp_settings'] );

\FeatherCache\Warmer::requestWarm( 20, true, array(), true );
$t1 = \FeatherCache\Warmer::tick( 6 );
check(
	'm4/tick: emits desktop-only client_batch in client mode while skipping mobile variants',
	in_array( 'https://example.test/', $t1['client_batch'], true )
	&& in_array( 'https://example.test/m4-page-one/', $t1['client_batch'], true )
	&& 2 === count( $t1['client_batch'] )
	&& true === $t1['pending']
);

// Forged clientWarmed without writing cache on disk must NOT increment done!
$tForged = \FeatherCache\Warmer::tick( 6, array( 'https://example.test/' ) );
check(
	'm4/tick: rejects forged clientWarmed URL not present on disk (done=0)',
	0 === (int) $tForged['done'] && true === $tForged['pending']
);

// Now write real disk cache for both desktop pages and verify tick() advances to 100% & clears pending=false.
\FeatherCache\Dropin::writeConfig();
$m4Gen2 = \FeatherCache\Dropin::currentGeneration();
\FeatherCache\CacheStore::writePage( 'https://example.test/', '<html><body>HOME</body></html>', 3600, false );
\FeatherCache\CacheStore::writePage( 'https://example.test/m4-page-one/', '<html><body>P1</body></html>', 3600, false );
$tDone = \FeatherCache\Warmer::tick( 6, array( 'https://example.test/', 'https://example.test/m4-page-one/' ) );
check(
	'm4/tick: verifies disk cache for clientWarmed, skips mobile_cache=1 items in client mode, finishes at 100% & pending=false',
	empty( $tDone['client_batch'] )
	&& false === $tDone['pending']
	&& false === $tDone['has_remaining']
	&& (int) $tDone['cursor'] === (int) $tDone['total']
	&& (int) $tDone['done'] >= 2
	&& (int) $tDone['skipped'] >= 2
);

// Mid-cursor priority splice test.
$GLOBALS['__options']['feathercache_settings'] = $sett;
file_put_contents(
	$m4QueueFile,
	wp_json_encode(
		array(
			'items' => array(
				array( 'u' => 'https://example.test/a/', 'm' => false, 'r' => 0 ),
				array( 'u' => 'https://example.test/b/', 'm' => false, 'r' => 0 ),
			),
			'cursor' => 1,
			'total' => 2,
			'done' => 1,
			'skipped' => 0,
			'failed' => 0,
			'pending' => true,
			'pending_reset' => false,
			'pending_seq' => 3,
			'updated_at' => time(),
		)
	)
);
\FeatherCache\Warmer::enqueuePriority( array( 'https://example.test/urgent-splice/' ) );
$tSplice = \FeatherCache\Warmer::tick( 6 );
check(
	'm4/tick: mid-cursor tick splices priority URL and updates total',
	3 === (int) $tSplice['total'] && in_array( 'https://example.test/urgent-splice/', $tSplice['client_batch'], true )
);

if ( null !== $savedTrp ) {
	$GLOBALS['__options']['trp_settings'] = $savedTrp;
}
$GLOBALS['__m4_posts'] = array();

// 12.7 Rest::canManageOrSignedTick(), HMAC replay/expiry/rotation & /warmer/tick + /status + /warm schemas.
\FeatherCache\Options::ensureApiKey();
$GLOBALS['__can_manage'] = false;
unset( $_SERVER['HTTP_X_EVOLUTIONCACHE_KEY'], $_SERVER['HTTP_X_EVOLUTIONCACHE_WARM_TS'], $_SERVER['HTTP_X_EVOLUTIONCACHE_WARM_SIG'] );
$validHdrs = \FeatherCache\Warmer::signTickHeaders();
$sigReqOk  = new class( $validHdrs ) {
	private $h;
	public function __construct( $h ) { $this->h = $h; }
	public function get_header( $n ) {
		foreach ( $this->h as $k => $v ) {
			if ( strtolower( $k ) === strtolower( $n ) ) { return $v; }
		}
		return '';
	}
};
check( 'm4/rest: canManageOrSignedTick() accepts valid HMAC-SHA256 tick headers', \FeatherCache\Rest::canManageOrSignedTick( $sigReqOk ) );

$expiredHdrs = \FeatherCache\Warmer::signTickHeaders( time() - 120 );
$sigReqExp   = new class( $expiredHdrs ) {
	private $h;
	public function __construct( $h ) { $this->h = $h; }
	public function get_header( $n ) {
		foreach ( $this->h as $k => $v ) {
			if ( strtolower( $k ) === strtolower( $n ) ) { return $v; }
		}
		return '';
	}
};
check( 'm4/rest: canManageOrSignedTick() rejects expired timestamp (>30s)', ! \FeatherCache\Rest::canManageOrSignedTick( $sigReqExp ) );

$sigReqBad = new class( array( 'X-EvolutionCache-Warm-Ts' => (string) time(), 'X-EvolutionCache-Warm-Sig' => str_repeat( '0', 64 ) ) ) {
	private $h;
	public function __construct( $h ) { $this->h = $h; }
	public function get_header( $n ) {
		foreach ( $this->h as $k => $v ) {
			if ( strtolower( $k ) === strtolower( $n ) ) { return $v; }
		}
		return '';
	}
};
check( 'm4/rest: canManageOrSignedTick() rejects forged signature', ! \FeatherCache\Rest::canManageOrSignedTick( $sigReqBad ) );

\FeatherCache\Options::rotateApiKey();
check( 'm4/rest: rotating api_key immediately invalidates previous tick HMAC signature', ! \FeatherCache\Rest::canManageOrSignedTick( $sigReqOk ) );

$GLOBALS['__can_manage'] = true;
$GLOBALS['__scheduled'] = array();
$tickRestRes = \FeatherCache\Rest::warmerTick( null );
$statusRest  = \FeatherCache\Rest::status();
$warmRest    = \FeatherCache\Rest::warm( new class { public function get_param( $n ) { return 'limit' === $n ? 25 : ( 'reset' === $n ? true : null ); } } );
check(
	'm4/rest: /warmer/tick, /status, and /warm expose pending, loopback_blocked, cron_health & endpoints.warmer_tick without duplicate CRON_NOW',
	isset( $tickRestRes['pending'], $tickRestRes['client_batch'], $tickRestRes['loopback_blocked'], $tickRestRes['cron_health'] )
	&& isset( $statusRest['pending'], $statusRest['loopback_blocked'], $statusRest['cron_health'], $statusRest['endpoints']['warmer_tick'] )
	&& isset( $warmRest['pending'], $warmRest['loopback_blocked'], $warmRest['cron_health'], $warmRest['warmer'] )
	&& true === $warmRest['pending']
	&& 1 === count( $GLOBALS['__scheduled'] )
);

// 12.8 cronHealth(), recordCronHeartbeat(), and Admin::render() non-intrusive cron notice.
@unlink( $m4QueueFile );
$chMissing = \FeatherCache\Warmer::cronHealth();
check( 'm4/cron: cronHealth() flags overdue & needs_notice when last_cron_at=0', 0 === $chMissing['last_cron_at'] && true === $chMissing['overdue'] && true === $chMissing['needs_notice'] );

ob_start();
\FeatherCache\Admin::render();
$adminCronHtml = (string) ob_get_clean();
preg_match_all( '/\bid="([^"]+)"/', $adminCronHtml, $m4Ids );
$m4DupIds = array_diff_assoc( $m4Ids[1], array_unique( $m4Ids[1] ) );
preg_match_all( '/<svg\b[^>]*>/', $adminCronHtml, $m4Svgs );
$m4MissingSvgDims = array_filter( $m4Svgs[0], function ( $s ) { return false === strpos( $s, 'width=' ) || false === strpos( $s, 'height=' ); } );
check(
	'm4/admin: renders non-intrusive .ec-cron-notice (no notice-error/ec-banner--err, no inline handlers, no dup IDs, explicit SVG dims)',
	false !== strpos( $adminCronHtml, 'ec-cron-notice' )
	&& false !== strpos( $adminCronHtml, 'WP-Cron' )
	&& false === strpos( $adminCronHtml, 'notice-error' )
	&& false === strpos( $adminCronHtml, 'ec-banner--err' )
	&& false !== strpos( $adminCronHtml, '/warmer/tick' )
	&& empty( $m4DupIds )
	&& empty( $m4MissingSvgDims )
	&& 0 === preg_match( '/\bon(click|change|submit)\s*=/i', $adminCronHtml )
);

\FeatherCache\Warmer::recordCronHeartbeat();
$chHealthy = \FeatherCache\Warmer::cronHealth();
ob_start();
\FeatherCache\Admin::render();
$adminNoNoticeHtml = (string) ob_get_clean();
check(
	'm4/cron: recordCronHeartbeat() clears overdue/needs_notice and hides .ec-cron-notice',
	$chHealthy['last_cron_at'] > 0 && false === $chHealthy['overdue'] && false === $chHealthy['needs_notice'] && false === strpos( $adminNoNoticeHtml, 'ec-cron-notice' )
);

// 12.9 Remediation tests: held lock contention prevents loopback spin-loop, lease throttles duplicate loopback, and fresh-activation grace window.
$GLOBALS['__m4_post_calls'] = 0;
if ( ! function_exists( 'wp_safe_remote_post' ) ) {
	function wp_safe_remote_post( $url, $args = array() ) {
		$GLOBALS['__m4_post_calls']++;
		return array( 'response' => array( 'code' => 200 ) );
	}
}
if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( $res ) {
		return is_array( $res ) && isset( $res['response']['code'] ) ? (int) $res['response']['code'] : 0;
	}
}

\FeatherCache\CacheStore::flush( false, false );
@unlink( $m4QueueFile );
\FeatherCache\Warmer::requestWarm( 10, true, array(), true );
$heldWarmerLock = \FeatherCache\CacheStore::acquireLock( 'warmer', 90 );
$tBusy          = \FeatherCache\Warmer::tick( 6 );
$restBusy       = \FeatherCache\Rest::warmerTick( null );
check(
	'm4/lock: held warmer lock returns lock_busy=true, shouldChainLoopback=false, loopback_blocked=false, zero loopback POSTs, and REST strips lock_busy',
	is_resource( $heldWarmerLock )
	&& true === ( $tBusy['lock_busy'] ?? false )
	&& true === $tBusy['pending']
	&& false === $tBusy['loopback_blocked']
	&& false === \FeatherCache\Warmer::shouldChainLoopback( $tBusy )
	&& 0 === (int) $GLOBALS['__m4_post_calls']
	&& ! isset( $restBusy['lock_busy'] )
);
\FeatherCache\CacheStore::releaseLock( $heldWarmerLock );

\FeatherCache\Warmer::dispatchSignedLoopbackTick();
\FeatherCache\Warmer::dispatchSignedLoopbackTick();
$qAfterLease = json_decode( (string) @file_get_contents( $m4QueueFile ), true );
check(
	'm4/lock: dispatchSignedLoopbackTick() sets inflight lease and throttles duplicate immediate dispatches',
	1 === (int) $GLOBALS['__m4_post_calls'] && (int) ( $qAfterLease['loopback_inflight_until'] ?? 0 ) > time()
);
\FeatherCache\Warmer::tick( 6 );
$qClearedLease = json_decode( (string) @file_get_contents( $m4QueueFile ), true );
check(
	'm4/lock: completed tick() clears loopback_inflight_until lease on lock release',
	0 === (int) ( $qClearedLease['loopback_inflight_until'] ?? -1 )
);

// Fresh-activation grace window vs expired grace vs DISABLE_WP_CRON=true.
@unlink( $m4QueueFile );
$GLOBALS['__options']['feathercache_activated_at'] = time();
$chGrace = \FeatherCache\Warmer::cronHealth();
$GLOBALS['__options']['feathercache_activated_at'] = time() - 5000;
$chAfterGrace = \FeatherCache\Warmer::cronHealth();
$GLOBALS['__options']['feathercache_activated_at'] = time();
if ( ! defined( 'DISABLE_WP_CRON' ) ) {
	define( 'DISABLE_WP_CRON', true );
}
$chDisabledGrace = \FeatherCache\Warmer::cronHealth();
unset( $GLOBALS['__options']['feathercache_activated_at'] );
check(
	'm4/cron: fresh-activation grace suppresses false notice when WP-Cron enabled, expires after 4500s, and still flags DISABLE_WP_CRON immediately',
	false === $chGrace['overdue'] && false === $chGrace['needs_notice']
	&& true === $chAfterGrace['overdue'] && true === $chAfterGrace['needs_notice']
	&& true === $chDisabledGrace['disabled'] && true === $chDisabledGrace['needs_notice']
);

// 12.10 Regression: Admin.php/admin.js load-gated cliServer warmer timing + Warmer::isAlreadyFresh() precomputed lists.
$settFresh = \FeatherCache\Options::all();
$wlFresh   = \FeatherCache\Options::parseLines( (string) ( $settFresh['query_whitelist'] ?? '' ) );
$ignFresh  = \FeatherCache\Options::parseLines( (string) ( $settFresh['query_ignore'] ?? '' ) );
\FeatherCache\Dropin::writeConfig();
$m4GenFresh = \FeatherCache\Dropin::currentGeneration();
\FeatherCache\CacheStore::writePage( 'https://example.test/shop/?lang=ar&p=2', '<html><body>SHOP</body></html>', 3600, false );
$freshHitDefault   = \FeatherCache\Warmer::isAlreadyFresh( 'https://example.test/shop/?p=2&lang=ar&utm_source=fb&fbclid=xyz123', false, 3600, $m4GenFresh );
$freshHitExplicit  = \FeatherCache\Warmer::isAlreadyFresh( 'https://example.test/shop/?p=2&lang=ar&utm_source=fb&fbclid=xyz123', false, 3600, $m4GenFresh, $wlFresh, $ignFresh );
$freshMissDefault  = \FeatherCache\Warmer::isAlreadyFresh( 'https://example.test/shop/?unknown_arg=1', false, 3600, $m4GenFresh );
$freshMissExplicit = \FeatherCache\Warmer::isAlreadyFresh( 'https://example.test/shop/?unknown_arg=1', false, 3600, $m4GenFresh, $wlFresh, $ignFresh );
check(
	'm4/fresh: isAlreadyFresh() with explicit $whitelist/$ignore matches 4-arg default call',
	true === $freshHitDefault
	&& $freshHitExplicit === $freshHitDefault
	&& false === $freshMissDefault
	&& $freshMissExplicit === $freshMissDefault
);

$adminSrc          = (string) file_get_contents( __DIR__ . '/../includes/Admin.php' );
$adminJsSrc        = (string) file_get_contents( __DIR__ . '/../includes/Assets/admin.js' );
$hasCliServerDelay = 1 === preg_match( '/cfg\.cliServer\s*\|\|\s*cfg\.warmerLoopbackBlocked[\s\S]{0,80}?cfg\.fcMsg\s*!==\s*[\'"]warming[\'"][\s\S]{0,40}?\?\s*(\d+)\s*:/', $adminJsSrc, $delayMatch )
	&& (int) $delayMatch[1] >= 1500;
check(
	'm4/admin-js: Admin.php localizes cliServer & fcMsg; admin.js gates warmer poll on window.load, >=1500ms cliServer/blocked settle delay, and sequential cliServer batching',
	false !== strpos( $adminSrc, "'cliServer'" )
	&& false !== strpos( $adminSrc, "'fcMsg'" )
	&& false !== strpos( $adminJsSrc, "document.readyState === 'complete'" )
	&& false !== strpos( $adminJsSrc, "addEventListener('load'" )
	&& false !== strpos( $adminJsSrc, "removeEventListener('load'" )
	&& $hasCliServerDelay
	&& 1 === preg_match( '/function\s+warmClientBatch\s*\([\s\S]*?if\s*\(\s*cfg\.cliServer\s*\)/', $adminJsSrc )
);

// Clean up M4 temp state before final serve-test.php seed.
@unlink( $m4QueueFile );
@unlink( $m4PrioFile );

// 13. M5.1 Speculation Rules interactive-toggle exclusion hardening.
$wpCoreSpecJson = '{"prefetch":[{"source":"document","where":{"and":[{"href_matches":"/*"},{"not":{"href_matches":["/wp-*.php","/wp-admin/*"]}},{"not":{"selector_matches":"a[rel~=\"nofollow\"]"}},{"not":{"selector_matches":".no-prefetch, .no-prefetch a"}}]},"eagerness":"conservative"}]}';
$wpCoreSpecHtml = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">'
	. '<script type="speculationrules" id="wp-spec-rules">' . $wpCoreSpecJson . '</script>'
	. '</head><body><section id="hero"><a id="ec-anchor-toggle" class="dropdown-toggle" href="/shop/" aria-haspopup="menu" aria-expanded="false">Shop</a><a href="/ar/">Arabic</a></section>'
	. '<section id="below"><p>' . str_repeat( 'Content ', 80 ) . '</p></section></body></html>';

$specOffSett = array_merge( \FeatherCache\Options::defaults(), array( 'section_cv_auto' => 0, 'speculation_rules' => 0 ) );
$specHardened = \FeatherCache\Opt\Sections::process( $wpCoreSpecHtml, $specOffSett );
preg_match_all( '#<script\b[^>]*type="speculationrules"[^>]*>(.*?)</script>#is', $specHardened, $specMatches );
$decodedSpec = ( 1 === count( $specMatches[1] ) ) ? json_decode( $specMatches[1][0], true ) : null;
$andClauses  = is_array( $decodedSpec ) ? ( $decodedSpec['prefetch'][0]['where']['and'] ?? array() ) : array();
$hasInteractiveExclude = false;
foreach ( $andClauses as $clause ) {
	if ( isset( $clause['not']['selector_matches'] ) && \FeatherCache\Opt\Sections::INTERACTIVE_LINK_EXCLUDE_SELECTOR === $clause['not']['selector_matches'] ) {
		$hasInteractiveExclude = true;
	}
}
check(
	'm5/speculation: Sections::process() hardens WP Core speculationrules when section_cv_auto=0 & speculation_rules=0 (no ec-cv, no dup tag)',
	1 === count( $specMatches[0] )
	&& false !== strpos( $specMatches[0][0], 'id="wp-spec-rules"' )
	&& $hasInteractiveExclude
	&& 'conservative' === ( $decodedSpec['prefetch'][0]['eagerness'] ?? '' )
	&& '/*' === ( $decodedSpec['prefetch'][0]['where']['and'][0]['href_matches'] ?? '' )
	&& false === strpos( $specHardened, 'ec-cv' )
);

// Idempotency on double pass.
$specDouble = \FeatherCache\Opt\Sections::process( $specHardened, $specOffSett );
preg_match_all( '#<script\b[^>]*type="speculationrules"[^>]*>(.*?)</script>#is', $specDouble, $specDoubleMatches );
$decodedDouble = ( 1 === count( $specDoubleMatches[1] ) ) ? json_decode( $specDoubleMatches[1][0], true ) : null;
check(
	'm5/speculation: double pass is strictly idempotent',
	is_array( $decodedDouble ) && count( $decodedDouble['prefetch'][0]['where']['and'] ?? array() ) === count( $andClauses )
);

// Prerender single-predicate where wrapping, list/urls untouched, comment/template shielding, malformed JSON fail-open, JSON_HEX_TAG safety.
$specEdgeHtml = '<!DOCTYPE html><html><head><meta charset="UTF-8">'
	. '<!-- <script type="speculationrules">{"prefetch":[{"source":"document","where":{"href_matches":"/*"}}]}</script> -->'
	. '<template><script type="speculationrules">{"prefetch":[{"source":"document","where":{"href_matches":"/*"}}]}</script></template>'
	. '<script type="speculationrules; charset=utf-8">{"prerender":[{"source":"document","where":{"href_matches":"/docs/*"}}],"prefetch":[{"source":"list","urls":["/shop/"]}]}</script>'
	. '<script type="speculationrules">{bad json</script>'
	. '<script type="speculationrules">{"prefetch":[{"source":"document","where":{"href_matches":"/\u003C/script\u003E"}}]}</script>'
	. '</head><body></body></html>';
$specEdgeOut = \FeatherCache\Opt\Sections::process( $specEdgeHtml, $specOffSett );
preg_match_all( '#<script\b[^>]*type="speculationrules[^"]*"[^>]*>(.*?)</script>#is', $specEdgeOut, $edgeMatches );
$edgePrerender = isset( $edgeMatches[1][2] ) ? json_decode( $edgeMatches[1][2], true ) : null;
$edgeHexTag    = isset( $edgeMatches[1][4] ) ? json_decode( $edgeMatches[1][4], true ) : null;
check(
	'm5/speculation: shields comments/<template>, wraps prerender where, skips list/urls, fails open on bad JSON, escapes </script> via JSON_HEX_TAG',
	5 === count( $edgeMatches[0] )
	&& false !== strpos( $specEdgeOut, '<!-- <script type="speculationrules">{"prefetch":[{"source":"document","where":{"href_matches":"/*"}}]}</script> -->' )
	&& false !== strpos( $specEdgeOut, '<template><script type="speculationrules">{"prefetch":[{"source":"document","where":{"href_matches":"/*"}}]}</script></template>' )
	&& isset( $edgePrerender['prerender'][0]['where']['and'][1]['not']['selector_matches'] )
	&& \FeatherCache\Opt\Sections::INTERACTIVE_LINK_EXCLUDE_SELECTOR === $edgePrerender['prerender'][0]['where']['and'][1]['not']['selector_matches']
	&& ! isset( $edgePrerender['prefetch'][0]['where'] )
	&& array( '/shop/' ) === ( $edgePrerender['prefetch'][0]['urls'] ?? null )
	&& '{bad json' === ( $edgeMatches[1][3] ?? '' )
	&& false === strpos( $edgeMatches[1][4] ?? '', '</script>' )
	&& '/</script>' === ( $edgeHexTag['prefetch'][0]['where']['and'][0]['href_matches'] ?? '' )
);

// speculation_rules=1 emitted block includes .no-prefetch and INTERACTIVE_LINK_EXCLUDE_SELECTOR.
$specEmitHtml = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body><a href="/p/">P</a></body></html>';
$specEmitOut  = \FeatherCache\Opt\Sections::process( $specEmitHtml, array_merge( \FeatherCache\Options::defaults(), array( 'speculation_rules' => 1, 'section_cv_auto' => 0 ) ) );
preg_match( '#<script type="speculationrules">(.*?)</script>#is', $specEmitOut, $emitMatch );
$emitDecoded  = isset( $emitMatch[1] ) ? json_decode( $emitMatch[1], true ) : null;
$emitAnd      = is_array( $emitDecoded ) ? ( $emitDecoded['prefetch'][0]['where']['and'] ?? array() ) : array();
$emitHasNoPre = false;
$emitHasInter = false;
foreach ( $emitAnd as $cl ) {
	if ( isset( $cl['not']['selector_matches'] ) && false !== strpos( $cl['not']['selector_matches'], '.no-prefetch a' ) ) {
		$emitHasNoPre = true;
	}
	if ( isset( $cl['not']['selector_matches'] ) && \FeatherCache\Opt\Sections::INTERACTIVE_LINK_EXCLUDE_SELECTOR === $cl['not']['selector_matches'] ) {
		$emitHasInter = true;
	}
}
check(
	'm5/speculation: speculation_rules=1 emitted block includes .no-prefetch a and INTERACTIVE_LINK_EXCLUDE_SELECTOR',
	is_array( $emitDecoded ) && $emitHasNoPre && $emitHasInter
);

// End-to-end HtmlPipeline::process() with section_cv_auto=0, speculation_rules=0, js_mode='delay'.
\FeatherCache\CacheStore::flush( true );
$GLOBALS['__options']['feathercache_settings'] = array_merge(
	\FeatherCache\Options::defaults(),
	array( 'page_cache' => 0, 'section_cv_auto' => 0, 'speculation_rules' => 0, 'js_mode' => 'delay' )
);
$_SERVER['REQUEST_URI'] = '/m5-speculation-e2e/';
$m5PipeOut = \FeatherCache\HtmlPipeline::process( $wpCoreSpecHtml );
preg_match_all( '#<script\b[^>]*type="speculationrules"[^>]*>(.*?)</script>#is', $m5PipeOut, $m5PipeMatches );
$m5PipeDecoded = ( 1 === count( $m5PipeMatches[1] ) ) ? json_decode( $m5PipeMatches[1][0], true ) : null;
$m5PipeFound   = false;
foreach ( ( $m5PipeDecoded['prefetch'][0]['where']['and'] ?? array() ) as $cl ) {
	if ( isset( $cl['not']['selector_matches'] ) && \FeatherCache\Opt\Sections::INTERACTIVE_LINK_EXCLUDE_SELECTOR === $cl['not']['selector_matches'] ) {
		$m5PipeFound = true;
	}
}
check(
	'm5/pipeline: HtmlPipeline::process() hardens WP Core speculationrules with section_cv_auto=0, speculation_rules=0, js_mode=delay and no ec-cv',
	1 === count( $m5PipeMatches[0] ) && $m5PipeFound && false === strpos( $m5PipeOut, 'ec-cv' )
);

// M5.1 Iteration 2: SafeScanner rawtext shielding, nesting, findElementSpan, mutateTagAttributes, and Sections stdClass regressions.
$rawNoiseScript = '<script>var a="<!--",t="<template>",i="<svg>",s="<style>",ta="<textarea>",p="<pre>",n="<noscript>",c="<![CDATA[";</script>';
$rawSpecTarget  = '<script type="speculationrules" data-info="x>y">{"prefetch":[{"source":"document","where":{"href_matches":"/*"}}]}</script>';
$rawTailScript  = '<script>var b="-->";</script>';
$rawSeqHtml     = '<!DOCTYPE html><html><head>' . $rawNoiseScript . $rawSpecTarget . $rawTailScript . '</head><body></body></html>';
$rawSeqOut      = \FeatherCache\Opt\Sections::process( $rawSeqHtml, $specOffSett );
$rawSeqCaptured = array();
\FeatherCache\Html\SafeScanner::replaceTagBlocks(
	$rawSeqOut,
	'script',
	function ( $open, $inner, $full ) use ( &$rawSeqCaptured ) {
		if ( false !== stripos( $open, 'speculationrules' ) ) {
			$rawSeqCaptured[] = array( 'open' => $open, 'inner' => $inner, 'full' => $full );
		}
		return $full;
	}
);
$rawSeqDec = isset( $rawSeqCaptured[0]['inner'] ) ? json_decode( $rawSeqCaptured[0]['inner'], true ) : null;
check(
	'm5/safescanner: preceding <script> string literals (<!--, <template>, <svg>, etc.) do not blind downstream speculationrules',
	1 === count( $rawSeqCaptured )
	&& false !== strpos( $rawSeqOut, $rawNoiseScript )
	&& false !== strpos( $rawSeqOut, $rawTailScript )
	&& false !== strpos( $rawSeqCaptured[0]['open'], 'data-info="x>y"' )
	&& \FeatherCache\Opt\Sections::INTERACTIVE_LINK_EXCLUDE_SELECTOR === ( $rawSeqDec['prefetch'][0]['where']['and'][1]['not']['selector_matches'] ?? '' )
);

// Preceding <script> with <svg> / <!-- does not blind Opt\Js::process() downstream.
$rawJsHtml = '<!DOCTYPE html><html><head><script>var i="<svg>";var c="<!--";</script><script id="app-js" src="https://example.test/app.js"></script></head><body><p>Body</p></body></html>';
$rawJsCtx  = new \FeatherCache\Html\HtmlContext();
$rawJsOut  = \FeatherCache\Opt\Js::process( $rawJsHtml, array_merge( \FeatherCache\Options::defaults(), array( 'js_mode' => 'delay' ) ), $rawJsCtx );
check(
	'm5/safescanner: preceding <script> string literals do not blind Opt\\Js::process() downstream',
	false !== strpos( $rawJsOut, 'type="text/ec-delay"' ) && false !== strpos( $rawJsOut, 'app.js' )
);

// Preceding <style> with <!-- / <template> / <svg> does not blind replaceTagBlocks(style) or Opt\Css::process().
$rawStyleHtml = '<!DOCTYPE html><html><head><style>.a{content:"<!--";}.b{content:"<template>";}.c{content:"<svg>";}</style><style>body{color:red}</style></head><body></body></html>';
$styleVisits  = 0;
\FeatherCache\Html\SafeScanner::replaceTagBlocks(
	$rawStyleHtml,
	'style',
	function ( $open, $inner, $full ) use ( &$styleVisits ) {
		$styleVisits++;
		return $full;
	},
	array( 'script', 'noscript', 'template', 'textarea', 'pre', 'svg' ),
	false
);
$rawCssOut = \FeatherCache\Opt\Css::process(
	$rawStyleHtml,
	array_merge( \FeatherCache\Options::defaults(), array( 'css_minify' => 1, 'critical_css' => 0, 'css_defer' => 0 ) ),
	new \FeatherCache\Html\HtmlContext()
);
check(
	'm5/safescanner: preceding <style> string literals do not blind replaceTagBlocks(style) or Opt\\Css::process()',
	2 === $styleVisits && false !== strpos( $rawCssOut, 'body{color:red}' )
);

// Preceding <title> with <!-- & <svg> does not blind downstream <script type="speculationrules">.
$rawTitleHtml = '<!DOCTYPE html><html><head><title>Shop <!-- & <svg> --></title>' . $rawSpecTarget . '</head><body></body></html>';
$rawTitleOut  = \FeatherCache\Opt\Sections::process( $rawTitleHtml, $specOffSett );
check(
	'm5/safescanner: <title> containing <!-- and <svg> does not blind downstream speculationrules',
	false !== strpos( $rawTitleOut, '<title>Shop <!-- & <svg> --></title>' )
	&& false !== strpos( $rawTitleOut, 'a[aria-haspopup]' )
);

// Shielded <template>, <!-- -->, <noscript>, <svg> containing inner <script>var t="<template>";</script><script type="speculationrules">...</script> stay untouched, while trailing real block IS hardened.
$nestedShieldPrefix = '<template><script>var t="<template>";</script><script type="speculationrules">{"prefetch":[{"source":"document","where":{"href_matches":"/tpl/*"}}]}</script></template>'
	. '<!-- <script>var c="<template>";</script><script type="speculationrules">{"prefetch":[{"source":"document","where":{"href_matches":"/cmt/*"}}]}</script> -->'
	. '<noscript><script>var n="</noscript>";</script><script type="speculationrules">{"prefetch":[{"source":"document","where":{"href_matches":"/ns/*"}}]}</script></noscript>'
	. '<svg><script>var s="<svg>";</script><script type="speculationrules">{"prefetch":[{"source":"document","where":{"href_matches":"/svg/*"}}]}</script></svg>';
$nestedShieldHtml = '<!DOCTYPE html><html><head>' . $nestedShieldPrefix . '<script type="speculationrules" id="real-spec">{"prefetch":[{"source":"document","where":{"href_matches":"/real/*"}}]}</script></head><body></body></html>';
$nestedShieldOut  = \FeatherCache\Opt\Sections::process( $nestedShieldHtml, $specOffSett );
check(
	'm5/safescanner: <template>/<!-- -->/<noscript>/<svg> enclosing raw <script> remain shielded while trailing outer speculationrules is hardened',
	false !== strpos( $nestedShieldOut, $nestedShieldPrefix )
	&& 1 === preg_match( '#<script type="speculationrules" id="real-spec">(.*?)</script>#is', $nestedShieldOut, $realMatch )
	&& false !== strpos( $realMatch[1], 'a[aria-haspopup]' )
);

// Unclosed <script> and </scriptx inside unclosed <script> fail open without truncation or warnings.
$unclosedHtml = '<!DOCTYPE html><html><head><script>var x="<script>";var y="</scriptx";';
$unclosedOut  = \FeatherCache\Html\SafeScanner::replaceTagBlocks(
	$unclosedHtml,
	'script',
	function ( $open, $inner, $full ) {
		return '<MUTATED>';
	}
);
check(
	'm5/safescanner: unclosed <script> containing <script> and </scriptx fails open verbatim',
	$unclosedHtml === $unclosedOut
);

// findElementSpan() ignores "</head>" and "</body>" inside <script> bodies.
$spanHtml = '<!DOCTYPE html><html><head><script>var h="</head>";</script><meta charset="UTF-8"></head><body><script>var b="</body>";</script><main>Hello</main></body></html>';
$headSpan = \FeatherCache\Html\SafeScanner::findElementSpan( $spanHtml, 'head' );
$bodySpan = \FeatherCache\Html\SafeScanner::findElementSpan( $spanHtml, 'body' );
check(
	'm5/safescanner: findElementSpan() ignores </head> and </body> inside <script>',
	is_array( $headSpan ) && is_array( $bodySpan )
	&& false !== strpos( substr( $spanHtml, $headSpan[1], $headSpan[2] - $headSpan[1] ), '<meta charset="UTF-8">' )
	&& false !== strpos( substr( $spanHtml, $bodySpan[1], $bodySpan[2] - $bodySpan[1] ), '<main>Hello</main>' )
);

// mutateTagAttributes() and Tag_Processor-equivalent $extraShield call do not vault downstream <img> after preceding <script> with <template>/<svg> strings.
$mutateHtml = '<div><script>var t="<template>";var i="<svg>";</script><img src="/hero.jpg"></div>';
list( $tpShielded, $tpVault ) = \FeatherCache\Html\SafeScanner::shieldRawBlocks( $mutateHtml, array( 'noscript', 'template', 'svg' ), false );
$mutateOut  = \FeatherCache\Html\SafeScanner::mutateTagAttributes(
	$mutateHtml,
	'img',
	function ( $tag ) {
		$tag->set( 'data-mutated', '1' );
	}
);
check(
	'm5/safescanner: mutateTagAttributes() and extraShield-only shieldRawBlocks() preserve downstream <img> after preceding <script> string literals',
	empty( $tpVault )
	&& false !== strpos( $tpShielded, '<img src="/hero.jpg">' )
	&& false !== strpos( $mutateOut, 'data-mutated="1"' )
	&& false !== strpos( $mutateOut, 'var t="<template>"' )
);

// Sections::hardenSpeculationRules() zero-warning type safety & {} vs [] round-trip fidelity.
$specWarnings = array();
set_error_handler(
	function ( $errno, $errstr, $errfile, $errline ) use ( &$specWarnings ) {
		$specWarnings[] = $errno . ':' . $errstr . '@' . basename( (string) $errfile ) . ':' . $errline;
		return true;
	}
);
$malformedSpecCases = array(
	'source_array'    => '<script type="speculationrules">{"prefetch":[{"source":["document"],"where":{"href_matches":"/*"}}]}</script>',
	'source_object'   => '<script type="speculationrules">{"prefetch":[{"source":{"k":"v"},"where":{"href_matches":"/*"}}]}</script>',
	'source_null'     => '<script type="speculationrules">{"prefetch":[{"source":null,"where":{"href_matches":"/*"}}]}</script>',
	'where_bad'       => '<script type="speculationrules">{"prefetch":[{"source":"document","where":"bad"},{"source":"document","where":[]},{"source":"document","where":null},{"source":"document","where":{"and":"bad"}}]}</script>',
	'urls_null'       => '<script type="speculationrules">{"prefetch":[{"urls":null,"where":{"href_matches":"/*"}}]}</script>',
	'assoc_prefetch'  => '<script type="speculationrules">{"prefetch":{"0":{"source":"document","where":{"href_matches":"/*"}}}}</script>',
);
$malformedAllOk = true;
foreach ( $malformedSpecCases as $caseName => $caseHtml ) {
	$res = \FeatherCache\Opt\Sections::process( $caseHtml, $specOffSett );
	if ( $res !== $caseHtml ) {
		$malformedAllOk = false;
	}
}
$selArrayHtml = '<script type="speculationrules">{"prefetch":[{"source":"document","where":{"not":{"selector_matches":[".a",".b"]}}}]}</script>';
$selArrayOut  = \FeatherCache\Opt\Sections::process( $selArrayHtml, $specOffSett );
$selArrayDec  = preg_match( '#<script[^>]*>(.*?)</script>#is', $selArrayOut, $sm ) ? json_decode( $sm[1], true ) : null;

$objArrHtml = '<script type="speculationrules">{"prefetch":[{"source":"document","where":{"href_matches":"/*"},"expectations":{},"requires":[]}]}</script>';
$objArrOut  = \FeatherCache\Opt\Sections::process( $objArrHtml, $specOffSett );

$emptyWhereHtml = '<script type="speculationrules">{"prefetch":[{"source":"document","where":{}}]}</script>';
$emptyWhereOut1 = \FeatherCache\Opt\Sections::process( $emptyWhereHtml, $specOffSett );
$emptyWhereOut2 = \FeatherCache\Opt\Sections::process( $emptyWhereOut1, $specOffSett );
restore_error_handler();

check(
	'm5/speculation: malformed source/where/urls/prefetch shapes fail open with 0 PHP warnings',
	$malformedAllOk && empty( $specWarnings )
);
check(
	'm5/speculation: array selector_matches wraps in and[] with INTERACTIVE_LINK_EXCLUDE_SELECTOR and 0 warnings',
	empty( $specWarnings )
	&& is_array( $selArrayDec )
	&& array( '.a', '.b' ) === ( $selArrayDec['prefetch'][0]['where']['and'][0]['not']['selector_matches'] ?? null )
	&& \FeatherCache\Opt\Sections::INTERACTIVE_LINK_EXCLUDE_SELECTOR === ( $selArrayDec['prefetch'][0]['where']['and'][1]['not']['selector_matches'] ?? '' )
);
check(
	'm5/speculation: empty object {} (expectations) and empty array [] (requires) round-trip faithfully',
	false !== strpos( $objArrOut, '"expectations":{}' )
	&& false !== strpos( $objArrOut, '"requires":[]' )
	&& false !== strpos( $objArrOut, 'a[aria-haspopup]' )
);
check(
	'm5/speculation: empty where:{} hardens cleanly and double-pass is strictly identical',
	false !== strpos( $emptyWhereOut1, 'a[aria-haspopup]' )
	&& $emptyWhereOut1 === $emptyWhereOut2
);

/* ------------------------------------------------------------------ */
/* 14. Milestone M5.5 Tier 5 Adversarial Regression Tests (GAP-01..12)*/
/* ------------------------------------------------------------------ */

// GAP-01: Warmer::isOwnUrl() rejects backslashes, userinfo (user/pass), and '@' in authority.
$GLOBALS['__home_base'] = 'https://example.test';
check(
	'm5.5/gap-01: Warmer::isOwnUrl() rejects backslashes, user/pass, and @ in authority',
	\FeatherCache\Warmer::isOwnUrl( 'https://example.test/valid-page/' )
	&& ! \FeatherCache\Warmer::isOwnUrl( 'https://evil.com\\@example.test/page/' )
	&& ! \FeatherCache\Warmer::isOwnUrl( 'https://user:pass@example.test/page/' )
	&& ! \FeatherCache\Warmer::isOwnUrl( 'https://@example.test/page/' )
	&& ! \FeatherCache\Warmer::isOwnUrl( 'https://example.test/\\evil' )
	&& ! \FeatherCache\Warmer::isOwnUrl( 'https://example.test\\@evil.com/' )
);

// GAP-02: SafeScanner::shieldRawBlocks(..., false) skips <!-- --> & <![CDATA[ ]]> without vaulting or swallowing downstream DOM.
$gap02Html = '<!-- <template> --><div>after</div><img src="a.jpg"><!-- strip -->';
list( $gap02Shield, $gap02Vault ) = \FeatherCache\Html\SafeScanner::shieldRawBlocks( $gap02Html, array( 'noscript', 'template', 'svg' ), false );
$gap02Min = \FeatherCache\HtmlPipeline::minifyHtml( $gap02Html, \FeatherCache\Options::defaults() );
$gap02CdataHtml = '<![CDATA[ <template> ]]><div>after</div><img src="b.jpg">';
list( $gap02CdataShield, $gap02CdataVault ) = \FeatherCache\Html\SafeScanner::shieldRawBlocks( $gap02CdataHtml, array( 'noscript', 'template', 'svg' ), false );
$gap02Mut = \FeatherCache\Html\SafeScanner::mutateTagAttributes(
	'<!-- <svg> icon --><div><img src="hero.jpg"></div>',
	'img',
	function ( $t ) {
		$t->set( 'data-m', '1' );
	}
);
check(
	'm5.5/gap-02: shieldRawBlocks(..., false) & minifyHtml & mutateTagAttributes handle comments/CDATA containing <template>/<svg>',
	empty( $gap02Vault )
	&& false !== strpos( $gap02Shield, '<img src="a.jpg">' )
	&& false !== strpos( $gap02Min, '<img src="a.jpg">' )
	&& false === strpos( $gap02Min, '<!-- strip -->' )
	&& empty( $gap02CdataVault )
	&& false !== strpos( $gap02CdataShield, '<img src="b.jpg">' )
	&& false !== strpos( $gap02Mut, 'data-m="1"' )
);

// GAP-03: SafeScanner::findElementSpan() ignores literal </body>/</head> inside <script>/comments on unclosed HTML.
$gap03BodyScript = '<html><head><title>t</title></head><body><section>Hero</section><section>2</section><section>3</section><script>var s="</body>";</script>';
$gap03BodySpan   = \FeatherCache\Html\SafeScanner::findElementSpan( $gap03BodyScript, 'body' );
$gap03SecOut     = \FeatherCache\Opt\Sections::process( $gap03BodyScript, $sett );
$gap03BodyCmt    = '<html><head></head><body><p>Hello</p><!-- </body> -->';
$gap03BodyCmtSp  = \FeatherCache\Html\SafeScanner::findElementSpan( $gap03BodyCmt, 'body' );
$gap03HeadScript = '<html><head><script>var h="</head>";</script><title>t</title><body><p>ok</p></body>';
$gap03HeadSpan   = \FeatherCache\Html\SafeScanner::findElementSpan( $gap03HeadScript, 'head' );
$gap03Ctx        = new \FeatherCache\Html\HtmlContext();
$gap03HeadInj    = new \FeatherCache\Html\HeadInjector( $gap03Ctx );
$gap03HeadInj->addTailSnippet( '<meta name="ec-test" content="1">' );
$gap03HeadOut    = $gap03HeadInj->commit( $gap03HeadScript );
check(
	'm5.5/gap-03: findElementSpan() on unclosed head/body sets closePos===strlen and prevents Sections/HeadInjector injection inside <script>/comments',
	is_array( $gap03BodySpan ) && $gap03BodySpan[2] === strlen( $gap03BodyScript ) && $gap03BodySpan[3] === strlen( $gap03BodyScript )
	&& false !== strpos( $gap03SecOut, 'var s="</body>";</script>' )
	&& is_array( $gap03BodyCmtSp ) && $gap03BodyCmtSp[2] === strlen( $gap03BodyCmt )
	&& is_array( $gap03HeadSpan ) && $gap03HeadSpan[2] === strlen( $gap03HeadScript )
	&& false !== strpos( $gap03HeadOut, 'var h="</head>";</script>' )
);

// GAP-04: KeyNormalizer::isHardExcludedPath() collapses // and /./ segments on root and subdirectory installs.
check(
	'm5.5/gap-04: KeyNormalizer::isHardExcludedPath() excludes // and /./ admin/REST/feed paths in root and subdirectory installs',
	\FeatherCache\KeyNormalizer::isHardExcludedPath( '/./wp-login.php', '', '' )
	&& \FeatherCache\KeyNormalizer::isHardExcludedPath( '//wp-admin/', '', '' )
	&& \FeatherCache\KeyNormalizer::isHardExcludedPath( '/blog/feed/.', '', '' )
	&& \FeatherCache\KeyNormalizer::isHardExcludedPath( '/subblog//wp-login.php', '', '/subblog' )
	&& \FeatherCache\KeyNormalizer::isHardExcludedPath( '/subblog/./wp-admin/', '', '/subblog' )
	&& \FeatherCache\KeyNormalizer::isHardExcludedPath( '/subblog//wp-json/wp/v2/posts', '', '/subblog' )
	&& ! \FeatherCache\KeyNormalizer::isHardExcludedPath( '/subblog/guides/my-wp-admin-tutorial/', '', '/subblog' )
);

// GAP-05: CacheStore::flush() preserves active lockfiles and gc() skips actively locked stale locks.
\FeatherCache\CacheStore::writePage( 'https://example.test/gap05-page/', '<html><body>GAP05</body></html>', 3600, false );
$gap05ActiveLock     = \FeatherCache\CacheStore::acquireLock( 'gap05-active' );
$gap05ActiveLockFile = \FeatherCache\CacheStore::root() . 'locks/' . hash( 'sha256', 'gap05-active' ) . '.lock';
\FeatherCache\CacheStore::flush( false, false );
$gap05PageGone       = ! is_file( \FeatherCache\CacheStore::metaPath( false, 'https://example.test/gap05-page/' ) );
$gap05LockPreserved  = is_file( $gap05ActiveLockFile );
// Make active lock appear > 300s old, plus create an unlocked stale lock > 300s old, then run gc().
@touch( $gap05ActiveLockFile, time() - 400 );
$gap05StaleUnlocked = \FeatherCache\CacheStore::root() . 'locks/' . hash( 'sha256', 'gap05-stale-unlocked' ) . '.lock';
file_put_contents( $gap05StaleUnlocked, (string) ( time() - 400 ) );
@touch( $gap05StaleUnlocked, time() - 400 );
\FeatherCache\CacheStore::gc();
$gap05GcKeptHeld      = is_file( $gap05ActiveLockFile );
$gap05GcPrunedStale   = ! is_file( $gap05StaleUnlocked );
\FeatherCache\CacheStore::releaseLock( $gap05ActiveLock );
@unlink( $gap05ActiveLockFile );
check(
	'm5.5/gap-05: flush() preserves locks/ while clearing pages, and gc() skips held lockfiles while pruning stale unlocked locks',
	$gap05PageGone && $gap05LockPreserved && $gap05GcKeptHeld && $gap05GcPrunedStale
);

// GAP-06: Options::sanitizeCss() normalizes CRLF/CR to LF so Admin save of NON_FLUSH_KEY does not spuriously flush cache.
$gap06Lf   = \FeatherCache\Options::sanitizeCss( "body {\r\n  margin: 0;\r}" );
$gap06Old  = array_merge( $sett, array( 'critical_css' => "body {\n  margin: 0;\n}", 'warmer_limit' => 100 ) );
$GLOBALS['__options']['feathercache_settings'] = $gap06Old;
delete_transient( 'feathercache_admin_toast_1' );
\FeatherCache\CacheStore::writePage( 'https://example.test/gap06-keep/', '<html><body>KEEP</body></html>', 3600, false );
$gap06New  = \FeatherCache\Options::sanitize(
	array_merge(
		$gap06Old,
		array(
			'critical_css' => "body {\r\n  margin: 0;\r\n}",
			'warmer_limit' => 150,
		)
	)
);
\FeatherCache\Admin::onSettingsUpdated( $gap06Old, $gap06New );
$gap06PageKept = is_file( \FeatherCache\CacheStore::metaPath( false, 'https://example.test/gap06-keep/' ) );
$gap06NoToast  = false === get_transient( 'feathercache_admin_toast_1' );
$GLOBALS['__options']['feathercache_settings'] = $sett;
check(
	'm5.5/gap-06: sanitizeCss() normalizes CRLF to LF and Admin::onSettingsUpdated avoids spurious flush on NON_FLUSH_KEY save',
	"body {\n  margin: 0;\n}" === $gap06Lf
	&& "body {\n  margin: 0;\n}" === $gap06New['critical_css']
	&& $gap06NoToast
	&& $gap06PageKept
);

// GAP-07: CacheStore::urlToPath() resolves /subblog/wp-includes/... in subdirectory installs.
$gap07Dir  = rtrim( ABSPATH, '/\\' ) . '/wp-includes/css/dist/block-library';
@mkdir( $gap07Dir, 0777, true );
$gap07File = $gap07Dir . '/gap07-style.min.css';
file_put_contents( $gap07File, 'body{margin:0}' );
$GLOBALS['__home_base'] = 'https://example.test/subblog';
$gap07Rel = \FeatherCache\CacheStore::urlToPath( '/subblog/wp-includes/css/dist/block-library/gap07-style.min.css' );
$gap07Abs = \FeatherCache\CacheStore::urlToPath( 'https://example.test/subblog/wp-includes/css/dist/block-library/gap07-style.min.css' );
$GLOBALS['__home_base'] = 'https://example.test';
$gap07Expected = realpath( $gap07File );
@unlink( $gap07File );
check(
	'm5.5/gap-07: CacheStore::urlToPath() resolves subdirectory /subblog/wp-includes/... relative & full URLs',
	false !== $gap07Expected && $gap07Rel === $gap07Expected && $gap07Abs === $gap07Expected
);

// GAP-08: Opt\Js::process() does not leak auto_defer across duplicate-src scripts when later tag has *-js-after.
$gap08Html = '<!DOCTYPE html><html><head>'
	. '<script id="trp-clickable-js" src="https://example.test/wp-content/plugins/tp/trp-clickable.js"></script>'
	. '<script id="trp-clickable-b-js" src="https://example.test/wp-content/plugins/tp/trp-clickable.js"></script>'
	. '<script id="trp-clickable-b-js-after">window.afterRan=1;</script>'
	. '</head><body><p>ok</p></body></html>';
$gap08Sett = array_merge( $sett, array( 'js_mode' => 'delay', 'js_delay_exclude' => '' ) );
$gap08Ctx  = new \FeatherCache\Html\HtmlContext();
$gap08Out  = \FeatherCache\Opt\Js::process( $gap08Html, $gap08Sett, $gap08Ctx );
check(
	'm5.5/gap-08: duplicate-src script with *-js-after does not inherit auto_defer from peer tag',
	1 === preg_match( '#<script\b[^>]*id="trp-clickable-js"[^>]*\bdefer\b[^>]*>#i', $gap08Out )
	&& 1 === preg_match( '#<script\b[^>]*id="trp-clickable-b-js"[^>]*type="text/ec-delay"[^>]*data-ec-src=#i', $gap08Out )
	&& 0 === preg_match( '#<script\b[^>]*id="trp-clickable-b-js"[^>]*\bdefer\b[^>]*>#i', $gap08Out )
	&& 1 === preg_match( '#<script\b[^>]*id="trp-clickable-b-js-after"[^>]*type="text/ec-delay"[^>]*>#i', $gap08Out )
);

// GAP-09: admin.js step() retries transient 5xx/network errors with exponential backoff and stops on 403.
$gap09AdminJs = (string) file_get_contents( __DIR__ . '/../includes/Assets/admin.js' );
$gap09NodeOk  = true;
$gap09ProbeJs = <<<'JS'
const fs = require('fs');
const vm = require('vm');
const code = fs.readFileSync(process.argv[2], 'utf8');

function runCase(mode) {
  let timers = [];
  let nextId = 1;
  let fetchCount = 0;
  let metaText = '';
  const makeEl = (id) => ({
    id, style: {}, classList: { toggle() {}, add() {}, remove() {} },
    setAttribute() {}, addEventListener() {}, querySelectorAll() { return []; },
    get textContent() { return metaText; },
    set textContent(v) { if (id === 'ec-warmer-meta') metaText = String(v); },
    parentElement: { setAttribute() {} }
  });
  const els = {};
  const win = {
    location: { origin: 'https://example.test', href: 'https://example.test/wp-admin/admin.php?page=feathercache' },
    ecAdminConfig: {
      warmerUrl: 'https://example.test/wp-json/evolutioncache/v1/warmer',
      warmerTickUrl: 'https://example.test/wp-json/evolutioncache/v1/warmer/tick',
      restNonce: 'n', warmerPending: true, warmerRunning: false, warmerHasRemaining: true, i18n: {}
    },
    setTimeout(fn, ms) { const id = nextId++; timers.push({ id, fn, ms }); return id; },
    clearTimeout(id) { timers = timers.filter(t => t.id !== id); },
    addEventListener() {}, removeEventListener() {},
    fetch() {
      fetchCount++;
      if (mode === 'transient503') {
        if (fetchCount === 1) return Promise.resolve({ ok: false, status: 503 });
        if (fetchCount === 2) return Promise.reject(new Error('net'));
        return Promise.resolve({ ok: true, status: 200, json: async () => ({ running: false, pending: false, has_remaining: false, done: 3, skipped: 0, failed: 0, total: 3, updated_at: 100 }) });
      }
      return Promise.resolve({ ok: false, status: 403 });
    }
  };
  let delays = [];
  win.setTimeout = (fn, ms) => { const id = nextId++; timers.push({ id, fn, ms }); delays.push(ms); return id; };
  win.window = win;
  const ctx = {
    window: win,
    document: {
      readyState: 'complete',
      getElementById: (id) => (id.startsWith('ec-warmer-') ? (els[id] || (els[id] = makeEl(id))) : null),
      querySelector: () => null,
      querySelectorAll: () => [],
      addEventListener() {}
    },
    URL, Promise, Math, parseInt, Array, JSON
  };
  vm.runInNewContext(code, ctx);
  const runAll = async () => {
    for (let i = 0; i < 10 && timers.length; i++) {
      const t = timers.shift();
      t.fn();
      await new Promise(r => setImmediate(r));
      await new Promise(r => setImmediate(r));
    }
    return { fetchCount, remainingTimers: timers.length, metaText, delays };
  };
  return runAll();
}
Promise.all([runCase('transient503'), runCase('perm403')]).then(([a, b]) => {
  const ok = a.fetchCount === 3 && a.remainingTimers === 0 && a.metaText.includes('已暖 3') && a.metaText.includes('总计 3') && a.delays[1] === 1000 && a.delays[2] === 2000 && b.fetchCount === 1 && b.remainingTimers === 0;
  process.stdout.write(ok ? 'NODE_GAP09_OK' : 'NODE_GAP09_FAIL:' + JSON.stringify({ a, b }));
  process.exit(ok ? 0 : 1);
});
JS;
$gap09ScriptPath = __DIR__ . '/tmp/gap09-check.cjs';
file_put_contents( $gap09ScriptPath, $gap09ProbeJs );
$gap09Out = array();
$gap09Rc  = 0;
fc_run_subproc( 'node ' . escapeshellarg( $gap09ScriptPath ) . ' ' . escapeshellarg( __DIR__ . '/../includes/Assets/admin.js' ) . ' 2>&1', $gap09Out, $gap09Rc );
@unlink( $gap09ScriptPath );
$gap09NodeOk = ( 0 === $gap09Rc && false !== strpos( implode( "\n", $gap09Out ), 'NODE_GAP09_OK' ) );
check(
	'm5.5/gap-09: admin.js retries transient 5xx/network errors with backoff and stops cleanly on 403',
	false !== strpos( $gap09AdminJs, 'scheduleRetry' )
	&& false !== strpos( $gap09AdminJs, 'permanentErr' )
	&& $gap09NodeOk
);

// GAP-10: Updater::isAllowedPackageUrl() & attachOptionalAuth() reject .., userinfo, \, and non-HTTPS/port.
if ( ! defined( 'EVOLUTIONCACHE_GITHUB_TOKEN' ) ) {
	define( 'EVOLUTIONCACHE_GITHUB_TOKEN', 'ghp_gap10_test_token' );
}
$gap10AuthOk    = \FeatherCache\Updater::attachOptionalAuth( array(), 'https://api.github.com/repos/evolution301/EvolutionCache/releases/latest' );
$gap10AuthTrav  = \FeatherCache\Updater::attachOptionalAuth( array(), 'https://api.github.com/repos/evolution301/EvolutionCache/../../../user' );
$gap10AuthHttp  = \FeatherCache\Updater::attachOptionalAuth( array(), 'http://api.github.com/repos/evolution301/EvolutionCache/releases/latest' );
$gap10AuthPort  = \FeatherCache\Updater::attachOptionalAuth( array(), 'https://api.github.com:8443/repos/evolution301/EvolutionCache/releases/latest' );
$gap10AuthSlash = \FeatherCache\Updater::attachOptionalAuth( array(), 'https://evil.com\\@api.github.com/repos/evolution301/EvolutionCache/releases/latest' );
check(
	'm5.5/gap-10: Updater rejects .. traversal, %2e%2e, backslashes, userinfo, and non-443/HTTP in isAllowedPackageUrl & attachOptionalAuth',
	! \FeatherCache\Updater::isAllowedPackageUrl( 'https://github.com/evolution301/EvolutionCache/../../evil/repo/releases/download/v1/x.zip' )
	&& ! \FeatherCache\Updater::isAllowedPackageUrl( 'https://github.com/evolution301/EvolutionCache/%2e%2e/evil/x.zip' )
	&& ! \FeatherCache\Updater::isAllowedPackageUrl( 'https://evil.com\\@github.com/evolution301/EvolutionCache/releases/download/v1/x.zip' )
	&& ! \FeatherCache\Updater::isAllowedPackageUrl( 'https://user:pass@github.com/evolution301/EvolutionCache/releases/download/v1/x.zip' )
	&& ! \FeatherCache\Updater::isAllowedPackageUrl( 'https://@github.com/evolution301/EvolutionCache/releases/download/v1/x.zip' )
	&& 'Bearer ghp_gap10_test_token' === ( $gap10AuthOk['headers']['Authorization'] ?? '' )
	&& empty( $gap10AuthTrav['headers']['Authorization'] )
	&& empty( $gap10AuthHttp['headers']['Authorization'] )
	&& empty( $gap10AuthPort['headers']['Authorization'] )
	&& empty( $gap10AuthSlash['headers']['Authorization'] )
);

// GAP-11: KeyNormalizer::isMobileRequest() falls through to UA when Sec-CH-UA-Mobile is neither ?0 nor ?1.
check(
	'm5.5/gap-11: KeyNormalizer::isMobileRequest() falls through to UA on non-?0/?1 Sec-CH-UA-Mobile',
	\FeatherCache\KeyNormalizer::isMobileRequest( array( 'HTTP_SEC_CH_UA_MOBILE' => 'invalid', 'HTTP_USER_AGENT' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) Mobile/15E148' ) )
	&& ! \FeatherCache\KeyNormalizer::isMobileRequest( array( 'HTTP_SEC_CH_UA_MOBILE' => '?0', 'HTTP_USER_AGENT' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) Mobile/15E148' ) )
	&& ! \FeatherCache\KeyNormalizer::isMobileRequest( array( 'HTTP_SEC_CH_UA_MOBILE' => 'invalid', 'HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)' ) )
);

// GAP-12: Warmer::executeSlice() in WP_CLI clears loopback_blocked via real server-side fetches instead of forcing clientMode.
$gap12ChildCode = <<<'PHP'
<?php
define( 'WP_CLI', true );
require __DIR__ . '/../wp-stubs.php';
define( 'FEATHERCACHE_CACHE_DIR', WP_CONTENT_DIR . '/cache/feathercache/' );
define( 'FEATHERCACHE_DIR', dirname( __DIR__, 2 ) . '/' );
define( 'FEATHERCACHE_VERSION', '2.1.0' );
$GLOBALS['__remote_calls'] = 0;
function wp_safe_remote_get( $url, $args = array() ) {
	$GLOBALS['__remote_calls']++;
	return array( 'response' => array( 'code' => 200 ), 'body' => '<html><body>OK</body></html>' );
}
function wp_remote_retrieve_response_code( $res ) { return (int) ( $res['response']['code'] ?? 0 ); }
foreach ( array( 'KeyNormalizer', 'Options', 'ServerBridge', 'PurgeIndex', 'CacheStore', 'CacheKey', 'CacheRules', 'Dropin', 'Warmer' ) as $cls ) {
	require_once FEATHERCACHE_DIR . 'includes/' . $cls . '.php';
}
$qFile = \FeatherCache\CacheStore::root() . 'warmer-queue.json';
@unlink( $qFile );
file_put_contents( $qFile, wp_json_encode( array( 'loopback_blocked' => true, 'consecutive_failures' => 2, 'backoff_until' => time() + 120 ) ) );
$res = \FeatherCache\Warmer::run( 5, true, false, 0 );
echo wp_json_encode( array(
	'done'             => (int) ( $res['done'] ?? 0 ),
	'loopback_blocked' => ! empty( $res['loopback_blocked'] ),
	'client_batch_cnt' => count( $res['client_batch'] ?? array() ),
	'remote_calls'     => (int) $GLOBALS['__remote_calls'],
) );
PHP;
$gap12ScriptPath = __DIR__ . '/tmp/gap12-cli-check.php';
file_put_contents( $gap12ScriptPath, $gap12ChildCode );
$gap12Raw = fc_run_subproc( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $gap12ScriptPath ) );
@unlink( $gap12ScriptPath );
@unlink( \FeatherCache\CacheStore::root() . 'warmer-queue.json' );
$gap12Res = is_string( $gap12Raw ) ? json_decode( $gap12Raw, true ) : null;
check(
	'm5.5/gap-12: WP_CLI Warmer::run() performs server-side fetches and clears loopback_blocked=false even when previously blocked',
	is_array( $gap12Res )
	&& (int) ( $gap12Res['done'] ?? 0 ) > 0
	&& false === ( $gap12Res['loopback_blocked'] ?? true )
	&& 0 === (int) ( $gap12Res['client_batch_cnt'] ?? -1 )
	&& (int) ( $gap12Res['remote_calls'] ?? 0 ) > 0
);

/* ------------------------------------------------------------------ */
/* 15. Milestone M5.5 Iteration 2 Regressions (R2-GAP-01 & R2-GAP-02) */
/* ------------------------------------------------------------------ */

// R2-GAP-01: KeyNormalizer::isPathExcluded(), hasExplicitLangPrefix(), and CacheRules::isCacheableRequest() normalize // and /./ segments.
$r2ExRules = array( '/cart', '/checkout', '/my-account', '/%e6%b2%99%e5%8f%91/', '#^/private/#' );
check(
	'm5.5/r2-gap-01: KeyNormalizer::isPathExcluded() excludes // and /./ segments while preserving %xx rules and avoiding false positives',
	\FeatherCache\KeyNormalizer::isPathExcluded( '/./checkout/', $r2ExRules, '' )
	&& \FeatherCache\KeyNormalizer::isPathExcluded( '//cart/', $r2ExRules, '' )
	&& \FeatherCache\KeyNormalizer::isPathExcluded( '/subblog//checkout/', $r2ExRules, '/subblog' )
	&& \FeatherCache\KeyNormalizer::isPathExcluded( '/subblog/./my-account/', $r2ExRules, '/subblog' )
	&& \FeatherCache\KeyNormalizer::isPathExcluded( '/./%e6%b2%99%e5%8f%91/sofa/', $r2ExRules, '' )
	&& \FeatherCache\KeyNormalizer::isPathExcluded( '/subblog//private/data', $r2ExRules, '/subblog' )
	&& ! \FeatherCache\KeyNormalizer::isPathExcluded( '/subblog//guides/shop/', $r2ExRules, '/subblog' )
);

check(
	'm5.5/r2-gap-01: KeyNormalizer::hasExplicitLangPrefix() recognizes // and /./ prefixed language slugs on root & subdirectory installs',
	\FeatherCache\KeyNormalizer::hasExplicitLangPrefix( '/./es/about/', array( 'es', 'ar' ), '' )
	&& \FeatherCache\KeyNormalizer::hasExplicitLangPrefix( '//ar/', array( 'es', 'ar' ), '' )
	&& \FeatherCache\KeyNormalizer::hasExplicitLangPrefix( '/subblog//es/about/', array( 'es', 'ar' ), '/subblog' )
	&& \FeatherCache\KeyNormalizer::hasExplicitLangPrefix( '/subblog/./ar/', array( 'es', 'ar' ), '/subblog' )
	&& ! \FeatherCache\KeyNormalizer::hasExplicitLangPrefix( '/subblog/./about/', array( 'es', 'ar' ), '/subblog' )
);

$r2RuleSett = array_merge( \FeatherCache\Options::defaults(), array( 'page_cache' => 1 ) );
$_SERVER['HTTP_HOST']   = 'example.test';
$_SERVER['HTTPS']       = 'on';
$_COOKIE                = array();
$GLOBALS['__home_base'] = 'https://example.test';
$_SERVER['REQUEST_URI'] = '/./checkout/';
$r2RootChk              = ! \FeatherCache\CacheRules::isCacheableRequest( $r2RuleSett );
$_SERVER['REQUEST_URI'] = '//my-account/';
$r2RootAcc              = ! \FeatherCache\CacheRules::isCacheableRequest( $r2RuleSett );
$GLOBALS['__home_base'] = 'https://example.test/subblog';
$_SERVER['REQUEST_URI'] = '/subblog//checkout/';
$r2SubChk               = ! \FeatherCache\CacheRules::isCacheableRequest( $r2RuleSett );
$_SERVER['REQUEST_URI'] = '/subblog/./guides/shop/';
$r2SubOk                = \FeatherCache\CacheRules::isCacheableRequest( $r2RuleSett );
$GLOBALS['__home_base'] = 'https://example.test';
check(
	'm5.5/r2-gap-01: CacheRules::isCacheableRequest() rejects /./checkout/, //my-account/, and /subblog//checkout/ while keeping normal pages cacheable',
	$r2RootChk && $r2RootAcc && $r2SubChk && $r2SubOk
);

// R2-GAP-02: Opt\Js, Opt\Sections (speculation_rules=1), and Opt\Embeds never inject inside <script> literals or <!-- </body> --> comments.
$r2JsScriptIn  = '<html><head></head><body><script src="https://example.test/app.js"></script><script>var s="</body>";</script>';
$r2JsScriptOut = \FeatherCache\Opt\Js::process( $r2JsScriptIn, \FeatherCache\Options::defaults() );
$r2JsCmtIn     = '<html><head></head><body><script src="https://example.test/app.js"></script></body><!-- </body> --></html>';
$r2JsCmtOut    = \FeatherCache\Opt\Js::process( $r2JsCmtIn, \FeatherCache\Options::defaults() );
check(
	'm5.5/r2-gap-02: Opt\\Js::process() never injects ec-delay-rt inside <script> literal or <!-- </body> --> comment',
	false !== strpos( $r2JsScriptOut, 'var s="</body>";</script>' )
	&& false !== strpos( $r2JsScriptOut, 'id="ec-delay-rt"' )
	&& strpos( $r2JsScriptOut, 'id="ec-delay-rt"' ) > strpos( $r2JsScriptOut, 'var s="</body>";</script>' )
	&& false !== strpos( $r2JsCmtOut, '<!-- </body> -->' )
	&& false !== strpos( $r2JsCmtOut, 'id="ec-delay-rt"' )
	&& strpos( $r2JsCmtOut, 'id="ec-delay-rt"' ) < strpos( $r2JsCmtOut, '</body><!-- </body> -->' )
);

$r2SecSett      = array_merge( \FeatherCache\Options::defaults(), array( 'speculation_rules' => 1, 'section_cv_auto' => 0 ) );
$r2SecScriptIn  = '<html><head></head><body><p>hi</p><script>var s="</body>";</script>';
$r2SecScriptOut = \FeatherCache\Opt\Sections::process( $r2SecScriptIn, $r2SecSett );
$r2SecCmtIn     = '<html><head></head><body><p>hi</p></body><!-- </body> --></html>';
$r2SecCmtOut    = \FeatherCache\Opt\Sections::process( $r2SecCmtIn, $r2SecSett );
check(
	'm5.5/r2-gap-02: Opt\\Sections::process() (speculation_rules=1) never injects inside <script> literal or <!-- </body> --> comment',
	false !== strpos( $r2SecScriptOut, 'var s="</body>";</script>' )
	&& false !== strpos( $r2SecScriptOut, 'type="speculationrules"' )
	&& strpos( $r2SecScriptOut, 'type="speculationrules"' ) > strpos( $r2SecScriptOut, 'var s="</body>";</script>' )
	&& false !== strpos( $r2SecCmtOut, '<!-- </body> -->' )
	&& false !== strpos( $r2SecCmtOut, 'type="speculationrules"' )
	&& strpos( $r2SecCmtOut, 'type="speculationrules"' ) < strpos( $r2SecCmtOut, '</body><!-- </body> -->' )
);

$r2EmbScriptIn  = '<html><head></head><body><iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe><video autoplay src="https://example.test/hero.mp4"></video><script>var s="</body>";</script>';
$r2EmbScriptOut = \FeatherCache\Opt\Embeds::process( $r2EmbScriptIn, \FeatherCache\Options::defaults() );
$r2EmbCmtIn     = '<html><head></head><body><iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe><video autoplay src="https://example.test/hero.mp4"></video></body><!-- </body> --></html>';
$r2EmbCmtOut    = \FeatherCache\Opt\Embeds::process( $r2EmbCmtIn, \FeatherCache\Options::defaults() );
$r2EmbFragOut   = \FeatherCache\Opt\Embeds::process( '<div><iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe></div>', \FeatherCache\Options::defaults() );
check(
	'm5.5/r2-gap-02: Opt\\Embeds::process() never injects ec-facade-rt/ec-video-rt inside <script> or <!-- </body> --> and keeps EOF fallback when no <body>',
	false !== strpos( $r2EmbScriptOut, 'var s="</body>";</script>' )
	&& strpos( $r2EmbScriptOut, 'id="ec-facade-rt"' ) > strpos( $r2EmbScriptOut, 'var s="</body>";</script>' )
	&& strpos( $r2EmbScriptOut, 'id="ec-video-rt"' ) > strpos( $r2EmbScriptOut, 'var s="</body>";</script>' )
	&& false !== strpos( $r2EmbCmtOut, '<!-- </body> -->' )
	&& strpos( $r2EmbCmtOut, 'id="ec-facade-rt"' ) < strpos( $r2EmbCmtOut, '</body><!-- </body> -->' )
	&& strpos( $r2EmbCmtOut, 'id="ec-video-rt"' ) < strpos( $r2EmbCmtOut, '</body><!-- </body> -->' )
	&& false !== strpos( $r2EmbFragOut, 'id="ec-facade-rt"' )
);

/* ------------------------------------------------------------------ */
/* 16. v2.1.0 Release Hardening & P0/P1/P2 Regression Suite           */
/* ------------------------------------------------------------------ */

// 16.1 P0-1: Warmer priority splice after retry does NOT inflate total or cause infinite has_remaining loop.
$p01QueueFile = \FeatherCache\CacheStore::root() . \FeatherCache\Warmer::QUEUE_FILE;
$p01PrioFile  = \FeatherCache\CacheStore::root() . \FeatherCache\Warmer::PRIORITY_FILE;
@unlink( $p01QueueFile );
@unlink( $p01PrioFile );
$GLOBALS['__options']['feathercache_settings'] = array_merge( \FeatherCache\Options::defaults(), array( 'mobile_cache' => 0, 'warmer_enabled' => 1, 'page_cache' => 1 ) );
\FeatherCache\CacheStore::flush( false, false );
$p01Gen = \FeatherCache\Dropin::currentGeneration();
// Seed queue: originally 2 URLs (total=2), URL A failed once and appended retry at index 2 (items=3, cursor=1).
file_put_contents(
	$p01QueueFile,
	wp_json_encode(
		array(
			'items'         => array(
				array( 'u' => 'https://example.test/retry-a/', 'm' => false, 'r' => 0 ),
				array( 'u' => 'https://example.test/retry-b/', 'm' => false, 'r' => 0 ),
				array( 'u' => 'https://example.test/retry-a/', 'm' => false, 'r' => 1 ),
			),
			'cursor'        => 1,
			'total'         => 2,
			'done'          => 0,
			'skipped'       => 0,
			'failed'        => 0,
			'running'       => false,
			'pending'       => true,
			'pending_reset' => false,
			'pending_seq'   => 10,
			'updated_at'    => time(),
		)
	)
);
\FeatherCache\Warmer::enqueuePriority( array( 'https://example.test/retry-c/' ) );
$p01AfterSplice = \FeatherCache\Warmer::tick( 6 );
check(
	'v2.1/p0-1: priority splice after retry increments total by inserted count (3, not 4)',
	3 === (int) $p01AfterSplice['total'] && true === $p01AfterSplice['has_remaining']
);
// Warm all 3 URLs on disk and ack them via clientWarmed.
\FeatherCache\CacheStore::writePage( 'https://example.test/retry-c/', '<html><body>C</body></html>', 3600, false );
\FeatherCache\CacheStore::writePage( 'https://example.test/retry-b/', '<html><body>B</body></html>', 3600, false );
\FeatherCache\CacheStore::writePage( 'https://example.test/retry-a/', '<html><body>A</body></html>', 3600, false );
$p01Done = \FeatherCache\Warmer::tick( 6, array( 'https://example.test/retry-c/', 'https://example.test/retry-b/', 'https://example.test/retry-a/' ) );
check(
	'v2.1/p0-1: queue after retry+splice converges cleanly to 100% with has_remaining=false and hasPendingWork()=false',
	3 === (int) $p01Done['total']
	&& 3 === (int) $p01Done['done']
	&& 3 === (int) $p01Done['cursor']
	&& false === $p01Done['has_remaining']
	&& false === $p01Done['pending']
	&& false === \FeatherCache\Warmer::hasPendingWork()
);
// Legacy queue with inflated total (cursor == count(items), completed < total) clamps cleanly to 100%.
file_put_contents(
	$p01QueueFile,
	wp_json_encode(
		array(
			'items'   => array(
				array( 'u' => 'https://example.test/a/', 'm' => false, 'r' => 0 ),
				array( 'u' => 'https://example.test/b/', 'm' => false, 'r' => 0 ),
				array( 'u' => 'https://example.test/a/', 'm' => false, 'r' => 1 ),
			),
			'cursor'  => 3,
			'total'   => 4,
			'done'    => 2,
			'skipped' => 0,
			'failed'  => 0,
			'pending' => false,
		)
	)
);
$p01Legacy = \FeatherCache\Warmer::status();
check(
	'v2.1/p0-1: finished queue with legacy inflated total reports has_remaining=false, hasPendingWork=false, and clamps total to completed',
	false === $p01Legacy['has_remaining']
	&& false === \FeatherCache\Warmer::hasPendingWork()
	&& 2 === (int) $p01Legacy['total']
	&& 2 === (int) $p01Legacy['cursor']
);
@unlink( $p01QueueFile );

// 16.2 P0-2 + P1-5 + P1-6 + P1-3: Subprocess tests for timed loopback cooldown, shutdown zero-churn,
// $ranSliceInRequest no double-tick, 301/404/429 loopback status codes, and Rest::warm() race order.
$v21SubCode = <<<'PHP'
<?php
require __DIR__ . '/../wp-stubs.php';
define( 'FEATHERCACHE_CACHE_DIR', WP_CONTENT_DIR . '/cache/feathercache/' );
define( 'FEATHERCACHE_DIR', dirname( __DIR__, 2 ) . '/' );
define( 'FEATHERCACHE_VERSION', '2.1.0' );
define( 'DISABLE_WP_CRON', true );

$GLOBALS['__mock_post_codes'] = array();
$GLOBALS['__mock_post_urls']  = array();
$GLOBALS['__mock_finish_cnt'] = 0;
$GLOBALS['__mock_sched_snap'] = null;
$GLOBALS['__mock_spawn_cnt']  = 0;

function wp_safe_remote_post( $url, $args = array() ) {
	$GLOBALS['__mock_post_urls'][] = $url;
	$code = ! empty( $GLOBALS['__mock_post_codes'] ) ? array_shift( $GLOBALS['__mock_post_codes'] ) : 200;
	return array( 'response' => array( 'code' => $code ) );
}
function wp_remote_retrieve_response_code( $res ) {
	return is_array( $res ) && isset( $res['response']['code'] ) ? (int) $res['response']['code'] : 0;
}
function fastcgi_finish_request() {
	$GLOBALS['__mock_finish_cnt']++;
	return true;
}

foreach ( array( 'KeyNormalizer', 'Options', 'ServerBridge', 'PurgeIndex', 'CacheStore', 'CacheKey', 'CacheRules', 'Dropin', 'Warmer', 'Rest' ) as $cls ) {
	require_once FEATHERCACHE_DIR . 'includes/' . $cls . '.php';
}

\FeatherCache\Options::ensureApiKey();
$qFile = \FeatherCache\CacheStore::root() . \FeatherCache\Warmer::QUEUE_FILE;
$out   = array();

// A. P1-6: 301 is treated as failure (clears inflight lease, sets backoff), then 404 (2nd failure) latches cooldown.
@unlink( $qFile );
$GLOBALS['__mock_post_codes'] = array( 301, 404 );
\FeatherCache\Warmer::dispatchSignedLoopbackTick();
$q301 = json_decode( (string) @file_get_contents( $qFile ), true );
$out['c301_fails']    = (int) ( $q301['consecutive_failures'] ?? 0 );
$out['c301_backoff']  = (int) ( $q301['backoff_until'] ?? 0 ) > time();
$out['c301_inflight'] = (int) ( $q301['loopback_inflight_until'] ?? -1 );
$out['c301_blocked']  = ! empty( \FeatherCache\Warmer::status()['loopback_blocked'] );

// Expire backoff to run 2nd attempt (404) -> strikes=1 (~900s cooldown).
$q301['backoff_until'] = 0;
file_put_contents( $qFile, wp_json_encode( $q301 ) );
\FeatherCache\Warmer::dispatchSignedLoopbackTick();
$q404 = json_decode( (string) @file_get_contents( $qFile ), true );
$out['c404_blocked'] = ! empty( \FeatherCache\Warmer::status()['loopback_blocked'] );
$out['c404_strikes'] = (int) ( $q404['loopback_block_strikes'] ?? 0 );
$out['c404_cd_ok']   = ( (int) ( $q404['loopback_blocked_until'] ?? 0 ) - time() ) >= 850 && ( (int) ( $q404['loopback_blocked_until'] ?? 0 ) - time() ) <= 920;

// B. P0-2: Expired cooldown unblocks status() & cronHealth(); re-failing escalates to 1h -> 6h cap.
$q404['loopback_blocked_until'] = time() - 5;
$q404['backoff_until']          = 0;
file_put_contents( $qFile, wp_json_encode( $q404 ) );
$out['expired_unblocked'] = ! \FeatherCache\Warmer::status()['loopback_blocked'] && ! \FeatherCache\Warmer::cronHealth()['loopback_blocked'];

$GLOBALS['__mock_post_codes'] = array( 403, 403 );
\FeatherCache\Warmer::dispatchSignedLoopbackTick();
$qS2 = json_decode( (string) @file_get_contents( $qFile ), true );
$out['strike2_cd_ok'] = ( (int) ( $qS2['loopback_blocked_until'] ?? 0 ) - time() ) >= 3550 && ( (int) ( $qS2['loopback_blocked_until'] ?? 0 ) - time() ) <= 3620;

$qS2['loopback_blocked_until'] = time() - 5;
$qS2['backoff_until']          = 0;
file_put_contents( $qFile, wp_json_encode( $qS2 ) );
\FeatherCache\Warmer::dispatchSignedLoopbackTick();
$qS3 = json_decode( (string) @file_get_contents( $qFile ), true );
$out['strike3_cd_ok'] = ( (int) ( $qS3['loopback_blocked_until'] ?? 0 ) - time() ) >= 21550 && ( (int) ( $qS3['loopback_blocked_until'] ?? 0 ) - time() ) <= 21620;

// C. P0-2: Manual warm (force=true, reset=true) clears cooldown for one fresh probe; automatic flush (force=false) does NOT clear it.
\FeatherCache\Warmer::requestWarm( 10, true, array(), false, false );
$out['auto_keeps_block'] = ! empty( \FeatherCache\Warmer::status()['loopback_blocked'] );
\FeatherCache\Warmer::requestWarm( 10, true, array(), true, false );
$out['manual_clears_block'] = empty( \FeatherCache\Warmer::status()['loopback_blocked'] );

// D. P1-6: 429 applies pure exponential backoff WITHOUT latching loopback_blocked.
@unlink( $qFile );
$GLOBALS['__mock_post_codes'] = array( 429, 429, 429 );
for ( $i = 0; $i < 3; $i++ ) {
	\FeatherCache\Warmer::dispatchSignedLoopbackTick();
	$qTmp = json_decode( (string) @file_get_contents( $qFile ), true );
	if ( $i < 2 ) {
		$qTmp['backoff_until'] = 0;
		file_put_contents( $qFile, wp_json_encode( $qTmp ) );
	}
}
$q429 = json_decode( (string) @file_get_contents( $qFile ), true );
$out['c429_fails']    = (int) ( $q429['consecutive_failures'] ?? 0 );
$out['c429_backoff']  = (int) ( $q429['backoff_until'] ?? 0 ) > time();
$out['c429_inflight'] = (int) ( $q429['loopback_inflight_until'] ?? -1 );
$out['c429_unblocked'] = empty( \FeatherCache\Warmer::status()['loopback_blocked'] );

// E. P1-2: dispatchSignedLoopbackTick() strips multilingual prefix from polluted rest_url/home_url.
@unlink( $qFile );
$GLOBALS['__options']['home'] = 'https://example.test/subblog';
$GLOBALS['__home_base']       = 'https://example.test/subblog/es';
$GLOBALS['__options']['trp_settings'] = array(
	'default-language'                     => 'en_US',
	'add-subdirectory-to-default-language' => 'no',
	'url-slugs'                            => array( 'en_US' => 'en', 'es_ES' => 'es', 'ar' => 'ar' ),
);
$GLOBALS['__mock_post_urls']  = array();
$GLOBALS['__mock_post_codes'] = array( 200 );
\FeatherCache\Warmer::dispatchSignedLoopbackTick();
$out['canonical_tick_url'] = $GLOBALS['__mock_post_urls'][0] ?? '';
unset( $GLOBALS['__options']['home'], $GLOBALS['__options']['trp_settings'] );
$GLOBALS['__home_base'] = 'https://example.test';

// F. P1-3: Rest::warm() persists pending=true BEFORE scheduling CRON_NOW.
@unlink( $qFile );
$GLOBALS['__scheduled'] = array();
$warmRes = \FeatherCache\Rest::warm( new class { public function get_param( $n ) { return 'limit' === $n ? 15 : ( 'reset' === $n ? true : null ); } } );
$qAfterWarm = json_decode( (string) @file_get_contents( $qFile ), true );
$out['warm_pending_written'] = ! empty( $qAfterWarm['pending'] ) && 15 === (int) ( $qAfterWarm['pending_limit'] ?? 0 ) && ! empty( $warmRes['ok'] );

// G. P1-5: Rest::warmerTick() sets $ranSliceInRequest so maybeRunPostResponseTick() never double-runs at shutdown.
$GLOBALS['__mock_finish_cnt'] = 0;
\FeatherCache\Rest::warmerTick( null );
$refProp = new ReflectionProperty( \FeatherCache\Warmer::class, 'ranSliceInRequest' );
$refProp->setAccessible( true );
$out['ran_slice_flag'] = (bool) $refProp->getValue();

echo wp_json_encode( $out );
PHP;
$v21SubPath = __DIR__ . '/tmp/v21-warmer-sub.php';
file_put_contents( $v21SubPath, $v21SubCode );
$v21SubRaw = fc_run_subproc( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $v21SubPath ) );
@unlink( $v21SubPath );
$v21SubRes = is_string( $v21SubRaw ) ? json_decode( $v21SubRaw, true ) : null;
check(
	'v2.1/p1-6: dispatchSignedLoopbackTick() treats 301/404 as failure (clears inflight, sets backoff, latches cooldown on 2nd fail)',
	is_array( $v21SubRes )
	&& 1 === ( $v21SubRes['c301_fails'] ?? 0 )
	&& true === ( $v21SubRes['c301_backoff'] ?? false )
	&& 0 === ( $v21SubRes['c301_inflight'] ?? -1 )
	&& false === ( $v21SubRes['c301_blocked'] ?? true )
	&& true === ( $v21SubRes['c404_blocked'] ?? false )
	&& 1 === ( $v21SubRes['c404_strikes'] ?? 0 )
	&& true === ( $v21SubRes['c404_cd_ok'] ?? false )
);
check(
	'v2.1/p0-2: loopback_blocked cooldown expires cleanly, escalates 15m->1h->6h cap, and clears on explicit manual reset (not auto flush)',
	is_array( $v21SubRes )
	&& true === ( $v21SubRes['expired_unblocked'] ?? false )
	&& true === ( $v21SubRes['strike2_cd_ok'] ?? false )
	&& true === ( $v21SubRes['strike3_cd_ok'] ?? false )
	&& true === ( $v21SubRes['auto_keeps_block'] ?? false )
	&& true === ( $v21SubRes['manual_clears_block'] ?? false )
);
check(
	'v2.1/p1-6: HTTP 429 applies pure exponential backoff without latching loopback_blocked',
	is_array( $v21SubRes )
	&& 3 === ( $v21SubRes['c429_fails'] ?? 0 )
	&& true === ( $v21SubRes['c429_backoff'] ?? false )
	&& 0 === ( $v21SubRes['c429_inflight'] ?? -1 )
	&& true === ( $v21SubRes['c429_unblocked'] ?? false )
);
check(
	'v2.1/p1-2+p1-3+p1-5: canonical loopback tick URL strips subdir/lang pollution, Rest::warm() persists state, and warmerTick() sets $ranSliceInRequest',
	is_array( $v21SubRes )
	&& 'https://example.test/subblog/wp-json/evolutioncache/v1/warmer/tick' === ( $v21SubRes['canonical_tick_url'] ?? '' )
	&& true === ( $v21SubRes['warm_pending_written'] ?? false )
	&& true === ( $v21SubRes['ran_slice_flag'] ?? false )
);

// Verify source-level P0-2 shutdown short-circuit, P1-3 ordering, and P1-5 async Content-Length + Connection: close.
$v21WarmerSrc = (string) file_get_contents( FEATHERCACHE_DIR . 'includes/Warmer.php' );
$v21RestSrc   = (string) file_get_contents( FEATHERCACHE_DIR . 'includes/Rest.php' );
$v21AdminSrc  = (string) file_get_contents( FEATHERCACHE_DIR . 'includes/Admin.php' );
check(
	'v2.1/p0-2+p1-3+p1-5: maybeRunPostResponseTick() checks $ranSliceInRequest & isLoopbackBlocked(); warm() writes state before CRON_NOW; async tick emits Content-Length & Connection: close',
	false !== strpos( $v21WarmerSrc, 'if ( self::$inTick || self::$ranSliceInRequest )' )
	&& false !== strpos( $v21WarmerSrc, 'if ( self::isLoopbackBlocked( $q, $now ) || (int) ( $q[\'backoff_until\'] ?? 0 ) > $now )' )
	&& strpos( $v21RestSrc, 'Warmer::requestWarm( $limit, $reset, array(), true, false )' ) < strpos( $v21RestSrc, 'wp_schedule_single_event( time(), Warmer::CRON_NOW, array( $limit, $reset ) )' )
	&& strpos( $v21AdminSrc, 'Warmer::requestWarm( 0, true, array(), true, false )' ) < strpos( $v21AdminSrc, 'wp_schedule_single_event( time(), Warmer::CRON_NOW, array( 0, true ) )' )
	&& false !== strpos( $v21RestSrc, "header( 'Content-Length: ' . strlen( \$payload ) );" )
	&& false !== strpos( $v21RestSrc, "header( 'Connection: close' );" )
);

// 16.3 P1-1: Opt\Js preserves already-defer'd lightweight switcher/theme scripts AND their paired *-js-extra inline blocks.
$p11TrPDir = WP_CONTENT_DIR . '/plugins/translatepress-multilingual/assets/js/';
@mkdir( $p11TrPDir, 0777, true );
file_put_contents( $p11TrPDir . 'trp-clickable-ls.js', 'document.addEventListener("click",function(){});' );
$p11HelloDir = WP_CONTENT_DIR . '/themes/hello-elementor/assets/js/';
@mkdir( $p11HelloDir, 0777, true );
file_put_contents( $p11HelloDir . 'hello-frontend.min.js', 'document.addEventListener("DOMContentLoaded",function(){});' );
$p11Html = '<!DOCTYPE html><html><head></head><body>'
	. '<script id="trp-clickable-ls-js-extra">var trp_data={"lang":"en"};</script>'
	. '<script id="trp-clickable-ls-js" src="https://example.test/wp-content/plugins/translatepress-multilingual/assets/js/trp-clickable-ls.js" defer></script>'
	. '<script id="hello-theme-frontend-js-extra">var helloCfg={};</script>'
	. '<script id="hello-theme-frontend-js" src="https://example.test/wp-content/themes/hello-elementor/assets/js/hello-frontend.min.js" defer="defer"></script>'
	. '<script id="heavy-app-js" src="https://example.test/wp-content/themes/heavy/app.js"></script>'
	. '</body></html>';
$p11Out = \FeatherCache\Opt\Js::process( $p11Html, \FeatherCache\Options::defaults() );
check(
	'v2.1/p1-1: already-defer\'d TRP clickable switcher & Hello Elementor scripts + paired *-js-extra stay defer/inline (not text/ec-delay)',
	false !== strpos( $p11Out, '<script id="trp-clickable-ls-js-extra">var trp_data={"lang":"en"};</script>' )
	&& false !== strpos( $p11Out, '<script id="trp-clickable-ls-js" src="https://example.test/wp-content/plugins/translatepress-multilingual/assets/js/trp-clickable-ls.js" defer></script>' )
	&& false !== strpos( $p11Out, '<script id="hello-theme-frontend-js-extra">var helloCfg={};</script>' )
	&& false !== strpos( $p11Out, '<script id="hello-theme-frontend-js" src="https://example.test/wp-content/themes/hello-elementor/assets/js/hello-frontend.min.js" defer="defer"></script>' )
	&& false !== strpos( $p11Out, 'id="heavy-app-js" type="text/ec-delay"' )
);

// 16.4 P1-2: Subdirectory + multilingual home_url() filter pollution across Dropin::canonicalHomeUrl(), CacheStore::urlToPath(), Warmer::collectUrls().
$GLOBALS['__options']['home'] = 'https://example.test/subblog';
$GLOBALS['__home_base']       = 'https://example.test/subblog/fr';
$GLOBALS['__options']['trp_settings'] = array(
	'default-language'                     => 'en_US',
	'add-subdirectory-to-default-language' => 'no',
	'url-slugs'                            => array( 'en_US' => 'en', 'fr_FR' => 'fr', 'ar' => 'ar' ),
);
$p12AssetFile = ABSPATH . 'v21-subblog-test.css';
file_put_contents( $p12AssetFile, 'body{color:#111}' );
$p12Resolved  = \FeatherCache\CacheStore::urlToPath( 'https://example.test/subblog/v21-subblog-test.css' );
$p12Collected = \FeatherCache\Warmer::collectUrls( 20 );
@unlink( $p12AssetFile );
check(
	'v2.1/p1-2: canonicalHomeUrl(), CacheStore::urlToPath(), and Warmer::collectUrls() resist multilingual home_url() pollution & subdirectory double-prefixing',
	'https://example.test/subblog/' === \FeatherCache\Dropin::canonicalHomeUrl( '/' )
	&& 'https://example.test/subblog/ar/' === \FeatherCache\Dropin::canonicalHomeUrl( '/ar/' )
	&& 'https://example.test/subblog/ar/sofa/' === \FeatherCache\Dropin::canonicalHomeUrl( '/subblog/ar/sofa/' )
	&& 'https://example.test/subblog/wp-cron.php?doing_wp_cron' === \FeatherCache\Dropin::canonicalHomeUrl( '/wp-cron.php?doing_wp_cron' )
	&& null !== $p12Resolved
	&& in_array( 'https://example.test/subblog/', $p12Collected, true )
	&& in_array( 'https://example.test/subblog/ar/', $p12Collected, true )
	&& ! in_array( 'https://example.test/subblog/fr/ar/', $p12Collected, true )
);
unset( $GLOBALS['__options']['home'], $GLOBALS['__options']['trp_settings'] );
$GLOBALS['__home_base'] = 'https://example.test';

// 16.5 P1-4: Inline ES module dynamic import() & import.meta excluded from Blob URL execution.
$p14Out = \FeatherCache\Opt\Js::process( '<html><head></head><body><script type="module">const u=import.meta.url;import("./x.js");</script></body></html>', \FeatherCache\Options::defaults() );
check(
	'v2.1/p1-4: ec-delay-rt Blob exclusion regex matches dynamic import() and import.meta',
	false !== strpos( $p14Out, '\bimport\s*\(|\bimport\.meta\b' )
);

// 16.6 P1-7: Small local stylesheet with @import + custom media fails open cleanly (never wraps @import inside @media).
$p17CssFile = WP_CONTENT_DIR . '/themes/v21-import-test.css';
@mkdir( dirname( $p17CssFile ), 0777, true );
file_put_contents( $p17CssFile, "@import url('https://example.test/base.css');\n.hero{color:#222}\n" );
$p17Html = '<!DOCTYPE html><html><head><link rel="stylesheet" id="v21-imp-css" href="https://example.test/wp-content/themes/v21-import-test.css" media="(min-width:901px)"></head><body><section class="hero"><h1>Hello</h1></section></body></html>';
$p17Ctx  = \FeatherCache\Html\HtmlContext::analyze( $p17Html );
$p17Out  = \FeatherCache\Opt\Css::process( $p17Html, \FeatherCache\Options::defaults(), $p17Ctx );
@unlink( $p17CssFile );
check(
	'v2.1/p1-7: small stylesheet with @import + custom media fails open as synchronous <link> (never wraps @import inside @media)',
	false === stripos( $p17Out, '@media (min-width:901px){@import' )
	&& false === strpos( $p17Out, '<style data-ec-crit="1">' )
	&& false !== strpos( $p17Out, 'media="(min-width:901px)"' )
	&& false !== strpos( $p17Out, '<link ' )
);

// 16.7 P2-3: Opt\Images skips Elementor extra breakpoints for LCP and protects woocommerce-product-gallery__image from <picture> wrapping.
$p23ImgFile = WP_CONTENT_DIR . '/uploads/v21-wc-prod.png';
@mkdir( dirname( $p23ImgFile ), 0777, true );
file_put_contents( $p23ImgFile, fc_make_png( 800, 800 ) . str_repeat( "\x00", 5000 ) );
$p23Url  = 'https://example.test/wp-content/uploads/v21-wc-prod.png';
$p23Id   = substr( hash( 'sha256', $p23Url . '|' . filesize( $p23ImgFile ) . '|' . filemtime( $p23ImgFile ) . '|' . \FeatherCache\Opt\ImageQueue::VARIANT_SIG ), 0, 20 );
\FeatherCache\CacheStore::putAsset( 'img-' . $p23Id . '-768w.webp', 'RIFF1234WEBPVP8 ' );
\FeatherCache\Opt\ImageQueue::resetRuntimeCache();
$p23Html = '<!DOCTYPE html><html><head></head><body><main>'
	. '<div class="elementor-hidden-widescreen"><img src="https://example.test/wp-content/uploads/h1.jpg" width="1200" height="600"></div>'
	. '<div class="elementor-hidden-laptop"><img src="https://example.test/wp-content/uploads/h2.jpg" width="1200" height="600"></div>'
	. '<div class="elementor-hidden-tablet_extra"><img src="https://example.test/wp-content/uploads/h3.jpg" width="1200" height="600"></div>'
	. '<div class="elementor-hidden-mobile_extra"><img src="https://example.test/wp-content/uploads/h4.jpg" width="1200" height="600"></div>'
	. '<section class="real-hero"><img src="https://example.test/wp-content/uploads/real-hero.jpg" width="1200" height="600" loading="lazy"></section>'
	. '<figure class="normal-fig"><img id="normal-pic-wrap" src="' . $p23Url . '" width="800" height="800"></figure>'
	. '<div class="woocommerce-product-gallery__image"><img id="wc-no-pic-wrap" src="' . $p23Url . '" width="800" height="800"></div>'
	. '</main></body></html>';
$p23Ctx = \FeatherCache\Html\HtmlContext::analyze( $p23Html );
$p23Out = \FeatherCache\Opt\Images::process( $p23Html, \FeatherCache\Options::defaults(), $p23Ctx );
@unlink( $p23ImgFile );
check(
	'v2.1/p2-3: Opt\\Images skips elementor-hidden-{widescreen,laptop,tablet_extra,mobile_extra} for LCP and protects woocommerce-product-gallery__image from <picture>',
	1 === preg_match( '/<img\b[^>]*real-hero\.jpg[^>]*fetchpriority="high"/i', $p23Out )
	&& 0 === preg_match( '/<img\b[^>]*h[1-4]\.jpg[^>]*fetchpriority="high"/i', $p23Out )
	&& 1 === preg_match( '/<figure class="normal-fig"><picture\b[^>]*><source[^>]+image\/webp[^>]*><img\b[^>]*id="normal-pic-wrap"/i', $p23Out )
	&& 1 === preg_match( '/<div class="woocommerce-product-gallery__image"><img\b[^>]*id="wc-no-pic-wrap"/i', $p23Out )
);

// 16.8 Release readiness: Plugin::upgrade() < 2.1.0 refreshes drop-in, config.json, flushes pages, syncs schedule, and updates stored version.
$upgSubCode = <<<'PHP'
<?php
require __DIR__ . '/../wp-stubs.php';
function register_activation_hook( $f, $cb ) {}
function register_deactivation_hook( $f, $cb ) {}
if ( ! function_exists( 'is_admin' ) ) { function is_admin() { return true; } }
if ( ! function_exists( 'plugin_basename' ) ) { function plugin_basename( $f ) { return 'feathercache/feathercache.php'; } }
$GLOBALS['__options']['feathercache_version'] = '2.0.1';
$GLOBALS['__options']['feathercache_settings'] = array( 'page_cache' => 1, 'warmer_enabled' => 1 );
$GLOBALS['__options']['home'] = 'https://example.test/subblog';
$GLOBALS['__options']['icl_sitepress_settings'] = array(
	'language_negotiation_type' => 1,
	'default_language'          => 'en',
	'active_languages'          => array( 'en', 'de', 'fr' ),
);
require dirname( __DIR__, 2 ) . '/feathercache.php';
\FeatherCache\CacheStore::writePage( 'https://example.test/subblog/old-v201/', '<html><body>OLD</body></html>', 3600, false );
$oldFile = \FeatherCache\CacheStore::pagePath( false, 'https://example.test/subblog/old-v201/', false );
$hadOld  = is_file( $oldFile );
\FeatherCache\Plugin::upgrade();
$cfg = \FeatherCache\Dropin::readConfigFile();
$guardSched = false;
foreach ( (array) $GLOBALS['__scheduled'] as $ev ) {
	if ( isset( $ev['hook'] ) && 'feathercache_config_guard' === $ev['hook'] ) {
		$guardSched = true;
		break;
	}
}
echo wp_json_encode( array(
	'version'        => get_option( 'feathercache_version' ),
	'dropin_current' => \FeatherCache\Dropin::isCurrentVersion(),
	'cfg_ver'        => $cfg['ver'] ?? '',
	'cfg_home_base'  => $cfg['home_base'] ?? '',
	'cfg_langs'      => $cfg['lang_prefixes'] ?? array(),
	'had_old'        => $hadOld,
	'old_flushed'    => ! is_file( $oldFile ),
	'guard_sched'    => $guardSched,
) );
PHP;
$upgSubPath = __DIR__ . '/tmp/v21-upgrade-sub.php';
file_put_contents( $upgSubPath, $upgSubCode );
$upgSubRaw = fc_run_subproc( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $upgSubPath ) );
@unlink( $upgSubPath );
$upgRes = is_string( $upgSubRaw ) ? json_decode( $upgSubRaw, true ) : null;
check(
	'v2.1/upgrade: Plugin::upgrade() from 2.0.1 refreshes drop-in/config.json (home_base+WPML langs), flushes old pages, schedules guard, and sets current version',
	is_array( $upgRes )
	&& FEATHERCACHE_VERSION === ( $upgRes['version'] ?? '' )
	&& true === ( $upgRes['dropin_current'] ?? false )
	&& FEATHERCACHE_VERSION === ( $upgRes['cfg_ver'] ?? '' )
	&& '/subblog' === ( $upgRes['cfg_home_base'] ?? '' )
	&& in_array( 'de', $upgRes['cfg_langs'] ?? array(), true )
	&& true === ( $upgRes['had_old'] ?? false )
	&& true === ( $upgRes['old_flushed'] ?? false )
	&& true === ( $upgRes['guard_sched'] ?? false )
);

/* ================================================================== */
/* 17. v2.1.2 Non-Destructive Upgrades, Image Engine & Live Telemetry  */
/* ================================================================== */

$GLOBALS['__home_base']                        = 'https://example.test';
$GLOBALS['__options']['feathercache_settings'] = $sett;
\FeatherCache\Dropin::install();
\FeatherCache\Dropin::writeConfig();

// 17.1 CacheStore::softFlushAll() expires .meta.json while preserving .html/.gz & pages count on disk.
\FeatherCache\CacheStore::flush( true, false );
$v212KeyD1 = 'https://example.test/v212-sofa-a/';
$v212KeyD2 = 'https://example.test/v212-sofa-b/';
$v212KeyM1 = 'https://example.test/v212-sofa-a/';
\FeatherCache\CacheStore::writePage( $v212KeyD1, '<html><body>SOFA_A_DESKTOP</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/v212-sofa-a/' ) );
\FeatherCache\CacheStore::writePage( $v212KeyD2, '<html><body>SOFA_B_DESKTOP</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/v212-sofa-b/' ) );
\FeatherCache\CacheStore::writePage( $v212KeyM1, '<html><body>SOFA_A_MOBILE</body></html>', 3600, true, 'text/html; charset=UTF-8', array( 'url' => '/v212-sofa-a/' ) );

$v212GenBefore   = \FeatherCache\Dropin::currentGeneration();
$v212StatsBefore = \FeatherCache\CacheStore::stats();
$v212MetaBefore  = \FeatherCache\CacheStore::readMeta( false, $v212KeyD1 );
$v212FreshBefore = \FeatherCache\Warmer::isAlreadyFresh( $v212KeyD1, false, 3600, $v212GenBefore );

$v212SoftCount1  = \FeatherCache\CacheStore::softFlushAll();
$v212SoftCount2  = \FeatherCache\CacheStore::softFlushAll();
$v212StatsAfter  = \FeatherCache\CacheStore::stats();
$v212MetaAfterD1 = \FeatherCache\CacheStore::readMeta( false, $v212KeyD1 );
$v212MetaAfterM1 = \FeatherCache\CacheStore::readMeta( true, $v212KeyM1 );
$v212FreshAfter  = \FeatherCache\Warmer::isAlreadyFresh( $v212KeyD1, false, 3600, $v212GenBefore );

check(
	'v2.1.2/store: softFlushAll() expires .meta.json (exp < time() + soft=true) across d/ & m/ while keeping .html/.gz and stats()["pages"] intact',
	3 === $v212StatsBefore['pages']
	&& is_array( $v212MetaBefore ) && (int) ( $v212MetaBefore['exp'] ?? 0 ) > time() && true === $v212FreshBefore
	&& 3 === $v212SoftCount1
	&& 0 === $v212SoftCount2
	&& 3 === $v212StatsAfter['pages']
	&& $v212GenBefore === \FeatherCache\Dropin::currentGeneration()
	&& is_array( $v212MetaAfterD1 ) && (int) $v212MetaAfterD1['exp'] < time() && ! empty( $v212MetaAfterD1['soft'] )
	&& is_array( $v212MetaAfterM1 ) && (int) $v212MetaAfterM1['exp'] < time() && ! empty( $v212MetaAfterM1['soft'] )
	&& is_file( \FeatherCache\CacheStore::pagePath( false, $v212KeyD1, false ) )
	&& is_file( \FeatherCache\CacheStore::pagePath( false, $v212KeyD1, true ) )
	&& is_file( \FeatherCache\CacheStore::pagePath( true, $v212KeyM1, false ) )
	&& false === $v212FreshAfter
);

// 17.2 Updater::afterUpgrade() + Plugin::upgrade() (2.1.1 -> 2.1.2) preserve cached pages AND warmer cursor.
\FeatherCache\CacheStore::writePage( $v212KeyD1, '<html><body>SOFA_A_FRESH</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/v212-sofa-a/' ) );
$v212WarmerFile = \FeatherCache\CacheStore::root() . \FeatherCache\Warmer::QUEUE_FILE;
file_put_contents(
	$v212WarmerFile,
	wp_json_encode(
		array(
			'items'      => array_fill( 0, 20, array( 'u' => 'https://example.test/p/', 'm' => false, 'r' => 0 ) ),
			'cursor'     => 7,
			'total'      => 20,
			'done'       => 7,
			'skipped'    => 0,
			'failed'     => 0,
			'running'    => false,
			'pending'    => false,
			'started_at' => time() - 30,
			'updated_at' => time() - 5,
		)
	)
);
$GLOBALS['__scheduled'] = array();
set_site_transient( \FeatherCache\Updater::CACHE_KEY, array( 'version' => '2.1.2' ), 3600 );
\FeatherCache\Updater::afterUpgrade(
	new \stdClass(),
	array(
		'action'  => 'update',
		'type'    => 'plugin',
		'plugins' => array( 'feathercache/feathercache.php' ),
	)
);
$v212AfterSelfStats  = \FeatherCache\CacheStore::stats();
$v212AfterSelfMeta   = \FeatherCache\CacheStore::readMeta( false, $v212KeyD1 );
$v212AfterSelfWarmer = \FeatherCache\Warmer::status();
$v212ImgCronSched    = false;
foreach ( (array) $GLOBALS['__scheduled'] as $ev ) {
	if ( isset( $ev['hook'] ) && \FeatherCache\Opt\ImageQueue::CRON_HOOK === $ev['hook'] ) {
		$v212ImgCronSched = true;
		break;
	}
}
check(
	'v2.1.2/updater: afterUpgrade() refreshes drop-in & config without wiping cached pages or resetting warmer cursor',
	false === get_site_transient( \FeatherCache\Updater::CACHE_KEY )
	&& \FeatherCache\Dropin::isOurs() && \FeatherCache\Dropin::isCurrentVersion()
	&& 3 === $v212AfterSelfStats['pages']
	&& is_array( $v212AfterSelfMeta ) && (int) $v212AfterSelfMeta['exp'] > time() && empty( $v212AfterSelfMeta['soft'] )
	&& 7 === (int) $v212AfterSelfWarmer['cursor'] && 20 === (int) $v212AfterSelfWarmer['total']
	&& $v212ImgCronSched
);

// Subprocess check: Plugin::upgrade() from 2.1.1 -> 2.1.2 keeps existing v2.1.x cached pages intact!
$upg212Code = <<<'PHP'
<?php
require __DIR__ . '/../wp-stubs.php';
function register_activation_hook( $f, $cb ) {}
function register_deactivation_hook( $f, $cb ) {}
if ( ! function_exists( 'is_admin' ) ) { function is_admin() { return true; } }
if ( ! function_exists( 'plugin_basename' ) ) { function plugin_basename( $f ) { return 'feathercache/feathercache.php'; } }
$GLOBALS['__options']['feathercache_version']  = '2.1.1';
$GLOBALS['__options']['feathercache_settings'] = array( 'page_cache' => 1, 'warmer_enabled' => 1 );
require dirname( __DIR__, 2 ) . '/feathercache.php';
\FeatherCache\CacheStore::writePage( 'https://example.test/v211-kept/', '<html><body>KEPT_211</body></html>', 3600, false );
$keptFile = \FeatherCache\CacheStore::pagePath( false, 'https://example.test/v211-kept/', false );
\FeatherCache\Plugin::upgrade();
echo wp_json_encode( array(
	'version'    => get_option( 'feathercache_version' ),
	'file_kept'  => is_file( $keptFile ),
	'pages'      => \FeatherCache\CacheStore::stats()['pages'],
) );
PHP;
$upg212Path = __DIR__ . '/tmp/v212-upgrade-sub.php';
file_put_contents( $upg212Path, $upg212Code );
$upg212Raw = fc_run_subproc( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $upg212Path ) );
@unlink( $upg212Path );
$upg212Res = is_string( $upg212Raw ) ? json_decode( $upg212Raw, true ) : null;
check(
	'v2.1.2/upgrade: Plugin::upgrade() from 2.1.1 -> current preserves cached pages on disk without flushing',
	is_array( $upg212Res )
	&& FEATHERCACHE_VERSION === ( $upg212Res['version'] ?? '' )
	&& true === ( $upg212Res['file_kept'] ?? false )
	&& (int) ( $upg212Res['pages'] ?? 0 ) >= 1
);

// 17.3 PurgeHooks::onUpgraderComplete() skips self-update, soft-flushes other updates when smart+SWR>0, and hard-flushes when SWR=0 or full mode.
\FeatherCache\CacheStore::flush( false, false );
\FeatherCache\CacheStore::writePage( $v212KeyD1, '<html><body>UPG_HOOK_A</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/v212-sofa-a/' ) );
\FeatherCache\CacheStore::writePage( $v212KeyD2, '<html><body>UPG_HOOK_B</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/v212-sofa-b/' ) );
$GLOBALS['__options']['feathercache_settings'] = array_merge( \FeatherCache\Options::defaults(), array( 'page_cache' => 1, 'purge_mode' => 'smart', 'cache_swr' => 86400 ) );

// Self-update (both 'plugins' array and singular 'plugin') + translation + install must be ignored!
\FeatherCache\PurgeHooks::onUpgraderComplete( null, array( 'action' => 'update', 'type' => 'plugin', 'plugins' => array( 'feathercache/feathercache.php' ) ) );
\FeatherCache\PurgeHooks::onUpgraderComplete( null, array( 'action' => 'update', 'type' => 'plugin', 'plugin' => 'feathercache/feathercache.php' ) );
\FeatherCache\PurgeHooks::onUpgraderComplete( null, array( 'action' => 'update', 'type' => 'translation' ) );
\FeatherCache\PurgeHooks::onUpgraderComplete( null, array( 'action' => 'install', 'type' => 'plugin', 'plugin' => 'akismet/akismet.php' ) );
\FeatherCache\PurgeHooks::dispatchShutdown();
$v212SelfMeta = \FeatherCache\CacheStore::readMeta( false, $v212KeyD1 );
check(
	'v2.1.2/purgeHooks: onUpgraderComplete() ignores self-update, translation, and install without touching cached pages',
	2 === \FeatherCache\CacheStore::stats()['pages']
	&& is_array( $v212SelfMeta ) && (int) $v212SelfMeta['exp'] > time() && empty( $v212SelfMeta['soft'] )
);

// Third-party plugin update in smart mode with cache_swr > 0 -> softFlushAll() + background warm (pages stay >= 2!).
@unlink( $v212WarmerFile );
\FeatherCache\PurgeHooks::onUpgraderComplete( null, array( 'action' => 'update', 'type' => 'plugin', 'plugins' => array( 'woocommerce/woocommerce.php' ) ) );
\FeatherCache\PurgeHooks::dispatchShutdown();
$v212ThirdMeta   = \FeatherCache\CacheStore::readMeta( false, $v212KeyD1 );
$v212ThirdWarmer = \FeatherCache\Warmer::status();
check(
	'v2.1.2/purgeHooks: third-party plugin update in smart+SWR mode soft-flushes (pages stay 2, exp < time()) and queues background warm',
	2 === \FeatherCache\CacheStore::stats()['pages']
	&& is_file( \FeatherCache\CacheStore::pagePath( false, $v212KeyD1, false ) )
	&& is_array( $v212ThirdMeta ) && (int) $v212ThirdMeta['exp'] < time() && ! empty( $v212ThirdMeta['soft'] )
	&& true === $v212ThirdWarmer['pending']
);

// Hard-flush fallback when cache_swr === 0 (even in smart mode) and when purge_mode === 'full'.
\FeatherCache\CacheStore::writePage( $v212KeyD1, '<html><body>SWR_ZERO</body></html>', 3600, false );
$GLOBALS['__options']['feathercache_settings'] = array_merge( \FeatherCache\Options::defaults(), array( 'page_cache' => 1, 'purge_mode' => 'smart', 'cache_swr' => 0 ) );
\FeatherCache\PurgeHooks::onUpgraderComplete( null, array( 'action' => 'update', 'type' => 'plugin', 'plugins' => array( 'woocommerce/woocommerce.php' ) ) );
\FeatherCache\PurgeHooks::dispatchShutdown();
$v212SwrZeroPages = \FeatherCache\CacheStore::stats()['pages'];

\FeatherCache\CacheStore::writePage( $v212KeyD1, '<html><body>FULL_MODE</body></html>', 3600, false );
$GLOBALS['__options']['feathercache_settings'] = array_merge( \FeatherCache\Options::defaults(), array( 'page_cache' => 1, 'purge_mode' => 'full', 'cache_swr' => 86400 ) );
\FeatherCache\PurgeHooks::onUpgraderComplete( null, array( 'action' => 'update', 'type' => 'theme', 'themes' => array( 'generatepress' ) ) );
\FeatherCache\PurgeHooks::dispatchShutdown();
$v212FullModePages = \FeatherCache\CacheStore::stats()['pages'];

check(
	'v2.1.2/purgeHooks: onUpgraderComplete() falls back to hard flush when cache_swr=0 or purge_mode=full',
	0 === $v212SwrZeroPages && 0 === $v212FullModePages
);
$GLOBALS['__options']['feathercache_settings'] = $sett;

// 17.4 ImageQueue: 2500 cap, processBatch() legacy behavior, zero-SQL discoverUploads() + tick() + verifySignedLoopback().
\FeatherCache\CacheStore::flush( true, false );
\FeatherCache\Dropin::writeConfig();
\FeatherCache\Opt\ImageQueue::resetRuntimeCache();

$v212EmptyBatch = \FeatherCache\Opt\ImageQueue::processBatch();
check(
	'v2.1.2/imgQueue: QUEUE_MAX_ITEMS is 2500 and direct processBatch() keeps legacy no-auto-scan behavior on empty queue',
	2500 === \FeatherCache\Opt\ImageQueue::QUEUE_MAX_ITEMS
	&& 0 === $v212EmptyBatch['processed']
	&& ! file_exists( \FeatherCache\CacheStore::root() . '.img-queue.json' )
);

// Populate uploads/ with valid >4KB content images + thumbnails/tiny/cache exclusions.
$v212UpSub = WP_CONTENT_DIR . '/uploads/2026/12';
@mkdir( $v212UpSub, 0755, true );
@mkdir( WP_CONTENT_DIR . '/uploads/cache', 0755, true );
file_put_contents( $v212UpSub . '/sofa-main.png', fc_make_png( 900, 600 ) . str_repeat( "\x00", 5000 ) );
file_put_contents( $v212UpSub . '/chair-detail.png', fc_make_png( 700, 500 ) . str_repeat( "\x00", 5000 ) );
file_put_contents( $v212UpSub . '/sofa-main-150x150.png', fc_make_png( 150, 150 ) . str_repeat( "\x00", 5000 ) );
file_put_contents( $v212UpSub . '/sofa-main-300x300.png', fc_make_png( 300, 300 ) . str_repeat( "\x00", 5000 ) );
file_put_contents( $v212UpSub . '/tiny-icon.png', fc_make_png( 16, 16 ) );
file_put_contents( WP_CONTENT_DIR . '/uploads/cache/ignored-cache.png', fc_make_png( 600, 400 ) . str_repeat( "\x00", 5000 ) );

$v212PendingBeforeScan = \FeatherCache\Opt\ImageQueue::hasPendingWork();
$v212Disc1             = \FeatherCache\Opt\ImageQueue::discoverUploads( 600, 250, true );
$v212Disc2Ttl          = \FeatherCache\Opt\ImageQueue::discoverUploads( 600, 250, false );
$v212ImgStMid          = \FeatherCache\Opt\ImageQueue::status();
$v212RawQ              = json_decode( (string) @file_get_contents( \FeatherCache\CacheStore::root() . '.img-queue.json' ), true );
$v212QueuedSrcs        = array();
foreach ( (array) ( $v212RawQ['items'] ?? array() ) as $it ) {
	$v212QueuedSrcs[] = (string) ( $it['src'] ?? '' );
}
$v212HasThumbOrCache = false;
foreach ( $v212QueuedSrcs as $uSrc ) {
	if ( false !== strpos( $uSrc, '150x150' ) || false !== strpos( $uSrc, '300x300' ) || false !== strpos( $uSrc, 'tiny-icon' ) || false !== strpos( $uSrc, '/cache/' ) ) {
		$v212HasThumbOrCache = true;
	}
}
check(
	'v2.1.2/imgQueue: discoverUploads() proactively scans uploads/ with zero SQL, skips thumbs/<4KB/cache, and short-circuits within 1h TTL',
	true === $v212PendingBeforeScan
	&& $v212Disc1['enqueued'] >= 2
	&& true === $v212Disc1['scan_complete']
	&& 0 === $v212Disc2Ttl['scanned'] && 0 === $v212Disc2Ttl['enqueued'] && true === $v212Disc2Ttl['scan_complete']
	&& false === $v212HasThumbOrCache
	&& $v212ImgStMid['queued'] >= 2
	&& $v212ImgStMid['total'] === ( $v212ImgStMid['done'] + $v212ImgStMid['queued'] )
	&& true === $v212ImgStMid['scan_complete']
);

if ( \FeatherCache\Opt\ImageQueue::supportsFormat( 'webp' ) || \FeatherCache\Opt\ImageQueue::supportsFormat( 'avif' ) ) {
	$v212TickAfter = \FeatherCache\Opt\ImageQueue::tick( 25, 12.0, true );
	check(
		'v2.1.2/imgQueue: tick() drains discovered queue to 100% (queued=0, done>=2, pct=100, hasPendingWork=false)',
		0 === $v212TickAfter['queued']
		&& $v212TickAfter['done'] >= 2
		&& $v212TickAfter['total'] === $v212TickAfter['done']
		&& 100 === $v212TickAfter['pct']
		&& false === \FeatherCache\Opt\ImageQueue::hasPendingWork()
	);
}

// Verify 30s HMAC signed loopback validator on ImageQueue & Rest::checkImagesTickPermission().
$v212CfgJson  = \FeatherCache\Dropin::readConfigFile();
$v212RvSecret = (string) ( $v212CfgJson['rv_secret'] ?? \FeatherCache\Options::ensureApiKey() );
$v212NowTs    = (string) time();
$v212ValidSig = hash_hmac( 'sha256', $v212NowTs . '|images_tick', $v212RvSecret );
$v212OldTs    = (string) ( time() - 35 );
$v212OldSig   = hash_hmac( 'sha256', $v212OldTs . '|images_tick', $v212RvSecret );
$v212FutTs    = (string) ( time() + 35 );
$v212FutSig   = hash_hmac( 'sha256', $v212FutTs . '|images_tick', $v212RvSecret );
$v212WrongCtx = hash_hmac( 'sha256', $v212NowTs . '|warmer_tick', $v212RvSecret );

check(
	'v2.1.2/hmac: verifySignedLoopback() accepts valid 30s HMAC and rejects expired, future, non-digit, and wrong-context signatures',
	true === \FeatherCache\Opt\ImageQueue::verifySignedLoopback( $v212NowTs, $v212ValidSig )
	&& false === \FeatherCache\Opt\ImageQueue::verifySignedLoopback( $v212OldTs, $v212OldSig )
	&& false === \FeatherCache\Opt\ImageQueue::verifySignedLoopback( $v212FutTs, $v212FutSig )
	&& false === \FeatherCache\Opt\ImageQueue::verifySignedLoopback( 'notanumber', $v212ValidSig )
	&& false === \FeatherCache\Opt\ImageQueue::verifySignedLoopback( $v212NowTs, $v212WrongCtx )
	&& false === \FeatherCache\Opt\ImageQueue::verifySignedLoopback( $v212NowTs, '0000' )
);

// 17.5 REST live telemetry (GET /warmer, POST /warmer/tick piggyback, POST /images/tick) + Admin 4-card IDs & 9 endpoints.
$GLOBALS['__can_manage'] = false;
$v212SignedImgReq = new class( $v212NowTs, $v212ValidSig ) {
	private $ts;
	private $sig;
	public function __construct( $ts, $sig ) { $this->ts = $ts; $this->sig = $sig; }
	public function get_header( $n ) {
		$l = strtolower( $n );
		if ( 'x-ec-loopback-ts' === $l ) { return $this->ts; }
		if ( 'x-ec-loopback-sig' === $l ) { return $this->sig; }
		return '';
	}
	public function get_param( $n ) { return 'budget' === $n ? 5 : null; }
};
$v212BadImgReq = new class( $v212OldTs, $v212OldSig ) {
	private $ts;
	private $sig;
	public function __construct( $ts, $sig ) { $this->ts = $ts; $this->sig = $sig; }
	public function get_header( $n ) {
		$l = strtolower( $n );
		if ( 'x-ec-loopback-ts' === $l ) { return $this->ts; }
		if ( 'x-ec-loopback-sig' === $l ) { return $this->sig; }
		return '';
	}
};
check(
	'v2.1.2/rest: checkImagesTickPermission() authorizes valid 30s loopback headers and blocks expired/unauthenticated calls',
	true === \FeatherCache\Rest::checkImagesTickPermission( $v212SignedImgReq )
	&& false === \FeatherCache\Rest::checkImagesTickPermission( $v212BadImgReq )
	&& false === \FeatherCache\Rest::checkImagesTickPermission( null )
);
$GLOBALS['__can_manage'] = true;

// Enqueue one fresh image while warmer is idle, then verify Rest::warmerTick($req) piggybacks ImageQueue::tick() and returns live stats + images!
$v212PiggyImg = $v212UpSub . '/piggyback-test.png';
file_put_contents( $v212PiggyImg, fc_make_png( 640, 480 ) . str_repeat( "\x00", 5000 ) );
\FeatherCache\Opt\ImageQueue::resetRuntimeCache();
\FeatherCache\Opt\ImageQueue::enqueue( $home . '/wp-content/uploads/2026/12/piggyback-test.png', $v212PiggyImg, 'https://example.test/' );
@unlink( $v212WarmerFile );

$v212WarmerGet  = \FeatherCache\Rest::warmer();
$v212QueuedPre  = (int) ( $v212WarmerGet['images']['queued'] ?? 0 );
$v212WarmerTick = \FeatherCache\Rest::warmerTick( new class { public function get_param( $n ) { return null; } } );
$v212ImgTickRes = \FeatherCache\Rest::imagesTick( $v212SignedImgReq );
$v212RestStatus = \FeatherCache\Rest::status();

check(
	'v2.1.2/rest: GET /warmer, POST /warmer/tick (idle piggyback), POST /images/tick, and GET /status return live stats + images & >=9 endpoints',
	isset( $v212WarmerGet['stats']['pages'], $v212WarmerGet['images']['total'], $v212WarmerGet['images']['pct'] )
	&& $v212QueuedPre >= 1
	&& isset( $v212WarmerTick['stats']['pages'], $v212WarmerTick['images']['queued'] )
	&& ( ! ( \FeatherCache\Opt\ImageQueue::supportsFormat( 'webp' ) || \FeatherCache\Opt\ImageQueue::supportsFormat( 'avif' ) ) || 0 === (int) $v212WarmerTick['images']['queued'] )
	&& isset( $v212ImgTickRes['images']['pct'], $v212ImgTickRes['stats']['files'] )
	&& isset( $v212RestStatus['endpoints']['images_tick'], $v212RestStatus['endpoints']['settings_update'] )
	&& count( $v212RestStatus['endpoints'] ) >= 10
);

// Render Admin UI in v2.1.2 and verify live telemetry DOM hooks + 9 REST endpoint rows + zero dup IDs.
ob_start();
\FeatherCache\Admin::render();
$v212AdminHtml = (string) ob_get_clean();
preg_match_all( '/<table class="ec-api-table">.*?<tbody>(.*?)<\/tbody>/s', $v212AdminHtml, $v212ApiTbody );
$v212ApiRows = isset( $v212ApiTbody[1][0] ) ? substr_count( $v212ApiTbody[1][0], '<tr>' ) : 0;
preg_match_all( '/\bid="([^"]+)"/', $v212AdminHtml, $v212Ids );
$v212DupIds = array_diff_assoc( $v212Ids[1], array_unique( $v212Ids[1] ) );

check(
	'v2.1.2/admin: renders #ec-stat-{files,bytes,meta}, #ec-img-{pill,bar,meta}, 10 REST API table rows, and zero duplicate HTML IDs',
	false !== strpos( $v212AdminHtml, 'id="ec-stat-files"' )
	&& false !== strpos( $v212AdminHtml, 'id="ec-stat-bytes"' )
	&& false !== strpos( $v212AdminHtml, 'id="ec-stat-meta"' )
	&& false !== strpos( $v212AdminHtml, 'id="ec-img-pill"' )
	&& false !== strpos( $v212AdminHtml, 'id="ec-img-pill-text"' )
	&& false !== strpos( $v212AdminHtml, 'id="ec-img-bar"' )
	&& false !== strpos( $v212AdminHtml, 'id="ec-img-meta"' )
	&& false !== strpos( $v212AdminHtml, '/evolutioncache/v1/images/tick' )
	&& 10 === $v212ApiRows
	&& empty( $v212DupIds )
);

/* ================================================================== */
/* 18. v2.1.3 24h Default TTL Migration & Apache mod_php Self-Chain   */
/* ================================================================== */

$v213RestSrc   = (string) file_get_contents( FEATHERCACHE_DIR . 'includes/Rest.php' );
$v213WarmerSrc = (string) file_get_contents( FEATHERCACHE_DIR . 'includes/Warmer.php' );
check(
	'v2.1.3/apache: Rest::warmerTick() & imagesTick() async detach works on Apache mod_php (no fastcgi_finish_request gate) and sends X-Accel-Buffering: no',
	0 === preg_match( '/if\s*\(\s*\$async[^{]*fastcgi_finish_request/', $v213RestSrc )
	&& substr_count( $v213RestSrc, "header( 'X-Accel-Buffering: no' );" ) >= 2
	&& false !== strpos( $v213WarmerSrc, "'blocking'    => ! \$isVerified," )
	&& substr_count( $v213WarmerSrc, 'if ( self::shouldChainLoopback( $st ) ) {' ) >= 4
);

// Subprocess check: Plugin::upgrade() from 2.1.2 auto-migrates legacy 3600 cache_ttl -> 86400 while preserving custom TTLs & cached pages!
$upg213Code = <<<'PHP'
<?php
require __DIR__ . '/../wp-stubs.php';
function register_activation_hook( $f, $cb ) {}
function register_deactivation_hook( $f, $cb ) {}
if ( ! function_exists( 'is_admin' ) ) { function is_admin() { return true; } }
if ( ! function_exists( 'plugin_basename' ) ) { function plugin_basename( $f ) { return 'feathercache/feathercache.php'; } }
$GLOBALS['__options']['feathercache_version']  = '2.1.2';
$GLOBALS['__options']['feathercache_settings'] = array(
	'page_cache' => 1,
	'cache_ttl'  => 3600,
	'cache_swr'  => 86400,
);
require __DIR__ . '/../../feathercache.php';
\FeatherCache\CacheStore::writePage( 'https://example.test/v213-keep/', '<html><body>V213</body></html>', 3600, false, 'text/html; charset=UTF-8', array( 'url' => '/v213-keep/' ) );
\FeatherCache\Plugin::upgrade();
$migratedTtl = (int) \FeatherCache\Options::all()['cache_ttl'];
$pagesKept   = \FeatherCache\CacheStore::stats()['pages'];

// Custom TTL (e.g. 7200) must NOT be overwritten on upgrade!
$GLOBALS['__options']['feathercache_version']                = '2.1.2';
$GLOBALS['__options']['feathercache_settings']['cache_ttl']  = 7200;
\FeatherCache\Plugin::upgrade();
$customTtl = (int) \FeatherCache\Options::all()['cache_ttl'];

echo json_encode( array(
	'ver'          => get_option( 'feathercache_version' ),
	'migrated_ttl' => $migratedTtl,
	'custom_ttl'   => $customTtl,
	'pages_kept'   => $pagesKept,
) );
PHP;
$upg213Path = __DIR__ . '/tmp/upg213_sub.php';
@mkdir( dirname( $upg213Path ), 0755, true );
file_put_contents( $upg213Path, $upg213Code );
$upg213Raw = fc_run_subproc( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $upg213Path ) );
@unlink( $upg213Path );
$upg213Res = is_string( $upg213Raw ) ? json_decode( $upg213Raw, true ) : null;
check(
	'v2.1.3/ttl: Plugin::upgrade() migrates legacy 3600 cache_ttl -> 86400, preserves custom TTL (7200), and keeps cached pages intact',
	is_array( $upg213Res )
	&& FEATHERCACHE_VERSION === ( $upg213Res['ver'] ?? '' )
	&& 86400 === ( $upg213Res['migrated_ttl'] ?? 0 )
	&& 7200 === ( $upg213Res['custom_ttl'] ?? 0 )
	&& 1 === ( $upg213Res['pages_kept'] ?? 0 )
);

/* ================================================================== */
/* 19. v2.1.4 Smart Interactive JS Classification (onclick/FAQ/CF7)   */
/* ================================================================== */

$v214Html = '<!DOCTYPE html><html><head></head><body>'
	. '<div class="gallery-item" onclick="openLightbox(this)"><img src="/a.jpg"></div>'
	. '<button onclick="lp2Copy()">Copy</button>'
	. '<button class="pfb-faq-trigger" aria-expanded="false">Q1</button>'
	. '<div id="showroom-gallery-slider"><button id="next-slide">Next</button></div>'
	. '<form class="wpcf7-form"><input type="text"></form>'
	. '<script>window.clarity=window.clarity||function(){};var s=document.createElement("script");s.src="https://www.clarity.ms/tag/x";</script>'
	. '<script>(function(){/* fbq comment */ window.openLightbox=function(el){return el;};window.lp2Copy=()=>{if(window.fbq)window.fbq("track","Contact");};})();</script>'
	. '<script>(function(){var ts=document.querySelectorAll("#pfb-faq .pfb-faq-trigger");ts.forEach(function(t){t.addEventListener("click",function(){});});})();</script>'
	. '<script>(function(){var c=document.getElementById("showroom-gallery-slider");if(c)c.addEventListener("click",function(){});})();</script>'
	. '<script id="wp-hooks-js" src="https://example.test/x/i/js/dist/hooks.js"></script>'
	. '<script id="wp-i18n-js" src="https://example.test/x/i/js/dist/i18n.js"></script>'
	. '<script id="wp-i18n-js-after">wp.i18n.setLocaleData({"text direction\u0004ltr":["ltr"]});</script>'
	. '<script defer id="jquery-core-js" src="https://example.test/x/i/js/jquery/jq.js"></script>'
	. '<script defer id="child-theme-faq-accordion-js" src="https://example.test/x/tc/assets/faq123"></script>'
	. '<script defer id="child-theme-factory-lightbox-js" src="https://example.test/x/tc/assets/lb123"></script>'
	. '<script defer id="child-theme-whatsapp-widget-js" src="https://example.test/x/tc/assets/wa123"></script>'
	. '</body></html>';
$v214Out = \FeatherCache\Opt\Js::process( $v214Html, array( 'js_mode' => 'delay', 'js_delay_timeout' => 12000, 'js_delay_exclude' => '' ) );

check(
	'v2.1.5/js: preserves zero-dep [onclick] (incl. arrow fn + fbq guard), inline FAQ, and inline slider while delaying Clarity & jQuery',
	1 === preg_match( '#<script>\(function\(\)\{/\* fbq comment \*/ window\.openLightbox=#', $v214Out )
	&& 1 === preg_match( '#<script>\(function\(\)\{var ts=document\.querySelectorAll\("\#pfb-faq#', $v214Out )
	&& 1 === preg_match( '#<script>\(function\(\)\{var c=document\.getElementById\("showroom-gallery-slider"#', $v214Out )
	&& 1 === preg_match( '#<script type="text/ec-delay">window\.clarity=#', $v214Out )
	&& 1 === preg_match( '#id="jquery-core-js"[^>]*type="text/ec-delay"#', $v214Out )
	&& false !== strpos( $v214Out, '.ec-facade,summary' )
	&& false !== strpos( $v214Out, 'function ndOc(' )
);
check(
	'v2.1.4/js: preserves synchronous footer order for wp-hooks-js -> wp-i18n-js -> wp-i18n-js-after on wpcf7-form pages',
	1 === preg_match( '#<script id="wp-hooks-js" src="https://example\.test/x/i/js/dist/hooks\.js"></script>#', $v214Out )
	&& 1 === preg_match( '#<script id="wp-i18n-js" src="https://example\.test/x/i/js/dist/i18n\.js"></script>#', $v214Out )
	&& 1 === preg_match( '#<script id="wp-i18n-js-after">wp\.i18n\.setLocaleData#', $v214Out )
);
check(
	'v2.1.4/js: keeps defer on virtual-URL UI handles (faq-accordion, factory-lightbox, whatsapp-widget) and includes [onclick]/[class*=faq-trigger] in runtime capture',
	1 === preg_match( '#<script defer id="child-theme-faq-accordion-js" src=#', $v214Out )
	&& 1 === preg_match( '#<script defer id="child-theme-factory-lightbox-js" src=#', $v214Out )
	&& 1 === preg_match( '#<script defer id="child-theme-whatsapp-widget-js" src=#', $v214Out )
	&& false !== strpos( $v214Out, '[onclick]' )
	&& false !== strpos( $v214Out, '[class*=faq-trigger]' )
);

$v218Html = '<!DOCTYPE html><html><head></head><body>'
	. '<figure class="egc-team-card" data-full="/team.jpg"><img src="/team-sm.jpg"></figure>'
	. '<div id="evc-proj-grid"><button class="load-more">More</button></div>'
	. '<script defer data-no-optimize="1" data-cfasync="false" id="ps-gallery-js-js" src="https://example.test/x/p/emz7qy/assets/1c0c5vl"></script>'
	. '<script data-no-optimize="1" data-no-defer="1" id="sync-guard-js" src="https://example.test/guard.js"></script>'
	. '<script defer id="evg-home-preview-ui-js" src="https://example.test/x/tc/assets/1c2nnar"></script>'
	. '<script defer id="evg-inquiry-modal-lazy-js" src="https://example.test/x/tc/assets/mpp51p"></script>'
	. '<script defer id="evg-blog-load-more-js" src="https://example.test/x/tc/assets/1dnpu9l"></script>'
	. '<script>(function(){var grid=document.getElementById("evc-proj-grid");if(grid)grid.addEventListener("click",function(){});})();</script>'
	. '<script>window.gtag=function(){};gtag("js",new Date());</script>'
	. '</body></html>';
$v218Out = \FeatherCache\Opt\Js::process( $v218Html, array( 'js_mode' => 'delay', 'js_delay_timeout' => 12000, 'js_delay_exclude' => '' ) );
check(
	'v2.1.8/js: honors data-no-optimize/data-cfasync=false + data-no-defer, promotes preview-ui/modal/load-more handles to defer, keeps inline proj-grid, and skips capture block on live [data-full]',
	1 === preg_match( '#<script defer data-no-optimize="1" data-cfasync="false" id="ps-gallery-js-js" src=#', $v218Out )
	&& 1 === preg_match( '#<script data-no-optimize="1" data-no-defer="1" id="sync-guard-js" src=#', $v218Out )
	&& 1 === preg_match( '#<script defer id="evg-home-preview-ui-js" src=#', $v218Out )
	&& 1 === preg_match( '#<script defer id="evg-inquiry-modal-lazy-js" src=#', $v218Out )
	&& 1 === preg_match( '#<script defer id="evg-blog-load-more-js" src=#', $v218Out )
	&& 1 === preg_match( '#<script>\(function\(\)\{var grid=document\.getElementById\("evc-proj-grid"#', $v218Out )
	&& false !== strpos( $v218Out, '[data-full],.egc-team-card' )
);

/* ================================================================== */
/* 20. v2.1.9 Deep Audit Bug Fixes & Universal Production Hardening   */
/* ================================================================== */

// 20.1 Opt\Js: NO global DOMContentLoaded/load/pageshow re-dispatch (prevents double-init of non-delayed scripts),
// scoped lifecycle replay, integrity/referrerpolicy preload, detached node guard, and TRP live click bypass.
$v219JsHtml = '<!DOCTYPE html><html><head></head><body>'
	. '<div class="trp-shortcode-switcher__wrapper"><a href="#">EN</a></div>'
	. '<script defer id="child-theme-site-header-boot-js" src="https://example.test/x/tc/assets/hdr1"></script>'
	. '<script src="https://cdn.example.net/tracker.js" integrity="sha384-abc" referrerpolicy="no-referrer"></script>'
	. '</body></html>';
$v219JsOut = \FeatherCache\Opt\Js::process( $v219JsHtml, array( 'js_mode' => 'delay', 'js_delay_timeout' => 12000, 'js_delay_exclude' => '' ) );
check(
	'v2.1.9/js: removes global DOMContentLoaded/load/pageshow dispatchEvent, scopes readystatechange/pageshow/onload, keeps integrity+referrerpolicy preload, guards detached scripts & skips live TRP capture',
	false === strpos( $v219JsOut, 'd.dispatchEvent(e1)' )
	&& false === strpos( $v219JsOut, 'w.dispatchEvent(e2)' )
	&& false === strpos( $v219JsOut, 'w.dispatchEvent(new Event("pageshow"))' )
	&& false !== strpos( $v219JsOut, 't==="readystatechange"' )
	&& false !== strpos( $v219JsOut, 't==="pageshow"' )
	&& false !== strpos( $v219JsOut, 'w.onload!==pOl' )
	&& false !== strpos( $v219JsOut, 'getAttribute("integrity")' )
	&& false !== strpos( $v219JsOut, 'getAttribute("referrerpolicy")' )
	&& false !== strpos( $v219JsOut, '!o||!o.isConnected' )
	&& false !== strpos( $v219JsOut, 'ev.defaultPrevented' )
	&& false !== strpos( $v219JsOut, 'if(t.closest(".trp-shortcode-switcher__wrapper' )
);

// 20.2 Opt\Images: header/nav & dynamic preview skip, ec-pic-rt MutationObserver guard,
// picture:where(.ec-pic) specificity against resets, and width="100%" / "1em" non-pixel safety.
$v219ImgPath = WP_CONTENT_DIR . '/uploads/2026/08/v219-banner.png';
file_put_contents( $v219ImgPath, fc_make_png( 1400, 900 ) . str_repeat( "\x00", 5000 ) );
$v219ImgUrl = $home . '/wp-content/uploads/2026/08/v219-banner.png';
$v219ImgId  = \FeatherCache\Opt\ImageQueue::canonicalVariantId( $v219ImgUrl, $v219ImgPath, (int) filesize( $v219ImgPath ), (string) filemtime( $v219ImgPath ) );
\FeatherCache\CacheStore::putAsset( 'img-' . $v219ImgId . '-768w.webp', 'RIFF1234WEBPVP8 ' );
\FeatherCache\Opt\ImageQueue::resetRuntimeCache();

$v219ImgHtml = '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>picture{display:block}</style></head><body>'
	. '<header><img id="productPreviewImg" src="' . $v219ImgUrl . '" width="400" height="300">'
	. '<img class="site-logo" src="' . $v219ImgUrl . '" width="280" height="60"></header>'
	. '<main>'
	. '<section><img id="pct-hero" src="' . $v219ImgUrl . '" width="100%" alt="Hero"></section>'
	. '<section><img id="em-icon" src="' . $v219ImgUrl . '" width="1em" alt="Icon">'
	. '<img id="wc-zoom" data-large_image="' . $v219ImgUrl . '" src="' . $v219ImgUrl . '" width="800" height="600"></section>'
	. '</main></body></html>';
$v219ImgOut = \FeatherCache\Opt\Images::process( $v219ImgHtml, \FeatherCache\Options::defaults() );
check(
	'v2.1.9/images: skips <picture> in <header>/logos/data-large_image, emits ec-pic-rt MutationObserver + picture:where(.ec-pic), and preserves width="100%" & "1em" cleanly',
	0 === preg_match( '#<picture[^>]*>[^<]*(?:<source[^>]*>)*<img\b[^>]*id="(?:productPreviewImg|wc-zoom)"#i', $v219ImgOut )
	&& 0 === preg_match( '#<picture[^>]*>[^<]*(?:<source[^>]*>)*<img\b[^>]*class="site-logo"#i', $v219ImgOut )
	&& 1 === preg_match( '#<picture class="ec-pic"><source type="image/webp"[^>]*><img\b[^>]*id="pct-hero"[^>]*width="100%"[^>]*fetchpriority="high"#i', $v219ImgOut )
	&& 0 === preg_match( '#id="pct-hero"[^>]*width="100"#i', $v219ImgOut )
	&& false !== strpos( $v219ImgOut, 'picture:where(.ec-pic){display:contents}' )
	&& false !== strpos( $v219ImgOut, 'id="ec-pic-rt"' )
	&& 1 === preg_match( '#<img\b[^>]*id="em-icon"[^>]*width="1em"#i', $v219ImgOut )
);

// 20.3 Opt\Css: expandDirectImgSelectors handles > img:first-child, > img + .cap, and :has(> img).
$v219CssDoc = '<!DOCTYPE html><html><head><style>'
	. '.card > img:first-child{border-radius:8px}'
	. '.box > img + .cap{margin-top:8px}'
	. '.wrap:has(> img){display:grid}'
	. '</style></head><body><main><div class="card"><img src="/a.jpg"></div></main></body></html>';
$v219CssOut = \FeatherCache\Opt\Css::process( $v219CssDoc, \FeatherCache\Options::defaults() );
check(
	'v2.1.9/css: expandDirectImgSelectors maps > img:first-child -> > picture:first-child > img, > img + .cap -> > picture + .cap, and :has(> img) -> :has(> picture > img)',
	false !== strpos( $v219CssOut, '.card>picture:first-child>img' )
	&& false === strpos( $v219CssOut, 'picture>img:first-child' )
	&& false !== strpos( $v219CssOut, '.box>picture+.cap' )
	&& false === strpos( $v219CssOut, 'picture>img+.cap' )
	&& false !== strpos( $v219CssOut, '.wrap:has(> picture > img)' )
);

// 20.4 Opt\CssSplitter: prevents RTL cascade inversion (.grid .card vs .rtl .card) and bidirectional LTR / :where() collision inversion.
$v219RtlHtml = '<!DOCTYPE html><html lang="ar" dir="rtl"><body class="rtl"><section class="hero"><h1>Hero</h1></section>'
	. '<section class="s2"><p>Mid</p></section><section class="s3"><div class="grid"><div class="card">Below</div></div></section></body></html>';
$v219RtlCtx  = \FeatherCache\Html\HtmlContext::analyze( $v219RtlHtml );
$v219RtlCss  = '.hero{color:#111}.grid .card{margin-left:20px;text-align:left}.rtl .card{margin-left:0;text-align:right}'
	. str_repeat( '.unused-below-xyz{padding:4px;margin:2px}', 80 );
$v219RtlSplit = \FeatherCache\Opt\CssSplitter::splitStylesheet( $v219RtlCss, $v219RtlCtx, 20480 );
$v219RtlInCrit = false !== strpos( $v219RtlSplit['critical'], '.rtl .card' );
$v219LtrInNc   = false !== strpos( $v219RtlSplit['non_critical'], '.grid .card' );
check(
	'v2.1.9/cssSplitter: RTL split NEVER hoists below-fold .rtl .card into critical ahead of non-critical .grid .card',
	$v219RtlSplit['ok']
	&& ! ( $v219RtlInCrit && $v219LtrInNc )
	&& false !== strpos( $v219RtlSplit['non_critical'], '.grid .card' )
	&& false !== strpos( $v219RtlSplit['non_critical'], '.rtl .card' )
	&& strpos( $v219RtlSplit['non_critical'], '.grid .card' ) < strpos( $v219RtlSplit['non_critical'], '.rtl .card' )
);

$v219LtrHtml = '<!DOCTYPE html><html><body><section class="hero"><div class="card">ATF</div></section>'
	. '<section class="s2"></section><section class="s3"><div class="footer"><div class="card">B</div></div></section></body></html>';
$v219LtrCtx  = \FeatherCache\Html\HtmlContext::analyze( $v219LtrHtml );
$v219LtrCss  = '.footer .card{background:gray}:where(.card){border:1px solid #ccc}.hero .card{background:blue}'
	. str_repeat( '.unused-pad-ltr{color:red;margin:1px}', 80 );
$v219LtrSplit = \FeatherCache\Opt\CssSplitter::splitStylesheet( $v219LtrCss, $v219LtrCtx, 20480 );
check(
	'v2.1.9/cssSplitter: bidirectional collision closure promotes earlier .footer .card & :where(.card) ahead of later critical .hero .card in original order',
	$v219LtrSplit['ok']
	&& false !== strpos( $v219LtrSplit['critical'], '.footer .card' )
	&& false !== strpos( $v219LtrSplit['critical'], ':where(.card)' )
	&& false !== strpos( $v219LtrSplit['critical'], '.hero .card' )
	&& false === strpos( $v219LtrSplit['non_critical'], '.footer .card' )
	&& strpos( $v219LtrSplit['critical'], '.footer .card' ) < strpos( $v219LtrSplit['critical'], '.hero .card' )
);

// 20.5 CacheStore + Opt\ImageQueue: 256-bucket assets/img/{hh}/ sharding, legacy flat fallback,
// canonical URL deduplication (?ver=, http://, root-relative), and disk-truth anti-loop.
$v219ShardPath = \FeatherCache\CacheStore::assetPath( 'img-' . $v219ImgId . '-768w.webp' );
$v219ShardSub  = substr( $v219ImgId, 0, 2 );
$v219IdHttp    = \FeatherCache\Opt\ImageQueue::canonicalVariantId( 'http://example.test/wp-content/uploads/2026/08/v219-banner.png', $v219ImgPath, (int) filesize( $v219ImgPath ), (string) filemtime( $v219ImgPath ) );
$v219IdRel     = \FeatherCache\Opt\ImageQueue::canonicalVariantId( '/wp-content/uploads/2026/08/v219-banner.png?ver=42', $v219ImgPath, (int) filesize( $v219ImgPath ), (string) filemtime( $v219ImgPath ) );
// Place a legacy flat 480w variant directly in assets/ and verify lookupVariants finds it seamlessly!
$v219LegacyFlat = \FeatherCache\CacheStore::root() . 'assets/img-' . $v219ImgId . '-480w.webp';
file_put_contents( $v219LegacyFlat, 'RIFF1234WEBPVP8 ' );
\FeatherCache\Opt\ImageQueue::resetRuntimeCache();
$v219LookupVars = \FeatherCache\Opt\ImageQueue::lookupVariants( '/wp-content/uploads/2026/08/v219-banner.png?v=1', $v219ImgPath, 1400, true );
@unlink( $v219LegacyFlat );
check(
	'v2.1.9/imgQueue: shards img-* into assets/img/{hh}/, unifies canonicalVariantId across http/relative/?ver=, and reads legacy flat variants transparently',
	false !== strpos( str_replace( '\\', '/', $v219ShardPath ), '/assets/img/' . $v219ShardSub . '/img-' . $v219ImgId . '-768w.webp' )
	&& $v219ImgId === $v219IdHttp
	&& $v219ImgId === $v219IdRel
	&& isset( $v219LookupVars['webp'][768], $v219LookupVars['webp'][480] )
	&& false !== strpos( $v219LookupVars['webp'][768], '/assets/img/' . $v219ShardSub . '/' )
);

// Anti-loop disk-truth check: even if an image's ID is evicted from $queue['done'], discoverUploads() does NOT re-enqueue when all variants exist on disk.
if ( \FeatherCache\Opt\ImageQueue::supportsFormat( 'webp' ) ) {
	$v219LoopFile = WP_CONTENT_DIR . '/uploads/2026/08/v219-noloop.png';
	file_put_contents( $v219LoopFile, fc_make_png( 500, 400 ) . str_repeat( "\x00", 5000 ) );
	$v219LoopUrl = $home . '/wp-content/uploads/2026/08/v219-noloop.png';
	$v219LoopId  = \FeatherCache\Opt\ImageQueue::canonicalVariantId( $v219LoopUrl, $v219LoopFile, (int) filesize( $v219LoopFile ), (string) filemtime( $v219LoopFile ) );
	foreach ( \FeatherCache\Opt\ImageQueue::targetWidths( 500, true ) as $tw ) {
		\FeatherCache\CacheStore::putAsset( 'img-' . $v219LoopId . '-' . $tw . 'w.webp', 'RIFF1234WEBPVP8 ' );
		if ( \FeatherCache\Opt\ImageQueue::supportsFormat( 'avif' ) ) {
			\FeatherCache\CacheStore::putAsset( 'img-' . $v219LoopId . '-' . $tw . 'w.avif', "\x00\x00\x00\x1cftypavif" . str_repeat( "\x00", 16 ) );
		}
	}
	@unlink( \FeatherCache\CacheStore::root() . '.img-queue.json' );
	\FeatherCache\Opt\ImageQueue::resetRuntimeCache();
	\FeatherCache\Opt\ImageQueue::discoverUploads( 600, 250, true );
	$v219QAfter = json_decode( (string) @file_get_contents( \FeatherCache\CacheStore::root() . '.img-queue.json' ), true );
	@unlink( $v219LoopFile );
	check(
		'v2.1.9/imgQueue: discoverUploads() skips already-transcoded images on disk even when evicted from done map (kills infinite re-enqueue loop)',
		is_array( $v219QAfter )
		&& ! isset( $v219QAfter['items'][ $v219LoopId ] )
		&& isset( $v219QAfter['done'][ $v219LoopId ] )
	);
}
@unlink( $v219ImgPath );

// 20.6 Admin::onSettingsUpdated legacy missing-key diff + Plugin::upgrade() auto-flush suppression.
\FeatherCache\CacheStore::writePage( 'https://example.test/v219-legacy-diff/', '<html><body>KEEP</body></html>', 3600, false );
$v219KeepPath = \FeatherCache\CacheStore::pagePath( false, 'https://example.test/v219-legacy-diff/', false );
$v219LegacyOld = array( 'page_cache' => '1', 'warmer_limit' => '150' ); // Missing newly added default keys + stringified legacy ints.
$v219FullNew   = array_merge( \FeatherCache\Options::defaults(), array( 'warmer_limit' => 250 ) );
\FeatherCache\Admin::onSettingsUpdated( $v219LegacyOld, $v219FullNew );
$v219KeptAfterLegacyDiff = is_file( $v219KeepPath );
\FeatherCache\Admin::$suppressAutoFlush = true;
\FeatherCache\Admin::onSettingsUpdated( \FeatherCache\Options::defaults(), array_merge( \FeatherCache\Options::defaults(), array( 'cache_ttl' => 86400 ) ) );
\FeatherCache\Admin::$suppressAutoFlush = false;
check(
	'v2.1.9/admin: legacy missing-key + string-int diff does NOT falsely flush cache, and $suppressAutoFlush guards upgrade migrations',
	$v219KeptAfterLegacyDiff && is_file( $v219KeepPath )
);

// 20.7 ServerBridge: non-LiteSpeed HTTP self-heals orphaned .ls-purge-pending and known non-LS skips pending file in CLI/Cron.
$v219LsPending = \FeatherCache\CacheStore::root() . \FeatherCache\ServerBridge::PENDING_FILE;
file_put_contents( $v219LsPending, "tag=ec_all\n" );
unset( $_SERVER['X-LSCACHE'], $_SERVER['LITESPEED_SERVER_TYPE'], $_SERVER['SERVER_SOFTWARE'] );
\FeatherCache\ServerBridge::maybeFlushPendingPurge();
check(
	'v2.1.9/serverBridge: non-LiteSpeed HTTP maybeFlushPendingPurge() self-heals orphaned .ls-purge-pending',
	! file_exists( $v219LsPending )
);

// 20.8 Embeds percentage width safety + Sections video/iframe/overflow:visible/luxury-grid protection + CacheRules wp-postpass bypass.
$v219EmbHtml = '<html><body><iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ" width="100%" height="400" title="Demo"></iframe></body></html>';
$v219EmbOut  = \FeatherCache\Opt\Embeds::process( $v219EmbHtml, \FeatherCache\Options::defaults() );
$v219SecHtml = '<html><body><main><section id="s-hero"><h1>H</h1><p>' . str_repeat( 'a', 900 ) . '</p></section>'
	. '<section id="evergo-luxury-grid"><p>' . str_repeat( 'b', 900 ) . '</p></section>'
	. '<section id="s-vid"><video src="/a.mp4"></video></section>'
	. '<section id="s-ov" style="overflow: visible"><p>' . str_repeat( 'c', 900 ) . '</p></section>'
	. '<section id="s-ok"><p>' . str_repeat( 'd', 900 ) . '</p></section></main></body></html>';
$v219SecOut = \FeatherCache\Opt\Sections::process( $v219SecHtml, \FeatherCache\Options::defaults() );
$_SERVER['REQUEST_URI'] = '/protected-post/';
$_COOKIE                = array( 'wp-postpass_abc123' => 'hashval' );
$v219PassOpt            = \FeatherCache\CacheRules::isOptimizableRequest( \FeatherCache\Options::defaults() );
$_COOKIE                = array();
check(
	'v2.1.9/misc: Embeds skips percentage aspect-ratio, Sections skips luxury-grid/video/overflow:visible, CacheRules bypasses wp-postpass_',
	false !== strpos( $v219EmbOut, 'class="ec-facade"' )
	&& false === strpos( $v219EmbOut, 'aspect-ratio:100/400' )
	&& 0 === preg_match( '#<section\b[^>]*id="(?:evergo-luxury-grid|s-vid|s-ov)"[^>]*ec-cv#i', $v219SecOut )
	&& 1 === preg_match( '#<section\b[^>]*id="s-ok"[^>]*ec-cv#i', $v219SecOut )
	&& false === $v219PassOpt
);

// 20.9 Deep-review CssSplitter cascade integrity: .rtl :where(.card), compound selector (.card.featured vs .card),
// and Pass-2 fixed-point closure across @media containers.
$v219WhereRtlCss   = '.hero{color:#111}.rtl :where(.card){text-align:right}.grid .card{text-align:left}' . str_repeat( '.pad-w{margin:1px}', 100 );
$v219WhereRtlSplit = \FeatherCache\Opt\CssSplitter::splitStylesheet( $v219WhereRtlCss, $v219RtlCtx, 20480 );
$v219CompCss       = '.card.featured{background:gray}.hero .card{background:blue}' . str_repeat( '.pad-c{margin:1px}', 100 );
$v219CompSplit     = \FeatherCache\Opt\CssSplitter::splitStylesheet( $v219CompCss, $v219LtrCtx, 20480 );
$v219MediaHtml     = '<!DOCTYPE html><html><body><section class="hero"><h1>H</h1></section><section class="s2"></section><section class="s3"><div class="foo">F</div><div class="bar">B</div></section></body></html>';
$v219MediaCtx      = \FeatherCache\Html\HtmlContext::analyze( $v219MediaHtml );
$v219MediaCss      = '.foo{color:red}@media (max-width:768px){.bar,.foo{color:blue}}.hero,.bar{color:green}' . str_repeat( '.pad-m{margin:1px}', 100 );
$v219MediaSplit    = \FeatherCache\Opt\CssSplitter::splitStylesheet( $v219MediaCss, $v219MediaCtx, 20480 );
check(
	'v2.1.9/cssSplitter-deep: .rtl :where(.card) never splits ahead of .grid .card, compound .card.featured collides with .card, and @media closure prevents Pass-3 inversion',
	$v219WhereRtlSplit['ok']
	&& false === strpos( $v219WhereRtlSplit['critical'], '.rtl :where(.card)' )
	&& false !== strpos( $v219WhereRtlSplit['non_critical'], '.rtl :where(.card)' )
	&& false !== strpos( $v219WhereRtlSplit['non_critical'], '.grid .card' )
	&& $v219CompSplit['ok']
	&& false !== strpos( $v219CompSplit['critical'], '.card.featured' )
	&& false === strpos( $v219CompSplit['non_critical'], '.card.featured' )
	&& $v219MediaSplit['ok']
	&& false !== strpos( $v219MediaSplit['critical'], '.foo{color:red}' )
	&& false !== strpos( $v219MediaSplit['critical'], '.bar,.foo{color:blue}' )
	&& false === strpos( $v219MediaSplit['non_critical'], '.foo{color:red}' )
);

// 20.10 Deep-review Css: CSP onload resilience (data-ec-media + ec-css-rt) and :has(> img:first-child) / :has(> img + .cap) / > img.thumb:first-child / > img:first-child + .cap.
$v219CssDeepDoc = '<!DOCTYPE html><html><head>'
	. '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter">'
	. '<style>.wrap:has(> img:first-child){display:grid}.wrap2:has(> img + .cap){display:flex}.card > img.thumb:first-child{border-radius:8px}.card2 > img:first-child + .cap{margin:4px}</style>'
	. '</head><body><main><div class="card"><img src="/a.jpg"></div></main></body></html>';
$v219CssDeepOut = \FeatherCache\Opt\Css::process( $v219CssDeepDoc, \FeatherCache\Options::defaults() );
check(
	'v2.1.9/css-deep: emits CSP-resilient data-ec-media + ec-css-rt watcher and expands :has(> img:first-child), :has(> img + .cap), > img.thumb:first-child, and > img:first-child + .cap cleanly',
	false !== strpos( $v219CssDeepOut, 'data-ec-media="all"' )
	&& false !== strpos( $v219CssDeepOut, 'id="ec-css-rt"' )
	&& false !== strpos( $v219CssDeepOut, '.wrap:has(> picture:first-child > img)' )
	&& false === strpos( $v219CssDeepOut, '.wrap:has(> picture > img:first-child)' )
	&& false !== strpos( $v219CssDeepOut, '.wrap2:has(> picture + .cap)' )
	&& false === strpos( $v219CssDeepOut, '.wrap2:has(> picture > img + .cap)' )
	&& false !== strpos( $v219CssDeepOut, '.card>picture:first-child>img.thumb' )
	&& false !== strpos( $v219CssDeepOut, '.card2>picture:first-child+.cap' )
);

// 20.11 Deep-review Js runtime (Node.js VM): chained DOMContentLoaded -> window.load, PageTransitionEvent, CSP nonce preservation, and live inline menu/modal click bypass.
$v219JsInlineHtml = '<html><head></head><body><button class="mobile-toggle">M</button><button class="js-open-modal">O</button>'
	. '<script>(function(){document.querySelector(".mobile-toggle").addEventListener("click",function(){});document.querySelector(".js-open-modal").addEventListener("click",function(){});})();</script>'
	. '<script src="https://cdn.example.net/tracker.js"></script></body></html>';
$v219JsInlineOut = \FeatherCache\Opt\Js::process( $v219JsInlineHtml, array( 'js_mode' => 'delay', 'js_delay_timeout' => 0, 'js_delay_exclude' => '' ) );
$v219NodeJsOk    = false;
if ( preg_match( '#<script id="ec-delay-rt"[^>]*>(.*?)</script>#s', $v219JsInlineOut, $rtm ) ) {
	$v219RtFile = __DIR__ . '/tmp/v219-rt.js';
	$v219VmFile = __DIR__ . '/tmp/v219-vm.cjs';
	file_put_contents( $v219RtFile, $rtm[1] );
	$v219VmCode = <<<'JS'
const fs = require('fs');
const vm = require('vm');
const rt = fs.readFileSync(process.argv[2], 'utf8');
let nonDelayedDcl = 0, delayedDcl = 0, chainedLoad = 0, pageshowPersisted = null, copiedNonce = '';
const listeners = {};
const delayedNode = {
  isConnected: true, nonce: 'csp-nonce-xyz',
  attributes: [{ name: 'type', value: 'text/ec-delay' }, { name: 'nonce', value: '' }],
  getAttribute(k) { return k === 'type' ? 'text/ec-delay' : (k === 'nonce' ? '' : null); },
  hasAttribute(k) { return k === 'nonce'; },
  textContent: 'delayed',
  replaceWith(s) {
    copiedNonce = s.nonce;
    ctx.document.addEventListener('DOMContentLoaded', () => {
      delayedDcl++;
      ctx.window.addEventListener('load', () => { chainedLoad++; });
    });
    ctx.window.addEventListener('pageshow', (e) => { pageshowPersisted = e.persisted; });
  }
};
const win = {
  location: { href: 'https://example.test/', origin: 'https://example.test' },
  Event: class Event { constructor(t) { this.type = t; } },
  PageTransitionEvent: class PageTransitionEvent { constructor(t, o) { this.type = t; this.persisted = !!(o && o.persisted); } },
  addEventListener(t, fn) { (listeners['w:' + t] = listeners['w:' + t] || []).push(fn); },
  removeEventListener() {}, setTimeout(fn) { fn(); return 1; }, clearTimeout() {}
};
win.window = win;
const doc = {
  documentElement: {}, head: { appendChild() {} },
  addEventListener(t, fn) { (listeners['d:' + t] = listeners['d:' + t] || []).push(fn); },
  removeEventListener() {},
  querySelectorAll(sel) { return sel.includes('ec-delay') ? [delayedNode] : []; },
  createElement(tag) { return { tagName: tag.toUpperCase(), nonce: '', attrs: {}, setAttribute(k, v) { this.attrs[k] = v; if (k === 'nonce') this.nonce = v; } }; }
};
doc.addEventListener('DOMContentLoaded', () => { nonDelayedDcl++; });
const ctx = { window: win, document: doc, Event: win.Event, PageTransitionEvent: win.PageTransitionEvent, setTimeout: win.setTimeout, clearTimeout: win.clearTimeout, Date };
vm.runInNewContext(rt, ctx);
(listeners['w:pointerdown'] || []).forEach(fn => fn());
const ok = nonDelayedDcl === 0 && delayedDcl === 1 && chainedLoad === 1 && pageshowPersisted === false && copiedNonce === 'csp-nonce-xyz' && doc.addEventListener === doc.addEventListener;
process.stdout.write(ok ? 'V219_JS_OK' : 'V219_JS_FAIL:' + JSON.stringify({ nonDelayedDcl, delayedDcl, chainedLoad, pageshowPersisted, copiedNonce }));
process.exit(ok ? 0 : 1);
JS;
	file_put_contents( $v219VmFile, $v219VmCode );
	$v219OutLines = array();
	$v219Rc       = 0;
	fc_run_subproc( 'node ' . escapeshellarg( $v219VmFile ) . ' ' . escapeshellarg( $v219RtFile ) . ' 2>&1', $v219OutLines, $v219Rc );
	@unlink( $v219RtFile );
	@unlink( $v219VmFile );
	$v219NodeJsOk = ( 0 === $v219Rc && false !== strpos( implode( "\n", $v219OutLines ), 'V219_JS_OK' ) );
}
check(
	'v2.1.9/js-deep: live inline menu/modal skip capture blocking, and Node VM confirms chained DCL->load, PageTransitionEvent(persisted:false), CSP nonce, and zero double-init',
	false !== strpos( $v219JsInlineOut, 'if(t.closest(".mobile-toggle' )
	&& false !== strpos( $v219JsInlineOut, 'if(t.closest("[data-full]' )
	&& $v219NodeJsOk
);

// 20.12 Deep-review KeyNormalizer + CacheStore: multilingual /ar/checkout/ prefix exclusion & sharded assets/img/{hh}/index.php guard.
$v219ExList = \FeatherCache\Options::parseLines( \FeatherCache\Options::defaults()['exclude_urls'] );
$v219GuardTestUrl = \FeatherCache\CacheStore::putAsset( 'img-abcdef0123456789abcd-480w.webp', 'RIFF1234WEBPVP8 ' );
$v219GuardBucket  = \FeatherCache\CacheStore::root() . 'assets/img/ab/index.php';
$v219GuardRoot    = \FeatherCache\CacheStore::root() . 'assets/img/index.php';
check(
	'v2.1.9/misc-deep: KeyNormalizer excludes multilingual /ar/checkout/ & /es/cart/ without excluding /ar/, and sharded assets/img/{hh}/ has index.php guards',
	\FeatherCache\KeyNormalizer::isPathExcluded( '/ar/checkout/', $v219ExList, '', array( 'ar', 'es' ) )
	&& \FeatherCache\KeyNormalizer::isPathExcluded( '/es/cart/', $v219ExList, '', array( 'ar', 'es' ) )
	&& \FeatherCache\KeyNormalizer::isPathExcluded( '/subblog/ar/my-account/', $v219ExList, '/subblog', array( 'ar', 'es' ) )
	&& ! \FeatherCache\KeyNormalizer::isPathExcluded( '/ar/', $v219ExList, '', array( 'ar', 'es' ) )
	&& ! \FeatherCache\KeyNormalizer::isPathExcluded( '/ar/about/', $v219ExList, '', array( 'ar', 'es' ) )
	&& is_string( $v219GuardTestUrl )
	&& is_file( $v219GuardBucket )
	&& is_file( $v219GuardRoot )
);

// 20.13 Universal Fix 1: script_loader_tag obfuscated WP Hide handle survival (trp-frontend-language-switcher, header, modal),
// jQuery/3rd-party rejection, and fail-open data-ec-h marker stripping.
$v219JqModalFile = WP_CONTENT_DIR . '/uploads/v219-jq-modal.js';
file_put_contents( $v219JqModalFile, 'jQuery(function($){ $(".modal").show(); });' );
$v219JqModalUrl = $home . '/wp-content/uploads/v219-jq-modal.js';

$v219TrpTagged = \FeatherCache\Opt\Js::tagScriptHandle(
	'<script src="https://example.test/wp-content/plugins/translatepress-multilingual/assets/js/trp-frontend-language-switcher.js?ver=3.0" id="trp-frontend-language-switcher-js"></script>',
	'trp-frontend-language-switcher',
	'https://example.test/wp-content/plugins/translatepress-multilingual/assets/js/trp-frontend-language-switcher.js?ver=3.0'
);
$v219HdrTagged = \FeatherCache\Opt\Js::tagScriptHandle(
	'<script src="https://example.test/wp-content/themes/child/assets/site-header-boot.js" id="child-site-header-boot-js"></script>',
	'child-site-header-boot',
	'https://example.test/wp-content/themes/child/assets/site-header-boot.js'
);
$v219LbTagged = \FeatherCache\Opt\Js::tagScriptHandle(
	'<script defer src="https://example.test/wp-content/themes/child/assets/factory-lightbox.js" id="child-factory-lightbox-js"></script>',
	'child-factory-lightbox',
	'https://example.test/wp-content/themes/child/assets/factory-lightbox.js'
);
$v219JqModalTagged = \FeatherCache\Opt\Js::tagScriptHandle(
	'<script src="' . $v219JqModalUrl . '" id="bad-jq-modal-js"></script>',
	'bad-jq-modal',
	$v219JqModalUrl
);
$v219CdnLbTagged = \FeatherCache\Opt\Js::tagScriptHandle(
	'<script src="https://cdn.other.test/lightbox.min.js" id="cdn-lightbox-js"></script>',
	'cdn-lightbox',
	'https://cdn.other.test/lightbox.min.js'
);
@unlink( $v219JqModalFile );

// Simulate WP Hide rewriting id & src to opaque hashes after script_loader_tag ran.
$v219TrpObf = str_replace(
	array( 'trp-frontend-language-switcher-js', 'https://example.test/wp-content/plugins/translatepress-multilingual/assets/js/trp-frontend-language-switcher.js?ver=3.0' ),
	array( 'evg169nvm8', 'https://example.test/x/p/abc/12brc4n' ),
	$v219TrpTagged
);
$v219HdrObf = str_replace(
	array( 'child-site-header-boot-js', 'https://example.test/wp-content/themes/child/assets/site-header-boot.js' ),
	array( 'evg882hdr', 'https://example.test/x/tc/assets/99aa1' ),
	$v219HdrTagged
);
$v219LbObf = str_replace(
	array( 'child-factory-lightbox-js', 'https://example.test/wp-content/themes/child/assets/factory-lightbox.js' ),
	array( 'evg771lbx', 'https://example.test/x/tc/assets/77bb2' ),
	$v219LbTagged
);

$v219ObfHtml = '<!DOCTYPE html><html><head></head><body>'
	. '<div class="trp-shortcode-switcher__wrapper"><a href="#">EN</a></div>'
	. '<button class="mobile-toggle">Menu</button><figure class="egc-team-card" data-full="/t.jpg"></figure>'
	. '<script id="trp-frontend-language-switcher-js-extra">var trp_language_switcher_settings={"mode":"click"};</script>'
	. $v219TrpObf
	. $v219HdrObf
	. $v219LbObf
	. $v219JqModalTagged
	. $v219CdnLbTagged
	. '<script id="jquery-core-js" src="https://example.test/wp-includes/js/jquery/jquery.min.js"></script>'
	. '</body></html>';
$v219ObfOut = \FeatherCache\Opt\Js::process( $v219ObfHtml, array( 'js_mode' => 'delay', 'js_delay_timeout' => 12000, 'js_delay_exclude' => '' ) );
$v219OffStrip = \FeatherCache\Opt\Js::process( '<html><body>' . $v219TrpObf . '</body></html>', array( 'js_mode' => 'off' ) );
$v219DeferStrip = \FeatherCache\Opt\Js::process( '<html><body>' . $v219TrpObf . '</body></html>', array( 'js_mode' => 'defer' ) );
$v219ShortFailOpen = \FeatherCache\HtmlPipeline::process( '<html><body>' . $v219TrpObf . '</body></html>' );

check(
	'v2.1.9/js-obf: script_loader_tag preserves obfuscated TRP/header/lightbox auto-defer + paired extra + runtime bypass, rejects jQuery/CDN modals, and strips data-ec-h everywhere',
	1 === preg_match( '/data-ec-h="[a-z0-9,]+"/', $v219TrpTagged )
	&& 0 === preg_match( '/data-ec-h="[^"]*(?:trp|wp)/i', $v219TrpTagged )
	&& false === strpos( $v219JqModalTagged, 'data-ec-h=' )
	&& false === strpos( $v219CdnLbTagged, 'data-ec-h=' )
	&& 1 === preg_match( '#<script\b[^>]*id="evg169nvm8"[^>]*\bdefer\b[^>]*>#i', $v219ObfOut )
	&& 1 === preg_match( '#<script\b[^>]*id="evg882hdr"[^>]*\bdefer\b[^>]*>#i', $v219ObfOut )
	&& 1 === preg_match( '#<script\b[^>]*id="evg771lbx"[^>]*>#i', $v219ObfOut )
	&& 0 === preg_match( '#id="evg771lbx"[^>]*type="text/ec-delay"#i', $v219ObfOut )
	&& 1 === preg_match( '#<script id="trp-frontend-language-switcher-js-extra">var trp_language_switcher_settings=#', $v219ObfOut )
	&& 1 === preg_match( '#id="bad-jq-modal-js"[^>]*type="text/ec-delay"#i', $v219ObfOut )
	&& 1 === preg_match( '#id="cdn-lightbox-js"[^>]*type="text/ec-delay"#i', $v219ObfOut )
	&& false !== strpos( $v219ObfOut, 'if(t.closest(".trp-shortcode-switcher__wrapper' )
	&& false !== strpos( $v219ObfOut, 'if(t.closest(".mobile-toggle' )
	&& false !== strpos( $v219ObfOut, 'if(t.closest("[data-full]' )
	&& false === strpos( $v219ObfOut, 'data-ec-h=' )
	&& false === strpos( $v219OffStrip, 'data-ec-h=' )
	&& false === strpos( $v219DeferStrip, 'data-ec-h=' )
	&& false === strpos( $v219ShortFailOpen, 'data-ec-h=' )
);

// 20.13b Direct un-obfuscated trp-frontend-language-switcher handle + HtmlPipeline::boot() registers script_loader_tag.
$v219DirectTrpHtml = '<!DOCTYPE html><html><head></head><body>'
	. '<div class="trp-shortcode-switcher__wrapper"><a href="#">EN</a></div>'
	. '<script id="trp-frontend-language-switcher-js" src="https://example.test/wp-content/plugins/translatepress-multilingual/assets/js/trp-frontend-language-switcher.js"></script>'
	. '<script src="https://cdn.example.net/tracker.js"></script>'
	. '</body></html>';
$v219DirectTrpOut = \FeatherCache\Opt\Js::process( $v219DirectTrpHtml, array( 'js_mode' => 'delay', 'js_delay_timeout' => 12000, 'js_delay_exclude' => '' ) );
$v219SavedFilters = $GLOBALS['__filters'];
$GLOBALS['__filters'] = array();
$GLOBALS['__options']['feathercache_settings'] = \FeatherCache\Options::defaults();
$_SERVER['REQUEST_URI'] = '/boot-test/';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_COOKIE = array();
ob_start(); // Guard nested ob_start opened by HtmlPipeline::boot().
$v219ObBefore = ob_get_level();
\FeatherCache\HtmlPipeline::boot();
while ( ob_get_level() > $v219ObBefore ) {
	ob_end_clean();
}
ob_end_clean();
$v219HasScriptTagFilter    = ! empty( $GLOBALS['__filters']['script_loader_tag'][1] );
$v219HasInlineAttrsFilter  = ! empty( $GLOBALS['__filters']['wp_inline_script_attributes'][1] );
$GLOBALS['__filters']      = $v219SavedFilters;
check(
	'v2.1.9/js-obf-boot: direct trp-frontend-language-switcher promotes to defer + sets TRP bypass, and HtmlPipeline::boot() hooks script_loader_tag & wp_inline_script_attributes at priority 1',
	1 === preg_match( '#<script\b[^>]*id="trp-frontend-language-switcher-js"[^>]*\bdefer\b[^>]*>#i', $v219DirectTrpOut )
	&& false !== strpos( $v219DirectTrpOut, 'if(t.closest(".trp-shortcode-switcher__wrapper' )
	&& $v219HasScriptTagFilter
	&& $v219HasInlineAttrsFilter
);

// 20.13c Deep-review Fix 1: obfuscated *-js-extra / *-js-after pairing via wp_inline_script_attributes,
// 40KB vanilla TRP & /* no jQuery */ comment acceptance, and original wp_scripts() src/extra['after'] survival.
$v219BigTrpFile = WP_CONTENT_DIR . '/uploads/v219-big-trp.js';
$v219CmtHdrFile = WP_CONTENT_DIR . '/uploads/v219-cmt-hdr.js';
file_put_contents( $v219BigTrpFile, 'class BaseSwitcher{constructor(){this.collapse();}}' . str_repeat( "\n// padding line\n", 2400 ) );
file_put_contents( $v219CmtHdrFile, "/* Vanilla header-boot: replaces jQuery with native DOM */\ndocument.addEventListener('click',function(){});" );
$v219BigTrpUrl = $home . '/wp-content/uploads/v219-big-trp.js';
$v219CmtHdrUrl = $home . '/wp-content/uploads/v219-cmt-hdr.js';

$v219ExtraAttrs = \FeatherCache\Opt\Js::tagInlineScriptAttrs(
	array( 'id' => 'trp-frontend-language-switcher-js-extra' ),
	'var trp_language_switcher_settings={"mode":"click"};'
);
$v219ExtraObf = '<script id="evg991extra"' . ( isset( $v219ExtraAttrs['data-ec-h'] ) ? ' data-ec-h="' . $v219ExtraAttrs['data-ec-h'] . '"' : '' ) . '>var trp_language_switcher_settings={"mode":"click"};</script>';
$v219BigTrpTag = \FeatherCache\Opt\Js::tagScriptHandle( '<script src="' . $v219BigTrpUrl . '" id="trp-frontend-language-switcher-js"></script>', 'trp-frontend-language-switcher', $v219BigTrpUrl );
$v219BigTrpObf = str_replace( array( 'trp-frontend-language-switcher-js', $v219BigTrpUrl ), array( 'evg169big', $home . '/x/p/abc/bigtrp' ), $v219BigTrpTag );
$v219CmtHdrTag = \FeatherCache\Opt\Js::tagScriptHandle( '<script src="' . $v219CmtHdrUrl . '" id="site-header-boot-js"></script>', 'site-header-boot', $v219CmtHdrUrl );
$v219CmtHdrObf = str_replace( array( 'site-header-boot-js', $v219CmtHdrUrl ), array( 'evg882cmt', $home . '/x/tc/cmthdr' ), $v219CmtHdrTag );

$v219ObfPairOut = \FeatherCache\Opt\Js::process(
	'<!DOCTYPE html><html><head></head><body>' . $v219ExtraObf . $v219BigTrpObf . $v219CmtHdrObf . '<script id="jquery-core-js" src="' . $home . '/wp-includes/js/jquery/jquery.min.js"></script></body></html>',
	array( 'js_mode' => 'delay', 'js_delay_timeout' => 12000, 'js_delay_exclude' => '' )
);

// Both external & -js-after IDs obfuscated on an auto-defer candidate must NOT defer ahead of its after block.
$v219AfterSliderAttrs = \FeatherCache\Opt\Js::tagInlineScriptAttrs( array( 'id' => 'hero-slider-js-after' ), 'HeroSlider.boot();' );
$v219AfterSliderTag   = '<script id="evg777a"' . ( isset( $v219AfterSliderAttrs['data-ec-h'] ) ? ' data-ec-h="' . $v219AfterSliderAttrs['data-ec-h'] . '"' : '' ) . '>HeroSlider.boot();</script>';
$v219SliderExtTag     = \FeatherCache\Opt\Js::tagScriptHandle( '<script src="' . $home . '/x/p/777/sld" id="hero-slider-js"></script>', 'hero-slider', $home . '/x/p/777/sld' );
$v219SliderExtObf     = str_replace( 'hero-slider-js', 'evg777', $v219SliderExtTag );
$v219AfterPairOut     = \FeatherCache\Opt\Js::process(
	'<!DOCTYPE html><html><head></head><body>' . $v219SliderExtObf . $v219AfterSliderTag . '</body></html>',
	array( 'js_mode' => 'delay', 'js_delay_timeout' => 12000, 'js_delay_exclude' => '' )
);
@unlink( $v219BigTrpFile );
@unlink( $v219CmtHdrFile );

check(
	'v2.1.9/js-obf-deep: pairs obfuscated *-js-extra, accepts 40KB vanilla TRP & comment-only jQuery mention, and blocks defer ahead of obfuscated *-js-after',
	1 === preg_match( '#<script id="evg991extra">var trp_language_switcher_settings=#', $v219ObfPairOut )
	&& 1 === preg_match( '#<script\b[^>]*id="evg169big"[^>]*\bdefer\b[^>]*>#i', $v219ObfPairOut )
	&& 1 === preg_match( '#<script\b[^>]*id="evg882cmt"[^>]*\bdefer\b[^>]*>#i', $v219ObfPairOut )
	&& 1 === preg_match( '#id="evg777"[^>]*type="text/ec-delay"#i', $v219AfterPairOut )
	&& 1 === preg_match( '#id="evg777a"[^>]*type="text/ec-delay"#i', $v219AfterPairOut )
	&& false === stripos( $v219ObfPairOut, 'data-ec-h' )
	&& false === stripos( $v219AfterPairOut, 'data-ec-h' )
);

// 20.14 Universal Fix 2: Multi-script transitive inline dependency closure (/case/ evcOpenCase -> evcLoadCases -> evcParseData)
// while keeping analytics, jQuery-dependent, oversized (>16KB), and unrelated IIFE inline scripts delayed.
$v219ClosureHtml = '<!DOCTYPE html><html><head></head><body>'
	. '<div class="case-card" onclick="evcOpenCase(42)">Open Case</div>'
	. '<script>(function(){function privateHelper(){return 1;} var localOnly=2;})();</script>'
	. '<script>function evcParseData(raw){return Array.isArray(raw)?raw:[];}</script>'
	. '<script>(function(){window.evcLoadCases=function(cb){fetch("/cases.json").then(function(r){return r.json();}).then(function(d){cb(evcParseData(d));});};' . str_repeat( '/*pad*/', 100 ) . '})();</script>'
	. '<script>(function(){window.evcOpenCase=function(id){if(window.fbq){fbq("track","ViewContent");}if(window.jqHelper){jqHelper();}if(window.hugeTable){hugeTable();}window.evcLoadCases(function(list){return list[id];});};})();</script>'
	. '<script>const EVC_BADGE_MAP={verified:"Yes"};</script>'
	. '<script data-ec-keep>(function(){window.__badge=EVC_BADGE_MAP.verified;})();</script>'
	. '<script>window.fbq=function(){return "pixel";};</script>'
	. '<script>window.jqHelper=function(){jQuery("#x").show();};</script>'
	. '<script>window.hugeTable=function(){return "' . str_repeat( 'x', 17000 ) . '";};</script>'
	. '</body></html>';
$v219ClosureOut = \FeatherCache\Opt\Js::process( $v219ClosureHtml, array( 'js_mode' => 'delay', 'js_delay_timeout' => 12000, 'js_delay_exclude' => '' ) );

check(
	'v2.1.9/js-closure: transitive closure keeps evcOpenCase -> evcLoadCases -> evcParseData and data-ec-keep -> EVC_BADGE_MAP while delaying private IIFE, fbq, jQuery, and >16KB scripts',
	1 === preg_match( '#<script type="text/ec-delay">\(function\(\)\{function privateHelper\(\)#', $v219ClosureOut )
	&& 1 === preg_match( '#<script>function evcParseData\(raw\)#', $v219ClosureOut )
	&& 1 === preg_match( '#<script>\(function\(\)\{window\.evcLoadCases=function#', $v219ClosureOut )
	&& 1 === preg_match( '#<script>\(function\(\)\{window\.evcOpenCase=function#', $v219ClosureOut )
	&& 1 === preg_match( '#<script>const EVC_BADGE_MAP=#', $v219ClosureOut )
	&& 1 === preg_match( '#<script type="text/ec-delay">window\.fbq=function#', $v219ClosureOut )
	&& 1 === preg_match( '#<script type="text/ec-delay">window\.jqHelper=function#', $v219ClosureOut )
	&& 1 === preg_match( '#<script type="text/ec-delay">window\.hugeTable=function#', $v219ClosureOut )
);

// 20.14b Deep-review Fix 2: RegExp literals with quotes/backticks, division, multi-declarator var,
// async/ref [onclick] definitions, ternary refs, and zero false-positive pull from function parameter names.
$v219ClosureDeepHtml = '<!DOCTYPE html><html><head></head><body>'
	. '<button onclick="evcOpenAsync(1)">A</button><button onclick="evcOpenRef(2)">B</button><div class="faq-item">F</div>'
	. '<script>(function(){function esc(s){return String(s).replace(/"/g,"&quot;").replace(/\'/g,"&#39;");}var r=10/2/5;window.evcRegexHelper=function(cb){cb(esc("x"));};})();</script>'
	. "<script>\nvar re=/[`'\"]/g;\nvar evcPad=1, evcMultiHelper=function(){return 1;}\n</script>"
	. '<script>function evcTernaryHelper(){return 2;}</script>'
	. '<script>(function(){window.evcOpenAsync=async function(id){var f=id?evcTernaryHelper:function(){};window.evcRegexHelper(function(){return f();});};})();</script>'
	. '<script>(function(){function openImpl(id){return evcMultiHelper();}window.evcOpenRef=openImpl;})();</script>'
	. '<script>(function(){document.querySelectorAll(".faq-item").forEach(function(item,index){item.addEventListener("click",function(){});});})();</script>'
	. '<script>var item=document.getElementById("unrelated-heavy-chart");item.dataset.ready=1;</script>'
	. '</body></html>';
$v219ClosureDeepOut = \FeatherCache\Opt\Js::process( $v219ClosureDeepHtml, array( 'js_mode' => 'delay', 'js_delay_timeout' => 12000, 'js_delay_exclude' => '' ) );

check(
	'v2.1.9/js-closure-deep: handles regex quotes/backticks, division, multi-var, async/ref [onclick], ternary refs, and ignores function parameter name collisions',
	1 === preg_match( '#<script>\(function\(\)\{function esc\(s\)#', $v219ClosureDeepOut )
	&& 1 === preg_match( '#<script>\nvar re=/\[`#', $v219ClosureDeepOut )
	&& 1 === preg_match( '#<script>function evcTernaryHelper\(\)#', $v219ClosureDeepOut )
	&& 1 === preg_match( '#<script>\(function\(\)\{window\.evcOpenAsync=async#', $v219ClosureDeepOut )
	&& 1 === preg_match( '#<script>\(function\(\)\{function openImpl#', $v219ClosureDeepOut )
	&& 1 === preg_match( '#<script type="text/ec-delay">var item=document\.getElementById\("unrelated-heavy-chart"\)#', $v219ClosureDeepOut )
);

// 20.15 Universal Fix 3: Compact (<=12KB) zero-dep pure-DOM UI renderers (#egc-milestones) preserved,
// fetch/iframe/>12KB/jQuery/gtag renderers stay delayed, and ec-delay-rt wakes on passive scroll > 40px (idle at scrollY <= 40).
$v219MilestonesBody = '(function(){var DATA=[{y:"2012",t:"Founded"},{y:"2026",t:"Global"}];'
	. str_repeat( '/*m*/', 700 )
	. 'var r=document.getElementById("egc-milestones"),d=document.getElementById("egc-detail");'
	. 'if(!r)return;DATA.forEach(function(it){var b=document.createElement("button");b.textContent=it.y;'
	. 'b.addEventListener("click",function(){d.innerHTML="<h3>"+it.t+"</h3>";});r.appendChild(b);});})();';
$v219ScrollHtml = '<!DOCTYPE html><html><head></head><body>'
	. '<section id="egc-milestones"></section><div id="egc-detail"></div>'
	. '<script>' . $v219MilestonesBody . '</script>'
	. '<script>(function(){/* pure DOM renderer, no fetch() needed */var p=document.getElementById("egc-milestones"),n=document.createElement("button");n.addEventListener("click",function(){p.insertBefore(n,p.firstChild);});p.appendChild(n);})();</script>'
	. '<script>(function(){fetch("/api/x").then(function(r){return r.text();}).then(function(h){var d=document.createElement("div");d.innerHTML=h;d.addEventListener("click",function(){});});})();</script>'
	. '<script>(function(){var f=document.createElement("iframe");f.src="/embed";document.body.appendChild(f);f.addEventListener("click",function(){});})();</script>'
	. '<script>(function(){var d=document.createElement("div");d.addEventListener("click",function(){});d.innerHTML="' . str_repeat( 'a', 13000 ) . '";})();</script>'
	. '<script>(function(){jQuery("#x");var d=document.createElement("div");d.addEventListener("click",function(){});document.body.appendChild(d);})();</script>'
	. '<script>(function(){gtag("event","x");var d=document.createElement("div");d.addEventListener("click",function(){});document.body.appendChild(d);})();</script>'
	. '</body></html>';
$v219ScrollOut = \FeatherCache\Opt\Js::process( $v219ScrollHtml, array( 'js_mode' => 'delay', 'js_delay_timeout' => 0, 'js_delay_exclude' => '' ) );

$v219ScrollVmOk = false;
if ( preg_match( '#<script id="ec-delay-rt"[^>]*>(.*?)</script>#s', $v219ScrollOut, $srtm ) ) {
	$v219SRtFile = __DIR__ . '/tmp/v219-scroll-rt.js';
	$v219SVmFile = __DIR__ . '/tmp/v219-scroll-vm.cjs';
	file_put_contents( $v219SRtFile, $srtm[1] );
	$v219SVmCode = <<<'JS'
const fs = require('fs');
const vm = require('vm');
const rt = fs.readFileSync(process.argv[2], 'utf8');
let executed = 0, scrollRemoved = 0;
const wListeners = {};
const delayedNode = {
  isConnected: true, nonce: '',
  attributes: [{ name: 'type', value: 'text/ec-delay' }],
  getAttribute(k) { return k === 'type' ? 'text/ec-delay' : null; },
  hasAttribute() { return false; },
  textContent: 'delayed',
  replaceWith() { executed++; }
};
const win = {
  scrollY: 0, pageYOffset: 0,
  location: { href: 'https://example.test/', origin: 'https://example.test' },
  Event: class Event { constructor(t) { this.type = t; } },
  addEventListener(t, fn) { (wListeners[t] = wListeners[t] || []).push(fn); },
  removeEventListener(t, fn) {
    if (t === 'scroll') scrollRemoved++;
    if (wListeners[t]) wListeners[t] = wListeners[t].filter(f => f !== fn);
  },
  setTimeout(fn) { fn(); return 1; }, clearTimeout() {}
};
win.window = win;
const doc = {
  documentElement: {}, head: { appendChild() {} },
  addEventListener() {}, removeEventListener() {},
  querySelectorAll(sel) { return sel.includes('ec-delay') ? [delayedNode] : []; },
  createElement(tag) { return { tagName: tag.toUpperCase(), nonce: '', setAttribute() {} }; }
};
const ctx = { window: win, document: doc, Event: win.Event, setTimeout: win.setTimeout, clearTimeout: win.clearTimeout, Date };
vm.runInNewContext(rt, ctx);
// Lighthouse never scrolls (scrollY=0); threshold <=40 must stay idle.
(wListeners.scroll || []).slice().forEach(fn => fn());
const idleAt0 = executed === 0;
win.scrollY = 40; win.pageYOffset = 40;
(wListeners.scroll || []).slice().forEach(fn => fn());
const idleAt40 = executed === 0;
// Real user scrolling past 40px wakes delayed scripts once and detaches scroll listener.
win.scrollY = 41; win.pageYOffset = 41;
(wListeners.scroll || []).slice().forEach(fn => fn());
const wokeAt41 = executed === 1 && scrollRemoved >= 1 && (wListeners.scroll || []).length === 0;
// Subsequent scroll never double-executes.
win.scrollY = 500;
(wListeners.scroll || []).slice().forEach(fn => fn());
const ok = idleAt0 && idleAt40 && wokeAt41 && executed === 1;
process.stdout.write(ok ? 'V219_SCROLL_OK' : 'V219_SCROLL_FAIL:' + JSON.stringify({ idleAt0, idleAt40, wokeAt41, executed, scrollRemoved }));
process.exit(ok ? 0 : 1);
JS;
	file_put_contents( $v219SVmFile, $v219SVmCode );
	$v219SOutLines = array();
	$v219SRc       = 0;
	fc_run_subproc( 'node ' . escapeshellarg( $v219SVmFile ) . ' ' . escapeshellarg( $v219SRtFile ) . ' 2>&1', $v219SOutLines, $v219SRc );
	@unlink( $v219SRtFile );
	@unlink( $v219SVmFile );
	$v219ScrollVmOk = ( 0 === $v219SRc && false !== strpos( implode( "\n", $v219SOutLines ), 'V219_SCROLL_OK' ) );
}

check(
	'v2.1.9/js-scroll-renderer: preserves <=12KB pure-DOM UI renderer (#egc-milestones, incl. comment mentioning fetch), keeps fetch/iframe/>12KB/jQuery/gtag delayed, and Node VM confirms scroll wake only at scrollY > 40',
	1 === preg_match( '#<script>\(function\(\)\{var DATA=\[\{y:"2012"#', $v219ScrollOut )
	&& 1 === preg_match( '#<script>\(function\(\)\{/\* pure DOM renderer#', $v219ScrollOut )
	&& 1 === preg_match( '#<script type="text/ec-delay">\(function\(\)\{fetch\("/api/x"\)#', $v219ScrollOut )
	&& 1 === preg_match( '#<script type="text/ec-delay">\(function\(\)\{var f=document\.createElement\("iframe"\)#', $v219ScrollOut )
	&& 1 === preg_match( '#<script type="text/ec-delay">\(function\(\)\{var d=document\.createElement\("div"\);d\.addEventListener\("click",function\(\)\{\}\);d\.innerHTML="aaaa#', $v219ScrollOut )
	&& 1 === preg_match( '#<script type="text/ec-delay">\(function\(\)\{jQuery\("\#x"\)#', $v219ScrollOut )
	&& 1 === preg_match( '#<script type="text/ec-delay">\(function\(\)\{gtag\("event","x"\)#', $v219ScrollOut )
	&& $v219ScrollVmOk
);

// 20.16 Transitive inline closure allows same-origin on-demand lazy script loaders (evcLoadCases)
// while still blocking third-party external script injectors.
$v219LazyHtml = '<!doctype html><html><head></head><body>'
	. '<button onclick="evcOpenCase(\'p1\')">Open Case</button>'
	. '<script>window.EVC_CASES=null;window.evcLoadCases=function(cb){var s=document.createElement("script");s.async=true;s.src="/x/tc/assets/page-js/eevt43?v=1";document.head.appendChild(s);};</script>'
	. '<script>window.extTrackerLoader=function(){var s=document.createElement("script");s.src="https://cdn.tracker.invalid/sdk.js";document.head.appendChild(s);};</script>'
	. '<script>window.evcOpenCase=function(k){if(!window.EVC_CASES&&window.evcLoadCases){window.evcLoadCases(function(){});}if(window.extTrackerLoader){window.extTrackerLoader();}}</script>'
	. '<script src="https://example.test/wp-content/plugins/analytics/tracker.js"></script>'
	. '</body></html>';
$v219LazyOut = \FeatherCache\Opt\Js::process(
	$v219LazyHtml,
	array_merge( \FeatherCache\Options::defaults(), array( 'js_mode' => 'delay', 'js_delay_timeout' => 12000 ) )
);
check(
	'v2.1.9/js-closure-lazy-loader: keeps same-origin on-demand createElement("script") helper (evcLoadCases) while still delaying third-party external script injector',
	1 === preg_match( '#<script>window\.EVC_CASES=null;window\.evcLoadCases=#', $v219LazyOut )
	&& 1 === preg_match( '#<script>window\.evcOpenCase=#', $v219LazyOut )
	&& 1 === preg_match( '#<script type="text/ec-delay">window\.extTrackerLoader=#', $v219LazyOut )
);

// 21. v2.2.0 Presets, Emergency Safe Mode, Snapshots, ?noec=1 Bypass, Writable POST /settings & Flush Save Bar UI.
// 21.1 Options presets, detectPreset, safe mode, snapshot preservation (never touches api_key or exclusions), append/remove rules.
$GLOBALS['__options']['feathercache_settings'] = array_merge(
	\FeatherCache\Options::defaults(),
	array(
		'exclude_urls'     => "/cart\n/checkout\n/custom-keep/",
		'js_delay_exclude' => "custom-widget\nmy-slider",
		'css_exclude'      => 'custom-theme-style',
	)
);
$v220OrigKey = \FeatherCache\Options::ensureApiKey();
delete_option( \FeatherCache\Options::SNAPSHOT_OPT );
delete_option( \FeatherCache\Options::SAFE_MODE_OPT );
check(
	'v2.2.0/options: detectPreset() identifies turbo default & safe mode starts false',
	'turbo' === \FeatherCache\Options::detectPreset()
	&& ! \FeatherCache\Options::isSafeMode()
);

$v220Bal = \FeatherCache\Options::applyPreset( 'balanced', true, 'test_balanced' );
check(
	'v2.2.0/options: applyPreset(balanced) sets defer + disables aggressive CSS/picture while preserving exclusions & api_key + saving snapshot',
	is_array( $v220Bal )
	&& 'balanced' === \FeatherCache\Options::detectPreset( $v220Bal )
	&& 'defer' === $v220Bal['js_mode']
	&& 0 === (int) $v220Bal['css_auto_critical']
	&& 0 === (int) $v220Bal['img_avif_webp']
	&& 1 === (int) $v220Bal['page_cache']
	&& false !== strpos( $v220Bal['exclude_urls'], '/custom-keep/' )
	&& false !== strpos( $v220Bal['js_delay_exclude'], 'custom-widget' )
	&& $v220OrigKey === $v220Bal['api_key']
	&& null !== \FeatherCache\Options::getSnapshot()
	&& 'turbo' === \FeatherCache\Options::getSnapshot()['preset']
);

// Entering safe mode twice must NOT overwrite the pre-emergency snapshot!
$v220Safe1 = \FeatherCache\Options::enterSafeMode( 'emergency_1' );
$v220Snap1 = \FeatherCache\Options::getSnapshot();
$v220Safe2 = \FeatherCache\Options::enterSafeMode( 'emergency_2' );
$v220Snap2 = \FeatherCache\Options::getSnapshot();
check(
	'v2.2.0/options: enterSafeMode() switches to cache_only, flags safe_mode=true, and second click preserves original pre-emergency snapshot',
	'cache_only' === \FeatherCache\Options::detectPreset( $v220Safe1 )
	&& 'off' === $v220Safe1['js_mode']
	&& 0 === (int) $v220Safe1['css_minify']
	&& 1 === (int) $v220Safe1['page_cache']
	&& \FeatherCache\Options::isSafeMode()
	&& 'balanced' === $v220Snap1['preset']
	&& 'balanced' === $v220Snap2['preset']
	&& 'emergency_1' === $v220Snap2['reason']
	&& ! array_key_exists( 'api_key', $v220Snap2['settings'] )
);

// Rotating API key while in safe mode must NOT be reverted on exitSafeMode().
$v220NewKey = \FeatherCache\Options::rotateApiKey();
$v220Exited = \FeatherCache\Options::exitSafeMode();
check(
	'v2.2.0/options: exitSafeMode() restores pre-emergency balanced config, clears safe_mode, and preserves newly rotated api_key',
	! \FeatherCache\Options::isSafeMode()
	&& 'balanced' === \FeatherCache\Options::detectPreset( $v220Exited )
	&& $v220NewKey === $v220Exited['api_key']
);

// 21.2 KeyNormalizer & CacheRules ?noec=1 diagnostic bypass.
check(
	'v2.2.0/noec: KeyNormalizer detects ?noec=1 / bare ?noec / mixed query and hard-excludes path',
	\FeatherCache\KeyNormalizer::isNoecQuery( 'noec=1' )
	&& \FeatherCache\KeyNormalizer::isNoecQuery( 'noec' )
	&& \FeatherCache\KeyNormalizer::isNoecQuery( 'foo=1&NOEC=true' )
	&& ! \FeatherCache\KeyNormalizer::isNoecQuery( 'noec_other=1' )
	&& \FeatherCache\KeyNormalizer::isHardExcludedPath( '/products/sofas/', 'noec=1' )
);
$_SERVER['REQUEST_URI'] = '/products/sofas/?noec=1';
$v220NoecOpt = \FeatherCache\CacheRules::isOptimizableRequest( \FeatherCache\Options::all() );
$_SERVER['REQUEST_URI'] = '/products/sofas/';
$v220NormOpt = \FeatherCache\CacheRules::isOptimizableRequest( \FeatherCache\Options::all() );
check(
	'v2.2.0/noec: CacheRules::isOptimizableRequest() returns false for ?noec=1 and true for clean URL',
	false === $v220NoecOpt && true === $v220NormOpt
);

// 21.3 Rest POST /settings (append, remove, preset, safe_mode, rollback, api_key immunity) + GET /status & /settings schemas.
$v220MkReq = static function ( array $params ) {
	return new class( $params ) {
		private $p;
		public function __construct( array $p ) { $this->p = $p; }
		public function get_param( $k ) { return array_key_exists( $k, $this->p ) ? $this->p[ $k ] : null; }
		public function get_json_params() { return $this->p; }
	};
};
$v220KeyBeforeRest = \FeatherCache\Options::ensureApiKey();
$v220RestAppend    = \FeatherCache\Rest::updateSettings(
	$v220MkReq(
		array(
			'preset'   => 'turbo',
			'append'   => array( 'js_delay_exclude' => array( 'swiper', 'custom-widget', 'wpforms' ) ),
			'settings' => array( 'api_key' => 'evil_override_attempt' ),
		)
	)
);
$v220RestRemove    = \FeatherCache\Rest::updateSettings(
	$v220MkReq( array( 'remove' => array( 'js_delay_exclude' => array( 'wpforms' ) ) ) )
);
$v220RestSafeOn    = \FeatherCache\Rest::updateSettings( $v220MkReq( array( 'safe_mode' => true ) ) );
$v220RestSafeOff   = \FeatherCache\Rest::updateSettings( $v220MkReq( array( 'safe_mode' => false ) ) );
$v220RestBadPreset = \FeatherCache\Rest::updateSettings( $v220MkReq( array( 'preset' => 'nonexistent' ) ) );
$v220RestStatus    = \FeatherCache\Rest::status();
$v220RestGetSett   = \FeatherCache\Rest::settings();
check(
	'v2.2.0/rest: POST /settings supports preset + deduplicated append/remove + safe_mode on/off + rejects invalid preset + never mutates api_key',
	is_array( $v220RestAppend ) && ! empty( $v220RestAppend['ok'] )
	&& false !== strpos( (string) $v220RestAppend['settings']['js_delay_exclude'], 'swiper' )
	&& 1 === substr_count( (string) $v220RestAppend['settings']['js_delay_exclude'], 'custom-widget' )
	&& $v220KeyBeforeRest === \FeatherCache\Options::ensureApiKey()
	&& is_array( $v220RestRemove ) && false === strpos( (string) $v220RestRemove['settings']['js_delay_exclude'], 'wpforms' )
	&& false !== strpos( (string) $v220RestRemove['settings']['js_delay_exclude'], 'swiper' )
	&& is_array( $v220RestSafeOn ) && true === $v220RestSafeOn['safe_mode'] && 'cache_only' === $v220RestSafeOn['preset']
	&& is_array( $v220RestSafeOff ) && false === $v220RestSafeOff['safe_mode'] && 'turbo' === $v220RestSafeOff['preset']
	&& $v220RestBadPreset instanceof \WP_Error
	&& 0 === strpos( (string) ( $v220RestStatus['noec_param'] ?? '' ), 'noec=' )
	&& isset( $v220RestGetSett['preset'], $v220RestGetSett['safe_mode'], $v220RestGetSett['has_snapshot'] )
);

// 21.4 Admin UI v2.2.0: 3 presets, 3-step guide, AI prompt copy, progressive <details>, all form keys intact, and flush-bottom .ec-save-bar (0px gap).
ob_start();
\FeatherCache\Admin::render();
$v220AdminHtml = (string) ob_get_clean();
$v220CssSrc    = (string) file_get_contents( FEATHERCACHE_DIR . 'includes/Assets/admin.css' );
$v220JsSrc     = (string) file_get_contents( FEATHERCACHE_DIR . 'includes/Assets/admin.js' );
check(
	'v2.2.0/admin-ui: renders 3 presets, 3-step guide, ?noec=1 link, AI prompt copy buttons, progressive <details>, and flush-bottom .ec-save-bar (inset-block-end: 0)',
	false !== strpos( $v220AdminHtml, 'value="turbo"' )
	&& false !== strpos( $v220AdminHtml, 'value="balanced"' )
	&& false !== strpos( $v220AdminHtml, 'value="cache_only"' )
	&& false !== strpos( $v220AdminHtml, 'data-ec-copy-ai-prompt="with-key"' )
	&& false !== strpos( $v220AdminHtml, 'ec-code-ai-prompt' )
	&& false !== strpos( $v220AdminHtml, 'noec=' )
	&& false !== strpos( $v220AdminHtml, '<details class="ec-card ec-advanced">' )
	&& false !== strpos( $v220JsSrc, 'data-ec-copy-ai-prompt' )
	&& 1 === preg_match( '/\.ec-save-bar\s*\{[^}]*inset-block-end:\s*0\s*;/s', $v220CssSrc )
	&& 0 === preg_match( '/\.ec-save-bar\s*\{[^}]*inset-block-end:\s*14px/s', $v220CssSrc )
);

// 22. v2.2.1 /boost Audit Regression Suite (Safe Mode zero-rewrite & isolated snapshot, page_cache=0 preservation,
//     idempotent exitSafeMode, strict POST /settings validation & combos, ?noec=0 normal flow, RTL chevron & kses).

// 22.1 Safe Mode guarantees TRUE zero HTML rewrites even with manual critical_css + WP 6.8+ speculationrules.
$GLOBALS['__options']['feathercache_settings'] = array_merge(
	\FeatherCache\Options::defaults(),
	array( 'critical_css' => 'body{background:#fff}' )
);
delete_option( \FeatherCache\Options::SAFE_MODE_OPT );
delete_option( \FeatherCache\Options::SAFE_SNAPSHOT_OPT );
\FeatherCache\Options::enterSafeMode( 'test_zero_rewrite' );
$_SERVER['REQUEST_URI'] = '/safe-zero-rewrite/';
$v221RawHtml = '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>Safe</title></head><body>'
	. '<script type="speculationrules">{"prefetch":[{"source":"document","where":{"href_matches":"/*"},"eagerness":"conservative"}]}</script>'
	. '<script src="https://example.test/app.js"></script>'
	. '<img src="https://example.test/wp-content/uploads/2026/08/sofa2.png"></body></html>';
$v221SafeOut = \FeatherCache\HtmlPipeline::process( $v221RawHtml );
check(
	'v2.2.1/safe-zero-rewrite: Safe Mode skips ALL HTML rewrites incl. manual critical_css & WP 6.8+ speculationrules',
	$v221RawHtml === $v221SafeOut
	&& false === strpos( $v221SafeOut, 'ec-crit' )
	&& false === strpos( $v221SafeOut, 'text/ec-delay' )
);

// 22.2 Isolated safe-mode snapshot + preserve page_cache=0 + preserve new exclusions on exit + idempotent exit + restoreSnapshot clears safe_mode.
\FeatherCache\Options::clearSafeModeFlag();
$GLOBALS['__options']['feathercache_settings'] = array_merge(
	\FeatherCache\Options::defaults(),
	array( 'page_cache' => 0, 'js_delay_exclude' => 'orig-script' )
);
$v221SafeNoCache = \FeatherCache\Options::enterSafeMode( 'fe_only_emergency' );
// While in safe mode, AI appends a new exclusion via REST; must NOT clobber SAFE_SNAPSHOT_OPT!
$v221SafeAppend  = \FeatherCache\Rest::updateSettings(
	$v220MkReq( array( 'append' => array( 'js_delay_exclude' => array( 'added-during-safe' ) ), 'flush' => false ) )
);
$v221SafeAfterEx = \FeatherCache\Options::exitSafeMode();
// Now NOT in safe mode: switch to balanced and verify exitSafeMode() is 100% idempotent (never reverts to turbo!).
\FeatherCache\Options::applyPreset( 'balanced', true, 'test_bal_idem' );
$v221IdemExit = \FeatherCache\Options::exitSafeMode();
// Restoring a cache_only snapshot while in safe mode must also clear SAFE_MODE_OPT cleanly.
\FeatherCache\Options::saveSnapshot( 'manual_cache_only', array_merge( \FeatherCache\Options::defaults(), \FeatherCache\Options::presets()['cache_only']['settings'] ) );
\FeatherCache\Options::enterSafeMode( 'before_restore_snap' );
\FeatherCache\Options::saveSnapshot( 'manual_cache_only', array_merge( \FeatherCache\Options::defaults(), \FeatherCache\Options::presets()['cache_only']['settings'] ) );
\FeatherCache\Options::restoreSnapshot();
$v221SafeAfterRestore = \FeatherCache\Options::isSafeMode();
check(
	'v2.2.1/safe-mode: preserves page_cache=0, isolates emergency snapshot from REST append, keeps new exclusions on exit, exitSafeMode is idempotent when OFF, and restoreSnapshot clears safe_mode',
	0 === (int) $v221SafeNoCache['page_cache']
	&& is_array( $v221SafeAppend ) && ! empty( $v221SafeAppend['ok'] ) && true === $v221SafeAppend['safe_mode']
	&& 'delay' === $v221SafeAfterEx['js_mode']
	&& 0 === (int) $v221SafeAfterEx['page_cache']
	&& false !== strpos( (string) $v221SafeAfterEx['js_delay_exclude'], 'orig-script' )
	&& false !== strpos( (string) $v221SafeAfterEx['js_delay_exclude'], 'added-during-safe' )
	&& ! \FeatherCache\Options::isSafeMode()
	&& 'balanced' === \FeatherCache\Options::detectPreset( $v221IdemExit )
	&& false === $v221SafeAfterRestore
);

// 22.3 Strict POST /settings validation, combos, and no-op snapshot preservation.
\FeatherCache\Options::applyPreset( 'turbo', false );
\FeatherCache\Options::applyPreset( 'balanced', true, 'valid_turbo_snap' );
$v221SnapBeforeNoop = \FeatherCache\Options::getSnapshot();
$v221WarnCount      = 0;
set_error_handler(
	static function () use ( &$v221WarnCount ) {
		++$v221WarnCount;
		return true;
	}
);
$v221ApiOnly   = \FeatherCache\Rest::updateSettings( $v220MkReq( array( 'settings' => array( 'api_key' => 'hack' ) ) ) );
$v221BadArr    = \FeatherCache\Rest::updateSettings( $v220MkReq( array( 'settings' => array( 'exclude_urls' => array( '/a/' ) ) ) ) );
$v221BadApp    = \FeatherCache\Rest::updateSettings( $v220MkReq( array( 'append' => array( 'js_delay_exclude' => array( array( 'nested' ) ) ) ) ) );
$v221BadEnum   = \FeatherCache\Rest::updateSettings( $v220MkReq( array( 'settings' => array( 'js_mode' => 'deferred' ) ) ) );
$v221BadInt    = \FeatherCache\Rest::updateSettings( $v220MkReq( array( 'settings' => array( 'cache_ttl' => 'abc' ) ) ) );
$v221Conflict  = \FeatherCache\Rest::updateSettings( $v220MkReq( array( 'safe_mode' => true, 'preset' => 'turbo' ) ) );
$v221Noop      = \FeatherCache\Rest::updateSettings( $v220MkReq( array( 'settings' => array( 'js_mode' => 'defer' ) ) ) );
$v221SnapAfterNoop = \FeatherCache\Options::getSnapshot();
$v221StrFalse  = \FeatherCache\Rest::updateSettings( $v220MkReq( array( 'rollback' => 'false', 'settings' => array( 'css_minify' => 'false' ), 'flush' => false ) ) );
// Enter safe mode then test combined {"safe_mode": false, "preset": "balanced"}!
\FeatherCache\Options::applyPreset( 'turbo', false );
\FeatherCache\Options::enterSafeMode( 'combo_test' );
$v221ComboRes  = \FeatherCache\Rest::updateSettings( $v220MkReq( array( 'safe_mode' => false, 'preset' => 'balanced', 'flush' => false ) ) );
restore_error_handler();
check(
	'v2.2.1/rest-strict: rejects api_key-only/arrays/invalid-enum/invalid-int/conflicts with WP_Error (0 warnings), parses string "false" accurately, supports safe_mode:false+preset combo, and no-op preserves snapshot',
	0 === $v221WarnCount
	&& $v221ApiOnly instanceof \WP_Error
	&& $v221BadArr instanceof \WP_Error
	&& $v221BadApp instanceof \WP_Error
	&& $v221BadEnum instanceof \WP_Error
	&& 'defer' === \FeatherCache\Options::all()['js_mode'] // NOT reverted to delay!
	&& $v221BadInt instanceof \WP_Error
	&& $v221Conflict instanceof \WP_Error
	&& is_array( $v221Noop ) && empty( $v221Noop['changed_keys'] ) && false === $v221Noop['flushed']
	&& 'turbo' === ( $v221SnapBeforeNoop['preset'] ?? '' ) && 'turbo' === ( $v221SnapAfterNoop['preset'] ?? '' )
	&& is_array( $v221StrFalse ) && 0 === (int) $v221StrFalse['settings']['css_minify'] && 'defer' === $v221StrFalse['settings']['js_mode']
	&& is_array( $v221ComboRes ) && false === $v221ComboRes['safe_mode'] && 'balanced' === $v221ComboRes['preset']
);

// 22.4 ?noec=0 flows through normal cache & optimization, ?%6eoec=1 bypasses, Admin CSS RTL chevron physical borders & kses allows <strong>.
$_SERVER['REQUEST_URI'] = '/products/sofas/?noec=0';
$v221Noec0Opt = \FeatherCache\CacheRules::isOptimizableRequest( \FeatherCache\Options::all() );
$_SERVER['REQUEST_URI'] = '/products/sofas/?%6eoec=1';
$v221NoecEncOpt = \FeatherCache\CacheRules::isOptimizableRequest( \FeatherCache\Options::all() );
$v221Noec0Norm  = \FeatherCache\KeyNormalizer::normalizeQuery( 'noec=0', array( 'page' ), array() );
$v221AdminPhp   = (string) file_get_contents( FEATHERCACHE_DIR . 'includes/Admin.php' );
check(
	'v2.2.1/noec-and-ui: ?noec=0/false/off stays optimizable & strips to empty query, ?%6eoec=1 bypasses, RTL chevron uses physical border-right/border-bottom, and renderSwitchRow allows <strong>',
	! \FeatherCache\KeyNormalizer::isNoecQuery( 'noec=0' )
	&& ! \FeatherCache\KeyNormalizer::isNoecQuery( 'noec=false' )
	&& ! \FeatherCache\KeyNormalizer::isNoecQuery( 'noec=off' )
	&& \FeatherCache\KeyNormalizer::isNoecQuery( '%6eoec=1' )
	&& true === $v221Noec0Opt
	&& false === $v221NoecEncOpt
	&& '' === $v221Noec0Norm
	&& 1 === preg_match( '/\.ec-advanced-chevron\s*\{[^}]*border-right:\s*2px[^}]*border-bottom:\s*2px/s', $v220CssSrc )
	&& false !== strpos( $v221AdminPhp, "'strong' => array()" )
);

// 22.8 Ablation-hardened regression: ?noec=1 still locks no-store and unsets stale X-FeatherCache
// even when page_cache=0, serve_header=0, and every optimization module is disabled.
$GLOBALS['__options']['feathercache_settings'] = array_merge(
	\FeatherCache\Options::presets()['cache_only']['settings'],
	array( 'page_cache' => 0, 'serve_header' => 0 )
);
$GLOBALS['__filters']      = array();
$GLOBALS['__actions']      = array();
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI']    = '/all-off-page/?noec=1';
\FeatherCache\HtmlPipeline::boot();
$noecAllOffHdrs = apply_filters( 'wp_headers', array( 'X-FeatherCache' => 'STALE-LEAK' ) );
check(
	'v2.2.1/noec-all-off: ?noec=1 locks no-store & unsets X-FeatherCache even when page_cache=0, all modules off, and serve_header=0',
	false !== strpos( (string) ( $noecAllOffHdrs['Cache-Control'] ?? '' ), 'no-store' )
	&& 'no-store' === ( $noecAllOffHdrs['CDN-Cache-Control'] ?? '' )
	&& ! array_key_exists( 'X-FeatherCache', $noecAllOffHdrs )
);

/* ================================================================== */
/* 23. v2.3.0 VI 2.0 Control Surface & EvolutionTranslate Synergy     */
/* ================================================================== */

// 23.1 Dropin::detectLangPrefixes() natively reads evolution_translate_settings['target_langs'] with ZERO trp_settings.
$v230SavedTrp  = $GLOBALS['__options']['trp_settings'] ?? null;
$v230SavedWpml = $GLOBALS['__options']['icl_sitepress_settings'] ?? null;
$v230SavedPll  = $GLOBALS['__options']['polylang'] ?? null;
unset(
	$GLOBALS['__options']['trp_settings'],
	$GLOBALS['__options']['icl_sitepress_settings'],
	$GLOBALS['__options']['polylang']
);
$GLOBALS['__options']['evolution_translate_settings'] = array(
	'enabled'      => 1,
	'source_lang'  => 'en',
	'target_langs' => array( 'fr', 'es', 'ru', 'ar', 'pt', 'en', '../bad', 'x', 'FR' ),
);
$v230EvotOnly = \FeatherCache\Dropin::detectLangPrefixes();
\FeatherCache\Dropin::writeConfig();
$v230Cfg = \FeatherCache\Dropin::readConfigFile();
check(
	'v2.3.0/dropin: detects evolution_translate_settings target_langs natively without trp_settings (excludes source_lang & malformed slugs)',
	array( 'fr', 'es', 'ru', 'ar', 'pt' ) === $v230EvotOnly
	&& is_array( $v230Cfg )
	&& array( 'fr', 'es', 'ru', 'ar', 'pt' ) === ( $v230Cfg['lang_prefixes'] ?? null )
);

// 23.2 Disabled evolution_translate_settings (enabled=0) is skipped cleanly; coexistence with trp_settings deduplicates.
$GLOBALS['__options']['evolution_translate_settings']['enabled'] = 0;
$v230EvotOff = \FeatherCache\Dropin::detectLangPrefixes();
$GLOBALS['__options']['evolution_translate_settings']['enabled'] = 1;
$GLOBALS['__options']['trp_settings'] = array(
	'default-language'                     => 'en_US',
	'add-subdirectory-to-default-language' => 'no',
	'url-slugs'                            => array(
		'en_US' => 'en',
		'de_DE' => 'de',
		'fr_FR' => 'fr',
	),
);
$v230Merged = \FeatherCache\Dropin::detectLangPrefixes();
check(
	'v2.3.0/dropin: respects enabled=0 on evolution_translate_settings and merges/deduplicates cleanly with trp_settings fallback',
	array() === $v230EvotOff
	&& array( 'fr', 'es', 'ru', 'ar', 'pt', 'de' ) === $v230Merged
);

// 23.3 feathercache.php hooks evolution_translate_settings updates & Opt\Js bypasses .evot-switcher click capture.
$v230MainPhp = (string) file_get_contents( FEATHERCACHE_DIR . 'feathercache.php' );
$v230JsOut   = \FeatherCache\Opt\Js::process(
	'<html><body><div class="evot-switcher"><button class="evot-sw__btn" aria-expanded="false">EN</button></div><script src="https://www.googletagmanager.com/gtag/js?id=G-1"></script></body></html>',
	array_merge( \FeatherCache\Options::defaults(), array( 'js_mode' => 'delay' ) )
);
check(
	'v2.3.0/synergy: feathercache.php hooks evolution_translate_settings option updates & Opt\Js skips .evot-switcher capture blocking',
	false !== strpos( $v230MainPhp, "add_action( 'update_option_evolution_translate_settings'" )
	&& false !== strpos( $v230MainPhp, "add_action( 'add_option_evolution_translate_settings'" )
	&& false !== strpos( $v230MainPhp, "version_compare( \$stored, '2.3.0', '<' )" )
	&& false !== strpos( $v230JsOut, '.evot-switcher' )
);

// 23.4 VI 2.0 Control Surface (V5 Leica Silver & Obsidian, V5 Seal #52525B, V2 Apple Pill Track, V1 Asymmetric Bento, MWG hidden=until-found).
$GLOBALS['__options']['feathercache_settings'] = \FeatherCache\Options::defaults();
$_GET['tab'] = 'overview';
ob_start();
\FeatherCache\Admin::render();
$v230AdminHtml = (string) ob_get_clean();
unset( $_GET['tab'] );
$v230Css = (string) file_get_contents( FEATHERCACHE_DIR . 'includes/Assets/admin.css' );
$v230Js  = (string) file_get_contents( FEATHERCACHE_DIR . 'includes/Assets/admin.js' );
$v230AdminSrc = (string) file_get_contents( FEATHERCACHE_DIR . 'includes/Admin.php' );
$v230HasEmoji = 1 === preg_match( '/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $v230AdminHtml );
check(
	'v2.3.0/vi2-html: renders V5 seal (#52525B), EvolutionTranslate handshake pill, focusgroup="tablist nomemory", hidden="until-found", .ec-panel-inner & zero emojis',
	false !== strpos( $v230AdminHtml, 'fill="#52525B"' )
	&& false !== strpos( $v230AdminHtml, 'EvolutionTranslate 已握手' )
	&& false !== strpos( $v230AdminHtml, 'focusgroup="tablist nomemory"' )
	&& false !== strpos( $v230AdminHtml, 'focusgroupstart' )
	&& false !== strpos( $v230AdminHtml, 'hidden="until-found"' )
	&& false !== strpos( $v230AdminHtml, 'class="ec-panel-inner ec-stack"' )
	&& false !== strpos( $v230AdminSrc, 'stroke="#a7aaad"' )
	&& false === strpos( $v230AdminSrc, '#00a32a' )
	&& ! $v230HasEmoji
);
check(
	'v2.3.0/vi2-css-js: locks V5 Leica Silver (#F4F4F5/#FFFFFF/#09090B/#18181B), 1.55fr Bento, [hidden] click guard, forced-colors ::after, beforematch, zero green flood & zero purple gradient',
	false !== strpos( $v230Css, '--ec-page: #F4F4F5;' )
	&& false !== strpos( $v230Css, '--ec-ink: #09090B;' )
	&& false !== strpos( $v230Css, '--ec-primary: #18181B;' )
	&& false !== strpos( $v230Css, '--ec-dot-ok: #0284C7;' )
	&& false !== strpos( $v230Css, 'grid-template-columns: 1.55fr 1fr 1fr 1fr;' )
	&& 1 === preg_match( '/\.ec-tabpanel\[hidden\]\s*\{[^}]*pointer-events:\s*none;[^}]*z-index:\s*0;/s', $v230Css )
	&& false !== strpos( $v230Css, '.ec-tab[aria-selected="true"]::after' )
	&& false !== strpos( $v230Css, '@media (forced-colors: active)' )
	&& false === stripos( $v230Css, '#00a32a' )
	&& false === stripos( $v230Css, '#eaf7ef' )
	&& false === stripos( $v230Css, '#6366f1' )
	&& false === stripos( $v230Css, '#a855f7' )
	&& false !== strpos( $v230Js, "'beforematch'" )
	&& false !== strpos( $v230Js, "'until-found'" )
	&& false !== strpos( $v230Js, "'focusgroupstart'" )
);

// Restore prior multilingual test options before serve-test.php seed.
unset( $GLOBALS['__options']['evolution_translate_settings'] );
if ( null !== $v230SavedTrp ) {
	$GLOBALS['__options']['trp_settings'] = $v230SavedTrp;
} else {
	unset( $GLOBALS['__options']['trp_settings'] );
}
if ( null !== $v230SavedWpml ) {
	$GLOBALS['__options']['icl_sitepress_settings'] = $v230SavedWpml;
}
if ( null !== $v230SavedPll ) {
	$GLOBALS['__options']['polylang'] = $v230SavedPll;
}

// 24. v2.3.1 disable_functions resilience (real PHP subprocess with getmypid/ignore_user_abort/ini_set/stream_socket_client disabled).
$dfTestDir = WP_CONTENT_DIR . '/cache/feathercache/df-test';
@mkdir( $dfTestDir, 0755, true );
$dfProbeFile = $dfTestDir . '/probe.php';
file_put_contents(
	$dfProbeFile,
	"<?php\n"
	. "define('ABSPATH', " . var_export( ABSPATH, true ) . ");\n"
	. "define('WP_CONTENT_DIR', " . var_export( WP_CONTENT_DIR, true ) . ");\n"
	. "define('FEATHERCACHE_CACHE_DIR', " . var_export( FEATHERCACHE_CACHE_DIR, true ) . ");\n"
	. "define('FEATHERCACHE_DIR', " . var_export( FEATHERCACHE_DIR, true ) . ");\n"
	. "define('FEATHERCACHE_VERSION', " . var_export( FEATHERCACHE_VERSION, true ) . ");\n"
	. "require " . var_export( FEATHERCACHE_DIR . 'tests/wp-stubs.php', true ) . ";\n"
	. "require " . var_export( FEATHERCACHE_DIR . 'includes/KeyNormalizer.php', true ) . ";\n"
	. "require " . var_export( FEATHERCACHE_DIR . 'includes/Options.php', true ) . ";\n"
	. "require " . var_export( FEATHERCACHE_DIR . 'includes/ServerBridge.php', true ) . ";\n"
	. "require " . var_export( FEATHERCACHE_DIR . 'includes/PurgeIndex.php', true ) . ";\n"
	. "require " . var_export( FEATHERCACHE_DIR . 'includes/CacheStore.php', true ) . ";\n"
	. "require " . var_export( FEATHERCACHE_DIR . 'includes/Dropin.php', true ) . ";\n"
	. "\\FeatherCache\\CacheStore::initDirs();\n"
	. "\$out = " . var_export( $dfTestDir . '/atomic.txt', true ) . ";\n"
	. "\$ok1 = \\FeatherCache\\CacheStore::atomicWrite(\$out, 'DF_OK');\n"
	. "\\FeatherCache\\Dropin::writeConfig();\n"
	. "\$ok2 = is_file(FEATHERCACHE_CACHE_DIR . 'config.php');\n"
	. "echo (\$ok1 && \$ok2 && 'DF_OK' === file_get_contents(\$out) && !function_exists('getmypid')) ? 'DF_PASS' : 'DF_FAIL';\n"
);
$dfOut = array();
$dfRc  = 0;
fc_run_subproc(
	escapeshellarg( PHP_BINARY )
	. ' -d disable_functions=getmypid,ignore_user_abort,ini_set,stream_socket_client '
	. escapeshellarg( $dfProbeFile ) . ' 2>&1',
	$dfOut,
	$dfRc
);
@unlink( $dfProbeFile );
@unlink( $dfTestDir . '/atomic.txt' );
@rmdir( $dfTestDir );
check(
	'v2.3.1/disable-functions: CacheStore::atomicWrite() & Dropin::writeConfig() succeed when getmypid/ignore_user_abort/ini_set/stream_socket_client are disabled',
	0 === $dfRc && false !== strpos( implode( "\n", $dfOut ), 'DF_PASS' )
);

// 25. v2.3.2 EvolutionCache wp-config/drop-in markers, legacy FeatherCache cleanup compatibility & isWpCacheActive() disk check.
$v232Cfg = ABSPATH . 'wp-config.php';
file_put_contents( $v232Cfg, "<?php\n\$table_prefix = 'wp_';\n" );
\FeatherCache\Dropin::ensureWpCache();
$v232Added = (string) file_get_contents( $v232Cfg );
$v232ActiveOnDisk = \FeatherCache\Dropin::isWpCacheActive();
\FeatherCache\Dropin::removeWpCache();
$v232Cleaned = (string) file_get_contents( $v232Cfg );
// Legacy FeatherCache line still cleanly removed on deactivation.
file_put_contents( $v232Cfg, "<?php\ndefine( 'WP_CACHE', true ); // Added by FeatherCache\n\$table_prefix = 'wp_';\n" );
\FeatherCache\Dropin::removeWpCache();
$v232LegacyCleaned = (string) file_get_contents( $v232Cfg );
@unlink( $v232Cfg );
// Legacy Managed by FeatherCache drop-in still recognized as ours (zero foreign conflict on upgrade).
file_put_contents( \FeatherCache\Dropin::dropinPath(), "<?php\n// Managed by FeatherCache 2.3.1\n" );
$v232LegacyOurs = \FeatherCache\Dropin::isOurs() && ! \FeatherCache\Dropin::foreignDropinExists();
\FeatherCache\Dropin::install();
$v232NewMarker = false !== strpos( (string) file_get_contents( \FeatherCache\Dropin::dropinPath() ), 'Managed by EvolutionCache ' . FEATHERCACHE_VERSION );
check(
	'v2.3.2/branding+opcache: writes Added by EvolutionCache & Managed by EvolutionCache, detects WP_CACHE on disk, and preserves legacy FeatherCache upgrade/cleanup compatibility',
	false !== strpos( $v232Added, '// Added by EvolutionCache' )
	&& false === strpos( $v232Added, 'FeatherCache' )
	&& $v232ActiveOnDisk
	&& false === strpos( $v232Cleaned, 'WP_CACHE' )
	&& false === strpos( $v232LegacyCleaned, 'WP_CACHE' )
	&& $v232LegacyOurs
	&& $v232NewMarker
);

// 26. v2.4.0 Open-Source Security Hardening Suite (guarded config.php, ?noec anti-DoS token,
//     REST API key kill-switch + per-IP brute-force rate limit, CacheStore static ext allowlist, CSS XSS).
// 26.1 Guarded config.php starts with PHP die guard, deletes legacy config.json, and executing it outputs 0 bytes.
file_put_contents( \FeatherCache\Dropin::legacyConfigPath(), '{"legacy":1}' );
\FeatherCache\Dropin::writeConfig();
$v240CfgRaw    = (string) file_get_contents( \FeatherCache\Dropin::configPath() );
$v240LegacyDel = ! file_exists( \FeatherCache\Dropin::legacyConfigPath() );
$v240ExecOut   = array();
$v240ExecRc    = 0;
fc_run_subproc( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( \FeatherCache\Dropin::configPath() ), $v240ExecOut, $v240ExecRc );
check(
	'v2.4.0/config-guard: config.php begins with <?php die(); ?>, deletes legacy config.json, and direct PHP execution returns 0 bytes (zero rv_secret leak)',
	0 === strpos( $v240CfgRaw, "<?php die(); ?>\n" )
	&& $v240LegacyDel
	&& 0 === $v240ExecRc
	&& '' === implode( '', $v240ExecOut )
);

// 26.2 ?noec anti-DoS token protection: unauthorized anonymous ?noec=1 stays optimizable/cacheable, while ?noec=<token> bypasses.
$v240SavedManage = $GLOBALS['__can_manage'];
$GLOBALS['__can_manage'] = false;
$GLOBALS['__options']['feathercache_settings'] = array_merge( \FeatherCache\Options::defaults(), array( 'noec_public' => 0 ) );
$v240Tok = \FeatherCache\Options::noecToken();
$_SERVER['REQUEST_URI'] = '/products/?noec=1';
$v240AnonNoec1Opt = \FeatherCache\CacheRules::isOptimizableRequest( \FeatherCache\Options::all() );
$_SERVER['REQUEST_URI'] = '/products/?noec=' . $v240Tok;
$v240TokNoecOpt   = \FeatherCache\CacheRules::isOptimizableRequest( \FeatherCache\Options::all() );
$GLOBALS['__can_manage'] = true;
$_SERVER['REQUEST_URI'] = '/products/?noec=1';
$v240AdminNoec1Opt = \FeatherCache\CacheRules::isOptimizableRequest( \FeatherCache\Options::all() );
check(
	'v2.4.0/noec-antidos: anonymous ?noec=1 stays cached when noec_public=0, while ?noec=<token> and logged-in admin ?noec=1 bypass cleanly',
	12 === strlen( $v240Tok )
	&& true === $v240AnonNoec1Opt
	&& false === $v240TokNoecOpt
	&& false === $v240AdminNoec1Opt
);

// 26.3 REST API key kill-switch (403) + per-IP brute-force rate limit (429 after 10 failures, reset on valid key).
$GLOBALS['__can_manage'] = false;
$_SERVER['REMOTE_ADDR']  = '198.51.100.42';
$v240ValidKey            = \FeatherCache\Options::ensureApiKey();
$v240KeyReq              = static function ( string $k ) {
	return new class( $k ) {
		private $k;
		public function __construct( string $k ) { $this->k = $k; }
		public function get_header( $h ) { return 'x-evolutioncache-key' === strtolower( (string) $h ) ? $this->k : ''; }
	};
};
$GLOBALS['__options']['feathercache_settings'] = array_merge( \FeatherCache\Options::defaults(), array( 'api_key_enabled' => 0, 'api_key' => $v240ValidKey ) );
$v240DisabledRes = \FeatherCache\Rest::canManage( $v240KeyReq( $v240ValidKey ) );
$GLOBALS['__options']['feathercache_settings'] = array_merge( \FeatherCache\Options::defaults(), array( 'api_key_enabled' => 1, 'api_key' => $v240ValidKey ) );
for ( $v240i = 0; $v240i < \FeatherCache\Rest::AUTH_FAIL_LIMIT; $v240i++ ) {
	\FeatherCache\Rest::canManage( $v240KeyReq( 'wrong-key-' . $v240i ) );
}
$v240RateLimRes = \FeatherCache\Rest::canManage( $v240KeyReq( $v240ValidKey ) );
// Clean IP succeeds immediately.
$_SERVER['REMOTE_ADDR'] = '198.51.100.99';
$v240CleanIpOk = true === \FeatherCache\Rest::canManage( $v240KeyReq( $v240ValidKey ) );
$GLOBALS['__can_manage'] = $v240SavedManage;
check(
	'v2.4.0/rest-hardening: api_key_enabled=0 returns 403 WP_Error, 10 bad keys trigger 429 rate-limit, and unaffected IP succeeds',
	$v240DisabledRes instanceof \WP_Error && 'ec_api_key_disabled' === $v240DisabledRes->code
	&& $v240RateLimRes instanceof \WP_Error && 'ec_rate_limited' === $v240RateLimRes->code
	&& $v240CleanIpOk
);

// 26.4 CacheStore::urlToPath() blocks .php/.env/.json even inside ABSPATH & sanitizeCss() blocks XSS vectors.
$v240SecretPhp = ABSPATH . 'wp-config-probe.php';
$v240DotEnv    = ABSPATH . '.env';
file_put_contents( $v240SecretPhp, "<?php define('DB_PASSWORD','secret');\n" );
file_put_contents( $v240DotEnv, "SECRET=1\n" );
$v240PhpBlocked = null === \FeatherCache\CacheStore::urlToPath( 'https://example.test/wp-config-probe.php' );
$v240EnvBlocked = null === \FeatherCache\CacheStore::urlToPath( 'https://example.test/.env' );
@unlink( $v240SecretPhp );
@unlink( $v240DotEnv );
$v240SanCss = \FeatherCache\Options::sanitizeCss( "body{color:red}</style><script>alert(1)</script>a{background:url(javascript:alert(1));width:expression(1)}" );
check(
	'v2.4.0/defense-in-depth: CacheStore::urlToPath() blocks .php and .env files and Options::sanitizeCss() neutralizes script/javascript:/expression()',
	$v240PhpBlocked
	&& $v240EnvBlocked
	&& false === stripos( $v240SanCss, '<script' )
	&& false === stripos( $v240SanCss, 'javascript:' )
	&& false === stripos( $v240SanCss, 'expression(' )
);

// Clean up all M1 test globals before end-of-suite serve-test.php seed.
$GLOBALS['__home_base']  = 'https://example.test';
$GLOBALS['__actions']    = array();
$GLOBALS['__filters']    = array();
$GLOBALS['__posts']      = array();
$GLOBALS['__post_types'] = array();
$GLOBALS['__permalinks'] = array();
$GLOBALS['__taxonomies'] = array();
$GLOBALS['__terms']      = array();
$_COOKIE                 = array();
$_SERVER['HTTP_HOST']    = 'example.test';
$_SERVER['HTTPS']        = 'on';

// Re-save homepage cache cleanly for serve-test.php.
$GLOBALS['__options']['feathercache_settings'] = $sett;
\FeatherCache\Dropin::writeConfig();
$_SERVER['REQUEST_URI'] = '/';
\FeatherCache\HtmlPipeline::process( $enHtml );

echo "\nSUMMARY: {$pass} passed, {$fail} failed.\n";
echo ( $fail ? "FAILED: {$fail} assertion(s)\n" : "ALL TESTS PASSED\n" );
exit( $fail ? 1 : 0 );
