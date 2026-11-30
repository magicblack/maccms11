/**
 * PB 评论区列表 — 发表后 / 翻页走 v11 `GET /api/comments`（JSON），本地拼 kit 列表 HTML。
 */
(function (win, doc) {
    'use strict';

    var bound = false;

    function tplBase() {
        var tpl = (win.maccms && win.maccms.path_tpl) ? win.maccms.path_tpl : '/';
        return String(tpl).replace(/\/+$/, '');
    }

    function defaultAvatarSrc() {
        return tplBase() + '/page-builder-components/_shared/img/avatar-default.svg';
    }

    function siteBase() {
        var base = (win.maccms && win.maccms.path_assets) ? win.maccms.path_assets : ((win.maccms && win.maccms.path) ? win.maccms.path : '/');
        return String(base).replace(/\/+$/, '');
    }

    function absImgUrl(url) {
        var u = String(url || '').trim();
        if (!u || /^https?:\/\//i.test(u) || u.indexOf('//') === 0) {
            return u;
        }
        var base = String(siteBase()).replace(/\/+$/, '');
        if (u.charAt(0) === '/') {
            return base + u;
        }
        // 与 LegacyUploadUrl / mac_url_img 一致：对象存储键 uploads/…、upload/… → /storage/…
        if (u.indexOf('uploads/') === 0 || u.indexOf('upload/') === 0) {
            return base + '/storage/' + u;
        }
        return base + '/' + u;
    }

    /** 与 user_avatar.twig 同优先级（上传 > 主题 default_avatar > 默认图 > kit SVG）。 */
    function isUploadedPortrait(uid, src) {
        uid = parseInt(uid, 10) || 0;
        src = String(src || '').trim();
        if (uid <= 0 || src === '') {
            return false;
        }
        if (src.indexOf('upload/user/') !== -1 || src.indexOf('uploads/portrait/') !== -1) {
            return true;
        }
        if (src.indexOf('touxiang.png') !== -1) {
            return false;
        }
        if (src.indexOf('avatar-default.') !== -1 || src.indexOf('avatar-placeholder.') !== -1) {
            return false;
        }
        return /^https?:\/\//i.test(src) || src.charAt(0) === '/';
    }

    function avatarForItem(item, listRoot) {
        var uid = parseInt(item.user_id, 10) || 0;
        var src = String(item.user_portrait || '').trim();
        var themeAvatar = listRoot ? String(listRoot.getAttribute('data-cmt-theme-avatar') || '').trim() : '';
        var hasUpload = isUploadedPortrait(uid, src);
        var useThemeFlag = false;

        if (hasUpload) {
            return { src: absImgUrl(src), theme: false };
        }
        // API / SSR 已给出解析后的头像时直接用；勿用 data-cmt-theme-avatar 覆盖（该属性可能仍是相对键）
        if (src && src.indexOf('touxiang.png') === -1
            && src.indexOf('avatar-default.') === -1
            && src.indexOf('avatar-placeholder.') === -1) {
            return { src: absImgUrl(src), theme: uid <= 0 };
        }
        if (!hasUpload && themeAvatar !== '') {
            src = (/^(https?:|\/\/|\/)/.test(themeAvatar) ? themeAvatar : absImgUrl(themeAvatar));
            useThemeFlag = true;
        } else if (!hasUpload && src.indexOf('touxiang.png') !== -1) {
            useThemeFlag = true;
        } else if (!hasUpload && (!src || src.indexOf('avatar-default.') !== -1 || src.indexOf('avatar-placeholder.') !== -1)) {
            return { src: defaultAvatarSrc(), theme: false };
        }

        if (!src) {
            return { src: defaultAvatarSrc(), theme: false };
        }

        return { src: absImgUrl(src), theme: useThemeFlag };
    }

    function apiCommentsUrl(qs) {
        var base = (win.maccms && win.maccms.path) ? win.maccms.path : '/';
        return String(base).replace(/\/+$/, '') + '/api/comments?' + qs;
    }

    function esc(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function formatTime(createdAt) {
        var s = String(createdAt || '').trim();
        if (!s) { return ''; }
        var d = new Date(s.replace(/-/g, '/'));
        if (isNaN(d.getTime())) { return s; }
        var diff = Math.floor((Date.now() - d.getTime()) / 1000);
        if (diff < 60) { return '刚刚'; }
        if (diff < 3600) { return Math.floor(diff / 60) + '分钟前'; }
        if (diff < 86400) { return Math.floor(diff / 3600) + '小时前'; }
        if (diff < 86400 * 30) { return Math.floor(diff / 86400) + '天前'; }
        var m = d.getMonth() + 1;
        var day = d.getDate();
        return d.getFullYear() + '-' + (m < 10 ? '0' : '') + m + '-' + (day < 10 ? '0' : '') + day;
    }

    function refreshCaptcha(form) {
        if (!form) { return; }
        if (win.MacTheme && win.MacTheme.captcha && typeof win.MacTheme.captcha.refresh === 'function') {
            win.MacTheme.captcha.refresh(form);
        }
    }

    function focusCommentInput(section) {
        if (!section) { return; }
        var input = section.querySelector('.cmt-form__input');
        if (!input) { return; }
        var form = input.closest('.cmt-form');
        if (form) { form.classList.add('is-active'); }
        input.focus();
        try {
            input.scrollIntoView({ behavior: 'smooth', block: 'center' });
        } catch (e) {
            input.scrollIntoView(true);
        }
    }

    function emptyHtml() {
        return (
            '<div class="cmt-empty" data-cmt-empty role="status">' +
            '<p class="cmt-empty__title" data-lang="string_no_comment">暂无评论</p>' +
            '<p class="cmt-empty__hint" data-lang="comment_empty_msg">发表第一条评论，和大家一起讨论吧</p>' +
            '<button type="button" class="cmt-empty__cta" data-cmt-focus-input data-lang="comment_write_btn">写评论</button>' +
            '</div>'
        );
    }

    function itemHtml(item, listRoot) {
        var name = item.user_name || '游客';
        var av = avatarForItem(item, listRoot);
        var fallback = defaultAvatarSrc();
        return (
            '<article class="cmt-item" data-comment-id="' + esc(item.id) + '">' +
            '<img class="cmt-avatar" src="' + esc(av.src) + '" alt="" width="40" height="40" decoding="async"' +
            (av.theme ? ' data-pb-theme-avatar="1"' : '') +
            ' onerror="this.onerror=null;this.src=\'' + esc(fallback) + '\'">' +
            '<div class="cmt-body">' +
            '<div class="cmt-body__meta">' +
            '<span class="cmt-name">' + esc(name) + '</span>' +
            '<span class="cmt-time">' + esc(formatTime(item.created_at)) + '</span>' +
            '</div>' +
            '<p class="cmt-text">' + esc(item.content || '') + '</p>' +
            '</div></article>'
        );
    }

    function pageNums(current, total) {
        var nums = [];
        var start = Math.max(1, current - 2);
        var end = Math.min(total, start + 4);
        start = Math.max(1, end - 4);
        for (var n = start; n <= end; n += 1) {
            nums.push(n);
        }
        return nums;
    }

    function pagerHtml(current, totalPages) {
        if (totalPages <= 1) { return ''; }
        var nums = pageNums(current, totalPages);
        var parts = [
            '<nav class="cmt-pager" data-cmt-pager data-cmt-page-current="' + current + '">',
            '<button type="button" class="cmt-pager__btn cmt-pager__nav" data-cmt-page-nav="prev" aria-label="上一页"',
            current <= 1 ? ' disabled' : '', '><span aria-hidden="true">&lsaquo;</span></button>',
            '<span class="cmt-pager__nums">'
        ];
        for (var i = 0; i < nums.length; i += 1) {
            var n = nums[i];
            parts.push(
                '<button type="button" class="cmt-pager__btn cmt-pager__num' +
                (n === current ? ' is-active' : '') + '" data-cmt-page-nav="' + n + '"' +
                (n === current ? ' aria-current="page"' : '') + '>' + n + '</button>'
            );
        }
        parts.push(
            '</span><button type="button" class="cmt-pager__btn cmt-pager__nav" data-cmt-page-nav="next" aria-label="下一页"',
            current >= totalPages ? ' disabled' : '', '><span aria-hidden="true">&rsaquo;</span></button></nav>'
        );
        return parts.join('');
    }

    function renderList(itemsEl, items, pagination, listRoot) {
        var total = pagination && pagination.total != null ? parseInt(pagination.total, 10) : 0;
        var page = pagination && pagination.page ? parseInt(pagination.page, 10) : 1;
        var totalPages = pagination && pagination.total_pages != null
            ? parseInt(pagination.total_pages, 10)
            : 0;

        if (!items || items.length < 1) {
            itemsEl.innerHTML = emptyHtml() + pagerHtml(page, totalPages);
            return;
        }

        var html = '';
        for (var i = 0; i < items.length; i += 1) {
            html += itemHtml(items[i], listRoot);
        }
        itemsEl.innerHTML = html + pagerHtml(page, totalPages);
    }

    function updateTotal(listRoot, total) {
        var n = parseInt(total, 10);
        if (isNaN(n)) { n = 0; }
        listRoot.setAttribute('data-comment-total', String(n));
        var totalEl = listRoot.querySelector('[data-cmt-total]');
        if (totalEl) { totalEl.textContent = String(n); }
    }

    function reloadList(form, page) {
        var section = form.closest('.cmt');
        var listRoot = section ? section.querySelector('[data-cmt-list]') : null;
        var itemsEl = listRoot ? listRoot.querySelector('[data-cmt-items]') : null;
        if (!listRoot || !itemsEl) { return; }

        var midInput = form.querySelector('input[name="mid"]');
        var ridInput = form.querySelector('input[name="rid"]');
        var mid = midInput ? midInput.value : '';
        var rid = ridInput ? ridInput.value : '';
        if (!mid || !rid) { return; }

        var perPage = listRoot.getAttribute('data-cmt-num') || '10';
        var qs = 'mid=' + encodeURIComponent(mid)
            + '&rid=' + encodeURIComponent(rid)
            + '&page=' + encodeURIComponent(page || 1)
            + '&per_page=' + encodeURIComponent(perPage);

        var xhr = new XMLHttpRequest();
        xhr.open('GET', apiCommentsUrl(qs), true);
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        xhr.onreadystatechange = function () {
            if (xhr.readyState !== 4) { return; }
            if (xhr.status < 200 || xhr.status >= 300) { return; }

            var body = null;
            try { body = JSON.parse(xhr.responseText); } catch (e) { body = null; }
            if (!body || body.status !== 'ok' || !body.data) { return; }

            renderList(itemsEl, body.data.items || [], body.data.pagination || {}, listRoot);
            updateTotal(listRoot, body.data.pagination && body.data.pagination.total);

            if (win.MacTheme && typeof win.MacTheme.refresh === 'function') {
                win.MacTheme.refresh(itemsEl);
            }
        };
        xhr.send();
    }

    function bindPagerClicks() {
        doc.addEventListener('click', function (ev) {
            var btn = ev.target.closest('[data-cmt-page-nav]');
            if (!btn || btn.disabled) { return; }
            ev.preventDefault();

            var section = btn.closest('.cmt');
            var form = section ? section.querySelector('[data-mac-comment-form]') : null;
            var pager = btn.closest('[data-cmt-pager]');
            if (!form || !pager) { return; }

            var current = parseInt(pager.getAttribute('data-cmt-page-current') || '1', 10);
            var nav = btn.getAttribute('data-cmt-page-nav');
            var target = nav === 'prev' ? current - 1 : (nav === 'next' ? current + 1 : parseInt(nav, 10));
            if (!target || target < 1 || target === current) { return; }

            reloadList(form, target);
        });
    }

    function bindFocusCta() {
        doc.addEventListener('click', function (ev) {
            var btn = ev.target.closest('[data-cmt-focus-input]');
            if (!btn) { return; }
            ev.preventDefault();
            focusCommentInput(btn.closest('.cmt'));
        });
    }

    function bindFormExpand() {
        doc.addEventListener('focusin', function (ev) {
            var form = ev.target.closest('.cmt-form');
            if (form) { form.classList.add('is-active'); }
        });

        doc.addEventListener('pointerdown', function (ev) {
            var img = ev.target.closest('.cmt-form .cmt-form__captcha-img, .cmt-form .cmt-form__captcha img');
            if (img) {
                var form = img.closest('.cmt-form');
                if (form) {
                    ev.preventDefault();
                    form.classList.add('is-active');
                    refreshCaptcha(form);
                }
                return;
            }
            if (ev.target.closest('.cmt-form')) { return; }
            var openForms = doc.querySelectorAll('.cmt-form.is-active');
            for (var i = 0; i < openForms.length; i += 1) {
                openForms[i].classList.remove('is-active');
            }
        }, true);

        doc.addEventListener('click', function (ev) {
            var img = ev.target.closest('.cmt-form .cmt-form__captcha-img, .cmt-form .cmt-form__captcha img');
            if (!img) { return; }
            ev.preventDefault();
            ev.stopImmediatePropagation();
        }, true);
    }

    function bindSaved() {
        function attach() {
            if (!win.MacTheme || typeof win.MacTheme.on !== 'function') {
                return false;
            }
            win.MacTheme.on('comment:saved', function (detail) {
                var form = detail && detail.form;
                if (!form) { return; }
                refreshCaptcha(form);
                reloadList(form, 1);
            });
            return true;
        }
        if (attach()) { return; }
        var tries = 0;
        var timer = setInterval(function () {
            tries += 1;
            if (attach() || tries > 100) {
                clearInterval(timer);
            }
        }, 50);
    }

    function init() {
        if (bound) { return; }
        bound = true;
        bindFocusCta();
        bindFormExpand();
        bindSaved();
        bindPagerClicks();
    }

    win.MacCommentBlock = win.MacCommentBlock || {};
    win.MacCommentBlock.refreshCaptcha = refreshCaptcha;
    win.MacCommentBlock.reloadList = reloadList;

    if (doc.readyState === 'loading') {
        doc.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})(window, document);
