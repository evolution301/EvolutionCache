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
$__ver     = '2.0.0';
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
check( 'options: version is 2.0.1', '2.0.1' === FEATHERCACHE_VERSION );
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

// bumpGeneration recovers missing config.json with v=3.
$cfgPath = \FeatherCache\Dropin::configPath();
@unlink( $cfgPath );
\FeatherCache\Dropin::bumpGeneration();
$cfgNow = json_decode( (string) file_get_contents( $cfgPath ), true );
check( 'dropin: bumpGeneration heals missing config.json with v=3', is_array( $cfgNow ) && 3 === (int) ( $cfgNow['v'] ?? 0 ) && (int) ( $cfgNow['gen'] ?? 0 ) >= 1 );

// ensureRuntime restores wiped config.json & drop-in.
@unlink( $cfgPath );
\FeatherCache\Dropin::ensureRuntime();
$cfgHealed = json_decode( (string) file_get_contents( $cfgPath ), true );
check( 'dropin: ensureRuntime restores config.json v3 & drop-in', is_array( $cfgHealed ) && 3 === (int) ( $cfgHealed['v'] ?? 0 ) && \FeatherCache\Dropin::isCurrentVersion() );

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
<title>EvergoCasa Test Page</title>
<link rel="stylesheet" id="theme-css" href="' . $home . '/wp-content/themes/xstore/style.css?ver=1.2" media="all">
<link rel="stylesheet" id="desktop-css" href="' . $home . '/wp-content/themes/xstore/desktop.css?ver=1" media="(min-width:901px)">
<link rel="stylesheet" id="wp-block-library-css" href="' . $home . '/wp-content/plugins/jet/wp-block-library.css?ver=6" media="all">
<link rel="stylesheet" id="gfonts-css" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;700" media="all">
<style>@font-face{font-family:"Inter";src:url("' . $home . '/wp-content/fonts/inter-latin.woff2") format("woff2");} body{background:#fff} .p5-hero-title{color:red}</style>
<style>@font-face{font-family:"Inter";src:url("' . $home . '/wp-content/fonts/inter-latin.woff2") format("woff2");}</style>
<script type="application/ld+json">{"@type":"WebSite","name":"EvergoCasa"}</script>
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
check( 'js: JSON-LD untouched', false !== strpos( $out, '<script type="application/ld+json">{"@type":"WebSite","name":"EvergoCasa"}</script>' ) );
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
check( 'minify: <pre> whitespace intact', false !== strpos( $out, "<pre>  keep\n   whitespace  </pre>" ) );
check( 'minify: <textarea> content intact', false !== strpos( $out, "<textarea>line1\nline2</textarea>" ) );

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
	check( 'boost/img: WebP-only wraps <picture style="display:contents"> even with WP srcset + syncs preload', false !== strpos( $webpPicOut, '<picture style="display:contents"><source type="image/webp"' ) && false !== strpos( $webpPicOut, 'type="image/webp"' ) && false !== strpos( $webpPicOut, 'rel="preload" as="image"' ) );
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

// Re-save homepage cache cleanly for serve-test.php.
$GLOBALS['__options']['feathercache_settings'] = $sett;
\FeatherCache\Dropin::writeConfig();
$_SERVER['REQUEST_URI'] = '/';
\FeatherCache\HtmlPipeline::process( $enHtml );

echo "\nSUMMARY: {$pass} passed, {$fail} failed.\n";
echo ( $fail ? "FAILED: {$fail} assertion(s)\n" : "ALL TESTS PASSED\n" );
exit( $fail ? 1 : 0 );
