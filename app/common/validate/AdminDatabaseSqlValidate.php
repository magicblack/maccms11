<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/database/sql` 请求体形状校验：`password`（二次确认）与 `sql` 都必须是字符串。
 * 语句是否为空白、是否命中黑名单、是否超过长度上限由控制器 / `DatabaseSqlService` 判定。
 */
final class AdminDatabaseSqlValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'password' => 'require|string',
        'sql'      => 'require|string',
    ];

    /** @var array<string, string> */
    protected $message = [
        'password.require' => 'password 不能为空',
        'password.string'  => 'password 必须是字符串',
        'sql.require'      => 'sql 不能为空',
        'sql.string'       => 'sql 必须是字符串',
    ];
}
