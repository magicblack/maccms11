<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ContentListApiGuard;
use app\common\service\ContentVoteService;
use app\common\service\TopicCounterService;
use app\common\service\TopicPublicService;
use app\common\service\UserAuthService;
use app\common\util\ApiResponse;
use app\common\util\ClientIdentity;
use app\common\util\ContentVoteHttpCookies;
use app\common\validate\DiggRequestValidate;
use app\common\validate\ScoreRequestValidate;
use app\common\validate\TopicDetailValidate;
use app\common\validate\TopicPublicListValidate;
use app\common\validate\TopicRecommendValidate;
use think\App;
use think\facade\Lang;
use think\Response;

/**
 * 公开专题查询与计数接入（docs/contracts/openapi.yaml api-topic 标签，
 * 阶段 4D「前台与计数」计划）。无需鉴权；只做「校验形状 → 调用 Service →
 * 出参」，具体业务规则（含 4D-2「关联内容合并」）在
 * `app\common\service\TopicPublicService`，点击计数在
 * `app\common\service\TopicCounterService`（成功一律 204 无响应体，暂不
 * 限流——刷量防护留待阶段 7 风控）。`digg()`/`score()`（阶段 19 任务包
 * P1-12「跨模块搜索与顶踩评分扩展」）：均无需登录（游客/登录会员均可，
 * 去重口径不同），成功一律 204 无响应体（计数变化走异步缓冲），规则在
 * `app\common\service\ContentVoteService`，写法同
 * `app\api\controller\Vod::digg()`/`score()`。
 */
final class Topic extends BaseController
{
    public function __construct(
        App $app,
        private readonly TopicPublicService $topicPublicService,
        private readonly TopicCounterService $topicCounterService,
        private readonly UserAuthService $userAuthService,
        private readonly ContentVoteService $contentVote,
    ) {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, TopicPublicListValidate::class);
        // ：`content_list.api_page_guard` 开启时按 v10 `ajax/data` 钳制页码与每页条数（出厂关闭）。
        $query = $this->app->make(ContentListApiGuard::class)->apply($query);

        $lang   = Lang::getLangSet();
        $result = $this->topicPublicService->list($query, $lang);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId)
            ->header(['Content-Language' => $lang]);
    }

    /**
     * `GET /api/topics/recommend`（阶段 19「运维支撑与合规收尾」计划任务
     * 包 19M）：专题推荐位，规则见 `TopicPublicService::recommend()`。
     */
    public function recommend(): Response
    {
        $query = $this->request->get();
        $this->validate($query, TopicRecommendValidate::class);

        $lang   = Lang::getLangSet();
        $result = $this->topicPublicService->recommend($query, $lang);

        return ApiResponse::ok($result, (string) $this->request->traceId)
            ->header(['Content-Language' => $lang]);
    }

    public function show(int $id): Response
    {
        $query = $this->request->get();
        $this->validate($query, TopicDetailValidate::class);

        $lang   = Lang::getLangSet();
        $detail = $this->topicPublicService->detail($id, $query, $lang);

        return ApiResponse::ok($detail, (string) $this->request->traceId)
            ->header(['Content-Language' => $lang]);
    }

    public function hit(int $id): Response
    {
        return ApiResponse::ok($this->topicCounterService->hit($id), (string) $this->request->traceId);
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
        $delta    = $this->contentVote->digg('topic', $id, (string) $data['direction'], $user, $identity);

        $response = ApiResponse::noContent((string) $this->request->traceId);
        if ($delta['up'] !== 0 || $delta['down'] !== 0) {
            $response = ContentVoteHttpCookies::attachDiggCookie($response, 'topic', $id);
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
        $this->contentVote->score('topic', $id, (int) $data['score'], $user, $identity);

        return ApiResponse::noContent((string) $this->request->traceId);
    }
}
