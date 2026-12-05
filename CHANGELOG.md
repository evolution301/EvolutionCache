## Changelog / 更新日志

All notable changes are documented here. Format follows [Keep a Changelog](https://keepachangelog.com/).
版本遵循 [Keep a Changelog](https://keepachangelog.com/) 规范。

## [2.1.8] - 2026-12-05

### Fixed / 修复
- **Ecosystem Opt-Out Attributes & Expanded Zero-Lag Modal/Gallery/Preview-UI Promotion (`Opt\Js`)**:
  - Honored standard WordPress ecosystem JS delay opt-out attributes (`data-no-optimize="1"`, `data-no-delay="1"`, `data-perfmatters-no-delay`, `data-wpmeteor-nooptimize`, `data-cfasync="false"`, plus `data-no-defer` / `data-pagespeed-no-defer`) so gallery/ecommerce plugins keep native `defer` without needing manual exclusion rules.
  - Expanded lightweight jQuery-free UI `autoDefer` handle detection (`modal`, `popup`, `dialog`, `gallery`, `slider`, `carousel`, `tabs`, `preview-ui`, `load-more`, `posts-grid`, `back-top`, `hero-lcp`) and inline pure-DOM pagination/marquee preservation, while skipping capture-phase click blocking on already-deferred `[data-full]`/lightbox/modal triggers (and replaying `[data-full]`/`[data-lightbox]`/`[data-fancybox]`/`[data-elementor-open-lightbox]` clicks when lightbox scripts are delayed).

## [2.1.7] - 2026-12-05

### Fixed / 修复
- **Zero-Specificity `:where(picture.ec-pic){display:contents}` Wrapper (`Opt\Images`)**:
  - Replaced inline `style="display:contents"` (`1,0,0,0` specificity) on generated `<picture>` wrappers with `<picture class="ec-pic">` + `<style id="ec-pic-css">:where(picture.ec-pic){display:contents}</style>` (`0,0,0` specificity), ensuring any theme/section CSS targeting `picture` (such as `picture { display: block; height: ...; overflow: hidden }`) automatically wins without card height blowups or caption overlap.

## [2.1.6] - 2026-12-05

### Fixed / 修复
- **Zero-Lag Click Bypass for Already-Deferred Menu & Live Slider Buttons (`Opt\Js`)**:
  - When `analyzeScriptPlan()` promotes a theme's header/menu script (`hello-frontend`, `astra-theme-js`, `generate-menu`, `kadence-navigation`, `site-header-boot`, etc.) to `defer`, `ec-delay-rt` skips capture-phase click blocking on `.mobile-toggle`/`.menu-toggle` buttons, and similarly skips non-Elementor slider buttons (`[id*=slider] button`, `.next-btn`, `.prev-btn`), eliminating external-script network replay delay on first tap.

## [2.1.5] - 2026-12-05

### Fixed / 修复
- **Refined `ec-delay-rt` Click Capture & Inline Slider/`[onclick]` Preservation (`Opt\Js`)**:
  - Skipped native `<summary>`, already-defined `window[fn]` `[onclick]` elements, and non-Elementor `.faq-trigger` buttons in capture-phase `ic(t)` so live FAQ accordions and `<details>/<summary>` toggle synchronously on click without 50ms replay delay, while still capturing undefined `[onclick]` functions (`typeof window[fn] !== 'function'`) and Elementor widgets.
  - Added `slider`/`carousel`/`gallery` to zero-dep inline UI preservation and allowed `[onclick]`-defining vanilla scripts that contain optional `gtag`/`fbq` click-tracking guards or comments.

## [2.1.4] - 2026-12-05

### Fixed / 修复
- **Smart Interactive JS Classification under `js_mode=delay` (`Opt\Js`)**:
  - Preserved zero-dependency inline `<script>` blocks that define functions referenced by page `[onclick="..."]` attributes (`openLightbox`, `evcOpenCase`, `psCopyCurrentUrl`, etc.) or bind lightweight pure-DOM FAQ/accordion/lightbox/modal interactions (`<=16KB`), eliminating mobile first-tap `ReferenceError` and async accordion lag with zero TBT cost while keeping Clarity/GA/GTM/FB/Turnstile/jQuery delayed.
  - Added `[onclick]`, `[class*=faq-trigger]`, and `[class*=accordion-trigger]` to `ec-delay-rt` first-click capture/replay for jQuery-backed `onclick`/FAQ elements.
  - Preserved `defer` on same-origin lightweight UI scripts (`faq-accordion`, `lightbox`, `showroom-slider`, `whatsapp-widget`, `site-header-boot`) even on virtual/stealth URLs alongside delayed jQuery, and kept `wp-hooks-js` + `wp-i18n-js` + `wp-i18n-js-after` in synchronous footer order on pages containing `.wpcf7-form`.

## [2.1.3] - 2026-12-05

### Changed / 优化
- **24-Hour Default Page Cache TTL (`cache_ttl = 86400`)**:
  - Upgraded default `cache_ttl` from `3600` (1h) to `86400` (24h) and added non-destructive `< 2.1.3` auto-migration for installs still on the legacy `3600` default, eliminating unnecessary hourly full-site re-warms while `PurgeHooks` handles instant content-change invalidation.

### Fixed / 修复
- **Unattended Warmer Self-Chaining on Apache `mod_php` (`Warmer.php` + `Rest.php`)**:
  - Removed the `fastcgi_finish_request` / `litespeed_finish_request` gate in `Rest::warmerTick()` and `Rest::imagesTick()` so Apache `mod_php` (`apache2handler`) flushes `200` (`Content-Length` + `Connection: close` + `X-Accel-Buffering: no`) under `ignore_user_abort(true)` and always chains the next loopback slice.
  - Added loopback continuation chaining to `Warmer::runScheduled()`, `runManual()`, `runContinue()`, and Apache `maybeRunPostResponseTick()`, plus hybrid verified non-blocking (`blocking => false`) loopback dispatch after initial `2xx` verification so reverse-proxied Apache containers finish full warm-ups in ~2 minutes with zero open browser tabs.

## [2.1.2] - 2026-12-04

### Added / 新增
- **Zero-SQL Proactive Media Scanner & Autonomous Image Transcoding (`Opt\ImageQueue` + `POST /images/tick`)**:
  - Raised `ImageQueue::QUEUE_MAX_ITEMS` from `300` to `2500` and added `ImageQueue::discoverUploads()` (resumable filesystem cursor over `uploads/`, skipping tiny thumbnails, strictly zero `$wpdb`/SQL) so media libraries transcode into multi-breakpoint AVIF/WebP proactively without waiting for cold visitor traffic.
  - Added autonomous `ImageQueue::tick()`, post-response FastCGI/LiteSpeed zero-TTFB slice (`maybeRunPostResponseSlice`), 30s-window HMAC-SHA256 signed loopback chaining (`X-EC-Loopback-Ts` + `X-EC-Loopback-Sig`) with exponential cooldown, and the 9th REST endpoint `POST /wp-json/evolutioncache/v1/images/tick`.
- **Live 4-Card Admin UI Telemetry (`Rest`, `Admin`, `includes/Assets/admin.{js,css}`)**:
  - Enriched `GET /warmer` and `POST /warmer/tick` with live `stats` (`CacheStore::stats()`) and `images` (`Opt\ImageQueue::status()`) payloads while keeping 100% of existing top-level warmer keys intact.
  - Upgraded Card 2 (`缓存磁盘占用`) and Card 4 (`图片编解码与队列`, now with status pill + progress bar + completion percentage) to update live alongside Card 3 (`断点游标预热`), and added idle-warmer piggyback image ticks so an open Admin UI advances image transcoding even on `DISABLE_WP_CRON` / loopback-blocked hosts.

### Fixed / 修复
- **Non-destructive plugin upgrades & SWR `softFlushAll()` (`CacheStore`, `Updater`, `PurgeHooks`, `feathercache.php`)**:
  - Removed destructive `CacheStore::flush()` from `Updater::afterUpgrade()` and `Plugin::upgrade()` (`< 2.1.2`) so self-updating EvolutionCache preserves 100% of cached pages on disk and keeps the warmer cursor intact.
  - Replaced blanket `upgrader_process_complete -> queueFullFlush` with `PurgeHooks::onUpgraderComplete()`: ignores translation updates and EvolutionCache self-updates, and uses `CacheStore::softFlushAll()` (expiring `.meta.json` `exp` while keeping `.html`/`.gz`/`.br` on disk for instant SWR hits + background refresh) when third-party plugins/themes update under `purge_mode=smart` and `cache_swr > 0`.

## [2.1.1] - 2026-12-04

### Fixed / 修复
- **WP Admin UI toggle & form control alignment (`includes/Assets/admin.css`)**:
  - Raised selector specificity on `.ec-wrap input[type="checkbox"].ec-switch` and `:checked::before` with explicit `width/height: 16px !important`, `float: none !important`, `top: 2px !important`, and `inset-inline-start: 20px !important` so WordPress core `forms.css` (`input[type=checkbox]:checked::before` `1.3125rem`/`1.875rem`) can no longer inflate or misalign checked switch thumbs on Desktop or Mobile (`<=782px`).
  - Scoped `.ec-wrap input.ec-num-input` (`108×34px`), `.ec-wrap textarea.ec-textarea`, `.ec-wrap .ec-radio-card input[type="radio"]`, and `.ec-wrap .ec-check-inline input[type="checkbox"]` above WP `forms.css` defaults, and prevented mobile mid-tag wrapping on `.ec-field-help code`.

## [2.1.0] - 2026-12-04

### Added / 新增
- **Universal WordPress & Elementor / Hello Elementor Compatibility**:
  - Added Elementor editor/template invalidation (`elementor/editor/after_save`, `elementor/core/files/clear_cache`, `elementor_library` full flush) and builder preview query bypass (`elementor-preview`, `fl_builder`, `et_fb`, `bricks`, `vc_editable`, etc.).
  - Added WPML & Polylang directory prefix auto-discovery alongside TranslatePress, plus canonical `home_base` subdirectory support across `KeyNormalizer`, `Dropin`, `CacheStore`, `PurgeHooks`, `Warmer`, `Rest`, and `Admin` (`Dropin::canonicalHomeUrl()` immune to multilingual `home_url()` filter pollution).
  - Hardened `Opt\Images` against `elementor-hidden-{widescreen,desktop,laptop,tablet_extra,tablet,mobile_extra,mobile}` responsive widgets and fragile `<picture>` containers (`wp-block-cover`, `wp-block-media-text__media`, `woocommerce-product-gallery__image`, Swiper/Slick/Owl/Splide slides).
  - Hardened `Opt\Sections` `content-visibility: auto` skips for Elementor sticky/motion/entrance-animation/fixed/popup containers, and `Opt\Css` fail-open protection for Elementor `post-*.css` & `@import` stylesheets.
- **First-Click Ready JS Engine (`Opt\Js`)**:
  - Auto-promotes zero-dependency lightweight language switchers & theme nav scripts (TranslatePress v3 clickable switcher, Hello Elementor, Astra/GeneratePress/Kadence nav menus — including WP 6.3+ `strategy => 'defer'` scripts) to `defer` while keeping their paired `*-js-extra`/`*-js-before` inline blocks intact.
  - Upgraded delayed JS runtime for ES Modules (`modulepreload`, dynamic `import()` and `import.meta` document-context execution, `crossorigin` preservation), Elementor `frontend/element_handler_ready` & WordPress Interactivity API async hydration first-click/hover/keyboard replay.
- **Autonomous Multi-Layer Cache Warmer (`Warmer` + `POST /warmer/tick`)**:
  - Added `POST /wp-json/evolutioncache/v1/warmer/tick` (8th REST endpoint) supporting both admin auth and 30s-window HMAC-SHA256 signed internal loopback headers.
  - Added post-response FastCGI/LiteSpeed zero-TTFB slice execution, signed loopback self-chaining with exponential cooldown (15m → 1h → 6h), Admin UI browser-assisted warming fallback when server loopback is blocked or on `cli-server`, non-intrusive WP-Cron health banner, and DB post/page discovery fallback.

### Fixed / 修复
- **Warmer priority-splice retry loop (P0)**: kept `total` uninflated on retry + mid-cursor splice and derived `has_remaining` from actual cursor vs item count so completed queues always converge cleanly to 100%.
- **Warmer loopback block latch & shutdown churn (P0)**: replaced permanent `loopback_blocked` latch with timed cooldown (`loopback_blocked_until`, re-probed on manual reset or post-cooldown cron) and short-circuited `maybeRunPostResponseTick()` while blocked.
- **Already-`defer`ed scripts demotion (P1)**: prevented WP 6.3+ `defer` lightweight switcher/theme scripts and their `*-js-extra` inline blocks from being demoted to `text/ec-delay`.
- **Multilingual `home_url()` pollution & subdirectory double-prefixing (P1)**: centralized raw-option `Dropin::canonicalHomeUrl()` & `Dropin::homeBase()` across `CacheStore::urlToPath()`, `Warmer`, `PurgeHooks`, `Rest::purge()`, and `Admin`.
- **Warm scheduling race & synchronous `/warmer/tick` double-slice (P1)**: persisted `requestWarm()` before `CRON_NOW`/`spawn_cron()`, guarded `spawn_cron()` on `DISABLE_WP_CRON`/`cli-server`, added request-lifetime `$ranSliceInRequest` guard, and emitted `Content-Length` + `Connection: close` before async `*_finish_request()`.
- **Loopback HTTP status handling & `@media`/`@import` fail-open (P1)**: treated only 2xx as loopback success (pure backoff on 429; failure/cooldown on 3xx/4xx/5xx/network error) and skipped whole-inline `@media` wrapping on `@import` stylesheets.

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
