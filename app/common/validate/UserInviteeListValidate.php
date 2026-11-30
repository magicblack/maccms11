<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /api/user/invitees` 查询参数的形状/范围校验（阶段 7 计划任务包 7D
 * 「邀请关系与用户画像」）。未知顶层键的拒绝交给
 * `app\common\service\UserInviteService`（与 `UserRecordListValidate`
 * 既定分工一致）。
 */
final class UserInviteeListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'level'    => 'require|integer|in:1,2,3',
        'page'     => 'integer|egt:1|elt:' . Pagination::PAGE_MAX,
        'per_page' => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'level.require'    => 'level 必填',
        'level.integer'    => 'level 必须是整数',
        'level.in'         => 'level 只能是 1、2 或 3',
        'page.integer'     => 'page 必须是整数',
        'page.egt'         => 'page 不能小于 1',
        'page.elt'         => 'page 不能大于 ' . Pagination::PAGE_MAX,
        'per_page.integer' => 'per_page 必须是整数',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
    ];
}
