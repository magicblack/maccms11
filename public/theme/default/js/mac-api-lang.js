/*
 * ：主题脚本请求站内 /api/* 时带上当前页面语言。
 * 接口按「显式 lang 参数 > Accept-Language > 站点默认」选提示语言（app/common/util/LangResolver.php），
 * 主题脚本不带任何一项时就跟着浏览器走——中文浏览器打开 /de/ 页收到中文提示。规范 11.2：URL（即 <html lang>）是语言的唯一权威。
 * 这里用 Accept-Language 头而不是 lang 查询参数：多数 /api 端点拒绝未知查询键（422）。调用方已自己设了 Accept-Language 的不覆盖。
 * 覆盖 window.fetch 与 jQuery ajax 两条路径；只作用于同源、路径以 <安装目录>/api/ 开头的请求。
 */
(function () {
  'use strict';

  function pageLang() {
    return (document.documentElement.getAttribute('lang') || '').trim();
  }

  function isSiteApi(url) {
    try {
      var u = new URL(String(url), window.location.href);
      if (u.origin !== window.location.origin) return false;
      var base = (window.maccms && typeof window.maccms.path === 'string') ? window.maccms.path.replace(/\/+$/, '') : '';
      // 子目录部署时 InstallDirPrefix 的 fetch 包装还没给主题写死的 /api/... 加前缀，两种形态都认。
      return u.pathname.indexOf('/api/') === 0 || (base !== '' && u.pathname.indexOf(base + '/api/') === 0);
    } catch (e) {
      return false;
    }
  }

  if (window.fetch && !window.fetch.__macApiLang) {
    var nativeFetch = window.fetch;
    var wrapped = function (input, init) {
      var lang = pageLang();
      var url = (input && typeof input === 'object' && 'url' in input) ? input.url : input;
      if (lang && isSiteApi(url)) {
        init = init ? Object.assign({}, init) : {};
        var headers = new Headers(init.headers || (input && typeof input === 'object' && input.headers) || undefined);
        if (!headers.has('Accept-Language')) headers.set('Accept-Language', lang);
        init.headers = headers;
      }
      return nativeFetch.call(this, input, init);
    };
    wrapped.__macApiLang = true;
    window.fetch = wrapped;
  }

  if (window.jQuery && window.jQuery.ajaxPrefilter && !window.jQuery.__macApiLang) {
    window.jQuery.__macApiLang = true;
    window.jQuery.ajaxPrefilter(function (options, originalOptions, xhr) {
      var lang = pageLang();
      var own = (options.headers && (options.headers['Accept-Language'] || options.headers['accept-language']));
      if (lang && !own && isSiteApi(options.url)) {
        xhr.setRequestHeader('Accept-Language', lang);
      }
    });
  }
})();
