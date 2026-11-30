<?php

declare(strict_types=1);

namespace app\common\service\themedesign;

/**
 * 把设计配置编译成两份产物的字节内容：覆盖样式
 * `asset/css/theme-override.css` 与配置层 `theme-design.json`。纯函数，
 * 不写存储——写入由 {@see ThemeDesignService} 经
 * `TemplatePackageService::publishFiles()` 完成。
 *
 * 对应 v10 `ThemeDesign.php`：`writeOverrideCss:2851`、`writeDesignJson:2904`、
 * `accentDerivativeTokens:2807`、`accentDerivativeCssFragment:2838`、
 * `normalizeHex:5536`。输出形态与 v10 逐字符一致。
 *
 * **发布时再校验一遍**：草稿写入时已过 {@see ThemeDesignSanitizer}，这里仍逐项
 * 校验——颜色非法回退 indigo 同键、字体栈含 `<>{};` 或为空回退默认、字号
 * 12–22 之外回退 16。「永不写出畸形 css」是 v10 的原话，草稿可能不是经本类
 * 写入的（历史快照回滚、被污染的对象存储内容），所以这一层不能省。
 * `homepage` 照 v10 `writeDesignJson` 一并落盘：它是首页区块开关与排序，
 * 不是 Page Builder 页面树。
 */
final class ThemeDesignArtifactBuilder
{
    public const CSS_PATH = 'asset/css/theme-override.css';

    public const JSON_PATH = 'theme-design.json';

    /**
     * @param array<string, mixed> $config 设计配置（草稿或已发布）
     */
    public function buildOverrideCss(array $config): string
    {
        $defaults  = ThemeDesignSanitizer::schemePresets()[ThemeDesignSanitizer::DEFAULT_SCHEME];
        $attribute = isset($config['attributes']) && is_array($config['attributes']) ? $config['attributes'] : [];
        $colors    = isset($attribute['colors'])  && is_array($attribute['colors']) ? $attribute['colors'] : [];

        $c = [];
        foreach (ThemeDesignSanitizer::COLOR_KEYS as $key) {
            $value   = $colors[$key] ?? '';
            $c[$key] = ThemeDesignSanitizer::validHex($value) ? (string) $value : $defaults[$key];
        }

        $font = isset($attribute['font_family']) && is_scalar($attribute['font_family']) ? (string) $attribute['font_family'] : '';
        if ($font === '' || preg_match('/[<>{};]/', $font) === 1) {
            $font = ThemeDesignSanitizer::DEFAULT_FONT;
        }

        $fontSize = isset($attribute['font_size']) && is_scalar($attribute['font_size'])
            ? (int) $attribute['font_size']
            : ThemeDesignSanitizer::FONT_SIZE_DEFAULT;
        if ($fontSize < ThemeDesignSanitizer::FONT_SIZE_MIN || $fontSize > ThemeDesignSanitizer::FONT_SIZE_MAX) {
            $fontSize = ThemeDesignSanitizer::FONT_SIZE_DEFAULT;
        }

        $derived = self::accentDerivativeCssFragment($c['accent']);

        return ':root{'
            . '--c-accent:' . $c['accent'] . ';'
            . '--c-accent-ink:' . $c['accent_ink'] . ';'
            . $derived
            . '--c-bg:' . $c['bg'] . ';'
            . '--c-surface:' . $c['surface'] . ';'
            . '--c-surface-2:' . $c['surface_2'] . ';'
            . '--c-text:' . $c['text'] . ';'
            . '--c-text-muted:' . $c['text_muted'] . ';'
            . '--c-border:' . $c['border'] . ';'
            . '--font-base:' . $font . ';'
            . '--font-head:' . $font . ';'
            . '}' . "\n"
            . 'html{font-size:' . $fontSize . 'px}' . "\n"
            . '.bstem{--c-accent:' . $c['accent'] . ';--c-accent-ink:' . $c['accent_ink'] . ';' . $derived . '}' . "\n";
    }

    /**
     * @param array<string, mixed> $config
     */
    public function buildDesignJson(array $config): string
    {
        $attribute = isset($config['attributes']) && is_array($config['attributes']) ? $config['attributes'] : [];

        $data = [
            'navbar'           => $config['navbar']   ?? ['type_ids' => [], 'links' => []],
            'footer'           => $config['footer']   ?? ['links' => []],
            'homepage'         => $config['homepage'] ?? ['sections' => []],
            'logo'             => isset($attribute['logo'])             && is_scalar($attribute['logo']) ? (string) $attribute['logo'] : '',
            'footer_copyright' => isset($attribute['footer_copyright']) && is_scalar($attribute['footer_copyright']) ? (string) $attribute['footer_copyright'] : '',
            'default_avatar'   => isset($attribute['default_avatar'])   && is_scalar($attribute['default_avatar']) ? (string) $attribute['default_avatar'] : '',
        ];
        // ：v10 发布时把 `auth_modal` 写进 `theme-design.json`，前台从这里读（`PageBuilderKit::resolveAuthModalConfigForFront:1144`）。
        // 只在配置里有时输出，普通主题的产物字节不变。
        if (isset($config['auth_modal']) && is_array($config['auth_modal'])) {
            $data['auth_modal'] = $config['auth_modal'];
        }

        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_IGNORE);
    }

    /**
     * 主色派生 token（显式 rgba，避免 CSS color-mix 在暗色下不可控）。
     * 非 6 位十六进制（含 5、7 位等 v10 放行但无法解析的写法）回退到 v10 的固定粉色一组。
     *
     * @return array<string, string>
     */
    public static function accentDerivativeTokens(string $accentHex): array
    {
        $hex = self::normalizeHex($accentHex);
        if (preg_match('/^#([0-9a-f]{6})$/', $hex, $m) !== 1) {
            return [
                'hover'         => '#ff85a8',
                'soft'          => 'rgba(251, 114, 153, 0.12)',
                'tint'          => 'rgba(251, 114, 153, 0.28)',
                'glow'          => 'rgba(251, 114, 153, 0.25)',
                'border'        => 'rgba(251, 114, 153, 0.18)',
                'border_strong' => 'rgba(251, 114, 153, 0.35)',
                'focus_ring'    => 'rgba(251, 114, 153, 0.55)',
            ];
        }

        $r = (int) hexdec(substr($m[1], 0, 2));
        $g = (int) hexdec(substr($m[1], 2, 2));
        $b = (int) hexdec(substr($m[1], 4, 2));

        return [
            'hover'         => sprintf('#%02x%02x%02x', (int) round($r * 0.88 + 255 * 0.12), (int) round($g * 0.88 + 255 * 0.12), (int) round($b * 0.88 + 255 * 0.12)),
            'soft'          => sprintf('rgba(%d, %d, %d, 0.12)', $r, $g, $b),
            'tint'          => sprintf('rgba(%d, %d, %d, 0.28)', $r, $g, $b),
            'glow'          => sprintf('rgba(%d, %d, %d, 0.25)', $r, $g, $b),
            'border'        => sprintf('rgba(%d, %d, %d, 0.18)', $r, $g, $b),
            'border_strong' => sprintf('rgba(%d, %d, %d, 0.35)', $r, $g, $b),
            'focus_ring'    => sprintf('rgba(%d, %d, %d, 0.55)', $r, $g, $b),
        ];
    }

    private static function accentDerivativeCssFragment(string $accentHex): string
    {
        $d = self::accentDerivativeTokens($accentHex);

        return '--c-accent-hover:' . $d['hover'] . ';'
            . '--c-accent-soft:' . $d['soft'] . ';'
            . '--c-accent-tint:' . $d['tint'] . ';'
            . '--c-accent-glow:' . $d['glow'] . ';'
            . '--c-accent-border:' . $d['border'] . ';'
            . '--c-accent-border-strong:' . $d['border_strong'] . ';'
            . '--c-accent-focus-ring:' . $d['focus_ring'] . ';';
    }

    /** v10 `normalizeHex:5536`。 */
    private static function normalizeHex(string $value): string
    {
        $value = strtolower(trim($value));
        if (preg_match('/^#([0-9a-f]{3,8})$/', $value, $m) !== 1) {
            return $value;
        }

        $h   = $m[1];
        $len = strlen($h);
        if ($len === 3 || $len === 4) {
            $h = $h[0] . $h[0] . $h[1] . $h[1] . $h[2] . $h[2];
        } elseif ($len >= 6) {
            $h = substr($h, 0, 6);
        }

        return '#' . $h;
    }
}
