<?php

declare(strict_types=1);

namespace app\web\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ActorPublicService;
use app\common\service\captcha\ContentListGateService;
use app\common\service\ConfigService;
use app\common\service\PageCacheInvalidator;
use app\common\service\PageCacheService;
use app\common\service\PopedomFilterService;
use app\common\service\RolePublicService;
use app\common\service\UrlRuleService;
use app\common\service\UserAuthService;
use app\common\service\VodPublicService;
use app\common\util\ClientIdentity;
use app\common\util\ContentListQuery;
use app\common\util\PageCacheGate;
use app\common\util\ThemeDesignPreviewStubs;
use app\common\util\ThemeRenderer;
use app\common\util\TypeTemplate;
use app\common\util\VerifyWall;
use app\common\validate\ActorPublicListValidate;
use app\web\controller\concern\AssertsPopedom;
use think\App;
use think\exception\HttpException;
use think\exception\ValidateException;
use think\Response;

/**
 * 前台演员详情页/列表页（docs/contracts/theme-data.md「演员详情页」「演员
 * 列表页」，详情页见阶段 4D「前台与计数」计划，列表页见阶段 19「前台内容
 * 列表页」计划任务包 19T，对齐总表 P1-2）。
 *
 * 路由 `/actor/{id}`（默认语言，不带前缀）与 `/{lang}/actor/{id}`。规范
 * 11.2：URL 是语言的唯一权威，未启用的语言前缀 404，不做静默回退。数据与
 * `GET /api/actors/{id}` 同源（同一个 `ActorPublicService`），主题模板未
 * 落地时由 `ThemeRenderer` 以 JSON 输出同一份数据。
 *
 * **`page.canonical`/`page.alternates` 改走 `UrlRuleService`（阶段 19
 * 「伪静态路由引擎」设计批次四验收返工第二轮，2026-09-25）**：内容路径段
 * 改用 `UrlRuleService::build('actor', …)` 按当前 `url_rule.actor` 规则
 * 生成，不再硬编码字面路径——理由与一致性回归见 `Vod` 控制器类文档同一节。
 *
 * **`index()`（19T 新增）**：路由 `/actor`（默认语言）与 `/{lang}/actor`。
 * 数据与 `GET /api/actors` 同源（同一个 `ActorPublicService::list()`），
 * 筛选/排序/分页参数与校验规则复用既有 `ActorPublicListValidate`，不新写
 * 一套查询。**地址**：显式路由，不接入 `UrlRuleService`——该引擎当前的
 * 页型模板未覆盖列表页，见  第 12 节「范围外」对应条目；`canonical` 是固定字面路径 + 排序
 * 后的允许筛选参数查询串，写法同 `Search::show()`。**验证码 show 墙**
 * （19C 留下的缺口，本包接入）：业务规则在
 * `app\common\service\captcha\ContentListGateService`，必须在进入
 * `PageCacheGate::remember()` 之前判断完毕，理由见该类文档。**页面缓存**：
 * 与详情页同一做法，`ttlPageType` 复用 `category`（列表页与分类页同属
 * "可筛选的浏览页"，缓存新鲜度诉求相同，不新增配置键）；`allowedQueryKeys`
 * 与 `ActorPublicService::ALLOWED_QUERY_KEYS`（去掉 `lang`）一致，含分页
 * 参数。本页不读取任何登录态/身份信息，恒按游客身份缓存。
 * **失效**：仅当请求带 `type_id` 筛选时登记
 * `PageCacheInvalidator::categoryTag('actor', $typeId)`（该标签已由
 * `ActorService::save()`/`delete()` 既有调用触发）；不带 `type_id` 的
 * "跨分类浏览全部"结果没有可挂靠的失效标签，依赖 `ttl_category`
 * （默认 120 秒）兜底过期——已知限制，同 `PageCacheInvalidator` 类文档
 * 「批量端点不在本次接入范围」的既定处置。
 */
final class Actor extends BaseController
{
    use AssertsPopedom;

    /**
     * `PageCacheGate` 缓存 key 与 canonical 查询串共用的白名单，`lang` 由
     * `$activeLang` 独立承载，不进这个列表。：直接取列表服务实际接受的参数集合，不另抄一份（原来漏了
     * `wd/sex/sort/ids/area/blood/starsign`，开页面缓存后不同筛选串结果）。
     */
    private const LIST_QUERY_KEYS = ActorPublicService::PAGE_QUERY_KEYS;

    public function __construct(
        App $app,
        private readonly ActorPublicService $actorPublicService,
        private readonly ConfigService $configService,
        private readonly PageCacheService $pageCacheService,
        private readonly UrlRuleService $urlRuleService,
        private readonly ContentListGateService $contentListGate,
        private readonly UserAuthService $userAuthService,
        private readonly VodPublicService $vodPublicService,
        private readonly RolePublicService $rolePublicService,
        private readonly PopedomFilterService $popedomFilter,
    ) {
        parent::__construct($app);
    }

    public function show(int $id, string $lang = ''): Response
    {
        $activeLang = $this->resolveLang($lang);
        $identity   = ClientIdentity::resolve($this->request, $this->userAuthService);

        // ：详情权限（v10 `label_actor_detail()` 列 2）随会员组变化，身份必须在这里解析，
        // `authenticated` 决定缓存 key 与是否可写（同 `Vod::show()`）。其余查库
        // （`baseData()` 内的 `translatedLangs()`）留在闭包里，只在缓存未命中时才执行，见 `PageCacheGate` 类文档
        // 「`$render` 必须包含整条数据查询链路」。
        // ：会员组详情权限在读页面缓存之前判定（v10 先 `check_user_popedom()` 再 `load_page_cache()`），
        // 见 `Vod::show()`。取详情走服务层自带的详情缓存，缓存命中时只多这一次缓存读取。
        $actor = $this->actorPublicService->webDetail($id, $activeLang);
        if ($actor !== null) {
            $this->assertPopedom($identity, (int) $actor['type_id'], 'detail');
        }

        return PageCacheGate::remember(
            $this->app,
            $this->pageCacheService,
            $activeLang,
            '/actor/' . $id,
            'detail',
            [],
            ClientIdentity::parseUserId($identity) !== 0,
            function () use ($id, $actor, $activeLang, $identity): array {
                if ($actor === null) {
                    if (ThemeDesignPreviewStubs::active($this->request)) {
                        $actor = ThemeDesignPreviewStubs::actorPage($id)['actor'];
                    } else {
                        abort(404);
                    }
                }

                // abort() 之后必抛异常终止请求，运行时到不了这里，但 helper.php
                // 里的声明没有 `@return never`，PHPStan 无法据此收窄类型，显式
                // 标注（同 Type::show() 既有写法）。
                /** @var array<string, mixed> $actor */
                $rawAlias    = isset($actor['en']) && is_string($actor['en']) ? $actor['en'] : null;
                $contentPath = $this->urlRuleService->build('actor', [
                    'id' => $id,
                    'en' => $this->urlRuleService->resolveAlias('actor', $id, $rawAlias),
                ]);
                $canonical = $activeLang === $this->actorPublicService->defaultLang()
                    ? $contentPath
                    : '/' . $activeLang . $contentPath;
                // ：相关作品与参演角色（v10 前端按演员名 ajax 拉取，v11 服务端渲染）；开 popedom_filter 时登录会员
                // 整页旁路缓存（`PageCacheGate`），所以按本次请求的会员组隐藏分类。不逐个登记影片/角色标签：它们保存时
                // `PageCacheInvalidator::invalidateContent()` 恒带清 `HOME_TAG`，本页已登记该标签。
                $actorName = (string) ($actor['name'] ?? '');
                $data      = $this->baseData($id, $activeLang, $canonical, $contentPath);
                $data      = array_merge($data, [
                    'actor'        => $actor,
                    'related_vods' => $this->vodPublicService->listForActor($actorName, $activeLang, $identity),
                    'roles'        => $this->rolePublicService->listForActor($id, $actorName, $activeLang, $this->popedomFilter->hiddenTypeIds()),
                ]);

                return [
                    'response' => ThemeRenderer::render($this->app, TypeTemplate::content($this->app, 'actor', $id, 'tpl', (int) ($actor['type_id'] ?? 0), 'tpl_detail', 'detail'), $data, false, 'actor/detail'),
                    'tags'     => [
                        PageCacheInvalidator::contentTag('actor', $id),
                        PageCacheInvalidator::categoryTag('actor', (int) ($actor['type_id'] ?? 0)),
                        PageCacheInvalidator::HOME_TAG,
                    ],
                ];
            },
        );
    }

    public function index(string $lang = ''): Response
    {
        $activeLang = $this->resolveLang($lang);

        // ：分页链接带 v10 的 `by`（排序字段）/`order`（asc|desc），先转成 v11 的 `order`/`sort` 再校验，同 `Type`/`Vod`。
        /** @var array<string, mixed> $rawQuery */
        $rawQuery = ContentListQuery::normalizeV10ListParams($this->request->get());
        unset($rawQuery['verify_token']);

        try {
            $this->validate($rawQuery, ActorPublicListValidate::class);
        } catch (ValidateException) {
            throw new HttpException(422);
        }

        // ：照 v10 首页（`index()`）不过 `check_show()`，只有带列表参数的筛选页（v10 `show()`）才过门闸。
        if ($this->isShowRequest($rawQuery)) {
            try {
                $this->contentListGate->assertAccessible(VerifyWall::token($this->request, 'show'), $this->request->ajaxTemplate !== null);
            } catch (ApiException $e) {
                if ($e->code() === ErrorCode::ContentListVerificationRequired && ($wall = VerifyWall::page($this->app, 'show', $activeLang)) !== null) {
                    return $wall;
                }
                throw new HttpException($e->code()->httpStatus());
            }
        }

        $defaultLang = $this->actorPublicService->defaultLang();
        $queryString = $this->buildListQueryString($rawQuery);
        $path        = $activeLang  === $defaultLang ? '/actor' : '/' . $activeLang . '/actor';
        $canonical   = $queryString === '' ? $path : $path . '?' . $queryString;

        // 本页不读取任何登录态/身份信息，恒按游客身份缓存。
        // 真正的查库（`list()`）留在闭包里，只在缓存未命中时才执行，见
        // `PageCacheGate` 类文档「`$render` 必须包含整条数据查询链路」。
        return PageCacheGate::remember(
            $this->app,
            $this->pageCacheService,
            $activeLang,
            '/actor',
            'category',
            self::LIST_QUERY_KEYS,
            false,
            function () use ($rawQuery, $activeLang, $canonical, $defaultLang): array {
                try {
                    $result = $this->actorPublicService->list($rawQuery, $activeLang);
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
                    'trace_id' => (string) $this->request->traceId,
                    'items'    => $result['items'],
                    // ：当前筛选参数（不含分页），原生主题的筛选栏与分页链接据此保留其余条件。
                    'list_query' => $this->listQuery($rawQuery),
                    'pagination' => [
                        'page'        => $result['page'],
                        'per_page'    => $result['per_page'],
                        'total'       => $result['total'],
                        'total_pages' => $result['per_page'] > 0 ? (int) ceil($result['total'] / $result['per_page']) : 0,
                    ],
                ];

                $tags = [];
                if (array_key_exists('type_id', $rawQuery) && (int) $rawQuery['type_id'] > 0) {
                    $tags[] = PageCacheInvalidator::categoryTag('actor', (int) $rawQuery['type_id']);
                }

                return [
                    'response' => ThemeRenderer::render($this->app, 'actor/index', $data),
                    'tags'     => $tags,
                ];
            },
        );
    }

    /**
     * 带 `page`/`per_page` 以外的列表参数（非空）即 v10 的筛选页 `show()`。
     *
     * @param array<string, mixed> $query
     */
    private function isShowRequest(array $query): bool
    {
        foreach (array_diff(self::LIST_QUERY_KEYS, ['page', 'per_page']) as $key) {
            if (isset($query[$key]) && is_scalar($query[$key]) && (string) $query[$key] !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $query
     */
    private function buildListQueryString(array $query): string
    {
        return http_build_query($this->listQuery($query, true));
    }

    /**
     * 白名单内、非空的标量查询参数（按键名排序）；`$withPaging=false` 时去掉 `page`/`per_page`。
     *
     * @param array<string, mixed> $query
     *
     * @return array<string, string>
     */
    private function listQuery(array $query, bool $withPaging = false): array
    {
        $filtered = [];
        foreach (self::LIST_QUERY_KEYS as $key) {
            if (!$withPaging && ($key === 'page' || $key === 'per_page')) {
                continue;
            }
            if (array_key_exists($key, $query) && is_scalar($query[$key]) && (string) $query[$key] !== '') {
                $filtered[$key] = (string) $query[$key];
            }
        }
        ksort($filtered);

        return $filtered;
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
            $path         = $altLang === $defaultLang ? '/actor' : '/' . $altLang . '/actor';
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
        $defaultLang  = $this->actorPublicService->defaultLang();

        $translatedLangs = $this->actorPublicService->translatedLangs($id);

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
