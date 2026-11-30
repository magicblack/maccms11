<?php

declare(strict_types=1);

namespace app\web\controller;

use app\BaseController;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\PageCacheInvalidator;
use app\common\service\PageCacheService;
use app\common\service\UserAuthService;
use app\common\service\VodPublicService;
use app\common\util\ClientIdentity;
use app\common\util\PageCacheGate;
use app\common\util\ThemeRenderer;
use app\web\controller\concern\ResolvesPageContext;
use think\App;
use think\exception\HttpException;
use think\Response;

/**
 * HTML 网站地图页 `/map`：
 * 全部分类的影片按更新时间倒序、每页 120 条分页（v10 `{maccms:vod num="120" paging='yes' type="all" order="desc" by="time"}`），
 * 带总数。数据与 `GET /api/vods?order=time` 同源。
 *
 * 走页面缓存：v10 的地图页是 `Make.php::map()` 生成的静态 `map.html`，v11 对应「页面缓存 + 定时预热」（页型 `map`）。
 * 失效标签 `HOME_TAG`，与影片列表页同口径（内容变动即失效）。
 */
final class Map extends BaseController
{
    use ResolvesPageContext;

    private const PER_PAGE = 120;

    public function __construct(
        App $app,
        private readonly VodPublicService $vodPublicService,
        private readonly ConfigService $configService,
        private readonly UserAuthService $userAuthService,
        private readonly PageCacheService $pageCacheService,
    ) {
        parent::__construct($app);
    }

    public function index(string $lang = ''): Response
    {
        $activeLang = $this->resolveLang($lang);
        $identity   = ClientIdentity::resolve($this->request, $this->userAuthService);
        $page       = max(1, (int) $this->request->get('page', 1));

        return PageCacheGate::remember(
            $this->app,
            $this->pageCacheService,
            $activeLang,
            '/map',
            'category',
            ['page'],
            ClientIdentity::parseUserId($identity) !== 0,
            function () use ($activeLang, $identity, $page): array {
                try {
                    $result = $this->vodPublicService->list(['order' => 'time', 'page' => $page, 'per_page' => self::PER_PAGE], $activeLang, $identity);
                } catch (ApiException $e) {
                    throw new HttpException($e->code()->httpStatus());
                }

                return [
                    'response' => ThemeRenderer::render($this->app, 'map/index', $this->pageContext($activeLang, '/map', $page) + [
                        'module'       => 'map',
                        'channel_base' => '/map',
                        'items'        => $result['items'],
                        'pagination'   => $this->paginationOf($result),
                    ]),
                    'tags' => [PageCacheInvalidator::HOME_TAG],
                ];
            },
        );
    }
}
