<?php

declare(strict_types=1);

namespace app\web\controller;

use app\BaseController;
use app\common\service\aichat\AiSearchEntryService;
use app\common\service\ConfigService;
use app\common\util\ThemeRenderer;
use think\App;
use think\Response;

/**
 * 前台 AI 对话页（，v10 `index\controller\Index::ai_chat()` + `template/default/html/index/ai_chat.html`）。
 * 路由 `/ai-chat` 与 `/{lang}/ai-chat`。
 *
 * 页面本身不做业务：整页是一个聊天界面，提问由 `public/theme/default/js/ai-chat.js` 打 `POST /api/ai/chat`
 * （门槛、检索、LLM、站外目录都在那个端点，见 `docs/contracts/ai-chat.md`）。和 v10 一样，**页面总是渲染**，
 * `ai_search.enabled` 关闭时由接口返回 404、页面把失败原因显示出来——不在页面层另做一套开关判断。
 * 页面不缓存（只有一段不随用户变化的壳，没有必要进页面缓存；也不读登录态，Bearer 由前端脚本从本地存储带上）。
 *
 * 前端需要的文案走语言包 `ai_chat.ui_*`（取自 v10 `index/ai_chat_*`），连同接口地址、字数上限一起以
 * `<script type="application/json">` 交给脚本（输出时转义 `< > & ' "`，文案里的任何字符都不会提前闭合标签）。
 * `?q=`（也认 `keyword`、`wd`）自动提问、「全部」链接（回搜索页并带 `wd`）、取消按钮都由脚本实现，与 v10 一致。
 * 与 v10 的差异：(类别 1) 页面套主题的 `layout/base.twig`（含站点页头），不是 v10 的独立全屏页面；
 * (类别 1) 验证码走 `GET /api/captcha` + `POST /api/verify/check`（v10 是 session 里的验证码）；
 * (类别 1) 不再有 `__token__` 表单令牌（无状态 API）。
 */
final class AiChat extends BaseController
{
    private const UI_KEYS = [
        'nav_brand', 'prompt_empty', 'input_placeholder', 'loading', 'done', 'intro', 'match_results', 'onsite_matches',
        'related_links', 'site_links', 'external_links', 'enriched_title', 'search_fail', 'no_answer', 'invalid_response',
        'cancelled', 'stop', 'send', 'captcha_placeholder', 'captcha_submit', 'nav_all', 'nav_cancel',
    ];

    public function __construct(App $app, private readonly ConfigService $configService, private readonly AiSearchEntryService $entryService)
    {
        parent::__construct($app);
    }

    public function show(string $lang = ''): Response
    {
        $enabledLangs = (array) $this->configService->get('lang')['enabled'];
        $defaultLang  = (string) $this->configService->get('lang')['default'];
        if ($lang !== '' && !in_array($lang, $enabledLangs, true)) {
            abort(404);
        }
        $activeLang = $lang === '' ? $defaultLang : $lang;
        // ：kanju 在 AI 关闭时不出 AI 壳，带上搜索词去普通搜索（default / v10 兼容主题仍总是渲染）。
        $redirect = $this->entryService->offRedirect($this->request, $activeLang);
        if ($redirect !== null) {
            return redirect($redirect, 302);
        }
        // URL 前缀是语言的唯一权威：页面文案按 URL 语言取，不依赖 Accept-Language/Cookie。
        $this->app->lang->switchLangSet($activeLang);

        $path       = $activeLang === $defaultLang ? '/ai-chat' : '/' . $activeLang . '/ai-chat';
        $searchUrl  = $activeLang === $defaultLang ? '/search' : '/' . $activeLang . '/search';
        $alternates = [];
        foreach ($enabledLangs as $altLang) {
            $alternates[] = ['lang' => $altLang, 'href' => $altLang === $defaultLang ? '/ai-chat' : '/' . $altLang . '/ai-chat'];
        }

        $i18n = [];
        foreach (self::UI_KEYS as $key) {
            $i18n[$key] = (string) lang('ai_chat.ui_' . $key);
        }
        $ai = $this->configService->get('ai_search');

        return ThemeRenderer::render($this->app, 'ai_chat/index', [
            'site' => [
                'name' => (string) $this->configService->get('site')['name'], 'default_lang' => $defaultLang, 'enabled_langs' => $enabledLangs,
            ],
            'lang'     => $activeLang,
            'page'     => ['canonical' => $path, 'alternates' => $alternates],
            'trace_id' => (string) $this->request->traceId,
            'ai_chat'  => [
                'api_url'     => '/api/ai/chat',
                'captcha_url' => '/api/captcha',
                'verify_url'  => '/api/verify/check',
                'login_url'   => '/user/login',
                'search_url'  => $searchUrl,
                'max_chars'   => (int) $ai['max_question_chars'] > 0 ? (int) $ai['max_question_chars'] : 8000,
                'i18n'        => $i18n,
            ],
        ]);
    }

    /**
     * `/ai-chat/:id`：kanju 会话详情。核心已占用 `ai-chat` 首段，这条不能再由插件声明。
     */
    public function thread(string $id = '', string $lang = ''): Response
    {
        $enabledLangs = (array) $this->configService->get('lang')['enabled'];
        if ($lang !== '' && !in_array($lang, $enabledLangs, true)) {
            abort(404);
        }
        $redirect = $this->entryService->sessionRedirect($this->request, $lang);
        if ($redirect !== null) {
            return redirect($redirect, 302);
        }
        if ($lang !== '') {
            $this->app->lang->switchLangSet($lang);
        }

        return app(\plugin\kanjutheme\controller\AiSearch::class)->session($this->request);
    }
}
