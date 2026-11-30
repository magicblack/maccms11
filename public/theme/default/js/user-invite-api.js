// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

(function () {
  'use strict';
  var CODE_RE = /^[23456789ABCDEFGHJKMNPQRSTUVWXYZ]{8}$/;
  var inFlight = false;

  function toast(msg) {
    if (window.MAC && typeof MAC.alert === 'function') {
      MAC.alert(msg);
    }
  }

  function displayedCode() {
    var el = document.querySelector('.invite-page .mac-invite-code');
    var raw = el ? String(el.textContent || '').trim() : '';
    return raw && raw !== '—' ? raw : '';
  }

  function currentCode() {
    var raw = displayedCode();
    return CODE_RE.test(raw) ? raw : '';
  }

  function setGenerateVisible(show) {
    var gen = document.getElementById('mac-invite-generate');
    if (!gen) {
      return;
    }
    gen.hidden = !show;
    // 失败后露出供重试时也要复位「生成中…」的禁用态，否则按钮露出但点不动
    gen.disabled = false;
    gen.textContent = _L('user_invite_generate', '生成邀请码');
  }

  function applyCode(code) {
    code = String(code || '').trim();
    if (!code) {
      return false;
    }
    var path = '/user/reg?invite_code=' + encodeURIComponent(code);
    var valueEl = document.querySelector('.invite-page .mac-invite-code');
    if (valueEl) {
      valueEl.textContent = code;
    }
    var link = document.getElementById('mac-invite-code-link');
    if (link) {
      link.setAttribute('href', path);
      link.setAttribute('target', '_blank');
      link.setAttribute('rel', 'noopener');
      link.textContent = path;
    }
    var block = document.getElementById('mac-invite-link-block');
    if (block) {
      block.hidden = false;
    }
    setGenerateVisible(false);
    return true;
  }

  function copyAbs(href) {
    var abs;
    try {
      abs = new URL(href, window.location.href).href;
    } catch (e) {
      toast(_L('js_41da1ca419', '复制失败，请手动复制'));
      return;
    }
    var done = function (ok) {
      toast(ok ? _L('js_4b7d631092', '链接已复制') : _L('js_41da1ca419', '复制失败，请手动复制'));
    };
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(abs).then(function () {
        done(true);
      }, function () {
        done(false);
      });
      return;
    }
    var ta = document.createElement('textarea');
    ta.value = abs;
    ta.setAttribute('readonly', '');
    ta.style.position = 'fixed';
    ta.style.opacity = '0';
    document.body.appendChild(ta);
    ta.select();
    var ok = false;
    try {
      ok = document.execCommand('copy');
    } catch (e) {
      ok = false;
    }
    document.body.removeChild(ta);
    done(ok);
  }

  function generate(manual) {
    if (inFlight) {
      return;
    }
    var existing = displayedCode();
    if (existing) {
      applyCode(existing);
      if (manual && !CODE_RE.test(existing)) {
        toast(_L('user_invite_legacy_code_hint', '当前邀请码仍可使用，请复制上方推广链接'));
      }
      return;
    }
    var Auth = window.MacUserAuth;
    if (!Auth || typeof Auth.apiJson !== 'function') {
      if (manual) {
        toast(_L('js_da7a0b20b2', '请先登录后再生成邀请码'));
      }
      return;
    }
    var gen = document.getElementById('mac-invite-generate');
    inFlight = true;
    if (gen) {
      gen.disabled = true;
      gen.textContent = _L('js_069491f75d', '生成中…');
    }
    Auth.apiJson('/api/user/invite-code', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: '{}'
    }).then(function (r) {
      var code = r && r.body && r.body.data ? String(r.body.data.invite_code || '').trim() : '';
      if (r && r.ok && applyCode(code)) {
        return;
      }
      if (!displayedCode()) {
        setGenerateVisible(true);
      }
      toast((r && r.body && r.body.message) || _L('js_28e473b4fb', '邀请码生成失败'));
    }).catch(function () {
      if (!displayedCode()) {
        setGenerateVisible(true);
      }
      toast(_L('js_44ed625b19', '网络异常'));
    }).then(function () {
      inFlight = false;
    });
  }

  document.addEventListener('click', function (e) {
    var t = e.target;
    if (!t || !t.closest) {
      return;
    }
    if (t.closest('#mac-invite-generate')) {
      e.preventDefault();
      generate(true);
      return;
    }
    var copyBtn = t.closest('.invite-page .invite-link-copy');
    if (!copyBtn) {
      return;
    }
    e.preventDefault();
    var link = copyBtn.parentNode && copyBtn.parentNode.querySelector('.invite-link-body');
    if (!link) {
      return;
    }
    copyAbs(link.getAttribute('href'));
  });

  function whenAuth(cb) {
    if (window.MacUserAuth) {
      cb();
      return;
    }
    var done = false;
    var finish = function () {
      if (done) {
        return;
      }
      done = true;
      cb();
    };
    document.addEventListener('mac:auth-me-ready', finish);
    var n = 0;
    var timer = setInterval(function () {
      n += 1;
      if (window.MacUserAuth || n > 40) {
        clearInterval(timer);
        finish();
      }
    }, 50);
  }

  // 已有码（含 v10 迁来的非 8 位码）时 generate() 只同步 DOM、不调接口
  whenAuth(function () {
    generate(false);
  });
})();
