<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /api/user/records` 查询参数的形状/范围校验（阶段 6 计划任务包 6B
 * 「收藏与观看历史」）。未知顶层键的拒绝交给
 * `app\common\service\UserRecordService`（与 `VodPublicListValidate` 既定
 * 分工一致）。
 */
final class UserRecordListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'mid'           => 'integer|gt:0',
        'type'          => 'integer|in:1,2,3,4,5',
        'rid'           => 'integer|egt:1',
        'page'          => 'integer|egt:1|elt:' . Pagination::PAGE_MAX,
        'per_page'      => 'integer|between:1,100',
        'hide_finished' => 'in:0,1',
    ];

    /** @var array<string, string> */
    protected $message = [
        'mid.integer'      => 'mid 必须是整数',
        'mid.gt'           => 'mid 必须大于 0',
        'type.integer'     => 'type 必须是整数',
        'type.in'          => 'type 只能是 1 到 5',
        'rid.integer'      => 'rid 必须是整数',
        'rid.egt'          => 'rid 不能小于 1',
        'page.integer'     => 'page 必须是整数',
        'page.egt'         => 'page 不能小于 1',
        'page.elt'         => 'page 不能大于 ' . Pagination::PAGE_MAX,
        'per_page.integer' => 'per_page 必须是整数',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
        'hide_finished.in' => 'hide_finished 只能是 0 或 1',
    ];
}
