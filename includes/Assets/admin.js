/* EvolutionCache v2.3.0 Admin Control Surface Script (VI 2.0 + MWG Tabs)
 * CSP-safe (zero inline handlers), zero external dependencies, RTL-aware tabs
 * (`focusgroupstart`, `hidden="until-found"`, `beforematch`), dirty-state Sticky
 * Save Bar, API key reveal/copy, live Warmer & Image Queue REST polling.
 */
(function () {
	'use strict';

	var cfg = window.ecAdminConfig || {};
	var i18n = cfg.i18n || {};

	function announce(text) {
		var el = document.getElementById('ec-sr-live');
		if (!el) {
			return;
		}
		el.textContent = '';
		window.setTimeout(function () {
			el.textContent = text;
		}, 20);
	}

	function copyText(text, btn) {
		if (!text) {
			return;
		}
		var done = function () {
			if (btn) {
				var orig = btn.getAttribute('data-ec-orig-label') || btn.textContent;
				btn.setAttribute('data-ec-orig-label', orig);
				btn.textContent = i18n.copied || '已复制';
				window.setTimeout(function () {
					btn.textContent = orig;
				}, 1800);
			}
			announce(i18n.copied || '已复制');
		};
		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(text).then(done, function () {
				fallbackCopy(text, done);
			});
		} else {
			fallbackCopy(text, done);
		}
	}

	function fallbackCopy(text, cb) {
		var ta = document.createElement('textarea');
		ta.value = text;
		ta.setAttribute('readonly', '');
		ta.style.position = 'fixed';
		ta.style.opacity = '0';
		document.body.appendChild(ta);
		ta.select();
		try {
			document.execCommand('copy');
			cb();
		} catch (err) {
			// Ignore clipboard restriction failures gracefully.
		}
		document.body.removeChild(ta);
	}

	/* ---------- 1. Tabs (Apple Segmented Pill Track + hidden="until-found" + beforematch) ---------- */

	function initTabs() {
		var tablist = document.querySelector('.ec-tablist');
		if (!tablist) {
			return;
		}
		var tabs = Array.prototype.slice.call(tablist.querySelectorAll('[role="tab"]'));
		var panels = Array.prototype.slice.call(document.querySelectorAll('[data-ec-panel]'));
		var saveBar = document.getElementById('ec-save-bar');

		function updateRefererInputs(tabName) {
			try {
				var u = new URL(window.location.href);
				u.searchParams.set('tab', tabName);
				u.searchParams.delete('fc-msg');
				u.searchParams.delete('fc-count');
				u.searchParams.delete('settings-updated');
				var rel = u.pathname + u.search;
				var refs = document.querySelectorAll('input[name="_wp_http_referer"]');
				for (var i = 0; i < refs.length; i++) {
					refs[i].value = rel;
				}
				var tabFields = document.querySelectorAll('input[name="ec_tab"]');
				for (var j = 0; j < tabFields.length; j++) {
					tabFields[j].value = tabName;
				}
				if (window.history && window.history.replaceState) {
					var cur = new URL(window.location.href);
					cur.searchParams.set('tab', tabName);
					cur.searchParams.delete('fc-msg');
					cur.searchParams.delete('fc-count');
					window.history.replaceState(null, '', cur.pathname + cur.search);
				}
			} catch (e) {
				// Fallback gracefully on legacy browsers.
			}
		}

		function scrollTabIntoView(tabEl) {
			if (!tabEl || !tabEl.scrollIntoView) {
				return;
			}
			try {
				tabEl.scrollIntoView({ block: 'nearest', inline: 'nearest', container: 'nearest' });
			} catch (e) {
				try {
					tabEl.scrollIntoView({ block: 'nearest', inline: 'nearest' });
				} catch (e2) {
					// Ignore on legacy browsers.
				}
			}
		}

		function activateTab(tabName, moveFocus) {
			var found = null;
			for (var i = 0; i < tabs.length; i++) {
				var t = tabs[i];
				var isMatch = t.getAttribute('data-ec-tab') === tabName;
				t.setAttribute('aria-selected', isMatch ? 'true' : 'false');
				t.tabIndex = isMatch ? 0 : -1;
				if (isMatch) {
					t.setAttribute('focusgroupstart', '');
					found = t;
				} else {
					t.removeAttribute('focusgroupstart');
				}
			}
			for (var j = 0; j < panels.length; j++) {
				var p = panels[j];
				var show = p.getAttribute('data-ec-panel') === tabName;
				if (show) {
					p.removeAttribute('hidden');
				} else {
					p.setAttribute('hidden', 'until-found');
				}
				p.setAttribute('aria-hidden', show ? 'false' : 'true');
			}
			if (saveBar) {
				var needsSave = tabName === 'cache' || tabName === 'frontend';
				saveBar.classList.toggle('ec-panel-hidden', !needsSave);
			}
			updateRefererInputs(tabName);
			if (found) {
				scrollTabIntoView(found);
				if (moveFocus) {
					found.focus();
				}
			}
		}

		tablist.addEventListener('click', function (ev) {
			var btn = ev.target && ev.target.closest ? ev.target.closest('[role="tab"]') : null;
			if (!btn) {
				return;
			}
			var target = btn.getAttribute('data-ec-tab');
			if (target) {
				activateTab(target, false);
			}
		});

		tablist.addEventListener('keydown', function (ev) {
			var cur = ev.target && ev.target.closest ? ev.target.closest('[role="tab"]') : null;
			if (!cur) {
				return;
			}
			var idx = tabs.indexOf(cur);
			if (idx < 0) {
				return;
			}
			var isRtl = window.getComputedStyle(tablist).direction === 'rtl';
			var nextIdx = -1;
			if (ev.key === 'ArrowRight') {
				nextIdx = isRtl ? (idx - 1 + tabs.length) % tabs.length : (idx + 1) % tabs.length;
			} else if (ev.key === 'ArrowLeft') {
				nextIdx = isRtl ? (idx + 1) % tabs.length : (idx - 1 + tabs.length) % tabs.length;
			} else if (ev.key === 'Home') {
				nextIdx = 0;
			} else if (ev.key === 'End') {
				nextIdx = tabs.length - 1;
			}
			if (nextIdx >= 0) {
				ev.preventDefault();
				var target = tabs[nextIdx].getAttribute('data-ec-tab');
				if (target) {
					activateTab(target, true);
				}
			}
		});

		// Sync browser Ctrl+F `beforematch` reveal on `hidden="until-found"` panels.
		for (var k = 0; k < panels.length; k++) {
			(function (panel) {
				panel.addEventListener('beforematch', function () {
					var target = panel.getAttribute('data-ec-panel');
					if (target) {
						activateTab(target, false);
					}
				});
			})(panels[k]);
		}

		// Sync initial _wp_http_referer on load so stale fc-msg params are never replayed on Save.
		var initialTab = tablist.querySelector('[role="tab"][aria-selected="true"]');
		if (initialTab && initialTab.getAttribute('data-ec-tab')) {
			updateRefererInputs(initialTab.getAttribute('data-ec-tab'));
		}

		// Quick-jump links from Overview cards to Cache/Frontend/AI tabs.
		document.addEventListener('click', function (ev) {
			var jumper = ev.target && ev.target.closest ? ev.target.closest('[data-ec-jump-tab]') : null;
			if (!jumper) {
				return;
			}
			var target = jumper.getAttribute('data-ec-jump-tab');
			if (target) {
				ev.preventDefault();
				activateTab(target, true);
				window.scrollTo({ top: 0, behavior: 'auto' });
			}
		});
	}

	/* ---------- 2. Sticky Save Bar dirty-state & Radio Card active highlight ---------- */

	function initSettingsForm() {
		var form = document.getElementById('ec-settings-form');
		var saveBar = document.getElementById('ec-save-bar');
		var statusText = document.getElementById('ec-save-status-text');
		if (!form || !saveBar) {
			return;
		}

		function syncRadioCards() {
			var radios = form.querySelectorAll('.ec-radio-card input[type="radio"]');
			for (var i = 0; i < radios.length; i++) {
				var card = radios[i].closest('.ec-radio-card');
				if (card) {
					card.classList.toggle('is-selected', radios[i].checked);
				}
			}
		}

		function serializeForm() {
			var parts = [];
			var els = form.elements;
			for (var i = 0; i < els.length; i++) {
				var el = els[i];
				if (!el.name || el.name === '_wpnonce' || el.name === '_wp_http_referer' || el.name === 'option_page' || el.name === 'action') {
					continue;
				}
				if (el.type === 'checkbox') {
					parts.push(el.name + '=' + (el.checked ? '1' : '0'));
				} else if (el.type === 'radio') {
					if (el.checked) {
						parts.push(el.name + '=' + el.value);
					}
				} else {
					parts.push(el.name + '=' + el.value);
				}
			}
			return parts.join('&');
		}

		syncRadioCards();
		var initialSnapshot = serializeForm();

		function checkDirty() {
			syncRadioCards();
			var dirty = serializeForm() !== initialSnapshot;
			saveBar.classList.toggle('is-dirty', dirty);
			if (statusText) {
				statusText.textContent = dirty
					? (i18n.unsaved || '有未保存的设置更改')
					: (i18n.saved || '所有设置已同步');
			}
		}

		form.addEventListener('change', checkDirty);
		form.addEventListener('input', checkDirty);
	}

	/* ---------- 3. Dismissible Banner, Confirm Prompts, API Key Reveal & Copy ---------- */

	function initInteractiveControls() {
		document.addEventListener('click', function (ev) {
			var target = ev.target;
			if (!target || !target.closest) {
				return;
			}

			// Custom dismissible banner close button.
			var dismissBtn = target.closest('[data-ec-dismiss]');
			if (dismissBtn) {
				var banner = dismissBtn.closest('.ec-banner');
				if (banner && banner.parentNode) {
					banner.parentNode.removeChild(banner);
				}
				return;
			}

			// API Key reveal/hide button.
			var revealBtn = target.closest('[data-ec-reveal-key]');
			if (revealBtn) {
				var box = revealBtn.closest('[data-ec-key-vault]');
				var disp = box ? box.querySelector('[data-ec-key-display]') : null;
				if (box && disp) {
					var revealed = revealBtn.getAttribute('aria-pressed') === 'true';
					if (revealed) {
						disp.textContent = box.getAttribute('data-ec-masked') || '';
						revealBtn.setAttribute('aria-pressed', 'false');
						revealBtn.textContent = i18n.reveal || '显示密钥';
					} else {
						disp.textContent = box.getAttribute('data-ec-key') || '';
						revealBtn.setAttribute('aria-pressed', 'true');
						revealBtn.textContent = i18n.hide || '隐藏密钥';
					}
				}
				return;
			}

			// API Key copy button.
			var copyKeyBtn = target.closest('[data-ec-copy-key]');
			if (copyKeyBtn) {
				var vault = copyKeyBtn.closest('[data-ec-key-vault]');
				var keyVal = vault ? vault.getAttribute('data-ec-key') : '';
				copyText(keyVal, copyKeyBtn);
				return;
			}

			// One-click AI troubleshooting prompt copy (masked or with live API key injected at copy time).
			var copyAiBtn = target.closest('[data-ec-copy-ai-prompt]');
			if (copyAiBtn) {
				var promptPre = document.getElementById('ec-code-ai-prompt');
				if (promptPre) {
					var promptText = promptPre.textContent || '';
					if (copyAiBtn.getAttribute('data-ec-copy-ai-prompt') === 'with-key') {
						var keyVault = document.querySelector('[data-ec-key-vault]');
						var liveKey = keyVault ? (keyVault.getAttribute('data-ec-key') || '') : '';
						var noecTok = keyVault ? (keyVault.getAttribute('data-ec-noec-token') || '') : '';
						if (liveKey) {
							promptText = promptText.replace(/YOUR_EVOLUTIONCACHE_API_KEY/g, liveKey);
						}
						if (noecTok) {
							promptText = promptText.replace(/YOUR_NOEC_TOKEN/g, noecTok);
						}
					}
					copyText(promptText, copyAiBtn);
				}
				return;
			}

			// Generic code snippet copy button.
			var copyCodeBtn = target.closest('[data-ec-copy-target]');
			if (copyCodeBtn) {
				var id = copyCodeBtn.getAttribute('data-ec-copy-target');
				var pre = id ? document.getElementById(id) : null;
				if (pre) {
					copyText(pre.textContent || '', copyCodeBtn);
				}
			}
		});

		// CSP-safe confirmation handler on destructive POST forms.
		document.addEventListener('submit', function (ev) {
			var form = ev.target;
			if (!form || !form.getAttribute) {
				return;
			}
			var confirmType = form.getAttribute('data-ec-confirm');
			if (!confirmType) {
				return;
			}
			var msg = confirmType === 'rotate'
				? (i18n.confirmRotate || '确定重新生成 API 密钥吗？')
				: (i18n.confirmReset || '确定恢复默认设置吗？');
			if (!window.confirm(msg)) {
				ev.preventDefault();
			}
		});
	}

	/* ---------- 4. Live Telemetry Polling & Autonomous Warmer / Image Driver ---------- */

	function formatNum(val) {
		var num = Math.max(0, parseInt(val, 10) || 0);
		try {
			return num.toLocaleString();
		} catch (e) {
			return String(num);
		}
	}

	function formatBytes(bytes) {
		var b = Math.max(0, Number(bytes) || 0);
		if (b < 1024) {
			return Math.round(b) + ' B';
		}
		var units = ['KB', 'MB', 'GB', 'TB'];
		var val = b;
		var uIdx = -1;
		while (val >= 1024 && uIdx < units.length - 1) {
			val /= 1024;
			uIdx++;
		}
		var decimals = val >= 100 ? 0 : (val >= 10 ? 1 : 2);
		try {
			return Number(val.toFixed(decimals)).toLocaleString(undefined, {
				minimumFractionDigits: 0,
				maximumFractionDigits: decimals
			}) + ' ' + units[uIdx];
		} catch (e) {
			return val.toFixed(decimals) + ' ' + units[uIdx];
		}
	}

	function initWarmerPoll() {
		var shouldStart = !!(cfg.warmerRunning || cfg.warmerPending || cfg.warmerHasRemaining || cfg.imagesActive || cfg.fcMsg === 'warming');
		if (!cfg.warmerUrl || !shouldStart) {
			return;
		}
		var bar = document.getElementById('ec-warmer-bar');
		var pctEl = document.getElementById('ec-warmer-pct');
		var pillEl = document.getElementById('ec-warmer-pill');
		var metaEl = document.getElementById('ec-warmer-meta');
		if (!bar || !metaEl) {
			return;
		}

		var polls = 0;
		var maxPolls = 600;
		var timerId = 0;
		var inFlight = false;
		var destroyed = false;
		var errCount = 0;
		var maxErrs = 5;
		var initialUpdatedAt = parseInt(cfg.warmerUpdatedAt, 10) || 0;
		var seenNewActivity = !!(cfg.warmerRunning || cfg.warmerPending || cfg.warmerHasRemaining || cfg.imagesActive);

		function isSameOriginUrl(rawUrl) {
			try {
				var u = new URL(rawUrl, window.location.origin);
				return u.origin === window.location.origin && (u.protocol === 'http:' || u.protocol === 'https:');
			} catch (e) {
				return false;
			}
		}

		function warmClientBatch(urls) {
			var valid = [];
			for (var i = 0; i < urls.length; i++) {
				if (typeof urls[i] === 'string' && isSameOriginUrl(urls[i])) {
					valid.push(urls[i]);
				}
			}
			if (!valid.length) {
				return Promise.resolve([]);
			}
			var attempted = [];
			if (cfg.cliServer) {
				var runNext = function (idx) {
					if (idx >= valid.length || destroyed) {
						return Promise.resolve(attempted);
					}
					var u = valid[idx];
					return window.fetch(u, {
						method: 'GET',
						credentials: 'omit',
						cache: 'no-store'
					})
						.then(function () {
							attempted.push(u);
						})
						.catch(function () {
							attempted.push(u);
						})
						.then(function () {
							return runNext(idx + 1);
						});
				};
				return runNext(0);
			}
			return Promise.all(
				valid.map(function (u) {
					return window.fetch(u, {
						method: 'GET',
						credentials: 'omit',
						cache: 'no-store'
					})
						.then(function () {
							attempted.push(u);
						})
						.catch(function () {
							attempted.push(u);
						});
				})
			).then(function () {
				return attempted;
			});
		}

		function renderState(d) {
			if (!d || typeof d !== 'object') {
				return;
			}
			var total = parseInt(d.total, 10) || 0;
			var done = parseInt(d.done, 10) || 0;
			var skipped = parseInt(d.skipped, 10) || 0;
			var failed = parseInt(d.failed, 10) || 0;
			var completed = total > 0 ? Math.min(done + skipped + failed, total) : 0;
			var pct = total > 0 ? Math.round((completed / total) * 100) : 0;
			var active = !!(d.running || d.pending || d.has_remaining);

			bar.style.inlineSize = pct + '%';
			bar.classList.toggle('ec-progress-bar--ok', !active && total > 0 && pct >= 100);
			var track = bar.parentElement;
			if (track) {
				track.setAttribute('aria-valuenow', String(pct));
			}
			if (pctEl) {
				pctEl.textContent = total > 0 ? (pct + '%') : '—';
			}
			if (pillEl) {
				pillEl.className = 'ec-pill ' + (active ? 'ec-pill--info' : 'ec-pill--muted');
				var pillText = document.getElementById('ec-warmer-pill-text');
				if (pillText) {
					pillText.textContent = active ? (i18n.running || '预热运行中') : (i18n.idle || '预热空闲');
				}
			}
			if (total > 0) {
				metaEl.textContent =
					(i18n.doneLabel || '已暖') + ' ' + done +
					' · ' + (i18n.skippedLabel || '跳过已热') + ' ' + skipped +
					' · ' + (i18n.failedLabel || '失败') + ' ' + failed +
					' / ' + (i18n.totalLabel || '总计') + ' ' + total;
			}

			// Card 2: live cache storage breakdown.
			if (d.stats && typeof d.stats === 'object') {
				var filesEl = document.getElementById('ec-stat-files');
				var bytesEl = document.getElementById('ec-stat-bytes');
				var statMetaEl = document.getElementById('ec-stat-meta');
				if (filesEl) {
					filesEl.textContent = formatNum(d.stats.files) + ' ' + (i18n.filesUnit || '文件');
				}
				if (bytesEl) {
					bytesEl.textContent = formatBytes(d.stats.bytes);
				}
				if (statMetaEl) {
					statMetaEl.textContent =
						(i18n.pagesLabel || '页面变体') + ' ' + formatNum(d.stats.pages) +
						' (' + formatBytes(d.stats.page_bytes) + ') · ' +
						(i18n.assetsLabel || '资产') + ' ' + formatNum(d.stats.assets) + ' · ' +
						(i18n.criticalLabel || 'Critical') + ' ' + formatNum(d.stats.critical);
				}
			}

			// Card 4: live image transcoding queue progress.
			if (d.images && typeof d.images === 'object') {
				var imgPillEl = document.getElementById('ec-img-pill');
				var imgPillTextEl = document.getElementById('ec-img-pill-text');
				var imgBarEl = document.getElementById('ec-img-bar');
				var imgMetaEl = document.getElementById('ec-img-meta');

				var imgQueued = Math.max(0, parseInt(d.images.queued, 10) || 0);
				var imgDone = Math.max(0, parseInt(d.images.done, 10) || 0);
				var imgTotal = d.images.total !== undefined
					? Math.max(0, parseInt(d.images.total, 10) || 0)
					: (imgDone + imgQueued);
				var imgDims = Math.max(0, parseInt(d.images.dims_cached, 10) || 0);
				var codecOk = !!(d.images.webp || d.images.avif);
				var scanIncomplete = (d.images.scan_complete === false) && (cfg.imgOptEnabled !== false) && codecOk;
				var imgActive = !!(imgQueued > 0 || d.images.running || scanIncomplete);
				var imgPct = imgTotal > 0 ? Math.min(100, Math.max(0, Math.round((imgDone / imgTotal) * 100))) : 0;

				if (imgPillEl) {
					var pillCls = imgActive ? 'ec-pill--info' : (imgTotal > 0 ? 'ec-pill--ok' : 'ec-pill--muted');
					imgPillEl.className = 'ec-pill ' + pillCls;
				}
				if (imgPillTextEl) {
					imgPillTextEl.textContent = imgActive
						? (i18n.imgRunning || '转码运行中')
						: (imgTotal > 0 ? (i18n.imgReady || '转码就绪') : (i18n.imgIdle || '空闲'));
				}
				if (imgBarEl) {
					imgBarEl.style.inlineSize = imgPct + '%';
					imgBarEl.classList.toggle('ec-progress-bar--ok', !imgActive && imgTotal > 0 && imgPct >= 100);
					var imgTrack = imgBarEl.parentElement;
					if (imgTrack) {
						imgTrack.setAttribute('aria-valuenow', String(imgPct));
					}
				}
				if (imgMetaEl) {
					if (imgTotal > 0) {
						imgMetaEl.textContent =
							(i18n.imgDoneLabel || '已完成') + ' ' + formatNum(imgDone) + ' / ' + formatNum(imgTotal) +
							' (' + imgPct + '%) · ' +
							(i18n.imgQueuedLabel || '待转') + ' ' + formatNum(imgQueued) + ' · ' +
							(i18n.imgDimsLabel || '尺寸索引') + ' ' + formatNum(imgDims);
					} else {
						imgMetaEl.textContent =
							(i18n.imgIdleMeta || '队列空闲') + ' · ' +
							(i18n.imgDimsLabel || '尺寸索引') + ' ' + formatNum(imgDims);
					}
				}
			}
		}

		function requestTickOrStatus(clientWarmed) {
			if (cfg.warmerTickUrl) {
				return window.fetch(cfg.warmerTickUrl, {
					method: 'POST',
					credentials: 'same-origin',
					headers: {
						'Content-Type': 'application/json',
						'X-WP-Nonce': cfg.restNonce || ''
					},
					body: JSON.stringify({
						clientWarmed: Array.isArray(clientWarmed) ? clientWarmed : []
					})
				});
			}
			return window.fetch(cfg.warmerUrl, {
				credentials: 'same-origin',
				headers: {
					'X-WP-Nonce': cfg.restNonce || ''
				}
			});
		}

		function scheduleRetry(pendingAck) {
			if (destroyed || errCount >= maxErrs) {
				return;
			}
			errCount++;
			var delay = 1000 * Math.pow(2, errCount - 1);
			timerId = window.setTimeout(function () {
				step(pendingAck);
			}, delay);
		}

		function step(clientWarmed) {
			if (destroyed || inFlight) {
				return;
			}
			polls++;
			if (polls > maxPolls) {
				return;
			}
			inFlight = true;
			var permanentErr = false;
			requestTickOrStatus(clientWarmed)
				.then(function (r) {
					if (!r) {
						return null;
					}
					if (!r.ok) {
						var st = parseInt(r.status, 10) || 0;
						if (st === 401 || st === 403 || st === 404 || (st >= 400 && st < 500 && st !== 408 && st !== 429)) {
							permanentErr = true;
						}
						return null;
					}
					return r.json();
				})
				.then(function (data) {
					if (destroyed) {
						inFlight = false;
						return;
					}
					if (!data || typeof data !== 'object') {
						inFlight = false;
						if (!permanentErr) {
							scheduleRetry(clientWarmed);
						}
						return;
					}
					errCount = 0;
					var updatedAt = parseInt(data.updated_at, 10) || 0;
					if (data.running || data.pending || data.has_remaining || updatedAt > initialUpdatedAt) {
						seenNewActivity = true;
					}
					renderState(data);

					if (Array.isArray(data.client_batch) && data.client_batch.length > 0) {
						warmClientBatch(data.client_batch).then(function (attempted) {
							inFlight = false;
							if (!destroyed) {
								timerId = window.setTimeout(function () {
									step(attempted);
								}, 60);
							}
						});
						return;
					}

					inFlight = false;
					var imgCodecOk = !!(data.images && (data.images.webp || data.images.avif));
					var imagesStillActive = !!(
						data.images && (
							(parseInt(data.images.queued, 10) || 0) > 0 ||
							data.images.running ||
							(data.images.scan_complete === false && cfg.imgOptEnabled !== false && imgCodecOk)
						)
					);
					if (data.running || data.pending || data.has_remaining || imagesStillActive || (cfg.fcMsg === 'warming' && !seenNewActivity && polls < 10)) {
						timerId = window.setTimeout(function () {
							step([]);
						}, (data.pending || data.has_remaining || imagesStillActive) ? 500 : 1800);
					}
				})
				.catch(function () {
					inFlight = false;
					scheduleRetry(clientWarmed);
				});
		}

		var initialDelay = ((cfg.cliServer || cfg.warmerLoopbackBlocked) && cfg.fcMsg !== 'warming') ? 2000 : 250;
		var initialScheduled = false;
		var loadFallbackId = 0;

		function scheduleInitialStep() {
			if (destroyed || initialScheduled) {
				return;
			}
			initialScheduled = true;
			if (loadFallbackId) {
				window.clearTimeout(loadFallbackId);
				loadFallbackId = 0;
			}
			window.removeEventListener('load', scheduleInitialStep);
			timerId = window.setTimeout(function () {
				step([]);
			}, initialDelay);
		}

		if (document.readyState === 'complete') {
			scheduleInitialStep();
		} else {
			window.addEventListener('load', scheduleInitialStep);
			loadFallbackId = window.setTimeout(scheduleInitialStep, 5000);
		}

		window.addEventListener('beforeunload', function () {
			destroyed = true;
			window.removeEventListener('load', scheduleInitialStep);
			if (loadFallbackId) {
				window.clearTimeout(loadFallbackId);
				loadFallbackId = 0;
			}
			if (timerId) {
				window.clearTimeout(timerId);
				timerId = 0;
			}
		});
	}

	function boot() {
		initTabs();
		initSettingsForm();
		initInteractiveControls();
		initWarmerPoll();
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', boot);
	} else {
		boot();
	}
})();
