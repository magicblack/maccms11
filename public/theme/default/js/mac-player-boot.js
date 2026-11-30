/**
 * MacPlayer 启动垫片（v11）：
 * - 不依赖 gitignore 掉的 /static/js/playerconfig.js
 * - 把内核仍去拉的 /static/player/{from}.js 改写成契约地址 /player/{from}.js
 *   （v10 内核自带的 parse.js 除外，见 PLAYER_JS_RE）
 */
(function (window, document) {
  'use strict';

  // ps=1 的播放器由内核加载 /static/player/parse.js（v10 自带的解析接口脚本，静态文件，
  // 不是播放器条目，库里没有 code=parse 的行），保持原路径不改写。
  var PLAYER_JS_RE = /\/static\/player\/(?!parse\.js)([A-Za-z0-9_-]+)\.js\b/g;

  var DEFAULT_COLORS =
    '000000,F6F6F6,F6F6F6,333333,666666,FFFFF,FF0000,2c2c2c,ffffff,a3a3a3,2c2c2c,adadad,adadad,48486c,fcfcfc';

  function ensureConfig() {
    var cfg = window.MacPlayerConfig;
    if (!cfg || typeof cfg !== 'object') {
      cfg = {
        width: '100%',
        height: '100%',
        widthmob: '100%',
        heightmob: '100%',
        widthpop: '0',
        heightpop: '600',
        second: '0',
        prestrain: '',
        buffer: '',
        parse: '',
        autofull: '0',
        showtop: '1',
        showlist: '1',
        flag: '0',
        colors: DEFAULT_COLORS,
      };
      window.MacPlayerConfig = cfg;
    }
    if (!cfg.player_list || typeof cfg.player_list !== 'object') {
      cfg.player_list = {};
    }
    if (!cfg.downer_list || typeof cfg.downer_list !== 'object') {
      cfg.downer_list = {};
    }
    if (!cfg.server_list || typeof cfg.server_list !== 'object') {
      cfg.server_list = {};
    }
    // MacPlayer 缓冲 iframe 默认 loading.html；缺失时会被 router 打进 ThinkPHP 闪错误页
    var buf = cfg.buffer != null ? String(cfg.buffer).trim() : '';
    if (!buf || /loading\.html/i.test(buf)) {
      cfg.buffer = withBase('/static/player/loading.html');
    }
    var aaaa = window.player_aaaa;
    var from = aaaa && aaaa.from ? String(aaaa.from) : '';
    if (from && !cfg.player_list[from]) {
      cfg.player_list[from] = { show: from, des: '', ps: '0', parse: '' };
    }
  }

  // 子目录部署：InstallDirPrefix 注入的 window.macPath 给站内地址补安装目录；已带前缀的原样返回。
  // `document.write` 写入的 <script src> 解析时立即请求，属性改写来不及，所以在这里改写时就补上。
  function withBase(url) {
    return typeof window.macPath === 'function' ? window.macPath(url) : url;
  }

  function rewritePlayerJsUrl(url) {
    if (url == null) {
      return url;
    }
    return withBase(String(url).replace(PLAYER_JS_RE, '/player/$1.js'));
  }

  function rewriteHtml(html) {
    if (typeof html !== 'string') {
      return html;
    }
    var base = typeof window.MAC_PATH === 'string' ? window.MAC_PATH.replace(/\/+$/, '') : '';
    return html.replace(PLAYER_JS_RE, function (m, from, offset, all) {
      var prefixed = base !== '' && all.slice(Math.max(0, offset - base.length), offset) === base;
      return prefixed ? '/player/' + from + '.js' : withBase('/player/' + from + '.js');
    });
  }

  function patchDocumentWrite() {
    ['write', 'writeln'].forEach(function (name) {
      var orig = document[name];
      if (typeof orig !== 'function') {
        return;
      }
      document[name] = function () {
        var args = [];
        for (var i = 0; i < arguments.length; i++) {
          args.push(rewriteHtml(arguments[i]));
        }
        return orig.apply(document, args);
      };
    });
  }

  function patchScriptSrc() {
    var proto = window.HTMLScriptElement && HTMLScriptElement.prototype;
    if (!proto) {
      return;
    }
    var desc =
      Object.getOwnPropertyDescriptor(proto, 'src') ||
      Object.getOwnPropertyDescriptor(HTMLElement.prototype, 'src');
    if (desc && typeof desc.set === 'function') {
      Object.defineProperty(proto, 'src', {
        configurable: true,
        enumerable: !!desc.enumerable,
        get: desc.get,
        set: function (value) {
          desc.set.call(this, rewritePlayerJsUrl(value));
        },
      });
    }
    var origSet = proto.setAttribute;
    if (typeof origSet === 'function') {
      proto.setAttribute = function (name, value) {
        if (String(name).toLowerCase() === 'src') {
          value = rewritePlayerJsUrl(value);
        }
        return origSet.call(this, name, value);
      };
    }
  }

  ensureConfig();
  patchDocumentWrite();
  patchScriptSrc();
})(window, document);
