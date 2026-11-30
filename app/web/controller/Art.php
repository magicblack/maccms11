<?php

declare(strict_types=1);

namespace app\web\controller;

use app\BaseController;
use app\common\service\ai\SeoAiService;
use app\common\service\ArtPublicService;
use app\common\service\ConfigService;
use app\common\service\pagebuilder\PbReadPopedom;
use app\common\service\PageCacheInvalidator;
use app\common\service\PageCacheService;
use app\common\service\TypeService;
use app\common\service\UrlRuleService;
use app\common\service\UserAuthService;
use app\common\util\ClientIdentity;
use app\common\util\PageCacheGate;
use app\common\util\ThemeDesignPreviewStubs;
use app\common\util\ThemeRenderer;
use app\common\util\TypeTemplate;
use app\web\controller\concern\AssertsPopedom;
use think\App;
use think\Response;

/**
 * 前台文章详情页/阅读页/频道首页（docs/contracts/theme-data.md「文章详情页」
 * 「文章阅读页」「小说频道首页」，阶段 3C + art-manga-channel-homes）。
 *
 * 路由 `/art/{id}`（默认语言，不带前缀）与 `/{lang}/art/{id}`，阅读页
 * `/art/{id}/{page}`、`/{lang}/art/{id}/{page}`；频道首页 `/art`、
 * `/{lang}/art`。规范 11.2：URL 是语言的唯一权威，未启用的语言前缀 404，
 * 不做静默回退。数据与 `GET /api/arts/{id}`、`GET /api/arts/{id}/pages/{page}`、
 * `GET /api/arts` 同源（同一个 `ArtPublicService`），主题模板未落地时由
 * `ThemeRenderer` 以 JSON 输出同一份数据。
 *
 * **`page.canonical`/`page.alternates` 改走 `UrlRuleService`（阶段 19
 * 「伪静态路由引擎」设计批次四验收返工第二轮，2026-09-25）**：详情页
 * （`show()`）的内容路径段改用 `UrlRuleService::build('art', …)` 按当前
 * `url_rule.art` 规则生成，不再硬编码 `'/art/' . $id`——理由与一致性回归
 * 见 `Vod` 控制器类文档同一节。
 *
 * **阅读页（`page()`）不接入，整页维持原生拼接**：`url_rule.art` 只描述
 * 详情页地址，没有"详情页 + 分页尾段"的独立页型；曾经尝试只把"详情页
 * 那一截"换成 `build('art', …)` 再拼 `/{page}`，但默认模板本身带 `.html`
 * 后缀，拼接结果是 `/art/123.html/2` 这种把分页段接在 `.html` 之后的
 * 畸形地址——真实生效的阅读页路由是原生 `art/:id/:page`，不认这种形状，
 * 等于生成一个指向死链的 canonical，比不接入更糟，已放弃这个"部分接入"
 * 方案，阅读页地址整体保持改动前的原生拼接（不含 `url_rule` 的任何环节）。
 *
 * **频道首页（`index()`）不接入 `UrlRuleService`**：无单一内容实体，
 * canonical 固定字面 `/art`（同搜索页口径）。
 */
final class Art extends BaseController
{
    use AssertsPopedom;
    private const CHANNEL_HOT_LIMIT    = 10;
    private const CHANNEL_LATEST_LIMIT = 20;
    /** lulu 主题：与 `novel-page__card-grid` 的 2/3/4/6 列整除。 */
    private const LULU_CHANNEL_HOT_LIMIT    = 12;
    private const LULU_CHANNEL_LATEST_LIMIT = 24;

    public function __construct(
        App $app,
        private readonly ArtPublicService $artPublicService,
        private readonly ConfigService $configService,
        private readonly UserAuthService $userAuthService,
        private readonly PageCacheService $pageCacheService,
        private readonly UrlRuleService $urlRuleService,
        private readonly TypeService $typeService,
        private readonly SeoAiService $seoAiService,
    ) {
        parent::__construct($app);
    }

    public function index(string $lang = ''): Response
    {
        $activeLang = $this->resolveLang($lang);
        $identity   = ClientIdentity::resolve($this->request, $this->userAuthService);

        $tid = max(0, (int) $this->request->get('tid', 0));
        $sub = max(0, (int) $this->request->get('sub', 0));
        $by  = trim((string) $this->request->get('by', ''));
        if (!in_array($by, ['level', 'time', 'hits', 'score'], true)) {
            $by = '';
        }
        $page = max(1, (int) $this->request->get('page', 1));

        $novelFilter = [
            'tid'  => $tid,
            'sub'  => $sub,
            'by'   => $by,
            'page' => $page,
        ];

        return PageCacheGate::remember(
            $this->app,
            $this->pageCacheService,
            $activeLang,
            '/art',
            'category',
            ['tid', 'sub', 'by', 'page'],
            ClientIdentity::parseUserId($identity) !== 0,
            function () use ($activeLang, $identity, $novelFilter): array {
                $defaultLang  = (string) $this->configService->get('lang')['default'];
                $enabledLangs = (array) $this->configService->get('lang')['enabled'];
                $contentPath  = '/art';
                $canonical    = $activeLang === $defaultLang ? $contentPath : '/' . $activeLang . $contentPath;
                $pack         = is_string($this->request->activeTemplatePack ?? null)
                    ? (string) $this->request->activeTemplatePack
                    : '';
                $isLulu      = $pack === 'lulu';
                $hotLimit    = $isLulu ? self::LULU_CHANNEL_HOT_LIMIT : self::CHANNEL_HOT_LIMIT;
                $latestLimit = $isLulu ? self::LULU_CHANNEL_LATEST_LIMIT : self::CHANNEL_LATEST_LIMIT;

                $hot = $this->artPublicService->list(
                    ['per_page' => $hotLimit, 'order' => 'hits_week'],
                    $activeLang,
                    $identity,
                );
                $latest = $this->artPublicService->list(
                    ['per_page' => $latestLimit, 'order' => 'time'],
                    $activeLang,
                    $identity,
                );

                $alternates = [];
                foreach ($enabledLangs as $altLang) {
                    $alternates[] = [
                        'lang' => $altLang,
                        'href' => $altLang === $defaultLang ? $contentPath : '/' . $altLang . $contentPath,
                    ];
                }

                $data = [
                    'site' => [
                        'name'          => (string) $this->configService->get('site')['name'],
                        'default_lang'  => $defaultLang,
                        'enabled_langs' => $enabledLangs,
                    ],
                    'lang'         => $activeLang,
                    'page'         => ['canonical' => $canonical, 'alternates' => $alternates],
                    'trace_id'     => (string) $this->request->traceId,
                    'module'       => 'art',
                    'hot_items'    => $hot['items'],
                    'latest_items' => $latest['items'],
                    'type_root'    => $this->firstTypeRoot(2, $activeLang),
                    'type_items'   => $this->channelTypeItems(2, $activeLang, $identity, $isLulu),
                    'novel_filter' => $novelFilter,
                ];

                return [
                    'response' => ThemeRenderer::render($this->app, 'art/index', $data),
                    'tags'     => [PageCacheInvalidator::HOME_TAG],
                ];
            },
        );
    }

    public function show(int $id, string $lang = ''): Response
    {
        $activeLang = $this->resolveLang($lang);

        // 身份必须在这里解析（决定缓存 key/是否可写），真正的查库
        // （`webArtPage()`/`baseData()` 内的 `translatedLangs()`）留在闭包里，
        // 只在缓存未命中时才执行，见 `PageCacheGate` 类文档「`$render` 必须
        // 包含整条数据查询链路」。
        $identity = ClientIdentity::resolve($this->request, $this->userAuthService);

        return PageCacheGate::remember(
            $this->app,
            $this->pageCacheService,
            $activeLang,
            '/art/' . $id,
            'detail',
            [],
            ClientIdentity::parseUserId($identity) !== 0,
            function () use ($id, $activeLang, $identity): array {
                $page = $this->artPublicService->webArtPage($id, $activeLang, $identity);
                if ($page === null) {
                    if (ThemeDesignPreviewStubs::active($this->request)) {
                        $page = ThemeDesignPreviewStubs::artPage($id);
                    } else {
                        abort(404);
                    }
                }

                /** @var array{art: array<string, mixed>, type: array<string, mixed>} $page */
                // ：v10 详情页（`view=2`）不查会员组，片段 `ajax_detail`（`view=0`）查列 2。
                if ($this->request->ajaxTemplate !== null) {
                    $this->assertPopedom($identity, (int) $page['type']['id'], 'detail');
                }
                $rawAlias    = isset($page['art']['en']) && is_string($page['art']['en']) ? $page['art']['en'] : null;
                $contentPath = $this->urlRuleService->build('art', [
                    'id' => $id,
                    'en' => $this->urlRuleService->resolveAlias('art', $id, $rawAlias),
                ]);
                $canonical = $activeLang === $this->artPublicService->defaultLang()
                    ? $contentPath
                    : '/' . $activeLang . $contentPath;
                $data = $this->baseData($id, $activeLang, $canonical, null, $contentPath);
                $data = array_merge($data, ['art' => $page['art'], 'type' => $page['type'], 'seo_ai' => $this->seoAiEnabled() ? $this->seoAiService->find(2, $id, $activeLang) : null]);
                // ：同分类上一篇 / 下一篇（v10 `art_prev` / `art_next`）
                $data['art_prevnext'] = $this->artPublicService->prevNext($id, (int) $page['type']['id'], $activeLang);

                // ：详情密码未验证时渲染 `art/detail_pwd`（v10 `Art::detail()`）；设了密码的详情页是否可见取决于
                // 访问者身份，不进页面缓存。
                $password = $this->artPublicService->detailPassword($id, $activeLang, $identity);
                if ($password !== null && $password['pending']) {
                    $response = ThemeRenderer::render($this->app, 'art/detail_pwd', $data + ['password' => ['url' => $password['url'], 'text' => $password['text']]]);
                } else {
                    $response = ThemeRenderer::render($this->app, TypeTemplate::content($this->app, 'art', $id, 'tpl', (int) $page['type']['id'], 'tpl_detail', 'detail'), $data, false, 'art/detail');
                }

                return [
                    'response'  => $response,
                    'cacheable' => $password === null,
                    'tags'      => [
                        PageCacheInvalidator::contentTag('art', $id),
                        PageCacheInvalidator::categoryTag('art', (int) $page['type']['id']),
                        PageCacheInvalidator::HOME_TAG,
                    ],
                ];
            },
        );
    }

    private function seoAiEnabled(): bool
    {
        return (bool) (($this->configService->get('ai_seo')['template_inject'] ?? false));
    }

    public function page(int $id, int $page, string $lang = ''): Response
    {
        $activeLang = $this->resolveLang($lang);

        $identity = ClientIdentity::resolve($this->request, $this->userAuthService);

        return PageCacheGate::remember(
            $this->app,
            $this->pageCacheService,
            $activeLang,
            '/art/' . $id . '/' . $page,
            'detail',
            [],
            ClientIdentity::parseUserId($identity) !== 0,
            function () use ($id, $page, $activeLang, $identity): array {
                $pageResult = $this->artPublicService->webArtReadPage($id, $page, $activeLang, $identity);
                if ($pageResult === null) {
                    if (ThemeDesignPreviewStubs::active($this->request)) {
                        $stub       = ThemeDesignPreviewStubs::artReadPage($id, $page);
                        $pageResult = [
                            'art'  => $stub['art'],
                            'type' => $stub['type'],
                            'page' => $stub['read_page'],
                        ];
                    } else {
                        abort(404);
                    }
                }

                /** @var array{art: array<string, mixed>, type: array<string, mixed>, page: array<string, mixed>} $pageResult */
                // 阅读页地址整体不接入 UrlRuleService（不是只有"尾段"例外）：
                // `url_rule.art` 只描述详情页地址，没有"详情页 + 分页尾段"
                // 的独立页型，把 build('art', …) 的结果和 `/{page}` 直接拼接
                // 会产生形如 `/art/123.html/2` 这种把分页段接在 `.html`
                // 后缀之后的畸形地址——真实生效的阅读页路由是原生
                // `art/:id/:page`，不认这种形状，等于生成一个指向死链的
                // canonical，比不接入更糟。因此阅读页维持改动前的原生拼接，
                // 不做"只换详情页那一截"的部分接入（见类文档）。
                $contentPath = '/art/' . $id . '/' . $page;
                $canonical   = $activeLang === $this->artPublicService->defaultLang()
                    ? $contentPath
                    : '/' . $activeLang . $contentPath;

                // 注意：这里的页面变量叫 `read_page`，不是 `page`——`page` 这个键
                // 已被公共变量占用（`docs/contracts/theme-data.md` 「公共变量」
                // 一节的 `page.canonical`/`page.alternates`），本页专属的单页
                // 正文数据（形状同 `GET /api/arts/{id}/pages/{page}` 响应）改用
                // `read_page` 承载，避免两者互相覆盖（阶段 3C 计划正文写的变量名
                // 「page」是对 API 数据形状的简称，不是字面上的模板变量名，已在
                // 计划「实施修订（3C）」小节记录这处偏差）。
                $data = $this->baseData($id, $activeLang, $canonical, $page, $contentPath);
                $data = array_merge($data, [
                    'art'       => $pageResult['art'],
                    'type'      => $pageResult['type'],
                    'read_page' => $pageResult['page'],
                    'param'     => ['id' => $id, 'page' => $page],
                    // ：阅读页没有播放器变量，ThemeRenderer::hydratePbPlayVars() 会给不出
                    // `popedom`，模板 `code|default(1)` 兜底成「可读」→ 付费正文明文输出。这里显式补。
                    // 按页计价时用当前页的 `read_page.restricted`（整篇 `access_restricted` 在还有页没买时恒 true）。
                    'popedom' => PbReadPopedom::fromContent(
                        $pageResult['art'],
                        ($pageResult['page']['restricted'] ?? null) === true,
                    ),
                ]);

                return [
                    'response' => ThemeRenderer::render($this->app, 'art/read', $data),
                    'tags'     => [
                        PageCacheInvalidator::contentTag('art', $id),
                        PageCacheInvalidator::categoryTag('art', (int) $pageResult['type']['id']),
                        PageCacheInvalidator::HOME_TAG,
                    ],
                ];
            },
        );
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
    private function baseData(int $id, string $activeLang, string $canonical, ?int $page, string $contentPath): array
    {
        $enabledLangs = (array) $this->configService->get('lang')['enabled'];
        $defaultLang  = $this->artPublicService->defaultLang();

        $translatedLangs = $page === null
            ? $this->artPublicService->translatedLangs($id)
            : array_values(array_filter(
                $this->artPublicService->translatedLangs($id),
                fn (string $altLang): bool => $altLang === $defaultLang || $this->artPublicService->pageExistsInLang($id, $page, $altLang),
            ));

        $alternates = [];
        foreach ($translatedLangs as $altLang) {
            if (!in_array($altLang, $enabledLangs, true)) {
                continue;
            }
            $href = $altLang === $defaultLang ? $contentPath : '/' . $altLang . $contentPath;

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

    /**
     * @return array{id: int, en: string, name: string}|null
     */
    private function firstTypeRoot(int $mid, string $lang): ?array
    {
        $tree = $this->typeService->publicTree($mid, $lang);
        if ($tree === []) {
            return null;
        }
        $top = $tree[0];
        if (!isset($top['id'])) {
            return null;
        }

        return [
            'id'   => (int) $top['id'],
            'en'   => isset($top['en'])   && is_string($top['en']) ? $top['en'] : '',
            'name' => isset($top['name']) && is_string($top['name']) ? $top['name'] : '',
        ];
    }

    /**
     * 频道页分类 chip：优先子分类，否则顶级；最多 16 项。
     * `$withItems=true`（仅 lulu）时每类挂 12 条最新作品。
     *
     * @return list<array<string, mixed>>
     */
    private function channelTypeItems(int $mid, string $lang, string $identity, bool $withItems = false): array
    {
        $tree  = $this->typeService->publicTree($mid, $lang);
        $items = [];

        foreach ($tree as $top) {
            $children = $top['children'] ?? [];
            if (is_array($children) && $children !== []) {
                foreach ($children as $child) {
                    if (!is_array($child)) {
                        continue;
                    }
                    $en = isset($child['en']) && is_string($child['en']) ? $child['en'] : '';
                    if ($en === '') {
                        continue;
                    }
                    $typeId = (int) ($child['id'] ?? 0);
                    $row    = [
                        'id'   => $typeId,
                        'en'   => $en,
                        'name' => isset($child['name']) && is_string($child['name']) ? $child['name'] : '',
                    ];
                    if ($withItems) {
                        $listed = $this->artPublicService->list(
                            ['per_page' => 12, 'order' => 'time', 'type_id' => $typeId],
                            $lang,
                            $identity,
                        );
                        $row['items'] = $listed['items'];
                    }
                    $items[] = $row;
                }

                continue;
            }

            $en = isset($top['en']) && is_string($top['en']) ? $top['en'] : '';
            if ($en === '') {
                continue;
            }
            $typeId = (int) ($top['id'] ?? 0);
            $row    = [
                'id'   => $typeId,
                'en'   => $en,
                'name' => isset($top['name']) && is_string($top['name']) ? $top['name'] : '',
            ];
            if ($withItems) {
                $listed = $this->artPublicService->list(
                    ['per_page' => 12, 'order' => 'time', 'type_id' => $typeId],
                    $lang,
                    $identity,
                );
                $row['items'] = $listed['items'];
            }
            $items[] = $row;
        }

        return array_slice($items, 0, 16);
    }
}
