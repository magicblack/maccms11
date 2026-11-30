<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `PATCH /admin/types/batch` 顶层结构校验（独立审核第一轮 P2.9）：`items` 必须
 * 存在、是数组、且非空。单行字段校验仍由
 * app\common\validate\TypeBatchItemValidate 逐条负责。
 */
final class TypeBatchValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'items' => 'require|array|min:1',
    ];

    /** @var array<string, string> */
    protected $message = [
        'items.require' => 'items 不能为空',
        'items.array'   => 'items 必须是数组',
        'items.min'     => 'items 不能为空数组',
    ];
}
