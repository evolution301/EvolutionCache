## Changelog / 更新日志

All notable changes are documented here. Format follows [Keep a Changelog](https://keepachangelog.com/).
版本遵循 [Keep a Changelog](https://keepachangelog.com/) 规范。

## [2.4.1] - 2026-12-09

### Fixed / 修复
- Removed stale `$noecSeen` reference in `advanced-cache.php` left over from the v2.4.0 `?noec` refactor that triggered an `Undefined variable $noecSeen` PHP Warning on requests with query parameters.
- Added a zero-warning/zero-notice stderr assertion across all real-HTTP drop-in requests in `tests/serve-test.php` so any future undefined variable or PHP warning fails CI immediately.

## [2.4.0] - 2026-12-09

### Security / 安全加固
- **Guarded `config.php` Runtime Storage (`Dropin.php` + `advanced-cache.php`)**:
  - Replaced plaintext `wp-content/cache/feathercache/config.json` with `config.php` prefixed by `<?php die(); ?>\n` (automatically deleting legacy `config.json` on write/upgrade). Direct web requests on unconfigured Nginx/OpenResty hosts now receive 0 bytes instead of leaking `rv_secret` and exclusion rules, while readers parse pure JSON data without ever executing `include`/`eval` on cache directory files.
- **Anti-DoS Tokenized `?noec` Diagnostic Bypass (`Options.php` + `KeyNormalizer.php` + `advanced-cache.php` + `CacheRules.php` + `HtmlPipeline.php` + `Admin.php`)**:
  - Added `noec_public` (default `0`) and HMAC-derived 12-hex `Options::noecToken()` (auto-rotates with `api_key`). Logged-in admins can still use `?noec=1`, while anonymous/AI troubleshooting uses `?noec=<token>` (auto-filled in admin toolbar, overview button, and AI troubleshooting prompt). Unauthorized anonymous `?noec=1` requests are stripped and served directly from static cache (`HIT (d)`), eliminating cache-busting origin DoS.
- **REST API Key Rate-Limiting & Kill-Switch (`Rest.php` + `Options.php` + `Admin.php`)**:
  - Added `api_key_enabled` toggle (default `1`, toggleable off anytime to restrict management strictly to logged-in WP admins; returns `403 ec_api_key_disabled` when off).
  - Added anonymized per-IP transient throttling (`10` failed attempts per `15` min window -> `429 ec_rate_limited`, cleared on valid auth).
- **Defense-in-Depth File Read Allowlist & CSS XSS Hardening (`CacheStore.php` + `Options.php` + `tests/lint-invariants.php`)**:
  - Enforced a strict static-asset extension allowlist (`ALLOWED_LOCAL_READ_EXTS`) inside `CacheStore::verifyContainedFile()`, physically blocking `.php`/`.env`/`.sql`/`.log`/`.json`/dotfiles even under compromised `custom_path_aliases`.
  - Extended `Options::sanitizeCss()` to neutralize `<script`, `<iframe`, `expression(`, `javascript:`, `vbscript:`, and `data:text/html` payloads.

## [2.3.2] - 2026-12-08

### Fixed / 修复
- **Unified `EvolutionCache` File Markers (`Dropin.php` + `uninstall.php` + `advanced-cache.php`)**:
  - Updated `wp-config.php` comments (`// Added by EvolutionCache`, `// Enabled by EvolutionCache`), temp filenames (`.evolutioncache.tmp`), and drop-in banner (`Managed by EvolutionCache`) while keeping 100% backward-compatible detection & clean uninstall of legacy `FeatherCache` markers.
- **Eliminated False-Positive `WP_CACHE` Activation Notice (`Dropin.php` + `Admin.php`)**:
  - Invalidated `wp-config.php` in OPcache immediately after atomic rename in `Dropin::ensureWpCache()` / `removeWpCache()` / `uninstall.php` and added `Dropin::isWpCacheActive()` so hosts with long OPcache revalidate intervals never flash a false "WP_CACHE 未设为 true" warning immediately after activation.

## [2.3.1] - 2026-12-08

### Fixed / 修复
- **Hardened Hosting (`disable_functions`) Compatibility (`CacheStore` + `Opt\ImageQueue` + `HtmlPipeline` + `advanced-cache.php`)**:
  - Guarded all `getmypid()` calls (`CacheStore::atomicWrite()`, `Opt\ImageQueue` temp files) with `function_exists('getmypid')` + `uniqid('', true)` collision-free suffixes so hosts disabling `getmypid` in `php.ini` never hit a fatal error on plugin activation or cache writes.
  - Guarded `ignore_user_abort()`, `ini_set()`, and `stream_socket_client()` calls in `HtmlPipeline.php` and `advanced-cache.php` with `function_exists()` (since PHP 8+ `@` does not silence `Error: Call to undefined function`).
  - Added static invariant #15 in `tests/lint-invariants.php` enforcing `function_exists()` guards around all `disable_functions`-sensitive calls across production PHP, plus a real PHP `-d disable_functions=...` subprocess regression test in `tests/run-tests.php`.

## [2.3.0] - 2026-12-08

### Added / 新增
- **Evolution Suite VI 2.0 Control Surface (`Admin.php` + `includes/Assets/admin.{css,js}`)**:
  - Upgraded the WordPress admin console to **VI 2.0 (`V5` Leica Silver & Pure Monochrome)** matching sibling plugin EvolutionTranslate: 90% `#F4F4F5` silver substrate / `#FFFFFF` 12px floating cards / `#FAFAFA` recessed inputs, 9% `#09090B`/`#18181B` obsidian ink & primary actions (`17.1:1 AAA`), and 1% `6px` micro-signal status dots (`#0284C7` / `#D97706` / `#E11D48`) — zero green floods, zero blue/purple AI gradients, and zero color emojis.
  - Adopted the **`V5` Architectural Hairline Seal** emblem (featuring the Titanium `#52525B` partner square distinguishing EvolutionCache from EvolutionTranslate's `#09090B` seal), `20×20` monochrome WP sidebar SVG, `V1` Airy Dot Matrix masthead accent, `1.65px` monochrome geometric stroke icons, and **`V1` Asymmetric Bento Cockpit** (`1.55fr 1fr 1fr 1fr`) with `tabular-nums`.
  - Upgraded tab navigation to the **`V2` Apple Segmented Pill Track** following `modern-web-guidance` (`tabs` & `search-hidden-content`): single-row horizontal scroll, `focusgroup="tablist nomemory"` + `focusgroupstart`, `[aria-selected="true"]::after` forced-colors indicator, `hidden="until-found"` panels with inner `.ec-panel-inner` wrappers and `[hidden]{pointer-events:none;z-index:0}` click-interception guard, and `beforematch` Ctrl+F auto-tab activation.
- **Native EvolutionTranslate Multilingual Synergy (`Dropin.php` + `feathercache.php` + `Opt\Js.php`)**:
  - Updated `Dropin::detectLangPrefixes()` to natively read `evolution_translate_settings['target_langs']` (excluding `source_lang`, respecting `enabled`, filtering slugs via `/^[a-z0-9_-]{2,12}$/`, and keeping TranslatePress / WPML / Polylang fallbacks) so `/fr/`, `/es/`, `/ru/`, `/ar/`, `/pt/` caches isolate cleanly with zero TranslatePress dependency.
  - Hooked `add_option_evolution_translate_settings` and `update_option_evolution_translate_settings` in `Plugin::boot()` to recompile `config.json` automatically across admin, REST, and WP-CLI updates, and added `< 2.3.0` upgrade drop-in/config refresh.
  - Added `.evot-switcher` / `.evot-lang-hint` live-click bypass to `Opt\Js` `ec-delay-rt` for 0ms Click-1 language switcher response, plus a live "EvolutionTranslate 已握手" status chip and active language prefix readout in the Admin Cockpit.

### Changed / 优化
- **Frontend Admin Toast & Toolbar Polish (`Admin.php`)**:
  - Updated `renderFrontendToast()` to Obsidian `#09090B` + `#0284C7` micro-accent bar (removing legacy green borders) and refined `adminBarStyle()` Safe Mode amber contrast.
- **Expanded Regression Suite & Static Invariants (`tests/run-tests.php`, `tests/lint-invariants.php`)**:
  - Added unit tests for native EvolutionTranslate prefix detection, config serialization, switcher bypass, and VI 2.0 CSS/HTML/JS compliance, and sanitized legacy test fixture strings.

## [2.2.1] - 2026-12-05

### Fixed / 修复
- **True Zero-Rewrite Safe Mode, Isolated Emergency Snapshot & Preserved `page_cache` (`HtmlPipeline` + `Options` + `uninstall.php`)**:
  - Guaranteed `HtmlPipeline::process()` skips 100% of frontend rewrites during Emergency Safe Mode (including manual `critical_css` injection and WP 6.8+ default `<script type="speculationrules">` rewriting), and `HtmlPipeline::boot()` skips buffering completely when Safe Mode is active with `page_cache=0`.
  - Isolated the Emergency Safe Mode backup in dedicated option `feathercache_safe_mode_snapshot` (cleaned on uninstall) so regular REST patches, preset switches, or no-ops can never overwrite the pre-emergency backup.
  - Preserved the site's original `page_cache` toggle when entering Safe Mode (frontend-only sites with `page_cache=0` are no longer forced into `page_cache=1`).
  - Made `Options::exitSafeMode()` strictly idempotent when Safe Mode is OFF (never mutating active config or restoring unrelated snapshots), preserved exclusion/whitelist lines added during Safe Mode troubleshooting upon exit, and ensured `Options::restoreSnapshot()` always clears Safe Mode cleanly.
- **Strict Validation & Control Flow Hardening on `POST /wp-json/evolutioncache/v1/settings` (`Rest`)**:
  - Added strict type/boolean/integer/enum/rule-map validation: `"false"`/`"0"` booleans (including `rollback`) parse accurately; arrays/objects, invalid enums (no silent fallback to aggressive `delay`), invalid integers, unknown keys, and `api_key`-only requests return `400 WP_Error` with zero PHP warnings.
  - Supported `{"safe_mode": false, "preset": "balanced"}` cleanly while rejecting contradictory combinations (`rollback` + `safe_mode`/`preset`, or `safe_mode: true` + non-`cache_only` preset) with `400`.
  - Prevented no-op requests (`changed_keys: []`) from overwriting valid rollback snapshots or triggering redundant cache flushes.
- **`?noec` Full-Chain Consistency (`KeyNormalizer` + `advanced-cache.php` + `HtmlPipeline` + `Admin`)**:
  - Treated explicit falsy values (`?noec=0`, `?noec=false`, `?noec=off`, `?noec=no`) as normal cacheable/optimizable requests (stripping falsy `noec` during query normalization so cached pages hit cleanly), while `?noec=1` / `?noec` / `?%6eoec=1` bypass cleanly.
  - Moved drop-in `?noec` header emission after `config.json` load and subdirectory admin checks, respected `serve_header=0`, added `CDN-Cache-Control: no-store` and `X-LiteSpeed-Cache-Control: no-cache`, restricted `HtmlPipeline::boot()` `?noec` interception to frontend `GET/HEAD` requests, and preserved existing frontend query parameters in the Admin Bar `?noec=1` shortcut.
- **Admin UI, WP-CLI, RTL CSS & Upgrade Polish (`Admin` + `Cli` + `admin.css` + `feathercache.php`)**:
  - Allowed `<strong>` inside `Admin::renderSwitchRow()` / `renderNumberRow()` / `renderTextareaField()` `wp_kses` help text.
  - Added `Dropin::ensureRuntime(true)` + `Warmer::syncSchedule()` to WP-CLI `safe-mode`/`rollback`, idempotent `safe-mode off`, updated Docblock & `wp evolutioncache status` (`preset` / `safe_mode`).
  - Fixed `.ec-advanced-chevron` physical border orientation (`border-right`/`border-bottom`) for RTL admin screens and added `.ec-preset-card` / `.ec-advanced-chevron` to `prefers-reduced-motion`.
  - Added `< 2.2.1` upgrade hook in `Plugin::upgrade()` to refresh the standalone drop-in automatically.

## [2.2.0] - 2026-12-05

### Added / 新增
- **3-Tier One-Click Presets, Emergency Safe Mode & Automatic Rollback Snapshots (`Options` + `Admin` + `Cli`)**:
  - Added curated presets (`turbo` 极速双 100 / `balanced` 稳健兼容模式 / `cache_only` 纯净缓存) that never overwrite user exclusions (`exclude_urls`, `js_delay_exclude`, `css_exclude`, etc.) or `api_key`.
  - Added 1-click **Emergency Safe Mode** in both the WordPress Admin Bar (frontend & wp-admin, with highlighted active indicator) and the plugin header/overview, automatically snapshotting pre-emergency settings (`feathercache_settings_snapshot`, strictly excluding `api_key`) and restoring cleanly on exit or rollback.
  - Added WP-CLI subcommands: `wp evolutioncache preset <turbo|balanced|cache_only>`, `wp evolutioncache safe-mode <on|off>`, and `wp evolutioncache rollback`.
- **Diagnostic Raw Passthrough Parameter (`?noec=1`) (`KeyNormalizer` + `advanced-cache.php` + `HtmlPipeline`)**:
  - Visiting any URL with `?noec=1` (or `?noec`) completely bypasses full-page cache and all CSS/JS/image/font rewrites, emitting `Cache-Control: no-store, no-cache, must-revalidate, max-age=0` (preventing CDN/proxy caching) and `X-FeatherCache: BYPASS (noec)`.
  - Added a direct frontend Admin Bar shortcut (`原样无优化对比 (?noec=1)`) and Overview homepage comparison link.
- **Writable AI Self-Healing REST API (`POST /wp-json/evolutioncache/v1/settings`) & One-Click AI Prompt (`Rest` + `Admin`)**:
  - Upgraded `/settings` to support `POST` via `X-EvolutionCache-Key` / `manage_options` with strict whitelist validation (`Options::patch()`, never allowing `api_key` mutation), automatic pre-change snapshot saving, cache refresh (`flush` / `purge_urls`), and ergonomic actions: `append`/`remove` (deduplicated rule-line updates without clobbering existing exclusions), `preset`, `safe_mode`, `rollback`, and partial `settings`.
  - Enriched `GET /status` and `GET /settings` with `preset`, `safe_mode`, `has_snapshot`, `snapshot_saved_at`, and `noec_param`.
  - Added a **One-Click Copy AI Troubleshooting Prompt** card in the AI Takeover tab (masked in DOM to prevent shoulder-surfing, with instant live-key clipboard injection or masked copy).

### Improved & Fixed / 优化与修复
- **Beginner-First Admin Information Architecture (`Admin` + `admin.css`)**:
  - Reordered all 4 tabs around real troubleshooting & business flow: Overview leads with 3-tier presets + 3-step troubleshooting card; Cache & Exclusions surfaces everyday switches + page exclusions while collapsing 13 low-level server/query controls; Frontend tab prioritizes JS → CSS → Images with whitelists up front and collapses expert sub-options into progressive `<details>` drawers (all 46 settings remain intact inside the single `<form>`).
- **Fixed Sticky Save Bar Bottom-Edge Gap UI Bug (`admin.css`)**:
  - Docked `.ec-save-bar` flush to the viewport bottom (`inset-block-end: 0; border-block-end: 0; border-radius: var(--ec-radius) var(--ec-radius) 0 0`) with a subtle upward shadow, eliminating the 14px gap where scrolled content previously peeked underneath.

## [2.1.9] - 2026-12-05

### Fixed / 修复
- **Scoped Lifecycle Replay & Zero-Double-Init Runtime (`Opt\Js`)**:
  - Removed global `document.dispatchEvent(DOMContentLoaded / readystatechange)` and `window.dispatchEvent(load / pageshow)` broadcasts in `ec-delay-rt` that previously caused already-executed non-delayed and `defer` scripts (without `{once:true}`) to initialize twice and double-bind menu/toggle/lightbox handlers. All 4 lifecycle events (including chained `window.addEventListener('load', ...)` registered inside a delayed `DOMContentLoaded` callback, spec-compliant `PageTransitionEvent` for `pageshow`, plus newly assigned `window.onload` / `document.onreadystatechange`) are now captured and invoked strictly for delayed scripts executed during `step()`.
  - Preserved `integrity` and `referrerpolicy` on `<link rel="preload" / "modulepreload">` hints, preserved CSP `nonce` via `o.nonce` IDL property in `mk(o)`, guarded detached `<script>` nodes from stalling `step()`, respected `ev.defaultPrevented` in capture handlers, and skipped capture blocking on TranslatePress switchers and live inline-powered menu/modal controls.
  - Added `script_loader_tag` + `wp_inline_script_attributes` handle recognition (`Opt\Js::tagScriptHandle()` / `tagInlineScriptAttrs()`, opaque internal `data-ec-h` markers stripped cleanly in `Opt\Js::process()` and fail-open in `HtmlPipeline`) so WP Hide / handle-obfuscated TranslatePress (`trp-frontend-language-switcher` / `trp-*`), header/menu, and lightbox/modal/slider scripts (plus their obfuscated `*-js-extra`/`*-js-before`/`*-js-after` blocks and original `wp_scripts()` paths) reliably promote to `defer` with accurate runtime bypass flags while rejecting jQuery/Elementor/CDN dependents and preserving synchronous `-js-after` order.
  - Added multi-script transitive inline dependency closure (`Opt\Js::analyzeScriptPlan()` with full O(N) JS comment/string/RegExp-literal lexer, multi-declarator `var/let/const`, ternary & `async`/ref `[onclick]` support, and function-parameter collision filtering) so any sibling zero-dependency non-analytics inline `<script>` (`<=16KB`) defining globals/functions referenced by a kept inline script (e.g. `evcOpenCase -> evcLoadCases -> ...`) stays live automatically.
  - Added passive `scroll` wake (`window.scrollY > 40`, idle at `scrollY=0` for Lighthouse 0ms TBT) in `ec-delay-rt` and extended `isZeroDepInteractiveInline()` to preserve compact (`<=12KB`) zero-dep pure-DOM UI renderers (`addEventListener('click')` + `createElement`/`appendChild`/`innerHTML`/`insertAdjacentHTML` without fetches/iframes/analytics).
- **Dynamic `img.src` Swap Guard, Reset-Safe `<picture>` Specificity, Non-Pixel Dimensions & Modern CSS Expansion (`Opt\Images` + `Opt\Css`)**:
  - Added `<script id="ec-pic-rt" data-ec-keep>` (`MutationObserver` with `attributeOldValue` guard on `picture.ec-pic > img` `src`/`srcset` mutations) to drop stale `<source>` siblings immediately whenever JS swaps `img.src` (mega-menu previews, WooCommerce variations, color swatches), skipped `<picture>` wrapping (and unnecessary variant queueing) inside `<header>`/`<nav>`, logos, and fragile menu/gallery containers.
  - Added `picture:where(.ec-pic){display:contents}` `(0,0,1)` alongside `:where(picture.ec-pic)` so global resets (`picture{display:block}`) no longer override `display:contents` while contextual author rules (`.card picture`, `figure picture`) still win.
  - Added strict pixel-dimension parsing so `width="100%"` / `width="1em"` are never corrupted to `width="100" height="..."`, rejected as tracking pixels, or disqualified from LCP.
  - Expanded `Css::expandDirectImgSelectors()` to properly map `> img:first-child` / `> img.cls:first-child` / `:nth-child(...)`, `> img + .cap` / `> img:first-child + .cap`, and `:has(> img)` / `:has(> img:first-child)` / `:has(> img + .cap)`.
  - Added CSP & cache-race `onload` resilience (`data-ec-media` + `#ec-css-rt` watcher) on deferred `media="print"` stylesheets so styles activate reliably even when `script-src-attr` blocks inline `onload=""`.
- **Bidirectional RTL & LTR Cascade Integrity (`Opt\CssSplitter`)**:
  - Replaced one-way RTL hoisting with a full fixed-point bidirectional collision-key closure across both top-level rules and nested `@media`/`@supports`/`@container` blocks, full `:where()`/`:is()` selector expansion (fixing `.rtl :where(.card)` inversion), and compound subject key decomposition (`div.card` / `.card.featured` <-> `.card`).
- **256-Bucket Sharded Image Assets, Canonical Variant IDs & Anti-Loop Scanner (`CacheStore` + `Opt\ImageQueue`)**:
  - Sharded generated `img-<20hex>-*` assets into `assets/img/{hh}/` (256 buckets with `index.php` directory-listing guards and transparent fallback to legacy flat `assets/` files on upgrade) to eliminate flat-directory inode bloat on large sites.
  - Unified variant hashing via `ImageQueue::canonicalVariantId()` across scheme, root-relative paths, `?ver=` queries, and WP Hide / theme path aliases so identical local files produce one variant set.
  - Added disk-truth verification in `discoverUploads()`, raised `done` cap to 20,000, and increased `SCAN_TTL_SECONDS` to 6h to permanently eliminate hourly re-enqueue loops.
- **Non-Destructive Upgrade, Legacy Settings Diffing & Multilingual Checkout Exclusion (`feathercache.php`, `Admin.php`, `KeyNormalizer.php`, `CacheRules.php`, `advanced-cache.php`)**:
  - Guarded `Plugin::upgrade()` and `Plugin::activate()` with `Admin::$suppressAutoFlush` so programmatic migrations never trigger unintended full cache flushes in real WordPress.
  - Normalized `Admin::onSettingsUpdated()` diffs against `Options::defaults()` and typed bool/int values so legacy installs missing newly added keys never suffer false-positive full flushes when saving unrelated settings.
  - Extended prefix `exclude_urls` matching (e.g. `/cart`, `/checkout`, `/my-account`) to language-prefixed URLs (`/ar/checkout/`, `/es/cart/`) in both `KeyNormalizer` and `advanced-cache.php`.
- **Non-LiteSpeed Orphan Cleanup, Embed Aspect-Ratio, Section Safety & Password-Protected Bypass (`ServerBridge`, `Dropin`, `Opt\Embeds`, `Opt\Sections`, `CacheRules`)**:
  - Persisted HTTP-detected `is_ls` in `config.json` so CLI/Cron purges skip `.ls-purge-pending` on verified non-LiteSpeed servers and `maybeFlushPendingPurge()` self-heals any orphaned file.
  - Fixed percentage iframe dimensions (`width="100%" height="400"`) in `Opt\Embeds` producing distorted `aspect-ratio:100/400`.
  - Hardened `Opt\Sections::UNSAFE_SECTION_PATTERN` against `<video>`, `<iframe>`, `data-full`, `overflow:visible`, and interactive slider/carousel/dropdown/luxury-grid containers; bypassed frontend optimization for `wp-postpass_` password-protected sessions in `CacheRules`.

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
