// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

/**
 * 会员优惠券面板。
 *
 * 挂载点：`#mac-user-coupon-panel`（升级页「充值」页签，金额取 `#price_input`）、`#mac-user-coupon-panel-vip`（「升级VIP」页签，
 * 金额取所选套餐的金币 `data-points`）、`#mac-user-coupon-panel-modal`（充值弹层，金额取 `#rcPriceInput`）。每个挂载点渲染「优惠券」
 * 摘要条，点开弹层分「可领取」「我的券」两组；领取后自动选中；选中后显示面值、折扣与「原价 − 券 = 实付」预览。
 *
 * 数据走原生端点（v11 前台会员登录态是原生 token，`api.php/coupon/*` 识别不了）：`GET /api/coupons`（可领、带 `claimed`）与
 * `GET /api/coupons/mine` 在前端组合成 v10 的两组，过滤规则同 `LegacyCouponApiService::getList()`（v10 `Coupon::get_list()`）；
 * 领取 `POST /api/coupons/{id}/claim`。下单时由 `trade-recharge-api.js`、`trade-upgrade-api.js` 读 `getSelectedCouponId()` 带上
 * `coupon_id`（原生下单字段是券 id，不是 v10 的 `coupon_user_id`）。
 *
 * 金额口径照 v11 服务端（`CouponService`）：`amount` 减 `value`；`discount` 的 `value` 是支付比例（0~1），折扣 = 原价 × (1 − value)。
 * 文案照 v10：`MAC.GetLang(键)` 优先，否则按前台中英开关取内置中文/英文。
 */
(function (win, doc) {
    'use strict';
    if (win.MacUserCoupon) return;

    var seq = 0;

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
            MAC.Pop.StatusSheet(type === 'success' ? { type: 'success', message: m, hideOkButton: true, autoCloseMs: 1600 } : { type: 'error', message: m });
        } else if (typeof MAC !== 'undefined' && MAC.alert) {
            MAC.alert(m, type);
        } else {
            win.alert(m);
        }
    }

    function goLogin() {
        var root = doc.querySelector('[data-url-login]');
        var url = (root && root.getAttribute('data-url-login')) || '/user/login';
        win.location.href = url + (url.indexOf('?') >= 0 ? '&' : '?') + 'url=' + encodeURIComponent(win.location.href || '/');
    }

    /** 折扣预览（照 v11 `CouponService` 的算法；全额抵扣服务端会拒，这里照算）。 */
    function calcDiscount(price, c) {
        var n = Number(price) || 0;
        if (!c || !meetsMin(c, n)) return { original: n, discount: 0, pay: n };
        var d = 0;
        if (c.coupon_type === 'amount') {
            d = Number(c.coupon_value) || 0;
        } else {
            d = n * (1 - Math.min(1, Math.max(0, Number(c.coupon_value) || 0)));
        }
        if (d > n) d = n;
        d = Math.round(d * 100) / 100;
        return { original: n, discount: d, pay: Math.round((n - d) * 100) / 100 };
    }

    function offPct(c) {
        return Math.round((1 - Math.min(1, Math.max(0, Number(c.coupon_value) || 0))) * 100);
    }

    function offLabel(c) {
        if (c.coupon_type === 'discount') {
            var p = offPct(c);
            return t('string_coupon_off_pct', '减 {p}%', '{p}% off', {p: p});
        }
        return t('string_coupon_off_amt', '减 {v} 元', 'Save ¥{v}', {v: c.coupon_value});
    }

    function minLabel(c) {
        var m = Number(c.coupon_min_price) || 0;
        return m > 0 ? t('string_coupon_min', '满 ¥{m} 可用', 'Min ¥{m}', {m: m}) : t('string_coupon_no_min', '无门槛', 'No minimum');
    }

    function meetsMin(c, price) {
        if (!c) return false;
        var m = Number(c.coupon_min_price) || 0;
        return m <= 0 ? true : Number(price) + 1e-6 >= m;
    }

    function pickable(c, price) {
        return !!c && Number(c.usable) === 1 && String(c.order_code || '') === '' && meetsMin(c, price);
    }

    function face(c) {
        if (c.coupon_type === 'discount') return { value: '-' + offPct(c) + '%', unit: '' };
        var v = Number(c.coupon_value);
        return { value: isNaN(v) ? String(c.coupon_value || '') : String(v % 1 === 0 ? v : v.toFixed(2)), unit: t('string_coupon_face_yuan', '元', 'CNY') };
    }

    function faceHtml(c) {
        var f = face(c);
        return '<div class="mac-coupon-card__face" aria-hidden="true"><span class="mac-coupon-card__value">' + esc(f.value) + '</span>'
            + (f.unit ? '<span class="mac-coupon-card__value-unit">' + esc(f.unit) + '</span>' : '') + '</div>';
    }

    /** 原生券行 → 面板内部（v10 列名）。 */
    function fromNative(c) {
        return {
            coupon_id: Number(c.id) || 0,
            coupon_name: c.name || '',
            coupon_type: c.type,
            coupon_value: c.value,
            coupon_min_price: c.min_price,
            coupon_scene: c.scene,
            coupon_target: c.target || null,
            total: Number(c.total) || 0,
            received: Number(c.received) || 0
        };
    }

    /**
     * 照 v10 `Coupon::get_list()`（v11 `LegacyCouponApiService::getList()`）：只看当前有效的券；场景是 `all` 或当前场景；
     * 领过的进「我的券」（同一张券领了多张取最后一张），没领过的按已发完、门槛、vip 目标过滤后进「可领取」。
     */
    function group(claimable, mine, scene, price, vip) {
        var held = {};
        mine.forEach(function (h) {
            var cid = Number(h.coupon_id) || 0;
            if (!held[cid] || Number(h.id) > Number(held[cid].id)) held[cid] = h;
        });
        var available = [];
        var mineRows = [];
        claimable.forEach(function (raw) {
            var c = fromNative(raw);
            if (c.coupon_scene !== 'all' && c.coupon_scene !== scene) return;
            var h = held[c.coupon_id];
            if (h) {
                c.coupon_user_id = Number(h.id) || 0;
                c.coupon_user_status = Number(h.status) || 0;
                c.order_code = h.order_code || '';
                c.usable = c.coupon_user_status === 0 && c.order_code === '' ? 1 : 0;
                mineRows.push(c);
                return;
            }
            if (c.total > 0 && c.received >= c.total) return;
            if (price > 0 && Number(c.coupon_min_price) > price) return;
            if (scene === 'vip' && c.coupon_target && typeof c.coupon_target === 'object') {
                var g = c.coupon_target.groups;
                var l = c.coupon_target.longs;
                if (g && g.length && g.map(Number).indexOf(Number(vip.group_id) || 0) < 0) return;
                if (l && l.length && vip.long && l.indexOf(vip.long) < 0) return;
            }
            available.push(c);
        });
        return { available: available, mine: mineRows };
    }

    function Panel(el, opts) {
        this.el = el;
        this.opts = opts || {};
        this.scene = el.getAttribute('data-scene') || this.opts.scene || 'recharge';
        this.selectedId = 0;
        this.selectedCoupon = null;
        this.available = [];
        this.mine = [];
        this._timer = null;
        this._bound = false;
        this._receiving = false;
        this._open = false;
        this._overlay = null;
        this._overlayId = 'mac-coupon-overlay-' + (el.id || el.getAttribute('data-mount') || ++seq);
        this._needLogin = false;
        this._loadError = '';
        this._fetchSeq = 0;
    }

    Panel.prototype.getPrice = function () {
        return typeof this.opts.getPrice === 'function' ? Number(this.opts.getPrice()) || 0 : 0;
    };

    Panel.prototype.getVipCtx = function () {
        return typeof this.opts.getVipContext === 'function' ? this.opts.getVipContext() || {} : {};
    };

    /** 下单用的券 id（原生 `coupon_id`）；没选为 0。 */
    Panel.prototype.getSelectedCouponId = function () {
        return this.selectedCoupon ? Number(this.selectedCoupon.coupon_id) || 0 : 0;
    };

    /** v10 同名方法（`coupon_user_id`），给第三方脚本兼容用。 */
    Panel.prototype.getSelectedCouponUserId = function () {
        return this.selectedId > 0 ? this.selectedId : 0;
    };

    Panel.prototype.getPreview = function () {
        return calcDiscount(this.getPrice(), this.selectedCoupon);
    };

    Panel.prototype.onChange = function () {
        if (typeof this.opts.onChange === 'function') this.opts.onChange(this.getSelectedCouponId(), this.getPreview());
    };

    Panel.prototype.findMineById = function (id) {
        for (var i = 0; i < this.mine.length; i++) {
            if (Number(this.mine[i].coupon_user_id) === Number(id)) return this.mine[i];
        }
        return null;
    };

    Panel.prototype.syncSelected = function () {
        var c = this.selectedId ? this.findMineById(this.selectedId) : null;
        if (!c || Number(c.usable) !== 1 || String(c.order_code || '') !== '') {
            this.selectedId = 0;
            this.selectedCoupon = null;
        } else {
            this.selectedCoupon = c;
        }
        if (this.selectedId > 0) {
            this.el.setAttribute('data-selected-coupon-id', String(this.getSelectedCouponId()));
        } else {
            this.el.removeAttribute('data-selected-coupon-id');
        }
    };

    Panel.prototype.select = function (couponUserId) {
        this.selectedId = couponUserId;
        this.syncSelected();
        this.renderSummary();
        this.onChange();
    };

    Panel.prototype.bind = function () {
        if (this._bound) return;
        this._bound = true;
        var self = this;
        this.el.addEventListener('click', function (e) {
            var n = e.target;
            if (!n || !n.closest) return;
            if (n.closest('[data-coupon-login]')) {
                e.preventDefault();
                goLogin();
                return;
            }
            if (n.closest('[data-coupon-clear]')) {
                e.preventDefault();
                e.stopPropagation();
                self.select(0);
                return;
            }
            if (n.closest('[data-coupon-open]')) {
                e.preventDefault();
                if (self._needLogin) {
                    goLogin();
                    return;
                }
                self.showModal();
            }
        });
    };

    Panel.prototype.ensureOverlay = function () {
        var self = this;
        var ov = doc.getElementById(this._overlayId);
        if (!ov) {
            ov = doc.createElement('div');
            ov.id = this._overlayId;
            ov.className = 'mac-coupon-overlay';
            ov.setAttribute('hidden', '');
            ov.innerHTML = '<div class="mac-coupon-modal" role="dialog" aria-modal="true" aria-labelledby="' + this._overlayId + '-title">'
                + '<div class="mac-coupon-modal__hd"><div><h3 class="mac-coupon-modal__title" id="' + this._overlayId + '-title">' + esc(t('string_coupon_title', '优惠券', 'Coupons')) + '</h3>'
                + '<p class="mac-coupon-modal__sub" data-coupon-modal-sub></p></div>'
                + '<button type="button" class="mac-coupon-modal__close" data-coupon-close aria-label="Close">×</button></div>'
                + '<div class="mac-coupon-modal__bd" data-coupon-body></div><div class="mac-coupon-modal__ft" data-coupon-modal-preview></div></div>';
            doc.body.appendChild(ov);
        }
        this._overlay = ov;
        if (ov.getAttribute('data-bound')) return;
        ov.setAttribute('data-bound', '1');
        ov.addEventListener('click', function (e) {
            var n = e.target;
            if (!n || !n.closest) return;
            if (n === ov || n.closest('[data-coupon-close]')) {
                self.hideModal();
                return;
            }
            var rc = n.closest('[data-coupon-receive]');
            if (rc) {
                e.preventDefault();
                e.stopPropagation();
                self.receive(Number(rc.getAttribute('data-coupon-receive')) || 0, rc);
                return;
            }
            var sc = n.closest('[data-coupon-select]');
            if (sc) {
                e.preventDefault();
                e.stopPropagation();
                var id = Number(sc.getAttribute('data-coupon-select')) || 0;
                if (id < 1) return;
                if (!pickable(self.findMineById(id), self.getPrice())) {
                    sheet('error', t('string_coupon_min_not_met', '未满使用门槛，当前金额不可用', 'Order amount is below this coupon minimum'));
                    return;
                }
                self.select(self.selectedId === id ? 0 : id);
                if (self.selectedId) self.hideModal(); else self.renderModalBody();
            }
        });
    };

    Panel.prototype.showModal = function () {
        var self = this;
        this.ensureOverlay();
        this._open = true;
        doc.body.appendChild(this._overlay);
        this._overlay.removeAttribute('hidden');
        win.requestAnimationFrame(function () { self._overlay.classList.add('is-open'); });
        doc.documentElement.style.overflow = 'hidden';
        this._onKey = function (e) { if (e.key === 'Escape') self.hideModal(); };
        doc.addEventListener('keydown', this._onKey);
        this.renderModalBody();
        this.refresh();
    };

    Panel.prototype.hideModal = function () {
        if (!this._overlay) return;
        this._open = false;
        this._overlay.classList.remove('is-open');
        doc.documentElement.style.overflow = '';
        if (this._onKey) {
            doc.removeEventListener('keydown', this._onKey);
            this._onKey = null;
        }
        var ov = this._overlay;
        setTimeout(function () { if (!ov.classList.contains('is-open')) ov.setAttribute('hidden', ''); }, 240);
    };

    Panel.prototype.receive = function (couponId, btn) {
        var self = this;
        if (couponId < 1 || this._receiving) return;
        this._receiving = true;
        var label = '';
        if (btn) {
            btn.disabled = true;
            label = btn.textContent || '';
            btn.textContent = t('string_pay_ing', '领取中…', 'Claiming…');
        }
        api('/api/coupons/' + couponId + '/claim', { method: 'POST' }).then(function (r) {
            if (r.status === 401) {
                goLogin();
                return null;
            }
            var body = r.body || {};
            if (r.ok && body.status === 'ok') {
                sheet('success', t('string_coupon_receive_ok', '领取成功', 'Claimed'));
                var cuId = Number(body.data && body.data.id) || 0;
                return self.refresh().then(function () { if (cuId) self.select(cuId); if (self.selectedId) self.hideModal(); });
            }
            if (body.error === 'coupon_limit_exceeded') {
                // v10 1006「已领取」：当成领过，刷新后选中这张券。
                sheet('success', body.message || t('string_coupon_receive_ok', _L('user_checkin_milestone_claimed', '已领取'), 'Already claimed'));
            } else {
                sheet('error', body.message || t('string_coupon_receive_fail', '领取失败', 'Failed to claim'));
            }
            return self.refresh();
        }).catch(function () {
            sheet('error', t('string_network_err', '网络错误', 'Network error'));
        }).then(function () {
            self._receiving = false;
            if (btn && btn.isConnected) {
                btn.disabled = false;
                if (label) btn.textContent = label;
            }
        });
    };

    Panel.prototype.refresh = function () {
        var self = this;
        this.bind();
        this.el.removeAttribute('hidden');
        if (!this.el.querySelector('.mac-coupon-summary') && !this._open) {
            this.el.innerHTML = '<div class="mac-coupon-loading">' + esc(t('string_loading', _L('string_topic_feed_loading', '加载中…'), 'Loading…')) + '</div>';
        }
        var mySeq = ++this._fetchSeq;
        return Promise.all([api('/api/coupons?per_page=100'), api('/api/coupons/mine?per_page=100')]).then(function (rs) {
            if (mySeq !== self._fetchSeq) return;
            self._needLogin = false;
            self._loadError = '';
            if (rs[0].status === 401 || rs[1].status === 401) {
                self._needLogin = true;
                self.available = [];
                self.mine = [];
            } else if (!rs[0].ok || !rs[1].ok) {
                self._loadError = (rs[0].body && rs[0].body.message) || (rs[1].body && rs[1].body.message) || t('string_load_err', _L('js_866b795eae', '加载失败'), 'Failed');
                self.available = [];
                self.mine = [];
            } else {
                var g = group(rs[0].body.data.items || [], rs[1].body.data.items || [], self.scene, self.getPrice(), self.getVipCtx());
                self.available = g.available;
                self.mine = g.mine;
            }
            self.syncSelected();
            if (self._open) self.renderModalBody();
            self.renderSummary();
            self.onChange();
        }).catch(function () {
            if (mySeq !== self._fetchSeq) return;
            self._loadError = t('string_network_err', '网络错误', 'Network error');
            self.renderSummary();
        });
    };

    Panel.prototype.renderSummary = function () {
        if (this._needLogin) {
            this.el.innerHTML = '<div class="mac-coupon-summary mac-coupon-summary--login"><span class="mac-coupon-summary__text">'
                + esc(t('string_pay_login_first', '请先登录后查看优惠券', 'Please login to view coupons'))
                + '</span> <a href="javascript:;" class="mac-coupon-login-link" data-coupon-login="1">' + esc(t('string_go_login', '去登录', 'Login')) + '</a></div>';
            return;
        }
        if (this._loadError) {
            this.el.innerHTML = '<div class="mac-coupon-summary mac-coupon-summary--err">' + esc(this._loadError) + '</div>';
            return;
        }
        var total = this.available.length + this.mine.length;
        var price = this.getPrice();
        var usable = 0;
        for (var i = 0; i < this.mine.length; i++) if (pickable(this.mine[i], price)) usable++;
        var c = this.selectedCoupon;
        var body;
        if (c) {
            var f = face(c);
            body = '<span class="mac-coupon-summary__picked"><span class="mac-coupon-summary__face">' + esc(f.value + (f.unit || '')) + '</span>'
                + '<span class="mac-coupon-summary__name">' + esc(c.coupon_name || offLabel(c)) + '</span>'
                + (price > 0 ? '<span class="mac-coupon-summary__save">-' + esc('¥' + calcDiscount(price, c).discount.toFixed(2)) + '</span>' : '') + '</span>';
        } else if (total < 1) {
            body = '<span class="mac-coupon-summary__muted">' + esc(t('string_coupon_none', '暂无可用优惠券', 'No coupons')) + '</span>';
        } else {
            body = '<span class="mac-coupon-summary__muted">' + esc((usable
                ? t('string_coupon_pick_hint', '{n} 张可用 · 点击选择', '{n} usable · tap to choose', {n: usable})
                : (this.available.length
                    ? t('string_coupon_pick_hint_claim', '{n} 张可领 · 点击查看', '{n} to claim · tap to view', {n: this.available.length})
                    : t('string_coupon_pick_hint_all', '共 {n} 张 · 点击查看', '{n} total · tap to view', {n: total})))) + '</span>';
        }
        var action = c ? t('string_coupon_change', '更换', 'Change') : t('string_coupon_choose', '选择', 'Choose');
        var clear = c ? '<button type="button" class="mac-coupon-summary__clear" data-coupon-clear>' + esc(t('string_coupon_unselect', '取消', 'Clear')) + '</button>' : '';
        this.el.innerHTML = '<div class="mac-coupon-summary" data-coupon-open role="button" tabindex="0"><div class="mac-coupon-summary__copy">'
            + '<span class="mac-coupon-summary__label">' + esc(t('string_coupon_title', '优惠券', 'Coupons')) + (total ? '<span class="mac-coupon-summary__count">' + total + '</span>' : '') + '</span>'
            + body + '</div><div class="mac-coupon-summary__aside">' + clear + '<span class="mac-coupon-summary__action">' + esc(action) + '</span></div></div>'
            + '<div class="mac-coupon-preview" data-coupon-preview></div>';
        this.renderPreview();
    };

    Panel.prototype.renderPreview = function () {
        var box = this.el.querySelector('[data-coupon-preview]');
        if (!box) return;
        var price = this.getPrice();
        if (!(price > 0)) {
            box.innerHTML = '';
            box.setAttribute('hidden', '');
            return;
        }
        box.removeAttribute('hidden');
        var p = calcDiscount(price, this.selectedCoupon);
        var unit = this.scene === 'vip' ? t('string_jf', '金币', 'coins') : '';
        var cur = this.scene === 'vip' ? '' : '¥';
        var line = this.selectedCoupon
            ? t('string_coupon_preview', '原价 {orig} − 券 {off} = 实付 {pay}（预览）', '{orig} − {off} = {pay} (preview)',
                {orig: cur + p.original.toFixed(2) + unit, off: cur + p.discount.toFixed(2) + unit, pay: cur + p.pay.toFixed(2) + unit})
            : t('string_coupon_preview_none', '未选券 · 实付 {pay}', 'No coupon · Pay {pay}', {pay: cur + p.pay.toFixed(2) + unit});
        var hint = this.scene === 'vip'
            ? t('string_coupon_points_hint', '券抵扣开通所需金币，实扣以提交结果为准', 'Coupon reduces the coins charged; final amount is set by server')
            : t('string_coupon_cash_only', '金币仍按充值原价到账，券只减现金；实付以支付页为准', 'Coins use original amount; final price is set by server');
        box.innerHTML = '<div class="mac-coupon-preview__line">' + esc(line) + '</div><div class="mac-coupon-preview__hint">' + esc(hint) + '</div>';
    };

    Panel.prototype.cardAvailable = function (c) {
        return '<div class="mac-coupon-card mac-coupon-card--available">' + faceHtml(c)
            + '<div class="mac-coupon-card__main"><div class="mac-coupon-card__title">' + esc(c.coupon_name || offLabel(c)) + '</div>'
            + '<div class="mac-coupon-card__sub">' + esc(offLabel(c) + ' · ' + minLabel(c)) + '</div></div>'
            + '<div class="mac-coupon-card__action"><button type="button" class="mac-coupon-card__btn" data-coupon-receive="' + esc(String(c.coupon_id)) + '">'
            + esc(t('string_coupon_receive', '领取', 'Claim')) + '</button></div></div>';
    };

    Panel.prototype.cardMine = function (c) {
        var price = this.getPrice();
        var reserved = Number(c.usable) !== 1 && String(c.order_code || '') !== '';
        var belowMin = !reserved && Number(c.usable) === 1 && !meetsMin(c, price);
        var ok = pickable(c, price);
        var selected = this.selectedId === Number(c.coupon_user_id);
        var cls = 'mac-coupon-card mac-coupon-card--mine' + (selected ? ' is-selected' : '') + (ok ? ' is-pickable' : ' is-disabled');
        var badge = '';
        if (selected) {
            badge = '<span class="mac-coupon-card__badge">' + esc(t('string_coupon_selected', '已选中', 'Selected')) + '</span>';
        } else if (reserved) {
            badge = '<span class="mac-coupon-card__badge mac-coupon-card__badge--warn">' + esc(t('string_coupon_reserved', '待支付占用中', 'Held by unpaid order')) + '</span>';
        } else if (belowMin) {
            var m = Number(c.coupon_min_price) || 0;
            badge = '<span class="mac-coupon-card__badge mac-coupon-card__badge--warn">' + esc(t('string_coupon_below_min', '未满 ¥{m}', 'Need ¥{m}', {m: m})) + '</span>';
        }
        var action = '';
        if (ok) {
            action = '<span class="mac-coupon-card__btn-label">' + esc(selected ? t('string_coupon_unselect', '取消', 'Off') : t('string_coupon_select', '使用', 'Use')) + '</span>';
        } else if (reserved) {
            action = '<span class="mac-coupon-card__hint">' + esc(t('string_coupon_reserved_hint', '订单 {code}… 锁定', 'Order {code}… locked', {code: String(c.order_code).slice(0, 10)})) + '</span>';
        } else if (belowMin) {
            action = '<span class="mac-coupon-card__hint">' + esc(t('string_coupon_below_min_hint', '提高金额后可用', 'Increase amount')) + '</span>';
        }
        var attrs = ok ? ' data-coupon-select="' + esc(String(c.coupon_user_id)) + '" data-usable="1" role="button" tabindex="0"' : '';
        return '<div class="' + cls + '"' + attrs + '>' + faceHtml(c)
            + '<div class="mac-coupon-card__main"><div class="mac-coupon-card__row"><div class="mac-coupon-card__title">' + esc(c.coupon_name || offLabel(c)) + '</div>' + badge + '</div>'
            + '<div class="mac-coupon-card__sub">' + esc(offLabel(c) + ' · ' + minLabel(c)) + '</div></div>'
            + '<div class="mac-coupon-card__action">' + action + '</div></div>';
    };

    Panel.prototype.renderModalBody = function () {
        this.ensureOverlay();
        var bd = this._overlay.querySelector('[data-coupon-body]');
        var sub = this._overlay.querySelector('[data-coupon-modal-sub]');
        var ft = this._overlay.querySelector('[data-coupon-modal-preview]');
        if (!bd) return;
        var total = this.available.length + this.mine.length;
        if (sub) sub.textContent = total ? t('string_coupon_modal_sub', '共 {n} 张 · 选中后立即生效', '{n} coupons · applies once selected', {n: total}) : '';
        var out = [];
        var i;
        if (this.available.length) {
            out.push('<section class="mac-coupon-section"><div class="mac-coupon-section-title">' + esc(t('string_coupon_available', '可领取', 'Available'))
                + '<span class="mac-coupon-section-title__num">' + this.available.length + '</span></div><div class="mac-coupon-list" role="list">');
            for (i = 0; i < this.available.length; i++) out.push(this.cardAvailable(this.available[i]));
            out.push('</div></section>');
        }
        if (this.mine.length) {
            out.push('<section class="mac-coupon-section"><div class="mac-coupon-section-title">' + esc(t('string_coupon_mine', '我的券', 'My coupons'))
                + '<span class="mac-coupon-section-title__num mac-coupon-section-title__num--muted">' + this.mine.length + '</span></div><div class="mac-coupon-list mac-coupon-list--mine" role="list">');
            for (i = 0; i < this.mine.length; i++) out.push(this.cardMine(this.mine[i]));
            out.push('</div></section>');
        }
        if (!total) out.push('<div class="mac-coupon-empty">' + esc(t('string_coupon_none', '暂无可用优惠券', 'No coupons')) + '</div>');
        bd.innerHTML = out.join('');
        if (ft) {
            var price = this.getPrice();
            if (price > 0) {
                var p = calcDiscount(price, this.selectedCoupon);
                ft.innerHTML = '<div class="mac-coupon-preview__line">' + esc(this.selectedCoupon
                    ? t('string_coupon_preview_short', '实付预览 {pay}', 'Pay {pay}', {pay: p.pay.toFixed(2)})
                    : t('string_coupon_preview_none_short', '未选券 · 实付 {pay}', 'No coupon · {pay}', {pay: p.pay.toFixed(2)})) + '</div>';
                ft.removeAttribute('hidden');
            } else {
                ft.innerHTML = '';
                ft.setAttribute('hidden', '');
            }
        }
    };

    /** 金额或套餐变了：先就地重算（门槛、预览），稍后再拉一次列表（可领组的门槛/目标过滤依赖金额与套餐）。 */
    Panel.prototype.scheduleRefresh = function () {
        var self = this;
        this.syncSelected();
        if (this.selectedCoupon && !meetsMin(this.selectedCoupon, this.getPrice())) this.select(0);
        this.renderSummary();
        this.onChange();
        if (this._open) this.renderModalBody();
        if (this._timer) clearTimeout(this._timer);
        this._timer = setTimeout(function () { self.refresh(); }, 280);
    };

    var panels = {};

    function mount(el, opts) {
        if (!el) return null;
        var key = el.id || el.getAttribute('data-mount') || 'default';
        if (panels[key]) {
            panels[key].opts = Object.assign({}, panels[key].opts, opts || {});
            panels[key].scheduleRefresh();
            return panels[key];
        }
        var p = new Panel(el, opts || {});
        panels[key] = p;
        p.refresh();
        return p;
    }

    function getByMount(name) {
        for (var k in panels) {
            if (panels[k] && panels[k].el && panels[k].el.getAttribute('data-mount') === name) return panels[k];
        }
        return null;
    }

    function selectedGrade() {
        return doc.querySelector('.shengji-item.select-vip .grade');
    }

    function initBuyPage() {
        var recharge = doc.getElementById('mac-user-coupon-panel');
        var vip = doc.getElementById('mac-user-coupon-panel-vip');
        if (!recharge && !vip) return;
        if (recharge) {
            mount(recharge, {
                scene: 'recharge',
                getPrice: function () {
                    var i = doc.getElementById('price_input');
                    return i && Number(i.value) || 0;
                },
                onChange: function (couponId, p) {
                    var btn = doc.getElementById('btn_submit_pay');
                    if (!btn || !p) return;
                    btn.textContent = couponId && p.pay >= 0
                        ? t('string_confirm_pay', '确认充值', 'Confirm') + ' ¥' + p.pay.toFixed(2)
                        : t('string_confirm_pay', '确认充值', 'Confirm recharge');
                }
            });
            var input = doc.getElementById('price_input');
            if (input) {
                input.addEventListener('input', function () {
                    var p = getByMount('buy-recharge');
                    if (p) p.scheduleRefresh();
                });
            }
        }
        if (vip) {
            mount(vip, {
                scene: 'vip',
                getPrice: function () {
                    var g = selectedGrade();
                    return g && Number(g.getAttribute('data-points')) || 0;
                },
                getVipContext: function () {
                    var g = selectedGrade();
                    return g ? { group_id: g.getAttribute('data-id'), long: g.getAttribute('data-long') } : {};
                }
            });
        }
        // 选金额卡 / 选套餐后重算（v10 同样在点击后的下一拍刷新）。
        doc.addEventListener('click', function (e) {
            var n = e.target;
            if (!n || !n.closest) return;
            if (n.closest('.amount-card')) {
                setTimeout(function () { var p = getByMount('buy-recharge'); if (p) p.scheduleRefresh(); }, 0);
            }
            if (n.closest('.shengji-item')) {
                setTimeout(function () { var p = getByMount('buy-upgrade'); if (p) p.scheduleRefresh(); }, 0);
            }
        });
    }

    function initModalPanel() {
        var el = doc.getElementById('mac-user-coupon-panel-modal');
        if (!el) return null;
        var panel = mount(el, {
            scene: 'recharge',
            getPrice: function () {
                var i = doc.getElementById('rcPriceInput');
                return i && Number(i.value) || 0;
            },
            onChange: function (couponId, p) {
                var btn = doc.getElementById('rcSubmitBtn');
                if (!btn || !p) return;
                btn.textContent = couponId && p.pay >= 0
                    ? t('string_confirm_pay', '确认充值', 'Confirm') + ' ¥' + p.pay.toFixed(2)
                    : t('string_confirm_pay', '确认充值', 'Confirm recharge');
            }
        });
        var input = doc.getElementById('rcPriceInput');
        if (input && !input.getAttribute('data-coupon-bound')) {
            input.setAttribute('data-coupon-bound', '1');
            input.addEventListener('input', function () { panel.scheduleRefresh(); });
        }
        return panel;
    }

    win.MacUserCoupon = {
        mount: mount,
        getByMount: getByMount,
        initBuyPage: initBuyPage,
        initModalPanel: initModalPanel,
        calcDiscount: calcDiscount
    };

    // 充值弹层的面板由 `trade-recharge-api.js` 在弹层打开时 `initModalPanel()`（v10 同样不在页面加载时拉弹层的券）。
    if (doc.readyState === 'loading') doc.addEventListener('DOMContentLoaded', initBuyPage); else initBuyPage();
})(window, document);
