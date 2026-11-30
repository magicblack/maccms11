// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

(function () {
  'use strict';
  var MAX_LEN = 200;
  var TOAST_MS = 2200;
  var PER_PAGE = 10;


  function boxOf(el) {
    return el && el.closest ? el.closest('.mac_comment.comm_list_box') : null;
  }

  function formOf(el) {
    return el && el.closest ? el.closest('form.comment_form') : null;
  }

  function esc(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function emReplace(s) {
    return String(s == null ? '' : s).replace(/\[em:(\d{1,})?\]/g, '<img src="/static/images/face/$1.gif" border=0/>');
  }

  function guestName() {
    if (window.maccms && window.maccms.commentName) {
      return String(window.maccms.commentName);
    }
    try {
      var saved = window.localStorage ? window.localStorage.getItem('mac_comment_name') : '';
      if (saved) return String(saved);
    } catch (e) {  }
    return _L('user_guest', '游客');
  }

  function toast(message, type) {
    var overlay = document.createElement('div');
    overlay.className = 'mac_pop_sheet_overlay mac_pop_sheet_overlay--status mac_pop_sheet_overlay--toast';
    overlay.setAttribute('role', 'presentation');
    overlay.innerHTML =
      '<div class="mac_pop_sheet_backdrop" tabindex="-1" aria-hidden="true"></div>' +
      '<div class="mac_pop_sheet_dialog mac_pop_sheet_dialog--status ' +
      (type === 'error' ? 'mac_pop_sheet_dialog--error' : 'mac_pop_sheet_dialog--success') +
      ' mac_pop_sheet_dialog--status-toast" role="status" aria-live="polite">' +
      '<div class="mac_pop_sheet_status_icon_wrap">' +
      '<img class="mac_pop_sheet_status_icon" src="/theme/default/images/mac-pop/' +
      (type === 'error' ? 'status-fail@2x.png' : 'status-success@2x.png') +
      '" width="72" height="72" alt="" decoding="async">' +
      '</div>' +
      '<p class="mac_pop_sheet_status_msg"></p>' +
      '</div>';
    document.body.appendChild(overlay);
    overlay.querySelector('.mac_pop_sheet_status_msg').textContent = String(message);

    var timer = window.setTimeout(remove, TOAST_MS);
    function remove() {
      window.clearTimeout(timer);
      if (overlay.parentNode) {
        overlay.parentNode.removeChild(overlay);
      }
    }
    overlay.addEventListener('click', remove);
  }

  function formatTime(iso) {
    var s = String(iso || '').trim();
    if (!s) return '';
    var d = new Date(s.replace(/-/g, '/'));
    if (isNaN(d.getTime())) return s;
    var diff = Math.floor((Date.now() - d.getTime()) / 1000);
    if (diff < 60) return _L('js_time_just_now', '刚刚');
    if (diff < 3600) return _L('js_time_min_ago', '{n}分钟前', {n: Math.floor(diff / 60)});
    if (diff < 86400) return _L('js_time_hour_ago', '{n}小时前', {n: Math.floor(diff / 3600)});
    if (diff < 86400 * 30) return _L('js_time_day_ago', '{n}天前', {n: Math.floor(diff / 86400)});
    var m = d.getMonth() + 1;
    var day = d.getDate();
    return d.getFullYear() + '-' + (m < 10 ? '0' : '') + m + '-' + (day < 10 ? '0' : '') + day;
  }

  function diggHtml(id, type, num) {
    var icon = type === 'up' ? '&#xe64e;' : '&#xe64f;';
    var label = type === 'up' ? _L('js_b797f4312c', '顶') : _L('js_b40c9c72ad', '踩');
    return (
      '<a class="digg_link" data-id="' + esc(String(id)) + '" data-mid="4" data-type="' + esc(type) +
      '" href="javascript:;" aria-label="' + esc(label) +
      '"><i class="iconfont" aria-hidden="true">' + icon +
      '</i><em class="digg_num icon-num">' + esc(String(num != null ? num : 0)) + '</em></a>'
    );
  }

  function avatarHtml(uid, name) {
    var ch = String(name || '?').charAt(0) || '?';
    return (
      '<span class="user_avatar cmt-avatar" data-user-card="' + esc(String(uid || 0)) +
      '" aria-hidden="true">' + esc(ch) + '</span>'
    );
  }

  function rowHtml(item, isReply) {
    var id = item.id;
    var uid = item.user_id || 0;
    var name = item.user_name || _L('user_guest', '游客');
    var content = item.content || '';
    var up = item.up || 0;
    var down = item.down || 0;
    var timeLabel = formatTime(item.created_at);
    var replyBtn = isReply
      ? ''
      : '<a class="comment_reply" data-id="' + esc(String(id)) + '" href="javascript:;" data-lang="string_pinglun_huifu">' +
        _L('string_pinglun_huifu', '回复') + '</a>';
    var rowClass = isReply ? 'cmt-row cmt-row--reply' : 'cmt-row';
    var wrapOpen = isReply ? '<div class="comm_reply comm_reply_child comm_tops cmt-reply-item">' : '';
    var wrapClose = isReply ? '</div>' : '';
    var displayName = uid > 0 ? esc(name) : String(name);
    return (
      wrapOpen +
      '<div class="' + rowClass + '">' +
      '<div class="cmt-avatar-wrap" data-user-card="' + esc(String(uid)) + '" data-user-name="' + esc(name) + '">' +
      avatarHtml(uid, name) +
      '</div>' +
      '<div class="cmt-body">' +
      '<div class="cmt-meta"><strong class="cmt-name text_line">' + displayName + '</strong></div>' +
      '<div class="cmt-text comm_content">' + emReplace(content) + '</div>' +
      '<div class="cmt-footer">' +
      '<time class="cmt-time part_tips" datetime="' + esc(item.created_at || '') + '">' + esc(timeLabel) + '</time>' +
      '<div class="gw_action cmt-actions">' +
      diggHtml(id, 'up', up) +
      diggHtml(id, 'down', down) +
      replyBtn +
      '</div></div></div></div>' +
      wrapClose
    );
  }

  function threadHtml(item) {
    var replies = item.replies || [];
    var sub = '';
    for (var i = 0; i < replies.length; i++) {
      sub += rowHtml(replies[i], true);
    }
    return (
      '<li class="comm_each line_top margin cmt-thread">' +
      rowHtml(item, false) +
      '<div class="comm_cont cmt-replies">' + sub + '</div></li>'
    );
  }

  function pagerHtml(page, totalPages) {
    if (totalPages <= 1) return '';
    var prev = page > 1 ? page - 1 : 1;
    var next = page < totalPages ? page + 1 : totalPages;
    var nums = [];
    var from = Math.max(1, page - 2);
    var to = Math.min(totalPages, page + 2);
    var i;
    if (from > 1) {
      nums.push(1);
      if (from > 2) nums.push('…');
    }
    for (i = from; i <= to; i++) nums.push(i);
    if (to < totalPages) {
      if (to < totalPages - 1) nums.push('…');
      nums.push(totalPages);
    }
    var lis = nums.map(function (n) {
      if (n === '…') return '<li class="hidden_xs"><span>…</span></li>';
      var cls = n === page ? ' class="active"' : '';
      return '<li' + cls + '><a class="comment_page_link" href="javascript:;" data-page="' + n + '">' + n + '</a></li>';
    }).join('');
    return (
      '<div class="mac_pages">' +
      '<div class="page_tip">' + _L('js_pages_total', '共 {n} 页', {n: totalPages}) + '</div>' +
      '<ul class="page_link">' +
      '<li><a class="comment_page_link" href="javascript:;" data-page="' + prev + '">&lt;</a></li>' +
      lis +
      '<li><a class="comment_page_link" href="javascript:;" data-page="' + next + '">&gt;</a></li>' +
      '</ul></div>'
    );
  }

  function ensureListShell(container) {
    var ul = container.querySelector('ul.part_rows.comment_list_rows');
    if (!ul) {
      ul = document.createElement('ul');
      ul.className = 'part_rows comment_list_rows';
      var empty = container.querySelector('.no-message');
      if (empty) {
        container.insertBefore(ul, empty);
      } else {
        container.appendChild(ul);
      }
    }
    var pages = container.querySelector('.comment_list_pages');
    if (!pages) {
      pages = document.createElement('div');
      pages.className = 'comment_list_pages';
      ul.parentNode.insertBefore(pages, ul.nextSibling);
    }
    return { ul: ul, pages: pages, empty: container.querySelector('.no-message') };
  }

  function loadList(container, page) {
    var mid = parseInt(container.getAttribute('data-mid'), 10) || 0;
    var rid = parseInt(container.getAttribute('data-id'), 10) || 0;
    if (mid <= 0 || rid <= 0) return;

    var shell = ensureListShell(container);
    var url =
      '/api/comments?mid=' + encodeURIComponent(mid) +
      '&rid=' + encodeURIComponent(rid) +
      '&page=' + encodeURIComponent(page || 1) +
      '&per_page=' + encodeURIComponent(PER_PAGE);

    window.fetch(url, {
      credentials: 'same-origin',
      headers: { 'Accept': 'application/json' }
    }).then(function (response) {
      return response.json().catch(function () { return null; });
    }).then(function (body) {
      if (!body || body.status !== 'ok' || !body.data) return;
      var items = body.data.items || [];
      var pag = body.data.pagination || {};
      var total = parseInt(pag.total, 10) || 0;
      var cur = parseInt(pag.page, 10) || 1;
      var totalPages = parseInt(pag.total_pages, 10) || 0;

      container.setAttribute('data-comment-page', String(cur));

      if (total < 1 || items.length < 1) {
        shell.ul.innerHTML = '';
        shell.ul.style.display = 'none';
        shell.pages.innerHTML = '';
        if (shell.empty) shell.empty.style.display = '';
        return;
      }

      if (shell.empty) shell.empty.style.display = 'none';
      shell.ul.style.display = '';
      shell.ul.innerHTML = items.map(threadHtml).join('');
      shell.pages.innerHTML = pagerHtml(cur, totalPages);
    }).catch(function () {  });
  }

  function loadCaptcha(form) {
    var img = form.querySelector('img[data-comment-captcha]');
    var idInput = form.querySelector('input[name="captcha_id"]');
    if (!img) return;

    window.fetch('/api/captcha', {
      credentials: 'same-origin',
      headers: { 'Accept': 'application/json' }
    }).then(function (response) {
      return response.json().catch(function () { return null; });
    }).then(function (body) {
      var data = body && body.status === 'ok' ? body.data : null;
      if (!data || !data.image) {
        img.removeAttribute('src');
        return;
      }
      img.src = data.image;
      if (idInput) idInput.value = data.captcha_id || '';
    }).catch(function () {
      img.removeAttribute('src');
    });
  }

  function resetForm(container, form) {
    var textarea = form.querySelector('.comment_content');
    if (textarea) textarea.value = '';
    var remain = container.querySelector('.comment_remaining');
    if (remain) remain.textContent = String(MAX_LEN);
    var smt = container.querySelector('.part_rows_fa .smt');
    if (smt) smt.classList.remove('smt_hidn');
    var pidInput = form.querySelector('input[name="comment_pid"]');
    if (pidInput) pidInput.value = '0';
    var codeInput = form.querySelector('input[name="verify"]');
    if (codeInput) codeInput.value = '';
    if (container.getAttribute('data-comment-verify') === '1') {
      loadCaptcha(form);
    }
  }

  // ：「评论须登录」（容器 data-comment-login="1"）时游客聚焦评论框即弹登录框（v10 public-home-stack.js:2360）；
  // 提交收到 401 时同样弹框，并把已输入的内容存进 sessionStorage，登录成功整页刷新后填回。
  var DRAFT_KEY = 'mac_comment_draft:' + ((window.location && window.location.pathname) || '');

  function isLoggedIn() {
    return !!(window.MAC && MAC.User && Number(MAC.User.IsLogin) === 1);
  }

  function popLogin() {
    if (window.MAC && MAC.User && typeof MAC.User.Login === 'function') {
      MAC.User.Login();
      return true;
    }
    return false;
  }

  function saveDraft(form) {
    var ta = form.querySelector('.comment_content');
    try {
      if (ta && ta.value) window.sessionStorage.setItem(DRAFT_KEY, ta.value);
    } catch (e) {  }
  }

  function restoreDraft(form) {
    var ta = form.querySelector('.comment_content');
    try {
      var draft = window.sessionStorage.getItem(DRAFT_KEY);
      if (draft === null) return;
      window.sessionStorage.removeItem(DRAFT_KEY);
      if (ta && !ta.value) ta.value = draft;
    } catch (e) {  }
  }

  function submitComment(container, form, button) {
    var textarea = form.querySelector('.comment_content');
    var content = textarea ? String(textarea.value).replace(/^\s+|\s+$/g, '') : '';
    if (!content) {
      toast(_L('js_81f99de5fd', '请输入您的评论！'), 'error');
      return;
    }

    var mid = parseInt(container.getAttribute('data-mid'), 10) || 0;
    var rid = parseInt(container.getAttribute('data-id'), 10) || 0;
    if (mid <= 0) {
      toast(_L('js_3fe272d88a', '模块mid错误！'), 'error');
      return;
    }
    if (rid <= 0) {
      toast(_L('js_4f00e7ebfe', '关联id错误！'), 'error');
      return;
    }

    var pidInput = form.querySelector('input[name="comment_pid"]');
    var payload = {
      mid: mid,
      rid: rid,
      pid: pidInput ? parseInt(pidInput.value, 10) || 0 : 0,
      content: content,
      name: guestName()
    };

    if (container.getAttribute('data-comment-verify') === '1') {
      var codeInput = form.querySelector('input[name="verify"]');
      var idInput = form.querySelector('input[name="captcha_id"]');
      var code = codeInput ? String(codeInput.value).replace(/^\s+|\s+$/g, '') : '';
      if (!code) {
        toast(_L('string_login_sryzm', '请输入验证码！'), 'error');
        return;
      }
      payload.captcha_code = code;
      payload.captcha_id = idInput ? idInput.value : '';
    }

    if (button.getAttribute('data-mac-cmt-busy') === '1') {
      return;
    }
    button.setAttribute('data-mac-cmt-busy', '1');

    var headers = { 'Content-Type': 'application/json', 'Accept': 'application/json' };
    // ：/api/* 只认 Bearer、不读 Cookie，已登录会员要带上 token，否则须登录时恒 401、不须登录时记成游客
    if (window.MAC && MAC.User && MAC.User.Token) headers.Authorization = 'Bearer ' + MAC.User.Token;
    window.fetch('/api/comments', {
      method: 'POST',
      credentials: 'same-origin',
      headers: headers,
      body: JSON.stringify(payload)
    }).then(function (response) {
      return response.json().catch(function () { return null; }).then(function (body) {
        return { ok: response.ok, status: response.status, body: body };
      });
    }).then(function (result) {
      var body = result.body || {};
      if (result.ok && body.status === 'ok') {
        var pending = body.data ? parseInt(body.data.status, 10) === 0 : false;
        toast(pending
          ? _L('js_055e4547b7', '评论提交成功，等待审核')
          : _L('js_749e7cf9a2', '评论发布成功'), 'success');
        resetForm(container, form);
        if (!pending) {
          loadList(container, 1);
        }
        return;
      }
      if (result.status === 401 && popLogin()) {
        saveDraft(form);
        return;
      }
      toast(body.message || _L('js_f6540ee214', '发布失败，请稍后重试'), 'error');
      if (container.getAttribute('data-comment-verify') === '1') {
        loadCaptcha(form);
      }
    }).catch(function () {
      toast(_L('js_8d2380ddc4', '网络异常，请稍后重试'), 'error');
      // ：请求可能已到服务端、验证码已被作废，网络异常同样换图
      if (container.getAttribute('data-comment-verify') === '1') {
        loadCaptcha(form);
      }
    }).then(function () {
      button.removeAttribute('data-mac-cmt-busy');
    });
  }

  document.addEventListener('focusin', function (event) {
    var textarea = event.target;
    if (!textarea || !textarea.classList || !textarea.classList.contains('comment_content')) return;
    var container = boxOf(textarea);
    if (!container || container.getAttribute('data-comment-login') !== '1' || isLoggedIn()) return;
    if (popLogin() && textarea.blur) textarea.blur();
  });

  document.addEventListener('click', function (event) {
    var textarea = event.target.closest ? event.target.closest('.mac_comment .part_rows_fa .comment_content') : null;
    if (!textarea) return;
    var container = boxOf(textarea);
    var smt = container ? container.querySelector('.part_rows_fa .smt') : null;
    if (smt) smt.classList.add('smt_hidn');
  });

  document.addEventListener('input', function (event) {
    var textarea = event.target;
    if (!textarea || !textarea.classList || !textarea.classList.contains('comment_content')) return;
    if (textarea.value.length > MAX_LEN) {
      textarea.value = textarea.value.slice(0, MAX_LEN);
    }
    var container = boxOf(textarea);
    var remain = container ? container.querySelector('.comment_remaining') : null;
    if (remain) {
      remain.textContent = String(Math.max(0, MAX_LEN - textarea.value.length));
    }
  });

  document.addEventListener('click', function (event) {
    var button = event.target.closest ? event.target.closest('input.comment_submit.cmt_post') : null;
    if (!button) return;
    var form = formOf(button);
    var container = boxOf(button);
    if (!form || !container) return;
    submitComment(container, form, button);
  });

  document.addEventListener('click', function (event) {
    var img = event.target.closest ? event.target.closest('img[data-comment-captcha]') : null;
    if (!img) return;
    var form = formOf(img);
    if (form) loadCaptcha(form);
  });

  document.addEventListener('click', function (event) {
    var reply = event.target.closest ? event.target.closest('.mac_comment .comment_reply') : null;
    if (!reply) return;
    event.preventDefault();
    var container = boxOf(reply);
    if (!container) return;
    var form = container.querySelector('form.comment_form');
    var pidInput = form ? form.querySelector('input[name="comment_pid"]') : null;
    var id = parseInt(reply.getAttribute('data-id'), 10) || 0;
    if (pidInput) pidInput.value = String(id);
    var smt = container.querySelector('.part_rows_fa .smt');
    if (smt) smt.classList.add('smt_hidn');
    var ta = form ? form.querySelector('.comment_content') : null;
    if (ta) {
      try { ta.focus(); } catch (e) {  }
    }
  });

  document.addEventListener('click', function (event) {
    var link = event.target.closest ? event.target.closest('.mac_comment .comment_page_link') : null;
    if (!link) return;
    event.preventDefault();
    var container = boxOf(link);
    if (!container) return;
    var page = parseInt(link.getAttribute('data-page'), 10) || 1;
    loadList(container, page);
  });

  function initAll() {
    var boxes = document.querySelectorAll('.mac_comment.comm_list_box');
    for (var i = 0; i < boxes.length; i++) {
      var box = boxes[i];
      var form = box.querySelector('form.comment_form');
      if (form) restoreDraft(form);
      if (form && box.getAttribute('data-comment-verify') === '1') {
        loadCaptcha(form);
      }
      // ：独立评论页首屏已由服务端渲染（含分页），不再拉第 1 页覆盖；发表成功后仍照常刷新。
      if (box.getAttribute('data-comment-ssr') !== '1') {
        loadList(box, 1);
      }
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initAll);
  } else {
    initAll();
  }
})();
