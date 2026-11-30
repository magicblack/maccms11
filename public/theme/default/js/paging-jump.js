(function () {
  'use strict';

  function buildPageUrl(url, pageSp, num) {
    var n = parseInt(num, 10);
    if (isNaN(n) || n < 1) {
      n = 1;
    }
    var u = String(url || '');
    var sp = pageSp != null ? String(pageSp) : '';
    if (sp) {
      u = u.split(sp + 'PAGELINK').join(n > 1 ? sp + n : '');
    }
    return u.split('PAGELINK').join(String(n));
  }

  function bindJumpControl(wrap, input, btn) {
    if (!input || !btn || input.getAttribute('data-mac-paging-jump-bound') === '1') {
      return;
    }
    input.setAttribute('data-mac-paging-jump-bound', '1');
    var total = parseInt(wrap.getAttribute('data-page-total'), 10) || 1;
    var pageUrl = wrap.getAttribute('data-page-url') || '';
    var pageSp = wrap.getAttribute('data-page-sp') || '';

    function go() {
      var n = parseInt(input.value, 10);
      if (isNaN(n) || n < 1) {
        input.focus();
        return;
      }
      if (n > total) {
        n = total;
      }
      window.location.href = (window.macPath || String)(buildPageUrl(pageUrl, pageSp, n));
    }

    btn.addEventListener('click', go);
    input.addEventListener('keydown', function (ev) {
      if (ev.key === 'Enter') {
        ev.preventDefault();
        go();
      }
    });
  }

  function bindJump(wrap) {
    if (!wrap || wrap.getAttribute('data-mac-paging-jump-bound') === '1') {
      return;
    }
    if (wrap.getAttribute('data-page-mode') === 'ajax') {
      return;
    }
    var inputs = wrap.querySelectorAll('.page_jump_input');
    if (!inputs.length) {
      return;
    }
    wrap.setAttribute('data-mac-paging-jump-bound', '1');
    for (var i = 0; i < inputs.length; i++) {
      var input = inputs[i];
      var inner = input.closest('.page_jump_inner');
      var btn = inner ? inner.querySelector('.page_jump_btn') : null;
      bindJumpControl(wrap, input, btn);
    }
  }

  function scan() {
    var nodes = document.querySelectorAll('.mac-paging');
    for (var i = 0; i < nodes.length; i++) {
      bindJump(nodes[i]);
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', scan);
  } else {
    scan();
  }
})();
