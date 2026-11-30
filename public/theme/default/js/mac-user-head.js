// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

/**
 * 顶栏会员入口：登录后换头像、挂下拉（PC hover / 移动端点击），VIP 徽标交给 macAvatarVip。
 * 对齐 v10 user-home-stack 的 renderLoggedInChrome / syncHeadUserChrome。
 */
(function (win, doc) {
  'use strict';
  var DEFAULT_ICON = '/theme/default/images/head-nav/用户默认.png'; // i18n-ignore：图片路径
  var DEFAULT_FACE = '/theme/default/images/member/touxiang.png';
  var bound = false;

  function Auth() {
    return win.MacUserAuth || null;
  }

  function isMobile() {
    try {
      return !!(win.matchMedia && win.matchMedia('(max-width: 820px)').matches);
    } catch (e) {
      return (win.innerWidth || 0) <= 820;
    }
  }

  function esc(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function me() {
    var a = Auth();
    if (a && typeof a.getMe === 'function') {
      var m = a.getMe();
      if (m && Number(m.is_login) === 1) return m;
    }
    try {
      if (win.MAC && MAC.User && typeof MAC.User.getAuthMe === 'function') {
        var g = MAC.User.getAuthMe();
        if (g && Number(g.is_login) === 1) return g;
      }
    } catch (e) { /* ignore */ }
    return null;
  }

  function syncMacUserFields(info) {
    win.MAC = win.MAC || {};
    win.MAC.User = win.MAC.User || {};
    if (!info) {
      win.MAC.User.IsLogin = 0;
      win.MAC.User.UserId = '';
      win.MAC.User.UserName = '';
      win.MAC.User.UserNickName = '';
      win.MAC.User.GroupId = '';
      win.MAC.User.GroupName = '';
      win.MAC.User.Portrait = '';
      win.MAC.User.VipExpireTime = 0;
      return;
    }
    win.MAC.User.IsLogin = 1;
    win.MAC.User.UserId = String(info.user_id || info.id || '');
    win.MAC.User.UserName = info.user_name || info.name || '';
    win.MAC.User.UserNickName = info.nick_name || '';
    win.MAC.User.GroupId = String(info.group_id || 0);
    win.MAC.User.GroupName = info.group_name || '';
    win.MAC.User.Portrait = info.user_portrait || info.portrait || '';
    win.MAC.User.VipExpireTime = Number(info.vip_expire_time) || 0;
  }

  function refreshVipBadge(scope) {
    try {
      if (win.tplconfig && tplconfig.macAvatarVip && typeof tplconfig.macAvatarVip.refresh === 'function') {
        tplconfig.macAvatarVip.refresh(scope && win.jQuery ? win.jQuery(scope) : undefined);
      }
    } catch (e) { /* ignore */ }
  }

  function teardown() {
    var boxes = doc.querySelectorAll('.mac_user_box');
    boxes.forEach(function (el) {
      if (el.parentNode) el.parentNode.removeChild(el);
    });
    doc.querySelectorAll('.mac_user_pc_anchor').forEach(function (wrap) {
      while (wrap.firstChild) wrap.parentNode.insertBefore(wrap.firstChild, wrap);
      if (wrap.parentNode) wrap.parentNode.removeChild(wrap);
    });
    doc.querySelectorAll('a.mac_user').forEach(function (a) {
      a.classList.remove('face_pic');
      a.setAttribute('title', _L('string_hy', '会员'));
      a.setAttribute('href', 'javascript:;');
      a.innerHTML =
        '<img class="head-nav-icon" src="' +
        DEFAULT_ICON +
        '" width="52" height="52" alt="" decoding="async">';
    });
    syncMacUserFields(null);
  }

  function portraitOf(info) {
    var p = (info && (info.user_portrait || info.portrait)) || '';
    p = String(p).trim();
    return p || DEFAULT_FACE;
  }

  function displayName(info) {
    return (info && (info.nick_name || info.user_name || info.name)) || _L('string_hy', '会员');
  }

  function groupLabel(info) {
    var gid = Number(info && info.group_id) || 0;
    var name = esc((info && info.group_name) || '');
    if (gid >= 3) {
      return '<i class="iconfont user_vip" aria-hidden="true">&#xe638;</i>' + name;
    }
    return name;
  }

  function buildPanelHtml(info) {
    var name = esc(displayName(info));
    var g = groupLabel(info);
    return (
      '<div class="mac_user_box dropbox user">' +
      '<div class="user_list_box"><div class="user_list">' +
      '<a class="mac_user_n" href="javascript:;">' +
      name +
      '</a>' +
      '<a class="mac_user_g" href="javascript:;">' +
      g +
      '</a>' +
      '<a class="link mac-user-head-link" href="/user/index" data-mac-user-nav="/user/index">' +
      '<i class="iconfont">&#xe62b;</i> <span>' + _L('string_user_center', '个人中心') + '</span></a>' +
      '<a class="link mac-user-head-link" href="/user/favs" data-mac-user-nav="/user/favs">' +
      '<i class="iconfont">&#xe629;</i> <span>' + _L('string_user_fav', '我的收藏') + '</span></a>' +
      '<a class="link mac_user_logout" href="javascript:;">' +
      '<i class="iconfont">&#xe646;</i><span>' + _L('string_user_logout', '退出登录') + '</span></a>' +
      '</div></div></div>'
    );
  }

  function setTriggerAvatar(a, info) {
    var uid = Number(info.user_id || info.id) || 0;
    var pic = esc(portraitOf(info));
    a.classList.add('face_pic');
    a.setAttribute('title', displayName(info));
    a.setAttribute('href', 'javascript:;');
    a.innerHTML =
      '<span class="mac-avatar mac-avatar--nav" data-mac-avatar="1" data-user-id="' +
      uid +
      '">' +
      '<img class="mac-avatar__img face" src="' +
      pic +
      '" alt="' + _L('user_head', '会员头像') + '" decoding="async" onerror="this.onerror=null;this.src=\'' +
      DEFAULT_FACE +
      '\'">' +
      '</span>';
  }

  function parseZ(el) {
    if (!el) return 0;
    try {
      var z = win.getComputedStyle(el).zIndex;
      var n = parseInt(z, 10);
      return isNaN(n) ? 0 : n;
    } catch (e) {
      return 0;
    }
  }

  /** 面板挂在 body 时必须高于 .head_box（默认 --site-head-z-index=100100），否则搜索条会盖住下拉。 */
  function bumpPanelZ(panel) {
    if (!panel) return;
    var floor = 100140;
    var maxZ = floor;
    try {
      var heads = doc.querySelectorAll('#topnav .head_box, .head_box');
      for (var i = 0; i < heads.length; i++) {
        var st = win.getComputedStyle(heads[i]);
        if (st.display === 'none' || st.visibility === 'hidden') continue;
        var hz = parseZ(heads[i]);
        if (hz > maxZ) maxZ = hz;
      }
    } catch (e) { /* ignore */ }
    var next = Math.max(floor, maxZ + 40);
    try {
      panel.style.setProperty('z-index', String(next), 'important');
    } catch (e2) {
      panel.style.zIndex = String(next);
    }
  }

  function clearPanelZ(panel) {
    if (!panel || !panel.style) return;
    try {
      panel.style.removeProperty('z-index');
    } catch (e) { /* ignore */ }
  }

  function positionMobilePanel(anchor, panel) {
    panel.classList.remove('panel-ready');
    panel.classList.add('show');
    bumpPanelZ(panel);
    panel.style.top = '';
    panel.style.left = '';
    panel.style.right = '';
    var gap = 8;
    var vw = win.innerWidth || doc.documentElement.clientWidth;
    var vh = win.innerHeight || doc.documentElement.clientHeight;
    function place() {
      var rect = anchor.getBoundingClientRect();
      var pw = panel.offsetWidth || 160;
      var ph = panel.offsetHeight || 200;
      var top = rect.bottom + gap;
      var left = rect.right - pw;
      if (left < gap) left = gap;
      if (left + pw > vw - gap) left = vw - pw - gap;
      if (top + ph > vh - gap) top = Math.max(gap, rect.top - ph - gap);
      if (top < gap) top = gap;
      panel.style.top = top + 'px';
      panel.style.left = left + 'px';
      panel.style.right = 'auto';
    }
    place();
    win.requestAnimationFrame(function () {
      place();
      bumpPanelZ(panel);
      panel.classList.add('panel-ready');
    });
  }

  function hideMobilePanel() {
    doc.querySelectorAll('body > .mac_user_box.dropbox').forEach(function (p) {
      p.classList.remove('show', 'panel-ready');
      clearPanelZ(p);
    });
  }

  function renderLoggedIn(info) {
    if (!info) {
      teardown();
      return;
    }
    syncMacUserFields(info);
    var triggers = Array.prototype.slice.call(doc.querySelectorAll('a.mac_user'));
    if (!triggers.length) return;

    doc.querySelectorAll('.mac_user_box').forEach(function (el) {
      if (el.parentNode) el.parentNode.removeChild(el);
    });
    doc.querySelectorAll('.mac_user_pc_anchor').forEach(function (wrap) {
      while (wrap.firstChild) wrap.parentNode.insertBefore(wrap.firstChild, wrap);
      if (wrap.parentNode) wrap.parentNode.removeChild(wrap);
    });

    var mobile = isMobile();
    var panelHtml = buildPanelHtml(info);

    triggers.forEach(function (a) {
      setTriggerAvatar(a, info);
    });

    if (mobile) {
      doc.body.insertAdjacentHTML('beforeend', panelHtml);
    } else {
      triggers.forEach(function (a) {
        var li = a.closest('li.top_ico') || a.parentNode;
        if (!li) return;
        var wrap = doc.createElement('div');
        wrap.className = 'mac_user_pc_anchor';
        li.insertBefore(wrap, a);
        wrap.appendChild(a);
        wrap.insertAdjacentHTML('beforeend', panelHtml);
      });
    }

    refreshVipBadge();
  }

  function doLogout(e) {
    if (e) {
      e.preventDefault();
      e.stopPropagation();
    }
    var a = Auth();
    hideMobilePanel();
    var finish = function () {
      if (a) a.clearToken();
      teardown();
      win.location.href = (window.macPath || String)('/');
    };
    if (a && typeof a.apiJson === 'function') {
      a.apiJson('/api/auth/logout', { method: 'POST' }).then(finish).catch(finish);
    } else {
      finish();
    }
  }

  function navigateMember(url) {
    win.location.href = (window.macPath || String)(url);
  }

  function bindOnce() {
    if (bound) return;
    bound = true;

    doc.addEventListener(
      'click',
      function (e) {
        var t = e.target;
        if (!t || !t.closest) return;

        var logout = t.closest('.mac_user_logout');
        if (logout) {
          doLogout(e);
          return;
        }

        var nav = t.closest('a.mac-user-head-link[data-mac-user-nav]');
        if (nav) {
          e.preventDefault();
          hideMobilePanel();
          navigateMember(nav.getAttribute('data-mac-user-nav') || '/user/index');
          return;
        }

        var trigger = t.closest('a.mac_user');
        if (trigger && me()) {
          if (!isMobile()) {
            // PC：靠 li:hover 展示下拉，阻止整页跳转即可
            e.preventDefault();
            return;
          }
          e.preventDefault();
          e.stopPropagation();
          var panel = doc.querySelector('body > .mac_user_box.dropbox');
          if (!panel) {
            renderLoggedIn(me());
            panel = doc.querySelector('body > .mac_user_box.dropbox');
          }
          if (!panel) return;
          if (panel.classList.contains('show')) {
            hideMobilePanel();
          } else {
            positionMobilePanel(trigger, panel);
          }
          return;
        }

        if (isMobile()) {
          var panelOpen = doc.querySelector('body > .mac_user_box.dropbox.show');
          if (panelOpen && !t.closest('.mac_user_box') && !t.closest('a.mac_user')) {
            hideMobilePanel();
          }
        }
      },
      false
    );

    win.addEventListener('resize', function () {
      hideMobilePanel();
      var info = me();
      if (info) renderLoggedIn(info);
      else teardown();
    });
  }

  function apply() {
    bindOnce();
    var info = me();
    if (info) renderLoggedIn(info);
    else teardown();
  }

  doc.addEventListener('mac:auth-me-ready', function () {
    apply();
  });

  if (doc.readyState === 'loading') {
    doc.addEventListener('DOMContentLoaded', apply);
  } else {
    apply();
  }
})(window, document);
