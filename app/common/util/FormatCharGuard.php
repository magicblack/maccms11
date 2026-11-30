<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * 单行文本字段（`site.name`、`options` 数组元素、`tag.name` 等）统一的
 * "拦截看不见的控制/格式字符"规则——`ConfigService::isValidString()`、
 * `OptionsService::update()`、`TagService`（第四轮独立审核 P3-2）三处原本
 * 各自维护一份，抽到这里避免重复、也避免以后改一处漏改另一处。
 *
 * 拦截：
 * - ASCII 控制字符（含 NUL、tab、换行、回车）与 DEL（`\x00-\x1F`、`\x7F`）——
 *   这些字段本来就是单行文本，原规则没有为它们开例外。
 * - Unicode 行/段分隔符 `U+2028`/`U+2029`（不属于 `Cf`，是 `Zl`/`Zp`，不少
 *   JS 环境里会被当成换行符处理）。
 * - 整个 Unicode `Cf`（Format，格式字符）类别——含双向覆盖/隔离字符
 *   （`U+202A-202E`、`U+2066-2069`）、`U+200B`（零宽空格）、
 *   `U+200E`/`U+200F`（LRM/RLM）、`U+FEFF`（零宽不折行空格/BOM）、
 *   `U+061C`（阿拉伯字母标记）等——**除**下面显式放行的三个。
 *
 * 第四轮独立审核 P3-1：`\p{Cf}` 误伤了三个"没有安全风险、拦掉会让合法文本
 * 没法用"的格式字符，显式放行：
 * - `U+200C`（ZWNJ，零宽不连字符）、`U+200D`（ZWJ，零宽连字符）——波斯语/
 *   印地语等书写系统里改变连字形态要靠它们（如波斯语 "می‌خواهم" 中间那个
 *   ZWNJ），emoji ZWJ 序列（👨‍👩‍👧 一家三口、🏳️‍🌈 彩虹旗）也是多个基础
 *   emoji 用 ZWJ 拼接成一个视觉上的复合 emoji，拦掉 ZWJ 会把这些合法输入
 *   活活拆散成好几个不相关的字符，产品体验上不可接受，也没有 202A 系列
 *   那种"改变文本显示顺序伪装身份"的安全风险。
 * - `U+00AD`（软连字符，SHY）——排版用的"可选断行点"，不改变文本内容或
 *   渲染顺序，纯粹是印刷排版语义，没有安全风险。
 */
final class FormatCharGuard
{
    /**
     * 显式放行、不算"格式字符"违规的三个 `Cf` 码位（转成字符类里的原始
     * 码位交替分支，见 `PATTERN`）。
     */
    private const PATTERN = '/[\x00-\x1F\x7F]|[\x{2028}\x{2029}]|(?!\x{200C}|\x{200D}|\x{00AD})\p{Cf}/u';

    /**
     * 多行密文字段（阶段 11「会员变现」计划任务包 11C：`config.pay.
     * alipay_private_key`/`alipay_public_key`——PEM 格式 RSA 密钥本身就是
     * 多行文本，`hasDisallowedChar()` 连换行都拦，PEM 内容天然过不了）
     * 用的宽松版：**只放行 LF（`\x0A`）**，其余 ASCII 控制字符（含 CR
     * `\x0D`）、DEL、Unicode 行/段分隔符与格式字符规则与
     * `hasDisallowedChar()` 完全一致——不放宽任何真正有安全含义的字符类，
     * 只解决"这类字段本来就应该允许换行"这一个误伤。独立审核 11C 返工
     * P2-1：初版误放行了 CR，本项目全程只用 LF 换行（PEM 导出/存储/比对
     * 全部经过 PHP 在 Linux 下完成，不涉及 Windows 风格 CRLF），多放行一个
     * CR 没有任何实际用途，反而多留一个"控制字符没拦干净"的口子，收紧为
     * 只放行 LF 一个字符。
     */
    private const MULTILINE_PATTERN = '/[\x00-\x09\x0B-\x1F\x7F]|[\x{2028}\x{2029}]|(?!\x{200C}|\x{200D}|\x{00AD})\p{Cf}/u';

    /**
     * ：承载 HTML/JS 代码的多行字段（主题配置的页头/页脚/播放须知/广告代码、`site.analytics_code`）用：
     * 在 `MULTILINE_PATTERN` 之上再放行 Tab（`\x09`）——第三方广告/统计代码几乎都带 Tab 缩进，v10 textarea 原样存。
     * 其余 ASCII 控制字符、DEL、行/段分隔符与 `\p{Cf}`（含双向覆盖/隔离字符，代码里有 Trojan Source 风险）照旧拒绝。
     */
    private const CODE_PATTERN = '/[\x00-\x08\x0B-\x1F\x7F]|[\x{2028}\x{2029}]|(?!\x{200C}|\x{200D}|\x{00AD})\p{Cf}/u';

    /** 复制粘贴常带进来、对代码没有意义的零宽字符：ZWSP、BOM/ZWNBSP、WJ。 */
    private const CODE_INVISIBLES = '/[\x{200B}\x{FEFF}\x{2060}]/u';

    public static function hasDisallowedChar(string $value): bool
    {
        return preg_match(self::PATTERN, $value) === 1;
    }

    public static function hasDisallowedMultilineChar(string $value): bool
    {
        return preg_match(self::MULTILINE_PATTERN, $value) === 1;
    }

    public static function hasDisallowedCodeChar(string $value): bool
    {
        return preg_match(self::CODE_PATTERN, $value) === 1;
    }

    /** 剔除 `CODE_INVISIBLES`；调用方先剔除再走 `hasDisallowedCodeChar()`，存剔除后的值。 */
    public static function stripCodeInvisibles(string $value): string
    {
        return (string) preg_replace(self::CODE_INVISIBLES, '', $value);
    }

    /**
     * 阶段 13「系统设置与外部整合」计划任务包 13A：附件原始文件名是「展示
     * 字段」，不像 `site.name` 等配置项那样"格式不合法就整体拒绝"——用户
     * 上传的文件名本就不受站长控制，拒绝整个上传请求没有意义，正确做法是
     * 净化后继续展示。复用 `hasDisallowedChar()` 同一份字符类判定，
     * 逐字符剔除而不是整串拒绝。
     */
    public static function strip(string $value): string
    {
        return (string) preg_replace(self::PATTERN, '', $value);
    }
}
