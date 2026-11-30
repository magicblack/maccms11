// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

(function () {
  'use strict';
  var TYPE_COLLECT = 2;
  var BUSY = 'data-ulog-busy';

  function Auth() {
    return window.MacUserAuth || null;
  }

  function toast(msg) {
    try {
      if (window.MAC && window.MAC.Pop && typeof window.MAC.Pop.Msg === 'function') {
        window.MAC.Pop.Msg(100, 20, msg, 1300);
        return;
      }
    } catch (e) { /* ignore */ }
    if (window.console && console.warn) console.warn(msg);
  }

  // ：接口带回的提示（服务端 message，已按页面语言出）才展示给访客；网络异常、网关 HTML 错误页等一律用语言包通用文案，
  // 不显示 `http 500`、`Failed to fetch` 这类技术原文。
  function apiError(r) {
    var err = new Error('api');
    err.userMessage = r && r.body && typeof r.body.message === 'string' ? r.body.message : '';
    return err;
  }

  function failText(err) {
    return (err && err.userMessage) || _L('string_mac_status_fail_generic', '操作失败');
  }

  function labelEl(root) {
    return (
      root.querySelector('.js-vod-fav-label') ||
      root.querySelector('.js-art-fav-label') ||
      root.querySelector('.js-manga-fav-label') ||
      root.querySelector('[data-lang="string_play_sc"],[data-lang="string_fav"],[data-lang="art_add_fav"],[data-lang="string_isfav"],[data-lang="art_fav_done"]') ||
      root.querySelector('span:not(.iconfont):not(.cdb-btn-ico):not(.mac_fav_star):not(.banstem_btn_icon):not(.topic-detail-stat-val):not(.topic-detail-stat-ico)')
    );
  }

  function setFavUi(root, on, recordId) {
    if (!root) return;
    if (on) {
      root.classList.add('is_fav');
      if (recordId) root.setAttribute('data-uid', String(recordId));
    } else {
      root.classList.remove('is_fav');
      root.setAttribute('data-uid', '');
    }
    var label = labelEl(root);
    if (label) {
      label.textContent = on
        ? _L('string_isfav', '已收藏')
        : _L('string_fav', '收藏');
      if (on) {
        label.setAttribute('data-lang', 'string_isfav');
      } else if (root.classList.contains('js-art-fav') || root.classList.contains('js-manga-fav')) {
        label.setAttribute('data-lang', 'art_add_fav');
      } else {
        label.setAttribute('data-lang', 'string_play_sc');
      }
    }
    var star = root.querySelector('.mac_fav_star');
    if (star) star.textContent = on ? '★' : '☆';
  }

  function bumpTopicFavNum(root, delta) {
    if (!root || !root.classList.contains('topic-detail-stat--fav')) return;
    var box = root.querySelector('.topic-detail-stat-val');
    if (!box) return;
    var n = parseInt(box.textContent, 10);
    if (isNaN(n)) n = 0;
    box.textContent = String(Math.max(0, n + delta));
  }

  function hydrateTopicFavCount() {
    var page = document.querySelector('.topic-detail-root');
    var fav = document.querySelector('.topic-detail-stat--fav.mac_ulog .topic-detail-stat-val');
    if (!page || !fav) return;
    var id = page.getAttribute('data-detail-id');
    if (!id) return;
    fetch('/api/topics/' + encodeURIComponent(id), {
      headers: { Accept: 'application/json' },
      credentials: 'same-origin'
    })
      .then(function (res) {
        return res.ok ? res.json() : null;
      })
      .then(function (body) {
        var n = body && body.data ? parseInt(body.data.fav, 10) : NaN;
        if (!isNaN(n)) fav.textContent = String(n);
      })
      .catch(function () {});
  }

  function goLogin() {
    window.location.href = (window.macPath || String)('/user/login');
  }

  function apiJson(url, options) {
    var a = Auth();
    if (a && typeof a.apiJson === 'function') {
      return a.apiJson(url, options);
    }
    options = options || {};
    options.credentials = options.credentials || 'same-origin';
    options.headers = options.headers || {};
    if (!options.headers.Accept) options.headers.Accept = 'application/json';
    if (!options.headers['X-Requested-With']) options.headers['X-Requested-With'] = 'XMLHttpRequest';
    return fetch(url, options).then(function (res) {
      return res.json().catch(function () { return null; }).then(function (body) {
        return { ok: res.ok, status: res.status, body: body };
      });
    });
  }

  function hasToken() {
    var a = Auth();
    return !!(a && typeof a.getToken === 'function' && a.getToken());
  }

  function findCollectRecordId(mid, rid) {
    var qs =
      'type=' +
      encodeURIComponent(TYPE_COLLECT) +
      '&mid=' +
      encodeURIComponent(mid) +
      '&per_page=50&page=1';
    return apiJson('/api/user/records?' + qs).then(function (r) {
      if (!r.ok || !r.body || !r.body.data) return 0;
      var items = r.body.data.items || r.body.data.list || [];
      if (!Array.isArray(items) && r.body.data.items === undefined && Array.isArray(r.body.data)) {
        items = r.body.data;
      }
      for (var i = 0; i < items.length; i++) {
        var it = items[i] || {};
        if (parseInt(it.mid, 10) === mid && parseInt(it.rid, 10) === rid && parseInt(it.type, 10) === TYPE_COLLECT) {
          return parseInt(it.id, 10) || 0;
        }
      }
      return 0;
    });
  }

  function addCollect(mid, rid) {
    return apiJson('/api/user/records', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ mid: mid, type: TYPE_COLLECT, rid: rid })
    });
  }

  function removeCollect(uid) {
    return apiJson('/api/user/records/' + encodeURIComponent(uid), { method: 'DELETE' });
  }

  function toggleFav(root) {
    if (!root || root.getAttribute(BUSY) === '1') return;
    var type = parseInt(root.getAttribute('data-type'), 10) || 0;
    if (type !== TYPE_COLLECT) return;

    var mid = parseInt(root.getAttribute('data-mid'), 10) || 0;
    var rid = parseInt(root.getAttribute('data-id'), 10) || 0;
    if (mid < 1 || rid < 1) return;

    if (!hasToken()) {
      goLogin();
      return;
    }

    var isFav = root.classList.contains('is_fav');
    var uid = parseInt(root.getAttribute('data-uid'), 10) || 0;
    root.setAttribute(BUSY, '1');

    var chain;
    if (isFav) {
      chain = (uid > 0 ? Promise.resolve(uid) : findCollectRecordId(mid, rid)).then(function (id) {
        if (!id) {
          setFavUi(root, false, 0);
          bumpTopicFavNum(root, -1);
          toast(_L('js_f22cec2866', '取消收藏'));
          return null;
        }
        return removeCollect(id).then(function (r) {
          if (r.status === 401) {
            goLogin();
            return null;
          }
          if (!r.ok && r.status !== 204 && r.status !== 404) {
            throw apiError(r);
          }
          setFavUi(root, false, 0);
          bumpTopicFavNum(root, -1);
          toast(_L('js_f22cec2866', '取消收藏'));
          return null;
        });
      });
    } else {
      chain = addCollect(mid, rid).then(function (r) {
        if (r.status === 401) {
          goLogin();
          return null;
        }
        if (!r.ok) {
          throw apiError(r);
        }
        var id = r.body && r.body.data ? parseInt(r.body.data.id, 10) || 0 : 0;
        setFavUi(root, true, id);
        bumpTopicFavNum(root, 1);
        toast(_L('js_f3a7e4f831', '收藏成功'));
        return null;
      });
    }

    chain
      .catch(function (err) {
        toast(failText(err));
      })
      .then(function () {
        root.removeAttribute(BUSY);
      });
  }

  function syncVisibleFavs() {
    if (!hasToken()) return;
    var nodes = document.querySelectorAll('.mac_ulog[data-type="2"]');
    if (!nodes.length) return;

    var byMid = {};
    for (var i = 0; i < nodes.length; i++) {
      var el = nodes[i];
      var mid = parseInt(el.getAttribute('data-mid'), 10) || 0;
      var rid = parseInt(el.getAttribute('data-id'), 10) || 0;
      if (mid < 1 || rid < 1) continue;
      if (!byMid[mid]) byMid[mid] = [];
      byMid[mid].push(el);
    }

    Object.keys(byMid).forEach(function (midKey) {
      var mid = parseInt(midKey, 10);
      var list = byMid[midKey];
      apiJson(
        '/api/user/records?type=' +
          encodeURIComponent(TYPE_COLLECT) +
          '&mid=' +
          encodeURIComponent(mid) +
          '&per_page=100&page=1'
      ).then(function (r) {
        if (!r.ok || !r.body || !r.body.data) return;
        var items = r.body.data.items || r.body.data.list || [];
        if (!Array.isArray(items)) items = [];
        var map = {};
        for (var j = 0; j < items.length; j++) {
          var it = items[j] || {};
          if (parseInt(it.type, 10) !== TYPE_COLLECT) continue;
          map[String(it.rid)] = parseInt(it.id, 10) || 0;
        }
        for (var k = 0; k < list.length; k++) {
          var node = list[k];
          var rid = String(parseInt(node.getAttribute('data-id'), 10) || 0);
          if (map[rid]) setFavUi(node, true, map[rid]);
        }
      }).catch(function () {
        // 回显已收藏状态失败（断网等）只是少显示一个状态，不打扰访客、不留未处理的 Promise 拒绝。
      });
    });
  }

  document.addEventListener(
    'click',
    function (e) {
      var root = e.target && e.target.closest ? e.target.closest('.mac_ulog') : null;
      if (!root) return;
      var type = parseInt(root.getAttribute('data-type'), 10) || 0;
      if (type !== TYPE_COLLECT) return;
      e.preventDefault();
      e.stopPropagation();
      toggleFav(root);
    },
    true
  );

  function boot() {
    hydrateTopicFavCount();
    syncVisibleFavs();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }
})();
