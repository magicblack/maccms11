// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

(function ($) {
  'use strict';
  function resolveImgUrl(path) {
    if (window.MacCatalogMedia && typeof window.MacCatalogMedia.normalizePicUrl === 'function') {
      return window.MacCatalogMedia.normalizePicUrl(path);
    }
    if (!path) {
      return '';
    }
    var p = String(path).trim();
    if (/^https?:\/\//i.test(p) || p.substr(0, 2) === '//') {
      return p;
    }
    if (p.indexOf('mac:') === 0) {
      var proto = (window.location && window.location.protocol) ? window.location.protocol.replace(/:$/, '') : 'http';
      return p.replace(/^mac:/, proto + ':');
    }
    var base = ((window.maccms && maccms.path) || '').replace(/\/+$/, '');
    if (!base) {
      return p.charAt(0) === '/' ? p : '/' + p.replace(/^\/*/, '');
    }
    if (p.charAt(0) === '/') {
      // ：已带安装目录的不再重复加。
      return p === base || p.indexOf(base + '/') === 0 ? p : base + p;
    }
    return base + '/' + p.replace(/^\/*/, '');
  }

  function tplRel(path) {
    var root = (window.maccms && maccms.path_tpl) ? String(maccms.path_tpl).replace(/\/+$/, '') : '';
    if (!root) {
      return path;
    }
    return root + '/' + String(path || '').replace(/^\//, '');
  }

  function iconsHome() {
    return {
      lightNor: resolveImgUrl(tplRel('images/new_light/bot_ic_home_nor@2x.png')),
      lightSel: resolveImgUrl(tplRel('images/new_light/bot_ic_home_sel@2x.png')),
      darkNor: resolveImgUrl(tplRel('images/new/bot_ic_home_sel.png')),
      darkSel: resolveImgUrl(tplRel('images/new/bot_ic_home_sel_ative.png')),
    };
  }

  function iconsUser() {
    return {
      lightNor: resolveImgUrl(tplRel('images/new_light/bot_ic_vip_nor@2x.png')),
      lightSel: resolveImgUrl(tplRel('images/new_light/bot_ic_vip_sel@2x.png')),
      darkNor: resolveImgUrl(tplRel('images/new/bot_ic_vip_nor.png')),
      darkSel: resolveImgUrl(tplRel('images/new/bot_ic_vip_nor_ative.png')),
    };
  }

  
  function isMacUserVipMember() {
    if (typeof window.MAC === 'undefined' || !MAC.User) {
      return false;
    }
    if (Number(MAC.User.IsLogin) !== 1) {
      return false;
    }
    var gid = parseInt(MAC.User.GroupId, 10) || 0;
    var vipTs = Number(MAC.User.VipExpireTime) || 0;
    var now = Date.now() / 1000;
    return gid >= 3 && vipTs > now;
  }

  function iconsUserVip(cfg) {
    var rel =
      cfg && cfg.vipMemberIconRel != null && String(cfg.vipMemberIconRel).trim() !== ''
        ? String(cfg.vipMemberIconRel).trim()
        : 'images/user/bot_vip_ic@2x.png';
    var u = resolveImgUrl(tplRel(rel));
    return { lightNor: u, lightSel: u, darkNor: u, darkSel: u };
  }

  function applyUserItemVipChrome(navEl, cfg) {
    if (!navEl) {
      return;
    }
    var a = navEl.querySelector('a.bottom-nav-item[data-bnav-user="1"]');
    if (!a) {
      return;
    }
    var imgs = a.querySelectorAll('img.bottom-nav-icon');
    var order = ['lightNor', 'lightSel', 'darkNor', 'darkSel'];
    if (isMacUserVipMember()) {
      a.classList.add('bottom-nav-item--vip-member');
      var vip = iconsUserVip(cfg);
      for (var i = 0; i < imgs.length && i < order.length; i++) {
        imgs[i].setAttribute('src', vip[order[i]] || '');
      }
    } else {
      a.classList.remove('bottom-nav-item--vip-member');
      var def = iconsUser();
      for (var j = 0; j < imgs.length && j < order.length; j++) {
        imgs[j].setAttribute('src', def[order[j]] || '');
      }
    }
  }

  function apiRoot() {
    var seg = window.maccms && maccms.path != null ? String(maccms.path).replace(/\/+$/, '') : '';
    return (seg ? seg + '/' : '/') + 'api.php';
  }

  function parseBnavRows(bnav) {
    var ordered = [];
    var uniqueIds = [];
    var seenIds = {};
    if (!bnav || !Array.isArray(bnav)) {
      return { ordered: ordered, uniqueIds: uniqueIds };
    }
    bnav.forEach(function (row) {
      if (!row || typeof row !== 'object') {
        return;
      }
      var idRaw = row.id != null ? String(row.id).trim() : '';
      var tid = parseInt(idRaw, 10);
      if (idRaw !== '' && !isNaN(tid) && tid > 0) {
        ordered.push({ kind: 'type', tid: tid, conf: row });
        if (!seenIds[tid]) {
          seenIds[tid] = 1;
          uniqueIds.push(tid);
        }
      } else {
        ordered.push({ kind: 'custom', conf: row });
      }
    });
    return { ordered: ordered, uniqueIds: uniqueIds };
  }

  function fetchNavTypes(ids, done) {
    if (!ids.length) {
      done(null, []);
      return;
    }
    $.ajax({
      url: apiRoot() + '/type/get_nav_types',
      data: {
        ids: ids.join(','),
        link_flag: 'show',
      },
      dataType: 'json',
    })
      .done(function (res) {
        if (res && res.code === 1 && res.info && Array.isArray(res.info.rows)) {
          done(null, res.info.rows);
        } else {
          done(null, []);
        }
      })
      .fail(function () {
        done(null, []);
      });
  }

  function buildItems(cfg, typeRows, parsed) {
    var homeHref = cfg.homeHref != null && cfg.homeHref !== '' ? String(cfg.homeHref) : '/';
    var userHref = cfg.userHref != null ? String(cfg.userHref) : '#';
    var typeById = {};
    (typeRows || []).forEach(function (vo) {
      if (!vo || vo.type_id == null) {
        return;
      }
      var tid = parseInt(vo.type_id, 10);
      if (!isNaN(tid) && tid > 0) {
        typeById[tid] = vo;
      }
    });
    var items = [];
    items.push({
      role: 'home',
      href: homeHref,
      dataLang: 'string_home',
      label: _L('string_home', '首页'),
      icons: iconsHome(),
    });
    (parsed.ordered || []).forEach(function (slot) {
      if (!slot || typeof slot !== 'object') {
        return;
      }
      if (slot.kind === 'type') {
        var vo = typeById[slot.tid];
        if (!vo) {
          return;
        }
        var conf = slot.conf || {};
        var label = conf.name ? String(conf.name) : String(vo.type_name || '');
        var href = conf.link ? String(conf.link) : String(vo.type_link || '#');
        items.push({
          role: 'type',
          href: href,
          label: label,
          typeId: slot.tid,
          mid: parseInt(vo.type_mid, 10) || 0,
          icons: {
            lightNor: resolveImgUrl(conf.icon_light_nor || ''),
            lightSel: resolveImgUrl(conf.icon_light_sel || ''),
            darkNor: resolveImgUrl(conf.icon_dark_nor || ''),
            darkSel: resolveImgUrl(conf.icon_dark_sel || ''),
          },
        });
        return;
      }
      var item = slot.conf;
      if (!item || typeof item !== 'object') {
        return;
      }
      items.push({
        role: 'custom',
        href: item.link ? String(item.link) : '#',
        label: item.name != null ? String(item.name) : '',
        icons: {
          lightNor: resolveImgUrl(item.icon_light_nor || ''),
          lightSel: resolveImgUrl(item.icon_light_sel || ''),
          darkNor: resolveImgUrl(item.icon_dark_nor || ''),
          darkSel: resolveImgUrl(item.icon_dark_sel || ''),
        },
      });
    });
    items.push({
      role: 'user',
      href: userHref,
      dataLang: 'string_hy',
      label: _L('string_hy', '会员'),
      icons: iconsUser(),
    });
    return items;
  }

  function applyDataLang($root) {
    try {
      if (typeof jQuery === 'undefined' || !jQuery.i18n || !jQuery.i18n.map) return;
      $root.find('[data-lang]').each(function () {
        var $el = jQuery(this);
        var k = $el.attr('data-lang');
        if (k && jQuery.i18n.map[k]) {
          $el.text(jQuery.i18n.map[k]);
        }
      });
    } catch (e) {}
  }

  function appendImg(parent, src, classSuffix) {
    var img = document.createElement('img');
    img.className = 'bottom-nav-icon ' + classSuffix;
    img.setAttribute('src', src || '');
    img.setAttribute('alt', '');
    parent.appendChild(img);
  }

  
  function renderItems(navEl, items) {
    if (!navEl) {
      return;
    }
    while (navEl.firstChild) {
      navEl.removeChild(navEl.firstChild);
    }
    if (!items || !items.length) {
      return;
    }
    items.forEach(function (item) {
      if (!item || typeof item !== 'object') {
        return;
      }
      var a = document.createElement('a');
      a.className = 'bottom-nav-item';
      a.setAttribute('href', item.href || '#');
      if (item.role === 'home') {
        a.setAttribute('data-bnav-home', '1');
      }
      if (item.role === 'user') {
        a.setAttribute('data-bnav-user', '1');
      }
      if (item.typeId) {
        a.setAttribute('data-bnav-type-id', String(parseInt(item.typeId, 10) || 0));
      }
      if (item.mid != null && item.mid !== '') {
        a.setAttribute('data-bnav-mid', String(parseInt(item.mid, 10) || 0));
      }
      var icons = item.icons || {};
      appendImg(a, icons.lightNor, 'nor light');
      appendImg(a, icons.lightSel, 'sel light');
      appendImg(a, icons.darkNor, 'nor dark');
      appendImg(a, icons.darkSel, 'sel dark');
      var span = document.createElement('span');
      span.className = 'bottom-nav-text';
      span.textContent = item.label != null ? String(item.label) : '';
      if (item.dataLang) {
        span.setAttribute('data-lang', item.dataLang);
      }
      a.appendChild(span);
      navEl.appendChild(a);
    });
    applyDataLang($(navEl));
  }

  function typeIdFromVodShowPath(pathname) {
    if (!pathname || !/\/vod\/show\b/i.test(pathname)) return 0;
    var re = /\/id\/(\d+)/gi;
    var m;
    var last = 0;
    while ((m = re.exec(pathname)) !== null) {
      var n = parseInt(m[1], 10);
      if (!isNaN(n)) last = n;
    }
    return last;
  }

  function normPath(p) {
    try {
      p = decodeURIComponent(p || '');
    } catch (e) {}
    if (!p || p === '/') return '/';
    return p.replace(/\/+$/, '') || '/';
  }

  function setActive($nav, bnavCurTypeId) {
    var cur = normPath(window.location.pathname);
    var pageMid = 0;
    if (typeof maccms !== 'undefined') {
      pageMid = parseInt(maccms.mid, 10);
      if (isNaN(pageMid)) pageMid = 0;
    }

    var $items = $nav.find('a.bottom-nav-item');
    $items.removeClass('active');

    var exactHit = null;
    $items.each(function () {
      var href = $(this).attr('href');
      if (!href || href.indexOf('javascript:') === 0 || href === '#') return;
      try {
        var p = normPath(new URL(href, window.location.origin).pathname);
        if (p === cur) exactHit = this;
      } catch (e) {}
    });
    if (exactHit) {
      $(exactHit).addClass('active');
      return;
    }

    var typeIdForNav = typeIdFromVodShowPath(cur) || bnavCurTypeId;
    if (typeIdForNav > 0) {
      var $byType = $items.filter('[data-bnav-type-id="' + typeIdForNav + '"]');
      if ($byType.length === 1) {
        $byType.addClass('active');
        return;
      }
    }

    if (/\/user(\/|$)/i.test(window.location.pathname)) {
      $items.filter('[data-bnav-user="1"]').addClass('active');
      return;
    }

    var $midItems = $items.filter(function () {
      var m = parseInt($(this).attr('data-bnav-mid'), 10);
      return !isNaN(m) && m === pageMid && pageMid > 0;
    });

    if ($midItems.length === 1) {
      $midItems.addClass('active');
      return;
    }
    if ($midItems.length > 1) {
      var best = null;
      var bestLen = -1;
      $midItems.each(function () {
        var href = $(this).attr('href');
        if (!href || href === '#') return;
        try {
          var hp = normPath(new URL(href, window.location.origin).pathname);
          if (hp.length < 2) return;
          if (cur.indexOf(hp) === 0 && hp.length > bestLen) {
            best = this;
            bestLen = hp.length;
          }
        } catch (e) {}
      });
      $(best || $midItems[0]).addClass('active');
      return;
    }

    var $home = $items.filter('[data-bnav-home="1"]');
    if ($home.length) {
      var hrefHome = $home.attr('href');
      try {
        var homePath = normPath(new URL(hrefHome, window.location.origin).pathname);
        if (cur === homePath) {
          $home.addClass('active');
          return;
        }
      } catch (e) {}
    }
    if ($home.length && pageMid === 0 && (cur === '/' || /^\/index\.php\/?$/i.test(window.location.pathname))) {
      $home.addClass('active');
    }
  }

  function bootBottomNav() {
    var navEl = document.getElementById('bottomNav');
    if (!navEl) {
      return;
    }
    var $nav = $(navEl);
    var cfgEl = document.getElementById('bottomNavConfig');
    if (!cfgEl) {
      // Twig 已 SSR 出底栏：无 JSON 配置时只同步 active（会员页无 page.canonical 时尤其需要）
      setActive($nav, 0);
      return;
    }
    var raw = (cfgEl.textContent || cfgEl.innerText || '').trim();
    if (!raw) {
      setActive($nav, 0);
      return;
    }
    var cfg;
    try {
      cfg = JSON.parse(raw);
    } catch (e) {
      setActive($nav, 0);
      return;
    }
    if (!cfg || !Array.isArray(cfg.bnav)) {
      setActive($nav, 0);
      return;
    }

    var parsed = parseBnavRows(cfg.bnav);
    var curTypeId = parseInt(cfg.curTypeId, 10) || 0;

    function paint(rows) {
      var items = buildItems(cfg, rows, parsed);
      renderItems(navEl, items);
      applyUserItemVipChrome(navEl, cfg);
      setActive($nav, curTypeId);
    }

    if (!navEl.__macBnavAuthBound) {
      navEl.__macBnavAuthBound = 1;
      document.addEventListener('mac:auth-me-ready', function () {
        applyUserItemVipChrome(navEl, cfg);
        setActive($nav, curTypeId);
      });
    }

    if (parsed.uniqueIds.length) {
      fetchNavTypes(parsed.uniqueIds, function (err, rows) {
        paint(rows);
      });
    } else {
      paint([]);
    }
  }

  $(document).ready(function () {
    bootBottomNav();
  });
})(jQuery);
