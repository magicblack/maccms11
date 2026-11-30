<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ContentListApiGuard;
use app\common\service\ContentVoteService;
use app\common\service\UserAuthService;
use app\common\service\WebsiteCounterService;
use app\common\service\WebsitePublicService;
use app\common\util\ApiResponse;
use app\common\util\ClientIdentity;
use app\common\util\ClientIp;
use app\common\util\ContentVoteHttpCookies;
use app\common\validate\DiggRequestValidate;
use app\common\validate\ScoreRequestValidate;
use app\common\validate\WebsitePublicListValidate;
use think\App;
use think\facade\Lang;
use think\Response;

/**
 * 公开网址导航查询与计数接入（docs/contracts/openapi.yaml api-website
 * 标签，阶段 4D「前台与计数」计划）。无需鉴权；只做「校验形状 → 调用
 * Service → 出参」，具体业务规则在 `app\common\service\WebsitePublicService`
 * （查询/筛选/排序、可见性）与 `app\common\service\WebsiteCounterService`
 * （点击/带回流量计数，成功一律 204 无响应体，暂不限流——刷量防护留待
 * 阶段 7 风控）。`digg()`/`score()`（阶段 19 任务包 P1-12「跨模块搜索与
 * 顶踩评分扩展」）：均无需登录（游客/登录会员均可，去重口径不同），成功
 * 一律 204 无响应体（计数变化走异步缓冲），规则在
 * `app\common\service\ContentVoteService`，写法同
 * `app\api\controller\Vod::digg()`/`score()`。
 */
final class Website extends BaseController
{
    public function __construct(
        App $app,
        private readonly WebsitePublicService $websitePublicService,
        private readonly WebsiteCounterService $websiteCounterService,
        private readonly UserAuthService $userAuthService,
        private readonly ContentVoteService $contentVote,
    ) {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, WebsitePublicListValidate::class);
        // ：`content_list.api_page_guard` 开启时按 v10 `ajax/data` 钳制页码与每页条数（出厂关闭）。
        $query = $this->app->make(ContentListApiGuard::class)->apply($query);

        $lang   = Lang::getLangSet();
        $result = $this->websitePublicService->list($query, $lang);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId)
            ->header(['Content-Language' => $lang]);
    }

    public function show(int $id): Response
    {
        $lang   = Lang::getLangSet();
        $detail = $this->websitePublicService->detail($id, $lang);

        return ApiResponse::ok($detail, (string) $this->request->traceId)
            ->header(['Content-Language' => $lang]);
    }

    public function hit(int $id): Response
    {
        return ApiResponse::ok($this->websiteCounterService->hit($id), (string) $this->request->traceId);
    }

    public function visit(int $id): Response
    {
        $url = $this->request->post('url', '');
        if (!is_string($url) || mb_strlen($url) > 2048) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $this->websiteCounterService->visit($id, ClientIp::resolve($this->request), trim($url));

        return ApiResponse::noContent((string) $this->request->traceId);
    }

    public function digg(int $id): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, DiggRequestValidate::class);

        if (array_diff_key($data, ['direction' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $user     = $this->userAuthService->resolveRequestUser($this->request);
        $identity = ClientIdentity::resolve($this->request, $this->userAuthService);
        $delta    = $this->contentVote->digg('website', $id, (string) $data['direction'], $user, $identity);

        $response = ApiResponse::noContent((string) $this->request->traceId);
        if ($delta['up'] !== 0 || $delta['down'] !== 0) {
            $response = ContentVoteHttpCookies::attachDiggCookie($response, 'website', $id);
        }

        return $response;
    }

    public function score(int $id): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, ScoreRequestValidate::class);

        if (array_diff_key($data, ['score' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $user     = $this->userAuthService->resolveRequestUser($this->request);
        $identity = ClientIdentity::resolve($this->request, $this->userAuthService);
        $this->contentVote->score('website', $id, (int) $data['score'], $user, $identity);

        return ApiResponse::noContent((string) $this->request->traceId);
    }
}
