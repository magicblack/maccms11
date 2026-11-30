<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\Admin;
use app\common\service\data\DataReplaceTaskService;
use app\common\util\ApiResponse;
use app\common\validate\AdminDataReplacePreviewValidate;
use app\common\validate\AdminDataReplaceSubmitValidate;
use think\App;
use think\Response;

/**
 * 后台批量数据替换（`docs/contracts/admin-data-replace.md`，阶段 12
 * 「后台管理全集」计划任务包 12E，v11 取舍 5）：通用字段文字替换，
 * 白名单登记在 `app\common\service\data\DataFieldWhitelist`。业务逻辑
 * 全部在 `DataReplaceTaskService`，本控制器只做「校验形状 → 调用
 * Service → 出参」。
 *
 * `GET /admin/data-replace/:id` 同时承载 `POST /admin/batch-player`
 * 登记的任务（两者共用同一张状态机表 `data_replace_task`，`kind`
 * 字段区分），与 12D `GET /admin/database/backups/:id` 同时承载备份/
 * 还原两种任务是同一种写法。
 *
 * 权限点：预览/提交/查看详情统一用 `data.replace`（预览本身不改数据，
 * 但会暴露"哪些行会被命中"，与提交同一敏感度，不单独拆分）。
 */
final class DataReplace extends BaseController
{
    public function __construct(
        App $app,
        private readonly DataReplaceTaskService $taskService,
    ) {
        parent::__construct($app);
    }

    public function preview(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, AdminDataReplacePreviewValidate::class);

        $result = $this->taskService->previewGeneric(
            (string) $data['table'],
            (string) $data['field'],
            (string) $data['match_mode'],
            (string) $data['search'],
            self::filters($data),
            $this->isSuper(),
        );

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /** 可替换的表与字段（v10 `DataReplace::getFields`），可选 `?table=` 只看一张表。 */
    public function fields(): Response
    {
        $query = $this->request->get();
        if (array_diff_key($query, ['table' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $table = isset($query['table']) && is_string($query['table']) ? $query['table'] : null;
        $data  = ['items' => $this->taskService->listFields($table, $this->isSuper())];
        // ：超级管理员可替换任意表，多给一份全部表名供选择。
        if ($this->isSuper() && $table === null) {
            $data['all_tables'] = $this->taskService->allTables();
        }

        return ApiResponse::ok($data, (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, AdminDataReplaceSubmitValidate::class);

        /** @var Admin $admin */
        $admin = $this->request->authUser;

        $result = $this->taskService->submitGeneric(
            (string) $data['table'],
            (string) $data['field'],
            (string) $data['match_mode'],
            (string) $data['search'],
            (string) ($data['replace'] ?? ''),
            (string) $data['fingerprint'],
            (int) $admin->id,
            self::filters($data),
            $this->isSuper(),
        );

        return ApiResponse::ok($result, (string) $this->request->traceId, 201);
    }

    /**
     * ：可选的 `filters` 对象（id_min/id_max/type_id/where），形状校验在 Service。
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function filters(array $data): array
    {
        $filters = $data['filters'] ?? [];
        if (!is_array($filters)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $filters;
    }

    private function isSuper(): bool
    {
        $admin = $this->request->authUser;

        return $admin instanceof Admin && $admin->isSuperAdmin();
    }

    public function show(int $id): Response
    {
        return ApiResponse::ok($this->taskService->detail($id), (string) $this->request->traceId);
    }
}
