<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\service\UserRecordService;
use app\common\util\ApiResponse;
use app\common\validate\AdminUserRecordsListValidate;
use app\common\validate\UserRecordIdsValidate;
use think\App;
use think\Response;

/**
 * 后台会员行为记录只读列表 + 批量删除（阶段 18「部署编排」计划任务包
 * 18S，前端缺口 #3）：对应 v10 会员日志 `ulog`（v11 表名 `user_record`，
 * 收藏/播放记录/评分/想看），**不是** 17E 访问风控日志（`AccessLog`
 * 控制器，口径不同：17E 是按请求抽样的风控日志）。权限点
 * `user_record.read`/`user_record.delete`。只做「校验形状 → 调用
 * Service → 出参」，业务逻辑全部在 `app\common\service\UserRecordService`。
 *
 * 未知查询键一律 422 由 `Service::assertNoUnknownKeys()` 负责（同该类
 * 前台 `list()`/`clear()` 既定写法，本控制器不重复做一遍）。
 */
final class UserRecord extends BaseController
{
    public function __construct(App $app, private readonly UserRecordService $userRecordService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, AdminUserRecordsListValidate::class);

        $result = $this->userRecordService->adminList($query);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }

    /**
     * `DELETE /admin/user-records`：`{ids: int[]}`，**不提供 `{all: true}`**
     * （阶段 18 计划「范围外」一节）。
     */
    public function destroy(): Response
    {
        $data = (array) $this->request->delete();
        $this->validate($data, UserRecordIdsValidate::class);

        $deleted = $this->userRecordService->adminDelete(array_map('intval', (array) $data['ids']));

        return ApiResponse::ok(['deleted' => $deleted], (string) $this->request->traceId);
    }
}
