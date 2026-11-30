// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

/**
 * 会员中心收藏 / 观看记录 / 下载记录：SSR records + 拉取内容元数据，
 * DOM 对齐 v10 user-ulog-lists（data__item / data__img / data__thumb …），
 * 才能吃到 user-plays.css / user-favs.css / user-head-early 列表样式。
 */
(function () {
  'use strict';
  var Auth = window.MacUserAuth;
  if (!Auth) return;

  var MID_PATH = { 1: 'vods', 2: 'arts', 3: 'topics', 8: 'actors', 9: 'roles', 11: 'websites', 12: 'mangas' };
  var MID_LABEL = { 1: _L('ui_7fcf42edf5', '视频'), 2: _L('ui_c75625dccf', '文章'), 3: _L('string_topic', '专题'), 8: _L('ui_696204cd45', '演员'), 9: _L('string_role', '角色'), 11: _L('ui_b3b91f7716', '网址'), 12: _L('ui_fe14807693', '漫画') };

  function root() {
    return document.querySelector('[data-mac-user-ulog]');
  }

  function toast(msg) {
    if (window.MAC && typeof MAC.alert === 'function') MAC.alert(msg);
  }

  function esc(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function escAttr(s) {
    return esc(s).replace(/'/g, '&#39;');
  }

  function typeOfRoot(el) {
    return parseInt(el.getAttribute('data-ulog-type'), 10) || 0;
  }

  function pageKind(el) {
    return (el.getAttribute('data-page') || '').trim();
  }

  function delIco(el) {
    return el.getAttribute('data-ulog-del-ico') || '/theme/default/images/plog/plog-del-ico.png';
  }

  function detailLink(it) {
    var mid = parseInt(it.mid, 10) || 0;
    var rid = parseInt(it.rid, 10) || 0;
    var sid = parseInt(it.sid, 10) || 1;
    var nid = parseInt(it.nid, 10) || 1;
    if (!rid) return '#';
    if (mid === 1) {
      if (sid > 0 && nid > 0) return '/play/' + rid + '/' + sid + '/' + nid;
      return '/vod/' + rid + '.html';
    }
    if (mid === 2) return '/art/' + rid + '.html';
    if (mid === 3) return '/topic/' + rid + '.html';
    if (mid === 12) {
      if (sid > 0 && nid > 0) return '/manga/' + rid + '/' + sid + '/' + nid;
      return '/manga/' + rid + '.html';
    }
    return '#';
  }

  function continueLink(it) {
    var mid = parseInt(it.mid, 10) || 0;
    var base = detailLink(it);
    var prog = parseInt(it.percent, 10) || 0;
    if (mid === 1 && prog > 0 && base.indexOf('/play/') === 0) {
      var sep = base.indexOf('?') >= 0 ? '&' : '?';
      return base + sep + 'ulog_watch_progress=' + encodeURIComponent(String(prog));
    }
    return base;
  }

  function fmtTime(s) {
    if (!s) return '';
    var d = new Date(String(s).replace(/-/g, '/'));
    if (isNaN(d.getTime())) return String(s);
    function p(n) { return n < 10 ? '0' + n : String(n); }
    return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) +
      ' ' + p(d.getHours()) + ':' + p(d.getMinutes()) + ':' + p(d.getSeconds());
  }

  function thumbBlock(link, name, pic) {
    return (
      '<div class="data__img">' +
      '<a class="data__thumb data__thumb--v lazyload" href="' + escAttr(link) + '" title="' + escAttr(name) + '" data-original="' + escAttr(pic || '') + '"></a>' +
      '</div>'
    );
  }

  function progressBlock(it) {
    var mid = parseInt(it.mid, 10) || 0;
    if (mid === 2 || mid === 12) {
      var nid = parseInt(it.nid, 10) || 0;
      return (
        '<div class="plays-row__progress">' +
        '<div class="progress_item play_progress">' +
        '<p><span data-lang="string_recent_read">' + _L('string_recent_read', '最近阅读') + '</span>：' +
        '<span data-lang="art_read_chapter_ordinal">' + _L('art_read_chapter_ordinal', '第') + '</span> ' + esc(nid) +
        ' <span data-lang="art_read_chapter_unit">' + _L('art_read_chapter_unit', '章') + '</span></p>' +
        '</div></div>'
      );
    }
    var prog = parseInt(it.percent, 10) || 0;
    if (prog < 0) prog = 0;
    if (prog > 100) prog = 100;
    return (
      '<div class="plays-row__progress">' +
      '<div class="progress_item play_progress">' +
      '<div class="layui-progress"><div class="layui-progress-bar" style="width:' + prog + '%"></div></div>' +
      '<p><span data-lang="string_yiguank">' + _L('string_yiguank', '已观看') + '</span> ' + prog + '%</p>' +
      '</div></div>'
    );
  }

  function playMeta(typeName, timeText) {
    return (
      '<div class="data__meta-grid">' +
      '<span class="data__meta-label" data-lang="string_vod_type">' + _L('string_vod_type', '类型：') + '</span>' +
      '<span class="data__meta-value">' + esc(typeName) + '</span>' +
      '<span class="data__meta-label" data-lang="string_vod_time">' + _L('string_vod_time', '时间：') + '</span>' +
      '<span class="data__meta-value">' + esc(timeText) + '</span>' +
      '</div>'
    );
  }

  function renderPlayItem(it, ico) {
    var mid = parseInt(it.mid, 10) || 0;
    var link = detailLink(it);
    var cont = continueLink(it);
    var typeName = MID_LABEL[mid] || _L('ui_2d711b09bd', '内容');
    var t = fmtTime(it.created_at);
    var titleExtra = mid === 1
      ? '<span class="data__play-label">（<span data-lang="string_online_play">' + _L('string_online_play', '在线播放') + '</span>）</span>'
      : '';
    var contHtml = '';
    if (mid === 1) {
      contHtml = '<a class="btn-continue show-pc" data-lang="string_jxbofang" href="' + escAttr(cont) + '">' + _L('string_jxbofang', '继续播放') + '</a>';
    } else if (mid === 2 || mid === 12) {
      contHtml = '<a class="btn-continue show-pc" data-lang="string_continue_read" href="' + escAttr(cont) + '">' + _L('string_continue_read', '继续阅读') + '</a>';
    }
    var body =
      '<div class="xz-box"><input name="ids[]" type="checkbox" value="' + escAttr(it.id) + '"></div>' +
      thumbBlock(link, _L('string_topic_feed_loading', '加载中…'), '') +
      '<div class="data__txt">' +
      '<h4 class="data__title"><a href="' + escAttr(link) + '" title="">' + _L('string_topic_feed_loading', '加载中…') + titleExtra + '</a></h4>' +
      playMeta(typeName, t) +
      '</div>' +
      progressBlock(it) +
      '<div class="data__del">' + contHtml +
      '<a class="btn-brand btn-del mac-ulog-one-del" href="javascript:void(0)" data-ulog-id="' + escAttr(it.id) + '" data-lang="string_sc">' + _L('string_sc', '删除') + '</a>' +
      '</div>';
    return (
      '<li class="data__item data__item--swipe-deletable" data-id="' + escAttr(it.id) + '" data-mid="' + escAttr(mid) + '" data-rid="' + escAttr(it.rid) + '">' +
      body +
      '<button type="button" class="ulog-swipe-delete mac-ulog-one-del" data-ulog-id="' + escAttr(it.id) + '" aria-label="' + _L('string_sc', '删除') + '" title="' + _L('string_sc', '删除') + '">' +
      '<img src="' + escAttr(ico) + '" alt="" /></button></li>'
    );
  }

  function renderFavOrDownItem(it, ico, isDown) {
    var mid = parseInt(it.mid, 10) || (isDown ? 1 : 0);
    var link = detailLink(it);
    var typeName = MID_LABEL[mid] || (isDown ? _L('ui_7fcf42edf5', '视频') : _L('ui_2d711b09bd', '内容'));
    var t = fmtTime(it.created_at);
    var body =
      '<div class="xz-box"><input name="ids[]" type="checkbox" value="' + escAttr(it.id) + '"></div>' +
      thumbBlock(link, _L('string_topic_feed_loading', '加载中…'), '') +
      '<div class="data__txt">' +
      '<h4 class="data__title"><a href="' + escAttr(link) + '" title="">' + _L('string_topic_feed_loading', '加载中…') + '</a></h4>' +
      '<p><span data-lang="string_vod_type">' + _L('string_vod_type', '类型：') + '</span>' + esc(typeName) + '</p>' +
      '<p><span data-lang="string_vod_time">' + _L('string_vod_time', '时间：') + '</span> ' + esc(t) + '</p>' +
      '</div>' +
      '<div class="data__del clearfix">' +
      '<a class="btn-brand btn-del mac-ulog-one-del" href="javascript:void(0)" data-ulog-id="' + escAttr(it.id) + '" data-lang="string_sc">' + _L('string_sc', '删除') + '</a>' +
      '</div>';
    return (
      '<li class="data__item data__item--swipe-deletable" data-id="' + escAttr(it.id) + '" data-mid="' + escAttr(mid) + '" data-rid="' + escAttr(it.rid) + '">' +
      body +
      '<button type="button" class="ulog-swipe-delete mac-ulog-one-del" data-ulog-id="' + escAttr(it.id) + '" aria-label="' + _L('string_sc', '删除') + '" title="' + _L('string_sc', '删除') + '">' +
      '<img src="' + escAttr(ico) + '" alt="" /></button></li>'
    );
  }

  function hydrate(item, meta) {
    var li = document.querySelector('li[data-id="' + item.id + '"]');
    if (!li) return;
    var name = (meta && (meta.name || meta.title)) || ('#' + item.rid);
    var pic = (meta && (meta.pic || meta.cover || meta.logo || meta.pic_thumb)) || '';
    var titleA = li.querySelector('.data__title a');
    if (titleA) {
      var extra = titleA.querySelector('.data__play-label');
      var labelHtml = extra ? extra.outerHTML : '';
      titleA.innerHTML = esc(name) + labelHtml;
      titleA.setAttribute('title', name);
    }
    var thumb = li.querySelector('.data__thumb');
    if (thumb) {
      thumb.setAttribute('title', name);
      if (pic) {
        thumb.setAttribute('data-original', pic);
        thumb.style.backgroundImage = 'url("' + String(pic).replace(/"/g, '\\"') + '")';
        thumb.classList.add('lazyloaded');
      }
    }
    var link = detailLink(item);
    li.querySelectorAll('a.data__thumb, .data__title a').forEach(function (a) {
      a.setAttribute('href', link);
    });
    var cont = li.querySelector('a.btn-continue');
    if (cont) cont.setAttribute('href', continueLink(item));
  }

  function fetchMeta(item) {
    var type = MID_PATH[item.mid];
    if (!type || !item.rid) return Promise.resolve(null);
    return Auth.apiJson('/api/' + type + '/' + encodeURIComponent(item.rid)).then(function (r) {
      return r.ok && r.body && r.body.data ? r.body.data : null;
    }).catch(function () { return null; });
  }

  function refreshLazy(scope) {
    if (typeof window.macVanillaLazyUpdate === 'function') {
      try { window.macVanillaLazyUpdate(scope || document); } catch (e) {}
    }
  }

  function markActiveTab(el) {
    var mid = 0;
    try {
      mid = parseInt(new URL(window.location.href).searchParams.get('mid') || '0', 10) || 0;
    } catch (e) {}
    el.querySelectorAll('.filter-tabs a[data-mid]').forEach(function (a) {
      var m = parseInt(a.getAttribute('data-mid'), 10) || 0;
      a.classList.toggle('active', m === mid);
    });
  }

  function bindBulk(el) {
    var all = el.querySelector('.mac-ulog-cb-all');
    var other = el.querySelector('.mac-ulog-cb-other');
    if (all) {
      all.addEventListener('click', function (e) {
        e.preventDefault();
        el.querySelectorAll('input[name="ids[]"]').forEach(function (cb) { cb.checked = true; });
      });
    }
    if (other) {
      other.addEventListener('click', function (e) {
        e.preventDefault();
        el.querySelectorAll('input[name="ids[]"]').forEach(function (cb) { cb.checked = !cb.checked; });
      });
    }
  }

  function bindSwipe(el) {
    var ul = el.querySelector('.data__list');
    if (!ul || ul.getAttribute('data-swipe-inited')) return;
    ul.setAttribute('data-swipe-inited', '1');
    var DEL_W = 72;
    var startX = 0;
    var startY = 0;
    var active = null;
    var dragging = false;

    function swipeNodes(item) {
      return Array.prototype.filter.call(item.children, function (c) {
        return !c.classList.contains('ulog-swipe-delete');
      });
    }

    function closeAll() {
      ul.querySelectorAll('.data__item--swipe-deletable').forEach(function (item) {
        item.classList.remove('is-open', 'is-dragging');
        swipeNodes(item).forEach(function (n) { n.style.transform = ''; });
      });
    }

    ul.addEventListener('touchstart', function (e) {
      if (window.matchMedia('(min-width: 821px)').matches) return;
      if (!e.touches || e.touches.length !== 1) return;
      var item = e.target.closest && e.target.closest('.data__item--swipe-deletable');
      if (!item || !ul.contains(item)) return;
      if (e.target.closest && e.target.closest('a.btn-continue')) return;
      dragging = true;
      active = item;
      startX = e.touches[0].clientX;
      startY = e.touches[0].clientY;
      item.classList.add('is-dragging');
    }, { passive: true });

    ul.addEventListener('touchmove', function (e) {
      if (!dragging || !active || !e.touches || e.touches.length !== 1) return;
      var dx = e.touches[0].clientX - startX;
      var dy = e.touches[0].clientY - startY;
      if (Math.abs(dy) > Math.abs(dx) && Math.abs(dy) > 8) {
        dragging = false;
        active.classList.remove('is-dragging');
        return;
      }
      var x = Math.max(-DEL_W, Math.min(0, dx));
      if (active.classList.contains('is-open')) x = Math.max(-DEL_W, Math.min(0, -DEL_W + dx));
      swipeNodes(active).forEach(function (n) {
        n.style.transform = 'translate3d(' + x + 'px,0,0)';
      });
    }, { passive: true });

    ul.addEventListener('touchend', function () {
      if (!active) return;
      var item = active;
      var opened = item.classList.contains('is-open');
      var cur = 0;
      var first = swipeNodes(item)[0];
      if (first && first.style.transform) {
        var m = /translate3d\((-?\d+(?:\.\d+)?)px/.exec(first.style.transform);
        if (m) cur = parseFloat(m[1]) || 0;
      }
      item.classList.remove('is-dragging');
      if (cur < -DEL_W / 2) {
        closeAll();
        item.classList.add('is-open');
        swipeNodes(item).forEach(function (n) {
          n.style.transform = 'translate3d(' + (-DEL_W) + 'px,0,0)';
        });
      } else {
        if (opened && cur > -DEL_W / 2) closeAll();
        else {
          item.classList.remove('is-open');
          swipeNodes(item).forEach(function (n) { n.style.transform = ''; });
        }
      }
      dragging = false;
      active = null;
    });

    document.addEventListener('click', function (e) {
      if (!e.target.closest || e.target.closest('.data__item--swipe-deletable')) return;
      closeAll();
    });
  }

  function renderFromSsr(el) {
    var script = el.querySelector('script[type="application/json"][data-records-json]');
    var list = el.querySelector('ul.data__list');
    if (!script || !list) return;
    var payload;
    try { payload = JSON.parse(script.textContent || '{}'); } catch (e) { return; }
    var items = payload.items || [];
    var loading = el.querySelector('.mac-ulog-loading');
    if (loading) loading.style.display = 'none';

    markActiveTab(el);

    if (!items.length) {
      list.innerHTML =
        '<li class="no-data-wrap"><div class="no-data"><div class="nodata-img"></div>' +
        '<p class="nodata-txt" data-lang="string_zwnr">' + _L('ui_d627754e79', '暂无内容~~') + '</p></div></li>';
      return;
    }

    var kind = pageKind(el);
    var ico = delIco(el);
    list.innerHTML = items.map(function (it) {
      if (kind === 'plays') return renderPlayItem(it, ico);
      return renderFavOrDownItem(it, ico, kind === 'downs');
    }).join('');

    bindSwipe(el);
    refreshLazy(list);

    items.forEach(function (it) {
      fetchMeta(it).then(function (meta) {
        hydrate(it, meta);
        refreshLazy(list);
      });
    });
  }

  function delIds(el, ids, clearAll) {
    var type = typeOfRoot(el);
    var chain;
    if (clearAll) {
      chain = Auth.apiJson('/api/user/records?type=' + encodeURIComponent(type), { method: 'DELETE' });
    } else {
      chain = Promise.all(ids.map(function (id) {
        return Auth.apiJson('/api/user/records/' + encodeURIComponent(id), { method: 'DELETE' });
      })).then(function (arr) {
        var bad = arr.find(function (r) { return !r.ok; });
        return bad || arr[0] || { ok: true, body: { status: 'ok' } };
      });
    }
    chain.then(function (r) {
      if (r.ok || (r.body && r.body.status === 'ok')) {
        window.location.reload();
        return;
      }
      toast((r.body && r.body.message) || _L('js_acf0664a54', '删除失败'));
    }).catch(function () { toast(_L('js_44ed625b19', '网络异常')); });
  }

  function init() {
    var el = root();
    if (!el) return;
    renderFromSsr(el);
    bindBulk(el);

    document.addEventListener('click', function (e) {
      var t = e.target;
      if (!t || !t.closest) return;
      if (t.closest('#btnClear, #btnClear2')) {
        e.preventDefault();
        if (window.MAC && typeof MAC.confirm === 'function') {
          MAC.confirm(_L('js_2f5fc22116', '确认清空全部记录？'), function () { delIds(el, [], true); });
        } else {
          delIds(el, [], true);
        }
        return;
      }
      if (t.closest('#btnDel')) {
        e.preventDefault();
        var ids = [];
        el.querySelectorAll('input[name="ids[]"]:checked').forEach(function (cb) {
          ids.push(cb.value);
        });
        if (!ids.length) {
          toast(_L('js_bf6395cb6e', '请选择要删除的记录'));
          return;
        }
        delIds(el, ids, false);
        return;
      }
      var one = t.closest('.mac-ulog-one-del');
      if (one) {
        e.preventDefault();
        var id = one.getAttribute('data-ulog-id');
        if (!id) return;
        if (window.MAC && typeof MAC.confirm === 'function') {
          MAC.confirm(_L('js_b28efaa010', '确认删除？'), function () { delIds(el, [id], false); });
        } else {
          delIds(el, [id], false);
        }
      }
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
