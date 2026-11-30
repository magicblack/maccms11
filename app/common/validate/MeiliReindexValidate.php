<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/meili/reindex` 请求体校验（阶段 5D-3「后台管理与自检」
 * 计划）：`batch_size` 可选，范围与 `php think meili:reindex --batch-size`
 * 一致（`MeiliReindexService::MIN_BATCH_SIZE`/`MAX_BATCH_SIZE`，此处按值
 * 硬写而非引用常量——`think\Validate::$rule` 是类属性初始化表达式，
 * 不能引用其它类的 `const`）。
 */
final class MeiliReindexValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'batch_size' => 'integer|between:1,5000',
    ];

    /** @var array<string, string> */
    protected $message = [
        'batch_size.integer' => 'batch_size 必须是整数',
        'batch_size.between' => 'batch_size 必须在 1 到 5000 之间',
    ];
}
