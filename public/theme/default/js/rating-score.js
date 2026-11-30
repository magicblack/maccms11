// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

(function () {
  'use strict';
  var MID_TO_TYPE = {
    1: 'vods',
    2: 'arts',
    3: 'topics',
    8: 'actors',
    9: 'roles',
    11: 'websites',
    12: 'mangas',
    15: 'websites',
    16: 'websites'
  };

  function rootOf(el) {
    return el && el.closest ? el.closest('#rating.rating-svg-root') : null;
  }

  function toast(msg) {
    try {
      if (window.MAC && window.MAC.Pop && typeof window.MAC.Pop.Msg === 'function') {
        window.MAC.Pop.Msg(100, 20, msg, 1300);
        return;
      }
    } catch (e) {  }
    if (window.console && console.warn) console.warn(msg);
  }

  function paintStars(root, score10) {
    var score = Number(score10) || 0;
    var items = root.querySelectorAll('.rating-s--svg > li');
    var thresholds = [
      { a: 0, b: 1 },
      { a: 2, b: 3 },
      { a: 4, b: 5 },
      { a: 6, b: 7 },
      { a: 8, b: 9 }
    ];
    var base = ['one', 'two', 'three', 'four', 'five'];
    for (var i = 0; i < items.length; i++) {
      var cls = base[i] || '';
      if (score > thresholds[i].b) cls += ' current active-b';
      if (score > thresholds[i].a) cls += ' active';
      items[i].className = cls;
    }
    root.setAttribute('data-score', String(Math.ceil(score / 2)));
    var tip = root.querySelector('.rating-svg__score');
    if (tip) tip.textContent = score.toFixed(1);
    var hint = root.querySelector('.rating-svg__hint');
    if (hint && score > 0) hint.style.display = 'none';
  }

  // ：评分接口 204 无体、计数异步落库，拿不到新平均分。照 v10 显示「平均分」而不是会员自己打的分：
  // 按渲染时的平均分与人数本地估算 (平均 × 人数 + 本次分) / (人数 + 1)；人数为 0 时新平均即本次分。
  function estimateAverage(root, score) {
    var avg = Number(root.getAttribute('data-avg')) || 0;
    var n = parseInt(root.getAttribute('data-people'), 10) || 0;
    if (n < 0) n = 0;
    var next = (avg * n + score) / (n + 1);
    root.setAttribute('data-avg', String(next));
    root.setAttribute('data-people', String(n + 1));
    return next;
  }

  document.addEventListener('click', function (e) {
    var btn = e.target && e.target.closest ? e.target.closest('#rating .play-star-btn') : null;
    if (!btn) return;

    e.preventDefault();
    e.stopPropagation();

    var root = rootOf(btn);
    if (!root || root.getAttribute('data-score-busy') === '1') return;

    var mid = parseInt(root.getAttribute('data-mid'), 10) || 0;
    var id = root.getAttribute('data-id');
    var type = MID_TO_TYPE[mid];
    var star = parseInt(btn.getAttribute('data-val'), 10) || 0;
    if (!type || !id || star < 1 || star > 5) return;

    var score = star * 2;
    root.setAttribute('data-score-busy', '1');

    window.fetch('/api/' + type + '/' + encodeURIComponent(id) + '/score', {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-Requested-With': 'XMLHttpRequest'
      },
      body: JSON.stringify({ score: score })
    }).then(function (res) {
      if (!res.ok) {
        return res.json().catch(function () { return {}; }).then(function (body) {
          // ：只展示服务端 message（已按页面语言出），网关错误页、断网用语言包通用文案。
          var err = new Error('api');
          err.userMessage = body && typeof body.message === 'string' ? body.message : '';
          throw err;
        });
      }
      paintStars(root, estimateAverage(root, score));
      var people = root.querySelector('.rating-svg__people span');
      if (people && /^\d+$/.test(people.textContent || '')) {
        people.textContent = String(parseInt(people.textContent, 10) + 1);
      }
      toast(_L('js_4b6b208492', '评分成功'));
    }).catch(function (err) {
      toast((err && err.userMessage) || _L('string_mac_status_fail_generic', '操作失败'));
    }).then(function () {
      root.removeAttribute('data-score-busy');
    });
  }, true);
})();
