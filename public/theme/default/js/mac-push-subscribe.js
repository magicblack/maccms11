/**
 * -H：window.MacPushSubscribe
 * 供 site-card-modal.js 在 PWA 安装后提示开启 Web Push。
 * 契约：GET /api/push/vapid；POST/DELETE /api/push/subscribe（JSON）。
 */
(function (root) {
  'use strict';

  var DISMISS_KEY = 'mac_push_prompt_dismissed';
  var DISMISS_TTL_MS = 7 * 24 * 60 * 60 * 1000;
  var TOKEN_KEY = 'mac_user_token';
  var SW_URL = '/pwa/sw.js';

  function isSecureContextLocal() {
    try {
      if (window.isSecureContext) return true;
    } catch (e0) {}
    var host = '';
    try {
      host = window.location.hostname || '';
    } catch (e1) {}
    return host === 'localhost' || host === '127.0.0.1';
  }

  function isSupported() {
    return (
      isSecureContextLocal() &&
      'serviceWorker' in navigator &&
      'PushManager' in window &&
      'Notification' in window
    );
  }

  function getPermissionState() {
    try {
      return Notification.permission || 'default';
    } catch (e0) {
      return 'denied';
    }
  }

  function getAuthToken() {
    try {
      if (window.localStorage) {
        var ls = localStorage.getItem(TOKEN_KEY);
        if (ls) return ls;
      }
    } catch (e0) {}
    try {
      var m = document.cookie.match(/(?:^|;\s*)mac_user_token=([^;]*)/);
      return m ? decodeURIComponent(m[1]) : '';
    } catch (e1) {
      return '';
    }
  }

  function urlBase64ToUint8Array(base64String) {
    var padding = '='.repeat((4 - (base64String.length % 4)) % 4);
    var base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
    var raw = window.atob(base64);
    var out = new Uint8Array(raw.length);
    for (var i = 0; i < raw.length; ++i) {
      out[i] = raw.charCodeAt(i);
    }
    return out;
  }

  function ensureServiceWorker() {
    if (!('serviceWorker' in navigator)) {
      return Promise.reject(new Error('SW unsupported'));
    }
    return navigator.serviceWorker.getRegistration().then(function (reg) {
      if (reg) return reg;
      return navigator.serviceWorker.register(SW_URL, { scope: '/' });
    });
  }

  function apiFetch(url, options) {
    options = options || {};
    var headers = Object.assign(
      {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
      },
      options.headers || {}
    );
    var token = getAuthToken();
    if (token && !headers.Authorization && !headers.authorization) {
      headers.Authorization = 'Bearer ' + token;
    }
    options.headers = headers;
    options.credentials = options.credentials || 'same-origin';
    return fetch(url, options);
  }

  function fetchVapidPublic() {
    return apiFetch('/api/push/vapid', { method: 'GET' })
      .then(function (res) {
        return res.json().catch(function () {
          return null;
        });
      })
      .then(function (body) {
        if (
          body &&
          body.status === 'ok' &&
          body.data &&
          Number(body.data.enabled) === 1 &&
          body.data.vapid_public
        ) {
          return String(body.data.vapid_public);
        }
        return null;
      });
  }

  function isSubscribed() {
    if (!isSupported()) return Promise.resolve(false);
    return ensureServiceWorker()
      .then(function (reg) {
        return reg.pushManager.getSubscription();
      })
      .then(function (sub) {
        return !!sub;
      })
      .catch(function () {
        return false;
      });
  }

  function subscribe() {
    if (!isSupported()) {
      return Promise.reject(new Error('Push unsupported'));
    }
    return ensureServiceWorker().then(function (reg) {
      return fetchVapidPublic().then(function (vapid) {
        if (!vapid) throw new Error('Push disabled or no VAPID key');
        return Notification.requestPermission().then(function (perm) {
          if (perm !== 'granted') throw new Error('Permission denied');
          return reg.pushManager.subscribe({
            userVisibleOnly: true,
            applicationServerKey: urlBase64ToUint8Array(vapid),
          });
        });
      });
    }).then(function (sub) {
      var json = sub.toJSON();
      var payload = {
        endpoint: json.endpoint || '',
        p256dh: json.keys && json.keys.p256dh ? json.keys.p256dh : '',
        auth: json.keys && json.keys.auth ? json.keys.auth : '',
      };
      return apiFetch('/api/push/subscribe', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload),
      }).then(function (res) {
        if (res.status === 204 || res.ok) return { ok: true };
        return res
          .json()
          .catch(function () {
            return null;
          })
          .then(function (body) {
            // ：服务端 message（已按页面语言出）放进 userMessage 给提示用；`error` 是错误码、状态码是技术细节，只留在 message 里排障。
            var err = new Error((body && (body.message || body.error)) || 'subscribe failed (' + res.status + ')');
            err.userMessage = body && typeof body.message === 'string' ? body.message : '';
            throw err;
          });
      });
    });
  }

  function unsubscribe() {
    if (!isSupported()) {
      return Promise.resolve({ ok: true, msg: 'unsupported' });
    }
    return ensureServiceWorker()
      .then(function (reg) {
        return reg.pushManager.getSubscription();
      })
      .then(function (sub) {
        if (!sub) return { ok: true, msg: 'not subscribed' };
        var endpoint = sub.endpoint;
        return apiFetch('/api/push/subscribe', {
          method: 'DELETE',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ endpoint: endpoint }),
        }).then(function (res) {
          return sub.unsubscribe().then(
            function () {
              return { ok: res.status === 204 || res.ok };
            },
            function () {
              return { ok: res.status === 204 || res.ok };
            }
          );
        });
      });
  }

  function isPromptDismissed() {
    try {
      var raw = localStorage.getItem(DISMISS_KEY);
      if (!raw) return false;
      var ts = parseInt(raw, 10);
      if (!ts) return true;
      return Date.now() - ts < DISMISS_TTL_MS;
    } catch (e0) {
      return false;
    }
  }

  function dismissPrompt() {
    try {
      localStorage.setItem(DISMISS_KEY, String(Date.now()));
    } catch (e0) {}
  }

  root.MacPushSubscribe = {
    isSupported: isSupported,
    getPermissionState: getPermissionState,
    isSubscribed: isSubscribed,
    subscribe: subscribe,
    unsubscribe: unsubscribe,
    fetchVapidPublic: fetchVapidPublic,
    isPromptDismissed: isPromptDismissed,
    dismissPrompt: dismissPrompt,
  };
})(typeof window !== 'undefined' ? window : this);
