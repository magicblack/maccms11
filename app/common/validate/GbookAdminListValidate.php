<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/gbook` 查询参数形状校验（阶段 9 任务包 9C「留言板 + 分享」
 * 计划；`user_id` 为阶段 18R「列表筛选参数与批量操作」计划 #21 节新增；`type`/`replied` 为  新增）。
 * `keyword` 对 `content`/`name` 做 `LIKE` 模糊匹配（转义见
 * `GbookService::escapeLike()`）。出现本表之外的查询键由控制器
 * `array_diff_key()` 拦截 422（同 `api\controller\Comment::index()` 既定
 * 写法），不在这里处理。
 */
final class GbookAdminListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'rid'      => 'integer|egt:0',
        'status'   => 'integer|in:0,1',
        'keyword'  => 'max:100',
        'user_id'  => 'integer|egt:0',
        'type'     => 'integer|in:1,2',
        'replied'  => 'integer|in:0,1',
        'page'     => 'integer|egt:1',
        'per_page' => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'rid.integer'      => 'rid 必须是整数',
        'rid.egt'          => 'rid 不能小于 0',
        'status.integer'   => 'status 必须是整数',
        'status.in'        => 'status 只能是 0 或 1',
        'keyword.max'      => 'keyword 最多 100 字',
        'user_id.integer'  => 'user_id 必须是整数',
        'user_id.egt'      => 'user_id 不能小于 0',
        'type.integer'     => 'type 必须是整数',
        'type.in'          => 'type 只能是 1 或 2',
        'replied.integer'  => 'replied 必须是整数',
        'replied.in'       => 'replied 只能是 0 或 1',
        'page.integer'     => 'page 必须是整数',
        'page.egt'         => 'page 不能小于 1',
        'per_page.integer' => 'per_page 必须是整数',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
    ];
}
