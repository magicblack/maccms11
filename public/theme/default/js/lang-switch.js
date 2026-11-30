/**
 * 前台语言切换
 * 依赖：jQuery、jquery.cookie、jquery.i18n.properties、maccms.path_tpl
 *
 * - 页面语言以 <html lang> 为准（规范 11.2「URL 是语言的唯一权威」）：带语言前缀的页面
 *   （<html data-lang-routed="1">）按 URL 的语言替换 [data-lang] 文案，不再看 localStorage。
 * - 会员中心等不接语言前缀的页面没有 data-lang-routed，文案语言取访客上一次的选择
 *   （localStorage `mac_ui_lang`，带前缀的页面每次加载都会写回）。
 * - 菜单项（widget/lang_menu.twig 的 `.lang[data-lang-code]`）：带前缀的页面跳
 *   `/lang/switch?to=<code>&back=<当前地址>`，由服务端 302 到目标语言地址并写 `content_lang` Cookie；
 *   不带前缀的页面后台请求同一端点（只为写 Cookie，之后访问内容页会被引到该语言），就地换文案。
 * - 旧脚本仍读 `localStorage.lang`（0=中文 1=英文）、cookie `langType`、`window.lang`、body 的 zh/en 类：
 *   中文两种写 0，其余语言写 1，保持它们与页面语言一致。
 */
/**
 * ：带非默认语言前缀的页面（`/en/...`，<html lang> 与路径首段一致且 data-lang-routed="1"）上，
 * 脚本拼出的站内链接带同一前缀；首段不在有前缀变体的路由里（`user/*` 等）或默认语言页面原样返回。
 * 与服务端 `app/common/util/LangPrefixedLinks.php` 同一份首段清单。各脚本调用 `window.macLangPath`，未加载本文件时原样用地址。
 */
(function (window, document) {
  'use strict';
  var SEGMENTS = ['type', 'vod', 'play', 'down', 'art', 'manga', 'actor', 'role', 'topic', 'website', 'live', 'label', 'search', 'gbook', 'plot', 'map', 'comment', 'ai-chat'];

  window.macLangPath = function (path) {
    var html = document.documentElement;
    var lang = html.getAttribute('lang') || '';
    if (typeof path !== 'string' || !lang || html.getAttribute('data-lang-routed') !== '1') return path;
    if (window.location.pathname.split('/')[1] !== lang) return path;
    if (path.charAt(0) !== '/' || path.charAt(1) === '/') return path;
    if (SEGMENTS.indexOf(path.slice(1).split(/[\/?#.]/)[0]) < 0) return path;
    return '/' + lang + path;
  };
})(window, document);

(function (window, $) {
  'use strict';
  if (!$ || !$.fn) return;

  var UI_LANG_KEY = 'mac_ui_lang';
  var DEFAULT_LANG = 'zh-Hans';
  // 主题语言包文件：jquery.i18n.properties 先加载 strings_<language 前两位>，language 为五位时再叠加 strings_<前五位>。
  // 繁体用 zh_TW：先加载简体 strings_zh 兜底，再由 strings_zh_TW 覆盖。
  var PACK = { 'zh-Hans': 'zh', 'zh-Hant': 'zh_TW', en: 'en', ja: 'ja', ko: 'ko', de: 'de', es: 'es', fr: 'fr', pt: 'pt' };

  function isRouted() {
    return document.documentElement.getAttribute('data-lang-routed') === '1';
  }

  function storedLang() {
    try {
      var v = window.localStorage.getItem(UI_LANG_KEY);
      return v && PACK[v] ? v : '';
    } catch (e) {
      return '';
    }
  }

  /**
   * ：站点启用的语言（只有登录/注册/找回密码页在 <html data-lang-enabled="zh-Hans,en"> 给出，
   * 与服务端 ContentLangRedirectMiddleware 按 Accept-Language 选语言时的 `lang.enabled` 同源）。单语站这张表只有默认语言，
   * 浏览器语言再怎么选也是它，不另判数量。
   */
  function enabledLangs() {
    var raw = document.documentElement.getAttribute('data-lang-enabled') || '';
    var out = [];
    var parts = raw.split(',');
    for (var i = 0; i < parts.length; i++) {
      var code = parts[i].replace(/^\s+|\s+$/g, '');
      if (PACK[code] && out.indexOf(code) < 0) out.push(code);
    }
    return out;
  }

  /** 浏览器语言标签 → 九语：zh-TW/HK/MO/Hant → zh-Hant；其余 zh* → zh-Hans；主标签匹配 PACK；都不认返回空串。 */
  function mapBrowserTag(tag) {
    if (PACK[tag]) return tag;
    var lower = tag.toLowerCase().replace(/_/g, '-');
    if (/^zh-(hant|tw|hk|mo)(-|$)/.test(lower)) return 'zh-Hant';
    if (/^zh(-|$)/.test(lower)) return 'zh-Hans';
    var primary = lower.split('-')[0];
    return PACK[primary] ? primary : '';
  }

  /** ：非前缀页尚未有 mac_ui_lang 时，按浏览器语言在站点启用的语言里选（对照 Accept-Language）。 */
  function browserLang() {
    var enabled = enabledLangs();
    if (!enabled.length) return '';
    try {
      var nav = window.navigator || {};
      var list = nav.languages && nav.languages.length
        ? nav.languages
        : [nav.language || nav.userLanguage || ''];
      for (var i = 0; i < list.length; i++) {
        var tag = String(list[i] || '').replace(/^\s+|\s+$/g, '');
        if (!tag) continue;
        var code = mapBrowserTag(tag);
        if (code && enabled.indexOf(code) >= 0) return code;
      }
    } catch (e) {}
    return '';
  }

  function currentLang() {
    var html = document.documentElement.getAttribute('lang') || '';
    if (!isRouted()) {
      var saved = storedLang();
      if (saved) return saved;
      var fromBrowser = browserLang();
      if (fromBrowser) return fromBrowser;
    }
    return PACK[html] ? html : DEFAULT_LANG;
  }

  function isChinese(code) {
    return code === 'zh-Hans' || code === 'zh-Hant';
  }

  function syncLegacyFlags(code) {
    var legacy = isChinese(code) ? 0 : 1;
    try {
      window.localStorage.setItem(UI_LANG_KEY, code);
      window.localStorage.setItem('lang', String(legacy));
    } catch (e) {}
    if ($.cookie) $.cookie('langType', legacy, { path: '/' });
    window.lang = legacy;
    $('body').removeClass(legacy ? 'zh' : 'en').addClass(legacy ? 'en' : 'zh');
    if (legacy) {
      $('.actor_lang_en').show();
      $('.actor_lang_zh').hide();
    } else {
      $('.actor_lang_en').hide();
      $('.actor_lang_zh').show();
    }
  }

  function markActive(code) {
    $('.lang[data-lang-code]').each(function () {
      $(this).toggleClass('is-active', $(this).attr('data-lang-code') === code);
    });
  }

  function langVarsEach(key, apply) {
    return function () {
      var v = $.i18n.map[key];
      var raw = this.getAttribute && this.getAttribute('data-lang-vars');
      if (raw) {
        try { v = fillLang(v, JSON.parse(raw)); } catch (e) {}
      }
      apply(this, v);
    };
  }

  var LANG_ATTRS = [
    ['data-lang', function (el, v) { $(el).text(v); }],
    ['data-title', function (el, v) { el.setAttribute('title', v); }],
    ['data-placeholder', function (el, v) { el.setAttribute('placeholder', v); }],
    ['data-value', function (el, v) { el.setAttribute('value', v); }],
    ['data-alt', function (el, v) { el.setAttribute('alt', v); }],
    ['data-aria-label', function (el, v) { el.setAttribute('aria-label', v); }]
  ];

  /**
   * ：只替换某个子树（脚本插入的整页片段、htmx 换入的内容）。整页初始化走 applyMap，
   * 之后插进来的节点不会再被替换，所以插入方要自己调 MAC.ApplyLang(根节点)。
   */
  function applyIn(root) {
    var map = $.i18n && $.i18n.map;
    if (!map || !root) return;
    LANG_ATTRS.forEach(function (pair) {
      $(root).find('[' + pair[0] + ']').each(function () {
        var key = this.getAttribute(pair[0]);
        if (!Object.prototype.hasOwnProperty.call(map, key)) return;
        var v = map[key];
        var raw = this.getAttribute('data-lang-vars');
        if (raw) {
          try { v = fillLang(v, JSON.parse(raw)); } catch (e) {}
        }
        pair[1](this, v);
      });
    });
  }

  /**
   * ：<title> 不能嵌 data-lang。服务端把标题里 theme_lang() 出过的 [键, 文案, 占位符] 写进
   * <meta name="mac-title-lang">，这里按已加载的语言包把 document.title 里的这些文案换成译文
   * （会员中心等不带语言前缀的页面服务端只能出默认语言）。换完记下新文案，再次切换语言时接着换。
   */
  var titleParts = null;
  function applyTitle() {
    if (titleParts === null) {
      titleParts = [];
      var meta = document.querySelector && document.querySelector('meta[name="mac-title-lang"]');
      if (meta) {
        try { titleParts = JSON.parse(meta.getAttribute('content') || '[]') || []; } catch (e) { titleParts = []; }
      }
    }
    var title = document.title;
    titleParts.forEach(function (part) {
      var t = window.MAC.GetLang(part[0], part[2]);
      if (!t || !part[1] || t === part[1] || title.indexOf(part[1]) < 0) return;
      title = title.split(part[1]).join(t);
      part[1] = t;
    });
    if (title !== document.title) document.title = title;
  }

  function applyMap() {
    if (!$.i18n || !$.i18n.map) return;
    applyTitle();
    for (var i in $.i18n.map) {
      if (!Object.prototype.hasOwnProperty.call($.i18n.map, i)) continue;
      // ：带 data-lang-vars（JSON）的元素按 {name} 占位符填值，如「第 {n} 章」
      $('[data-lang="' + i + '"]').each(langVarsEach(i, function (el, v) { $(el).text(v); }));
      $('[data-title="' + i + '"]').each(langVarsEach(i, function (el, v) { $(el).attr('title', v); }));
      // ：placeholder / value / alt / aria-label 同样支持 data-lang-vars（如「最低 {min} 元」「{name} 截图」）
      $('[data-placeholder="' + i + '"]').each(langVarsEach(i, function (el, v) { $(el).attr('placeholder', v); }));
      $('[data-value="' + i + '"]').each(langVarsEach(i, function (el, v) { $(el).attr('value', v); }));
      $('[data-alt="' + i + '"]').each(langVarsEach(i, function (el, v) { $(el).attr('alt', v); }));
      $('[data-aria-label="' + i + '"]').each(langVarsEach(i, function (el, v) { $(el).attr('aria-label', v); }));
    }
  }

  var language_pack = {
    now_lang: 0,
    code: DEFAULT_LANG,
    /**
     * 加载当前页面语言的主题语言包并替换 [data-lang] 等文案。参数是旧调用方传的 0/1（如 index-continue-watch.js），
     * 一律忽略——页面语言只由 <html lang>（或会员页的 mac_ui_lang）决定。jquery.i18n 是同步 XHR，返回时 $.i18n.map 已就绪。
     */
    loadProperties: function () {
      var self = this;
      var code = self.code;
      self.now_lang = isChinese(code) ? 0 : 1;
      // ：会员页没有语言前缀，服务端只能输出站点默认语言；界面换成哪种语言，<html lang> 就跟到哪种（读屏、浏览器翻译、字体选择按它判断）
      if (PACK[code] && document.documentElement.getAttribute('lang') !== code) document.documentElement.setAttribute('lang', code);
      if (!$.i18n || typeof $.i18n.properties !== 'function') return;
      var pathTpl = (window.maccms && maccms.path_tpl) ? String(maccms.path_tpl) : '/theme/default';
      $.i18n.properties({
        name: 'strings',
        path: pathTpl.replace(/\/+$/, '') + '/asset/language/',
        language: PACK[code] || 'zh',
        cache: false,
        mode: 'map',
        callback: applyMap
      });
    }
  };

  window.language_pack = language_pack;

  function fillLang(s, vars) {
    return String(s).replace(/\{(\w+)\}/g, function (m, k) {
      return vars && Object.prototype.hasOwnProperty.call(vars, k) ? String(vars[k]) : m;
    });
  }

  /**
   * ：各脚本的 `t(key, 中文, 英文)` 类助手先调 MAC.GetLang(key)，以前全站没有这个函数，只能按
   * localStorage.lang 二选一中英。这里按已加载的语言包取值（键不存在或值为空返回空串，调用方自己回退），
   * vars 替换 `{name}` 占位符。
   */
  window.MAC = window.MAC || {};
  window.MAC.GetLang = function (key, vars) {
    var map = $.i18n && $.i18n.map;
    var s = map && Object.prototype.hasOwnProperty.call(map, key) ? String(map[key]) : '';
    return s && vars ? fillLang(s, vars) : s;
  };
  window.MAC.FillLang = fillLang;
  window.MAC.ApplyLang = applyIn;
  // htmx 换入的片段（分页、筛选）同样是中文原文，换入后补一次替换
  document.addEventListener('htmx:afterSwap', function (e) { applyIn(e.target); });
  // ：取语言包译文，缺键/空值回退到调用方给的中文原文（同样填占位符）。各脚本的 _L() 走这里。
  window.MAC.L = function (key, zh, vars) {
    return window.MAC.GetLang(key, vars) || fillLang(zh == null ? '' : zh, vars);
  };

  // 脚本执行时就加载语言包（不必等 DOM），让随后执行的脚本在 DOMContentLoaded 之前也能取到译文；DOM 就绪后再替换文案。
  language_pack.code = currentLang();
  language_pack.loadProperties();

  function closeMenus() {
    $('.lang-wrap-body').remove();
    var $drawer = $('#macMemberLangDrawer');
    if ($drawer.length) {
      $drawer.removeClass('is-open').attr('aria-hidden', 'true');
      document.body.style.overflow = '';
      $(document).off('keydown.memberLangDrawer');
      $drawer.remove();
    }
  }

  function switchUrl(code, back) {
    return '/lang/switch?to=' + encodeURIComponent(code) + '&back=' + encodeURIComponent(back);
  }

  function choose(code) {
    if (!PACK[code]) return;
    if (isRouted()) {
      window.location.href = switchUrl(code, window.location.pathname + window.location.search);
      return;
    }
    // 不带语言前缀的页面：地址不变，只写 Cookie 并就地换文案。
    try {
      window.fetch(switchUrl(code, '/'), { credentials: 'same-origin', redirect: 'manual' }).catch(function () {});
    } catch (e) {}
    language_pack.code = code;
    syncLegacyFlags(code);
    markActive(code);
    language_pack.loadProperties();
    closeMenus();
  }

  $(function () {
    var code = language_pack.code;
    syncLegacyFlags(code);
    markActive(code);
    applyMap();

    $(document).on('click.macLangSwitch', '.lang[data-lang-code]', function (e) {
      e.preventDefault();
      e.stopPropagation();
      choose(String($(this).attr('data-lang-code') || ''));
    });
    $(document).on('keydown.macLangSwitch', '.lang[data-lang-code]', function (e) {
      if (e.key !== 'Enter' && e.key !== ' ') return;
      e.preventDefault();
      choose(String($(this).attr('data-lang-code') || ''));
    });
  });
})(window, window.jQuery);
