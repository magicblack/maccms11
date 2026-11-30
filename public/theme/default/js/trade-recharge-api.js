// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

(function () {
  'use strict';
  var Auth = window.MacUserAuth;
  if (!Auth) return;

  // 幂等：同一页面被重复引入时（页面自身的 script 标签 + 充值弹层 widget）只初始化
  // 一次。否则「确认支付」的 submit 监听会注册两遍，一次点击产生两张订单。
  if (window.__macTradeRechargeWired) return;
  window.__macTradeRechargeWired = true;

  var pollTimer = null;
  // 建单带哪个券面板的选中券：升级页「充值」页签走 buy-recharge，其余（独立充值弹层）走 recharge-modal。
  var couponMount = 'recharge-modal';
  var cfgCache = null;
  /** 充值建单流程在途（「确认支付」提交到建单结束），见 rcPayForm 的 submit 监听。 */
  var paying = false;
  var QR_LIB = '/theme/default/js/stem-jquery.qrcode.js';

  function toast(msg) {
    if (window.MAC && typeof MAC.alert === "function") { MAC.alert(msg); }
  }

  // ：只展示接口带回的提示（服务端 message，已按页面语言出），断网（fetch 抛 TypeError）、网关 HTML 错误页用调用处给的语言包文案。
  function apiError(r, fallback) {
    var err = new Error('api');
    err.userMessage = (r && r.body && typeof r.body.message === 'string' && r.body.message) || fallback;
    return err;
  }

  function failText(err, fallback) {
    return (err && err.userMessage) || fallback;
  }

  function rcLang(key, zh, en) {
    try {
      if (window.MAC && typeof window.MAC.GetLang === 'function') {
        var s = window.MAC.GetLang(key);
        if (s) return s;
      }
    } catch (e) {}
    try {
      return String(localStorage.getItem('lang')) === '1' ? en : zh;
    } catch (e) {
      return zh;
    }
  }

  function byId(id) {
    return document.getElementById(id);
  }

  function show(el) {
    if (el) el.style.display = '';
  }

  function hide(el) {
    if (el) el.style.display = 'none';
  }

  function loadConfig() {
    if (cfgCache) return Promise.resolve(cfgCache);
    return Auth.apiJson('/api/trade/pay-config').then(function (r) {
      if (r.ok && r.body && r.body.status === 'ok' && r.body.data) {
        cfgCache = r.body.data;
        return cfgCache;
      }
      throw apiError(r, _L('js_49e9e05057', '加载支付配置失败'));
    });
  }

  function pollOrder(code, onPaid) {
    if (pollTimer) clearInterval(pollTimer);
    var n = 0;
    pollTimer = setInterval(function () {
      n += 1;
      if (n > 60) {
        clearInterval(pollTimer);
        pollTimer = null;
        toast(rcLang('string_pay_timeout', '支付超时，请稍后在订单记录中查看', 'Payment timed out, check your orders later'));
        return;
      }
      Auth.apiJson('/api/trade/orders/' + encodeURIComponent(code)).then(function (r) {
        var d = r.ok && r.body && r.body.data ? r.body.data : null;
        if (d && Number(d.status) === 1) {
          clearInterval(pollTimer);
          pollTimer = null;
          if (typeof onPaid === 'function') onPaid(d);
          else {
            toast(rcLang('string_pay_ok', '充值成功', 'Recharged'));
            // ：先提示再延迟跳转（同 #1266 卡密、签到、积分商城），同步跳转会让提示随页面卸载消失。
            window.setTimeout(function () { window.location.reload(); }, 900);
          }
        }
      });
    }, 2500);
  }

  function stopPoll() {
    if (pollTimer) clearInterval(pollTimer);
    pollTimer = null;
  }

  function payIconKey(code) {
    var c = String(code || '').toLowerCase();
    if (c === 'alipay') return 'alipay';
    if (c === 'weixin') return 'wechat';
    if (c === 'qq') return 'qq';
    return 'wallet';
  }

  function payIconHtml(code) {
    var tpl = byId('rcPayIconsTpl');
    var node = tpl ? tpl.querySelector('[data-icon="' + payIconKey(code) + '"]') : null;
    return node ? node.innerHTML : '';
  }

  function payTypeByCode(cfg, code) {
    var list = (cfg && cfg.pay_types) || [];
    for (var i = 0; i < list.length; i++) {
      if (String(list[i].code) === String(code)) return list[i];
    }
    return null;
  }

  function renderPayGrid(payTypes) {
    var grid = byId('rcPayGrid');
    if (!grid) return 0;
    grid.innerHTML = '';
    var list = payTypes || [];
    for (var i = 0; i < list.length; i++) {
      var code = String(list[i] && list[i].code ? list[i].code : '');
      if (!code) continue;
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'pm-card';
      b.setAttribute('data-payment', code);
      b.innerHTML = payIconHtml(code) + '<span class="pm-name"></span>';
      var nameEl = b.querySelector('.pm-name');
      if (nameEl) nameEl.textContent = String(list[i].name || code);
      grid.appendChild(b);
    }
    return grid.children.length;
  }

  function renderSubGrid(payType) {
    var box = byId('rcPaytypeBox');
    var grid = byId('rcPaytypeGrid');
    var field = byId('rcPaytype');
    if (field) field.value = '';
    if (grid) grid.innerHTML = '';
    var subs = (payType && payType.sub_types) || [];
    if (!subs.length) {
      hide(box);
      return;
    }
    for (var i = 0; i < subs.length; i++) {
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'pt-card';
      b.setAttribute('data-type', String(subs[i].value || ''));
      var fallback = String(subs[i].label || subs[i].value || '');
      // ：后台写了「编号=语言包key」时按当前语言显示，并打 data-lang 让切换语言时回写；key 查不到就显示回落文案
      if (subs[i].label_key) {
        b.setAttribute('data-lang', String(subs[i].label_key));
        b.textContent = _L(String(subs[i].label_key), fallback);
      } else {
        b.textContent = fallback;
      }
      if (grid) grid.appendChild(b);
    }
    show(box);
  }

  function selectedPayment() {
    var ov = byId('recharge-overlay');
    var el = ov ? ov.querySelector('.pm-card.active') : null;
    return el ? String(el.getAttribute('data-payment') || '') : '';
  }

  function selectedSubType() {
    var ov = byId('recharge-overlay');
    var el = ov ? ov.querySelector('.pt-card.active') : null;
    return el ? String(el.getAttribute('data-type') || '') : '';
  }

  function amountValue() {
    var input = byId('rcPriceInput');
    var raw = input && input.value != null ? String(input.value).trim() : '';
    if (!/^\d+$/.test(raw)) return 0;
    return parseInt(raw, 10) || 0;
  }

  function couponPanel(mount) {
    var C = window.MacUserCoupon;
    return C && typeof C.getByMount === 'function' ? C.getByMount(mount) : null;
  }

  function createOrder(amount, payment, payType) {
    var body = { amount: amount, payment: payment };
    if (payType) body.pay_type = payType;
    var panel = couponPanel(couponMount);
    var couponId = panel ? panel.getSelectedCouponId() : 0;
    if (couponId > 0) body.coupon_id = couponId;
    return Auth.apiJson('/api/trade/orders', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body)
    }).then(function (r) {
      // 用了券：建单（成功占用）或被拒（券已失效）后都重拉面板，状态以服务端为准。
      if (couponId > 0 && typeof panel.refresh === 'function') panel.refresh();
      if (!(r.ok && r.body && r.body.status === 'ok' && r.body.data)) {
        throw apiError(r, _L('js_79da63186a', '下单失败'));
      }
      return r.body.data;
    });
  }

  function openPayUrl(payUrl) {
    var url = String(payUrl || '');
    if (!/^https?:\/\//i.test(url) && url.indexOf('//') !== 0) return false;
    window.open(url, '_blank');
    return true;
  }

  function ensureQrcodeLib() {
    return new Promise(function (resolve) {
      var $ = window.jQuery;
      if ($ && $.fn && typeof $.fn.qrcode === 'function') {
        resolve(true);
        return;
      }
      if (!$ || typeof $.getScript !== 'function') {
        resolve(false);
        return;
      }
      $.getScript(QR_LIB, function () {
        resolve(!!($.fn && typeof $.fn.qrcode === 'function'));
      }).fail(function () {
        resolve(false);
      });
    });
  }

  function showQrcode(payUrl) {
    var block = byId('rcLoadingQrcodeBlock');
    var host = byId('rcLoadingQrcodeHost');
    var spinner = byId('rcSpinnerWrap');
    return ensureQrcodeLib().then(function (ok) {
      if (!ok || !host) return false;
      try {
        window.jQuery(host).empty().qrcode({ width: 108, height: 108, text: String(payUrl) });
      } catch (e) {
        return false;
      }
      show(block);
      if (block) block.setAttribute('aria-hidden', 'false');
      hide(spinner);
      return true;
    });
  }

  function showAmountPanel() {
    show(byId('rcAmountPanel'));
    hide(byId('rcPayPanel'));
    hide(byId('rcLoadingPanel'));
  }

  function showPayPanel(amount) {
    var price = byId('rcOrderPrice');
    if (price && amount) price.textContent = String(amount);
    var code = byId('rcOrderCode');
    if (code) code.textContent = '-';
    hide(byId('rcAmountPanel'));
    show(byId('rcPayPanel'));
    hide(byId('rcLoadingPanel'));
  }

  function showLoadingPanel() {
    hide(byId('rcAmountPanel'));
    hide(byId('rcPayPanel'));
    var block = byId('rcLoadingQrcodeBlock');
    if (block) {
      hide(block);
      block.setAttribute('aria-hidden', 'true');
    }
    show(byId('rcSpinnerWrap'));
    show(byId('rcLoadingPanel'));
  }

  function wireUpgradePage() {
    var root = document.querySelector('.member-wrap--user-upgrade, [data-url-buy]');
    if (!root) return;

    root.setAttribute('data-url-recharge-config', '/api/trade/pay-config');
    root.setAttribute('data-url-buy', '/api/trade/orders');
    root.setAttribute('data-url-order-query', '/api/trade/orders');
    root.setAttribute('data-url-upgrade-data', '/api/trade/upgrade-data');

    loadConfig().then(function (cfg) {
      var pts = document.getElementById('buy_user_points');
      if (pts) pts.textContent = String(cfg.user_points != null ? cfg.user_points : '--');
      var tips = document.getElementById('buy_recharge_tips');
      if (tips) {
        var tipVars = {min: cfg.min || 1, scale: cfg.scale || 10};
        // （同 #1646）：模板里是 data-lang="string_auth_loading"，只写文本的话，晚到的语言包或就地切换语言
        // 会按 data-lang 把它改回「加载中」。换成业务键 + data-lang-vars，lang-switch.js 回写时填出该语言的提示。
        tips.setAttribute('data-lang', 'string_pay_min_tips');
        tips.setAttribute('data-lang-vars', JSON.stringify(tipVars));
        tips.textContent = _L('string_pay_min_tips', '最低充值 {min} 元，1 元 = {scale} 金币', tipVars);
      }
    }).catch(function () {
      var tips = document.getElementById('buy_recharge_tips');
      if (tips) {
        tips.setAttribute('data-lang', 'string_load_err');
        tips.removeAttribute('data-lang-vars');
        tips.textContent = _L('string_load_err', '加载失败，请稍后重试');
      }
    });

    document.addEventListener('click', function (e) {
      var card = e.target && e.target.closest ? e.target.closest('.amount-card[data-amount]') : null;
      if (card && root.contains(card)) {
        var input = document.getElementById('price_input');
        if (input) input.value = card.getAttribute('data-amount') || '';
        root.querySelectorAll('.amount-card').forEach(function (el) {
          el.classList.toggle('active', el === card);
        });
      }
    });

    var btn = document.getElementById('btn_submit_pay');
    if (!btn) return;
    btn.addEventListener('click', function () {
      if (!Auth.getToken()) {
        window.location.href = (window.macPath || String)('/user/login');
        return;
      }
      var input = document.getElementById('price_input');
      var amount = Math.floor(parseFloat(input && input.value ? input.value : '0') || 0);
      loadConfig().then(function (cfg) {
        if (!amount || amount < (cfg.min || 1)) {
          toast(_L('js_pay_min_only', '最低充值 {min} 元', {min: cfg.min || 1}));
          return;
        }
        if (typeof window.openRechargeModal !== 'function') {
          toast(rcLang('string_pay_no_method', '暂无可用的支付方式', 'No payment method available'));
          return;
        }
        window.openRechargeModal({ mode: 'recharge', amount: amount, step: 'pay', coupon_mount: 'buy-recharge' });
      }).catch(function (err) {
        toast(failText(err, _L('string_mac_recharge_fail', '充值失败')));
      });
    });
  }

  function patchRechargeModal() {
    var AuthRef = Auth;
    var origOpen = window.openRechargeModal;
    window.openRechargeModal = function (ctx) {
      var ov = byId('recharge-overlay');
      if (!ov) {
        if (typeof origOpen === 'function') return origOpen(ctx);
        return;
      }
      if (typeof origOpen === 'function') {
        try { origOpen(ctx); } catch (e) { }
      } else {
        ov.classList.add('show');
      }

      var conf = ctx || {};
      couponMount = conf.coupon_mount || 'recharge-modal';

      if (!AuthRef.getToken()) {
        var loginPanel = byId('rcLoginPanel');
        var init = byId('rcInitLoading');
        if (init) init.style.display = 'none';
        if (loginPanel) loginPanel.style.display = '';
        var go = byId('rcGoLogin');
        if (go) go.href = '/user/login?url=' + encodeURIComponent(location.href);
        return;
      }

      loadConfig().then(function (cfg) {
        var init = byId('rcInitLoading');
        if (init) init.style.display = 'none';
        var pts = byId('rcPoints');
        if (pts) pts.textContent = String(cfg.user_points || 0);
        var tips = byId('rcTips');
        if (tips) tips.textContent = _L('string_pay_min_tips', '最低充值 {min} 元，1 元 = {scale} 金币', {min: cfg.min || 1, scale: cfg.scale || 10});
        var grid = byId('rcAmountsGrid');
        if (grid && !grid.children.length) {
          [50, 100, 200, 500].forEach(function (n) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'rc-amt';
            b.setAttribute('data-amount', String(n));
            b.textContent = '¥' + n;
            grid.appendChild(b);
          });
        }
        ov.setAttribute('data-rc-min', String(cfg.min || 1));

        // 升级页「充值」入口：跳过金额面板，直接落在支付面板并带上金额
        if (conf.step === 'pay' && conf.amount) {
          var input = byId('rcPriceInput');
          if (input) input.value = String(conf.amount);
          if (!renderPayGrid(cfg.pay_types)) {
            toast(rcLang('string_pay_no_method', '暂无可用的支付方式', 'No payment method available'));
          }
          showPayPanel(conf.amount);
          return;
        }
        showAmountPanel();
        if (window.MacUserCoupon && typeof window.MacUserCoupon.initModalPanel === 'function') {
          window.MacUserCoupon.initModalPanel();
        }
      }).catch(function (err) {
        var init = byId('rcInitLoading');
        if (init) {
          init.style.display = '';
          init.textContent = failText(err, _L('js_866b795eae', '加载失败'));
        }
      });
    };

    // 金额面板「确认充值」：只校验金额并切到支付面板（不建单）
    document.addEventListener('click', function (e) {
      var t = e.target;
      if (!t || !t.closest) return;
      var ov = byId('recharge-overlay');
      if (!ov || !ov.classList.contains('show')) return;
      var submit = t.closest('#rcSubmitBtn');
      if (!submit || !ov.contains(submit)) return;
      e.preventDefault();
      var min = parseInt(ov.getAttribute('data-rc-min') || '1', 10) || 1;
      var amount = amountValue();
      if (!amount) {
        toast(rcLang('string_pay_price_err', '请输入充值金额', 'Enter amount'));
        return;
      }
      if (amount < min) {
        toast(_L('js_pay_min_only', '最低充值 {min} 元', {min: min}));
        return;
      }
      loadConfig().then(function (cfg) {
        if (!renderPayGrid(cfg.pay_types)) {
          toast(rcLang('string_pay_no_method', '暂无可用的支付方式', 'No payment method available'));
          return;
        }
        showPayPanel(amount);
      }).catch(function (err) {
        toast(failText(err, _L('js_49e9e05057', '加载支付配置失败')));
      });
    });

    // 选中通道：渲染/收起子渠道
    document.addEventListener('click', function (e) {
      var t = e.target;
      if (!t || !t.closest) return;
      var card = t.closest('.pm-card');
      if (!card) return;
      var ov = byId('recharge-overlay');
      if (!ov || !ov.contains(card)) return;
      loadConfig().then(function (cfg) {
        renderSubGrid(payTypeByCode(cfg, card.getAttribute('data-payment')));
      }).catch(function () {});
    });

    // 「确认支付」：校验通道（+子渠道）后建单
    document.addEventListener('submit', function (e) {
      var form = e.target;
      if (!form || form.id !== 'rcPayForm') return;
      e.preventDefault();
      var ov = byId('recharge-overlay');
      if (!ov || !ov.classList.contains('show')) return;
      if (!AuthRef.getToken()) {
        window.location.href = (window.macPath || String)('/user/login');
        return;
      }

      var payment = selectedPayment();
      if (!payment) {
        toast(rcLang('string_pay_zffs_err', '请选择支付方式', 'Select payment method'));
        return;
      }
      // 防重复提交：建单流程在途时忽略再次提交（连点按钮、金额框里连按回车都会触发 submit）。
      // 必须在 loadConfig() 之前置锁：配置未缓存时它要等一次网络请求，置锁放在回调里会让这段时间内的每次提交各建一单。
      if (paying) return;
      paying = true;
      var btn = form.querySelector('.pay-confirm-btn');
      if (btn) btn.disabled = true;
      function release() {
        paying = false;
        if (btn) btn.disabled = false;
      }
      loadConfig().then(function (cfg) {
        var payType = payTypeByCode(cfg, payment);
        var subs = (payType && payType.sub_types) || [];
        var sub = selectedSubType();
        if (subs.length && !sub) {
          release();
          toast(rcLang('string_pay_zflx_err', '请选择支付类型', 'Select pay type'));
          return;
        }
        // alipay/weixin 等无子渠道的通道绝不传 pay_type（后端会 422）
        var sendPayType = subs.length && sub ? sub : '';
        var amount = amountValue();

        createOrder(amount, payment, sendPayType).then(function (order) {
          // 建单成功：解除在途标记；按钮保持禁用（与改动前一致，面板已切到支付中）。
          paying = false;
          var code = byId('rcOrderCode');
          if (code) code.textContent = String(order.code || '-');
          if (payment === 'weixin') {
            showLoadingPanel();
            showQrcode(order.pay_url).then(function () {
              pollOrder(order.code);
            });
            return;
          }
          openPayUrl(order.pay_url);
          showLoadingPanel();
          pollOrder(order.code);
        }).catch(function (err) {
          release();
          toast(failText(err, _L('js_79da63186a', '下单失败')));
        });
      }).catch(function (err) {
        release();
        toast(failText(err, _L('js_49e9e05057', '加载支付配置失败')));
      });
    });

    // 取消支付：停轮询（面板切回由 recharge-modal.js 负责）
    document.addEventListener('click', function (e) {
      var t = e.target;
      if (!t || !t.closest) return;
      if (t.closest('#rcCancelPoll')) stopPoll();
    });
  }

  function init() {
    wireUpgradePage();
    patchRechargeModal();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
