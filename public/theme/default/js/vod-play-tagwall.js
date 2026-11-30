(function () {
    'use strict';

    var GAP_PX = 5;

    function splitTokens(raw, pattern) {
        raw = (raw || '').trim();
        if (!raw) {
            return [];
        }
        return raw.split(pattern).map(function (s) {
            return (s + '').trim();
        }).filter(function (s) {
            return s !== '';
        });
    }

    function uniqueSlice(arr, max) {
        var seen = {};
        var out = [];
        var i;
        for (i = 0; i < arr.length; i++) {
            var t = (arr[i] + '').trim();
            if (!t || seen[t]) {
                continue;
            }
            seen[t] = 1;
            out.push(t);
            if (out.length >= max) {
                break;
            }
        }
        return out;
    }

    
    function parseDataFor(root) {
        if (!root) {
            return null;
        }
        var hot = uniqueSlice(splitTokens(root.getAttribute('data-hot') || '', /[,，\s]+/), 48);
        var local = splitTokens(root.getAttribute('data-vod-tag') || '', /[,，\/|、\s]+/)
            .concat(splitTokens(root.getAttribute('data-vod-class') || '', /[,，\/|、\s]+/));
        var typeName = (root.getAttribute('data-type-name') || '').trim();
        if (!typeName) {
            typeName = (root.getAttribute('data-vod-type-name') || '').trim();
        }
        if (!local.length && typeName) {
            local.push(typeName);
        }
        local = uniqueSlice(local, 40);
        if (!hot.length && !local.length) {
            return null;
        }
        return { hot: hot, local: local };
    }

    function buildSearchUrl(base, wd) {
        if (!base) {
            return '#';
        }
        var sep = base.indexOf('?') >= 0 ? '&' : '?';
        return base + sep + 'wd=' + encodeURIComponent(wd);
    }

    
    function mergeShufflePools(hot, local) {
        var seen = {};
        var out = [];
        function pushArr(arr) {
            if (!arr || !arr.length) {
                return;
            }
            var i;
            for (i = 0; i < arr.length; i++) {
                var t = (arr[i] + '').trim();
                if (!t || seen[t]) {
                    continue;
                }
                seen[t] = 1;
                out.push(t);
            }
        }
        pushArr(hot);
        pushArr(local);
        var j;
        for (j = out.length - 1; j > 0; j--) {
            var k = Math.floor(Math.random() * (j + 1));
            var tmp = out[j];
            out[j] = out[k];
            out[k] = tmp;
        }
        return out;
    }

    function shuffleCopy(arr) {
        var a = arr.slice();
        var j;
        for (j = a.length - 1; j > 0; j--) {
            var k = Math.floor(Math.random() * (j + 1));
            var t = a[j];
            a[j] = a[k];
            a[k] = t;
        }
        return a;
    }

    
    function measureStripWidth(words, searchBase) {
        if (!words || !words.length) {
            return 0;
        }
        var strip = buildStrip(words, searchBase, 0, true);
        strip.style.cssText = 'position:absolute;left:-9999px;top:0;visibility:hidden;pointer-events:none;';
        document.body.appendChild(strip);
        var w = strip.offsetWidth;
        document.body.removeChild(strip);
        return w;
    }

    

    function expandWordsToMinWidth(words, minWidth, searchBase) {
        if (!words || !words.length) {
            return [];
        }
        var target = Math.max(minWidth, 320);
        var base = words.slice();
        var expanded = base.slice();
        var guard = 0;
        while (measureStripWidth(expanded, searchBase) < target && guard < 64) {
            expanded = expanded.concat(shuffleCopy(base));
            guard++;
        }
        return expanded;
    }

    function buildStrip(words, searchBase, colorBase, ariaHidden) {
        var strip = document.createElement('div');
        strip.className = 'vod-play-tagwall__strip';
        if (ariaHidden) {
            strip.setAttribute('aria-hidden', 'true');
        }
        var j;
        for (j = 0; j < words.length; j++) {
            var a = document.createElement('a');
            a.className = 'vod-play-tagwall__pill vod-play-tagwall__pill--c' + ((colorBase + j) % 6);
            a.href = buildSearchUrl(searchBase, words[j]);
            a.textContent = words[j];
            a.setAttribute('rel', 'nofollow');
            strip.appendChild(a);
        }
        return strip;
    }

    function syncMarqueeSegment(mq, strip1) {
        if (!mq || !strip1) {
            return;
        }
        var seg = strip1.offsetWidth + GAP_PX;
        if (seg < 1) {
            seg = 1;
        }
        mq.style.setProperty('--vod-tagwall-seg', seg + 'px');
    }

    

    function mountMarqueeLane(lane, words, searchBase, pxPerSec) {
        if (!lane) {
            return function () {};
        }
        lane.innerHTML = '';
        if (!words || !words.length) {
            lane.style.display = 'none';
            return function () {};
        }
        lane.style.display = '';
        var minStripW = Math.max(lane.clientWidth, window.innerWidth || 0, 320);
        var laneWords = expandWordsToMinWidth(words, minStripW, searchBase);
        var mq = document.createElement('div');
        mq.className = 'vod-play-tagwall__marquee';
        var s1 = buildStrip(laneWords, searchBase, 0, false);
        var s2 = buildStrip(laneWords, searchBase, 0, true);
        s2.classList.add('vod-play-tagwall__strip--dup');
        mq.appendChild(s1);
        mq.appendChild(s2);
        lane.appendChild(mq);

        function rebuildStripsIfNeeded() {
            var minW = Math.max(lane.clientWidth, window.innerWidth || 0, 320);
            if (measureStripWidth(laneWords, searchBase) >= minW) {
                return;
            }
            laneWords = expandWordsToMinWidth(words, minW, searchBase);
            mq.innerHTML = '';
            s1 = buildStrip(laneWords, searchBase, 0, false);
            s2 = buildStrip(laneWords, searchBase, 0, true);
            s2.classList.add('vod-play-tagwall__strip--dup');
            mq.appendChild(s1);
            mq.appendChild(s2);
        }

        function applySpeed() {
            rebuildStripsIfNeeded();
            syncMarqueeSegment(mq, s1);
            var seg = s1.offsetWidth + GAP_PX;
            if (seg < 1) {
                seg = 1;
            }
            var sec = Math.max(12, seg / pxPerSec);
            mq.style.animationDuration = sec.toFixed(2) + 's';
        }

        var resizeTimer;
        function onResize() {
            window.clearTimeout(resizeTimer);
            resizeTimer = window.setTimeout(applySpeed, 120);
        }

        window.requestAnimationFrame(function () {
            window.requestAnimationFrame(applySpeed);
        });
        window.addEventListener('resize', onResize);

        return function () {
            window.removeEventListener('resize', onResize);
            window.clearTimeout(resizeTimer);
        };
    }

    function pauseMarquees(root, pause) {
        var nodes = root.querySelectorAll('.vod-play-tagwall__marquee');
        var st = pause ? 'paused' : 'running';
        var i;
        for (i = 0; i < nodes.length; i++) {
            nodes[i].style.animationPlayState = st;
        }
    }

    function renderStatic(root, data, searchBase) {
        root.classList.add('vod-play-tagwall--static');
        var hotLane = root.querySelector('[data-tagwall-lane="hot"]');
        var locLane = root.querySelector('[data-tagwall-lane="local"]');
        var pool = mergeShufflePools(data.hot || [], data.local || []);
        var half = Math.ceil(pool.length / 2);
        var row1 = pool.slice(0, half);
        var row2 = pool.slice(half);
        function fill(lane, words) {
            if (!lane) {
                return;
            }
            lane.innerHTML = '';
            if (!words || !words.length) {
                lane.style.display = 'none';
                return;
            }
            lane.style.display = '';
            var j;
            for (j = 0; j < words.length; j++) {
                var a = document.createElement('a');
                a.className = 'vod-play-tagwall__pill vod-play-tagwall__pill--c' + (j % 6);
                a.href = buildSearchUrl(searchBase, words[j]);
                a.textContent = words[j];
                lane.appendChild(a);
            }
        }
        fill(hotLane, row1);
        fill(locLane, row2);
    }

    function initRoot(root) {
        var data = parseDataFor(root);
        if (!root || !data) {
            return;
        }

        var searchBase = root.getAttribute('data-search-url') || '';

        if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            renderStatic(root, data, searchBase);
            return;
        }

        var hotLane = root.querySelector('[data-tagwall-lane="hot"]');
        var locLane = root.querySelector('[data-tagwall-lane="local"]');
        var pool = mergeShufflePools(data.hot || [], data.local || []);
        if (!pool.length) {
            if (hotLane) {
                hotLane.style.display = 'none';
            }
            if (locLane) {
                locLane.style.display = 'none';
            }
            return;
        }

        var wordsRow1 = pool.slice();
        var wordsRow2 = shuffleCopy(pool);
        var pxSpeed = 24 + Math.random() * 10;

        var un1 = mountMarqueeLane(hotLane, wordsRow1, searchBase, pxSpeed);
        var un2 = mountMarqueeLane(locLane, wordsRow2, searchBase, pxSpeed);

        root.addEventListener('mouseenter', function () {
            pauseMarquees(root, true);
        });
        root.addEventListener('mouseleave', function () {
            pauseMarquees(root, false);
        });

        window.addEventListener('beforeunload', function () {
            un1();
            un2();
        });
    }

    function init() {
        var roots = document.querySelectorAll('.js-vod-tagwall');
        var i;
        for (i = 0; i < roots.length; i++) {
            initRoot(roots[i]);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
