<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/share-logs` 查询参数形状校验（阶段 9 任务包 9C「留言板 +
 * 分享」计划）。全部筛选条件可选。出现本表之外的查询键由控制器
 * `array_diff_key()` 拦截 422（同 `api\controller\Comment::index()` 既定
 * 写法），不在这里处理。
 *
 * ：`platform` 不再限 6 个值——v10 记录任意平台串，迁移来的 `telegram` 等必须能筛、能删；
 * 长度上限 30 同 `share_log.platform` 列宽（迁移按 30 截断）。新增 `user_id` 筛选（v10 `ShareLog.php:20-22` 的 `uid`）。
 */
final class ShareLogAdminListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'mid'      => 'integer|in:1,2,3,8,9,11,12',
        'rid'      => 'integer|gt:0',
        'platform' => 'max:30',
        'user_id'  => 'integer|gt:0',
        'page'     => 'integer|egt:1',
        'per_page' => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'mid.integer'      => 'mid 必须是整数',
        'mid.in'           => 'mid 取值不合法',
        'rid.integer'      => 'rid 必须是整数',
        'rid.gt'           => 'rid 必须大于 0',
        'platform.max'     => 'platform 最多 30 个字符',
        'user_id.integer'  => 'user_id 必须是整数',
        'user_id.gt'       => 'user_id 必须大于 0',
        'page.integer'     => 'page 必须是整数',
        'page.egt'         => 'page 不能小于 1',
        'per_page.integer' => 'per_page 必须是整数',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
    ];
}
