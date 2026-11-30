<?php

declare(strict_types=1);

namespace app\common\service\mail;

/**
 * 邮件模板占位符渲染（阶段 10「通知体系」计划任务包 10B 硬性要求：
 * 「占位符白名单——不接受任意表达式，否则模板字段就是个模板注入面」）。
 *
 * 实现方式是纯 `strtr()`：调用方显式列出"这个模板允许哪些占位符 → 替换成
 * 什么值"的映射（白名单本身就是这份映射的 key 集合），模板文本里任何不在
 * 这份映射里的 `{xxx}` 一律原样保留、不做任何处理。`strtr()` 本身不具备
 * 求值能力——不存在"用户能通过精心构造模板值触发代码执行/属性访问"这类
 * 风险，天然满足"不接受任意表达式"，不需要额外的沙箱或黑名单过滤。
 */
final class MailTemplateRenderer
{
    /**
     * @param array<string, string> $placeholders 键必须带花括号，如 `{code}`
     */
    public static function render(string $template, array $placeholders): string
    {
        return strtr($template, $placeholders);
    }
}
