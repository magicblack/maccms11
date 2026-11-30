<?php

declare(strict_types=1);

namespace app\web\controller;

use app\BaseController;
use app\common\service\ai\SeoAiService;
use app\common\service\ConfigService;
use app\common\service\MangaPublicService;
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
use think\App;
use think\Response;

/**
 * 前台漫画详情页/阅读页/频道首页（docs/contracts/theme-data.md「漫画详情页」
 * 「漫画阅读页」「漫画频道首页」，阶段 3C + art-manga-channel-homes）。
 *
 * 路由 `/manga/{id}`（默认语言，不带前缀）与 `/{lang}/manga/{id}`，阅读页
 * `/manga/{id}/{sid}/{nid}`、`/{lang}/manga/{id}/{sid}/{nid}`；频道首页
 * `/manga`、`/{lang}/manga`。规范 11.2：URL 是语言的唯一权威，未启用的语言
 * 前缀 404，不做静默回退。数据与 `GET /api/mangas/{id}`、
 * `GET /api/mangas/{id}/chapters/{sid}/{nid}`、`GET /api/mangas` 同源
 * （同一个 `MangaPublicService`），主题模板未落地时由 `ThemeRenderer` 以
 * JSON 输出同一份数据。
 *
 * **`page.canonical`/`page.alternates` 改走 `UrlRuleService`（阶段 19
 * 「伪静态路由引擎」设计批次四验收返工第二轮，2026-09-25）**：详情页
 * （`show()`）用 `UrlRuleService::build('manga', …)`，阅读页
 * （`chapter()`）用 `build('manga_chapter', …)`（`id`/`sid`/`nid` 三个
 * 占位符，`{en}` 复用漫画本身的 `manga_id_mode`，与
 * `UrlRuleService::buildFromResolved()`「play/down 复用 vod_id_mode、
 * manga_chapter 复用 manga_id_mode」同一先例），不再硬编码字面路径——
 * 理由与一致性回归见 `Vod` 控制器类文档同一节。
 *
 * **频道首页（`index()`）不接入 `UrlRuleService`**：canonical 固定字面 `/manga`。
 */
final class Manga extends BaseController
{
    private const CHANNEL_HOT_LIMIT       = 10;
    private const CHANNEL_LATEST_LIMIT    = 12;
    private const CHANNEL_SPOTLIGHT_LIMIT = 24;
    /** lulu：与栅格 2/3/4/6 列整除。 */
    private const LULU_CHANNEL_HOT_LIMIT = 12;

    public function __construct(
        App $app,
        private readonly MangaPublicService $mangaPublicService,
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

        return PageCacheGate::remember(
            $this->app,
            $this->pageCacheService,
            $activeLang,
            '/manga',
            'category',
            [],
            ClientIdentity::parseUserId($identity) !== 0,
            function () use ($activeLang, $identity): array {
                $defaultLang  = (string) $this->configService->get('lang')['default'];
                $enabledLangs = (array) $this->configService->get('lang')['enabled'];
                $contentPath  = '/manga';
                $canonical    = $activeLang === $defaultLang ? $contentPath : '/' . $activeLang . $contentPath;
                $pack         = is_string($this->request->activeTemplatePack ?? null)
                    ? (string) $this->request->activeTemplatePack
                    : '';
                $isLulu   = $pack === 'lulu';
                $hotLimit = $isLulu ? self::LULU_CHANNEL_HOT_LIMIT : self::CHANNEL_HOT_LIMIT;

                $spotlight = $this->mangaPublicService->list(
                    ['per_page' => self::CHANNEL_SPOTLIGHT_LIMIT, 'order' => 'hits_month'],
                    $activeLang,
                    $identity,
                );
                $latest = $this->mangaPublicService->list(
                    ['per_page' => self::CHANNEL_LATEST_LIMIT, 'order' => 'time'],
                    $activeLang,
                    $identity,
                );
                $hot = $this->mangaPublicService->list(
                    ['per_page' => $hotLimit, 'order' => 'hits_week'],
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
                    'lang'            => $activeLang,
                    'page'            => ['canonical' => $canonical, 'alternates' => $alternates],
                    'trace_id'        => (string) $this->request->traceId,
                    'module'          => 'manga',
                    'spotlight_items' => $spotlight['items'],
                    'latest_items'    => $latest['items'],
                    'hot_items'       => $hot['items'],
                    'type_root'       => $this->firstTypeRoot(12, $activeLang),
                    'type_items'      => $this->channelTypeItems(12, $activeLang, $identity, $isLulu),
                ];

                return [
                    'response' => ThemeRenderer::render($this->app, 'manga/index', $data),
                    'tags'     => [PageCacheInvalidator::HOME_TAG],
                ];
            },
        );
    }

    public function show(int $id, string $lang = ''): Response
    {
        $activeLang = $this->resolveLang($lang);

        $identity = ClientIdentity::resolve($this->request, $this->userAuthService);

        return PageCacheGate::remember(
            $this->app,
            $this->pageCacheService,
            $activeLang,
            '/manga/' . $id,
            'detail',
            [],
            ClientIdentity::parseUserId($identity) !== 0,
            function () use ($id, $activeLang, $identity): array {
                $page = $this->mangaPublicService->webMangaPage($id, $activeLang, $identity);
                if ($page === null) {
                    if (ThemeDesignPreviewStubs::active($this->request)) {
                        $page = ThemeDesignPreviewStubs::mangaPage($id);
                    } else {
                        abort(404);
                    }
                }

                /** @var array{manga: array<string, mixed>, type: array<string, mixed>} $page */
                $rawAlias    = isset($page['manga']['en']) && is_string($page['manga']['en']) ? $page['manga']['en'] : null;
                $contentPath = $this->urlRuleService->build('manga', [
                    'id' => $id,
                    'en' => $this->urlRuleService->resolveAlias('manga', $id, $rawAlias),
                ]);
                $canonical = $activeLang === $this->mangaPublicService->defaultLang()
                    ? $contentPath
                    : '/' . $activeLang . $contentPath;
                $data = $this->baseData($id, $activeLang, $canonical, $contentPath);
                $data = array_merge($data, ['manga' => $page['manga'], 'type' => $page['type'], 'seo_ai' => $this->seoAiEnabled() ? $this->seoAiService->find(8, $id, $activeLang) : null]);

                // 漫画详情密码未验证时渲染 `manga/detail_pwd`（与 vod/art 的 #805 口径一致）：设了密码的详情页是否可见
                // 取决于访问者身份，不进页面缓存。
                $password = $this->mangaPublicService->detailPassword($id, $activeLang, $identity);
                if ($password !== null && $password['pending']) {
                    $template         = 'manga/detail_pwd';
                    $data['password'] = ['url' => $password['url'], 'text' => $password['text']];
                } else {
                    // v10 `Manga::detail()` 固定 `manga/detail`，不读 `manga_tpl` 也不读分类 `type_tpl_detail`。
                    $template = 'manga/detail';
                }

                return [
                    'response'  => ThemeRenderer::render($this->app, $template, $data),
                    'cacheable' => $password === null,
                    'tags'      => [
                        PageCacheInvalidator::contentTag('manga', $id),
                        PageCacheInvalidator::categoryTag('manga', (int) $page['type']['id']),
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

    public function chapter(int $id, int $sid, int $nid, string $lang = ''): Response
    {
        $activeLang = $this->resolveLang($lang);

        $identity = ClientIdentity::resolve($this->request, $this->userAuthService);

        return PageCacheGate::remember(
            $this->app,
            $this->pageCacheService,
            $activeLang,
            '/manga/' . $id . '/' . $sid . '/' . $nid,
            'detail',
            [],
            ClientIdentity::parseUserId($identity) !== 0,
            function () use ($id, $sid, $nid, $activeLang, $identity): array {
                $result = $this->mangaPublicService->webMangaChapterPage($id, $sid, $nid, $activeLang, $identity);
                if ($result === null) {
                    if (ThemeDesignPreviewStubs::active($this->request)) {
                        $result = ThemeDesignPreviewStubs::mangaChapterPage($id, $sid, $nid);
                    } else {
                        abort(404);
                    }
                }

                /** @var array{manga: array<string, mixed>, type: array<string, mixed>, chapter: array<string, mixed>} $result */
                $rawAlias    = isset($result['manga']['en']) && is_string($result['manga']['en']) ? $result['manga']['en'] : null;
                $chapterPath = $this->urlRuleService->build('manga_chapter', [
                    'id'  => $id,
                    'sid' => $sid,
                    'nid' => $nid,
                    'en'  => $this->urlRuleService->resolveAlias('manga', $id, $rawAlias),
                ]);
                $defaultLang = $this->mangaPublicService->defaultLang();
                $canonical   = $activeLang === $defaultLang ? $chapterPath : '/' . $activeLang . $chapterPath;

                $data = $this->baseData($id, $activeLang, $canonical, $chapterPath);
                $data = array_merge($data, ['manga' => $result['manga'], 'type' => $result['type'], 'chapter' => $result['chapter']]);
                // ：同 Art::page()，阅读页显式补 popedom，避免模板兜底成「可读」。
                // 按话计价时整篇 `access_restricted` 在没有全部购买时恒为 true，
                // 必须用当前话的 `chapter.restricted`，否则买完这一话门闸仍在。
                $data['popedom'] = PbReadPopedom::fromContent(
                    $result['manga'],
                    ($result['chapter']['restricted'] ?? null) === true,
                );
                $data['obj']   = $result['manga'];
                $data['param'] = ['sid' => $sid, 'nid' => $nid];

                // 漫画详情密码未验证时，阅读页同样出密码门（与详情页共用 `manga/detail_pwd` 与
                // `POST /api/mangas/{id}/password`；解锁维度同为 `manga/view`）。设了密码的页不进页面缓存。
                $password = $this->mangaPublicService->detailPassword($id, $activeLang, $identity);
                if ($password !== null && $password['pending']) {
                    $data['password'] = ['url' => $password['url'], 'text' => $password['text']];

                    return [
                        'response'  => ThemeRenderer::render($this->app, 'manga/detail_pwd', $data),
                        'cacheable' => false,
                        'tags'      => [
                            PageCacheInvalidator::contentTag('manga', $id),
                            PageCacheInvalidator::categoryTag('manga', (int) $result['type']['id']),
                            PageCacheInvalidator::HOME_TAG,
                        ],
                    ];
                }

                return [
                    'response' => ThemeRenderer::render($this->app, 'manga/chapter', $data),
                    'tags'     => [
                        PageCacheInvalidator::contentTag('manga', $id),
                        PageCacheInvalidator::categoryTag('manga', (int) $result['type']['id']),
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
    private function baseData(int $id, string $activeLang, string $canonical, string $contentPath): array
    {
        $enabledLangs = (array) $this->configService->get('lang')['enabled'];
        $defaultLang  = $this->mangaPublicService->defaultLang();

        $translatedLangs = $this->mangaPublicService->translatedLangs($id);

        $alternates = [];
        foreach ($translatedLangs as $altLang) {
            if (!in_array($altLang, $enabledLangs, true)) {
                continue;
            }
            $alternates[] = [
                'lang' => $altLang,
                'href' => $altLang === $defaultLang ? $contentPath : '/' . $altLang . $contentPath,
            ];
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
     * 频道页分类段：优先子分类，否则顶级；`$withItems`（仅 lulu）时每类挂约 12 条；最多 16 类。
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
                        $listed = $this->mangaPublicService->list(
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
                $listed = $this->mangaPublicService->list(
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
