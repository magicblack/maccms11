/**
 * kanju 主题 · 前端壳层脚本（任务 2.8–2.11）
 *
 * 职责（都围绕 htmx 的全局导航）：
 *   2.8  全局无刷新导航：htmx 由 base.twig 以 `<script src="/static/js/htmx.min.js">` 引入，
 *        body 上声明 hx-boost/hx-target="#app-main"/hx-push-url。本文件不重复实现导航。
 *   2.9  壳层常驻：#k-sidebar / #k-topnav / #k-tabbar 都在 #app-main 之外，htmx 只换 #app-main；
 *        本文件在 afterSwap 后**只重算高亮**，不重建壳层节点。
 *   2.10 脚本重初始化：htmx 换入新 DOM 后，把依赖 DOM 的初始化重跑一遍（幂等）。
 *        主题侧不依赖 default 包的脚本（裁定 14），所以这里要重初始化的就是本文件自己的部分。
 *   2.11 埋点与 head：boosted 跳转不触发普通 pageview，改在 afterSwap 上报；
 *        `<title>` 由 htmx 的 head 合并处理，本文件只做兜底校验。
 *
 * 降级：htmx 未加载（脚本被拦/禁用）时，链接的 href 原样保留 → 普通整页跳转，功能不丢。
 */
(function () {
    'use strict';

    var MAIN_ID = 'app-main';

    /** 与 {@see LangPrefixedLinks::SEGMENTS} 同步：非默认语言 URL 下 JS 拼站内链也要带前缀。 */
    var KANJU_PREFIX_SEGMENTS = ['type', 'vod', 'play', 'down', 'art', 'manga', 'actor', 'role', 'topic', 'website', 'live', 'label', 'search', 'gbook', 'ai-chat'];

    function kanjuPathLangFromLocation() {
        var cfg = window.__kanjuI18nRouting;
        if (!cfg || !cfg.enabled || !cfg.default) return '';
        var first = (location.pathname || '').replace(/^\/+/, '').split('/')[0] || '';
        if (first === cfg.default) return '';
        for (var i = 0; i < cfg.enabled.length; i++) {
            if (String(cfg.enabled[i]) === first) return first;
        }
        return '';
    }

    function kanjuContentPath(url) {
        if (!url || url.charAt(0) !== '/' || url.indexOf('//') === 0) return url;
        var lang = document.documentElement.getAttribute('data-k-url-lang') || kanjuPathLangFromLocation();
        if (!lang) return url;
        var seg = url.replace(/^\/+/, '').split(/[/?#]/)[0];
        if (KANJU_PREFIX_SEGMENTS.indexOf(seg) < 0) return url;
        if (url.indexOf('/' + lang + '/') === 0 || url === '/' + lang) return url;
        return '/' + lang + url;
    }
    window.kanjuContentPath = kanjuContentPath;

    /** 线性图标（与 icon.twig 同路径；JS 拼 HTML 时用，避免 ← › ✕ ▶ 等字形在 macOS 上变色/怪字形） */
    function kanjuIconSvg(name, size) {
        var s = size || 16;
        var body = '';
        if (name === 'chevronL') body = '<path d="m15 18-6-6 6-6"/>';
        else if (name === 'chevronR') body = '<path d="m9 18 6-6-6-6"/>';
        else if (name === 'close') body = '<path d="M18 6 6 18"/><path d="m6 6 12 12"/>';
        else if (name === 'play') body = '<path d="M6 4.4v15.2L19 12z" fill="currentColor" stroke="none"/>';
        else if (name === 'pause') body = '<rect x="6" y="5" width="4" height="14" rx="1" fill="currentColor" stroke="none"/><rect x="14" y="5" width="4" height="14" rx="1" fill="currentColor" stroke="none"/>';
        else if (name === 'chat') body = '<path d="M7.9 20A9 9 0 1 0 4 16.1L2 22Z"/>';
        else return '';
        return '<svg xmlns="http://www.w3.org/2000/svg" width="' + s + '" height="' + s + '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + body + '</svg>';
    }
    window.kanjuIconSvg = kanjuIconSvg;

    /** 前端极少量的提示文案（服务端 i18n 宏管页面文案；这几条只在 JS 里用） */
    var MSG = {
        'zh-Hans': { login_required: '请先登录', confirm_clear: '确定清空播放历史？', act_failed: '操作失败', addr_copied: '已复制到剪贴板', prep_eta: '预计 9 秒内完成', prep_done: '准备完成', favs_nomatch: '没有匹配的收藏',
            toast_notify: '暂无新通知', toast_cast: '投屏即将上线', cast_soon: '投屏配对即将接入（空态）', cast_refreshed: '已刷新（空态，无设备）', toast_img: '请先登录后再用 AI 生图', toast_img_off: 'AI 生图未开启', toast_soon: '功能即将上线', confirm_sess_clear: '确定清空全部 AI 会话？此操作不可恢复。', toast_sess_clear: '已清空云端会话', sc_notfound: '未找到该分享码',
            img_chip: 'AI 生图', img_ph: '描述想生成的画面、风格、数量', img_ph_chip: '描述主体、风格和数量',
            img_st_queued: '排队中', img_st_running: '生成中', img_st_ok: '图片已生成', img_st_fail: '生成失败',
            img_desc_queued: '任务已进入队列', img_desc_running: '图片服务正在生成', img_desc_ok: '图片已生成', img_desc_fail: '生成失败，请稍后重试',
            img_eta: '预计约 2 分钟', img_ready_main: '挑好了', img_ready_sub: '生成入口已准备',
            img_alt_title: '结果不满意？试试换个方式。',
            img_alt_title_card: '按片名/别名查找', img_alt_title_desc: '适合输入准确片名或别名',
            img_alt_cast_card: '按演员/导演查找', img_alt_cast_desc: '适合人名和拼音首字母',
            cmenu_img_alt_ai: 'AI 智能搜索', cmenu_img_alt_ai_desc: '沿用当前范围，连续理解上下文并扩大召回',
            img_quota: '今日生图额度已用完', img_busy: '已有生图任务进行中，请稍后再试', img_timeout: '等待超时，请稍后重试',
            toast_comment_ok: '评论已发送', toast_comment_empty: '先写点内容再发送', toast_comment_captcha: '请输入验证码', toast_comment_fail: '发送失败，请稍后重试',
            toast_feedback_ok: '已提交反馈（本地，不落库）', toast_feedback_empty: '请先填写问题描述',
            toast_liked: '已喜欢（本地，不落库）', toast_unliked: '已取消喜欢', toast_faved: '已收藏', toast_unfaved: '已取消收藏',
            toast_pl_on: '已加入片单', toast_pl_off: '已取消片单标记', toast_pl_ok: '已加入片单', toast_pl_api: '已加入片单', toast_pl_created: '已创建片单',
            toast_srch_wait: '请稍等几秒再搜索',
            cmenu_all: '综合搜索', cmenu_title: '搜影片名', cmenu_cast: '搜演员导演', cmenu_all_desc: '片名、演员、导演和内容信息', cmenu_title_desc: '只按片名和别名查找', cmenu_cast_desc: '支持人名和拼音首字母', cmenu_chip_all: '综合', cmenu_chip_title: '片名', cmenu_chip_cast: '演员导演', mode_fast: '快速', mode_smart: '智能', mode_hint_fast: '快速模式直接查询可播放片库', mode_hint_smart: '智能模式会在当前会话中连续理解上下文', cmenu_img: 'AI 生图', cmenu_img_desc: '也可输入 @文生图 唤醒', cmenu_midnight: '午夜剧场', cmenu_midnight_desc: '也可以输入@午夜剧场唤醒', sec_more: '更多', sec_back: '返回', 
            msg_retry: '重新获取', msg_helpful: '有帮助', src_current: '当前', src_usable: '可用',
            play_failover_switched: '{from} 失效，已切换到 {to}',
            play_failover_single: '当前线路无法播放，请稍后再试',
            play_failover_all: '所有线路均无法播放，请稍后再试或更换集数',
            ais_empty_state: '未找到', ais_empty_sub: '没有匹配结果',
            ais_empty_title: '没有找到相关影片', ais_empty_desc: '可以换个关键词，或试试智能搜索、按片名/演员查找。',
            ais_empty_sum: '未找到与「{q}」相关的影片', ais_empty_sum_plain: '未找到相关影片',
            ais_empty_state_down: '暂时不可用', ais_empty_sub_down: '片库暂不可用',
            ais_empty_title_down: '片库暂时不可用', ais_empty_desc_down: '请稍后再试，或换个方式查找。',
            watch_feedback: '反馈', rail_share: '分享', watch_send: '发送', watch_play: '播放',
            load_more: '加载中…', load_end: '没有更多了', sec_feed_empty: '没有数据',
            login_go: '登录账号', register_go: '注册账号', login_bad: '登录失败', login_ok: '登录成功', register_ok: '注册成功',
            login_show: '显示密码', login_hide: '隐藏密码',
            register_pass_mismatch: '两次密码不一致',
            login_name_email: '请使用用户名登录，不支持邮箱',
            register_name_email: '请使用用户名注册，不能使用邮箱',
            register_name_rule: '用户名为 3–30 位，仅支持字母、数字、下划线和中文',
            register_pass_short: '密码至少 8 位',
            login_captcha_need: '请输入验证码',
            sc_need: '请先输入分享码', sc_toast: '未找到该分享码', sc_paste_fail: '无法读取剪贴板，请手动粘贴',
            share_link_ok: '链接已复制', share_wechat_ok: '链接已复制，可粘贴到微信', share_weibo_ok: '链接已复制，可粘贴到微博', share_qq_ok: '链接已复制，可粘贴到 QQ', share_qr_ok: '链接已复制（二维码分享暂用链接）', share_more_ok: '链接已复制', share_native_fail: '无法唤起系统分享，已复制链接', inv_copied: '链接已复制', inv_copy_fail: '复制失败，请手动复制', inv_need_login: '请先登录后再生成邀请码', inv_gen_fail: '邀请码生成失败', inv_genning: '生成中…', inv_gen: '生成邀请码',
            rail_edit_profile: '编辑资料', rail_logout: '注销', rail_acc_active: '账号已登录', rail_empty_sess: '暂无本机会话', rail_empty_hist: '暂无播放历史', rail_empty_favs: '暂无收藏',
            voice_hold: '按住后说话', voice_hold_m: '按住说话',
            voice_hint: '鼠标按住，说完松开', voice_hint_m: '按住开始，说完松开',
            voice_listening: '正在听，松开完成', voice_listening_hint: '保持按住，说完松开',
            voice_prep: '准备麦克风', voice_prep_hint: '允许麦克风后即可开始',
            voice_timeout: '已到 15 秒，正在处理', voice_timeout_hint: '已自动停止录音',
            voice_transcribe: '整理文字中', voice_transcribe_hint: '正在整理刚才的话',
            voice_err: '未识别到内容', voice_err_hint: '点按可重新开始',
            voice_no_api: '当前浏览器不支持语音识别', voice_denied: '无法使用麦克风，请检查权限',
            voice_no_mic: '未检测到麦克风', voice_net: '本地识别不可用', voice_fail: '语音识别失败',
            voice_kbd: '键盘输入', ais_voice: '语音输入',
            mid_feed_like: '点赞', mid_feed_comment: '评论', mid_feed_mute: '静音', mid_feed_unmute: '取消静音', mid_feed_dl: '下载',
            mid_feed_latest: '最新', mid_feed_hot: '最热', mid_feed_play: '播放', trend_heat: '热度',
            mid_quota_badge: '{n}次', mid_quota_unlim: '不限',
            rail_ai_quota_loading: '加载中…', rail_ai_quota_login: '登录后查看今日额度',
            rail_ai_quota_off: '今日不限额度', rail_ai_quota_today: '今日已用 {used}/{total}' },
        'en': { login_required: 'Please sign in first', confirm_clear: 'Clear all play history?', act_failed: 'Action failed', addr_copied: 'Copied', prep_eta: 'Ready in ~9s', prep_done: 'Ready', favs_nomatch: 'No matching favorites',
            toast_notify: 'No new notices', toast_cast: 'Casting coming soon', cast_soon: 'Pairing coming soon (empty)', cast_refreshed: 'Refreshed (empty, no devices)', toast_img: 'Sign in to use AI image', toast_img_off: 'AI image is disabled', toast_soon: 'Coming soon', confirm_sess_clear: 'Delete all AI sessions? This cannot be undone.', toast_sess_clear: 'All cloud sessions cleared', sc_notfound: 'Share code not found',
            img_chip: 'AI image', img_ph: 'Describe subject, style, and count', img_ph_chip: 'Subject, style, and count',
            img_st_queued: 'Queued', img_st_running: 'Generating', img_st_ok: 'Image ready', img_st_fail: 'Failed',
            img_desc_queued: 'Task entered the queue', img_desc_running: 'Image service is working', img_desc_ok: 'Image ready', img_desc_fail: 'Generation failed. Try again later.',
            img_eta: 'About 2 minutes', img_ready_main: 'Ready', img_ready_sub: 'Generation entry prepared',
            img_alt_title: 'Not happy with the result? Try another way.',
            img_alt_title_card: 'Search by title/alias', img_alt_title_desc: 'Best for exact titles or aliases',
            img_alt_cast_card: 'Search by cast/director', img_alt_cast_desc: 'Names and pinyin initials',
            cmenu_img_alt_ai: 'AI smart search', cmenu_img_alt_ai_desc: 'Keep current scope and expand recall with context',
            img_quota: 'Daily image quota used up', img_busy: 'An image job is already running', img_timeout: 'Timed out. Please retry later',
            toast_comment_ok: 'Comment posted', toast_comment_empty: 'Write something first', toast_comment_captcha: 'Enter captcha', toast_comment_fail: 'Failed to post, try again',
            toast_feedback_ok: 'Feedback sent (local, not saved)', toast_feedback_empty: 'Please describe the issue',
            toast_liked: 'Liked (local, not saved)', toast_unliked: 'Like removed', toast_faved: 'Saved', toast_unfaved: 'Save removed',
            toast_pl_on: 'Added to playlist', toast_pl_off: 'List mark cleared', toast_pl_ok: 'Added to playlist',
            toast_srch_wait: 'Please wait a few seconds before searching again',
            cmenu_all: 'All fields', cmenu_title: 'Titles only', cmenu_cast: 'Cast & crew', cmenu_all_desc: 'Title, cast, director, and plot', cmenu_title_desc: 'Titles and aliases only', cmenu_cast_desc: 'Names and pinyin initials', cmenu_chip_all: 'All', cmenu_chip_title: 'Titles', cmenu_chip_cast: 'Cast', mode_fast: 'Fast', mode_smart: 'Smart', mode_hint_fast: 'Fast mode queries the playable library', mode_hint_smart: 'Smart mode keeps context in this session', cmenu_img: 'AI image', cmenu_img_desc: 'Or type @文生图 to open', cmenu_midnight: 'Midnight theater', cmenu_midnight_desc: 'Or type @午夜剧场 to open', sec_more: 'More', sec_back: 'Back', 
            msg_retry: 'Regenerate', msg_helpful: 'Helpful', src_current: 'Current', src_usable: 'Ready',
            play_failover_switched: '{from} failed, switched to {to}',
            play_failover_single: 'This line cannot play. Please try again later',
            play_failover_all: 'All lines failed. Try again later or pick another episode',
            ais_empty_state: 'No results', ais_empty_sub: 'Nothing matched',
            ais_empty_title: 'No matching titles', ais_empty_desc: 'Try another keyword, smart search, or search by title/cast.',
            ais_empty_sum: 'No titles matched “{q}”', ais_empty_sum_plain: 'No matching titles',
            ais_empty_state_down: 'Unavailable', ais_empty_sub_down: 'Catalog down',
            ais_empty_title_down: 'Catalog temporarily unavailable', ais_empty_desc_down: 'Please try again later, or search another way.',
            watch_feedback: 'Feedback', rail_share: 'Share', watch_send: 'Send', watch_play: 'Play',
            load_more: 'Loading…', load_end: "You've reached the end", sec_feed_empty: 'No data',
            login_go: 'Sign in', register_go: 'Create account', login_bad: 'Sign-in failed', login_ok: 'Signed in', register_ok: 'Account created',
            login_show: 'Show password', login_hide: 'Hide password',
            register_pass_mismatch: 'Passwords do not match',
            login_name_email: 'Please sign in with a username, not an email address',
            register_name_email: 'Please register with a username, not an email address',
            register_name_rule: 'Username must be 3–30 characters: letters, numbers, underscore, or Chinese',
            register_pass_short: 'Password must be at least 8 characters',
            login_captcha_need: 'Please enter the captcha',
            sc_need: 'Enter a share code first', sc_toast: 'Share code not found', sc_paste_fail: 'Could not read clipboard',
            share_link_ok: 'Link copied', share_wechat_ok: 'Link copied — paste into WeChat', share_weibo_ok: 'Link copied — paste into Weibo', share_qq_ok: 'Link copied — paste into QQ', share_qr_ok: 'Link copied (QR uses link for now)', share_more_ok: 'Link copied', share_native_fail: 'System share unavailable; link copied', inv_copied: 'Link copied', inv_copy_fail: 'Copy failed', inv_need_login: 'Sign in to generate a code', inv_gen_fail: 'Could not generate code', inv_genning: 'Generating…', inv_gen: 'Generate code',
            rail_edit_profile: 'Edit profile', rail_logout: 'Sign out', rail_acc_active: 'Signed in', rail_empty_sess: 'No chats yet', rail_empty_hist: 'No history yet', rail_empty_favs: 'Nothing saved',
            voice_hold: 'Hold to talk', voice_hold_m: 'Hold to talk',
            voice_hint: 'Hold mouse, release when done', voice_hint_m: 'Hold, release when done',
            voice_listening: 'Listening — release to finish', voice_listening_hint: 'Keep holding',
            voice_prep: 'Preparing mic', voice_prep_hint: 'Allow microphone to start',
            voice_timeout: '15s reached, processing', voice_timeout_hint: 'Recording stopped',
            voice_transcribe: 'Transcribing…', voice_transcribe_hint: 'Organizing what you said',
            voice_err: 'Nothing recognized', voice_err_hint: 'Tap to try again',
            voice_no_api: 'Speech recognition not supported', voice_denied: 'Microphone permission denied',
            voice_no_mic: 'No microphone found', voice_net: 'Local recognition unavailable', voice_fail: 'Speech recognition failed',
            voice_kbd: 'Keyboard', ais_voice: 'Voice',
            mid_feed_like: 'Like', mid_feed_comment: 'Comment', mid_feed_mute: 'Mute', mid_feed_unmute: 'Unmute', mid_feed_dl: 'Download',
            mid_feed_latest: 'Latest', mid_feed_hot: 'Hottest', mid_feed_play: 'Play', trend_heat: 'Heat',
            mid_quota_badge: '{n} left', mid_quota_unlim: 'Unlimited',
            rail_ai_quota_loading: 'Loading…', rail_ai_quota_login: 'Sign in to see today’s quota',
            rail_ai_quota_off: 'No daily limit', rail_ai_quota_today: 'Used {used}/{total} today' },

    };
    window.__kanjuT = function (key) {
        var l = document.documentElement.getAttribute('lang') || 'zh-Hans';
        return (MSG[l] || MSG['zh-Hans'])[key] || key;
    };

    /** 文案：命中才用；若 __kanjuT 回落成 key 原文则用 fallback（避免侧栏露出 rail_*） */
    window.__kanjuLabel = function (key, fallback) {
        var v = window.__kanjuT(key);
        return (v && v !== key) ? v : (fallback || key);
    };

    /** 文本转义（客户端渲染卡片/结果行用，服务端 Twig 那套 autoescape 在 JS 里不可用） */
    function escHtml(t) {
        var d = document.createElement('span');
        d.textContent = t == null ? '' : String(t);
        return d.innerHTML;
    }
    window.__kanjuEsc = escHtml;

    /** 轻提示（任务 1.7 / 1.9）：无端点的入口「如实提示」，不用 alert 也不假装成功 */
    function kanjuToast(msg) {
        var box = document.querySelector('.k-toast');
        if (!box) {
            box = document.createElement('div');
            box.className = 'k-toast';
            box.setAttribute('role', 'status');
            document.body.appendChild(box);
        }
        box.textContent = msg;
        box.setAttribute('data-k-on', '1');
        clearTimeout(kanjuToast._t);
        kanjuToast._t = setTimeout(function () { box.removeAttribute('data-k-on'); }, 2200);
    }
    window.kanjuToast = kanjuToast;

    /** 从当前 URL 推断高亮的导航项（顶栏胶囊 + 底部 tab bar） */
    function currentNavKey() {
        var p = window.location.pathname;
        if (p === '/' || p === '') return 'home';
        if (/^\/(en|zh-Hant|ja|ko|de|es|fr|pt)\/?$/.test(p)) return 'home';
        if (p.indexOf('/short-drama') === 0) return 'shorts';
        /* lulu 底栏 AI / 小说（对照 theme/lulu widget/bottom_tabbar） */
        if (p.indexOf('/ai') === 0) return 'ai';
        if (p.indexOf('/art') === 0 || p.indexOf('/manga') === 0) return 'novels';
        /* 分享是弹层，不是路由页；分享码页归片单 */
        if (p.indexOf('/playlists/share-code') === 0) return 'playlist';
        if (p.indexOf('/playlists') === 0) return 'playlist';
        if (p.indexOf('/user/plays') === 0) return 'history';
        if (p.indexOf('/user') === 0) return 'history';
        /* /ai-search、/ai-chat、/search、browse 等：无对应底栏 tab，勿误亮首页 */
        return '';
    }

    /** 幂等：把当前路由对应的导航项标为 aria-current / is-active
        （底栏分享是 button，不走路由高亮；#k-tabbar 含 a+button） */
    function syncNavHighlight() {
        var key = currentNavKey();
        var nodes = document.querySelectorAll('[data-k-nav], .k-navpill a, #k-tabbar a, #k-tabbar button');
        for (var i = 0; i < nodes.length; i++) {
            var el = nodes[i];
            var nav = el.getAttribute('data-k-nav');
            if (!nav) continue;
            /* 分享是弹层入口，永远不标当前页 */
            if (nav === 'share') {
                el.removeAttribute('aria-current');
                el.classList.remove('is-active');
                continue;
            }
            if (nav === key) {
                el.setAttribute('aria-current', 'page');
                el.classList.add('is-active');
            } else {
                el.removeAttribute('aria-current');
                el.classList.remove('is-active');
            }
        }
    }

    /** 移动端侧栏抽屉：`body[data-sidebar-open]` 的样式一直在，但此前没有任何地方设置它，
        抽屉实际上打不开。这里给汉堡按钮接上开关，并补遮罩点击/Esc/换页关闭。 */
    function initRailDrawer(root) {
        var scope = root || document;
        var burger = scope.querySelector('[data-k-rail-toggle]');
        if (burger && !burger.hasAttribute('data-k-bound')) {
            burger.setAttribute('data-k-bound', '1');
            burger.addEventListener('click', function () {
                var open = document.body.getAttribute('data-sidebar-open') === '1';
                setDrawer(!open);
            });
        }

        if (document.body.hasAttribute('data-k-drawer-bound')) return;
        document.body.setAttribute('data-k-drawer-bound', '1');
        document.addEventListener('click', function (e) {
            var t = e.target;
            if (!t || !t.closest) return;
            // 点侧栏之外（含遮罩）关闭
            if (document.body.getAttribute('data-sidebar-open') === '1' &&
                !t.closest('#k-sidebar') && !t.closest('[data-k-rail-toggle]')) {
                setDrawer(false);
            }
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && document.body.getAttribute('data-sidebar-open') === '1') setDrawer(false);
        });
    }

    function setDrawer(open) {
        if (open) document.body.setAttribute('data-sidebar-open', '1');
        else document.body.removeAttribute('data-sidebar-open');
        var b = document.querySelector('[data-k-rail-toggle]');
        if (b) b.setAttribute('aria-expanded', open ? 'true' : 'false');
    }

    /** 小说频道：顶栏搜索占位 / 链接 + 显隐由 css[data-k-nav-channel] 管；此处补 href/aria。
        #k-topnav 常驻：htmx 软跳不换顶栏，须按 location 同步 novel-switch 选中态。 */
    function pathNameOf(href) {
        if (!href) return '';
        try { return new URL(href, window.location.origin).pathname; }
        catch (e) { return String(href).split('?')[0]; }
    }
    function navHasPath(nav, path) {
        if (!nav || !path) return false;
        var links = nav.querySelectorAll('a[href]');
        for (var i = 0; i < links.length; i++) {
            if (pathNameOf(links[i].getAttribute('href')) === path) return true;
        }
        return false;
    }
    function syncNovelChanActive(nav, path, homePath) {
        if (!nav) return;
        var links = nav.querySelectorAll('a[href]');
        var typeHit = false;
        var i, a, href, isHome;
        for (i = 0; i < links.length; i++) {
            a = links[i];
            href = pathNameOf(a.getAttribute('href'));
            isHome = href === homePath || href === homePath + '/';
            if (isHome) continue;
            if (href === path) {
                typeHit = true;
                a.classList.add('is-active');
                a.setAttribute('aria-current', 'page');
            } else {
                a.classList.remove('is-active');
                a.removeAttribute('aria-current');
            }
        }
        var homeOn = !typeHit && (path === homePath || path === homePath + '/');
        for (i = 0; i < links.length; i++) {
            a = links[i];
            href = pathNameOf(a.getAttribute('href'));
            if (href !== homePath && href !== homePath + '/') continue;
            if (homeOn) {
                a.classList.add('is-active');
                a.setAttribute('aria-current', 'page');
            } else {
                a.classList.remove('is-active');
                a.removeAttribute('aria-current');
            }
        }
    }
    function syncNovelSwitchSelection() {
        var sw = document.querySelector('.lulu-header__novel-switch');
        var path = window.location.pathname || '';
        var artNav = document.querySelector('[data-k-novel-chans="art"]');
        var mangaNav = document.querySelector('[data-k-novel-chans="manga"]');
        var isManga = path === '/manga' || path.indexOf('/manga/') === 0;
        if (!isManga && (path.indexOf('/type/') === 0) && navHasPath(mangaNav, path) && !navHasPath(artNav, path)) {
            isManga = true;
        }
        if (path === '/art' || path.indexOf('/art/') === 0) isManga = false;
        if (sw) {
            var links = sw.querySelectorAll('a');
            for (var i = 0; i < links.length; i++) {
                var a = links[i];
                var href = pathNameOf(a.getAttribute('href'));
                var on = false;
                if (href === '/manga' || href.indexOf('/manga/') === 0) on = isManga;
                else if (href === '/art' || href.indexOf('/art/') === 0) on = !isManga;
                if (on) {
                    a.classList.add('is-selected');
                    a.setAttribute('aria-current', 'page');
                } else {
                    a.classList.remove('is-selected');
                    a.removeAttribute('aria-current');
                }
            }
        }
        /* 软跳不换 #k-topnav：按 URL 显隐本地 art/manga 频道条并同步高亮 */
        if (artNav) {
            if (isManga) artNav.setAttribute('hidden', '');
            else artNav.removeAttribute('hidden');
            syncNovelChanActive(artNav, path, '/art');
        }
        if (mangaNav) {
            if (isManga) mangaNav.removeAttribute('hidden');
            else mangaNav.setAttribute('hidden', '');
            syncNovelChanActive(mangaNav, path, '/manga');
        }
    }

    function syncNovelHeaderChrome(navCh) {
        var search = document.querySelector('[data-k-header-search]');
        if (search) {
            if (navCh === 'novels') {
                search.setAttribute('href', '/search?scope=novel');
                search.setAttribute('aria-label', '搜索小说漫画');
            } else {
                search.setAttribute('href', '/search');
                var ph = search.querySelector('[data-k-ph-video]');
                search.setAttribute('aria-label', ph ? (ph.textContent || '搜索视频') : '搜索视频');
            }
        }
        var vid = document.querySelector('[data-k-channel-video]');
        var nov = document.querySelector('[data-k-channel-novels]');
        if (vid) {
            if (navCh === 'novels') vid.setAttribute('hidden', '');
            else vid.removeAttribute('hidden');
        }
        if (nov) {
            if (navCh === 'novels') nov.removeAttribute('hidden');
            else nov.setAttribute('hidden', '');
        }
        var phV = document.querySelector('[data-k-ph-video]');
        var phN = document.querySelector('[data-k-ph-novel]');
        if (phV) {
            if (navCh === 'novels') phV.setAttribute('hidden', '');
            else phV.removeAttribute('hidden');
        }
        if (phN) {
            if (navCh === 'novels') phN.removeAttribute('hidden');
            else phN.setAttribute('hidden', '');
        }
        /* 软跳后顶栏常驻：按 URL 同步 小说|漫画 选中（勿依赖 SSR class） */
        if (navCh === 'novels') syncNovelSwitchSelection();
    }

        /** 幂等：把片段带出的壳层形态同步到 <html>（见 fragment.twig 的说明）。
        htmx 只换 #app-main，`data-app-shell-layout` 不在其中，不显式同步的话
        "进了沉浸页再点回普通页"会残留隐藏的左栏/顶栏。 */
    /** htmx 片段专页 CSS：fragment 带 [data-k-page-css] link，幂等注入 <head>，离开时卸掉。
     *  afterSwap 路径会 syncShellLayout→ensurePageCss，随后 initTheme 再 syncShellLayout 一次；
     *  第一次已删 carrier，第二次若仍按「无需求即卸」会误卸刚注入的 link。
     *  规则：无 carrier → 整次 noop（保活已注入）；有 carrier → 以 carrier 为唯一真相源。 */
    function ensurePageTitle(root) {
        var scope = root && root.querySelector ? root : document;
        var el = scope.querySelector('[data-k-page-title]');
        if (!el && scope !== document && document.querySelector) {
            el = document.querySelector('#app-main [data-k-page-title]');
        }
        if (!el) return;
        var next = (el.textContent || '').replace(/^\s+|\s+$/g, '');
        if (next && document.title !== next) document.title = next;
    }

    function ensurePageCss(root) {
        function cssPathKey(href) {
            if (!href) return '';
            try { return new URL(href, window.location.origin).pathname; }
            catch (e) { return String(href).split('?')[0]; }
        }
        /* 专页 CSS（含 SSR block page_css）；壳层常驻表不在此列，离开专页即卸 */
        var PAGE_CSS_RE = /\/css\/lulu-(novels|type|rank|user|play|detail|series|short|recommended|ai|mine|search)[^/]*\.css$/i;
        var scope = root || document;
        var box = scope.querySelector('[data-k-page-css]');
        /* 二次调用 / 硬进无片段载体：不得动 head 里已有专页 CSS */
        if (!box) return;
        var needed = Object.create(null);
        var neededPath = Object.create(null);
        var links = box.querySelectorAll('link[rel="stylesheet"][href]');
        for (var i = 0; i < links.length; i++) {
            var href = links[i].getAttribute('href');
            if (!href) continue;
            needed[href] = true;
            neededPath[cssPathKey(href)] = true;
        }
        var headLinks = document.head.querySelectorAll('link[rel="stylesheet"][href]');
        var present = Object.create(null);
        for (var j = 0; j < headLinks.length; j++) {
            var h = headLinks[j].getAttribute('href');
            if (!h) continue;
            var key = cssPathKey(h);
            var injected = headLinks[j].hasAttribute('data-k-page-css-injected');
            var isSsrPage = PAGE_CSS_RE.test(key);
            /* 有 carrier：注入链与 SSR 专页链均以 needed 为准；不在 needed 即卸 */
            var shouldRemove = (injected || isSsrPage) && !neededPath[key] && !needed[h];
            if (shouldRemove) {
                headLinks[j].parentNode.removeChild(headLinks[j]);
                continue;
            }
            present[h] = true;
            present[key] = true;
        }
        Object.keys(needed).forEach(function (href) {
            var key = cssPathKey(href);
            if (present[href] || present[key]) return;
            var link = document.createElement('link');
            link.rel = 'stylesheet';
            link.href = href;
            link.setAttribute('data-k-page-css-injected', '1');
            document.head.appendChild(link);
        });
        /* 读完即删载体，避免 #app-main 内 hidden 节点堆积；同次 afterSwap 再调则走上方 noop */
        var carriers = scope.querySelectorAll('[data-k-page-css]');
        for (var c = 0; c < carriers.length; c++) {
            if (carriers[c] && carriers[c].parentNode) carriers[c].parentNode.removeChild(carriers[c]);
        }
    }

    function syncShellLayout(root) {
        var marker = (root || document).querySelector('[data-k-shell-layout]');
        if (!marker) {
            var main0 = document.getElementById('app-main');
            if (main0) marker = main0.querySelector('[data-k-shell-layout]');
        }
        if (!marker) {
            // 历史回退可能拿到未带载体的旧缓存：个人中心 / 搜索页仍须藏掉常驻频道条
            var main1 = document.getElementById('app-main');
            if (main1 && main1.querySelector('.mine-shell-header, .lulu-search')) {
                document.documentElement.setAttribute('data-k-hide-topnav', '1');
            }
            // 整页 SSR：壳层形态已写在 <html>，但常驻顶栏仍须按 URL 同步 art/manga 频道条高亮
            var navCh0 = document.documentElement.getAttribute('data-k-nav-channel') || 'video';
            var path0 = window.location.pathname || '';
            if (navCh0 !== 'novels' && (path0.indexOf('/art') === 0 || path0.indexOf('/manga') === 0)) {
                navCh0 = 'novels';
            }
            if (navCh0 === 'novels') syncNovelSwitchSelection();
            return;
        }
        var layout = marker.getAttribute('data-k-shell-layout') || 'standard';
        if (document.documentElement.getAttribute('data-app-shell-layout') !== layout) {
            document.documentElement.setAttribute('data-app-shell-layout', layout);
        }
        // 同一套道理：播放页这类页面在移动端不要底栏（参照的移动播放页没有底栏），
        // 而 #k-tabbar 在 #app-main 之外，只能靠这个标记同步。
        // 登录态同样在 <html> 上（侧栏在 #app-main 之外，htmx 换页不会更新它）。
        // 播放页等路由的页面缓存按游客写入，片段标记会是 guest。已有 Bearer 时
        // 不能把 html 打回游客，否则 initGuestPersona 会改写侧栏头像。
        var auth = marker.getAttribute('data-k-auth') || 'guest';
        if (auth !== 'user' && window.__kanjuBearer) auth = 'user';
        if (document.documentElement.getAttribute('data-k-auth') !== auth) {
            document.documentElement.setAttribute('data-k-auth', auth);
        }
        if (marker.getAttribute('data-k-hide-tabbar') === '1') {
            document.documentElement.setAttribute('data-k-hide-tabbar', '1');
        } else {
            document.documentElement.removeAttribute('data-k-hide-tabbar');
        }
        // 同理：下载/播放等内页 show_topnav=false；#k-topnav 在 #app-main 外，靠标记显隐
        if (marker.getAttribute('data-k-hide-topnav') === '1') {
            document.documentElement.setAttribute('data-k-hide-topnav', '1');
        } else {
            document.documentElement.removeAttribute('data-k-hide-topnav');
        }
        // 底飘在 #app-main 外常驻；沉浸页靠标记隐藏
        if (marker.getAttribute('data-k-hide-bottom-ads') === '1') {
            document.documentElement.setAttribute('data-k-hide-bottom-ads', '1');
        } else {
            document.documentElement.removeAttribute('data-k-hide-bottom-ads');
        }
        // 小说频道顶栏（#k-topnav 在 #app-main 外常驻）：片段带 data-k-nav-channel
        // 兜底：fragment 旧标记漏 manga 时，按 URL 仍走 novels，避免软跳丢 switch
        var navCh = marker.getAttribute('data-k-nav-channel') || 'video';
        var pathNow = window.location.pathname || '';
        if (navCh !== 'novels' && (pathNow.indexOf('/art') === 0 || pathNow.indexOf('/manga') === 0)) {
            navCh = 'novels';
        }
        if (document.documentElement.getAttribute('data-k-nav-channel') !== navCh) {
            document.documentElement.setAttribute('data-k-nav-channel', navCh);
        }
        syncNovelHeaderChrome(navCh);
        var urlLang = marker.getAttribute('data-k-url-lang') || '';
        if (urlLang) document.documentElement.setAttribute('data-k-url-lang', urlLang);
        else document.documentElement.removeAttribute('data-k-url-lang');
        syncBottomAdsChrome();
        ensurePageCss(root);
    }

    /** 素材里 position:fixed;bottom:0 会逃出 #bottom_ads，压住底栏——打回文档流（对齐 PB theme_ads） */
    function flattenNestedFixedAds(root) {
        if (!root) return;
        var nodes = root.querySelectorAll('*');
        for (var i = 0; i < nodes.length; i++) {
            var el = nodes[i];
            var styleAttr = el.getAttribute('style') || '';
            var isFixed = /position\s*:\s*fixed/i.test(styleAttr)
                || window.getComputedStyle(el).position === 'fixed';
            if (!isFixed) continue;
            el.style.setProperty('position', 'relative', 'important');
            el.style.setProperty('bottom', 'auto', 'important');
            el.style.setProperty('top', 'auto', 'important');
            el.style.setProperty('left', 'auto', 'important');
            el.style.setProperty('right', 'auto', 'important');
            el.style.setProperty('width', '100%', 'important');
            el.style.setProperty('max-width', '100%', 'important');
            el.style.setProperty('z-index', '1', 'important');
        }
    }

    /** 底栏可视顶边：含中央分享圆钮上凸（parent getBoundingClientRect 不含 absolute 溢出） */
    function measureTabbarChromeTop(tab) {
        var top = tab.getBoundingClientRect().top;
        var shareIcon = tab.querySelector('.k-tabbar__share .k-tabbar__icon');
        if (shareIcon) {
            var ir = shareIcon.getBoundingClientRect();
            if (ir.height > 0) top = Math.min(top, ir.top);
        }
        return top;
    }

    /** 底飘：关闭 + 抬到 #k-tabbar（含分享凸起）上方（对齐 PB theme_ads/script.js） */
    function syncBottomAdsChrome() {
        var ad = document.getElementById('bottom_ads');
        if (!ad) {
            document.documentElement.classList.remove('has-k-bottom-ads');
            document.documentElement.style.removeProperty('--k-bottom-chrome-h');
            document.documentElement.style.removeProperty('--k-bottom-ads-h');
            return;
        }
        if (document.documentElement.getAttribute('data-k-hide-bottom-ads') === '1' ||
            document.documentElement.getAttribute('data-app-shell-layout') === 'immersive') {
            ad.hidden = true;
            document.documentElement.classList.remove('has-k-bottom-ads');
            document.documentElement.style.removeProperty('--k-bottom-chrome-h');
            document.documentElement.style.removeProperty('--k-bottom-ads-h');
            return;
        }
        ad.hidden = false;
        flattenNestedFixedAds(ad);
        // 量高并封顶：勿让异常素材把 --k-bottom-ads-h 撑到半屏；下限 120 与 CSS max 对齐
        var adsMax = 120;
        try {
            var maxRaw = window.getComputedStyle(document.documentElement).getPropertyValue('--k-bottom-ads-max').trim();
            if (maxRaw) {
                var maxN = parseFloat(maxRaw);
                if (isFinite(maxN) && maxN > 0) adsMax = Math.ceil(maxN);
            }
        } catch (eMax) {}
        var adsMeasured = Math.max(
            Math.ceil(ad.offsetHeight || 0),
            Math.ceil(ad.clientHeight || 0),
            Math.ceil(ad.getBoundingClientRect().height || 0)
        );
        var adsH = Math.min(Math.max(adsMeasured, Math.min(120, adsMax)), adsMax);
        document.documentElement.classList.add('has-k-bottom-ads');
        document.documentElement.style.setProperty('--k-bottom-ads-h', adsH + 'px');
        var tab = document.getElementById('k-tabbar');
        var h = 0;
        if (tab && !document.documentElement.hasAttribute('data-k-hide-tabbar')) {
            var cs = window.getComputedStyle(tab);
            if (cs.display !== 'none' && cs.visibility !== 'hidden') {
                var rect = tab.getBoundingClientRect();
                /* 宽屏右侧竖条不占底，底飘高度不计导航条 */
                var bottomDocked = rect.height > 0 && rect.width > 120 && (window.innerHeight - rect.bottom) < 24;
                if (bottomDocked) {
                    var top = measureTabbarChromeTop(tab);
                    // +8px 与分享圆钮留缝，避免 z-index 更高的底飘切到圆钮上缘
                    h = Math.ceil(window.innerHeight - top) + 8;
                }
            }
        }
        if (h > 0) {
            document.documentElement.style.setProperty('--k-bottom-chrome-h', h + 'px');
            ad.style.bottom = h + 'px';
        } else {
            // hide_tabbar 子页：无底栏 chrome，但底浮仍在，必须保留 --k-bottom-ads-h 做内容留白
            document.documentElement.style.removeProperty('--k-bottom-chrome-h');
            ad.style.removeProperty('bottom');
        }
    }

    function initBottomAds() {
        // resize 全局只绑一次：首屏无底飘、稍后注入时仍能 sync
        if (!document.documentElement.getAttribute('data-k-bottom-ads-resize')) {
            document.documentElement.setAttribute('data-k-bottom-ads-resize', '1');
            window.addEventListener('resize', syncBottomAdsChrome);
        }
        var ad = document.getElementById('bottom_ads');
        syncBottomAdsChrome();
        // 软跳后底飘素材/高度可能晚一拍，再量一次
        if (typeof requestAnimationFrame === 'function') {
            requestAnimationFrame(function () {
                requestAnimationFrame(syncBottomAdsChrome);
            });
        } else {
            setTimeout(syncBottomAdsChrome, 50);
        }
        if (!ad || ad.getAttribute('data-k-bound')) return;
        ad.setAttribute('data-k-bound', '1');
        var closeBtn = ad.querySelector('[data-k-bottom-ads-close]');
        if (closeBtn) {
            closeBtn.addEventListener('click', function (e) {
                e.preventDefault();
                ad.remove();
                document.documentElement.classList.remove('has-k-bottom-ads');
                document.documentElement.style.removeProperty('--k-bottom-chrome-h');
                document.documentElement.style.removeProperty('--k-bottom-ads-h');
            });
        }
        // 图片/异步素材撑高后再抬一次
        var imgs = ad.querySelectorAll('img');
        for (var i = 0; i < imgs.length; i++) {
            if (!imgs[i].complete) imgs[i].addEventListener('load', syncBottomAdsChrome, { once: true });
        }
        if (typeof ResizeObserver !== 'undefined') {
            try {
                var ro = new ResizeObserver(function () { syncBottomAdsChrome(); });
                ro.observe(ad);
            } catch (e) {}
        }
    }

    /** 幂等：主题自己的 DOM 初始化集中在这里，换入新片段后重跑 */

    /** AI 搜索结果卡：details「点击收起」文案切换 + chips 本地过滤/排序（对照 mirror） */
    function initAisResults(root) {
        var scope = root || document;
        var cards = scope.querySelectorAll('[data-k-ais-card]:not([data-k-ais-bound])');
        for (var i = 0; i < cards.length; i++) {
            (function (card) {
                card.setAttribute('data-k-ais-bound', '1');
                var toggle = card.querySelector('[data-k-ais-collapse-label]');
                function syncLabel() {
                    if (!toggle) return;
                    var open = card.open !== false && card.hasAttribute('open');
                    // details.open is boolean
                    open = !!card.open;
                    toggle.textContent = open
                        ? (toggle.getAttribute('data-k-label-collapse') || '点击收起')
                        : (toggle.getAttribute('data-k-label-expand') || '点击展开');
                }
                card.addEventListener('toggle', syncLabel);
                syncLabel();

                var nav = card.querySelector('[data-k-ais-filters]');
                var rowsHost = card.querySelector('[data-k-ais-rows]');
                var subLabel = card.querySelector('[data-k-ais-sub-label]');
                var subCount = card.querySelector('[data-k-ais-sub-count]');
                if (!nav || !rowsHost) return;

                var rowNodes = Array.prototype.slice.call(rowsHost.querySelectorAll('.k-ais__row'));
                // 记住推荐序
                rowNodes.forEach(function (row, idx) {
                    if (!row.hasAttribute('data-k-ord')) row.setAttribute('data-k-ord', String(idx));
                });

                function applyFilter(key) {
                    var visible = [];
                    rowNodes.forEach(function (row) {
                        var root = row.getAttribute('data-k-type-root') || '';
                        var show = true;
                        if (key === 'all' || key === 'recommended' || key === 'new' || key === 'latest') {
                            show = true;
                        } else if (key.indexOf('kind:') === 0) {
                            show = root === key.slice(5);
                        } else {
                            // 电影 / 电视剧 / 综艺
                            show = root === key;
                        }
                        row.hidden = !show;
                        if (show) visible.push(row);
                    });

                    if (key === 'new' || key === 'latest') {
                        visible.sort(function (a, b) {
                            var ya = parseInt(a.getAttribute('data-k-year') || '0', 10) || 0;
                            var yb = parseInt(b.getAttribute('data-k-year') || '0', 10) || 0;
                            if (yb !== ya) return yb - ya;
                            var ua = a.getAttribute('data-k-updated') || '';
                            var ub = b.getAttribute('data-k-updated') || '';
                            if (ub !== ua) return ub > ua ? 1 : (ub < ua ? -1 : 0);
                            return (parseInt(a.getAttribute('data-k-ord') || '0', 10) || 0)
                                - (parseInt(b.getAttribute('data-k-ord') || '0', 10) || 0);
                        });
                    } else {
                        visible.sort(function (a, b) {
                            return (parseInt(a.getAttribute('data-k-ord') || '0', 10) || 0)
                                - (parseInt(b.getAttribute('data-k-ord') || '0', 10) || 0);
                        });
                    }
                    visible.forEach(function (row) { rowsHost.appendChild(row); });

                    var labelMap = { all: '推荐', recommended: '推荐', new: '最新', latest: '最新' };
                    var label = labelMap[key] || key.replace(/^kind:/, '');
                    if (subLabel) subLabel.textContent = label;
                    if (subCount) subCount.textContent = '已整理 ' + visible.length + ' 个相关版本';
                }

                nav.addEventListener('click', function (e) {
                    var btn = e.target.closest && e.target.closest('[data-k-ais-filter]');
                    if (!btn || !nav.contains(btn)) return;
                    e.preventDefault();
                    e.stopPropagation();
                    var key = btn.getAttribute('data-k-ais-filter') || 'all';
                    var btns = nav.querySelectorAll('[data-k-ais-filter]');
                    for (var b = 0; b < btns.length; b++) {
                        if (btns[b] === btn) {
                            btns[b].setAttribute('aria-current', 'true');
                            btns[b].classList.add('is-active');
                        } else {
                            btns[b].removeAttribute('aria-current');
                            btns[b].classList.remove('is-active');
                        }
                    }
                    applyFilter(key);
                });
            })(cards[i]);
        }
    }

    function initTheme(root) {
        /* 软跳 / 历史恢复后按会话缓存重贴主题，避免专页残留或 DOM 类不同步 */
        restoreSiteThemeFromSession();
        syncNavHighlight();
        syncShellLayout(root);
        initRailDrawer(root);
        initReload(root);
        initSafeBack(root);
        initEpsExpand(root);
        initInfoPanel(root);
        initHistClear(root);
        initAddress(root);
        initPrepare(root);
        initFavsFilter(root);
        initSessFilter(root);
        initDynamicsSessions(root);
        initInvite(root);
        initToggles(root);
        initLocalPlaylistConfirm(root);
        initThemeToggle(root);
        initSettingsPanel(root);
        initRailCollapse(root);
        initRailTabs(root);
        initSectionArrows(root);
        initLogin(root);
        initEditProfile(root);
        initLogoutClear(root);
        initCal(root);
        if (typeof window.kanjuInitCalendar === 'function') window.kanjuInitCalendar(root);
        initGuestPersona(root);
        initRailData();
        initPlaylistFavMeta();
        initContinueWatching(root);
        initAgeGate(root);
        initMidnight(root);
        initMidnightEntryTabReset();
        initRailActions(root);
        initComposerMenu(root);
        initAiChatWdLinks(root);
        initComposerQuota(root);
        initRailQuota(root);
        initSuggestChips(root);
        initSearchHub(root);
        initSearchRateGuard(root);
        initShareExtras(root);
        initHomeReveal(root);
        initPager(root);
        initFilters(root);
        initInfiniteScroll(root);
        initPlMore(root);
        initEpsTab(root);
        /* cast off */ initAdFlip(root); initQuickMenu(root);
        initBottomAds();
        initTalkFeedbackPanels(root);
        initTalkComments(root);
        initTabs(root);
        initChansStream(root);
        initAisResults(root);

        // 报错可读性：图片加载失败时标记出来，便于排查（不改变版式）
        var imgs = (root || document).querySelectorAll('img:not([data-k-bound])');
        for (var i = 0; i < imgs.length; i++) {
            var img = imgs[i];
            img.setAttribute('data-k-bound', '1');
            img.addEventListener('error', function () {
                this.setAttribute('data-k-img-error', '1');
            });
        }
    }

    /** 埋点（裁定：boost 跳转需在 afterSwap 上报；这里只做主题侧钩子，不引第三方 SDK） */
    function trackPageView(url) {
        // 站点自身的埋点由平台脚本负责；主题侧只派发一个事件，便于对接
        try {
            window.dispatchEvent(new CustomEvent('kanju:pageview', {
                detail: { url: url || window.location.href, at: Date.now() }
            }));
        } catch (e) { /* 老浏览器忽略 */ }
    }

    /** 收藏回家地址提醒：域名由脚本填（取当前访问域名，永远正确），复制走剪贴板。
        首页自动弹一次（sessionStorage 记标记，不反复打扰）；左栏琥珀条点击也能再打开。 */
    /** 复制时用完整 origin（可点开），显示时用裸域名（参照展示的是 kanju4.com 这种） */
    function addressOrigin() { return window.location.origin; }
    function addressHost() { return window.location.hostname; }

    function copyAddress() {
        var text = addressOrigin();
        var done = function () { window.alert(window.__kanjuT('addr_copied')); };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(done, function () { window.prompt('复制地址', text); });
        } else {
            window.prompt('复制地址', text);
        }
    }

    function initAddress(root) {
        var scope = root || document;
        var host = scope.querySelector('[data-k-addr-host]');
        if (host && !host.hasAttribute('data-k-bound')) {
            host.setAttribute('data-k-bound', '1');
            host.textContent = addressHost();
        }
        var btns = scope.querySelectorAll('[data-k-copy-addr]:not([data-k-bound])');
        for (var i = 0; i < btns.length; i++) {
            btns[i].setAttribute('data-k-bound', '1');
            btns[i].addEventListener('click', copyAddress);
        }
    }


    /** /playlists/share-code 等页：模板声明 data-k-auto-ov → 入页自动打开对应弹层 */
    function maybeOpenAutoOverlay() {
        var host = document.querySelector('[data-k-auto-ov]');
        if (!host) return;
        var name = host.getAttribute('data-k-auto-ov');
        if (!name) return;
        if (!window.kanjuOverlay || typeof window.kanjuOverlay.open !== 'function') return;
        // 已开则跳过；延迟一帧让 overlay.js / 布局先落定
        if (window.kanjuOverlay.isOpen && window.kanjuOverlay.isOpen()) return;
        setTimeout(function () {
            if (window.kanjuOverlay && !window.kanjuOverlay.isOpen()) {
                window.kanjuOverlay.open(name);
            }
        }, 40);
    }

    /** 会员页回跳：只认站内 /user/*，避免 open redirect。 */
    function safeAuthReturnUrl() {
        function ok(path) {
            path = String(path || '').split('?')[0].split('#')[0];
            if (!path || path.charAt(0) !== '/' || path.indexOf('//') !== -1) return '';
            if (path.indexOf('/user/') !== 0) return '';
            if (/^\/user\/(login|reg|logout|ajax_login)(\/|$)/.test(path)) return '';
            return path;
        }
        try {
            var q = new URLSearchParams(window.location.search || '');
            var fromQ = ok(q.get('redirect') || '');
            if (fromQ) return fromQ;
        } catch (e0) { /* ignore */ }
        try {
            var fromS = ok(sessionStorage.getItem('__kanjuAuthNext') || '');
            if (fromS) {
                sessionStorage.removeItem('__kanjuAuthNext');
                return fromS;
            }
        } catch (e1) { /* ignore */ }
        return '/user/index';
    }

    /** 点会员链时记下目标：Bearer 在本地、页面 Cookie 缺/过期时门闸可回跳。 */
    function rememberAuthNextFromClick(ev) {
        var t = ev.target;
        if (!t || !t.closest) return;
        var a = t.closest('a[href]');
        if (!a) return;
        var href = a.getAttribute('href') || '';
        if (href.charAt(0) !== '/') return;
        var path = href.split('?')[0].split('#')[0];
        if (path.indexOf('/user/') !== 0) return;
        if (/^\/user\/(login|reg|logout|ajax_login)(\/|$)/.test(path)) return;
        try { sessionStorage.setItem('__kanjuAuthNext', path); } catch (e) { /* ignore */ }
    }

    /**
     * 壳层已有 Bearer（localStorage / mac_user_token），但整页进了 /user/login 闸门：
     * 常见于页面 Cookie 过期、共享页缓存游客 SSR、htmx 跟随 302 换入闸门后
     * syncShellLayout 仍把 data-k-auth 标成 user——旧逻辑会直接 return，卡在「打开登录」。
     */
    function recoverAuthGateWithToken(tok, mode) {
        if (window.__kanjuAuthGateRecovering) return;
        window.__kanjuAuthGateRecovering = true;
        window.__kanjuBearer = tok;
        setMacUserToken(tok, 30 * 86400);
        var next = safeAuthReturnUrl();
        fetchMeAndApplyAuth().then(function () {
            try { sessionStorage.removeItem('__kanjuAuthNext'); } catch (e) { /* ignore */ }
            window.location.replace(next);
        }).catch(function (err) {
            window.__kanjuAuthGateRecovering = false;
            // 仅 401 才当游客并清 token；临时故障保留 token，只弹登录层兜底
            if (isAuthRejected(err)) {
                setMacUserToken('', 0);
                window.__kanjuBearer = '';
                document.documentElement.setAttribute('data-k-auth', 'guest');
            }
            if (!window.kanjuOverlay || typeof window.kanjuOverlay.open !== 'function') return;
            openLoginOverlay(mode === 'register' ? 'register' : 'login');
        });
    }

    /** /user/login|/user/reg 闸门：留在 kanju 壳内自动打开登录弹层（注册直链切 register tab）。
        关闭弹层且仍为游客时回首页，避免只剩空闸门页。不覆盖 overlays 表单。 */
    function maybeOpenAuthGate() {
        var gate = document.querySelector('[data-k-auth-gate]');
        if (!gate) return;
        var mode = gate.getAttribute('data-k-auth-gate');
        if (mode !== 'login' && mode !== 'register') return;

        var tok = window.__kanjuBearer || getMacUserToken();
        if (tok) {
            recoverAuthGateWithToken(tok, mode);
            return;
        }

        if (!window.kanjuOverlay || typeof window.kanjuOverlay.open !== 'function') return;
        if (window.kanjuOverlay.isOpen && window.kanjuOverlay.isOpen()) return;

        var seenOpen = false;
        var obs = new MutationObserver(function () {
            var open = document.body.getAttribute('data-k-ov-open');
            if (open === 'login') { seenOpen = true; return; }
            if (!seenOpen) return;
            obs.disconnect();
            if (document.documentElement.getAttribute('data-k-auth') === 'user' || window.__kanjuBearer || getMacUserToken()) return;
            var path = window.location.pathname || '';
            if (path.indexOf('/user/login') === 0 || path.indexOf('/user/reg') === 0 || path.indexOf('/user/ajax_login') === 0) {
                window.location.replace('/');
            }
        });
        obs.observe(document.body, { attributes: true, attributeFilter: ['data-k-ov-open'] });

        setTimeout(function () {
            if (!window.kanjuOverlay || window.kanjuOverlay.isOpen()) return;
            if (window.__kanjuBearer || getMacUserToken()) {
                recoverAuthGateWithToken(window.__kanjuBearer || getMacUserToken(), mode);
                return;
            }
            openLoginOverlay(mode);
        }, 40);
    }

    /** 只收「收藏本站地址」提醒，不动其它合法弹层（收藏/登录/广告等）。
        程序化关闭必须 skipHistory，避免 soft-nav 过程中 history.back 冲掉目的页。 */
    function dismissAddressReminderIfOpen() {
        var ov = window.kanjuOverlay;
        var openName = '';
        if (ov && typeof ov.isOpen === 'function') {
            try { openName = ov.isOpen() || ''; } catch (e0) { openName = ''; }
        }
        if (openName === 'address' && ov && typeof ov.close === 'function') {
            try { ov.close({ skipHistory: true }); } catch (e1) { /* ignore */ }
        }
        var el = document.getElementById('k-ov-address') || document.querySelector('[data-k-ov="address"]');
        if (el && !el.hidden) el.hidden = true;
        if (document.body.getAttribute('data-k-ov-open') === 'address') {
            document.body.removeAttribute('data-k-ov-open');
        }
    }

    function kIsHomePath(path) {
        path = String(path || '').split('?')[0].split('#')[0];
        return path === '/';
    }

    /** 首页且本会话没弹过 → 打开提醒。pathOpt 供 afterSwap 使用（此时 location 可能尚未换成目的路径）。 */
    function maybeShowAddressReminder(pathOpt) {
        // 源站首页没有此弹层，已按需求关闭，不再自动打开。
        return;
        var path = pathOpt != null ? pathOpt : (window.location.pathname || '');
        if (!kIsHomePath(path)) return;
        // **只在登录态弹**：参照的普通 home 基线里没有这个弹层，只有登录态 home 才有
        // （实测教训：一开始写成"所有访客都弹"，home 由 6.07% 恶化到 19.81%、
        //  home-mobile 由 11.10% 恶化到 25.09%）。
        if (document.documentElement.getAttribute('data-k-auth') !== 'user') return;
        try {
            if (window.sessionStorage.getItem('__kanjuAddrShown') === '1') return;
            window.sessionStorage.setItem('__kanjuAddrShown', '1');
        } catch (e) { /* 隐私模式忽略 */ }
        // 走弹层系统（overlay.js 暴露了 window.kanjuOverlay）：它管历史标记、Esc、
        // 遮罩关闭 —— 自己置 hidden 会绕开那套状态，导致关不掉或残留标记。
        if (window.kanjuOverlay && typeof window.kanjuOverlay.open === 'function') {
            window.kanjuOverlay.open('address');
        }
    }

    /** 游客 AI 会话：与插件 API 对齐的 X-Client-Id（见 kanju-backend-apis §2.1）。 */
    function kanjuClientId() {
        var k = 'kanju_client_id';
        function syncCookie(id) {
            try {
                document.cookie = k + '=' + encodeURIComponent(id) + '; path=/; max-age=31536000; SameSite=Lax';
            } catch (e) { /* ignore */ }
        }
        try {
            var v = localStorage.getItem(k);
            if (v && /^[A-Za-z0-9_-]{8,36}$/.test(v)) {
                syncCookie(v);
                return v;
            }
            v = 'k' + Math.random().toString(36).slice(2, 10) + Date.now().toString(36).slice(-4);
            localStorage.setItem(k, v);
            syncCookie(v);
            return v;
        } catch (e) {
            return 'kguest' + String(Math.random()).slice(2, 12);
        }
    }
    window.kanjuClientId = kanjuClientId;

    /** 左栏列表对接：历史/收藏/AI 会话均走 API；失败静默保留空态。 */

    /** 游客昵称：对齐源站 app-side-menu-host
     *  localStorage key `movie-search:guest-nickname`
     *  格式：adj(2字) + noun + 4位数字，如 山岚小星星0291
     *  仅游客；登录态不动。头像用昵称首字 + 色相哈希（无精灵图资源时的等价呈现）。 */
    function initGuestPersona(root) {
        if (window.__kanjuBearer) return;
        if (document.documentElement.getAttribute('data-k-auth') === 'user') return;
        var KEY = 'movie-search:guest-nickname';
        var ADJ = ["清风","星河","晨光","山岚","松影","海盐","月白","青柠","暖阳","雨声","晚霞","银杏","飞鸟","远山","溪流","云朵","春风","夏雨","秋叶","冬雪","晴空","微风","朝露","暮色","星光","月影","云海","花火","青山","绿野","蓝鲸","白露","小满","谷雨","惊蛰","初晴","半夏","清欢","安然","悠然","自在","从容","宁静","明朗","温柔","热忱","元气","幸运","开心","美好","轻盈","闪耀","灿烂","明月","繁星","清晨","日暮","长空","林间","湖畔","原野","南风","北辰","新雨"];
        var NOUN = ["旅人","观众","影迷","听风者","拾光者","漫游者","追光者","行者","来客","云雀","星尘","木棉","青鸟","萤火","海鸥","纸鸢","看客","剧迷","观影者","收藏家","故事家","旅行者","探索者","追剧人","放映员","梦想家","小太阳","小星星","蒲公英","向日葵","满天星","四叶草","风铃","海棠","茉莉","桂花","松果","小鹿","小熊","企鹅","海豚","鲸鱼","山雀","燕子","雨燕","白鸽","锦鲤","灯塔","帆船","岛屿","森林","橘猫","白兔","星球","月亮","云舟","书签","胶片","银幕","剧场","片场","时光","光影","故事"];
        function randBytes(n) {
            var a = new Uint8Array(n);
            if (window.crypto && window.crypto.getRandomValues) window.crypto.getRandomValues(a);
            else for (var i = 0; i < n; i++) a[i] = Math.floor(Math.random() * 256);
            return a;
        }
        function genName() {
            var s = randBytes(4);
            var a = ADJ[s[0] % ADJ.length];
            var b = NOUN[s[1] % NOUN.length];
            var num = (((s[2] << 8) | s[3]) % 10000).toString().padStart(4, '0');
            return a + b + num;
        }
        function valid(n) {
            n = (n || '').trim();
            if (!n || n.length < 2 || n.length > 32) return '';
            if (/^(看剧AI|AI Movie)/.test(n)) return '';
            return n;
        }
        var nick = '';
        try { nick = valid(window.localStorage.getItem(KEY)); } catch (e) {}
        if (!nick) {
            nick = genName();
            try { window.localStorage.setItem(KEY, nick); } catch (e) {}
        }
        var scope = root || document;
        var names = scope.querySelectorAll('[data-k-name]');
        for (var i = 0; i < names.length; i++) {
            // 仅替换仍是默认「游客账号」或空的节点，避免覆盖登录态残留
            var cur = (names[i].textContent || '').trim();
            if (!cur || cur === '游客账号' || cur === 'Guest' || names[i].getAttribute('data-k-guest-nick') === '1') {
                names[i].textContent = nick;
                names[i].setAttribute('data-k-guest-nick', '1');
            }
        }
        var avatars = scope.querySelectorAll('[data-k-avatar]');
        var hue = 0;
        for (var j = 0; j < nick.length; j++) hue = (hue * 33 + nick.charCodeAt(j)) % 360;
        for (var k = 0; k < avatars.length; k++) {
            var av = avatars[k];
            if (av.getAttribute('data-k-guest-av') === '1' || av.getAttribute('data-k-user-av') === '1') continue;
            av.setAttribute('data-k-guest-av', '1');
            av.setAttribute('aria-label', nick);
            av.style.background = 'linear-gradient(135deg, hsl(' + hue + ' 55% 42%), hsl(' + ((hue + 40) % 360) + ' 50% 28%))';
            av.style.borderColor = 'hsla(' + hue + ' 50% 60% / 45%)';
            av.style.color = '#e8fffb';
            av.textContent = nick.charAt(0);
        }
    }

    function initRailData() {
        var bearer = ensureBearer();
        var isUser = document.documentElement.getAttribute('data-k-auth') === 'user';

        var nameCache = {};
        try { nameCache = JSON.parse(window.sessionStorage.getItem('__kanjuVodNames') || '{}'); } catch (e) {}

        function esc(t) { var d = document.createElement('span'); d.textContent = t == null ? '' : String(t); return d.innerHTML; }
        function fmtTime(iso) {
            var m = /^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2})/.exec(iso || '');
            return m ? m[2] + '-' + m[3] + ' ' + m[4] + ':' + m[5] : '';
        }
        function fmtDuration(sec) {
            var n = Math.max(0, parseInt(sec, 10) || 0);
            var m = Math.floor(n / 60);
            var s = n % 60;
            return m + ':' + (s < 10 ? '0' : '') + s;
        }
        function railPlayMeta(it, pct) {
            var parts = [];
            var nid = it.nid > 0 ? it.nid : 0;
            // 单集/电影不硬塞「第1集」（对齐 PB / 继续观看）
            if (nid > 1) {
                parts.push(window.__kanjuLabel
                    ? window.__kanjuLabel('rail_ep_n', '第{n}集').replace('{n}', String(nid))
                    : ('第' + nid + '集'));
            }
            if (it.position > 0) parts.push(fmtDuration(it.position));
            if (pct > 0) parts.push(pct + '%');
            return parts.length ? parts.join(' · ') : fmtTime(it.created_at);
        }
        function vodName(rid) {
            if (nameCache[rid]) return Promise.resolve(nameCache[rid]);
            return fetch('/api/vods/' + encodeURIComponent(rid))
                .then(function (r) { return r.json(); })
                .then(function (j) {
                    var d = j && j.data ? j.data : {};
                    var v = { name: d.name || d.name_fallback || ('#' + rid), pic: d.pic || d.pic_thumb || '' };
                    nameCache[rid] = v;
                    try { window.sessionStorage.setItem('__kanjuVodNames', JSON.stringify(nameCache)); } catch (e) {}
                    return v;
                }).catch(function () { return { name: '#' + rid, pic: '' }; });
        }

        function fillList(type, holderSel, countSel) {
            var holder = document.querySelector(holderSel);
            var countEl = document.querySelector(countSel);
            if (!holder && !countEl) return;
            fetch('/api/user/records?type=' + type, {
                headers: { 'Authorization': 'Bearer ' + bearer }, credentials: 'same-origin'
            }).then(function (r) { return r.json(); }).then(function (j) {
                var d = j && j.data ? j.data : {};
                var pag = d.pagination || {};
                var rawItems = d.items || [];
                // 播放历史按 mid:rid 合并（同继续观看 /user/plays），避免同片多线路拆成多行
                if (String(type) === '4') {
                    var seenRid = {};
                    rawItems = rawItems.filter(function (it) {
                        if (!it || !it.rid) return false;
                        var k = (parseInt(it.mid, 10) || 1) + ':' + it.rid;
                        if (seenRid[k]) return false;
                        seenRid[k] = 1;
                        return true;
                    });
                }
                var total = typeof pag.total === 'number' ? pag.total
                    : (typeof d.total === 'number' ? d.total : rawItems.length);
                if (countEl) countEl.textContent = String(total);
                var items = rawItems.slice(0, 3);
                if (!holder) return;
                if (!items.length) {
                    var emptyKey = type === '2' ? 'rail_empty_favs' : 'rail_empty_hist';
                    var emptyFb = type === '2' ? '暂无收藏' : '暂无播放历史';
                    var emptyTxt = window.__kanjuLabel
                        ? window.__kanjuLabel(emptyKey, emptyFb)
                        : emptyFb;
                    holder.className = 'k-rail-list';
                    holder.innerHTML = '<div class="k-rail-empty"><i class="k-rail-empty__bar" aria-hidden="true"></i><p>'
                        + emptyTxt + '</p></div>';
                    return;
                }
                Promise.all(items.map(function (it) { return vodName(it.rid).then(function (v) { return { it: it, v: v }; }); }))
                .then(function (rows) {
                    var html = rows.map(function (row) {
                        var it = row.it, v = row.v;
                        var pct = it.duration > 0 ? it.percent : 0;
                        var sid = it.sid > 0 ? it.sid : 1;
                        var nid = it.nid > 0 ? it.nid : 1;
                        var meta = type === '4' ? railPlayMeta(it, pct) : fmtTime(it.created_at);
                        return '<a class="k-rail-row" href="' + kanjuContentPath('/play/' + it.rid + '/' + sid + '/' + nid) + '">'
                            + (v.pic ? '<img class="k-rail-row__pic k-rail-row__pic--vert" src="' + esc(v.pic) + '" alt="" loading="lazy">' : '')
                            + '<span class="k-rail-row__text"><strong>' + esc(v.name) + '</strong>'
                            + '<em>' + esc(meta) + '</em></span></a>';
                    }).join('');
                    holder.className = 'k-rail-list';
                    holder.innerHTML = html;
                });
            }).catch(function () { /* 静默保留空态 */ });
        }

        function fillSessions() {
            var countEl = document.querySelector('[data-k-count-sessions]');
            if (!countEl) return;
            // ：会话不落库（AI 关闭或 responses_enabled 关闭）时不拉 /api/ai/threads
            if (document.documentElement.getAttribute('data-k-ai-sess') === '0') return;
            if (isUser && !bearer) return;
            var headers = { 'Accept': 'application/json', 'X-Client-Id': kanjuClientId() };
            if (bearer) headers.Authorization = 'Bearer ' + bearer;
            fetch('/api/ai/threads', {
                headers: headers,
                credentials: 'same-origin'
            }).then(function (r) { return r.json(); }).then(function (j) {
                if (!j || j.status !== 'ok') return;
                var list = (j.data && j.data.items) || [];
                countEl.textContent = String(list.length);
            }).catch(function () { /* 保留 0 */ });
        }

        if (!document.body.hasAttribute('data-k-raildata')) {
            document.body.setAttribute('data-k-raildata', '1');
            if (isUser && bearer) {
                fillList('4', '[data-k-history]', '[data-k-count-history]');
                fillList('2', '[data-k-favs]', '[data-k-count-favs]');
                initNotifyUnread();
            }
            fillSessions();
        }
    }

    /** G17：登录态拉未读数，点亮侧栏铃铛 data-k-dot */
    function initNotifyUnread() {
        var bearer = ensureBearer();
        if (!bearer) return;
        fetch('/api/notifications/unread-count', {
            headers: { 'Accept': 'application/json', 'Authorization': 'Bearer ' + bearer },
            credentials: 'same-origin'
        }).then(function (r) { return r.json(); }).then(function (j) {
            var n = (j && j.data && typeof j.data.unread === 'number') ? j.data.unread : 0;
            document.querySelectorAll('[data-k-action="notify"]').forEach(function (el) {
                if (n > 0) el.setAttribute('data-k-dot', '1');
                else el.removeAttribute('data-k-dot');
                el.setAttribute('data-k-notify-unread', String(n));
            });
        }).catch(function () { /* 静默 */ });
    }

    var notifyPanelLoaded = false;

    function notifyPreviewText(raw, maxLen) {
        var s = String(raw || '').replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim();
        if (!s) return '';
        var n = maxLen || 120;
        if (s.length <= n) return s;
        return s.slice(0, n) + '…';
    }

    function notifyRowIsNavigable(row) {
        if (row.kind !== 'notification') {
            var ah = String(row.href || '').trim();
            return ah !== '' && ah !== '/user/notify';
        }
        var tp = String(row.type || '').trim();
        if (tp === 'trade.order' || tp === 'trade.vip') return false;
        var href = String(row.href || '').trim();
        if (!href) return false;
        if (/\/user\/mall-orders(?:[?#]|$)/i.test(href)) return false;
        return true;
    }

    function notifyRowHtml(row) {
        var cls = row.unread ? ' k-notify-row--unread' : '';
        var preview = notifyPreviewText(row.body, 120);
        var title = notifyPreviewText(row.title, 80) || window.__kanjuT('notify_untitled');
        var inner = '<strong>' + String(title).replace(/</g, '&lt;') + '</strong>'
            + (preview ? '<span class="k-notify-row__body">' + String(preview).replace(/</g, '&lt;') + '</span>' : '');
        if (notifyRowIsNavigable(row)) {
            return '<a class="k-notify-row' + cls + '" href="' + String(row.href).replace(/"/g, '&quot;') + '">' + inner + '</a>';
        }
        return '<div class="k-notify-row' + cls + '" role="listitem">' + inner + '</div>';
    }

    function setNotifyPanelEmpty(panel, isEmpty) {
        if (!panel) return;
        var list = panel.querySelector('[data-k-notify-list]');
        var empty = panel.querySelector('[data-k-notify-empty]');
        if (list) list.hidden = !!isEmpty;
        if (empty) empty.hidden = !isEmpty;
    }

    function openNotifyPanel() {
        if (!ensureBearer()) {
            if (typeof openLoginOverlay === 'function') openLoginOverlay('login');
            else if (window.kanjuOverlay) window.kanjuOverlay.open('login');
            return;
        }
        if (window.kanjuOverlay) window.kanjuOverlay.open('notify');
        loadNotifyPanel();
    }

    function loadNotifyPanel() {
        var panel = document.querySelector('[data-k-ov="notify"]');
        if (!panel) return;
        var list = panel.querySelector('[data-k-notify-list]');
        var empty = panel.querySelector('[data-k-notify-empty]');
        var bearer = ensureBearer();
        if (!bearer) return;
        if (notifyPanelLoaded && list && list.children.length) {
            setNotifyPanelEmpty(panel, false);
            return;
        }
        if (list) list.innerHTML = '';
        setNotifyPanelEmpty(panel, true);
        var headers = { Accept: 'application/json', Authorization: 'Bearer ' + bearer };
        Promise.all([
            fetch('/api/plugins/kanjutheme/announcements/manifest', { credentials: 'same-origin', headers: { Accept: 'application/json' } }).then(function (r) { return r.json(); }).catch(function () { return null; }),
            fetch('/api/notifications?page=1&per_page=15', { credentials: 'same-origin', headers: headers }).then(function (r) { return r.json(); }).catch(function () { return null; })
        ]).then(function (res) {
            var manifest = res[0];
            var notes = res[1];
            var rows = [];
            var ann = (manifest && manifest.data && manifest.data.items) || [];
            for (var a = 0; a < ann.length; a++) {
                var ai = ann[a];
                rows.push({
                    title: ai.title || ai.name || window.__kanjuT('notify_untitled'),
                    body: ai.summary || ai.body || '',
                    href: ai.url || ai.link || '/user/notify',
                    unread: true,
                    kind: 'announcement'
                });
            }
            var items = (notes && notes.data && notes.data.items) || (notes && notes.data) || [];
            if (Array.isArray(items)) {
                for (var i = 0; i < items.length; i++) {
                    var it = items[i];
                    rows.push({
                        title: it.title || it.subject || window.__kanjuT('notify_untitled'),
                        body: it.summary || it.content || it.body || '',
                        href: it.link || it.url || '/user/notify',
                        unread: !it.read_at && it.is_read !== true,
                        kind: 'notification',
                        type: it.type || '',
                        id: it.id
                    });
                }
            }
            if (!list) return;
            if (!rows.length) {
                setNotifyPanelEmpty(panel, true);
                return;
            }
            setNotifyPanelEmpty(panel, false);
            list.innerHTML = rows.slice(0, 20).map(notifyRowHtml).join('');
            notifyPanelLoaded = true;
            initNotifyUnread();
        });
    }

    /** 强制重拉侧栏历史/收藏（收藏写入后调用）。 */
    function refreshRailData() {
        document.body.removeAttribute('data-k-raildata');
        initRailData();
    }
    window.kanjuRefreshRail = refreshRailData;

    /** 片单页「我的收藏」卡：计数与 API type=2 对齐。 */
    function initPlaylistFavMeta() {
        var countEl = document.querySelector('[data-k-pl-fav-count]');
        if (!countEl) return;
        var bearer = ensureBearer();
        if (!bearer) return;
        fetch('/api/user/records?type=2&per_page=1', {
            headers: { 'Accept': 'application/json', 'Authorization': 'Bearer ' + bearer },
            credentials: 'same-origin'
        }).then(function (r) { return r.json(); }).then(function (j) {
            var pag = (j && j.data && j.data.pagination) ? j.data.pagination : {};
            if (typeof pag.total === 'number') countEl.textContent = String(pag.total);
        }).catch(function () {});
    }

    /** 首页「继续观看」：对照源站 movie-resume。
        GET /api/user/records?type=4&hide_finished=1；按 rid 补查片名/封面。
        无条目时保持 data-k-resume-sec[hidden]（不造假进度）。 */
    function initContinueWatching(root) {
        var scope = root || document;
        var sec = scope.querySelector('[data-k-resume-sec]');
        if (!sec) return;
        var bearer = window.__kanjuBearer;
        if (!bearer) {
            try {
                var tok = (typeof getMacUserToken === 'function') ? getMacUserToken() : '';
                if (tok) { window.__kanjuBearer = tok; bearer = tok; }
            } catch (e) {}
        }
        if (!bearer) {
            /* 游客：保持 hidden，不造假进度 */
            sec.hidden = true;
            return;
        }
        if (sec.getAttribute('data-k-resume-loading') === '1') return;
        sec.setAttribute('data-k-resume-loading', '1');

        var nameCache = {};
        try { nameCache = JSON.parse(window.sessionStorage.getItem('__kanjuVodNames') || '{}'); } catch (e) {}

        function esc(t) {
            var d = document.createElement('span');
            d.textContent = t == null ? '' : String(t);
            return d.innerHTML;
        }
        function fmtPos(sec) {
            sec = Math.max(0, parseInt(sec, 10) || 0);
            if (sec <= 0) return '刚开始';
            var m = Math.floor(sec / 60);
            var s = sec % 60;
            return m + ':' + (s < 10 ? '0' : '') + s;
        }
        function vodMeta(rid) {
            if (nameCache[rid]) return Promise.resolve(nameCache[rid]);
            return fetch('/api/vods/' + encodeURIComponent(rid))
                .then(function (r) { return r.json(); })
                .then(function (j) {
                    var d = j && j.data ? j.data : {};
                    var v = {
                        name: d.name || d.name_fallback || ('#' + rid),
                        pic: d.pic || d.pic_thumb || d.pic_slide || ''
                    };
                    nameCache[rid] = v;
                    try { window.sessionStorage.setItem('__kanjuVodNames', JSON.stringify(nameCache)); } catch (e) {}
                    return v;
                }).catch(function () { return { name: '#' + rid, pic: '' }; });
        }

        var rail = sec.querySelector('[data-k-resume]');
        // 多取几行再按片合并（同 /user/plays 的 mid:rid），否则不同 sid 会各占一张卡
        fetch('/api/user/records?type=4&hide_finished=1&per_page=30', {
            headers: { 'Authorization': 'Bearer ' + bearer, 'Accept': 'application/json' },
            credentials: 'same-origin'
        }).then(function (r) { return r.json(); }).then(function (j) {
            var d = j && j.data ? j.data : {};
            var seen = {};
            var items = [];
            (d.items || []).forEach(function (it) {
                if (!it || !it.rid || it.finished === true) return;
                var mid = parseInt(it.mid, 10) || 1;
                var key = mid + ':' + it.rid;
                if (seen[key]) return;
                seen[key] = 1;
                items.push(it);
            });
            items = items.slice(0, 6);
            if (!items.length) {
                sec.hidden = true;
                if (rail) { rail.hidden = true; rail.innerHTML = ''; }
                return;
            }
            return Promise.all(items.map(function (it) {
                return vodMeta(it.rid).then(function (v) { return { it: it, v: v }; });
            })).then(function (rows) {
                if (!rail) return;
                var html = rows.map(function (row) {
                    var it = row.it, v = row.v;
                    var sid = it.sid || 1;
                    var nid = it.nid || 1;
                    var pct = (typeof it.percent === 'number') ? it.percent
                        : (it.duration > 0 ? Math.min(100, Math.floor((it.position || 0) * 100 / it.duration)) : 0);
                    // 对齐 PB：只有明确多集语义时才标「第N集」（nid>1）；电影/单集不硬塞第1集
                    var ep = nid > 1 ? ('第' + nid + '集 · 上次看到') : '上次看到';
                    var time = fmtPos(it.position || 0);
                    var href = '/play/' + encodeURIComponent(it.rid) + '/' + sid + '/' + nid;
                    var pic = v.pic || '';
                    return '<a class="k-resume__card" role="listitem" href="' + href + '" title="' + esc(v.name) + '">'
                        + (pic
                            ? '<img class="k-resume__img" src="' + esc(pic) + '" alt="" loading="lazy" decoding="async">'
                            : '<img class="k-resume__img" src="' + (window.__kanjuAssetBase || '/theme/kanju/asset') + '/images/placeholder/poster-1.svg" alt="" loading="lazy">')
                        + '<span class="k-resume__shade" aria-hidden="true"></span>'
                        + '<span class="k-resume__panel">'
                        +   '<span class="k-resume__copy">'
                        +     '<strong class="k-resume__name">' + esc(v.name) + '</strong>'
                        +     '<em class="k-resume__ep">' + esc(ep) + '</em>'
                        +   '</span>'
                        +   '<span class="k-resume__prog">'
                        +     '<span class="k-resume__prog-meta"><span>' + esc(time) + '</span><span>' + pct + '%</span></span>'
                        +     '<span class="k-resume__bar" aria-hidden="true"><i style="width:' + pct + '%"></i></span>'
                        +   '</span>'
                        + '</span></a>';
                }).join('');
                rail.innerHTML = html;
                rail.hidden = false;
                sec.hidden = false;
                // 新卡入轨后让箭头绑定扫到（若他轨已改箭头逻辑，此处只清标记让其重绑）
                rail.removeAttribute('data-k-arrow-bound');
            });
        }).catch(function () {
            /* 静默：失败不露破版空壳 */
            sec.hidden = true;
        }).then(function () {
            sec.removeAttribute('data-k-resume-loading');
        });
    }


    /** 午夜剧场 18+ 确认：种 cookie（180 天）后整页刷新 —— 控制器据此从 age 门放行到生成器。
        原先 data-k-age-yes 是死钩子，且 midnight_state 无人传，解锁态永远不可达。 */
    function initAgeGate(root) {
        var scope = root || document;
        var btns = scope.querySelectorAll('[data-k-age-yes]');
        for (var i = 0; i < btns.length; i++) {
            var btn = btns[i];
            if (btn.hasAttribute('data-k-bound')) continue;
            btn.setAttribute('data-k-bound', '1');
            btn.addEventListener('click', function () {
                document.cookie = 'k_midnight_ok=1; path=/; max-age=' + 180 * 86400 + '; SameSite=Lax';
                window.location.reload();
            });
        }
    }

    /** 午夜生成器：字数联动、生成壳（理解→精选→开场）、发现/历史/我的抽屉。
        「大家都在看」走 /midnight-theater/catalog（午夜分类）；历史落 localStorage。 */
    function initMidnight(root) {
        var scope = root || document;
        var box = scope.querySelector('.k-midnight');
        if (!box) return;

        var HIST_KEY = 'k_midnight_hist_v1';

        function midT(key, fallback) {
            var v = window.__kanjuT ? window.__kanjuT(key) : key;
            return (v && v !== key) ? v : (fallback || key);
        }
        function readHist() {
            try {
                var raw = localStorage.getItem(HIST_KEY);
                var arr = raw ? JSON.parse(raw) : [];
                return Array.isArray(arr) ? arr : [];
            } catch (e) { return []; }
        }
        function writeHist(arr) {
            try { localStorage.setItem(HIST_KEY, JSON.stringify(arr.slice(0, 24))); } catch (e) {}
        }
        function pushHist(entry) {
            var arr = readHist().filter(function (x) { return x && x.id !== entry.id; });
            arr.unshift(entry);
            writeHist(arr);
        }
        function playUrl(id) {
            if (!id) return '#';
            var path = '/play/' + id + '/1/1.html';
            return typeof kanjuContentPath === 'function' ? kanjuContentPath(path) : path;
        }
        function cardHtml(it) {
            var id = it.id || 0;
            var name = it.name || it.title || midT('mid_tab_lists', '片单');
            var pic = it.pic || it.pic_thumb || '';
            var href = it.href || (id ? playUrl(id) : '#');
            var meta = it.remarks || it.meta || (it.year ? String(it.year) : '');
            return '<a class="k-midnight__result-card" href="' + escHtml(href) + '" title="' + escHtml(name) + '">' +
                '<img src="' + escHtml(pic || '') + '" alt="" loading="lazy" decoding="async" onerror="this.style.opacity=.3">' +
                '<strong>' + escHtml(name) + '</strong>' +
                (meta ? '<span style="font-size:.7rem;color:var(--k-text-subtle)">' + escHtml(meta) + '</span>' : '') +
                '</a>';
        }
        function mlCardHtml(it) {
            var id = it.id || 0;
            var name = it.name || it.title || midT('mid_tab_lists', '片单');
            var pic = it.pic || it.pic_thumb || '';
            var href = it.href || (id ? playUrl(id) : '#');
            var meta = it.prompt || it.remarks || it.meta || '';
            return '<article class="k-midnight-ml__card">' +
                '<a href="' + escHtml(href) + '"><img src="' + escHtml(pic || '') + '" alt="" loading="lazy" decoding="async" onerror="this.style.opacity=.3"></a>' +
                '<strong>' + escHtml(name) + '</strong>' +
                (meta ? '<span>' + escHtml(meta) + '</span>' : '') +
                '<a class="k-btn k-btn--primary k-btn--sm" href="' + escHtml(href) + '">' + midT('mid_play_cost', '播放') + '</a>' +
                '</article>';
        }
        /** 大家都在看：封面叠字卡（对照源站） */
        function mlFormatCount(n) {
            n = Number(n) || 0;
            if (n >= 100000000) return (Math.round(n / 10000000) / 10) + ' 亿';
            if (n >= 10000) {
                var w = n / 10000;
                return (w >= 10 ? Math.round(w) : (Math.round(w * 10) / 10)) + ' 万';
            }
            return String(Math.max(1, n));
        }
        function mlWatchCardHtml(it) {
            var id = it.id || 0;
            var name = it.name || it.title || midT('mid_tab_lists', '片单');
            var pic = it.pic || it.pic_thumb || '';
            var href = it.href || (id ? playUrl(id) : '#');
            var from = it.from || midT('mid_from_hot', '热播精选');
            var badge = midT('mid_play_cost', '播放') + ' · ' + mlFormatCount(it.hits != null ? it.hits : 1) + midT('mid_times_unit', '次');
            return '<a class="k-midnight-ml__card k-midnight-ml__card--cover" href="' + escHtml(href) + '" title="' + escHtml(name) + '">' +
                '<img src="' + escHtml(pic || '') + '" alt="" loading="lazy" decoding="async" onerror="this.style.opacity=.3">' +
                '<span class="k-midnight-ml__shade" aria-hidden="true"></span>' +
                '<span class="k-midnight-ml__info">' +
                    '<strong>' + escHtml(name) + '</strong>' +
                    '<span class="k-midnight-ml__from">' + escHtml(midT('mid_from', '来自') + ' ' + from) + '</span>' +
                    '<span class="k-midnight-ml__badge">' + escHtml(badge) + '</span>' +
                '</span>' +
                '</a>';
        }
        function fetchVods(limit, order) {
            var url = '/api/vods?per_page=' + (limit || 8) + '&order=' + encodeURIComponent(order || 'hits');
            return fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
                .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
                .then(function (res) {
                    if (!(res.ok && res.j && res.j.status === 'ok' && res.j.data && Array.isArray(res.j.data.items))) {
                        return [];
                    }
                    return res.j.data.items;
                })
                .catch(function () { return []; });
        }
        function midBearer() {
            return window.__kanjuBearer || '';
        }
        function midApi(path, opts) {
            opts = opts || {};
            var headers = Object.assign({ 'Accept': 'application/json' }, opts.headers || {});
            if (midBearer()) headers.Authorization = 'Bearer ' + midBearer();
            if (opts.body && !headers['Content-Type']) headers['Content-Type'] = 'application/json';
            return fetch('/api/plugins/kanjutheme' + path, Object.assign({ credentials: 'same-origin', headers: headers }, opts));
        }
        function mapMidPlItems(items) {
            return (items || []).map(function (x, xi) {
                var id = x.vod_id || x.id;
                return {
                    id: id,
                    name: x.title || x.name || ('推荐 ' + (xi + 1)),
                    pic: x.poster_url || x.img || x.pic || '',
                    href: playUrl(id),
                    duration: 0
                };
            });
        }
        function coreAiFetch(path, opts) {
            var headers = { Accept: 'application/json' };
            if (midBearer()) headers.Authorization = 'Bearer ' + midBearer();
            if (opts && opts.body && !(opts.body instanceof FormData)) {
                headers['Content-Type'] = 'application/json';
            }
            return fetch('/api' + path, Object.assign({
                credentials: 'same-origin',
                headers: headers
            }, opts || {}));
        }
        function pollMidnightPlaylist(id, done) {
            var tries = 0;
            function mapStage(stage) {
                if (stage === 'understand') return 0;
                if (stage === 'recall') return 1;
                if (stage === 'rank' || stage === 'write') return 2;
                return 0;
            }
            function tick() {
                if (genAbort) return done(null);
                coreAiFetch('/ai/playlists/generations/' + encodeURIComponent(String(id)), { method: 'GET' })
                    .then(function (r) { return r.json(); })
                    .then(function (j) {
                        if (!j || j.status !== 'ok' || !j.data) return done(null);
                        var d = j.data;
                        var st = d.status;
                        if (d.stage && genStatus) {
                            setStage(mapStage(d.stage));
                        }
                        if (st === 'succeeded') {
                            var result = d.result || {};
                            return done({ items: result.items || [], title: result.title || '' });
                        }
                        if (st === 'failed' || st === 'canceled') return done(null, d.error || st);
                        if (++tries > 90) return done(null, 'timeout');
                        setTimeout(tick, 800);
                    })
                    .catch(function () { done(null); });
            }
            tick();
        }
        function runPresetPlay(preset) {
            if (!midBearer()) {
                kanjuToast(midT('mid_login', '请先登录后再生成片单'));
                return;
            }
            var path = preset === 'hot' ? '/midnight/playlists/top/play' : '/midnight/playlists/random/play';
            midApi(path, { method: 'POST', body: '{}' })
                .then(function (r) { return r.json(); })
                .then(function (j) {
                    if (!j || j.status !== 'ok' || !j.data || !j.data.items || !j.data.items.length) {
                        kanjuToast(midT('mid_empty', '暂无可用片单'));
                        return;
                    }
                    plItems = mapMidPlItems(j.data.items);
                    paintRing(plItems);
                    openPlayerAt(0);
                })
                .catch(function () { kanjuToast(midT('mid_empty', '暂无可用片单')); });
        }

        /* 字数计数 */
        if (!box.hasAttribute('data-k-bound')) {
            box.setAttribute('data-k-bound', '1');
            var ta0 = box.querySelector('.k-midnight__input');
            var counter0 = box.querySelector('.k-midnight__foot span');
            var gen0 = box.querySelector('[data-k-mid-generate], .k-midnight__foot .k-btn');
            if (ta0 && counter0) {
                ta0.addEventListener('input', function () {
                    var n = Math.min(ta0.value.length, 100);
                    counter0.textContent = n + '/100';
                    if (gen0) gen0.disabled = n === 0;
                });
            }
        }

        var ta = box.querySelector('.k-midnight__input');
        var genBtn = box.querySelector('[data-k-mid-generate]');
        var aiPage = box.querySelector('[data-k-mid-ai]');
        var genPanel = box.querySelector('[data-k-mid-gen]');
        var player = box.querySelector('[data-k-mid-player]');
        var genStatus = box.querySelector('[data-k-mid-gen-status]');
        var genRing = box.querySelector('[data-k-mid-gen-ring]');
        var composerCard = box.querySelector('.k-midnight__card');
        var quickBox = box.querySelector('.k-midnight__quick');
        var discBox = box.querySelector('.k-midnight__discover');
        var acctBox = box.querySelector('.k-midnight__acct');
        var mineBtn = box.querySelector('.k-midnight__mine-btn');
        var showcase = box.querySelector('.k-midnight-showcase');
        var shellEl = box.closest('.k-midnight-shell') || document.querySelector('.k-midnight-shell');

        var genTimer = null;
        var genCancelTimer = null;
        var genAbort = false;
        var plItems = [];
        var midComposeMode = 'composite';
        var midImageInput = box.querySelector('[data-k-mid-image-file]');
        var plIdx = 0;
        var plPlaying = true;
        var plMuted = true;
        var plRate = 1;
        var plT = 0;
        var plDur = 0;
        var plTick = null;
        var plArt = null;
        var plLoadToken = 0;
        var midArtLibsPromise = null;

        function setComposerHidden(on) {
            [composerCard, quickBox, discBox, acctBox, mineBtn, showcase].forEach(function (el) {
                if (el) el.hidden = !!on;
            });
        }
        /** AI 独立页 + history（#ai-playlist）：进页 push，gen→play replace，后退 pop 回片单 */
        var AI_HASH = '#ai-playlist';
        var aiHistActive = false;
        var aiPopHandling = false;

        function aiPageUrl() {
            return (location.pathname || '/midnight-theater') + (location.search || '') + AI_HASH;
        }
        function aiBaseUrl() {
            return (location.pathname || '/midnight-theater') + (location.search || '');
        }
        function isAiHash() {
            var h = location.hash || '';
            return h === AI_HASH || h === '#ai-playlist' || h.indexOf('ai-playlist') >= 0;
        }
        function pushAiHist(mode) {
            try {
                if (aiHistActive || isAiHash()) {
                    history.replaceState({ kMidAi: 1, mode: mode || 'gen' }, '', aiPageUrl());
                } else {
                    history.pushState({ kMidAi: 1, mode: mode || 'gen' }, '', aiPageUrl());
                }
                aiHistActive = true;
            } catch (err) { aiHistActive = true; }
        }
        function replaceAiHist(mode) {
            try {
                history.replaceState({ kMidAi: 1, mode: mode || 'play' }, '', aiPageUrl());
                aiHistActive = true;
            } catch (err) { aiHistActive = true; }
        }
        /** 顶栏/播控返回：与浏览器后退一致 */
        function exitAiViaHistory() {
            if (aiPopHandling) {
                leaveAiPage();
                return;
            }
            if (aiHistActive || isAiHash() || (history.state && history.state.kMidAi)) {
                try {
                    history.back();
                    return;
                } catch (err) { /* fall through */ }
            }
            leaveAiPage();
            stripAiHashQuiet();
        }
        function stripAiHashQuiet() {
            if (!isAiHash() && !(history.state && history.state.kMidAi)) {
                aiHistActive = false;
                return;
            }
            try {
                history.replaceState({}, '', aiBaseUrl());
            } catch (err) {}
            aiHistActive = false;
        }

        function enterAiPage(mode, histOpt) {
            /* mode: 'gen' | 'play' ; histOpt: 'push' | 'replace' | 'none' | undefined(=auto) */
            if (aiPage) aiPage.hidden = false;
            setComposerHidden(true);
            if (shellEl) {
                shellEl.classList.toggle('is-gen', mode === 'gen');
                shellEl.classList.toggle('is-playing', mode === 'play');
                shellEl.classList.remove('is-feed');
            }
            if (genPanel) genPanel.hidden = mode !== 'gen';
            if (player) player.hidden = mode !== 'play';
            var panels = box.querySelectorAll('[data-k-mid-panel]');
            for (var pi = 0; pi < panels.length; pi++) panels[pi].hidden = true;

            if (histOpt === 'none' || aiPopHandling) {
                /* popstate / 恢复：不改 history */
            } else if (histOpt === 'replace' || mode === 'play') {
                replaceAiHist(mode);
            } else if (histOpt === 'push') {
                pushAiHist(mode);
            } else {
                /* auto：首次 push，已在 AI 栈则 replace */
                if (aiHistActive || isAiHash()) replaceAiHist(mode);
                else pushAiHist(mode);
            }
        }
        function leaveAiPage() {
            teardownMidPlayer();
            if (genTimer) { clearTimeout(genTimer); genTimer = null; }
            if (genCancelTimer) { clearTimeout(genCancelTimer); genCancelTimer = null; }
            if (aiPage) aiPage.hidden = true;
            if (genPanel) genPanel.hidden = true;
            if (player) player.hidden = true;
            setComposerHidden(false);
            if (shellEl) {
                shellEl.classList.remove('is-gen');
                shellEl.classList.remove('is-playing');
            }
            var panels = box.querySelectorAll('[data-k-mid-panel]');
            for (var pi = 0; pi < panels.length; pi++) {
                panels[pi].hidden = panels[pi].getAttribute('data-k-mid-panel') !== 'lists';
            }
            var tabs = shellEl ? shellEl.querySelectorAll('[data-k-mid-tab]') : [];
            for (var ti = 0; ti < tabs.length; ti++) {
                var on = tabs[ti].getAttribute('data-k-mid-tab') === 'lists';
                tabs[ti].classList.toggle('is-active', on);
                tabs[ti].setAttribute('aria-selected', on ? 'true' : 'false');
            }
            var sortBtn = shellEl && shellEl.querySelector('[data-k-mid-feed-sort]');
            if (sortBtn) sortBtn.hidden = true;
            try { localStorage.setItem(MIDNIGHT_TAB_KEY, 'lists'); } catch (err) {}
            if (!aiPopHandling) {
                /* 非 pop 路径若仍带 hash，静默清掉，避免残留 */
                if (isAiHash()) stripAiHashQuiet();
                else aiHistActive = false;
            } else {
                aiHistActive = false;
            }
        }
        function setStage(n) {
            var stages = box.querySelectorAll('[data-k-mid-stage]');
            for (var i = 0; i < stages.length; i++) {
                var s = stages[i];
                var idx = Number(s.getAttribute('data-k-mid-stage'));
                s.classList.toggle('is-active', idx === n);
                s.classList.toggle('is-done', idx < n);
            }
        }
        var GEN_ORBIT = [
            { x: '-118px', y: '-174px', dx: '18px', dy: '-8px', r: '-8deg', s: '.82' },
            { x: '0px', y: '-208px', dx: '14px', dy: '12px', r: '1deg', s: '.92' },
            { x: '118px', y: '-174px', dx: '-16px', dy: '-6px', r: '8deg', s: '.82' },
            { x: '145px', y: '-24px', dx: '-12px', dy: '18px', r: '10deg', s: '.76' },
            { x: '112px', y: '142px', dx: '-18px', dy: '-8px', r: '6deg', s: '.78' },
            { x: '0px', y: '178px', dx: '-12px', dy: '-14px', r: '-1deg', s: '.88' },
            { x: '-112px', y: '142px', dx: '16px', dy: '-12px', r: '-7deg', s: '.78' },
            { x: '-145px', y: '-24px', dx: '12px', dy: '16px', r: '-10deg', s: '.76' }
        ];
        function paintRing(items) {
            if (!genRing) return;
            var list = items && items.length ? items : [];
            var html = '';
            for (var i = 0; i < GEN_ORBIT.length; i++) {
                var o = GEN_ORBIT[i];
                var it = list.length ? list[i % list.length] : {};
                var pic = it.pic || '';
                html += '<span class="' + (pic ? '' : 'is-pending') + '" style="' +
                    '--midnight-cover-x:' + o.x + ';' +
                    '--midnight-cover-y:' + o.y + ';' +
                    '--midnight-cover-drift-x:' + o.dx + ';' +
                    '--midnight-cover-drift-y:' + o.dy + ';' +
                    '--midnight-cover-rotate:' + o.r + ';' +
                    '--midnight-cover-scale:' + o.s + ';' +
                    '--midnight-cover-delay:' + (i * -0.42) + 's;' +
                    (pic ? ('background-image:url(\'' + escHtml(pic) + '\');') : '') +
                    '"></span>';
            }
            genRing.innerHTML = html;
        }
        function armGenCancel() {
            var btn = box.querySelector('[data-k-mid-gen-cancel]');
            if (btn) btn.hidden = true;
            if (genCancelTimer) clearTimeout(genCancelTimer);
            genCancelTimer = setTimeout(function () {
                genCancelTimer = null;
                if (btn && genPanel && !genPanel.hidden) btn.hidden = false;
            }, 15000);
        }
        function showGen(seedItems) {
            enterAiPage('gen');
            paintRing(seedItems || []);
            armGenCancel();
            setStage(0);
            if (genStatus) genStatus.textContent = midT('mid_gen_pref', '正在理解您的观看偏好');
            try { window.scrollTo(0, 0); } catch (e) {}
        }
        function hideGen() {
            if (genPanel) genPanel.hidden = true;
            if (genTimer) { clearTimeout(genTimer); genTimer = null; }
            if (genCancelTimer) { clearTimeout(genCancelTimer); genCancelTimer = null; }
            if (shellEl) shellEl.classList.remove('is-gen');
        }
        function fmtTime(sec) {
            sec = Math.max(0, Math.floor(sec || 0));
            var h = Math.floor(sec / 3600);
            var m = Math.floor((sec % 3600) / 60);
            var s = sec % 60;
            var pad2 = function (n) { return (n < 10 ? '0' : '') + n; };
            if (h > 0) return h + ':' + pad2(m) + ':' + pad2(s);
            return pad2(m) + ':' + pad2(s);
        }
        function midArtAssetBase() {
            var link = document.querySelector('link[href*="theme/kanju/asset"]');
            if (link) {
                var href = link.getAttribute('href') || '';
                var i = href.indexOf('/css/');
                if (i > 0) return href.slice(0, i);
            }
            return '/theme/kanju/asset';
        }
        function midLoadScript(src) {
            return new Promise(function (resolve, reject) {
                var existed = document.querySelector('script[data-k-mid-art-src="' + src + '"]');
                if (existed && existed.getAttribute('data-loaded') === '1') {
                    resolve();
                    return;
                }
                var s = document.createElement('script');
                s.src = src;
                s.async = true;
                s.setAttribute('data-k-mid-art-src', src);
                s.onload = function () { s.setAttribute('data-loaded', '1'); resolve(); };
                s.onerror = function () { reject(new Error('load fail')); };
                document.head.appendChild(s);
            });
        }
        function midEnsureArtLibs() {
            if (window.Artplayer && window.Hls) return Promise.resolve();
            if (midArtLibsPromise) return midArtLibsPromise;
            var base = midArtAssetBase();
            var css = document.querySelector('link[href*="player-art.css"]');
            if (!css) {
                var link = document.createElement('link');
                link.rel = 'stylesheet';
                link.href = base + '/css/player-art.css';
                document.head.appendChild(link);
            }
            midArtLibsPromise = midLoadScript(base + '/js/vendor/hls.min.js')
                .then(function () { return midLoadScript(base + '/js/vendor/artplayer.js'); })
                .catch(function (e) {
                    midArtLibsPromise = null;
                    throw e;
                });
            return midArtLibsPromise;
        }
        function midAttrFromHtml(html, name) {
            try {
                var doc = new DOMParser().parseFromString(html, 'text/html');
                var el = doc.querySelector('[' + name + ']');
                if (!el) return null;
                var attr = el.getAttribute(name);
                if (!attr) return null;
                return JSON.parse(attr);
            } catch (e) {
                return null;
            }
        }
        function midHtmxUrl(href) {
            try {
                var u = new URL(href, location.href);
                if (u.origin !== location.origin) return href;
                u.searchParams.set('_khtmx', '1');
                return u.pathname + u.search;
            } catch (e) {
                return href + (href.indexOf('?') >= 0 ? '&' : '?') + '_khtmx=1';
            }
        }
        function midFetchPlayPayload(href) {
            if (!href || href === '#') return Promise.reject(new Error('no href'));
            return fetch(midHtmxUrl(href), {
                credentials: 'same-origin',
                headers: {
                    'HX-Request': 'true',
                    'HX-Target': 'app-main',
                    Accept: 'text/html'
                }
            }).then(function (r) {
                if (!r.ok) throw new Error('play fetch ' + r.status);
                return r.text();
            }).then(function (html) {
                var aaaa = midAttrFromHtml(html, 'data-k-player-aaaa');
                var config = midAttrFromHtml(html, 'data-k-parse-config') || {};
                if (!aaaa || !aaaa.url) throw new Error('no player_aaaa');
                return { aaaa: aaaa, config: config };
            });
        }
        function midDecodePlayUrl(url, mode) {
            if (!url) return '';
            var m = Number(mode) || 0;
            try {
                if (m === 1) {
                    return String(url)
                        .replace(/%u([0-9A-Fa-f]{4})/g, function (_, h) { return String.fromCharCode(parseInt(h, 16)); })
                        .replace(/%([0-9A-Fa-f]{2})/g, function (_, h) { return String.fromCharCode(parseInt(h, 16)); });
                }
                if (m === 2) {
                    return String(atob(url))
                        .replace(/%u([0-9A-Fa-f]{4})/g, function (_, h) { return String.fromCharCode(parseInt(h, 16)); })
                        .replace(/%([0-9A-Fa-f]{2})/g, function (_, h) { return String.fromCharCode(parseInt(h, 16)); });
                }
            } catch (err) { /* fall through */ }
            return url;
        }
        function midParseBaseFor(aaaa, config) {
            var list = (config && config.player_list) || {};
            var row = list[aaaa.from] || {};
            if (String(row.ps || '0') === '1' && row.parse) return String(row.parse);
            return null;
        }
        function midResolveViaParse(parseBase, url) {
            if (!parseBase) return Promise.resolve(url);
            var target = parseBase + encodeURIComponent(url);
            return fetch(target, { credentials: 'omit' })
                .then(function (r) { return r.json(); })
                .then(function (j) { return (j && (j.url || j.data)) || url; })
                .catch(function () { return url; });
        }
        function midDestroyArt() {
            if (plArt && plArt.destroy) {
                try { plArt.destroy(false); } catch (e) {}
            }
            plArt = null;
            if (!player) return;
            var mount = player.querySelector('[data-k-mid-pl-mount]');
            if (mount) mount.innerHTML = '';
            var apt = player.querySelector('[data-k-mid-pl-apt]');
            if (apt) apt.hidden = true;
            var poster = player.querySelector('[data-k-mid-pl-poster]');
            if (poster) poster.classList.remove('is-dim');
        }
        function midBindArtEvents(inst) {
            if (!inst || !inst.on) return;
            function midSyncFromArt() {
                if (!plArt || plArt !== inst) return;
                plT = Number(inst.currentTime) || 0;
                var d = Number(inst.duration);
                if (d && isFinite(d) && d > 0) plDur = d;
                syncPlayerUI();
            }
            inst.on('video:canplay', function () {
                applyPlMute(inst);
                midSyncFromArt();
                try { inst.resize(); } catch (e) {}
                if (plPlaying && inst.video && inst.video.paused) {
                    var retry = inst.play();
                    if (retry && retry.catch) retry.catch(function () {});
                }
            });
            inst.on('video:timeupdate', midSyncFromArt);
            inst.on('video:play', function () {
                plPlaying = true;
                syncPlayerUI();
            });
            inst.on('video:pause', function () {
                plPlaying = false;
                syncPlayerUI();
            });
            inst.on('video:ended', function () {
                if (plIdx < plItems.length - 1) openPlayerAt(plIdx + 1);
                else {
                    plPlaying = false;
                    syncPlayerUI();
                }
            });
        }
        function applyPlMute(inst) {
            if (!inst) return;
            try { inst.muted = !!plMuted; } catch (e) {}
            try { inst.volume = plMuted ? 0 : 0.8; } catch (e2) {}
            if (inst.video) {
                inst.video.muted = !!plMuted;
                if (plMuted) inst.video.setAttribute('muted', '');
                else inst.video.removeAttribute('muted');
            }
        }
        function midStartArt(url) {
            var mount = player.querySelector('[data-k-mid-pl-mount]');
            var apt = player.querySelector('[data-k-mid-pl-apt]');
            var poster = player.querySelector('[data-k-mid-pl-poster]');
            if (!mount || !window.Artplayer) throw new Error('Artplayer missing');
            midDestroyArt();
            if (apt) apt.hidden = false;
            if (poster) poster.classList.add('is-dim');
            var videoAttr = { crossOrigin: 'anonymous', playsInline: true };
            if (plMuted) videoAttr.muted = true;
            plArt = new window.Artplayer({
                container: mount,
                url: url,
                autoplay: !!plPlaying,
                muted: !!plMuted,
                theme: '#16e09d',
                volume: plMuted ? 0 : 0.8,
                setting: false,
                fullscreen: false,
                fullscreenWeb: false,
                pip: false,
                mutex: true,
                moreVideoAttr: videoAttr
            });
            midBindArtEvents(plArt);
            applyPlMute(plArt);
            try { plArt.playbackRate = plRate; } catch (e) {}
            if (plPlaying) {
                var started = plArt.play();
                if (started && started.catch) started.catch(function () {});
            } else {
                plArt.pause();
            }
        }
        function midLoadCurrentPlay() {
            var it = plItems[plIdx];
            if (!it || !it.id || !player) return Promise.resolve();
            var href = it.href || playUrl(it.id);
            var token = plLoadToken;
            return midEnsureArtLibs()
                .then(function () {
                    if (token !== plLoadToken) return null;
                    return midFetchPlayPayload(href);
                })
                .then(function (payload) {
                    if (!payload || token !== plLoadToken) return null;
                    var aaaa = payload.aaaa;
                    var config = payload.config;
                    var raw = midDecodePlayUrl(aaaa.url, aaaa.encrypt);
                    var parseBase = midParseBaseFor(aaaa, config);
                    return (parseBase ? midResolveViaParse(parseBase, raw) : Promise.resolve(raw)).then(function (real) {
                        if (token !== plLoadToken) return null;
                        if (!real) throw new Error('empty url');
                        midStartArt(real);
                    });
                })
                .catch(function () {
                    if (token !== plLoadToken) return;
                    kanjuToast(midT('mid_pl_play_fail', '暂时无法播放，请稍后再试'));
                });
        }
        function stopPlTick() {
            if (plTick) { clearInterval(plTick); plTick = null; }
        }
        function teardownMidPlayer() {
            plLoadToken++;
            stopPlTick();
            midDestroyArt();
        }
        function syncPlayerUI() {
            if (!player) return;
            var it = plItems[plIdx] || {};
            var poster = player.querySelector('[data-k-mid-pl-poster]');
            var title = player.querySelector('[data-k-mid-pl-title]');
            var fill = player.querySelector('[data-k-mid-pl-fill]');
            var cur = player.querySelector('[data-k-mid-pl-cur]');
            var dur = player.querySelector('[data-k-mid-pl-dur]');
            var pauseIco = player.querySelector('[data-k-mid-pl-pause-ico]');
            var rateLab = player.querySelector('[data-k-mid-pl-rate-lab]');
            if (poster) poster.src = it.pic || '';
            if (title) title.textContent = it.name || '—';
            if (fill) fill.style.width = (plDur ? (plT / plDur) * 100 : 0) + '%';
            if (cur) cur.textContent = fmtTime(plT);
            if (dur) dur.textContent = fmtTime(plDur);
            if (pauseIco) pauseIco.innerHTML = kanjuIconSvg(plPlaying ? 'pause' : 'play', 18);
            player.classList.toggle('is-paused', !plPlaying);
            var barLab = player.querySelector('[data-k-mid-pl-bar-lab]');
            if (barLab) barLab.textContent = plPlaying ? midT('mid_pl_pause', '暂停') : midT('mid_pl_play', '播放');
            var barToggle = player.querySelector('[data-k-mid-pl-toggle-bar]');
            if (barToggle) {
                barToggle.setAttribute('aria-label', plPlaying ? midT('mid_pl_pause', '暂停') : midT('mid_pl_play', '播放'));
                barToggle.classList.toggle('is-playing', !!plPlaying);
            }
            if (rateLab) rateLab.textContent = midT('mid_pl_rate', '倍速') + ' ' + plRate + 'x';
            var bar = player.querySelector('[data-k-mid-pl-bar]');
            if (bar) bar.setAttribute('aria-valuenow', String(plDur ? Math.round((plT / plDur) * 100) : 0));
            if (plArt) {
                try { plArt.playbackRate = plRate; } catch (e) {}
            }
        }
        function openPlayerAt(idx) {
            if (!player || !plItems.length) return;
            plLoadToken++;
            midDestroyArt();
            plIdx = Math.max(0, Math.min(plItems.length - 1, idx));
            var it = plItems[plIdx];
            plDur = Number(it.duration) || 0;
            plT = 0;
            plPlaying = true;
            /* 同页切播控：replaceState 保持一条 #ai-playlist 历史 */
            if (genTimer) { clearTimeout(genTimer); genTimer = null; }
            enterAiPage('play', 'replace');
            syncPlayerUI();
            midLoadCurrentPlay();
            try { window.scrollTo(0, 0); } catch (e) {}
        }
        function closePlayer() {
            genAbort = false;
            exitAiViaHistory();
        }
        function resetCompose() {
            genAbort = false;
            exitAiViaHistory();
        }
        function startMidnightPlaylistJob(q, mode, imageId) {
            // 连点「生成」或连续选图会并发建多个片单任务：建任务请求返回前再触发一律忽略
            if (window.MacDebounce.isLocked(box)) return;
            if (!midBearer()) {
                kanjuToast(midT('mid_login', '请先登录后再生成片单'));
                return;
            }
            genAbort = false;
            var seedPromise = fetchVods(12, 'hits');
            seedPromise.then(function (items) {
                if (genAbort) return;
                showGen(items);
            });
            showGen([]);
            setStage(0);
            if (genStatus) genStatus.textContent = midT('mid_gen_pref', '正在理解您的观看偏好');
            var steps = [
                { t: 700, stage: 0, msg: midT('mid_gen_pref', '正在理解您的观看偏好') },
                { t: 1600, stage: 1, msg: midT('mid_gen_plan', '正在挑选更合心意的内容') },
                { t: 2600, stage: 2, msg: midT('mid_gen_ready', '专属片单已准备好，即将开场') }
            ];
            steps.forEach(function (step) {
                setTimeout(function () {
                    if (genAbort) return;
                    setStage(step.stage);
                    if (genStatus) genStatus.textContent = step.msg;
                }, step.t);
            });
            var postOpts;
            if (mode === 'image' && imageId && imageId instanceof File) {
                var fd = new FormData();
                fd.append('theme', q.slice(0, 200));
                fd.append('image', imageId);
                fd.append('count', '12');
                postOpts = { method: 'POST', body: fd };
            } else {
                postOpts = {
                    method: 'POST',
                    body: JSON.stringify({ theme: q.slice(0, 200), count: 12 })
                };
            }
            window.MacDebounce.lock(box);
            coreAiFetch('/ai/playlists', postOpts)
                .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, status: r.status, j: j }; }); })
                .then(function (res) {
                    window.MacDebounce.unlock(box);
                    if (genAbort) return;
                    if ((!res.ok && res.status !== 202) || !res.j || res.j.status !== 'ok' || !res.j.data) {
                        var err = (res.j && res.j.error) || '';
                        if (err === 'ai_member_quota_exceeded') {
                            kanjuToast(midT('mid_quota', '今日 AI 用量已用完'));
                        } else if (err === 'ai_playlist_disabled') {
                            kanjuToast(midT('mid_playlist_off', 'AI 片单未开启，请在后台打开「AI 片单生成」'));
                        } else if (err === 'ai_playlist_unavailable') {
                            kanjuToast(midT('mid_playlist_cfg', 'AI 片单模型未配置，请检查 ai_search 密钥与模型'));
                        } else if (err === 'ai_playlist_busy') {
                            kanjuToast(midT('mid_playlist_busy', '生成任务较多，请稍后再试'));
                        } else if (res.status === 401 || err === 'unauthenticated') {
                            kanjuToast(midT('mid_login', '请先登录后再生成片单'));
                        } else {
                            kanjuToast(midT('mid_fail', '生成失败，请稍后再试'));
                        }
                        resetCompose();
                        return;
                    }
                    var pid = res.j.data.id;
                    pollMidnightPlaylist(pid, function (data, errMsg) {
                        if (genAbort) return;
                        if (!data || !data.items || !data.items.length) {
                            kanjuToast(errMsg ? midT('mid_fail', '生成失败，请稍后再试') : midT('mid_empty', '暂无可用片单'));
                            resetCompose();
                            return;
                        }
                        plItems = mapMidPlItems(data.items);
                        paintRing(plItems);
                        if (genStatus) genStatus.textContent = midT('mid_gen_ready', '专属片单已准备好，即将开场');
                        setStage(2);
                        pushHist({
                            id: 'gen-' + pid,
                            name: q.slice(0, 24) || midT('mid_generate', '生成片单'),
                            prompt: q.slice(0, 80),
                            pic: plItems[0] && plItems[0].pic || '',
                            href: '#ai-playlist',
                            items: plItems,
                            at: Date.now()
                        });
                        setTimeout(function () {
                            if (genAbort) return;
                            openPlayerAt(0);
                        }, 650);
                    });
                })
                .catch(function () {
                    window.MacDebounce.unlock(box);
                    if (!genAbort) {
                        kanjuToast(midT('mid_fail', '生成失败，请稍后再试'));
                        resetCompose();
                    }
                });
        }

        function runGenerate(prompt) {
            if (midComposeMode === 'image') {
                if (!midBearer()) {
                    kanjuToast(midT('mid_login', '请先登录后再生成片单'));
                    return;
                }
                if (midImageInput) midImageInput.click();
                else kanjuToast(midT('mid_fail', '生成失败，请稍后再试'));
                return;
            }
            var q = (prompt || (ta && ta.value) || '').trim();
            if (!q) {
                kanjuToast(midT('mid_placeholder', '请先输入偏好'));
                return;
            }
            if (!midBearer()) {
                kanjuToast(midT('mid_login', '请先登录后再生成片单'));
                return;
            }
            if (ta && !ta.value.trim()) ta.value = q.slice(0, 100);
            if (ta) {
                var counter = box.querySelector('.k-midnight__foot span');
                if (counter) counter.textContent = Math.min(ta.value.length, 100) + '/100';
                if (genBtn) genBtn.disabled = ta.value.length === 0;
            }
            startMidnightPlaylistJob(q, midComposeMode, null);
        }

        if (midImageInput && !midImageInput.hasAttribute('data-k-mid-img-bound')) {
            midImageInput.setAttribute('data-k-mid-img-bound', '1');
            midImageInput.addEventListener('change', function () {
                var file = midImageInput.files && midImageInput.files[0];
                midImageInput.value = '';
                if (!file) return;
                var q = (ta && ta.value && ta.value.trim()) || midT('mid_mode_img', '图片偏好');
                startMidnightPlaylistJob(q, 'image', file);
            });
        }

        if (genBtn && !genBtn.hasAttribute('data-k-mid-gen-bound')) {
            genBtn.setAttribute('data-k-mid-gen-bound', '1');
            genBtn.addEventListener('click', function () { runGenerate(); });
        }
        var cancelBtn = box.querySelector('[data-k-mid-gen-cancel]');
        if (cancelBtn && !cancelBtn.hasAttribute('data-k-bound')) {
            cancelBtn.setAttribute('data-k-bound', '1');
            cancelBtn.addEventListener('click', function () {
                genAbort = true;
                resetCompose();
            });
        }

        if (player && !player.hasAttribute('data-k-bound')) {
            player.setAttribute('data-k-bound', '1');
            var back = player.querySelector('[data-k-mid-pl-back]');
            if (back) back.addEventListener('click', function (e) {
                e.preventDefault();
                closePlayer();
            });
            var muteBtn = player.querySelector('[data-k-mid-pl-mute]');
            if (muteBtn) {
                var MUTE_ICO = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M11 5 6 9H2v6h4l5 4z"/><path d="m22 9-6 6"/><path d="m16 9 6 6"/></svg>';
                var VOL_ICO = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M11 5 6 9H2v6h4l5 4z"/><path d="M15.54 8.46a5 5 0 0 1 0 7.07"/></svg>';
                function syncMuteIco() {
                    muteBtn.innerHTML = plMuted ? MUTE_ICO : VOL_ICO;
                    muteBtn.setAttribute('aria-pressed', plMuted ? 'true' : 'false');
                    muteBtn.setAttribute('aria-label', plMuted ? midT('mid_feed_mute', '静音') : midT('mid_feed_unmute', '取消静音'));
                }
                syncMuteIco();
                muteBtn.addEventListener('click', function () {
                    plMuted = !plMuted;
                    if (plArt) applyPlMute(plArt);
                    syncMuteIco();
                });
            }
            function togglePlay() {
                plPlaying = !plPlaying;
                if (plArt) {
                    if (plPlaying) {
                        plArt.play().catch(function () {});
                    } else {
                        plArt.pause();
                    }
                }
                syncPlayerUI();
            }
            var toggle = player.querySelector('[data-k-mid-pl-toggle]');
            if (toggle) toggle.addEventListener('click', function (e) {
                e.stopPropagation();
                togglePlay();
            });
            var toggleBar = player.querySelector('[data-k-mid-pl-toggle-bar]');
            if (toggleBar) toggleBar.addEventListener('click', function (e) {
                e.stopPropagation();
                togglePlay();
            });
            var prevHit = player.querySelector('[data-k-mid-pl-prev]');
            var nextHit = player.querySelector('[data-k-mid-pl-next]');
            if (prevHit) prevHit.addEventListener('click', function () { openPlayerAt(plIdx - 1); });
            if (nextHit) nextHit.addEventListener('click', function () { openPlayerAt(plIdx + 1); });
            var addBtn = player.querySelector('[data-k-mid-pl-add]');
            if (addBtn) addBtn.addEventListener('click', function () {
                if (window.kanjuOverlay) window.kanjuOverlay.open('playlist-picker', undefined, addBtn);
            });
            var simBtn = player.querySelector('[data-k-mid-pl-similar]');
            if (simBtn && !simBtn.hasAttribute('data-k-bound')) {
                simBtn.setAttribute('data-k-bound', '1');
                simBtn.addEventListener('click', function () {
                    if (!midBearer()) {
                        kanjuToast(midT('mid_login', '请先登录后再生成片单'));
                        return;
                    }
                    var it = plItems[plIdx];
                    var vid = it && (it.id || it.vod_id);
                    if (!vid) return;
                    midApi('/midnight/playlists/similar/play', {
                        method: 'POST',
                        body: JSON.stringify({ vod_id: vid })
                    }).then(function (r) { return r.json(); }).then(function (j) {
                        if (!j || j.status !== 'ok' || !j.data || !j.data.items || !j.data.items.length) {
                            kanjuToast(midT('mid_empty', '暂无可用片单'));
                            return;
                        }
                        plItems = mapMidPlItems(j.data.items);
                        paintRing(plItems);
                        openPlayerAt(0);
                    }).catch(function () { kanjuToast(midT('mid_empty', '暂无可用片单')); });
                });
            }
            var rateBtn = player.querySelector('[data-k-mid-pl-rate]');
            if (rateBtn) rateBtn.addEventListener('click', function () {
                var rates = [1, 1.25, 1.5, 2];
                plRate = rates[(rates.indexOf(plRate) + 1) % rates.length];
                if (plArt) {
                    try { plArt.playbackRate = plRate; } catch (e) {}
                }
                syncPlayerUI();
            });
            var rew = player.querySelector('[data-k-mid-pl-rew]');
            if (rew) rew.addEventListener('click', function () {
                plT = Math.max(0, plT - 10);
                if (plArt) plArt.seek = plT;
                syncPlayerUI();
            });
            var ff = player.querySelector('[data-k-mid-pl-ff]');
            if (ff) ff.addEventListener('click', function () {
                plT = plDur ? Math.min(plDur, plT + 10) : plT + 10;
                if (plArt) plArt.seek = plT;
                syncPlayerUI();
            });
            var dl = player.querySelector('[data-k-mid-pl-dl]');
            if (dl) dl.addEventListener('click', function () {
                kanjuToast(window.__kanjuT('toast_soon') || '功能即将上线');
            });
            var fs = player.querySelector('[data-k-mid-pl-fs]');
            if (fs) fs.addEventListener('click', function () {
                var frame = player.querySelector('.k-midnight-player__frame') || player;
                try {
                    if (!document.fullscreenElement) {
                        (frame.requestFullscreen || frame.webkitRequestFullscreen || function () {}).call(frame);
                    } else {
                        (document.exitFullscreen || document.webkitExitFullscreen || function () {}).call(document);
                    }
                } catch (err) { /* ignore */ }
            });
            var bar = player.querySelector('[data-k-mid-pl-bar]');
            if (bar) bar.addEventListener('click', function (e) {
                var rect = bar.getBoundingClientRect();
                var pct = rect.width ? ((e.clientX - rect.left) / rect.width) : 0;
                plT = plDur ? Math.max(0, Math.min(plDur, plDur * pct)) : 0;
                if (plArt) plArt.seek = plT;
                syncPlayerUI();
            });
        }

        /* 顶栏返回：AI 页内与浏览器后退一致 */
        var chromeBack = shellEl && shellEl.querySelector('.k-midnight__back');
        if (chromeBack && !chromeBack.hasAttribute('data-k-mid-ai-back')) {
            chromeBack.setAttribute('data-k-mid-ai-back', '1');
            chromeBack.addEventListener('click', function (e) {
                if (aiHistActive || isAiHash() || (shellEl && (shellEl.classList.contains('is-gen') || shellEl.classList.contains('is-playing')))) {
                    e.preventDefault();
                    genAbort = true;
                    exitAiViaHistory();
                }
            });
        }

        /* popstate：后退离开 AI 回片单；前进可恢复 */
        if (!box.hasAttribute('data-k-mid-ai-pop')) {
            box.setAttribute('data-k-mid-ai-pop', '1');
            window.addEventListener('popstate', function (ev) {
                var st = ev.state;
                var onAi = (st && st.kMidAi) || isAiHash();
                aiPopHandling = true;
                try {
                    if (onAi) {
                        aiHistActive = true;
                        var mode = (st && st.mode) || (player && !player.hidden ? 'play' : 'gen');
                        if (mode === 'play' && plItems.length) {
                            enterAiPage('play', 'none');
                            syncPlayerUI();
                            plLoadToken++;
                            midDestroyArt();
                            midLoadCurrentPlay();
                        } else if (mode === 'gen' || mode === 'play') {
                            /* 无片单时回片单，避免空播控 */
                            if (mode === 'play' && !plItems.length) {
                                leaveAiPage();
                                stripAiHashQuiet();
                            } else {
                                enterAiPage('gen', 'none');
                            }
                        }
                    } else {
                        leaveAiPage();
                        aiHistActive = false;
                    }
                } finally {
                    aiPopHandling = false;
                }
            });
        }

        /* 冷启动带 #ai-playlist 且无会话态：清 hash，避免卡在空 AI 页 */
        if (isAiHash() && !(history.state && history.state.kMidAi && plItems.length)) {
            stripAiHashQuiet();
        }

        /* 生成模式：composite / keyword / scene / image（滑块跟 data-k-mode-i） */
        var modeHost = box.querySelector('.k-midnight__modes');
        var modeBtns = box.querySelectorAll('.k-midnight__modes [data-k-tabs]');
        for (var mi = 0; mi < modeBtns.length; mi++) {
            if (modeBtns[mi].hasAttribute('data-k-mid-mode-bound')) continue;
            modeBtns[mi].setAttribute('data-k-mid-mode-bound', '1');
            (function (btn) {
                btn.addEventListener('click', function () {
                    var m = btn.getAttribute('data-k-mid-mode');
                    if (m) midComposeMode = m;
                    if (modeHost) {
                        modeHost.setAttribute('data-k-mode', m || 'composite');
                        modeHost.setAttribute('data-k-mode-i', btn.getAttribute('data-k-mode-i') || '0');
                    }
                    for (var j = 0; j < modeBtns.length; j++) {
                        var on = modeBtns[j] === btn;
                        modeBtns[j].classList.toggle('is-active', on);
                        modeBtns[j].setAttribute('aria-checked', on ? 'true' : 'false');
                    }
                    if (ta) {
                        ta.placeholder = midComposeMode === 'image'
                            ? midT('mid_img_hint', '可选：补充文字偏好；生成时将选择参考图')
                            : midT('mid_placeholder', '描述你想看的…');
                    }
                });
            })(modeBtns[mi]);
        }
        initComposerQuota(box);
        initRailQuota(box);

        /* 快捷 preset → 填入偏好并生成 */
        var presets = {
            hot: midT('mid_hot', '今日热门片单'),
            random: midT('mid_random', '随机来一场'),
            ai: midT('mid_ai', 'AI 智能推荐')
        };
        var presetBtns = box.querySelectorAll('[data-k-mid-preset]');
        for (var pi = 0; pi < presetBtns.length; pi++) {
            if (presetBtns[pi].hasAttribute('data-k-bound')) continue;
            (function (btn) {
                btn.setAttribute('data-k-bound', '1');
                btn.addEventListener('click', function () {
                    var key = btn.getAttribute('data-k-mid-preset');
                    if (key === 'hot' || key === 'random') {
                        runPresetPlay(key);
                        return;
                    }
                    var prompt = presets[key] || (btn.querySelector('span') && btn.querySelector('span').textContent) || '';
                    if (ta) {
                        ta.value = String(prompt).slice(0, 100);
                        ta.dispatchEvent(new Event('input'));
                    }
                    kanjuToast(midT('mid_preset_ok', '已套用快捷偏好'));
                    runGenerate(prompt);
                });
            })(presetBtns[pi]);
        }

        /* 发现 / 历史 / 我的 → 侧栏 */
        function openLists(kind) {
            var meta = {
                history: { title: midT('mid_hist', '历史片单'), desc: midT('mid_hist_desc', '打开已经生成的片单'), empty: midT('mid_hist_empty', '生成过的片单会出现在这里') },
                watching: { title: midT('mid_trending', '大家都在看'), desc: midT('mid_watch_desc', '查看其他用户生成的片单'), empty: midT('mid_watch_empty', '暂时还没有其他用户的片单') },
                mine: { title: midT('mid_mine', '我的午夜片单'), desc: '', empty: midT('mid_mine_empty', '生成或收藏后会出现在这里') }
            }[kind] || { title: midT('mid_tab_lists', '片单'), desc: '', empty: midT('mid_hist_empty', '暂无') };

            if (window.kanjuOverlay) window.kanjuOverlay.open('midnight-lists');
            var panel = document.querySelector('[data-k-ov="midnight-lists"]');
            if (!panel) return;
            panel.setAttribute('data-k-ml-kind', kind || 'watching');
            var titleEl = panel.querySelector('[data-k-ml-title]');
            var descEl = panel.querySelector('[data-k-ml-desc]');
            var grid = panel.querySelector('[data-k-ml-grid]');
            var empty = panel.querySelector('[data-k-ml-empty]');
            var emptyText = panel.querySelector('[data-k-ml-empty-text]');
            var more = panel.querySelector('[data-k-ml-more]');
            if (titleEl) titleEl.textContent = meta.title;
            if (descEl) {
                descEl.textContent = meta.desc;
                descEl.hidden = !meta.desc;
            }
            if (grid) {
                grid.innerHTML = '';
                grid.classList.toggle('k-midnight-ml__grid--cover', kind === 'watching');
            }
            if (empty) empty.hidden = true;
            if (emptyText) emptyText.textContent = meta.empty;
            if (more) more.hidden = true;

            function render(items) {
                if (!grid) return;
                if (!items.length) {
                    grid.innerHTML = '';
                    if (empty) empty.hidden = false;
                    return;
                }
                if (empty) empty.hidden = true;
                var mapFn = kind === 'watching' ? mlWatchCardHtml : mlCardHtml;
                grid.innerHTML = items.map(mapFn).join('');
            }

            if (kind === 'history' || kind === 'mine') {
                var hist = readHist();
                var mapped = hist.map(function (h) {
                    return {
                        id: (h.items && h.items[0] && h.items[0].id) || 0,
                        name: h.name,
                        pic: h.pic || (h.items && h.items[0] && h.items[0].pic) || '',
                        href: h.href || playUrl((h.items && h.items[0] && h.items[0].id) || 0),
                        prompt: h.prompt || ''
                    };
                });
                render(mapped);
            } else {
                // 大家都在看：必须锁在午夜分类（同伦理 tab catalog）。
                // 勿走 /api/vods——公开列表会排除午夜分类，结果变成全站热播。
                if (more) { more.hidden = false; more.textContent = midT('load_more', 'Loading…'); }
                fetch('/midnight-theater/catalog?per_page=12&page=1&order=hits', {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin'
                }).then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
                    .then(function (res) {
                        if (more) more.hidden = true;
                        var items = (res.ok && res.j && res.j.status === 'ok' && res.j.data && res.j.data.items)
                            ? res.j.data.items : [];
                        render(items.map(function (it) {
                            return {
                                id: it.id,
                                name: it.name,
                                pic: it.pic || it.pic_thumb,
                                remarks: it.remarks || '',
                                href: playUrl(it.id),
                                hits: it.hits || 0,
                                from: midT('mid_from_hot', '热播精选')
                            };
                        }));
                    })
                    .catch(function () {
                        if (more) more.hidden = true;
                        render([]);
                    });
            }
        }

        var listTriggers = scope.querySelectorAll('[data-k-mid-lists]');
        for (var li = 0; li < listTriggers.length; li++) {
            if (listTriggers[li].hasAttribute('data-k-mid-lists-bound')) continue;
            (function (el) {
                el.setAttribute('data-k-mid-lists-bound', '1');
                el.addEventListener('click', function () {
                    openLists(el.getAttribute('data-k-mid-lists') || 'watching');
                });
            })(listTriggers[li]);
        }

        var invite = scope.querySelector('.k-midnight__invite:not([data-k-bound])');
        if (invite) {
            invite.setAttribute('data-k-bound', '1');
            invite.style.cursor = 'pointer';
            invite.setAttribute('role', 'button');
            invite.addEventListener('click', function () {
                var authed = document.documentElement.getAttribute('data-k-auth') === 'user' || !!ensureBearer();
                if (!window.kanjuOverlay || typeof window.kanjuOverlay.open !== 'function') return;
                if (!authed) {
                    window.kanjuOverlay.open('login');
                    return;
                }
                window.kanjuOverlay.open('invite');
            });
        }

        /* 动态 tab：见 midnight-feed.js（分类片库 API + 竖滑播 + 聊天室评论） */

        /* 伦理 tab：插件片库 GET /midnight-theater/catalog（只含午夜分类） */
        var ethPanel = scope.querySelector('#mid-ethics, [data-k-mid-panel="ethics"]');
        if (ethPanel && !ethPanel.hasAttribute('data-k-eth-bound')) {
            ethPanel.setAttribute('data-k-eth-bound', '1');
            var ethState = { q: '', order: 'hits', area: '', year: '', anime: '' };
            var ethList = ethPanel.querySelector('[data-k-mid-eth-list]');
            var ethEmpty = ethPanel.querySelector('[data-k-mid-eth-empty]');
            var ethForm = ethPanel.querySelector('[data-k-mid-eth-search]');
            var ethQ = ethPanel.querySelector('[data-k-mid-eth-q]');

            function ethCard(it) {
                var id = it.id || 0;
                var name = it.name || '';
                var pic = it.pic || it.pic_thumb || '';
                var remarks = it.remarks || '';
                var year = it.year || '';
                var area = it.area || '';
                var sub = (year && area) ? (year + ' · ' + area) : (year || area || '');
                var href = id ? ('/play/' + id + '/1/1') : '#';
                return '<a class="k-lcard" href="' + escHtml(href) + '">' +
                    '<span class="k-lcard__poster">' +
                    '<img class="k-lcard__img" src="' + escHtml(pic) + '" alt="' + escHtml(name) + '" loading="lazy" decoding="async" onerror="this.style.opacity=.35">' +
                    (remarks ? '<span class="k-lcard__badge">' + escHtml(remarks) + '</span>' : '') +
                    '</span>' +
                    (name ? '<span class="k-lcard__title">' + escHtml(name) + '</span>' : '') +
                    (sub ? '<span class="k-lcard__meta">' + escHtml(sub) + '</span>' : '') +
                    '</a>';
            }
            function renderEth(items) {
                var list = items || [];
                if (!ethList) return;
                if (!list.length) {
                    ethList.innerHTML = '';
                    if (ethEmpty) ethEmpty.hidden = false;
                    return;
                }
                if (ethEmpty) ethEmpty.hidden = true;
                ethList.innerHTML = list.map(ethCard).join('');
            }
            function loadEth() {
                if (ethEmpty) ethEmpty.hidden = true;
                if (ethList) ethList.innerHTML = '';
                var params = ['per_page=24', 'page=1', 'order=' + encodeURIComponent(ethState.order || 'hits')];
                if (ethState.q) params.push('wd=' + encodeURIComponent(ethState.q));
                if (ethState.area) params.push('area=' + encodeURIComponent(ethState.area));
                if (ethState.year) params.push('year=' + encodeURIComponent(ethState.year));
                if (ethState.anime) params.push('anime=' + encodeURIComponent(ethState.anime));
                fetch('/midnight-theater/catalog?' + params.join('&'), {
                    headers: { 'Accept': 'application/json' },
                    credentials: 'same-origin'
                }).then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
                    .then(function (res) {
                        var items = (res.ok && res.j && res.j.status === 'ok' && res.j.data && res.j.data.items) ? res.j.data.items : [];
                        renderEth(items);
                    })
                    .catch(function () { renderEth([]); });
            }

            if (ethForm) {
                ethForm.addEventListener('submit', function (e) {
                    e.preventDefault();
                    ethState.q = ethQ ? ethQ.value.trim() : '';
                    loadEth();
                });
            }
            var orderBtns = ethPanel.querySelectorAll('[data-k-mid-eth-order]');
            for (var oi = 0; oi < orderBtns.length; oi++) {
                orderBtns[oi].addEventListener('click', function () {
                    ethState.order = this.getAttribute('data-k-mid-eth-order') || 'hits';
                    for (var j = 0; j < orderBtns.length; j++) {
                        var on = orderBtns[j] === this;
                        orderBtns[j].classList.toggle('is-active', on);
                        orderBtns[j].setAttribute('aria-pressed', on ? 'true' : 'false');
                    }
                    loadEth();
                });
            }
            var animeBtns = ethPanel.querySelectorAll('[data-k-mid-eth-anime]');
            for (var ai = 0; ai < animeBtns.length; ai++) {
                animeBtns[ai].addEventListener('click', function () {
                    ethState.anime = this.getAttribute('data-k-mid-eth-anime') || '';
                    for (var j = 0; j < animeBtns.length; j++) {
                        var on = animeBtns[j] === this;
                        animeBtns[j].classList.toggle('is-active', on);
                        animeBtns[j].setAttribute('aria-pressed', on ? 'true' : 'false');
                    }
                    loadEth();
                });
            }
            function bindEthSelect(root, onPick) {
                if (!root || root.getAttribute('data-k-eth-select-bound') === '1') return;
                root.setAttribute('data-k-eth-select-bound', '1');
                var btn = root.querySelector('.k-eth-select__btn');
                var menu = root.querySelector('.k-eth-select__menu');
                var label = root.querySelector('[data-k-eth-select-label]');
                if (!btn || !menu) return;
                function close() {
                    menu.hidden = true;
                    btn.setAttribute('aria-expanded', 'false');
                    root.classList.remove('is-open');
                }
                function place() {
                    var rect = btn.getBoundingClientRect();
                    var room = window.innerHeight - rect.bottom - 12;
                    menu.style.position = 'fixed';
                    menu.style.left = Math.max(8, rect.left) + 'px';
                    menu.style.top = (rect.bottom + 6) + 'px';
                    menu.style.width = Math.max(rect.width, 148) + 'px';
                    menu.style.maxHeight = Math.max(160, Math.min(320, room)) + 'px';
                }
                function open() {
                    var openOnes = ethPanel.querySelectorAll('[data-k-eth-select].is-open');
                    for (var i = 0; i < openOnes.length; i++) {
                        if (openOnes[i] === root) continue;
                        var otherBtn = openOnes[i].querySelector('.k-eth-select__btn');
                        var otherMenu = openOnes[i].querySelector('.k-eth-select__menu');
                        openOnes[i].classList.remove('is-open');
                        if (otherMenu) otherMenu.hidden = true;
                        if (otherBtn) otherBtn.setAttribute('aria-expanded', 'false');
                    }
                    menu.hidden = false;
                    btn.setAttribute('aria-expanded', 'true');
                    root.classList.add('is-open');
                    place();
                    var current = menu.querySelector('[role="option"].is-selected');
                    if (current && current.scrollIntoView) current.scrollIntoView({ block: 'nearest' });
                }
                btn.addEventListener('click', function (e) {
                    e.preventDefault();
                    e.stopPropagation();
                    if (root.classList.contains('is-open')) close();
                    else open();
                });
                menu.addEventListener('click', function (e) {
                    var opt = e.target.closest && e.target.closest('[role="option"]');
                    if (!opt || !menu.contains(opt)) return;
                    e.preventDefault();
                    var val = opt.getAttribute('data-value') || '';
                    root.setAttribute('data-value', val);
                    if (label) label.textContent = (opt.textContent || '').trim();
                    var opts = menu.querySelectorAll('[role="option"]');
                    for (var i = 0; i < opts.length; i++) {
                        var on = opts[i] === opt;
                        opts[i].classList.toggle('is-selected', on);
                        opts[i].setAttribute('aria-selected', on ? 'true' : 'false');
                    }
                    close();
                    onPick(val);
                });
                root.__kEthClose = close;
            }
            if (!document.documentElement.hasAttribute('data-k-eth-select-doc')) {
                document.documentElement.setAttribute('data-k-eth-select-doc', '1');
                document.addEventListener('click', function () {
                    var openOnes = document.querySelectorAll('[data-k-eth-select].is-open');
                    for (var i = 0; i < openOnes.length; i++) {
                        if (typeof openOnes[i].__kEthClose === 'function') openOnes[i].__kEthClose();
                    }
                });
                document.addEventListener('keydown', function (e) {
                    if (e.key !== 'Escape') return;
                    var openOnes = document.querySelectorAll('[data-k-eth-select].is-open');
                    for (var i = 0; i < openOnes.length; i++) {
                        if (typeof openOnes[i].__kEthClose === 'function') openOnes[i].__kEthClose();
                    }
                });
            }
            bindEthSelect(ethPanel.querySelector('[data-k-mid-eth-area]'), function (val) {
                ethState.area = val;
                loadEth();
            });
            bindEthSelect(ethPanel.querySelector('[data-k-mid-eth-year]'), function (val) {
                ethState.year = val;
                loadEth();
            });

            // 切到伦理 tab 时再拉一次（首次也预拉，避免空闪）
            loadEth();
            var ethTab = scope.querySelector('[data-k-mid-tab="ethics"]') || document.querySelector('[data-k-mid-tab="ethics"]');
            if (ethTab && !ethTab.hasAttribute('data-k-eth-tab-bound')) {
                ethTab.setAttribute('data-k-eth-tab-bound', '1');
                ethTab.addEventListener('click', function () { loadEth(); });
            }
        }
    }

    /** ═══ 以下为 reference-interactions 变更（任务 1.5–1.9 / 2.x / 5.3）的接线 ═══ */

    /** 通用 tab 组（playlists/midnight 的页签）：is-active 在同一容器内移动，纯本地视觉态。
        这些页签没有独立路由/数据（mock 形状对齐参照），不做假请求。 */
    function initTabs(root) {
        var scope = root || document;
        var tabs = scope.querySelectorAll('[data-k-tabs]:not([data-k-bound])');
        for (var i = 0; i < tabs.length; i++) {
            tabs[i].setAttribute('data-k-bound', '1');
            tabs[i].addEventListener('click', function (e) {
                e.preventDefault();
                var group = this.parentElement;
                if (!group) return;
                var all = group.querySelectorAll('[data-k-tabs]');
                for (var j = 0; j < all.length; j++) {
                    all[j].classList.toggle('is-active', all[j] === this);
                }
            });
        }
    }

    /** 首页底部分类轨：一次铺开配套 feed_type_ids（data-lulu-shell-chans + shell-only）。
        不再 IntersectionObserver / sentinel 触底加载。标题用注入的 CMS type.name；
        每个分类取 /api/vods?tid= 的真实影片。shell-only 且配置为空则整块不渲染，
        不回落全部一级分类或无 id 的全站分页。空 items 的分区不进主路径。
        段后插 1 条分类横幅，收尾把剩余横幅成对堆叠；标题行无左右翻页箭头，「更多」进 /type/{id}。 */
    function initChansStream(root) {
        var scope = root || document;
        var host = scope.querySelector('[data-k-chans]:not([data-k-chans-bound])');
        if (!host) return;
        host.setAttribute('data-k-chans-bound', '1');
        var cats = [];
        try { cats = JSON.parse(host.getAttribute('data-k-chans') || '[]') || []; } catch (e) {}
        var excludeIds = [];
        try { excludeIds = JSON.parse(host.getAttribute('data-k-chans-exclude') || '[]') || []; } catch (e) {}
        var excludeSet = {};
        for (var ei = 0; ei < excludeIds.length; ei++) {
            excludeSet[String(excludeIds[ei])] = true;
        }
        var skip = (host.getAttribute('data-k-skip') || '').split(',').filter(function (s) { return s !== ''; });
        /* 空态与结束文案由服务端按页面语言渲染（i18n.twig 九种语言）；JS 的 MSG 只有简中与英文，仅作缺省 */
        var emptyText = host.getAttribute('data-k-empty-text') || window.__kanjuLabel('sec_feed_empty', '没有数据');
        var shellOnly = host.getAttribute('data-lulu-shell-only') === '1';
        var shellChans = [];
        try { shellChans = JSON.parse(host.getAttribute('data-lulu-shell-chans') || '[]') || []; } catch (e) {}
        var insertCatBanner = host.getAttribute('data-lulu-cat-banner') === '1';
        var shellPageCursor = 0;
        var primary = [];   /* 有父级的叶子（如电影→动作片），优先触底出现 */
        var secondary = []; /* 无子节点的顶栏 mid=1（大量空壳，排后） */
        /** mid=1（或缺省）才是影片；子类优先；名称含「测试」整支丢掉；skip 只拦父级频道名；
            data-k-chans-exclude再拦午夜根+子，勿靠名字硬编码 */
        function isTestName(nm) { return /测试/.test(nm || ''); }
        function isVodMid(m) { return m === undefined || m === null || m === '' || Number(m) === 1; }
        function isExcludedId(id) { return !!excludeSet[String(id)]; }
        function pushLeaf(bucket, c) {
            if (!c || !c.id) return;
            if (isExcludedId(c.id)) return;
            var nm = c.name || '';
            if (isTestName(nm)) return;
            if (skip.indexOf(nm) !== -1) return;
            if (!isVodMid(c.mid)) return;
            bucket.push({ id: c.id, name: nm });
        }
        for (var i = 0; i < cats.length; i++) {
            var c = cats[i];
            if (!c) continue;
            if (isExcludedId(c.id)) continue;
            if (isTestName(c.name)) continue;
            if (!isVodMid(c.mid)) continue;
            var kids = c.children || [];
            if (kids.length) {
                for (var j = 0; j < kids.length; j++) pushLeaf(primary, kids[j]);
            } else {
                pushLeaf(secondary, c);
            }
        }
        function flattenLeaves() {
            var out = [];
            function walk(list) {
                for (var i = 0; i < list.length; i++) {
                    var c = list[i];
                    if (!c || !c.id) continue;
                    if (isExcludedId(c.id)) continue;
                    if (isTestName(c.name)) continue;
                    if (!isVodMid(c.mid)) continue;
                    var kids = c.children || [];
                    if (kids.length) walk(kids);
                    else out.push({ id: c.id, name: c.name || '' });
                }
            }
            walk(cats);
            return out;
        }
        var leaves = flattenLeaves();
        var byName = {};
        for (var li = 0; li < leaves.length; li++) {
            byName[leaves[li].name] = leaves[li];
        }
        var queue = [];
        if (shellChans.length) {
            for (var si = 0; si < shellChans.length; si++) {
                var raw = shellChans[si];
                var sn = typeof raw === 'string' ? raw : ((raw && raw.name) || '');
                var sid = '';
                if (raw && typeof raw === 'object' && raw.id !== undefined && raw.id !== null && String(raw.id) !== '' && Number(raw.id) > 0) {
                    sid = String(raw.id);
                }
                /* 只收有明确 tid 的配置项；标题用服务端下发的 CMS 名。不按写死名回落，不走全站分页。 */
                if (!sid || !sn) continue;
                queue.push({ id: sid, name: sn, shell: true, trend: si === 0 });
            }
            if (!shellOnly) {
                for (var pi = 0; pi < primary.length; pi++) {
                    if (shellChans.indexOf(primary[pi].name) === -1) queue.push(primary[pi]);
                }
                for (var qi = 0; qi < secondary.length; qi++) {
                    if (shellChans.indexOf(secondary[qi].name) === -1) queue.push(secondary[qi]);
                }
            }
        } else if (!shellOnly) {
            queue = primary.concat(secondary);
        }
        if (!queue.length) return;

        /* 首页一次铺开：不挂 sentinel，不写「加载更多 / 没有更多」。 */

        /* 分类横幅：只用隐藏模板里已配的独特条目，用尽即止。空则不插入、不回落、不演示、不克隆铺满。 */
        var catBannerQueue = [];
        (function collectCatBannerTemplates() {
            if (!insertCatBanner) return;
            var box = document.querySelector('[data-lulu-cat-banner-tpl]');
            if (!box) return;
            var nodes = box.querySelectorAll('.lulu-ad-slot--cat-banner, .v3-home__category-banner');
            for (var ti = 0; ti < nodes.length; ti++) {
                catBannerQueue.push(nodes[ti]);
            }
        })();

        function takeCatBannerInner() {
            if (!catBannerQueue.length) return null;
            var tpl = catBannerQueue.shift();
            var clone = tpl.cloneNode(true);
            clone.removeAttribute('id');
            clone.hidden = false;
            clone.setAttribute('data-lulu-cat-banner-clone', '1');
            if (clone.classList && clone.classList.contains('v3-home__category-banner-row')) {
                clone.classList.remove('v3-home__category-banner-row');
            }
            if (clone.classList && !clone.classList.contains('v3-home__category-banner')) {
                clone.classList.add('v3-home__category-banner');
            }
            return clone;
        }

        function insertBannerRow(inners) {
            if (!inners || !inners.length) return;
            var row = document.createElement('div');
            row.className = 'v3-home__category-banner-row';
            for (var ri = 0; ri < inners.length; ri++) row.appendChild(inners[ri]);
            host.appendChild(row);
        }

        /** 段后：至多 1 条独特横幅，独立行（≥900px 由 :only-child 拉满）。素材用尽则跳过。 */
        function insertMidCatBanner() {
            if (!insertCatBanner) return;
            var inner = takeCatBannerInner();
            if (inner) insertBannerRow([inner]);
        }

        /** 尾部：剩余独特条目成对堆叠；奇数最后一行 :only-child 拉满。 */
        function flushTailCatBanners() {
            if (!insertCatBanner) return;
            while (catBannerQueue.length >= 2) {
                insertBannerRow([takeCatBannerInner(), takeCatBannerInner()]);
            }
            if (catBannerQueue.length === 1) {
                insertBannerRow([takeCatBannerInner()]);
            }
        }

        function buildRail(cat, d) {
            var items = (d && d.items) || [];
            var emptyTxt = emptyText;
            var more = items.length >= 12 ? '1' : '0';
            var isTrend = !!cat.trend;
            var secCls = 'k-sec k-sec--feed' + (isTrend ? ' k-sec--trend' : ' k-sec--landscape');
            var tidAttr = cat.id ? (' data-k-rail-tid="' + escHtml(cat.id) + '"') : '';
            var html = '<section class="' + secCls + '" data-k-chans-rail="' + escHtml(cat.id || cat.name) + '"'
                + ' data-k-rail="1" data-k-rail-page="1" data-k-rail-per="12" data-k-rail-order="time"'
                + tidAttr + ' data-k-rail-more="' + more + '">'
                + '<div class="k-sec__head"><div><h2 class="k-sec__title">' + escHtml(cat.name) + '</h2></div>'
                + '<div class="k-sec__tools">'
                + (cat.id
                    ? ('<a class="k-sec__more lulu-sec__more" href="/type/' + encodeURIComponent(String(cat.id)) + '">更多 <span class="lulu-sec__more-chevron" aria-hidden="true"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" width="14" height="14"><path fill-rule="evenodd" d="M16.28 11.47a.75.75 0 0 1 0 1.06l-7.5 7.5a.75.75 0 0 1-1.06-1.06L14.69 12 7.72 5.03a.75.75 0 0 1 1.06-1.06l7.5 7.5Z" clip-rule="evenodd"/></svg></span></a>')
                    : '')
                + '</div></div>'
                + '<div class="k-cards" role="list">';
            if (!items.length) {
                html += '<p class="k-cards__empty k-rail-empty" role="status">' + escHtml(emptyTxt) + '</p>';
            }
            for (var i = 0; i < items.length; i++) {
                html += feedRailCardHtml(items[i], i);
            }
            html += '</div></section>';
            var row = document.createElement('div');
            row.innerHTML = html;
            return row.firstChild;
        }

        /** 通用加载提示（不带分类名，避免空分类连闪错误 title） */

        function loadAllCats() {
            var pending = queue.slice();
            queue = [];
            var jobs = [];
            for (var ji = 0; ji < pending.length; ji++) {
                var cat = pending[ji];
                var qs;
                if (cat.shellFallback || !cat.id) {
                    shellPageCursor += 1;
                    qs = 'per_page=12&page=' + shellPageCursor + '&order=time';
                } else {
                    qs = 'tid=' + encodeURIComponent(cat.id) + '&per_page=12&page=1&order=time';
                }
                jobs.push((function (catRef, query) {
                    return fetch('/api/vods?' + query, { credentials: 'same-origin' })
                        .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
                        .then(function (j) { return { cat: catRef, d: (j && j.data) || {} }; })
                        .catch(function () { return { cat: catRef, d: { items: [] } }; });
                })(cat, qs));
            }
            Promise.all(jobs).then(function (results) {
                if (!host.isConnected && !(host.ownerDocument && host.ownerDocument.contains(host))) return;
                for (var i = 0; i < results.length; i++) {
                    var cat = results[i].cat;
                    var d = results[i].d;
                    var items = d.items || [];
                    /* 壳层送审：空态分区不进主路径 */
                    if (!items.length && (shellOnly || cat.shell)) continue;
                    var rail = buildRail(cat, d);
                    host.appendChild(rail);
                    insertMidCatBanner();
                    if (items.length) initSectionArrows(rail);
                }
                flushTailCatBanners();
            });
        }

        loadAllCats();
    }

    /** 动作行「选集」tab：切回选集面板（隐藏投屏/讨论/反馈/详情）。展开留给 expand 按钮。 */
    function initEpsTab(root) {
        var scope = root || document;
        var tabs = scope.querySelectorAll('[data-k-eps-tab]:not([data-k-bound])');
        for (var i = 0; i < tabs.length; i++) {
            tabs[i].setAttribute('data-k-bound', '1');
            tabs[i].addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                var aside = document.querySelector('.k-aside');
                if (!aside) return;
                asideRemoveExtraPanels(aside);
                aside.removeAttribute('data-k-panel');
                var nav = aside.querySelector('.k-aside__tabs');
                if (nav) {
                    var all = nav.querySelectorAll('a');
                    for (var j = 0; j < all.length; j++) all[j].removeAttribute('aria-current');
                }
                this.setAttribute('aria-current', 'page');
                var grid = document.querySelector('[data-k-eps-grid]');
                if (grid) {
                    try { grid.scrollIntoView({ behavior: 'smooth', block: 'nearest' }); } catch (ex) {}
                }
            });
        }
    }

    function asideHideEl(el) {
        if (!el) return;
        el.hidden = true;
        el.setAttribute('hidden', '');
    }
    function asideShowEl(el) {
        if (!el) return;
        el.hidden = false;
        el.removeAttribute('hidden');
    }
    function asideRemoveExtraPanels(aside) {
        asideHideEl(aside.querySelector('[data-k-info]'));
        asideHideEl(aside.querySelector('[data-k-cast-panel]'));
        asideHideEl(aside.querySelector('[data-k-talk-panel]'));
        asideHideEl(aside.querySelector('[data-k-fb-panel]'));
    }
    function asideSetTab(aside, sel) {
        var nav = aside.querySelector('.k-aside__tabs');
        if (!nav) return;
        var all = nav.querySelectorAll('a');
        for (var i = 0; i < all.length; i++) all[i].removeAttribute('aria-current');
        var el = nav.querySelector(sel);
        if (el) el.setAttribute('aria-current', 'page');
    }

    /** 讨论面板：GET/POST /api/comments（头像/列表/发帖），对照源站 movie-comment-panel。 */
    function initTalkComments(root) {
        var scope = root || document;
        var panels = [];
        if (scope.querySelectorAll) {
            panels = Array.prototype.slice.call(scope.querySelectorAll('[data-k-talk-panel][data-k-cm-rid], [data-k-ov="comment"]'));
        }
        if (!panels.length) {
            var one = document.querySelector('[data-k-talk-panel][data-k-cm-rid], #k-ov-comment');
            if (one) panels = [one];
        }
        for (var i = 0; i < panels.length; i++) bindTalkComments(panels[i]);
        // 首屏刷新角标总数（不打开面板）；rid<=0 时 loadTalkComments 会直接 return
        for (var j = 0; j < panels.length; j++) {
            if (panels[j].getAttribute('data-k-cm-boot') !== '1') {
                panels[j].setAttribute('data-k-cm-boot', '1');
                // 短剧页：用当前激活条的 vod id 预填 rid，角标与真评论对齐
                if (panels[j].getAttribute('data-k-ov') === 'comment') {
                    syncCommentOverlayRid(panels[j], null);
                }
                loadTalkComments(panels[j], { silent: true });
            }
        }
    }

    /** 短剧/触发器 → 评论弹层 data-k-cm-rid */
    function syncCommentOverlayRid(panel, triggerEl) {
        if (!panel) return 0;
        var rid = 0;
        var slide = document.querySelector('[data-k-short-slide].is-active, [data-k-sd] [data-k-short-slide].is-active');
        if (slide) rid = parseInt(slide.getAttribute('data-vod-id'), 10) || 0;
        if (!rid && triggerEl) {
            rid = parseInt(triggerEl.getAttribute('data-k-cm-rid') || triggerEl.getAttribute('data-vod-id'), 10) || 0;
            var host = triggerEl.closest && triggerEl.closest('[data-vod-id], [data-k-sd]');
            if (!rid && host) rid = parseInt(host.getAttribute('data-vod-id') || host.getAttribute('data-short-id'), 10) || 0;
        }
        if (!rid) {
            var sd = document.querySelector('[data-k-sd][data-short-id]');
            if (sd) rid = parseInt(sd.getAttribute('data-short-id'), 10) || 0;
        }
        if (rid > 0) panel.setAttribute('data-k-cm-rid', String(rid));
        if (!panel.getAttribute('data-k-cm-mid')) panel.setAttribute('data-k-cm-mid', '1');
        return rid;
    }

    function talkCmEscAttr(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/"/g, '&quot;')
            .replace(/</g, '&lt;').replace(/>/g, '&gt;');
    }
    function talkCmEscText(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;')
            .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }
    function talkCmRelTime(iso) {
        var s = String(iso || '').trim();
        if (!s) return '';
        var d = new Date(s.replace(/-/g, '/'));
        if (isNaN(d.getTime())) return s;
        var diff = Math.floor((Date.now() - d.getTime()) / 1000);
        if (diff < 60) return '刚刚';
        if (diff < 3600) return Math.floor(diff / 60) + ' 分钟前';
        if (diff < 86400) return Math.floor(diff / 3600) + ' 小时前';
        if (diff < 86400 * 30) return Math.floor(diff / 86400) + ' 天前';
        var m = d.getMonth() + 1, day = d.getDate();
        return d.getFullYear() + '-' + (m < 10 ? '0' : '') + m + '-' + (day < 10 ? '0' : '') + day;
    }
    function talkCmEmReplace(html) {
        return String(html == null ? '' : html).replace(/\[em:(\d{1,})?\]/g, '<img src="/static/images/face/$1.gif" alt="" border="0">');
    }
    /** API content 经 GbookText::restore 后仍是实体转义文本（如 &lt;b&gt;）；解码一层再白名单渲染 */
    function talkCmDecodeEntities(s) {
        var ta = document.createElement('textarea');
        ta.innerHTML = String(s == null ? '' : s);
        return ta.value;
    }
    /**
     * 安全 HTML：允许 b/strong/i/em/u/br/p/span + 表情 img（仅 /static/images/face/N.gif）
     * 先实体解码，再 DOM 白名单，防 XSS。
     */
    function talkCmSanitizeHtml(raw) {
        var decoded = talkCmDecodeEntities(raw);
        var withEm = talkCmEmReplace(decoded);
        var wrap = document.createElement('div');
        wrap.innerHTML = withEm;
        var allowed = { B: 1, STRONG: 1, I: 1, EM: 1, U: 1, BR: 1, P: 1, SPAN: 1, IMG: 1 };
        function scrub(node) {
            var kids = Array.prototype.slice.call(node.childNodes);
            for (var i = 0; i < kids.length; i++) {
                var c = kids[i];
                if (c.nodeType === 3) continue;
                if (c.nodeType !== 1) { node.removeChild(c); continue; }
                var tag = c.tagName;
                if (!allowed[tag]) {
                    while (c.firstChild) node.insertBefore(c.firstChild, c);
                    node.removeChild(c);
                    continue;
                }
                var attrs = Array.prototype.slice.call(c.attributes || []);
                for (var a = 0; a < attrs.length; a++) {
                    var name = attrs[a].name;
                    var val = attrs[a].value || '';
                    if (tag === 'IMG') {
                        if (name === 'src' && /^\/static\/images\/face\/\d+\.gif$/i.test(val)) continue;
                        if (name === 'alt' || name === 'border' || name === 'width' || name === 'height') continue;
                    }
                    c.removeAttribute(name);
                }
                if (tag === 'IMG' && !c.getAttribute('src')) {
                    node.removeChild(c);
                    continue;
                }
                scrub(c);
            }
        }
        scrub(wrap);
        return wrap.innerHTML;
    }
    function talkCmLevelMeta(item) {
        var isVip = !!(item && (item.is_vip === true || item.is_vip === 1 || item.is_vip === '1'));
        var gid = parseInt(item && item.group_id, 10);
        if (!isVip && isFinite(gid) && gid >= 3) isVip = true;
        var iconKey = String((item && (item.level_icon_key || item.level_icon)) || '').trim();
        var title = String((item && (item.level_title || item.group_name)) || '').trim();
        if (!iconKey) {
            if (isVip) { iconKey = 'jindan-1'; title = title || 'VIP会员'; }
            else if (isFinite(gid) && gid >= 2) { iconKey = 'lianqi-1'; title = title || '默认会员'; }
            else if ((item && item.user_id) > 0) { iconKey = 'lianqi-1'; title = title || '会员'; }
            else { iconKey = ''; title = title || '游客'; }
        }
        if (!title) {
            if (iconKey.indexOf('jindan') === 0) title = '金丹';
            else if (iconKey.indexOf('yuanying') === 0) title = '元婴';
            else if (iconKey.indexOf('huashen') === 0) title = '化神';
            else if (iconKey.indexOf('zhuji') === 0) title = '筑基';
            else if (iconKey.indexOf('lianqi') === 0) title = '练气';
            else title = isVip ? 'VIP会员' : '会员';
        }
        return { isVip: isVip, iconKey: iconKey, title: title };
    }
    function talkCmBuildItem(item, isReply) {
        var name = item.user_name || '游客';
        var portrait = String(item.user_portrait || '').trim();
        var portraitPath = portrait.split(/[?#]/)[0].replace(/^https?:\/\/[^/]+/i, '');
        var defaultPortrait = !portrait || ['/static_new/images/touxiang.png', '/static/images/touxiang.png', '/theme/default/images/member/touxiang.png'].indexOf(portraitPath) >= 0;
        var content = talkCmSanitizeHtml(item.content || '');
        var time = talkCmRelTime(item.created_at);
        var up = item.up || 0;
        var replyCount = parseInt(item.reply_count, 10) || 0;
        var lv = talkCmLevelMeta(item);
        var avatarInner = !defaultPortrait
            ? '<img class="k-cm__avatar-img" src="' + talkCmEscAttr(portrait) + '" alt="" loading="lazy" decoding="async">'
            : '<svg class="k-cm__avatar-fallback" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21v-2a8 8 0 0 1 16 0v2"/></svg>';
        // API only accepts a visible top-level parent; nested reply buttons retain that thread.
        var replyPid = parseInt(item.pid, 10) > 0 ? item.pid : item.id;
        var cls = 'k-cm__item' + (isReply ? ' k-cm__item--reply' : '') + (lv.isVip ? ' k-cm__item--vip' : '');
        var badge = lv.iconKey
            ? ('<span class="k-cm__badge' + (lv.isVip ? ' k-cm__badge--vip' : '') + '" data-level-icon="' + talkCmEscAttr(lv.iconKey) + '">' +
               '<i class="k-cm__badge-dot" aria-hidden="true"></i>' + talkCmEscText(lv.title) + '</span>')
            : '<span class="k-cm__badge k-cm__badge--guest">游客</span>';
        var joinLabel = (!isReply && replyCount > 0) ? (replyCount + ' 条回复') : '参与讨论';
        // ：昵称已是「游客」时不再叠游客徽标，避免「游客游客」
        var nameTrim = String(name || '').trim();
        if (!lv.iconKey && (/^游客/.test(nameTrim) || /^guest$/i.test(nameTrim))) {
            badge = '';
        }
        return (
            '<article class="' + cls + '" data-k-cm-id="' + talkCmEscAttr(item.id) + '"' +
            (lv.iconKey ? ' data-level-icon="' + talkCmEscAttr(lv.iconKey) + '"' : '') +
            (lv.isVip ? ' data-k-cm-vip="1"' : '') + '>' +
            '<div class="k-cm__main">' +
            '<div class="k-cm__avatar' + (defaultPortrait ? ' k-cm__avatar--default' : '') + '" aria-hidden="true">' + avatarInner + '</div>' +
            '<div class="k-cm__body">' +
            '<div class="k-cm__head">' +
            '<span class="k-cm__name">' + talkCmEscText(name) + '</span>' +
            badge +
            '<time class="k-cm__time" datetime="' + talkCmEscAttr(item.created_at || '') + '">' + talkCmEscText(time) + '</time>' +
            '</div>' +
            '<div class="k-cm__text">' + content + '</div>' +
            '<div class="k-cm__foot">' +
            '<button type="button" class="k-cm__join" data-k-cm-join="' + talkCmEscAttr(replyPid) + '">' + talkCmEscText(joinLabel) + '</button>' +
            '<div class="k-cm__actions">' +
            '<button type="button" class="k-cm__act" data-k-cm-like="' + talkCmEscAttr(item.id) + '" aria-label="点赞">' +
            '<svg viewBox="0 0 24 24" width="14" height="14" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="1.8" d="M12 20s-7-4.35-7-10a4 4 0 0 1 7-2.5A4 4 0 0 1 19 10c0 5.65-7 10-7 10z"/></svg>' +
            '<span data-k-cm-like-n>' + talkCmEscText(up) + '</span></button>' +
            '<button type="button" class="k-cm__act" data-k-cm-reply="' + talkCmEscAttr(replyPid) + '" data-k-cm-reply-name="' + talkCmEscAttr(name) + '" aria-label="回复">' +
            '<svg viewBox="0 0 24 24" width="14" height="14" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" d="M9 14 4 9l5-5"/><path fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" d="M4 9h10a6 6 0 0 1 0 12h-2"/></svg>' +
            '<span>回复</span></button>' +
            '</div></div></div></div></article>'
        );
    }
    function talkCmBuildThread(item) {
        var html = talkCmBuildItem(item, false);
        var replies = item.replies || [];
        var replyCount = parseInt(item.reply_count, 10) || replies.length;
        if (!replies.length && replyCount <= 0) return html;
        var rid = talkCmEscAttr(item.id);
        var repliesHtml = '';
        for (var r = 0; r < replies.length; r++) {
            repliesHtml += talkCmBuildItem(replies[r], true);
        }
        // 单条回复：直接展示，不画「展开 1 条回复」；≥2 条才折叠
        var n = Math.max(replyCount, replies.length);
        var autoExpand = n <= 1;
        html += '<div class="k-cm__thread" data-k-cm-thread="' + rid + '">';
        if (!autoExpand) {
            html += '<button type="button" class="k-cm__toggle" data-k-cm-toggle="' + rid + '" aria-expanded="false">' +
                '展开 ' + talkCmEscText(n) + ' 条回复</button>';
        }
        html += '<div class="k-cm__replies" data-k-cm-replies="' + rid + '"' +
            (autoExpand ? '' : ' hidden') + '>' +
            (repliesHtml || '<p class="k-cm__replies-empty">暂无公开回复</p>') +
            '</div></div>';
        return html;
    }
    function talkCmUpdateBadge(total) {
        var n = parseInt(total, 10);
        if (!isFinite(n) || n < 0) n = 0;
        var badge = document.querySelector('[data-k-talk-badge]');
        if (badge) badge.textContent = '讨论(' + n + ')';
        var titles = document.querySelectorAll('[data-k-cm-title]');
        for (var ti = 0; ti < titles.length; ti++) titles[ti].textContent = '讨论 (' + n + ')';
        var sdBadge = document.querySelector('[data-k-sd-badge]');
        var sdBtn = document.querySelector('[data-k-sd-comment-count]');
        if (sdBadge) {
            sdBadge.textContent = String(n);
            sdBadge.hidden = n <= 0;
        }
        if (sdBtn) {
            sdBtn.setAttribute('data-k-sd-comment-count', String(n));
            sdBtn.setAttribute('aria-label', '评论 · ' + n + ' 条');
            sdBtn.setAttribute('title', '评论 · ' + n + ' 条');
        }
        // 同步当前激活短剧 slide 的 data-comment-count，竖滑切条时角标一致
        var slide = document.querySelector('[data-k-short-slide].is-active');
        if (slide) slide.setAttribute('data-comment-count', String(n));
    }
    function talkCmRefreshCaptcha(panel) {
        if (!panel || panel.getAttribute('data-k-cm-verify') !== '1') return;
        var img = panel.querySelector('[data-k-cm-captcha-img]');
        var idInput = panel.querySelector('[data-k-cm-captcha-id]');
        var codeInput = panel.querySelector('[data-k-cm-captcha-code]');
        if (!img) return;
        fetch('/api/captcha', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json().catch(function () { return null; }); })
            .then(function (j) {
                var d = j && j.status === 'ok' ? j.data : null;
                if (!d || !d.image) { img.removeAttribute('src'); return; }
                img.src = d.image;
                if (idInput) idInput.value = d.captcha_id || '';
                if (codeInput) codeInput.value = '';
            }).catch(function () { img.removeAttribute('src'); });
    }
    function loadTalkComments(panel, opts) {
        opts = opts || {};
        if (!panel) return;
        var mid = parseInt(panel.getAttribute('data-k-cm-mid'), 10) || 1;
        var rid = parseInt(panel.getAttribute('data-k-cm-rid'), 10) || 0;
        if (rid <= 0) return;
        var list = panel.querySelector('[data-k-cm-list]');
        if (!list) return;
        if (!opts.silent) list.setAttribute('data-k-cm-loading', '1');
        var url = '/api/comments?mid=' + encodeURIComponent(mid) +
            '&rid=' + encodeURIComponent(rid) + '&page=1&per_page=20';
        fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json().catch(function () { return null; }); })
            .then(function (j) {
                list.removeAttribute('data-k-cm-loading');
                if (!j || j.status !== 'ok' || !j.data) return;
                var items = j.data.items || [];
                var total = (j.data.pagination && j.data.pagination.total != null)
                    ? j.data.pagination.total : items.length;
                talkCmUpdateBadge(total);
                if (opts.silent && panel.hidden) {
                    // 仅刷新角标，不动列表 DOM（避免未打开时闪空态）
                    panel.setAttribute('data-k-cm-total', String(total));
                    return;
                }
                var emptyHtml =
                    '<div class="k-talk__empty" data-k-cm-empty>' +
                    '<p class="k-talk__empty-title">还没有公开讨论</p>' +
                    '<p class="k-talk__empty-desc">写下第一句观后感。</p></div>';
                if (!items.length) {
                    list.innerHTML = emptyHtml;
                    return;
                }
                var html = '';
                for (var i = 0; i < items.length; i++) {
                    html += talkCmBuildThread(items[i]);
                }
                list.innerHTML = html;
                panel.setAttribute('data-k-cm-total', String(total));
            })
            .catch(function () { list.removeAttribute('data-k-cm-loading'); });
    }
    function submitTalkComment(panel) {
        if (!panel) return;
        var input = panel.querySelector('[data-k-cm-input]');
        var btn = panel.querySelector('[data-k-cm-submit]');
        var text = input ? String(input.value || '').trim() : '';
        if (!text) {
            kanjuToast(window.__kanjuT('toast_comment_empty'));
            if (input) input.focus();
            return;
        }
        var mid = parseInt(panel.getAttribute('data-k-cm-mid'), 10) || 1;
        var rid = parseInt(panel.getAttribute('data-k-cm-rid'), 10) || 0;
        if (rid <= 0) {
            kanjuToast(window.__kanjuT('toast_comment_fail'));
            return;
        }
        var replyPid = parseInt(panel.getAttribute('data-k-cm-reply-pid'), 10) || 0;
        var payload = { mid: mid, rid: rid, pid: replyPid > 0 ? replyPid : 0, content: text };
        if (panel.getAttribute('data-k-cm-verify') === '1') {
            var codeEl = panel.querySelector('[data-k-cm-captcha-code]');
            var idEl = panel.querySelector('[data-k-cm-captcha-id]');
            var code = codeEl ? String(codeEl.value || '').trim() : '';
            if (!code) {
                kanjuToast(window.__kanjuT('toast_comment_captcha'));
                if (codeEl) codeEl.focus();
                return;
            }
            payload.captcha_code = code;
            payload.captcha_id = idEl ? idEl.value : '';
        }
        if (btn && btn.getAttribute('data-k-cm-busy') === '1') return;
        if (btn) btn.setAttribute('data-k-cm-busy', '1');
        var headers = { 'Content-Type': 'application/json', 'Accept': 'application/json' };
        if (window.__kanjuBearer) headers['Authorization'] = 'Bearer ' + window.__kanjuBearer;
        fetch('/api/comments', {
            method: 'POST',
            credentials: 'same-origin',
            headers: headers,
            body: JSON.stringify(payload)
        }).then(function (r) {
            return r.json().catch(function () { return null; }).then(function (j) {
                return { ok: r.ok, status: r.status, j: j };
            });
        }).then(function (res) {
            if (btn) btn.removeAttribute('data-k-cm-busy');
            if (res.ok && res.j && res.j.status === 'ok') {
                var pending = res.j.data && parseInt(res.j.data.status, 10) === 0;
                if (input) input.value = '';
                panel.removeAttribute('data-k-cm-reply-pid');
                var hint = panel.querySelector('[data-k-cm-reply-hint]');
                if (hint) { hint.hidden = true; hint.textContent = ''; }
                talkCmRefreshCaptcha(panel);
                if (pending) {
                    kanjuToast('评论已提交，等待审核');
                } else {
                    kanjuToast(window.__kanjuT('toast_comment_ok'));
                    loadTalkComments(panel);
                }
                return;
            }
            if (res.status === 401 || (res.j && res.j.error === 'unauthenticated')) {
                kanjuToast(window.__kanjuT('login_required'));
                if (typeof openLoginOverlay === 'function') openLoginOverlay('login');
                else if (window.kanjuOverlay) window.kanjuOverlay.open('login');
                return;
            }
            var msg = (res.j && res.j.message) || window.__kanjuT('toast_comment_fail');
            kanjuToast(msg);
            talkCmRefreshCaptcha(panel);
        }).catch(function () {
            if (btn) btn.removeAttribute('data-k-cm-busy');
            kanjuToast(window.__kanjuT('toast_comment_fail'));
            talkCmRefreshCaptcha(panel);
        });
    }
    function bindTalkComments(panel) {
        if (!panel || panel.getAttribute('data-k-cm-bound') === '1') return;
        panel.setAttribute('data-k-cm-bound', '1');
        // The comment drawer follows the visible viewport when the mobile keyboard opens.
        if (panel.id === 'k-ov-comment' && window.visualViewport) {
            var viewport = window.visualViewport;
            var syncCommentViewport = function () {
                panel.style.setProperty('--k-comment-vv-height', viewport.height + 'px');
                panel.style.setProperty('--k-comment-vv-top', viewport.offsetTop + 'px');
            };
            viewport.addEventListener('resize', syncCommentViewport);
            viewport.addEventListener('scroll', syncCommentViewport);
            syncCommentViewport();
        }
        var send = panel.querySelector('[data-k-cm-submit]');
        if (send) {
            send.addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                submitTalkComment(panel);
            });
        }
        var input = panel.querySelector('[data-k-cm-input]');
        if (input) {
            input.addEventListener('keydown', function (e) {
                if (e.key === 'Enter' && !e.shiftKey) {
                    e.preventDefault();
                    submitTalkComment(panel);
                }
            });
        }
        var capImg = panel.querySelector('[data-k-cm-captcha-img]');
        if (capImg) {
            capImg.addEventListener('click', function () { talkCmRefreshCaptcha(panel); });
            talkCmRefreshCaptcha(panel);
        }

        // 列表交互：展开/收起回复、点赞、回复、参与讨论（事件委托）
        var list = panel.querySelector('[data-k-cm-list]');
        if (list && list.getAttribute('data-k-cm-actions') !== '1') {
            list.setAttribute('data-k-cm-actions', '1');
            list.addEventListener('click', function (e) {
                var t = e.target;
                if (!t || !t.closest) return;
                var toggle = t.closest('[data-k-cm-toggle]');
                if (toggle) {
                    e.preventDefault();
                    var tid = toggle.getAttribute('data-k-cm-toggle');
                    var box = list.querySelector('[data-k-cm-replies="' + tid + '"]');
                    if (!box) return;
                    var open = box.hidden;
                    box.hidden = !open;
                    toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
                    var n = box.querySelectorAll('.k-cm__item').length;
                    toggle.textContent = open ? '收起回复' : ('展开 ' + n + ' 条回复');
                    return;
                }
                var likeBtn = t.closest('[data-k-cm-like]');
                if (likeBtn) {
                    e.preventDefault();
                    if (likeBtn.getAttribute('data-busy') === '1') return;
                    var lid = likeBtn.getAttribute('data-k-cm-like');
                    likeBtn.setAttribute('data-busy', '1');
                    var headers = { 'Content-Type': 'application/json', 'Accept': 'application/json' };
                    if (window.__kanjuBearer) headers['Authorization'] = 'Bearer ' + window.__kanjuBearer;
                    fetch('/api/comments/' + encodeURIComponent(lid) + '/vote', {
                        method: 'POST', credentials: 'same-origin', headers: headers,
                        body: JSON.stringify({ direction: 'up' })
                    }).then(function (r) {
                        likeBtn.removeAttribute('data-busy');
                        if (r.status === 401) {
                            kanjuToast(window.__kanjuT('login_required'));
                            if (typeof openLoginOverlay === 'function') openLoginOverlay('login');
                            else if (window.kanjuOverlay) window.kanjuOverlay.open('login');
                            return;
                        }
                        if (!r.ok && r.status !== 204) { kanjuToast('点赞失败'); return; }
                        likeBtn.classList.add('is-on');
                        var nEl = likeBtn.querySelector('[data-k-cm-like-n]');
                        if (nEl) nEl.textContent = String((parseInt(nEl.textContent, 10) || 0) + 1);
                    }).catch(function () {
                        likeBtn.removeAttribute('data-busy');
                        kanjuToast('点赞失败');
                    });
                    return;
                }
                var replyBtn = t.closest('[data-k-cm-reply], [data-k-cm-join]');
                if (replyBtn) {
                    e.preventDefault();
                    var pid = replyBtn.getAttribute('data-k-cm-reply') || replyBtn.getAttribute('data-k-cm-join');
                    var rname = replyBtn.getAttribute('data-k-cm-reply-name') || '';
                    panel.setAttribute('data-k-cm-reply-pid', String(pid || '0'));
                    var hint = panel.querySelector('[data-k-cm-reply-hint]');
                    if (hint) {
                        hint.hidden = false;
                        hint.innerHTML = '回复 <b>' + talkCmEscText(rname || ('#' + pid)) + '</b> <button type="button" class="k-cm__reply-cancel" data-k-cm-reply-cancel>取消</button>';
                    }
                    var inp = panel.querySelector('[data-k-cm-input]');
                    if (inp) { inp.focus(); inp.placeholder = rname ? ('回复 @' + rname) : '写一句回复'; }
                    // 若点「N 条回复/参与讨论」且有折叠区，顺带展开
                    var tog = list.querySelector('[data-k-cm-toggle="' + pid + '"]');
                    var box2 = list.querySelector('[data-k-cm-replies="' + pid + '"]');
                    if (tog && box2 && box2.hidden) tog.click();
                    return;
                }
            });
        }
        panel.addEventListener('click', function (e) {
            var c = e.target && e.target.closest && e.target.closest('[data-k-cm-reply-cancel]');
            if (!c) return;
            e.preventDefault();
            panel.removeAttribute('data-k-cm-reply-pid');
            var hint = panel.querySelector('[data-k-cm-reply-hint]');
            if (hint) { hint.hidden = true; hint.textContent = ''; }
            var inp = panel.querySelector('[data-k-cm-input]');
            if (inp) inp.placeholder = '写一句刚看完的感受';
        });

        // 对外暴露刷新，供切到讨论 tab 时调用
        panel._kLoadComments = function () { loadTalkComments(panel); };
    }

    window.kanjuTalk = {
        load: loadTalkComments,
        bind: bindTalkComments,
        updateBadge: talkCmUpdateBadge,
        syncRid: syncCommentOverlayRid,
        openOverlay: function (triggerEl) {
            var panel = document.getElementById('k-ov-comment') || document.querySelector('[data-k-ov="comment"]');
            if (!panel) return;
            syncCommentOverlayRid(panel, triggerEl || null);
            bindTalkComments(panel);
            if (window.kanjuOverlay && window.kanjuOverlay.open) {
                window.kanjuOverlay.open('comment', undefined, triggerEl || null);
            } else {
                panel.hidden = false;
                loadTalkComments(panel);
            }
        }
    };

        /** 讨论 / 反馈 inline 面板 + FAB 快捷切反馈（对照源站右侧栏切 panel，不弹层）。 */
    function initTalkFeedbackPanels(root) {
        var scope = root || document;
        var aside = scope.querySelector ? scope.querySelector('.k-aside') : null;
        if (!aside && scope.classList && scope.classList.contains('k-aside')) aside = scope;
        if (!aside) aside = document.querySelector('.k-aside');
        if (!aside) {
            // 仍绑定全局 FAB（详情/404）
        } else if (aside.getAttribute('data-k-tf-bound') !== '1') {
            aside.setAttribute('data-k-tf-bound', '1');
            var talkTab = aside.querySelector('[data-k-talk-tab]');
            var fbTab = aside.querySelector('[data-k-fb-tab]');
            var talkPanel = aside.querySelector('[data-k-talk-panel]');
            var fbPanel = aside.querySelector('[data-k-fb-panel]');

            function showTalk(e) {
                if (e) { e.preventDefault(); e.stopPropagation(); }
                if (!talkPanel) return;
                asideRemoveExtraPanels(aside);
                aside.setAttribute('data-k-panel', 'talk');
                asideShowEl(talkPanel);
                asideSetTab(aside, '[data-k-talk-tab]');
                try { talkPanel.scrollIntoView({ behavior: 'smooth', block: 'nearest' }); } catch (ex) {}
                if (talkPanel._kLoadComments) talkPanel._kLoadComments();
                else loadTalkComments(talkPanel);
                if (talkPanel.getAttribute('data-k-cm-verify') === '1') talkCmRefreshCaptcha(talkPanel);
            }
            function showFb(e) {
                if (e) { e.preventDefault(); e.stopPropagation(); }
                if (!fbPanel) return;
                asideRemoveExtraPanels(aside);
                aside.setAttribute('data-k-panel', 'feedback');
                asideShowEl(fbPanel);
                asideSetTab(aside, '[data-k-fb-tab]');
                try { fbPanel.scrollIntoView({ behavior: 'smooth', block: 'nearest' }); } catch (ex) {}
            }
            if (talkTab) talkTab.addEventListener('click', showTalk);
            if (fbTab) fbTab.addEventListener('click', showFb);
            aside._kShowTalk = showTalk;
            aside._kShowFb = showFb;
        }

        var fabs = scope.querySelectorAll('[data-k-aside-panel]:not([data-k-bound])');
        for (var fi = 0; fi < fabs.length; fi++) {
            fabs[fi].setAttribute('data-k-bound', '1');
            fabs[fi].addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                var which = this.getAttribute('data-k-aside-panel') || 'feedback';
                var a = document.querySelector('.k-aside');
                if (a && which === 'feedback' && a._kShowFb) { a._kShowFb(); return; }
                if (a && which === 'talk' && a._kShowTalk) { a._kShowTalk(); return; }
                // 无 aside 时退回弹层
                if (window.kanjuOverlay) window.kanjuOverlay.open(which === 'talk' ? 'comment' : 'feedback');
            });
        }
    }


    /** 播放页侧栏「投屏」：对照 mirror 切到空态面板（TV版 / DLNA），无真投屏。 */
    function initCastPanel(root) {
        var scope = root || document;
        var aside = scope.querySelector ? scope.querySelector('.k-aside') : null;
        if (!aside && scope.classList && scope.classList.contains('k-aside')) aside = scope;
        if (!aside) aside = document.querySelector('.k-aside');
        if (!aside) return;
        var panel = aside.querySelector('[data-k-cast-panel]');
        if (!panel) return;
        if (aside.getAttribute('data-k-cast-bound') === '1') return;
        aside.setAttribute('data-k-cast-bound', '1');

        function setTabCurrent(which) {
            var nav = aside.querySelector('.k-aside__tabs');
            if (!nav) return;
            var all = nav.querySelectorAll('a');
            for (var i = 0; i < all.length; i++) all[i].removeAttribute('aria-current');
            var el = nav.querySelector(which === 'cast' ? '[data-k-cast-tab]' : '[data-k-eps-tab]');
            if (el) el.setAttribute('aria-current', 'page');
        }

        function showCast() {
            if (typeof asideRemoveExtraPanels === 'function') asideRemoveExtraPanels(aside);
            else {
                var info = aside.querySelector('[data-k-info]');
                if (info) { info.hidden = true; info.setAttribute('hidden', ''); }
            }
            aside.setAttribute('data-k-panel', 'cast');
            panel.hidden = false;
            panel.removeAttribute('hidden');
            setTabCurrent('cast');
            try { panel.scrollIntoView({ behavior: 'smooth', block: 'nearest' }); } catch (ex) {}
        }

        function setProv(name) {
            var provs = panel.querySelectorAll('[data-k-cast-prov]');
            for (var i = 0; i < provs.length; i++) {
                var on = provs[i].getAttribute('data-k-cast-prov') === name;
                provs[i].classList.toggle('is-active', on);
                provs[i].setAttribute('aria-selected', on ? 'true' : 'false');
            }
            var panes = panel.querySelectorAll('[data-k-cast-pane]');
            for (var j = 0; j < panes.length; j++) {
                var show = panes[j].getAttribute('data-k-cast-pane') === name;
                panes[j].hidden = !show;
                if (show) panes[j].removeAttribute('hidden');
                else panes[j].setAttribute('hidden', '');
            }
        }

        var tabs = aside.querySelectorAll('[data-k-cast-tab]');
        for (var ti = 0; ti < tabs.length; ti++) {
            tabs[ti].addEventListener('click', function (e) {
                e.preventDefault();
                showCast();
            });
        }

        var provBtns = panel.querySelectorAll('[data-k-cast-prov]');
        for (var pi = 0; pi < provBtns.length; pi++) {
            provBtns[pi].addEventListener('click', function () {
                setProv(this.getAttribute('data-k-cast-prov') || 'tv');
            });
        }

        var addBtn = panel.querySelector('[data-k-cast-add]');
        if (addBtn) {
            addBtn.addEventListener('click', function () {
                kanjuToast(window.__kanjuT('cast_soon'));
            });
        }
        var refreshes = panel.querySelectorAll('[data-k-cast-refresh]');
        for (var ri = 0; ri < refreshes.length; ri++) {
            refreshes[ri].addEventListener('click', function () {
                kanjuToast(window.__kanjuT('cast_refreshed'));
            });
        }
    }

    /** 左栏动作钮（任务 1.7）：notify 开通知；share 开分享弹层。 */
    function initRailActions(root) {
        var scope = root || document;
        var els = scope.querySelectorAll('[data-k-action]:not([data-k-bound])');
        for (var i = 0; i < els.length; i++) {
            els[i].setAttribute('data-k-bound', '1');
            els[i].addEventListener('click', function (e) {
                var act = this.getAttribute('data-k-action');
                if (act === 'share') {
                    e.preventDefault();
                    fillShareUrl();
                    if (window.kanjuOverlay) window.kanjuOverlay.open('share');
                    return;
                }
                if (act === 'notify') {
                    e.preventDefault();
                    openNotifyPanel();
                    return;
                }
                if (act === 'cast') { e.preventDefault(); return; }
                e.preventDefault();           /* 其余（more 等）= 明确占位入口 */
                kanjuToast(window.__kanjuT('toast_soon'));
            });
        }
    }

    /** composer 状态（任务 1.8）：范围 all|title|cast、模式 quick|smart；
        skill=image 为 AI 生图（对照源站 image_generation）。
        localStorage 记忆；/ai-chat?scope=&mode= 的 URL 参数优先（落地页回显）。 */
    var CM = { scope: 'all', mode: 'quick', skill: null, ready: false };
    var CM_DEFAULT_PH = '';

    function cmLoad() {
        if (CM.ready) return;
        CM.ready = true;
        window.kanjuComposer = CM;
        try {
            CM.scope = localStorage.getItem('k_scope') || 'all';
            CM.mode = localStorage.getItem('k_mode') || 'quick';
            CM.skill = localStorage.getItem('k_skill') === 'image' ? 'image' : null;
        } catch (e) { /* 隐私模式忽略 */ }
        var q = new URLSearchParams(window.location.search);
        var s = q.get('scope'), m = q.get('mode'), sk = q.get('skill');
        if (s === 'all' || s === 'title' || s === 'cast') CM.scope = s;
        if (m === 'quick' || m === 'smart') CM.mode = m;
        if (sk === 'image') CM.skill = 'image';
        else if (sk === '' || sk === '0' || sk === 'none') CM.skill = null;
    }

    function cmSave() {
        try {
            localStorage.setItem('k_scope', CM.scope);
            localStorage.setItem('k_mode', CM.mode);
            if (CM.skill === 'image') localStorage.setItem('k_skill', 'image');
            else localStorage.removeItem('k_skill');
        } catch (e) { /* 隐私模式忽略 */ }
    }

    /* 胶囊用短标签；菜单标题用完整「综合搜索」等文案 */
    var CM_SCOPE_CHIP = { all: 'cmenu_chip_all', title: 'cmenu_chip_title', cast: 'cmenu_chip_cast' };

    /** @文生图 / @午夜剧场 唤醒（对照源站 midnight-theater-composer-route） */
    function parseComposerSkill(raw) {
        var t = String(raw || '').trimStart();
        var mid = t.match(/^@午夜剧场\s*/u);
        if (mid) return { skill: 'midnight', text: t.slice(mid[0].length).trim() };
        var img = t.match(/^@(文生图|AI生图|ai生图|生图)\s*/u);
        if (img) return { skill: 'image', text: t.slice(img[0].length).trim() };
        return { skill: null, text: String(raw || '').trim() };
    }

    /** 会话页发送看 data-k-chat-skill；与 CM.skill / 胶囊保持一致。 */
    function cmSyncChatSkillAttr() {
        var hosts = document.querySelectorAll('[data-k-chat]');
        for (var i = 0; i < hosts.length; i++) {
            if (CM.skill === 'image') hosts[i].setAttribute('data-k-chat-skill', 'image');
            else hosts[i].removeAttribute('data-k-chat-skill');
        }
    }

    function cmEnterImageSkill() {
        cmLoad();
        CM.skill = 'image';
        cmSave();
        cmSyncChips();
        var inputs = document.querySelectorAll('.k-composer__input');
        for (var i = 0; i < inputs.length; i++) {
            try { inputs[i].focus(); } catch (e) {}
        }
    }

    function cmClearSkill() {
        cmLoad();
        CM.skill = null;
        cmSave();
        cmSyncChips();
    }

    window.kanjuEnterImageSkill = cmEnterImageSkill;
    window.kanjuClearComposerSkill = cmClearSkill;
    window.kanjuSyncComposerChips = cmSyncChips;

    function cmSyncPlaceholders() {
        var inputs = document.querySelectorAll('.k-composer__input');
        for (var i = 0; i < inputs.length; i++) {
            var el = inputs[i];
            if (!el.getAttribute('data-k-ph-default')) {
                el.setAttribute('data-k-ph-default', el.getAttribute('placeholder') || CM_DEFAULT_PH || '');
            }
            var ph = CM.skill === 'image'
                ? window.__kanjuT('img_ph')
                : (el.getAttribute('data-k-ph-default') || '');
            el.setAttribute('placeholder', ph);
        }
    }

    /** 生图技能时露出可关闭胶囊；模式/范围改在工具条与「+」面板同步。 */
    function cmSyncChips() {
        var chips = document.querySelectorAll('[data-k-chip]');
        for (var i = 0; i < chips.length; i++) {
            var chip = chips[i];
            if (CM.skill === 'image') {
                chip.hidden = false;
                chip.classList.add('is-skill');
                chip.setAttribute('data-k-skill', 'image');
                chip.innerHTML =
                    '<span data-k-chip-label>' + window.__kanjuT('img_chip') + '</span>' +
                    '<button type="button" class="k-composer__chip-x" data-k-chip-clear aria-label="' +
                    (window.__kanjuT('sec_back') || '关闭') + '">' + kanjuIconSvg('close', 12) + '</button>';
            } else {
                chip.hidden = true;
                chip.classList.remove('is-skill');
                chip.removeAttribute('data-k-skill');
            }
        }
        cmSyncPlaceholders();
        cmSyncChatSkillAttr();
        var picks = document.querySelectorAll('[data-k-composer] [data-k-scope], [data-k-composer] [data-k-mode-opt], #k-cmenu [data-k-scope], #k-cmenu [data-k-mode-opt]');
        for (var j = 0; j < picks.length; j++) {
            var el = picks[j];
            var on = el.hasAttribute('data-k-scope')
                ? el.getAttribute('data-k-scope') === CM.scope
                : el.getAttribute('data-k-mode-opt') === CM.mode;
            el.setAttribute('aria-checked', on ? 'true' : 'false');
            el.classList.toggle('is-on', on);
        }
        var modeHosts = document.querySelectorAll('[data-k-composer] .k-composer__modes');
        for (var m = 0; m < modeHosts.length; m++) {
            modeHosts[m].setAttribute('data-k-mode', CM.mode === 'smart' ? 'smart' : 'quick');
        }
        var hint = document.querySelector('#k-cmenu [data-k-cmenu-mode-hint]');
        if (hint) {
            hint.textContent = window.__kanjuT(CM.mode === 'quick' ? 'mode_hint_fast' : 'mode_hint_smart');
        }
        var imgItems = document.querySelectorAll('[data-k-cmenu-img]');
        for (var k = 0; k < imgItems.length; k++) {
            imgItems[k].classList.toggle('is-on', CM.skill === 'image');
        }
    }

    function cmSetPlusOpen(composer, open) {
        if (!composer) return;
        var panel = composer.querySelector('[data-k-composer-panel]');
        var plus = composer.querySelector('[data-k-composer-plus], .k-composer__plus');
        var plusIco = composer.querySelector('[data-k-plus-ico]');
        var closeIco = composer.querySelector('[data-k-close-ico]');
        var foots = composer.querySelectorAll('[data-k-cmenu-img], [data-k-cmenu-midnight]');
        var fi;
        if (open) {
            composer.setAttribute('data-k-menu-open', '1');
            if (panel) panel.setAttribute('aria-hidden', 'false');
            if (plus) plus.setAttribute('aria-expanded', 'true');
            if (plusIco) plusIco.hidden = true;
            if (closeIco) closeIco.hidden = false;
            for (fi = 0; fi < foots.length; fi++) foots[fi].removeAttribute('tabindex');
        } else {
            composer.removeAttribute('data-k-menu-open');
            if (panel) panel.setAttribute('aria-hidden', 'true');
            if (plus) plus.setAttribute('aria-expanded', 'false');
            if (plusIco) plusIco.hidden = false;
            if (closeIco) closeIco.hidden = true;
            for (fi = 0; fi < foots.length; fi++) foots[fi].setAttribute('tabindex', '-1');
        }
    }

    function cmClose() {
        var composers = document.querySelectorAll('[data-k-composer][data-k-menu-open="1"]');
        for (var i = 0; i < composers.length; i++) cmSetPlusOpen(composers[i], false);
        var menu = document.getElementById('k-cmenu');
        if (menu) menu.hidden = true;
    }

    function cmToggleMenu(anchor) {
        var composer = anchor && anchor.closest ? anchor.closest('[data-k-composer]') : null;
        if (!composer) return;
        cmLoad();
        cmSyncChips();
        var open = composer.getAttribute('data-k-menu-open') === '1';
        // 先关其它 composer 的面板，再切换当前
        cmClose();
        if (!open) cmSetPlusOpen(composer, true);
    }


    /** 精确「午夜剧场」（trim）→ /midnight-theater；菜单/@唤醒同路径。 */
    function isMidnightTheaterQuery(q) {
        return String(q || '').trim() === '午夜剧场';
    }

    var MIDNIGHT_TAB_KEY = 'k_midnight_tab_v1';

    function resetMidnightTabForEntry() {
        try { localStorage.setItem(MIDNIGHT_TAB_KEY, 'lists'); } catch (e) {}
    }

    function initMidnightEntryTabReset() {
        if (document.documentElement.hasAttribute('data-k-mid-entry-tab-bound')) return;
        document.documentElement.setAttribute('data-k-mid-entry-tab-bound', '1');
        document.addEventListener('click', function (e) {
            var a = e.target.closest && e.target.closest('a[href]');
            if (!a) return;
            var href = (a.getAttribute('href') || '').split('#')[0];
            if (href.indexOf('midnight-theater') < 0) return;
            if (/\/midnight-theater\/?$/.test(location.pathname || '')) return;
            resetMidnightTabForEntry();
        }, true);
    }

    function goMidnightTheater() {
        resetMidnightTabForEntry();
        window.location.href = '/midnight-theater';
    }

    /** ：站点关了 AI 搜索（`<html data-k-ai="0">`，由 base.twig 按 `ai_search_enabled` 输出） */
    function kanjuAiOff() {
        return document.documentElement.getAttribute('data-k-ai') === '0';
    }

    function aiChatLandingUrl(q, scope, mode) {
        // AI 关闭：composer、推荐 chip 等一律落普通搜索（服务端 /ai-chat 在 kanju 下也会 302 到这里）
        if (kanjuAiOff()) return kanjuContentPath('/search?wd=' + encodeURIComponent(q));
        var url = '/ai-chat?wd=' + encodeURIComponent(q);
        if (scope && scope !== 'all') url += '&scope=' + encodeURIComponent(scope);
        if (mode && mode !== 'quick') url += '&mode=' + encodeURIComponent(mode);
        return kanjuContentPath(url);
    }

    /** 解析带 wd 的 /ai-chat 链（含 /{lang}/ai-chat）；无 wd 返回 null。 */
    function parseAiChatWdHref(href) {
        try {
            var u = new URL(href, location.origin);
            var path = (u.pathname || '').replace(/\/+$/, '');
            if (!/\/ai-chat$/.test(path)) return null;
            var wd = (u.searchParams.get('wd') || '').trim();
            if (!wd) return null;
            var scope = u.searchParams.get('scope') || 'all';
            var mode = u.searchParams.get('mode') || 'quick';
            if (scope !== 'all' && scope !== 'title' && scope !== 'cast') scope = 'all';
            if (mode !== 'quick' && mode !== 'smart') mode = 'quick';
            return { wd: wd, scope: scope, mode: mode, href: u.pathname + u.search };
        } catch (e) {
            return null;
        }
    }

    /** 播放页等：点「找类似」等 /ai-chat?wd= 链 — 禁 boost，直接建会话（避免只换 #app-main 不 boot）。 */
    function initAiChatWdLinks(root) {
        var scope = root || document;
        var links = scope.querySelectorAll('a[href]:not([data-k-ai-wd-bound])');
        for (var i = 0; i < links.length; i++) {
            var a = links[i];
            var parsed = parseAiChatWdHref(a.getAttribute('href') || '');
            if (!parsed) continue;
            a.setAttribute('data-k-ai-wd-bound', '1');
            a.setAttribute('hx-boost', 'false');
            a.addEventListener('click', function (e) {
                var el = e.currentTarget;
                var p = parseAiChatWdHref(el.getAttribute('href') || '');
                if (!p) return;
                e.preventDefault();
                if (isMidnightTheaterQuery(p.wd)) { goMidnightTheater(); return; }
                cmLoad();
                cmSave();
                if (typeof window.kanjuStartAiSession === 'function') {
                    window.kanjuStartAiSession(p.wd, { scope: p.scope, mode: p.mode }).catch(function () {
                        window.location.href = p.href;
                    });
                } else {
                    window.location.href = p.href;
                }
            });
        }
    }

    function composerGo(input) {
        var raw = (input && input.value) || '';
        var parsed = parseComposerSkill(raw);
        if (parsed.skill === 'midnight' || isMidnightTheaterQuery(parsed.text || raw)) {
            goMidnightTheater();
            return;
        }
        if (kanjuAiOff()) {
            var plain = String(parsed.text || raw || '').trim();
            if (plain) window.location.href = aiChatLandingUrl(plain);
            return;
        }
        cmLoad();
        if (parsed.skill === 'image') {
            CM.skill = 'image';
            cmSave();
            cmSyncChips();
            if (input) input.value = parsed.text || '';
            if (!parsed.text) {
                try { input && input.focus(); } catch (e) {}
                return;
            }
            raw = parsed.text;
        }
        var q = String(raw || '').trim();
        if (!q) return;
        cmSave();
        var opts = { scope: CM.scope, mode: CM.mode, skill: CM.skill || null };
        if (CM.skill === 'image') {
            if (typeof window.kanjuStartAiImage === 'function') {
                window.kanjuStartAiImage(q, opts);
                return;
            }
            opts.skill = 'image';
        }
        if (typeof window.kanjuStartAiSession === 'function') {
            window.kanjuStartAiSession(q, opts).catch(function () {
                window.location.href = aiChatLandingUrl(q, CM.scope, CM.mode);
            });
            return;
        }
        window.location.href = aiChatLandingUrl(q, CM.scope, CM.mode);
    }

    /** 片库搜 /search/hub：默认 GET /search（行式）；勾选「问AI」→ /ai-chat?wd=（智能搜会话）。 */
    /** 经典搜限流友好：表单短 cooldown 提示 + 限流页「稍后再试」。不绕过后台 timespan。 */
    function initSearchRateGuard(root) {
        var scope = root || document;
        var KEY = 'kanju_srch_cd';
        var forms = scope.querySelectorAll('form[data-k-search-form]:not([data-k-srch-cd-bound])');
        for (var i = 0; i < forms.length; i++) {
            var form = forms[i];
            form.setAttribute('data-k-srch-cd-bound', '1');
            form.addEventListener('submit', function (e) {
                var f = e.currentTarget;
                var input = f.querySelector('input[name="wd"]');
                var q = ((input && input.value) || '').trim();
                if (!q) return;
                if (isMidnightTheaterQuery(q)) { e.preventDefault(); goMidnightTheater(); return; }
                var sec = parseInt(f.getAttribute('data-k-search-cooldown') || '3', 10);
                if (!(sec > 0)) sec = 3;
                var last = 0;
                try { last = parseInt(sessionStorage.getItem(KEY) || '0', 10) || 0; } catch (err) {}
                var now = Date.now();
                if (last && now - last < sec * 1000) {
                    e.preventDefault();
                    kanjuToast(window.__kanjuT('toast_srch_wait') || window.__kanjuT('srch_rate_wait') || '请稍等几秒再搜索');
                    return;
                }
                try { sessionStorage.setItem(KEY, String(now)); } catch (err2) {}
            });
        }
        var retries = scope.querySelectorAll('[data-k-search-retry]:not([data-k-bound])');
        for (var j = 0; j < retries.length; j++) {
            var btn = retries[j];
            btn.setAttribute('data-k-bound', '1');
            btn.addEventListener('click', function () {
                var box = this.closest('[data-k-search-rate]');
                var wait = box ? parseInt(box.getAttribute('data-retry-after') || '3', 10) : 3;
                if (!(wait > 0)) wait = 3;
                var last = 0;
                try { last = parseInt(sessionStorage.getItem(KEY) || '0', 10) || 0; } catch (err3) {}
                var elapsed = Date.now() - last;
                if (last && elapsed < wait * 1000) {
                    kanjuToast(window.__kanjuT('toast_srch_wait') || '请稍等几秒再搜索');
                    return;
                }
                var form = document.querySelector('form[data-k-search-form]');
                if (form) form.requestSubmit ? form.requestSubmit() : form.submit();
                else window.location.reload();
            });
        }
    }

    function initSearchHub(root) {
        var scope = root || document;
        var forms = scope.querySelectorAll('#searchHubForm:not([data-k-shub-bound]), form.k-shub__form[action="/search"]:not([data-k-shub-bound])');
        for (var i = 0; i < forms.length; i++) {
            var form = forms[i];
            // 跳过 /search 页自带的同壳表单（无 AskAI checkbox，普通 GET 即可）
            if (!form.id && !form.querySelector('#searchHubAskAi')) {
                continue;
            }
            form.setAttribute('data-k-shub-bound', '1');
            form.addEventListener('submit', function (e) {
                var f = e.currentTarget;
                var input = f.querySelector('input[name="wd"], #searchHubWd');
                var q = ((input && input.value) || '').trim();
                if (isMidnightTheaterQuery(q)) { e.preventDefault(); goMidnightTheater(); return; }
                var ask = f.querySelector('#searchHubAskAi');
                if (ask && ask.checked) {
                    e.preventDefault();
                    if (!q) { if (input) input.focus(); return; }
                    cmLoad();
                    if (typeof window.kanjuStartAiSession === 'function') {
                        window.kanjuStartAiSession(q, { scope: CM.scope, mode: CM.mode }).catch(function () {
                            window.location.href = aiChatLandingUrl(q, CM.scope, CM.mode);
                        });
                    } else {
                        window.location.href = aiChatLandingUrl(q, CM.scope, CM.mode);
                    }
                }
                // 未勾选：浏览器默认 GET /search?wd=
            });
        }
    }

        /** composer 接线（任务 1.8）：容器 data-k-composer —— 发送建会话进 /ai-chat/:id，
        「+」开菜单，麦克风占位提示；Enter 提交。首页 / AI 落地 / AI 会话页共用。 */

    /* ── composer 语音转文字（对照源站 movie-voice-pad；优先 Web Speech） ── */
    var VOICE_MAX_MS = 15000;
    var VoiceCtl = {
        active: false,
        state: 'idle',
        composer: null,
        pad: null,
        recognition: null,
        pointerId: null,
        startedAt: 0,
        elapsedMs: 0,
        transcript: '',
        interim: '',
        timerTick: null,
        timerMax: null,
        mockTimer: null,
        error: ''
    };

    function voiceIsMobile() {
        try {
            return !!(window.matchMedia && (
                window.matchMedia('(pointer: coarse)').matches ||
                window.matchMedia('(max-width: 768px)').matches
            ));
        } catch (e) { return false; }
    }

    function voiceMockEnabled() {
        if (window.__kanjuVoiceMock === true) return true;
        try {
            return /(?:^|[?&])voice_mock=1(?:&|$)/.test(location.search || '');
        } catch (e) { return false; }
    }

    function voiceSR() {
        if (typeof window === 'undefined') return null;
        return window.SpeechRecognition || window.webkitSpeechRecognition || null;
    }

    function voiceEnsurePad() {
        var pad = document.getElementById('k-voice-pad');
        if (!pad) {
            pad = document.createElement('div');
            pad.id = 'k-voice-pad';
            pad.className = 'k-voice-pad';
            pad.setAttribute('data-k-voice-pad', '');
            pad.setAttribute('role', 'button');
            pad.tabIndex = 0;
            pad.hidden = true;
            pad.innerHTML = ''
                + '<span class="k-voice-pad__progress" data-k-voice-progress aria-hidden="true"></span>'
                + '<span class="k-voice-pad__pulse" data-k-voice-pulse hidden aria-hidden="true"></span>'
                + '<span class="k-voice-pad__inner">'
                +   '<span class="k-voice-pad__orb" data-k-voice-orb aria-hidden="true">'
                +     '<span class="k-voice-pad__orb-ring"></span>'
                +     '<span class="k-voice-pad__orb-core">'
                +       '<svg class="k-voice-pad__ico k-voice-pad__ico--mic" data-k-voice-ico="mic" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="6" height="11" x="9" y="2" rx="3"/><path d="M5 10a7 7 0 0 0 14 0"/><path d="M12 17v4"/></svg>'
                +       '<svg class="k-voice-pad__ico k-voice-pad__ico--err" data-k-voice-ico="err" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" hidden><circle cx="12" cy="12" r="10"/><path d="M12 8v4"/><path d="M12 16h.01"/></svg>'
                +     '</span>'
                +   '</span>'
                +   '<span class="k-voice-pad__text">'
                +     '<span class="k-voice-pad__title" data-k-voice-title></span>'
                +     '<span class="k-voice-pad__hint" data-k-voice-hint></span>'
                +   '</span>'
                +   '<span class="k-voice-pad__meta">'
                +     '<span class="k-voice-pad__wave" data-k-voice-wave hidden aria-hidden="true"><i></i><i></i><i></i><i></i><i></i><i></i></span>'
                +     '<span class="k-voice-pad__timer" data-k-voice-timer>15s</span>'
                +     '<span class="k-voice-pad__spin" data-k-voice-spin hidden aria-hidden="true"></span>'
                +   '</span>'
                + '</span>';
            document.body.appendChild(pad);
        }
        if (!pad.hasAttribute('data-k-voice-bound')) {
            pad.setAttribute('data-k-voice-bound', '1');
            pad.addEventListener('pointerdown', onVoicePadPointerDown);
            pad.addEventListener('pointerup', onVoicePadPointerUp);
            pad.addEventListener('pointercancel', onVoicePadPointerCancel);
            pad.addEventListener('pointerleave', function (e) {
                if (VoiceCtl.state === 'recording' && e.pointerType === 'mouse') onVoicePadPointerCancel(e);
            });
            pad.addEventListener('click', onVoicePadClick);
        }
        return pad;
    }

    function voiceLabels(state, err) {
        var mob = voiceIsMobile();
        var t = window.__kanjuT;
        if (state === 'requesting') return { title: t('voice_prep'), hint: t('voice_prep_hint') };
        if (state === 'recording') return { title: t('voice_listening'), hint: t('voice_listening_hint') };
        if (state === 'timeout') return { title: t('voice_timeout'), hint: t('voice_timeout_hint') };
        if (state === 'transcribing') return { title: t('voice_transcribe'), hint: t('voice_transcribe_hint') };
        if (state === 'error') return { title: err || t('voice_err'), hint: t('voice_err_hint') };
        return {
            title: mob ? t('voice_hold_m') : t('voice_hold'),
            hint: mob ? t('voice_hint_m') : t('voice_hint')
        };
    }

    function voiceMapError(code) {
        var t = window.__kanjuT;
        if (code === 'not-allowed' || code === 'service-not-allowed') return t('voice_denied');
        if (code === 'no-speech') return t('voice_err');
        if (code === 'audio-capture') return t('voice_no_mic');
        if (code === 'network') return t('voice_net');
        return t('voice_fail');
    }

    function voiceSetState(state, err) {
        VoiceCtl.state = state;
        VoiceCtl.error = err || '';
        var pad = VoiceCtl.pad || voiceEnsurePad();
        pad.setAttribute('data-state', state);
        /* 图标互斥：同步 hidden，避免 SVG [hidden] / display 打架叠显 */
        var icoMic = pad.querySelector('.k-voice-pad__ico--mic, [data-k-voice-ico="mic"]');
        var icoErr = pad.querySelector('.k-voice-pad__ico--err, [data-k-voice-ico="err"]');
        if (state === 'error') {
            if (icoMic) icoMic.setAttribute('hidden', '');
            if (icoErr) icoErr.removeAttribute('hidden');
        } else {
            if (icoMic) icoMic.removeAttribute('hidden');
            if (icoErr) icoErr.setAttribute('hidden', '');
        }
        var lab = voiceLabels(state, err);
        var title = pad.querySelector('[data-k-voice-title]');
        var hint = pad.querySelector('[data-k-voice-hint]');
        if (title) title.textContent = lab.title;
        if (hint) hint.textContent = lab.hint;
        pad.setAttribute('aria-label', lab.title);
        var wave = pad.querySelector('[data-k-voice-wave]');
        var pulse = pad.querySelector('[data-k-voice-pulse]');
        var spin = pad.querySelector('[data-k-voice-spin]');
        var timer = pad.querySelector('[data-k-voice-timer]');
        var prog = pad.querySelector('[data-k-voice-progress]');
        var busy = state === 'requesting' || state === 'timeout' || state === 'transcribing';
        if (wave) wave.hidden = state !== 'recording';
        if (pulse) pulse.hidden = state !== 'recording';
        if (spin) spin.hidden = !busy;
        if (timer) {
            if (state === 'recording') {
                var left = Math.max(0, VOICE_MAX_MS - VoiceCtl.elapsedMs);
                timer.textContent = Math.ceil(left / 1000) + 's';
            } else if (busy) {
                timer.textContent = '';
            } else if (state === 'error') {
                timer.textContent = '';
            } else {
                timer.textContent = Math.ceil(VOICE_MAX_MS / 1000) + 's';
            }
        }
        if (prog) {
            var k = state === 'recording' ? Math.min(1, VoiceCtl.elapsedMs / VOICE_MAX_MS) : (state === 'error' ? 1 : 0);
            prog.style.width = Math.round(k * 100) + '%';
        }
        var ring = pad.querySelector('.k-voice-pad__orb-ring');
        if (ring) {
            var deg = state === 'recording' ? Math.round(Math.min(1, VoiceCtl.elapsedMs / VOICE_MAX_MS) * 360) : 0;
            ring.style.background = 'conic-gradient(var(--k-primary) ' + deg + 'deg, rgba(255,255,255,.12) 0deg)';
        }
    }


    function voiceEnsureMicIcons(mic) {
        if (!mic) return;
        if (mic.querySelector('[data-k-voice-kbd-ico]')) return;
        var html = mic.innerHTML;
        mic.innerHTML = ''
            + '<span class="k-composer__mic-ico" data-k-voice-mic-ico>' + html + '</span>'
            + '<span class="k-composer__kbd-ico" data-k-voice-kbd-ico hidden>'
            +   '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
            +     '<rect width="20" height="16" x="2" y="4" rx="2"/><path d="M6 8h.01"/><path d="M10 8h.01"/><path d="M14 8h.01"/><path d="M18 8h.01"/><path d="M6 12h.01"/><path d="M10 12h.01"/><path d="M14 12h.01"/><path d="M18 12h.01"/><path d="M7 16h10"/>'
            +   '</svg>'
            + '</span>';
    }

    function voiceSetToggleUi(composer, on) {
        if (!composer) return;
        var mic = composer.querySelector('.k-composer__mic');
        if (!mic) return;
        voiceEnsureMicIcons(mic);
        var micIco = mic.querySelector('[data-k-voice-mic-ico]');
        var kbdIco = mic.querySelector('[data-k-voice-kbd-ico]');
        if (on) {
            if (micIco) micIco.setAttribute('hidden', '');
            if (kbdIco) kbdIco.removeAttribute('hidden');
            mic.setAttribute('aria-label', window.__kanjuT('voice_kbd'));
            mic.setAttribute('title', window.__kanjuT('voice_kbd'));
            mic.classList.add('is-voice-on');
        } else {
            if (micIco) micIco.removeAttribute('hidden');
            if (kbdIco) kbdIco.setAttribute('hidden', '');
            mic.setAttribute('aria-label', window.__kanjuT('ais_voice'));
            mic.setAttribute('title', window.__kanjuT('ais_voice'));
            mic.classList.remove('is-voice-on');
        }
    }

    /** 语音条挂载点：新壳用 `.k-composer__field`（替换输入行）；旧壳回落到 row。 */
    function voiceMountTarget(composer) {
        if (!composer) return null;
        return composer.querySelector('.k-composer__field')
            || composer.querySelector('.k-composer__row, .k-chat__row')
            || composer;
    }

    function voiceMount(composer) {
        var pad = voiceEnsurePad();
        VoiceCtl.pad = pad;
        VoiceCtl.composer = composer;
        var target = voiceMountTarget(composer);
        var input = voiceComposerInput(composer);
        var mic = composer.querySelector('.k-composer__mic');
        /* 新壳：输入行换成按住说话；旧壳：插到 mic 前 */
        if (target) {
            if (input && input.parentElement === target) target.insertBefore(pad, input);
            else if (mic && mic.parentElement === target) target.insertBefore(pad, mic);
            else target.appendChild(pad);
        } else if (pad.parentElement !== composer) {
            composer.appendChild(pad);
        }
        pad.hidden = false;
        composer.setAttribute('data-k-voice', '1');
        voiceSetToggleUi(composer, true);
        VoiceCtl.active = true;
        voiceSetState('idle');
    }

    function voiceUnmount() {
        voiceStopRecognition(true);
        voiceClearTimers();
        var pad = VoiceCtl.pad;
        var composer = VoiceCtl.composer;
        if (composer) {
            composer.removeAttribute('data-k-voice');
            voiceSetToggleUi(composer, false);
        }
        if (pad) {
            pad.hidden = true;
            pad.setAttribute('data-state', 'idle');
            /* park back under body so htmx swap won't destroy permanently */
            if (pad.parentElement !== document.body) document.body.appendChild(pad);
        }
        VoiceCtl.active = false;
        VoiceCtl.composer = null;
        VoiceCtl.pointerId = null;
        VoiceCtl.transcript = '';
        VoiceCtl.interim = '';
        VoiceCtl.elapsedMs = 0;
        VoiceCtl.error = '';
        VoiceCtl.state = 'idle';
    }

    function voiceClearTimers() {
        if (VoiceCtl.timerTick) { clearInterval(VoiceCtl.timerTick); VoiceCtl.timerTick = null; }
        if (VoiceCtl.timerMax) { clearTimeout(VoiceCtl.timerMax); VoiceCtl.timerMax = null; }
        if (VoiceCtl.mockTimer) { clearTimeout(VoiceCtl.mockTimer); VoiceCtl.mockTimer = null; }
    }

    function voiceComposerInput(composer) {
        if (!composer) return null;
        return composer.querySelector('.k-composer__input, .k-chat__input, input[type="text"], textarea');
    }

    function voiceApplyTranscript(text) {
        var input = voiceComposerInput(VoiceCtl.composer);
        var q = (text || '').trim();
        if (!input || !q) return false;
        input.value = q;
        try {
            input.dispatchEvent(new Event('input', { bubbles: true }));
            input.dispatchEvent(new Event('change', { bubbles: true }));
        } catch (e) {}
        try { input.focus(); } catch (e2) {}
        return true;
    }

    function voiceStopRecognition(abort) {
        var rec = VoiceCtl.recognition;
        VoiceCtl.recognition = null;
        if (!rec) return;
        try {
            if (abort) rec.abort();
            else rec.stop();
        } catch (e) {}
    }

    function voiceFinishFromTranscript(forcedTimeout) {
        voiceClearTimers();
        var text = (VoiceCtl.transcript || VoiceCtl.interim || '').trim();
        if (!text) {
            voiceSetState('error', window.__kanjuT('voice_err'));
            return;
        }
        voiceSetState(forcedTimeout ? 'timeout' : 'transcribing');
        setTimeout(function () {
            if (!VoiceCtl.active) return;
            voiceApplyTranscript(text);
            voiceUnmount();
        }, 220);
    }

    function voiceStartRecognition() {
        if (voiceMockEnabled()) {
            voiceSetState('recording');
            VoiceCtl.startedAt = Date.now();
            VoiceCtl.elapsedMs = 0;
            VoiceCtl.transcript = '';
            VoiceCtl.interim = '';
            voiceClearTimers();
            VoiceCtl.timerTick = setInterval(function () {
                if (!VoiceCtl.active || VoiceCtl.state !== 'recording') return;
                VoiceCtl.elapsedMs = Math.min(VOICE_MAX_MS, Date.now() - VoiceCtl.startedAt);
                voiceSetState('recording');
            }, 120);
            VoiceCtl.timerMax = setTimeout(function () {
                if (!VoiceCtl.active || VoiceCtl.state !== 'recording') return;
                VoiceCtl.transcript = VoiceCtl.transcript || '兰香如故';
                voiceFinishFromTranscript(true);
            }, VOICE_MAX_MS);
            return;
        }

        var SR = voiceSR();
        if (!SR) {
            kanjuToast(window.__kanjuT('voice_no_api'));
            voiceUnmount();
            return;
        }

        voiceSetState('requesting');
        var rec;
        try {
            rec = new SR();
        } catch (e) {
            kanjuToast(window.__kanjuT('voice_no_api'));
            voiceUnmount();
            return;
        }
        rec.lang = 'zh-CN';
        rec.continuous = true;
        rec.interimResults = true;
        rec.maxAlternatives = 1;

        rec.onstart = function () {
            if (!VoiceCtl.active) { try { rec.abort(); } catch (e) {} return; }
            VoiceCtl.startedAt = Date.now();
            VoiceCtl.elapsedMs = 0;
            VoiceCtl.transcript = '';
            VoiceCtl.interim = '';
            voiceSetState('recording');
            voiceClearTimers();
            VoiceCtl.timerTick = setInterval(function () {
                if (!VoiceCtl.active || VoiceCtl.state !== 'recording') return;
                VoiceCtl.elapsedMs = Math.min(VOICE_MAX_MS, Date.now() - VoiceCtl.startedAt);
                voiceSetState('recording');
            }, 120);
            VoiceCtl.timerMax = setTimeout(function () {
                if (!VoiceCtl.active || VoiceCtl.state !== 'recording') return;
                voiceStopRecognition(false);
                voiceFinishFromTranscript(true);
            }, VOICE_MAX_MS);
        };

        rec.onresult = function (ev) {
            if (!VoiceCtl.active) return;
            var finalText = '';
            var interim = '';
            for (var i = 0; i < ev.results.length; i++) {
                var r = ev.results[i];
                var piece = (r[0] && r[0].transcript) ? r[0].transcript : '';
                if (r.isFinal) finalText += piece;
                else interim += piece;
            }
            if (finalText) VoiceCtl.transcript = (VoiceCtl.transcript + ' ' + finalText).replace(/\s+/g, ' ').trim();
            VoiceCtl.interim = interim.trim();
        };

        rec.onerror = function (ev) {
            if (!VoiceCtl.active) return;
            var code = (ev && ev.error) || '';
            /* no-speech while still holding: ignore until release */
            if (code === 'no-speech' && VoiceCtl.state === 'recording') return;
            voiceClearTimers();
            voiceStopRecognition(true);
            if (code === 'not-allowed' || code === 'service-not-allowed') {
                kanjuToast(voiceMapError(code));
                voiceUnmount();
                return;
            }
            voiceSetState('error', voiceMapError(code));
        };

        rec.onend = function () {
            if (VoiceCtl.recognition === rec) VoiceCtl.recognition = null;
            /* if still holding and under max, try restart (Chrome ends periodically) */
            if (VoiceCtl.active && VoiceCtl.state === 'recording' && VoiceCtl.pointerId != null) {
                var elapsed = Date.now() - VoiceCtl.startedAt;
                if (elapsed < VOICE_MAX_MS - 200) {
                    try {
                        var again = voiceSR();
                        if (again) {
                            /* soft restart */
                            VoiceCtl.recognition = null;
                            setTimeout(function () {
                                if (VoiceCtl.active && VoiceCtl.state === 'recording' && VoiceCtl.pointerId != null) {
                                    voiceStartRecognition();
                                }
                            }, 160);
                        }
                    } catch (e) {}
                    return;
                }
            }
        };

        VoiceCtl.recognition = rec;
        try {
            rec.start();
        } catch (e2) {
            kanjuToast(window.__kanjuT('voice_no_api'));
            voiceUnmount();
        }
    }

    function onVoicePadPointerDown(e) {
        if (!VoiceCtl.active) return;
        if (VoiceCtl.state === 'requesting' || VoiceCtl.state === 'timeout' || VoiceCtl.state === 'transcribing') return;
        if (VoiceCtl.state === 'error') return; /* click handler retries */
        e.preventDefault();
        try { e.currentTarget.setPointerCapture(e.pointerId); } catch (err) {}
        VoiceCtl.pointerId = e.pointerId;
        voiceStartRecognition();
    }

    function onVoicePadPointerUp(e) {
        if (!VoiceCtl.active) return;
        if (VoiceCtl.pointerId != null && e.pointerId !== VoiceCtl.pointerId) return;
        VoiceCtl.pointerId = null;
        if (VoiceCtl.state !== 'recording' && VoiceCtl.state !== 'requesting') return;
        e.preventDefault();
        if (voiceMockEnabled()) {
            var held = Date.now() - (VoiceCtl.startedAt || Date.now());
            voiceStopRecognition(false);
            if (held < 450) {
                voiceClearTimers();
                voiceSetState('error', window.__kanjuT('voice_err'));
            } else {
                VoiceCtl.transcript = VoiceCtl.transcript || '兰香如故';
                voiceFinishFromTranscript(false);
            }
            return;
        }
        voiceStopRecognition(false);
        /* small delay to let final onresult flush */
        setTimeout(function () {
            if (!VoiceCtl.active) return;
            if (VoiceCtl.state === 'error') return;
            voiceFinishFromTranscript(false);
        }, 180);
    }

    function onVoicePadPointerCancel(e) {
        if (!VoiceCtl.active) return;
        if (VoiceCtl.pointerId != null && e && e.pointerId !== VoiceCtl.pointerId) return;
        VoiceCtl.pointerId = null;
        if (VoiceCtl.state === 'recording' || VoiceCtl.state === 'requesting') {
            voiceStopRecognition(true);
            voiceClearTimers();
            voiceSetState('error', window.__kanjuT('voice_err'));
        }
    }

    function onVoicePadClick(e) {
        if (!VoiceCtl.active) return;
        if (VoiceCtl.state === 'error') {
            e.preventDefault();
            VoiceCtl.transcript = '';
            VoiceCtl.interim = '';
            VoiceCtl.elapsedMs = 0;
            voiceSetState('idle');
        }
    }

    function bindComposerMic(mic, composer) {
        if (!mic || mic.hasAttribute('data-k-voice-mic')) return;
        mic.setAttribute('data-k-voice-mic', '1');
        mic.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            if (VoiceCtl.active && VoiceCtl.composer === composer) {
                voiceUnmount();
                return;
            }
            if (VoiceCtl.active) voiceUnmount();
            if (!voiceMockEnabled() && !voiceSR()) {
                kanjuToast(window.__kanjuT('voice_no_api'));
                return;
            }
            /* insecure context without mock */
            if (!voiceMockEnabled() && typeof window.isSecureContext === 'boolean' && !window.isSecureContext) {
                kanjuToast(window.__kanjuT('voice_denied'));
                return;
            }
            voiceMount(composer);
        });
    }

    /* Esc 退出语音态；htmx 换页时收起 */
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && VoiceCtl.active) voiceUnmount();
    });
    document.body.addEventListener('htmx:beforeSwap', function () {
        if (VoiceCtl.active) voiceUnmount();
    });

    window.__kanjuVoice = {
        mount: voiceMount,
        unmount: voiceUnmount,
        setState: voiceSetState,
        mock: function (on) { window.__kanjuVoiceMock = !!on; },
        getState: function () { return VoiceCtl.state; },
        isActive: function () { return !!VoiceCtl.active; }
    };

    function kanjuApplyQuotaSummary(el, data) {
        if (!el || !data) return;
        if (data.left === undefined || data.left === null) return;
        var label = window.__kanjuLabel
            ? window.__kanjuLabel('rail_ai_quota_left', '剩余')
            : '剩余';
        el.textContent = label + ' ' + String(data.left);
        el.hidden = false;
        el.removeAttribute('hidden');
    }

    function ensureComposerQuotaEl(host) {
        if (!host) return null;
        var el = host.querySelector('[data-k-quota-summary]');
        if (el) return el;
        el = document.createElement('p');
        el.className = 'k-composer__quota';
        el.setAttribute('data-k-quota-summary', '1');
        el.setAttribute('data-k-quota-bound', '1');
        el.setAttribute('aria-live', 'polite');
        host.appendChild(el);
        return el;
    }

    /** 核心 `GET /api/users/me/quota`；游客也可调（login_required）。 */
    function kanjuFetchQuotaSummary() {
        var headers = { Accept: 'application/json' };
        var bearer = ensureBearer();
        if (bearer) headers.Authorization = 'Bearer ' + bearer;
        return fetch('/api/users/me/quota', {
            credentials: 'same-origin',
            headers: headers
        }).then(function (r) { return r.json(); }).then(function (body) {
            if (!body || body.status !== 'ok' || !body.data) return null;
            return body.data;
        }).catch(function () { return null; });
    }

    function paintRailQuota(card, data) {
        if (!card) return;
        var barFill = card.querySelector('[data-k-quota-bar] i');
        var barWrap = card.querySelector('[data-k-quota-bar]');
        var leftEl = card.querySelector('[data-k-quota-left]');
        var meta = card.querySelector('[data-k-quota-meta]');
        var todayEl = card.querySelector('[data-k-quota-today]');
        var badgeEl = card.querySelector('[data-k-quota-badge]');
        var isMid = card.hasAttribute('data-k-mid-quota');
        card.hidden = false;
        card.removeAttribute('hidden');

        function setBadge(text) {
            if (badgeEl) badgeEl.textContent = text;
        }
        function setToday(text) {
            if (todayEl) todayEl.textContent = text;
        }
        function label(key, fallback) {
            return window.__kanjuLabel ? window.__kanjuLabel(key, fallback) : fallback;
        }

        if (!data) {
            if (leftEl) leftEl.textContent = '—';
            if (barFill) barFill.style.width = '0%';
            setToday('—');
            setBadge('—');
            if (meta) meta.textContent = label('rail_ai_quota_loading', '加载中…');
            return;
        }
        /* ：游客用不了 AI（额度开启要登录，或 ai_search.require_login 开着）时先提示登录，不报「不限」 */
        if (!data.logged_in && (data.login_required || data.ai_login_required)) {
            if (leftEl) leftEl.textContent = '—';
            if (barFill) barFill.style.width = '0%';
            if (barWrap) barWrap.setAttribute('aria-valuenow', '0');
            setToday('—');
            setBadge('—');
            if (meta) meta.textContent = label('rail_ai_quota_login', '登录后查看今日额度');
            return;
        }
        /* 后台未开 member_quota_enabled：仍展示卡片，标明不限（勿整卡隐藏） */
        if (!data.enabled) {
            if (leftEl) leftEl.textContent = '∞';
            if (barFill) barFill.style.width = isMid ? '100%' : '0%';
            if (barWrap) {
                barWrap.setAttribute('aria-valuenow', isMid ? '100' : '0');
                barWrap.setAttribute('aria-valuetext', 'unlimited');
            }
            setToday('∞');
            setBadge(label('mid_quota_unlim', '不限'));
            if (meta) meta.textContent = label('rail_ai_quota_off', '今日不限额度');
            return;
        }
        if (!data.logged_in) {
            if (leftEl) leftEl.textContent = '—';
            if (barFill) barFill.style.width = '0%';
            if (barWrap) barWrap.setAttribute('aria-valuenow', '0');
            setToday('—');
            setBadge('—');
            if (meta) meta.textContent = label('rail_ai_quota_login', '登录后查看今日额度');
            return;
        }
        var total = Math.max(0, parseInt(data.total, 10) || 0);
        var left = Math.max(0, parseInt(data.left, 10) || 0);
        var used = Math.max(0, parseInt(data.used_today, 10) || 0);
        var pct = total > 0 ? Math.min(100, Math.round((used / total) * 100)) : 0;
        if (leftEl) leftEl.textContent = String(left);
        if (barFill) barFill.style.width = pct + '%';
        if (barWrap) {
            barWrap.setAttribute('aria-valuenow', String(pct));
            barWrap.setAttribute('aria-valuetext', used + '/' + total);
        }
        setToday(used + ' / ' + total);
        setBadge(label('mid_quota_badge', '{n}次').replace('{n}', String(left)));
        if (meta) {
            var tpl = label('rail_ai_quota_today', '今日已用 {used}/{total}');
            meta.textContent = tpl.replace('{used}', String(used)).replace('{total}', String(total));
        }
    }

    function refreshRailQuota(root) {
        var scope = root || document;
        var cards = scope.querySelectorAll('[data-k-rail-quota]');
        if (!cards.length) return;
        kanjuFetchQuotaSummary().then(function (data) {
            for (var i = 0; i < cards.length; i++) paintRailQuota(cards[i], data);
        });
    }

    function initRailQuota(root) {
        var scope = root || document;
        var cards = scope.querySelectorAll('[data-k-rail-quota]:not([data-k-quota-bound])');
        if (!cards.length) return;
        for (var i = 0; i < cards.length; i++) cards[i].setAttribute('data-k-quota-bound', '1');
        refreshRailQuota(scope);
    }

    function initComposerQuota(root) {
        var scope = root || document;
        if (!ensureBearer()) return;
        var targets = [];
        var hosts = scope.querySelectorAll('[data-k-composer-quota]:not([data-k-quota-bound])');
        for (var h = 0; h < hosts.length; h++) {
            hosts[h].setAttribute('data-k-quota-bound', '1');
            var el = ensureComposerQuotaEl(hosts[h]);
            if (el) targets.push(el);
        }
        var els = scope.querySelectorAll('[data-k-quota-summary]:not([data-k-quota-bound])');
        for (var i = 0; i < els.length; i++) {
            els[i].setAttribute('data-k-quota-bound', '1');
            targets.push(els[i]);
        }
        if (!targets.length) return;
        kanjuFetchQuotaSummary().then(function (data) {
            if (!data || data.left === undefined || data.left === null) return;
            for (var j = 0; j < targets.length; j++) {
                kanjuApplyQuotaSummary(targets[j], data);
            }
        });
    }

    function initSuggestChips(root) {
        var scope = root || document;
        var nav = scope.querySelector('.k-hero .k-chips:not(.k-chips--sub)');
        if (!nav || nav.getAttribute('data-k-suggest-bound')) return;
        nav.setAttribute('data-k-suggest-bound', '1');
        fetch('/api/plugins/kanjutheme/suggest?mode=home', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (body) {
                if (!body || body.status !== 'ok') return;
                var items = (body.data && body.data.items) || [];
                if (!items.length) return;
                var label = nav.querySelector('.k-chips__label');
                var html = label ? label.outerHTML : '';
                for (var i = 0; i < Math.min(items.length, 8); i++) {
                    var it = items[i];
                    var plan = it.plan || {};
                    var kw = plan.q || it.keyword || '';
                    if (!kw) continue;
                    var sugMode = (plan.mode && plan.mode !== 'fast' && plan.mode !== 'quick') ? 'smart' : 'quick';
                    var href = aiChatLandingUrl(kw, plan.scope || 'all', sugMode);
                    var text = it.label || kw;
                    html += '<a href="' + href.replace(/"/g, '&quot;') + '">' + String(text).replace(/</g, '&lt;') + '</a>';
                }
                nav.innerHTML = html;
                initAiChatWdLinks(nav);
            }).catch(function () { /* 回落 SSR tagwall */ });
    }

    function initComposerMenu(root) {

        var scope = root || document;
        var composers = scope.querySelectorAll('[data-k-composer]:not([data-k-cmenu-bound])');
        for (var i = 0; i < composers.length; i++) {
            var c = composers[i];
            c.setAttribute('data-k-cmenu-bound', '1');
            /* AI 会话页（data-k-chat-form）的提交归 ai-chat.js：只接「+」菜单，
               发送/Enter 不劫持（那是 /api/ai/chat，不是 /ai-search） */
            var isChat = c.hasAttribute('data-k-chat-form');
            var send = c.querySelector('.k-composer__send');
            var plus = c.querySelector('.k-composer__plus');
            var mic = c.querySelector('.k-composer__mic');
            /* 打运行时绑定标记：死交互扫描以 data-k-bound 认定「已接处理器」 */
            if (send) send.setAttribute('data-k-bound', '1');
            if (plus) plus.setAttribute('data-k-bound', '1');
            if (mic) mic.setAttribute('data-k-bound', '1');
            if (send && !isChat) send.addEventListener('click', function () {
                composerGo(this.closest('[data-k-composer]').querySelector('.k-composer__input'));
            });
            if (!isChat) c.addEventListener('keydown', function (e) {
                if (e.key !== 'Enter') return;
                var t = e.target;
                if (!t || !t.classList || !t.classList.contains('k-composer__input')) return;
                e.preventDefault();
                composerGo(t);
            });
            if (plus) plus.addEventListener('click', function (e) {
                e.stopPropagation();
                cmToggleMenu(this);
            });
            if (mic) bindComposerMic(mic, c);
            /* 工具条模式 / 面板范围 / 底栏快捷：就近委托在本 composer 上 */
            c.addEventListener('click', function (e) {
                var t = e.target.closest && e.target.closest('[data-k-scope], [data-k-mode-opt], [data-k-cmenu-img], [data-k-cmenu-midnight]');
                if (!t || !this.contains(t)) return;
                if (t.hasAttribute('data-k-scope')) {
                    if (CM.skill === 'image') CM.skill = null;
                    CM.scope = t.getAttribute('data-k-scope');
                    cmSave(); cmSyncChips();
                } else if (t.hasAttribute('data-k-mode-opt')) {
                    if (CM.skill === 'image') CM.skill = null;
                    CM.mode = t.getAttribute('data-k-mode-opt');
                    cmSave(); cmSyncChips();
                } else if (t.hasAttribute('data-k-cmenu-img')) {
                    cmClose();
                    cmEnterImageSkill();
                } else if (t.hasAttribute('data-k-cmenu-midnight') || (t.tagName === 'A' && /\/midnight-theater\/?$/.test(t.getAttribute('href') || ''))) {
                    cmClose();
                }
            });
        }

        if (!document.documentElement.hasAttribute('data-k-cmenu-ready')) {
            document.documentElement.setAttribute('data-k-cmenu-ready', '1');
            /* 旧浮层 #k-cmenu 仍保留（兼容旧脚本）；主路径已改成 composer 内面板 */
            var menu = document.getElementById('k-cmenu');
            if (menu) {
                menu.addEventListener('click', function (e) {
                    var t = e.target.closest && e.target.closest('.k-cmenu__item, .k-cmenu__mode-btn');
                    if (!t) return;
                    if (t.hasAttribute('data-k-scope')) {
                        if (CM.skill === 'image') CM.skill = null;
                        CM.scope = t.getAttribute('data-k-scope');
                        cmSave(); cmSyncChips();
                    } else if (t.hasAttribute('data-k-mode-opt')) {
                        if (CM.skill === 'image') CM.skill = null;
                        CM.mode = t.getAttribute('data-k-mode-opt');
                        cmSave(); cmSyncChips();
                    } else if (t.hasAttribute('data-k-cmenu-img')) {
                        cmClose();
                        cmEnterImageSkill();
                    } else if (t.hasAttribute('data-k-cmenu-midnight') || (t.tagName === 'A' && /\/midnight-theater\/?$/.test(t.getAttribute('href') || ''))) {
                        cmClose();
                    }
                });
            }
            document.addEventListener('click', function (e) {
                var clearBtn = e.target.closest && e.target.closest('[data-k-chip-clear]');
                if (clearBtn) {
                    e.preventDefault();
                    e.stopPropagation();
                    cmClearSkill();
                    return;
                }
                if (e.target.closest && e.target.closest('[data-k-composer][data-k-menu-open="1"], #k-cmenu, .k-composer__plus')) return;
                cmClose();
            });
            document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape') cmClose();
            });
        }
        cmLoad();
        cmSyncChips();
    }

    /** 分享弹层底部「复制链接」填当前页 URL（对照 mirror；原先误放站点名）。 */
    function fillShareUrl() {
        var el = document.querySelector('[data-k-ov="share"] [data-k-share-url]');
        if (el) el.textContent = window.location.href;
    }

    /** 分享渠道格：一律复制当前页 URL，再按渠道给本地反馈（无原生 SDK；不落库）。
        「更多」优先 navigator.share；失败则回退复制 + toast。讨论/反馈仍走本地提交。 */
    function copyShareUrl(okKey, failKey) {
        var text = window.location.href;
        var done = function (ok) {
            kanjuToast(window.__kanjuT(ok ? (okKey || 'share_link_ok') : (failKey || 'inv_copy_fail')));
        };
        var legacyCopy = function () {
            try {
                var ta = document.createElement('textarea');
                ta.value = text;
                ta.setAttribute('readonly', '');
                ta.style.position = 'fixed';
                ta.style.left = '-9999px';
                document.body.appendChild(ta);
                ta.select();
                ta.setSelectionRange(0, text.length);
                var ok = document.execCommand('copy');
                document.body.removeChild(ta);
                return !!ok;
            } catch (e) { return false; }
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(function () { done(true); }, function () {
                done(legacyCopy());
            });
        } else {
            done(legacyCopy());
        }
    }

    function initShareExtras(root) {
        var scope = root || document;
        fillShareUrl();
        var items = scope.querySelectorAll('[data-k-ov="share"] .k-sharegrid__item:not([data-k-bound])');
        var toastKey = {
            link: 'share_link_ok',
            wechat: 'share_wechat_ok',
            weibo: 'share_weibo_ok',
            qq: 'share_qq_ok',
            qr: 'share_qr_ok',
            more: 'share_more_ok'
        };
        for (var i = 0; i < items.length; i++) {
            (function (el) {
                el.setAttribute('data-k-bound', '1');
                el.addEventListener('click', function () {
                    var ch = el.getAttribute('data-k-share-ch') || 'link';
                    if (ch === 'more' && navigator.share) {
                        navigator.share({
                            title: document.title || '',
                            url: window.location.href
                        }).then(function () {
                            kanjuToast(window.__kanjuT('share_more_ok'));
                        }).catch(function () {
                            copyShareUrl('share_native_fail');
                        });
                        return;
                    }
                    copyShareUrl(toastKey[ch] || 'share_link_ok');
                });
            })(items[i]);
        }
        initLocalPanelSubmit(scope);
        var submits = scope.querySelectorAll('.k-ov__foot button.k-btn:not([data-k-bound]):not([data-k-ov-close]):not([data-k-open]):not([data-k-local-confirm]):not([data-k-local-submit])');
        for (var j = 0; j < submits.length; j++) {
            submits[j].setAttribute('data-k-bound', '1');
            submits[j].addEventListener('click', function () { kanjuToast(window.__kanjuT('toast_soon')); });
        }
    }

    /** 讨论/反馈：本地成功态（对齐源站交互：校验 → toast → 清空 → 关弹层；不落库）。 */
    function initLocalPanelSubmit(scope) {
        var btns = scope.querySelectorAll('[data-k-local-submit]:not([data-k-bound])');
        for (var i = 0; i < btns.length; i++) {
            (function (btn) {
                btn.setAttribute('data-k-bound', '1');
                btn.addEventListener('click', function () {
                    var kind = btn.getAttribute('data-k-local-submit');
                    if (kind === 'comment') {
                        var panel = btn.closest('[data-k-talk-panel], [data-k-ov="comment"]')
                            || document.querySelector('[data-k-talk-panel]')
                            || document.getElementById('k-ov-comment');
                        if (!panel) return;
                        var input = panel.querySelector('[data-k-cm-input]');
                        var text = input ? String(input.value || '').trim() : '';
                        if (!text) {
                            kanjuToast(window.__kanjuT('toast_comment_empty'));
                            if (input) input.focus();
                            return;
                        }
                        var list = panel.querySelector('[data-k-cm-list]');
                        var empty = panel.querySelector('[data-k-cm-empty]');
                        if (empty) empty.remove();
                        if (list) {
                            var row = document.createElement('div');
                            row.className = 'k-cm__item';
                            row.textContent = text;
                            list.appendChild(row);
                        }
                        var n = list ? list.querySelectorAll('.k-cm__item').length : 1;
                        // 角标 = 标题真实条数（同步 +1），不再从旧假数累加
                        talkCmUpdateBadge(n);
                        if (input) input.value = '';
                        kanjuToast(window.__kanjuT('toast_comment_ok'));
                        // 仅弹层关闭；inline 面板保持打开
                        if (panel.getAttribute('data-k-ov') === 'comment' && window.kanjuOverlay && window.kanjuOverlay.close) {
                            window.kanjuOverlay.close({ skipHistory: true });
                        }
                        return;
                    }
                    if (kind === 'feedback') {
                        var fb = btn.closest('[data-k-fb-panel], [data-k-ov="feedback"]')
                            || document.querySelector('[data-k-fb-panel]')
                            || document.getElementById('k-ov-feedback');
                        if (!fb) return;
                        var ta = fb.querySelector('[data-k-fb-input]');
                        var desc = ta ? String(ta.value || '').trim() : '';
                        if (!desc) {
                            kanjuToast(window.__kanjuT('toast_feedback_empty'));
                            if (ta) ta.focus();
                            return;
                        }
                        var fbType = 'user_feedback';
                        var radios = fb.querySelectorAll('input[name="k-fb-type"]');
                        for (var r = 0; r < radios.length; r++) {
                            if (radios[r].checked) {
                                fbType = radios[r].value === 'play' ? 'playback_feedback' : 'bug_report';
                            }
                        }
                        if (!window.MacDebounce.lock(btn)) return;
                        var vodId = 0;
                        var cmOv = document.getElementById('k-ov-comment');
                        if (cmOv) vodId = parseInt(cmOv.getAttribute('data-k-cm-rid'), 10) || 0;
                        var headers = { 'Accept': 'application/json', 'Content-Type': 'application/json' };
                        if (window.__kanjuBearer) headers.Authorization = 'Bearer ' + window.__kanjuBearer;
                        fetch('/api/plugins/kanjutheme/reports/batch', {
                            method: 'POST',
                            credentials: 'same-origin',
                            headers: headers,
                            body: JSON.stringify({
                                events: [{
                                    type: fbType,
                                    vod_id: vodId,
                                    message: desc,
                                    client_at: new Date().toISOString()
                                }]
                            })
                        }).then(function (r) { return r.json(); }).then(function (j) {
                            window.MacDebounce.unlock(btn);
                            if (j && j.status === 'ok') {
                                if (ta) ta.value = '';
                                for (var r2 = 0; r2 < radios.length; r2++) {
                                    radios[r2].checked = radios[r2].value === 'play';
                                }
                                kanjuToast(window.__kanjuT('toast_feedback_ok'));
                                if (fb.getAttribute('data-k-ov') === 'feedback' && window.kanjuOverlay && window.kanjuOverlay.close) {
                                    window.kanjuOverlay.close({ skipHistory: true });
                                }
                            } else {
                                kanjuToast(window.__kanjuT('toast_feedback_empty'));
                            }
                        }).catch(function () {
                            window.MacDebounce.unlock(btn);
                            kanjuToast(window.__kanjuT('toast_feedback_empty'));
                        });
                    }
                });
            })(btns[i]);
        }
    }

    /** 首页分区渐显（任务 2.2）：只对**首屏以下**的分区做进视口渐显——
        首屏内不动画（加载即所见，像素门禁与 LCP 都不受影响）；
        JS 不可用时分区原样可见（隐藏态只在 JS 打了 data-k-reveal 后才生效）。 */
    function initHomeReveal(root) {
        var scope = root || document;
        var secs = scope.querySelectorAll('.k-sec:not([data-k-reveal])');
        var below = [];
        for (var i = 0; i < secs.length; i++) {
            // 只给首屏以下的打标记（CSS 只隐藏带标记的）—— 全打的话首屏内的
            // 分区藏了却没人观察它，整个内容区会一直空白（实测踩过）
            if (secs[i].getBoundingClientRect().top > window.innerHeight * 0.9) {
                below.push(secs[i]);
            }
        }
        if (!below.length) return;
        var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        // 关键：必须先确认能观察，再打 data-k-reveal。
        // 旧逻辑先藏再 return，会导致减动效/无 IO 时分区永久 opacity:0（首页像「没内容」）。
        if (reduce || !('IntersectionObserver' in window)) return;
        var io = new IntersectionObserver(function (entries) {
            for (var k = 0; k < entries.length; k++) {
                if (!entries[k].isIntersecting) continue;
                entries[k].target.classList.add('is-in');
                io.unobserve(entries[k].target);
            }
        }, { rootMargin: '120px 0px 120px 0px', threshold: 0.01 });
        for (var j = 0; j < below.length; j++) {
            below[j].setAttribute('data-k-reveal', '1');
            io.observe(below[j]);
        }
    }

    /** 分页链接补全（任务 5.3）：服务端只写 ?page=N，JS 把当前筛选参数（tid/year/wd…）合并回去。
        JS 不可用时退化成 ?page=N（丢筛选但能翻页）。 */
    function initPager(root) {
        var scope = root || document;
        var links = scope.querySelectorAll('a[data-k-page]:not([data-k-bound])');
        for (var i = 0; i < links.length; i++) {
            links[i].setAttribute('data-k-bound', '1');
            var n = links[i].getAttribute('data-k-page');
            if (!n) continue;
            var sp = new URLSearchParams(window.location.search);
            sp.set('page', n);
            links[i].setAttribute('href', window.location.pathname + '?' + sp.toString());
        }
    }

    /** 筛选条选中态（任务 5.1）：chip 链接的查询参数与当前 URL 全部吻合 → aria-current */
    function initFilters(root) {
        var scope = root || document;
        var bars = scope.querySelectorAll('[data-k-filter]:not([data-k-filter-bound])');
        var cur = new URLSearchParams(window.location.search);
        for (var i = 0; i < bars.length; i++) {
            bars[i].setAttribute('data-k-filter-bound', '1');
            var links = bars[i].querySelectorAll('a');
            for (var j = 0; j < links.length; j++) {
                var a = links[j];
                var q = a.getAttribute('href') || '';
                var qs = q.split('?')[1] || '';
                var hit;
                if (qs === '') {
                    // 「全部」chip：URL 上没有任何筛选参数时高亮
                    hit = ['tid', 'year', 'wd', 'class', 'area'].every(function (k) { return !cur.get(k); });
                } else {
                    hit = true;
                    var pairs;
                    try { pairs = new URLSearchParams(qs); } catch (e) { pairs = null; }
                    if (pairs) pairs.forEach(function (v, k) {
                        if (cur.get(k) !== v) hit = false;
                    });
                }
                if (hit) a.setAttribute('aria-current', 'true');
            }
        }
    }

    /** 列表项的站内链接：API 行没有 url 字段 —— module 名即路径段（vod/art/manga/…） */
    function itemHref(it) {
        if (it.url) return String(it.url);
        var id = it.id || '';
        if (!id) return '#';
        // 对照 mirror：列表/首页卡进播放页，不是 /vod/:id 详情
        return '/play/' + id + '/1/1';
    }

    /** 客户端卡片渲染（任务 2.1）：与 widget/content_card.twig 同一套 k-lcard 形状 */
    function kanjuCard(it) {
        var name = it.name || it.name_fallback || '';
        var pic = it.pic || it.pic_thumb || '';
        var remarks = it.remarks || '';
        var sub = it.sub || it.blurb || it.year || '';
        var href = itemHref(it);
        var ph = (window.__kanjuAssetBase || '/theme/kanju/asset') + '/images/placeholder/poster-1.svg';
        var html = '<a class="k-lcard" href="' + escHtml(href) + '">'
            + '<span class="k-lcard__poster"><img class="k-lcard__img" src="' + escHtml(pic || ph) + '" alt="' + escHtml(name) + '" loading="lazy" decoding="async">'
            + (remarks !== '' ? '<span class="k-lcard__badge">' + escHtml(remarks) + '</span>' : '')
            + '</span>'
            + (name !== '' ? '<span class="k-lcard__title">' + escHtml(name) + '</span>' : '')
            + (sub !== '' ? '<span class="k-lcard__meta">' + escHtml(sub) + '</span>' : '')
            + '</a>';
        var tpl = document.createElement('template');
        tpl.innerHTML = html.trim();
        return tpl.content.firstChild;
    }

    /** 客户端结果行渲染（任务 5.2 /search 结果区）：与 k-ais__row 同形状 */
    function kanjuRow(it) {
        var name = it.name || it.name_fallback || '';
        var pic = it.pic || it.pic_thumb || '';
        var href = itemHref(it);
        var meta = [it.year, it.remarks].filter(function (v) { return v && v !== ''; }).join(' · ');
        var ph = (window.__kanjuAssetBase || '/theme/kanju/asset') + '/images/placeholder/poster-1.svg';
        var html = '<article class="k-ais__row">'
            + '<a class="k-ais__poster" href="' + escHtml(href) + '">'
            + '<img src="' + escHtml(pic || ph) + '" alt="' + escHtml(name) + '" loading="lazy" decoding="async"></a>'
            + '<div class="k-ais__info"><h3><a href="' + escHtml(href) + '">' + escHtml(name) + '</a></h3>'
            + (meta !== '' ? '<p class="k-ais__meta">' + escHtml(meta) + '</p>' : '')
            + '</div></article>';
        var tpl = document.createElement('template');
        tpl.innerHTML = html.trim();
        return tpl.content.firstChild;
    }
    window.kanjuCard = kanjuCard;
    window.kanjuRow = kanjuRow;

    /** 骨架屏（参照 movie-skeleton-shimmer 同款）：kind=card(2:3 海报位) | row(横向条目位) */
    function kanjuSkeleton(kind) {
        var el = document.createElement('div');
        el.className = 'k-skel k-skel--' + kind;
        el.setAttribute('aria-hidden', 'true');
        return el;
    }
    function fillSkeletons(grid, kind, n, before) {
        for (var i = 0; i < n; i++) grid.insertBefore(kanjuSkeleton(kind), before || null);
    }
    function clearSkeletons(host) {
        var sk = host.querySelectorAll('.k-skel');
        for (var i = 0; i < sk.length; i++) sk[i].remove();
    }


    /** 主题侧 mock「加载更多」：片单广场 / 详情 / search_hub 无真分页接口时追加骨架卡 */
    function initPlMore(root) {
        var scope = root || document;
        var btns = scope.querySelectorAll('[data-k-pl-more-btn]:not([data-k-bound])');
        for (var i = 0; i < btns.length; i++) {
            (function (btn) {
                btn.setAttribute('data-k-bound', '1');
                btn.addEventListener('click', function () {
                    var wrap = btn.closest('.k-plmore') || btn.parentElement;
                    var hostSel = btn.getAttribute('data-k-pl-more-host');
                    var host = hostSel ? document.querySelector(hostSel) : (scope.querySelector('[data-k-pl-more]') || document.querySelector('[data-k-pl-more]'));
                    if (!host) return;
                    var kind = host.getAttribute('data-k-pl-more-kind') || 'card';
                    var batch = parseInt(host.getAttribute('data-k-pl-more-batch') || '6', 10) || 6;
                    var max = parseInt(host.getAttribute('data-k-pl-more-max') || '2', 10) || 2;
                    var round = parseInt(host.getAttribute('data-k-pl-more-round') || '0', 10) || 0;
                    if (round >= max) {
                        if (wrap) {
                            wrap.setAttribute('data-k-pl-more-done', '1');
                            var hint = wrap.querySelector('[data-k-inf-hint]');
                            if (hint) { hint.hidden = false; hint.textContent = window.__kanjuT ? window.__kanjuT('load_end') : '没有更多了'; }
                        }
                        return;
                    }
                    // 骨架闪一下再落卡
                    if (typeof fillSkeletons === 'function') {
                        try { fillSkeletons(host, kind === 'row' ? 'row' : 'card', batch); } catch (e) {}
                    }
                    setTimeout(function () {
                        if (typeof clearSkeletons === 'function') {
                            try { clearSkeletons(host); } catch (e) {}
                        }
                        var posters = ['poster-1.svg','poster-2.svg','poster-3.svg','poster-4.svg','poster-5.svg','poster-6.svg','poster-7.svg','poster-8.svg'];
                        var base = (window.__kanjuAssetBase || '/theme/kanju/asset') + '/images/placeholder/';
                        for (var k = 0; k < batch; k++) {
                            var n = round * batch + k + 1;
                            var poster = posters[n % posters.length];
                            var el;
                            if (kind === 'plcard') {
                                el = document.createElement('a');
                                el.className = 'k-plcard';
                                el.href = '/playlists/p' + (20 + n);
                                el.innerHTML = '<span class="k-plcard__cover"><img src="' + base + poster + '" alt="" loading="lazy"></span>' +
                                    '<span class="k-plcard__title">更多片单 ' + n + '</span>' +
                                    '<span class="k-plcard__meta">探索 · ' + (3 + (n % 40)) + ' 部影片</span>';
                            } else if (kind === 'pldet') {
                                el = document.createElement('div');
                                el.className = 'k-pldet__cell';
                                el.innerHTML = '<a class="k-pldet__poster" href="' + kanjuContentPath('/play/' + (1000 + n) + '/1/1') + '">' +
                                    '<img src="' + base + poster + '" alt="" loading="lazy">' +
                                    '<span class="k-pldet__shade" aria-hidden="true"></span>' +
                                    '<span class="k-pldet__name">续载作品 ' + n + '</span>' +
                                    '<span class="k-pldet__mt">2026 · 推荐</span></a>' +
                                    '<button type="button" class="k-pldet__add" data-k-toggle="playlist" data-k-open="playlist-picker" aria-pressed="false">加入片单</button>';
                            } else {
                                el = document.createElement('a');
                                el.className = 'k-lcard';
                                el.href = '/search?wd=more' + n;
                                el.innerHTML = '<span class="k-lcard__poster"><img class="k-lcard__img" src="' + base + poster + '" alt="" loading="lazy">' +
                                    '<span class="k-lcard__badge">更多</span></span>' +
                                    '<span class="k-lcard__title">发现影片 ' + n + '</span>' +
                                    '<span class="k-lcard__meta">2026 · 推荐</span>';
                            }
                            host.appendChild(el);
                        }
                        host.setAttribute('data-k-pl-more-round', String(round + 1));
                        if (round + 1 >= max && wrap) {
                            wrap.setAttribute('data-k-pl-more-done', '1');
                            var hint2 = wrap.querySelector('[data-k-inf-hint]');
                            if (hint2) { hint2.hidden = false; hint2.textContent = window.__kanjuT ? window.__kanjuT('load_end') : '没有更多了'; }
                        }
                    }, 380);
                });
            })(btns[i]);
        }
    }

    /** 列表滚动分页（任务 2.1）：容器 data-k-infinite（data-k-endpoint 去掉 page 参数的查询基址，
        data-k-page 当前页，data-k-total 总页数，data-k-kind=card|row）。
        IntersectionObserver 阈值 400px；无更多页即停，加载中给占位文案。 */
    function initInfiniteScroll(root) {
        var scope = root || document;
        var hosts = scope.querySelectorAll('[data-k-infinite]:not([data-k-inf-bound])');
        for (var i = 0; i < hosts.length; i++) {
            var host = hosts[i];
            host.setAttribute('data-k-inf-bound', '1');
            setupInfinite(host);
        }
    }

    function setupInfinite(host) {
        var endpoint = host.getAttribute('data-k-endpoint') || '';
        var kind = host.getAttribute('data-k-kind') || 'card';
        var grid = host.querySelector('[data-k-inf-target]') || host;
        var page = parseInt(host.getAttribute('data-k-page') || '1', 10) || 1;
        var totalPages = parseInt(host.getAttribute('data-k-total') || '1', 10) || 1;
        var busy = false;
        if (!endpoint || page >= totalPages) return;

        // 服务端不注入查询串（channel 页的筛选在 URL 上）：这里把当前筛选并进 JSON 端点，
        // per_page 与首屏一致，追加的卡片才接得上；搜索区用 data-k-wd 显式带词
        if (endpoint.indexOf('?') === -1) {
            var sp = new URLSearchParams(window.location.search);
            sp.delete('page');
            var wd = host.getAttribute('data-k-wd');
            if (wd) sp.set('wd', wd);
            var pp = host.getAttribute('data-k-perpage');
            if (pp) sp.set('per_page', pp);
            var qs = sp.toString();
            if (qs) endpoint += '?' + qs;
        }

        var state = host.querySelector('[data-k-inf-hint]');
        if (!state) {
            state = document.createElement('p');
            state.className = 'k-inf__state';
            host.appendChild(state);
        }
        state.textContent = '';

        var sentinel = document.createElement('div');
        sentinel.className = 'k-inf__sentinel';
        host.appendChild(sentinel);

        /** 哨兵是否已在「临近底部」窗口内（与 rootMargin 同一阈值） */
        function nearSentinel() {
            var r = sentinel.getBoundingClientRect();
            return r.top < window.innerHeight + 400 && r.bottom > -400;
        }

        function loadNext() {
            if (busy || page >= totalPages) return;
            busy = true;
            state.textContent = '';
            // 加载动画：参照是骨架微光，不出「加载中」文字
            fillSkeletons(grid, kind === 'row' ? 'row' : 'card', kind === 'row' ? 3 : 6, sentinel);
            var sep = endpoint.indexOf('?') === -1 ? '?' : '&';
            fetch(endpoint + sep + 'page=' + (page + 1), { credentials: 'same-origin' })
                .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
                .then(function (j) {
                    var d = (j && j.data) || {};
                    var items = d.items || [];
                    clearSkeletons(grid);
                    for (var k = 0; k < items.length; k++) {
                        // 必须插在哨兵**前面**：appendChild 会排到哨兵之后，哨兵不被推走，
                        // nearSentinel 恒真 → 连环取页一次涌出十几页（实测踩过）
                        grid.insertBefore(kind === 'row' ? kanjuRow(items[k]) : kanjuCard(items[k]), sentinel);
                    }
                    page = (d.pagination && d.pagination.page) || (page + 1);
                    totalPages = (d.pagination && d.pagination.total_pages) || totalPages;
                    busy = false;
                    if (page >= totalPages) {
                        state.textContent = window.__kanjuT('load_end');
                        return;   // 无更多页：停止
                    }
                    state.textContent = '';
                    // 受控续传：哨兵还在加载窗口内才继续（延时给图片/布局留落定时间，
                    // 避免观察器重挂造成连环爆发 —— 一次涌出十几页那种）
                    if (nearSentinel()) setTimeout(loadNext, 350);
                })
                .catch(function () {
                    busy = false;
                    clearSkeletons(grid);
                    state.textContent = '';
                    // 失败不再自动续传：滚动改变交叉状态后观察器会再触发（可重试）
                });
        }

        // 常驻观察器（不 unobserve）：交叉进入 → 触发一次；busy 期间忽略
        var io = new IntersectionObserver(function (entries) {
            for (var k = 0; k < entries.length; k++) {
                if (entries[k].isIntersecting) loadNext();
            }
        }, { rootMargin: '400px 0px' });
        io.observe(sentinel);
    }

    /** 打开登录弹层；preferredMode=register 时切到注册 tab（整页 /user/reg 闸门用）。 */

    var MAC_TOKEN_KEY = 'mac_user_token';

    function cookieGet(name) {
        var m = document.cookie.match(new RegExp('(?:^|; )' + name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '=([^;]*)'));
        return m ? decodeURIComponent(m[1]) : '';
    }
    function cookieSet(name, value, maxAgeSec) {
        var parts = [
            name + '=' + encodeURIComponent(value || ''),
            'path=/',
            'max-age=' + Math.max(0, Math.floor(Number(maxAgeSec) || 0)),
            'SameSite=Lax'
        ];
        if (window.location && window.location.protocol === 'https:') parts.push('Secure');
        document.cookie = parts.join(';');
    }
    function setMacUserToken(token, expiresIn) {
        token = String(token || '').trim();
        if (!token) {
            try { localStorage.removeItem(MAC_TOKEN_KEY); } catch (e) {}
            cookieSet(MAC_TOKEN_KEY, '', 0);
            return;
        }
        try { localStorage.setItem(MAC_TOKEN_KEY, token); } catch (e) {}
        cookieSet(MAC_TOKEN_KEY, token, expiresIn > 0 ? expiresIn : 30 * 86400);
    }
    function getMacUserToken() {
        try {
            var ls = localStorage.getItem(MAC_TOKEN_KEY);
            if (ls) return ls;
        } catch (e) {}
        return cookieGet(MAC_TOKEN_KEY) || '';
    }

    /** 共享页缓存会把 SSR user 打成游客；用 Bearer + /api/auth/me 补齐壳层登录态。 */
    function applyAuthShell(me) {
        if (!me) return;
        var name = (me.nick_name || me.name || me.user_name || '').trim() || '会员';
        var portrait = me.portrait_thumb || me.portrait || me.user_portrait || '';
        document.documentElement.setAttribute('data-k-auth', 'user');
        var names = document.querySelectorAll('[data-k-name]');
        for (var i = 0; i < names.length; i++) {
            names[i].textContent = name;
            names[i].removeAttribute('data-k-guest-nick');
        }
        var subs = document.querySelectorAll('[data-k-sub]');
        for (var s = 0; s < subs.length; s++) {
            subs[s].textContent = window.__kanjuLabel('rail_acc_active', '账号已登录');
        }
        var avatars = document.querySelectorAll('[data-k-avatar]');
        for (var a = 0; a < avatars.length; a++) {
            var av = avatars[a];
            av.removeAttribute('data-k-guest-av');
            av.setAttribute('data-k-user-av', '1');
            av.setAttribute('aria-label', name);
            av.style.background = '';
            av.style.borderColor = '';
            av.style.color = '';
            if (portrait) {
                av.textContent = '';
                av.style.backgroundImage = 'url("' + String(portrait).replace(/["\\]/g, '') + '")';
                av.style.backgroundSize = 'cover';
                av.style.backgroundPosition = 'center';
            } else {
                av.style.backgroundImage = '';
                av.textContent = name.charAt(0);
            }
        }
        var foot = document.querySelector('[data-k-foot]');
        if (foot) {
            foot.classList.remove('k-rail-foot--user');
            foot.innerHTML =
                '<button type="button" class="k-btn k-btn--outline" data-k-open="settings">' +
                window.__kanjuLabel('rail_settings_account', '设置与账号') + '</button>';
            initSettingsPanel(document);
        }
        var setAccount = document.querySelector('[data-k-set-account]');
        if (setAccount) setAccount.hidden = false;
        var setLogoutFoot = document.querySelector('[data-k-set-logout-foot]');
        if (setLogoutFoot) setLogoutFoot.hidden = false;
        initLogoutClear(document);
        hideRailGuestWarn();
        var rail = document.querySelector('.k-rail');
        if (rail) rail.setAttribute('data-k-auth', 'user');
        refreshRailQuota(document);
        // 收起态：登录图标换成会员中心
        var miniLogin = document.querySelector('.k-rail-mini [data-k-login]');
        if (miniLogin) {
            var profBtn = document.createElement('button');
            profBtn.type = 'button';
            profBtn.className = 'k-iconbtn';
            profBtn.setAttribute('data-k-open', 'edit-profile');
            profBtn.setAttribute('aria-label', window.__kanjuLabel('rail_edit_profile', '编辑资料'));
            profBtn.innerHTML = miniLogin.innerHTML;
            miniLogin.replaceWith(profBtn);
        }
        document.body.removeAttribute('data-k-raildata');
        initRailData();
        initContinueWatching(document);
        var dynPg = document.querySelector('[data-k-dynamics-sessions]');
        if (dynPg) {
            dynPg.removeAttribute('data-k-dyn-bound');
            initDynamicsSessions(document);
        }
    }

    function fetchMeAndApplyAuth() {
        var t = window.__kanjuBearer;
        if (!t) return Promise.reject(new Error('no token'));
        return fetch('/api/auth/me', {
            headers: { 'Accept': 'application/json', 'Authorization': 'Bearer ' + t },
            credentials: 'same-origin'
        }).then(function (r) {
            // 502/HTML 错误页解析 JSON 会抛 SyntaxError：吞掉，只保留 HTTP 状态码给调用方判断
            return r.json().catch(function () { return null; }).then(function (j) {
                return { ok: r.ok, status: r.status, j: j };
            });
        }).then(function (res) {
            if (!(res.ok && res.j && res.j.status === 'ok' && res.j.data)) {
                var e = new Error((res.j && res.j.message) || 'me failed');
                e.status = res.status;
                throw e;
            }
            applyAuthShell(res.j.data);
            applyMinePageAuth(res.j.data);
            return res.j.data;
        });
    }

    /**
     * token 是否被服务端明确拒绝（401）。网络中断/超时/5xx/限流都不算：
     * 此时服务端会话（HttpOnly 页面 Cookie）仍有效，清掉本地 Bearer 会造成
     * 「页面显示已登录、点收藏/加入片单却弹登录框」。
     */
    function isAuthRejected(err) {
        return !!err && err.status === 401;
    }

    /** 登录成功后刷新「我的」页头像 / 身份 / 余额（不整页重载）。 */
    function applyMinePageAuth(me) {
        var page = document.querySelector('.mine-page');
        if (!page || !me) return;
        var id = me.id || me.user_id || 0;
        var name = (me.nick_name || me.name || me.user_name || '').trim();
        if (!name) name = id ? ('用户' + id) : '会员';
        var portrait = me.portrait_thumb || me.portrait || me.user_portrait || '';
        var points = (me.points != null) ? me.points : me.user_points;
        var group = '';
        if (me.primary_group && me.primary_group.name) group = me.primary_group.name;
        else if (me.group && (me.group.group_name || me.group.name)) group = me.group.group_name || me.group.name;
        else group = me.group_name || '普通会员';

        var title = page.querySelector('[data-mine-name], #mine-page-title, .mine-page__identity h1');
        if (title) title.textContent = name;

        var avatar = page.querySelector('[data-mine-avatar], .mine-page__avatar');
        if (avatar && portrait) {
            var wrap = avatar.querySelector('.vv-image');
            if (!wrap) {
                wrap = document.createElement('span');
                wrap.className = 'vv-image vv-image--loaded';
                wrap.setAttribute('data-state', 'loaded');
                avatar.appendChild(wrap);
            }
            var img = wrap.querySelector('img');
            if (!img) {
                img = document.createElement('img');
                img.className = 'vv-image__element';
                img.loading = 'eager';
                wrap.appendChild(img);
            }
            img.src = String(portrait);
            img.alt = name;
        }

        var meta = page.querySelector('[data-mine-meta], .mine-page__member-meta');
        if (meta) {
            meta.innerHTML =
                '<span class="mine-page__status">' +
                '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" class="mine-icon" aria-hidden="true"><path fill-rule="evenodd" d="M12.516 2.17a.75.75 0 0 0-1.032 0 11.209 11.209 0 0 1-7.877 3.08.75.75 0 0 0-.722.515A12.74 12.74 0 0 0 2.25 9.75c0 5.942 4.064 10.933 9.563 12.348a.749.749 0 0 0 .374 0c5.499-1.415 9.563-6.406 9.563-12.348 0-1.39-.223-2.73-.635-3.985a.75.75 0 0 0-.722-.516l-.143.001c-2.996 0-5.717-1.17-7.734-3.08Zm3.094 8.016a.75.75 0 1 0-1.22-.872l-3.236 4.53L9.53 12.22a.75.75 0 0 0-1.06 1.06l2.25 2.25a.75.75 0 0 0 1.14-.094l3.75-5.25Z" clip-rule="evenodd"/></svg>' +
                ' 已登录</span>' +
                '<span class="mine-page__level"></span>';
            var level = meta.querySelector('.mine-page__level');
            if (level) level.textContent = group;
        }

        var idLine = page.querySelector('[data-mine-idline], .mine-page__identity p');
        if (idLine) idLine.textContent = id ? ('ID：' + id) : '';

        var amt = page.querySelector('[data-mine-points], .mine-page__amount strong');
        if (amt && points != null) amt.textContent = String(points);

        var edit = page.querySelector('.mine-page__profile-edit');
        if (edit) {
            edit.setAttribute('href', '/user/info');
            edit.removeAttribute('data-k-login');
        }
        var info = page.querySelector('[data-mine-login-info]');
        if (info) {
            info.setAttribute('href', '/user/info');
            info.removeAttribute('data-k-login');
        }
    }

    /** 游客琥珀条：CSS 有 display:flex，必须 hidden + 规则配套，否则登录后仍看得见。 */
    function hideRailGuestWarn() {
        var warns = document.querySelectorAll('.k-rail-warn, [data-k-warn]');
        for (var i = 0; i < warns.length; i++) {
            warns[i].hidden = true;
            warns[i].setAttribute('hidden', '');
        }
    }

    function bootstrapAuthFromCookie() {
        if (!window.__kanjuBearer) {
            var tok = getMacUserToken();
            if (tok) window.__kanjuBearer = tok;
        }
        if (!window.__kanjuBearer) return;
        // Cookie/Bearer 已在：立刻藏游客条，避免 /api/auth/me 返回前闪一下。
        hideRailGuestWarn();
        document.documentElement.setAttribute('data-k-auth', 'user');
        // 首页 SSR 已是 user 时也要拉 /api/auth/me 画头像。
        // 只刷新列表会让内页（缓存成游客、先画了字头）和首页（空头像）来回变。
        fetchMeAndApplyAuth().catch(function (err) {
            // 仅 401 才清 token（避免反复 401）；临时故障保留 token，稍后重试一次
            if (isAuthRejected(err)) {
                setMacUserToken('', 0);
                window.__kanjuBearer = '';
                return;
            }
            setTimeout(function () {
                if (!window.__kanjuBearer) return;
                fetchMeAndApplyAuth().catch(function (err2) {
                    if (isAuthRejected(err2)) {
                        setMacUserToken('', 0);
                        window.__kanjuBearer = '';
                    }
                });
            }, 3000);
        });
    }


    function openLoginOverlay(preferredMode) {
        if (!window.kanjuOverlay || typeof window.kanjuOverlay.open !== 'function') return;
        window.kanjuOverlay.open('login');
        var want = preferredMode === 'register' ? 'register' : 'login';
        setTimeout(function () {
            var tab = document.querySelector('[data-k-ov="login"] [data-k-mode="' + want + '"]');
            if (tab) tab.click();
        }, 0);
    }
    window.openLoginOverlay = openLoginOverlay;

    /** 账号登录 / 注册弹层：左栏「登录账号」原先 data-k-login 没有任何 JS 接（死按钮）。
        真行为：POST /api/auth/login|register；成功时服务端 Set-Cookie cmsai_user_token，
        刷新页面即登录态（服务端渲染的左栏随之更新）。失败把服务端 message 原样显示。 */

    /** 首页追剧日历：点选日停留本页高亮（对照 mirror）；cmd/ctrl/中键仍进 /updates。 */
    function initCal(root) {
        var scope = root || document;
        var cals = scope.querySelectorAll('[data-k-cal]:not([data-k-bound])');
        for (var i = 0; i < cals.length; i++) {
            (function (cal) {
                cal.setAttribute('data-k-bound', '1');
                // capture：抢在 htmx boost 之前；仅首页页内点选（对照 mirror）
                cal.addEventListener('click', function (e) {
                    var day = e.target.closest && e.target.closest('a.k-cal__day');
                    if (!day || !cal.contains(day)) return;
                    if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button === 1) return;
                    var path = (location.pathname || '/').replace(/\/+$/, '') || '/';
                    if (path !== '/') return; // 非首页仍走 /updates（boost 或整页）
                    e.preventDefault();
                    e.stopPropagation();
                    if (e.stopImmediatePropagation) e.stopImmediatePropagation();
                    var date = day.getAttribute('data-k-cal-date') || '';
                    var days = cal.querySelectorAll('.k-cal__day');
                    for (var j = 0; j < days.length; j++) {
                        var dEl = days[j];
                        if ((dEl.getAttribute('data-k-cal-date') || '') === date) {
                            dEl.setAttribute('aria-current', 'date');
                        } else {
                            dEl.removeAttribute('aria-current');
                        }
                    }
                    var chans = document.querySelector('[data-k-cal-chans]');
                    if (chans) {
                        chans.setAttribute('data-k-cal-date', date);
                        chans.classList.add('is-cal-pulse');
                        window.setTimeout(function () { chans.classList.remove('is-cal-pulse'); }, 220);
                    }
                    try {
                        window.dispatchEvent(new CustomEvent('kanju:cal-day', { detail: { date: date } }));
                    } catch (err) { /* ignore */ }
                }, true);
            })(cals[i]);
        }
    }


    function initEditProfile(root) {
        var scope = root || document;
        var ov = document.querySelector('[data-k-ov="edit-profile"]');
        if (!ov) return;

        // tabs
        if (!ov.hasAttribute('data-k-ep-tabs-bound')) {
            ov.setAttribute('data-k-ep-tabs-bound', '1');
            var tabs = ov.querySelectorAll('[data-k-ep-tab]');
            tabs.forEach(function (tab) {
                tab.addEventListener('click', function () {
                    var key = tab.getAttribute('data-k-ep-tab');
                    tabs.forEach(function (t) {
                        var on = t === tab;
                        t.classList.toggle('is-active', on);
                        t.setAttribute('aria-selected', on ? 'true' : 'false');
                    });
                    var panes = ov.querySelectorAll('[data-k-ep-pane]');
                    for (var i = 0; i < panes.length; i++) {
                        var show = panes[i].getAttribute('data-k-ep-pane') === key;
                        panes[i].hidden = !show;
                    }
                });
            });
        }

        function fillFromMe(me) {
            if (!me) return;
            ov.__kEpMe = me;
            var nick = ov.querySelector('[name="nick_name"]');
            if (nick && !nick.value) nick.value = me.nick_name || me.name || '';
            var preview = ov.querySelector('[data-k-ep-avatar-preview]');
            if (preview) {
                var pic = me.portrait_thumb || me.portrait || '';
                var label = (me.nick_name || me.name || '?').charAt(0);
                if (pic) {
                    preview.style.backgroundImage = 'url(' + pic + ')';
                    preview.textContent = '';
                } else {
                    preview.style.backgroundImage = '';
                    preview.textContent = label;
                }
            }
            var bindBtns = ov.querySelectorAll('[data-k-ep-bind]');
            for (var bi = 0; bi < bindBtns.length; bi++) {
                var b = bindBtns[bi];
                var ch = b.getAttribute('data-k-ep-bind');
                var bound = !!(ch === 'phone' ? me.phone : me.email);
                var lab = bound
                    ? (b.getAttribute('data-k-ep-bind-label-bound') || b.textContent)
                    : (b.getAttribute('data-k-ep-bind-label-bind') || b.textContent);
                b.textContent = lab;
                b.setAttribute('data-k-ep-bound', bound ? '1' : '0');
            }
        }

        // open: load me
        if (!ov.hasAttribute('data-k-ep-open-bound')) {
            ov.setAttribute('data-k-ep-open-bound', '1');
            var mo = new MutationObserver(function () {
                if (ov.hidden) return;
                if (!window.__kanjuBearer) {
                    if (window.kanjuOverlay) window.kanjuOverlay.close();
                    openLoginOverlay('login');
                    return;
                }
                fetch('/api/auth/me', {
                    headers: { 'Accept': 'application/json', 'Authorization': 'Bearer ' + window.__kanjuBearer },
                    credentials: 'same-origin'
                }).then(function (r) { return r.json(); }).then(function (j) {
                    if (j && j.status === 'ok' && j.data) fillFromMe(j.data);
                }).catch(function () {});
            });
            mo.observe(ov, { attributes: true, attributeFilter: ['hidden'] });
        }

        var form = ov.querySelector('[data-k-edit-profile-form]');
        if (form && !form.hasAttribute('data-k-bound')) {
            form.setAttribute('data-k-bound', '1');
            var err = form.querySelector('[data-k-ep-err]');
            var ok = form.querySelector('[data-k-ep-ok]');
            form.addEventListener('submit', function (e) {
                e.preventDefault();
                e.stopPropagation();
                if (err) { err.hidden = true; err.textContent = ''; }
                if (ok) { ok.hidden = true; }
                if (!window.__kanjuBearer) { openLoginOverlay('login'); return; }
                var nickEl = form.querySelector('[name="nick_name"]');
                var nick = nickEl ? String(nickEl.value || '').trim() : '';
                var btn = form.querySelector('[data-k-ep-save]');
                if (btn) btn.disabled = true;
                fetch('/api/user/profile', {
                    method: 'PUT',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'Authorization': 'Bearer ' + window.__kanjuBearer
                    },
                    credentials: 'same-origin',
                    body: JSON.stringify({ nick_name: nick })
                }).then(function (r) {
                    return r.json().then(function (j) { return { ok: r.ok, j: j }; });
                }).then(function (res) {
                    if (btn) btn.disabled = false;
                    if (res.ok && res.j && res.j.status === 'ok') {
                        if (ok) { ok.textContent = '保存成功'; ok.hidden = false; }
                        kanjuToast('保存成功');
                        fetchMeAndApplyAuth().catch(function () {});
                    } else {
                        var msg = (res.j && res.j.message) || '保存失败';
                        if (err) { err.textContent = msg; err.hidden = false; }
                        kanjuToast(msg);
                    }
                }).catch(function () {
                    if (btn) btn.disabled = false;
                    if (err) { err.textContent = '网络错误'; err.hidden = false; }
                });
            });

            var file = form.querySelector('[data-k-ep-file]');
            if (file) {
                file.addEventListener('change', function () {
                    if (!file.files || !file.files[0]) return;
                    if (!window.__kanjuBearer) { openLoginOverlay('login'); return; }
                    // 上传在途时禁用文件框，防止再选一张并发上传
                    if (!window.MacDebounce.lock(file)) return;
                    var fd = new FormData();
                    fd.append('file', file.files[0]);
                    fetch('/api/user/portrait', {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: { 'Authorization': 'Bearer ' + window.__kanjuBearer },
                        body: fd
                    }).then(function (r) {
                        return r.json().then(function (j) { return { ok: r.ok, j: j }; });
                    }).then(function (res) {
                        window.MacDebounce.unlock(file);
                        if (res.ok && res.j && res.j.status === 'ok') {
                            kanjuToast('头像已更新');
                            fetchMeAndApplyAuth().then(function (me) { fillFromMe(me); }).catch(function () {});
                        } else {
                            kanjuToast((res.j && res.j.message) || '上传失败');
                        }
                    }).catch(function () { window.MacDebounce.unlock(file); kanjuToast('网络错误'); });
                });
            }
            var reset = form.querySelector('[data-k-ep-avatar-reset]');
            if (reset) {
                reset.addEventListener('click', function () {
                    if (!window.__kanjuBearer) { openLoginOverlay('login'); return; }
                    if (!window.MacDebounce.lock(reset)) return;
                    fetch('/api/user/portrait', {
                        method: 'DELETE',
                        credentials: 'same-origin',
                        headers: { 'Authorization': 'Bearer ' + window.__kanjuBearer, 'Accept': 'application/json' }
                    }).then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
                      .then(function (res) {
                          window.MacDebounce.unlock(reset);
                          if (res.ok && res.j && res.j.status === 'ok') {
                              kanjuToast('已恢复默认头像');
                              fetchMeAndApplyAuth().then(function (me) { fillFromMe(me); }).catch(function () {});
                          } else kanjuToast((res.j && res.j.message) || '操作失败');
                      }).catch(function () { window.MacDebounce.unlock(reset); kanjuToast('网络错误'); });
                });
            }
        }

        var sec = ov.querySelector('[data-k-ep-security-form]');
        if (sec && !sec.hasAttribute('data-k-bound')) {
            sec.setAttribute('data-k-bound', '1');
            var serr = sec.querySelector('[data-k-ep-sec-err]');
            var sok = sec.querySelector('[data-k-ep-sec-ok]');
            sec.addEventListener('submit', function (e) {
                e.preventDefault();
                e.stopPropagation();
                if (serr) { serr.hidden = true; }
                if (sok) { sok.hidden = true; }
                if (!window.__kanjuBearer) { openLoginOverlay('login'); return; }
                var oldPwd = sec.querySelector('[name="user_pwd"]');
                var newPwd = sec.querySelector('[name="user_pwd1"]');
                var newPwd2 = sec.querySelector('[name="user_pwd2"]');
                if (!oldPwd || !newPwd || !newPwd2) return;
                if (String(newPwd.value) !== String(newPwd2.value)) {
                    if (serr) { serr.textContent = '两次输入密码不一致'; serr.hidden = false; }
                    return;
                }
                if (!window.MacDebounce.lock(sec)) return;
                fetch('/api/user/password', {
                    method: 'PUT',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'Authorization': 'Bearer ' + window.__kanjuBearer
                    },
                    credentials: 'same-origin',
                    body: JSON.stringify({
                        old_password: String(oldPwd.value || ''),
                        new_password: String(newPwd.value || '')
                    })
                }).then(function (r) {
                    return r.json().then(function (j) { return { ok: r.ok, j: j }; });
                }).then(function (res) {
                    window.MacDebounce.unlock(sec);
                    if (res.ok && res.j && res.j.status === 'ok') {
                        if (sok) { sok.textContent = '密码已更新'; sok.hidden = false; }
                        kanjuToast('密码已更新');
                        oldPwd.value = newPwd.value = newPwd2.value = '';
                    } else {
                        var msg = (res.j && res.j.message) || '修改失败';
                        if (serr) { serr.textContent = msg; serr.hidden = false; }
                        kanjuToast(msg);
                    }
                }).catch(function () {
                    window.MacDebounce.unlock(sec);
                    if (serr) { serr.textContent = '网络错误'; serr.hidden = false; }
                });
            });
        }

        /* 邮箱/手机绑定：嵌套子面板，对接 /api/user/bind*，不跳 /user/bind */
        if (!ov.hasAttribute('data-k-ep-bind-bound')) {
            ov.setAttribute('data-k-ep-bind-bound', '1');
            var bindSheet = ov.querySelector('[data-k-ep-bind-sheet]');
            var bindForm = ov.querySelector('[data-k-ep-bind-form]');
            var bindReadonly = ov.querySelector('[data-k-ep-bind-readonly]');
            var bindTitle = ov.querySelector('[data-k-ep-bind-title]');
            var bindErr = ov.querySelector('[data-k-ep-bind-err]');
            var bindOk = ov.querySelector('[data-k-ep-bind-ok]');
            var bindChannel = ov.querySelector('[data-k-ep-bind-channel]');
            var bindTarget = ov.querySelector('[data-k-ep-bind-target]');
            var bindTargetLabel = ov.querySelector('[data-k-ep-bind-target-label]');
            var bindIntro = ov.querySelector('[data-k-ep-bind-intro]');
            var bindAlready = ov.querySelector('[data-k-ep-bind-already]');
            var bindRoLabel = ov.querySelector('[data-k-ep-bind-ro-label]');
            var bindRoValue = ov.querySelector('[data-k-ep-bind-ro-value]');
            var bindSend = ov.querySelector('[data-k-ep-bind-send]');
            var bindSubmit = ov.querySelector('[data-k-ep-bind-submit]');
            var bindCode = ov.querySelector('[data-k-ep-bind-code]');
            var bindPwd = ov.querySelector('[data-k-ep-bind-pwd]');

            function showBindErr(msg) {
                if (!bindErr) return;
                if (msg) { bindErr.textContent = msg; bindErr.hidden = false; }
                else { bindErr.textContent = ''; bindErr.hidden = true; }
            }
            function showBindOk(msg) {
                if (!bindOk) return;
                if (msg) { bindOk.textContent = msg; bindOk.hidden = false; }
                else { bindOk.textContent = ''; bindOk.hidden = true; }
            }
            function closeBindSheet() {
                if (!bindSheet) return;
                bindSheet.hidden = true;
                showBindErr('');
                showBindOk('');
            }
            function openBindSheet(channel) {
                if (!bindSheet) return;
                var ch = channel === 'phone' ? 'phone' : 'email';
                var me = ov.__kEpMe || {};
                var boundVal = ch === 'phone' ? (me.phone || '') : (me.email || '');
                if (bindTitle) {
                    bindTitle.textContent = bindTitle.getAttribute(ch === 'phone' ? 'data-title-phone' : 'data-title-email') || bindTitle.textContent;
                }
                if (bindChannel) bindChannel.value = ch;
                showBindErr('');
                showBindOk('');
                if (boundVal) {
                    if (bindForm) bindForm.hidden = true;
                    if (bindIntro) bindIntro.hidden = true;
                    if (bindReadonly) bindReadonly.hidden = false;
                    if (bindAlready) {
                        bindAlready.textContent = bindAlready.getAttribute(ch === 'phone' ? 'data-msg-phone' : 'data-msg-email') || '';
                    }
                    if (bindRoLabel && bindTargetLabel) {
                        bindRoLabel.textContent = bindTargetLabel.getAttribute(ch === 'phone' ? 'data-label-phone' : 'data-label-email') || '';
                    }
                    if (bindRoValue) bindRoValue.value = boundVal;
                } else {
                    if (bindReadonly) bindReadonly.hidden = true;
                    if (bindForm) bindForm.hidden = false;
                    if (bindIntro) bindIntro.hidden = false;
                    if (bindTargetLabel) {
                        bindTargetLabel.textContent = bindTargetLabel.getAttribute(ch === 'phone' ? 'data-label-phone' : 'data-label-email') || '';
                    }
                    if (bindTarget) {
                        bindTarget.value = '';
                        bindTarget.placeholder = bindTarget.getAttribute(ch === 'phone' ? 'data-ph-phone' : 'data-ph-email') || '';
                    }
                    if (bindCode) bindCode.value = '';
                    if (bindPwd) bindPwd.value = '';
                }
                bindSheet.hidden = false;
                var focusEl = boundVal ? (ov.querySelector('[data-k-ep-bind-back]')) : bindTarget;
                if (focusEl && focusEl.focus) try { focusEl.focus({ preventScroll: true }); } catch (ex) {}
            }

            var openers = ov.querySelectorAll('[data-k-ep-bind]');
            for (var oi = 0; oi < openers.length; oi++) {
                openers[oi].addEventListener('click', function (e) {
                    e.preventDefault();
                    e.stopPropagation();
                    openBindSheet(this.getAttribute('data-k-ep-bind'));
                });
            }
            var backs = ov.querySelectorAll('[data-k-ep-bind-back]');
            for (var bi = 0; bi < backs.length; bi++) {
                backs[bi].addEventListener('click', function (e) {
                    e.preventDefault();
                    closeBindSheet();
                });
            }
            // 关编辑资料时一并收起绑定子面板
            var moBind = new MutationObserver(function () {
                if (ov.hidden) closeBindSheet();
            });
            moBind.observe(ov, { attributes: true, attributeFilter: ['hidden'] });

            if (bindSend) {
                bindSend.addEventListener('click', function () {
                    showBindErr('');
                    showBindOk('');
                    if (!window.__kanjuBearer) { openLoginOverlay('login'); return; }
                    var ch = bindChannel ? bindChannel.value : 'email';
                    var target = bindTarget ? String(bindTarget.value || '').trim() : '';
                    if (!target) { showBindErr(ch === 'phone' ? '请输入手机号码' : '请输入邮箱'); return; }
                    bindSend.disabled = true;
                    fetch('/api/user/bind/send-code', {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'Authorization': 'Bearer ' + window.__kanjuBearer
                        },
                        body: JSON.stringify({ channel: ch, target: target })
                    }).then(function (r) {
                        return r.json().then(function (j) { return { ok: r.ok, j: j }; });
                    }).then(function (res) {
                        bindSend.disabled = false;
                        if (res.ok && res.j && res.j.status === 'ok') {
                            kanjuToast('验证码已发送');
                            showBindOk('验证码已发送');
                        } else {
                            var msg = (res.j && res.j.message) || '发送失败';
                            showBindErr(msg);
                            kanjuToast(msg);
                        }
                    }).catch(function () {
                        bindSend.disabled = false;
                        showBindErr('网络错误');
                    });
                });
            }

            if (bindForm) {
                bindForm.addEventListener('submit', function (e) {
                    e.preventDefault();
                    e.stopPropagation();
                    showBindErr('');
                    showBindOk('');
                    if (!window.__kanjuBearer) { openLoginOverlay('login'); return; }
                    var ch = bindChannel ? bindChannel.value : 'email';
                    var payload = {
                        channel: ch,
                        target: bindTarget ? String(bindTarget.value || '').trim() : '',
                        code: bindCode ? String(bindCode.value || '').trim() : '',
                        password: bindPwd ? String(bindPwd.value || '') : ''
                    };
                    if (!payload.target || !payload.code || !payload.password) {
                        showBindErr('请完整填写绑定信息');
                        return;
                    }
                    if (bindSubmit) bindSubmit.disabled = true;
                    fetch('/api/user/bind', {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'Authorization': 'Bearer ' + window.__kanjuBearer
                        },
                        body: JSON.stringify(payload)
                    }).then(function (r) {
                        return r.json().then(function (j) { return { ok: r.ok, j: j }; });
                    }).then(function (res) {
                        if (bindSubmit) bindSubmit.disabled = false;
                        if (res.ok && res.j && res.j.status === 'ok') {
                            kanjuToast('绑定成功');
                            showBindOk('绑定成功');
                            fetch('/api/auth/me', {
                                headers: { 'Accept': 'application/json', 'Authorization': 'Bearer ' + window.__kanjuBearer },
                                credentials: 'same-origin'
                            }).then(function (r) { return r.json(); }).then(function (j) {
                                if (j && j.status === 'ok' && j.data) fillFromMe(j.data);
                            }).catch(function () {});
                            setTimeout(closeBindSheet, 600);
                        } else {
                            var msg = (res.j && res.j.message) || '绑定失败';
                            showBindErr(msg);
                            kanjuToast(msg);
                        }
                    }).catch(function () {
                        if (bindSubmit) bindSubmit.disabled = false;
                        showBindErr('网络错误');
                    });
                });
            }
        }

        var prefs = ov.querySelector('[data-k-ep-prefs]');
        if (prefs && !prefs.hasAttribute('data-k-bound')) {
            prefs.setAttribute('data-k-bound', '1');
            var storeKey = 'k_ep_prefs';
            var saved = {};
            try { saved = JSON.parse(localStorage.getItem(storeKey) || '{}') || {}; } catch (ex) { saved = {}; }
            var inputs = prefs.querySelectorAll('[data-k-ep-pref]');
            for (var pi = 0; pi < inputs.length; pi++) {
                (function (inp) {
                    var key = inp.getAttribute('data-k-ep-pref');
                    if (Object.prototype.hasOwnProperty.call(saved, key)) inp.checked = !!saved[key];
                    inp.addEventListener('change', function () {
                        saved[key] = !!inp.checked;
                        try { localStorage.setItem(storeKey, JSON.stringify(saved)); } catch (ex) {}
                        kanjuToast('已保存');
                    });
                })(inputs[pi]);
            }
        }
    }



    /** 注销前清本地 mac_user_token，避免共享页缓存下残留 Bearer */
    function initLogoutClear(root) {
        var scope = root || document;
        var links = scope.querySelectorAll('a[href="/user/logout"]:not([data-k-logout-bound])');
        for (var i = 0; i < links.length; i++) {
            links[i].setAttribute('data-k-logout-bound', '1');
            links[i].addEventListener('click', function () {
                setMacUserToken('', 0);
                window.__kanjuBearer = '';
                if (window.kanjuOverlay && window.kanjuOverlay.close) {
                    window.kanjuOverlay.close({ skipHistory: true });
                }
            });
        }
    }

    function initLogin(root) {
        var scope = root || document;
        var triggers = scope.querySelectorAll('[data-k-login]:not([data-k-bound])');
        for (var ti = 0; ti < triggers.length; ti++) {
            (function (trigger) {
                trigger.setAttribute('data-k-bound', '1');
                // capture + stop：抢在 hx-boost 之前，避免「去登录」等 <a href="/user/login"> 软跳离开当前页
                if (trigger.tagName === 'A') {
                    trigger.setAttribute('hx-boost', 'false');
                    trigger.setAttribute('data-hx-boost', 'false');
                }
                trigger.addEventListener('click', function (e) {
                    if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button === 1) return;
                    // 登录成功后会摘掉 data-k-login，但监听还在；已登录就放行真实 href。
                    if (!trigger.hasAttribute('data-k-login')) return;
                    e.preventDefault();
                    e.stopPropagation();
                    if (e.stopImmediatePropagation) e.stopImmediatePropagation();
                    openLoginOverlay(trigger.getAttribute('data-k-auth-open') || 'login');
                }, true);
            })(triggers[ti]);
        }

        var form = scope.querySelector('[data-k-login-form]');
        if (!form || form.hasAttribute('data-k-bound')) return;
        form.setAttribute('data-k-bound', '1');
        var mode = 'login';
        var tabs = form.querySelectorAll('.k-login__tabs > button');
        function setRegOnly(on) {
            var nodes = form.querySelectorAll('[data-k-reg-only]');
            for (var i = 0; i < nodes.length; i++) {
                // 登录 tab 必须藏协议/确认密码；属性+属性同步，防 CSS display 盖掉
                nodes[i].hidden = !on;
                if (on) nodes[i].removeAttribute('hidden');
                else nodes[i].setAttribute('hidden', '');
                var fields = nodes[i].querySelectorAll('input');
                for (var j = 0; j < fields.length; j++) {
                    fields[j].disabled = !on;
                }
            }
            var passInp = form.querySelector('input[name=password]');
            if (passInp) passInp.setAttribute('autocomplete', on ? 'new-password' : 'current-password');
        }
        tabs.forEach(function (tab) {
            tab.addEventListener('click', function () {
                mode = this.getAttribute('data-k-mode');
                tabs.forEach(function (t) {
                    var on = t === tab;
                    t.classList.toggle('is-active', on);
                    t.setAttribute('aria-selected', on ? 'true' : 'false');
                });
                var submitBtn = form.querySelector('.k-login__submit');
                var submitLabel = submitBtn && submitBtn.querySelector('[data-k-login-label]');
                var submitText = window.__kanjuT(mode === 'login' ? 'login_go' : 'register_go');
                if (submitLabel) submitLabel.textContent = submitText;
                else if (submitBtn) submitBtn.textContent = submitText;
                setRegOnly(mode === 'register');
                syncLoginChrome();
            });
        });
        setRegOnly(false);

        // 与 UserAuthService::V10_EMAIL_LOGIN_PATTERN 同形：串中含邮箱即视为邮箱登录。
        var EMAIL_RE = /\w+([-+.]\w+)*@\w+([-.]\w+)*\.\w+([-.]\w+)*/;
        var NAME_RE = /^[A-Za-z0-9_\u4e00-\u9fa5-]{3,30}$/;
        var ovLogin = form.closest('#k-ov-login') || document.getElementById('k-ov-login');

        function captchaRequired() {
            if (!ovLogin) return false;
            var flag = mode === 'register'
                ? ovLogin.getAttribute('data-k-reg-verify')
                : ovLogin.getAttribute('data-k-login-verify');
            return flag === '1';
        }
        function refreshLoginCaptcha() {
            var img = form.querySelector('[data-k-login-captcha-img]');
            var idInput = form.querySelector('[data-k-login-captcha-id]');
            var codeInput = form.querySelector('[data-k-login-captcha-code]');
            if (!img) return;
            fetch('/api/captcha', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                .then(function (r) { return r.json().catch(function () { return null; }); })
                .then(function (j) {
                    var d = j && j.status === 'ok' ? j.data : null;
                    if (!d || !d.image) { img.removeAttribute('src'); return; }
                    img.src = d.image;
                    if (idInput) idInput.value = d.captcha_id || '';
                    if (codeInput) codeInput.value = '';
                }).catch(function () { img.removeAttribute('src'); });
        }
        function syncLoginChrome() {
            var title = ovLogin && ovLogin.querySelector('[data-k-login-title]');
            var desc = ovLogin && ovLogin.querySelector('[data-k-login-desc]');
            if (title) {
                title.textContent = title.getAttribute(mode === 'register' ? 'data-title-register' : 'data-title-login') || title.textContent;
            }
            if (desc) {
                desc.textContent = desc.getAttribute(mode === 'register' ? 'data-desc-register' : 'data-desc-login') || desc.textContent;
            }
            var row = form.querySelector('[data-k-login-captcha-row]');
            if (!row) return;
            var on = captchaRequired();
            row.hidden = !on;
            if (on) row.removeAttribute('hidden');
            else row.setAttribute('hidden', '');
            if (on) refreshLoginCaptcha();
        }
        var capImg = form.querySelector('[data-k-login-captcha-img]');
        if (capImg && !capImg.hasAttribute('data-k-bound')) {
            capImg.setAttribute('data-k-bound', '1');
            capImg.addEventListener('click', function () {
                if (captchaRequired()) refreshLoginCaptcha();
            });
        }
        if (ovLogin && !ovLogin.hasAttribute('data-k-captcha-obs')) {
            ovLogin.setAttribute('data-k-captcha-obs', '1');
            var capObs = new MutationObserver(function () {
                if (!ovLogin.hidden && captchaRequired()) refreshLoginCaptcha();
            });
            capObs.observe(ovLogin, { attributes: true, attributeFilter: ['hidden'] });
        }
        syncLoginChrome();

        var eye = form.querySelector('[data-k-eye]');
        function syncEyeIcons(revealed) {
            if (!eye) return;
            var iconShow = eye.querySelector('[data-k-eye-icon="show"]');
            var iconHide = eye.querySelector('[data-k-eye-icon="hide"]');
            // revealed=true → 明文，显示 hide 图标；互斥，避免叠放
            if (iconShow) {
                iconShow.hidden = !!revealed;
                if (revealed) iconShow.setAttribute('hidden', '');
                else iconShow.removeAttribute('hidden');
            }
            if (iconHide) {
                iconHide.hidden = !revealed;
                if (!revealed) iconHide.setAttribute('hidden', '');
                else iconHide.removeAttribute('hidden');
            }
            eye.setAttribute('aria-label', revealed
                ? (eye.getAttribute('data-k-eye-hide') || window.__kanjuT('login_hide'))
                : (eye.getAttribute('data-k-eye-show') || window.__kanjuT('login_show')));
        }
        if (eye) {
            syncEyeIcons(false); // 初始：密码隐藏，只显示 show
            eye.addEventListener('click', function () {
                var inp = form.querySelector('input[name=password]');
                var inp2 = form.querySelector('input[name=password2]');
                if (!inp) return;
                var reveal = inp.type === 'password';
                inp.type = reveal ? 'text' : 'password';
                if (inp2) inp2.type = inp.type;
                syncEyeIcons(reveal);
            });
        }

        form.addEventListener('submit', function (e) {
            e.preventDefault();
            e.stopPropagation(); // 阻止 body hx-boost 再 POST action="#"
            var err = form.querySelector('[data-k-login-err]');
            var btn = form.querySelector('.k-login__submit');
            var nameEl = form.querySelector('input[name=name]');
            var passEl = form.querySelector('input[name=password]');
            var name = nameEl ? nameEl.value.trim() : '';
            var pass = passEl ? passEl.value : '';
            if (err) { err.hidden = true; err.textContent = ''; }
            function showLoginErr(msg) {
                if (err) { err.textContent = msg; err.hidden = false; }
                else kanjuToast(msg);
                // 失败必须保持弹层打开，方便改密重试
                if (window.kanjuOverlay && window.kanjuOverlay.isOpen && !window.kanjuOverlay.isOpen()) {
                    openLoginOverlay(mode);
                }
            }
            if (!name || !pass) {
                showLoginErr('请输入用户名和密码');
                return;
            }
            if (EMAIL_RE.test(name)) {
                showLoginErr(window.__kanjuT(mode === 'register' ? 'register_name_email' : 'login_name_email'));
                if (nameEl) nameEl.focus();
                return;
            }
            if (mode === 'register') {
                if (!NAME_RE.test(name)) {
                    showLoginErr(window.__kanjuT('register_name_rule'));
                    if (nameEl) nameEl.focus();
                    return;
                }
                if (pass.length < 8) {
                    showLoginErr(window.__kanjuT('register_pass_short'));
                    if (passEl) passEl.focus();
                    return;
                }
                var pass2El = form.querySelector('input[name=password2]');
                var pass2 = pass2El ? pass2El.value : '';
                if (pass !== pass2) {
                    showLoginErr(window.__kanjuT('register_pass_mismatch'));
                    return;
                }
            }
            var payload = { name: name, password: pass };
            if (captchaRequired()) {
                var codeEl = form.querySelector('[data-k-login-captcha-code]');
                var idEl = form.querySelector('[data-k-login-captcha-id]');
                var code = codeEl ? String(codeEl.value || '').trim() : '';
                if (!code) {
                    showLoginErr(window.__kanjuT('login_captcha_need'));
                    if (codeEl) codeEl.focus();
                    return;
                }
                payload.captcha_code = code;
                payload.captcha_id = idEl ? idEl.value : '';
            }
            if (btn) btn.disabled = true;
            fetch('/api/auth/' + mode, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                credentials: 'same-origin',
                body: JSON.stringify(payload)
            }).then(function (r) {
                return r.json().then(function (j) { return { ok: r.ok, j: j }; }).catch(function () {
                    return { ok: false, j: null };
                });
            }).then(function (res) {
                if (res.ok && res.j && res.j.status === 'ok') {
                    var data = res.j.data || {};
                    var token = data.token || '';
                    var expiresIn = data.expires_in || 7200;
                    if (token) {
                        window.__kanjuBearer = token;
                        setMacUserToken(token, expiresIn);
                    }
                    // 共享页缓存导致 SSR 仍是游客：用 /api/auth/me 软刷新壳层。
                    // 关闭弹层必须 skipHistory，否则 history.back → htmx 拉游客缓存冲掉登录态。
                    return fetchMeAndApplyAuth().then(function () {
                        if (btn) btn.disabled = false;
                        if (window.kanjuOverlay) window.kanjuOverlay.close({ skipHistory: true });
                        kanjuToast(window.__kanjuT(mode === 'login' ? 'login_ok' : 'register_ok'));
                        // 闸门页登录成功：带 Cookie 回原会员页，勿停在「打开登录」。
                        if (document.querySelector('[data-k-auth-gate]')) {
                            window.location.replace(safeAuthReturnUrl());
                            return;
                        }
                        // 午夜登录门是 SSR 三态：软刷新壳层不会换掉 .k-gate--login，
                        // 必须整页重评 midnight_state（→ age / app）。其它页仍软刷新即可。
                        if (document.querySelector('.k-gate--login') ||
                            /\/midnight-theater\/?$/.test(location.pathname || '')) {
                            window.location.reload();
                        }
                    }).catch(function () {
                        // me 失败仍整页刷新，让 HttpOnly cookie 有机会走非缓存路径
                        window.location.reload();
                    });
                }
                if (btn) btn.disabled = false;
                if (captchaRequired()) refreshLoginCaptcha();
                showLoginErr((res.j && res.j.message) ? res.j.message : window.__kanjuT('login_bad'));
            }).catch(function () {
                if (btn) btn.disabled = false;
                showLoginErr(window.__kanjuT('login_bad'));
            });
        });
    }

    /** 首页 feed 横滑卡：与 feed_section.twig / chans rail 同形（.k-card） */
    function feedRailFmtHeat(n) {
        n = parseInt(n, 10) || 0;
        if (n >= 10000) return (Math.round(n / 1000) / 10) + '万';
        return String(n);
    }

    function feedRailHeatHtml(hits) {
        if (hits === undefined || hits === null || hits === '') return '';
        var heatLabel = window.__kanjuT ? window.__kanjuT('trend_heat') : '热度';
        var flame = '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8.5 14.5A2.5 2.5 0 0 0 11 12c0-1.38-.5-2-1-3-1.072-2.143-.224-4.054 2-6 .5 2.5 2 4.9 4 6.5 2 1.6 3 3.5 3 5.5a7 7 0 1 1-14 0c0-1.153.433-2.294 1-3a2.5 2.5 0 0 0 2.5 2.5z"/></svg>';
        return '<span class="k-card__heat" title="' + escHtml(heatLabel) + '">'
            + '<span class="k-card__heat-ico" aria-hidden="true">' + flame + '</span>'
            + '<span class="k-card__heat-n">' + escHtml(feedRailFmtHeat(hits)) + '</span></span>';
    }

    function feedRailCardHtml(it, i) {
        /* 与 feed_section.twig 同套封面：无角标/热度；中心圆形播放钮；标题在卡下；首页不渲年份/地区 meta */
        var ph = (window.__kanjuAssetBase || '/theme/lulu/asset') + '/images/placeholder/';
        var pic = it.pic || it.pic_thumb || '';
        if (!pic) pic = ph + 'poster-' + (((i || 0) % 8) + 1) + '.svg';
        var name = it.name || it.title || '';
        var id = it.id || 0;
        var href = it.href || (id ? kanjuContentPath('/play/' + id + '/1/1') : '#');
        var playSvg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" width="14" height="14"><path d="M8.25 6.75v10.5a.75.75 0 0 0 1.14.643l8.25-5.25a.75.75 0 0 0 0-1.286l-8.25-5.25a.75.75 0 0 0-1.14.643Z"/></svg>';
        return '<a class="k-card" role="listitem" href="' + escHtml(href) + '" title="' + escHtml(name) + '" data-k-vid="' + escHtml(id) + '">'
            + '<span class="k-card__cover">'
            + '<img class="k-card__img" src="' + escHtml(pic) + '" alt="' + escHtml(name) + '" loading="lazy" decoding="async">'
            + '<span class="k-card__play" aria-hidden="true">' + playSvg + '</span>'
            + '</span>'
            + '<span class="k-card__copy"><strong>' + escHtml(name) + '</strong></span>'
            + '<span class="k-card__text"><strong>' + escHtml(name) + '</strong></span></a>';
    }

    function feedRailHasMore(sec) {
        return !!(sec && sec.getAttribute('data-k-rail-more') === '1');
    }

    /** 首页分区横滑：近端再拉一页（默认 12）追加到 .k-cards */
    function loadRailNextPage(sec, row) {
        if (!sec || !row || !sec.hasAttribute('data-k-rail')) {
            return Promise.resolve(false);
        }
        if (!feedRailHasMore(sec) || sec._kRailBusy) {
            return Promise.resolve(false);
        }
        var page = parseInt(sec.getAttribute('data-k-rail-page') || '1', 10) || 1;
        var per = parseInt(sec.getAttribute('data-k-rail-per') || '12', 10) || 12;
        var order = sec.getAttribute('data-k-rail-order') || 'time';
        var tid = sec.getAttribute('data-k-rail-tid') || '';
        var nextPage = page + 1;
        var qs = 'page=' + nextPage + '&per_page=' + per + '&order=' + encodeURIComponent(order);
        if (tid) qs += '&tid=' + encodeURIComponent(tid);
        sec._kRailBusy = true;
        return fetch('/api/vods?' + qs, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
            .then(function (j) {
                var d = (j && j.data) || {};
                var items = d.items || [];
                var seen = {};
                var existing = row.querySelectorAll('.k-card[data-k-vid], .k-card[href]');
                for (var ei = 0; ei < existing.length; ei++) {
                    var vid = existing[ei].getAttribute('data-k-vid');
                    if (!vid) {
                        var m = (existing[ei].getAttribute('href') || '').match(/\/play\/(\d+)/);
                        vid = m ? m[1] : '';
                    }
                    if (vid) seen[String(vid)] = true;
                }
                var empty = row.querySelector('.k-cards__empty');
                if (empty && items.length) empty.remove();
                var appended = 0;
                var frag = document.createDocumentFragment();
                var wrap = document.createElement('div');
                for (var i = 0; i < items.length; i++) {
                    var it = items[i];
                    var id = String(it.id || '');
                    if (id && seen[id]) continue;
                    if (id) seen[id] = true;
                    wrap.innerHTML = feedRailCardHtml(it, page * per + i);
                    if (wrap.firstChild) {
                        frag.appendChild(wrap.firstChild);
                        appended++;
                    }
                }
                if (appended) row.appendChild(frag);
                sec.setAttribute('data-k-rail-page', String((d.pagination && d.pagination.page) || nextPage));
                var more = false;
                if (d.pagination && typeof d.pagination.total_pages === 'number') {
                    more = ((d.pagination.page || nextPage) < d.pagination.total_pages);
                } else {
                    more = items.length >= per;
                }
                sec.setAttribute('data-k-rail-more', more ? '1' : '0');
                sec._kRailBusy = false;
                try { row.dispatchEvent(new Event('scroll')); } catch (e) {}
                return appended > 0;
            })
            .catch(function () {
                sec._kRailBusy = false;
                sec.setAttribute('data-k-rail-more', '0');
                return false;
            });
    }

    /** 分区左右箭头（任务 1.4）：data-k-scroll 此前模板在、JS 0 接线。
        根因修复（smooth 不稳 / delta=0）：
        - 旧逻辑 step = max(240, clientWidth*0.85)，在 1920 宽下常 > maxScroll（如 1088>988）；
          叠加 scroll-snap: mandatory 时，Chrome 对「越界」scrollBy({behavior:smooth}) 会直接空操作。
        - 改为按卡片间距对齐的页宽，clamp 到剩余可滚距离，用 scrollTo(target) 而非越界 scrollBy。
        - 滚动中连点：记下 pending target，避免 smooth 未完成时二次 scrollBy 被取消。
        prev/next 到端点给箭头禁用态。
        首页 data-k-rail：下一页近端再请求 /api/vods 续 12 条，避免「只有首屏 12 条」。 */
    function initSectionArrows(root) {
        var scope = root || document;
        var btns = scope.querySelectorAll('[data-k-scroll]:not([data-k-bound])');
        for (var i = 0; i < btns.length; i++) {
            btns[i].setAttribute('data-k-bound', '1');
            btns[i].addEventListener('click', function () {
                var dir = this.getAttribute('data-k-scroll') === 'prev' ? -1 : 1;
                var sec = this.closest('.k-sec');
                var row = sec && (
                    sec.querySelector('.k-cards')
                    || sec.querySelector('.k-chan__items')
                    || sec.querySelector('.k-resume')
                );
                if (!row) return;
                if (dir > 0 && sec && sec.hasAttribute('data-k-rail') && feedRailHasMore(sec)) {
                    // 仅动画进行中用 pending target；结束后 _kAnim.to 会过期，误判「未到末尾」导致无法续页
                    var curLeft = (row._kAnim && row._kAnim.running && typeof row._kAnim.to === 'number')
                        ? row._kAnim.to
                        : row.scrollLeft;
                    var max = Math.max(0, row.scrollWidth - row.clientWidth);
                    var remain = max - curLeft;
                    var stepHint = railPageStep(row);
                    // 剩余不足「再翻一页」时先拉下一批 12 条，避免卡在首屏/当前已加载末尾
                    var nearEnd = max <= 2 || remain <= stepHint + 80;
                    if (nearEnd) {
                        var btn = this;
                        if (row._kAnimTimer) {
                            clearTimeout(row._kAnimTimer);
                            row._kAnimTimer = 0;
                            row._kAnim = { to: row.scrollLeft, running: false };
                        }
                        btn.disabled = true;
                        loadRailNextPage(sec, row).then(function () {
                            scrollRowByPage(row, 1);
                            requestAnimationFrame(function () {
                                var max2 = row.scrollWidth - row.clientWidth;
                                btn.disabled = (max2 <= 2 || row.scrollLeft >= max2 - 2) && !feedRailHasMore(sec);
                            });
                        }, function () {
                            var max2 = row.scrollWidth - row.clientWidth;
                            btn.disabled = (max2 <= 2 || row.scrollLeft >= max2 - 2) && !feedRailHasMore(sec);
                        });
                        return;
                    }
                }
                scrollRowByPage(row, dir);
            });
        }
        // 端点禁用态：滚动时更新同一分区的两个箭头
        // 注意：必须 IIFE 固定 row/prev/next，否则 var 循环闭包让所有 listener 绑到最后一区，
        // 左箭头 scrollLeft 变了也不解禁（表现为「左滑箭头点不了」）。
        var rows = scope.querySelectorAll('.k-cards, .k-chan__items, .k-resume');
        for (var r = 0; r < rows.length; r++) {
            var row0 = rows[r];
            if (row0.hasAttribute('data-k-arrow-bound')) continue;
            row0.setAttribute('data-k-arrow-bound', '1');
            var sec0 = row0.closest('.k-sec');
            if (!sec0) continue;
            var prev0 = sec0.querySelector('[data-k-scroll="prev"]');
            var next0 = sec0.querySelector('[data-k-scroll="next"]');
            if (!prev0 && !next0) continue;
            (function (row, prev, next, sec) {
                var update = function () {
                    var max = row.scrollWidth - row.clientWidth;
                    if (prev) prev.disabled = max <= 2 || row.scrollLeft <= 2;
                    // 还有下一页可拉时，右箭头不因滚到当前末尾而永久禁用
                    if (next) {
                        var atEnd = max <= 2 || row.scrollLeft >= max - 2;
                        next.disabled = atEnd && !feedRailHasMore(sec);
                    }
                };
                row.addEventListener('scroll', update, { passive: true });
                if (typeof row.onscrollend !== 'undefined' || 'onscrollend' in window) {
                    row.addEventListener('scrollend', update, { passive: true });
                }
                // 程序化 scrollLeft 偶发不触发 scroll：点击后再刷一次端点态
                if (prev) prev.addEventListener('click', function () { requestAnimationFrame(update); });
                if (next) next.addEventListener('click', function () { requestAnimationFrame(update); });
                // 布局稳定后再算一次（图片/字体可能撑宽）
                if (typeof ResizeObserver !== 'undefined') {
                    try {
                        var ro = new ResizeObserver(function () { update(); });
                        ro.observe(row);
                    } catch (e) {}
                }
                update();
            })(row0, prev0, next0, sec0);
        }
    }

    /** 横滑一行的「一页」步长（与 scrollRowByPage 同口径） */
    function railPageStep(row) {
        var card = row.querySelector('.k-card, .k-mini, .k-resume__card, [role="listitem"]');
        var gap = 0;
        try {
            var cs = getComputedStyle(row);
            gap = parseFloat(cs.columnGap || cs.gap) || 0;
        } catch (e) {}
        var pitch = 200;
        if (card) {
            var w = card.getBoundingClientRect().width;
            if (w > 0) pitch = w + gap;
        }
        var perPage = Math.max(1, Math.floor((row.clientWidth + gap) / pitch));
        var step = Math.round(pitch * perPage);
        if (!(step > 8)) step = Math.max(160, Math.floor(row.clientWidth * 0.8));
        return step;
    }

    /** 按「一页可见卡片」滚动。
        不用 element.scrollTo/scrollBy + CSS snap：Chrome 在 snap/smooth 组合下常把越界/连点滚动取消（delta=0）。
        用 setTimeout 插值（不用 rAF：后台/自动化页 rAF 会被掐到 0，导致「running 但 scrollLeft 不动」）。
        首帧同步写入，保证一次 click 后 mid 读数也有正增量。 */
    function scrollRowByPage(row, dir) {
        var max = Math.max(0, row.scrollWidth - row.clientWidth);
        if (max <= 2) return;

        var step = railPageStep(row);
        step = Math.min(step, max);
        if (step < 1) return;

        var cur = (row._kAnim && row._kAnim.running && typeof row._kAnim.to === 'number')
            ? row._kAnim.to
            : row.scrollLeft;
        var target;
        var edge = Math.max(40, step * 0.25);
        if (dir > 0) {
            target = Math.min(max, cur + step);
            if (max - target < edge) target = max;
        } else {
            target = Math.max(0, cur - step);
            if (target < edge) target = 0;
        }

        // 关掉 snap / CSS smooth，避免浏览器改写我们的 scrollLeft
        if (!row._kSnapSaved) {
            row._kSnapSaved = true;
            row._kSnapInline = row.style.scrollSnapType;
            row._kBehInline = row.style.scrollBehavior;
            row.style.scrollSnapType = 'none';
            row.style.scrollBehavior = 'auto';
        }

        // 取消上一趟定时器
        if (row._kAnimTimer) {
            clearTimeout(row._kAnimTimer);
            row._kAnimTimer = 0;
        }

        var startLeft = row.scrollLeft;
        var dist = target - startLeft;
        if (Math.abs(dist) < 1) {
            row._kAnim = { to: target, running: false };
            restoreRowSnap(row);
            return;
        }

        var duration = Math.min(480, Math.max(200, Math.abs(dist) * 0.32));
        var t0 = performance.now();
        var animToken = (row._kAnimToken || 0) + 1;
        row._kAnimToken = animToken;
        row._kAnim = { to: target, running: true };

        function easeOutCubic(p) { return 1 - Math.pow(1 - p, 3); }

        function paint(now) {
            if (row._kAnimToken !== animToken) return false;
            var p = Math.min(1, (now - t0) / duration);
            row.scrollLeft = startLeft + dist * easeOutCubic(p);
            if (p >= 1) {
                row.scrollLeft = target;
                row._kAnim = { to: target, running: false };
                row._kAnimTimer = 0;
                restoreRowSnap(row);
                try { row.dispatchEvent(new Event('scroll')); } catch (e) {}
                return false;
            }
            return true;
        }

        // 首帧同步：click 后立刻有可见位移（测 mid 也不再是 0）
        paint(t0 + 16);

        function tick() {
            if (!paint(performance.now())) return;
            row._kAnimTimer = setTimeout(tick, 16);
        }
        row._kAnimTimer = setTimeout(tick, 16);
    }

    function restoreRowSnap(row) {
        if (!row._kSnapSaved) return;
        row._kSnapSaved = false;
        if (row._kSnapInline) row.style.scrollSnapType = row._kSnapInline;
        else row.style.removeProperty('scroll-snap-type');
        if (row._kBehInline) row.style.scrollBehavior = row._kBehInline;
        else row.style.removeProperty('scroll-behavior');
        row._kSnapInline = row._kBehInline = null;
    }

    /** 侧栏折叠（任务 1.3）：data-k-rail-collapse 此前无 JS、折叠态 CSS 也不存在。
        切 #k-shell[data-rail-collapsed] + localStorage 持久化；首帧恢复在 base.twig 内联脚本。 */
    /** 侧栏历史/收藏 Tab（对照源站药丸切换） */
    function initRailTabs(root) {
        var scope = root || document;
        var lib = scope.querySelector('[data-k-rail-library]:not([data-k-tabs-bound])');
        if (!lib) return;
        lib.setAttribute('data-k-tabs-bound', '1');
        var tabs = lib.querySelectorAll('[data-k-rail-tab]');
        var panels = lib.querySelectorAll('[data-k-rail-panel]');
        function activate(name) {
            for (var i = 0; i < tabs.length; i++) {
                var on = tabs[i].getAttribute('data-k-rail-tab') === name;
                tabs[i].classList.toggle('is-active', on);
                tabs[i].setAttribute('aria-selected', on ? 'true' : 'false');
                tabs[i].tabIndex = on ? 0 : -1;
            }
            for (var p = 0; p < panels.length; p++) {
                var show = panels[p].getAttribute('data-k-rail-panel') === name;
                panels[p].classList.toggle('is-active', show);
                if (show) panels[p].removeAttribute('hidden');
                else panels[p].setAttribute('hidden', '');
            }
        }
        for (var t = 0; t < tabs.length; t++) {
            tabs[t].addEventListener('click', function () {
                activate(this.getAttribute('data-k-rail-tab'));
            });
        }
    }

    function initRailCollapse(root) {
        var scope = root || document;
        // 收起态图标列与宽栏账号卡各有一个收起/展开钮 —— 全量绑定，
        // 只绑第一个的话图标列的「展开」就是死钮（E2E 实测踩过）
        var btns = scope.querySelectorAll('[data-k-rail-collapse]:not([data-k-bound])');
        for (var i = 0; i < btns.length; i++) {
            btns[i].setAttribute('data-k-bound', '1');
            btns[i].addEventListener('click', function () {
                var mobile = window.matchMedia('(max-width: 1023.98px)').matches;
                if (mobile) {
                    if (document.body.getAttribute('data-sidebar-open') === '1') setDrawer(false);
                    return;
                }
                var shell = document.getElementById('k-shell');
                var on = shell.hasAttribute('data-rail-collapsed');
                if (on) shell.removeAttribute('data-rail-collapsed');
                else shell.setAttribute('data-rail-collapsed', '1');
                try { localStorage.setItem('k_rail_collapsed', on ? '0' : '1'); } catch (e) {}
            });
        }
    }

    /** 黑白主题：真源是本标签页 sessionStorage（会话缓存）。
        html.light 只作 tokens.css 钩子；专页禁止再用 html.light:has(...) 强改色。
        首帧 FOUC 由 base.twig head 内联脚本负责；软跳 / 后退后从会话再同步一次。 */
    var THEME_SESSION_KEY = 'k_theme';

    function readThemePref() {
        var t = null;
        try { t = sessionStorage.getItem(THEME_SESSION_KEY); } catch (e) {}
        if (t === 'light' || t === 'dark') return t;
        try { t = localStorage.getItem(THEME_SESSION_KEY); } catch (e2) {}
        if (t === 'light' || t === 'dark') {
            try { sessionStorage.setItem(THEME_SESSION_KEY, t); } catch (e3) {}
            return t;
        }
        return 'light';
    }

    function writeThemePref(mode) {
        var v = mode === 'dark' ? 'dark' : 'light';
        try { sessionStorage.setItem(THEME_SESSION_KEY, v); } catch (e) {}
        /* 顺带写 localStorage：新标签首次打开可迁入会话；运行期以 session 为准 */
        try { localStorage.setItem(THEME_SESSION_KEY, v); } catch (e2) {}
        return v;
    }

    function restoreSiteThemeFromSession() {
        applySiteTheme(readThemePref(), true);
    }

    /* 顶栏/侧栏主题钮图标：浅色月亮、深色太阳。只换图标，不改切换逻辑。path 与 widget/icon.twig moon/sun 一致。 */
    var THEME_ICON_MOON = '<path fill="currentColor" stroke="none" fill-rule="evenodd" d="M9.528 1.718a.75.75 0 0 1 .162.819A8.97 8.97 0 0 0 9 6a9 9 0 0 0 9 9 8.97 8.97 0 0 0 3.463-.69.75.75 0 0 1 .981.98 10.503 10.503 0 0 1-9.694 6.46c-5.799 0-10.5-4.7-10.5-10.5 0-4.368 2.667-8.112 6.46-9.694a.75.75 0 0 1 .818.162Z" clip-rule="evenodd"/>';
    var THEME_ICON_SUN = '<path fill="currentColor" stroke="none" d="M12 2.25a.75.75 0 0 1 .75.75v2.25a.75.75 0 0 1-1.5 0V3a.75.75 0 0 1 .75-.75ZM7.5 12a4.5 4.5 0 1 1 9 0 4.5 4.5 0 0 1-9 0ZM18.894 6.166a.75.75 0 0 0-1.06-1.06l-1.591 1.59a.75.75 0 1 0 1.06 1.061l1.591-1.59ZM21.75 12a.75.75 0 0 1-.75.75h-2.25a.75.75 0 0 1 0-1.5H21a.75.75 0 0 1 .75.75ZM17.834 18.894a.75.75 0 0 0 1.06-1.06l-1.59-1.591a.75.75 0 1 0-1.061 1.06l1.59 1.591ZM12 18a.75.75 0 0 1 .75.75V21a.75.75 0 0 1-1.5 0v-2.25A.75.75 0 0 1 12 18ZM7.758 17.303a.75.75 0 0 0-1.061-1.06l-1.591 1.59a.75.75 0 0 0 1.06 1.061l1.591-1.59ZM6 12a.75.75 0 0 1-.75.75H3a.75.75 0 0 1 0-1.5h2.25A.75.75 0 0 1 6 12ZM6.697 7.757a.75.75 0 0 0 1.06-1.06l-1.59-1.591a.75.75 0 0 0-1.061 1.06l1.59 1.591Z"/>';

    function themeToggleIconMarkup(kind, size, stroke) {
        var s = size || 20;
        var sw = stroke || 1.8;
        var body = kind === 'sun' ? THEME_ICON_SUN : THEME_ICON_MOON;
        return '<svg xmlns="http://www.w3.org/2000/svg" width="' + s + '" height="' + s + '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="' + sw + '" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + body + '</svg>';
    }

    function syncOneThemeToggleIcon(btn, kind) {
        if (!btn) return;
        var moonSpan = btn.querySelector('[class*="theme-icon--moon"]');
        var sunSpan = btn.querySelector('[class*="theme-icon--sun"]');
        if (moonSpan && sunSpan) {
            moonSpan.style.display = kind === 'moon' ? 'grid' : 'none';
            sunSpan.style.display = kind === 'sun' ? 'grid' : 'none';
            return;
        }
        var slot = btn.querySelector('.mine-page__service-icon') || btn;
        var svgs = slot.querySelectorAll('svg');
        var size = 20;
        var stroke = '1.8';
        if (svgs.length) {
            size = parseFloat(svgs[0].getAttribute('width') || svgs[0].getAttribute('height') || '20') || 20;
            stroke = svgs[0].getAttribute('stroke-width') || '1.8';
        }
        var html = themeToggleIconMarkup(kind, size, stroke);
        if (svgs.length) {
            svgs[0].outerHTML = html;
            svgs = slot.querySelectorAll('svg');
            for (var j = 1; j < svgs.length; j++) svgs[j].parentNode.removeChild(svgs[j]);
        } else {
            slot.insertAdjacentHTML('afterbegin', html);
        }
    }

    function syncThemeToggleIcons(scope) {
        var root = scope && scope.querySelectorAll ? scope : document;
        var light = document.documentElement.classList.contains('light');
        var kind = light ? 'moon' : 'sun';
        var btns = root.querySelectorAll('[data-k-theme-toggle]');
        for (var i = 0; i < btns.length; i++) syncOneThemeToggleIcon(btns[i], kind);
        if (typeof root.matches === 'function' && root.matches('[data-k-theme-toggle]')) {
            syncOneThemeToggleIcon(root, kind);
        }
    }

    function applySiteTheme(mode, fromSession) {
        var el = document.documentElement;
        var pref = fromSession ? (mode === 'dark' ? 'dark' : 'light') : writeThemePref(mode);
        var light = pref !== 'dark';
        if (light) {
            el.classList.add('light');
            if (el.getAttribute('data-theme') === 'dark') el.removeAttribute('data-theme');
            el.removeAttribute('data-k-type-dark');
        } else {
            el.classList.remove('light');
            el.setAttribute('data-theme', 'dark');
        }
        syncSettingsThemeUi();
        syncThemeToggleIcons();
    }

    function syncSettingsThemeUi() {
        var light = document.documentElement.classList.contains('light');
        document.querySelectorAll('[data-k-set-theme]').forEach(function (btn) {
            var on = btn.getAttribute('data-k-set-theme') === (light ? 'light' : 'dark');
            btn.classList.toggle('is-active', on);
            btn.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
    }

    /** ：设置面板语言 chip 与当前 URL / html[lang] 对齐 */
    function syncSettingsLangUi() {
        var cur = document.documentElement.getAttribute('lang')
            || (window.__kanjuI18nRouting && window.__kanjuI18nRouting.default)
            || 'zh-Hans';
        var pathLang = kanjuPathLangFromLocation();
        if (pathLang) cur = pathLang;
        document.querySelectorAll('[data-k-lang-code]').forEach(function (btn) {
            var on = btn.getAttribute('data-k-lang-code') === cur;
            btn.classList.toggle('is-active', on);
            btn.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
    }

    function switchKanjuLang(code) {
        if (!code) return;
        var cfg = window.__kanjuI18nRouting || {};
        var enabled = cfg.enabled || [];
        var ok = false;
        for (var i = 0; i < enabled.length; i++) {
            if (String(enabled[i]) === String(code)) { ok = true; break; }
        }
        if (!ok && enabled.length) return;
        var back = (location.pathname || '/') + (location.search || '');
        window.location.href = '/lang/switch?to=' + encodeURIComponent(code)
            + '&back=' + encodeURIComponent(back);
    }

    window.kanjuEditProfileTab = function (tabKey) {
        var ov = document.querySelector('[data-k-ov="edit-profile"]');
        if (!ov) return;
        var tab = ov.querySelector('[data-k-ep-tab="' + tabKey + '"]');
        if (tab) tab.click();
    };

    function initSettingsPanel(root) {
        var scope = root || document;
        var box = scope.querySelector('[data-k-settings]:not([data-k-set-bound])');
        if (!box) return;
        box.setAttribute('data-k-set-bound', '1');
        syncSettingsThemeUi();
        syncSettingsLangUi();
        box.querySelectorAll('[data-k-set-theme]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                applySiteTheme(btn.getAttribute('data-k-set-theme'));
            });
        });
        box.querySelectorAll('[data-k-lang-code]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                switchKanjuLang(btn.getAttribute('data-k-lang-code'));
            });
        });
        box.querySelectorAll('[data-k-set-go]').forEach(function (row) {
            row.addEventListener('click', function () {
                if (row.getAttribute('data-k-set-requires-auth') === '1') {
                    var authed = document.documentElement.getAttribute('data-k-auth') === 'user' || !!window.__kanjuBearer;
                    if (!authed) {
                        if (window.kanjuOverlay) window.kanjuOverlay.close({ skipHistory: true });
                        openLoginOverlay('login');
                        return;
                    }
                }
                var target = row.getAttribute('data-k-set-go');
                var tab = row.getAttribute('data-k-set-tab') || 'basic';
                if (window.kanjuOverlay) {
                    window.kanjuOverlay.close({ skipHistory: true });
                    if (target) window.kanjuOverlay.open(target);
                }
                if (target === 'edit-profile' && window.kanjuEditProfileTab) {
                    window.setTimeout(function () { window.kanjuEditProfileTab(tab); }, 0);
                }
            });
        });
        scope.querySelectorAll('[data-k-open="settings"]:not([data-k-set-open-bound])').forEach(function (btn) {
            btn.setAttribute('data-k-set-open-bound', '1');
            btn.addEventListener('click', function () {
                window.setTimeout(function () {
                    syncSettingsThemeUi();
                    syncSettingsLangUi();
                }, 0);
            });
        });
    }

    function initThemeToggle(root) {
        var scope = root || document;
        var btns = scope.querySelectorAll('[data-k-theme-toggle]:not([data-k-bound])');
        for (var i = 0; i < btns.length; i++) {
            btns[i].setAttribute('data-k-bound', '1');
            btns[i].addEventListener('click', function () {
                var next = readThemePref() === 'light' ? 'dark' : 'light';
                applySiteTheme(next);
            });
        }
        syncThemeToggleIcons(scope);
    }

    /** 通用开关视觉：aria-pressed + is-active + 实心图标。 */
    function applyToggleVisual(el, on) {
        el.setAttribute('aria-pressed', on ? 'true' : 'false');
        el.classList.toggle('is-active', !!on);
        var svgs = el.querySelectorAll('svg');
        for (var s = 0; s < svgs.length; s++) {
            if (on) {
                svgs[s].setAttribute('fill', 'currentColor');
                svgs[s].setAttribute('data-k-filled', '1');
            } else if (svgs[s].getAttribute('data-k-filled') === '1') {
                svgs[s].setAttribute('fill', 'none');
                svgs[s].removeAttribute('data-k-filled');
            }
        }
    }

    function toggleToastKey(kind, on) {
        if (kind === 'like') return on ? 'toast_liked' : 'toast_unliked';
        if (kind === 'fav') return on ? 'toast_faved' : 'toast_unfaved';
        if (kind === 'playlist') return on ? 'toast_pl_on' : 'toast_pl_off';
        return on ? 'toast_pl_on' : 'toast_pl_off';
    }

    /** 从按钮 / 播放器 aaaa / URL 解析当前影片 rid。 */
    function resolveVodRid(el) {
        if (el) {
            var a = parseInt(el.getAttribute('data-k-vod-id') || '', 10);
            if (a > 0) return a;
            var card = el.closest('[data-k-vod-id]');
            if (card) {
                a = parseInt(card.getAttribute('data-k-vod-id') || '', 10);
                if (a > 0) return a;
            }
        }
        var host = document.querySelector('[data-k-artplayer], [data-k-player-aaaa]');
        if (host) {
            try {
                var meta = JSON.parse(host.getAttribute('data-k-player-aaaa') || '{}');
                if (meta && meta.id) return parseInt(meta.id, 10) || 0;
            } catch (e) {}
        }
        var m = (location.pathname || '').match(/\/(?:play|vod)\/(\d+)/);
        return m ? (parseInt(m[1], 10) || 0) : 0;
    }

    function ensureBearer() {
        var t = window.__kanjuBearer;
        if (!t) {
            try {
                var tok = (typeof getMacUserToken === 'function') ? getMacUserToken() : '';
                if (tok) { window.__kanjuBearer = tok; t = tok; }
            } catch (e) {}
        }
        return t || '';
    }

    /** POST type=2 收藏；返回 Promise<record|null> */
    function favApiAdd(rid) {
        var bearer = ensureBearer();
        if (!bearer) return Promise.reject(new Error('auth'));
        return fetch('/api/user/records', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'Authorization': 'Bearer ' + bearer
            },
            credentials: 'same-origin',
            body: JSON.stringify({ mid: 1, type: 2, rid: rid })
        }).then(function (r) {
            return r.json().then(function (j) { return { ok: r.ok, code: r.status, j: j }; });
        }).then(function (res) {
            if (res.ok && res.j && res.j.status === 'ok') return res.j.data || {};
            if (res.code === 401) throw new Error('auth');
            throw new Error((res.j && res.j.message) || 'fail');
        });
    }

    /** 取消收藏：先按 rid 查 id，再 DELETE */
    function favApiRemove(rid) {
        var bearer = ensureBearer();
        if (!bearer) return Promise.reject(new Error('auth'));
        return fetch('/api/user/records?type=2&rid=' + encodeURIComponent(rid) + '&per_page=5', {
            headers: { 'Accept': 'application/json', 'Authorization': 'Bearer ' + bearer },
            credentials: 'same-origin'
        }).then(function (r) { return r.json(); }).then(function (j) {
            var items = (j && j.data && j.data.items) ? j.data.items : [];
            var id = items.length ? items[0].id : 0;
            if (!id) return null;
            return fetch('/api/user/records/' + id, {
                method: 'DELETE',
                headers: { 'Authorization': 'Bearer ' + bearer },
                credentials: 'same-origin'
            }).then(function (r) {
                if (r.status === 204 || r.ok) return true;
                if (r.status === 401) throw new Error('auth');
                throw new Error('fail');
            });
        });
    }

    /** 查当前 rid 是否已收藏（用于播放页初态 / 片单弹层同步） */
    function favApiIsSaved(rid) {
        var bearer = ensureBearer();
        if (!bearer || !rid) return Promise.resolve(false);
        return fetch('/api/user/records?type=2&rid=' + encodeURIComponent(rid) + '&per_page=1', {
            headers: { 'Accept': 'application/json', 'Authorization': 'Bearer ' + bearer },
            credentials: 'same-origin'
        }).then(function (r) { return r.json(); }).then(function (j) {
            var items = (j && j.data && j.data.items) ? j.data.items : [];
            return items.length > 0;
        }).catch(function () { return false; });
    }

    window.kanjuFavApi = { add: favApiAdd, remove: favApiRemove, isSaved: favApiIsSaved, resolveRid: resolveVodRid };

    function initToggles(root) {
        var scope = root || document;
        var btns = scope.querySelectorAll('[data-k-toggle]:not([data-k-bound-toggle])');
        for (var i = 0; i < btns.length; i++) {
            (function (btn) {
                btn.setAttribute('data-k-bound-toggle', '1');
                if (!btn.hasAttribute('aria-pressed')) btn.setAttribute('aria-pressed', 'false');
                applyToggleVisual(btn, btn.getAttribute('aria-pressed') === 'true');
                btn.addEventListener('click', function () {
                    var kind = btn.getAttribute('data-k-toggle') || '';
                    var on = btn.getAttribute('aria-pressed') === 'true';
                    var next = !on;

                    // 片单弹层触发器：记下触发器；真加条目由 picker API 完成
                    if (kind === 'playlist' && btn.hasAttribute('data-k-open')) {
                        applyToggleVisual(btn, next);
                        window.__kanjuLastPlToggle = btn;
                        return;
                    }
                    if (btn.hasAttribute('data-k-open')) {
                        applyToggleVisual(btn, next);
                        return;
                    }

                    // 收藏：走 POST/DELETE /api/user/records type=2
                    if (kind === 'fav') {
                        // 片单详情「收藏片单」仍本地（非影片 rid）
                        if (btn.closest('.k-pldet__acts')) {
                            applyToggleVisual(btn, next);
                            kanjuToast(window.__kanjuT(toggleToastKey(kind, next)));
                            return;
                        }
                        var rid = resolveVodRid(btn);
                        if (!rid) {
                            kanjuToast(window.__kanjuT('act_failed'));
                            return;
                        }
                        if (!ensureBearer()) {
                            if (typeof openLoginOverlay === 'function') openLoginOverlay('login');
                            else if (window.kanjuOverlay) window.kanjuOverlay.open('login');
                            return;
                        }
                        if (btn.getAttribute('data-k-fav-busy') === '1') return;
                        btn.setAttribute('data-k-fav-busy', '1');
                        applyToggleVisual(btn, next); // 乐观更新
                        var op = next ? favApiAdd(rid) : favApiRemove(rid);
                        op.then(function () {
                            kanjuToast(window.__kanjuT(toggleToastKey('fav', next)));
                            refreshRailData();
                            // 片单页「我的收藏」计数
                            var meta = document.querySelector('[data-k-pl-fav-count]');
                            if (meta) {
                                var n = parseInt(meta.textContent, 10) || 0;
                                meta.textContent = String(Math.max(0, n + (next ? 1 : -1)));
                            }
                        }).catch(function (err) {
                            applyToggleVisual(btn, on); // 回滚
                            if (err && err.message === 'auth') {
                                if (typeof openLoginOverlay === 'function') openLoginOverlay('login');
                                else if (window.kanjuOverlay) window.kanjuOverlay.open('login');
                            } else {
                                kanjuToast(window.__kanjuT('act_failed'));
                            }
                        }).then(function () {
                            btn.removeAttribute('data-k-fav-busy');
                        });
                        return;
                    }

                    // 喜欢等：仍本地视觉
                    applyToggleVisual(btn, next);
                    kanjuToast(window.__kanjuT(toggleToastKey(kind, next)));
                });
            })(btns[i]);
        }

        // 播放/详情页：按 API 同步收藏钮初态
        syncFavButtonsState(scope);
    }

    function syncFavButtonsState(root) {
        var scope = root || document;
        var favBtns = scope.querySelectorAll('[data-k-toggle="fav"]');
        if (!favBtns.length || !ensureBearer()) return;
        // 按 rid 去重查询
        var byRid = {};
        for (var i = 0; i < favBtns.length; i++) {
            if (favBtns[i].closest('.k-pldet__acts')) continue;
            var rid = resolveVodRid(favBtns[i]);
            if (!rid) continue;
            if (!byRid[rid]) byRid[rid] = [];
            byRid[rid].push(favBtns[i]);
        }
        var ids = Object.keys(byRid);
        if (!ids.length) return;
        var bearer = ensureBearer();
        fetch('/api/plugins/kanjutheme/users/me/library/status?ids=' + encodeURIComponent(ids.join(',')), {
            headers: { Accept: 'application/json', Authorization: 'Bearer ' + bearer },
            credentials: 'same-origin'
        }).then(function (r) { return r.json(); }).then(function (j) {
            var items = (j && j.data && j.data.items) || [];
            var favMap = {};
            for (var k = 0; k < items.length; k++) {
                var it = items[k];
                favMap[String(it.vod_id)] = !!it.favorited;
            }
            ids.forEach(function (ridKey) {
                var saved = !!favMap[ridKey];
                byRid[ridKey].forEach(function (b) { applyToggleVisual(b, saved); });
            });
        }).catch(function () {
            ids.forEach(function (ridKey) {
                favApiIsSaved(parseInt(ridKey, 10)).then(function (saved) {
                    byRid[ridKey].forEach(function (b) { applyToggleVisual(b, !!saved); });
                });
            });
        });
    }

    /** 片单弹层「确定 / 创建」：API 就绪则 POST；否则回落本地 toast。 */
    function initLocalPlaylistConfirm(root) {
        var scope = root || document;
        var btns = scope.querySelectorAll('[data-k-local-confirm]:not([data-k-bound-confirm])');
        for (var i = 0; i < btns.length; i++) {
            (function (btn) {
                btn.setAttribute('data-k-bound-confirm', '1');
                btn.addEventListener('click', function (e) {
                    e.preventDefault();
                    var kind = btn.getAttribute('data-k-local-confirm') || 'playlist';
                    var last = window.__kanjuLastPlToggle || null;
                    if (!last) {
                        var openers = document.querySelectorAll('[data-k-toggle="playlist"]');
                        last = openers.length ? openers[openers.length - 1] : null;
                    }

                    // 新建片单：API 就绪则 POST；否则保留本地 toast（不毁掉壳）
                    if (kind === 'create-playlist' && window.kanjuPlaylistApi && window.kanjuPlaylistApi.create) {
                        var ov = btn.closest('[data-k-ov="create-playlist"]') || document.getElementById('k-ov-create-playlist');
                        var titleInp = ov && ov.querySelector('input[type="text"]');
                        var sumInp = ov && ov.querySelector('textarea');
                        var visEl = ov && ov.querySelector('input[name="k-pl-vis"]:checked');
                        var title = titleInp ? String(titleInp.value || '').trim() : '';
                        if (!title) {
                            kanjuToast('请填写片单名称');
                            if (titleInp) titleInp.focus();
                            return;
                        }
                        var visibility = (visEl && visEl.value === 'private') ? 0 : 1;
                        if (btn.getAttribute('data-k-busy') === '1') return;
                        btn.setAttribute('data-k-busy', '1');
                        window.kanjuPlaylistApi.create({
                            title: title,
                            summary: sumInp ? String(sumInp.value || '').trim() : '',
                            visibility: visibility
                        }).then(function (created) {
                            kanjuToast('已创建片单');
                            if (titleInp) titleInp.value = '';
                            if (sumInp) sumInp.value = '';
                            // 刷新 picker 列表（若开着）
                            var picker = document.querySelector('[data-k-ov="playlist-picker"]');
                            if (picker && window.kanjuPlaylistApi.loadInto) {
                                window.kanjuPlaylistApi.loadInto(picker);
                            }
                            // 若有待加影片，创建后直接加入
                            var rid = picker ? parseInt(picker.getAttribute('data-k-pp-rid') || '', 10) : 0;
                            var newId = created && (created.id || created.playlist_id);
                            if (newId && rid && window.kanjuPlaylistApi.addItem) {
                                return window.kanjuPlaylistApi.addItem(newId, rid).then(function () {
                                    if (last) applyToggleVisual(last, true);
                                    kanjuToast('已加入片单');
                                });
                            }
                            if (last) applyToggleVisual(last, true);
                        }).catch(function (err) {
                            // API 未就绪 / 401：回落本地提示，不砸流程
                            if (err && (err.status === 404 || err.status === 501)) {
                                if (last) applyToggleVisual(last, true);
                                kanjuToast(window.__kanjuT('toast_pl_ok'));
                            } else if (err && (err.status === 401 || (err.body && err.body.error === 'unauthenticated'))) {
                                if (window.kanjuOverlay) window.kanjuOverlay.open('login');
                                return;
                            } else {
                                kanjuToast((err && err.body && err.body.message) || window.__kanjuT('toast_pl_ok'));
                                if (last) applyToggleVisual(last, true);
                            }
                        }).then(function () {
                            btn.removeAttribute('data-k-busy');
                            if (window.kanjuOverlay && window.kanjuOverlay.close) window.kanjuOverlay.close({ skipHistory: true });
                        });
                        return;
                    }

                    // 其它 confirm：本地 toast（片单 API 未接时的主路径）
                    if (last) applyToggleVisual(last, true);
                    kanjuToast(window.__kanjuT('toast_pl_ok'));
                    if (window.kanjuOverlay && window.kanjuOverlay.close) window.kanjuOverlay.close();
                });
            })(btns[i]);
        }
    }

    window.kanjuInitAisResults = initAisResults;
    window.kanjuInitToggles = initToggles; // AI 动态卡插入后可再绑；收藏已接 /api/user/records type=2

    /** 收藏页搜索条：按名称客户端即时过滤（过滤后无结果显示「无匹配」提示）。 */
    function initFavsFilter(root) {
        var scope = root || document;
        var input = scope.querySelector('[data-k-favs-filter]');
        if (!input || input.hasAttribute('data-k-bound')) return;
        input.setAttribute('data-k-bound', '1');
        input.addEventListener('input', function () {
            var q = this.value.trim().toLowerCase();
            var items = document.querySelectorAll('[data-k-favs-name]');
            var shown = 0;
            for (var i = 0; i < items.length; i++) {
                var hit = q === '' || (items[i].getAttribute('data-k-favs-name') || '').toLowerCase().indexOf(q) !== -1;
                items[i].style.display = hit ? '' : 'none';
                if (hit) shown++;
            }
            var panel = document.querySelector('[data-k-favs-panel]');
            if (!panel) return;
            var tip = panel.querySelector('.k-favs__nomatch');
            if (shown === 0 && items.length > 0) {
                if (!tip) {
                    tip = document.createElement('p');
                    tip.className = 'k-favs__nomatch';
                    panel.appendChild(tip);
                }
                tip.textContent = window.__kanjuT('favs_nomatch');
                tip.style.display = '';
            } else if (tip) {
                tip.style.display = 'none';
            }
        });
    }


    function initInvite(root) {
        var scope = root || document;
        var boxes = scope.querySelectorAll('[data-k-invite]');
        if (!boxes.length) return;

        function absHref(href) {
            try { return new URL(href, window.location.href).href; }
            catch (e) { return href; }
        }
        function copyText(text) {
            var done = function (ok) {
                kanjuToast(window.__kanjuT(ok ? 'inv_copied' : 'inv_copy_fail'));
            };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(function () { done(true); }, function () { done(false); });
                return;
            }
            var ta = document.createElement('textarea');
            ta.value = text; ta.setAttribute('readonly', '');
            ta.style.position = 'fixed'; ta.style.opacity = '0';
            document.body.appendChild(ta); ta.select();
            var ok = false;
            try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
            document.body.removeChild(ta);
            done(ok);
        }
        function applyUid(box, uid) {
            var id = parseInt(uid, 10) || 0;
            if (!id) return;
            box.setAttribute('data-k-invite-uid', String(id));
            var path = '/user/reg?uid=' + id;
            var link = box.querySelector('[data-k-invite-uid-link]');
            if (link) {
                link.setAttribute('href', path);
                link.setAttribute('target', '_blank');
                link.setAttribute('rel', 'noopener');
                link.textContent = path;
            }
        }
        function applyCode(box, code) {
            if (!code) return;
            var path = '/user/reg?invite_code=' + encodeURIComponent(code);
            var codeEl = box.querySelector('[data-k-invite-code]');
            if (codeEl) codeEl.textContent = code;
            var link = box.querySelector('[data-k-invite-code-link]');
            if (link) {
                link.setAttribute('href', path);
                link.setAttribute('target', '_blank');
                link.setAttribute('rel', 'noopener');
                link.textContent = path;
            }
            var block = box.querySelector('[data-k-invite-code-block]');
            if (block) block.hidden = false;
            var gen = box.querySelector('[data-k-invite-gen]');
            if (gen) { gen.hidden = true; gen.disabled = false; gen.textContent = window.__kanjuT('inv_gen'); }
        }
        function applyTotal(box, total) {
            var el = box.querySelector('[data-k-invite-total]');
            if (el) el.textContent = String(total == null ? 0 : total);
        }
        function applyList(box, items) {
            var list = box.querySelector('[data-k-invite-list]');
            var empty = box.querySelector('[data-k-invite-empty]');
            if (!list) return;
            var rows = Array.isArray(items) ? items : [];
            if (!rows.length) {
                list.innerHTML = '';
                list.hidden = true;
                if (empty) empty.hidden = false;
                return;
            }
            if (empty) empty.hidden = true;
            list.hidden = false;
            list.innerHTML = rows.map(function (it) {
                var id = it.id || it.user_id || '';
                var who = it.nick_name || it.name || it.user_name || '—';
                var when = it.created_at || it.user_reg_time || '';
                var meta = '';
                if (it.invite_count != null || it.sub_count != null || it.sub_invitees_count != null) {
                    meta = '<span class="k-invite__meta">' +
                        window.__kanjuT('inv_count') + ' ' + (it.invite_count || 0) +
                        ' · ' + window.__kanjuT('inv_sub') + ' ' + (it.sub_count || it.sub_invitees_count || 0) +
                        '</span>';
                }
                return '<li class="k-invite__item">' +
                    '<span class="k-invite__who"><strong>' + escHtml(String(who)) + '</strong>' +
                    (id ? '<em>UID ' + escHtml(String(id)) + '</em>' : '') + '</span>' +
                    meta +
                    (when ? '<time class="k-invite__time">' + escHtml(String(when)) + '</time>' : '') +
                    '</li>';
            }).join('');
        }
        function bindBox(box) {
            if (box.hasAttribute('data-k-bound')) return;
            box.setAttribute('data-k-bound', '1');
            var seedUid = box.getAttribute('data-k-invite-uid') || '';
            if (seedUid) applyUid(box, seedUid);

            box.addEventListener('click', function (e) {
                var t = e.target;
                if (!t || !t.closest) return;
                var copyBtn = t.closest('[data-k-invite-copy]');
                if (copyBtn) {
                    e.preventDefault();
                    var kind = copyBtn.getAttribute('data-k-invite-copy');
                    var a = box.querySelector(kind === 'code' ? '[data-k-invite-code-link]' : '[data-k-invite-uid-link]');
                    if (!a) return;
                    copyText(absHref(a.getAttribute('href') || a.textContent || ''));
                    return;
                }
                var genBtn = t.closest('[data-k-invite-gen]');
                if (genBtn) {
                    e.preventDefault();
                    var bearer = ensureBearer();
                    if (!bearer) {
                        kanjuToast(window.__kanjuT('inv_need_login'));
                        if (window.kanjuOverlay) window.kanjuOverlay.open('login');
                        return;
                    }
                    genBtn.disabled = true;
                    genBtn.textContent = window.__kanjuT('inv_genning');
                    fetch('/api/user/invite-code', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Authorization': 'Bearer ' + bearer },
                        credentials: 'same-origin',
                        body: '{}'
                    }).then(function (r) {
                        return r.json().then(function (j) { return { ok: r.ok, j: j }; });
                    }).then(function (res) {
                        var code = res.ok && res.j && res.j.data ? String(res.j.data.invite_code || '').trim() : '';
                        if (code) { applyCode(box, code); return; }
                        genBtn.disabled = false;
                        genBtn.textContent = window.__kanjuT('inv_gen');
                        genBtn.hidden = false;
                        kanjuToast((res.j && res.j.message) || window.__kanjuT('inv_gen_fail'));
                    }).catch(function () {
                        genBtn.disabled = false;
                        genBtn.textContent = window.__kanjuT('inv_gen');
                        genBtn.hidden = false;
                        kanjuToast(window.__kanjuT('inv_gen_fail'));
                    });
                }
            });

            // 整页邀请：空码自动尝试生成一次（有 Bearer 时）
            if (!box.closest('[data-k-ov="invite"]')) {
                var codeNow = (box.querySelector('[data-k-invite-code]') || {}).textContent || '';
                if ((!codeNow || codeNow === '—') && ensureBearer()) {
                    var auto = box.querySelector('[data-k-invite-gen]');
                    if (auto && !auto.hidden) auto.click();
                }
            }
        }

        function hydrateInviteOverlay() {
            var ov = document.querySelector('[data-k-ov="invite"]');
            if (!ov) return;
            var box = ov.querySelector('[data-k-invite]');
            if (!box) return;
            bindBox(box);
            var bearer = ensureBearer();
            if (!bearer) return;
            var headers = { 'Accept': 'application/json', 'Authorization': 'Bearer ' + bearer };
            function jget(url) {
                return fetch(url, { credentials: 'same-origin', headers: headers })
                    .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); });
            }
            Promise.all([
                jget('/api/user/invite/summary'),
                jget('/api/user/invitees?level=1&per_page=20'),
                box.getAttribute('data-k-invite-uid') ? Promise.resolve(null) : jget('/api/auth/me')
            ]).then(function (parts) {
                var sumRes = parts[0];
                var listRes = parts[1];
                var meRes = parts[2];
                if (meRes && meRes.ok && meRes.j && meRes.j.data) {
                    var me = meRes.j.data;
                    applyUid(box, me.id || me.user_id || 0);
                }
                if (sumRes && sumRes.ok && sumRes.j && sumRes.j.data) {
                    var sum = sumRes.j.data;
                    var code = String(sum.invite_code || '').trim();
                    if (code) applyCode(box, code);
                    else {
                        var gen = box.querySelector('[data-k-invite-gen]');
                        if (gen && !gen.hidden) gen.click();
                    }
                    var total = (sum.milestone && sum.milestone.invite_count != null)
                        ? sum.milestone.invite_count
                        : ((sum.invitees && sum.invitees.level_1) || 0);
                    applyTotal(box, total);
                }
                if (listRes && listRes.ok && listRes.j) {
                    var data = listRes.j.data || listRes.j;
                    var items = (data && data.items) || [];
                    var tot = (data && data.pagination && data.pagination.total != null)
                        ? data.pagination.total
                        : ((data && data.total != null) ? data.total : items.length);
                    if (sumRes && sumRes.ok && sumRes.j && sumRes.j.data) { /* total already set */ }
                    else applyTotal(box, tot);
                    applyList(box, items);
                }
            }).catch(function () { /* 保留空态 */ });
        }

        for (var i = 0; i < boxes.length; i++) bindBox(boxes[i]);
        window.kanjuInvite = { hydrate: hydrateInviteOverlay };
    }

    function initDynamicsSessions(root) {
        var scope = root || document;
        var page = scope.querySelector('[data-k-dynamics-sessions]');
        if (!page || page.getAttribute('data-k-dyn-bound')) return;
        page.setAttribute('data-k-dyn-bound', '1');
        var bearer = ensureBearer();
        var listHost = page.querySelector('[data-k-sess-panel]');
        var emptyEl = page.querySelector('[data-k-sess-empty]');
        var countEl = page.querySelector('.k-lib__count');
        var clearBtn = page.querySelector('[data-k-sess-clear]');

        function esc(s) {
            return String(s || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/"/g, '&quot;');
        }
        function fmtTime(iso) {
            if (!iso) return '';
            try {
                var d = new Date(iso);
                if (isNaN(d.getTime())) return String(iso);
                return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
            } catch (e) { return String(iso); }
        }
        function render(list) {
            if (!list.length) {
                if (listHost) {
                    listHost.innerHTML = '';
                    listHost.setAttribute('hidden', '');
                }
                if (emptyEl) emptyEl.removeAttribute('hidden');
                if (countEl) countEl.textContent = '0';
                return;
            }
            if (emptyEl) emptyEl.setAttribute('hidden', '');
            if (countEl) countEl.textContent = String(list.length);
            if (!listHost) return;
            listHost.removeAttribute('hidden');
            listHost.className = 'k-sess__list';
            listHost.innerHTML = list.map(function (it) {
                var id = it.id;
                var title = it.title || window.__kanjuT('sess_untitled') || '新对话';
                var t = fmtTime(it.updated_at || it.created_at || '');
                return '<a class="k-sess__item" href="' + kanjuContentPath('/ai-chat/' + encodeURIComponent(id)) + '">'
                    + '<span class="k-sess__item-ico" aria-hidden="true">' + kanjuIconSvg('chat', 18) + '</span>'
                    + '<span class="k-sess__item-body">'
                    + '<strong data-k-sess-name="' + esc(title) + '">' + esc(title) + '</strong>'
                    + '<em>' + esc(t) + '</em></span>'
                    + '<span class="k-sess__item-chev" aria-hidden="true">' + kanjuIconSvg('chevronR', 16) + '</span></a>';
            }).join('');
        }
        var sessHeaders = { Accept: 'application/json', 'X-Client-Id': kanjuClientId() };
        if (bearer) sessHeaders.Authorization = 'Bearer ' + bearer;
        fetch('/api/ai/threads', {
            credentials: 'same-origin',
            headers: sessHeaders
        }).then(function (r) { return r.json(); }).then(function (j) {
            if (!j || j.status !== 'ok') return;
            var list = (j.data && j.data.items) || [];
            render(list);
            page.__kanjuSessions = list;
        }).catch(function () { /* 保留空态 */ });

        if (clearBtn && !clearBtn.hasAttribute('data-k-dyn-clear-bound')) {
            clearBtn.setAttribute('data-k-dyn-clear-bound', '1');
            clearBtn.addEventListener('click', function () {
                var confirmMsg = window.__kanjuT('confirm_sess_clear') || '确定清空全部 AI 会话？';
                if (!window.confirm(confirmMsg)) return;
                fetch('/api/ai/threads', {
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json', Authorization: 'Bearer ' + bearer, 'X-Client-Id': kanjuClientId() }
                }).then(function (r) { return r.json(); }).then(function (j) {
                    var list = (j && j.data && j.data.items) || [];
                    if (!list.length) {
                        render([]);
                        if (window.kanjuToast) window.kanjuToast(window.__kanjuT('toast_sess_clear'));
                        return;
                    }
                    return Promise.all(list.map(function (it) {
                        return fetch('/api/ai/threads/' + encodeURIComponent(it.id), {
                            method: 'DELETE',
                            credentials: 'same-origin',
                            headers: { Accept: 'application/json', Authorization: 'Bearer ' + bearer, 'X-Client-Id': kanjuClientId() }
                        });
                    })).then(function () {
                        render([]);
                        if (window.kanjuToast) window.kanjuToast(window.__kanjuT('toast_sess_clear'));
                    });
                }).catch(function () {
                    if (window.kanjuToast) window.kanjuToast(window.__kanjuT('act_failed'));
                });
            });
        }
    }

    function initSessFilter(root) {
        var scope = root || document;
        var input = scope.querySelector('[data-k-sess-filter]');
        if (!input || input.hasAttribute('data-k-bound')) return;
        input.setAttribute('data-k-bound', '1');
        var panel = scope.querySelector('[data-k-sess-panel]');
        var nomatch = scope.querySelector('[data-k-sess-nomatch]');
        input.addEventListener('input', function () {
            var q = (input.value || '').trim().toLowerCase();
            var items = panel ? panel.querySelectorAll('[data-k-sess-name]') : [];
            var hit = 0;
            for (var i = 0; i < items.length; i++) {
                var name = (items[i].getAttribute('data-k-sess-name') || '').toLowerCase();
                var on = !q || name.indexOf(q) !== -1;
                items[i].hidden = !on;
                if (on) hit++;
            }
            if (nomatch) nomatch.hidden = !(q && hit === 0 && items.length);
        });
    }

    /** 播放准备弹层：参照在「点播放后、真正起播前」展示。
        本主题的播放器是主题侧占位（无真实解析接口），故进度为**模拟**：
        走到 100% 自动关闭；点「立即换源」或 Esc 也关。 */
    function initPrepare(root) {
        var scope = root || document;
        var btns = scope.querySelectorAll('.k-player__play:not([data-k-bound])');
        for (var i = 0; i < btns.length; i++) {
            btns[i].setAttribute('data-k-bound', '1');
            btns[i].addEventListener('click', function () { runPrepare(); });
        }
    }

    function runPrepare() {
        if (!window.kanjuOverlay) return;
        window.kanjuOverlay.open('prepare');
        var fill = document.querySelector('[data-k-prep-fill]');
        var eta = document.querySelector('[data-k-prep-eta]');
        if (!fill) return;
        var pct = 6;
        fill.style.width = pct + '%';
        var timer = setInterval(function () {
            pct += 7;
            if (pct >= 100) {
                pct = 100;
                clearInterval(timer);
                if (eta) eta.textContent = window.__kanjuT('prep_done');
                setTimeout(function () { window.kanjuOverlay.close(); }, 420);
            } else if (eta) {
                eta.textContent = window.__kanjuT('prep_eta');
            }
            fill.style.width = pct + '%';
        }, 260);
    }

    /** 清空播放历史：`DELETE /api/user/records?type=1`（契约明确放行清空浏览记录）。
        失败就如实报错，**不假装成功**（没有 token 时直接说需要登录）。 */
    function initHistClear(root) {
        var scope = root || document;
        var btns = scope.querySelectorAll('[data-k-hist-clear]:not([data-k-bound])');
        for (var i = 0; i < btns.length; i++) {
            btns[i].setAttribute('data-k-bound', '1');
            btns[i].addEventListener('click', function () {
                var t = window.__kanjuBearer;
                if (!t) { window.alert(window.__kanjuT('login_required')); return; }
                if (!window.confirm(window.__kanjuT('confirm_clear'))) return;
                var self = this;
                self.disabled = true;
                // 清空类型由按钮的 data 值给（播放/浏览=1、下载=5，契约只放行这两个）
                var tp = this.getAttribute('data-k-hist-clear') || '1';
                fetch('/api/user/records?type=' + encodeURIComponent(tp), {
                    method: 'DELETE',
                    headers: { 'Authorization': 'Bearer ' + t },
                    credentials: 'same-origin'
                }).then(function (r) {
                    if (r.ok) { window.location.reload(); return; }
                    self.disabled = false;
                    window.alert(window.__kanjuT('act_failed') + '：HTTP ' + r.status);
                }).catch(function () {
                    self.disabled = false;
                    window.alert(window.__kanjuT('act_failed'));
                });
            });
        }
    }


    /** 广告 flip：点「返回」去掉 data-flipped，只露简介动作面；避免双面叠层。 */
    function initAdFlip(root) {
        var scope = root || document;
        var flips = scope.querySelectorAll ? scope.querySelectorAll('[data-k-flip]') : [];
        if (!flips.length && scope.getAttribute && scope.getAttribute('data-k-flip') != null) flips = [scope];
        for (var i = 0; i < flips.length; i++) {
            var flip = flips[i];
            if (flip.getAttribute('data-k-flip-bound') === '1') continue;
            flip.setAttribute('data-k-flip-bound', '1');
            var backs = flip.querySelectorAll('[data-k-flip-back-btn]');
            for (var j = 0; j < backs.length; j++) {
                backs[j].addEventListener('click', function (e) {
                    e.preventDefault();
                    e.stopPropagation();
                    var box = this.closest('[data-k-flip]');
                    if (!box) return;
                    box.removeAttribute('data-flipped');
                    // 确保详情面板不残留
                    var aside = box.closest('.k-aside');
                    if (aside && aside.getAttribute('data-k-panel') === 'info') {
                        aside.removeAttribute('data-k-panel');
                        var info = aside.querySelector('[data-k-info]');
                        if (info) { info.hidden = true; info.setAttribute('hidden', ''); }
                    }
                });
            }
            var mores = flip.querySelectorAll('[data-k-flip-more]');
            for (var k = 0; k < mores.length; k++) {
                mores[k].addEventListener('click', function (e) {
                    e.preventDefault();
                    e.stopPropagation();
                    var box = this.closest('[data-k-flip]');
                    if (!box) return;
                    box.setAttribute('data-flipped', '1');
                });
            }
        }
    }

    /** 取 ArtPlayer 实例（主题挂在 host.__kanjuArt）。 */
    function kanjuArt() {
        var host = document.querySelector('[data-k-artplayer]');
        return host && host.__kanjuArt ? host.__kanjuArt : null;
    }

    /** 选集网格里找上一集/下一集链接。 */
    function kanjuEpSibling(dir) {
        var grid = document.querySelector('[data-k-eps-grid]');
        if (!grid) return null;
        var cur = grid.querySelector('[aria-current="page"]');
        if (!cur) return null;
        var links = grid.querySelectorAll('a[href]');
        var idx = -1;
        for (var i = 0; i < links.length; i++) {
            if (links[i] === cur) { idx = i; break; }
        }
        if (idx < 0) return null;
        var next = links[idx + (dir < 0 ? -1 : 1)];
        return next || null;
    }

    /** 快捷操作菜单：对照源站 support-menu；关闭不刷新；不含投屏。 */
    function initQuickMenu(root) {
        var scope = root || document;
        var boxes = scope.querySelectorAll ? scope.querySelectorAll('[data-k-quick]') : [];
        if (!boxes.length && scope.classList && scope.classList.contains('k-quick')) boxes = [scope];
        for (var bi = 0; bi < boxes.length; bi++) {
            var box = boxes[bi];
            if (box.getAttribute('data-k-quick-bound') === '1') continue;
            box.setAttribute('data-k-quick-bound', '1');
            var menu = box.querySelector('.k-quick__menu');
            var backdrop = box.querySelector('.k-quick__backdrop');
            var openBtn = box.querySelector('[data-k-quick-open]');
            if (!menu || !openBtn) continue;

            function setOpen(on) {
                if (on) {
                    box.classList.add('is-open');
                    menu.hidden = false;
                    menu.removeAttribute('hidden');
                    if (backdrop) { backdrop.hidden = false; backdrop.removeAttribute('hidden'); }
                    openBtn.setAttribute('aria-expanded', 'true');
                    // 刷新播放/暂停文案
                    var art = kanjuArt();
                    var lab = menu.querySelector('[data-k-quick-toggle-label]');
                    if (lab) {
                        try {
                            var playing = art && art.playing;
                            lab.textContent = playing ? '暂停' : '播放';
                        } catch (e) { lab.textContent = '播放'; }
                    }
                } else {
                    box.classList.remove('is-open');
                    menu.hidden = true;
                    menu.setAttribute('hidden', '');
                    if (backdrop) { backdrop.hidden = true; backdrop.setAttribute('hidden', ''); }
                    openBtn.setAttribute('aria-expanded', 'false');
                }
            }

            openBtn.addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                setOpen(!box.classList.contains('is-open'));
            });

            var closers = box.querySelectorAll('[data-k-quick-close]');
            for (var ci = 0; ci < closers.length; ci++) {
                closers[ci].addEventListener('click', function (e) {
                    e.preventDefault();
                    e.stopPropagation();
                    setOpen(false);
                });
            }

            // Esc 关闭
            document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape' && box.classList.contains('is-open')) {
                    setOpen(false);
                }
            });

            menu.addEventListener('click', function (e) {
                var actEl = e.target.closest('[data-k-quick-act]');
                if (!actEl || !menu.contains(actEl)) return;
                var act = actEl.getAttribute('data-k-quick-act');
                if (!act) return;

                e.preventDefault();
                e.stopPropagation();

                if (act === 'prev' || act === 'next') {
                    var link = kanjuEpSibling(act === 'prev' ? -1 : 1);
                    setOpen(false);
                    if (link && link.href) { window.location.href = link.href; }
                    else if (window.kanjuToast) kanjuToast(act === 'prev' ? '没有上一集' : '没有下一集');
                    return;
                }
                if (act === 'toggle') {
                    var art = kanjuArt();
                    try {
                        if (art) {
                            if (art.playing) art.pause(); else art.play();
                            var lab = menu.querySelector('[data-k-quick-toggle-label]');
                            if (lab) lab.textContent = art.playing ? '暂停' : '播放';
                        }
                    } catch (err) {}
                    return;
                }
                if (act === 'fwd30') {
                    var art2 = kanjuArt();
                    try {
                        if (art2 && typeof art2.currentTime === 'number') {
                            art2.currentTime = Math.min((art2.duration || 1e9), art2.currentTime + 30);
                        }
                    } catch (err2) {}
                    return;
                }
                if (act === 'skip-intro') {
                    setOpen(false);
                    if (typeof window.kanjuSkipIntroNow === 'function') {
                        window.kanjuSkipIntroNow().then(function (ok) {
                            if (!ok && window.kanjuToast) kanjuToast(window.__kanjuT('act_failed'));
                        });
                    }
                    return;
                }
                if (act === 'source') {
                    setOpen(false);
                    var badge = document.querySelector('[data-k-source]');
                    if (badge) badge.click();
                    else if (window.kanjuOverlay) window.kanjuOverlay.open('source');
                    return;
                }
                if (act === 'share') {
                    setOpen(false);
                    if (typeof fillShareUrl === 'function') try { fillShareUrl(); } catch (e3) {}
                    if (window.kanjuOverlay) window.kanjuOverlay.open('share');
                    return;
                }
                if (act === 'playlist') {
                    setOpen(false);
                    // data-k-open=playlist-picker 由 overlay 绑定；手动触发一次
                    if (window.kanjuOverlay) window.kanjuOverlay.open('playlist-picker');
                    return;
                }
                if (act === 'fav') {
                    // 留给 data-k-toggle=fav 的全局绑定；这里不拦冒泡给 toggle
                    // 但上面已经 preventDefault——手动点一下同页 fav 钮
                    setOpen(false);
                    var favBtn = document.querySelector('.k-watch__tools [data-k-toggle="fav"]');
                    if (favBtn) favBtn.click();
                    return;
                }
                if (act === 'episodes') {
                    setOpen(false);
                    var aside = document.querySelector('.k-aside');
                    if (aside) {
                        if (typeof asideRemoveExtraPanels === 'function') asideRemoveExtraPanels(aside);
                        aside.removeAttribute('data-k-panel');
                        var epsTab = aside.querySelector('[data-k-eps-tab]');
                        if (epsTab) {
                            var nav = aside.querySelector('.k-aside__tabs');
                            if (nav) {
                                var all = nav.querySelectorAll('a');
                                for (var j = 0; j < all.length; j++) all[j].removeAttribute('aria-current');
                            }
                            epsTab.setAttribute('aria-current', 'page');
                        }
                        // 翻回简介面
                        var flip = aside.querySelector('[data-k-flip]');
                        if (flip) flip.removeAttribute('data-flipped');
                        var grid = document.querySelector('[data-k-eps-grid]');
                        if (grid) try { grid.scrollIntoView({ behavior: 'smooth', block: 'nearest' }); } catch (ex) {}
                    }
                    return;
                }
            });
        }

        // 简介动作行：换源 / 分享（片单走 data-k-open）
        var blurbActs = (scope.querySelectorAll ? scope.querySelectorAll('.k-blurb__act[data-k-quick-act]') : []);
        for (var ai = 0; ai < blurbActs.length; ai++) {
            if (blurbActs[ai].getAttribute('data-k-blurb-act-bound') === '1') continue;
            blurbActs[ai].setAttribute('data-k-blurb-act-bound', '1');
            blurbActs[ai].addEventListener('click', function (e) {
                var act = this.getAttribute('data-k-quick-act');
                if (act === 'playlist') return; // overlay 自绑
                e.preventDefault();
                e.stopPropagation();
                if (act === 'source') {
                    var badge = document.querySelector('[data-k-source]');
                    if (badge) badge.click();
                    else if (window.kanjuOverlay) window.kanjuOverlay.open('source');
                    return;
                }
                if (act === 'share') {
                    if (typeof fillShareUrl === 'function') try { fillShareUrl(); } catch (err) {}
                    if (window.kanjuOverlay) window.kanjuOverlay.open('share');
                }
            });
        }
    }

    /** 侧栏简介/详情：摘要点开切到 .k-info，返回切回选集。幂等。 */
    function initInfoPanel(root) {
        var scope = root || document;
        var aside = scope.querySelector ? scope.querySelector('.k-aside') : null;
        if (!aside && scope.classList && scope.classList.contains('k-aside')) aside = scope;
        if (!aside) aside = document.querySelector('.k-aside');
        if (!aside || aside.getAttribute('data-k-info-bound') === '1') return;
        var info = aside.querySelector('[data-k-info]');
        if (!info) return;
        aside.setAttribute('data-k-info-bound', '1');

        function openInfo(e) {
            if (e) e.preventDefault();
            if (typeof asideRemoveExtraPanels === 'function') asideRemoveExtraPanels(aside);
            else {
                var cast = aside.querySelector('[data-k-cast-panel]');
                if (cast) { cast.hidden = true; cast.setAttribute('hidden', ''); }
            }
            // 打开详情前先翻到简介面，避免广告面叠层
            var flip = aside.querySelector('[data-k-flip]');
            if (flip) flip.removeAttribute('data-flipped');
            aside.setAttribute('data-k-panel', 'info');
            info.hidden = false;
            info.removeAttribute('hidden');
            try { info.scrollIntoView({ block: 'nearest' }); } catch (err) { /* ignore */ }
        }
        function closeInfo(e) {
            if (e) e.preventDefault();
            aside.removeAttribute('data-k-panel');
            info.hidden = true;
            info.setAttribute('hidden', '');
            // 返回选集：保持简介面（不自动翻回广告），清理叠层
            var flip = aside.querySelector('[data-k-flip]');
            if (flip) flip.removeAttribute('data-flipped');
        }

        var opens = aside.querySelectorAll('[data-k-info-open]');
        for (var i = 0; i < opens.length; i++) {
            opens[i].addEventListener('click', openInfo);
        }
        var closes = aside.querySelectorAll('[data-k-info-close]');
        for (var j = 0; j < closes.length; j++) {
            closes[j].addEventListener('click', closeInfo);
        }
    }

    /** 「展开选集 / 收起」：移动默认 1 行、桌面默认 4 行；点按钮 toggle data-expanded。 */
    function initEpsExpand(root) {
        var scope = root || document;
        var btns = scope.querySelectorAll('[data-k-eps-expand]:not([data-k-bound])');
        for (var i = 0; i < btns.length; i++) {
            btns[i].setAttribute('data-k-bound', '1');
            btns[i].addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                var g = document.querySelector('[data-k-eps-grid]');
                if (!g) return;
                var open = g.hasAttribute('data-expanded');
                if (open) g.removeAttribute('data-expanded'); else g.setAttribute('data-expanded', '1');
                var lab = this.getAttribute('data-k-label-expand') || '展开选集';
                var col = this.getAttribute('data-k-label-collapse') || '收起选集';
                var labelEl = this.querySelector('[data-k-eps-expand-label]');
                if (labelEl) labelEl.textContent = open ? lab : col;
                else this.childNodes[0] && (this.childNodes[0].textContent = (open ? lab : col));
                this.setAttribute('aria-expanded', open ? 'false' : 'true');
                this.classList.toggle('is-expanded', !open);
            });
        }
        // 「最近更新」：展开并滚到最后一集
        var latests = scope.querySelectorAll('[data-k-eps-latest]:not([data-k-bound])');
        for (var j = 0; j < latests.length; j++) {
            latests[j].setAttribute('data-k-bound', '1');
            latests[j].addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                var g = document.querySelector('[data-k-eps-grid]');
                if (!g) return;
                g.setAttribute('data-expanded', '1');
                var expandBtn = document.querySelector('[data-k-eps-expand]');
                if (expandBtn) {
                    var col = expandBtn.getAttribute('data-k-label-collapse') || '收起选集';
                    var labelEl = expandBtn.querySelector('[data-k-eps-expand-label]');
                    if (labelEl) labelEl.textContent = col;
                    expandBtn.setAttribute('aria-expanded', 'true');
                    expandBtn.classList.add('is-expanded');
                }
                var items = g.querySelectorAll('a.k-eps__item, a');
                var last = items.length ? items[items.length - 1] : null;
                if (last) try { last.scrollIntoView({ behavior: 'smooth', block: 'nearest' }); } catch (ex) {}
            });
        }
    }

    /** 提示页的「重新读取」：就地刷新。加钩子时若不接线就是个死按钮（踩过几次）。 */
    /** 可靠返回：有可回退的站内历史则 back；否则走 href。
     * history.length>1 仍可能是同页重复状态或 javascript:history.back() 空操作，
     * 短超时后若 URL 没变，改走 href，避免「点了没变化」。 */
    function safeBackFallback(el) {
        var href = el.getAttribute('href') || '/';
        if (!href || href === '#' || href.indexOf('javascript:') === 0) return '/';
        return href;
    }

    function previousInSiteUrl() {
        try {
            if (window.navigation && typeof navigation.entries === 'function') {
                var entries = navigation.entries();
                var cur = navigation.currentEntry;
                var idx = cur ? cur.index : -1;
                if (idx > 0 && entries[idx - 1]) {
                    var u = new URL(entries[idx - 1].url, location.href);
                    if ((u.protocol === 'http:' || u.protocol === 'https:') && u.origin === location.origin) {
                        if ((u.pathname + u.search) !== (location.pathname + location.search)) {
                            return u.href;
                        }
                    }
                }
                return null;
            }
        } catch (err) {}
        // 无 Navigation API 时：新标签直达通常是 about:blank + 本页（length 为 2），不能 history.back()。
        if (history.length <= 2) return null;
        if (!document.referrer) return null;
        try {
            var r = new URL(document.referrer);
            if (r.origin !== location.origin) return null;
            if ((r.pathname + r.search) === (location.pathname + location.search)) return null;
            return r.href;
        } catch (err2) {}
        return null;
    }

    function initSafeBack(root) {
        var scope = root || document;
        var els = scope.querySelectorAll('[data-k-safe-back]:not([data-k-bound])');
        for (var i = 0; i < els.length; i++) {
            els[i].setAttribute('data-k-bound', '1');
            els[i].addEventListener('click', function (e) {
                var el = e.currentTarget;
                var fallback = safeBackFallback(el);
                var prev = previousInSiteUrl();
                if (!prev) {
                    if ((el.getAttribute('href') || '').indexOf('javascript:') === 0) {
                        e.preventDefault();
                        e.stopPropagation();
                        location.assign(fallback);
                    }
                    return;
                }
                e.preventDefault();
                e.stopPropagation();
                var start = location.pathname + location.search;
                var done = false;
                var finish = function () {
                    if (done) return;
                    done = true;
                    var here = location.href;
                    var stuck = (location.pathname + location.search === start)
                        || here === 'about:blank'
                        || location.protocol === 'about:';
                    if (stuck) location.assign(fallback);
                };
                var tid = setTimeout(finish, 250);
                window.addEventListener('popstate', function onPop() {
                    window.removeEventListener('popstate', onPop);
                    clearTimeout(tid);
                    setTimeout(finish, 0);
                });
                history.back();
            });
        }
    }

    function initReload(root) {
        var scope = root || document;
        var btns = scope.querySelectorAll('[data-k-reload]:not([data-k-bound])');
        for (var i = 0; i < btns.length; i++) {
            btns[i].setAttribute('data-k-bound', '1');
            btns[i].addEventListener('click', function () { window.location.reload(); });
        }
    }


    /**
     * 软跳（hx-boost 换 #app-main）后把窗口与可能的滚动容器拉回顶部。
     * htmx 默认保留原 scroll；swap 修饰 scroll:top 只改目标节点的 scrollTop，
     * 而 #app-main 通常不是滚动容器，故必须在壳层 afterSwap 统一处理。
     * 历史恢复与带 hash 锚点的请求不干预，以免冲掉预期定位。
     * 二次 rAF / 短延时再钉一次，避免 syncShellLayout、专页 CSS、afterSwap
     * 其它监听在布局后再把位置弹回去；用户一旦开始滚则取消钉顶。
     */
    var kSoftNavScrollToken = 0;
    var kSoftNavHistoryRestore = 0;

    function kHtmxCtx(evt) {
        var d = (evt && evt.detail) || {};
        return d.ctx || d;
    }

    function kHtmxHeader(req, name) {
        if (!req) return '';
        var headers = req.headers || {};
        if (headers[name] != null) return String(headers[name]);
        var lower = name.toLowerCase();
        for (var key in headers) {
            if (Object.prototype.hasOwnProperty.call(headers, key) && String(key).toLowerCase() === lower) {
                return String(headers[key]);
            }
        }
        return '';
    }

    function kIsHtmxHistoryRestore(ctx) {
        if (kSoftNavHistoryRestore) return true;
        if (!ctx) return false;
        if (kHtmxHeader(ctx.request, 'HX-History-Restore-Request') === 'true') return true;
        var swap = ctx.swap || '';
        return String(swap).indexOf('outerSync') !== -1;
    }

    function kResolveSwapTarget(evt, ctx) {
        var d = (evt && evt.detail) || {};
        var target = d.target || (ctx && (ctx.targetElt || ctx.target));
        if (target && target.nodeType) return target;
        if (typeof target === 'string' && target) {
            try { return document.querySelector(target); } catch (e) { return null; }
        }
        return null;
    }

    function kIsAppMainNavSwap(evt) {
        var ctx = kHtmxCtx(evt);
        if (kIsHtmxHistoryRestore(ctx)) return false;
        if (ctx && ctx.request && ctx.request.anchor) return false;
        var main = document.getElementById(MAIN_ID);
        if (!main) return false;
        var el = kResolveSwapTarget(evt, ctx);
        if (el) return el === main || el.id === MAIN_ID;
        var sel = ctx && ctx.target;
        if (typeof sel === 'string') {
            var s = sel.trim();
            return s === '#' + MAIN_ID || s === MAIN_ID;
        }
        return false;
    }

    function kUrlPathname(url) {
        if (url == null || url === '') return '';
        try {
            return new URL(String(url), window.location.origin).pathname || '';
        } catch (e) {
            var s = String(url).split('?')[0].split('#')[0];
            var scheme = s.indexOf('://');
            if (scheme !== -1) {
                var slash = s.indexOf('/', scheme + 3);
                return slash === -1 ? '/' : s.slice(slash);
            }
            return s;
        }
    }

    /** 软跳目的路径：优先请求 URL，避免 afterSwap 时 location 仍停在离开页（会误把提醒再露出）。 */
    function kSwapDestPath(evt) {
        var ctx = kHtmxCtx(evt);
        var d = (evt && evt.detail) || {};
        var cands = [];
        var r = ctx && ctx.request;
        if (r) cands.push(r.url, r.href, r.path, r.pathname);
        var info = (ctx && ctx.pathInfo) || d.pathInfo;
        if (info) cands.push(info.finalRequestPath, info.requestPath, info.browserFullPath);
        var elt = d.elt || (ctx && (ctx.elt || ctx.source));
        if (elt && elt.getAttribute) {
            cands.push(elt.getAttribute('href'), elt.getAttribute('hx-get'));
        }
        for (var i = 0; i < cands.length; i++) {
            var path = kUrlPathname(cands[i]);
            if (path) return path;
        }
        return window.location.pathname || '';
    }

    function scrollShellToTop() {
        try { window.scrollTo(0, 0); } catch (e) {}
        var nodes = [
            document.scrollingElement,
            document.documentElement,
            document.body,
            document.getElementById('k-shell'),
            document.getElementById('k-main'),
            document.getElementById(MAIN_ID)
        ];
        for (var i = 0; i < nodes.length; i++) {
            if (!nodes[i]) continue;
            try {
                nodes[i].scrollTop = 0;
                nodes[i].scrollLeft = 0;
            } catch (e2) {}
        }
    }

    function pinShellScrollTop() {
        var token = ++kSoftNavScrollToken;
        function again() {
            if (token !== kSoftNavScrollToken) return;
            scrollShellToTop();
        }
        scrollShellToTop();
        if (typeof requestAnimationFrame === 'function') {
            requestAnimationFrame(function () {
                again();
                requestAnimationFrame(again);
            });
        }
        setTimeout(again, 50);
        setTimeout(again, 160);
        var cancel = function () {
            if (token !== kSoftNavScrollToken) return;
            kSoftNavScrollToken++;
            document.removeEventListener('wheel', cancel, true);
            document.removeEventListener('touchmove', cancel, true);
            document.removeEventListener('pointerdown', cancel, true);
            document.removeEventListener('keydown', cancel, true);
        };
        document.addEventListener('wheel', cancel, true);
        document.addEventListener('touchmove', cancel, true);
        document.addEventListener('pointerdown', cancel, true);
        document.addEventListener('keydown', cancel, true);
        setTimeout(function () {
            if (token !== kSoftNavScrollToken) return;
            document.removeEventListener('wheel', cancel, true);
            document.removeEventListener('touchmove', cancel, true);
            document.removeEventListener('pointerdown', cancel, true);
            document.removeEventListener('keydown', cancel, true);
        }, 220);
    }

    function onReady(fn) {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', fn);
        } else {
            fn();
        }
    }

    // 地址提醒要等 overlay.js 就绪：deferred 脚本执行时 readyState 已是 interactive，
    // 所以 onReady 会**立即**执行（此时 overlay.js 还没跑、window.kanjuOverlay 还没建）。
    // DOMContentLoaded 在**所有** deferred 脚本之后才触发，挂它才稳（实测踩过：弹层不出）。
    document.addEventListener('click', rememberAuthNextFromClick, true);

    document.addEventListener('DOMContentLoaded', function () {
        maybeShowAddressReminder();
        maybeOpenAutoOverlay();
        maybeOpenAuthGate();
    });

    onReady(function () {
        // 恢复侧栏折叠（head 内联只做了标记，这里落到 #k-shell；defer 脚本先于首帧渲染）
        if (document.documentElement.getAttribute('data-rail-collapsed-init') === '1') {
            var shell0 = document.getElementById('k-shell');
            if (shell0) shell0.setAttribute('data-rail-collapsed', '1');
        }
        if (!window.__kanjuBearer) {
            var tok0 = getMacUserToken();
            if (tok0) window.__kanjuBearer = tok0;
        }
        // localStorage 有 token 时同步脚本 Cookie，避免仅内存/LS 登录后会员页 302 闸门。
        if (window.__kanjuBearer && !cookieGet(MAC_TOKEN_KEY)) {
            setMacUserToken(window.__kanjuBearer, 30 * 86400);
        }
        initTheme(document);
        bootstrapAuthFromCookie();
        trackPageView();

        // htmx 未加载时到此为止（降级为普通整页跳转）
        if (!window.htmx) return;

        // htmx 4 的事件名是**冒号分隔**的（htmx 3 是驼峰）。
        // 两套都监听：实际生效的是 htmx 4 的 `htmx:after:swap`（实测：只写 afterSwap 完全不触发）。
        var EV_SWAP = ['htmx:after:swap', 'htmx:afterSwap'];
        var EV_ERR = ['htmx:response:error', 'htmx:responseError'];

        // 换入新内容后：重初始化 + 上报；壳层节点不动（2.9）
        // 注意：initTheme 内也会 syncShellLayout；ensurePageCss 已对「无 carrier」noop，
        // 故同一次 afterSwap 双调不会误卸刚注入的专页 CSS。
        ['htmx:before:history:restore', 'htmx:beforeHistoryRestore'].forEach(function (name) {
            document.body.addEventListener(name, function () {
                kSoftNavHistoryRestore++;
            });
        });
        ['htmx:finally:swap', 'htmx:finallySwap'].forEach(function (name) {
            document.body.addEventListener(name, function () {
                kSoftNavHistoryRestore = 0;
            });
        });

        EV_SWAP.forEach(function (name) {
        document.body.addEventListener(name, function (evt) {
            var target = evt.detail && evt.detail.target;
            setDrawer(false);   // 换页后收起抽屉，否则新页面被侧栏盖住
            syncShellLayout(target);
            // 离开首页的整页 #app-main 软跳：不重弹地址提醒；若已打开则收起，避免 portal 遮罩挡目的页。
            // 历史恢复 / hash / 局部 swap 不走这支，与 pinShellScrollTop 同一道门。
            var isMainNav = kIsAppMainNavSwap(evt);
            var destPath = isMainNav ? kSwapDestPath(evt) : (window.location.pathname || '');
            var destIsHome = kIsHomePath(destPath);
            if (isMainNav && !destIsHome) {
                dismissAddressReminderIfOpen();
            } else {
                maybeShowAddressReminder(destPath);
            }
            maybeOpenAutoOverlay();
            maybeOpenAuthGate();
            initTheme(target || document);
            trackPageView();
            // 软跳片段不含 <head>，用 [data-k-page-title] 载体同步 document.title
            ensurePageTitle(target);
            // 布局同步完成后再回顶，并短时钉住，避免二次布局把位置弹回。
            if (isMainNav) pinShellScrollTop();
        });

        });

        // 导航失败（4xx/5xx）时提示，避免"点了没反应"
        EV_ERR.forEach(function (name) {
            document.body.addEventListener(name, function () {
                window.dispatchEvent(new CustomEvent('kanju:naverror'));
            });
        });
    });
})();
