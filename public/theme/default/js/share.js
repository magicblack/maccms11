// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

(function () {
  var $ = window.jQuery;
  if (!$) return;

  function showToast(msg) {
    try {
      if (window.MAC && window.MAC.Pop && window.MAC.Pop.Msg) {
        window.MAC.Pop.Msg(100, 20, msg, 1300);
        return;
      }
      if (window.MAC && window.MAC.Alert) {
        window.MAC.Alert(msg);
        return;
      }
    } catch (e) {}
    if (window.console && window.console.log) window.console.log(msg);
  }

  function copyToClipboard(text, done, fail) {
    if (!text) {
      if (fail) fail();
      return;
    }
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(text).then(done).catch(fail);
      return;
    }
    var ta = document.createElement('textarea');
    ta.value = text;
    ta.style.position = 'fixed';
    ta.style.left = '-9999px';
    document.body.appendChild(ta);
    ta.select();
    try {
      document.execCommand('copy');
      if (done) done();
    } catch (err) {
      if (fail) fail(err);
    }
    document.body.removeChild(ta);
  }

  function hasHiddenAncestor($el) {
    var hidden = false;
    $el.parents().each(function () {
      if (this === document || this === document.documentElement || this === document.body) return;
      var $p = $(this);
      if ($p.css('display') === 'none' || $p.css('visibility') === 'hidden') {
        hidden = true;
        return false;
      }
    });
    return hidden;
  }

  function activateWrap($wrap) {
    var $all = $('.share-drop-wrap');
    if (!$wrap || !$wrap.length) return $();
    if (!$wrap.parent().is('body')) {
      $wrap.appendTo('body');
    }
    $all.not($wrap).removeClass('show').attr('aria-hidden', 'true');
    return $wrap;
  }

  
  function findWrapNearTrigger($trigger) {
    if (!$trigger || !$trigger.length) return $();
    var $near = $trigger.closest('.share-drop-wrap');
    if ($near.length) return $near;
    $near = $trigger.siblings('.share-drop-wrap').first();
    if ($near.length) return $near;
    $near = $trigger.parent().children('.share-drop-wrap').first();
    if ($near.length) return $near;
    $near = $trigger
      .closest('.o_share, .playbtn, .content_btn, .play-but-item--share, .cdb-share, .share-btn')
      .find('.share-drop-wrap')
      .first();
    if ($near.length) return $near;
    return $();
  }

  function getMainWrap(triggerEl) {
    var $all = $('.share-drop-wrap');
    if (!$all.length) return $();
    var $forcedHomeWrap = $all.filter('[data-share-force-home="1"]').first();

    
    var pathname = (typeof window !== 'undefined' && window.location && window.location.pathname)
      ? window.location.pathname
      : '';
    if (pathname.indexOf('/user/') >= 0 && $forcedHomeWrap.length) {
      return activateWrap($forcedHomeWrap);
    }

    if (triggerEl) {
      var $trigger = $(triggerEl);
      if ($trigger.hasClass('mac-quick-invite') || $trigger.hasClass('mac-quick-invite-guest')) {
        if ($forcedHomeWrap.length) {
          return activateWrap($forcedHomeWrap);
        }
      }
      var $leftScope = $trigger.closest('#left');
      if ($leftScope.length) {
        var $leftWrap = $leftScope.find('.share-drop-wrap').first();
        if ($leftWrap.length) {
          return activateWrap($leftWrap);
        }
      }
      var $nearWrap = findWrapNearTrigger($trigger);
      if ($nearWrap.length) {
        return activateWrap($nearWrap);
      }
    }

    var $main = $();
    $all.each(function () {
      var $it = $(this);
      if (!hasHiddenAncestor($it)) {
        $main = $it;
        return false;
      }
    });
    if (!$main.length) {
      $main = $all.last();
    }

    return activateWrap($main);
  }

  function getActiveWrap() {
    var $active = $('.share-drop-wrap.show').first();
    if ($active.length) return $active;
    return getMainWrap();
  }

  function getWrapFromEventTarget(el) {
    var $wrap = $(el).closest('.share-drop-wrap');
    if ($wrap.length) return $wrap;
    return getActiveWrap();
  }

  function getInviteData($wrap) {
    var code = ($wrap.attr('data-invite-code') || '').trim();
    var codeDisplay = ($wrap.attr('data-invite-code-display') || '').trim();
    return {
      link: ($wrap.attr('data-invite-link') || '').trim(),
      code: code,
      codeDisplay: codeDisplay || code,
      forceHome: String($wrap.attr('data-share-force-home') || '0') === '1',
      isGuest: String($wrap.attr('data-is-guest') || '0') === '1',
      count: parseInt($wrap.attr('data-invite-count') || '0', 10) || 0
    };
  }

  var INVITE_CODE_RE = /^[23456789ABCDEFGHJKMNPQRSTUVWXYZ]{8}$/;

  function isShareLoggedIn() {
    try {
      if (window.MacUserAuth && typeof window.MacUserAuth.getToken === 'function' && window.MacUserAuth.getToken()) {
        return true;
      }
    } catch (e) {}
    return false;
  }

  function promoRegLink(code) {
    return window.location.origin + '/user/reg?invite_code=' + encodeURIComponent(code);
  }

  function applyInviteCode($wrap, code) {
    if (!INVITE_CODE_RE.test(code)) return false;
    var link = promoRegLink(code);
    $wrap.attr('data-invite-code', code);
    $wrap.attr('data-invite-code-display', code);
    $wrap.attr('data-invite-link', link);
    $wrap.attr('data-is-guest', '0');
    $wrap.find('.invite-code-val').text(code);
    return true;
  }

  function ensureInviteCode($wrap) {
    var data = getInviteData($wrap);
    if (!isShareLoggedIn()) return Promise.resolve(data);
    if (INVITE_CODE_RE.test(data.code)) {
      applyInviteCode($wrap, data.code);
      return Promise.resolve(getInviteData($wrap));
    }
    var Auth = window.MacUserAuth;
    if (!Auth || typeof Auth.apiJson !== 'function') return Promise.resolve(data);
    return Auth.apiJson('/api/user/invite-code', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: '{}'
    }).then(function (r) {
      var code = r && r.body && r.body.data ? String(r.body.data.invite_code || '').trim() : '';
      applyInviteCode($wrap, code);
      return getInviteData($wrap);
    }).catch(function () {
      return data;
    });
  }

  function formBody(data) {
    return Object.keys(data)
      .map(function (key) {
        return encodeURIComponent(key) + '=' + encodeURIComponent(data[key] == null ? '' : data[key]);
      })
      .join('&');
  }

  function getShareData($wrap) {
    return {
      mid: parseInt($wrap.attr('data-share-mid') || '0', 10) || 0,
      rid: parseInt($wrap.attr('data-share-rid') || '0', 10) || 0,
      link: ($wrap.attr('data-share-link') || '').trim(),
      title: ($wrap.attr('data-share-title') || document.title || '').trim(),
      recordUrl: ($wrap.attr('data-share-record-url') || '').trim(),
      loginUrl: ($wrap.attr('data-share-login-url') || '').trim()
    };
  }

  function syncTriggerShareData($wrap, triggerEl) {
    var $trigger = $(triggerEl || []);
    var mid = parseInt($trigger.attr('data-share-mid') || '0', 10) || 0;
    var rid = parseInt($trigger.attr('data-share-rid') || '0', 10) || 0;
    var link = ($trigger.attr('data-share-link') || '').trim();
    var title = ($trigger.attr('data-share-title') || document.title || '').trim();

    
    if (mid <= 0 || rid <= 0) {
      $('.open-share').each(function () {
        var m = parseInt($(this).attr('data-share-mid') || '0', 10) || 0;
        var r = parseInt($(this).attr('data-share-rid') || '0', 10) || 0;
        if (m > 0 && r > 0) {
          mid = m;
          rid = r;
          if (!link) link = ($(this).attr('data-share-link') || '').trim();
          if (!title) title = ($(this).attr('data-share-title') || '').trim();
          return false;
        }
      });
    }

    if (!link && mid > 0 && rid > 0 && window.location) {
      link = window.location.href;
    }
    if (!title) title = document.title || '';

    $wrap
      .attr('data-share-mid', mid)
      .attr('data-share-rid', rid)
      .attr('data-share-link', link)
      .attr('data-share-title', title);
  }

  function redirectToLogin(url) {
    window.location.href = (window.macPath || String)(url || '/index.php/user/login.html');
  }

  function recordShare($wrap, platform) {
    var data = getShareData($wrap);
    if (!data.recordUrl || data.mid <= 0 || data.rid <= 0 || !platform) {
      return Promise.resolve();
    }

    var payload = {
      mid: data.mid,
      rid: data.rid,
      platform: platform
    };
    try {
      if (window.maccms && maccms.csrfToken) payload.__token__ = maccms.csrfToken;
    } catch (e0) {}

    return fetch(data.recordUrl, {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
        'X-Requested-With': 'XMLHttpRequest'
      },
      body: formBody(payload)
    })
      .then(function (response) {
        return response.json();
      })
      .then(function (result) {
        if (result && (Number(result.code) === 1010 || Number(result.code) === 1401)) {
          redirectToLogin(data.loginUrl);
          return;
        }
        if (!result || Number(result.code) !== 1) {
          throw new Error((result && result.msg) || _L('js_c8eb25960d', '分享记录失败'));
        }
      })
      .catch(function (error) {
        if (window.console && window.console.warn) {
          window.console.warn(error && error.message ? error.message : error);
        }
      });
  }

  function shareToPlatform($wrap, platform) {
    var shareData = getShareData($wrap);
    var inviteData = getInviteData($wrap);
    var link = shareData.link || inviteData.link || (window.location ? window.location.href : '');
    var platformNames = {
      weixin: _L('string_weixin', '微信'),
      qq: 'QQ',
      weibo: _L('string_weibo', '微博'),
      douyin: _L('ui_277a984f92', '抖音'),
      xiaohongshu: _L('ui_ae26bb04cc', '小红书'),
      kuaishou: _L('ui_f32c0a2a49', '快手'),
      momo: _L('ui_0eca1b1fa6', '陌陌'),
      tantan: _L('ui_ac925f6c89', '探探'),
      tieba: _L('ui_bb5decd586', '百度贴吧'),
      bilibili: _L('ui_502d807529', '哔哩哔哩'),
      zhihu: _L('ui_d2fca57b9a', '知乎')
    };
    var platformName = platformNames[platform] || _L('js_165ee684e0', '目标应用');

    if (!link) {
      showToast(_L('js_41c3f629e8', '分享链接无效'));
      return;
    }

    
    
    copyToClipboard(
      link,
      function () {
        showToast(_L('js_share_paste', '链接已复制，请打开{app}粘贴分享', {app: platformName}));
        recordShare($wrap, platform);
      },
      function () {
        showToast(_L('js_2e9c43881b', '复制失败，请手动复制链接'));
        
        recordShare($wrap, platform);
      }
    );
  }

  function getSiteHomeLink() {
    if (typeof window === 'undefined' || !window.location) return '';
    var origin = window.location.origin;
    if (!origin) {
      origin = window.location.protocol + '//' + window.location.host;
    }
    return String(origin || '').replace(/\/+$/, '') + '/';
  }

  function renderQr($wrap, link) {
    var $qr = $wrap.find('.invite-qr');
    $qr.empty();
    if (!link) {
      $qr.html('<span style="font-size:12px;color:#666;">' + _L('js_0af80dcd79', '暂无链接') + '</span>');
      return;
    }
    if (typeof $.fn.qrcode !== 'function') {
      $qr.html('<span style="font-size:12px;color:#666;">' + _L('js_1019206b04', '二维码加载失败') + '</span>');
      return;
    }
    $qr.qrcode({
      render: 'canvas',
      width: 174,
      height: 174,
      text: link,
      background: '#ffffff',
      foreground: '#000000'
    });
  }

  function syncPanelData($wrap) {
    var data = getInviteData($wrap);
    var loggedIn = isShareLoggedIn() || INVITE_CODE_RE.test(data.code);
    var qrLink = data.link;
    var showInfo;
    var $codeRow = $wrap.find('.invite-code');
    var $codeVal = $wrap.find('.invite-code-val');
    var $label = $wrap.find('.invite-code-label');
    if (loggedIn && INVITE_CODE_RE.test(data.code)) {
      qrLink = promoRegLink(data.code);
      $wrap.attr('data-invite-link', qrLink);
      showInfo = data.code;
      $codeRow.removeClass('invite-code--page-url');
      $codeVal.removeAttr('title');
      if ($label.length) $label.text(_L('ui_6015d54045', '我的邀请码'));
    } else if (loggedIn) {
      qrLink = '';
      showInfo = '—';
      $codeRow.removeClass('invite-code--page-url');
      $codeVal.removeAttr('title');
    } else if (data.forceHome) {
      qrLink = getSiteHomeLink();
      showInfo = qrLink || '—';
      $codeRow.addClass('invite-code--page-url');
      $codeVal.attr('title', qrLink || '');
    } else {
      qrLink = (typeof window !== 'undefined' && window.location && window.location.href)
        ? window.location.href
        : (data.link || '');
      if (qrLink) {
        $wrap.attr('data-invite-link', qrLink);
      }
      showInfo = qrLink || '—';
      $codeRow.addClass('invite-code--page-url');
      $codeVal.attr('title', qrLink || '');
    }
    $codeVal.text(showInfo);
    $wrap.find('.invite-count-num').text(data.count);
    renderQr($wrap, qrLink);
  }

  function closeModal() {
    $('.share-drop-wrap')
      .removeClass('show')
      .attr('aria-hidden', 'true')
      .hide()
      .css('display', '');
    $('body').removeClass('invite-share-open');
  }

  function openShareModal(triggerEl) {
    var $wrap = getMainWrap(triggerEl);
    if (!$wrap.length) return;

    if ($wrap.hasClass('show')) {
      closeModal();
      return;
    }

    
    $wrap.css('display', '');
    syncTriggerShareData($wrap, triggerEl);
    ensureInviteCode($wrap).then(function () {
      syncPanelData($wrap);
      $wrap.addClass('show').attr('aria-hidden', 'false');
      $('body').addClass('invite-share-open');
    });
  }

  function saveInviteImage($wrap) {
    var qrCanvas = $wrap.find('.invite-qr canvas').get(0);
    if (!qrCanvas) {
      showToast(_L('js_b3219bd930', '二维码生成中，请稍后再试'));
      return;
    }
    var a = document.createElement('a');
    a.href = qrCanvas.toDataURL('image/png');
    a.download = 'invite_qrcode.png';
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
    showToast(_L('js_006deaaf1a', '已保存二维码'));
  }

  $('body').off('click.macShareOpen').on('click.macShareOpen', '.open-share', function (e) {
    e.preventDefault();
    openShareModal(this);
  });

  $('body').off('click.shareModalInner').on('click.shareModalInner', '.share-drop-wrap .invite-share-panel', function (e) {
    e.stopPropagation();
  });

  $('body').off('click.shareModalMask').on('click.shareModalMask', '.share-drop-wrap', function (e) {
    if (e.target === this) closeModal();
  });

  $('body').off('click.shareModalClose').on('click.shareModalClose', '.share-drop-wrap .invite-close, .share-drop-wrap .close-img', function (e) {
    e.preventDefault();
    e.stopPropagation();
    closeModal();
  });

  $('body').off('click.shareInviteRecord').on('click.shareInviteRecord', '.share-drop-wrap .js-invite-record', function (e) {
    e.preventDefault();
    e.stopPropagation();
    var href = ($(this).attr('data-href') || $(this).attr('href') || '').trim();
    if (!href) {
      showToast(_L('js_e97b84ba74', '推广记录地址无效'));
      return;
    }
    try {
      window.location.href = (window.macPath || String)(href);
    } catch (err) {
      window.open(href, '_self');
    }
  });

  $('body').off('click.shareInviteCopy').on('click.shareInviteCopy', '.share-drop-wrap .js-invite-copy', function (e) {
    e.preventDefault();
    var $wrap = getWrapFromEventTarget(this);
    ensureInviteCode($wrap).then(function (data) {
      var text = data.link;
      if (isShareLoggedIn() || INVITE_CODE_RE.test(data.code)) {
        text = INVITE_CODE_RE.test(data.code) ? promoRegLink(data.code) : '';
      } else if (data.isGuest && !data.forceHome && typeof window !== 'undefined' && window.location && window.location.href) {
        text = window.location.href;
      }
      if (!text) {
        showToast(_L('js_6ad82891ef', '暂无推广链接'));
        return;
      }
      copyToClipboard(
        text,
        function () { showToast(data.isGuest ? _L('js_b5cffc9fcc', '网址已复制') : _L('js_4b7d631092', '链接已复制')); },
        function () { showToast(_L('js_41da1ca419', '复制失败，请手动复制')); }
      );
    });
  });

  $('body').off('click.shareInviteSave').on('click.shareInviteSave', '.share-drop-wrap .js-invite-save', function (e) {
    e.preventDefault();
    saveInviteImage(getWrapFromEventTarget(this));
  });

  $('body').off('click.sharePlatform').on('click.sharePlatform', '.share-drop-wrap [data-share-platform]', function (e) {
    e.preventDefault();
    e.stopPropagation();
    shareToPlatform(getWrapFromEventTarget(this), ($(this).attr('data-share-platform') || '').trim());
  });
})();
