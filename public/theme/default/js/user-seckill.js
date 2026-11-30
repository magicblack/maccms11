// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

/**
 * 限时秒杀条与弹层。
 *
 * 挂载点 `#mac-user-seckill`（升级页「升级VIP」页签）：有进行中的活动才显示摘要条（场次数、最低价、最近一场倒计时），点开弹层列出各场
 * 原价/秒杀价/剩余库存/距结束倒计时，「立即抢」直接用金币开通 VIP。活动到点后自动重新拉列表。
 *
 * 数据走原生端点（v11 前台会员登录态是原生 token，`api.php/seckill/*` 识别不了）：`GET /api/seckills`、
 * `POST /api/seckills/{id}/purchase`。原生列表给的是 `end_at`（站点时区 `Asia/Shanghai` 的 `Y-m-d H:i:s`）而不是 v10 的
 * `countdown` 秒数，这里按 +08:00 解析，并用响应头 `Date` 校正本机时钟偏差，倒计时与 v10 一样以服务端时间为准。
 */
(function (win, doc) {
    'use strict';
    if (win.MacUserSeckill) return;

    var OVERLAY_ID = 'mac-seckill-overlay';

    function api(url, options) {
        var Auth = win.MacUserAuth;
        if (!Auth || typeof Auth.apiJson !== 'function' || !Auth.getToken()) {
            return Promise.resolve({ ok: false, status: 401, body: null });
        }
        return Auth.apiJson(url, options);
    }

    function esc(v) {
        return String(v == null ? '' : v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    /** 语言包有该键用语言包，否则按旧标记回退中/英；vars 替换 {name}。 */
    function t(key, zh, en, vars) {
        var s = (typeof MAC !== 'undefined' && MAC.GetLang) ? MAC.GetLang(key, vars) : '';
        if (s) return s;
        s = String(win.localStorage && localStorage.getItem('lang')) === '1' ? en : zh;
        return vars ? String(s).replace(/\{(\w+)\}/g, function (m, k) { return k in vars ? String(vars[k]) : m; }) : s;
    }

    function sheet(type, msg) {
        var m = String(msg || '');
        if (typeof MAC !== 'undefined' && MAC.Pop && typeof MAC.Pop.StatusSheet === 'function') {
            MAC.Pop.StatusSheet(type === 'success' ? { type: 'success', message: m, hideOkButton: true, autoCloseMs: 2200 } : { type: 'error', message: m });
        } else if (typeof MAC !== 'undefined' && MAC.alert) {
            MAC.alert(m);
        } else {
            win.alert(m);
        }
    }

    function goLogin() {
        var root = doc.querySelector('[data-url-login]');
        var url = (root && root.getAttribute('data-url-login')) || '/user/login';
        win.location.href = url + (url.indexOf('?') >= 0 ? '&' : '?') + 'url=' + encodeURIComponent(win.location.href || '/');
    }

    function pad(n) {
        return n < 10 ? '0' + n : String(n);
    }

    /** 毫秒 → `[HH:]MM:SS.cc`（v10 同格式）。 */
    function fmt(ms) {
        ms = Math.max(0, Math.floor(Number(ms) || 0));
        var s = Math.floor(ms / 1000);
        var cs = Math.floor(ms % 1000 / 10);
        var h = Math.floor(s / 3600);
        var m = Math.floor(s % 3600 / 60);
        var r = s % 60;
        return (h > 0 ? pad(h) + ':' + pad(m) + ':' + pad(r) : pad(m) + ':' + pad(r)) + '.' + pad(cs);
    }

    /** 服务端时间 − 本机时间（毫秒），取不到响应头 `Date` 时为 0。 */
    function skewOf(headers) {
        var d = headers && typeof headers.get === 'function' ? Date.parse(headers.get('Date') || '') : NaN;
        return isNaN(d) ? 0 : d - Date.now();
    }

    function remaining(row) {
        return Math.max(0, (Number(row.total) || 0) - (Number(row.sold) || 0));
    }

    function limitReached(row) {
        return !!row && (row.limit_reached === true || Number(row.limit_reached) === 1);
    }

    function markLimitReached(list, id) {
        for (var i = 0; i < list.length; i++) {
            if (Number(list[i].id) !== Number(id)) continue;
            list[i].purchased_count = Math.max(Number(list[i].purchased_count) || 0, Number(list[i].per_user) || 1);
            list[i].limit_reached = true;
            break;
        }
    }

    function alreadyBoughtText() {
        return t('string_seckill_already_bought', '您已秒杀过该活动，不能重复参与', 'You have already claimed this flash sale and cannot claim it again.');
    }

    /** 原生行 → 带本机时钟下的结束时刻 `_endsAt`。 */
    function withEnds(items, skew) {
        return items.map(function (r) {
            var end = Date.parse(String(r.end_at || '').replace(' ', 'T') + '+08:00');
            r._endsAt = isNaN(end) ? 0 : end - skew;
            return r;
        });
    }

    function buyableCount(list) {
        var n = 0;
        for (var i = 0; i < list.length; i++) if (remaining(list[i]) > 0 && !limitReached(list[i])) n++;
        return n;
    }

    /** 摘要条展示的那一场：有库存的里面秒杀价最低的（v10 同规则）。 */
    function cheapest(list) {
        var best = null;
        for (var i = 0; i < list.length; i++) {
            var r = list[i];
            if (remaining(r) < 1 || limitReached(r)) continue;
            if (!best || (Number(r.price_points) || 0) < (Number(best.price_points) || 0)) best = r;
        }
        return best || list[0] || null;
    }

    function okText(data) {
        var p = data && Number(data.price_points) || 0;
        return p > 0
            ? t('string_seckill_ok_pts', '抢购成功，已扣 {p} 金币，会员权益已到账', 'Success! {p} points used. VIP unlocked.', {p: p})
            : t('string_seckill_ok', '抢购成功，会员权益已到账', 'Success! VIP unlocked.');
    }

    function Bar(el) {
        this.el = el;
        this.open = false;
        this.list = [];
        this._tick = null;
        this._overlay = null;
        this._onKey = null;
        this._pendingReload = false;
        this._lastAutoReloadAt = 0;
    }

    Bar.prototype.mount = function () {
        var self = this;
        this.el.setAttribute('hidden', '');
        this.el.innerHTML = '<button type="button" class="mac-seckill-bar" data-seckill-open aria-haspopup="dialog"><span class="mac-seckill-bar__copy">'
            + '<span class="mac-seckill-bar__title-row"><span class="mac-seckill-bar__title">' + esc(t('string_seckill_title', '限时秒杀 · 金币抢 VIP', 'Flash sale · VIP with coins')) + '</span>'
            + '<span class="mac-seckill-bar__cd mac-seckill-countdown" data-seckill-bar-cd data-ends-at="0" hidden>00:00.00</span></span>'
            + '<span class="mac-seckill-bar__sub" data-seckill-sub>' + esc(t('string_loading', _L('string_topic_feed_loading', '加载中…'), 'Loading…')) + '</span></span>'
            + '<span class="mac-seckill-bar__action">' + esc(t('string_seckill_view', '查看', 'View')) + '<span class="mac-seckill-bar__badge" data-seckill-badge hidden>0</span></span></button>';
        this.ensureOverlay();
        this.el.addEventListener('click', function (e) {
            var n = e.target;
            if (n && n.closest && n.closest('[data-seckill-open]')) self.showModal();
        });
    };

    Bar.prototype.setVisible = function (on) {
        if (on) {
            this.el.removeAttribute('hidden');
            return;
        }
        this.el.setAttribute('hidden', '');
        this.stopTick();
        if (this.open) this.hideModal();
    };

    Bar.prototype.ensureOverlay = function () {
        var self = this;
        var ov = doc.getElementById(OVERLAY_ID);
        if (!ov) {
            ov = doc.createElement('div');
            ov.id = OVERLAY_ID;
            ov.className = 'mac-seckill-overlay';
            ov.setAttribute('hidden', '');
            ov.innerHTML = '<div class="mac-seckill-modal" role="dialog" aria-modal="true" aria-labelledby="mac-seckill-modal-title"><div class="mac-seckill-modal__hd"><div>'
                + '<h3 class="mac-seckill-modal__title" id="mac-seckill-modal-title">' + esc(t('string_seckill_title', '限时秒杀 · 金币抢 VIP', 'Flash sale · VIP with coins')) + '</h3>'
                + '<p class="mac-seckill-modal__sub" data-seckill-modal-sub></p></div>'
                + '<button type="button" class="mac-seckill-modal__close" data-seckill-close aria-label="Close">×</button></div>'
                + '<div class="mac-seckill-modal__bd" data-seckill-body><div class="mac-seckill-loading">' + esc(t('string_loading', _L('string_topic_feed_loading', '加载中…'), 'Loading…')) + '</div></div></div>';
            doc.body.appendChild(ov);
        }
        this._overlay = ov;
        if (ov.getAttribute('data-bound')) return;
        ov.setAttribute('data-bound', '1');
        ov.addEventListener('click', function (e) {
            var n = e.target;
            if (!n || !n.closest) return;
            if (n === ov || n.closest('[data-seckill-close]')) {
                self.hideModal();
                return;
            }
            var b = n.closest('[data-seckill-buy]');
            if (b && !b.disabled) self.buy(Number(b.getAttribute('data-seckill-buy')) || 0, b);
        });
    };

    Bar.prototype.updateBarCd = function (row) {
        var cd = this.el.querySelector('[data-seckill-bar-cd]');
        if (!cd) return;
        var end = row && row._endsAt ? Number(row._endsAt) : 0;
        var left = end > 0 ? end - Date.now() : 0;
        if (!row || left < 1) {
            cd.setAttribute('hidden', '');
            cd.setAttribute('data-ends-at', '0');
            cd.textContent = '00:00.00';
            return;
        }
        cd.removeAttribute('hidden');
        cd.setAttribute('data-ends-at', String(end));
        cd.textContent = fmt(left);
    };

    Bar.prototype.updateBar = function (list) {
        var sub = this.el.querySelector('[data-seckill-sub]');
        var badge = this.el.querySelector('[data-seckill-badge]');
        var n = buyableCount(list);
        var best = cheapest(list);
        if (!list.length) {
            if (sub) sub.textContent = t('string_seckill_none', '暂无秒杀活动', 'No flash sales');
            if (badge) badge.setAttribute('hidden', '');
            this.updateBarCd(null);
            return;
        }
        if (badge) {
            badge.textContent = String(list.length);
            badge.removeAttribute('hidden');
        }
        this.updateBarCd(best);
        if (sub) {
            var allBought = list.every(limitReached);
            sub.textContent = (best.name || '') + ' · ' + t('string_seckill_from', '低至', 'From') + ' ' + (best.price_points || '') + t('string_jf', '金币', 'coins')
                + (n
                    ? ' · ' + t('string_seckill_buyable', '{n} 场可抢', '{n} available', {n: n})
                    : ' · ' + (allBought
                        ? t('string_seckill_bought', '已秒杀', 'Claimed')
                        : t('string_seckill_all_sold', '已抢完', 'Sold out')));
        }
    };

    Bar.prototype.showModal = function () {
        var self = this;
        this.ensureOverlay();
        this.open = true;
        doc.body.appendChild(this._overlay);
        this._overlay.removeAttribute('hidden');
        win.requestAnimationFrame(function () { self._overlay.classList.add('is-open'); });
        doc.documentElement.style.overflow = 'hidden';
        this._onKey = function (e) { if (e.key === 'Escape') self.hideModal(); };
        doc.addEventListener('keydown', this._onKey);
        this.load(true);
    };

    Bar.prototype.hideModal = function () {
        if (!this._overlay) return;
        this.open = false;
        this._overlay.classList.remove('is-open');
        doc.documentElement.style.overflow = '';
        if (this._onKey) {
            doc.removeEventListener('keydown', this._onKey);
            this._onKey = null;
        }
        var ov = this._overlay;
        setTimeout(function () { if (!ov.classList.contains('is-open')) ov.setAttribute('hidden', ''); }, 240);
    };

    Bar.prototype.load = function (render) {
        var self = this;
        var body = this._overlay && this._overlay.querySelector('[data-seckill-body]');
        function msg(text) {
            if (render && body) body.innerHTML = '<div class="mac-seckill-empty">' + esc(text) + '</div>';
        }
        if (render && body) body.innerHTML = '<div class="mac-seckill-loading">' + esc(t('string_loading', _L('string_topic_feed_loading', '加载中…'), 'Loading…')) + '</div>';
        return api('/api/seckills?per_page=100').then(function (r) {
            self._pendingReload = false;
            if (r.status === 401) {
                // 未登录：摘要条本来就不显示；用户点开过弹层才跳登录（v10 1401 同处理）。
                if (render) {
                    msg(t('string_pay_login_first', _L('ui_8d24337bd0', '请先登录'), 'Please login'));
                    goLogin();
                } else {
                    self.setVisible(false);
                }
                return;
            }
            if (!r.ok || !r.body || r.body.status !== 'ok') {
                msg((r.body && r.body.message) || t('string_load_err', _L('js_866b795eae', '加载失败'), 'Failed'));
                self.setVisible(false);
                return;
            }
            var list = withEnds(r.body.data.items || [], skewOf(r.headers));
            self.list = list;
            if (!list.length) {
                self.setVisible(false);
                msg(t('string_seckill_none', '暂无秒杀活动', 'No flash sales'));
                return;
            }
            self.setVisible(true);
            self.updateBar(list);
            self.startTick();
            if (render) self.render(list);
        }).catch(function () {
            self._pendingReload = false;
            msg(t('string_network_err', '网络错误', 'Network error'));
        });
    };

    Bar.prototype.render = function (list) {
        var body = this._overlay && this._overlay.querySelector('[data-seckill-body]');
        var sub = this._overlay && this._overlay.querySelector('[data-seckill-modal-sub]');
        if (!body) return;
        if (sub) sub.textContent = list.length ? t('string_seckill_modal_sub', '共 {n} 场 · 用金币直接抢', '{n} events · pay with coins', {n: list.length}) : '';
        var out = ['<div class="mac-seckill-list" role="list">'];
        for (var i = 0; i < list.length; i++) {
            var r = list[i];
            var left = remaining(r);
            var total = Number(r.total) || 0;
            var sold = left < 1;
            var bought = limitReached(r);
            var pct = total > 0 ? Math.max(0, Math.min(100, Math.round(left / total * 100))) : 0;
            out.push('<article class="mac-seckill-card' + (bought ? ' is-bought' : sold ? ' is-soldout' : '') + '" data-seckill-id="' + esc(String(r.id)) + '" role="listitem">');
            out.push('<div class="mac-seckill-card__top"><div class="mac-seckill-card__name">' + esc(r.name || '') + '</div>');
            if (!bought) {
                out.push(sold
                    ? '<span class="mac-seckill-card__tag mac-seckill-card__tag--sold">' + esc(t('string_seckill_soldout', '已抢完', 'Sold out')) + '</span>'
                    : '<span class="mac-seckill-card__tag">' + esc(t('string_seckill_hot', '抢购中', 'Live')) + '</span>');
            }
            out.push('</div>');
            out.push('<div class="mac-seckill-card__price">' + esc(t('string_seckill_origin', '原价', 'Was')) + ' <s>' + esc(String(r.origin_points)) + '</s> → <strong>'
                + esc(String(r.price_points)) + '</strong> ' + esc(t('string_jf', '金币', 'coins')) + '</div>');
            out.push('<div class="mac-seckill-card__meta"><div class="mac-seckill-card__stock">' + esc(t('string_seckill_stock', '剩余', 'Left')) + ' ' + left + ' / ' + total
                + '<div class="mac-seckill-card__stock-track"><div class="mac-seckill-card__stock-fill" style="width:' + pct + '%"></div></div></div>');
            out.push('<span>' + esc(t('string_seckill_ends', '距结束', 'Ends in')) + ' <span class="mac-seckill-countdown" data-ends-at="' + Number(r._endsAt || 0) + '">'
                + fmt((r._endsAt || 0) - Date.now()) + '</span></span></div>');
            out.push(bought
                ? '<button type="button" class="mac-seckill-card__btn" disabled>' + esc(t('string_seckill_bought', '已秒杀', 'Claimed')) + '</button>'
                : sold
                    ? '<button type="button" class="mac-seckill-card__btn" disabled>' + esc(t('string_seckill_soldout', '已抢完', 'Sold out')) + '</button>'
                    : '<button type="button" class="mac-seckill-card__btn" data-seckill-buy="' + esc(String(r.id)) + '">' + esc(t('string_seckill_buy', '立即抢', 'Buy now')) + '</button>');
            out.push('</article>');
        }
        out.push('</div>');
        body.innerHTML = out.join('');
    };

    Bar.prototype.startTick = function () {
        var self = this;
        this.stopTick();
        this._tick = setInterval(function () {
            var now = Date.now();
            var ended = false;
            for (var i = 0; i < self.list.length; i++) {
                var ends = Number(self.list[i]._endsAt) || 0;
                if (ends > 0 && ends - now <= 0) ended = true;
            }
            self.updateBarCd(cheapest(self.list));
            if (self.open && self._overlay) {
                Array.prototype.forEach.call(self._overlay.querySelectorAll('.mac-seckill-countdown[data-ends-at]'), function (n) {
                    var endsAt = Number(n.getAttribute('data-ends-at')) || 0;
                    if (endsAt < 1) return;
                    var left = Math.max(0, endsAt - now);
                    n.textContent = fmt(left);
                    if (left <= 0) ended = true;
                });
            }
            if (ended && !self._pendingReload) {
                // 异常数据/接口缓存可能继续返回已结束项；限频避免持续请求导致弹层反复闪“加载中”。
                var minGap = self.open ? 2000 : 15000;
                if (now - self._lastAutoReloadAt < minGap) return;
                self._lastAutoReloadAt = now;
                self._pendingReload = true;
                self.load(!!self.open);
            }
        }, 50);
    };

    Bar.prototype.stopTick = function () {
        if (this._tick) {
            clearInterval(this._tick);
            this._tick = null;
        }
    };

    Bar.prototype.buy = function (id, btn) {
        var self = this;
        if (id < 1) return;
        for (var j = 0; j < this.list.length; j++) {
            if (Number(this.list[j].id) === Number(id) && limitReached(this.list[j])) {
                sheet('error', alreadyBoughtText());
                return;
            }
        }
        if (btn) {
            btn.disabled = true;
            btn.textContent = t('string_pay_ing', _L('js_2fb90b0535', '处理中...'), 'Processing...');
        }
        api('/api/seckills/' + id + '/purchase', { method: 'POST' }).then(function (r) {
            if (r.status === 401) {
                goLogin();
                return;
            }
            if (!r.ok || !r.body || r.body.status !== 'ok') {
                if (r.body && r.body.error === 'seckill_limit_exceeded') {
                    markLimitReached(self.list, id);
                    self.render(self.list);
                    sheet('error', alreadyBoughtText());
                    self.load(true);
                    return;
                }
                sheet('error', (r.body && r.body.message) || t('string_seckill_fail', '抢购失败', 'Failed'));
                self.load(true);
                return;
            }
            sheet('success', okText(r.body.data));
            self.hideModal();
            // 会员组/金币都变了，升级页其余部分是服务端渲染的，整页刷新（v10 无 `macReloadUpgradeData` 时同处理）。
            setTimeout(function () { win.location.reload(); }, 800);
        }).catch(function () {
            sheet('error', t('string_network_err', '网络错误', 'Network error'));
        }).then(function () {
            if (btn && self.open) {
                btn.disabled = false;
                btn.textContent = t('string_seckill_buy', '立即抢', 'Buy now');
            }
        });
    };

    function init() {
        var el = doc.getElementById('mac-user-seckill');
        if (!el || win.MacUserSeckill._instance) return;
        var bar = new Bar(el);
        bar.mount();
        win.MacUserSeckill._instance = bar;
        bar.load(false);
    }

    win.MacUserSeckill = {
        init: init,
        open: function () {
            if (win.MacUserSeckill._instance) win.MacUserSeckill._instance.showModal();
        },
        _instance: null
    };

    if (doc.readyState === 'loading') doc.addEventListener('DOMContentLoaded', init); else init();
})(window, document);
