(function () {
  'use strict';
  var Auth = window.MacUserAuth;
  if (!Auth) return;

  var POLL_MS = 60000;
  var bells = [];

  function loggedIn() {
    return !!(Auth.getToken());
  }

  function setBadge(n) {
    bells.forEach(function (el) {
      var badge = el.querySelector('.mac-notify-bell__badge');
      if (!badge) return;
      if (n > 0) {
        badge.hidden = false;
        badge.textContent = n > 99 ? '99+' : String(n);
      } else {
        badge.hidden = true;
        badge.textContent = '';
      }
    });
  }

  function refreshUnread() {
    if (!loggedIn()) {
      bells.forEach(function (el) { el.hidden = true; });
      return Promise.resolve(0);
    }
    bells.forEach(function (el) { el.hidden = false; });
    return Auth.apiJson('/api/notifications/unread-count').then(function (r) {
      var n = 0;
      if (r.ok && r.body && r.body.data) {
        n = parseInt(r.body.data.unread != null ? r.body.data.unread : r.body.data.count, 10) || 0;
      }
      setBadge(n);
      return n;
    }).catch(function () { return 0; });
  }

  function renderList(el, items) {
    var list = el.querySelector('.mac-notify-bell__list');
    var empty = el.querySelector('.mac-notify-bell__empty');
    if (!list) return;
    if (!items || !items.length) {
      list.innerHTML = '';
      if (empty) empty.hidden = false;
      return;
    }
    if (empty) empty.hidden = true;
    var href = el.getAttribute('data-url-notify') || '/user/notify';
    list.innerHTML = items.map(function (it) {
      var unread = !it.is_read;
      return '<a class="mac-notify-bell__item' + (unread ? ' is-unread' : '') + '" href="' + href + '">' +
        '<span class="mac-notify-bell__item-title"></span>' +
        '<span class="mac-notify-bell__item-time"></span></a>';
    }).join('');
    var nodes = list.querySelectorAll('.mac-notify-bell__item');
    for (var i = 0; i < nodes.length; i++) {
      var title = nodes[i].querySelector('.mac-notify-bell__item-title');
      var time = nodes[i].querySelector('.mac-notify-bell__item-time');
      if (title) title.textContent = items[i].title || '';
      if (time) time.textContent = items[i].created_at || '';
    }
  }

  function loadList(el) {
    return Auth.apiJson('/api/notifications?page=1&per_page=5').then(function (r) {
      var items = r.ok && r.body && r.body.data ? (r.body.data.items || []) : [];
      renderList(el, items);
    });
  }

  function closeAll() {
    bells.forEach(function (el) {
      el.classList.remove('is-open');
      var dd = el.querySelector('.mac-notify-bell__dropdown');
      if (dd) dd.hidden = true;
      var btn = el.querySelector('.mac-notify-bell__btn');
      if (btn) btn.setAttribute('aria-expanded', 'false');
    });
  }

  function init() {
    bells = Array.prototype.slice.call(document.querySelectorAll('[data-mac-notify-bell]'));
    if (!bells.length) return;

    
    window.MAC = window.MAC || {};
    window.MAC.User = window.MAC.User || {};
    if (!Auth.getToken()) {
      bells.forEach(function (el) { el.hidden = true; });
    } else {
      bells.forEach(function (el) { el.hidden = false; });
      refreshUnread();
    }

    bells.forEach(function (el) {
      var btn = el.querySelector('.mac-notify-bell__btn');
      if (!btn) return;
      btn.addEventListener('click', function (ev) {
        ev.preventDefault();
        ev.stopPropagation();
        if (!loggedIn()) {
          window.location.href = (window.macPath || String)(el.getAttribute('data-url-login') || '/user/login');
          return;
        }
        var open = !el.classList.contains('is-open');
        closeAll();
        if (open) {
          el.classList.add('is-open');
          var dd = el.querySelector('.mac-notify-bell__dropdown');
          if (dd) dd.hidden = false;
          btn.setAttribute('aria-expanded', 'true');
          loadList(el);
        }
      });
    });

    document.addEventListener('click', closeAll);
    setInterval(function () {
      if (document.visibilityState !== 'hidden') refreshUnread();
    }, POLL_MS);
  }

  // ：实时推送收到 `notify.created` 时由 mac-social-realtime.js 调用，立即刷新角标（不等 60 秒轮询）。
  window.MacNotifyBell = { refresh: refreshUnread };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
