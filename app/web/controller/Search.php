<?php

declare(strict_types=1);

namespace app\web\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\PopedomFilterService;
use app\common\service\search\WebSearchPageService;
use app\common\service\SearchService;
use app\common\service\social\WordFilterService;
use app\common\service\VodPublicService;
use app\common\util\ClientIdentity;
use app\common\util\ClientIp;
use app\common\util\ThemeRenderer;
use app\common\util\VerifyWall;
use think\App;
use think\exception\HttpException;
use think\Response;

/**
 * 前台搜索页（docs/contracts/theme-data.md「搜索页」，阶段 5A「搜索服务与
 * 前台接口」计划）。路由 `/search`（默认语言，不带前缀）与 `/{lang}/search`。
 * 数据与 `GET /api/search` 同源（同一个 `SearchService::search()`），主题
 * 模板未落地时由 `ThemeRenderer` 以 JSON 输出同一份数据。
 *
 * 搜索页不是按 id 定位的内容详情页，没有「该语言下是否存在译文」的判断——
 * `page.alternates` 恒列出全部已启用语言（同一 `wd`/`module` 查询串）。
 * `SearchService` 抛出的 `ApiException`（`wd` 校验失败/搜索开关关闭）直接
 * 映射成对应 HTTP 状态码的 `HttpException`（同 `Art`/`Manga` 等既有 web
 * 控制器 `abort()` 一样，不套用 api 应用的 JSON 失败信封）；用 `throw`
 * 语句而不是 `abort()` 辅助函数，好让 PHPStan 能确认 catch 分支必定
 * 终止，`$result` 在 try/catch 之后必定已赋值。
 */
final class Search extends BaseController
{
    public function __construct(
        App $app,
        private readonly SearchService $searchService,
        private readonly ConfigService $configService,
        private readonly WordFilterService $wordFilter,
        private readonly PopedomFilterService $popedomFilter,
        private readonly WebSearchPageService $webSearchPage,
        private readonly VodPublicService $vodPublicService,
        private readonly \app\common\service\UserAuthService $userAuthService,
    ) {
        parent::__construct($app);
    }

    public function show(string $lang = ''): Response
    {
        $activeLang = $this->resolveLang($lang);

        // 浏览器表单可能附带 submit= 等无关参数；先白名单过滤（含  的 by/order 与文章/网址附加条件），
        // 避免 SearchService::assertNoUnknownKeys 整页 422。
        $rawGet       = $this->request->get();
        $query        = WebSearchPageService::normalizeQuery($rawGet);
        $perPageGiven = array_key_exists('per_page', $rawGet)
            && $rawGet['per_page'] !== ''
            && $rawGet['per_page'] !== null;
        $pack = is_string($this->request->activeTemplatePack ?? null) ? (string) $this->request->activeTemplatePack : '';
        if (!$perPageGiven && $pack === 'lulu') {
            $query['per_page'] = '24';
        }

        $auth     = app(\app\common\service\UserAuthService::class);
        $user     = $auth->resolveRequestUser($this->request);
        $identity = $user === null ? 'ip:' . ClientIp::rateLimitBucket(ClientIp::resolve($this->request)) : 'u:' . $user->id;
        // 限流仍由 SearchService::assertWebCooldown 执行（写 Redis / 抛 TooManyRequests）；
        // 主题侧只接管展示：友好提示页，不吞掉/绕过限流。
        if ((int) ($query['page'] ?? 1) === 1) {
            try {
                $this->searchService->assertWebCooldown($identity);
            } catch (ApiException $e) {
                if ($e->code() === ErrorCode::TooManyRequests) {
                    return $this->renderRateLimited($activeLang, $query, $e->headers());
                }
                throw new HttpException($e->code()->httpStatus(), headers: $e->headers());
            }
        }

        try {
            $result = $this->webSearchPage->page($query, $activeLang, ClientIdentity::resolve($this->request, $auth), $user === null ? 0 : (int) $user->id, $this->popedomFilter->hiddenTypeIds(), $this->request->ajaxTemplate !== null, VerifyWall::token($this->request, 'search'));
        } catch (ApiException $e) {
            // ：v10 `check_search()` 未验证时渲染 `public/verify`。
            if ($e->code() === ErrorCode::SearchVerificationRequired && ($wall = VerifyWall::page($this->app, 'search', $activeLang)) !== null) {
                return $wall;
            }
            if ($e->code() === ErrorCode::TooManyRequests) {
                return $this->renderRateLimited($activeLang, $query, $e->headers());
            }
            throw new HttpException($e->code()->httpStatus());
        }

        $defaultLang = (string) $this->configService->get('lang')['default'];
        $queryString = $this->buildQueryString($query);
        $path        = $activeLang  === $defaultLang ? '/search' : '/' . $activeLang . '/search';
        $canonical   = $queryString === '' ? $path : $path . '?' . $queryString;

        // 阶段 5C「关键词日志与热搜」计划新增：`config.search.enabled=false`
        // 时上面 `search()` 已经抛出异常提前 abort，走不到这里，故不需要
        // 再单独 try/catch 一次；`hotWords()` 内部同样会先 assertEnabled()。
        $hotWords = $this->searchService->hotWords();

        $data = $this->baseData($activeLang, $canonical, $query);
        $data = array_merge($data, [
            // 照 v10（任务包 PS）：回显的关键词经 `mac_filter_words()` 替换（实际检索仍用原词，
            // 见上面 `search($query, ...)`）。
            'wd'     => isset($query['wd']) ? $this->wordFilter->replaceV10(trim($query['wd'])) : '',
            'module' => $query['module'] ?? 'all',
            // ：排序与文章/网址附加条件回显，模板拼排序、分页链接时原样带上（v10 `array_merge($param, ['by' => …])`）。
            // ：v10 `label_search()` 回显的 `$param` 整组过 `mac_filter_words()`，不只 `wd`。
            'by'      => $this->wordFilter->replaceV10((string) ($query['by'] ?? '')),
            'order'   => $this->wordFilter->replaceV10((string) ($query['order'] ?? '')),
            'filters' => array_map(
                fn (string $v): string => $this->wordFilter->replaceV10($v),
                array_diff_key($query, array_flip(['wd', 'module', 'page', 'per_page', 'by', 'order'])),
            ),
            'items'      => $result['items'],
            'pagination' => [
                'page'        => $result['page'],
                'per_page'    => $result['per_page'],
                'total'       => $result['total'],
                'total_pages' => $result['per_page'] > 0 ? (int) ceil($result['total'] / $result['per_page']) : 0,
            ],
            'hot_words' => $hotWords,
            // ：kanju 用的「热门片名在前、日志热词补足」另给变量，不改共用的 `hot_words`。
            'hot_titles' => $this->hotTitles($activeLang, $hotWords),
        ]);

        return ThemeRenderer::render($this->app, 'vod/search', $data);
    }

    /**
     * 移动端独立搜索落地页 `/search/hub`：不带检索条件，
     * 不触发频次/验证码；搜索关闭时同 `/search` 报错（`hotWords()` 内部先 `assertEnabled()`）。
     *
     * ：「问AI」入口（v10 `search_hub.html:9` 的 `data-ai-url`、`:33-37` 的复选框）。`ai_search.enabled`
     * 开启时给 `ask_ai = {url, label}`，`url` 跟页面同一语言前缀；关闭时为 `null`，模板不输出入口。
     * 勾选后提交跳 `url?q=<词>&auto=1` 由 `public/theme/default/js/search-hub.js` 完成。
     */
    public function hub(string $lang = ''): Response
    {
        $activeLang = $this->resolveLang($lang);
        $this->app->lang->switchLangSet($activeLang);

        try {
            $hotWords = $this->searchService->hotWords();
        } catch (ApiException $e) {
            throw new HttpException($e->code()->httpStatus());
        }

        $defaultLang = (string) $this->configService->get('lang')['default'];
        $path        = $activeLang === $defaultLang ? '/search/hub' : '/' . $activeLang . '/search/hub';
        $data        = $this->baseData($activeLang, $path, []);

        $askAi = null;
        if ((bool) $this->configService->get('ai_search')['enabled']) {
            $askAi = [
                'url'   => $activeLang === $defaultLang ? '/ai-chat' : '/' . $activeLang . '/ai-chat',
                'label' => (string) lang('search_hub.ui_ask_ai'),
            ];
        }

        // kanju search_hub：海报墙用真实影片列表（同 /api/vods），去掉主题侧 mock。
        $identity = ClientIdentity::resolve($this->request, $this->userAuthService);
        $vodWall  = $this->vodPublicService->list(
            ['per_page' => 24, 'order' => 'time'],
            $activeLang,
            $identity,
        );

        return ThemeRenderer::render($this->app, 'vod/search_hub', array_merge($data, [
            'module'     => 'all',
            'wd'         => '',
            'hot_words'  => $hotWords,
            'hot_titles' => $this->hotTitles($activeLang, $hotWords),
            'ask_ai'     => $askAi,
            'items'      => $vodWall['items'],
            'pagination' => [
                'page'        => $vodWall['page'],
                'per_page'    => $vodWall['per_page'],
                'total'       => $vodWall['total'],
                'total_pages' => $vodWall['per_page'] > 0 ? (int) ceil($vodWall['total'] / $vodWall['per_page']) : 1,
            ],
        ]));
    }

    private function resolveLang(string $lang): string
    {
        $enabledLangs = (array) $this->configService->get('lang')['enabled'];
        $defaultLang  = (string) $this->configService->get('lang')['default'];

        if ($lang !== '' && !in_array($lang, $enabledLangs, true)) {
            abort(404);
        }

        return $lang === '' ? $defaultLang : $lang;
    }

    /**
     * @param array<string, mixed> $query
     */
    private function buildQueryString(array $query): string
    {
        $filtered = WebSearchPageService::normalizeQuery($query);
        ksort($filtered);

        return http_build_query($filtered);
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array<string, mixed>
     */
    private function baseData(string $activeLang, string $canonical, array $query): array
    {
        $enabledLangs = (array) $this->configService->get('lang')['enabled'];
        $defaultLang  = (string) $this->configService->get('lang')['default'];
        $queryString  = $this->buildQueryString($query);

        $alternates = [];
        foreach ($enabledLangs as $altLang) {
            $path         = $altLang === $defaultLang ? '/search' : '/' . $altLang . '/search';
            $alternates[] = ['lang' => $altLang, 'href' => $queryString === '' ? $path : $path . '?' . $queryString];
        }

        return [
            'site' => [
                'name'          => (string) $this->configService->get('site')['name'],
                'default_lang'  => $defaultLang,
                'enabled_langs' => $enabledLangs,
            ],
            'lang' => $activeLang,
            'page' => [
                'canonical'  => $canonical,
                'alternates' => $alternates,
            ],
            'trace_id' => (string) $this->request->traceId,
        ];
    }
    /**
     * 搜索限流（search.timespan / TooManyRequests）时渲染主题友好页，不绕过冷却。
     * 仍返回 429 + Retry-After；页面保留热搜与搜索条，避免 ThinkPHP 裸「页面错误」。
     *
     * @param array<string, mixed> $query
     * @param array<string, string> $headers
     */
    private function renderRateLimited(string $activeLang, array $query, array $headers = []): Response
    {
        $defaultLang = (string) $this->configService->get('lang')['default'];
        $queryString = $this->buildQueryString($query);
        $path        = $activeLang  === $defaultLang ? '/search' : '/' . $activeLang . '/search';
        $canonical   = $queryString === '' ? $path : $path . '?' . $queryString;

        $data = $this->baseData($activeLang, $canonical, $query);
        $wd   = isset($query['wd']) ? $this->wordFilter->replaceV10(trim((string) $query['wd'])) : '';

        $retryAfter = 0;
        if (isset($headers['Retry-After']) && is_numeric($headers['Retry-After'])) {
            $retryAfter = max(0, (int) $headers['Retry-After']);
        }
        if ($retryAfter <= 0) {
            $retryAfter = (int) ($this->configService->get('search')['timespan'] ?? 3);
        }

        $hotWords = [];
        try {
            $hotWords = $this->searchService->hotWords();
        } catch (ApiException) {
            // 热搜失败不挡友好页
        }

        $data = array_merge($data, [
            'wd'         => $wd,
            'module'     => $query['module'] ?? 'all',
            'by'         => $this->wordFilter->replaceV10((string) ($query['by'] ?? '')),
            'order'      => $this->wordFilter->replaceV10((string) ($query['order'] ?? '')),
            'filters'    => [],
            'items'      => [],
            'pagination' => [
                'page'        => 1,
                'per_page'    => 20,
                'total'       => 0,
                'total_pages' => 0,
            ],
            'hot_words'    => $hotWords,
            'hot_titles'   => $this->hotTitles($activeLang, $hotWords),
            'rate_limited' => true,
            'retry_after'  => $retryAfter,
        ]);

        $response = ThemeRenderer::render($this->app, 'vod/search', $data);
        $response->code(429);
        if ($headers !== []) {
            $response->header($headers);
        }

        return $response;
    }

    /**
     * kanju 搜索空态热搜（模板变量 `hot_titles`）：优先库内真实热门片名（vod hits），不足 12 个时用搜索日志热词补足。
     * 库空且无日志热词时返回 []，模板走 srch_hot_empty。
     *
     * ：原先直接顶替了 `hot_words`，让所有主题的热搜都变成片名优先，`/search/hub` 在搜索关闭时也不再报错；
     * 现在 `hot_words` 恢复为 {@see SearchService::hotWords()}，日志热词由调用方传入，本方法不再触达搜索开关。
     *
     * @param array<int, array{keyword: string, count: int}> $logWords
     *
     * @return list<array{keyword: string, count: int}>
     */
    private function hotTitles(string $lang, array $logWords): array
    {
        $out  = [];
        $seen = [];

        $identity = ClientIdentity::resolve(
            $this->request,
            $this->userAuthService,
        );
        $hits = $this->vodPublicService->list(
            ['per_page' => 16, 'order' => 'hits'],
            $lang,
            $identity,
        );
        foreach ($hits['items'] as $it) {
            $name = trim((string) ($it['name'] ?? ''));
            if ($name === '' || isset($seen[$name])) {
                continue;
            }
            // 过滤测试/占位片名
            if (str_starts_with($name, '测试') || strcasecmp($name, 'test') === 0) {
                continue;
            }
            $seen[$name] = true;
            $out[]       = [
                'keyword' => $name,
                'count'   => (int) ($it['hits'] ?? 0),
            ];
            if (count($out) >= 12) {
                return $out;
            }
        }

        // 片名不足时用搜索日志热词补足（丢掉噪声短词 / test）
        foreach ($logWords as $row) {
            $kw = trim($row['keyword']);
            if ($kw === '' || isset($seen[$kw])) {
                continue;
            }
            if (strcasecmp($kw, 'test') === 0 || str_starts_with($kw, '测试')) {
                continue;
            }
            // 单字 / 过短词多半是噪声，不当热搜展示
            if (mb_strlen($kw) < 2) {
                continue;
            }
            $seen[$kw] = true;
            $out[]     = ['keyword' => $kw, 'count' => $row['count']];
            if (count($out) >= 12) {
                break;
            }
        }

        return $out;
    }

}
