<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\task\TaskService;
use app\common\util\ApiResponse;
use app\common\validate\AdminTaskLogsListValidate;
use app\common\validate\TaskLogIdsValidate;
use think\App;
use think\Response;

/**
 * 后台任务记录只读列表 + 批量删除（阶段 18「部署编排」计划任务包 18S，
 * 前端缺口 #2）：`task_log`（`TaskService` 一直在写，此前一直没有后台
 * 查询/删除入口）。权限点 `task_log.read`/`task_log.delete`。只做
 * 「校验形状 → 调用 Service → 出参」，业务逻辑全部在
 * `app\common\service\task\TaskService`。
 *
 * 列表出现登记之外的查询键一律 422（同 `admin\controller\AccessLog::index()`
 * 既定写法）。
 */
final class TaskLog extends BaseController
{
    private const LIST_KNOWN_KEYS = [
        'user_id'  => true,
        'task_id'  => true,
        'status'   => true,
        'from'     => true,
        'to'       => true,
        'page'     => true,
        'per_page' => true,
    ];

    public function __construct(App $app, private readonly TaskService $taskService)
    {
        parent::__construct($app);
    }

    public function index(): Response
    {
        $query = $this->request->get();
        $this->validate($query, AdminTaskLogsListValidate::class);

        if (array_diff_key($query, self::LIST_KNOWN_KEYS) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = $this->taskService->adminListLogs($query);

        return ApiResponse::paginated($result['items'], $result['page'], $result['per_page'], $result['total'], (string) $this->request->traceId);
    }

    /**
     * `DELETE /admin/task-logs`：`{ids: int[]}`，**不提供 `{all: true}`**
     * （阶段 18 计划「范围外」一节）。
     */
    public function destroy(): Response
    {
        $data = (array) $this->request->delete();
        $this->validate($data, TaskLogIdsValidate::class);

        $deleted = $this->taskService->adminDeleteLogs(array_map('intval', (array) $data['ids']));

        return ApiResponse::ok(['deleted' => $deleted], (string) $this->request->traceId);
    }
}
