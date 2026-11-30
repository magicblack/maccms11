<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/ai/suggestions/generate` 请求体形状校验。`rids`/`types` 均可选；给了就必须是非空数组。
 * `rids` 上限（`config.ai_content.batch_size`）与 `types` 元素的枚举由 `AiSuggestionService::generate()` 校验。
 */
final class AdminAiSuggestionGenerateValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'mid'   => 'require|integer|in:1,2,12',
        'rids'  => 'array|min:1',
        'types' => 'array|min:1',
    ];

    /** @var array<string, string> */
    protected $message = [
        'mid.require' => 'mid 不能为空',
        'mid.integer' => 'mid 必须是整数',
        'mid.in'      => 'mid 只能是 1（vod）、2（art）、12（manga）',
        'rids.array'  => 'rids 必须是数组',
        'rids.min'    => 'rids 不能为空数组',
        'types.array' => 'types 必须是数组',
        'types.min'   => 'types 不能为空数组',
    ];
}
