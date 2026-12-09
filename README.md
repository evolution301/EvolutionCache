<div align="center">

# EvolutionCache

**Evolution301 AI 建站基础设施 · 极速缓存引擎（3/4）**

*无脑安装即提速 · 3 档一键稳妥兜底 · 全网首个支持 AI 自主排障自愈的 WordPress 双 100 缓存插件*

[![Version](https://img.shields.io/badge/版本-v2.4.1-09090b?style=flat-square)](../../releases)
[![WordPress](https://img.shields.io/badge/WordPress-5.8%2B-0f172a?style=flat-square)](https://wordpress.org/)
[![PHP](https://img.shields.io/badge/PHP-7.4%20%7C%208.2%20%7C%208.4-4f46e5?style=flat-square)](https://www.php.net/)
[![Security](https://img.shields.io/badge/纵深安全-v2.4%20防直访%20%2B%20防击穿%20%2B%20限流-16a34a?style=flat-square)](SECURITY.md)
[![Privacy](https://img.shields.io/badge/零遥测%20·%20零外连%20·%20零授权码-16a34a?style=flat-square)](SECURITY.md)
[![License](https://img.shields.io/badge/许可证-GPLv2%2B-64748b?style=flat-square)](#开源协议)

[30 秒上手](#一30-秒上手装上就能跑) ·
[3 档模式怎么选](#二不懂技术别乱点3-档一键模式) ·
[异常 3 步止血与 AI 自愈](#三页面出问题怎么办3-步止血--ai-自动精修) ·
[v2.4 纵深安全防护](#四开源安全设计v24-纵深防护) ·
[AI 建站四大金刚矩阵](#五evolution301-ai-建站四大金刚开源底座) ·
[工程架构与开发者文档](#六工程架构与技术原理开发者参考)

</div>

---

## 为什么选择 EvolutionCache？

装缓存插件最怕两件事：**一是开关几十个看花了眼，越调越乱；二是优化太猛把按钮或排版搞炸，半夜丢询盘只能卸载。**

EvolutionCache 从第一行代码起就按现代 AI 建站与真实业务体验设计：

- **开箱即双 100**：默认参数已针对现代 AI 建站落地页、Elementor、Gutenberg、GeneratePress、Astra、Kadence、WooCommerce 以及 EvolutionTranslate / TranslatePress / WPML / Polylang 多语种（含阿拉伯语 RTL）调至最优，目标 PageSpeed 手机与桌面双 98–100 分。
- **小白零门槛**：后台按高频业务顺位重排，日常只需看总览页的 **3 个大档位**；30 项低频底层参数默认折叠，不怕手误改坏。
- **出事 3 秒止血**：WordPress 顶部黑条随时可点 **「紧急安全模式」**（纯静态缓存、零代码改写），自动保留独立配置快照，排完错一键无损还原。
- **交给你的 AI 自己修**：内置带口令防击穿的 `?noec` 原样对比与可写 REST 调优接口，在后台一键复制排障指令发给 Cursor / Antigravity / Claude Code / Codex，AI 自己查源码、自己加精准白名单、自己清缓存验货。
- **纯粹干净、开源纵深安全**：无授权码、无付费墙、无任何遥测上报、零第三方依赖库、零前台外网请求；`v2.4` 内置 `config.php` 物理防直访、`?noec` 口令防 DoS 击穿与 REST 防爆破限流。

---

## 一、30 秒上手：装上就能跑

1. 前往本仓库右侧 **[Releases 页面](../../releases)**，下载最新版的 `evolutioncache.zip`。
2. 登录 WordPress 后台 → **插件 → 安装插件 → 上传插件** → 启用。
3. **完成。** 插件会自动写入独立缓存入口并启动后台静默预热与图片 AVIF/WebP 转码队列。

> [!TIP]
> **后续免手动更新**：进入 WordPress 后台 **EvolutionCache → 总览与快速控制**，点击 **「开启自动更新」**，以后本仓库发布新版本时你的网站会自动收到 WordPress 原生更新（仅在后台检测，零前台请求）。

---

## 二、不懂技术别乱点：3 档一键模式

绝大多数站点**不需要**去翻几十个技术开关。在插件总览页直接按自己网站情况三选一即可（切换前会自动保存快照，你写过的排除网址、白名单与 API 密钥**绝不会丢失**）：

| 性能档位 | 一句话适用场景 | 它会自动为你做什么 |
|---|---|---|
| **极速双 100**（默认推荐） | 现代 AI 建站、GeneratePress / Astra / Elementor 等主流新站 | 开启全套静态缓存、自动 Critical CSS、JS 交互延迟与后台多断点 AVIF/WebP，全力冲击手机/桌面双 100 |
| **稳健兼容模式** | 装了很多老插件、重型主题或复杂第三方表单的站点 | 保留整页缓存、CSS 压缩、JS 仅外链 `defer` 与图片懒加载/防跳动；自动关闭激进的延迟与 `<picture>` 改写 |
| **纯净缓存（安全模式）** | 站点临时出现样式或交互异常，需要 3 秒立刻恢复业务 | **零 HTML / CSS / JS / 图片改写**，仅保留静态整页缓存与 Brotli/Gzip 极速直出，100% 不破坏任何页面 |

---

## 三、页面出问题怎么办？3 步止血 + AI 自动精修

如果某天升级主题或装了新插件后，发现某个页面的按钮点不动、轮播卡住或排版错位，**完全不需要卸载插件**，照着这 3 步 1 分钟内解决：

### 第 1 步 · 3 秒分清是不是缓存插件的锅
在已登录管理员状态下点击前台顶部工具栏 **EvolutionCache → 原样无优化对比 (?noec=1)**（匿名或 AI 排障时使用后台自动拼好的站点专属短口令 `?noec=<token>`）：
- 加上诊断参数后页面恢复正常 → 确认是某项前端优化与新插件冲突；
- 加上诊断参数后依然异常 → 问题出在主题或页面自身，与缓存插件无关。

### 第 2 步 · 按症状 10 秒临时止血（先保业务）
- **急着先恢复业务**：直接点顶部 WordPress 工具栏 **EvolutionCache → 紧急安全模式（纯缓存止血）**，网站立刻恢复原样且仍保持静态秒开；
- **只有某 1~2 个页面异常**：进入 **缓存与排除**，把该页面路径（如 `/promo/`）填入 **「排除缓存 URL」**，该页即刻跳过全部缓存与前端优化，其余页面照常满速；
- **按钮/弹窗/轮播失灵**：切到 **稳健兼容模式**，或在 **加速开关与白名单** 里把对应插件关键词填进 **JS 排除白名单**；
- **排版错位/闪屏**：关闭 **自动 Critical CSS** 或把样式名填入 **CSS 排除白名单**。

### 第 3 步 · 丢给你的 AI 自动精修（最省心）
1. 打开后台 **EvolutionCache → AI 接管与开发者**；
2. 点击顶部 **「复制排障指令（含当前密钥与诊断口令）」**；
3. 把复制的内容发给你的 AI 工具（Antigravity / Cursor / Claude Code / Codex），补一句“产品页点图片不弹画册了”。

你的 AI 会自动完成整套闭环：
1. 对比 `问题页` 与 `问题页?noec=<token>` 源码，精准定位冲突的脚本或样式；
2. 调用 `POST /wp-json/evolutioncache/v1/settings` 增量追加精确白名单（不改整站高分、不覆盖原有名单）；
3. 精准清除该页缓存并再次复测确认修好。

---

## 四、开源安全设计（v2.4 纵深防护）

全开源不代表不安全——本插件以白盒攻防标准从插件层与服务器层双向加固：

1. **`config.php` 物理防直访**：运行时配置由明文 `config.json` 升级为带 `<?php die(); ?>` 封皮的 `config.php`（自动清理旧 JSON），即使在未配规则的裸 Nginx/OpenResty 主机上被外网直访也仅返回 0 字节空白；
2. **`?noec` 防 DoS 击穿保护**：默认仅登录管理员可用 `?noec=1`，匿名与 AI 排障需携带与 API 密钥联动的 12 位 HMAC 短口令 `?noec=<token>`，彻底防止恶意脚本绕过缓存打垮源站；
3. **REST 密钥限流 + 一键总开关**：`X-EvolutionCache-Key` 支持后台随时关闭（不使用 AI 接管时攻击面归零），并内置单 IP 连续鉴权失败限流（触发 `HTTP 429` 锁定）；通过密钥仅可读写缓存白名单配置，无法触碰服务器文件、无法执行代码、无法改密钥，且每次改动自动存快照支持 `{"rollback": true}` 秒级回滚；
4. **纵深底线**：全仓零 SQL、零 `eval`、零 `unserialize`、零系统命令执行；静态资产读取严格锁死扩展名白名单与 `realpath` 沙箱，Critical CSS 清洗严防 `<script` / `javascript:` / `expression(`；兼容加固 PHP-FPM 禁用 `getmypid` 等函数的环境。

---

## 五、Evolution301 AI 建站「四大金刚」开源底座

`EvolutionCache` 是 **[Evolution301](https://github.com/evolution301)** 开源 AI 建站基础设施套件的 **第 3 块拼图**，四个开源项目在底层原生打通、零冲突开箱满血：

| 环节 | 开源项目 | 协同亮点 |
|---|---|---|
| **1. 服务器与安全底座** | **[wp-vps-migration-kit](https://github.com/evolution301/wp-vps-migration-kit)** | 自动编排 Docker + Redis + PHP OPcache/JIT + 直连容器端口 WP-Cron + Nginx/Apache 封死 `feathercache/` 私有目录并启用 `mod_remoteip` 还原真实 IP |
| **2. 品牌视觉与设计系统** | **[brand-vi-architect](https://github.com/evolution301/brand-vi-architect)** | 建站前先确立唯一 VI 2.0 视觉规范、设计变量与组件库，让高定视觉与双 100 性能从源头兼得 |
| **3. 整页缓存与双 100 加速** | **[EvolutionCache](https://github.com/evolution301/EvolutionCache)**（本仓库） | 零拷贝整页缓存、AVIF/WebP 分桶转码、作用域 JS 延迟与 AI 自主排障自愈 |
| **4. AI 原生语义多语言** | **[EvolutionTranslate](https://github.com/evolution301/EvolutionTranslate)** | 与本插件共享 VI 2.0 后台设计并完成 **5 项内核级原生握手**：语种目录自动共享、翻译定稿精准按页清缓、多语种自动预热、首屏切换器 `data-ec-keep="1"` 零误伤、全系 AI 联合运维 |

---

## 六、工程架构与技术原理（开发者参考）

> 下文面向架构师、运维工程师与接入 EvolutionCache 的 AI Agent。所有静态安全与架构红线均由 [`tests/lint-invariants.php`](tests/lint-invariants.php) 自动强制校验。

### 1. 请求生命周期（命中零双倍 IO · 未命中确定性单次优化）

1. **命中路径（WordPress 启动前直出）**：独立自包含的 `wp-content/advanced-cache.php` 拦截匿名 GET/HEAD 请求，读取 `config.php` 与 ~200B `.meta.json` 校验 ETag/TTL/SWR 与变体键，随后通过 `readfile()` 直接零拷贝输出预压缩的 `.html.br`（Brotli L9）或 `.html.gz`（Gzip L9），零 WordPress 内核与数据库开销。
2. **未命中路径（单次确定性管线）**：`HtmlPipeline` 在 `plugins_loaded`（优先级 `-999999`）挂起最外层输出缓冲，依次流经：
   `HtmlContext → Fonts → Css → Images / Embeds → Sections → A11y → Js → HeadInjector → minifyHtml`
   所有子模块均运行在独立 `try/catch` Fail-Open 边界内，任意异常自动无损回退原始 HTML，绝不白屏。

### 2. 八大核心工程引擎（v2.4.1）

| 工程模块 | 核心实现亮点 |
|---|---|
| **整页缓存与 SWR** | 纯体分离存储（`.meta.json` / `.html` / `.gz` / `.br`）、ETag 304 零正文响应、合并 `Vary`、Cloudflare 103 Early Hints `Link:` 头；SWR 过期先返旧页（严格 `private, no-store` 防 CDN 缓存陈旧页）+ 同源 HMAC 签名后台静默重建 |
| **服务器与 CDN 协同** | 自动识别 Hostinger / LiteSpeed 发送 `X-LiteSpeed-Tag` / `X-LiteSpeed-Purge`；精准计算剩余 `s-maxage` + `Age`；语言 Cookie 视图自动降级 `private` 防 CDN 跨语种投毒；授权 `?noec` 全链路锁死 `Cache-Control: no-store`、`CDN-Cache-Control: no-store`、`X-LiteSpeed-Cache-Control: no-cache` |
| **零 SQL 精准失效与自驱预热** | SHA-256 反向索引 `PurgeIndex` 精准清理编辑页 + `/page/N/` + 多语种变体（WooCommerce 下单不误清全站）；多通道自驱游标预热（WP-Cron + FastCGI/LiteSpeed 响应后切片 + HMAC 环回自驱与冷却），支持 100 子 Sitemap、CDATA、`hreflang` 与 DB 兜底发现 |
| **通用 WP 与多语种治理** | 自动归一化 38 项广告/营销追踪参数（`srsltid`/`gad_source`/`gbraid`/`wbraid`/`ttclid`/`fbclid`/`utm_*` 等）；原生读取 **EvolutionTranslate** 并兼容 TranslatePress / WPML / Polylang 多语种目录与子目录 `home_base` 隔离；空购物车保持缓存；严禁公开缓存 `Set-Cookie: PHPSESSID` |
| **安全 HTML 与 CSS 引擎** | `WP_HTML_Tag_Processor` + O(N) 状态机屏蔽 `<script>`/`<style>`/`<noscript>`；O(N) 词法压缩保护 `calc()`、Tailwind 转义类、`:hover`、`@font-face` 与相对 `url()`；≤20KB 自动 Critical CSS 实现双向碰撞闭包消除 RTL/LTR 级联反转 |
| **作用域 JS 延迟与反混淆** | 原位改写 `type="text/ec-delay"`，严格作用域捕获并定向回放 `DOMContentLoaded`/`readystatechange`/`load`/`pageshow`；通过句柄捕获与词法跨 `<script>` 依赖闭包保活同源交互逻辑；被动 `scrollY > 40` 唤醒（Lighthouse TBT 保持 0ms） |
| **智能 LCP 与 256 分桶转码** | 智能跳过页头 Logo / 国旗 / 隐藏节点锁定真实首屏 LCP，Slot 1 `imagesrcset` 预加载，自动补齐位图与 SVG `width`/`height` 锁死 CLS=0；256 桶 `assets/img/{hh}/` 异步生成多断点 AVIF/WebP；YouTube/Vimeo 静态 Facade |
| **字体、无障碍与安全铁律** | 按需 `preconnect`、按 `<html lang>` 剥离跨语种字体 preload、内置 Top-50 静态 Metric Override 回退表（零外联）；WCAG 2.5.3 解码中/阿文链接无障碍标签；全站零 SQL、零 `eval`、`config.php` 物理防直访、静态资产扩展名白名单与 SSRF 同源防重放 |

---

### 3. 机器接口速查（REST API & WP-CLI）

> 所有 REST 端点统一挂在 `https://<你的域名>/wp-json/evolutioncache/v1`，支持 `X-EvolutionCache-Key` 请求头、WordPress Application Password 或管理员 Cookie + Nonce 鉴权。

<details>
<summary><strong>点击展开：REST API 端点清单（9 路由 / 10 操作）与 WP-CLI 常用命令</strong></summary>

#### REST API

| 方法 | 路径 | 用途与示例载荷 |
|---|---|---|
| `GET` | `/status` | 版本、当前档位、安全模式/快照状态、Drop-in、缓存明细、图片队列与预热游标 |
| `GET` | `/settings` | 获取全部配置 + `preset` / `safe_mode` / `has_snapshot`（`api_key` 始终脱敏） |
| `POST` | `/settings` | AI 读写调优：`{"append":{"js_delay_exclude":["swiper"]}}`、`{"remove":{...}}`、`{"preset":"balanced"}`、`{"safe_mode":true\|false}`、`{"rollback":true}` 或白名单局部 `{"settings":{...}}`（严禁改 `api_key`，自动快照并清缓） |
| `POST` | `/purge` | 精准清除：`{"urls":["/path/","/ar/"],"soft":false}`（单次最多 100 条同源路径） |
| `POST` | `/flush` | 清空全部页面缓存：`{"assets":false}`（设 `true` 同步清理静态资产目录） |
| `POST` | `/warm` | 启动断点游标预热：`{"limit":150,"reset":true}` |
| `GET` | `/warmer` | 实时读取预热进度、缓存统计（`stats`）与图片转码进度（`images`） |
| `POST` | `/warmer/tick` | 执行单次有界预热切片（空闲时顺带推进图片队列，支持 30s HMAC 签名回环） |
| `POST` | `/images/tick` | 执行单次媒体库扫描与多断点 AVIF/WebP 转码切片（支持 30s HMAC 签名回环） |
| `POST` | `/critical-css` | 推送 Mode B 预计算关键 CSS：`{"path":"/","css":"...","mobile":false}` |

#### WP-CLI（兼容旧别名 `wp feathercache`）

```bash
wp evolutioncache status                              # 查看版本、档位、安全模式、缓存与预热状态
wp evolutioncache preset <turbo|balanced|cache_only>  # 一键切换性能档位（自动快照并清缓）
wp evolutioncache safe-mode <on|off>                  # 开启/退出紧急安全模式（自动恢复独立急救快照）
wp evolutioncache rollback                            # 撤销最近一次配置快照
wp evolutioncache purge /page-a/ /ar/page-a/ [--soft] # 按 URL 及多语种/分页变体精准失效
wp evolutioncache flush [--assets]                    # 清空全部页面缓存（可选含资产）
wp evolutioncache warm --limit=200 --budget=0 --reset # 断点游标全站预热
wp evolutioncache config                              # 重建 config.php 并刷新 advanced-cache.php
```

</details>

### 4. 运行环境、本地验证与延伸文档

- **运行环境**：WordPress `5.8+` · PHP `7.4` / `8.2` / `8.4` · Apache / Nginx / OpenResty / LiteSpeed（Hostinger）
- **本地零依赖自动化门禁**（无需数据库与独立 Web 服务器）：
  ```bash
  php tests/lint-invariants.php  # 静态安全、纯 PHP Drop-in 与版本一致性门禁
  php tests/run-tests.php        # Phase A：单元测试、前端管线、安全攻防与后台 UI 断言
  php tests/serve-test.php       # Phase B：真实 HTTP Drop-in 端到端断言
  ```
- **延伸文档**：
  - [安全通告流程（SECURITY.md）](SECURITY.md) · [更新日志（CHANGELOG.md）](CHANGELOG.md) · [验证命令（AGENTS.md）](AGENTS.md)

---

## 开源协议

本项目基于 **GPL-2.0-or-later** 开源发布，由 **[Evolution301](https://github.com/evolution301)** 维护。
