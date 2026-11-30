/**
 * kanju · htmx 请求与 CDN 缓存键隔离
 *
 * 线上 CDN 忽略 Vary: HX-Request 与 Cache-Control: no-store，缓存键只认 URL（含 query）。
 * hx-boost 的片段请求因此可能命中整页缓存，把 206KB 整页注入 #app-main，出现双 shell / 双脚本。
 * CDN 配置不可改，这里给同源 GET 请求加固定 query 标记，把片段与整页拆成两个缓存键；
 * pushState 时把标记去掉，避免用户复制到的 URL 让普通请求命中片段缓存。
 */
(function () {
    'use strict';

    var MARK = '_khtmx';
    var NONCE = '_kn';

    function isMemberCenter(pathname) {
        return pathname === '/user' || pathname.indexOf('/user/') === 0;
    }

    function withoutMark(path) {
        var url;
        try {
            url = new URL(path, location.href);
        } catch (e) {
            return path;
        }
        var changed = false;
        if (url.searchParams.has(MARK)) {
            url.searchParams.delete(MARK);
            changed = true;
        }
        if (url.searchParams.has(NONCE)) {
            url.searchParams.delete(NONCE);
            changed = true;
        }
        if (!changed) return path;
        return url.pathname + url.search + url.hash;
    }

    function withMark(rawUrl) {
        if (typeof rawUrl !== 'string' || !rawUrl) return rawUrl;
        var url;
        try {
            url = new URL(rawUrl, location.href);
        } catch (e) {
            return rawUrl;
        }
        if (url.origin !== location.origin) return rawUrl;
        // API 路径一律不碰：避免给 /api/* 增加任何 CDN 缓存键，或影响 API 加速。
        if (url.pathname === '/api' || url.pathname.indexOf('/api/') === 0) return rawUrl;

        url.searchParams.set(MARK, '1');
        // 会员中心是逐用户个性化内容，CDN 缓存键只认 URL（忽略 Cache-Control/Vary），
        // 固定 _khtmx=1 会把游客空态或他人记录 30 天缓存串号。给 /user/* 片段追加
        // 每请求唯一的 _kn，让这些页面永不命中共享缓存（会员页本就不该被 CDN 缓存）。
        if (isMemberCenter(url.pathname)) {
            url.searchParams.set(NONCE, String(Date.now()) + '-' + Math.random().toString(36).slice(2, 8));
        }
        return url.pathname + url.search;
    }

    if (typeof window !== 'undefined') {
        window.__kanjuHtmxUrl = withMark;
    }

    document.addEventListener('htmx:config:request', function (evt) {
        var ctx = evt.detail && evt.detail.ctx;
        var request = ctx && ctx.request;
        if (!request || typeof request.action !== 'string') return;
        if (request.method && String(request.method).toUpperCase() !== 'GET') return;

        request.action = withMark(request.action);
    });

    document.addEventListener('htmx:before:history:update', function (evt) {
        var history = evt.detail && evt.detail.history;
        if (history && typeof history.path === 'string') {
            history.path = withoutMark(history.path);
        }
    });
})();
