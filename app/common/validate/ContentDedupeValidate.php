<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/{vods,arts,mangas}/dedupe` 的入参校验（，v10 `retain`：`max` 保留 ID 最大，其余值一律
 * 保留最小）。v11 把取值收成白名单 `min`/`max`，缺省 `min`（v10 缺省即保留最小）。
 */
final class ContentDedupeValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'retain' => 'in:min,max',
    ];

    /** @var array<string, string> */
    protected $message = [
        'retain.in' => 'retain 只能是 min 或 max',
    ];
}
