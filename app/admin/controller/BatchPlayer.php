<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\model\Admin;
use app\common\service\data\DataReplaceTaskService;
use app\common\util\ApiResponse;
use app\common\validate\AdminBatchPlayerPreviewValidate;
use app\common\validate\AdminBatchPlayerSubmitValidate;
use think\App;
use think\Response;

/**
 * 后台批量播放源 player/server 标识替换（`target` 默认 `all` 同时作用于播放源与下载源，
 * 与 v10 `BatchPlayer::replaceFrom` 一致，可选 `play`/`down` 只改其一；`docs/contracts/
 * admin-data-replace.md`，阶段 12「后台管理全集」计划任务包 12E，
 * v11 取舍 5）：把 `vod_play_source.flag`（播放器标识）或 `.server`
 * （播放服务器标识）批量从旧 `code` 换成新 `code`，用于重命名播放器/
 * 播放服务器、或迁移播放线路后同步更新历史数据。字段白名单固定为
 * `flag`/`server`，不与通用替换共用白名单（见
 * `app\common\service\data\DataFieldWhitelist`）。
 *
 * 任务登记后与 `POST /admin/data-replace` 共用同一张状态机表，进度/
 * 结果查询复用 `GET /admin/data-replace/:id`（见 `DataReplace::show()`
 * 文档），本控制器不重复一份查询端点。
 *
 * 权限点独立为 `data.batch_player`，不与 `data.replace` 共用——批量改
 * 播放源标识会直接影响全站播放线路的可用性，风险面与通用文字替换不同，
 * 与 12D 备份/还原分设独立权限点是同一取舍。
 */
final class BatchPlayer extends BaseController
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
        $this->validate($data, AdminBatchPlayerPreviewValidate::class);

        $result = $this->taskService->previewPlayer((string) $data['field'], (string) $data['old'], (string) ($data['target'] ?? 'all'));

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    public function store(): Response
    {
        $data = (array) $this->request->post();
        $this->validate($data, AdminBatchPlayerSubmitValidate::class);

        /** @var Admin $admin */
        $admin = $this->request->authUser;

        $result = $this->taskService->submitPlayer(
            (string) $data['field'],
            (string) $data['old'],
            (string) $data['new'],
            (string) $data['fingerprint'],
            (int) $admin->id,
            (string) ($data['target'] ?? 'all'),
        );

        return ApiResponse::ok($result, (string) $this->request->traceId, 201);
    }
}
