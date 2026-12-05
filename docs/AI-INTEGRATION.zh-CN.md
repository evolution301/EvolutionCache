# AI Integration Guide / AI 集成指南 (v2.1)

English | [中文](#中文)

This guide is the deep-dive companion to [AGENTS.md](../AGENTS.md) for connecting AI coding
agents (Codex, ZCode, WorkBuddy, Claude Code, Cursor…) to a WordPress site running
**EvolutionCache v2.1** (9 REST endpoints + WP-CLI).

---

## English

### Option A — REST API (recommended for remote agents)

EvolutionCache v2.0 supports two authentication methods (all routes require `manage_options`
or the dedicated plugin API key):

1. **Dedicated API Key (recommended — works even on hosts that strip `Authorization` headers)**:
   Copy the key from **WP Admin → EvolutionCache → AI 接管** and pass header `X-EvolutionCache-Key: <KEY>`.
   Clicking **重新生成** atomically rotates the key and immediately invalidates the old key and SWR HMAC secret.
2. **WordPress Application Password**: **WP Admin → Users → Profile → Application Passwords** (HTTP Basic).

```bash
SITE=https://example.com
KEY="YOUR-EVOLUTIONCACHE-API-KEY"

# 1. Health snapshot (version, dropin, Brotli, LiteSpeed, SWR, warmer cursor)
curl -H "X-EvolutionCache-Key: $KEY" "$SITE/wp-json/evolutioncache/v1/status"

# 2. Current settings (api_key is always masked)
curl -H "X-EvolutionCache-Key: $KEY" "$SITE/wp-json/evolutioncache/v1/settings"

# 3. Targeted URL purge (preferred after page edits — preserves rest of cache)
curl -H "X-EvolutionCache-Key: $KEY" -X POST -H "Content-Type: application/json" \
     -d '{"urls":["/leather-sofa-manufacturer/","/ar/leather-sofa-manufacturer/"],"soft":false}' \
     "$SITE/wp-json/evolutioncache/v1/purge"

# 4. Full hard flush (set "assets":true to also clear generated CSS/WebP/AVIF copies)
curl -H "X-EvolutionCache-Key: $KEY" -X POST -H "Content-Type: application/json" \
     -d '{"assets":false}' "$SITE/wp-json/evolutioncache/v1/flush"

# 5. Trigger cursor-based warmer (does NOT mutate saved warmer_limit), run a bounded slice, & poll progress
curl -H "X-EvolutionCache-Key: $KEY" -X POST -H "Content-Type: application/json" \
     -d '{"limit":150,"reset":true}' "$SITE/wp-json/evolutioncache/v1/warm"
curl -H "X-EvolutionCache-Key: $KEY" -X POST -H "Content-Type: application/json" \
     -d '{"budget":6}' "$SITE/wp-json/evolutioncache/v1/warmer/tick"
curl -H "X-EvolutionCache-Key: $KEY" -X POST -H "Content-Type: application/json" \
     -d '{"budget":12}' "$SITE/wp-json/evolutioncache/v1/images/tick"
curl -H "X-EvolutionCache-Key: $KEY" "$SITE/wp-json/evolutioncache/v1/warmer"

# 6. Mode B: push exact Playwright/AI-extracted Critical CSS for a specific path
curl -H "X-EvolutionCache-Key: $KEY" -X POST -H "Content-Type: application/json" \
     -d '{"path":"/","css":"body{margin:0}.hero{min-height:80vh}","mobile":false}' \
     "$SITE/wp-json/evolutioncache/v1/critical-css"
```

### Option B — WP-CLI (server/SSH agents)

```bash
wp evolutioncache status
wp evolutioncache purge /leather-sofa-manufacturer/ /ar/leather-sofa-manufacturer/
wp evolutioncache purge /leather-sofa-manufacturer/ --soft
wp evolutioncache flush --assets
wp evolutioncache warm --limit=200 --budget=0 --reset
wp evolutioncache config
```

### Agent playbook

1. **Inspect** `GET /status` before taking action.
2. **After single-page / multilingual deploys**: call `POST /purge` with the changed paths
   (prefer targeted purge over full `flush`), then `POST /warm`.
3. **After global theme/CSS changes**: call `POST /flush` (`{"assets":true}`), then `POST /warm`.
4. **Optional Mode B Critical CSS pipeline**: an external Playwright/AI script extracts exact
   above-the-fold CSS per template and pushes it via `POST /critical-css` (the plugin itself
   never makes outbound requests).
5. **Verify delivery**: `curl -sI https://example.com/` → expect `X-FeatherCache: HIT (d)`,
   `ETag`, `Age`, `Vary: Accept-Encoding`, and `Content-Encoding: br` or `gzip`.

---

## 中文

### 方案 A — REST API（推荐给远程 AI 代理）

支持两种认证方式（优先推荐专用密钥头，避免部分主机剥离 `Authorization` 头）：

1. **专用 API 密钥（推荐）**：在 **后台 → EvolutionCache → AI 接管** 复制密钥，通过请求头 `X-EvolutionCache-Key: 密钥` 调用。点击"重新生成"立即原子轮换并作废旧密钥与内部 SWR 签名。
2. **WordPress 应用密码**：**后台 → 用户 → 个人资料 → 应用密码**（HTTP Basic 认证）。

```bash
SITE=https://你的域名
KEY="后台复制的 API 密钥"

# 1. 健康状态（版本、drop-in、Brotli/LiteSpeed 探测、SWR、预热游标）
curl -H "X-EvolutionCache-Key: $KEY" "$SITE/wp-json/evolutioncache/v1/status"

# 2. 查看配置（api_key 自动脱敏不回传明文）
curl -H "X-EvolutionCache-Key: $KEY" "$SITE/wp-json/evolutioncache/v1/settings"

# 3. 精准按 URL 清缓存（推荐：改单页不误杀全站；soft=true 触发 SWR 无缝软刷新）
curl -H "X-EvolutionCache-Key: $KEY" -X POST -H "Content-Type: application/json" \
     -d '{"urls":["/leather-sofa-manufacturer/","/ar/leather-sofa-manufacturer/"],"soft":false}' \
     "$SITE/wp-json/evolutioncache/v1/purge"

# 4. 全站硬清（{"assets":true} 可连同优化生成的 CSS/WebP/AVIF 副本一并清空）
curl -H "X-EvolutionCache-Key: $KEY" -X POST -H "Content-Type: application/json" \
     -d '{"assets":false}' "$SITE/wp-json/evolutioncache/v1/flush"

# 5. 启动断点游标预热（不篡改数据库里的 warmer_limit）、推进单步切片与查询实时进度
curl -H "X-EvolutionCache-Key: $KEY" -X POST -H "Content-Type: application/json" \
     -d '{"limit":150,"reset":true}' "$SITE/wp-json/evolutioncache/v1/warm"
curl -H "X-EvolutionCache-Key: $KEY" -X POST -H "Content-Type: application/json" \
     -d '{"budget":6}' "$SITE/wp-json/evolutioncache/v1/warmer/tick"
curl -H "X-EvolutionCache-Key: $KEY" -X POST -H "Content-Type: application/json" \
     -d '{"budget":12}' "$SITE/wp-json/evolutioncache/v1/images/tick"
curl -H "X-EvolutionCache-Key: $KEY" "$SITE/wp-json/evolutioncache/v1/warmer"

# 6. Mode B：推送外部 Playwright / AI 精确提取的页面 Critical CSS（自动软刷新该页）
curl -H "X-EvolutionCache-Key: $KEY" -X POST -H "Content-Type: application/json" \
     -d '{"path":"/","css":"body{margin:0}.hero{min-height:80vh}","mobile":false}' \
     "$SITE/wp-json/evolutioncache/v1/critical-css"
```

### 方案 B — WP-CLI（SSH / 服务器代理）

```bash
wp evolutioncache status
wp evolutioncache purge /leather-sofa-manufacturer/ /ar/leather-sofa-manufacturer/
wp evolutioncache purge /leather-sofa-manufacturer/ --soft
wp evolutioncache flush --assets
wp evolutioncache warm --limit=200 --budget=0 --reset
wp evolutioncache config
```

### 安全约定

所有端点均强制校验 `manage_options` 或 `hash_equals` 密钥匹配；`GET /settings` 永不返回明文密钥；`POST /settings` 仅接受白名单配置与 `append`/`remove`/`preset`/`safe_mode`/`rollback`（严禁修改 `api_key`，自动存快照并严格类型校验）；`?noec=1` 提供免改配置的原样对比直出（自动附 `Cache-Control: no-store`、`CDN-Cache-Control: no-store`、`X-LiteSpeed-Cache-Control: no-cache`）；`/purge` 严格校验同源或根相对路径且上限 100 条；`/critical-css` 经专用 CSS 清洗器拦截 `</style` 注入且封顶 64KB；插件自身严守零遥测与零前台外连铁律。
