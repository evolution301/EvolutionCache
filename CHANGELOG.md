## Changelog / 更新日志

All notable changes are documented here. Format follows [Keep a Changelog](https://keepachangelog.com/).
版本遵循 [Keep a Changelog](https://keepachangelog.com/) 规范。

## [2.0.1] - 2026-12-04

### Added / 新增
- **Native GitHub Releases Auto-Updater (`includes/Updater.php`)**:
  - Hooks into WordPress native `pre_set_site_transient_update_plugins`, `plugins_api`,
    `upgrader_source_selection`, and `upgrader_process_complete` (runs ONLY in wp-admin /
    WP-Cron / WP-CLI — zero frontend requests, zero telemetry, strict HTTPS + GitHub host/repo
    allowlist, `Update URI: https://github.com/evolution301/EvolutionCache` header prevents
    wordpress.org slug collision).
  - Populates both `response` (new release) and `no_update` (current) so WordPress 5.5+'s native
    **"Enable auto-updates"** toggle is always available on `wp-admin/plugins.php`.
  - Normalizes extracted folder name to `feathercache/` on fallback zipballs and automatically
    invalidates plugin OPcache, refreshes `advanced-cache.php` + `config.json`, and flushes
    cached pages right after upgrade completes.
  - Added **GitHub 自动更新通道** card in Admin UI (Overview tab) with 1-click **"立即检查更新"**
    and **"开启/关闭 WP 自动更新"** controls, `github_updates` toggle, `wp evolutioncache check-update`
    CLI command, and `update` telemetry in `GET /wp-json/evolutioncache/v1/status`.
- **Automated Release Workflow (`.github/workflows/release.yml`)**:
  - Pushing any `v*` tag verifies `FEATHERCACHE_VERSION` matches the tag, runs all lint/security/Phase A/Phase B tests,
    builds the clean WordPress-installable `evolutioncache.zip` (`feathercache/` root) + SHA-256 checksum,
    and publishes a GitHub Release automatically so connected WordPress sites receive the update immediately.

## [2.0.0] - 2026-12-03

Major architectural upgrade engineered for **modern AI-built WordPress sites** to reach
PageSpeed Insights **Mobile & Desktop dual 98–100** with 100% white-hat optimization,
zero outbound external requests (1A invariant), and ~1/100th the CPU/Inode footprint of
heavy DOM-sharding plugins.

### Fixed (P0 / P1 Bugs) / 关键 Bug 修复
- **Admin checkboxes could never be disabled (`Options::sanitize`)**: separated explicit
  `BOOL_KEYS`, `INT_RANGES`, and `ENUM_KEYS` so unchecked form checkboxes save as `0`
  instead of reverting to default `1`; rendered every v2.0 setting in `Admin.php`.
- **API key rotation silently kept the leaked key (`Admin::handleRegenKey`)**: added
  `Options::rotateApiKey()` bypassing form preservation (and rotating the internal SWR
  HMAC secret simultaneously); masked `api_key` in `GET /settings`.
- **`critical_css` stripped `>` and `<svg>`**: replaced `sanitize_textarea_field()` with
  dedicated `Options::sanitizeCss()` neutralizing only `</style` breakout tags.
- **Disabling `page_cache` silently killed all CSS/JS/Image optimizations**: split
  `CacheRules::isOptimizableRequest()` from `CacheRules::isCacheableRequest()`.
- **Frontend admin toolbar "清缓存" button missing**: moved `admin_bar_menu` out of
  `is_admin()` guard; converted dashboard actions to nonce-protected POST forms; added
  missing `WP_CACHE !== true` admin notice.
- **`Vary: Accept-Encoding` overwritten when `mobile_cache=1`**: merged into a single
  combined `Vary: Accept-Encoding, User-Agent, Sec-CH-UA-Mobile` header.
- **`/feedback/` falsely excluded by `/feed` substring rule**: switched to segment-aware
  regex so `/feedback/` caches while `/feed/` and `/blog/feed/` stay excluded.
- **Session / privacy leak in `isCacheableResponse()`**: blocked responses emitting
  `Set-Cookie: PHPSESSID` or `woocommerce_cart_hash` and `Cache-Control: no-store|private`;
  fixed WooCommerce empty-cart (`woocommerce_items_in_cart=0`) & bare session bypass.
- **`config.json` silent corruption & `gc()` deleting `.opc-*` / `.htaccess`**: added
  `flock(config.lock)`, v3 schema self-heal in `bumpGeneration()` & `ensureRuntime()`,
  moved `.opc-<version>` out of `assets/` to cache root, replaced global `opcache_reset()`
  with targeted per-file `opcache_invalidate()`, and protected dotfiles in `gc()`.
- **TranslatePress / WP Hide LIFO buffer order**: moved `HtmlPipeline::boot` to
  `plugins_loaded` priority `-999999`.
- **CSS / JS / Image P0 bugs**: fixed `@font-face` missing semicolon after minify,
  relative `url()`/`@import` 404s, `calc(100% + 20px)` & `.nav :hover` & `/* don't */`
  corruption, `js_delay_timeout=0` emitting `setTimeout(e,0)`, `<script>` inline HTML
  string corruption (`SyntaxError`), XHTML `<img />` attribute breakage, and Pass 3→4
  offset corruption.

### Added (Core Caching & Delivery Layer) / 核心缓存与交付升级
- **Pure-body separated storage (`CacheStore`)**: `.meta.json` (~200B) + pure `.html` +
  `.html.gz` (level 9) + `.html.br` (Brotli level 9 when `ext-brotli` exists) — eliminates
  double disk/RAM IO on compressed hits and adds 1-year `immutable` headers for `assets/`.
- **Single-file self-contained `wp-content/advanced-cache.php`**: IIFE-isolated, zero WP
  functions, zero external `require_once`, ETag/304 with zero body IO, remaining `s-maxage`
  + `Age`, HTTP `Link:` headers for Cloudflare 103 Early Hints, and `trp_language` cookie
  `private` protection against CDN cross-language poisoning.
- **Zero-poisoning SWR (`stale-while-revalidate=86400`)**: stale hits strictly emit
  `Cache-Control: private, no-store, no-cache, max-age=0` + `CDN-Cache-Control: no-store`
  + `X-LiteSpeed-Cache-Control: no-cache`, and trigger a single-flight HMAC-signed
  same-origin background revalidation after `fastcgi_finish_request()`/`litespeed_finish_request()`.
- **Hostinger / LiteSpeed synergy (`ServerBridge`)**: automatic `X-LiteSpeed-Cache-Control`,
  `X-LiteSpeed-Tag`, `X-LiteSpeed-Vary`, and `X-LiteSpeed-Purge` (with `.ls-purge-pending`
  for CLI/Cron) — zero outbound requests.
- **2026 marketing param & multilingual normalizer (`KeyNormalizer`)**: strips 38 ad/click
  params (`srsltid`, `gad_source`, `gbraid`, `wbraid`, `ttclid`, `fbclid`, `utm_*`, etc.);
  eliminates TranslatePress N×N cookie fragmentation on explicit `/es/`, `/fr/`, `/ar/` paths.
- **Zero-SQL precision invalidation (`PurgeIndex` + `PurgeHooks`)**: O(1) targeted URL +
  `/page/N/` + multilingual variant + archive purge (WooCommerce orders no longer flush
  the entire site), with per-request shutdown deduplication.
- **Cursor-resumable async warmer (`Warmer`)**: mutex lock, `warmer_enabled` check, CDATA +
  `<xhtml:link rel="alternate" hreflang>` discovery across up to 100 child sitemaps, `#regex#`
  excludes, skips fresh disk entries, controlled batch concurrency with 429/503 backoff,
  dual-UA support, and `wp_safe_remote_get()` DNS SSRF hardening.
- **Expanded AI REST API & WP-CLI**: added `POST /purge`, `GET /warmer`, `POST /critical-css`
  (Mode B precomputed Critical CSS), `POST /flush {"assets":true}`, non-mutating `POST /warm`,
  and `wp evolutioncache purge` / `warm --budget`.

### Added (Dual-100 Frontend Engine) / 前端双 100 引擎
- **Safe HTML layer (`includes/Html/SafeScanner`, `HtmlContext`, `HeadInjector`)**:
  `WP_HTML_Tag_Processor` + O(N) fallback shielding raw blocks; 14KB golden-window Slot 1/2/3
  injection strictly after `<meta charset>` and `<meta name="viewport">`.
- **AI-site CSS governance (`CssMinifier`, `CssSplitter`, `Css`)**: preserves `<body>`
  `<style>` cascade order in-place, deduplicates `@font-face`/`@keyframes`, splits ≤20KB
  Critical CSS with RTL guard + Mode B REST priority, prunes unused WP core block CSS,
  defers non-critical stylesheets via low-priority `media="print"` (never `rel="preload"`),
  optional 380B `no_trans_boot`.
- **Interaction-driven JS delay (`Opt/Js`)**: in-place `type="text/ec-delay"` (no `<template>`
  or `<div>`), default `12000ms` timeout (`0` = pure interaction), ordered `async=false`
  execution, `DOMContentLoaded`/`load`/first-click replay, excluded external scripts
  auto-downgrade to `defer` with paired `*-js-extra` protection.
- **Smart LCP, Async Multi-Breakpoint Images & Embeds (`Images`, `ImageQueue`, `Embeds`)**:
  skips logos/flags for LCP, corrects WP `loading="lazy"`, injects Slot 1 `imagesrcset`
  preload, fixes AI `sizes="(max-width:768px) 1400px"`, auto-fills paired `width`+`height`
  (raster + SVG `viewBox`), background async 384/480/768/1024w WebP/AVIF queue with 4×4
  codec self-test & OOM guard, YouTube/Vimeo static Facade + deferred `autoplay` video.
- **Fonts, Below-Fold Sections & A11y (`Fonts`, `FontMetrics`, `Sections`, `A11y`)**:
  on-demand `preconnect` (`crossorigin`), strips mismatched-script font preloads on `/ar/`,
  Top-50 static Metric Override fallbacks, safe below-fold `<section>` `content-visibility: auto`,
  optional Speculation Rules, WCAG 2.5.3 `rawurldecode()` CJK/Arabic labels & `rel="noopener"`.
- **Testing & CI**: expanded portable harness to **186 unit/pipeline/Admin UI assertions + 23 real-HTTP
  drop-in assertions (209 total)**, stripped UTF-8 BOMs, added BOM/eval/pure-PHP static gates
  and `serve-test.php` to GitHub Actions CI (PHP 7.4 / 8.2 / 8.4).
- **Refined WP Admin Control Surface (`Admin.php` + `includes/Assets/admin.{css,js}`)**:
  pure-fill SVG sidebar icon (9 color schemes), Branded Masthead with 5-state status pill,
  4-column Bento telemetry strip (compression, cache breakdown, live REST-polled Warmer bar,
  4×4 probed Image Codec & queue status), 4 semantic tabs (`overview`, `cache`, `frontend`,
  `ai`) with `?tab=` persistence, single `<form action="options.php">` + Sticky Save Bar with
  dirty-state indicator & diff-aware auto page-cache flush, Precision URL Purge card, API key
  mask/reveal/copy/rotate vault, hardened Nginx dotfile-deny snippet, and frontend/admin
  toolbar dropdown with one-click "清除当前页缓存".
- **Post-audit P0/P1/P2 hardening**: fixed `ImageQueue` infinite re-transcode/soft-purge loop &
  moved private `.img-*.json`/locks out of public `assets/` (plus `assets/.htaccess` `FilesMatch`
  dotfile deny), skipped `<script nomodule>` & added 8s per-script timeout guard / non-blocking
  `async` / `modulepreload` / safe click-replay in `Opt/Js`, guarded `HtmlPipeline` against
  REST JSON & malformed `HTTP_HOST` & fixed two-way `trp_cookie` detection, hardened
  `Options::sanitize(mixed)` preserving `%xx`/`=>`, moved `Dropin::ensureRuntime` off frontend
  `init`, fixed WebP-only `<picture style="display:contents">`, Tailwind escaped classes in
  `CssSplitter`, Native CSS Nesting & `--tw-*: ;` in `CssMinifier`, Vietnamese `vi` font preload
  matching, subdirectory `PurgeHooks`, weak `W/"..."` ETag, `SafeScanner` `<svg />` closing &
  unquoted trailing-`/` URL preservation, `Options::rotateApiKey()` persistence through WP's
  `sanitize_option` filter, immediate `spawn_cron()` warmer scheduling (`time()`), frontend
  toolbar toast rendering, nested Nginx `assets/` dotfile/PHP deny block, `.ec-wrap`-scoped
  WP admin theme-color synchronization across all 9 color schemes, SWR loopback raw language
  cookie case preservation & pre-lock eligibility check, `*-js-after` synchronous owner defer
  guard, Tailwind hex-escaped `2xl:` selector matching, `CssMinifier` comment-before-`:`
  preservation, and `ImageQueue` `img_resize` 0→1 upgrade invalidation.

## [1.3.3] - 2026-09-27

### Fixed / 修复
- Browser-revalidate cache headers (`max-age=0, must-revalidate, s-maxage=TTL`).

### Added / 新增
- Automatic OPcache self-clear per version bump.
- API key auth (`X-EvolutionCache-Key` header) for the AI takeover REST API.

## [1.3.0] - 2026-09-26
- AI takeover REST API, `AGENTS.md`, oversized image compression, A11y link labels,
  portable local test harness, Seraphinite stub takeover, per-request config self-heal.

## [1.2.1] - 2026-09-26
- Rebrand to **EvolutionCache** by Evolution301.

## [1.2.0] - 2026-09-26
- Admin toolbar "Clear cache" button and collapsed advanced settings.

## [1.1.0] - 2026-09-26
- Generation counter, atomic config writes, `.htaccess` protection, hourly GC, exclusions.

## [1.0.0] - 2026-09-26
- Initial internal release.
