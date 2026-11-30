<?php

declare(strict_types=1);

namespace app\web\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ActorPublicService;
use app\common\service\ArtPublicService;
use app\common\service\captcha\ContentListGateService;
use app\common\service\ConfigService;
use app\common\service\MangaPublicService;
use app\common\service\PageCacheInvalidator;
use app\common\service\PageCacheService;
use app\common\service\SearchService;
use app\common\service\TypeService;
use app\common\service\UrlRuleService;
use app\common\service\UserAuthService;
use app\common\service\VodPublicService;
use app\common\service\WebsitePublicService;
use app\common\util\CatalogListPerPage;
use app\common\util\ClientIdentity;
use app\common\util\ContentListOrder;
use app\common\util\ContentListQuery;
use app\common\util\PageCacheGate;
use app\common\util\PagedCanonical;
use app\common\util\ThemeDesignPreviewStubs;
use app\common\util\ThemeRenderer;
use app\common\util\TypeTemplate;
use app\common\util\VerifyWall;
use app\common\validate\ActorPublicListValidate;
use app\common\validate\ArtPublicListValidate;
use app\common\validate\MangaPublicListValidate;
use app\common\validate\VodPublicListValidate;
use app\common\validate\WebsitePublicListValidate;
use app\web\controller\concern\AssertsPopedom;
use think\App;
use think\exception\HttpException;
use think\exception\ValidateException;
use think\Response;

/**
 * 前台分类页（docs/contracts/theme-data.md「分类页」，分类切片计划）。
 *
 * 路由 `/type/{en}`（默认语言，不带前缀）与 `/{lang}/type/{en}`。规范 11.2：
 * URL 是语言的唯一权威，未启用的语言前缀 404，不做静默回退。主题模板未落地时
 * 由 app\common\util\ThemeRenderer 以 JSON 输出同一份数据。
 *
 * **`type_id_mode` 为 0/2 时的可达性修法（阶段 19「伪静态路由引擎」设计
 * 批次四，设计文档「RW-2 已知限制」/「验收方决定第 4 条」）**：`en/:en` 这
 * 条既有裸路由排在 `url_rule` 兜底路由之前，永远优先命中，把
 * `type_id_mode=0/2` 会产出的数字/`IdCodec` 编码值当字面 `en` 去查库，
 * 几乎必然查不到，请求根本到不了 `app\common\service\UrlRuleService::
 * parseAny()`。修法：`webPage()` 按原始请求段查不到分类时，调用
 * {@see UrlRuleService::resolveTypeAliasFallback()} 把该段当成
 * `type_id_mode` 编码值再反解一次，命中则用反解出的真实 `en` 重新查询
 * 并渲染；`type_id_mode=1`（v10 默认、多数站点实际使用的模式）不受影响
 * ——直接查询本来就会成功，不会触发这条回退分支。理由与备选方案的取舍见
 * `UrlRuleService::resolveTypeAliasFallback()` 类文档。
 *
 * **`page.canonical`/`page.alternates` 改走 `UrlRuleService`（阶段 19
 * 「伪静态路由引擎」设计批次四验收返工第二轮，2026-09-25，取代下面这段
 * 已过期的原始记录）**：内容路径段改用
 * `UrlRuleService::buildFromResolved('type', ['en' => 真实 en])` 按当前
 * `url_rule.type` 规则重新生成（`$page['type']['en']` 恒是数据库真实
 * `en`，不是原始请求段），不再原样回显请求段——理由与一致性回归见
 * `Vod` 控制器类文档同一节。
 *
 * **原始记录（RW-2/RW-3 阶段，已不再适用）**：`canonical` 曾经故意保留
 * "原样回显原始请求段 `$en`"，理由是"与 `id_mode=0/2` 下
 * `UrlRuleService::build('type', …)` 会产出的地址形状一致"——这个论证
 * 只在 `url_rule.type` 恰好还是默认模板 `/type/{en}.html` 时成立，一旦
 * 站长把模板改成自定义形状（如 `/category-{en}.htm`），原样回显的仍是
 * 原生 `/type/{原始段}` 形状，与当前规则脱节，是与 `SeoMetaService`
 * 早期实现同一类"衔接点本包不做"的问题，本轮一并解决。
 *
 * **内容列表（阶段 19「前台内容列表页」计划任务包 19T，对齐总表
 * P1-2）**：`type.mid` 属于 `TypeService::isContentListMid()` 覆盖的
 * 五个类型（vod/art/manga/actor/website）时，`items`/`pagination` 携带
 * 该分类下真实的内容列表（`TypeService::contentList()` 分发到对应
 * `*PublicService::list()`，不新写一套查询）；`mid` 属于 topic/role 时
 * 这两个变量不出现（这两个模块没有 `type_id` 列，v10/v11 均没有"按分类
 * 浏览专题/角色"这回事）。
 *
 * vod/art/manga 三个 mid 的内容列表可能因 `type_id` 级会员组权限受限
 * （`UserAccessService::isAllowed(...,'list')`），因此本页不再"恒按游客
 * 身份缓存"——改用 `ClientIdentity::resolve()`/`authenticated` 标记，
 * 登录用户不缓存，写法同 `Vod::show()`；actor/website/topic/role 四个
 * 分支不受该权限判定影响，但为保持单一渲染路径不再拆两套缓存策略。
 *
 * **验证码 show 墙**（19C 留下的缺口，本包接入）：只在渲染内容列表
 * （即 `mid` 属于上述五类）时经过 `ContentListGateService`，topic/role
 * 的纯导航页不受影响——这类页面没有"筛选"可言。
 *
 * **PC/H5 默认 `per_page`**（对齐网格列数，避免末行空位）：未显式传
 * `per_page` 时由 {@see CatalogListPerPage} 按 UA / 移动域名写入
 * H5=24、PC=20，且必须在 `PageCacheGate` 建 key 之前回写到 Request。
 */
final class Type extends BaseController
{
    use AssertsPopedom;

    /**
     * `PageCacheGate` 缓存 key 与 canonical 查询串共用的白名单：五个内容
     * 类型 `*PublicService::ALLOWED_QUERY_KEYS`（去掉 `type_id`/`lang`）
     * 的并集。分类页事先不知道 `mid`（要查完库才知道，查库必须留在渲染
     * 闭包内，见 `PageCacheGate` 类文档「`$render` 必须包含整条数据查询
     * 链路」），因此用并集而不是按 mid 精确收窄——多余的键对不适用该
     * mid 的分类页而言恒为空，不影响缓存正确性，只是白名单比严格意义上
     * 需要的更宽松，如实记录为已知简化。查完库知道 `mid` 后，再按该类型的
     * `ALLOWED_QUERY_KEYS` 收窄交给 Service 的参数（：v10 对别的
     * 模块的筛选参数是忽略，不是报错）。
     *
     * @var array<int, string>
     */
    private const CONTENT_LIST_QUERY_KEYS = [
        'area', 'vod_lang', 'year', 'state', 'version', 'letter', 'class', 'tag',
        'author', 'is_vip', 'age_rating', 'level', 'order', 'page', 'per_page',
        'actor', 'director', 'wd', 'sex', 'sort',
        // 
        'ids', 'tid', 'isend', 'name', 'blood', 'starsign', 'website_lang',
    ];

    public function __construct(
        App $app,
        private readonly TypeService $typeService,
        private readonly ConfigService $configService,
        private readonly PageCacheService $pageCacheService,
        private readonly UrlRuleService $urlRuleService,
        private readonly UserAuthService $userAuthService,
        private readonly ContentListGateService $contentListGate,
        private readonly SearchService $searchService,
    ) {
        parent::__construct($app);
    }

    public function show(string $en): Response
    {
        $enabledLangs = $this->typeService->allowedLangs();
        $defaultLang  = $this->typeService->defaultLang();

        // 界面语言只来自路由 `:lang/type/:en`；勿用方法参数名 `lang`，否则 ThinkPHP
        // 会把查询串 `?lang=国语`（影片语种筛选）注入进来并误判为界面语言 → 404。
        $routeLang = $this->request->route('lang', '');
        $routeLang = is_string($routeLang) ? trim($routeLang) : '';

        if ($routeLang !== '' && !in_array($routeLang, $enabledLangs, true)) {
            abort(404);
        }

        $activeLang = $routeLang === '' ? $defaultLang : $routeLang;

        // 身份必须在这里解析：vod/art/manga 三个 mid 的内容列表可能因
        // `type_id` 级会员组权限受限，`authenticated` 决定缓存 key 与是否
        // 可写，早于"是否命中缓存"的判断，无法延后，同 `Vod::show()` 既有
        // 写法。其余查库（`contentList()`/`translatedLangs()`）
        // 留在闭包里，只在缓存未命中时才执行，见 `PageCacheGate` 类文档
        // 「`$render` 必须包含整条数据查询链路」。
        $identity = ClientIdentity::resolve($this->request, $this->userAuthService);

        /** @var array<string, mixed> $queryInput */
        $queryInput = ContentListQuery::normalizeV10ListParams(
            $this->normalizeTypeListQueryInput($this->request->get(), $enabledLangs),
        );
        $perPageGiven = array_key_exists('per_page', $queryInput)
            && $queryInput['per_page'] !== ''
            && $queryInput['per_page'] !== null;

        /** @var array<string, mixed> $rawQuery */
        $rawQuery = CatalogListPerPage::ensureInQuery($this->request, $queryInput);
        unset($rawQuery['type_id']);
        unset($rawQuery['verify_token']);

        // ：照 v10 只有筛选页（`show`，带筛选参数）才过 `check_show()`，纯分类页不受 `content_list` 开关与验证影响。
        // 判定放在页面缓存之前——放在缓存闭包里时，缓存命中会绕过门闸。片段接口 `ajax_show` 是 v10 `check_show(1)`：只查开关不要求验证。
        if ($this->request->ajaxTemplate !== null || TypeTemplate::isShowRequest($this->request)) {
            try {
                $this->contentListGate->assertAccessible(VerifyWall::token($this->request, 'show'), $this->request->ajaxTemplate !== null);
            } catch (ApiException $e) {
                if ($e->code() === ErrorCode::ContentListVerificationRequired && ($wall = VerifyWall::page($this->app, 'show', $activeLang)) !== null) {
                    return $wall;
                }
                throw new HttpException($e->code()->httpStatus());
            }
        }

        // 对未知查询参数宽容：统计参数、调试缓存穿透参数等直接忽略，不参与
        // 校验（否则一条 `?nc=123` 就 422 打不开页面）。缓存 key 本来就只取
        // 白名单，不受影响。
        $rawQuery = array_intersect_key($rawQuery, array_flip(self::CONTENT_LIST_QUERY_KEYS));

        $page = $this->typeService->webPage($en, $activeLang);
        if ($page === null) {
            // `type_id_mode` 为 0/2 时的可达性修法（见类文档），只在
            // 直接查询失败之后才触发，不改变任何一条已生效路由/模板，
            // `type_id_mode=1` 时 resolveTypeAliasFallback() 恒返回
            // `null`，这段查询等同于本修法引入前的行为（不产生多余
            // 查询之外的差异）。
            $fallbackEn = $this->urlRuleService->resolveTypeAliasFallback($en);
            if ($fallbackEn !== null) {
                $page = $this->typeService->webPage($fallbackEn, $activeLang);
            }
        }

        // ：会员组列表权限在读页面缓存之前判定（v10 `label_type()` 的 `check_user_popedom()` 早于 `load_page_cache()`）——
        // 放在闭包里时，登录会员共用缓存（`disable_for_authenticated=false`）会让无权的会员组命中有权会员写下的缓存。
        // `webPage()` 自带分类页缓存，缓存命中时只多这一次缓存读取。
        if ($page !== null) {
            // ：v10 `label_type()`（`All.php:383`）分类页/筛选页/片段一律查列 1 列表权限，不分模块。
            $this->assertPopedom($identity, (int) $page['type']['id'], 'list');
        }

        // lulu 分类网格为 2/3/4/6 列（避开 5 列）；未显式传 per_page 时用 24。
        // 视频 / 小说 / 漫画分类列表都按此取整。不改全局 CatalogListPerPage（其它主题仍按 PC=20 / 5 列）。须在 PageCacheGate 建 key 之前回写。
        $pack    = is_string($this->request->activeTemplatePack ?? null) ? (string) $this->request->activeTemplatePack : '';
        $luluMid = (int) ($page['type']['mid'] ?? 0);
        if (
            !$perPageGiven
            && $pack === 'lulu'
            && $page !== null
            && in_array($luluMid, [1, 2, 12], true)
        ) {
            $rawQuery['per_page'] = 24;
            $this->request->withGet(array_merge($this->request->get(), ['per_page' => 24]));
        }

        return PageCacheGate::remember(
            $this->app,
            $this->pageCacheService,
            $activeLang,
            '/type/' . $en,
            'category',
            self::CONTENT_LIST_QUERY_KEYS,
            ClientIdentity::parseUserId($identity) !== 0,
            function () use ($en, $page, $activeLang, $defaultLang, $enabledLangs, $identity, $rawQuery): array {
                if ($page === null) {
                    if (ThemeDesignPreviewStubs::active($this->request)) {
                        $page = ThemeDesignPreviewStubs::typePage($en, 1);
                    } else {
                        abort(404);
                    }
                }

                // abort() 之后必抛异常终止请求，运行时到不了这里，但 helper.php
                // 里的声明没有 `@return never`，PHPStan 无法据此收窄 $page 的
                // 类型，显式标注。
                /** @var array{type: array<string, mixed>, children: array<int, array<string, mixed>>, parent: array<string, mixed>|null} $page */
                $realEn      = (string) $page['type']['en'];
                $contentPath = $this->urlRuleService->buildFromResolved('type', ['en' => $realEn]);
                // 内容刚刚查询成功（$page !== null），`buildFromResolved()`
                // 只有在内容不存在或当前模板缺少必需占位符时才返回 null——
                // 前者此刻不可能发生，后者极端边界（历史模板反解场景才会
                // 出现，本类不涉及历史反解）；防御性回退到与既有生效路由
                // 同形的原生路径，不让页面因为这个理论边界直接 500。
                if ($contentPath === null) {
                    $contentPath = '/type/' . $realEn;
                }

                $translatedLangs = $this->typeService->translatedLangs((int) $page['type']['id']);
                $alternates      = [];
                foreach ($translatedLangs as $altLang) {
                    $alternates[] = [
                        'lang' => $altLang,
                        // ：第 2 页及以后 canonical / alternates 指向当前页码（不带筛选参数）
                        'href' => PagedCanonical::of($altLang === $defaultLang ? $contentPath : '/' . $altLang . $contentPath, $rawQuery['page'] ?? 1),
                    ];
                }

                $canonical = PagedCanonical::of($activeLang === $defaultLang ? $contentPath : '/' . $activeLang . $contentPath, $rawQuery['page'] ?? 1);

                $typeId = (int) $page['type']['id'];
                $mid    = (int) $page['type']['mid'];


                $data = [
                    'site' => [
                        // 阶段 1「配置入库」计划「实施修订」第 2 条：原先读
                        // Config::get('app.site_name', 'maccms')——该配置键从未
                        // 定义，等于恒定占位符——改读 ConfigService，站点名才
                        // 真正可配置。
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
                    'type'     => $page['type'],
                    'children' => $page['children'],
                    'parent'   => $page['parent'],
                ];

                $tags = [PageCacheInvalidator::typeTag($typeId)];

                if (TypeService::isContentListMid($mid)) {
                    $validateClass = match ($mid) {
                        1       => VodPublicListValidate::class,
                        2       => ArtPublicListValidate::class,
                        12      => MangaPublicListValidate::class,
                        8       => ActorPublicListValidate::class,
                        default => WebsitePublicListValidate::class,
                    };

                    $allowedKeys = match ($mid) {
                        1       => VodPublicService::ALLOWED_QUERY_KEYS,
                        2       => ArtPublicService::ALLOWED_QUERY_KEYS,
                        12      => MangaPublicService::ALLOWED_QUERY_KEYS,
                        8       => ActorPublicService::ALLOWED_QUERY_KEYS,
                        default => WebsitePublicService::ALLOWED_QUERY_KEYS,
                    };
                    $listQuery = array_intersect_key($rawQuery, array_flip($allowedKeys));
                    if ($mid === 11 && isset($rawQuery['vod_lang']) && !isset($listQuery['website_lang'])) {
                        $listQuery['website_lang'] = $rawQuery['vod_lang'];
                    }

                    try {
                        $this->validate($mid === 1 ? ContentListOrder::forVodPageValidate($listQuery) : $listQuery, $validateClass);
                    } catch (ValidateException) {
                        throw new HttpException(422);
                    }

                    try {
                        $content = $this->typeService->contentList($typeId, $mid, $listQuery, $activeLang, $identity);
                    } catch (ApiException $e) {
                        throw new HttpException($e->code()->httpStatus());
                    }

                    // `TypeService::isContentListMid($mid)` 为真时
                    // `contentList()` 恒返回非 null（同一份 mid 判断，见
                    // 该方法类文档），运行时到不了 null 分支，显式标注只为
                    // 让 phpstan 收窄下面的数组访问。
                    /** @var array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int} $content */
                    $data['items']      = $content['items'];
                    $data['pagination'] = [
                        'page'        => $content['page'],
                        'per_page'    => $content['per_page'],
                        'total'       => $content['total'],
                        'total_pages' => $content['per_page'] > 0 ? (int) ceil($content['total'] / $content['per_page']) : 0,
                    ];

                    // 仅影片分类页有标签墙；词表与首页/频道页同源
                    if ($mid === 1) {
                        $data['hot_words'] = $this->searchService->tagwallHotWords();
                    }

                    $domain = match ($mid) {
                        1       => 'vod',
                        2       => 'art',
                        12      => 'manga',
                        8       => 'actor',
                        default => 'website',
                    };
                    $tags[] = PageCacheInvalidator::categoryTag($domain, $typeId);
                }

                return [
                    // 分类页读分类 tpl、带筛选参数（v10 `show`）读 tpl_list，模板在模块目录；没有就用 `type/index`。
                    'response' => ThemeRenderer::render($this->app, TypeTemplate::typePage($this->app, $typeId, $mid, TypeTemplate::isShowRequest($this->request)) ?? 'type/index', $data, false, 'type/index'),
                    'tags'     => $tags,
                ];
            },
        );
    }

    /**
     * v10 筛选 `lang`（语种）→ v11 `vod_lang` / `website_lang`；界面语言九码保留在查询里供其它层消费。
     *
     * @param array<string, mixed> $get
     * @param array<int, string>   $enabledLangs
     *
     * @return array<string, mixed>
     */
    private function normalizeTypeListQueryInput(array $get, array $enabledLangs): array
    {
        if (!isset($get['lang']) || !is_scalar($get['lang'])) {
            return $get;
        }
        $filterLang = trim((string) $get['lang']);
        if ($filterLang === '' || in_array($filterLang, $enabledLangs, true)) {
            return $get;
        }
        $get['vod_lang'] = $filterLang;
        unset($get['lang']);

        return $get;
    }
}
