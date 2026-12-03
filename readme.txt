=== EvolutionCache ===
Contributors: evolution301
Tags: performance, cache, pagespeed, brotli, lcp, core-web-vitals
Requires at least: 5.8
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 2.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

面向现代 AI 建站 WordPress 的轻量级整页缓存与双 100 前端性能优化引擎。无许可证、无遥测、零第三方依赖、零外网请求，全链路 fail-open。

== Description ==

EvolutionCache v2.0 专为现代 AI 建站 WordPress（GeneratePress、多 section 落地页、大段内联样式、TranslatePress 多语种含 RTL、WooCommerce、Meta/Google 广告落地页）设计。只在缓存未命中时做一次 HTML5 安全优化，命中时通过单文件自包含 `advanced-cache.php` 在 WordPress 启动前零双倍 IO 直出 Brotli/Gzip 静态页。

核心特性（45 项精细配置与独立开关，默认开箱即双 100 最优）：

* 极速整页缓存与 SWR：纯体分离存储（`.meta.json`/`.html`/`.gz`/`.br`）、ETag 304、合并 `Vary`、`Link:` 103 Early Hints、SWR 过期先返旧页（严格 `no-store`）+ 同源 HMAC 后台静默重建
* Hostinger / LiteSpeed & Cloudflare 协同：自动发 `X-LiteSpeed-Tag`/`X-LiteSpeed-Purge`（零外联）、`s-maxage` + `Age` + `stale-while-revalidate`、语言 Cookie 防 CDN 跨语种投毒
* 精准失效与游标预热：零 SQL `PurgeIndex` 按 URL + `/page/N/` + 多语种变体精准清除；断点游标异步预热（支持 100 子 sitemap + CDATA + `hreflang` + 跳已热页 + 限流并发）
* 2026 广告参数与多语种：自动忽略 `srsltid`/`gad_source`/`gbraid`/`ttclid`/`fbclid`/`utm_*` 等 38 项追踪参数；TranslatePress 多语种前缀防碎片；空购物车保持缓存；严格禁缓 `Set-Cookie: PHPSESSID`
* CSS 治理引擎：词法安全压缩（保护 `calc(100% + 20px)`、`.nav :hover`、`@font-face` 分号与相对 `url()`）、`<body>` `<style>` 原位保序、≤20KB 自动 Critical CSS + Mode B REST 推送 + `media="print"` 低优异步
* JS 懒执行引擎：原位 `type="text/ec-delay"`、默认 12000ms 超时（`0`=纯交互）、按序执行 + `DOMContentLoaded`/`load`/首次点击重放、排除外链降级 `defer` 并保护 `*-js-extra`
* 图片 / LCP / 嵌入：智能 LCP 跳过 Logo 与国旗、纠正 WP 误加 `loading="lazy"`、Slot 1 `imagesrcset` 预加载、纠偏错写 `sizes`、本地位图与 SVG `viewBox` 自动补宽高锁死 CLS=0、异步多断点 AVIF/WebP 队列、YouTube/Vimeo Facade + 视频延迟挂载
* 字体 / Section / A11y：按需 `preconnect`（带 `crossorigin`）、按 `<html lang>` 剥离跨语种字体 preload、Top-50 静态 Metric Override Fallback、首屏外 `<section>` `content-visibility: auto`、WCAG 2.5.3 无障碍链接标签
* AI 一等公民：7 个 REST 端点（`X-EvolutionCache-Key` 密钥头或应用密码）+ WP-CLI（`wp evolutioncache status|flush|purge|warm|config`）

== Installation ==

1. 上传 `evolutioncache.zip` 并激活插件。
2. 无需额外配置即可生效；后台左侧菜单 "EvolutionCache" 可查看状态、获取 AI 接管密钥或展开高级设置。

== Changelog ==

= 2.0.0 =
* 重大升级：纯体分离 Brotli/Gzip 缓存 + SWR 后台静默重建 + Hostinger LiteSpeed 原生 Tag/Purge 联动 + 零 SQL 精准 URL 失效 + 断点游标多语种预热 + 2026 广告参数归一化
* 新增双 100 前端引擎：`WP_HTML_Tag_Processor` 安全解析层、词法 CSS 压缩与自动 Critical CSS、原位 JS 懒执行（12s 默认/首次点击重放）、智能 LCP + 异步多断点 AVIF/WebP + SVG/位图宽高锁 CLS、跨语种字体治理与 Metric Override、首屏外 `<section>` `content-visibility: auto`
* 修复多项 P0 Bug：后台开关无法关闭、API 密钥轮换失效、`page_cache=0` 误关前端优化、前台工具栏按钮缺失、`/feedback/` 被 `/feed` 误排除、`Vary` 头覆盖、`PHPSESSID` 隐私缓存风险等
* 详见仓库 `CHANGELOG.md`。

= 1.3.3 =
* 浏览器协商缓存头、自动 OPcache 清理、AI REST API 专用密钥认证。

= 1.3.0 =
* AI 接管 REST API、`AGENTS.md`、超大图 WebP 压缩、A11y 链接增强、Seraphinite 占位接管。
