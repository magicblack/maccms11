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
use app\common\service\UrlRuleService;
use app\common\service\UserAuthService;
use app\common\service\WebsitePublicService;
use app\common\util\ClientIdentity;
use app\common\util\PageCacheGate;
use app\common\util\ThemeDesignPreviewStubs;
use app\common\util\ThemeRenderer;
use app\common\util\TypeTemplate;
use app\common\util\VerifyWall;
use app\common\validate\WebsitePublicListValidate;
use app\web\controller\concern\AssertsPopedom;
use think\App;
use think\exception\HttpException;
use think\exception\ValidateException;
use think\Response;

/**
 * 前台网址导航详情页/列表页（docs/contracts/theme-data.md「网址详情页」
 * 「网址列表页」，详情页见阶段 4D「前台与计数」计划，列表页见阶段 19
 * 「前台内容列表页」计划任务包 19T，对齐总表 P1-2）。
 *
 * 路由 `/website/{id}`（默认语言，不带前缀）与 `/{lang}/website/{id}`。
 * 规范 11.2：URL 是语言的唯一权威，未启用的语言前缀 404，不做静默回退。
 * 数据与 `GET /api/websites/{id}` 同源（同一个 `WebsitePublicService`），
 * 主题模板未落地时由 `ThemeRenderer` 以 JSON 输出同一份数据。
 *
 * **`page.canonical`/`page.alternates` 改走 `UrlRuleService`（阶段 19
 * 「伪静态路由引擎」设计批次四验收返工第二轮，2026-09-25）**：内容路径段
 * 改用 `UrlRuleService::build('website', …)` 按当前 `url_rule.website`
 * 规则生成，不再硬编码字面路径——理由与一致性回归见 `Vod` 控制器类文档
 * 同一节。
 *
 * **`index()`（19T 新增）**：路由 `/website`（默认语言）与
 * `/{lang}/website`。数据/筛选/校验/缓存/验证码墙/失效均同 `Actor::
 * index()`（同一形状，见该类文档），只是换成 `WebsitePublicService`/
 * `WebsitePublicListValidate`。
 */
final class Website extends BaseController
{
    use AssertsPopedom;

    /** @var array<int, string> */
    private const LIST_QUERY_KEYS = ['type_id', 'letter', 'class', 'tag', 'level', 'order', 'page', 'per_page'];

    public function __construct(
        App $app,
        private readonly WebsitePublicService $websitePublicService,
        private readonly ConfigService $configService,
        private readonly PageCacheService $pageCacheService,
        private readonly UrlRuleService $urlRuleService,
        private readonly ContentListGateService $contentListGate,
        private readonly UserAuthService $userAuthService,
    ) {
        parent::__construct($app);
    }

    public function show(int $id, string $lang = ''): Response
    {
        $activeLang = $this->resolveLang($lang);
        $identity   = ClientIdentity::resolve($this->request, $this->userAuthService);

        // ：详情权限（v10 `label_website_detail()` 列 2）随会员组变化，身份必须在这里解析，
        // `authenticated` 决定缓存 key 与是否可写（同 `Vod::show()`）。其余查库（`baseData()` 内的 `translatedLangs()`）
        // 留在闭包里，只在缓存未命中时才执行，见 `PageCacheGate` 类文档
        // 「`$render` 必须包含整条数据查询链路」。
        // ：会员组详情权限在读页面缓存之前判定（v10 先 `check_user_popedom()` 再 `load_page_cache()`），
        // 见 `Vod::show()`。取详情走服务层自带的详情缓存，缓存命中时只多这一次缓存读取。
        $website = $this->websitePublicService->webDetail($id, $activeLang);
        if ($website !== null) {
            $this->assertPopedom($identity, (int) $website['type_id'], 'detail');
        }

        return PageCacheGate::remember(
            $this->app,
            $this->pageCacheService,
            $activeLang,
            '/website/' . $id,
            'detail',
            [],
            ClientIdentity::parseUserId($identity) !== 0,
            function () use ($id, $website, $activeLang): array {
                if ($website === null) {
                    if (ThemeDesignPreviewStubs::active($this->request)) {
                        $website = ThemeDesignPreviewStubs::websitePage($id)['website'];
                    } else {
                        abort(404);
                    }
                }

                // abort() 之后必抛异常终止请求，运行时到不了这里，但 helper.php
                // 里的声明没有 `@return never`，PHPStan 无法据此收窄类型，显式
                // 标注（同 Type::show() 既有写法）。
                /** @var array<string, mixed> $website */
                $rawAlias    = isset($website['en']) && is_string($website['en']) ? $website['en'] : null;
                $contentPath = $this->urlRuleService->build('website', [
                    'id' => $id,
                    'en' => $this->urlRuleService->resolveAlias('website', $id, $rawAlias),
                ]);
                $canonical = $activeLang === $this->websitePublicService->defaultLang()
                    ? $contentPath
                    : '/' . $activeLang . $contentPath;
                $data = $this->baseData($id, $activeLang, $canonical, $contentPath);
                $data = array_merge($data, ['website' => $website]);

                return [
                    'response' => ThemeRenderer::render($this->app, TypeTemplate::content($this->app, 'website', $id, 'tpl', (int) ($website['type_id'] ?? 0), 'tpl_detail', 'detail'), $data, false, 'website/detail'),
                    'tags'     => [
                        PageCacheInvalidator::contentTag('website', $id),
                        PageCacheInvalidator::categoryTag('website', (int) ($website['type_id'] ?? 0)),
                        PageCacheInvalidator::HOME_TAG,
                    ],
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
            $this->validate($rawQuery, WebsitePublicListValidate::class);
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

        $defaultLang = $this->websitePublicService->defaultLang();
        $queryString = $this->buildListQueryString($rawQuery);
        $path        = $activeLang  === $defaultLang ? '/website' : '/' . $activeLang . '/website';
        $canonical   = $queryString === '' ? $path : $path . '?' . $queryString;

        return PageCacheGate::remember(
            $this->app,
            $this->pageCacheService,
            $activeLang,
            '/website',
            'category',
            self::LIST_QUERY_KEYS,
            false,
            function () use ($rawQuery, $activeLang, $canonical, $defaultLang): array {
                try {
                    $result = $this->websitePublicService->list($rawQuery, $activeLang);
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

                $tags = [];
                if (array_key_exists('type_id', $rawQuery) && (int) $rawQuery['type_id'] > 0) {
                    $tags[] = PageCacheInvalidator::categoryTag('website', (int) $rawQuery['type_id']);
                }

                return [
                    'response' => ThemeRenderer::render($this->app, 'website/index', $data),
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
            $path         = $altLang === $defaultLang ? '/website' : '/' . $altLang . '/website';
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
        $defaultLang  = $this->websitePublicService->defaultLang();

        $translatedLangs = $this->websitePublicService->translatedLangs($id);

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
