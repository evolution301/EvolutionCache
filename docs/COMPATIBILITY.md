# Theme & Server Compatibility / 主题与服务器兼容性

English | [中文](#中文)

---

## English

EvolutionCache v2.1 is **theme-agnostic by design**. It hooks `plugins_loaded` at priority
`-999999` (outermost PHP output buffer so translation & path-rewriting plugins finish first),
never modifies theme files, and runs every module fail-open.

### Verified stacks / 生产与实验室实测环境

| Stack | v2.1 Integration | Status |
|---|---|---|
| Elementor / Elementor Pro / Hello Elementor | Editor & global kit invalidation (`elementor/editor/after_save`, `clear_cache`, `elementor_library`), `post-*.css` FOUC guard, all-breakpoint `elementor-hidden-*` LCP skip, sticky/motion/popup `content-visibility` guard, `frontend/element_handler_ready` first-click replay, Hello nav auto-`defer` | ✅ Verified |
| Gutenberg / FSE / GeneratePress / Astra / Kadence | In-place `<style>` minify/dedupe (zero cascade inversion), ≤20KB Critical CSS (`@import` fail-open), `wp-block-cover`/`media-text` `<picture>` guard, WP Interactivity API hydration replay, lightweight nav auto-`defer` | ✅ Verified |
| TranslatePress / WPML / Polylang (incl. RTL & subdirectory installs) | Directory prefix auto-discovery, `Dropin::canonicalHomeUrl()` & `home_base` subdirectory isolation, TRP v3 clickable switcher instant-click auto-`defer`, RTL cascade guard, mismatched-script font preload stripping, `hreflang` + DB warmer discovery | ✅ Verified |
| Hostinger / LiteSpeed / OpenLiteSpeed | Automatic `X-LiteSpeed-Cache-Control` / `X-LiteSpeed-Tag` / `X-LiteSpeed-Purge` (plus `.ls-purge-pending` for CLI/Cron) — zero outbound requests | ✅ Verified |
| Cloudflare Edge Cache & Early Hints | Remaining `s-maxage` + `Age` + `stale-while-revalidate=86400`, HTTP `Link:` headers for 103 Early Hints, strict `CDN-Cache-Control: no-store` on STALE, `private` on cookie-keyed language views | ✅ Verified |
| WooCommerce | Empty cart (`woocommerce_items_in_cart=0`) & bare session stay cached; targeted product/stock purge (orders no longer nuke entire site); `woocommerce-product-gallery__image` `<picture>` guard; `Set-Cookie: woocommerce_cart_hash` never cached | ✅ Verified |
| WP Hide / Custom `WP_CONTENT_DIR` | Dynamic URI mapping + `custom_path_aliases` (e.g. `/assets/ => /wp-content/`) + `evolutioncache_url_to_path` filter | ✅ Verified |
| Rank Math / Yoast / CF7 / Turnstile / Meta Pixel / GA4 / Clarity | Full 2026 ad param stripping (`srsltid`, `gad_source`, `gbraid`, `ttclid`, `fbclid`, etc.), interaction-driven JS delay with form `focusin` + 300px viewport early wake-up | ✅ Verified |

### Built-in compatibility controls

- **Decoupled switches**: turning off `page_cache` leaves CSS/JS/Image/Font/Section/A11y optimizations active; all 46 settings can be toggled independently.
- **Explicit keep attributes**: add `data-ec-keep` or `data-feathercache-keep` to any `<script>`, `<img>`, or `<section>` to opt it out; add `data-ec-blocking` on an excluded script to keep it synchronous instead of `defer`.
- **Exclusions**: URL prefix (`/checkout`) or regex (`#/product/.*#`), JS/CSS substring exclusions, extra bypass cookie prefixes (`cookie_exclude`), custom path aliases (`custom_path_aliases`).
- **Responsive single-cache default (`mobile_cache=0`)**: responsive `srcset`/`sizes` + `imagesrcset` preload achieves Mobile & Desktop dual 100 on one copy (saving 50% disk/warmer cost). When `mobile_cache=1` is enabled for non-responsive mobile templates, `Vary: Accept-Encoding, User-Agent, Sec-CH-UA-Mobile` is emitted in one combined header and the Warmer warms both Desktop and Mobile UAs.
- **Drop-in safety**: automatically takes over Seraphinite Accelerator's inert deactivation stub while refusing to overwrite any active third-party `advanced-cache.php`.

---

## 中文

EvolutionCache v2.1 采用**与主题无关的 fail-open 通用设计**：在 `plugins_loaded` 优先级 `-999999` 挂载最外层缓冲（确保位于多语种译文与路径改写插件之后），绝不改写主题文件。

### 生产与实验室验证矩阵

| 技术栈 | v2.1 深度适配机制 | 状态 |
|---|---|---|
| Elementor / Elementor Pro / Hello Elementor | 保存与全局套件联动失效（`elementor/editor/after_save`、`clear_cache`、`elementor_library`）、`post-*.css` 防 FOUC、全断点 `elementor-hidden-*` 跳过 LCP、粘性/动效/弹窗 `content-visibility` 保护、`frontend/element_handler_ready` 首次点击重放、Hello 导航自动 `defer` | ✅ 已验证 |
| Gutenberg / FSE / GeneratePress / Astra / Kadence | `<body>` 内联样式原位压缩去重（绝不反转层叠）、≤20KB 关键 CSS（`@import` fail-open）、`wp-block-cover`/`media-text` `<picture>` 保护、WP Interactivity API 水合重放、轻量导航自动 `defer` | ✅ 已验证 |
| TranslatePress / WPML / Polylang（含 RTL 与子目录安装） | 多语种目录前缀自动发现、`Dropin::canonicalHomeUrl()` 与 `home_base` 子目录隔离、TRP v3 可点击切换器首点直出 `defer`、RTL 层叠护栏、剥离跨语种字体 preload、`hreflang` + DB 兜底预热 | ✅ 已验证 |
| Hostinger / LiteSpeed / OpenLiteSpeed | 自动发 `X-LiteSpeed-Tag`/`X-LiteSpeed-Purge` 响应头实现零外联服务器级缓存同步，CLI/Cron 经 `.ls-purge-pending` 补发 | ✅ 已验证 |
| Cloudflare 边缘缓存与 103 Early Hints | 输出剩余 `s-maxage` + `Age` + `stale-while-revalidate=86400`、`Link:` 预加载头；STALE 严格 `CDN-Cache-Control: no-store`、语言 Cookie 视图降级 `private` | ✅ 已验证 |
| WooCommerce | 空购物车（`woocommerce_items_in_cart=0`）与裸会话保持缓存；精准商品/库存失效（下单不再清全站）；`woocommerce-product-gallery__image` `<picture>` 保护；禁缓 `Set-Cookie: woocommerce_cart_hash` | ✅ 已验证 |
| WP Hide / 自定义 `WP_CONTENT_DIR` | 动态 URI 映射 + `custom_path_aliases`（如 `/assets/ => /wp-content/`）+ `evolutioncache_url_to_path` filter | ✅ 已验证 |
| Rank Math / Yoast / CF7 / Turnstile / Meta Pixel / GA4 | 2026 全量 38 项营销参数归一化、表单 `focusin` + 300px 视口提前唤醒验证码、排除脚本自动降级 `defer` 并配对保留 `*-js-extra` | ✅ 已验证 |

### 兼容兜底工具

- **模块完全解耦**：关闭 `page_cache` 不影响前端 CSS/JS/图片/字体/Section/A11y 优化；46 项开关均可独立生效。
- **显式保护标记**：给任意 `<script>`、`<img>` 或 `<section>` 加 `data-ec-keep`（兼容 `data-feathercache-keep`）即可豁免改写；给排除脚本加 `data-ec-blocking` 可保留同步阻塞。
- **单缓存响应式优先**：默认 `mobile_cache=0` 靠响应式 `srcset/sizes` + `imagesrcset` 冲击双 100（省 50% 磁盘与预热）；开启 `mobile_cache=1` 时自动发合并 `Vary` 头并开启双 UA 预热。
- **Drop-in 冲突保护**：自动接管 Seraphinite 停用后的惰性占位文件，绝不覆盖正在运行的其他缓存插件。
