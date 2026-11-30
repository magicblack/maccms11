// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

(function () {
    function esc(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/"/g, '&quot;');
    }
    function fmtYmd(ts) {
        var n = Number(ts);
        if (!n || n <= 0) return '';
        try {
            var d = new Date(n * 1000);
            var y = d.getFullYear();
            var m = ('0' + (d.getMonth() + 1)).slice(-2);
            var day = ('0' + d.getDate()).slice(-2);
            return y + '-' + m + '-' + day;
        } catch (e) {
            return '';
        }
    }
    
    function isPaidGroup(info) {
        if (!info || Number(info.is_login) !== 1) return false;
        return (Number(info.group_id) || 0) >= 3;
    }
    function displayName(info) {
        if (!info || Number(info.is_login) !== 1) return '';
        var n = info.nick_name || info.user_name || '';
        return String(n);
    }
    
    function hasCustomPortrait(url) {
        return /upload\/user\//i.test(String(url || ''));
    }
    function buildLoggedHtml(info, d) {
        var pt = d.pathTpl;
        var touVip = isPaidGroup(info) ? ' tou--vip' : '';
        var leftVip = isPaidGroup(info) ? ' tou-left--vip' : '';
        var ringVip = isPaidGroup(info) ? ' member_avatar_ring--vip' : '';
        var nameChip = isPaidGroup(info) ? '<span class="name-vip-chip"></span>' : '';
        var gid = Number(info.group_id) || 0;
        var groupLine = gid < 3
            ? esc(info.group_name || '') + ' <span data-lang="user_sidebar_member_forever">' + _L('user_sidebar_member_forever', '永久') + '</span>'
            : '<i class="iconfont user_vip">&#xe638;</i>' + esc(info.group_name || '') + ' ' + esc(fmtYmd(info.vip_expire_time)) + ' <span data-lang="user_expire">' + _L('user_expire', '到期') + '</span>';
        var bannerSub = isPaidGroup(info)
            ? '<span class="member-vip-banner__sub" data-lang="user_sidebar_vip_benefits_sub">' + _L('user_sidebar_vip_benefits_sub', '查看权益详情，持续畅享全站') + '</span>'
            : '<span class="member-vip-banner__sub" data-lang="user_sidebar_vip_sub">' + _L('user_sidebar_vip_sub', '成为会员，拥有专属VIP权益') + '</span>';
        var bannerBtn = isPaidGroup(info)
            ? '<a class="member-vip-banner__btn member-vip-banner__btn--cta" href="' + esc(d.urlBenefits) + '" data-lang="user_my_benefits">' + _L('user_my_benefits', '我的权益') + '</a>'
            : '<a class="member-vip-banner__btn member-vip-banner__btn--cta" href="' + esc(d.urlUpgrade) + '" data-lang="user_sidebar_vip_btn">' + _L('user_sidebar_vip_btn', '开通VIP') + '</a>';
        var inviteUrl = d.urlInvite || '#';
        var uid = info.user_id != null ? String(info.user_id) : '';
        if (uid && inviteUrl && inviteUrl.indexOf('#') !== 0) {
            inviteUrl += (inviteUrl.indexOf('?') >= 0 ? '&' : '?') + 'uid=' + encodeURIComponent(uid);
        }
        return ''
            + '<div class="tou' + touVip + '">'
            + '<div class="member-head-top">'
            + '<div class="tou-left' + leftVip + '">'
            + '<span class="member_avatar_ring' + ringVip + '">'
            + '<span class="member_avatar_inner">'
            + '<span class="mac-avatar mac-avatar--md mac-avatar--sidebar"' + (uid ? ' data-user-id="' + esc(uid) + '"' : '') + '>'
            + '<img class="mac-avatar__img face" width="60" height="60" decoding="async" fetchpriority="high" data-title="user_head" onerror="this.src=\'' + esc(pt + '/images/member/touxiang.png') + '\'" src="' + esc(info.user_portrait || '') + '" alt="">'
            + '</span>'
            + '</span>' 
            + '</span>'
            + '<label class="head_photo" for="macUserPortraitFile">'
            + '<input type="file" id="macUserPortraitFile" name="file" accept="image/*" class="mac-portrait-file-input">'
            + '</label>'
            + '</div>'
            + '<div class="member-head-main">'
            + '<div class="tou-right">'
            + '<span class="name-tit">' + esc(displayName(info)) + '</span>' + nameChip
            + '</div>'
            + '<p class="member-head-meta">'
            + '<span class="member-head-meta__part"><span data-lang="user_sidebar_points_label">' + _L('user_sidebar_points_label', '我的金币') + '</span> <span class="member-head-meta__points">' + esc(String(info.points != null ? info.points : '')) + '</span></span>'
            + '<span class="member-head-meta__sep" aria-hidden="true">|</span>'
            + '<span class="member-head-meta__part">' + groupLine + '</span>'
            + '</p>'
            + (hasCustomPortrait(info.user_portrait)
                ? '<p class="member-portrait-actions"><button type="button" class="mac-portrait-remove" data-lang="user_portrait_remove">' + _L('user_portrait_remove', '恢复默认头像') + '</button></p>'
                : '')
            + '</div></div>'
            + '<div class="member-vip-banner"><div class="member-vip-banner__inner">'
            + '<div class="member-vip-banner__text">' + bannerSub + '</div>' + bannerBtn
            + '</div></div>'
            + '<div class="member-quick-grid">'
            + quickCard(d.urlBuy, pt, 'ic_1@2x.png', 'ic_1@2x-balck.png', 'user_quick_recharge_title', 'user_quick_recharge_hint', '金币充值', '最高送20%')
            + quickCard(d.urlCheckin || d.urlPlog, pt, 'ic_2@2x.png', 'ic_2@2x-balck.png', 'user_quick_sign_title', 'user_quick_sign_hint', '每日签到', '天天领金币')
            + quickCard('javascript:;', pt, 'ic_3@2x.png', 'ic_3@2x-balck.png', 'user_quick_share_title', 'user_quick_share_hint', '分享推广', '邀请好友领VIP', 'open-share mac-quick-invite')
            + '</div></div>';
    }
    function quickCard(href, pt, light, dark, titleLang, hintLang, titleFallback, hintFallback, extraClass) {
        var cls = 'member-quick-card' + (extraClass ? ' ' + String(extraClass) : '');
        return '<a class="' + cls + '" href="' + esc(href) + '">'
            + '<span class="member-quick-card__ico" aria-hidden="true">'
            + '<img class="member-quick-ico member-quick-ico--light" src="' + esc(pt + '/images/user/' + light) + '" width="48" height="48" decoding="async" alt="">'
            + '<img class="member-quick-ico member-quick-ico--dark" src="' + esc(pt + '/images/user/' + dark) + '" width="48" height="48" decoding="async" alt="">'
            + '</span>'
            + '<span class="member-quick-card__title" data-lang="' + esc(titleLang) + '">' + esc(titleFallback) + '</span>'
            + '<span class="member-quick-card__hint" data-lang="' + esc(hintLang) + '">' + esc(hintFallback) + '</span>'
            + '</a>';
    }
    function buildGuestHtml(d) {
        var pt = d.pathTpl;
        return ''
            + '<div class="tou tou--guest">'
            + '<div class="member-head-top">'
            + '<div class="tou-left tou-left--guest">'
            + '<span class="member_avatar_inner">'
            + '<span class="mac-avatar mac-avatar--md mac-avatar--sidebar">'
            + '<img class="mac-avatar__img face" width="48" height="48" decoding="async" src="' + esc(pt + '/images/member/touxiang.png') + '" alt="">'
            + '</span>'
            + '</span></div>'
            + '<div class="member-head-main">'
            + '<div class="tou-right"><span class="name-tit" data-lang="user_not_logged_in">' + _L('user_not_logged_in', '未登录') + '</span></div>'
            + '<p class="member-head-meta">'
            + '<span class="member-head-meta__part"><span data-lang="user_sidebar_points_label">' + _L('user_sidebar_points_label', '我的金币') + '</span> --</span>'
            + '<span class="member-head-meta__sep" aria-hidden="true">|</span>'
            + '<span class="member-head-meta__part"><span data-lang="user_guest">' + _L('user_guest', '游客') + '</span> <span data-lang="user_login_to_view">' + _L('user_login_to_view', '登录后查看') + '</span></span>'
            + '</p></div></div>'
            + '<div class="member-vip-banner"><div class="member-vip-banner__inner">'
            + '<div class="member-vip-banner__text"><span class="member-vip-banner__sub" data-lang="user_sidebar_vip_sub">' + _L('user_sidebar_vip_sub', '成为会员，拥有专属VIP权益') + '</span></div>'
            + '<a class="member-vip-banner__btn member-vip-banner__btn--cta member-vip-banner__btn--login" href="javascript:;" role="button"><span data-lang="user_login_register">' + _L('user_login_register', '登录 / 注册') + '</span></a>'
            + '</div></div>'
            + '<div class="member-quick-grid">'
            + quickCard(d.urlUpgrade, pt, 'ic_1@2x.png', 'ic_1@2x-balck.png', 'user_quick_recharge_title', 'user_quick_recharge_hint', '金币充值', '最高送20%')
            + quickCard(d.urlCheckin || d.urlLogin, pt, 'ic_2@2x.png', 'ic_2@2x-balck.png', 'user_quick_sign_title', 'user_quick_sign_hint', '每日签到', '天天领金币')
            + quickCard('javascript:;', pt, 'ic_3@2x.png', 'ic_3@2x-balck.png', 'user_quick_share_title', 'user_quick_share_hint', '分享推广', '邀请好友领VIP', 'open-share mac-quick-invite-guest')
            + '</div></div>';
    }
    function syncSidebarGuestFooter(host, guestLike) {
        var leftEl = null;
        if (host) {
            try {
                leftEl = host.closest ? host.closest('#left') : null;
            } catch (e0) { }
            if (!leftEl && host.parentElement && host.parentElement.id === 'left') {
                leftEl = host.parentElement;
            }
        }
        if (!leftEl) return;
        if (guestLike) {
            leftEl.classList.add('mac-user-sidebar--guest-footer');
        } else {
            leftEl.classList.remove('mac-user-sidebar--guest-footer');
        }
    }
    function readDataset(host) {
        return {
            pathTpl: host.getAttribute('data-path-tpl') || '',
            path: host.getAttribute('data-path') || '',
            urlBuy: host.getAttribute('data-url-buy') || '#',
            urlUpgrade: host.getAttribute('data-url-upgrade') || '#',
            urlBenefits: host.getAttribute('data-url-benefits') || '#',
            urlLogin: host.getAttribute('data-url-login') || '#',
            urlPlog: host.getAttribute('data-url-plog') || '#',
            urlCheckin: host.getAttribute('data-url-checkin') || '',
            urlInvite: host.getAttribute('data-url-invite') || '#',
            urlPortrait: host.getAttribute('data-url-portrait') || ''
        };
    }
    function refreshPortraitProfile() {
        if (typeof MAC !== 'undefined' && MAC.User && typeof MAC.User.fetchAuthMe === 'function') {
            MAC.User.fetchAuthMe(function (info) {
                try {
                    if (info && typeof MAC.User.applyAuthMeInfo === 'function') {
                        MAC.User.applyAuthMeInfo(info);
                    }
                    if (typeof MAC.User.emitAuthMe === 'function') {
                        MAC.User.emitAuthMe(info != null ? info : null);
                    } else {
                        window.__authMe = info != null ? info : null;
                    }
                } catch (eAuth) {
                    try {
                        window.__authMe = info != null ? info : null;
                    } catch (e2) { }
                }
                renderProfile();
            });
        } else {
            renderProfile();
        }
    }
    function applyPortraitFile(fileUrl) {
        var url = String(fileUrl || '').trim();
        if (!url) {
            return;
        }
        try {
            if (typeof MAC !== 'undefined' && MAC.User) {
                MAC.User.Portrait = url;
            }
            if (typeof MAC !== 'undefined' && MAC.Cookie && typeof MAC.Cookie.Set === 'function') {
                MAC.Cookie.Set('user_portrait', url, 30);
            }
        } catch (eApply) { }
        try {
            jQuery('#mac-user-left-profile img.face, .head_user img.face, .mac_user_n img').attr('src', url);
        } catch (eImg) { }
    }
    function bindMemberSidebarPortraitUpload(mount, portraitFormUrl) {
        if (!portraitFormUrl || typeof jQuery === 'undefined' || !jQuery.fn.imageUpload) {
            return;
        }
        var $faces = jQuery(mount).find('.tou:not(.tou--guest) img.face');
        if (!$faces.length) {
            return;
        }
        $faces.each(function () {
            var $el = jQuery(this);
            try {
                if ($el.data('imageUpload')) {
                    $el.trigger('imageUpload.destroy');
                }
            } catch (e1) { }
        });
        $faces.imageUpload({
            formAction: portraitFormUrl,
            inputFileName: 'file',
            browseButtonValue: '<i class="iconfont xiazai">&#xe65e;</i>',
            browseButtonClass: 'btn btn-default btn-xs face-upload',
            automaticUpload: true,
            hideDeleteButton: true,
            hover: true
        });
        $faces.off('imageUpload.uploadFailed.macLeftNav').on('imageUpload.uploadFailed.macLeftNav', function (ev, err) {
            if (typeof MAC !== 'undefined' && MAC.alert) {
                MAC.alert(err);
            }
        });
        $faces.off('imageUpload.imageChanged.macLeftNav').on('imageUpload.imageChanged.macLeftNav', function () {
            refreshPortraitProfile();
        });
    }
    function removeMemberPortrait($btn) {
        var host = document.getElementById('macUserLeftNav');
        var portraitUrl = host ? (host.getAttribute('data-url-portrait') || '') : '';
        if (!portraitUrl) {
            if (typeof MAC !== 'undefined' && MAC.alert) {
                MAC.alert(_L('js_c379d0a16e', '上传地址缺失'));
            }
            return;
        }
        if ($btn && $btn.data('busy')) {
            return;
        }
        if ($btn) {
            $btn.data('busy', 1).prop('disabled', true);
        }
        var token = (typeof window.maccms !== 'undefined' && maccms.csrfToken) ? maccms.csrfToken : '';
        jQuery.ajax({
            url: portraitUrl,
            type: 'POST',
            dataType: 'json',
            data: {
                op: 'remove',
                __token__: token
            },
            success: function (res) {
                if (res && Number(res.code) === 1) {
                    if (res.msg && typeof MAC !== 'undefined' && MAC.alert) {
                        MAC.alert(res.msg);
                    }
                    applyPortraitFile(res.file || '');
                    
                    try {
                        var me = (typeof MAC !== 'undefined' && MAC.User && MAC.User.getAuthMe)
                            ? MAC.User.getAuthMe()
                            : (window.__authMe || null);
                        if (me && typeof me === 'object') {
                            me.user_portrait = res.file || '';
                            window.__authMe = me;
                            if (typeof MAC !== 'undefined' && MAC.User) {
                                MAC.User.Portrait = res.file || '';
                            }
                        }
                    } catch (eMe) { }
                    renderProfile();
                    refreshPortraitProfile();
                    return;
                }
                if (typeof MAC !== 'undefined' && MAC.alert) {
                    MAC.alert((res && res.msg) || _L('js_acf0664a54', '删除失败'));
                }
                if ($btn) {
                    $btn.data('busy', 0).prop('disabled', false);
                }
            },
            error: function () {
                if (typeof MAC !== 'undefined' && MAC.alert) {
                    MAC.alert(_L('string_network_err', '网络错误'));
                }
                if ($btn) {
                    $btn.data('busy', 0).prop('disabled', false);
                }
            }
        });
    }
    function renderProfile() {
        var host = document.getElementById('macUserLeftNav');
        var mount = document.getElementById('mac-user-left-profile');
        if (!host || !mount) return;
        var d = readDataset(host);
        var info = typeof MAC !== 'undefined' && MAC.User && typeof MAC.User.getAuthMe === 'function' ? MAC.User.getAuthMe() : null;
        var cookieId = '';
        try {
            if (typeof MAC !== 'undefined' && MAC.Cookie && MAC.Cookie.Get) {
                cookieId = MAC.Cookie.Get('user_id') || '';
            }
        } catch (e) { }
        var hasToken = false;
        try {
            hasToken = !!(window.MacUserAuth && typeof window.MacUserAuth.getToken === 'function' && window.MacUserAuth.getToken());
        } catch (eTok) { }
        var logged = !!(info && Number(info.is_login) === 1 && (info.user_id || info.id || info.user_name || info.name));
        if (!logged && (cookieId || hasToken) && (!info || (!info.user_id && !info.id && !info.user_name && !info.name))) {
            mount.innerHTML = '<div class="mac-user-left-profile-loading" aria-busy="true"></div>';
            var $logoutLoading = $('#macUserLeftLogoutUl');
            if ($logoutLoading.length) {
                $logoutLoading.attr('hidden', 'hidden');
            }
            syncSidebarGuestFooter(host, true);
            return;
        }
        logged = !!(info && Number(info.is_login) === 1);
        mount.innerHTML = logged ? buildLoggedHtml(info, d) : buildGuestHtml(d);
        var $logout = $('#macUserLeftLogoutUl');
        if ($logout.length) {
            if (logged) { $logout.removeAttr('hidden'); } else { $logout.attr('hidden', 'hidden'); }
        }
        syncSidebarGuestFooter(host, !logged);
        var buy = d.urlBuy;
        var up = d.urlUpgrade;
        $('.mac_left_recharge').attr('href', logged ? buy : up);
        var $mb = $('.mac_left_recharge_mb');
        $mb.attr('href', logged ? buy : up);
        $mb.attr('id', logged ? 'mobileRechargeLink' : 'mobileUpgradeLink');
        try {
            if (typeof jQuery !== 'undefined' && jQuery.i18n && jQuery.i18n.map) {
                jQuery(mount).find('[data-lang]').each(function () {
                    var $el = jQuery(this);
                    var k = $el.attr('data-lang');
                    if (k && jQuery.i18n.map[k]) {
                        $el.text(jQuery.i18n.map[k]);
                    }
                });
            }
        } catch (e) { }
        if (logged) {
            bindMemberSidebarPortraitUpload(mount, d.urlPortrait);
        }
        try {
            if (typeof tplconfig !== 'undefined' && tplconfig.macAvatarVip && tplconfig.macAvatarVip.refresh) {
                tplconfig.macAvatarVip.refresh(typeof jQuery !== 'undefined' ? jQuery(mount) : null);
            }
        } catch (eAv) { }
    }
    function updateNavActive() {
        if (typeof jQuery === 'undefined') return;
        var pathname = location.pathname;
        var hash = location.hash;
        jQuery('ul.show-pc li').each(function () {
            var item = jQuery(this);
            var href = item.find('a').attr('href') || '';
            item.removeClass('active');
            if (hash === '#cooperation' && href.indexOf('#cooperation') >= 0) {
                item.addClass('active');
                return;
            }
            if (pathname === '/index.php/user' || pathname === '/index.php/user/ajax_info.html') {
                if (item.find('a').attr('href') === '/index.php/user/info.html') {
                    item.addClass('active');
                }
            } else if (pathname === '/index.php/user/cards.html') {
                if (item.find('a').attr('href') === '/index.php/user/orders.html') {
                    item.addClass('active');
                }
            } else if (item.find('a').attr('href') === pathname) {
                item.addClass('active');
            }
        });
    }
    function bind() {
        if (typeof jQuery !== 'undefined') {
            function isLoggedInNow() {
                try {
                    if (window.MacUserAuth && typeof window.MacUserAuth.getToken === 'function' && window.MacUserAuth.getToken()) {
                        return true;
                    }
                    if (typeof MAC !== 'undefined' && MAC.User && typeof MAC.User.getAuthMe === 'function') {
                        var info = MAC.User.getAuthMe();
                        return !!(info && Number(info.is_login) === 1);
                    }
                } catch (e) { }
                return false;
            }
            function openLoginPopupFromLeftNav() {
                if (typeof MAC !== 'undefined' && MAC.User && typeof MAC.User.Login === 'function') {
                    MAC.User.Login();
                    return;
                }
                var nav = document.getElementById('macUserLeftNav');
                var fallback = nav && nav.getAttribute('data-url-login');
                if (fallback) {
                    window.location.href = (window.macPath || String)(fallback);
                }
            }
            jQuery('body').off('click.macLeftNavLogout').on('click.macLeftNavLogout', '.mac_left_nav_logout', function (e) {
                e.preventDefault();
                if (typeof MAC !== 'undefined' && MAC.User && MAC.User.Logout) {
                    MAC.User.Logout();
                }
            });
            jQuery(document)
                .off('click.macPortraitRemove')
                .on('click.macPortraitRemove', '#mac-user-left-profile .mac-portrait-remove', function (e) {
                    e.preventDefault();
                    e.stopPropagation();
                    removeMemberPortrait(jQuery(this));
                });
            jQuery(window).off('hashchange.macLeftNav').on('hashchange.macLeftNav', updateNavActive);
            jQuery(document)
                .off('click.macUserLeftOpenLogin')
                .on('click.macUserLeftOpenLogin', '#mac-user-left-profile .member-vip-banner__btn--login', function (e) {
                    e.preventDefault();
                    openLoginPopupFromLeftNav();
                });
            jQuery(document)
                .off('click.macUserLeftNeedLogin')
                .on('click.macUserLeftNeedLogin', '#left ul.show-pc a, #left ul.show-mobile a', function (e) {
                    var $a = jQuery(this);
                    var href = String($a.attr('href') || '');
                    var normHref = href.replace(location.origin, '');
                    
                    if (!href || href === 'javascript:;' || href.indexOf('#cooperation') >= 0 || $a.hasClass('top_link') || $a.closest('.change-lang').length) {
                        return;
                    }
                    
                    if (normHref.indexOf('/user/plays') >= 0) {
                        return;
                    }
                    if (isLoggedInNow()) {
                        return;
                    }
                    e.preventDefault();
                    e.stopPropagation();
                    openLoginPopupFromLeftNav();
                });
            jQuery(document)
                .off('click.macUserLeftRechargeModal')
                .on('click.macUserLeftRechargeModal', '#mobileRechargeLink', function (e) {
                    if (!isLoggedInNow()) {
                        return;
                    }
                    if (typeof window.openRechargeModal === 'function') {
                        e.preventDefault();
                        e.stopPropagation();
                        window.openRechargeModal({ mode: 'recharge' });
                    }
                });
        }
    }
    function init() {
        bind();
        renderProfile();
        updateNavActive();
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
    document.addEventListener('mac:auth-me-ready', function () {
        renderProfile();
        updateNavActive();
    });
})();
