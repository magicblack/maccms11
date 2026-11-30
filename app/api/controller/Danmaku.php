<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\social\DanmakuService;
use app\common\service\social\ReportOutcome;
use app\common\service\UserAuthService;
use app\common\util\ApiResponse;
use app\common\util\ClientIdentity;
use app\common\util\ClientIp;
use app\common\validate\DanmakuCreateValidate;
use app\common\validate\DanmakuListValidate;
use think\App;
use think\Response;

/**
 * 前台弹幕（docs/contracts/openapi.yaml api-danmaku 标签，阶段 9「互动与
 * 社交」计划任务包 9D）。只做「校验形状 → 调用 Service → 出参」，业务规则
 * 全部在 `app\common\service\social\DanmakuService`。
 */
final class Danmaku extends BaseController
{
    public function __construct(
        App $app,
        private readonly DanmakuService $danmakuService,
        private readonly UserAuthService $userAuthService,
    ) {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, DanmakuListValidate::class);

        if (array_diff_key($query, ['vod_id' => true, 'sid' => true, 'nid' => true, 'limit' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return ApiResponse::ok($this->danmakuService->list($query), (string) $this->request->traceId);
    }

    /**
     * DPlayer 播放器约定的弹幕格式（`{"code":1,"data":[[...],...]}`），是
     * 第三方播放器直接消费的固定契约，不套用本站 `ApiResponse` 信封（同
     * `Provide::show()` 对 `at=xml` 走 `Response::create()` 而不是
     * `ApiResponse` 的既定分工，见 `app\api\controller\Provide`）。
     */
    public function dplayer(): Response
    {
        $query = $this->request->get();
        $this->validate($query, DanmakuListValidate::class);

        if (array_diff_key($query, ['vod_id' => true, 'sid' => true, 'nid' => true, 'limit' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = $this->danmakuService->dplayer($query);

        // 注意：`Response::create($data, 'json')` 的 `json` 响应类型会自己对
        // `$data` 做一次 `json_encode()`（`think\response\Json::output()`），
        // 这里必须传原始数组，不能像 `Provide::show()` 的 `at=xml` 那样先手动
        // `json_encode()` 一遍再传字符串进去——否则会被二次编码成"一个内容是
        // JSON 字符串的 JSON 字符串"，客户端解析一次后拿到的还是字符串而不是
        // 对象/数组（本任务包测试 `ApiDanmakuHttpTest.php` 曾实际踩中过这个
        // 二次编码 bug，断言 dplayer 返回值形状时发现）。
        return Response::create($result, 'json')
            ->header(['X-Trace-Id' => (string) $this->request->traceId]);
    }

    public function store(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, DanmakuCreateValidate::class);

        if (array_diff_key($data, ['vod_id' => true, 'sid' => true, 'nid' => true, 'play_time' => true, 'type' => true, 'color' => true, 'text' => true, 'name' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $user     = $this->userAuthService->resolveRequestUser($this->request);
        $ip       = ClientIp::resolve($this->request);
        $identity = ClientIdentity::resolve($this->request, $this->userAuthService);

        $result = $this->danmakuService->send($user, $ip, $identity, $data);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * 照 v10：举报要求登录；同一会员对同一目标 24 小时内重复举报是幂等成功
     * （204，不重复计数）；目标已被处理（`status!=1`）仍按 404，与不存在同一出口。
     */
    public function report(int $id): Response
    {
        $user = $this->userAuthService->resolveRequestUser($this->request);
        $ip   = ClientIp::resolve($this->request);

        if ($this->danmakuService->report($id, $user, $ip) === ReportOutcome::Closed) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return ApiResponse::noContent((string) $this->request->traceId);
    }
}
