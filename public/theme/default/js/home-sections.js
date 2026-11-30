// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

(function () {
  'use strict';
  var LIMIT = 6;
  var FILLED_ATTR = 'data-home-filled';
  var TOPIC_API = '/api/topics/recommend';
  var RANK_PAGE = (window.macLangPath || String)('/label/rank');

  var SECTIONS = [
    '#js-home-type-sections .hu-section-wrap',
    '#js-home-manga-list',
    '#js-home-art-list',
    '#js-home-actor-list',
    '#js-home-live-list',
  ].join(',');

  function esc(text) {
    return String(text == null ? '' : text)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function parseJsonById(id, fallback) {
    var el = document.getElementById(id);
    if (!el) return fallback;
    try {
      var v = JSON.parse(el.textContent || el.innerText || 'null');
      return v == null ? fallback : v;
    } catch (e) {
      return fallback;
    }
  }

  
  function sectionUrl(section) {
    // ：区块可指定取卡片的地址（推荐明星按站长配置的明星 ID），否则抓「更多」链接
    var src = String(section.getAttribute('data-home-src') || '').trim();
    if (src) return src;
    var link = section.querySelector('.pc_more[href]') || section.querySelector('.section-title-link[href]');
    return link ? String(link.getAttribute('href') || '').trim() : '';
  }

  
  function normalizeCard(item, index) {
    var num = 'num_' + (index + 1);
    var classes = [];
    item.classList.forEach(function (name) {
      if (name.indexOf('vod-show') === 0 || /^num_\d+$/.test(name)) return;
      classes.push(name);
    });
    classes.push(num);
    item.className = classes.join(' ');

    item.querySelectorAll('[class*="vod-show"]').forEach(function (node) {
      var kept = [];
      node.classList.forEach(function (name) {
        if (name.indexOf('vod-show') !== 0) kept.push(name);
      });
      node.className = kept.join(' ');
    });

    item.querySelectorAll('[data-num]').forEach(function (node) {
      node.setAttribute('data-num', num);
    });

    
    item.querySelectorAll('.vodlist_thumb > img').forEach(function (img) {
      img.parentNode.removeChild(img);
    });
  }

  function emptyState() {
    var item = document.createElement('li');
    item.className = 'home-csr-empty';
    item.innerHTML = '<div class="no-data"><div class="nodata-img"></div><p class="nodata-txt">' +
      esc(_L('ui_21efd88b67', '暂无数据')) + '</p></div>';
    return item;
  }

  
  function allCards(html) {
    if (!html) return [];
    var doc = new DOMParser().parseFromString(html, 'text/html');
    var nodes = doc.querySelectorAll('ul.vodlist li.vodlist_item, ul.img-list li.vodlist_item, ul.artlist li.artlist_item');
    var cards = [];
    for (var i = 0; i < nodes.length; i += 1) {
      if (nodes[i].classList.contains('home-csr-empty')) continue;
      cards.push(nodes[i]);
    }
    return cards;
  }

  /* ：每块条数取列表自身的 data-num（模板按 theme.vod/manga/art.hnum 输出），缺省 LIMIT */
  function limitOf(box) {
    var n = box ? parseInt(box.getAttribute('data-num'), 10) : NaN;
    return n > 0 ? n : LIMIT;
  }

  function pickCards(html, start, limit) {
    start = parseInt(start, 10) || 0;
    if (start < 0) start = 0;
    return allCards(html).slice(start, start + limit);
  }

  function withPage(url, page) {
    page = parseInt(page, 10) || 1;
    if (page < 1) page = 1;
    try {
      var u = new URL(url, window.location.origin);
      if (page <= 1) {
        u.searchParams.delete('page');
      } else {
        u.searchParams.set('page', String(page));
      }
      return u.pathname + u.search + u.hash;
    } catch (e) {
      var base = String(url || '').split('#')[0];
      var hash = String(url || '').indexOf('#') >= 0 ? '#' + String(url).split('#').slice(1).join('#') : '';
      if (page <= 1) {
        return base.replace(/([?&])page=\d+/g, '').replace(/\?&/, '?').replace(/\?$/, '') + hash;
      }
      return base + (base.indexOf('?') >= 0 ? '&' : '?') + 'page=' + page + hash;
    }
  }

  function triggerLazy(root) {
    var scope = root || document;
    var thumbs = scope.querySelectorAll('.vodlist_thumb.lazyload, .topiclist_thumb.lazyload, .ranklist_thumb.lazyload, .artlist_thumb.lazyload');
    var vh = window.innerHeight || document.documentElement.clientHeight || 0;
    thumbs.forEach(function (el) {
      var src = (el.getAttribute('data-original') || '').trim();
      if (!src || el.classList.contains('lazyloaded')) return;
      var rect = el.getBoundingClientRect();
      var inView = rect.bottom > -220 && rect.top < vh + 220 && rect.width > 0 && rect.height > 0;
      if (!inView) return;
      el.style.backgroundImage = 'url("' + src.replace(/\\/g, '\\\\').replace(/"/g, '\\"') + '")';
      el.classList.add('lazyloaded');
      el.classList.remove('lazyerror');
    });
    if (window.MacCatalogMedia && typeof window.MacCatalogMedia.requeueLazyElement === 'function') {
      thumbs.forEach(function (el) {
        if (!el.classList.contains('lazyloaded')) {
          window.MacCatalogMedia.requeueLazyElement(el);
        }
      });
    }
    if (window.MacCatalogMedia && typeof window.MacCatalogMedia.triggerLazyload === 'function') {
      window.MacCatalogMedia.triggerLazyload(scope);
    } else if (typeof window.macVanillaLazyUpdate === 'function') {
      window.macVanillaLazyUpdate();
    }
  }

  function render(box, cards) {
    box.classList.add('vodlist', 'img-list');
    /* 换一换不得清空：新批次为空时保留当前卡片 */
    if (!cards.length) {
      if (box.querySelector('.vodlist_item, .topiclist_item, .balist_item, .guess-card, .artlist_item')) {
        return;
      }
      box.innerHTML = '';
      box.appendChild(emptyState());
      return;
    }
    box.innerHTML = '';
    cards.forEach(function (card, index) {
      normalizeCard(card, index);
      box.appendChild(card);
    });
    // 卡片取自分类页片段（中文原文），插入后按当前语言包替换
    if (window.MAC && MAC.ApplyLang) MAC.ApplyLang(box);
    triggerLazy(box);
  }

  function withHtmxMark(raw) {
    try {
      var u = new URL(raw, location.href);
      if (u.origin !== location.origin) return raw;
      u.searchParams.set('_khtmx', '1');
      return u.pathname + u.search;
    } catch (e) {
      return raw + (raw.indexOf('?') >= 0 ? '&' : '?') + '_khtmx=1';
    }
  }

  function fill(section) {
    if (section.getAttribute(FILLED_ATTR)) return;
    section.setAttribute(FILLED_ATTR, '1');
    section.setAttribute('data-home-page', '1');
    section.setAttribute('data-home-offset', '0');

    var box = section.querySelector('.hu-vlist');
    if (!box) return;

    var url = sectionUrl(section);
    if (!url) {
      render(box, []);
      return;
    }

    fetch(withHtmxMark(url), { headers: { 'HX-Request': 'true' }, credentials: 'same-origin' })
      .then(function (response) {
        return response.ok ? response.text() : '';
      })
      .then(function (html) {
        render(box, pickCards(html, 0, limitOf(box)));
      })
      .catch(function () {
        render(box, []);
      });
  }

  function refreshSection(section, btn) {
    if (!section || section.getAttribute('data-home-refreshing') === '1') return;

    var box = section.querySelector('.hu-vlist');
    var url = sectionUrl(section);
    if (!box || !url) return;

    var page = parseInt(section.getAttribute('data-home-page'), 10) || 1;
    var offset = parseInt(section.getAttribute('data-home-offset'), 10) || 0;
    var limit = limitOf(box);
    offset += limit;

    section.setAttribute('data-home-refreshing', '1');
    if (btn) btn.classList.add('is-loading');

    function finish() {
      section.removeAttribute('data-home-refreshing');
      if (btn) btn.classList.remove('is-loading');
    }

    function load(p, off, wrapped) {
      fetch(withHtmxMark(withPage(url, p)), { headers: { 'HX-Request': 'true' }, credentials: 'same-origin' })
        .then(function (response) {
          return response.ok ? response.text() : '';
        })
        .then(function (html) {
          var all = allCards(html);
          if (!all.length) {
            if (p > 1 && !wrapped) {
              load(1, 0, true);
              return;
            }
            section.setAttribute('data-home-page', '1');
            section.setAttribute('data-home-offset', '0');
            /* 仍无数据则保留旧列表，不刷成空态 */
            if (!box.querySelector('.vodlist_item, .topiclist_item, .balist_item, .artlist_item')) {
              render(box, []);
            }
            finish();
            return;
          }
          if (off >= all.length) {
            load(p + 1, 0, wrapped);
            return;
          }
          var slice = all.slice(off, off + limit);
          if (!slice.length) {
            if (!wrapped) {
              load(1, 0, true);
              return;
            }
            section.setAttribute('data-home-page', '1');
            section.setAttribute('data-home-offset', '0');
            if (!box.querySelector('.vodlist_item, .topiclist_item, .balist_item, .artlist_item')) {
              render(box, []);
            }
            finish();
            return;
          }
          section.setAttribute('data-home-page', String(p));
          section.setAttribute('data-home-offset', String(off));
          render(box, slice);
          finish();
        })
        .catch(function () {
          finish();
        });
    }

    load(page, offset, false);
  }

  function bindRefresh() {
    document.addEventListener('click', function (e) {
      var btn = e.target && e.target.closest ? e.target.closest('.home-refresh-btn') : null;
      if (!btn) return;
      e.preventDefault();
      var target = String(btn.getAttribute('data-target') || '').trim();
      if (!target) return;
      var section = document.querySelector(target);
      if (!section) return;
      refreshSection(section, btn);
    });
  }

  function homeTopicRecommendIdsParam() {
    var cells = parseJsonById('js-home-topic-cards-json', []);
    var parts = [];
    for (var i = 0; i < 5; i++) {
      var c = cells[i] && typeof cells[i] === 'object' ? cells[i] : {};
      var tid = parseInt(c.topic_id, 10);
      if (isNaN(tid) || tid < 0) tid = 0;
      parts.push(tid > 0 ? String(tid) : '0');
    }
    return parts.join(',');
  }

  // 中文按「万」计；其它语言按 K 计（「1.2万」= 12K），译文只负责措辞
  function viewsLarge(n) {
    if (/^zh/i.test(document.documentElement.getAttribute('lang') || 'zh')) {
      return _L('js_views_wan', '{n}万人浏览', {n: (Math.round((n / 10000) * 10) / 10).toFixed(1)});
    }
    return _L('js_views_count', '{n}次浏览', {n: (Math.round(n / 100) / 10) + 'K'});
  }

  function topicHomeR1Subline(item) {
    var t = String(item.topic_sub || '').replace(/\s+/g, ' ').trim();
    if (t) return t;
    var n = parseInt(item.topic_hits, 10);
    if (!isNaN(n) && n > 0) {
      return n >= 10000 ? viewsLarge(n) : _L('js_views_count', '{n}次浏览', {n: n});
    }
    return '';
  }

  function topicRowIsEmpty(item) {
    item = item || {};
    return item.topic_empty === 1 || item.topic_empty === '1' || item.topic_empty === true || item.empty === true;
  }

  function homeTopicTangramViewportNarrow() {
    if (typeof window === 'undefined' || !window.matchMedia) return false;
    return window.matchMedia('(max-width:820px)').matches;
  }

  
  function mapTopicItem(raw) {
    raw = raw || {};
    var id = parseInt(raw.id != null ? raw.id : raw.topic_id, 10) || 0;
    var empty = raw.empty === true || raw.topic_empty === 1 || raw.topic_empty === true || id <= 0;
    var link = raw.topic_link || '';
    if (!link && !empty && id > 0) {
      
      link = (window.macLangPath || String)('/topic/' + id + '.html');
    }
    return {
      topic_id: id,
      topic_name: String(raw.name || raw.topic_name || ''),
      topic_sub: String(raw.sub || raw.topic_sub || ''),
      topic_hits: raw.hits != null ? raw.hits : raw.topic_hits,
      topic_link: link,
      topic_empty: empty ? 1 : 0,
      empty: empty,
    };
  }

  function renderTopicList(items) {
    if (!items || items.length === 0) {
      return '<li class="home-csr-empty topiclist_item"><div class="no-data"><div class="nodata-img"></div><p class="nodata-txt">' + _L('ui_d627754e79', '暂无内容~~') + '</p></div></li>';
    }
    var cellsCfg = parseJsonById('js-home-topic-cards-json', []);
    var slots = ['tl', 'tr', 'bl', 'bm', 'br'];
    var rows = items.slice(0, 5);
    var html = '';
    for (var i = 0; i < rows.length; i++) {
      var item = rows[i] || {};
      var slot = slots[i];
      var cell = cellsCfg[i] && typeof cellsCfg[i] === 'object' ? cellsCfg[i] : {};
      var cfgTitle = String(cell.title == null ? '' : cell.title).replace(/\s+/g, ' ').trim();
      var cfgSub = String(cell.sub == null ? '' : cell.sub).replace(/\s+/g, ' ').trim();
      var isPh = topicRowIsEmpty(item);
      var topicName = String(item.topic_name || '');
      var displayTitle = isPh ? cfgTitle || _L('string_topic_feed_empty', '暂无专题') : cfgTitle || topicName;
      html += '<li class="topiclist_item tangram-cell tangram-cell--' + slot + ' num_' + (i + 1) + (isPh ? ' is-topic-placeholder' : '') + '">';
      if (isPh) {
        html += '<span class="topiclist_thumb tangram-tile home-topic-tile--placeholder" tabindex="-1" aria-disabled="true" role="img" aria-label="' + esc(displayTitle) + '">';
      } else {
        html += '<a class="topiclist_thumb tangram-tile" href="' + esc(item.topic_link || '#') + '" title="' + esc(displayTitle) + '">';
      }
      if (slot === 'tl') {
        html += '<span class="home-topic-deco" aria-hidden="true"></span>';
      }
      var nameEsc = esc(displayTitle);
      if (i < 2) {
        var subRaw = '';
        if (slot !== 'tr') {
          subRaw = isPh ? cfgSub : cfgSub || topicHomeR1Subline(item);
        }
        var subBlock = subRaw ? '<span class="home-topic-r1-sub">' + esc(subRaw) + '</span>' : '';
        var sub2Raw = !isPh && slot === 'tr' ? cfgSub || _L('js_ddbdcc6785', '分享与发现') : '';
        var sub2Block = sub2Raw ? '<span class="home-topic-r1-sub2">' + esc(sub2Raw) + '</span>' : '';
        html += '<span class="pic_text text_right home-topic-r1-pic"><span class="home-topic-r1-stack"><span class="home-topic-top-line"><span class="home-topic-top-line__text">' + nameEsc + '</span>' + (isPh ? '' : '<span class="home-topic-arrow-inline" aria-hidden="true"></span>') + '</span>' + subBlock + sub2Block + '</span></span>';
      } else {
        var r2Sub = cfgSub;
        if (isPh && !r2Sub) r2Sub = '—';
        var r2TopicStr = isPh ? String(displayTitle) : String(topicName || '').trim() || String(displayTitle);
        var r2TopicEsc = esc(r2TopicStr);
        var r2RankText = cfgTitle;
        var rankSpan = r2RankText ? '<span class="home-topic-r2-rank">' + esc(r2RankText) + '</span>' : '';
        var subHtml = r2Sub ? '<span class="home-topic-r2-sub">' + esc(r2Sub) + '</span>' : '';
        var ic = '<span class="home-topic-inline-ic" aria-hidden="true"></span>';
        if (homeTopicTangramViewportNarrow()) {
          html += '<span class="pic_text text_right home-topic-r2-pic"><span class="home-topic-r2-cluster home-topic-r2-cluster--narrow"><span class="pic_bg"><span class="home-topic-r2-head">' + ic + '<span class="home-topic-r2-topic">' + r2TopicEsc + '</span>' + rankSpan + '</span>' + subHtml + '</span></span></span>';
        } else {
          html += '<span class="pic_text text_right home-topic-r2-pic"><span class="home-topic-r2-cluster home-topic-r2-cluster--wide">' + ic + '<span class="pic_bg"><span class="home-topic-r2-topic">' + r2TopicEsc + '</span>' + rankSpan + subHtml + '</span></span></span>';
        }
      }
      html += isPh ? '</span>' : '</a>';
      html += '</li>';
    }
    return html;
  }

  function fillTopic() {
    var list = document.getElementById('js-home-topic-list');
    if (!list || list.getAttribute(FILLED_ATTR)) return;
    list.setAttribute(FILLED_ATTR, '1');

    var ids = homeTopicRecommendIdsParam();
    var url = TOPIC_API + '?num=5';
    
    if (ids && ids !== '0,0,0,0,0') {
      url += '&ids=' + encodeURIComponent(ids);
    } else {
      url += '&by=hits&start=0';
    }

    fetch(url, { credentials: 'same-origin' })
      .then(function (res) {
        return res.ok ? res.json() : null;
      })
      .then(function (json) {
        var raw = json && json.data && Array.isArray(json.data.items) ? json.data.items : [];
        var items = raw.map(mapTopicItem);
        
        while (items.length < 5) {
          items.push({ topic_id: 0, topic_name: '', topic_sub: '', topic_hits: 0, topic_link: '', topic_empty: 1, empty: true });
        }
        list.classList.remove('home-skeleton');
        list.classList.add('home-topic-tangram');
        list.innerHTML = renderTopicList(items);
      })
      .catch(function () {
        list.classList.remove('home-skeleton');
        list.classList.add('home-topic-tangram');
        list.innerHTML = renderTopicList([]);
      });
  }

  

  function rankTabKey(hby) {
    hby = String(hby || 'all');
    if (hby === 'week') return 'week';
    if (hby === 'month') return 'month';
    return 'all';
  }

  function fillRank() {
    var root = document.getElementById('js-home-rank-lazy-root');
    if (!root || root.getAttribute(FILLED_ATTR)) return;
    root.setAttribute(FILLED_ATTR, '1');

    var pc = document.getElementById('js-home-rank-pc-list');
    var mobNav = document.getElementById('js-home-rank-mobile-nav');
    var mobContent = document.getElementById('js-home-rank-mobile-content');
    if (!pc) return;

    var tab = rankTabKey(root.getAttribute('data-rank-hby'));

    // X-Requested-With：整页当数据源拉取，告诉服务端统计不要记成一次浏览
    fetch(RANK_PAGE, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
      .then(function (res) {
        return res.ok ? res.text() : '';
      })
      .then(function (html) {
        if (!html) {
          pc.innerHTML = '';
          return;
        }
        var doc = new DOMParser().parseFromString(html, 'text/html');
        var srcPc = doc.getElementById('js-label-rank-' + tab + '-pc-list');
        if (!srcPc) {
          
          srcPc = doc.getElementById('js-label-rank-all-pc-list');
        }
        if (srcPc) {
          pc.innerHTML = srcPc.innerHTML;
        } else {
          pc.innerHTML = '';
        }

        
        if (mobNav && mobContent) {
          var srcNav = doc.getElementById('js-label-rank-' + tab + '-mobile-nav') ||
            doc.getElementById('js-label-rank-all-mobile-nav');
          var srcContent = doc.getElementById('js-label-rank-' + tab + '-mobile-content') ||
            doc.getElementById('js-label-rank-all-mobile-content');
          if (srcNav) mobNav.innerHTML = srcNav.innerHTML;
          if (srcContent) mobContent.innerHTML = srcContent.innerHTML;
        }

        // 片段取自 /label/rank 的中文原文，插入后按当前语言包替换
        if (window.MAC && MAC.ApplyLang) {
          MAC.ApplyLang(pc);
          if (mobNav) MAC.ApplyLang(mobNav);
          if (mobContent) MAC.ApplyLang(mobContent);
        }
        root.classList.remove('home-skeleton');
        pc.classList.remove('home-skeleton');

        if (typeof window.initHomeRankSwiper === 'function') {
          try { window.initHomeRankSwiper(); } catch (e) {  }
        }
        try {
          if (window.jQuery) window.jQuery(document).trigger('homeRankReload');
        } catch (e2) {  }

        if (window.MacCatalogMedia && typeof window.MacCatalogMedia.triggerLazyload === 'function') {
          window.MacCatalogMedia.triggerLazyload(root);
        }
      })
      .catch(function () {
        
      });
  }

  function start() {
    bindRefresh();
    document.querySelectorAll(SECTIONS).forEach(fill);
    fillTopic();
    fillRank();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start);
  } else {
    start();
  }
})();
