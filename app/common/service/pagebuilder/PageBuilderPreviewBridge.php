<?php

declare(strict_types=1);

namespace app\common\service\pagebuilder;

/**
 * 前台预览 iframe（跨域）与搭建器父页的选中通信。
 */
final class PageBuilderPreviewBridge
{
    public static function inlineScript(): string
    {
        return <<<'JS'
<script>
(function () {
  if (window.__macPbPreviewBridge) return;
  window.__macPbPreviewBridge = 1;
  /* 仅搭建器预览 iframe 内启用；独立打开前台时不得拦截链接/按钮 */
  if (window.parent === window) {
    return;
  }
  document.documentElement.classList.add('pb-preview-mode');
  if (document.body) document.body.classList.add('pb-preview-mode');
  else document.addEventListener('DOMContentLoaded', function () {
    document.body && document.body.classList.add('pb-preview-mode');
  });

  var st = document.createElement('style');
  st.id = 'mac-pb-preview-bridge-style';
  st.textContent = [
    /* 子孙默认不接事件；任意深度嵌套 host 自行接住（勿再写 .host .host * {none}，会点穿 3+ 层） */
    'body.pb-preview-mode .pb-block-host * { pointer-events: none !important; }',
    'body.pb-preview-mode .pb-block-host { pointer-events: auto !important; cursor: pointer !important; position: relative !important; transition: outline 0.15s ease, box-shadow 0.15s ease; z-index: 1; }',
    'body.pb-preview-mode .pb-block-host .pb-block-host { pointer-events: auto !important; z-index: 2; }',
    /* filmstrip 槽位：display:contents 无盒，仍要能参与命中链与高亮类 */
    'body.pb-preview-mode .pb-surround-slot { pointer-events: auto !important; cursor: pointer !important; position: relative !important; }',
    'body.pb-preview-mode .pb-block-host:hover { outline: 2px solid #40cc92 !important; outline-offset: -2px; z-index: 50 !important; }',
    'body.pb-preview-mode .pb-block-host .pb-block-host:hover { z-index: 80 !important; }',
    'body.pb-preview-mode .pb-block-host .pb-block-host.is-pb-selected,',
    'body.pb-preview-mode .pb-block-host .pb-block-host.pb-block-selected { z-index: 10000 !important; }',
    'body.pb-preview-mode .pb-block-host.is-pb-selected,',
    'body.pb-preview-mode .pb-block-host.pb-block-selected {',
    '  outline: 3px solid #2563eb !important; outline-offset: -3px; box-shadow: none !important; z-index: 9999 !important; isolation: isolate;',
    '}',
    'body.pb-preview-mode .pb-block-host.is-pb-selected::after,',
    'body.pb-preview-mode .pb-block-host.pb-block-selected::after {',
    '  content: attr(data-pb-component); position: absolute; top: 8px; right: 10px; z-index: 10001;',
    '  font-size: 11px; padding: 4px 10px; border-radius: 4px; background: #2563eb; color: #fff;',
    '  pointer-events: none; font-family: system-ui, sans-serif; box-shadow: 0 2px 8px rgba(0,0,0,0.25);',
    '}',
    'body.pb-preview-mode .pb-cf[data-pb-surround-layout] > .pb-surround-slot:not(.pb-surround-empty):hover {',
    '  outline: 2px solid #40cc92 !important; outline-offset: -2px; z-index: 50 !important;',
    '}',
    'body.pb-preview-mode .pb-cf[data-pb-surround-layout] .pb-surround-slot.pb-surround-slot-selected {',
    '  outline: 3px solid #2563eb !important; outline-offset: -3px; z-index: 9999 !important;',
    '}',
    /* 空主内容区占位 */
    'body.pb-preview-mode .pbs-main:not(:has(> .pb-block-host)),',
    'body.pb-preview-mode [data-pb-region="content"]:not(:has(.pb-block-host)),',
    'body.pb-preview-mode .pb-content-empty {',
    '  min-height: 160px; position: relative;',
    '}',
    'body.pb-preview-mode .pbs-main:not(:has(> .pb-block-host))::after,',
    'body.pb-preview-mode .pb-content-empty::after {',
    '  content: "从左侧拖入组件到此处"; position: absolute; inset: 16px; display: flex;',
    '  align-items: center; justify-content: center; border: 2px dashed rgba(64,204,146,0.55);',
    '  border-radius: 12px; background: rgba(64,204,146,0.08); color: #64748b;',
    '  font-size: 14px; font-family: system-ui, sans-serif; pointer-events: none;',
    '}'
  ].join('');
  (document.head || document.documentElement).appendChild(st);

  function unionContentRect(root) {
    if (!root || !root.querySelectorAll) {
      return { left: 0, top: 0, right: 0, bottom: 0, width: 0, height: 0 };
    }
    var direct = root.getBoundingClientRect && root.getBoundingClientRect();
    if (direct && direct.width > 4 && direct.height > 4) {
      return {
        left: direct.left, top: direct.top, right: direct.right, bottom: direct.bottom,
        width: direct.width, height: direct.height
      };
    }
    var nodes = root.querySelectorAll('*');
    var left = Infinity, top = Infinity, right = -Infinity, bottom = -Infinity, found = false;
    for (var i = 0; i < nodes.length; i++) {
      var r = nodes[i].getBoundingClientRect();
      if (!r || r.width < 1 || r.height < 1) continue;
      found = true;
      left = Math.min(left, r.left);
      top = Math.min(top, r.top);
      right = Math.max(right, r.right);
      bottom = Math.max(bottom, r.bottom);
    }
    if (!found) {
      return { left: 0, top: 0, right: 0, bottom: 0, width: 0, height: 0 };
    }
    return { left: left, top: top, right: right, bottom: bottom, width: right - left, height: bottom - top };
  }

  function filmstripSlotBounds(layoutHost, slotName) {
    var sel = slotName === 'banner' ? '.pb-surround-slot--banner' : '.pb-surround-slot--feed';
    var slot = layoutHost.querySelector(sel);
    if (slot) {
      var childHost = slot.querySelector(':scope > .pb-block-host') || slot.querySelector('.pb-block-host');
      if (childHost) {
        var cr = unionContentRect(childHost);
        if (cr.width > 4 && cr.height > 4) return cr;
      }
      var sr = unionContentRect(slot);
      if (sr.width > 4 && sr.height > 4) return sr;
    }
    var layout = layoutHost.querySelector('[data-pb-surround-layout]') || layoutHost.querySelector('.bili-feed.pb-cf') || layoutHost;
    var hr = unionContentRect(layout);
    if (!hr.width || !hr.height) return null;
    var split = hr.left + hr.width * 0.42;
    if (slotName === 'banner') {
      return { left: hr.left, top: hr.top, right: split, bottom: hr.bottom, width: split - hr.left, height: hr.height };
    }
    return { left: split, top: hr.top, right: hr.right, bottom: hr.bottom, width: hr.right - split, height: hr.height };
  }

  function resolveFilmstripSlotFromPoint(layoutHost, clientX, clientY) {
    var banner = filmstripSlotBounds(layoutHost, 'banner');
    if (banner && clientX >= banner.left && clientX <= banner.right && clientY >= banner.top && clientY <= banner.bottom) {
      return 'banner';
    }
    var feed = filmstripSlotBounds(layoutHost, 'feed');
    if (feed && clientX >= feed.left && clientX <= feed.right && clientY >= feed.top && clientY <= feed.bottom) {
      return 'feed';
    }
    var layout = layoutHost.querySelector('[data-pb-surround-layout]') || layoutHost.querySelector('.bili-feed.pb-cf') || layoutHost;
    var hr = unionContentRect(layout);
    return clientX < hr.left + hr.width * 0.42 ? 'banner' : 'feed';
  }

  function resolveFilmstripInnerHost(layoutHost, clientX, clientY) {
    if (!layoutHost) return null;
    var comp = layoutHost.getAttribute('data-pb-component') || '';
    if (comp !== 'filmstrip_layout') return layoutHost;
    var slotName = resolveFilmstripSlotFromPoint(layoutHost, clientX, clientY);
    var slotSel = slotName === 'banner' ? '.pb-surround-slot--banner' : '.pb-surround-slot--feed';
    var inner = layoutHost.querySelector(slotSel + ' .pb-block-host');
    return inner || layoutHost;
  }

  function hostFromEventTarget(t, clientX, clientY) {
    /* filmstrip 子 host / 槽位均为 display:contents，elementsFromPoint 看不到它们；
       对齐 v10：命中 filmstrip_layout 后按坐标解析 banner|feed 槽内 host */
    if (typeof clientX === 'number' && typeof clientY === 'number' && document.elementsFromPoint) {
      try {
        var stack = document.elementsFromPoint(clientX, clientY) || [];
        var layoutHost = null;
        var i, el, node, slot, slotHost;
        for (i = 0; i < stack.length; i++) {
          el = stack[i];
          if (!el || !el.classList) continue;
          if (el.classList.contains('pb-block-host')) {
            var c = el.getAttribute('data-pb-component') || '';
            if (c === 'filmstrip_layout') {
              layoutHost = el;
              break;
            }
            return el;
          }
        }
        if (layoutHost) {
          return resolveFilmstripInnerHost(layoutHost, clientX, clientY);
        }
        for (i = 0; i < stack.length; i++) {
          node = stack[i];
          if (!node || !node.closest) continue;
          slot = node.closest('.pb-surround-slot');
          if (slot) {
            slotHost = slot.querySelector('.pb-block-host');
            if (slotHost) return slotHost;
          }
        }
        /* 再兜底：从栈顶节点沿 DOM 上溯（含 display:contents 祖先）取最深 host */
        var deepest = null, deepestDepth = -1;
        function consider(start) {
          var cur = start, depth = 0;
          while (cur && cur !== document.body) {
            if (cur.classList && cur.classList.contains('pb-block-host')) {
              var d = 0, p = cur;
              while (p && p.parentElement) { d++; p = p.parentElement; }
              if (d > deepestDepth) { deepestDepth = d; deepest = cur; }
              break;
            }
            cur = cur.parentElement;
            depth++;
            if (depth > 40) break;
          }
        }
        for (i = 0; i < Math.min(stack.length, 12); i++) consider(stack[i]);
        if (deepest) {
          if ((deepest.getAttribute('data-pb-component') || '') === 'filmstrip_layout') {
            return resolveFilmstripInnerHost(deepest, clientX, clientY);
          }
          return deepest;
        }
      } catch (err) {}
    }
    var el2 = t;
    while (el2 && el2 !== document.body) {
      if (el2.classList && el2.classList.contains('pb-block-host')) {
        if ((el2.getAttribute('data-pb-component') || '') === 'filmstrip_layout' && typeof clientX === 'number') {
          return resolveFilmstripInnerHost(el2, clientX, clientY);
        }
        return el2;
      }
      if (el2.classList && el2.classList.contains('pb-surround-slot')) {
        var sh = el2.querySelector('.pb-block-host');
        if (sh) return sh;
      }
      el2 = el2.parentElement;
    }
    return null;
  }

  function clearSurroundSlotHighlights() {
    document.querySelectorAll('.pb-surround-slot.pb-surround-slot-selected').forEach(function (n) {
      n.classList.remove('pb-surround-slot-selected');
    });
  }

  function syncSurroundSlotHighlight(host) {
    clearSurroundSlotHighlights();
    if (!host || !host.closest) return;
    var slot = host.closest('.pb-surround-slot');
    if (slot) slot.classList.add('pb-surround-slot-selected');
  }

  var selectedHostEl = null;
  var overlaySyncRaf = 0;

  function ensureSelectOverlay() {
    var ov = document.getElementById('mac-pb-select-overlay');
    if (!ov) {
      ov = document.createElement('div');
      ov.id = 'mac-pb-select-overlay';
      ov.setAttribute('aria-hidden', 'true');
      ov.style.cssText = [
        'position:fixed', 'pointer-events:none', 'z-index:10002',
        'border:3px solid #2563eb', 'box-sizing:border-box', 'border-radius:6px',
        'display:none', 'box-shadow:0 0 0 1px rgba(37,99,235,0.25)'
      ].join(';');
      var lab = document.createElement('span');
      lab.id = 'mac-pb-select-overlay-label';
      lab.style.cssText = [
        'position:absolute', 'top:8px', 'right:10px', 'font-size:11px',
        'padding:4px 10px', 'border-radius:4px', 'background:#2563eb', 'color:#fff',
        'font-family:system-ui,sans-serif', 'box-shadow:0 2px 8px rgba(0,0,0,0.25)'
      ].join(';');
      ov.appendChild(lab);
      (document.body || document.documentElement).appendChild(ov);
    }
    return ov;
  }

  function hideSelectOverlay() {
    var ov = document.getElementById('mac-pb-select-overlay');
    if (ov) ov.style.display = 'none';
  }

  function showSelectOverlay(host) {
    if (!host || !document.contains(host)) { hideSelectOverlay(); return; }
    var r = unionContentRect(host);
    if (r.width < 4 || r.height < 4) { hideSelectOverlay(); return; }
    /* 完全滚出视口则隐藏，避免残留错位框 */
    var vw = window.innerWidth || document.documentElement.clientWidth || 0;
    var vh = window.innerHeight || document.documentElement.clientHeight || 0;
    if (r.bottom < 0 || r.right < 0 || r.top > vh || r.left > vw) {
      hideSelectOverlay();
      return;
    }
    var ov = ensureSelectOverlay();
    var lab = document.getElementById('mac-pb-select-overlay-label');
    if (lab) lab.textContent = host.getAttribute('data-pb-component') || '';
    ov.style.display = 'block';
    /* 用视口坐标直接贴 host，勿 Math.max(0)——部分滚出时会把框顶到 0 造成错位 */
    ov.style.left = r.left + 'px';
    ov.style.top = r.top + 'px';
    ov.style.width = r.width + 'px';
    ov.style.height = r.height + 'px';
  }

  function resyncSelectOverlay() {
    if (!selectedHostEl) { hideSelectOverlay(); return; }
    if (!document.contains(selectedHostEl)) {
      selectedHostEl = null;
      hideSelectOverlay();
      return;
    }
    showSelectOverlay(selectedHostEl);
  }

  function scheduleSelectOverlaySync() {
    if (overlaySyncRaf) return;
    overlaySyncRaf = window.requestAnimationFrame(function () {
      overlaySyncRaf = 0;
      resyncSelectOverlay();
    });
  }

  function clearSelected() {
    document.querySelectorAll('.pb-block-host.is-pb-selected, .pb-block-host.pb-block-selected').forEach(function (n) {
      n.classList.remove('is-pb-selected');
      n.classList.remove('pb-block-selected');
    });
    clearSurroundSlotHighlights();
    selectedHostEl = null;
    hideSelectOverlay();
  }

  function applySelected(host) {
    clearSelected();
    if (!host) return;
    selectedHostEl = host;
    host.classList.add('is-pb-selected');
    host.classList.add('pb-block-selected');
    syncSurroundSlotHighlight(host);
    /* display:contents 的 filmstrip 子 host 自身无 outline，用浮动框标出选区 */
    showSelectOverlay(host);
  }

  function postSelect(host) {
    if (!host) return;
    var path = host.getAttribute('data-pb-path');
    var component = host.getAttribute('data-pb-component') || '';
    if (!path) return;
    applySelected(host);
    window.parent.postMessage({
      source: 'mac-pb-preview',
      type: 'select',
      path: path,
      component: component
    }, '*');
  }

  document.addEventListener('click', function (e) {
    var host = hostFromEventTarget(e.target, e.clientX, e.clientY);
    if (!host) return;
    postSelect(host);
    e.preventDefault();
    e.stopPropagation();
  }, true);

  document.addEventListener('contextmenu', function (e) {
    var host = hostFromEventTarget(e.target, e.clientX, e.clientY);
    if (!host) return;
    var path = host.getAttribute('data-pb-path');
    var component = host.getAttribute('data-pb-component') || '';
    if (!path) return;
    e.preventDefault();
    e.stopPropagation();
    postSelect(host);
    window.parent.postMessage({
      source: 'mac-pb-preview',
      type: 'contextmenu',
      path: path,
      component: component,
      clientX: e.clientX,
      clientY: e.clientY
    }, '*');
  }, true);

  window.addEventListener('message', function (ev) {
    var d = ev.data;
    if (!d || d.source !== 'mac-pb-parent') return;
    if (d.type === 'highlight') {
      clearSelected();
      if (!d.path) return;
      var host = document.querySelector('.pb-block-host[data-pb-path="' + CSS.escape(String(d.path)) + '"]');
      if (!host && d.component) {
        host = document.querySelector('.pb-block-host[data-pb-component="' + CSS.escape(String(d.component)) + '"]');
      }
      if (host) applySelected(host);
      return;
    }
    if (d.type === 'clear-highlight') {
      clearSelected();
    }
  });

  /* 捕获阶段监听任意滚动容器（含 filmstrip 内层），滚动时重锚定 fixed 选中框 */
  window.addEventListener('scroll', scheduleSelectOverlaySync, true);
  window.addEventListener('resize', scheduleSelectOverlaySync);
  if (window.visualViewport) {
    window.visualViewport.addEventListener('resize', scheduleSelectOverlaySync);
    window.visualViewport.addEventListener('scroll', scheduleSelectOverlaySync);
  }
})();
</script>

JS;
    }

    /**
     * 在最后一个 `</body>` 前插入点选桥（已含则原样返回）。 起只由 `ThemePreviewResolve` 对搭建器画布（`td_pb_edit=1`）的响应调用。
     */
    public static function injectIntoLayout(string $layoutTwig): string
    {
        $script = self::inlineScript();
        if (str_contains($layoutTwig, '__macPbPreviewBridge')) {
            return $layoutTwig;
        }
        $pos = strripos($layoutTwig, '</body>');
        if ($pos === false) {
            return $layoutTwig . "\n" . $script;
        }

        return substr($layoutTwig, 0, $pos) . $script . substr($layoutTwig, $pos);
    }
}
