<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * SEO 模板渲染（阶段 14「SEO、静态化、多域名」计划任务包 14C，v11 取舍
 * 6）。保存阶段已经用 {@see SeoTemplateValidator} 挡掉了非白名单占位符与
 * 模板引擎语法，本类只做最后一步"把 `{token}` 换成实际值"，用
 * `strtr()`——纯字节级子串替换，不解析、不执行模板字符串里的任何内容，
 * 与 `SeoTemplateValidator` 类文档描述的安全边界是同一件事的两半。
 */
final class SeoTemplateRenderer
{
    /**
     * @param array<string, string> $values 占位符名 => 替换值；只需要提供
     *                                       该模板字段白名单内的键，多余的键
     *                                       会被忽略
     */
    public static function render(string $template, array $values): string
    {
        $replacements = [];
        foreach ($values as $key => $value) {
            $replacements['{' . $key . '}'] = $value;
        }

        return strtr($template, $replacements);
    }
}
