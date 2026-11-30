<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/ai/suggestions` 请求体形状校验（阶段 16「AI 与数据分析」
 * 计划任务包 16D）：`mid`/`type` 是白名单枚举，`rids` 必须是非空数组
 * （单批上限见 `config.ai_content.batch_size`，由
 * `AiSuggestionService::enqueue()` 校验——上限可由站长动态调整，不适合
 * 写死在这个 Validate 里）。数组元素本身的整数校验交给
 * `AiSuggestionService::enqueue()`（`array_map('intval', ...)`），本类
 * 只挡"完全不是数组/空数组"这类顶层形状错误。
 */
final class AdminAiSuggestionEnqueueValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'mid'  => 'require|integer|in:1,2,12',
        'type' => 'require|in:tag,summary,seo_title,seo_description,type_id',
        'rids' => 'require|array|min:1',
    ];

    /** @var array<string, string> */
    protected $message = [
        'mid.require'  => 'mid 不能为空',
        'mid.integer'  => 'mid 必须是整数',
        'mid.in'       => 'mid 只能是 1（vod）、2（art）、12（manga）',
        'type.require' => 'type 不能为空',
        'type.in'      => 'type 只能是 tag、summary、seo_title、seo_description、type_id 之一',
        'rids.require' => 'rids 不能为空',
        'rids.array'   => 'rids 必须是数组',
        'rids.min'     => 'rids 不能为空数组',
    ];
}
