<?php

declare(strict_types=1);

namespace app\common\service\ai;

/**
 * 主题 AI 后处理失败：模型输出解析失败、消毒后没有任何
 * 字段生效、URL 证据抓取失败等。`$errors` 是**逐条**机器可读原因——v10 直接
 * 把文案回给前端，v11 队列化后写进 `ai_task.error`，轮询端点原样返回，
 * 不允许只给一句「生成失败」（issue 验收 4）。
 */
final class ThemeAiPostProcessException extends \RuntimeException
{
    /**
     * @param array<int, string> $errors
     */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('theme_ai post-process failed: ' . implode('; ', $errors));
    }
}
