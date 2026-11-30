<?php

declare(strict_types=1);

namespace app\web\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\PageCacheInvalidator;
use app\common\service\PageCacheService;
use app\common\service\SearchService;
use app\common\service\UserAuthService;
use app\common\service\VodPublicService;
use app\common\util\ClientIdentity;
use app\common\util\ClientIp;
use app\common\util\PageCacheGate;
use app\common\util\ThemeRenderer;
use app\common\util\VerifyWall;
use app\web\controller\concern\AssertsPopedom;
use app\web\controller\concern\ResolvesPageContext;
use think\App;
use think\exception\HttpException;
use think\Response;

/**
 * 分集剧情频道：
 *
 * - `/plot`：有分集剧情（`has_plot=1`）的影片列表，更新时间倒序、每页 30 条（v10 `{maccms:vod num="30" paging="yes" plot="1" order="desc" by="sort"}`，
 *   `sort` 不在 v10 排序白名单内、落回 `time`）；
 * - `/plot/search?wd=`：同一份列表加关键词（片名/别名包含）；
 * - `/plot/{id}`：影片详情数据（含 `vod.plots` 分集剧情），影片不存在 404。
 *
 * v10 的 `rss` 动作由 `ContentRss` 承接（`/plot/rss/{id}`，）。
 *
 * `/plot` 与 `/plot/{id}` 走页面缓存：v10 是 `Make.php::plot_index()`/`plot_info()` 生成的静态页，v11 对应「页面缓存 +
 * 定时预热」（页型 `plot_index`/`plot`）。`/plot/search` 带关键词、要记搜索日志，不缓存。
 */
final class Plot extends BaseController
{
    use AssertsPopedom;
    use ResolvesPageContext;

    public const PER_PAGE = 30;

    public function __construct(
        App $app,
        private readonly VodPublicService $vodPublicService,
        private readonly ConfigService $configService,
        private readonly UserAuthService $userAuthService,
        private readonly SearchService $searchService,
        private readonly PageCacheService $pageCacheService,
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
            '/plot',
            'category',
            ['page'],
            ClientIdentity::parseUserId($identity) !== 0,
            fn (): array => ['response' => $this->listPage($lang, '/plot', 'plot/index', null), 'tags' => [PageCacheInvalidator::HOME_TAG]],
        );
    }

    /**
     * ：照 v10 `Plot::search()`（`application/index/controller/Plot.php:20-27`）先 `check_search()`
     * 再 `SearchService::logFromParam(1, $param)`——搜索开关、第 1 页提交频率、`search.verify` 与 `/search` 同口径，
     * 关键词记入搜索日志（mid=1）。
     */
    public function search(string $lang = ''): Response
    {
        $activeLang = $this->resolveLang($lang);
        $wd         = $this->request->get('wd', '');
        $wd         = is_string($wd) ? trim($wd) : '';
        $user       = $this->userAuthService->resolveRequestUser($this->request);

        try {
            $this->searchService->assertWebSearchAllowed(
                $user === null ? 'ip:' . ClientIp::rateLimitBucket(ClientIp::resolve($this->request)) : 'u:' . $user->id,
                max(1, (int) $this->request->get('page', 1)),
                // ：`plot/ajax_search` 片段接口照 v10 `check_search($param, 1)` 不要求验证。
                $this->request->ajaxTemplate !== null,
                VerifyWall::token($this->request, 'search'),
            );
        } catch (ApiException $e) {
            // ：v10 `check_search()` 未验证时渲染 `public/verify`。
            if ($e->code() === ErrorCode::SearchVerificationRequired && ($wall = VerifyWall::page($this->app, 'search', $activeLang)) !== null) {
                return $wall;
            }
            throw new HttpException($e->code()->httpStatus(), headers: $e->headers());
        }

        $this->searchService->logWebKeyword($wd, 'vod', $activeLang, $user === null ? 0 : (int) $user->id);

        return $this->listPage($lang, '/plot/search', 'plot/search', $wd);
    }

    public function show(int $id, string $lang = ''): Response
    {
        $activeLang = $this->resolveLang($lang);
        $identity   = ClientIdentity::resolve($this->request, $this->userAuthService);

        // （同 `Vod::show()`）：会员组详情权限必须在读页面缓存之前判定（v10 `check_user_popedom()` 早于 `load_page_cache()`）——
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
            '/plot/' . $id,
            'detail',
            [],
            ClientIdentity::parseUserId($identity) !== 0,
            function () use ($id, $activeLang, $identity): array {
                $page = $this->vodPublicService->webVodPage($id, $activeLang, $identity);
                if ($page === null) {
                    abort(404);
                }

                /** @var array{vod: array<string, mixed>, type: array<string, mixed>} $page */
                // ：v10 `Plot::detail()` 走 `label_vod_detail()`，列 2 详情权限。
                $this->assertPopedom($identity, (int) $page['type']['id'], 'detail');

                return [
                    'response' => ThemeRenderer::render($this->app, 'plot/detail', $this->pageContext($activeLang, '/plot/' . $id) + [
                        'module' => 'plot',
                        'vod'    => $page['vod'],
                        'type'   => $page['type'],
                    ]),
                    'tags' => [
                        PageCacheInvalidator::contentTag('vod', $id),
                        PageCacheInvalidator::categoryTag('vod', (int) $page['type']['id']),
                        PageCacheInvalidator::HOME_TAG,
                    ],
                ];
            },
        );
    }

    private function listPage(string $lang, string $path, string $template, ?string $wd): Response
    {
        $activeLang = $this->resolveLang($lang);
        $identity   = ClientIdentity::resolve($this->request, $this->userAuthService);
        $page       = max(1, (int) $this->request->get('page', 1));

        $query = ['plot' => '1', 'order' => 'time', 'page' => $page, 'per_page' => self::PER_PAGE];
        if ($wd !== null && $wd !== '') {
            $query['wd'] = $wd;
        }

        try {
            $result = $this->vodPublicService->list($query, $activeLang, $identity);
        } catch (ApiException $e) {
            throw new HttpException($e->code()->httpStatus());
        }

        return ThemeRenderer::render($this->app, $template, $this->pageContext($activeLang, $path, $page) + [
            'module'       => 'plot',
            'channel_base' => $path,
            'wd'           => $wd ?? '',
            'items'        => $result['items'],
            'pagination'   => $this->paginationOf($result),
        ]);
    }
}
