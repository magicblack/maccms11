<?php

declare(strict_types=1);

namespace app\web\controller;

use app\BaseController;
use app\common\service\ConfigService;
use app\common\service\HomePageLanguageService;
use app\common\service\LinkService;
use app\common\service\PageCacheInvalidator;
use app\common\service\PageCacheService;
use app\common\service\plugin\kanjutheme\KanjuThemeConfig;
use app\common\service\plugin\lulutheme\LuluThemeConfig;
use app\common\service\SearchService;
use app\common\service\TypeService;
use app\common\service\UserAuthService;
use app\common\service\VodPublicService;
use app\common\util\ClientIdentity;
use app\common\util\PageCacheGate;
use app\common\util\PublishGate;
use app\common\util\ThemeRenderer;
use think\App;
use think\Response;

/**
 * 前台首页（docs/contracts/theme-data.md「首页」，阶段 18L「前台默认主题」
 * L3 节）。此前只有一行 JSON 占位，不组装任何数据、也不走 `ThemeRenderer`。
 *
 * 数据全部复用既有 Service，不新写查询逻辑：分类树用
 * `TypeService::publicTree()`（同 `Type` 控制器分类页用的方法），影片列表
 * 用 `VodPublicService::list()`（同 `GET /api/vods` 用的方法）。`?tab=`
 * 查询参数在 `list()` 既有的 `order` 白名单（`time`/`hits`/`hits_week`）里
 * 挑一个驱动 htmx 局部刷新的"最新/人气/本周"切换（L2「列表页筛选」的落点），
 * 非法/缺省值一律落回 `time`，不 422——首页是入口页，不应该因为查询串
 * 手误就整页不可用。
 *
 * 路由 `/` 与单段启用语言前缀，语言业务由 `HomePageLanguageService`
 * 解析，前缀首页不触发根入口地址发布页门闸。
 *
 * ## 地址发布页门闸（阶段 18W「多站（站群）能力」计划任务包 18W-4，
 *  第 3 节，v10
 * `application/index/controller/Index.php` 逐行核实）
 *
 * **验收方决定第 2 条：门闸维持 v10 全局一份**，全部配置读全局
 * `ConfigService` `site` scope 的 5 个键，不按站点/域名区分。
 *
 * **与页面缓存的接线顺序（本包重点）**：门闸判定在 `index()` 里紧跟在
 * 读到 `site` 配置之后、**在调用 `PageCacheGate::remember()` 之前**完成。
 * 命中"根入口 + 门闸开启 + 无 `mac_publish_entered` Cookie"时，
 * `renderPublishGate()` 直接构造响应并返回，整个调用栈**不会**进入
 * `PageCacheGate::remember()`——不会 `get()` 读缓存，也不会 `put()` 写
 * 缓存，结构性地保证门闸页永远不出现在页面缓存里，也不会读到别人写入的
 * 首页缓存。命中 Cookie（或非根入口、门闸关闭）时才继续走原有的
 * `PageCacheGate::remember()` 流程，与门闸上线前一致（门闸开启的根入口响应另带 no-store，）。
 *
 * `app\common\job\Static\WarmJob` 程序化调用本类 `index()` 时没有真实
 * HTTP 请求、也就没有 Cookie——门闸开启时预热等价于一次"无 Cookie 的根
 * 入口访问"，同样会渲染门闸页且同样不写入缓存，这是上面这条结构性保证
 * 的自然结果，不需要 `WarmJob` 额外判断。
 */
final class Index extends BaseController
{
    /** `?tab=` 允许的取值，直接对应 `VodPublicService::list()` 的 `order` 白名单子集。 */
    private const ALLOWED_TABS = ['time', 'hits', 'hits_week'];

    private const VOD_LIMIT = 24;
    /** ：首页友情链接条数上限（v10 `module/links.html` 的 `num="50"`）。 */
    private const FRIEND_LINK_LIMIT = 50;

    /** ：v10 首页轮播 `vod/get_banner`（`module/banner.html` `data-num="10" data-level="9"`）。 */
    private const BANNER_LEVEL = '9';
    private const BANNER_LIMIT = 10;

    /**
     * ：v10 `index/index.html:55,61`「热门推荐」首个 Tab——海报区 `level="1,…,9" by="hits_month"`，
     * 文字区同条件加 `type="1"`、紧接在海报区之后（v11 海报区一行 5 部，#302）。
     */
    private const FOCUS_LEVELS      = '1,2,3,4,5,6,7,8,9';
    private const FOCUS_POSTER_SIZE = 5;
    private const FOCUS_TEXT_SIZE   = 12;
    private const FOCUS_TEXT_TYPE   = 1;

    /** 「进入本站」端点与域名组详情页路由前缀（`app/web/route/route.php`）。 */
    private const ENTER_HREF        = '/site-publish/enter';
    private const GROUP_HREF_PREFIX = '/site-publish/group/';

    public function __construct(
        App $app,
        private readonly ConfigService $configService,
        private readonly TypeService $typeService,
        private readonly VodPublicService $vodPublicService,
        private readonly SearchService $searchService,
        private readonly UserAuthService $userAuthService,
        private readonly PageCacheService $pageCacheService,
        private readonly HomePageLanguageService $homePageLanguageService,
        private readonly LinkService $linkService,
    ) {
        parent::__construct($app);
    }

    public function index(string $lang = ''): Response
    {
        return $this->renderIndex($lang, PublishGate::hasEnteredCookie($this->request));
    }

    /**
     * v10 `sitehome`（`Index::home()`，）：门闸开启时由旧地址 `sitehome.html` 转发而来——写入
     * `mac_publish_entered` Cookie 后**在当前地址**渲染首页（同 v10，不跳转）。
     */
    public function home(): Response
    {
        PublishGate::setEnteredCookie();

        return $this->renderIndex('', true);
    }

    private function renderIndex(string $lang, bool $entered): Response
    {
        $language = $this->homePageLanguageService->resolve($lang);
        $site     = $this->configService->get('site');

        $gate = (bool) $site['publish_status'] && $this->homePageLanguageService->isFrontDoor($lang, $this->request);
        if ($gate && !$entered) {
            return $this->renderPublishGate($site);
        }
        // Cookie 命中：继续往下走原有首页流程（含页面缓存），只多带 no-store（见方法末尾）。

        $defaultLang  = $language['default_lang'];
        $enabledLangs = $language['enabled_langs'];
        $activeLang   = $language['active_lang'];

        $tabParam = (string) $this->request->get('tab', 'time');
        $tab      = in_array($tabParam, self::ALLOWED_TABS, true) ? $tabParam : 'time';

        // 身份必须在这里解析（而不是挪进下面的闭包）：`PageCacheGate::
        // remember()` 需要它决定缓存 key 与是否可写（`authenticated` 参数），
        // 这一步早于"是否命中缓存"的判断，无法延后。但真正的内容查询
        // （`vodPublicService->list()`/`typeService->publicTree()`）必须留在
        // 闭包里——闭包只在缓存未命中时才会被调用，这是本类"命中即返回、
        // 不查库"的关键（见 `PageCacheGate` 类文档「`$render` 必须包含整条
        // 数据查询链路」）。
        $identity = ClientIdentity::resolve($this->request, $this->userAuthService);

        $response = PageCacheGate::remember(
            $this->app,
            $this->pageCacheService,
            $activeLang,
            '/',
            'home',
            ['tab'],
            ClientIdentity::parseUserId($identity) !== 0,
            function () use ($site, $defaultLang, $enabledLangs, $activeLang, $language, $tab, $identity): array {
                $isKanju = self::activeTemplatePack($this->request, $this->configService) === 'kanju';
                // `?tab=` 只驱动 `vods`（v10 转换模板与第三方主题仍按它取列表）；默认主题的轮播与热门推荐照 v10 各自独立取数。
                // kanju 首页模板不使用 `vods` / `banner_vods` / `focus_vods` / `focus_text_vods`（分区数据另有 kanjuHomeData），
                // 这 4 组列表查询对 kanju 是纯浪费；首页每次要串行跑十组列表，砍掉后返回首页明显更快。
                $vodList = $isKanju ? ['items' => []] : $this->vodPublicService->list(
                    ['per_page' => self::VOD_LIMIT, 'order' => $tab],
                    $activeLang,
                    $identity,
                );
                $bannerList = $isKanju ? ['items' => []] : $this->vodPublicService->list(
                    ['per_page' => self::BANNER_LIMIT, 'level' => self::BANNER_LEVEL, 'order' => 'time'],
                    $activeLang,
                    $identity,
                );
                $focusList = $isKanju ? ['items' => []] : $this->vodPublicService->list(
                    ['per_page' => self::FOCUS_POSTER_SIZE, 'level' => self::FOCUS_LEVELS, 'order' => 'hits_month'],
                    $activeLang,
                    $identity,
                );
                // 文字区：同条件加分类 1，跳过海报区那几部（v10 `start` 紧接海报区，不漏显示）。
                // v10 这里是模板标签，不做分类权限判定：站点没有分类 1 或游客无权时只是没有数据，首页照常
                $focusTextList = $isKanju ? ['items' => []] : $this->vodPublicService->list(
                    ['per_page' => self::FOCUS_POSTER_SIZE + self::FOCUS_TEXT_SIZE, 'level' => self::FOCUS_LEVELS, 'order' => 'hits_month', 'type_id' => self::FOCUS_TEXT_TYPE],
                    $activeLang,
                    $identity,
                    typeGate: false,
                );

                $categories = $this->typeService->publicTree(null, $activeLang);
                // 主题首页分区：仅 kanju / lulu 多查分区列表与配套配置。
                // #2113：kanju 大家都在看 SSR；其余分区骨架 + 前端拉列表（整页与 htmx 同口径）。
                $pack          = self::activeTemplatePack($this->request, $this->configService);
                $themeHomeData = match ($pack) {
                    'kanju' => $this->kanjuHomeData($categories, $activeLang, $defaultLang, $identity, true),
                    'lulu'  => $this->luluHomeData($categories, $activeLang, $identity),
                    default => [],
                };

                // 首页标签墙的热词（v10 `index/index.html` 的 `$maccms.search_hot`）：
                // 站长配置词在前、日志热词在后，搜索关闭时只剩配置词。
                $hotWords = $this->searchService->tagwallHotWords();

                $data = [
                    'site' => [
                        'name'          => (string) $site['name'],
                        'default_lang'  => $defaultLang,
                        'enabled_langs' => $enabledLangs,
                    ],
                    'lang' => $activeLang,
                    'page' => [
                        'canonical'  => $language['canonical'],
                        'alternates' => $language['alternates'],
                    ],
                    'trace_id'        => (string) $this->request->traceId,
                    'categories'      => $categories,
                    'tab'             => $tab,
                    'vods'            => $vodList['items'],
                    'banner_vods'     => $bannerList['items'],
                    'focus_vods'      => $focusList['items'],
                    'focus_text_vods' => array_slice($focusTextList['items'], self::FOCUS_POSTER_SIZE),
                    'hot_words'       => $hotWords,
                ] + $themeHomeData;

                return [
                    'response' => ThemeRenderer::render($this->app, 'index/index', $data),
                    'tags'     => [PageCacheInvalidator::HOME_TAG],
                ];
            },
        );

        // ：v10 门闸开启时根入口**先**发 no-store、再看 Cookie——有 Cookie 的首页同样不许 CDN/反代缓存，
        // 否则缓存下来的首页会发给没有 Cookie 的访客，门闸被绕过。
        return $gate ? $response->header(PublishGate::noStoreHeaders()) : $response;
    }

    /**
     * `GET /site-publish/enter`：门闸页「进入本站」——写入
     * `mac_publish_entered` Cookie 后跳转回首页（v10 `Index::home()` 还会
     * 注入 `<base>` 标签修正 pathinfo 深链接下的相对资源路径，这是 TP5
     * 伪静态/pathinfo 路由特有的问题；v11 路由是干净的固定路径，不存在
     * 这个问题，跳转到 `/` 即可拿到正常首页，属于有意简化，不是遗漏）。
     */
    public function enter(): Response
    {
        PublishGate::setEnteredCookie();

        return redirect('/');
    }

    public function switchLang(): Response
    {
        $lang        = $this->configService->get('lang');
        $enabled     = array_values(array_filter((array) ($lang['enabled'] ?? []), 'is_string'));
        $default     = (string) ($lang['default'] ?? 'zh-Hans');
        $targetValue = $this->request->get('to');
        $target      = is_string($targetValue) ? $targetValue : '';
        if (!in_array($target, $enabled, true)) {
            return response('', 404);
        }

        $backValue = $this->request->get('back');
        $back      = is_string($backValue) && $backValue !== '' ? $backValue : '/';
        if (strlen($back) > 512 || $back[0] !== '/' || str_starts_with($back, '//') || str_starts_with($back, '/\\') || str_contains($back, '://') || preg_match('/[\x00-\x1F\x7F]/', $back) === 1) {
            $back = '/';
        }
        $parts = explode('/', ltrim($back, '/'), 2);
        if (in_array($parts[0], $enabled, true)) {
            $back = '/' . ($parts[1] ?? '');
            if ($back === '/') {
                $back = '/';
            }
        }
        $location = $target === $default ? $back : '/' . $target . ($back === '/' ? '/' : $back);
        return redirect($location, 302)
            ->header(['Cache-Control' => 'no-store'])
            ->cookie('content_lang', $target, [
                'expire'   => 30 * 86400,
                'path'     => '/',
                'httponly' => true,
                'samesite' => 'Lax',
                'secure'   => $this->request->isSsl(),
            ]);
    }

    /**
     * `GET /site-publish/group/{id}`：域名组详情页，独立路由，**不经过
     * 门闸判定**（不检查 `publish_status`/Cookie，与 v10
     * `Index::publish_group()` 一致——门闸关闭时这条链接理论上不会被
     * 展示，但直接访问仍然可用，同 v10 行为）。找不到该组（未配置/已被
     * 删除/id 格式不合法）404。响应同样带 `no-store`，且不接入
     * `PageCacheService`（同门闸页，理由见类文档）。
     *
     * @throws \think\exception\HttpException 404（`abort()`）
     */
    public function publishGroup(string $id): Response
    {
        $site   = $this->configService->get('site');
        $groups = PublishGate::parseGroups((string) $site['publish_groups']);
        $group  = PublishGate::findGroupById($groups, $id);

        if ($group === null) {
            abort(404);
        }

        /** @var array{id: string, title: string, hint: string, urls: array<int, string>} $group */
        $defaultLang = (string) $this->configService->get('lang')['default'];
        $permanent   = $this->resolvePermanent($site);

        $data = [
            'site' => [
                'name'          => (string) $site['name'],
                'default_lang'  => $defaultLang,
                'enabled_langs' => (array) $this->configService->get('lang')['enabled'],
            ],
            'lang' => $defaultLang,
            'page' => [
                'canonical'  => self::GROUP_HREF_PREFIX . $id,
                'alternates' => [['lang' => $defaultLang, 'href' => self::GROUP_HREF_PREFIX . $id]],
            ],
            'trace_id'               => (string) $this->request->traceId,
            'publish_back_href'      => '/',
            'publish_group_title'    => $group['title'],
            'publish_group_hint'     => $group['hint'],
            'publish_group_urls'     => array_map(static fn (string $url): array => ['url' => $url], $group['urls']),
            'publish_has_permanent'  => $permanent['has'],
            'publish_permanent_text' => $permanent['text'],
            'publish_permanent_url'  => $permanent['url'],
        ];

        $response = ThemeRenderer::render($this->app, 'index/publish_group', $data);
        $response->header(PublishGate::noStoreHeaders());

        return $response;
    }

    /**
     * 渲染门闸页（`site.publish_groups` 非空时展示域名组列表，否则展示
     * `site.publish_links` 旧式纯文本域名组——同 v10 `Index::index()` 的
     * 两段式渲染。`ConfigService::update()` 的 `assertPublishConsistent()`
     * 已经保证"门闸开启时 `publish_groups` 至少一组有效"，因此 `publish_
     * links` 分支在经由 `/admin/config/site` 保存的配置下不会被触达；
     * 仍然保留这条分支（而不是假定 `$groups` 恒非空）是为了不依赖写侧
     * 校验作为唯一防线——同 v10 行为，也是防御性代码。
     *
     * @param array<string, mixed> $site
     */
    private function renderPublishGate(array $site): Response
    {
        $defaultLang = (string) $this->configService->get('lang')['default'];
        $groups      = PublishGate::parseGroups((string) $site['publish_groups']);
        $permanent   = $this->resolvePermanent($site);

        $data = [
            'site' => [
                'name'          => (string) $site['name'],
                'default_lang'  => $defaultLang,
                'enabled_langs' => (array) $this->configService->get('lang')['enabled'],
            ],
            'lang' => $defaultLang,
            'page' => [
                'canonical'  => '/',
                'alternates' => [['lang' => $defaultLang, 'href' => '/']],
            ],
            'trace_id'               => (string) $this->request->traceId,
            'publish_enter_href'     => self::ENTER_HREF,
            'publish_has_permanent'  => $permanent['has'],
            'publish_permanent_text' => $permanent['text'],
            'publish_permanent_url'  => $permanent['url'],
        ];

        if ($groups !== []) {
            $data['publish_has_groups'] = true;
            $data['publish_groups']     = array_map(
                static fn (array $group): array => [
                    'id'    => $group['id'],
                    'title' => $group['title'],
                    'href'  => self::GROUP_HREF_PREFIX . $group['id'],
                ],
                $groups,
            );
        } else {
            $data['publish_has_groups'] = false;
            $data['publish_links']      = PublishGate::parseLinks((string) $site['publish_links']);
        }

        $response = ThemeRenderer::render($this->app, 'index/publish_gate', $data);
        $response->header(PublishGate::noStoreHeaders());

        return $response;
    }

    /**
     * 「永久地址」展示文本/链接（v10 `Index::assign_publish_permanent()`）：
     * 文本为空但链接非空时，展示文本回退成链接本身。
     *
     * @param array<string, mixed> $site
     *
     * @return array{has: bool, text: string, url: string}
     */
    private function resolvePermanent(array $site): array
    {
        $text = trim((string) $site['publish_permanent_text']);
        $url  = (string) $site['publish_permanent_url'];
        $has  = $text !== '' || $url !== '';

        if ($text === '' && $url !== '') {
            $text = $url;
        }

        return ['has' => $has, 'text' => $text, 'url' => $url];
    }

    /**
     * kanju 首页分区数据（PR #1250）：热门、电影、热门电影、电视剧、综艺五组列表，分区分类 id 与配套配置 `k_cfg`。
     * 分类 id 取配套里选的分类，没选时由服务解析名称回落：国产分区使用默认语言树，
     * 其余四区保留请求语言树。页面展示和取片仍用请求语言。
     *
     * @param array<int, array<string, mixed>> $categories 当前语言下的分类树（页面展示用）
     *
     * @return array<string, mixed>
     */
    private function kanjuHomeData(array $categories, string $activeLang, string $defaultLang, string $identity, bool $lazy = false): array
    {
        $vodHits = $this->vodPublicService->list(['per_page' => self::VOD_LIMIT, 'order' => 'hits'], $activeLang, $identity);
        // publicTree 返回启用分类的两级树；国产分区按默认语言字面名回落。
        // 当前请求就是默认语言时复用已经查好的 `$categories`，不多查一次。
        $defaultTree = $activeLang === $defaultLang ? $categories : $this->typeService->publicTree(null, $defaultLang);
        $kCfg        = ['apk' => ['android' => '', 'ios' => '', 'tv' => ''], 'ads' => []];
        $kTheme      = null;
        try {
            /** @var KanjuThemeConfig $kTheme */
            $kTheme = app(KanjuThemeConfig::class);
            $kCfg   = $kTheme->bag();
        } catch (\Throwable $e) {
            $kTheme = null;
        }
        $sectionTids = KanjuThemeConfig::resolveSectionTypeIds(
            $defaultTree,
            $categories,
            $kTheme instanceof KanjuThemeConfig ? $kTheme->configuredSectionTypeIds() : [],
        );
        $tidCn       = $sectionTids['cn'];
        $tidMovie    = $sectionTids['movie'];
        $tidHotMovie = $sectionTids['hot_movie'];
        $tidTv       = $sectionTids['kr'];
        $tidVariety  = $sectionTids['us'];
        $byTid       = function (int $tid, string $order) use ($activeLang, $identity, $lazy): array {
            if ($lazy || $tid <= 0) {
                return [];
            }

            return $this->vodPublicService->list(
                ['per_page' => self::VOD_LIMIT, 'tid' => $tid, 'order' => $order],
                $activeLang,
                $identity,
            )['items'];
        };

        // ：触底流 data-k-chans 与 #1345 公开排除同口径（摘掉午夜根+子），exclude 列表另给 JS 作双保险
        $excludeIds      = $kTheme instanceof KanjuThemeConfig ? $kTheme->publicExcludedTypeIds() : [];
        $chansCategories = KanjuThemeConfig::withoutTypeIds($categories, $excludeIds);

        $calChannelCols = [];
        if ($kTheme instanceof KanjuThemeConfig) {
            foreach ($kTheme->resolveCalChannels() as $col) {
                $calChannelCols[] = [
                    'key'  => $col['key'],
                    'name' => $col['name'],
                    'more' => $col['more'],
                ];
            }
        }

        return [
            'vods_hits'           => $vodHits['items'],
            'vods_cn'             => $byTid($tidCn, 'time'),
            'vods_movie'          => $byTid($tidMovie, 'score'),
            'vods_hot_movie'      => $byTid($tidHotMovie, 'hits'),
            'vods_tv'             => $byTid($tidTv, 'time'),
            'vods_variety'        => $byTid($tidVariety, 'time'),
            'kanju_lazy_sections' => $lazy,
            'section_tids'        => [
                'cn'        => $tidCn,
                'movie'     => $tidMovie,
                'hot_movie' => $tidHotMovie,
                'kr'        => $tidTv,
                'us'        => $tidVariety,
            ],
'k_cfg'                         => $kCfg,
            'chans_exclude_ids' => $excludeIds,
            'chans_categories'  => $chansCategories,
            'cal_channel_cols'  => $calChannelCols,
            // ：友情链接（v10 module/links.html：启用的按 sort 取前 50 条，服务端输出）
            'friend_links' => array_slice($this->linkService->publicList(null, $activeLang), 0, self::FRIEND_LINK_LIMIT),
        ];
    }

    /**
     * lulu 首页分区数据：剧集 / 正在热播 / 今日更新 / 高分推荐 / 短视频精选。
     * 分类 id 取配套里选的，没选就按顶级分类名称回落；热播/今日在未绑定时走全站列表。
     *
     * @param array<int, array<string, mixed>> $categories
     *
     * @return array<string, mixed>
     */
    private function luluHomeData(array $categories, string $activeLang, string $identity): array
    {
        $rootTidByName = [];
        foreach ($categories as $cat) {
            if ((int) ($cat['mid'] ?? 0) !== 1) {
                continue;
            }
            $rootTidByName[(string) ($cat['name'] ?? '')] = (int) ($cat['id'] ?? 0);
        }

        $kCfg   = [];
        $lTheme = null;
        try {
            /** @var LuluThemeConfig $lTheme */
            $lTheme = app(LuluThemeConfig::class);
            $kCfg   = $lTheme->bag();
        } catch (\Throwable $e) {
            $lTheme = null;
        }

        $pickTid = static function (int $configured, array $fallbackNames) use ($rootTidByName): int {
            if ($configured > 0) {
                return $configured;
            }
            foreach ($fallbackNames as $name) {
                $tid = (int) ($rootTidByName[$name] ?? 0);
                if ($tid > 0) {
                    return $tid;
                }
            }

            return 0;
        };

        $tidSeries  = $pickTid($lTheme instanceof LuluThemeConfig ? $lTheme->sectionTypeId('series') : 0, ['连续剧', '电视剧', '剧集']);
        $tidPlaying = $pickTid($lTheme instanceof LuluThemeConfig ? $lTheme->sectionTypeId('playing') : 0, ['电影片', '电影']);
        $tidToday   = $pickTid($lTheme instanceof LuluThemeConfig ? $lTheme->sectionTypeId('today') : 0, ['连续剧', '电视剧', '剧集']);
        $tidMovie   = $pickTid($lTheme instanceof LuluThemeConfig ? $lTheme->sectionTypeId('movie') : 0, ['电影片', '电影']);
        $tidShort   = $pickTid($lTheme instanceof LuluThemeConfig ? $lTheme->sectionTypeId('short') : 0, ['短剧', '短视频']);

        $byTid = function (int $tid, string $order) use ($activeLang, $identity): array {
            if ($tid <= 0) {
                return [];
            }

            return $this->vodPublicService->list(
                ['per_page' => self::VOD_LIMIT, 'tid' => $tid, 'order' => $order],
                $activeLang,
                $identity,
            )['items'];
        };

        // 正在热播：配了分类按 tid+hits；否则全站 hits（同 kanju vods_hits）
        $vodsHits = $tidPlaying > 0
            ? $byTid($tidPlaying, 'hits')
            : $this->vodPublicService->list(
                ['per_page' => self::VOD_LIMIT, 'order' => 'hits'],
                $activeLang,
                $identity,
            )['items'];

        // 今日更新：配了分类按 tid+time；否则全站最新
        $vodsToday = $tidToday > 0
            ? $byTid($tidToday, 'time')
            : $this->vodPublicService->list(
                ['per_page' => self::VOD_LIMIT, 'order' => 'time'],
                $activeLang,
                $identity,
            )['items'];

        // 触底频道 + catalog：扁平 name→id（含叶子），配置 type_id 优先；先滤 e2e 测试分类
        $categoriesNav = $lTheme instanceof LuluThemeConfig
            ? LuluThemeConfig::filterPublicTree($categories)
            : $categories;
        $nameToTid = $lTheme instanceof LuluThemeConfig
            ? LuluThemeConfig::flattenTypeNames($categoriesNav)
            : [];
        // 根级 name 已在 flatten 里；与旧 pickTid 的根表合并（同名不覆盖）
        foreach ($rootTidByName as $nm => $tid) {
            if ($nm !== '' && $tid > 0 && !isset($nameToTid[$nm])) {
                $nameToTid[$nm] = $tid;
            }
        }

        $feedChannels = $lTheme instanceof LuluThemeConfig
            ? $lTheme->resolveFeedChannels($nameToTid, $categoriesNav)
            : [];
        $homeCatalog = $lTheme instanceof LuluThemeConfig
            ? $lTheme->resolveCatalog($nameToTid, $categoriesNav)
            : [];

        // 把已解析 tid 的触底频道并进 data-k-chans，便于 JS 按名命中；有 id 的也会经 data-lulu-shell-chans 直传
        $chansExtra = [];
        foreach ($feedChannels as $fc) {
            $fid = (int) $fc['id'];
            if ($fid <= 0) {
                continue;
            }
            $chansExtra[] = [
                'id'       => $fid,
                'name'     => (string) $fc['name'],
                'mid'      => 1,
                'children' => [],
            ];
        }

        return [
            'vods_hits'    => $vodsHits,
            'vods_today'   => $vodsToday,
            'vods_movie'   => $byTid($tidMovie, 'score'),
            'vods_tv'      => $byTid($tidSeries, 'time'),
            'vods_variety' => $byTid($tidShort, 'hits'),
            'section_tids' => [
                'ts'      => $tidSeries,
                'playing' => $tidPlaying,
                'today'   => $tidToday,
                'movie'   => $tidMovie,
                'short'   => $tidShort,
            ],
            'k_cfg'            => $kCfg,
            'feed_channels'    => $feedChannels,
            'home_catalog'     => $homeCatalog,
            'chans_categories' => array_merge($chansExtra, $categoriesNav),
        ];
    }

    /** 本次请求实际渲染的模板包（同 `ThemeRenderer::resolvePack()`：PC/WAP 中间件写入的优先，否则 `template.active`）。 */
    private static function activeTemplatePack(\app\Request $request, ConfigService $configService): string
    {
        $pack = $request->activeTemplatePack ?? (string) $configService->get('template')['active'];

        return $pack !== '' ? $pack : 'default';
    }
}
