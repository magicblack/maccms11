<?php

declare(strict_types=1);

namespace app\web\controller;

use app\BaseController;
use app\common\exception\ApiException;
use app\common\service\ArtPublicService;
use app\common\service\ConfigService;
use app\common\service\MangaPublicService;
use app\common\service\pagebuilder\PageRegistry;
use app\common\service\PageCacheInvalidator;
use app\common\service\PageCacheService;
use app\common\service\TypeService;
use app\common\service\UserAuthService;
use app\common\service\VodPublicService;
use app\common\util\CatalogListPerPage;
use app\common\util\ClientIdentity;
use app\common\util\ContentListQuery;
use app\common\util\PageCacheGate;
use app\common\util\ThemeRenderer;
use app\common\validate\ArtPublicListValidate;
use app\common\validate\MangaPublicListValidate;
use app\common\validate\VodPublicListValidate;
use think\App;
use think\exception\HttpException;
use think\exception\ValidateException;
use think\Response;

/**
 * v10 模块筛选列表（`vod/show`、`art/show`、`manga/show`）：全站/模块级筛选，不限定具体分类 id。
 */
final class ModuleShow extends BaseController
{
    /**
     * @var array<string, array{mid: int, template: string, validate: class-string, keys: array<int, string>}>
     */
    private const MODULES = [
        'vod' => [
            'mid'      => 1,
            'template' => 'vod/show',
            'validate' => VodPublicListValidate::class,
            'keys'     => [
                'area', 'vod_lang', 'year', 'state', 'version', 'letter', 'class', 'tag',
                'author', 'is_vip', 'age_rating', 'level', 'order', 'page', 'per_page',
                'actor', 'director', 'wd', 'sort', 'ids', 'tid', 'isend', 'name',
            ],
        ],
        'art' => [
            'mid'      => 2,
            'template' => 'art/show',
            'validate' => ArtPublicListValidate::class,
            'keys'     => [
                'letter', 'class', 'tag', 'author', 'level', 'order', 'page', 'per_page',
                'wd', 'sort', 'ids', 'tid', 'name',
            ],
        ],
        'manga' => [
            'mid'      => 12,
            'template' => 'manga/show',
            'validate' => MangaPublicListValidate::class,
            'keys'     => [
                'letter', 'class', 'tag', 'author', 'is_vip', 'age_rating', 'level', 'order',
                'page', 'per_page', 'wd', 'sort', 'ids', 'tid', 'name',
            ],
        ],
    ];

    public function __construct(
        App $app,
        private readonly ConfigService $configService,
        private readonly UserAuthService $userAuthService,
        private readonly PageCacheService $pageCacheService,
        private readonly TypeService $typeService,
        private readonly VodPublicService $vodPublicService,
        private readonly ArtPublicService $artPublicService,
        private readonly MangaPublicService $mangaPublicService,
    ) {
        parent::__construct($app);
    }

    public function vod(string $lang = ''): Response
    {
        return $this->render('vod', $lang);
    }

    public function art(string $lang = ''): Response
    {
        return $this->render('art', $lang);
    }

    public function manga(string $lang = ''): Response
    {
        return $this->render('manga', $lang);
    }

    private function render(string $module, string $lang): Response
    {
        if (!isset(self::MODULES[$module])) {
            abort(404);
        }

        $meta       = self::MODULES[$module];
        $activeLang = $this->resolveLang($lang);
        $identity   = ClientIdentity::resolve($this->request, $this->userAuthService);
        $cachePath  = '/' . $module . '/show';
        $queryKeys  = $meta['keys'];

        /** @var array<string, mixed> $get */
        $get          = $this->request->get();
        $perPageGiven = array_key_exists('per_page', $get) && $get['per_page'] !== '' && $get['per_page'] !== null;

        /** @var array<string, mixed> $rawQuery */
        $rawQuery = ContentListQuery::normalizeV10ListParams(
            CatalogListPerPage::ensureInQuery($this->request, $get),
        );
        unset($rawQuery['type_id']);
        $rawQuery = array_intersect_key($rawQuery, array_flip($queryKeys));

        // lulu 列表网格为 2/3/4/6 列；未显式传 per_page 时用 24（不改全局 CatalogListPerPage）。
        $pack = is_string($this->request->activeTemplatePack ?? null) ? (string) $this->request->activeTemplatePack : '';
        if (!$perPageGiven && $pack === 'lulu') {
            $rawQuery['per_page'] = 24;
            $this->request->withGet(array_merge($this->request->get(), ['per_page' => 24]));
        }

        return PageCacheGate::remember(
            $this->app,
            $this->pageCacheService,
            $activeLang,
            $cachePath,
            'category',
            $queryKeys,
            ClientIdentity::parseUserId($identity) !== 0,
            function () use ($module, $meta, $activeLang, $identity, $rawQuery, $cachePath): array {
                $defaultLang  = (string) $this->configService->get('lang')['default'];
                $enabledLangs = (array) $this->configService->get('lang')['enabled'];
                $canonical    = $activeLang === $defaultLang ? $cachePath : '/' . $activeLang . $cachePath;

                try {
                    $this->validate($rawQuery, $meta['validate']);
                } catch (ValidateException) {
                    throw new HttpException(422);
                }

                try {
                    $content = match ($module) {
                        'vod'   => $this->vodPublicService->list($rawQuery, $activeLang, $identity),
                        'art'   => $this->artPublicService->list($rawQuery, $activeLang, $identity),
                        default => $this->mangaPublicService->list($rawQuery, $activeLang, $identity),
                    };
                } catch (ApiException $e) {
                    throw new HttpException($e->code()->httpStatus());
                }

                $alternates = [];
                foreach ($enabledLangs as $altLang) {
                    $alternates[] = [
                        'lang' => $altLang,
                        'href' => $altLang === $defaultLang ? $cachePath : '/' . $altLang . $cachePath,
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
                    'module'       => $module,
                    'type'         => $this->channelTypeRow($meta['mid']),
                    'children'     => $this->channelTypeChildren($meta['mid'], $activeLang),
                    'parent'       => null,
                    'channel_base' => $cachePath,
                    'items'        => $content['items'],
                    'pagination'   => [
                        'page'        => $content['page'],
                        'per_page'    => $content['per_page'],
                        'total'       => $content['total'],
                        'total_pages' => $content['per_page'] > 0 ? (int) ceil($content['total'] / $content['per_page']) : 0,
                    ],
                ];

                $requireTwig = PageRegistry::shouldPublishCompileRoute($meta['template']);
                // ：PB 主题的 `<模块>/show` 编译在 `type/index` 里（`type.id` 为 0、按 `type.mid` 分支）；page 仍记逻辑页面
                $template = ThemeRenderer::runtimeTemplateFor($this->app, $meta['template']);

                return [
                    'response' => ThemeRenderer::render($this->app, $template, $data, $requireTwig, $meta['template']),
                    'tags'     => [PageCacheInvalidator::HOME_TAG],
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
    private function channelTypeRow(int $mid): array
    {
        return [
            'id'        => 0,
            'pid'       => 0,
            'mid'       => $mid,
            'name'      => '',
            'en'        => '',
            'seo_title' => '',
            'seo_key'   => '',
            'seo_des'   => '',
        ];
    }

    /**
     * @return array<int, array{id: int, en: string, name: string}>
     */
    private function channelTypeChildren(int $mid, string $lang): array
    {
        $items = [];

        foreach ($this->typeService->publicTree($mid, $lang) as $top) {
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
