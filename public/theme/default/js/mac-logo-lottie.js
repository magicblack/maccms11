(function () {
	'use strict';
	var FLAG = '__macLogoLottieBoot';
	
	var animRegistry = window.__macLogoLottieAnims || (window.__macLogoLottieAnims = []);
	var lottieBooted = false;
	var lottieInitScheduled = false;

	
	function macLogoIsLottieUrl(url) {
		if (!url || typeof url !== 'string') {
			return false;
		}
		var base = url.split('#')[0].split('?')[0];
		return /\.json$/i.test(base);
	}

	

	function injectLogoLottiePreloads() {
		var pack = typeof maccms !== 'undefined' && maccms.logoLottieUrls;
		if (!pack || typeof pack !== 'object') {
			return;
		}
		var seen = {};
		function add(u) {
			if (!u || typeof u !== 'string' || !macLogoIsLottieUrl(u) || seen[u]) {
				return;
			}
			seen[u] = 1;
			var link = document.createElement('link');
			link.rel = 'preload';
			link.as = 'fetch';
			link.href = u;
			link.crossOrigin = 'anonymous';
			document.head.appendChild(link);
		}
		add(pack.foot_b);
		add(pack.foot_w);
	}

	injectLogoLottiePreloads();

	function replaceMacLogoImgWithLottieSpan(img) {
		var src = img.getAttribute('src') || img.src || '';
		if (!macLogoIsLottieUrl(src)) {
			return false;
		}
		var span = document.createElement('span');
		var extra = (img.className || '').trim();
		span.className = 'mac-logo-lottie' + (extra ? ' ' + extra : '');
		span.setAttribute('data-mac-logo-lottie', '1');
		span.setAttribute('data-mac-logo-lottie-url', src);
		span.setAttribute('aria-hidden', 'true');
		img.parentNode.replaceChild(span, img);
		return true;
	}

	
	function upgradeMacLogoImgToLottieIfNeeded() {
		if (typeof lottie === 'undefined') {
			return;
		}
		var links = document.querySelectorAll('.mac-logo a.white_logo, .mac-logo a.black_logo');
		for (var i = 0; i < links.length; i++) {
			var a = links[i];
			var img = a.firstElementChild;
			if (!img || img.tagName !== 'IMG') {
				continue;
			}
			replaceMacLogoImgWithLottieSpan(img);
		}
	}

	function tplBaseUrl() {
		if (typeof maccms !== 'undefined' && maccms.path_tpl) {
			var base = String(maccms.path_tpl);
			if (base.slice(-1) !== '/') {
				base += '/';
			}
			return base;
		}
		return '';
	}

	
	function getLogoJsonUrlForHost(host) {
		var u = host.getAttribute('data-mac-logo-lottie-url');
		if (u) {
			return u;
		}
		var link = host.closest('a.black_logo, a.white_logo');
		var base = tplBaseUrl();
		if (!base) {
			return '';
		}
		if (link && link.classList.contains('black_logo')) {
			return base + 'asset/lottie/logo/logo-black.json';
		}
		return base + 'asset/lottie/logo/logo.json';
	}

	

	function isLogoLinkElVisible(link) {
		if (!link) {
			return false;
		}
		var st = window.getComputedStyle(link);
		if (st.display === 'none' || st.visibility === 'hidden' || parseFloat(st.opacity) === 0) {
			return false;
		}
		var rect = link.getBoundingClientRect();
		return rect.width > 0 && rect.height > 0;
	}

	function isLogoLinkVisible(host) {
		var link = host.closest('a.white_logo, a.black_logo');
		if (link) {
			return isLogoLinkElVisible(link);
		}
		return isLogoLinkElVisible(host);
	}

	
	function revealMacLogoPendingRoot(root) {
		if (!root) {
			return;
		}
		if (root.classList.contains('mac-logo--head-pending')) {
			root.classList.remove('mac-logo--head-pending');
			root.classList.add('mac-logo--head-ready');
			window.requestAnimationFrame(syncLottiePlayback);
			return;
		}
		if (root.classList.contains('mac-logo--foot-pending')) {
			root.classList.remove('mac-logo--foot-pending');
			root.classList.add('mac-logo--foot-ready');
			window.requestAnimationFrame(syncLottiePlayback);
		}
	}

	function revealMacLogoHeadRoot(root) {
		revealMacLogoPendingRoot(root);
	}

	var PENDING_ROOT_SEL = '.mac-logo--head-pending, .mac-logo--foot-pending';

	
	function revealStaticMacLogoPendingNow() {
		var roots = document.querySelectorAll(PENDING_ROOT_SEL);
		for (var r = 0; r < roots.length; r++) {
			var root = roots[r];
			var links = root.querySelectorAll('a.white_logo, a.black_logo');
			for (var i = 0; i < links.length; i++) {
				if (!isLogoLinkElVisible(links[i])) {
					continue;
				}
				if (links[i].querySelector('.mac-logo-lottie')) {
					break;
				}
				revealMacLogoPendingRoot(root);
				break;
			}
		}
	}

	
	function bindLogoRevealOnLottieReady(root, host) {
		var fired = false;
		function tryReveal() {
			if (fired) {
				return;
			}
			var link = host.closest('a.white_logo, a.black_logo');
			if (!link || !root.contains(link) || !isLogoLinkElVisible(link)) {
				return;
			}
			fired = true;
			revealMacLogoPendingRoot(root);
		}
		return tryReveal;
	}

	function syncLottiePlayback() {
		for (var i = 0; i < animRegistry.length; i++) {
			var row = animRegistry[i];
			if (!row || !row.anim || !row.host) {
				continue;
			}
			try {
				if (isLogoLinkVisible(row.host)) {
					row.anim.play();
				} else {
					row.anim.pause();
				}
			} catch (e) {  }
		}
	}

	function macThemeIsDark(cookieStyle) {
		var defaultColorMode = 'white';
		if (typeof maccms !== 'undefined' && maccms.themeDefaultColor) {
			defaultColorMode = String(maccms.themeDefaultColor);
		}
		if (cookieStyle === 'black') {
			return true;
		}
		if (cookieStyle === 'white') {
			return false;
		}
		return defaultColorMode === 'black';
	}

	function runThemeVisibility() {
		var $ = window.jQuery;
		if (!$ || !$.cookie) {
			return false;
		}
		var dark = macThemeIsDark($.cookie('mystyle'));
		$('.mac-logo').each(function () {
			var $w = $(this);
			if (dark) {
				$w.find('.black_logo').show();
				$w.find('.white_logo').hide();
			} else {
				$w.find('.black_logo').hide();
				$w.find('.white_logo').show();
			}
		});
		window.requestAnimationFrame(syncLottiePlayback);
		return true;
	}

	function initLottieAnimations() {
		if (typeof lottie === 'undefined') {
			document.querySelectorAll(PENDING_ROOT_SEL).forEach(revealMacLogoPendingRoot);
			return;
		}
		upgradeMacLogoImgToLottieIfNeeded();
		revealStaticMacLogoPendingNow();
		
		document.querySelectorAll(PENDING_ROOT_SEL).forEach(revealMacLogoPendingRoot);

		var nodes = document.querySelectorAll('.mac-logo-lottie[data-mac-logo-lottie]');
		for (var j = 0; j < nodes.length; j++) {
			var host = nodes[j];
			if (host.getAttribute('data-mac-logo-lottie-ready')) {
				continue;
			}
			
			if (!isLogoLinkVisible(host)) {
				continue;
			}
			var path = getLogoJsonUrlForHost(host);
			if (!path) {
				continue;
			}
			// 防重入：同一 host 若已有动画/SVG，先清掉再挂新的。
			destroyAnimForHost(host);
			host.setAttribute('data-mac-logo-lottie-ready', '1');
			var root = host.closest('.mac-logo');
			var onLottieFrame = bindLogoRevealOnLottieReady(root, host);
			var anim = lottie.loadAnimation({
				container: host,
				renderer: 'svg',
				loop: true,
				autoplay: false,
				path: path
			});
			animRegistry.push({ host: host, anim: anim });
			anim.addEventListener('data_ready', function () {
				window.requestAnimationFrame(syncLottiePlayback);
				onLottieFrame();
			});
			anim.addEventListener('DOMLoaded', function () {
				window.requestAnimationFrame(syncLottiePlayback);
				onLottieFrame();
			});
		}
		window.requestAnimationFrame(syncLottiePlayback);

		window.setTimeout(function () {
			document.querySelectorAll(PENDING_ROOT_SEL).forEach(revealMacLogoPendingRoot);
		}, 1200);
	}

	
	function scheduleLottieInit() {
		if (lottieInitScheduled) {
			return;
		}
		lottieInitScheduled = true;
		window.requestAnimationFrame(function () {
			window.requestAnimationFrame(function () {
				lottieInitScheduled = false;
				initLottieAnimations();
			});
		});
	}

	function bootLottieOnDomReady() {
		if (lottieBooted) {
			return;
		}
		lottieBooted = true;
		scheduleLottieInit();
	}

	function bootLottieOnWindowLoad() {
		initLottieAnimations();
	}

	function bootTheme() {
		if (!runThemeVisibility()) {
			window.addEventListener('load', function () {
				runThemeVisibility();
			});
		}
	}

	function destroyAnimRow(row) {
		if (!row) return;
		try {
			if (row.anim && typeof row.anim.destroy === 'function') row.anim.destroy();
		} catch (e) {  }
		if (row.host) {
			try {
				row.host.removeAttribute('data-mac-logo-lottie-ready');
				while (row.host.firstChild) row.host.removeChild(row.host.firstChild);
			} catch (e2) {  }
		}
	}

	function pruneDeadAnims() {
		var next = [];
		for (var i = 0; i < animRegistry.length; i++) {
			var row = animRegistry[i];
			if (!row || !row.host || !document.contains(row.host)) {
				destroyAnimRow(row);
				continue;
			}
			next.push(row);
		}
		animRegistry.length = 0;
		for (var j = 0; j < next.length; j++) animRegistry.push(next[j]);
	}

	function destroyAllAnims() {
		for (var i = 0; i < animRegistry.length; i++) {
			destroyAnimRow(animRegistry[i]);
		}
		animRegistry.length = 0;
	}

	function destroyAnimForHost(host) {
		if (!host) return;
		var next = [];
		for (var i = 0; i < animRegistry.length; i++) {
			var row = animRegistry[i];
			if (row && row.host === host) {
				destroyAnimRow(row);
				continue;
			}
			next.push(row);
		}
		animRegistry.length = 0;
		for (var j = 0; j < next.length; j++) animRegistry.push(next[j]);
		try {
			host.removeAttribute('data-mac-logo-lottie-ready');
			while (host.firstChild) host.removeChild(host.firstChild);
		} catch (e) {  }
	}

	function rescanAfterDomReplace() {
		// 脚本重复执行时（旧 window 上 FLAG 仍在，会再走一遍 rescan）必须先整表
		// 销毁并清空容器，否则同一 `.mac-logo-lottie` 会叠两份 SVG。
		destroyAllAnims();
		lottieBooted = false;
		lottieInitScheduled = false;
		document.querySelectorAll('.mac-logo-lottie[data-mac-logo-lottie]').forEach(function (el) {
			el.removeAttribute('data-mac-logo-lottie-ready');
			try {
				while (el.firstChild) el.removeChild(el.firstChild);
			} catch (e) {  }
		});
		bootTheme();
		scheduleLottieInit();
		window.setTimeout(function () {
			document.querySelectorAll(PENDING_ROOT_SEL).forEach(revealMacLogoPendingRoot);
		}, 0);
	}

	window.macLogoLottieSyncPlayback = syncLottiePlayback;

	
	if (window[FLAG]) {
		rescanAfterDomReplace();
		return;
	}
	window[FLAG] = 1;

	function onDomContentLoaded() {
		bootTheme();
		bootLottieOnDomReady();
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', onDomContentLoaded);
	} else {
		bootTheme();
		bootLottieOnDomReady();
	}

	if (document.readyState === 'complete') {
		bootLottieOnWindowLoad();
	} else {
		window.addEventListener('load', bootLottieOnWindowLoad, { once: true });
	}

	if (window.jQuery) {
		window.jQuery(document).on('click.macLogoLottie', '.mycolor', function () {
			window.setTimeout(function () {
				scheduleLottieInit();
				window.requestAnimationFrame(syncLottiePlayback);
			}, 0);
		});
	}
})();
