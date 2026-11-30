<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/mall/goods` 查询参数校验（阶段 19W「后台运营补齐（二）」
 * 计划新增，写法照抄 `CardListValidate`）。出现本表之外的查询键由控制器
 * `array_diff_key()` 拦截 422。`type` 枚举与 `MallGoodsWriteValidate`
 * 一致。
 */
final class MallGoodsListValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'status'   => 'integer|in:0,1',
        'type'     => 'string|in:vip,card,download_quota,entity',
        'wd'       => 'string|max:100',
        'page'     => 'integer|egt:1',
        'per_page' => 'integer|between:1,100',
    ];

    /** @var array<string, string> */
    protected $message = [
        'status.in'        => 'status 只能是 0 或 1',
        'type.in'          => 'type 只能是 vip、card、download_quota 或 entity',
        'wd.max'           => 'wd 长度不能超过 100',
        'page.integer'     => 'page 必须是整数',
        'page.egt'         => 'page 不能小于 1',
        'per_page.integer' => 'per_page 必须是整数',
        'per_page.between' => 'per_page 必须在 1 到 100 之间',
    ];
}
