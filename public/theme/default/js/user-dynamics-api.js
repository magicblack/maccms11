// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

(function () {
  'use strict';
  var Auth = window.MacUserAuth;
  if (!Auth) return;

  var AVATAR_FALLBACK = '/theme/default/images/member/touxiang.png';
  var TYPE_TEXT = {
    fav: _L('string_fav', '收藏'),
    comment: _L('manga_comment', '评论'),
    reply: _L('string_pinglun_huifu', '回复'),
    follow: _L('notify_type_follow', '关注'),
    share: _L('string_vod_share', '分享'),
    danmaku: _L('ui_a1728ac04a', '弹幕'),
    chat: _L('ui_c0abbfb414', '聊天'),
  };
  var MID_LABEL = {
    1: _L('ui_f3b2dbff60', '影片'),
    2: _L('ui_c75625dccf', '文章'),
    3: _L('string_topic', '专题'),
    8: _L('ui_696204cd45', '演员'),
    9: _L('string_role', '角色'),
    11: _L('ui_beb6c0bd8a', '网站'),
    12: _L('ui_fe14807693', '漫画'),
  };

  function toast(msg) {
    if (window.MAC && typeof MAC.alert === 'function') {
      MAC.alert(msg);
    }
  }

  function esc(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function contentUrl(mid, rid) {
    mid = parseInt(mid, 10) || 0;
    rid = parseInt(rid, 10) || 0;
    if (rid < 1) return '';
    if (mid === 1) return '/vod/' + rid + '.html';
    if (mid === 2) return '/art/' + rid + '.html';
    if (mid === 12) return '/manga/' + rid + '.html';
    return '';
  }

  function bodyText(it) {
    var text = String(it.text || it.content || it.last_message || '').trim();
    if (text) return text;
    var type = String(it.type || '');
    var mid = parseInt(it.mid, 10) || 0;
    if (type === 'fav') return _L('js_dyn_fav', '收藏了{what}', {what: MID_LABEL[mid] || _L('ui_2d711b09bd', '内容')});
    if (type === 'follow') return _L('ui_d35c4637ef', '关注了用户');
    if (type === 'share') return _L('js_dyn_share', '分享了{what}', {what: MID_LABEL[mid] || _L('ui_2d711b09bd', '内容')});
    return '';
  }

  function typeLabel(it) {
    return TYPE_TEXT[it.type] || it.type || '';
  }

  var _meName = '';
  var _meId = 0;
  function rememberMe(me) {
    if (!me) return;
    _meId = parseInt(me.id || me.user_id || 0, 10) || 0;
    _meName = String(me.nick_name || me.name || '').trim();
  }
  function authorName(it, mine) {
    if (mine) return _meName || _L('js_1681525453', '我');
    if (it.user_name || it.nick_name || it.name) {
      return it.user_name || it.nick_name || it.name;
    }
    var uid = parseInt(it.user_id, 10) || 0;
    if (_meId && uid === _meId) return _meName || _L('js_1681525453', '我');
    return uid ? _L('js_user_n', '用户{n}', {n: uid}) : _L('js_1fd02a90c3', '用户');
  }

  function avatarUrl(it) {
    var p = it.user_portrait || it.portrait || '';
    return p ? p : AVATAR_FALLBACK;
  }

  function listHost() {
    return document.querySelector('[data-mac-user-dynamics], [data-social-list], .mac-social__list');
  }

  function setActiveView(view) {
    document.querySelectorAll('[data-social-view]').forEach(function (btn) {
      var on = btn.getAttribute('data-social-view') === view;
      btn.classList.toggle('is-active', on);
      if (on) btn.setAttribute('aria-current', 'page');
      else btn.removeAttribute('aria-current');
    });
  }

  function setSubActive(sub) {
    document.querySelectorAll('[data-social-subview]').forEach(function (el) {
      el.classList.toggle('is-active', el === sub);
    });
  }

  function renderDynamics(items, emptyText, mine) {
    var host = listHost();
    if (!host) return;
    var emptyEl = document.querySelector('[data-social-empty]');
    var pager = document.querySelector('.mac-social__pager');
    if (!items.length) {
      host.innerHTML = '';
      if (emptyEl) {
        emptyEl.hidden = false;
        var t = emptyEl.querySelector('[data-social-empty-title]');
        if (t) t.textContent = emptyText || _L('social_empty', '暂无内容');
      }
      if (pager) pager.hidden = true;
      return;
    }
    if (emptyEl) emptyEl.hidden = true;
    if (pager) {
      pager.hidden = false;
      var label = pager.querySelector('[data-social-page-label]');
      if (label) label.textContent = _L('js_loaded_n', '已加载 {n} 条', {n: items.length});
    }
    host.innerHTML = items
      .map(function (it) {
        var uid = it.user_id || 0;
        var name = authorName(it, !!mine);
        var text = bodyText(it);
        var link = contentUrl(it.mid, it.rid);
        var type = typeLabel(it);
        return (
          '<li class="mac-social__item mac-moments__item" data-id="' +
          esc(it.id || '') +
          '" data-user-id="' +
          esc(uid) +
          '" data-type="' +
          esc(it.type || '') +
          '">' +
          '<button type="button" class="mac-social__profile-trigger mac-social__avatar mac-moments__avatar" data-user-card="' +
          esc(uid) +
          '" data-user-name="' +
          esc(name) +
          '"><img src="' +
          esc(avatarUrl(it)) +
          '" alt="' +
          esc(name) +
          '" loading="lazy" decoding="async"></button>' +
          '<article class="mac-social__body mac-moments__body">' +
          '<header class="mac-moments__header"><button type="button" class="mac-social__profile-trigger mac-social__name mac-moments__name" data-user-card="' +
          esc(uid) +
          '" data-user-name="' +
          esc(name) +
          '">' +
          esc(name) +
          '</button></header>' +
          (text ? '<div class="mac-social__text mac-moments__text">' + esc(text) + '</div>' : '') +
          (link
            ? '<a class="mac-moments__content-link" href="' +
              esc(link) +
              '">' + _L('ui_74ddc94281', '查看内容') + ' <span aria-hidden="true">›</span></a>'
            : '') +
          '<footer class="mac-moments__footer"><time>' +
          esc(it.created_at || '') +
          '</time><span>' +
          esc(type) +
          '</span></footer></article></li>'
        );
      })
      .join('');
  }

  // ：人员行带关注/取关与私信按钮（v10 `user-social.js` 的关注、粉丝视图）。
  function renderPeople(items, emptyText, isFollowingList) {
    var host = listHost();
    if (!host) return;
    hideConversation();
    if (!items.length) {
      host.innerHTML = '<li class="empty-state">' + esc(emptyText) + '</li>';
      return;
    }
    host.innerHTML = items
      .map(function (it) {
        var uid = it.follow_uid || it.user_id || it.id || 0;
        var name = it.follow_user_name || it.user_name || it.nick_name || it.name || _L('js_user_n', '用户{n}', {n: uid});
        var following = isFollowingList || !!it.mutual;
        return (
          '<li class="mac-social__item mac-social__person" data-user-id="' +
          esc(uid) +
          '"><strong class="mac-social__name">' +
          esc(name) +
          '</strong>' +
          '<span class="mac-social__person-actions">' +
          (following
            ? '<button type="button" data-social-unfollow="' + esc(uid) + '">' + _L('js_92bdc8b15d', '取消关注') + '</button>'
            : '<button type="button" data-social-follow="' + esc(uid) + '">' + _L('notify_type_follow', '关注') + '</button>') +
          '<button type="button" data-social-pm="' + esc(uid) + '" data-user-name="' + esc(name) + '">' + _L('notify_type_pm', '私信') + '</button>' +
          '</span></li>'
        );
      })
      .join('');
  }

  function renderMessages(items, emptyText) {
    var host = listHost();
    if (!host) return;
    if (!items.length) {
      host.innerHTML = '<li class="empty-state">' + esc(emptyText) + '</li>';
      return;
    }
    host.innerHTML = items
      .map(function (it) {
        var peer = it.peer_id || it.peer_uid || 0;
        // ：data-user-name 只放真名；先显示「用户N」占位，真名由下面 peerName() 补齐。占位不能写进 data-user-name，
        // 否则 openConversation() 以为已有名字、不再补，会话标题永远是「用户N」。
        var real = it.peer_name || it.nick_name || it.name || '';
        var name = real || _L('js_user_n', '用户{n}', {n: peer});
        var sub = it.last_content || it.last_message || '';
        return (
          '<li class="mac-social__item" role="button" tabindex="0" data-social-pm="' +
          esc(peer) +
          '" data-user-name="' +
          esc(real) +
          '"><strong class="mac-social__name" data-peer-name="' +
          esc(peer) +
          '">' +
          esc(name) +
          '</strong>' +
          (it.unread_count ? '<span class="mac-social-unread">' + esc(it.unread_count) + '</span>' : '') +
          '<p class="mac-social__text">' +
          esc(sub) +
          '</p></li>'
        );
      })
      .join('');
    // 会话列表接口只给 peer_id，昵称按需补（公开资料端点）。
    items.forEach(function (it) {
      var peer = it.peer_id || it.peer_uid || 0;
      if (!peer || it.peer_name) return;
      peerName(peer).then(function (name) {
        var el = host.querySelector('[data-peer-name="' + peer + '"]');
        if (el && name) el.textContent = name;
        var li = host.querySelector('[data-social-pm="' + peer + '"]');
        if (li && name) li.setAttribute('data-user-name', name);
      });
    });
  }

  var _names = {};
  function peerName(uid) {
    if (_names[uid]) return Promise.resolve(_names[uid]);
    return Auth.apiJson('/api/users/' + encodeURIComponent(uid)).then(function (r) {
      var d = r.ok && r.body && r.body.data ? r.body.data : {};
      // ：`GET /api/users/{id}` 返回 `display_name`（昵称非空用昵称，否则用户名），没有 nick_name/name
      var name = d.display_name || d.nick_name || d.name || '';
      if (name) _names[uid] = name;
      return name;
    }).catch(function () { return ''; });
  }

  function conversationBox() {
    return document.querySelector('[data-social-conversation]');
  }

  // 会话打开时只显示会话（v10 `conversation` 视图），列表、分页、空态与子页签一并收起；关闭时还原。
  function toggleListArea(show) {
    ['[data-social-content]', '[data-social-subtabs]'].forEach(function (sel) {
      var el = document.querySelector(sel);
      if (el) el.style.display = show ? '' : 'none';
    });
  }

  function hideConversation() {
    var box = conversationBox();
    if (box) box.hidden = true;
    toggleListArea(true);
  }

  var _peer = 0;
  function renderChat(items) {
    var box = conversationBox();
    var host = box ? box.querySelector('[data-social-messages]') : null;
    if (!host) return;
    host.innerHTML = items.length
      ? items.map(function (m) {
          return '<div class="mac-social__msg' + (m.mine ? ' is-mine' : '') + '" data-pm-id="' + esc(m.id) + '"><p>' +
            esc(m.content) + '</p><time>' + esc(m.created_at || '') + '</time></div>';
        }).join('')
      : '<p class="empty-state">' + _L('notify_empty', '暂无消息') + '</p>';
    host.scrollTop = host.scrollHeight;
  }

  function loadChat(peer) {
    return Auth.apiJson('/api/pm/conversations/' + encodeURIComponent(peer) + '/messages?page=1&per_page=50').then(function (r) {
      var items = r.ok && r.body && r.body.data ? r.body.data.items || [] : [];
      renderChat(items.slice().reverse());
      Auth.apiJson('/api/pm/conversations/' + encodeURIComponent(peer) + '/read', { method: 'POST' }).catch(function () {});
    });
  }

  function openConversation(peer, name) {
    peer = parseInt(peer, 10) || 0;
    if (peer < 1) return;
    _peer = peer;
    setActiveView('messages');
    syncUrl('conversation', peer);
    var box = conversationBox();
    if (!box) return;
    box.hidden = false;
    toggleListArea(false);
    var label = box.querySelector('[data-social-peer-name]');
    if (label) label.textContent = name || _L('js_user_n', '用户{n}', {n: peer});
    if (!name) peerName(peer).then(function (n) { if (n && label) label.textContent = n; });
    loadChat(peer).catch(function () { toast(_L('js_866b795eae', '加载失败')); });
  }

  function sendMessage() {
    var box = conversationBox();
    var input = box ? box.querySelector('[data-social-message-input]') : null;
    if (!input || !_peer) return;
    var content = String(input.value || '').trim();
    if (!content) { toast(_L('js_fc901a19ba', '请输入私信内容')); return; }
    Auth.apiJson('/api/pm/messages', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ to_uid: _peer, content: content })
    }).then(function (r) {
      if (r.ok && r.body && r.body.status === 'ok') {
        input.value = '';
        return loadChat(_peer);
      }
      toast((r.body && r.body.message) || _L('js_9ca6a3440e', '发送失败'));
    }).catch(function () { toast(_L('js_44ed625b19', '网络异常')); });
  }

  // ：取消关注（DELETE /api/follow/{id}）按契约返回 204 无响应体，apiJson() 得到 body = null。
  // 2xx 即成功；有 JSON 体且 status 不是 ok 时才按失败处理。
  function actionOk(r) {
    return !!(r && r.ok) && !(r.body && r.body.status !== 'ok');
  }

  function syncUrl(view, peer) {
    try {
      var u = new URL(window.location.href);
      u.searchParams.delete('view');
      u.searchParams.delete('peer_uid');
      if (view && view !== 'dynamics') u.searchParams.set('view', view);
      if (view === 'conversation' && peer) u.searchParams.set('peer_uid', String(peer));
      history.replaceState(null, '', u.pathname + u.search);
    } catch (e) {}
  }

  function loadDynamics(followingOnly) {
    var url = followingOnly ? '/api/feed/following?limit=20' : '/api/feed/me?limit=20';
    var mine = !followingOnly;
    return Auth.apiJson(url).then(function (r) {
      var items =
        r.ok && r.body && r.body.data
          ? r.body.data.items || r.body.data.list || (Array.isArray(r.body.data) ? r.body.data : [])
          : [];
      renderDynamics(items, _L('js_8c4ea6f6c7', '暂无动态'), mine);
    });
  }

  function loadFollowing() {
    return Auth.apiJson('/api/follow/following?page=1&per_page=50').then(function (r) {
      var items =
        r.ok && r.body && r.body.data ? r.body.data.items || r.body.data.list || [] : [];
      renderPeople(items, _L('js_0e7a8cdb04', '暂无关注'), true);
    });
  }

  function loadFans() {
    return Auth.apiJson('/api/follow/followers?page=1&per_page=50').then(function (r) {
      var items =
        r.ok && r.body && r.body.data ? r.body.data.items || r.body.data.list || [] : [];
      renderPeople(items, _L('js_98779a112e', '暂无粉丝'), false);
    });
  }

  function loadMessages() {
    return Auth.apiJson('/api/pm/conversations?page=1&per_page=50').then(function (r) {
      var items =
        r.ok && r.body && r.body.data ? r.body.data.items || r.body.data.list || [] : [];
      renderMessages(items, _L('js_24b9295954', '暂无会话'));
      var drawer = document.querySelector('.mac-social__conversation');
      if (drawer) drawer.hidden = true;
    });
  }

  function ensureMe() {
    if (_meName || _meId) return Promise.resolve();
    if (typeof Auth.me === 'function') {
      return Auth.me()
        .then(function (me) {
          rememberMe(me);
        })
        .catch(function () {});
    }
    return Auth.apiJson('/api/auth/me').then(function (r) {
      if (r.ok && r.body && r.body.data) rememberMe(r.body.data);
    }).catch(function () {});
  }

  function init() {
    var root = document.querySelector('.mac-social[data-page="dynamics"], .page-user-social .mac-social');
    if (!root) return;

    ensureMe();

    function showView(view) {
      setActiveView(view);
      syncUrl(view);
      hideConversation();
      var kicker = root.querySelector('[data-social-section-kicker]');
      var title = root.querySelector('[data-social-section-title]');
      var subtabs = root.querySelector('[data-social-subtabs]');
      if (view === 'following' || view === 'fans') {
        if (kicker) kicker.textContent = _L('social_relationships', '关系');
        if (title) title.textContent = view === 'fans' ? _L('social_fans', '我的粉丝') : _L('social_following', '我的关注');
        if (subtabs) subtabs.hidden = true;
        (view === 'fans' ? loadFans() : loadFollowing()).catch(function () {
          toast(_L('js_866b795eae', '加载失败'));
        });
      } else if (view === 'messages') {
        if (kicker) kicker.textContent = _L('notify_type_pm', '私信');
        if (title) title.textContent = _L('ui_f812099222', '最近会话');
        if (subtabs) subtabs.hidden = true;
        loadMessages().catch(function () {
          toast(_L('js_866b795eae', '加载失败'));
        });
      } else {
        if (kicker) kicker.textContent = _L('social_circle', '我的圈子');
        if (title) title.textContent = view === 'dynamics' ? _L('social_friend_dynamics', '好友动态') : _L('social_my_dynamics', '我的动态');
        if (subtabs) subtabs.hidden = false;
        ensureMe().then(function () {
          return loadDynamics(view === 'dynamics');
        }).catch(function () {
          toast(_L('js_866b795eae', '加载失败'));
        });
      }
    }

    document.addEventListener('click', function (e) {
      var btn = e.target && e.target.closest ? e.target.closest('[data-social-view]') : null;
      if (!btn || !root.contains(btn)) return;
      e.preventDefault();
      if (!Auth.getToken()) {
        window.location.href = (window.macPath || String)('/user/login');
        return;
      }
      var view = btn.getAttribute('data-social-view');
      showView(view === 'dynamics' ? 'my_dynamics' : view);
      if (view === 'dynamics') setActiveView('dynamics');
    });

    document.addEventListener('click', function (e) {
      var t = e.target && e.target.closest ? e.target : null;
      if (!t || !root.contains(t)) return;
      var pm = t.closest('[data-social-pm]');
      var fo = t.closest('[data-social-follow]');
      var un = t.closest('[data-social-unfollow]');
      if (t.closest('[data-social-send]')) { e.preventDefault(); sendMessage(); return; }
      if (t.closest('[data-social-chat-back]')) { e.preventDefault(); showView('messages'); return; }
      if (fo || un) {
        e.preventDefault();
        var uid = (fo || un).getAttribute(fo ? 'data-social-follow' : 'data-social-unfollow');
        Auth.apiJson('/api/follow/' + encodeURIComponent(uid), { method: fo ? 'POST' : 'DELETE' }).then(function (r) {
          if (!actionOk(r)) { toast((r.body && r.body.message) || _L('string_mac_status_fail_generic', '操作失败')); return; }
          var cur = document.querySelector('[data-social-view].is-active');
          showView(cur ? cur.getAttribute('data-social-view') : 'following');
        }).catch(function () { toast(_L('js_44ed625b19', '网络异常')); });
        return;
      }
      if (pm) {
        e.preventDefault();
        openConversation(pm.getAttribute('data-social-pm'), pm.getAttribute('data-user-name') || '');
      }
    });

    document.addEventListener('click', function (e) {
      var sub = e.target && e.target.closest ? e.target.closest('[data-social-subview]') : null;
      if (!sub || !root.contains(sub)) return;
      e.preventDefault();
      setSubActive(sub);
      var v = sub.getAttribute('data-social-subview');
      var title = root.querySelector('[data-social-section-title]');
      if (title) title.textContent = v === 'dynamics' ? _L('social_friend_dynamics', '好友动态') : _L('social_my_dynamics', '我的动态');
      ensureMe().then(function () {
        return loadDynamics(v === 'dynamics');
      }).catch(function () {
        toast(_L('js_866b795eae', '加载失败'));
      });
    });

    // 深链：`?view=dynamics|my_dynamics|following|fans|messages`，`?view=conversation&peer_uid=`（`view=pm` 同义）。
    try {
      var q = new URL(window.location.href).searchParams;
      var view = q.get('view') || '';
      var peer = parseInt(q.get('peer_uid') || '0', 10) || 0;
      if ((view === 'conversation' || view === 'pm') && peer > 0) {
        openConversation(peer, '');
      } else if (['dynamics', 'my_dynamics', 'following', 'fans', 'messages'].indexOf(view) !== -1) {
        showView(view);
        if (view === 'dynamics' || view === 'my_dynamics') setActiveView('dynamics');
      }
    } catch (e3) {}
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
