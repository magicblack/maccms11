<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * 顶踩请求体形状（阶段 6C「顶踩与评分」计划）：
 * `POST /api/vods/{id}/digg`、`POST /api/arts/{id}/digg`、
 * `POST /api/mangas/{id}/digg` 共用；阶段 9 任务包 9B「评论」新增
 * `POST /api/comments/{id}/vote` 复用同一份形状校验。`direction` 只能是
 * `up`/`down`；
 * 是否与上一次投票同向（幂等）、是否需要改票在
 * `app\common\service\ContentVoteService` 判断，未知顶层键在 Controller
 * 层拒绝（同 `PasswordVerifyValidate` 既定分工）。
 */
final class DiggRequestValidate extends Validate
{
    /** @var array<string, mixed> */
    protected $rule = [
        'direction' => 'require|in:up,down',
    ];

    /** @var array<string, string> */
    protected $message = [
        'direction.require' => 'direction 不能为空',
        'direction.in'      => 'direction 只能是 up 或 down',
    ];
}
