<?php

declare(strict_types=1);

namespace app\web\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\captcha\ContentListGateService;
use app\common\service\ConfigService;
use app\common\service\PageCacheInvalidator;
use app\common\service\PageCacheService;
use app\common\service\RolePublicService;
use app\common\service\UrlRuleService;
use app\common\service\VodPublicService;
use app\common\util\PageCacheGate;
use app\common\util\ThemeRenderer;
use app\common\util\TypeTemplate;
use app\common\util\VerifyWall;
use app\common\validate\RolePublicListValidate;
use think\App;
use think\exception\HttpException;
use think\exception\ValidateException;
use think\Response;

/**
 * 前台角色详情页/列表页（docs/contracts/theme-data.md「角色详情页」「角色
 * 列表页」，详情页见阶段 4D「前台与计数」计划，列表页见阶段 19「前台内容
 * 列表页」计划任务包 19T，对齐总表 P1-2）。
 *
 * 路由 `/role/{id}`（默认语言，不带前缀）与 `/{lang}/role/{id}`。规范
 * 11.2：URL 是语言的唯一权威，未启用的语言前缀 404，不做静默回退。数据与
 * `GET /api/roles/{id}` 同源（同一个 `RolePublicService`），主题模板未
 * 落地时由 `ThemeRenderer` 以 JSON 输出同一份数据。
 *
 * **`page.canonical`/`page.alternates` 改走 `UrlRuleService`（阶段 19
 * 「伪静态路由引擎」设计批次四验收返工第二轮，2026-09-25）**：内容路径段
 * 改用 `UrlRuleService::build('role', …)` 按当前 `url_rule.role` 规则
 * 生成，不再硬编码字面路径——理由与一致性回归见 `Vod` 控制器类文档同一节。
 *
 * **`index()`（19T 新增）**：路由 `/role`（默认语言）与 `/{lang}/role`。
 * 数据与 `GET /api/roles` 同源（同一个 `RolePublicService::list()`），
 * 筛选（`vod_id`/`level`）/排序/分页参数与校验规则复用既有
 * `RolePublicListValidate`，不新写一套查询。地址/验证码墙/页面缓存做法
 * 均同 `Actor::index()`（见该类文档）。**失效**：`role` 没有 `type_id`
 * （同 `show()` 既有注释），本页没有可挂靠的失效标签，纯依赖
 * `ttl_category`（出厂 3600 秒）兜底过期——已知限制，同 `PageCacheInvalidator`
 * 类文档「批量端点不在本次接入范围」的既定处置。
 */
final class Role extends BaseController
{
    /** 缓存 key、canonical 与筛选页判定共用，取列表服务实际接受的参数集合。 */
    private const LIST_QUERY_KEYS = RolePublicService::PAGE_QUERY_KEYS;

    public function __construct(
        App $app,
        private readonly RolePublicService $rolePublicService,
        private readonly ConfigService $configService,
        private readonly PageCacheService $pageCacheService,
        private readonly UrlRuleService $urlRuleService,
        private readonly ContentListGateService $contentListGate,
        private readonly VodPublicService $vodPublicService,
    ) {
        parent::__construct($app);
    }

    public function show(int $id, string $lang = ''): Response
    {
        $activeLang = $this->resolveLang($lang);

        // `role` 没有 `type_id`（RolePublicService 类注释），不登记 category
        // 标签；本页同样不读取登录态，恒按游客身份缓存。真正的查库（
        // `webDetail()`/`baseData()` 内的 `translatedLangs()`）留在闭包里，
        // 只在缓存未命中时才执行，见 `PageCacheGate` 类文档「`$render` 必须
        // 包含整条数据查询链路」。
        return PageCacheGate::remember(
            $this->app,
            $this->pageCacheService,
            $activeLang,
            '/role/' . $id,
            'detail',
            [],
            false,
            function () use ($id, $activeLang): array {
                $role = $this->rolePublicService->webDetail($id, $activeLang);
                if ($role === null) {
                    abort(404);
                }

                $rawAlias    = isset($role['en']) && is_string($role['en']) ? $role['en'] : null;
                $contentPath = $this->urlRuleService->build('role', [
                    'id' => $id,
                    'en' => $this->urlRuleService->resolveAlias('role', $id, $rawAlias),
                ]);
                $canonical = $activeLang === $this->rolePublicService->defaultLang()
                    ? $contentPath
                    : '/' . $activeLang . $contentPath;
                $data = $this->baseData($id, $activeLang, $canonical, $contentPath);
                $data = array_merge($data, ['role' => $role]);

                // ：所属影片（v10 `label_role_detail`）与同片「角色表」；影片不可见时不提供 `vod`。影片保存时
                // `PageCacheInvalidator::invalidateContent()` 恒带清 `HOME_TAG`，本页已登记该标签，不另登记影片标签。
                $vodId = (int) ($role['vod_id'] ?? 0);
                $vod   = $this->vodPublicService->cardForRole($vodId, $activeLang);
                if ($vod !== null) {
                    $data['vod'] = $vod;
                }
                $data['related_roles'] = $this->rolePublicService->latestForVod($vodId, $activeLang);

                return [
                    'response' => ThemeRenderer::render($this->app, TypeTemplate::content($this->app, 'role', $id, 'tpl', 0, null, 'detail'), $data, false, 'role/detail'),
                    'tags'     => [PageCacheInvalidator::contentTag('role', $id), PageCacheInvalidator::HOME_TAG],
                ];
            },
        );
    }

    public function index(string $lang = ''): Response
    {
        $activeLang = $this->resolveLang($lang);

        /** @var array<string, mixed> $rawQuery */
        $rawQuery = $this->request->get();
        unset($rawQuery['verify_token']);

        try {
            $this->validate($rawQuery, RolePublicListValidate::class);
        } catch (ValidateException) {
            throw new HttpException(422);
        }

        // ：照 v10 首页（`index()`）不过 `check_show()`，只有带列表参数的筛选页（v10 `show()`）与片段 `ajax_show` 才过门闸。
        if ($this->request->ajaxTemplate !== null || $this->isShowRequest($rawQuery)) {
            try {
                $this->contentListGate->assertAccessible(VerifyWall::token($this->request, 'show'), $this->request->ajaxTemplate !== null);
            } catch (ApiException $e) {
                if ($e->code() === ErrorCode::ContentListVerificationRequired && ($wall = VerifyWall::page($this->app, 'show', $activeLang)) !== null) {
                    return $wall;
                }
                throw new HttpException($e->code()->httpStatus());
            }
        }

        $defaultLang = $this->rolePublicService->defaultLang();
        $queryString = $this->buildListQueryString($rawQuery);
        $path        = $activeLang  === $defaultLang ? '/role' : '/' . $activeLang . '/role';
        $canonical   = $queryString === '' ? $path : $path . '?' . $queryString;

        return PageCacheGate::remember(
            $this->app,
            $this->pageCacheService,
            $activeLang,
            '/role',
            'category',
            self::LIST_QUERY_KEYS,
            false,
            function () use ($rawQuery, $activeLang, $canonical, $defaultLang): array {
                try {
                    $result = $this->rolePublicService->list($rawQuery, $activeLang);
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

                return [
                    'response' => ThemeRenderer::render($this->app, 'role/index', $data),
                    'tags'     => [],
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
            $path         = $altLang === $defaultLang ? '/role' : '/' . $altLang . '/role';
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
        $defaultLang  = $this->rolePublicService->defaultLang();

        $translatedLangs = $this->rolePublicService->translatedLangs($id);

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
