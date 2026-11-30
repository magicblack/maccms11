<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/database/maintain` 请求体形状校验（阶段 12「后台管理全集」
 * 计划任务包 12D「数据库管理」）：只做"必须是非空字符串"这层类型校验，
 * `action` 是否命中 `optimize|repair|analyze` 白名单、`table` 是否命中
 * `information_schema` 现查到的本库实际表清单，均由
 * `app\common\service\database\DatabaseMaintainService` 判定（422
 * `db_maintain_target_invalid`）——v11 取舍 1：不接受请求里的任意字符串
 * 拼进 SQL，白名单校验必须在服务层用数据库现查结果核对，不能只停在
 * 这层"形状校验"。
 */
final class AdminDatabaseMaintainValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'action' => 'require|string',
        'table'  => 'require|string',
    ];

    /** @var array<string, string> */
    protected $message = [
        'action.require' => 'action 不能为空',
        'action.string'  => 'action 必须是字符串',
        'table.require'  => 'table 不能为空',
        'table.string'   => 'table 必须是字符串',
    ];
}
