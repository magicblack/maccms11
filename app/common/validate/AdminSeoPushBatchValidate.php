<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/seo-push/batch` 请求体形状校验（阶段 18「部署编排」计划
 * 任务包 18S，前端缺口 #15）。`endpoint`/`module`/`scope` 的取值集合
 * 校验放在 `app\common\service\seo\SeoPushService::registerBatch()`
 * （同 `endpoint` 单条登记端点既有分工：白名单是代码常量，静态 Validate
 * 只管形状，不重复维护一份取值集合）。
 */
final class AdminSeoPushBatchValidate extends Validate
{
    use ConcernsStrictIntegers;

    /** @var array<string, string> */
    protected $rule = [
        'endpoint' => 'require|max:20',
        'module'   => 'require|max:20',
        'scope'    => 'max:20',
        // ：v10 `Urlsend::data()` 的 `ids`。
        'ids'   => 'array|min:1|max:1000|is_list',
        'ids.*' => 'strict_pos_int|between:1,9223372036854775807',
        'limit' => 'integer|between:1,2000',
        'page'  => 'integer|egt:1',
    ];

    /** @var array<string, string> */
    protected $message = [
        'endpoint.require' => 'endpoint 不能为空',
        'endpoint.max'     => 'endpoint 长度不能超过 20',
        'module.require'   => 'module 不能为空',
        'module.max'       => 'module 长度不能超过 20',
        'scope.max'        => 'scope 长度不能超过 10',
        'limit.integer'    => 'limit 必须是整数',
        'limit.between'    => 'limit 必须在 1 到 2000 之间',
        'page.integer'     => 'page 必须是整数',
        'page.egt'         => 'page 不能小于 1',
    ];
}
