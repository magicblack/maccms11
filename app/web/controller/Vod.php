<?php

declare(strict_types=1);

namespace app\web\controller;

use app\BaseController;
use app\common\exception\ApiException;
use app\common\service\ai\SeoAiService;
use app\common\service\ConfigService;
use app\common\service\CopyrightNoticeService;
use app\common\service\PageCacheInvalidator;
use app\common\service\PageCacheService;
use app\common\service\plugin\kanjutheme\KanjuThemeConfig;
use app\common\service\SearchService;
use app\common\service\TypeService;
use app\common\service\UrlRuleService;
use app\common\service\UserAuthService;
use app\common\service\VodPublicService;
use app\common\util\CatalogListPerPage;
use app\common\util\ClientIdentity;
use app\common\util\ContentListOrder;
use app\common\util\ContentListQuery;
use app\common\util\PageCacheGate;
use app\common\util\PagedCanonical;
use app\common\util\StatusPageText;
use app\common\util\ThemeDesignPreviewStubs;
use app\common\util\ThemeRenderer;
use app\common\util\TypeTemplate;
use app\common\validate\VodPublicListValidate;
use app\web\controller\concern\AssertsPopedom;
use think\App;
use think\exception\HttpException;
use think\exception\ValidateException;
use think\Response;

/**
 * 前台影片详情页（docs/contracts/theme-data.md「影片详情页」，阶段 2D「前台
 * 接口与计数」计划 2D2 节）。
 *
 * 路由 `/vod/{id}`（默认语言，不带前缀）与 `/{lang}/vod/{id}`。规范 11.2：
 * URL 是语言的唯一权威，未启用的语言前缀 404，不做静默回退。数据与
 * `GET /api/vods/{id}` 同源（同一个 `VodPublicService::webVodPage()`），
 * 主题模板未落地时由 `ThemeRenderer` 以 JSON 输出同一份数据。
 *
 * **`page.canonical`/`page.alternates` 改走 `UrlRuleService`（阶段 19
 * 「伪静态路由引擎」设计批次四验收返工第二轮，2026-09-25）**：内容路径段
 * 不再硬编码 `'/vod/' . $id`，改用 `UrlRuleService::build('vod', …)` 按
 * **当前** `url_rule.vod` 规则生成——`theme/default/_layout.twig` 直接把
 * 这里的 `page.canonical` 输出成页面 `<link rel="canonical">`，是搜索引擎
 * 真正读到的规范地址；这份路径与 sitemap、批量 SEO 推送、
 * `GET /api/seo/meta` 的 `canonical`、`UrlRuleDispatch` 的旧链接 301 目标
 * 读同一份 `url_rule` 配置、走同一套 `resolveAlias()`，对同一条内容给出
 * 同一个地址（第五处对拍，见
 * `tests/Feature/Seo/UrlRuleAddressConsistencyHttpTest.php`）。语言前缀
 * 包装（`/{lang}` 前缀）逻辑不变，只是内层路径从字面量换成规则生成结果。
 */
final class Vod extends BaseController
{
    use AssertsPopedom;
    /** 每个分类分组取几条（同原版 `module/last_vod_grouped.html:1` 的 12）。 */
    private const LAST_SECTION_NUM = 12;

    /**
     * `/vod` 参与缓存 key 的查询参数白名单（与分类页 `Type::CONTENT_LIST_QUERY_KEYS` 同口径）。
     *
     * @var array<int, string>
     */
    private const CONTENT_LIST_QUERY_KEYS = [
        'area', 'vod_lang', 'year', 'state', 'version', 'letter', 'class', 'tag',
        'author', 'is_vip', 'age_rating', 'level', 'order', 'page', 'per_page',
        'actor', 'director', 'wd', 'sort',
        // 
        'ids', 'tid', 'isend', 'name',
    ];

    public function __construct(
        App $app,
        private readonly VodPublicService $vodPublicService,
        private readonly ConfigService $configService,
        private readonly UserAuthService $userAuthService,
        private readonly PageCacheService $pageCacheService,
        private readonly UrlRuleService $urlRuleService,
        private readonly TypeService $typeService,
        private readonly SeoAiService $seoAiService,
        private readonly SearchService $searchService,
        private readonly CopyrightNoticeService $copyrightNoticeService,
    ) {
        parent::__construct($app);
    }

    /**
     * 视频频道首页 / 全站影片筛选列表（`/vod`、`/{lang}/vod`，契约见
     * docs/contracts/theme-data.md「视频频道首页」）。
     *
     * 形态与分类页 `/type/:en` 对齐：同一套 `mac-catalog-show` 筛选面板
     * （分类 / 地区 / 年份 / 字母 / 排序）+ 结果网格 + 分页；区别只在于
     * **不限定具体分类**——`type_id` 不参与查询，筛选作用在全站影片上。
     *
     * 取数与 `GET /api/vods` 同源（`VodPublicService::list()`），该方法本身支持
     * `area`/`year`/`letter`/`class`/`tag`/`level`/`order`/`page`/`per_page`；
     * `type_id` 显式传 0 会被判非法查询，这里直接剔除。
     *
     * 无任何筛选参数时额外取一组周热度数据渲染「热门推荐」区块；带筛选时不再取
     * （筛选结果里再叠一个「热门」没有语义，也省一次查询）。
     *
     * `page.canonical` 固定字面 `/vod`（或 `/{lang}/vod`），**不接入
     * `UrlRuleService`**——本页没有单一内容实体，同搜索页口径。缓存 key 带上
     * 筛选参数白名单，筛选/分页各自独立成条目。
     */
    public function index(string $lang = ''): Response
    {
        $activeLang = $this->resolveLang($lang);
        $identity   = ClientIdentity::resolve($this->request, $this->userAuthService);

        /** @var array<string, mixed> $rawQuery */
        $rawQuery = ContentListQuery::normalizeV10ListParams(
            CatalogListPerPage::ensureInQuery($this->request, $this->request->get()),
        );
        unset($rawQuery['type_id']);

        // 对未知查询参数宽容：统计参数、调试缓存穿透参数等直接忽略，不参与
        // 校验（否则一条 `?nc=123` 就 422 打不开页面）。缓存 key 本来就只取
        // 白名单，不受影响。
        $rawQuery = array_intersect_key($rawQuery, array_flip(self::CONTENT_LIST_QUERY_KEYS));

        return PageCacheGate::remember(
            $this->app,
            $this->pageCacheService,
            $activeLang,
            '/vod',
            'category',
            self::CONTENT_LIST_QUERY_KEYS,
            ClientIdentity::parseUserId($identity) !== 0,
            function () use ($activeLang, $identity, $rawQuery): array {
                $defaultLang  = (string) $this->configService->get('lang')['default'];
                $enabledLangs = (array) $this->configService->get('lang')['enabled'];
                $contentPath  = '/vod';
                // ：频道页分页，第 2 页及以后 canonical / alternates 指向当前页码
                $listPage  = $rawQuery['page'] ?? 1;
                $canonical = PagedCanonical::of($activeLang === $defaultLang ? $contentPath : '/' . $activeLang . $contentPath, $listPage);

                try {
                    $this->validate(ContentListOrder::forVodPageValidate($rawQuery), VodPublicListValidate::class);
                } catch (ValidateException) {
                    throw new HttpException(422);
                }

                try {
                    $content = $this->vodPublicService->list($rawQuery, $activeLang, $identity);
                } catch (ApiException $e) {
                    throw new HttpException($e->code()->httpStatus());
                }

                $alternates = [];
                foreach ($enabledLangs as $altLang) {
                    $alternates[] = [
                        'lang' => $altLang,
                        'href' => PagedCanonical::of($altLang === $defaultLang ? $contentPath : '/' . $altLang . $contentPath, $listPage),
                    ];
                }

                $data = [
                    'site' => [
                        'name'          => (string) $this->configService->get('site')['name'],
                        'default_lang'  => $defaultLang,
                        'enabled_langs' => $enabledLangs,
                    ],
                    'lang'     => $activeLang,
                    'page'     => ['canonical' => $canonical, 'alternates' => $alternates],
                    'trace_id' => (string) $this->request->traceId,
                    'module'   => 'vod',
                    // 频道页没有真实分类行：`type` 只供筛选组件与模板做
                    // mid/id/pid 判断，链接基址由 `channel_base` 提供。
                    'type'         => $this->channelTypeRow($activeLang),
                    'children'     => $this->channelTypeChildren($activeLang),
                    'parent'       => null,
                    'channel_base' => $contentPath,
                    'items'        => $content['items'],
                    'pagination'   => [
                        'page'        => $content['page'],
                        'per_page'    => $content['per_page'],
                        'total'       => $content['total'],
                        'total_pages' => $content['per_page'] > 0 ? (int) ceil($content['total'] / $content['per_page']) : 0,
                    ],
                    // 频道页标签墙：与首页同源（配置词 + 日志词， / #255）
                    'hot_words' => $this->searchService->tagwallHotWords(),
                ];

                try {
                    $data['k_cfg'] = app(KanjuThemeConfig::class)->bag();
                } catch (\Throwable $e) {
                    $data['k_cfg'] = ['apk' => ['android' => '', 'ios' => '', 'tv' => ''], 'ads' => []];
                }

                return [
                    'response' => ThemeRenderer::render($this->app, 'vod/index', $data),
                    'tags'     => [PageCacheInvalidator::HOME_TAG],
                ];
            },
        );
    }

    /**
     * 版权提示页（`/vod/copyright/{id}`，v10 `Vod::copyright()`）：不看 `copyright_status`、不看影片是否版权片，
     * 对存在的影片一律渲染提示页。
     */
    public function copyright(int $id, string $lang = ''): Response
    {
        $enabledLangs = (array) $this->configService->get('lang')['enabled'];
        $defaultLang  = (string) $this->configService->get('lang')['default'];

        if ($lang !== '' && !in_array($lang, $enabledLangs, true)) {
            abort(404);
        }

        $activeLang = $lang === '' ? $defaultLang : $lang;
        $identity   = ClientIdentity::resolve($this->request, $this->userAuthService);
        $page       = $this->vodPublicService->webVodPage($id, $activeLang, $identity);
        if ($page === null) {
            abort(404);
        }

        /** @var array{vod: array<string, mixed>, type: array<string, mixed>} $page */
        // ：v10 `copyright()` 走 `label_vod_detail()`，列 2 详情权限。
        $this->assertPopedom($identity, (int) $page['type']['id'], 'detail');

        return ThemeRenderer::render($this->app, 'vod/copyright', [
            'site' => [
                'name'          => (string) $this->configService->get('site')['name'],
                'default_lang'  => $defaultLang,
                'enabled_langs' => $enabledLangs,
            ],
            'lang'      => $activeLang,
            'page'      => ['canonical' => '/vod/' . $id, 'alternates' => []],
            'trace_id'  => (string) $this->request->traceId,
            'vod'       => $page['vod'],
            'type'      => $page['type'],
            'copyright' => $this->copyrightNoticeService->payload($page['vod']),
        ]);
    }

    public function show(int $id, string $lang = ''): Response
    {
        $enabledLangs = (array) $this->configService->get('lang')['enabled'];
        $defaultLang  = (string) $this->configService->get('lang')['default'];

        if ($lang !== '' && !in_array($lang, $enabledLangs, true)) {
            abort(404);
        }

        $activeLang = $lang === '' ? $defaultLang : $lang;

        // 身份必须在这里解析：`authenticated` 决定缓存 key 与是否可写，早于
        // "是否命中缓存"的判断，无法延后。真正的内容查询
        // （`webVodPage()`/`translatedLangs()`）留在闭包里，只在缓存未命中时
        // 才执行，见 `PageCacheGate` 类文档「`$render` 必须包含整条数据查询
        // 链路」。
        $identity = ClientIdentity::resolve($this->request, $this->userAuthService);

        // ：会员组详情权限必须在读页面缓存之前判定（v10 `check_user_popedom()` 早于 `load_page_cache()`）——
        // 只在闭包里判定时，登录会员共用缓存（`disable_for_authenticated=false`）会让无权的会员组命中有权会员写下的缓存。
        // 分类 id 只读详情缓存（`webTypeId()`），缓存命中路径不为此查库；影片不存在时交给闭包 404。闭包内的同一判定保留
        // （未命中时 `webVodPage()` 的分类与此一致，多判一次无副作用）。
        $typeId = $this->vodPublicService->webTypeId($id, $activeLang);
        if ($typeId !== null) {
            $this->assertPopedom($identity, $typeId, 'detail');
        }

        return PageCacheGate::remember(
            $this->app,
            $this->pageCacheService,
            $activeLang,
            '/vod/' . $id,
            'detail',
            [],
            ClientIdentity::parseUserId($identity) !== 0,
            function () use ($id, $activeLang, $defaultLang, $enabledLangs, $identity): array {
                $page = $this->vodPublicService->webVodPage($id, $activeLang, $identity);
                if ($page === null) {
                    if (ThemeDesignPreviewStubs::active($this->request)) {
                        $page = ThemeDesignPreviewStubs::vodPage($id);
                    } else {
                        abort(404);
                    }
                }

                /** @var array{vod: array<string, mixed>, type: array<string, mixed>} $page */
                // ：v10 `label_vod_detail()` 列 2 详情权限（详情页与片段）。
                $this->assertPopedom($identity, (int) $page['type']['id'], 'detail');
                $rawAlias    = isset($page['vod']['en']) && is_string($page['vod']['en']) ? $page['vod']['en'] : null;
                $contentPath = $this->urlRuleService->build('vod', [
                    'id' => $id,
                    'en' => $this->urlRuleService->resolveAlias('vod', $id, $rawAlias),
                ]);

                $translatedLangs = $this->vodPublicService->translatedLangs($id);
                $alternates      = [];
                foreach ($translatedLangs as $altLang) {
                    $alternates[] = [
                        'lang' => $altLang,
                        'href' => $altLang === $defaultLang ? $contentPath : '/' . $altLang . $contentPath,
                    ];
                }

                $canonical = $activeLang === $defaultLang ? $contentPath : '/' . $activeLang . $contentPath;

                $data = [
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
                    'vod'      => $page['vod'],
                    'type'     => $page['type'],
                    'seo_ai'   => $this->seoAiEnabled() ? $this->seoAiService->find(1, $id, $activeLang) : null,
                    // ：标签墙热词栏（v10 `widget/vod_tagwall.html` 的 `data-hot`），与首页/频道页同源
                    'hot_words' => $this->searchService->tagwallHotWords(),
                ];

                // lulu 详情：同分类相关推荐 + 相邻视频（仅 activeTemplatePack=lulu）
                $pack = is_string($this->request->activeTemplatePack ?? null)
                    ? (string) $this->request->activeTemplatePack
                    : '';
                if ($pack === 'lulu') {
                    $detailTypeId    = (int) ($page['type']['id'] ?? $page['vod']['type_id'] ?? 0);
                    $data['related'] = $this->vodPublicService->detailRelatedItems($id, $detailTypeId, $activeLang, $identity);
                    $prevVod         = $this->vodPublicService->detailAdjacentVod($id, $detailTypeId, 'prev');
                    if ($prevVod !== null) {
                        $data['prev_vod'] = $prevVod;
                    }
                    $nextVod = $this->vodPublicService->detailAdjacentVod($id, $detailTypeId, 'next');
                    if ($nextVod !== null) {
                        $data['next_vod'] = $nextVod;
                    }
                }

                // kanju：详情广告位读插件配置（空则 placeholder）
                try {
                    $data['k_cfg'] = app(KanjuThemeConfig::class)->bag();
                } catch (\Throwable $e) {
                    $data['k_cfg'] = ['apk' => ['android' => '', 'ios' => '', 'tv' => ''], 'ads' => []];
                }

                // 版权提示页优先于自定义模板；未命中版权限制时影片自身 tpl → 分类 tpl_detail → 默认。
                // ：详情密码未验证时渲染 `vod/detail_pwd`（v10 `Vod::detail()`，排在版权页之后）；设了密码的详情页
                // 是否可见取决于访问者身份，不进页面缓存。
                $password = $this->vodPublicService->detailPassword($id, $activeLang, $identity);
                if ($this->copyrightNoticeService->shouldShow($page['vod'], CopyrightNoticeService::PHASE_DETAIL)) {
                    $template          = 'vod/copyright';
                    $data['copyright'] = $this->copyrightNoticeService->payload($page['vod']);
                } elseif ($password !== null && $password['pending']) {
                    $template         = 'vod/detail_pwd';
                    $data['password'] = ['url' => $password['url'], 'text' => $password['text']];
                } else {
                    $template = TypeTemplate::content($this->app, 'vod', $id, 'tpl', (int) $page['type']['id'], 'tpl_detail', 'detail');
                }

                return [
                    'response'  => ThemeRenderer::render($this->app, $template, $data, false, in_array($template, ['vod/copyright', 'vod/detail_pwd'], true) ? null : 'vod/detail'),
                    'cacheable' => $password === null,
                    'tags'      => [
                        PageCacheInvalidator::contentTag('vod', $id),
                        PageCacheInvalidator::categoryTag('vod', (int) $page['type']['id']),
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

    /**
     * 全站「最近更新」页（`/vod/last`）。
     *
     * **原版对应物**：`application/index/controller/Vod.php::last_vod()`（地址
     * `/vod/last_vod`）配 `template/default/html/vod/last_vod.html` + 分组模块
     * `html/module/last_vod_grouped.html`。原版控制器只塞一个 `type_name`
     * 供标题用，分组与条目全在模板里现查（`{maccms:type ids="parent" mid="1"}`
     * 逐个分类 `{maccms:vod num="12" by="time" order="desc"}`）。v11 的 Twig
     * 不能查库，所以按 `Label::rank()` 既有的 SSR 口径把同一套数据在控制器里
     * 取齐：分类取 `TypeService::publicTree(1, $lang)`（= 原版的
     * `pid=0 + mid=1 + status=1`，按 `sort` 升序），条目取
     * `TypeService::contentList()`（内部仍是 `VodPublicService::list()`），
     * 模板只负责把结果铺进原版那套容器（`.member-wrap.last-bg` /
     * `.container.last-vod-page` / `.pannel.last-vod-pannel` /
     * `.mac-vod-type-group` / `ul.last-vod-grid`），`vod-type.css` +
     * `last-vod.css` 照旧生效。
     *
     * **排序**：原版的 `by="time"` 是更新时间，v11 的 `order=time` 映射
     * `updated_at`（见 `VodPublicService::ORDER_COLUMNS`），语义一致。
     *
     * **缓存**：页面无查询参数（分组是固定的分类维度，不分页），
     * `allowedQueryKeys` 为空数组；每条分组挂 `categoryTag('vod', $typeId)`，
     * 分类下的内容变更时既有的失效调用会覆盖到本页。
     */
    public function last(string $lang = ''): Response
    {
        $enabledLangs = $this->typeService->allowedLangs();
        $defaultLang  = $this->typeService->defaultLang();

        if ($lang !== '' && !in_array($lang, $enabledLangs, true)) {
            abort(404);
        }

        $activeLang = $lang === '' ? $defaultLang : $lang;

        // 会员组权限可能按 `type_id` 限制可见内容，身份必须在缓存判断之前解析
        // （同 `show()`、`Label::rank()` 的既有写法）。
        $identity = ClientIdentity::resolve($this->request, $this->userAuthService);

        $path       = $activeLang === $defaultLang ? '/vod/last' : '/' . $activeLang . '/vod/last';
        $alternates = [];
        foreach ($enabledLangs as $altLang) {
            $alternates[] = [
                'lang' => $altLang,
                'href' => $altLang === $defaultLang ? $path : '/' . $altLang . $path,
            ];
        }

        return PageCacheGate::remember(
            $this->app,
            $this->pageCacheService,
            $activeLang,
            '/vod/last',
            'category',
            [],
            ClientIdentity::parseUserId($identity) !== 0,
            function () use ($activeLang, $defaultLang, $enabledLangs, $identity, $path, $alternates): array {
                $types             = [];
                $lastCategoryNames = [];
                foreach ($this->typeService->publicTree(1, $activeLang) as $row) {
                    // ：访客没有列表权限的分类不出这一组，不让它把整页变成 403。
                    if (!$this->vodPublicService->canListType((int) $row['id'], $identity)) {
                        continue;
                    }
                    foreach ($row['children'] ?? [] as $child) {
                        $lastCategoryNames[(int) $child['id']] = (string) $child['name'];
                    }
                    $types[] = [
                        'id'   => (int) $row['id'],
                        'name' => (string) $row['name'],
                        'en'   => (string) $row['en'],
                    ];
                }
                $isAllSiteFallback = $types === [];
                if ($isAllSiteFallback) {
                    // ：全站兜底行的名称按页面语言取
                    $types[] = ['id' => 0, 'name' => StatusPageText::inLang($this->app->lang, $activeLang, static fn (): string => (string) lang('web.all_site')), 'en' => ''];
                }

                $groups = [];
                $tags   = [];
                foreach ($types as $type) {
                    try {
                        $content = $type['id'] > 0
                            ? $this->typeService->contentList(
                                $type['id'],
                                1,
                                ['order' => 'time', 'page' => 1, 'per_page' => self::LAST_SECTION_NUM],
                                $activeLang,
                                $identity,
                            )
                            // 全站兜底不能带 `type_id`（显式传 0 会被判非法查询）。
                            : $this->vodPublicService->list(
                                ['order' => 'time', 'page' => 1, 'per_page' => self::LAST_SECTION_NUM],
                                $activeLang,
                                $identity,
                            );
                    } catch (ApiException $e) {
                        throw new HttpException($e->code()->httpStatus());
                    }

                    $groups[] = [
                        'type'  => $type,
                        'items' => $this->vodPublicService->appendCardPaytagFields($content['items'] ?? []),
                    ];

                    foreach ($content['items'] ?? [] as $item) {
                        $itemTypeId = (int) ($item['type_id'] ?? 0);
                        if (isset($lastCategoryNames[$itemTypeId])) {
                            $tags[] = PageCacheInvalidator::typeTag($itemTypeId);
                        }
                    }

                    if ($type['id'] > 0) {
                        $tags[] = PageCacheInvalidator::categoryTag('vod', $type['id']);
                    }
                }

                $data = [
                    'site' => [
                        'name'          => (string) $this->configService->get('site')['name'],
                        'default_lang'  => $defaultLang,
                        'enabled_langs' => $enabledLangs,
                    ],
                    'lang' => $activeLang,
                    'page' => [
                        'canonical'  => $path,
                        'alternates' => $alternates,
                    ],
                    'trace_id'            => (string) $this->request->traceId,
                    'last_groups'         => $groups,
                    'last_category_names' => $lastCategoryNames,
                    'last_section_num'    => self::LAST_SECTION_NUM,
                    'last_all_site'       => $isAllSiteFallback,
                ];

                return [
                    'response' => ThemeRenderer::render($this->app, 'vod/last', $data),
                    'tags'     => array_values(array_unique($tags)),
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
     * 频道页的「虚拟分类行」：只供筛选组件与模板做 mid/id/pid 判断，
     * 不指向任何真实分类（链接一律走 `channel_base`）。
     *
     * @return array<string, mixed>
     */
    private function channelTypeRow(string $activeLang): array
    {
        // ：模板原样输出 name，按页面语言取文案（带语言前缀的页面进程语言仍是默认语言）
        return [
            'id'        => 0,
            'pid'       => 0,
            'mid'       => 1,
            'name'      => StatusPageText::inLang($this->app->lang, $activeLang, static fn (): string => (string) lang('web.channel_vod_name')),
            'en'        => '',
            'seo_title' => '',
            'seo_key'   => '',
            'seo_des'   => '',
        ];
    }

    /**
     * 频道页筛选面板「分类」行的数据：mid=1 的全部公开分类打平成一维（顶级后面
     * 紧跟它的子分类），与分类页 `TypeService::buildWebPage()` 这一行同一口径。
     *
     * @return array<int, array{id: int, en: string, name: string}>
     */
    private function channelTypeChildren(string $lang): array
    {
        $items = [];

        foreach ($this->typeService->publicTree(1, $lang) as $top) {
            $rows   = [$top];
            $childs = $top['children'] ?? [];
            if (is_array($childs)) {
                foreach ($childs as $child) {
                    $rows[] = $child;
                }
            }

            foreach ($rows as $row) {
                $en = isset($row['en']) && is_string($row['en']) ? $row['en'] : '';
                if ($en === '') {
                    continue;
                }
                $items[] = [
                    'id'   => (int) ($row['id'] ?? 0),
                    'en'   => $en,
                    'name' => isset($row['name']) && is_string($row['name']) ? $row['name'] : '',
                ];
            }
        }

        return $items;
    }
}
