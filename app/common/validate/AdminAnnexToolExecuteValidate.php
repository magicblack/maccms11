<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/annexes/{verify|init|scan}/execute` 请求体形状校验
 * （阶段 18T「图片本地化与附件台账工具」计划 §2）：只有 `task_id`
 * （依据的预览任务）与 `fingerprint`（该次预览的确认指纹）两项，写法
 * 照抄 `AdminMalwareCleanValidate`。
 */
final class AdminAnnexToolExecuteValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'task_id'     => 'require|integer|egt:1',
        'fingerprint' => 'require|regex:/^[0-9a-f]{64}$/',
    ];

    /** @var array<string, string> */
    protected $message = [
        'task_id.require'     => 'task_id 不能为空',
        'task_id.integer'     => 'task_id 必须是整数',
        'task_id.egt'         => 'task_id 不能小于 1',
        'fingerprint.require' => 'fingerprint 不能为空',
        'fingerprint.regex'   => 'fingerprint 必须是 64 位十六进制字符串（sha256）',
    ];
}
