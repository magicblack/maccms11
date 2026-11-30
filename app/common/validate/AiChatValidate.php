<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /api/ai/chat` 请求体形状校验。`question` 长度上限是站长配置（`ai_search.max_question_chars`），由 `AiChatGate` 判；
 * 这里只校验类型与 `mid` 白名单、`limit` 范围（1..12，缺省 6）。`mid=13` 是 v10 对话接口的漫画，
 * 由 `AiChatCatalog::normalizeMid()` 换成 v11 的 12。
 */
final class AiChatValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'question' => 'require|string',
        'mid'      => 'integer|in:0,1,2,3,8,9,11,12,13',
        'limit'    => 'integer|between:1,12',
    ];

    /** @var array<string, string> */
    protected $message = [
        'question.require' => 'question 不能为空',
        'question.string'  => 'question 必须是字符串',
        'mid.integer'      => 'mid 必须是整数',
        'mid.in'           => 'mid 取值不合法',
        'limit.integer'    => 'limit 必须是整数',
        'limit.between'    => 'limit 必须在 1 到 12 之间',
    ];
}
