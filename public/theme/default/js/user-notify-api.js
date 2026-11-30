// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

(function () {
  'use strict';
  var Auth = window.MacUserAuth;
  if (!Auth) return;

  var EXPAND_LABEL = _L('string_filter_expand', '展开');
  var COLLAPSE_LABEL = _L('string_filter_collapse', '收起');

  function toast(msg) {
    if (window.MAC && typeof MAC.alert === "function") { MAC.alert(msg); }
  }

  function i18nLabel(key, fallback) {
    try {
      if (window.jQuery && jQuery.i18n && jQuery.i18n.map && jQuery.i18n.map[key]) {
        return jQuery.i18n.map[key];
      }
    } catch (e0) {}
    return fallback;
  }

  function setExpanded(body, expanded) {
    var text = body.querySelector('.mac-notify-item__body-text');
    var btn = body.querySelector('[data-notify-expand]');
    var label = body.querySelector('.mac-notify-item__toggle-label');
    if (!text || !btn) return;
    var preview = text.getAttribute('data-preview') || '';
    var full = text.getAttribute('data-full') || '';
    body.classList.toggle('is-collapsed', !expanded);
    body.classList.toggle('is-expanded', expanded);
    text.textContent = expanded ? full : preview;
    btn.setAttribute('aria-expanded', expanded ? 'true' : 'false');
    if (label) {
      label.setAttribute('data-lang', expanded ? 'notify_collapse' : 'notify_expand');
      label.textContent = expanded
        ? i18nLabel('notify_collapse', COLLAPSE_LABEL)
        : i18nLabel('notify_expand', EXPAND_LABEL);
    }
  }

  document.addEventListener('click', function (e) {
    var t = e.target;
    if (!t || !t.closest) return;

    var expandBtn = t.closest('[data-notify-expand]');
    if (expandBtn) {
      e.preventDefault();
      e.stopPropagation();
      var body = expandBtn.closest('[data-notify-body]');
      if (!body) return;
      setExpanded(body, !body.classList.contains('is-expanded'));
      return;
    }

    if (t.closest('#js-notify-mark-all')) {
      e.preventDefault();
      Auth.apiJson('/api/notifications/read-all', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: '{}'
      }).then(function (r) {
        if (r.ok) {
          window.location.reload();
          return;
        }
        toast((r.body && r.body.message) || _L('string_mac_status_fail_generic', '操作失败'));
      }).catch(function () { toast(_L('js_44ed625b19', '网络异常')); });
      return;
    }

    // ：照 v10 notify-page.js，任意通知（已读、未读）点击都可跳转：已读的有链接直接跳，不再发标记已读请求；
    // 未读的先标记已读，不论成败最后都跳（v10 `.finally()`）——只有标记成功才去掉未读圆点，失败（如 429）不假装已读。
    var item = t.closest('.mac-notify-item');
    if (!item) return;
    var link = item.getAttribute('data-link');
    function go() {
      if (link) window.location.href = (window.macPath || String)(link);
    }
    if (!item.classList.contains('is-unread')) {
      go();
      return;
    }
    var id = item.getAttribute('data-id');
    if (!id) {
      go();
      return;
    }
    Auth.apiJson('/api/notifications/' + encodeURIComponent(id) + '/read', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: '{}'
    }).then(function (r) {
      if (r && r.ok) {
        item.classList.remove('is-unread');
        var dot = item.querySelector('.mac-notify-item__dot');
        if (dot) dot.remove();
      }
    }).catch(function () {}).then(go);
  });
})();
