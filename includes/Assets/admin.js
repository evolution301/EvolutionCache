/* EvolutionCache v2.0 Admin Control Surface Script
 * CSP-safe (zero inline handlers), zero external dependencies, RTL-aware tabs,
 * dirty-state Sticky Save Bar, API key reveal/copy, live Warmer REST polling.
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

	/* ---------- 1. Tabs with URL ?tab= & _wp_http_referer sync + RTL Arrow keys ---------- */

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

		function activateTab(tabName, moveFocus) {
			var found = null;
			for (var i = 0; i < tabs.length; i++) {
				var t = tabs[i];
				var isMatch = t.getAttribute('data-ec-tab') === tabName;
				t.setAttribute('aria-selected', isMatch ? 'true' : 'false');
				t.tabIndex = isMatch ? 0 : -1;
				if (isMatch) {
					found = t;
				}
			}
			for (var j = 0; j < panels.length; j++) {
				var p = panels[j];
				var show = p.getAttribute('data-ec-panel') === tabName;
				p.classList.toggle('ec-panel-hidden', !show);
				p.setAttribute('aria-hidden', show ? 'false' : 'true');
			}
			if (saveBar) {
				var needsSave = tabName === 'cache' || tabName === 'frontend';
				saveBar.classList.toggle('ec-panel-hidden', !needsSave);
			}
			updateRefererInputs(tabName);
			if (moveFocus && found) {
				found.focus();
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

		// Sync initial _wp_http_referer on load so stale fc-msg params are never replayed on Save.
		var initialTab = tablist.querySelector('[role="tab"][aria-selected="true"]');
		if (initialTab && initialTab.getAttribute('data-ec-tab')) {
			updateRefererInputs(initialTab.getAttribute('data-ec-tab'));
		}

		// Quick-jump links from Overview cards to Cache/Frontend tabs.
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

	/* ---------- 4. Live Warmer Progress Polling (REST /evolutioncache/v1/warmer) ---------- */

	function initWarmerPoll() {
		if (!cfg.warmerUrl || (!cfg.warmerRunning && cfg.fcMsg !== 'warming')) {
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
		var maxPolls = 60;
		var timerId = 0;
		var initialUpdatedAt = parseInt(cfg.warmerUpdatedAt, 10) || 0;
		var seenNewActivity = !!cfg.warmerRunning;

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

			bar.style.inlineSize = pct + '%';
			bar.classList.toggle('ec-progress-bar--ok', !d.running && total > 0 && pct >= 100);
			var track = bar.parentElement;
			if (track) {
				track.setAttribute('aria-valuenow', String(pct));
			}
			if (pctEl) {
				pctEl.textContent = total > 0 ? (pct + '%') : '—';
			}
			if (pillEl) {
				var isRun = !!d.running;
				pillEl.className = 'ec-pill ' + (isRun ? 'ec-pill--info' : 'ec-pill--muted');
				var pillText = document.getElementById('ec-warmer-pill-text');
				if (pillText) {
					pillText.textContent = isRun ? (i18n.running || '预热运行中') : (i18n.idle || '预热空闲');
				}
			}
			if (total > 0) {
				metaEl.textContent =
					(i18n.doneLabel || '已暖') + ' ' + done +
					' · ' + (i18n.skippedLabel || '跳过已热') + ' ' + skipped +
					' · ' + (i18n.failedLabel || '失败') + ' ' + failed +
					' / ' + (i18n.totalLabel || '总计') + ' ' + total;
			}
		}

		function pollOnce() {
			polls++;
			if (polls > maxPolls) {
				return;
			}
			window.fetch(cfg.warmerUrl, {
				credentials: 'same-origin',
				headers: {
					'X-WP-Nonce': cfg.restNonce || ''
				}
			})
				.then(function (r) {
					return r.ok ? r.json() : null;
				})
				.then(function (data) {
					if (!data) {
						return;
					}
					var updatedAt = parseInt(data.updated_at, 10) || 0;
					if (data.running || updatedAt > initialUpdatedAt) {
						seenNewActivity = true;
					}
					renderState(data);
					if (data.running || (cfg.fcMsg === 'warming' && !seenNewActivity && polls < 10)) {
						timerId = window.setTimeout(pollOnce, 2000);
					}
				})
				.catch(function () {
					// Fail silently if user navigates away or network blips.
				});
		}

		timerId = window.setTimeout(pollOnce, 1200);
		window.addEventListener('beforeunload', function () {
			if (timerId) {
				window.clearTimeout(timerId);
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
