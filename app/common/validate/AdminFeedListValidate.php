<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/feed` 查询参数形状校验（阶段 9 任务包 9E，权限点
 * `social.read`）。全部筛选条件可选，不受动态流可见性规则影响。
 */
final class AdminFeedListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'user_id'  => 'integer|gt:0',
        'type'     => 'in:fav,comment,reply,follow,share,danmaku,chat',
        'mid'      => 'integer|egt:0',
        'rid'      => 'integer|egt:0',
        'page'     => 'integer|egt:1',
        'per_page' => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'user_id.integer'  => 'user_id 必须是整数',
        'user_id.gt'       => 'user_id 必须大于 0',
        'type.in'          => 'type 取值不合法',
        'mid.integer'      => 'mid 必须是整数',
        'mid.egt'          => 'mid 不能小于 0',
        'rid.integer'      => 'rid 必须是整数',
        'rid.egt'          => 'rid 不能小于 0',
        'page.integer'     => 'page 必须是整数',
        'page.egt'         => 'page 不能小于 1',
        'per_page.integer' => 'per_page 必须是整数',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
    ];
}
