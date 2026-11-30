<?php

declare(strict_types=1);

namespace app\web\controller;

use app\BaseController;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\PageCacheInvalidator;
use app\common\service\PageCacheService;
use app\common\service\TopicPublicService;
use app\common\service\UrlRuleService;
use app\common\util\PageCacheGate;
use app\common\util\ThemeDesignPreviewStubs;
use app\common\util\ThemeRenderer;
use app\common\util\TypeTemplate;
use app\common\validate\TopicPublicListValidate;
use think\App;
use think\exception\HttpException;
use think\exception\ValidateException;
use think\Response;

/**
 * 前台专题详情页/列表页（docs/contracts/theme-data.md「专题详情页」「专题
 * 列表页」，详情页见阶段 4D「前台与计数」计划任务 4D-4，列表页见阶段 19
 * 「前台内容列表页」计划任务包 19T，对齐总表 P1-2）。
 *
 * 路由 `/topic/{id}`（默认语言，不带前缀）与 `/{lang}/topic/{id}`。规范
 * 11.2：URL 是语言的唯一权威，未启用的语言前缀 404，不做静默回退。数据与
 * `GET /api/topics/{id}` 同源（同一个 `TopicPublicService`），主题模板
 * 未落地时由 `ThemeRenderer` 以 JSON 输出同一份数据。4D-2「关联内容合并」
 * 分页结果放在独立键 `items`/`pagination`，不塞进公共变量 `page`
 * （计划正文 4D-4 节明确要求，避免与 `page.canonical`/`page.alternates`
 * 撞名）。
 *
 * **`page.canonical`/`page.alternates` 改走 `UrlRuleService`（阶段 19
 * 「伪静态路由引擎」设计批次四验收返工第二轮，2026-09-25）**：内容路径段
 * 改用 `UrlRuleService::build('topic', …)` 按当前 `url_rule.topic` 规则
 * 生成，不再硬编码字面路径——理由与一致性回归见 `Vod` 控制器类文档同一节。
 *
 * **`index()`（19T 新增）**：路由 `/topic`（默认语言）与 `/{lang}/topic`。
 * 数据与 `GET /api/topics` 同源（同一个 `TopicPublicService::list()`），
 * 与 `show()` 的 `items`/`pagination`（关联内容合并结果）是完全不同的
 * 键值——`index()` 的 `items`/`pagination` 是"专题本身的列表"，两个方法
 * 各自独立赋值，不共用同一个请求，不存在撞名问题。筛选（`order`/`level`）
 * /分页参数与校验规则复用既有 `TopicPublicListValidate`，不新写一套
 * 查询，地址/页面缓存做法均同 `Actor::index()`（见该类文档）。
 * **验证码墙（照 v10 v11 验收返工，2026-09-25）**：v10 `mac_label_type()`
 * 分类/列表分发只在 actor/role/website 等落到 `show()` 的分支才挂
 * `check_show()`，`topic`/`live` 各自独立的 `index()` 方法源码里
 * **没有**调用 `check_show()`；这不是 v10 的疏漏，而是这两类"轻量列表"
 * 从未接入过验证码墙。19T 首版曾对五个列表页统一施加 `ContentListGateService`，
 * 验收返工按 v10 原样改回——`topic`/`live` 的 `index()` 不接验证码墙，
 * 不注入 `ContentListGateService`，不解析 `verify_token`；actor/role/
 * website 三个列表页与 `Type::show()` 的分类页内容列表分支照旧接。
 * **失效**：`topic` 没有 `type_id`（同 `show()` 既有注释），本页没有可
 * 挂靠的失效标签，纯依赖 `ttl_category`（出厂 3600 秒）兜底过期——已知
 * 限制，同 `PageCacheInvalidator` 类文档「批量端点不在本次接入范围」的
 * 既定处置。
 */
final class Topic extends BaseController
{
    private const DEFAULT_LIMIT = 20;

    /** @var array<int, string> */
    private const LIST_QUERY_KEYS = ['order', 'level', 'page', 'per_page', 'wd'];

    public function __construct(
        App $app,
        private readonly TopicPublicService $topicPublicService,
        private readonly ConfigService $configService,
        private readonly PageCacheService $pageCacheService,
        private readonly UrlRuleService $urlRuleService,
    ) {
        parent::__construct($app);
    }

    public function show(int $id, string $lang = ''): Response
    {
        $activeLang = $this->resolveLang($lang);

        $relatedPage  = max(1, (int) $this->request->get('page', 1));
        $relatedLimit = min(50, max(1, (int) $this->request->get('limit', self::DEFAULT_LIMIT)));

        // `topic` 没有 `type_id`（TopicPublicService 类注释），不登记
        // category 标签；本页不读取登录态，恒按游客身份缓存。关联内容分页
        // 用的 `page`/`limit` 是本页唯一的查询参数，必须进白名单，否则第 2
        // 页会命中第 1 页缓存的 key。真正的查库（`webDetail()`/`baseData()`
        // 内的 `translatedLangs()`）留在闭包里，只在缓存未命中时才执行，见
        // `PageCacheGate` 类文档「`$render` 必须包含整条数据查询链路」。
        return PageCacheGate::remember(
            $this->app,
            $this->pageCacheService,
            $activeLang,
            '/topic/' . $id,
            'detail',
            ['page', 'limit'],
            false,
            function () use ($id, $activeLang, $relatedPage, $relatedLimit): array {
                $result = $this->topicPublicService->webDetail($id, $activeLang, $relatedPage, $relatedLimit);
                if ($result === null) {
                    if (ThemeDesignPreviewStubs::active($this->request)) {
                        $result = ThemeDesignPreviewStubs::topicDetailPage($id);
                    } else {
                        abort(404);
                    }
                }

                /** @var array{topic: array<string, mixed>, related: array{items: array<int, array<string, mixed>>, pagination: array<string, mixed>}} $result */
                $rawAlias    = isset($result['topic']['en']) && is_string($result['topic']['en']) ? $result['topic']['en'] : null;
                $contentPath = $this->urlRuleService->build('topic', [
                    'id' => $id,
                    'en' => $this->urlRuleService->resolveAlias('topic', $id, $rawAlias),
                ]);
                $canonical = $activeLang === $this->topicPublicService->defaultLang()
                    ? $contentPath
                    : '/' . $activeLang . $contentPath;
                $data = $this->baseData($id, $activeLang, $canonical, $contentPath);
                $data = array_merge($data, [
                    'topic'      => $result['topic'],
                    'items'      => $result['related']['items'],
                    'pagination' => $result['related']['pagination'],
                ]);

                return [
                    'response' => ThemeRenderer::render($this->app, TypeTemplate::content($this->app, 'topic', $id, 'tpl', 0, null, 'detail'), $data, false, 'topic/detail'),
                    'tags'     => [PageCacheInvalidator::contentTag('topic', $id), PageCacheInvalidator::HOME_TAG],
                ];
            },
        );
    }

    public function index(string $lang = ''): Response
    {
        $activeLang = $this->resolveLang($lang);

        /** @var array<string, mixed> $rawQuery */
        $rawQuery = $this->request->get();

        try {
            $this->validate($rawQuery, TopicPublicListValidate::class);
        } catch (ValidateException) {
            throw new HttpException(422);
        }

        $defaultLang = $this->topicPublicService->defaultLang();
        $queryString = $this->buildListQueryString($rawQuery);
        $path        = $activeLang  === $defaultLang ? '/topic' : '/' . $activeLang . '/topic';
        $canonical   = $queryString === '' ? $path : $path . '?' . $queryString;

        return PageCacheGate::remember(
            $this->app,
            $this->pageCacheService,
            $activeLang,
            '/topic',
            'category',
            self::LIST_QUERY_KEYS,
            false,
            function () use ($rawQuery, $activeLang, $canonical, $defaultLang): array {
                try {
                    $result = $this->topicPublicService->list($rawQuery, $activeLang);
                } catch (ApiException $e) {
                    throw new HttpException($e->code()->httpStatus());
                }

                $data = [
                    'site' => [
                        'name'          => (string) $this->configService->get('site')['name'],
                        'default_lang'  => $defaultLang,
                        'enabled_langs' => (array) $this->configService->get('lang')['enabled'],
                    ],
                    'lang' => $activeLang,
                    'page' => [
                        'canonical'  => $canonical,
                        'alternates' => $this->buildListAlternates($rawQuery, $defaultLang),
                    ],
                    'trace_id'   => (string) $this->request->traceId,
                    'items'      => $result['items'],
                    'pagination' => [
                        'page'        => $result['page'],
                        'per_page'    => $result['per_page'],
                        'total'       => $result['total'],
                        'total_pages' => $result['per_page'] > 0 ? (int) ceil($result['total'] / $result['per_page']) : 0,
                    ],
                ];

                return [
                    'response' => ThemeRenderer::render($this->app, 'topic/index', $data),
                    'tags'     => [],
                ];
            },
        );
    }

    /**
     * @param array<string, mixed> $query
     */
    private function buildListQueryString(array $query): string
    {
        $filtered = [];
        foreach (self::LIST_QUERY_KEYS as $key) {
            if (array_key_exists($key, $query) && $query[$key] !== '' && $query[$key] !== null) {
                $filtered[$key] = $query[$key];
            }
        }
        ksort($filtered);

        return http_build_query($filtered);
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array<int, array{lang: string, href: string}>
     */
    private function buildListAlternates(array $query, string $defaultLang): array
    {
        $enabledLangs = (array) $this->configService->get('lang')['enabled'];
        $queryString  = $this->buildListQueryString($query);

        $alternates = [];
        foreach ($enabledLangs as $altLang) {
            $path         = $altLang === $defaultLang ? '/topic' : '/' . $altLang . '/topic';
            $alternates[] = ['lang' => $altLang, 'href' => $queryString === '' ? $path : $path . '?' . $queryString];
        }

        return $alternates;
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
     * @return array<string, mixed>
     */
    private function baseData(int $id, string $activeLang, string $canonical, string $contentPath): array
    {
        $enabledLangs = (array) $this->configService->get('lang')['enabled'];
        $defaultLang  = $this->topicPublicService->defaultLang();

        $translatedLangs = $this->topicPublicService->translatedLangs($id);

        $alternates = [];
        foreach ($translatedLangs as $altLang) {
            if (!in_array($altLang, $enabledLangs, true)) {
                continue;
            }
            $href         = $altLang === $defaultLang ? $contentPath : '/' . $altLang . $contentPath;
            $alternates[] = ['lang' => $altLang, 'href' => $href];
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
}
