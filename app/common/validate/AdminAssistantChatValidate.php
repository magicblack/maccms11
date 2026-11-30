<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `POST /admin/ai/assistant/chat` 请求体形状校验。只做顶层
 * 类型检查——`message` 的去标签/截断/空值判定、`history` 单条形状过滤
 * 均在 `app\common\service\ai\AdminAssistantService` 里完成（v10 同款顺序：
 * 读原始请求体 → 业务层清洗），避免同一套规则在 Validate 与 Service 两处
 * 各写一份、以后改一处漏改另一处。
 */
final class AdminAssistantChatValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'message'     => 'string',
        'history'     => 'array',
        'locale'      => 'in:zh-Hans,zh-Hant,en,ja,ko,de,es,fr,pt',
        'menu_labels' => 'array',
    ];

    /** @var array<string, string> */
    protected $message = [
        'message.string'    => 'message 必须是字符串',
        'history.array'     => 'history 必须是数组',
        'locale.in'         => 'locale 不是受支持的后台界面语言',
        'menu_labels.array' => 'menu_labels 必须是数组',
    ];
}
