<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/database/backups/{id}/restore` 请求体形状校验（阶段 12
 * 「后台管理全集」计划任务包 12D，v11 取舍 4）：`checksum` 必须是
 * 64 位十六进制字符串（sha256），与目标备份记录的校验和不一致由
 * `app\common\service\database\BackupTaskService::requestRestore()`
 * 判定并返回 422 `db_restore_checksum_mismatch`——这层只挡格式明显不对
 * 的输入。
 */
final class AdminDatabaseRestoreValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'checksum' => 'require|regex:/^[0-9a-f]{64}$/',
    ];

    /** @var array<string, string> */
    protected $message = [
        'checksum.require' => 'checksum 不能为空',
        'checksum.regex'   => 'checksum 必须是 64 位十六进制字符串（sha256）',
    ];
}
