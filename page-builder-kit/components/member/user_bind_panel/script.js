/**
 * 账号绑定 — v11：`POST /api/user/bind/send-code`、`POST /api/user/bind`（Bearer）。
 */
(function (win, doc) {
    'use strict';

    var ML = win.MacMemberList;
    var MT = win.MacTheme;

    function lang(key, zh, en) {
        try {
            if (win.MAC && win.MAC.GetLang) {
                var t = win.MAC.GetLang(key);
                if (t) { return t; }
            }
        } catch (e) { /* ignore */ }
        return String(win.localStorage.getItem('lang')) === '1' ? en : zh;
    }

    function notify(msg) {
        if (MT && MT.notify) { MT.notify(msg); return; }
        if (win.MAC && win.MAC.alert) { win.MAC.alert(msg); return; }
        win.alert(msg);
    }

    function getAuth() {
        return win.MacUserAuth || null;
    }

    function apiMsg(r, fallback) {
        if (r && r.body) {
            if (r.body.message) { return String(r.body.message); }
            if (r.body.error) { return String(r.body.error); }
        }
        return fallback;
    }

    function channelOf(ac) {
        return ac === 'phone' ? 'phone' : 'email';
    }

    function bindRoot() {
        return doc.getElementById('userBindRoot');
    }

    function pageLoggedIn() {
        try {
            return parseInt(win.maccms && win.maccms.userId, 10) > 0;
        } catch (e) { return false; }
    }

    function requireAuthMsg() {
        if (pageLoggedIn()) {
            return lang(
                'user_api_relogin_refresh',
                '登录状态已过期，请刷新页面后重试',
                'Session expired; refresh the page and try again'
            );
        }
        return lang('string_login', '请先登录', 'Please log in');
    }

    function syncBearer() {
        var Auth = getAuth();
        if (Auth && typeof Auth.bootstrapPageBearer === 'function') {
            Auth.bootstrapPageBearer();
        }
    }

    function sendBindCode(ac, to) {
        syncBearer();
        var Auth = getAuth();
        if (!Auth || typeof Auth.apiJson !== 'function') {
            return Promise.resolve({ code: 0, msg: requireAuthMsg() });
        }
        if (!Auth.getToken()) {
            return Promise.resolve({ code: 0, msg: requireAuthMsg() });
        }
        return Auth.apiJson('/api/user/bind/send-code', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ channel: channelOf(ac), target: to })
        }).then(function (r) {
            if (r.ok && r.body && r.body.status === 'ok') {
                return { code: 1, msg: apiMsg(r, lang('string_login_yzm', '验证码已发送', 'Code sent')) };
            }
            if (r.status === 401 && typeof Auth.bootstrapPageBearer === 'function') {
                Auth.clearToken();
                Auth.bootstrapPageBearer();
                if (Auth.getToken()) {
                    return Auth.apiJson('/api/user/bind/send-code', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ channel: channelOf(ac), target: to })
                    }).then(function (r2) {
                        if (r2.ok && r2.body && r2.body.status === 'ok') {
                            return { code: 1, msg: apiMsg(r2, lang('string_login_yzm', '验证码已发送', 'Code sent')) };
                        }
                        return { code: 0, msg: apiMsg(r2, lang('string_load_err', '发送失败', 'Send failed')) };
                    });
                }
            }
            return { code: 0, msg: apiMsg(r, lang('string_load_err', '发送失败', 'Send failed')) };
        }).catch(function () {
            return { code: 0, msg: lang('string_load_err', '网络错误', 'Network error') };
        });
    }

    function submitBind(ac, to, code, pwd) {
        syncBearer();
        var Auth = getAuth();
        if (!Auth || typeof Auth.apiJson !== 'function') {
            return Promise.resolve({ code: 0, msg: requireAuthMsg() });
        }
        if (!Auth.getToken()) {
            return Promise.resolve({ code: 0, msg: requireAuthMsg() });
        }
        return Auth.apiJson('/api/user/bind', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                channel: channelOf(ac),
                target: to,
                code: code,
                password: pwd
            })
        }).then(function (r) {
            if (r.ok && r.body && r.body.status === 'ok') {
                return { code: 1, msg: lang('model/user/update_bind_ok', '绑定成功', 'Bound successfully') };
            }
            return { code: 0, msg: apiMsg(r, lang('string_load_err', '绑定失败', 'Bind failed')) };
        }).catch(function () {
            return { code: 0, msg: lang('string_load_err', '网络错误', 'Network error') };
        });
    }

    function validateTarget(ac, to) {
        if (ac === 'email') {
            if (!/^([a-zA-Z0-9]+[_|\\_|\\.]?)*[a-zA-Z0-9]+@([a-zA-Z0-9]+[_|\\_|\\.]?)*[a-zA-Z0-9]+\.[a-zA-Z]{2,3}$/.test(to)) {
                notify(lang('string_login_yxgscw', '邮箱格式不正确', 'The mailbox format is incorrect'));
                return false;
            }
        } else if (ac === 'phone') {
            if (!/^[1][0-9]{10}$/.test(to)) {
                notify(lang('string_login_sjhcw', '手机号格式不正确', 'Incorrect mobile phone number format'));
                return false;
            }
        } else {
            notify(lang('string_login_cscw', '参数错误', 'Parameter error'));
            return false;
        }
        return true;
    }

    function startCountdown(btn) {
        var left = 60;
        function tick() {
            if (left <= 0) {
                btn.disabled = false;
                btn.value = lang('string_login_yzm', '获取验证码', 'Get code');
                return;
            }
            btn.disabled = true;
            btn.value = lang('string_login_cxfs', '重新发送', 'Resend') + '(' + left + ')';
            left -= 1;
            win.setTimeout(tick, 1000);
        }
        tick();
    }

    function infoUrl(root) {
        var fromRoot = root && root.getAttribute('data-url-info');
        if (fromRoot) { return fromRoot; }
        ML = win.MacMemberList || ML;
        if (ML && ML.memberUrl) {
            return String(ML.memberUrl('info', false)).replace(/\.html$/, '');
        }
        return (win.macPath || String)('/user/info');
    }

    doc.addEventListener('click', function (e) {
        var t = e.target;
        if (!t || !t.closest) { return; }

        var root = bindRoot();
        if (!root || String(root.getAttribute('data-readonly') || '') === '1') { return; }

        var form = doc.getElementById('fm');
        if (!form || !root.contains(form)) { return; }

        var sendBtn = t.closest('#btn_bind_send');
        if (sendBtn && root.contains(sendBtn)) {
            e.preventDefault();
            var ac = (form.querySelector('[name="ac"]') || {}).value;
            var to = String((form.querySelector('[name="to"]') || {}).value || '').trim();
            if (!validateTarget(ac, to)) { return; }
            sendBtn.disabled = true;
            sendBindCode(ac, to).then(function (res) {
                notify((res && res.msg) || '');
                if (res && Number(res.code) === 1) {
                    startCountdown(sendBtn);
                } else {
                    sendBtn.disabled = false;
                }
            });
            return;
        }

        var submitBtn = t.closest('#btn_submit');
        if (submitBtn && root.contains(submitBtn)) {
            e.preventDefault();
            var ac2 = (form.querySelector('[name="ac"]') || {}).value;
            var to2 = String((form.querySelector('[name="to"]') || {}).value || '').trim();
            if (!validateTarget(ac2, to2)) { return; }

            var code = String((form.querySelector('[name="code"]') || {}).value || '').trim();
            if (!code) {
                notify(lang('string_login_sryzm', '请输入验证码！', 'Please enter the verification code'));
                return;
            }
            var pwd = String((form.querySelector('[name="user_pwd"]') || {}).value || '').trim();
            if (!pwd) {
                notify(lang('user_place_current_pwd', '请输入当前密码', 'Please enter current password'));
                return;
            }

            submitBtn.disabled = true;
            submitBtn.value = lang('string_auth_loading', '加载中...', 'Loading...');
            submitBind(ac2, to2, code, pwd).then(function (res) {
                notify((res && res.msg) || '');
                if (res && Number(res.code) === 1) {
                    win.location.href = infoUrl(root);
                }
            }).finally(function () {
                submitBtn.disabled = false;
                submitBtn.value = lang('confirm_binding', '确认绑定', 'Confirm');
            });
        }
    }, true);
})(window, document);
