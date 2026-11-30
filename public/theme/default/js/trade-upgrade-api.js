// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

(function () {
  'use strict';
  var Auth = window.MacUserAuth;
  if (!Auth) return;

  // 防连点（上传 / 提交 / 支付）：公共模块 /static/js/mac-debounce.js，由 base.twig 先于本文件引入
  var D = window.MacDebounce;

  function toast(msg, ok) {
    if (window.MAC && typeof MAC.alert === 'function') {
      MAC.alert(msg, ok ? 'success' : 'error');
    }
  }

  // 不超过 30 字符：带券升级时服务端把它记进 `coupon_user.order_code`（varchar(30)），超长会 500。
  function idempotencyKey(groupId, duration) {
    return ('u' + groupId + duration.charAt(0) + '-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 8)).slice(0, 30);
  }

  function planLabel(longVal) {
    var map = { day: _L('js_48b30e5a52', '日卡'), week: _L('js_cdd45fba22', '周卡'), month: _L('js_2e0f75f048', '月卡'), year: _L('js_574945d9b5', '年卡') };
    return map[longVal] || longVal || '';
  }

  /** 选中套餐：先点计划卡，再点底部「确认」 */
  function selectPlanItem(item) {
    if (!item) return;
    var root = item.closest('.user-buy-upgrade-panel--upgrade') || document;
    var items = root.querySelectorAll('.shengji-item');
    for (var i = 0; i < items.length; i++) {
      items[i].classList.toggle('select-vip', items[i] === item);
    }
  }

  function getSelectedGrade(root) {
    var wrap = root || document;
    return wrap.querySelector('.shengji-item.select-vip > .grade, .shengji-item.select-vip .grade');
  }

  function fillMetricsFromUser(me) {
    if (!me) return;
    var pts = document.getElementById('buy_user_points');
    if (pts && me.points != null) pts.textContent = String(me.points);
    var expire = document.querySelector('.js-upgrade-metric-expire');
    if (expire) {
      var gid = Number(me.group_id || 0);
      if (gid > 0 && gid < 3) {
        expire.textContent = _L('user_valid', '永久有效');
      } else if (me.vip_end_at) {
        expire.textContent = String(me.vip_end_at).slice(0, 10);
      } else {
        expire.textContent = '--';
      }
    }
    var level = document.querySelector('.js-upgrade-metric-level');
    if (level) {
      level.textContent = me.group_name || me.primary_group && me.primary_group.name || '--';
    }
  }

  // ：游客也能打开本页，要登录的操作点了先引导登录（登录弹窗，没有就跳登录页）
  function promptLogin() {
    if (window.MAC && MAC.User && typeof MAC.User.Login === 'function') {
      MAC.User.Login();
      return;
    }
    window.location.href = (window.macPath || String)('/user/login');
  }

  function runUpgrade(grade) {
    var groupId = parseInt(grade.getAttribute('data-id'), 10);
    var duration = grade.getAttribute('data-long') || 'month';
    var name = grade.getAttribute('data-name') || '';
    var points = parseInt(grade.getAttribute('data-points'), 10) || 0;
    // 「升级VIP」页签的券面板：选了券就带 coupon_id，确认文案按券后金币。
    var C = window.MacUserCoupon;
    var couponPanel = C && typeof C.getByMount === 'function' ? C.getByMount('buy-upgrade') : null;
    var couponId = couponPanel ? couponPanel.getSelectedCouponId() : 0;
    if (couponId > 0) points = Math.round(couponPanel.getPreview().pay * 100) / 100;
    if (!groupId || groupId <= 2) {
      toast(_L('string_user_upgrade_select_first', '请先选择会员组与开通时长'));
      return;
    }

    var confirmMsg =
      _L('js_upgrade_confirm', '确定要升级到【{name}】吗，需要花费【{points}】金币（{plan}）', {name: name, points: points, plan: planLabel(duration)});

    function doUpgrade() {
      var btn = document.querySelector('.user-buy-upgrade-panel--upgrade .submit-vip, .submit-vip');
      // 确认框里连点「确定」、或键盘 Enter 程序化 click()（绕过 pointer-events）都不能发两次扣费请求
      if (btn && !D.lock(btn)) return;
      var labelBefore = btn ? btn.textContent : '';
      if (btn) {
        btn.style.opacity = '0.85';
        btn.style.pointerEvents = 'none';
        btn.textContent = _L('js_abe2c5d2b9', '提交中...');
      }
      Auth.apiJson('/api/trade/groups/upgrade', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          group_id: groupId,
          duration: duration,
          idempotency_key: idempotencyKey(groupId, duration),
          coupon_id: couponId > 0 ? couponId : undefined
        })
      })
        .then(function (r) {
          if (r.ok && r.body && r.body.status === 'ok') {
            // 成功后等刷新，按钮保持锁定，避免 900ms 窗口内再点一次
            toast(_L('js_e64d788d11', '升级成功'), true);
            window.setTimeout(function () {
              window.location.reload();
            }, 900);
            return;
          }
          if (btn) {
            D.unlock(btn);
            btn.style.opacity = '';
            btn.style.pointerEvents = '';
            btn.textContent = labelBefore || _L('string_submit', '确认');
          }
          toast((r.body && r.body.message) || _L('js_4ae2f0a20f', '升级失败'));
          if (couponPanel && couponId > 0) couponPanel.refresh();
        })
        .catch(function () {
          if (btn) {
            D.unlock(btn);
            btn.style.opacity = '';
            btn.style.pointerEvents = '';
            btn.textContent = labelBefore || _L('string_submit', '确认');
          }
          toast(_L('js_44ed625b19', '网络异常'));
        });
    }

    if (window.MAC && typeof MAC.confirm === 'function') {
      MAC.confirm(confirmMsg, doUpgrade);
      return;
    }
    doUpgrade();
  }

  function init() {
    var panel = document.querySelector('.user-buy-upgrade-panel--upgrade');
    if (!panel) return;

    // 指标：用 /api/auth/me 补全剩余金币 / 到期 / 等级
    if (typeof Auth.refreshMe === 'function') {
      Auth.refreshMe()
        .then(fillMetricsFromUser)
        .catch(function () {});
    } else if (Auth.getMe) {
      fillMetricsFromUser(Auth.getMe());
    }

    // 权限门「升级会员」弹窗（`user/ajax_upgrade`）每打开一次就载入一次本脚本，监听只挂一次。
    if (window.__macTradeUpgradeBound) return;
    window.__macTradeUpgradeBound = true;

    document.addEventListener('click', function (e) {
      var t = e.target;
      if (!t || !t.closest) return;

      var grade = t.closest('.shengji-item .grade, .shengji-item a.grade');
      if (grade) {
        e.preventDefault();
        var item = grade.closest('.shengji-item');
        selectPlanItem(item);
        return;
      }

      var submit = t.closest('.submit-vip');
      if (!submit) return;
      if (!panel.contains(submit) && !submit.closest('.user-buy-upgrade-panel--upgrade')) {
        // 允许面板外同级的 .submit-vip（upgrade.twig 结构）
        if (!document.querySelector('.user-buy-upgrade-panel--upgrade')) return;
      }
      e.preventDefault();
      if (D.isLocked(submit)) return;
      if (!Auth.getToken()) {
        promptLogin();
        return;
      }
      var selected = getSelectedGrade(document.querySelector('.user-buy-upgrade-panel--upgrade') || document);
      if (!selected) {
        toast(_L('string_user_upgrade_select_first', '请先选择会员组与开通时长'));
        return;
      }
      runUpgrade(selected);
    });

    document.addEventListener('keydown', function (e) {
      if (e.key !== 'Enter' && e.key !== ' ') return;
      var t = e.target;
      if (!t || !t.classList || !t.classList.contains('submit-vip')) return;
      e.preventDefault();
      t.click();
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
