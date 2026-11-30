// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

(function () {
  'use strict';
  function chunks(root, selector) {
    return Array.prototype.slice.call(root.querySelectorAll(selector));
  }

  
  // 跑马灯：CSS 的滚动动画挂在 `.player_infotip--scroll` 上，由这里在内容真的
  // 超出可视宽度时才加上。动画用 translateX(-50%) 做无缝循环，前提是 track 里
  // 备了两份内容；只有一份的话滚到一半会跳，所以一并作为门槛。
  function syncMarquee(root) {
    var viewport = root.querySelector('.player_infotip__viewport');
    var track = root.querySelector('.player_infotip__track');
    if (!viewport || !track) return;

    var seamless = track.children.length > 1;
    var overflow = track.scrollWidth > viewport.clientWidth + 1;
    root.classList.toggle('player_infotip--scroll', seamless && overflow);
  }

  function syncMarquees() {
    chunks(document, '.player_infotip--marquee').forEach(syncMarquee);
  }

  function activateSource(tab) {
    var tabsBox = tab.closest('#NumTab') || document.getElementById('NumTab');
    var sourceBox = document.querySelector('.js-vod-play-source-body');
    if (!tabsBox || !sourceBox) return;

    var tabs = chunks(tabsBox, 'a');
    var boxes = chunks(sourceBox, '.play_list_box');
    var index = tabs.indexOf(tab);
    if (index < 0) return;

    tabs.forEach(function (item) {
      item.classList.toggle('active', item === tab);
    });
    boxes.forEach(function (box, i) {
      box.classList.toggle('show', i === index);
      box.classList.toggle('hide', i !== index);
    });

    var name = tab.getAttribute('data-player-show') || tab.textContent || '';
    chunks(document, '.js-vod-playlist-marquee .player_infotip__name').forEach(function (node) {
      node.textContent = name;
    });

    // 名字换了，文案宽度跟着变，重新判断要不要滚
    chunks(document, '.js-vod-playlist-marquee').forEach(syncMarquee);
  }

  function toggleExpand(button) {
    var box = button.closest('.playlist_notfull');
    if (!box) return;

    var collapsed = box.classList.toggle('is-collapsed');
    button.setAttribute('aria-expanded', collapsed ? 'false' : 'true');

    var label = button.querySelector('.vod-playlist-expand-label');
    if (label) label.textContent = collapsed ? _L('string_vod_expand', '展开全部') : _L('string_vod_pull', '收起全部');
  }

  document.addEventListener('click', function (event) {
    var tab = event.target.closest ? event.target.closest('#NumTab a') : null;
    if (tab) {
      activateSource(tab);
      return;
    }

    var button = event.target.closest ? event.target.closest('.js-vod-playlist-expand') : null;
    if (button) toggleExpand(button);
  });

  syncMarquees();
  window.addEventListener('load', syncMarquees);

  var resizeTimer = null;
  window.addEventListener('resize', function () {
    clearTimeout(resizeTimer);
    resizeTimer = setTimeout(syncMarquees, 150);
  });
})();
