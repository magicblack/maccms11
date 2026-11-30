/**
 * lulu-ai.js — AI 中心生图工作台
 * - 中心页：文生图 POST /api/ai/images（只提交 prompt）；未登录走登录弹层
 * - 提交后本页轮询 GET /api/ai/images/{id}，并刷新「最近生成」
 * - 最近生成无总表接口，只展示本机 sessionStorage 已记下的编号
 * htmx boost 后通过 htmx:afterSwap / 自检 data-lulu-ai 再初始化。
 */
(function () {
  'use strict';

  var ROOT_SEL = '[data-lulu-ai]';
  var STORE_KEY = 'luluAi.memberImageIds';
  var PROMPT_BOOT_KEY = 'luluAi.createPrompt';

  function qs(root, sel) {
    return root.querySelector(sel);
  }
  function qsa(root, sel) {
    return Array.prototype.slice.call(root.querySelectorAll(sel));
  }
  function esc(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  /** 同款创作：提示词走 sessionStorage，地址栏只保留 /ai/create/:id */
  function cleanCreateHref(href) {
    var raw = String(href || '').trim();
    if (!raw) return '';
    try {
      var u = new URL(raw, location.origin);
      if (u.pathname.indexOf('/ai/create/') !== 0) return raw.split('?')[0];
      return u.pathname;
    } catch (e) {
      return raw.split('?')[0];
    }
  }

  function stashCreatePrompt(prompt) {
    var p = String(prompt || '').trim();
    if (!p) return;
    try { sessionStorage.setItem(PROMPT_BOOT_KEY, p); } catch (e) {}
  }

  function takeCreatePrompt() {
    var fromStore = '';
    try {
      fromStore = sessionStorage.getItem(PROMPT_BOOT_KEY) || '';
      sessionStorage.removeItem(PROMPT_BOOT_KEY);
    } catch (e) {}
    return String(fromStore || '').trim();
  }

  function stripPromptQueryFromUrl() {
    try {
      var u = new URL(location.href);
      if (!u.searchParams.has('prompt')) return;
      u.searchParams.delete('prompt');
      var next = u.pathname + (u.search ? u.search : '') + u.hash;
      history.replaceState(null, '', next);
    } catch (e) {}
  }

  function readToken() {
    if (window.__kanjuBearer) return String(window.__kanjuBearer);
    try {
      var ls = localStorage.getItem('mac_user_token');
      if (ls) {
        window.__kanjuBearer = ls;
        return ls;
      }
    } catch (e) {}
    var raw = document.cookie || '';
    var parts = raw.split(';');
    for (var i = 0; i < parts.length; i++) {
      var p = parts[i].trim();
      if (p.indexOf('mac_user_token=') === 0) {
        try {
          var t = decodeURIComponent(p.slice('mac_user_token='.length));
          if (t) {
            window.__kanjuBearer = t;
            return t;
          }
        } catch (err) {}
      }
    }
    return '';
  }

  function openLogin() {
    var ov = window.kanjuOverlay;
    if (ov && typeof ov.open === 'function') {
      if (typeof window.openLoginOverlay === 'function') window.openLoginOverlay('login');
      else ov.open('login');
      return;
    }
    var ret = encodeURIComponent(location.pathname + location.search);
    location.href = '/user/login?returnTo=' + ret;
  }

  function apiHeaders(json) {
    var h = { Accept: 'application/json' };
    if (json) h['Content-Type'] = 'application/json';
    var t = readToken();
    if (t) h.Authorization = 'Bearer ' + t;
    return h;
  }

  function parseApi(res) {
    return res.text().then(function (text) {
      var body = null;
      try { body = text ? JSON.parse(text) : null; } catch (e) { body = null; }
      return { ok: res.ok, status: res.status, body: body };
    });
  }

  function apiMessage(res, fallback) {
    var b = res && res.body;
    if (b) {
      if (typeof b.message === 'string' && b.message) return b.message;
      if (typeof b.msg === 'string' && b.msg) return b.msg;
      if (b.error && typeof b.error === 'string') return b.error;
      if (b.error && typeof b.error.message === 'string') return b.error.message;
      if (b.data && typeof b.data.message === 'string') return b.data.message;
    }
    if (res && res.status === 401) return '请先登录后再生成';
    if (res && res.status === 403) return '暂时还不能用 AI 生图';
    if (res && res.status === 422) return '提示词未通过校验';
    if (res && res.status === 429) return '次数不够了，或现在比较忙，请稍后再试';
    return fallback || ('没请求成功，请稍后再试');
  }

  function loadStoredIds() {
    try {
      var raw = sessionStorage.getItem(STORE_KEY);
      var arr = raw ? JSON.parse(raw) : [];
      if (!Array.isArray(arr)) return [];
      return arr.map(function (n) { return parseInt(n, 10); }).filter(function (n) { return n > 0; });
    } catch (e) {
      return [];
    }
  }

  function saveStoredId(id) {
    var n = parseInt(id, 10);
    if (!(n > 0)) return;
    var ids = loadStoredIds();
    if (ids.indexOf(n) === -1) ids.unshift(n);
    try { sessionStorage.setItem(STORE_KEY, JSON.stringify(ids.slice(0, 50))); } catch (e) {}
  }

  function markImg(wrap) {
    var img = qs(wrap, '[data-lulu-ai-img-el]');
    if (!img) return;
    function ok() {
      wrap.classList.add('vv-image--loaded');
      wrap.classList.remove('vv-image--empty', 'vv-image--loading');
    }
    function fail() {
      wrap.classList.remove('vv-image--loaded', 'vv-image--loading');
      wrap.classList.add('vv-image--empty');
    }
    wrap.classList.add('vv-image--loading');
    if (img.complete) {
      if (img.naturalWidth > 0) ok();
      else fail();
    } else {
      img.addEventListener('load', ok, { once: true });
      img.addEventListener('error', fail, { once: true });
    }
  }

  function bindImages(root) {
    qsa(root, '[data-lulu-ai-img]').forEach(markImg);
  }

  function bindPreview(root) {
    var dlg = qs(root, '[data-lulu-ai-case-preview]');
    if (!dlg) return;
    var img = qs(dlg, '[data-lulu-ai-preview-img]');
    var title = qs(dlg, '[data-lulu-ai-preview-title]');
    var closeBtn = qs(dlg, '[data-lulu-ai-preview-close]');

    function open(src, t) {
      if (!src || !img) return;
      img.src = src;
      img.alt = t || '';
      if (title) title.textContent = t || '';
      if (typeof dlg.showModal === 'function') dlg.showModal();
      else dlg.setAttribute('open', '');
    }
    function close() {
      if (typeof dlg.close === 'function') dlg.close();
      else dlg.removeAttribute('open');
      if (img) img.removeAttribute('src');
    }

    root._luluAiOpenPreview = open;

    qsa(root, '[data-lulu-ai-preview]').forEach(function (btn) {
      if (btn.getAttribute('data-lulu-ai-preview-bound') === '1') return;
      btn.setAttribute('data-lulu-ai-preview-bound', '1');
      btn.addEventListener('click', function (e) {
        e.preventDefault();
        open(btn.getAttribute('data-preview-src') || '', btn.getAttribute('data-preview-title') || '');
      });
    });
    if (closeBtn && closeBtn.getAttribute('data-lulu-ai-preview-close-bound') !== '1') {
      closeBtn.setAttribute('data-lulu-ai-preview-close-bound', '1');
      closeBtn.addEventListener('click', close);
    }
    if (dlg.getAttribute('data-lulu-ai-preview-dlg-bound') !== '1') {
      dlg.setAttribute('data-lulu-ai-preview-dlg-bound', '1');
      dlg.addEventListener('click', function (e) {
        if (e.target === dlg) close();
      });
    }
  }

  function openPreview(root, src, t) {
    if (root && typeof root._luluAiOpenPreview === 'function') {
      root._luluAiOpenPreview(src, t || '');
      return;
    }
    if (!src) return;
    window.open(src, '_blank', 'noopener');
  }

  function resolveSamePrompt(el) {
    var prompt = el.getAttribute('data-lulu-ai-prompt') || '';
    if (prompt) return prompt;
    var card = el.closest('[data-lulu-ai-prompt]');
    if (card) {
      prompt = card.getAttribute('data-lulu-ai-prompt') || '';
      if (prompt) return prompt;
    }
    // 轮播「同款」按钮：按当前激活卡片取提示词
    var root = el.closest(ROOT_SEL) || document;
    var active = qs(root, '.ai-page__case-card.is-active[data-lulu-ai-prompt]');
    if (!active) {
      var cards = qsa(root, '.ai-page__case-card[data-lulu-ai-prompt]');
      var track = qs(root, '[data-lulu-ai-track]');
      var idx = 0;
      if (track && track.style && track.style.transform) {
        var m = /translate3d\(\s*-?(\d+(?:\.\d+)?)%/.exec(track.style.transform);
        if (m) idx = Math.round(parseFloat(m[1]) / 100);
      }
      active = cards[idx] || cards[0] || null;
    }
    return active ? (active.getAttribute('data-lulu-ai-prompt') || '') : '';
  }

  function bindSameCreate(root) {
    qsa(root, '[data-lulu-ai-same]').forEach(function (el) {
      if (el.getAttribute('data-lulu-ai-same-bound') === '1') return;
      el.setAttribute('data-lulu-ai-same-bound', '1');
      // 禁止 htmx boost：软跳不会跑本页 click 的 stash，创作页就会空提示词
      el.setAttribute('hx-boost', 'false');
      el.addEventListener('click', function (e) {
        var prompt = resolveSamePrompt(el);
        var href = cleanCreateHref(el.getAttribute('href') || el.getAttribute('data-create-href') || '');
        if (!href) return;
        e.preventDefault();
        if (typeof e.stopImmediatePropagation === 'function') e.stopImmediatePropagation();
        e.stopPropagation();
        if (prompt) stashCreatePrompt(prompt);
        el.setAttribute('href', href);
        location.assign(href);
      }, true);
    });
  }

  function bindCarousel(root) {
    var carousel = qs(root, '[data-lulu-ai-carousel]');
    if (!carousel) return;
    var track = qs(carousel, '[data-lulu-ai-track]');
    var dots = qsa(carousel, '[data-lulu-ai-dots] button');
    var cards = qsa(carousel, '.ai-page__case-card');
    var sameBtn = qs(root, '[data-lulu-ai-same-active]');
    var index = 0;

    function go(i) {
      if (!cards.length) return;
      index = ((i % cards.length) + cards.length) % cards.length;
      if (track) {
        track.classList.remove('is-static');
        track.style.transform = 'translate3d(' + (-index * 100) + '%, 0, 0)';
      }
      dots.forEach(function (d, di) {
        d.classList.toggle('is-active', di === index);
      });
      cards.forEach(function (c, ci) {
        c.classList.toggle('is-active', ci === index);
      });
      var card = cards[index];
      if (sameBtn && card) {
        var href = cleanCreateHref(card.getAttribute('data-create-href') || sameBtn.getAttribute('href') || '');
        if (href) sameBtn.setAttribute('href', href);
        var prompt = card.getAttribute('data-lulu-ai-prompt') || '';
        if (prompt) sameBtn.setAttribute('data-lulu-ai-prompt', prompt);
        else sameBtn.removeAttribute('data-lulu-ai-prompt');
      }
    }

    dots.forEach(function (d) {
      d.addEventListener('click', function () {
        go(parseInt(d.getAttribute('data-index') || '0', 10));
      });
    });

    var startX = 0;
    var delta = 0;
    var list = qs(carousel, '.ai-page__case-list');
    if (list) {
      list.addEventListener('touchstart', function (e) {
        startX = e.touches[0].clientX;
        delta = 0;
      }, { passive: true });
      list.addEventListener('touchmove', function (e) {
        delta = e.touches[0].clientX - startX;
      }, { passive: true });
      list.addEventListener('touchend', function () {
        if (Math.abs(delta) > 40) go(index + (delta < 0 ? 1 : -1));
      });
    }

    go(0);
  }

  function bindToolMenu(root) {
    var btn = qs(root, '[data-lulu-ai-tool-menu]');
    var list = qs(root, '[data-lulu-ai-tool-list]');
    if (!btn || !list) return;
    var items = qsa(list, 'button[data-tool-id]');
    if (items.length < 2) return;
    btn.addEventListener('click', function () {
      var casesPanel = qs(root, '[data-lulu-ai-panel="cases"]');
      if (casesPanel && casesPanel.hasAttribute('hidden')) {
        list.setAttribute('hidden', '');
        btn.setAttribute('aria-expanded', 'false');
        return;
      }
      var open = list.hasAttribute('hidden');
      if (open) list.removeAttribute('hidden');
      else list.setAttribute('hidden', '');
      btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
    qsa(list, 'button[data-tool-id]').forEach(function (b) {
      b.addEventListener('click', function () {
        var id = b.getAttribute('data-tool-id');
        if (id) location.href = '/ai?tool=' + encodeURIComponent(id);
      });
    });
  }

  function syncChip(el, on) {
    el.classList.toggle('is-active', on);
    if (on) el.setAttribute('aria-current', 'true');
    else el.removeAttribute('aria-current');
    if (el.getAttribute('aria-pressed') !== null || el.matches('button, [role="button"]')) {
      el.setAttribute('aria-pressed', on ? 'true' : 'false');
    }
  }

  function showPanel(root, name) {
    qsa(root, '[data-lulu-ai-panel]').forEach(function (panel) {
      var on = panel.getAttribute('data-lulu-ai-panel') === name;
      if (on) panel.removeAttribute('hidden');
      else panel.setAttribute('hidden', '');
    });
    qsa(root, '[data-lulu-ai-view]').forEach(function (btn) {
      syncChip(btn, btn.getAttribute('data-lulu-ai-view') === name);
    });
    qsa(root, '.ai-page__resource-tool').forEach(function (el) {
      if (el.hasAttribute('data-lulu-ai-view')) return;
      syncChip(el, name === 'cases');
    });
  }

  function renderTaskList(listEl, emptyEl, items, kind) {
    var rows = items || [];
    if (kind === 'artifacts') {
      rows = rows.filter(function (it) { return it && it.url; });
    }
    if (!rows.length) {
      if (listEl) {
        listEl.innerHTML = '';
        listEl.hidden = true;
      }
      if (emptyEl) emptyEl.hidden = false;
      return;
    }
    if (emptyEl) emptyEl.hidden = true;
    if (!listEl) return;
    listEl.hidden = false;
    if (kind === 'artifacts') {
      listEl.innerHTML = rows.map(function (it) {
        return '<article class="ai-page__output-card">' +
          '<div class="ai-page__output-media">' +
          (it.url ? '<img src="' + esc(it.url) + '" alt="" loading="lazy">' : '<p>没有结果图</p>') +
          '</div>' +
          '<div><h3>任务 ' + esc(it.id) + '</h3><p>' + esc(it.status || '') + '</p></div>' +
          '</article>';
      }).join('');
    } else {
      listEl.innerHTML = rows.map(function (it) {
        var st = it.status || 'unknown';
        var cls = st === 'succeeded' || st === 'success' || st === 'completed' ? 'is-success'
          : (st === 'failed' || st === 'error' ? 'is-error' : 'is-processing');
        return '<article class="ai-page__task-card">' +
          '<div class="ai-page__task-preview"><span class="ai-page__task-preview-label">' + esc(st) + '</span></div>' +
          '<div><div class="ai-page__task-title-row"><h3>任务 ' + esc(it.id) + '</h3></div>' +
          '<p>' + esc(it.created_at || '') + (it.error ? ' · ' + esc(it.error) : '') + '</p></div>' +
          '<div class="ai-page__task-actions"><span class="' + cls + '">' + esc(st) + '</span></div>' +
          '</article>';
      }).join('');
    }
  }

  function fetchStoredStatuses() {
    var ids = loadStoredIds();
    if (!ids.length) return Promise.resolve([]);
    if (!readToken()) return Promise.resolve(null);
    var url = '/api/ai/images/statuses?ids=' + ids.map(function (n) { return String(n); }).join(',');
    return fetch(url, { credentials: 'same-origin', headers: apiHeaders(false) })
      .then(parseApi)
      .then(function (res) {
        if (res.status === 401) return null;
        if (!res.ok) return [];
        var data = res.body && res.body.data;
        if (Array.isArray(data)) return data;
        if (data && Array.isArray(data.items)) return data.items;
        return [];
      })
      .catch(function () { return []; });
  }

  function bindViews(root) {
    if (root.getAttribute('data-lulu-ai') !== 'center') return;
    var tasksEmpty = qs(root, '[data-lulu-ai-tasks-empty]');
    var tasksList = qs(root, '[data-lulu-ai-tasks-list]');
    var artEmpty = qs(root, '[data-lulu-ai-artifacts-empty]');
    var artList = qs(root, '[data-lulu-ai-artifacts-list]');

    function paint(kind, items) {
      if (kind === 'tasks') {
        if (items === null) {
          if (tasksList) { tasksList.innerHTML = ''; tasksList.hidden = true; }
          if (tasksEmpty) {
            tasksEmpty.hidden = false;
            var p = qs(tasksEmpty, 'p');
            if (p) p.textContent = '查看本机已提交任务需要登录。接口没有任务总表，登录后也只会查询已记下的编号。';
          }
          return;
        }
        if (tasksEmpty) {
          var p2 = qs(tasksEmpty, 'p');
          if (p2) p2.textContent = 'AI 生图接口没有任务总表，只支持按编号查询。本页只会列出本机浏览器已提交并记下的任务。当前没有可列任务。';
        }
        renderTaskList(tasksList, tasksEmpty, items, 'tasks');
      } else if (kind === 'artifacts') {
        if (items === null) {
          if (artList) { artList.innerHTML = ''; artList.hidden = true; }
          if (artEmpty) {
            artEmpty.hidden = false;
            var p3 = qs(artEmpty, 'p');
            if (p3) p3.textContent = '查看本机已提交制品需要登录。没有制品总表接口。';
          }
          return;
        }
        if (artEmpty) {
          var p4 = qs(artEmpty, 'p');
          if (p4) p4.textContent = '没有制品总表接口。本页只会展示本机已提交任务中带结果地址的图片。当前没有可列制品。';
        }
        renderTaskList(artList, artEmpty, items, 'artifacts');
      }
    }

    function activate(name) {
      if (name !== 'cases' && name !== 'tasks' && name !== 'artifacts') return;
      var menu = qs(root, '[data-lulu-ai-tool-list]');
      var menuBtn = qs(root, '[data-lulu-ai-tool-menu]');
      if (menu) menu.setAttribute('hidden', '');
      if (menuBtn) menuBtn.setAttribute('aria-expanded', 'false');
      showPanel(root, name);
      if (name === 'tasks' || name === 'artifacts') {
        fetchStoredStatuses().then(function (items) { paint(name, items); });
      }
    }

    function bindChip(el) {
      if (el.getAttribute('data-lulu-ai-chip-bound') === '1') return;
      el.setAttribute('data-lulu-ai-chip-bound', '1');
      el.addEventListener('click', function () {
        var name = el.getAttribute('data-lulu-ai-view') || (el.classList.contains('ai-page__resource-tool') ? 'cases' : '');
        activate(name);
      });
      if (el.tagName !== 'BUTTON' && el.tagName !== 'A') {
        el.addEventListener('keydown', function (e) {
          if (e.key !== 'Enter' && e.key !== ' ') return;
          e.preventDefault();
          var name = el.getAttribute('data-lulu-ai-view') || (el.classList.contains('ai-page__resource-tool') ? 'cases' : '');
          activate(name);
        });
      }
    }

    qsa(root, '[data-lulu-ai-view]').forEach(bindChip);
    qsa(root, '.ai-page__resource-tool').forEach(bindChip);
  }

  function statusLabel(st) {
    if (st === 'succeeded' || st === 'success' || st === 'completed') return '做好了';
    if (st === 'failed' || st === 'error') return '没生成出来';
    if (st === 'running' || st === 'processing') return '正在生成';
    if (st === 'queued') return '排队中';
    return st || '处理中';
  }

  function isTerminal(st) {
    return st === 'succeeded' || st === 'success' || st === 'completed' || st === 'failed' || st === 'error';
  }

  function bindCreate(root) {
    if (!qs(root, '[data-lulu-ai-create-form]')) return;
    if (root.getAttribute('data-online') !== '1') return;

    var promptEl = qs(root, '[data-lulu-ai-prompt]');
    var submitBtn = qs(root, '[data-lulu-ai-submit]');
    var confirmDlg = qs(root, '[data-lulu-ai-confirm]');
    var confirmPrompt = qs(root, '[data-lulu-ai-confirm-prompt]');
    var confirmCancel = qs(root, '[data-lulu-ai-confirm-cancel]');
    var confirmForm = qs(root, '[data-lulu-ai-confirm-form]');
    var msgEl = qs(root, '[data-lulu-ai-submit-msg]');
    var quotaEl = qs(root, '[data-lulu-ai-quota]');
    var busy = false;
    var submitIdleLabel = (submitBtn && (submitBtn.textContent || '').trim()) || '提交生成';

    function sync() {
      var hasPrompt = !!(promptEl && promptEl.value.trim());
      if (submitBtn) submitBtn.disabled = !hasPrompt || busy;
    }

    function setMsg(text, cls) {
      if (!msgEl) return;
      if (!text) {
        msgEl.hidden = true;
        msgEl.textContent = '';
        msgEl.classList.remove('is-error', 'is-ok');
        return;
      }
      msgEl.hidden = false;
      msgEl.textContent = text;
      msgEl.classList.toggle('is-error', cls === 'error');
      msgEl.classList.toggle('is-ok', cls === 'ok');
    }

    function paintQuota(data) {
      var priceEl = qs(root, '[data-lulu-ai-price]');
      var confirmPrice = qs(root, '[data-lulu-ai-confirm-price]');
      var modeEl = qs(root, '[data-lulu-ai-confirm-mode]');
      function setPrice(text) {
        if (priceEl) priceEl.textContent = text;
        if (confirmPrice) confirmPrice.textContent = text;
      }
      if (!quotaEl) return;
      if (!data) {
        quotaEl.textContent = '额度暂不可用';
        return;
      }
      if (!data.logged_in && (data.login_required || data.ai_login_required)) {
        quotaEl.textContent = '登录后显示额度';
        return;
      }
      if (!data.enabled) {
        quotaEl.textContent = '今日不限';
        setPrice('不限');
        if (modeEl) modeEl.textContent = '本次不扣次';
        return;
      }
      if (!data.logged_in) {
        quotaEl.textContent = '登录后显示额度';
        setPrice('1');
        return;
      }
      setPrice('1');
      var left = data.left;
      var total = data.total;
      quotaEl.textContent = '今日 ' + (left == null ? '—' : left) + ' / ' + (total == null ? '—' : total);
    }

    fetch('/api/users/me/quota', { credentials: 'same-origin', headers: apiHeaders(false) })
      .then(parseApi)
      .then(function (res) {
        var data = res.body && res.body.status === 'ok' ? res.body.data : null;
        paintQuota(data);
      })
      .catch(function () { paintQuota(null); });

    if (promptEl) promptEl.addEventListener('input', sync);

    // 同款预填：优先 sessionStorage；兼容旧书签 ?prompt=，读完即从地址栏抹掉
    (function bootPrompt() {
      if (!promptEl) return;
      var boot = takeCreatePrompt();
      if (!boot) {
        try {
          var params = new URLSearchParams(location.search);
          boot = String(params.get('prompt') || '').trim();
        } catch (e) {}
      }
      stripPromptQueryFromUrl();
      if (!boot) return;
      promptEl.value = boot;
      promptEl.dispatchEvent(new Event('input', { bubbles: true }));
      sync();
    })();

    qsa(root, '[data-lulu-ai-idea]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var idea = btn.getAttribute('data-lulu-ai-idea') || '';
        if (!promptEl || !idea) return;
        promptEl.value = idea;
        promptEl.dispatchEvent(new Event('input', { bubbles: true }));
        try { promptEl.focus(); } catch (e) {}
        sync();
      });
    });

    function closeConfirm() {
      if (!confirmDlg) return;
      if (typeof confirmDlg.close === 'function') confirmDlg.close();
      else confirmDlg.removeAttribute('open');
    }

    function openConfirm() {
      if (!confirmDlg) return;
      var p = (promptEl && promptEl.value.trim()) || '';
      if (confirmPrompt) confirmPrompt.textContent = p;
      if (typeof confirmDlg.showModal === 'function') confirmDlg.showModal();
      else confirmDlg.setAttribute('open', '');
      var go = qs(confirmDlg, '[data-lulu-ai-confirm-go]');
      if (go && typeof go.focus === 'function') {
        try { go.focus(); } catch (e) {}
      }
    }

    if (submitBtn) {
      submitBtn.addEventListener('click', function () {
        if (submitBtn.disabled) return;
        if (!readToken()) {
          setMsg('请先登录', 'error');
          openLogin();
          return;
        }
        openConfirm();
      });
    }
    if (confirmCancel) {
      confirmCancel.addEventListener('click', function () { closeConfirm(); });
    }
    if (confirmForm) {
      confirmForm.addEventListener('submit', function (e) {
        e.preventDefault();
        if (busy) return;
        var prompt = (promptEl && promptEl.value.trim()) || '';
        if (!prompt) {
          setMsg('先写提示词', 'error');
          return;
        }
        if (!readToken()) {
          closeConfirm();
          setMsg('请先登录', 'error');
          openLogin();
          return;
        }
        closeConfirm();
        busy = true;
        sync();
        if (submitBtn) submitBtn.textContent = '提交中…';
        setMsg('提交中…', '');
        fetch('/api/ai/images', {
          method: 'POST',
          credentials: 'same-origin',
          headers: apiHeaders(true),
          body: JSON.stringify({ prompt: prompt })
        }).then(parseApi).then(function (res) {
          if (res.status === 401) {
            closeConfirm();
            setMsg('请先登录', 'error');
            openLogin();
            return;
          }
          if (!res.ok) {
            setMsg(apiMessage(res, '提交失败，请重试'), 'error');
            return;
          }
          var data = (res.body && res.body.data) || {};
          var id = data.id;
          if (id) saveStoredId(id);
          closeConfirm();
          if (id) {
            setMsg('生成中…', '');
            paintCurrent(data);
            refreshRecent();
            startPoll(id);
          } else {
            setMsg('已提交，稍后在下方查看', 'error');
          }
        }).catch(function () {
          setMsg('网络异常，请重试', 'error');
        }).then(function () {
          busy = false;
          if (submitBtn) submitBtn.textContent = submitIdleLabel;
          sync();
        });
      });
    }

    var currentBox = qs(root, '[data-lulu-ai-current]');
    var currentStatus = qs(root, '[data-lulu-ai-current-status]');
    var currentMedia = qs(root, '[data-lulu-ai-current-media]');
    var recentBox = qs(root, '[data-lulu-ai-recent]');
    var recentEmpty = qs(root, '[data-lulu-ai-recent-empty]');
    var recentList = qs(root, '[data-lulu-ai-recent-list]');
    var pollSeq = 0;
    var pollTimer = null;

    function stopPoll() {
      pollSeq += 1;
      if (pollTimer) {
        clearTimeout(pollTimer);
        pollTimer = null;
      }
    }

    function paintCurrent(data) {
      if (!currentBox) return;
      data = data || {};
      currentBox.hidden = false;
      var st = data.status || 'queued';
      if (currentStatus) {
        currentStatus.textContent = statusLabel(st);
      }
      if (!currentMedia) return;
      if (data.url) {
        currentMedia.innerHTML =
          '<button type="button" class="ai-page__current-zoom" data-lulu-ai-zoom data-preview-src="' + esc(data.url) + '" data-preview-title="刚刚生成" aria-label="放大查看刚刚生成的图">' +
          '<img src="' + esc(data.url) + '" alt="刚刚生成的图">' +
          '</button>';
      } else if (st === 'failed' || st === 'error') {
        currentMedia.innerHTML = '<div class="ai-studio__canvas-empty"><strong>这次没出图</strong><p>次数已退回，改改提示词再试。</p></div>';
      } else {
        currentMedia.innerHTML = '<div class="ai-studio__canvas-empty is-busy"><strong>' + esc(statusLabel(st)) + '</strong><p>请稍等，完成后会显示在这里。</p></div>';
      }
    }

    function refreshRecent() {
      if (!recentBox) return;
      fetchStoredStatuses().then(function (items) {
        recentBox.hidden = false;
        var rows = (!items) ? [] : (items || []);
        if (!rows.length) {
          if (recentList) { recentList.innerHTML = ''; recentList.hidden = true; }
          if (recentEmpty) {
            recentEmpty.hidden = false;
            recentEmpty.textContent = items === null
              ? '登录后可查看本机记下的作品。'
              : '还没有作品。生成成功后，缩略图会排在这里。';
          }
          return;
        }
        if (recentEmpty) recentEmpty.hidden = true;
        if (!recentList) return;
        recentList.hidden = false;
        recentList.innerHTML = rows.map(function (it) {
          var st = it.status || 'unknown';
          if (it.url) {
            return '<article class="ai-page__output-card is-clickable" tabindex="0" role="button" aria-label="放大查看" data-lulu-ai-zoom data-preview-src="' + esc(it.url) + '" data-preview-title="">' +
              '<div class="ai-page__output-media"><img src="' + esc(it.url) + '" alt="" loading="lazy"></div>' +
              '</article>';
          }
          return '<article class="ai-page__output-card">' +
            '<div class="ai-page__output-media"><p>' + esc(statusLabel(st)) + '</p></div>' +
            '</article>';
        }).join('');
      });
    }

    if (root.getAttribute('data-lulu-ai-zoom-bound') !== '1') {
      root.setAttribute('data-lulu-ai-zoom-bound', '1');
      root.addEventListener('click', function (e) {
        var hit = e.target.closest('[data-lulu-ai-zoom]');
        if (!hit || !root.contains(hit)) return;
        e.preventDefault();
        openPreview(root, hit.getAttribute('data-preview-src') || '', hit.getAttribute('data-preview-title') || '');
      });
      root.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter' && e.key !== ' ') return;
        var hit = e.target.closest('[data-lulu-ai-zoom]');
        if (!hit || !root.contains(hit)) return;
        e.preventDefault();
        openPreview(root, hit.getAttribute('data-preview-src') || '', hit.getAttribute('data-preview-title') || '');
      });
    }

    function startPoll(id) {
      stopPoll();
      var seq = pollSeq;
      var tries = 0;
      var maxTries = 90;
      function tick() {
        if (seq !== pollSeq) return;
        fetch('/api/ai/images/' + encodeURIComponent(String(id)), {
          credentials: 'same-origin',
          headers: apiHeaders(false)
        }).then(parseApi).then(function (res) {
          if (seq !== pollSeq) return;
          if (res.status === 401) {
            setMsg('请重新登录', 'error');
            openLogin();
            return;
          }
          if (!res.ok) {
            setMsg(apiMessage(res, '结果暂不可用'), 'error');
            return;
          }
          var data = (res.body && res.body.data) || {};
          paintCurrent(data);
          refreshRecent();
          if (isTerminal(data.status)) {
            if (data.status === 'failed' || data.status === 'error') {
              setMsg('失败已退回', 'error');
            } else {
              setMsg('完成', 'ok');
            }
            return;
          }
          tries += 1;
          if (tries >= maxTries) {
            setMsg('仍在生成…', '');
            return;
          }
          pollTimer = setTimeout(tick, 2000);
        }).catch(function () {
          if (seq !== pollSeq) return;
          tries += 1;
          if (tries >= maxTries) {
            setMsg('暂时看不到进度，稍后也可以在下面看看有没有出图。', 'error');
            return;
          }
          pollTimer = setTimeout(tick, 2000);
        });
      }
      tick();
    }

    refreshRecent();
    sync();
  }

  function initRoot(root) {
    if (!root || root.getAttribute('data-lulu-ai-ready') === '1') return;
    root.setAttribute('data-lulu-ai-ready', '1');
    bindImages(root);
    bindPreview(root);
    bindSameCreate(root);
    bindCarousel(root);
    bindToolMenu(root);
    bindViews(root);
    bindCreate(root);
  }

  function scan(scope) {
    var base = scope && scope.querySelectorAll ? scope : document;
    qsa(base, ROOT_SEL).forEach(initRoot);
    if (base.matches && base.matches(ROOT_SEL)) initRoot(base);
  }

  function boot() {
    scan(document);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }

  document.body && document.body.addEventListener('htmx:afterSwap', function (e) {
    var t = e && e.detail && e.detail.target ? e.detail.target : document;
    qsa(t, ROOT_SEL).forEach(function (el) {
      el.removeAttribute('data-lulu-ai-ready');
    });
    scan(t);
  });

  window.LuluAi = { scan: scan, initRoot: initRoot };
})();
