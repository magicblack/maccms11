<?php

declare(strict_types=1);

namespace app\common\service\ai;

use app\common\service\themedesign\ThemeDesignSanitizer;
use app\common\util\FormatCharGuard;
use app\common\util\GbookText;

/**
 * AI 生成 Logo/头像的绘图提示词：逐字照 v10
 * `ThemeDesign::buildImagePrompt`（`self-operated-site` 分支 `:5981`）。
 *
 * - 站点名：`strip_tags` + `trim`，截 60 字；
 * - 主色：须是合法 hex（v10 `validHex:2801`），否则省略主色语句；
 * - 附加要求：`mac_filter_xss`（v11 `GbookText::filterXss`）后截 600 字，非空才追加
 *   `Additional requirements` 段；
 * - logo 与 avatar 各一段固定英文模板；总长截 2000。
 *
 * 纯函数，不读任何易变状态：站点名与主色由入队方在入队瞬间取好传入，提示词随
 * 任务入参存档（任务里不再重新拼）。v11 额外把站点名/附加要求里的控制字符剔除
 * （`ai_task.prompt` 入库校验不接受控制字符，剔除而不是让整次入队 422；附加要求保留
 * LF 换行）。
 */
final class ThemeImagePrompt
{
    public const KIND_LOGO   = 'logo';
    public const KIND_AVATAR = 'avatar';

    /** v10 `gen_image:5859`：`kind` 只能是 logo 或 avatar。 */
    public const KINDS = [self::KIND_LOGO, self::KIND_AVATAR];

    /** v10 `buildImagePrompt:5988`：站点名截 60。 */
    public const SITE_NAME_MAX = 60;

    /** v10 `buildImagePrompt:5993`：附加要求截 600。 */
    public const MESSAGE_MAX = 600;

    /** v10 `buildImagePrompt:6008`：总长截 2000。 */
    public const TOTAL_MAX = 2000;

    /**
     * @param string      $kind     logo|avatar（调用方已校验）
     * @param string      $siteName 站点名（原始配置值，本方法去标签）
     * @param string|null $accent   当前草稿主色（原始值，本方法校验 hex）
     * @param string      $message  站长附加要求（原始输入，本方法过 XSS 过滤）
     */
    public static function build(string $kind, string $siteName, ?string $accent, string $message): string
    {
        $siteName = trim(strip_tags(FormatCharGuard::strip($siteName)));
        $accent   = $accent !== null && ThemeDesignSanitizer::validHex($accent) ? $accent : '';
        $extra    = mb_substr(trim(GbookText::filterXss(self::stripControlMultiline($message))), 0, self::MESSAGE_MAX);

        if ($kind === self::KIND_LOGO) {
            $p = 'Design a clean, modern website logo';
            if ($siteName !== '') {
                $p .= ' for a site named "' . mb_substr($siteName, 0, self::SITE_NAME_MAX) . '"';
            }
            $p .= '. Flat vector style, simple and memorable, centered composition, transparent background, high contrast, no photorealism, no stock-photo look, no watermark, no border.';
            if ($accent !== '') {
                $p .= ' Use ' . $accent . ' as the primary brand color.';
            }
        } else {
            $p = 'Design a friendly, generic default user avatar (profile picture). Flat illustrative style, simple, single centered subject, works well as a small circular avatar, subtle solid background, no text, no watermark.';
            if ($accent !== '') {
                $p .= ' Accent color ' . $accent . '.';
            }
        }
        if ($extra !== '') {
            $p .= "\n\nAdditional requirements: " . $extra;
        }

        return mb_substr($p, 0, self::TOTAL_MAX);
    }

    /** 逐行剔除控制/格式字符，保留 LF 换行（CR 一并去掉）。 */
    private static function stripControlMultiline(string $value): string
    {
        $lines = explode("\n", str_replace("\r", '', $value));

        return implode("\n", array_map(static fn (string $line): string => FormatCharGuard::strip($line), $lines));
    }
}
