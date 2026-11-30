// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

(function (window) {
  'use strict';
  var TOKEN_KEY = 'mac_user_token';
  var ME_KEY = 'mac_user_me';
  var COOKIE_DAYS = 30;
  var GUEST_USER_PATH = /^\/user\/(login|ajax_login|reg|findpass)(\/|\?|#|$)/i;
  var INVITE_STORE_KEY = 'mac_invite_code';

  function cookieSet(name, value, days) {
    var maxAge = Math.max(0, Math.floor(Number(days) * 86400));
    var parts = [
      name + '=' + encodeURIComponent(value || ''),
      'path=/',
      'max-age=' + maxAge,
      'SameSite=Lax'
    ];
    if (window.location && window.location.protocol === 'https:') {
      parts.push('Secure');
    }
    document.cookie = parts.join(';');
  }

  function cookieGet(name) {
    var m = document.cookie.match(new RegExp('(?:^|; )' + name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '=([^;]*)'));
    return m ? decodeURIComponent(m[1]) : '';
  }

  function getToken() {
    var fromCookie = cookieGet(TOKEN_KEY);
    try {
      var ls = window.localStorage ? localStorage.getItem(TOKEN_KEY) : '';
      if (fromCookie) {
        if (ls !== fromCookie) {
          try {
            if (window.localStorage) localStorage.setItem(TOKEN_KEY, fromCookie);
          } catch (e) {  }
        }
        return fromCookie;
      }
      if (ls) return ls;
    } catch (e) {  }
    return '';
  }

  /** 会员页 SSR 已登录时，把 `mac_user_token` Cookie 同步进内存态（供 PB 面板调 v11 API）。 */
  function bootstrapPageBearer() {
    var t = getToken();
    if (t) {
      syncMacUser();
    }
    return !!t;
  }

  function pageUserIdPositive() {
    try {
      return parseInt(window.maccms && window.maccms.userId, 10) > 0;
    } catch (e) {
      return false;
    }
  }

  /**
   * 把 v11 `/api/auth/me`（及 SSR `user`）归一成侧栏/头像脚本仍在读的 v10 形：
   * is_login / user_id / user_name / group_id / group_name / user_portrait / vip_expire_time。
   */
  function normalizeMe(raw) {
    if (!raw || typeof raw !== 'object') return null;
    var id = raw.user_id != null ? raw.user_id : raw.id;
    if (id == null || id === '' || Number(id) <= 0) {
      if (Number(raw.is_login) === 1) return raw;
      return null;
    }
    var pg = raw.primary_group && typeof raw.primary_group === 'object' ? raw.primary_group : {};
    var groupId = raw.group_id != null ? Number(raw.group_id) : Number(pg.id || 0);
    var groupName = raw.group_name || pg.name || '';
    var vipEndAt = raw.vip_end_at != null ? raw.vip_end_at : null;
    var vipTs = raw.vip_expire_time != null ? Number(raw.vip_expire_time) : 0;
    if ((!vipTs || isNaN(vipTs)) && vipEndAt) {
      var parsed = Date.parse(String(vipEndAt).replace(/-/g, '/'));
      if (!isNaN(parsed)) vipTs = Math.floor(parsed / 1000);
    }
    var portrait = raw.user_portrait || raw.portrait || '';
    return {
      is_login: 1,
      user_id: Number(id),
      id: Number(id),
      user_name: raw.user_name || raw.name || '',
      name: raw.name || raw.user_name || '',
      nick_name: raw.nick_name || '',
      email: raw.email || '',
      phone: raw.phone || '',
      group_id: groupId,
      group_name: groupName,
      primary_group: raw.primary_group || { id: groupId, name: groupName },
      groups: Array.isArray(raw.groups) ? raw.groups : [],
      points: Number(raw.points != null ? raw.points : 0),
      user_portrait: portrait,
      portrait: portrait,
      portrait_thumb: raw.portrait_thumb || portrait,
      vip_end_at: vipEndAt,
      vip_expire_time: vipTs || 0,
      invite_code: raw.invite_code || ''
    };
  }

  function setToken(token, expiresIn) {
    token = String(token || '').trim();
    if (!token) {
      clearToken();
      return;
    }
    try {
      if (window.localStorage) localStorage.setItem(TOKEN_KEY, token);
    } catch (e) {  }
    var days = expiresIn > 0 ? expiresIn / 86400 : COOKIE_DAYS;
    cookieSet(TOKEN_KEY, token, days);
    syncMacUser();
  }

  function clearToken() {
    try {
      if (window.localStorage) {
        localStorage.removeItem(TOKEN_KEY);
        localStorage.removeItem(ME_KEY);
      }
    } catch (e) {  }
    cookieSet(TOKEN_KEY, '', 0);
    syncMacUser();
  }

  function getMeCache() {
    try {
      var raw = window.localStorage ? localStorage.getItem(ME_KEY) : '';
      return raw ? normalizeMe(JSON.parse(raw)) : null;
    } catch (e) {
      return null;
    }
  }

  function setMeCache(me) {
    var norm = normalizeMe(me);
    try {
      if (window.localStorage) {
        if (norm) localStorage.setItem(ME_KEY, JSON.stringify(norm));
        else localStorage.removeItem(ME_KEY);
      }
    } catch (e) {  }
    syncMacUser();
    return norm;
  }

  function seedFromSsr() {
    var el = document.getElementById('mac-ssr-user-me');
    if (!el) return;
    try {
      var raw = JSON.parse(el.textContent || '');
      if (raw && (raw.id || raw.user_id)) setMeCache(raw);
    } catch (e) {  }
  }

  function normalizeUserUrl(url, fallback) {
    var u = String(url || fallback || '').trim();
    if (!u) return fallback || '/user/login';
    u = u.replace(/\.html\b/i, '');
    return u || fallback || '/user/login';
  }

  function pathOnly(url) {
    try {
      var a = document.createElement('a');
      a.href = url;
      return (a.pathname || '').replace(/\.html\b/i, '') || '/';
    } catch (e) {
      return String(url || '').split('?')[0].split('#')[0] || '/';
    }
  }

  function isGuestUserPath(url) {
    return GUEST_USER_PATH.test(pathOnly(url));
  }

  function isLoginUrl(url) {
    return /\/user\/login(\/|$)/i.test(pathOnly(url || ''));
  }

  function captureInviteCodeFromUrl() {
    try {
      var code = new URLSearchParams(window.location.search).get('invite_code');
      if (code) sessionStorage.setItem(INVITE_STORE_KEY, code);
    } catch (e) {}
  }

  function syncMacUser() {
    window.MAC = window.MAC || {};
    var token = getToken();
    var me = getMeCache() || {};
    window.MAC.User = window.MAC.User || {};
    window.MAC.User.IsLogin = token ? 1 : 0;
    window.MAC.User.Token = token;
    window.MAC.User.getAuthMe = function () {
      var cached = getMeCache();
      if (cached) return cached;
      if (token) return { is_login: 1 };
      return null;
    };
    window.MAC.User.openLoginOrNavigate = function (url) {
      if (!token && isLoginUrl(url)) {
        window.MAC.User.Login();
        return;
      }
      window.location.href = (window.macPath || String)(normalizeUserUrl(url, token ? '/user/index' : '/user/login'));
    };
    window.MAC.User.Login = function () {
      if (getToken()) {
        window.location.href = (window.macPath || String)('/user/index');
        return;
      }
      if (window.MAC.Pop && typeof window.MAC.Pop.Show === 'function') {
        window.MAC.Pop.Show(460, 560, _L('user_btn_dl', '登录'), '/user/ajax_login', function () {
          var pop = document.querySelector('.mac_pop');
          var bg = document.querySelector('.mac_pop_bg');
          if (pop) {
            pop.classList.add('mac_pop_login');
            pop.classList.remove('mac_pop--html');
          }
          if (bg) bg.classList.add('mac_pop_bg_login');
        });
        return;
      }
      window.location.href = (window.macPath || String)('/user/login');
    };
    if (me && me.id) {
      window.MAC.User.UserId = me.id;
      window.MAC.User.Portrait = me.user_portrait || me.portrait || '';
    }
    try {
      document.dispatchEvent(new CustomEvent('mac:auth-me-ready', {
        detail: { is_login: token ? 1 : 0, me: me }
      }));
    } catch (e) {  }
  }

  function apiFetch(url, options) {
    options = options || {};
    var headers = Object.assign({}, options.headers || {});
    var token = getToken();
    if (token && !headers.Authorization && !headers.authorization) {
      headers.Authorization = 'Bearer ' + token;
    }
    if (!headers.Accept) headers.Accept = 'application/json';
    options.headers = headers;
    options.credentials = options.credentials || 'same-origin';
    return window.fetch(url, options).then(function (res) {
      if (res.status === 401) {
        clearToken();
      }
      return res;
    });
  }

  function apiJson(url, options) {
    return apiFetch(url, options).then(function (res) {
      return res.json().catch(function () { return null; }).then(function (body) {
        return { ok: res.ok, status: res.status, body: body, headers: res.headers };
      });
    });
  }

  function refreshMe() {
    if (!getToken()) return Promise.resolve(null);
    return apiJson('/api/auth/me').then(function (r) {
      if (r.ok && r.body && r.body.status === 'ok' && r.body.data) {
        return setMeCache(r.body.data);
      }
      return null;
    }).catch(function () { return null; });
  }

  function saveLoginResult(data) {
    if (!data || !data.token) return Promise.resolve(null);
    setToken(data.token, data.expires_in);
    if (data.user) {
      setMeCache(data.user);
      return Promise.resolve(getMeCache());
    }
    return refreshMe();
  }

  function bindHeaderAuthClicks() {
    if (bindHeaderAuthClicks._done) return;
    bindHeaderAuthClicks._done = true;
    document.addEventListener('click', function (e) {
      if (e.defaultPrevented) return;
      if (e.button !== 0) return;
      if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
      var t = e.target;
      if (!t || !t.closest) return;

      // 这两个入口的 href 是 javascript:;（模板既状），跳转只能由脚本给。
      var plays = t.closest('a.mac_head_plays');
      if (plays) {
        e.preventDefault();
        // ：游客也进观看记录页（v10 `guestAllowedGetActions` 含 `plays`，游客看本机记录）
        window.location.href = (window.macPath || String)('/user/plays');
        return;
      }

      var user = t.closest('a.mac_user, a.user_login');
      if (user) {
        // 已登录交给 mac-user-head 弹下拉，不整页跳个人中心。
        if (getToken()) return;
        e.preventDefault();
        window.MAC.User.Login();
        return;
      }
    }, true);
  }

  window.MacUserAuth = {
    TOKEN_KEY: TOKEN_KEY,
    getToken: getToken,
    bootstrapPageBearer: bootstrapPageBearer,
    setToken: setToken,
    clearToken: clearToken,
    apiFetch: apiFetch,
    apiJson: apiJson,
    refreshMe: refreshMe,
    saveLoginResult: saveLoginResult,
    normalizeMe: normalizeMe,
    getMe: getMeCache
  };

  seedFromSsr();
  captureInviteCodeFromUrl();
  if (pageUserIdPositive()) {
    bootstrapPageBearer();
  }
  syncMacUser();
  bindHeaderAuthClicks();
  if (getToken()) {
    refreshMe();
  }
})(window);
