<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ContentListApiGuard;
use app\common\service\ContentVoteService;
use app\common\service\PasswordUnlockService;
use app\common\service\playfail\PlayFailReportService;
use app\common\service\UserAuthService;
use app\common\service\VodCounterService;
use app\common\service\VodPublicService;
use app\common\util\ApiResponse;
use app\common\util\ClientIdentity;
use app\common\util\ClientIp;
use app\common\util\ContentVoteHttpCookies;
use app\common\validate\DiggRequestValidate;
use app\common\validate\PasswordVerifyValidate;
use app\common\validate\ScoreRequestValidate;
use app\common\validate\VodPlayFailValidate;
use app\common\validate\VodPublicListValidate;
use think\App;
use think\facade\Lang;
use think\Response;

/**
 * 公开影片查询与计数接入（docs/contracts/openapi.yaml api-vod 标签，阶段 2D
 * 「前台接口与计数」计划 2D1+2D2 节；阶段 6A「播放/阅读/下载流程」计划新增
 * 密码校验）。无需鉴权；只做「校验形状 → 调用 Service → 出参」，具体业务
 * 规则分别在几个 Service 里：
 * - `index()`/`show()`（2D2）：查询/筛选/排序语义、可见性、受限/版权片置空
 *   地址等规则在 `app\common\service\VodPublicService`。
 * - `hit()`（2D1）：点击计数，不限流（刷量防护留待阶段 7 风控，写进已知
 *   限制），成功一律 204 无响应体，规则在 `app\common\service\VodCounterService`。
 * - `playFail()`（2D1，阶段 12「后台管理全集」计划任务包 12C 独立审核
 *   裁定改造）：请求体只有 `sid`/`nid`/`event`（`vod_id` 在路径里），这里
 *   只做「路径 `vod_id` 拼回数组」这一层形状适配，判定（限流/线路存在性）
 *   与写入全部转给 `app\common\service\playfail\PlayFailReportService::report()`
 *   ——与 `POST /api/play-fails`（`app\api\controller\PlayFail::report()`）
 *   共用同一份限流桶与校验，不允许旧端点成为绕开新端点防滥用设计的后门。
 *   见该 Service 类文档的完整设计说明。
 * - `verifyPassword()`/`verifyPlayPassword()`/`verifyDownPassword()`（6A）：
 *   密码校验与解锁证据写入在 `app\common\service\PasswordUnlockService`；
 *   校验对象仍是游客可用的公开端点（无需登录），身份用
 *   `app\common\util\ClientIdentity`（登录会员／游客 IP）区分。
 * - `digg()`/`score()`（阶段 6C「顶踩与评分」计划）：顶踩/评分均无需登录
 *   （游客/登录会员均可，去重口径不同），成功一律 204 无响应体（计数变化
 *   走异步缓冲，不同步回显），规则在
 *   `app\common\service\ContentVoteService`。
 */
final class Vod extends BaseController
{
    public function __construct(
        App $app,
        private readonly VodPublicService $vodPublicService,
        private readonly VodCounterService $vodCounterService,
        private readonly PlayFailReportService $playFailReportService,
        private readonly PasswordUnlockService $passwordUnlock,
        private readonly UserAuthService $userAuthService,
        private readonly ContentVoteService $contentVote,
    ) {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, VodPublicListValidate::class);
        // ：`content_list.api_page_guard` 开启时按 v10 `ajax/data` 钳制页码与每页条数（出厂关闭）。
        $query = $this->app->make(ContentListApiGuard::class)->apply($query);

        $lang     = Lang::getLangSet();
        $identity = ClientIdentity::resolve($this->request, $this->userAuthService);
        $result   = $this->vodPublicService->list($query, $lang, $identity);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId)
            ->header(['Content-Language' => $lang]);
    }

    public function show(int $id): Response
    {
        $lang     = Lang::getLangSet();
        $identity = ClientIdentity::resolve($this->request, $this->userAuthService);
        $detail   = $this->vodPublicService->detail($id, $lang, $identity);

        return ApiResponse::ok($detail, (string) $this->request->traceId)
            ->header(['Content-Language' => $lang]);
    }

    public function hit(int $id): Response
    {
        return ApiResponse::ok($this->vodCounterService->hit($id), (string) $this->request->traceId);
    }

    public function playFail(int $id): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, VodPlayFailValidate::class);

        // 唯一的形状适配：路径里的 vod_id 拼回数组，交给
        // PlayFailReportService::report()（未知键拒绝、限流、线路存在性、
        // 写入全部在那里）。`array_merge` 里 `vod_id` 放在后面，即便请求体
        // 本身就带了个 `vod_id` 键（旧契约不允许，但防御性地处理一下），
        // 路径参数也始终优先，不给客户端留伪造空间。
        $this->playFailReportService->report(ClientIp::resolve($this->request), array_merge($data, ['vod_id' => $id]));

        return ApiResponse::noContent((string) $this->request->traceId);
    }

    public function verifyPassword(int $id): Response
    {
        return $this->verify($id, 'view');
    }

    public function verifyPlayPassword(int $id): Response
    {
        return $this->verify($id, 'play');
    }

    public function verifyDownPassword(int $id): Response
    {
        return $this->verify($id, 'down');
    }

    private function verify(int $id, string $type): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, PasswordVerifyValidate::class);

        // 契约 PasswordVerifyRequest 是 `additionalProperties: false`：
        // 只认 `pwd` 一个键，出现登记之外的键一律 422（与
        // `VodPlayFailValidate` 同款"未知顶层键拒绝"口径）。
        if (array_diff_key($data, ['pwd' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $identity = ClientIdentity::resolve($this->request, $this->userAuthService);
        $this->passwordUnlock->verify('vod', $type, $id, (string) $data['pwd'], $identity);

        return ApiResponse::ok(['unlocked' => true], (string) $this->request->traceId);
    }

    public function digg(int $id): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, DiggRequestValidate::class);

        // 契约 DiggRequest 是 `additionalProperties: false`：只认 `direction` 一个键。
        if (array_diff_key($data, ['direction' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $user     = $this->userAuthService->resolveRequestUser($this->request);
        $identity = ClientIdentity::resolve($this->request, $this->userAuthService);
        $delta    = $this->contentVote->digg('vod', $id, (string) $data['direction'], $user, $identity);

        $response = ApiResponse::noContent((string) $this->request->traceId);
        if ($delta['up'] !== 0 || $delta['down'] !== 0) {
            $response = ContentVoteHttpCookies::attachDiggCookie($response, 'vod', $id);
        }

        return $response;
    }

    public function score(int $id): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, ScoreRequestValidate::class);

        // 契约 ScoreRequest 是 `additionalProperties: false`：只认 `score` 一个键。
        if (array_diff_key($data, ['score' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $user     = $this->userAuthService->resolveRequestUser($this->request);
        $identity = ClientIdentity::resolve($this->request, $this->userAuthService);
        $this->contentVote->score('vod', $id, (int) $data['score'], $user, $identity);

        return ApiResponse::noContent((string) $this->request->traceId);
    }
}
