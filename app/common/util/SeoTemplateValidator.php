<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * SEO/URL 模板占位符白名单校验（阶段 14「SEO、静态化、多域名」计划任务
 * 包 14C，v11 取舍 6：「模板只接受白名单占位符，不接受任意表达式」）。
 *
 * **安全核心，纯字符串/正则判断，不含任何执行机制**：本类只做两件事——
 * 用固定正则匹配几种已知的模板引擎语法并拒绝、用固定正则提取 `{token}`
 * 形式的占位符名逐一核对调用方传入的白名单。全程没有 `eval()`、没有
 * `preg_replace()` 的 `/e` 修饰符、没有把模板字符串喂给任何模板引擎或
 * `create_function()`/反射调用——模板字符串自始至终只被当作**数据**比对，
 * 从未被当作代码解释执行，因此不存在"精心构造的模板能让解析器执行任意
 * 代码"这个攻击面。真正把占位符替换成值的一步在 {@see SeoTemplateRenderer}，
 * 用的是 `strtr()`（字节级子串替换，同样不解释执行任何内容）。
 *
 * 保存时机：本类只负责"这个模板字符串本身是否合法"，不关心运行时替换
 * 用的实际值——`ConfigService::isValidSeoTemplate()` 在保存
 * `config.seo.*_template_*` 字段时调用本类，非法一律 422
 * `validation_failed`（复用既有错误码，见 14C 派单"能复用就复用"）。
 */
final class SeoTemplateValidator
{
    /**
     * 已知模板引擎/动态执行语法特征，命中任意一条即判定非法：
     * - `{$xxx}`：Smarty 风格变量。
     * - `{{xxx}}`：Mustache/Twig/Vue 风格插值。
     * - `<?php`/`<?=`：PHP 开始标签，防止把模板当 PHP 源码执行的路径。
     * - `{:xxx}`：ThinkPHP 模板引擎的函数调用语法。
     *
     * @var array<int, string>
     */
    private const FORBIDDEN_SYNTAX_PATTERNS = [
        '/\{\$[^}]*\}/',
        '/\{\{[^}]*\}\}/',
        '/<\?php/i',
        '/<\?=/',
        '/\{:[^}]*\}/',
    ];

    /**
     * 合法占位符形状：`{` + 字母/下划线开头 + 字母数字下划线 + `}`，
     * 不允许任何空格、点号、方括号等——收窄形状本身也是防御的一部分，
     * 形状之外的任何 `{...}` 一律不被当作占位符解析，落回下面的
     * "整串还剩非法字符"判断。
     */
    private const PLACEHOLDER_PATTERN = '/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/';

    /**
     * @param array<int, string> $whitelist 本页型/本字段允许出现的占位符名集合
     */
    public static function isValid(string $template, array $whitelist): bool
    {
        foreach (self::FORBIDDEN_SYNTAX_PATTERNS as $pattern) {
            if (preg_match($pattern, $template) === 1) {
                return false;
            }
        }

        // 提取全部 `{xxx}` 形状的占位符，逐一核对白名单；不在白名单内的
        // 占位符名（含拼写错误、企图引用未开放变量）一律判非法。
        preg_match_all(self::PLACEHOLDER_PATTERN, $template, $matches);

        foreach ($matches[1] as $token) {
            if (!in_array($token, $whitelist, true)) {
                return false;
            }
        }

        // 剩余的裸 `{`/`}`（不构成上面那个形状，如 `{1,2}`、`{`、空占位符
        // `{}`）一律判非法——防止裁掉占位符壳之后，字符串里还残留能在
        // 未来某个渲染实现里被重新解释的花括号片段。
        $stripped = preg_replace(self::PLACEHOLDER_PATTERN, '', $template);
        if ($stripped === null) {
            return false;
        }

        return !str_contains($stripped, '{') && !str_contains($stripped, '}');
    }
}
