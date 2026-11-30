(function () {
  'use strict';

  var ALLOWED = { weixin: 1, qq: 1, weibo: 1, douyin: 1, qzone: 1, other: 1 };
  var MID_FIX = { 15: 11, 16: 11 };

  function isShareUrl(url) {
    return /\/api\/share(?:\?|$)/.test(String(url || ''));
  }

  function parseBody(body) {
    var out = {};
    if (typeof body !== 'string' || !body) return out;
    body.split('&').forEach(function (pair) {
      var i = pair.indexOf('=');
      if (i < 0) return;
      var k = decodeURIComponent(pair.slice(0, i).replace(/\+/g, ' '));
      var v = decodeURIComponent(pair.slice(i + 1).replace(/\+/g, ' '));
      out[k] = v;
    });
    return out;
  }

  function jsonResponse(obj, status) {
    return new Response(JSON.stringify(obj), {
      status: status || 200,
      headers: { 'Content-Type': 'application/json' }
    });
  }

  var orig = window.fetch;
  if (typeof orig !== 'function') return;

  window.fetch = function (input, init) {
    var url = typeof input === 'string' ? input : (input && input.url) || '';
    if (!isShareUrl(url)) {
      return orig.apply(this, arguments);
    }

    init = init ? Object.assign({}, init) : {};
    var fields = parseBody(init.body || '');
    var mid = parseInt(fields.mid, 10) || 0;
    if (MID_FIX[mid]) mid = MID_FIX[mid];
    var rid = parseInt(fields.rid, 10) || 0;
    var platform = String(fields.platform || 'other');
    if (!ALLOWED[platform]) platform = 'other';

    var clean = 'mid=' + encodeURIComponent(mid) +
      '&rid=' + encodeURIComponent(rid) +
      '&platform=' + encodeURIComponent(platform);
    init.method = 'POST';
    init.credentials = init.credentials || 'same-origin';
    init.headers = Object.assign({}, init.headers || {}, {
      'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
      'Accept': 'application/json',
      'X-Requested-With': 'XMLHttpRequest'
    });
    init.body = clean;

    return orig.call(this, '/api/share', init).then(function (res) {
      if (res.status === 204 || res.status === 200) {
        return jsonResponse({ code: 1, msg: 'ok' });
      }
      if (res.status === 401) {
        return jsonResponse({ code: 1010, msg: 'login required' });
      }
      return res.json().catch(function () { return {}; }).then(function (body) {
        return jsonResponse({
          code: 0,
          msg: (body && body.message) || 'share failed'
        });
      });
    });
  };
})();
