<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/ip-blocks` 请求体形状校验（阶段 17「监控与安全」计划
 * 任务包 17D）。`ip_or_cidr` 是否是合法 IP/CIDR 的取值校验在
 * `app\common\service\security\IpBlockService::isValidIpOrCidr()`
 * （格式细节，不重复用正则再写一遍），本类只管必填/长度这类形状层面。
 * `duration_seconds` 可选，缺省时取
 * `config.security.anomaly_block_duration_seconds`。`permanent`
 * 可选布尔，缺省 false，与 `duration_seconds` 互斥（互斥判断在
 * `app\admin\controller\IpBlock::store()` 与 `IpBlockService::create()`）。
 */
final class AdminIpBlockCreateValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'ip_or_cidr'       => 'require|string|max:64',
        'reason'           => 'string|max:255',
        'duration_seconds' => 'integer|between:60,2592000',
        'permanent'        => 'boolean',
    ];

    /** @var array<string, string> */
    protected $message = [
        'ip_or_cidr.require'       => 'ip_or_cidr 不能为空',
        'ip_or_cidr.max'           => 'ip_or_cidr 长度不能超过 64',
        'reason.max'               => 'reason 长度不能超过 255',
        'duration_seconds.integer' => 'duration_seconds 必须是整数',
        'duration_seconds.between' => 'duration_seconds 必须在 60 到 2592000 之间',
        'permanent.boolean'        => 'permanent 必须是布尔值',
    ];
}
