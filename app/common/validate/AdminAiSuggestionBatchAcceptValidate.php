<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/ai/suggestions/batch-accept` 顶层结构校验（阶段 16「AI 与
 * 数据分析」计划任务包 16D，v11 取舍 1 的二次确认）。`expected_count`
 * 必须等于 `items` 数组长度——调用方必须显式声明自己认为要处理多少条
 * （不是让服务端替它数一遍数组长度），真正的"这批建议是否真的还是调用方
 * 看到的那个状态"由每个 `item.confirm_token` 校验（见
 * `app\common\service\AiSuggestionService::batchAccept()` 类文档）。单行
 * 字段校验见 `app\common\validate\AdminAiSuggestionBatchAcceptItemValidate`。
 */
final class AdminAiSuggestionBatchAcceptValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'items'          => 'require|array|min:1',
        'expected_count' => 'require|integer|egt:1',
    ];

    /** @var array<string, string> */
    protected $message = [
        'items.require'          => 'items 不能为空',
        'items.array'            => 'items 必须是数组',
        'items.min'              => 'items 不能为空数组',
        'expected_count.require' => 'expected_count 不能为空',
        'expected_count.integer' => 'expected_count 必须是整数',
        'expected_count.egt'     => 'expected_count 不能小于 1',
    ];
}
