/**
 * kanju 主题 · 统一支付弹层
 *
 * 复用后台已有交易接口：pay-config / orders / groups/upgrade /
 * content/unlock。入口在设置弹层和内容解锁卡，前端只负责展示与调用，
 * 不改后端业务口径。
 */
(function () {
    'use strict';

    var PAY_LOADING = '__kanjuPayLoading';
    var DEFAULT_AMOUNTS = [10, 50, 100];
    var STATE = {};
    var PAY_TYPES = [];
    var SETTINGS_PREPARED = false;
    var METHOD_ICONS = {
        alipay: '<path d="M4 12h4l2-5 3 10 2-5h5"/>',
        weixin: '<path d="M9.5 4C6.5 4 4 5.7 4 7.9c0 1.2.7 2.3 1.7 3L5 13l2.4-1.2c.6.2 1.3.3 2.1.3h.6C9.4 10.4 11.5 9 14 9c.2 0 .3 0 .5.1C13.7 6 11.8 4 9.5 4Z"/><path d="M20.5 11.7c0-2-2.2-3.6-5-3.6s-5 1.6-5 3.6 2.2 3.6 5 3.6c.6 0 1.1-.1 1.6-.2l1.7.9-.5-1.6c1-.6 1.7-1.5 1.7-2.7Z"/>',
        epay: '<rect x="4" y="5" width="16" height="14" rx="3"/><path d="M4 10h16"/><path d="M8 15h3"/>',
        jeepay: '<path d="M4 8.5 12 4l8 4.5v7L12 20l-8-4.5z"/><path d="m4 8.5 8 4.5 8-4.5"/><path d="M12 13v7"/>',
        codepay: '<path d="M8 8a4 4 0 0 1 8 0"/><rect x="5" y="8" width="14" height="11" rx="2"/><path d="M12 13v3"/>',
        zhapay: '<path d="M12 3 4 7v6c0 5 3.5 7.5 8 8 4.5-.5 8-3 8-8V7z"/><path d="m9 12 2 2 4-4"/>'
    };
    var CHECK_ICON = '<svg class="k-pay__check" viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12.5 4.5 4.5L19 7.5"/></svg>';

    function t(key, fallback) {
        if (window.__kanjuLabel) return window.__kanjuLabel(key, fallback);
        return fallback || key;
    }

    function toast(message) {
        if (window.kanjuToast) window.kanjuToast(message);
    }

    function esc(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function methodIcon(code) {
        var body = METHOD_ICONS[String(code || '').toLowerCase()] || METHOD_ICONS.epay;
        return '<svg class="k-pay__method-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + body + '</svg>';
    }

    function token() {
        if (window.__kanjuBearer) return window.__kanjuBearer;
        try {
            return localStorage.getItem('mac_user_token') || '';
        } catch (error) {
            return '';
        }
    }

    function apiFetch(url, options) {
        var opts = options || {};
        var headers = Object.assign({ Accept: 'application/json' }, opts.headers || {});
        var bearer = token();
        if (bearer) headers.Authorization = 'Bearer ' + bearer;
        if (opts.body && typeof opts.body !== 'string') {
            headers['Content-Type'] = 'application/json';
            opts.body = JSON.stringify(opts.body);
        }
        opts.headers = headers;
        opts.credentials = 'same-origin';
        return fetch(url, opts).then(function (response) {
            return response.json().catch(function () { return null; }).then(function (body) {
                if (!response.ok || !body || body.status !== 'ok') {
                    var error = new Error('api');
                    error.body = body;
                    error.status = response.status;
                    throw error;
                }
                return body.data;
            });
        });
    }

    function messageOf(error, fallback) {
        return error && error.body && error.body.message ? error.body.message : fallback;
    }

    function applyPayEnabled(enabled) {
        if (enabled) document.documentElement.removeAttribute('data-k-pay-disabled');
        else document.documentElement.setAttribute('data-k-pay-disabled', '1');
    }

    function loginPath() {
        var match = window.location.pathname.match(/^\/(zh-Hant|en|ja|ko|de|es|fr|pt)(?=\/|$)/);
        return (match ? '/' + match[1] : '') + '/user/login';
    }

    function isAuthed() {
        return document.documentElement.getAttribute('data-k-auth') === 'user';
    }

    function openLogin(trigger) {
        toast(t('pay_login_required', '请先登录'));
        if (!window.kanjuOverlay || typeof window.kanjuOverlay.open !== 'function') {
            window.location.href = loginPath();
            return;
        }
        window.kanjuOverlay.open('login', undefined, trigger);
    }

    function openPay(tab, trigger) {
        if (!isAuthed()) {
            openLogin(trigger);
            return;
        }
        if (!window.kanjuOverlay) return;
        window.kanjuOverlay.open('pay', undefined, trigger);
        var panel = document.querySelector('[data-k-ov="pay"]');
        if (panel && window.kanjuPay) {
            window.kanjuPay.activate(tab || 'points');
            window.kanjuPay.rememberTrigger(trigger);
        }
    }

    function setError(panel, message) {
        var box = panel.querySelector('[data-k-pay-error]');
        if (!box) return;
        box.textContent = message || '';
        box.hidden = !message;
    }

    function setPlanError(panel, message) {
        var box = panel.querySelector('[data-k-pay-plan-error]');
        if (!box) return;
        box.textContent = message || '';
        box.hidden = !message;
    }

    function downloadGroups() {
        var url = location.origin + '/api.php/payment/get_groups';
        return fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(function (response) { return response.json(); })
            .then(function (data) {
                var rows = data && (data.info || data.data || data.groups);
                return Array.isArray(rows) ? rows : [];
            });
    }

    function groupRows(groups) {
        return (groups || []).filter(function (group) {
            var id = parseInt(group.group_id || group.id, 10) || 0;
            return id > 2;
        });
    }

    function durationPoints(group, duration) {
        if (!group) return 0;
        if (group.prices && group.prices[duration]) return parseInt(group.prices[duration].points, 10) || 0;
        return parseInt(group['points_' + duration] || group['group_points_' + duration], 10) || 0;
    }

    function renderAmounts(panel, cfg) {
        var host = panel.querySelector('[data-k-pay-amounts]');
        if (!host) return;
        var min = Math.max(1, Math.ceil(Number(cfg.min) || 1));
        var inner = panel.matches('[data-k-pay-root]') ? panel : panel.querySelector('[data-k-pay-root]');
        panel.setAttribute('data-k-pay-min', String(min));
        if (inner) inner.setAttribute('data-k-pay-min', String(min));
        var amounts = DEFAULT_AMOUNTS.filter(function (amount) { return amount >= min; });
        if (!amounts.length) amounts = [min];
        host.innerHTML = amounts.map(function (amount, index) {
            return '<button type="button" class="k-pay__amount' + (index === 0 ? ' is-active' : '') + '" data-k-pay-amount-value="' + amount + '" role="radio" aria-checked="' + (index === 0 ? 'true' : 'false') + '">' +
                '<strong>' + amount + '</strong><span>' + t('pay_points_unit', '{n} points').replace('{n}', String(amount * (parseInt(cfg.scale, 10) || 1))) + '</span></button>';
        }).join('');
        var input = panel.querySelector('[data-k-pay-amount]');
        if (input) {
            input.min = String(min);
            input.value = String(amounts[0]);
        }
    }

    function renderMethods(panel, cfg) {
        var host = panel.querySelector('[data-k-pay-methods]');
        if (!host) return;
        var types = cfg.pay_types || [];
        PAY_TYPES = types;
        if (!types.length) {
            host.innerHTML = '';
            setError(panel, t('pay_no_channel', 'No payment method available'));
            return;
        }
        host.innerHTML = types.map(function (type, index) {
            var active = index === 0;
            return '<button type="button" class="k-pay__method' + (active ? ' is-active' : '') + '" data-k-pay-method="' + esc(type.code) + '" role="radio" aria-checked="' + (active ? 'true' : 'false') + '">' +
                methodIcon(type.code) +
                '<span class="k-pay__method-name">' + esc(type.name || type.code) + '</span>' +
                (active ? '<span class="k-pay__method-state">' + esc(t('pay_selected', '已选择')) + '</span>' : '') +
                CHECK_ICON +
                '</button>';
        }).join('');
        renderSubMethods(panel, types[0]);
    }

    function renderSubMethods(panel, type) {
        var host = panel.querySelector('[data-k-pay-submethods]');
        if (!host) return;
        var subs = type && Array.isArray(type.sub_types) ? type.sub_types : [];
        if (!subs.length) {
            host.innerHTML = '';
            host.hidden = true;
            return;
        }
        host.innerHTML = subs.map(function (sub, index) {
            var label = sub.label_key ? t(sub.label_key, sub.label || sub.value) : (sub.label || sub.value);
            var active = index === 0;
            return '<button type="button" class="k-pay__submethod' + (active ? ' is-active' : '') + '" data-k-pay-subtype="' + esc(sub.value) + '" role="radio" aria-checked="' + (active ? 'true' : 'false') + '">' +
                '<span class="k-pay__submethod-dot" aria-hidden="true"></span>' +
                '<span class="k-pay__submethod-name">' + esc(label) + '</span>' +
                CHECK_ICON +
                '</button>';
        }).join('');
        host.hidden = false;
    }

    function renderPlans(panel, groups) {
        var host = panel.querySelector('[data-k-pay-plans]');
        if (!host) return;
        var rows = groupRows(groups);
        if (!rows.length || !window.kanjuPayPlans) {
            host.innerHTML = '';
            setPlanError(panel, t('pay_no_plans', 'No membership plans available'));
            return;
        }
        host.innerHTML = window.kanjuPayPlans.build(rows, t);
        if (!host.innerHTML) setPlanError(panel, t('pay_no_plans', 'No membership plans available'));
    }

    function payAmountMin(panel) {
        var configuredMin = Number(panel.getAttribute('data-k-pay-min'));
        var input = panel.querySelector('[data-k-pay-amount]');
        return Math.max(1, Math.ceil(configuredMin || Number(input && input.min) || 1));
    }

    function clampPayAmount(panel) {
        var input = panel.querySelector('[data-k-pay-amount]');
        if (!input) return payAmountMin(panel);
        var min = payAmountMin(panel);
        var current = parseInt(input.value, 10);
        if (!isFinite(current) || current < min) {
            input.value = String(min);
            clearPresetSelection(panel);
        }
        return min;
    }

    function selectedAmount(panel) {
        var active = panel.querySelector('.k-pay__amount.is-active');
        if (active) return parseInt(active.getAttribute('data-k-pay-amount-value'), 10) || 0;
        clampPayAmount(panel);
        var input = panel.querySelector('[data-k-pay-amount]');
        return parseInt(input && input.value, 10) || 0;
    }

    function selectedMethod(panel) {
        var active = panel.querySelector('.k-pay__method.is-active');
        return active ? active.getAttribute('data-k-pay-method') || '' : '';
    }

    function pollOrder(panel, code) {
        var url = panel.getAttribute('data-k-pay-order-query-url') || '/api/trade/orders/';
        var attempts = 0;
        var timer = window.setInterval(function () {
            attempts += 1;
            if (attempts > 60) {
                window.clearInterval(timer);
                return;
            }
            apiFetch(url + encodeURIComponent(code)).then(function (order) {
                if (Number(order.status) === 1) {
                    window.clearInterval(timer);
                    toast(t('pay_paid_reload', 'Payment successful; page will refresh'));
                    window.setTimeout(function () { window.location.reload(); }, 900);
                }
            }).catch(function () {});
        }, 2500);
    }

    function createOrder(panel) {
        clampPayAmount(panel);
        var amount = selectedAmount(panel);
        var method = selectedMethod(panel);
        if (!amount || !method) {
            setError(panel, t('pay_no_channel', 'No payment method available'));
            return;
        }
        var subEl = panel.querySelector('.k-pay__submethod.is-active');
        var payType = subEl ? subEl.getAttribute('data-k-pay-subtype') || '' : '';
        var button = panel.querySelector('[data-k-pay-submit]');
        if (!button || button.disabled) return;
        button.disabled = true;
        setError(panel, '');
        apiFetch(panel.getAttribute('data-k-pay-order-url') || '/api/trade/orders', {
            method: 'POST',
            body: payType ? { amount: amount, payment: method, pay_type: payType } : { amount: amount, payment: method }
        }).then(function (order) {
            toast(t('pay_order_created', 'Order created; complete payment in the new window'));
            if (order.pay_url) window.open(order.pay_url, '_blank', 'noopener');
            pollOrder(panel, order.code);
        }).catch(function (error) {
            setError(panel, messageOf(error, t('act_failed', 'Operation failed')));
        }).then(function () {
            button.disabled = false;
        });
    }

    function upgradeGroup(panel) {
        var plan = panel.querySelector('.k-pay__plan.is-active');
        var button = panel.querySelector('[data-k-pay-plan-submit]');
        if (!plan || !button || button.disabled) return;
        var groupId = parseInt(plan.getAttribute('data-k-pay-group'), 10) || 0;
        var duration = plan.getAttribute('data-k-pay-duration') || 'month';
        var key = 'u' + groupId + duration.charAt(0) + '-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 8);
        button.disabled = true;
        setPlanError(panel, '');
        apiFetch(panel.getAttribute('data-k-pay-group-upgrade-url') || '/api/trade/groups/upgrade', {
            method: 'POST',
            body: {
                group_id: groupId,
                duration: duration,
                idempotency_key: key.slice(0, 30)
            }
        }).then(function () {
            toast(t('pay_upgraded', 'Membership activated'));
            window.setTimeout(function () { window.location.reload(); }, 900);
        }).catch(function (error) {
            if (error.status === 401) {
                window.location.href = loginPath();
                return;
            }
            setPlanError(panel, messageOf(error, t('act_failed', 'Operation failed')));
        }).then(function () {
            button.disabled = false;
        });
    }

    function syncMembershipSummary(panel, me, groups) {
        var summary = document.querySelector('[data-k-pay-membership-summary]');
        if (!summary) return;
        var name = (me && (me.group_name || (me.primary_group && me.primary_group.name))) || '';
        var expire = me && me.vip_end_at ? String(me.vip_end_at).slice(0, 10) : '';
        if (name || expire) summary.textContent = [name, expire].filter(Boolean).join(' · ');
        else if (groupRows(groups).length) summary.textContent = t('set_membership_d', 'View benefits, join or renew');
    }

    function prepare(panel) {
        if (!panel || panel.getAttribute(PAY_LOADING) === '1') return Promise.resolve(panel);
        panel.setAttribute(PAY_LOADING, '1');
        if (STATE.ready) return Promise.resolve(panel).then(function () {
            panel.removeAttribute(PAY_LOADING);
            return panel;
        });
        var configUrl = panel.getAttribute('data-k-pay-config-url') || '/api/trade/pay-config';
        return Promise.all([
            apiFetch(configUrl),
            downloadGroups().catch(function () { return []; }),
            token() ? apiFetch('/api/auth/me').catch(function () { return null; }) : Promise.resolve(null)
        ]).then(function (results) {
            var cfg = results[0] || {};
            var groups = results[1];
            var me = results[2];
            applyPayEnabled(cfg.enabled !== false);
            var min = Math.max(1, Math.ceil(Number(cfg.min) || 1));
            var tip = panel.querySelector('[data-k-pay-min-tip]');
            if (tip) {
                tip.textContent = t('pay_min_tip', 'Minimum top-up {min}; 1 = {scale} points')
                    .replace('{min}', String(min))
                    .replace('{scale}', String(parseInt(cfg.scale, 10) || 1));
                tip.hidden = false;
            }
            renderAmounts(panel, cfg);
            renderMethods(panel, cfg);
            renderPlans(panel, groups);
            syncMembershipSummary(panel, me, groups);
            STATE.ready = true;
            return panel;
        }).catch(function (error) {
            setError(panel, messageOf(error, t('act_failed', 'Operation failed')));
            return panel;
        }).then(function () {
            panel.removeAttribute(PAY_LOADING);
            return panel;
        });
    }

    function prepareOnSettingsOpen() {
        if (SETTINGS_PREPARED || document.documentElement.getAttribute('data-k-pay-disabled') === '1') return;
        var panel = document.querySelector('[data-k-ov="pay"] [data-k-pay-root]');
        if (!panel) return;
        SETTINGS_PREPARED = true;
        prepare(panel);
    }

    function activate(tab) {
        var panel = document.querySelector('[data-k-ov="pay"]');
        if (!panel) return;
        var target = tab === 'membership' ? 'membership' : 'points';
        panel.querySelectorAll('[data-k-pay-tab]').forEach(function (button) {
            var on = button.getAttribute('data-k-pay-tab') === target;
            button.classList.toggle('is-active', on);
            button.setAttribute('aria-selected', on ? 'true' : 'false');
        });
        panel.querySelectorAll('[data-k-pay-pane]').forEach(function (pane) {
            var on = pane.getAttribute('data-k-pay-pane') === target;
            pane.classList.toggle('is-active', on);
            pane.hidden = !on;
        });
        var title = panel.querySelector('[data-k-pay-title]');
        if (title) title.textContent = target === 'membership' ? t('set_membership', 'Membership') : t('set_recharge', 'Top up points');
        prepare(panel);
    }

    function clearPresetSelection(panel) {
        panel.querySelectorAll('[data-k-pay-amount-value]').forEach(function (button) {
            button.classList.remove('is-active');
            button.setAttribute('aria-checked', 'false');
        });
    }

    function stepAmount(panel, direction) {
        var input = panel.querySelector('[data-k-pay-amount]');
        if (!input) return;
        var configuredMin = Number(panel.getAttribute('data-k-pay-min'));
        var min = Math.max(1, Math.ceil(configuredMin || Number(input.min) || 1));
        var current = parseInt(input.value, 10);
        if (!isFinite(current)) current = min;
        current += direction;
        if (current < min) current = min;
        input.value = String(current);
        clearPresetSelection(panel);
        input.dispatchEvent(new Event('input', { bubbles: true }));
    }

    function bind() {
        document.addEventListener('input', function (event) {
            var input = event.target.closest && event.target.closest('[data-k-pay-amount]');
            if (!input) return;
            var panel = input.closest('[data-k-pay-root]');
            if (panel) clearPresetSelection(panel);
        });
        document.addEventListener('focusout', function (event) {
            var input = event.target.closest && event.target.closest('[data-k-pay-amount]');
            if (!input) return;
            var panel = input.closest('[data-k-pay-root]');
            if (panel) clampPayAmount(panel);
        });
        document.addEventListener('click', function (event) {
            var opener = event.target.closest && event.target.closest('[data-k-open="settings"], [data-k-settings-open]');
            if (!opener) return;
            prepareOnSettingsOpen();
        }, true);
        document.addEventListener('click', function (event) {
            var opener = event.target.closest && event.target.closest('[data-k-pay-open]');
            if (opener) {
                event.preventDefault();
                openPay(opener.getAttribute('data-k-pay-open'), opener);
                return;
            }
            var panel = event.target.closest && event.target.closest('[data-k-pay-root]');
            if (!panel) return;
            var tab = event.target.closest('[data-k-pay-tab]');
            if (tab) {
                activate(tab.getAttribute('data-k-pay-tab'));
                return;
            }
            var step = event.target.closest && event.target.closest('[data-k-pay-step]');
            if (step) {
                event.preventDefault();
                stepAmount(panel, step.getAttribute('data-k-pay-step') === 'up' ? 1 : -1);
                return;
            }
            var amount = event.target.closest('[data-k-pay-amount-value]');
            if (amount) {
                panel.querySelectorAll('[data-k-pay-amount-value]').forEach(function (button) {
                    var on = button === amount;
                    button.classList.toggle('is-active', on);
                    button.setAttribute('aria-checked', on ? 'true' : 'false');
                });
                var input = panel.querySelector('[data-k-pay-amount]');
                if (input) input.value = amount.getAttribute('data-k-pay-amount-value');
                return;
            }
            var method = event.target.closest('[data-k-pay-method]');
            if (method) {
                panel.querySelectorAll('[data-k-pay-method]').forEach(function (button) {
                    var on = button === method;
                    button.classList.toggle('is-active', on);
                    button.setAttribute('aria-checked', on ? 'true' : 'false');
                    var state = button.querySelector('.k-pay__method-state');
                    if (state) state.textContent = on ? t('pay_selected', '已选择') : '';
                });
                var selectedCode = method.getAttribute('data-k-pay-method');
                var selectedType = null;
                for (var i = 0; i < PAY_TYPES.length; i++) {
                    if (PAY_TYPES[i] && PAY_TYPES[i].code === selectedCode) { selectedType = PAY_TYPES[i]; break; }
                }
                renderSubMethods(panel, selectedType);
                return;
            }
            var submethod = event.target.closest('[data-k-pay-subtype]');
            if (submethod) {
                markSubMethod(panel, submethod);
                return;
            }
            var plan = event.target.closest('[data-k-pay-group]');
            if (plan) {
                panel.querySelectorAll('[data-k-pay-group]').forEach(function (button) {
                    var on = button === plan;
                    button.classList.toggle('is-active', on);
                    button.setAttribute('aria-checked', on ? 'true' : 'false');
                });
                return;
            }
            if (event.target.closest('[data-k-pay-submit]')) createOrder(panel);
            else if (event.target.closest('[data-k-pay-plan-submit]')) upgradeGroup(panel);
        });
    }

    function markSubMethod(panel, selected) {
        panel.querySelectorAll('[data-k-pay-subtype]').forEach(function (button) {
            var on = button === selected;
            button.classList.toggle('is-active', on);
            button.setAttribute('aria-checked', on ? 'true' : 'false');
        });
    }

    window.kanjuPay = {
        activate: activate,
        prepare: prepare,
        prepareOnSettingsOpen: prepareOnSettingsOpen,
        rememberTrigger: function () {},
        open: openPay
    };

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', bind);
    else bind();
}());
