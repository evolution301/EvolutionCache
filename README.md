# EvolutionCache

**Lightweight WordPress page cache & dual-100 front-end optimization engine for modern AI-built sites — AI-ready.**
**面向现代 AI 建站 WordPress 的轻量级整页缓存与双 100 前端加速引擎 —— 为 AI 接管而生。**

[English](#english) | [中文说明](#中文说明)

---

<a id="english"></a>
## English

EvolutionCache v2.2 stores fully rendered pages as pure-body static files (`.html`, `.html.gz` level 9, `.html.br` level 9) separated from ~200B `.meta.json` metadata, and serves them **before WordPress even boots** via a single-file self-contained `advanced-cache.php` drop-in. On cache misses, a deterministic HTML5-safe optimization pipeline optimizes CSS, JS, LCP/responsive images, fonts, below-the-fold sections, and accessibility **once** — targeting 98–100 PageSpeed Insights on both Mobile and Desktop without bloated DOM sharding or fake-LCP tricks.

- **No license keys. No telemetry. Zero Composer/third-party libraries. Zero outbound external requests.**
- **Fail-open by design:** every module runs inside an independent `try/catch` boundary and falls back to original HTML — a rule can never white-screen your site.
- **Universal WordPress compatibility:** works out of the box across Elementor / Hello Elementor, Gutenberg / FSE, GeneratePress, Astra, Kadence, WooCommerce, TranslatePress / WPML / Polylang (incl. RTL & subdirectory installs), and AI-built landing pages.
- **AI-ready:** 9 REST API endpoints (`X-EvolutionCache-Key` or Application Password) + WP-CLI + [`AGENTS.md`](AGENTS.md) so Codex, ZCode, Claude Code, WorkBuddy, or Cursor can operate the plugin autonomously.

### Features (v2.2)

| Module | What it does |
|---|---|
| Page cache & delivery | Single-file self-contained drop-in, pure-body `.meta.json` + `.html` + Gzip/Brotli (level 9, zero double-IO), ETag/304, combined `Vary`, HTTP `Link:` (Cloudflare 103 Early Hints), **SWR (`stale-while-revalidate`)** with strict `no-store` stale headers & HMAC same-origin background refresh |
| Hostinger / LiteSpeed & CDN | Automatic `X-LiteSpeed-Cache-Control` / `X-LiteSpeed-Tag` / `X-LiteSpeed-Purge` synergy (zero external requests), `s-maxage` + `Age` + `stale-while-revalidate`, `trp_language` cookie `private` protection against CDN cross-language poisoning |
| Precision purge & autonomous warmer | Zero-SQL SHA-256 `PurgeIndex` purges only edited post/Elementor page + multilingual variants + home/archives + `/page/N/` (never nukes site on WooCommerce orders); autonomous multi-layer warmer (WP-Cron + post-response FastCGI/LiteSpeed tick + HMAC loopback chain with cooldown + Admin browser fallback), CDATA + `hreflang` sitemap + DB fallback discovery, skips already-fresh pages, dual-UA support |
| Hit rate & universal WP | 2026 full marketing/ad param normalization (`srsltid`, `gad_source`, `gbraid`, `wbraid`, `ttclid`, `fbclid`, `utm_*`, etc.), TranslatePress / WPML / Polylang directory anti-fragmentation & subdirectory `home_base` support, Elementor/Beaver/Divi/Bricks/WPBakery preview bypass, empty WooCommerce cart stays cached, `Set-Cookie: PHPSESSID` blocked from public cache |
| Safe HTML & CSS engine | `WP_HTML_Tag_Processor` + O(N) fallback shields `<script>`/`<style>`/`<noscript>`; lexical CSS minifier preserves `calc(100% + 20px)`, `.nav :hover`, comments with apostrophes, `@font-face` semicolons, and relative `url()`; keeps `<body>` `<style>` in-place (zero cascade inversion); auto Critical CSS (≤20KB) with `@import` fail-open + Elementor `post-*.css` safety + Mode B REST push + low-priority `media="print"` defer |
| JS delay engine | In-place `type="text/ec-delay"` (zero `<template>`/`<div>` wrappers), 12s default timeout (or `0` = interaction-only), ordered classic + ES module (`modulepreload`, dynamic `import()` / `import.meta`) execution, Elementor `frontend/element_handler_ready` & WP Interactivity API first-click replay, auto-`defer` for zero-dep lightweight switchers/menus (TranslatePress v3, Hello Elementor, etc.) with paired `*-js-extra` protection |
| Images, LCP & Embeds | Smart LCP skips header logos/flags and `elementor-hidden-*` responsive widgets, fixes WP `loading="lazy"`, injects Slot 1 `preload` (`imagesrcset`/`imagesizes`), fixes broken AI `sizes`, auto-injects paired `width`+`height` (raster + SVG `viewBox`), protects fragile `<picture>` wrappers (Gutenberg cover/media-text, Swiper/Slick/Owl/Splide, WooCommerce product gallery), async multi-breakpoint AVIF/WebP queue (384/480/768/1024w, zero TTFB blocking), YouTube/Vimeo static Facade + deferred `autoplay` video |
| Fonts, Sections & A11y | On-demand `preconnect` (`crossorigin`), script-aware font preload governance (strips mismatched `latin` preload on `/ar/`), Top-50 static Metric Override fallbacks, Elementor/sticky/fixed-safe below-fold `<section>` `content-visibility: auto`, WCAG 2.5.3 decoded CJK/Arabic `aria-label` + `rel="noopener"` |
| AI / API & Admin | 9 REST endpoints (`/wp-json/evolutioncache/v1/{status,flush,purge,warm,warmer,warmer/tick,images/tick,critical-css,settings}`) + WP-CLI + 4-tab Bento Admin UI (live 4-card storage/warmer/image telemetry, WP-Cron health banner, precision URL purge, API key vault) + frontend/admin toolbar dropdown (incl. one-click current-page purge) |

### Installation

1. Download `evolutioncache.zip` from [Releases](../../releases).
2. WordPress admin → **Plugins → Add New → Upload Plugin** → activate.
3. Done. Optimal v2.0 defaults apply automatically; the admin toolbar gets a "清缓存" button on both frontend and wp-admin.

### AI takeover (Codex / ZCode / WorkBuddy / Claude Code …)

```bash
# Preferred: use the dedicated API key shown in WP Admin -> EvolutionCache
curl -H "X-EvolutionCache-Key: YOUR_KEY" https://example.com/wp-json/evolutioncache/v1/status
curl -H "X-EvolutionCache-Key: YOUR_KEY" -X POST -H "Content-Type: application/json" \
     -d '{"urls":["/leather-sofa-manufacturer/"]}' https://example.com/wp-json/evolutioncache/v1/purge

# Or use WP-CLI over SSH:
wp evolutioncache status
wp evolutioncache purge /leather-sofa-manufacturer/
wp evolutioncache warm --limit=200 --budget=0
```

Point your agent at [`AGENTS.md`](AGENTS.md) for all endpoints, CLI flags, architecture layout, and the 7 safety invariants.

### Documentation

- [中文说明 README](README.zh-CN.md)
- [AI takeover guide](AGENTS.md) · [AI 集成指南](docs/AI-INTEGRATION.zh-CN.md)
- [Theme & Server Compatibility](docs/COMPATIBILITY.md)
- [Security notes](SECURITY.md) · [Changelog](CHANGELOG.md)

### Recommended Companion: One-Click VPS Hosting Stack

Want the exact clean, high-speed WordPress VPS foundation that EvolutionCache is engineered and benchmarked on? Pair it with our companion open-source AI deployment & migration kit:

- **[evolution301/wp-vps-migration-kit](https://github.com/evolution301/wp-vps-migration-kit)** — One-click AI-guided setup for **VPS + 1Panel + Docker (WordPress + MariaDB + Redis + PHP OPcache/JIT) + Cloudflare + direct-port system WP-Cron** (bypassing OpenResty/Nginx 301 & Cloudflare 403 so EvolutionCache's background warmer and AVIF/WebP queue run 24/7). Supports fresh installs, multi-site port isolation, and read-only S2S migration from Cloudways / Hostinger / SiteGround.

### Requirements

WordPress 5.8+, PHP 7.4+ (tested on PHP 7.4 / 8.2 / 8.4), Apache / Nginx / LiteSpeed (Hostinger).

---

<a id="中文说明"></a>
## 中文说明

EvolutionCache v2.2 是面向**全生态 WordPress 网站**（Elementor / Hello Elementor、Gutenberg / FSE、GeneratePress、Astra、Kadence、WooCommerce、TranslatePress / WPML / Polylang 多语种含 RTL 与子目录安装，以及 AI 建站落地页）打造的轻量级整页缓存与前端双 100 加速引擎。

- **无许可证、无遥测、零第三方库、零前端外网请求（1A 铁律）。**
- **100% 白帽真优化**：坚决不用假 LCP 透明 PNG 或破坏 `lcp-discovery` 的黑科技，以极低 CPU/Inode 开销冲击 Mobile & Desktop 双 98–100 分。
- **fail-open 架构**：每个模块独立容错，出错自动回退原始 HTML，绝不白屏。
- **AI 一等公民**：9 个 REST 端点（支持 `X-EvolutionCache-Key` 密钥头或应用密码）+ WP-CLI + [`AGENTS.md`](AGENTS.md)。

### 核心能力一览（v2.2）

| 模块 | 说明 |
|---|---|
| 极速交付与 SWR | 单文件自包含 `advanced-cache.php`、纯体分离 `.meta.json` + `.html`/`.gz`/`.br`（零双倍 IO）、ETag 304、合并 `Vary`、`Link:` 103 Early Hints、SWR 过期秒返旧页（严格 `no-store`）+ 同源 HMAC 后台静默重建 |
| 服务器协同 | 自动识别 Hostinger / LiteSpeed 发 `X-LiteSpeed-Tag`/`X-LiteSpeed-Purge`（零外联）；Cloudflare `s-maxage` + `stale-while-revalidate`；Cookie 语言页自动降级 `private` 防 CDN 投毒 |
| 精准失效与游标预热 | 零 SQL `PurgeIndex` 按 URL + 多语种变体 + `/page/N/` + 归档页精准清除（WooCommerce 下单不再清全站）；断点游标异步预热（支持 CDATA + `hreflang` 100 子 sitemap、跳已热页、限流并发、双 UA） |
| 命中率与多语种 | 2026 全量广告/追踪参数归一化（`srsltid`/`gad_source`/`gbraid`/`ttclid`/`fbclid`/`utm_*` 等）；TranslatePress 6 语种前缀防碎片；空购物车可缓存；严格禁缓 `Set-Cookie: PHPSESSID` |
| 安全 HTML 与 CSS | `WP_HTML_Tag_Processor` + O(N) 状态机彻底隔离 `<script>`；词法压缩保护 `calc(100% + 20px)`、`.nav :hover`、含撇号注释、`@font-face` 分号与相对 `url()`；`<body>` `<style>` 原位压缩保序不反转层叠；自动 Critical CSS（≤20KB）+ Mode B REST 推送 + `media="print"` 低优异步 |
| JS 懒执行引擎 | 原位 `type="text/ec-delay"`（零 `<template>`/`<div>`）、默认 12000ms 超时（`0`=纯交互）、按序串行加载 + `DOMContentLoaded`/`load`/首次点击重放、排除外链自动降级 `defer` 并配对保护 `*-js-extra` |
| 图片 / LCP / 嵌入 | 智能 LCP 跳 Logo/国旗、纠正 WP 误加 `loading="lazy"`、Slot 1 `imagesrcset` 预加载、纠偏错写 `sizes`、本地位图与 SVG `viewBox` 自动补宽高锁死 CLS=0、后台异步多断点 AVIF/WebP（零阻塞 TTFB）、YouTube/Vimeo Facade + 视频延迟挂载 |
| 字体 / Section / A11y | 按需 `preconnect`（带 `crossorigin`）、按 `<html lang>` 剥离跨语种冗余字体 preload、Top-50 静态 Metric Override Fallback、首屏外 `<section>` `content-visibility: auto`、WCAG 2.5.3 解码中/阿文 `aria-label` |

### 安装与 AI 接管

1. 从 [Releases](../../releases) 下载 `evolutioncache.zip`，后台 **插件 → 安装插件 → 上传** 并激活。
2. 在后台 **EvolutionCache** 页面复制 API 密钥交给你的 AI 工具：

```bash
curl -H "X-EvolutionCache-Key: 你的密钥" https://你的域名/wp-json/evolutioncache/v1/status
curl -H "X-EvolutionCache-Key: 你的密钥" -X POST -H "Content-Type: application/json" \
     -d '{"urls":["/leather-sofa-manufacturer/"]}' https://你的域名/wp-json/evolutioncache/v1/purge
```

详见 [中文完整说明](README.zh-CN.md) 与 [AGENTS.md](AGENTS.md)。

### 推荐搭档：一键 VPS 建站与迁站工具包

还没有独立高速 VPS，或正打算把网站从 Cloudways / Hostinger / SiteGround 迁移出来？推荐搭配我们同系列的官方开源建站工具包：

👉 **[wp-vps-migration-kit（GitHub 官方仓库）](https://github.com/evolution301/wp-vps-migration-kit)**

- 一句 `/安装网站` 全自动搭好 **VPS + 1Panel + Docker（WordPress + MariaDB + Redis + PHP OPcache/JIT）+ Cloudflare**，支持全新建站、一机多站自动端口隔离，以及对老主机全程只读的服务器对服务器（S2S）高速迁移；
- 内置**直连容器端口的系统 WP-Cron**（彻底绕开 80 端口 301 与 Cloudflare 403）和自动避让的通用 `mu-plugin`，装上 **EvolutionCache** 即可零冲突跑满后台自动预热、AVIF/WebP 队列与 PageSpeed 手机/桌面双 100！

## License / 许可证

GPL-2.0-or-later. Author / 作者: **Evolution301**.
