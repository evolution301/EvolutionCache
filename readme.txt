=== EvolutionCache ===
Contributors: evolution301
Tags: performance, cache, pagespeed, brotli, lcp, core-web-vitals
Requires at least: 5.8
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 2.4.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

面向现代 AI 建站 WordPress 的轻量级整页缓存与双 100 前端性能优化引擎。无许可证、无遥测、零第三方依赖、零外网请求，全链路 fail-open。

== Description ==

EvolutionCache v2.3 面向全生态 WordPress 网站（Elementor / Hello Elementor、Gutenberg / FSE、GeneratePress、Astra、Kadence、WooCommerce、EvolutionTranslate / TranslatePress / WPML / Polylang 多语种含 RTL 与子目录安装，以及现代 AI 建站落地页）。只在缓存未命中时做一次 HTML5 安全优化，命中时通过单文件自包含 `advanced-cache.php` 在 WordPress 启动前零双倍 IO 直出 Brotli/Gzip 静态页。

核心特性（46 项精细配置与独立开关，共 48 键 Schema，默认开箱即双 100 最优）：

* 极速整页缓存与 SWR：纯体分离存储（`.meta.json`/`.html`/`.gz`/`.br`）、ETag 304、合并 `Vary`、`Link:` 103 Early Hints、SWR 过期先返旧页（严格 `no-store`）+ 同源 HMAC 后台静默重建
* Hostinger / LiteSpeed & Cloudflare 协同：自动发 `X-LiteSpeed-Tag`/`X-LiteSpeed-Purge`（零外联）、`s-maxage` + `Age` + `stale-while-revalidate`、语言 Cookie 防 CDN 跨语种投毒
* 精准失效与游标预热：零 SQL `PurgeIndex` 按 URL + `/page/N/` + 多语种变体精准清除；断点游标异步预热（支持 100 子 sitemap + CDATA + `hreflang` + 跳已热页 + 限流并发）
* 2026 广告参数与多语种：自动忽略 `srsltid`/`gad_source`/`gbraid`/`ttclid`/`fbclid`/`utm_*` 等 38 项追踪参数；TranslatePress 多语种前缀防碎片；空购物车保持缓存；严格禁缓 `Set-Cookie: PHPSESSID`
* CSS 治理引擎：词法安全压缩（保护 `calc(100% + 20px)`、`.nav :hover`、`@font-face` 分号与相对 `url()`）、`<body>` `<style>` 原位保序、≤20KB 自动 Critical CSS + Mode B REST 推送 + `media="print"` 低优异步
* JS 懒执行引擎：原位 `type="text/ec-delay"`、默认 12000ms 超时（`0`=纯交互）、按序执行 + `DOMContentLoaded`/`load`/首次点击重放、排除外链降级 `defer` 并保护 `*-js-extra`
* 图片 / LCP / 嵌入：智能 LCP 跳过 Logo 与国旗、纠正 WP 误加 `loading="lazy"`、Slot 1 `imagesrcset` 预加载、纠偏错写 `sizes`、本地位图与 SVG `viewBox` 自动补宽高锁死 CLS=0、异步多断点 AVIF/WebP 队列、YouTube/Vimeo Facade + 视频延迟挂载
* 字体 / Section / A11y：按需 `preconnect`（带 `crossorigin`）、按 `<html lang>` 剥离跨语种字体 preload、Top-50 静态 Metric Override Fallback、首屏外 `<section>` `content-visibility: auto`、WCAG 2.5.3 无障碍链接标签
* AI 一等公民：9 个 REST 端点（含 `POST /warmer/tick` 与 `POST /images/tick`，支持 `X-EvolutionCache-Key` 密钥头或应用密码）+ WP-CLI（`wp evolutioncache status|flush|purge|warm|config|check-update`）

== Installation ==

1. 上传 `evolutioncache.zip` 并激活插件。
2. 无需额外配置即可生效；后台左侧菜单 "EvolutionCache" 可查看状态、获取 AI 接管密钥或展开高级设置。

== Changelog ==

= 2.4.1 =
* 修复 `advanced-cache.php` 在带查询参数请求中因 `v2.4.0` 重构残留的 `Undefined variable $noecSeen` PHP Warning，并在 `tests/serve-test.php` 新增真实 HTTP 全程零 PHP Warning/Notice/Undefined variable 硬断言门禁

= 2.4.0 =
* 安全纵深加固（面向开源白盒防护）：运行时配置由明文 `config.json` 升级为带 `<?php die(); ?>` 封皮的 `config.php`（自动清除历史明文 `config.json`），在未配置 Nginx 拒绝规则的裸主机上外网直访返回 0 字节空白，彻底阻断内部 `rv_secret` 签名密钥与排除规则泄露；读取端仍以纯数据方式解析，零 `include`/`eval` 零 RCE 风险
* 防未鉴权 `?noec=1` 缓存击穿 DoS：默认仅已登录管理员或携带 12 位站点专属 HMAC 口令（`?noec=<token>`，随密钥自动轮换）才允许跳过缓存与优化；匿名访客未授权访问 `?noec=1` 将自动剥离该参数并直接命中静态缓存 `HIT (d)`，后台提供「允许匿名访客使用公开 ?noec=1」显式开关，工具栏与 AI 排障指令自动拼好专属口令
* REST API 密钥防爆破限流与一键停用：`X-EvolutionCache-Key` 鉴权新增单 IP 脱敏哈希失败限流（15 分钟内连续错误 10 次触发 `429 Too Many Requests` 锁定），后台新增「启用外部 AI 接管 API 密钥」总开关（不用 AI 接管时可随时关停，关闭后返回 `403` 仅允许 WP 管理员登录态）
* 纵深防提权底线：`CacheStore::verifyContainedFile()` 锁定静态资产扩展名白名单（物理禁止读取 `.php`/`.env`/`.sql`/`.log`/`.json` 等任意敏感文件），`Options::sanitizeCss()` 增防 `<script`/`<iframe`/`expression(`/内联 `javascript:` 注入，并全部固化为自动化静态门禁与安全攻防回归测试

= 2.3.2 =
* 统一对外写入标识为 `EvolutionCache`：`wp-config.php` 自动写入注释由 `// Added by FeatherCache` / `// Enabled by FeatherCache` 升级为 `// Added by EvolutionCache` / `// Enabled by EvolutionCache`，`wp-content/advanced-cache.php` 托管标记升级为 `Managed by EvolutionCache`（同时 100% 向下兼容识别与无损卸载老站点遗留的 `FeatherCache` 标记）
* 修复插件激活瞬间因 `wp-config.php` 刚落盘而 OPcache 尚未刷新导致的「wp-config.php 中 WP_CACHE 未设为 true」误报提示：`Dropin::ensureWpCache()` / `removeWpCache()` 写入后自动调用 `opcache_invalidate()`，并新增 `Dropin::isWpCacheActive()` 同步校验磁盘状态

= 2.3.1 =
* 修复加固主机（如宝塔 / 1Panel / 共享主机 `php.ini` 禁用 `getmypid`、`ignore_user_abort`、`ini_set` 或 `stream_socket_client`）激活或写入缓存时抛出 `Call to undefined function getmypid()` 致命错误的问题：全仓为 `CacheStore::atomicWrite()`、`Opt\ImageQueue`、`HtmlPipeline` 及 `advanced-cache.php` 全部敏感函数补齐 `function_exists()` 防护与 `uniqid` 并发防撞后缀，并将 `disable_functions` 防护检查固化进静态不变量门禁 `tests/lint-invariants.php` 与真实 `-d disable_functions=...` 回归测试

= 2.3.0 =
* 全新 Evolution Suite VI 2.0 后台控制台视觉升级（与姐妹插件 EvolutionTranslate 100% 同源）：全面切换为 V5 徕卡银盐 × 纯曜石无色系画幅（`#F4F4F5` 银灰底板 / `#FFFFFF` 12px 悬浮卡 / `#09090B` 曜石主墨与主按钮 / `6px` 冰青・琥珀・绯红微信号圆点，零绿屏泛滥、零蓝紫渐变、零彩色 Emoji），并换装 V5 建筑细框印章标（钛灰 `#52525B` 识别印）与 `20×20` 单色 WP 左侧菜单 SVG
* 导航与驾驶舱架构升级：顶栏集成晨雾微点阵与 Apple 分段胶囊滑槽 Tab（遵守 `modern-web-guidance` `tabs` 规范：`focusgroup="tablist nomemory"`、高对比度模式 `::after` 底线指示、`hidden="until-found"` + `beforematch` 页内搜索自动切 Tab 与零点击拦截护栏）；顶部遥测区升级为 `1.55fr 1fr 1fr 1fr` 非对称 Bento 驾驶舱与 `1.65px` 单色几何矢量图标，同步升级前台管理员提示条为曜石微点风格
* 原生深度兼容姐妹插件 EvolutionTranslate（零 TranslatePress 依赖）：`Dropin::detectLangPrefixes()` 优先原生读取 `evolution_translate_settings['target_langs']` 并自动排除源语种、校验合法目录前缀与监听 `add_option`/`update_option_evolution_translate_settings` 实时重建 `config.json`；`Opt\Js` 延迟运行时对 `.evot-switcher`/`.evot-lang-hint` 放行首点 0ms 即时响应；后台顶栏与 Bento 首卡自动显示「EvolutionTranslate 已握手」与多语种目录隔离状态
* 扩充自动化测试与静态门禁：新增 EvolutionTranslate 原生多语种隔离单元测试、`Opt\Js` 切换器直通验证与 VI 2.0 视觉/无障碍/防泄露静态不变式校验，全量兼容 PHP 7.4 / 8.2 / 8.4 与桌面/移动端零横向溢出

= 2.2.1 =
* 强化紧急安全模式零改写与快照隔离：`HtmlPipeline` 在安全模式下彻底跳过全部前端优化（含手工 `critical_css` 与 WordPress 6.8+ 默认 `speculationrules` 改写）；急救快照独立存入 `feathercache_safe_mode_snapshot`（不被 REST 调优/切档/无变更请求覆写）；进入安全模式保持原 `page_cache` 开关状态不强开缓存；退出安全模式幂等防误覆盖，并自动保留排障期间新增的排除白名单规则；`restoreSnapshot()` 恢复任意快照后正确退出安全模式
* 加固 `POST /wp-json/evolutioncache/v1/settings` 严格校验与控制流：精准解析 `"false"`/`"0"` 布尔字符串（含 `rollback`），拦截非标量数组、非法枚举（不再静默回落 `delay`）、非整型与无有效可写字段请求（返回 `400`），支持 `{"safe_mode": false, "preset": "balanced"}` 组合执行、拒绝冲突组合，且无实际变更（no-op）时不覆写已有快照、不误清缓存
* 完善 `?noec=1` 诊断旁路一致性：`?noec=0` / `false` / `off` 正常走缓存优化（不旁路）；`?noec=1` / `?noec` / `?%6eoec=1` 统一补齐 `CDN-Cache-Control: no-store` 与 `X-LiteSpeed-Cache-Control: no-cache`、严格遵守 `serve_header=0` 与子目录后台排除顺序，且仅作用于前端 `GET/HEAD`；顶部工具栏原样对比链接完整保留当前页原有查询参数
* 修复后台与 CLI 细节：`renderSwitchRow` 等字段帮助文本 `wp_kses` 放行 `<strong>` 强调标签；WP-CLI `safe-mode` / `rollback` 补全 `Dropin::ensureRuntime(true)`、`Warmer::syncSchedule()` 与 `status` 档位输出；修复 RTL 下 `.ec-advanced-chevron` 折叠箭头方向与 `prefers-reduced-motion`；补充 `< 2.2.1` 升级自动刷新 Drop-in 分支

= 2.2.0 =
* 新增 3 档一键性能预设（`极速双 100` / `稳健兼容模式` / `纯净缓存安全模式`）与「一键紧急安全模式（顶部 WP 工具栏 + 后台全局入口）」：切换前自动保存配置快照（保留原有排除名单与 API 密钥），出问题 3 秒止血并支持一键撤销还原
* 新增 `?noec=1` 全链路诊断直出参数：`advanced-cache.php` 与 `HtmlPipeline` 彻底跳过缓存与全部 JS/CSS/图片前端改写，自动附加 `Cache-Control: no-store` 防 CDN 误缓存与 `X-FeatherCache: BYPASS (noec)` 响应头，3 秒分清问题归属
* 升级 AI 接管为真正读写闭环：开放 `POST /wp-json/evolutioncache/v1/settings`（支持 `append`/`remove` 安全增量白名单、`preset` 切档、`safe_mode` 开关、`rollback` 回滚与白名单局部 `settings` 更新，严禁改密钥、自动存快照并刷新缓存）；后台新增「一键复制 AI 排障指令（含当前密钥/脱敏版）」与 WP-CLI `preset` / `safe-mode` / `rollback` 子命令
* 全面重构后台信息架构（渐进式披露）：总览页 C 位提供 3 档预设与「出问题怎么 3 步排查」速查卡；「缓存与排除」和「加速开关与白名单」按小白高频排查顺位重排（JS → CSS → 图片），将 30 项低频专家参数优雅折叠入抽屉，降低认知负担同时完整保留全部 46 项配置提交
* 修复后台底部保存设置栏（`.ec-save-bar`）悬浮留缝露底 UI 缺陷：改为 `inset-block-end: 0` 无缝贴底吸底栏

= 2.1.9 =
* 修复 `Opt\Js` 延迟运行时全局重派 `DOMContentLoaded`/`load`/`pageshow` 导致已执行非延迟脚本二次初始化（菜单/灯箱/折叠双绑失效）的问题：改为仅对本次延迟执行阶段新注册的回调定向触发（含 `DOMContentLoaded` 内链式注册的 `load` 与标准 `PageTransitionEvent`）；同步保留 `integrity`/`referrerpolicy`/CSP `nonce`、防脱离节点卡顿，并对已 `defer` 或内联活态的语言切换/菜单/弹窗跳过捕获阻塞；新增 `script_loader_tag` 原始句柄识别（WP Hide 混淆 `trp-frontend-language-switcher`/导航/灯箱脚本仍自动 `defer` 并彻底剥离内部标记）、多内联脚本传递依赖闭包（被保留内联脚本调用的同页零依赖 helper 函数自动联动保留），以及 `scrollY > 40` 被动滚动唤醒与 `<=12KB` 纯 DOM 交互渲染器原地保留
* 修复 `Opt\Images` + `Opt\Css` `<picture class="ec-pic">` 包装层与延迟样式隐患：跳过 `<header>`/`<nav>`、Logo 与动态换图目标并新增 `ec-pic-rt` 运行时自卸 `<source>` 守卫；提升样式为 `picture:where(.ec-pic)` 抵抗全局 CSS Reset；修复 `width="100%"` / `1em` 非像素宽高误改；补全 `> img.cls:first-child`、`> img:first-child + .cap`、`:has(> img:first-child)`、`:has(> img + .cap)` 扩展；为 `media="print"` 延迟样式增加 CSP 友好 `data-ec-media` + `ec-css-rt` 兜底激活
* 修复 `Opt\CssSplitter` RTL/LTR 级联倒挂：实现跨顶层规则与 `@media`/`@supports`/`@container` 的双向碰撞键不动点闭包，支持任意位置 `:where()`/`:is()` 展开与复合选择器（`div.card`/`.card.featured`）拆解
* 优化 `Opt\ImageQueue` + `CacheStore` 大媒体库扩展性：图片变体自动按 256 桶 `assets/img/{hh}/` 分片（附 `index.php` 防目录列举并兼容旧平铺文件）、按规范本地路径统一哈希消除多 URL/别名重复转码、扫描前校验磁盘已存在变体并扩容 `done` 索引与 6h 扫描间隔彻底消除无限重入队循环
* 修复 `Plugin::upgrade()` + `Admin::onSettingsUpdated()` 升级/保存老配置误触发全站清缓存、多语种 `/ar/checkout/` 与 `/es/cart/` 自动继承默认排除规则、`ServerBridge` 在非 LiteSpeed 主机残留孤立 `.ls-purge-pending`、`Opt\Embeds` 百分比宽 iframe 错误 `aspect-ratio`、`Opt\Sections` 保护 `<video>`/`<iframe>`/`overflow:visible`/交互轮播网格，以及 `CacheRules` 放过密码保护文章会话

= 2.1.8 =
* 原生兼容 WordPress 生态标准脚本免延迟属性（`data-no-optimize="1"`、`data-no-delay="1"`、`data-cfasync="false"`、`data-no-defer`），画廊/展厅/电商插件无需手写排除规则即可自动保留 `defer`
* 扩充轻量无 jQuery 依赖的交互脚本自动 `defer` 识别范围（覆盖 `modal`/`popup`/`dialog`/`gallery`/`slider`/`carousel`/`tabs`/`preview-ui`/`load-more`/`back-top`/`hero-lcp` 等句柄与虚拟静态路径），并对已 `defer` 的图片灯箱/询盘弹窗按钮跳过捕获期阻塞，首点 0 毫秒即时弹出

= 2.1.7 =
* 修复 `<picture>` 包装层行内样式覆盖主题 `picture` CSS 规则导致卡片高度溢出的问题：将 `<picture style="display:contents">` 升级为零选择器权重 `:where(picture.ec-pic){display:contents}`，使普通布局保持透明穿透的同时，任何定义了 `picture { display: block; height: ...; overflow: hidden }` 的主题卡片样式均自动优先生效

= 2.1.6 =
* 当页面页头/菜单脚本已保留为 `defer` 或内联轮播脚本已原位保留时，跳过对其抽屉开关（`.mobile-toggle`/`.menu-toggle`）与轮播翻页按钮的捕获期阻塞拦截，实现首点零延迟即时响应

= 2.1.5 =
* 完善 `Opt\Js` 首次点击捕获边界：跳过原生 `<details>/<summary>`、已定义 `window[fn]` 的 `[onclick]` 与非 Elementor 轻量 FAQ 按钮（防止捕获期 `preventDefault` 吞掉即时同步展开），补齐内联原生轮播（`slider`/`carousel`/`gallery`）与含埋点注释的 `[onclick]` 定义识别

= 2.1.4 =
* 交互脚本智能分级（`Opt\Js`）：在 `js_mode=delay` 继续延迟重型第三方统计/像素/验证/jQuery 保双 100 分的同时，自动原位保留零依赖 `[onclick]` 函数定义内联脚本、轻量纯 DOM FAQ/折叠/弹窗脚本、已带 `defer` 的同源轻量交互脚本（灯箱/轮播/抽屉/WhatsApp 挂件）及含 CF7 表单页的 `wp-hooks`/`wp-i18n` 顺序链；同时补齐 `[onclick]` 与 `[class*=faq-trigger]` 首次点击拦截重放兜底

= 2.1.3 =
* 默认缓存有效期（TTL）由 3,600 秒（1 小时）优化为 86,400 秒（24 小时，老版本保持默认 3600 的站点自动无损平滑迁移），配合内容修改精准失效钩子，彻底消除每小时全站到期重爬
* 修复 Apache（`mod_php` / 无 `fastcgi_finish_request`）容器环境下预热器（`Warmer`）自驱接力断链问题：`Rest::warmerTick()` / `imagesTick()` 全 SAPI 异步响应释放与自动续发下一棒，`runScheduled()`/`runManual()`/`maybeRunPostResponseTick()` 全面打通非阻塞自驱链

= 2.1.2 =
* 无损平滑升级与全站软失效（`CacheStore::softFlushAll()`）：EvolutionCache 自身版本升级不再清空已缓存页面或重置预热游标；其他插件/主题升级在 `purge_mode=smart` 且开启 SWR 时仅软过期 `.meta.json` 并触发后台渐进刷新，磁盘页面变体数量保持不归零、访客立即命中 SWR
* 零 SQL 主动媒体库扫描与多通道自驱转图引擎（`Opt\ImageQueue` + `POST /evolutioncache/v1/images/tick`）：队列容量提升至 2,500，无需等待冷页面访问即可主动遍历 `uploads/` 增量入队（跳过缩略小图、零 `$wpdb` 查询），通过 FastCGI/LiteSpeed 响应后零 TTFB 切片 + 30s HMAC 签名回环自驱高速消化全库多断点 AVIF/WebP
* 后台 4 卡片实时联动遥测（`Rest` + `Admin` + `admin.js`）：`GET /warmer` 与 `POST /warmer/tick` 同步附带实时缓存磁盘明细（`stats`）与图片队列状态（`images`）；后台「缓存磁盘占用」与新增进度条的「图片编解码与队列」随预热/转图实时跳动更新，并在 `DISABLE_WP_CRON` 或环回受限主机打开面板时自动接力推进图片转码

= 2.1.1 =
* 修复 WP 后台管理面板与 WordPress 原生 `forms.css` 的选择器权重冲突：修复开启状态开关（`.ec-switch:checked::before`）在桌面端与手机端（`<=782px`）被原生样式撑大至 `21px/30px` 导致白圆球右凸下坠的问题，精准锁死 `40×22px` 轨道与居中 `16×16px` 圆球；同步加固数字输入框（`108×34px`）、单选卡片、行内复选框与手机端行内 `<code>` 防拆行

= 2.1.0 =
* 全生态 WordPress 通用兼容升级：深度兼容 Elementor / Hello Elementor（`elementor/editor/after_save` 与 `clear_cache` 精准/全站失效、`post-*.css` 防 FOUC、`elementor-hidden-*` 全断点响应式隐藏跳过 LCP、`frontend/element_handler_ready` 首次点击重放）、Gutenberg / FSE、Astra、Kadence、WooCommerce 图库容器与 WPML / Polylang / TranslatePress 多语种及子目录安装
* 零首点卡顿的轻量交互脚本自动 `defer`：TranslatePress v3 可点击语言切换器、Hello Elementor / 常见主题导航等无 jQuery/Elementor 依赖的轻量外链（含 WP 6.3+ 原生 `defer` 策略）自动保持 `defer` 并配对保护 `*-js-extra`；ES Module 支持 `modulepreload` 与动态 `import()` / `import.meta`
* 多通道自驱缓存预热器：新增 `POST /evolutioncache/v1/warmer/tick`、FastCGI/LiteSpeed 响应后零 TTFB 切片、HMAC 签名环回自驱与指数退避/冷却（15m→1h→6h）、环回受阻或 `cli-server` 时后台浏览器自动接力、WP-Cron 健康提示与 DB 文章兜底发现
* 关键稳定性修复：修复重试后插队导致的预热计数死循环、环回封锁永久锁死与关停磁盘抖动、多语种 `home_url()` 滤镜污染与子目录双前缀、`@media` 包装 `@import` 失效、以及同步 `/warmer/tick` 关停重复执行

= 2.0.1 =
* 新增原生 GitHub Releases 自动更新通道（`includes/Updater.php`）与 CI 自动发包工作流（`.github/workflows/release.yml`），零前端外联、零遥测，支持 WordPress 原生自动更新开关与后台一键检查更新

= 2.0.0 =
* 重大升级：纯体分离 Brotli/Gzip 缓存 + SWR 后台静默重建 + Hostinger LiteSpeed 原生 Tag/Purge 联动 + 零 SQL 精准 URL 失效 + 断点游标多语种预热 + 2026 广告参数归一化
* 新增双 100 前端引擎：`WP_HTML_Tag_Processor` 安全解析层、词法 CSS 压缩与自动 Critical CSS、原位 JS 懒执行（12s 默认/首次点击重放）、智能 LCP + 异步多断点 AVIF/WebP + SVG/位图宽高锁 CLS、跨语种字体治理与 Metric Override、首屏外 `<section>` `content-visibility: auto`
* 修复多项 P0 Bug：后台开关无法关闭、API 密钥轮换失效、`page_cache=0` 误关前端优化、前台工具栏按钮缺失、`/feedback/` 被 `/feed` 误排除、`Vary` 头覆盖、`PHPSESSID` 隐私缓存风险等
* 详见仓库 `CHANGELOG.md`。

= 1.3.3 =
* 浏览器协商缓存头、自动 OPcache 清理、AI REST API 专用密钥认证。

= 1.3.0 =
* AI 接管 REST API、`AGENTS.md`、超大图 WebP 压缩、A11y 链接增强、Seraphinite 占位接管。
