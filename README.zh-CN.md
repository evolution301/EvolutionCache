# EvolutionCache v2.2 中文说明（完整版）

> 本文档是 [README.md](README.md) 中文部分的展开。English users: see [README.md](README.md).

EvolutionCache 是一个**面向现代 AI 建站 WordPress 的轻量级整页缓存与双 100 前端性能优化插件**，目标是以 1/100 的 CPU 与 Inode 开销全面超越 Seraphinite Accelerator、WP Rocket 等重型方案：无许可证验证、无遥测、零第三方依赖、零外网请求，并且**为 AI 工具接管而生**。

## 它如何工作

1. **命中路径（零双倍 IO）**：匿名访客请求在 WordPress 核心加载前被单文件自包含的 `wp-content/advanced-cache.php` 拦截——先仅读 ~200B `.meta.json`，支持 ETag 304（0 字节正文读取）、Brotli (`.br`) / Gzip (`.gz`) 纯体直出、Cloudflare 103 Early Hints `Link:` 头，以及过期 SWR 秒返旧页 + 同源 HMAC 后台静默重建。
2. **未命中路径（确定性安全管线）**：`HtmlPipeline` 在 `plugins_loaded` 优先级 `-999999` 启动最外层缓冲（确保位于 TranslatePress / WP Hide 之后拿到最终译文与改写后的 HTML），依次执行 `HtmlContext → Fonts → Css → Images(+Embeds) → Sections → A11y → Js → HeadInjector → minifyHtml`，一次优化并纯体分离落盘。
3. **fail-open 安全底线**：任何优化模块抛异常自动回退原样输出，绝不白屏。

## 功能模块（46 项后台独立开关与规则，共 48 键 Schema，低频项默认折叠）

| 模块 | 说明 |
|---|---|
| 整页缓存与 SWR | SHA-256 哈希路径、纯体分离（`.meta.json`/`.html`/`.gz`/`.br`）、ETag 304、合并 `Vary`、TTL + SWR 86400s 过期先返旧页（严格 `no-store`）+ 后台同源 HMAC 静默重建 |
| LiteSpeed / CDN 协同 | 自动检测 Hostinger / LiteSpeed 发 `X-LiteSpeed-Tag`/`X-LiteSpeed-Purge`（零外联）；输出剩余 `s-maxage` + `Age` + `Link:` Early Hints；语言 Cookie 视图自动降级 `private` 防跨语种投毒 |
| 精准失效与自驱预热 | 零 SQL `PurgeIndex` 按文章/Elementor 页面/商品 + TranslatePress/WPML/Polylang 多语种变体 + `/page/N/` + 首页/归档页精准清除；多通道自驱预热（WP-Cron + FastCGI/LiteSpeed 响应后切片 + HMAC 环回自驱与冷却 + 后台浏览器接力），支持 100 子 sitemap + CDATA + `hreflang` + DB 兜底发现 + 跳已热页 + 限流并发 + 双 UA |
| 2026 营销参数与通用 WP 兼容 | 自动归一化 38 项广告/自然点击参数（`srsltid`/`gad_source`/`gbraid`/`wbraid`/`ttclid`/`fbclid`/`utm_*` 等）；TranslatePress/WPML/Polylang 多语种与子目录 `home_base` 防碎片；Elementor/Divi/Bricks/Beaver/WPBakery 编辑器自动旁路；空购物车保持缓存；禁缓 `Set-Cookie: PHPSESSID` |
| 安全 HTML 与 CSS | `WP_HTML_Tag_Processor` + O(N) 状态机保护 `<script>` 不被改写；词法压缩守护 `calc(100% + 20px)`、`.nav :hover`、`@font-face` 分号与相对 `url()`；`<body>` `<style>` 原位保序不反转层叠；自动 Critical CSS（≤20KB，含 `@import` fail-open 与 Elementor `post-*.css` 保护）+ Mode B REST 推送 + `media="print"` 低优异步 |
| JS 交互延迟引擎 | 原位 `type="text/ec-delay"`（零 `<template>`/`<div>`）、默认 12000ms 超时（`0`=纯交互无 `setTimeout`）、经典脚本与 ES Module（`modulepreload`、动态 `import()`/`import.meta`）按序执行 + Elementor/Interactivity API 首次点击重放；零依赖轻量语言切换器/菜单脚本（如 TranslatePress v3、Hello Elementor）自动保留 `defer` 并连带保护 `*-js-extra` |
| 图片 / LCP / 媒体 | 智能跳过 Header Logo、国旗与 `elementor-hidden-*` 响应式隐藏节点精准锁定 Hero LCP、纠正 WP 误加 `loading="lazy"`、Slot 1 `imagesrcset` 预加载、自动纠偏错写 `sizes`、本地位图与 SVG `viewBox` 自动补宽高锁死 CLS=0、保护 Gutenberg/轮播/WooCommerce 图库 `<picture>` 脆弱容器、异步多断点 384/480/768/1024w WebP/AVIF（零阻塞冷 TTFB）、YouTube/Vimeo Facade + 视频延后挂载 |
| 字体 / Section / A11y | 按需 `preconnect`（带 `crossorigin`）、按 `<html lang>` 剥离跨语种冗余字体 preload、Top-50 静态 Metric Override Fallback、Elementor/粘性/固定定位安全的首屏外 `<section>` `content-visibility: auto`、WCAG 2.5.3 中/阿文 `aria-label` 与 `rel="noopener"` |
| 管理后台与 AI API | 4 标签 Bento 控制面板（含磁盘统计、自驱预热与图片转码实时联动进度、WP-Cron 健康提示、精准 URL 清除、API 密钥掩码/显示/复制）、前后台工具栏下拉菜单（含前台「清除当前页缓存」）、POST 安全表单、9 个 REST 端点（含 `POST /warmer/tick` 与 `POST /images/tick`）+ WP-CLI + `AGENTS.md` |

## AI 工具接管指南

支持两种认证方式（优先推荐专用密钥头，兼容会剥离 `Authorization` 头的主机）：

```bash
KEY="后台 EvolutionCache 页面复制的 API 密钥"
SITE="https://你的域名"

# 1. 查看健康状态与预热进度
curl -H "X-EvolutionCache-Key: $KEY" "$SITE/wp-json/evolutioncache/v1/status"

# 2. 按 URL 精准清缓存（不误杀全站）
curl -H "X-EvolutionCache-Key: $KEY" -X POST -H "Content-Type: application/json" \
     -d '{"urls":["/leather-sofa-manufacturer/","/ar/"]}' "$SITE/wp-json/evolutioncache/v1/purge"

# 3. 推送 Playwright/AI 精确提取的 Critical CSS（Mode B）
curl -H "X-EvolutionCache-Key: $KEY" -X POST -H "Content-Type: application/json" \
     -d '{"path":"/","css":"body{margin:0}","mobile":false}' "$SITE/wp-json/evolutioncache/v1/critical-css"

# 4. 全站清空（可选 {"assets":true} 连同静态优化副本一并清空）
curl -H "X-EvolutionCache-Key: $KEY" -X POST "$SITE/wp-json/evolutioncache/v1/flush"

# 5. 触发断点游标预热（不篡改默认设置）与查询进度
curl -H "X-EvolutionCache-Key: $KEY" -X POST -H "Content-Type: application/json" \
     -d '{"limit":150,"reset":true}' "$SITE/wp-json/evolutioncache/v1/warm"
curl -H "X-EvolutionCache-Key: $KEY" "$SITE/wp-json/evolutioncache/v1/warmer"
```

SSH 下使用 WP-CLI：

```bash
wp evolutioncache status
wp evolutioncache purge /leather-sofa-manufacturer/ /ar/
wp evolutioncache flush --assets
wp evolutioncache warm --limit=200 --budget=0 --reset
wp evolutioncache config
```

详细接口规范与安全不变量请见 [AGENTS.md](AGENTS.md) 与 [docs/AI-INTEGRATION.zh-CN.md](docs/AI-INTEGRATION.zh-CN.md)。

## 推荐搭配：一键 VPS 建站与迁站工具包

如果你想直接获得与 EvolutionCache 实测双 100 同款的高速服务器底座，推荐先用我们配套开源的 AI 一键建站与迁站工具包搭建环境：

👉 **[evolution301/wp-vps-migration-kit](https://github.com/evolution301/wp-vps-migration-kit)**

- 支持 **全新空白 VPS 一键装机**、**已有 VPS 一机多站自动端口隔离**，以及从 **Cloudways / Hostinger / SiteGround** 只读 S2S 高速迁站；
- 自动配齐 **1Panel + Docker（WordPress + MariaDB + 纯内存 Redis + PHP OPcache/JIT）+ Cloudflare 加速 + 直连容器端口的系统 WP-Cron**（绕过 80 端口 301 与 Cloudflare 403，确保 EvolutionCache 无人值守预热与 AVIF/WebP 转码全天候在线）；
- 内置 `site-speed-core.php` 已自动识别 EvolutionCache 并优雅让出 JS 与缓存头控制权，装完即用、零冲突。

## 常见问题

- **关闭整页缓存后，CSS/JS/图片优化还生效吗？** 生效！v2.0 已彻底解耦 `page_cache=0` 与前端优化管线，每个模块完全独立开关。
- **在 Hostinger / LiteSpeed 上点"清缓存"还会有旧缓存吗？** 不会。v2.0 内置 `ServerBridge` 自动通过 `X-LiteSpeed-Tag` 与 `X-LiteSpeed-Purge` 响应头联动服务器级缓存，CLI/Cron 清缓存会在下一请求自动下发清除头。
- **和 Cloudflare 冲突吗？** 深度协同。缓存命中发 `Cache-Control: public, max-age=0, must-revalidate, s-maxage=<剩余TTL>, stale-while-revalidate=86400` 与 `Link:` 103 Early Hints；SWR 旧页严发 `private, no-store` 与 `CDN-Cache-Control: no-store` 绝不投毒边缘。
- **使用了 WP Hide 改写了 `wp-content` 路径怎么办？** 在后台高级设置"自定义路径映射"填入 `/assets/ => /wp-content/` 即可让本地 CSS 压缩与图片宽高/AVIF 队列正常定位磁盘文件。

## 许可证

GPL-2.0-or-later。作者：**Evolution301**。
