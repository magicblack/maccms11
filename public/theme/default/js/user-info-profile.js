// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

(function ($) {
  'use strict';
  function getLang(key, zh, en) {
    if (typeof MAC !== 'undefined' && MAC.GetLang) {
      var s = MAC.GetLang(key);
      if (s) return s;
    }
    return String(localStorage.getItem('lang')) === '1' ? en : zh;
  }

  var INFO_SHEET_AUTO_MS = 2200;

  function infoSheetErr(msg) {
    var m = String(msg || '');
    if (typeof MAC !== 'undefined' && MAC.Pop && typeof MAC.Pop.StatusSheet === 'function') {
      MAC.Pop.StatusSheet({
        type: 'error',
        message: m,
        hideOkButton: true,
        autoCloseMs: INFO_SHEET_AUTO_MS
      });
    } else {
      MAC.alert(m);
    }
  }

  function infoSheetOk(msg, onClose) {
    var m =
      msg != null && String(msg).trim() !== ''
        ? String(msg)
        : getLang('string_mac_save_ok', '保存成功', 'Saved successfully');
    if (typeof MAC !== 'undefined' && MAC.Pop && typeof MAC.Pop.StatusSheet === 'function') {
      MAC.Pop.StatusSheet({
        type: 'success',
        message: m,
        hideOkButton: true,
        autoCloseMs: INFO_SHEET_AUTO_MS,
        onClose: onClose
      });
    } else {
      MAC.alert(m);
      if (typeof onClose === 'function') onClose();
    }
  }

  

  function confirmUnbindWithPassword(onConfirm) {
    var msg = getLang(
      'string_user_unbind_confirm',
      _L('string_user_unbind_confirm', '确认解除绑定吗？此操作不可恢复。'),
      'Unbind? This cannot be undone.'
    );
    var pwdLabel = getLang('user_current_pwd', '当前密码', 'Current password');
    var pwdPlaceholder = getLang(
      'user_place_current_pwd',
      _L('user_place_current_pwd', '请输入当前密码'),
      'Please enter current password'
    );
    var pwdHint = getLang(
      'string_user_input_pwd',
      _L('string_user_input_pwd', '请输入当前密码以确认解绑'),
      'Enter current password to confirm unbind'
    );
    var okText = getLang('string_mac_status_ok', '确定', 'OK');
    var cancelText = getLang('string_cancel', '取消', 'Cancel');
    var closeLbl = getLang('string_close', '关闭', 'Close');

    $('.mac_confirm_overlay').remove();

    var html =
      '' +
      '<div class="mac_confirm_overlay mac_confirm_overlay--unbind-pwd">' +
      '  <div class="mac_confirm_dialog" role="dialog" aria-modal="true" aria-labelledby="mac_unbind_pwd_msg">' +
      '    <button type="button" class="mac_confirm_close"><span aria-hidden="true">&times;</span></button>' +
      '    <div class="mac_confirm_icon" aria-hidden="true">!</div>' +
      '    <div id="mac_unbind_pwd_msg" class="mac_confirm_message"></div>' +
      '    <div class="mac_confirm_pwd_wrap">' +
      '      <label class="mac_confirm_pwd_label" for="mac_unbind_pwd_input"></label>' +
      '      <input type="password" id="mac_unbind_pwd_input" name="user_pwd" class="mac_confirm_pwd_input member-input" autocomplete="current-password" value="">' +
      '    </div>' +
      '    <div class="mac_confirm_actions">' +
      '      <button type="button" class="mac_confirm_btn mac_confirm_btn_cancel"></button>' +
      '      <button type="button" class="mac_confirm_btn mac_confirm_btn_ok"></button>' +
      '    </div>' +
      '  </div>' +
      '</div>';
    $('body').append(html);

    var $overlay = $('.mac_confirm_overlay--unbind-pwd').last();
    (function () {
      var el = $overlay.get(0);
      if (!el || typeof MAC === 'undefined' || typeof MAC.setZIndexImportant !== 'function') return;
      function applyConfirmZ() {
        if (!el || !el.parentNode) return;
        var zb =
          typeof MAC.nextOverlayZBase === 'function'
            ? MAC.nextOverlayZBase({ exclude: '.mac_confirm_overlay' })
            : 19891014;
        zb =
          typeof MAC.clampOverlayZAboveRecharge === 'function'
            ? MAC.clampOverlayZAboveRecharge(zb)
            : zb;
        zb = typeof MAC.bumpZAbovePopLayers === 'function' ? MAC.bumpZAbovePopLayers(zb) : zb;
        MAC.setZIndexImportant(el, zb);
      }
      applyConfirmZ();
      if (typeof requestAnimationFrame === 'function') {
        requestAnimationFrame(applyConfirmZ);
      }
    })();

    $overlay.find('.mac_confirm_message').text(msg);
    $overlay.find('.mac_confirm_pwd_label').text(pwdLabel);
    $overlay
      .find('.mac_confirm_pwd_input')
      .attr('placeholder', pwdPlaceholder)
      .attr('aria-label', pwdHint);
    $overlay.find('.mac_confirm_btn_cancel').text(cancelText);
    $overlay.find('.mac_confirm_btn_ok').text(okText);
    $overlay.find('.mac_confirm_close').attr('aria-label', closeLbl).attr('title', closeLbl);

    var $pwd = $overlay.find('#mac_unbind_pwd_input');
    var closed = false;

    function closeWith(result) {
      if (closed) return;
      closed = true;
      $(document).off('keydown.macUnbindPwd');
      var pwd = String($pwd.val() || '').trim();
      $overlay.remove();
      if (result && typeof onConfirm === 'function') {
        onConfirm(pwd);
      }
    }

    function tryConfirm() {
      var pwd = String($pwd.val() || '').trim();
      if (!pwd) {
        infoSheetErr(pwdHint);
        $pwd.focus();
        return;
      }
      closeWith(true);
    }

    $overlay.on('click', '.mac_confirm_btn_ok', function () {
      tryConfirm();
    });
    $overlay.on('click', '.mac_confirm_btn_cancel', function () {
      closeWith(false);
    });
    $overlay.on('click', '.mac_confirm_close', function () {
      closeWith(false);
    });
    $overlay.on('click', function (e) {
      if (e.target === this) closeWith(false);
    });
    $pwd.on('keydown', function (e) {
      if (e.key === 'Enter' || e.keyCode === 13) {
        e.preventDefault();
        tryConfirm();
      }
    });
    $(document)
      .off('keydown.macUnbindPwd')
      .on('keydown.macUnbindPwd', function (e) {
        if (!$overlay.length || closed) return;
        if (e.key === 'Escape') {
          e.preventDefault();
          closeWith(false);
        }
      });

    setTimeout(function () {
      $pwd.trigger('focus');
    }, 50);
  }

  $(function () {
    var $root = $('#mac-user-info-root');
    if (!$root.length) return;
    var urlUnbind = $root.attr('data-url-unbind') || '';
    var urlInfo = $root.attr('data-url-info') || '';

    $root.find('#pwdToggle').on('click', function () {
      $(this).toggleClass('open');
      $root.find('#pwdFields').toggleClass('show');
    });

    function toggleInfoPwdEye($eye) {
      var targetSelector = $eye.attr('data-target');
      var $input = targetSelector
        ? $(targetSelector)
        : $eye.siblings('input[type="password"],input[type="text"]').first();
      if (!$input.length) return;
      var isPassword = $input.attr('type') === 'password';
      $input.attr('type', isPassword ? 'text' : 'password');
      $eye.toggleClass('is-open', isPassword);
    }

    $root
      .find('#pwdFields .auth-pwd-eye')
      .off('.infoPwdtoggle')
      .on('click.infoPwdtoggle', function () {
        toggleInfoPwdEye($(this));
      })
      .on('keydown.infoPwdtoggle', function (e) {
        if (e.key === 'Enter' || e.key === ' ' || e.keyCode === 13 || e.keyCode === 32) {
          e.preventDefault();
          toggleInfoPwdEye($(this));
        }
      });

    $root.on('click', '.btn_unbind', function () {
      var ac = $(this).attr('ac');
      if (ac !== 'email' && ac !== 'phone') {
        infoSheetErr(getLang('string_login_cscw', '参数错误', 'Parameter error'));
        return;
      }
      confirmUnbindWithPassword(function (pwd) {
        $.ajax({
          url: urlUnbind,
          type: 'post',
          dataType: 'json',
          data: { ac: ac, user_pwd: pwd },
          success: function (r) {
            if (Number(r.code) === 1) {
              infoSheetOk(r.msg, function () {
                location.reload();
              });
            } else {
              infoSheetErr(r.msg || getLang('string_mac_status_fail_generic', '操作失败', 'Failed'));
            }
          },
          error: function () {
            infoSheetErr(getLang('string_network_err', '网络错误', 'Network error'));
          }
        });
      });
    });

    $root.on('click', '#btn_submit', function () {
      var data = $root.find('#fm').serialize();
      var $btn = $root.find('#btn_submit');
      var prevVal = $btn.val();
      $.ajax({
        url: urlInfo,
        type: 'post',
        dataType: 'json',
        data: data,
        beforeSend: function () {
          $btn.prop('disabled', true).addClass('is-loading').val('loading...');
        },
        success: function (r) {
          if (Number(r.code) === 1) {
            infoSheetOk(r.msg, function () {
              location.reload();
            });
          } else {
            infoSheetErr(
              r.msg ||
                getLang('string_mac_save_fail', '保存失败', 'Save failed')
            );
          }
        },
        error: function () {
          infoSheetErr(getLang('string_network_err', '网络错误', 'Network error'));
        },
        complete: function () {
          $btn.prop('disabled', false).removeClass('is-loading').val(prevVal);
        }
      });
    });
  });
})(jQuery);
