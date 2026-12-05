# AGENTS.md — AI takeover guide for EvolutionCache / EvolutionCache AI 接管指南

This file teaches AI agents (Codex, ZCode, Claude Code, WorkBuddy, Cursor, …) how to
manage the **EvolutionCache** (v2.2) WordPress plugin safely. 本文指导 AI 代理管理 EvolutionCache v2.2 插件。

---

## 1. What this plugin is / 插件简介

EvolutionCache v2.2 is a lightweight full-page cache + dual-100 front-end optimizer built
for universal WordPress sites (Elementor / Hello Elementor, Gutenberg / FSE, GeneratePress,
Astra, Kadence, WooCommerce, TranslatePress / WPML / Polylang, and AI-built landing pages).
All user-facing operations are available through two machine interfaces:

| Interface | Best for | Auth |
|---|---|---|
| REST API `/wp-json/evolutioncache/v1/*` | HTTP-capable agents | `X-EvolutionCache-Key` header (preferred), WordPress Application Password (Basic), or cookie+nonce |
| WP-CLI `wp evolutioncache …` | SSH / server agents | none (server user) |

## 2. REST API / REST 接口

Base: `https://<site>/wp-json/evolutioncache/v1`
All routes require `manage_options` OR a valid `X-EvolutionCache-Key` secret header
(visible in WP Admin → EvolutionCache; rotate immediately if leaked — rotation also
rotates the internal SWR revalidation HMAC secret).

| Endpoint | Method | Purpose / 用途 |
|---|---|---|
| `/status` | GET | Version, cache/drop-in state, Brotli/LiteSpeed detection, SWR/purge mode, file count/bytes, warmer progress, endpoint directory |
| `/flush` | POST | Hard purge all cached pages; optional JSON body `{"assets": true}` also clears generated `assets/` |
| `/purge` | POST | Targeted URL purge `{"urls": ["/path/", ...], "soft": false}` (max 100 same-site URLs/paths; collapses `/page/N/`; `soft: true` triggers SWR refresh) |
| `/warm` | POST | Queue resumable sitemap warm-up; optional JSON body `{"limit": 100, "reset": true}` (does NOT mutate saved `warmer_limit`) |
| `/warmer` | GET | Live cursor-based warmer progress (`running`, `pending`, `has_remaining`, `total`, `cursor`, `done`, `skipped`, `failed`, `loopback_blocked`, `cron_health`) + live `stats` and `images` telemetry |
| `/warmer/tick` | POST | Execute one bounded autonomous warmer slice (`{"budget": 6, "async": false, "clientWarmed": [...]}`), piggyback-advance pending image transcoding when warmer is idle, or drive client-assisted warming when loopback is blocked (accepts HMAC-signed internal loopback headers) |
| `/images/tick` | POST | Execute one bounded zero-SQL proactive `uploads/` scan + multi-breakpoint AVIF/WebP transcoding slice (`{"budget": 12, "async": false}`; also accepts 30s HMAC-signed `X-EC-Loopback-Ts` + `X-EC-Loopback-Sig` headers) |
| `/critical-css` | POST | Push Mode B precomputed Critical CSS for a path: `{"path": "/", "css": "...", "mobile": false}` (sanitized, capped 64KB, soft-purges path) |
| `/settings` | GET | Current settings + `preset`, `safe_mode`, `has_snapshot` (`api_key` is masked, never returned in plaintext) |
| `/settings` | POST | AI-safe settings tuning: `{"append":{"js_delay_exclude":["swiper"]}}`, `{"remove":{...}}`, `{"preset":"turbo|balanced|cache_only"}`, `{"safe_mode":true|false}`, `{"rollback":true}`, or partial `{"settings":{...}}` (auto-snapshots before change, never mutates `api_key`, auto-flushes or precision `purge_urls`) |

Diagnostic bypass URL parameter / 原样无优化对比参数:
Append `?noec=1` (or bare `?noec`) to any site URL to bypass page cache and ALL CSS/JS/image/font rewrites (`X-FeatherCache: BYPASS (noec)`, `Cache-Control: no-store`, `CDN-Cache-Control: no-store`, `X-LiteSpeed-Cache-Control: no-cache`). Explicit falsy `?noec=0` / `false` / `off` flows through normal caching and optimization. Compare `<url>` vs `<url>?noec=1` first before tuning exclusions.

Examples / 示例:

```bash
KEY="YOUR_EVOLUTIONCACHE_API_KEY"
curl -H "X-EvolutionCache-Key: $KEY" https://example.com/wp-json/evolutioncache/v1/status
curl -H "X-EvolutionCache-Key: $KEY" -X POST -H "Content-Type: application/json" \
     -d '{"urls":["/leather-sofa-manufacturer/","/ar/"]}' https://example.com/wp-json/evolutioncache/v1/purge
curl -H "X-EvolutionCache-Key: $KEY" -X POST -H "Content-Type: application/json" \
     -d '{"assets":false}' https://example.com/wp-json/evolutioncache/v1/flush
curl -H "X-EvolutionCache-Key: $KEY" -X POST -H "Content-Type: application/json" \
     -d '{"limit":150,"reset":true}' https://example.com/wp-json/evolutioncache/v1/warm
curl -H "X-EvolutionCache-Key: $KEY" https://example.com/wp-json/evolutioncache/v1/warmer
curl -H "X-EvolutionCache-Key: $KEY" -X POST -H "Content-Type: application/json" \
     -d '{"budget":12}' https://example.com/wp-json/evolutioncache/v1/images/tick
curl -H "X-EvolutionCache-Key: $KEY" -X POST -H "Content-Type: application/json" \
     -d '{"path":"/","css":"body{margin:0}","mobile":false}' https://example.com/wp-json/evolutioncache/v1/critical-css
```

## 3. WP-CLI / WP-CLI 命令

```bash
wp evolutioncache status                              # version, drop-in, WP_CACHE, Brotli, LiteSpeed, files, warmer cursor
wp evolutioncache purge /page-a/ /ar/page-a/ [--soft] # targeted URL + variant invalidation
wp evolutioncache flush [--assets]                    # hard purge all cached pages (+ optional assets/)
wp evolutioncache warm --limit=200 --budget=0 --reset # cursor-based warm-up (budget=0 unlimited in CLI)
wp evolutioncache preset <turbo|balanced|cache_only>  # switch preset (auto-saves snapshot + flushes)
wp evolutioncache safe-mode <on|off>                  # toggle Emergency Safe Mode (pure cache_only / restore snapshot)
wp evolutioncache rollback                            # restore latest saved settings snapshot
wp evolutioncache config                              # rewrite config.json v3 & refresh standalone drop-in
```

(`wp feathercache …` works as a legacy alias.)

## 4. Recommended agent playbook / 建议的标准操作流程

After updating specific pages / 单页或多页发布后（优先精准清除，避免误伤全站缓存）:

```bash
wp evolutioncache purge /updated-page/ /ar/updated-page/ && wp evolutioncache warm --limit=50
```

After theme / global CSS / plugin deploy / 全局改动后:

```bash
wp evolutioncache flush --assets && wp evolutioncache warm --limit=200 --budget=0 --reset
```

Health check / 健康检查:

```bash
curl -sI https://example.com/ | grep -iE 'x-feather|cache-control|vary|etag|content-encoding|link:'
curl -s -H "X-EvolutionCache-Key: $KEY" https://example.com/wp-json/evolutioncache/v1/status
```

`X-FeatherCache: HIT (d|m)` means fresh page-cache hit; `HIT-304` means ETag/IMS revalidated;
`STALE` / `STALE-REVALIDATING` means SWR served stale with `private, no-store` while a clean
same-origin background process rebuilds; `MISS (d|m)` means rendered dynamically and stored.

## 5. Repository layout / 仓库结构

```
feathercache.php          Plugin bootstrap (plugins_loaded -999999 OB, OPcache invalidate, upgrade)
advanced-cache.php        Standalone drop-in source (IIFE, zero WP funcs, pure-body br/gz/html, SWR)
uninstall.php             Clean full removal (drop-in, WP_CACHE, options, crons, cache dir)
includes/
  KeyNormalizer.php       Pure-PHP (zero WP funcs) URL/host/scheme/query/cookie/multilingual normalizer
  Options.php             48-key schema (46 UI controls), presets, isolated safe-mode/rollback snapshots, strict sanitizer, patch(), rotateApiKey()
  CacheStore.php          SHA-256 pure-body storage (.meta.json/.html/.gz/.br), locks, Critical CSS, stats breakdown, GC
  CacheKey.php            WP-context wrapper delegating to KeyNormalizer
  CacheRules.php          isOptimizableRequest() (decoupled from page_cache) + isCacheableRequest/Response
  Dropin.php              Standalone wp-content/advanced-cache.php installer + flock-guarded config.json v3
  PurgeIndex.php          Zero-SQL SHA-256 reverse index (path -> variants, /page/N/ collapse, O(1) purge)
  PurgeHooks.php          Per-request deduplicated shutdown smart/full invalidation
  ServerBridge.php        Hostinger/LiteSpeed X-LiteSpeed-* response-header synergy + WP purge actions
  Warmer.php              Cursor-resumable, SSRF-hardened, CDATA+hreflang multilingual async warmer
  Rest.php                9 AI REST endpoints (/wp-json/evolutioncache/v1/* incl. POST /warmer/tick & POST /images/tick)
  Updater.php             Native WP GitHub Releases auto-updater (admin/cron/CLI only; zero frontend calls)
  Admin.php, Cli.php      4-tab Bento Admin UI (includes/Assets/admin.{css,js}) + toolbar dropdown + WP-CLI
  Assets/
    admin.css, admin.js   CSP-safe, RTL-native, WCAG AA Admin UI assets (enqueued only on plugin page)
  HtmlPipeline.php        Deterministic fail-open pipeline orchestrator + HTML minify
  Html/
    SafeScanner.php       WP_HTML_Tag_Processor + O(N) fallback shielding raw blocks (<script>/<style>/...)
    HtmlContext.php       Single-pass lang/script/RTL/above-fold/preload DOM analyzer
    HeadInjector.php      14KB golden-window Slot 1/2/3 injector (after charset/viewport) + 103 Link headers
  Opt/
    CssMinifier.php       O(N) lexical CSS minifier (calc+, :hover, @font-face ;, relative url(), dedupe)
    CssSplitter.php       Zero-headless <=20KB Critical CSS splitter + RTL-safe cascade guard + core RUCSS
    Css.php               CSS pipeline orchestrator (in-place body <style>, Mode B priority, media=print)
    Js.php                In-place type="text/ec-delay", 12s/0ms timeout, ordered replay, exclude->defer + -js-extra
    ImageQueue.php        Async multi-breakpoint 384/480/768/1024w AVIF/WebP + SVG/raster dimensions registry
    Images.php            Smart LCP (skip logo/flags), sizes fix, paired width+height, Slot 1 imagesrcset
    Embeds.php            YouTube/Vimeo static Facade + deferred autoplay <video>
    FontMetrics.php       Top-50 static font Metric Override fallback table (zero outbound requests)
    Fonts.php             On-demand preconnect (crossorigin), script-aware preload stripping, hero optional
    Sections.php          Safe below-fold <section> content-visibility:auto + anchor fix + optional Speculation Rules
    A11y.php              WCAG 2.5.3 decoded slug aria-labels, empty icon links, decorative SVG, rel=noopener
tests/
  run-tests.php           Phase A portable unit, pipeline & Admin UI harness (330+ assertions, zero DB/web server)
  serve-test.php          Phase B real-HTTP drop-in E2E verifier (39 assertions via ephemeral php -S)
  wp-stubs.php            Minimal WP stubs for standalone PHP 7.4–8.4 testing
```

## 6. Safety invariants — agents MUST NOT break / 安全约束（AI 不得破坏）

1. **Fail-open**: any optimizer error must return the original HTML. Never swallow
   this fallback.
2. **No user input in file paths**: cache, index, lock, and critical-CSS paths are
   SHA-256 of normalized keys only; asset names are strictly basename-validated.
3. **Capability + nonce on every mutating action** (`manage_options` + nonce / `X-EvolutionCache-Key`;
   dashboard actions use POST forms).
4. **SSRF**: the warmer, image loopback dispatcher, and SWR revalidator only request the site's own host, ports
   80/443, no redirects, and reject private/loopback IPs.
5. **No eval / no SQL / no telemetry / no frontend external requests** — keep it that way (only `Updater.php` checks GitHub Releases strictly in wp-admin/WP-Cron/WP-CLI with zero telemetry and strict HTTPS GitHub allowlist, disableable via `github_updates=0`).
6. The drop-in `advanced-cache.php` (and `includes/KeyNormalizer.php`) must never call
   WordPress functions and `wp-content/advanced-cache.php` must remain single-file self-contained.
7. Bump `FEATHERCACHE_VERSION` and `Plugin::upgrade()` together when changing
   defaults for existing installs.

## 7. Local development / 本地开发

```bash
php tests/run-tests.php   # Phase A: 199 assertions, no DB or web server needed
php tests/serve-test.php  # Phase B: 23 real-HTTP drop-in assertions (ephemeral php -S)
php -l <file>             # lint any file (CI runs across PHP 7.4 / 8.2 / 8.4)
```

Build the distributable zip (folder `feathercache/` must be the archive root,
forward slashes — do NOT use PowerShell `Compress-Archive`, it breaks WP installs):

```bash
tar -a -c -f evolutioncache.zip feathercache
```
