/*
 * AI 对话页：提问打 `POST /api/ai/chat`，渲染站内卡片、匹配结果、
 * AI 补充说明、相关链接与追问建议。
 *
 * - 登录态：本地存储 `mac_user_token`（`mac-user-auth.js` 同一个键）作为 Bearer；没有则以游客提问。
 * - 游客超过窗口时接口返回 403 `ai_chat_captcha_required`：页面显示验证码（`GET /api/captcha`），提交到 `POST /api/verify/check`
 *   （`type=ai_chat`）换通行令牌，存 sessionStorage，之后的请求带 `X-Verify-Token`，并自动重发被拦下的那个问题。
 * - 所有来自接口的文本一律经 `esc()` 转义，所有链接经 `safeUrl()`（只放行 http(s) 与站内绝对路径，含控制字符的一律 `#`）。
 * - 进页面带 `?q=`（也认 `keyword`、`wd`）时自动填入并提问（v10 搜索中心用 `ai_chat?q=<词>&auto=1` 跳转，v10 脚本不看 `auto`，有词就问）；
 *   「全部」链接回搜索页并带上最近一次提问（`wd`）；取消按钮 `history.back()`。
 * - `render()`/`esc()`/`safeUrl()`/`failHtml()`/`captchaHtml()`/`userHtml()`/`queryFromSearch()`/`withWd()` 是不碰 DOM 的纯函数，
 *   导出到 `module.exports`（node 测试 `tests/js/ai-chat.test.mjs`）。
 */
(function (root) {
  'use strict';

  var TOKEN_KEY = 'mac_user_token';
  var VERIFY_KEY = 'mac_ai_chat_verify';

  function esc(value) {
    return String(value === null || value === undefined ? '' : value).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  /**
   * 只放行 http(s) 绝对地址与站内绝对路径（不含 `//` 协议相对地址），其余一律 `#`。
   * 含控制字符（制表符/换行等）的一律 `#`：浏览器解析 URL 时会剥掉它们，`/<TAB>/evil.com` 会变成 `//evil.com`。
   */
  function safeUrl(url) {
    var u = String(url === null || url === undefined ? '' : url).trim();
    if (/[\u0000-\u001f\u007f]/.test(u)) return '#';
    if (/^https?:\/\//i.test(u)) return u;
    if (u.charAt(0) === '/' && u.charAt(1) !== '/' && u.charAt(1) !== '\\') return u;
    return '#';
  }

  function link(url, inner, cls) {
    return '<a class="' + cls + '" href="' + esc(safeUrl(url)) + '" target="_blank" rel="noopener noreferrer">' + inner + '</a>';
  }

  function thumb(img) {
    var u = safeUrl(img);
    return u === '#' ? '' : '<img class="ai-chat__thumb" src="' + esc(u) + '" alt="" loading="lazy" decoding="async">';
  }

  function section(title, body) {
    return body === '' ? '' : '<section class="ai-chat__sec"><h3>' + esc(title) + '</h3>' + body + '</section>';
  }

  /** 接口 `data` -> 回答区 HTML。 */
  function render(data, i18n) {
    data = data || {};
    var html = '<div class="ai-chat__intro">' + esc(data.tag ? data.tag + ' · ' + i18n.intro : i18n.intro) + '</div>';

    var content = String(data.content || '').trim();
    html += '<div class="ai-chat__content">' + (content === '' ? esc(i18n.no_answer) : esc(content).replace(/\n/g, '<br>')) + '</div>';

    var cards = Array.isArray(data.cards) ? data.cards : [];
    var cardHtml = cards.map(function (c) {
      return link(c.url, thumb(c.img) + '<span class="ai-chat__name">' + esc(c.name) + '</span>' + (c.actor ? '<span class="ai-chat__sub">' + esc(c.actor) + '</span>' : ''), 'ai-chat__card');
    }).join('');
    html += section(String(i18n.match_results).replace('{n}', String(cards.length)), cards.length ? '<div class="ai-chat__cards">' + cardHtml + '</div>' : '');

    var internal = Array.isArray(data.internal_results) ? data.internal_results : [];
    html += section(i18n.onsite_matches, internal.length ? '<ul class="ai-chat__list">' + internal.map(function (r) {
      return '<li>' + link(r.url, esc(r.name), 'ai-chat__a') + '</li>';
    }).join('') + '</ul>' : '');

    var enriched = String(data.enriched_answer || '').trim();
    html += section(i18n.enriched_title, enriched === '' ? '' : '<p>' + esc(enriched).replace(/\n/g, '<br>') + '</p>');

    var links = Array.isArray(data.related_links) ? data.related_links : [];
    var group = function (source) {
      return links.filter(function (l) { return (l.source === 'site') === (source === 'site'); }).map(function (l) {
        var extra = (l.snippet ? '<span class="ai-chat__sub">' + esc(l.snippet) + '</span>' : '');
        var res = Array.isArray(l.resource_links) ? l.resource_links.map(function (r) {
          return link(r.url, esc(r.title), 'ai-chat__res');
        }).join('') : '';
        return '<li>' + thumb(l.img) + link(l.url, esc(l.title), 'ai-chat__a') + extra + (res ? '<div class="ai-chat__reslinks">' + res + '</div>' : '') + '</li>';
      }).join('');
    };
    var site = group('site');
    var ext = group('external');
    html += section(i18n.related_links, (site ? '<h4>' + esc(i18n.site_links) + '</h4><ul class="ai-chat__list">' + site + '</ul>' : '') +
      (ext ? '<h4>' + esc(i18n.external_links) + '</h4><ul class="ai-chat__list">' + ext + '</ul>' : ''));

    var sug = Array.isArray(data.suggestions) ? data.suggestions : [];
    if (sug.length) {
      html += '<div class="ai-chat__sug">' + sug.map(function (s) {
        return '<button type="button" class="ai-chat__sugbtn" data-q="' + esc(s) + '">' + esc(s) + '</button>';
      }).join('') + '</div>';
    }
    return html;
  }

  /** 失败提示气泡 HTML：`message` 来自服务端，一律转义；`loginUrl` 非空时附登录链接。 */
  function failHtml(i18n, message, loginUrl) {
    return '<div class="ai-chat__err">' + esc(i18n.search_fail) + esc(message) + '</div>' +
      (loginUrl ? '<a class="ai-chat__a" href="' + esc(loginUrl) + '">' + esc(loginUrl) + '</a>' : '');
  }

  /** 验证码气泡 HTML（`message` 来自服务端，一律转义）。 */
  function captchaHtml(i18n, message) {
    return '<div class="ai-chat__err">' + esc(message) + '</div>' +
      '<form class="ai-chat__captcha"><img alt="" class="ai-chat__captchaimg"><input type="text" maxlength="20" placeholder="' + esc(i18n.captcha_placeholder) + '">' +
      '<button type="submit">' + esc(i18n.captcha_submit) + '</button></form>';
  }

  /** 用户自己提问的气泡 HTML。 */
  function userHtml(question) {
    return esc(question);
  }

  /** 从 `location.search` 取 `q`/`keyword`/`wd`（按此顺序，取第一个非空），去首尾空白。 */
  function queryFromSearch(search) {
    var params;
    try { params = new URLSearchParams(String(search || '')); } catch (e) { return ''; }
    return String(params.get('q') || params.get('keyword') || params.get('wd') || '').trim();
  }

  /** `base` 上追加 `wd=<q>`（q 为空则原样返回）。 */
  function withWd(base, q) {
    var query = String(q === null || q === undefined ? '' : q).trim();
    if (query === '') return String(base);
    return String(base) + (String(base).indexOf('?') >= 0 ? '&' : '?') + 'wd=' + encodeURIComponent(query);
  }

  var api = { esc: esc, safeUrl: safeUrl, render: render, failHtml: failHtml, captchaHtml: captchaHtml, userHtml: userHtml, queryFromSearch: queryFromSearch, withWd: withWd };
  if (typeof module !== 'undefined' && module.exports) module.exports = api;
  root.MacAiChat = api;

  if (typeof document === 'undefined') return;

  function ready(fn) {
    if (document.readyState !== 'loading') fn(); else document.addEventListener('DOMContentLoaded', fn);
  }

  ready(function () {
    var bootEl = document.getElementById('aiChatBoot');
    var logEl = document.getElementById('aiChatLog');
    var form = document.getElementById('aiChatForm');
    var input = document.getElementById('aiChatInput');
    var sendBtn = document.getElementById('aiChatSend');
    if (!bootEl || !logEl || !form || !input || !sendBtn) return;

    var boot = JSON.parse(bootEl.textContent || '{}');
    var t = boot.i18n || {};
    var controller = null;
    var busy = false;
    var lastQuestion = '';
    var allLink = document.getElementById('aiChatAll');
    var cancelBtn = document.getElementById('aiChatCancel');
    var allBase = allLink ? String(allLink.getAttribute('href') || '') : '';

    function bearer() {
      try { return (root.localStorage && root.localStorage.getItem(TOKEN_KEY)) || ''; } catch (e) { return ''; }
    }
    function verifyToken() {
      try { return (root.sessionStorage && root.sessionStorage.getItem(VERIFY_KEY)) || ''; } catch (e) { return ''; }
    }
    function setBusy(on) {
      busy = on;
      sendBtn.textContent = on ? t.stop : t.send;
      sendBtn.classList.toggle('is-busy', on);
    }
    function addBubble(cls, html) {
      var empty = document.getElementById('aiChatEmpty');
      if (empty) empty.remove();
      var el = document.createElement('div');
      el.className = 'ai-chat__msg ' + cls;
      el.innerHTML = html;
      logEl.appendChild(el);
      el.scrollIntoView({ block: 'end' });
      return el;
    }

    function request(question) {
      var headers = { 'Content-Type': 'application/json', 'Accept': 'application/json' };
      var b = bearer();
      if (b) headers['Authorization'] = 'Bearer ' + b;
      var v = verifyToken();
      if (v) headers['X-Verify-Token'] = v;
      controller = typeof AbortController === 'function' ? new AbortController() : null;
      return root.fetch(boot.api_url, {
        method: 'POST', headers: headers, credentials: 'same-origin', signal: controller ? controller.signal : undefined,
        body: JSON.stringify({ question: question, mid: 0, limit: 6 })
      }).then(function (res) {
        return res.json().catch(function () { return null; }).then(function (body) { return { status: res.status, body: body }; });
      });
    }

    function fail(bubble, message, withLogin) {
      bubble.innerHTML = failHtml(t, message, withLogin ? boot.login_url : '');
    }

    function askCaptcha(bubble, question, message) {
      bubble.innerHTML = captchaHtml(t, message);
      var f = bubble.querySelector('form');
      var img = bubble.querySelector('img');
      var id = '';
      function load() {
        root.fetch(boot.captcha_url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
          .then(function (r) { return r.json(); })
          .then(function (b) {
            if (b && b.status === 'ok' && b.data && b.data.image) { img.src = b.data.image; id = b.data.captcha_id || ''; }
          }).catch(function () {});
      }
      img.addEventListener('click', load);
      load();
      f.addEventListener('submit', function (e) {
        e.preventDefault();
        var code = f.querySelector('input').value.trim();
        if (code === '') return;
        root.fetch(boot.verify_url, {
          method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
          body: JSON.stringify({ type: 'ai_chat', captcha_id: id, captcha_code: code })
        }).then(function (r) { return r.json().then(function (b) { return { ok: r.ok, body: b }; }); }).then(function (r) {
          if (r.ok && r.body && r.body.status === 'ok' && r.body.data && r.body.data.token) {
            try { root.sessionStorage.setItem(VERIFY_KEY, r.body.data.token); } catch (e2) {}
            bubble.remove();
            ask(question, true);
          } else {
            load();
            f.querySelector('input').value = '';
          }
        }).catch(load);
      });
    }

    function ask(question, retry) {
      if (!retry) addBubble('ai-chat__msg--me', userHtml(question));
      lastQuestion = question;
      var bubble = addBubble('ai-chat__msg--ai', '<div class="ai-chat__loading">' + esc(t.loading) + '</div>');
      setBusy(true);
      request(question).then(function (res) {
        var body = res.body;
        if (res.status === 200 && body && body.status === 'ok' && body.data) {
          bubble.innerHTML = render(body.data, t);
          return;
        }
        if (!body || typeof body !== 'object') { fail(bubble, t.invalid_response, false); return; }
        if (body.error === 'ai_chat_captcha_required') { askCaptcha(bubble, question, body.message || ''); return; }
        fail(bubble, body.message || t.invalid_response, res.status === 401);
      }).catch(function (e) {
        if (e && e.name === 'AbortError') { bubble.innerHTML = '<div class="ai-chat__err">' + esc(t.cancelled) + '</div>'; return; }
        fail(bubble, t.invalid_response, false);
      }).then(function () {
        setBusy(false);
        controller = null;
      });
    }

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      if (busy) { if (controller) controller.abort(); return; }
      var q = input.value.trim();
      if (q === '') return;
      input.value = '';
      ask(q, false);
    });
    if (allLink) allLink.addEventListener('click', function () { allLink.setAttribute('href', withWd(allBase, lastQuestion)); }, true);
    if (cancelBtn) cancelBtn.addEventListener('click', function () { root.history.back(); });
    logEl.addEventListener('click', function (e) {
      var btn = e.target.closest ? e.target.closest('.ai-chat__sugbtn') : null;
      if (btn && !busy) ask(btn.getAttribute('data-q') || '', false);
    });

    var initial = queryFromSearch(root.location ? root.location.search : '');
    if (initial !== '') ask(initial, false);
  });
})(typeof window !== 'undefined' ? window : globalThis);
