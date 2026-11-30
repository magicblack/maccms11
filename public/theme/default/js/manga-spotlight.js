// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

/**
 * manga spotlight — 对齐 spike manga_home_spotlight 缩略条轮播
 */
(function (win, doc) {
  'use strict';
  function formatDesc(raw, max) {
    max = max || 72;
    raw = (raw || '').replace(/\s+/g, ' ').trim();
    if (!raw) return _L('no_string_vod_jj', '暂无简介');
    if (raw.length <= max) return raw;
    return raw.slice(0, max) + '…';
  }

  function setBg(el, url) {
    if (!el || !url) return;
    el.style.backgroundImage = "url('" + url.replace(/'/g, '%27') + "')";
  }

  function renderPick(root, btn) {
    if (!root || !btn) return;
    var name = root.querySelector('[data-spot-name]');
    var tags = root.querySelector('[data-spot-tags]');
    var desc = root.querySelector('[data-spot-desc]');
    var link = root.querySelector('[data-spot-link]');
    var bg = root.querySelector('[data-spot-bg]');
    var hero = root.querySelector('[data-spot-img]');
    var nextImg = btn.getAttribute('data-img') || '';
    var href = btn.getAttribute('data-href') || '#';
    var label = btn.getAttribute('data-name') || '';
    var tagList = (btn.getAttribute('data-tags') || '').split(',').map(function (t) {
      return t.trim();
    }).filter(Boolean).slice(0, 3);

    if (name) name.textContent = label;
    if (desc) desc.textContent = formatDesc(btn.getAttribute('data-desc') || '');
    if (link) link.setAttribute('href', href);

    root.querySelectorAll('[data-spot-art]').forEach(function (node) {
      node.setAttribute('href', href);
      if (label) node.setAttribute('aria-label', label);
    });

    if (bg && nextImg && bg.getAttribute('data-current') !== nextImg) {
      bg.setAttribute('data-current', nextImg);
      bg.style.opacity = '0';
      setTimeout(function () {
        setBg(bg, nextImg);
        bg.style.opacity = '1';
      }, 140);
    }

    if (hero && nextImg) {
      hero.style.opacity = '0';
      setTimeout(function () {
        setBg(hero, nextImg);
        hero.style.opacity = '1';
      }, 120);
    }

    if (tags) {
      tags.innerHTML = '';
      if (!tagList.length) {
        var em = doc.createElement('span');
        em.textContent = _L('ui_fe14807693', '漫画');
        tags.appendChild(em);
      } else {
        tagList.forEach(function (t) {
          var s = doc.createElement('span');
          s.textContent = t;
          tags.appendChild(s);
        });
      }
    }

    root.querySelectorAll('.mc-spot__thumb').forEach(function (t) {
      var on = t === btn;
      t.classList.toggle('is-on', on);
      t.setAttribute('aria-selected', on ? 'true' : 'false');
    });
  }

  function initPick(root) {
    if (!root || root._pickInited) return;
    root._pickInited = true;
    var thumbs = Array.prototype.slice.call(root.querySelectorAll('.mc-spot__thumb'));
    if (thumbs.length < 2) return;
    var idx = 0;
    var timer = null;

    function go(n) {
      idx = (n + thumbs.length) % thumbs.length;
      renderPick(root, thumbs[idx]);
    }

    function arm() {
      clearInterval(timer);
      if (win.matchMedia && win.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
      timer = setInterval(function () { go(idx + 1); }, 5000);
    }

    root.addEventListener('click', function (e) {
      var btn = e.target.closest('.mc-spot__thumb');
      if (!btn || !root.contains(btn)) return;
      e.preventDefault();
      go(parseInt(btn.getAttribute('data-i'), 10) || 0);
      arm();
    });
    root.addEventListener('mouseenter', function () { clearInterval(timer); });
    root.addEventListener('mouseleave', arm);
    arm();
  }

  function boot() {
    var nodes = doc.querySelectorAll('[data-component="manga_home_spotlight"][data-mc-pick]');
    Array.prototype.forEach.call(nodes, initPick);
  }

  if (doc.readyState === 'loading') {
    doc.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }
})(window, document);
