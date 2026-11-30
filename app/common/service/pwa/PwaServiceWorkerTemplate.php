<?php

declare(strict_types=1);

namespace app\common\service\pwa;

/**
 * Service Worker 脚本模板。
 *
 * **脚本内容由后端持有，不再从主题包读取**（偏离 v10，类别 1「架构强制」）：v10 读模板目录里的 `asset/pwa/sw.js`；
 * v11 主题包可以是对象存储里的动态包，在线编辑通道对 `.js` 一律拒绝（`docs/contracts/admin-template.md`「允许的
 * 文件类型」），动态包里根本放不进 SW；且 SW 的行为绑定的是后端路由（`/pwa/offline`、`/admin/`、`/api/`）与推送载荷
 * 契约（`PushQueueService`：`title/body/url/icon`），不属于主题呈现。
 *
 * 照 v10 逐项移植：预缓存离线壳页与图标（逐项容错，任一失败不阻断安装）、install 后 `skipWaiting()`、activate 删旧版本缓存
 * 并 `clients.claim()`、fetch 只处理 GET 且**不介入**后台 / 视频 / API / 非 GET / `/pwa/` 自身资源，只对页面导航先走网络、失败
 * 回退离线壳页、push 展示通知、notificationclick 聚焦或打开窗口。安装目录同 v10 由后端替换 `__MAC_PATH__`（，子目录部署
 * #600；离线页、预缓存图标、推送默认图标与站内地址都带前缀）。与 v10 的差异（均在 PR 偏离表）：排除规则去掉 v11 没有的 `admin.php`、
 * `/index.php/ajax`、`/ajax/`，新增 `/pwa/`；预缓存项改为 v11 的 `pwa/offline` 与 `theme/default/images/pwa/icon-192.png`（离线页自带内联样式，不再预缓存样式表）；
 * 推送载荷去掉 v11 没有的 `notify_id`；`CACHE_VERSION` 由后端注入（模板内容的 sha1 前 12 位，模板一变缓存版本自动变）。
 *
 * **`url` 白名单必须保留**：通知点击会 `openWindow(url)`，`url` 来自推送载荷，只允许 http(s) 绝对地址与单个 `/` 开头的站内
 * 路径，拒绝 `//host`（协议相对，开放跳转）与 `javascript:` 等伪协议，其余一律回首页。
 */
final class PwaServiceWorkerTemplate
{
    public const VERSION_PLACEHOLDER = '__CACHE_VERSION__';

    /** 安装目录占位符，替换成 `/` 或 `/a/`（`InstallDir::normalize()` 的取值只含 `[A-Za-z0-9._-/]`，可直接放进 JS 字符串）。 */
    public const PATH_PLACEHOLDER = '__MAC_PATH__';

    public const SOURCE = <<<'JS'
'use strict';

var CACHE_VERSION = '__CACHE_VERSION__';
var CACHE_NAME = 'cms-pwa-' + CACHE_VERSION;
// 安装目录（`/` 或 `/a/`），由后端注入。
var MAC_PATH = '__MAC_PATH__';
var OFFLINE_URL = '__MAC_PATH__pwa/offline';
var ICON_URL = '__MAC_PATH__theme/default/images/pwa/icon-192.png';
var PRECACHE_URLS = [OFFLINE_URL, ICON_URL];
var BYPASS_PATH = /(^|\/)(admin|api|pwa)(\/|$)/;
var BYPASS_MEDIA = /\.(m3u8|mp4|ts|webm|flv|mkv)(\?|$)/i;

// 站内路径加安装目录前缀（已带前缀的原样返回，同后端 InstallDir::prefix()）。
function withMacPath(path) {
  var head = MAC_PATH.slice(0, -1);
  if (MAC_PATH === '/' || path === head || path.indexOf(MAC_PATH) === 0) {
    return path;
  }
  return MAC_PATH + path.slice(1);
}

// 通知点击地址白名单：只允许 http(s) 绝对地址与站内路径（单个 / 开头），拒绝 //host 与 javascript: 等伪协议。
function safeTarget(url) {
  if (typeof url !== 'string' || url === '') {
    return MAC_PATH;
  }
  if (/^https?:\/\//i.test(url)) {
    return url;
  }
  if (url.charAt(0) === '/' && url.charAt(1) !== '/' && url.charAt(1) !== '\\') {
    return withMacPath(url);
  }
  return MAC_PATH;
}

self.addEventListener('install', function (event) {
  event.waitUntil(
    caches.open(CACHE_NAME).then(function (cache) {
      return Promise.all(PRECACHE_URLS.map(function (url) {
        return cache.add(url).catch(function () { /* 逐项容错：任一失败不阻断安装 */ });
      }));
    }).then(function () {
      return self.skipWaiting();
    })
  );
});

self.addEventListener('activate', function (event) {
  event.waitUntil(
    caches.keys().then(function (keys) {
      return Promise.all(keys.filter(function (key) {
        return key.indexOf('cms-pwa-') === 0 && key !== CACHE_NAME;
      }).map(function (key) {
        return caches.delete(key);
      }));
    }).then(function () {
      return self.clients.claim();
    })
  );
});

self.addEventListener('fetch', function (event) {
  var request = event.request;
  if (request.method !== 'GET') {
    return;
  }
  var url = new URL(request.url);
  if (url.origin !== self.location.origin) {
    return;
  }
  if (BYPASS_PATH.test(url.pathname) || BYPASS_MEDIA.test(url.pathname + url.search)) {
    return;
  }
  // 只对页面导航：先走网络，失败回退离线壳页。
  if (request.mode === 'navigate') {
    event.respondWith(
      fetch(request).catch(function () {
        return caches.open(CACHE_NAME).then(function (cache) {
          return cache.match(OFFLINE_URL);
        }).then(function (cached) {
          return cached || new Response('Offline', { status: 503, headers: { 'Content-Type': 'text/plain; charset=utf-8' } });
        });
      })
    );
  }
});

self.addEventListener('push', function (event) {
  var payload = {};
  try {
    payload = event.data ? event.data.json() : {};
  } catch (e) {
    payload = {};
  }
  var data = payload && typeof payload.data === 'object' && payload.data !== null ? payload.data : {};
  var title = payload.title || 'Notification';
  var options = {
    body: payload.body || '',
    icon: payload.icon || ICON_URL,
    data: { url: safeTarget(payload.url || data.url || MAC_PATH) }
  };
  event.waitUntil(self.registration.showNotification(title, options));
});

self.addEventListener('notificationclick', function (event) {
  event.notification.close();
  var target = safeTarget(event.notification.data && event.notification.data.url);
  event.waitUntil(
    self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (list) {
      var absolute = new URL(target, self.location.origin).href;
      for (var i = 0; i < list.length; i++) {
        if (list[i].url === absolute && 'focus' in list[i]) {
          return list[i].focus();
        }
      }
      return self.clients.openWindow(target);
    })
  );
});
JS;
}
