<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\social\DanmakuService;
use app\common\util\ApiResponse;
use app\common\util\BatchDeleteTarget;
use app\common\validate\DanmakuAdminListValidate;
use app\common\validate\DanmakuIdsValidate;
use think\App;
use think\Response;

/**
 * 后台弹幕管理（docs/contracts/openapi.yaml admin-danmaku 标签，阶段 9
 * 「互动与社交」计划任务包 9D），权限点 `danmaku.read`/`danmaku.update`/
 * `danmaku.delete`。只做「校验形状 → 调用 Service → 出参」，业务规则全部在
 * `app\common\service\social\DanmakuService`。
 */
final class Danmaku extends BaseController
{
    public function __construct(App $app, private readonly DanmakuService $danmakuService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, DanmakuAdminListValidate::class);

        if (array_diff_key($query, ['vod_id' => true, 'sid' => true, 'nid' => true, 'status' => true, 'report' => true, 'keyword' => true, 'user_id' => true, 'page' => true, 'per_page' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = $this->danmakuService->adminList($query);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }

    public function audit(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, DanmakuIdsValidate::class);

        $count = $this->danmakuService->audit(array_map('intval', (array) $data['ids']));

        return ApiResponse::ok(['updated' => $count], (string) $this->request->traceId);
    }

    public function block(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, DanmakuIdsValidate::class);

        $count = $this->danmakuService->block(array_map('intval', (array) $data['ids']));

        return ApiResponse::ok(['updated' => $count], (string) $this->request->traceId);
    }

    public function destroy(): Response
    {
        // ：`{ids}` 或 `{all:true}`（v10 `admin/controller/Danmaku.php:64-82` 的 `all=1` 一键清空）。
        $count = $this->danmakuService->delete(BatchDeleteTarget::parse((array) $this->request->delete()));

        return ApiResponse::ok(['deleted' => $count], (string) $this->request->traceId);
    }
}
