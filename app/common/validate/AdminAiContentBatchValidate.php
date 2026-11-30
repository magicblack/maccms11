<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/ai/content/batch`：`content_type` 三选一，`ids` 1–1000 个正整数
 * （超过 `ai_content.batch_size` 的部分照 v10 截掉，不报错）。
 */
final class AdminAiContentBatchValidate extends Validate
{
    use ConcernsStrictIntegers;

    /** @var array<string, mixed> */
    protected $rule = [
        'content_type' => 'in:video,article,topic',
        'ids'          => 'require|array|min:1|max:1000|is_list',
        'ids.*'        => 'require|strict_pos_int|between:1,4294967295',
    ];

    /** @var array<string, string> */
    protected $message = [
        'content_type.in'      => 'content_type 只能是 video、article、topic',
        'ids.require'          => 'ids 不能为空',
        'ids.array'            => 'ids 必须是数组',
        'ids.min'              => 'ids 不能为空数组',
        'ids.max'              => 'ids 最多 1000 项',
        'ids.is_list'          => 'ids 必须是数组（不能是对象）',
        'ids.*.require'        => 'ids 元素不能为空',
        'ids.*.strict_pos_int' => 'ids 元素必须是正整数',
        'ids.*.between'        => 'ids 元素超出范围',
    ];
}
