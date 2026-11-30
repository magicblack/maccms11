<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/config/sms/test` 请求体形状校验（阶段 13「系统设置与外部
 * 整合」任务包 13C）：连通性测试短信的收件手机号、服务商模板 code 与
 * 模板变量。模板 code/变量由调用方显式传入而非固定读某个场景的配置
 * （见 `app\common\service\sms\SmsService::testConnection()` 类文档）。
 */
final class SmsAdminTestValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'to'            => 'require|max:20|regex:/^\d{5,20}$/',
        'template_code' => 'require|max:64',
        'params'        => 'array',
    ];

    /** @var array<string, string> */
    protected $message = [
        'to.require'            => 'to 不能为空',
        'to.max'                => 'to 最多 20 字',
        'to.regex'              => 'to 必须是 5-20 位数字',
        'template_code.require' => 'template_code 不能为空',
        'template_code.max'     => 'template_code 最多 64 字',
        'params.array'          => 'params 必须是对象/数组',
    ];
}
