// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

/**
 * 消息中心「浏览器推送」开关区：
 * 浏览器支持且站点推送已开启（`GET /api/push/vapid` enabled=1）时显示；按钮在开启/关闭订阅之间切换。
 */
(function () {
  'use strict';
  var Push = window.MacPushSubscribe;
  var box = document.getElementById('js-notify-push');
  var btn = document.getElementById('js-notify-push-btn');
  var tip = document.getElementById('js-notify-push-tip');
  if (!Push || !box || !btn) return;

  function toast(msg) {
    if (window.MAC && typeof MAC.alert === 'function') MAC.alert(msg);
  }

  function render(on) {
    btn.setAttribute('data-state', on ? 'on' : 'off');
    btn.setAttribute('data-lang', on ? 'notify_push_off' : 'notify_push_on');
    btn.textContent = on ? _L('notify_push_off', '关闭推送') : _L('notify_push_on', '开启推送通知');
    if (tip) {
      var denied = Push.getPermissionState() === 'denied';
      tip.setAttribute('data-lang', denied ? 'notify_push_denied_tip' : (on ? 'notify_push_on_tip' : 'notify_push_off_tip'));
      tip.textContent = denied ? _L('notify_push_denied_tip', '请在浏览器设置中允许本站通知后刷新页面') : (on ? _L('notify_push_on_tip', '已开启浏览器推送提醒') : _L('notify_push_off_tip', '开启后可收到站点公告与新剧提醒'));
    }
  }

  if (!Push.isSupported()) return;
  Push.fetchVapidPublic().then(function (key) {
    if (!key) return;
    box.hidden = false;
    return Push.isSubscribed().then(render);
  }).catch(function () {});

  btn.addEventListener('click', function () {
    var on = btn.getAttribute('data-state') === 'on';
    btn.disabled = true;
    (on ? Push.unsubscribe() : Push.subscribe()).then(function () {
      render(!on);
    }, function (e) {
      // ：只展示服务端提示；浏览器权限被拒、不支持推送等技术原因用通用文案。
      toast((e && e.userMessage) || _L('string_mac_status_fail_generic', '操作失败'));
    }).then(function () { btn.disabled = false; });
  });
})();
