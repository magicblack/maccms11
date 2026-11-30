<?php

declare(strict_types=1);

namespace app\common\service\themedesign;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\util\GbookText;
use app\common\util\LegacyUploadUrl;

/**
 * 主题设计器草稿的白名单消毒。纯函数，不碰存储、
 * 配置与容器。
 *
 * 逐段对应 v10 `application/admin/controller/ThemeDesign.php`
 * （分支 `self-operated-site`）：`validHex:2801`、`sanitizeGlobalLogo:2244`、
 * `sanitizeWizardStep:2264`、`sanitizeTypeIds:2350`、7 套配色预设
 * `schemePresets:278`、6 个字体栈 `fontOptions:313`。判断规则不改，
 * 「非法键**忽略**、其余合规键照常生效」的容错口径也不改（不是整体拒绝）。
 *
 * `mac_filter_xss()` 用仓库里已有的逐行移植 {@see GbookText::filterXss()}。
 *
 * 不收 v10 `site_chrome` 步骤里的 `header_chrome`：它的作用是改写 Page Builder
 * 页面树（`applyHeaderChromeToDraftPages:698`），属 B 段。 补上 `homepage` 步骤
 * （首页区块开关与排序，非 Page Builder 页面树）。
 */
final class ThemeDesignSanitizer
{
    /**
     * 草稿 PUT 接受的 step：A 段四步、`homepage`（区块 `sections`，；或 Page Builder `page`，）、
     * Page Builder 的 `page` 与版式 `preset` / `preset_reset`。
     */
    public const STEPS = ['attributes', 'navbar', 'footer', 'site_chrome', 'homepage', 'page', 'preset', 'preset_reset', 'auth_modal'];

    /** v10 `sectionCatalog():191`：首页区块消毒白名单（含历史键）；顺序仅作兼容。 */
    public const SECTION_KEYS = [
        'hero', 'vod_hot', 'vod_latest', 'rank_week', 'art_list', 'topic_list',
        'live_list', 'manga_list', 'rank_modules', 'website_list', 'gbook_list',
    ];

    /**
     * 设计器目录 / 出厂默认：仅列出内建 default 主题真正消费的键（{@see ThemeHomepageSections::DEFAULT_ORDER} + hero）。
     * `rank_week` / `website_list` / `gbook_list` 在 default 无对应板块，从前端目录移除，避免无效开关。
     */
    public const EFFECTIVE_SECTION_KEYS = [
        'hero', 'vod_hot', 'vod_latest', 'art_list', 'topic_list',
        'live_list', 'manga_list', 'rank_modules',
    ];

    public const COLOR_KEYS = ['accent', 'accent_ink', 'bg', 'surface', 'surface_2', 'text', 'text_muted', 'border'];

    public const DEFAULT_SCHEME = 'indigo';

    public const DEFAULT_FONT = "Inter, 'Noto Sans SC', system-ui, sans-serif";

    public const FONT_SIZE_MIN = 12;

    public const FONT_SIZE_MAX = 22;

    public const FONT_SIZE_DEFAULT = 16;

    /**
     * 字体栈白名单，顺序即 v10 展示顺序；key 是写进草稿的值，value 是语言包 key
     * （`theme_design.font.*`，九语言）。
     */
    public const FONT_STACKS = [
        "Inter, 'Noto Sans SC', system-ui, sans-serif"        => 'theme_design.font.inter',
        "'Noto Sans SC', system-ui, sans-serif"               => 'theme_design.font.noto',
        "'Microsoft YaHei','微软雅黑', system-ui, sans-serif" => 'theme_design.font.yahei',
        "Georgia,'Noto Serif SC', serif"                      => 'theme_design.font.serif',
        "KaiTi,'楷体',STKaiti,'华文楷体',KaiTi_GB2312,serif"  => 'theme_design.font.kaiti',
        "system-ui,-apple-system,'Segoe UI', sans-serif"      => 'theme_design.font.system',
    ];

    /**
     * 7 套配色预设：key => 8 色。名称走语言包 `theme_design.scheme.{key}`。
     *
     * @return array<string, array<string, string>>
     */
    public static function schemePresets(): array
    {
        return [
            'indigo' => [
                'accent'    => '#4f46e5', 'accent_ink' => '#ffffff', 'bg' => '#f4f6f9', 'surface' => '#ffffff',
                'surface_2' => '#eef1f6', 'text' => '#1a1d23', 'text_muted' => '#6b7280', 'border' => '#e5e8ee',
            ],
            'ocean' => [
                'accent'    => '#0ea5e9', 'accent_ink' => '#ffffff', 'bg' => '#f3f7fb', 'surface' => '#ffffff',
                'surface_2' => '#eaf2f9', 'text' => '#0f2233', 'text_muted' => '#5b7488', 'border' => '#dbe7f1',
            ],
            'sunset' => [
                'accent'    => '#f97316', 'accent_ink' => '#ffffff', 'bg' => '#fbf6f2', 'surface' => '#ffffff',
                'surface_2' => '#f6ece3', 'text' => '#2a1d14', 'text_muted' => '#8a7160', 'border' => '#ecdfd3',
            ],
            'forest' => [
                'accent'    => '#16a34a', 'accent_ink' => '#ffffff', 'bg' => '#f3f8f4', 'surface' => '#ffffff',
                'surface_2' => '#e9f2ec', 'text' => '#14241a', 'text_muted' => '#5c7466', 'border' => '#d7e7dc',
            ],
            'rose' => [
                'accent'    => '#e11d48', 'accent_ink' => '#ffffff', 'bg' => '#fbf3f5', 'surface' => '#ffffff',
                'surface_2' => '#f6e7ec', 'text' => '#2a141b', 'text_muted' => '#8a6070', 'border' => '#ecd5dd',
            ],
            'slate' => [
                'accent'    => '#475569', 'accent_ink' => '#ffffff', 'bg' => '#f4f5f7', 'surface' => '#ffffff',
                'surface_2' => '#eceef2', 'text' => '#1a1d23', 'text_muted' => '#6b7280', 'border' => '#e2e5ea',
            ],
            'midnight' => [
                'accent'    => '#e50914', 'accent_ink' => '#ffffff', 'bg' => '#0f1115', 'surface' => '#171a21',
                'surface_2' => '#1e222b', 'text' => '#e8eaed', 'text_muted' => '#9aa0a8', 'border' => '#2a2f3a',
            ],
        ];
    }

    /** v10 `validHex:2801`：`#` 加 3 到 8 位十六进制（含 5、7 位，照抄）。 */
    public static function validHex(mixed $value): bool
    {
        return is_string($value) && preg_match('/^#[0-9a-fA-F]{3,8}$/', $value) === 1;
    }

    /** v10 `sanitizeGlobalLogo:2244`：logo / 头像 / 页脚链接 url 共用。 */
    public static function sanitizeGlobalLogo(mixed $logo): string
    {
        $logo = trim(GbookText::filterXss(is_scalar($logo) ? (string) $logo : ''));
        if ($logo === '') {
            return '';
        }

        if (preg_match('#^(https?:)?//#i', $logo) === 1 || $logo[0] === '/' || $logo[0] === '.') {
            return mb_substr($logo, 0, 500, 'UTF-8');
        }

        return mb_substr((string) preg_replace('/[^a-z0-9_\/.\-]/i', '', $logo), 0, 500);
    }

    /**
     * ：logo / 默认头像来自后台上传，上传响应是带域名的公开地址；存库前收成 `uploads/…` / `upload/…` 键，
     * 换域名或换网关后仍能按当前磁盘前缀拼出地址。页脚链接不走这里（可能是站外链接）。
     */
    public static function sanitizeUploadedImage(mixed $value): string
    {
        return LegacyUploadUrl::canonicalUploadReference(self::sanitizeGlobalLogo($value));
    }

    /**
     * v10 `sanitizeTypeIds:2350`：整型化、只留正数、去重。
     *
     * @return array<int, int>
     */
    public static function sanitizeTypeIds(mixed $ids): array
    {
        if (!is_array($ids)) {
            return [];
        }

        $out = [];
        foreach ($ids as $id) {
            $id = (int) (is_scalar($id) ? $id : 0);
            if ($id > 0) {
                $out[] = $id;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * v10 `sanitizeWizardStep:2264`（`attributes`/`navbar`/`footer` 三步）与 `homepage`。
     * 返回只含通过白名单的键，由调用方合并进草稿；未知 step 返回空数组。
     *
     * @param array<mixed> $data
     *
     * @return array<string, mixed>
     */
    public static function sanitizeWizardStep(string $step, array $data): array
    {
        if ($step === 'attributes') {
            return self::sanitizeAttributes($data);
        }

        if ($step === 'navbar') {
            // ：自定义连接支持一/二级（children），一级最多 8 条。
            return [
                'type_ids' => self::sanitizeTypeIds($data['type_ids'] ?? []),
                'links'    => array_slice(self::sanitizeDesignLinks($data['links'] ?? [], true), 0, 8),
            ];
        }

        if ($step === 'footer') {
            return [
                'type_ids' => self::sanitizeTypeIds($data['type_ids'] ?? []),
                'links'    => self::sanitizeDesignLinks($data['links'] ?? [], false),
            ];
        }

        if ($step === 'homepage') {
            return self::sanitizeHomepageStep($data);
        }

        return [];
    }

    /**
     * `homepage` 步骤：
     * `sections` 必须是数组，每项 `key` 必须在 11 个目录键（或显式 `custom`）内且不重复，数组顺序即展示顺序。
     * **与其它 step 的「非法键忽略」不同**：未知/重复区块、`sections` 缺失或不是数组一律 422（issue 验收 3），
     * 不静默丢弃，否则站长看到保存成功、前台少一块却无从得知。
     *
     * 可选字段照 v10 `sanitizeGeneratedSections:1309` 的白名单与钳制（供主题 AI 写回）；
     * `enabled` 照 v10 的宽容判定：仅 false / 0 / '0' / 'false' 为停用，缺省为启用。
     *
     * @param array<mixed> $data
     *
     * @return array{sections: array<int, array<string, mixed>>}
     */
    public static function sanitizeHomepageStep(array $data): array
    {
        if (!isset($data['sections']) || !is_array($data['sections'])) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $seen = [];
        foreach ($data['sections'] as $item) {
            if (!is_array($item)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            if (self::isCustomHomepageSection($item)) {
                continue;
            }

            $key = self::homepageSectionKey($item);
            if (!in_array($key, self::SECTION_KEYS, true) || isset($seen[$key])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $seen[$key] = true;
        }

        return ['sections' => self::sanitizeHomepageSections($data['sections'])];
    }

    /**
     * 宽容版区块消毒（迁移与主题 AI 用，）：非法/重复的目录键直接丢弃，
     * 而不是让整个迁移失败；顺序保留，`custom` 项按出现顺序重新编号。
     *
     * @param array<mixed> $list
     *
     * @return array<int, array<string, mixed>>
     */
    public static function sanitizeHomepageSections(array $list): array
    {
        $sections = [];
        $seen     = [];
        $custom   = 0;
        foreach ($list as $item) {
            if (!is_array($item)) {
                continue;
            }

            $isCustom = self::isCustomHomepageSection($item);
            if ($isCustom) {
                $key = 'custom_' . (++$custom);
            } else {
                $key = self::homepageSectionKey($item);
                if (!in_array($key, self::SECTION_KEYS, true) || isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
            }

            $enabled = $item['enabled'] ?? true;
            $section = [
                'key'     => $key,
                'enabled' => !($enabled === false || $enabled === 0 || $enabled === '0' || $enabled === 'false'),
            ];

            if (isset($item['num']) && is_numeric($item['num'])) {
                $num = (int) $item['num'];
                if ($num >= 1 && $num <= 30) {
                    $section['num'] = $num;
                }
            }
            if (isset($item['layout']) && is_scalar($item['layout'])) {
                $layout = strtolower(trim((string) $item['layout']));
                if (in_array($layout, ['slider', 'grid', 'list'], true)) {
                    $section['layout'] = $layout;
                }
            }
            if (isset($item['by']) && is_scalar($item['by'])) {
                $by = strtolower(trim((string) $item['by']));
                if (in_array($by, ['hits', 'time', 'score'], true)) {
                    $section['by'] = $by;
                }
            }
            if (isset($item['period']) && is_scalar($item['period'])) {
                $period = strtolower(trim((string) $item['period']));
                if (in_array($period, ['day', 'week', 'month', 'all'], true)) {
                    $section['period'] = $period;
                }
            }
            if (isset($item['type_id']) && is_numeric($item['type_id']) && (int) $item['type_id'] > 0) {
                $section['type_id'] = (int) $item['type_id'];
            }
            if ($isCustom) {
                $section['custom']       = true;
                $ctype                   = isset($item['content_type']) && is_scalar($item['content_type']) ? strtolower(trim((string) $item['content_type'])) : 'vod';
                $section['content_type'] = in_array($ctype, ['vod', 'art', 'manga', 'rank'], true) ? $ctype : 'vod';
                $title                   = isset($item['title']) && is_scalar($item['title']) ? trim(strip_tags((string) $item['title'])) : '';
                $section['title']        = mb_substr($title, 0, 60, 'UTF-8');
            }

            $sections[] = $section;
        }

        return $sections;
    }

    /**
     * v10 `sanitizeGeneratedSections:1309` 的 custom 判定：显式 `custom` 或 `custom_N` 键。
     *
     * @param array<mixed> $item
     */
    private static function isCustomHomepageSection(array $item): bool
    {
        $flag = $item['custom'] ?? null;
        $key  = $item['key']    ?? null;

        if (in_array($flag, [true, 1, '1', 'true'], true) || $key === 'custom') {
            return true;
        }

        return is_string($key) && preg_match('/^custom_\d+\z/', $key) === 1;
    }

    /**
     * @param array<mixed> $item
     */
    private static function homepageSectionKey(array $item): string
    {
        return isset($item['key']) && is_scalar($item['key']) ? trim((string) $item['key']) : '';
    }

    /**
     * v10 `save_step` 的 `site_chrome` 分支里 `attributes` 子对象的白名单
     * （`:3380-3405`，去掉 B 段的 `header_chrome`）：只有出现的键才进结果。
     *
     * @param array<mixed> $attributes
     *
     * @return array<string, string>
     */
    public static function sanitizeSiteChromeAttributes(array $attributes): array
    {
        $out = [];
        foreach (['logo', 'footer_copyright', 'default_avatar'] as $key) {
            if (!array_key_exists($key, $attributes)) {
                continue;
            }

            $out[$key] = $key === 'footer_copyright'
                ? self::sanitizeFooterCopyright($attributes[$key])
                : self::sanitizeUploadedImage($attributes[$key]);
        }

        return $out;
    }

    /**
     * @param array<mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function sanitizeAttributes(array $data): array
    {
        $out = [];
        foreach (['logo', 'footer_copyright', 'default_avatar'] as $key) {
            if (!array_key_exists($key, $data)) {
                continue;
            }

            $out[$key] = $key === 'footer_copyright'
                ? self::sanitizeFooterCopyright($data[$key])
                : self::sanitizeUploadedImage($data[$key]);
        }

        $presets = self::schemePresets();
        if (isset($data['color_scheme'])) {
            $scheme = trim(is_scalar($data['color_scheme']) ? (string) $data['color_scheme'] : '');
            if ($scheme === 'custom') {
                $out['color_scheme'] = 'custom';
            } elseif (isset($presets[$scheme])) {
                $out['color_scheme'] = $scheme;
                $out['colors']       = $presets[$scheme];
            }
        }

        if (isset($data['colors']) && is_array($data['colors'])) {
            $colors = [];
            foreach (self::COLOR_KEYS as $key) {
                $value = $data['colors'][$key] ?? '';
                if (self::validHex($value)) {
                    $colors[$key] = $value;
                }
            }

            if ($colors !== []) {
                $out['colors'] = array_merge($presets[self::DEFAULT_SCHEME], $colors);
                if (!isset($out['color_scheme'])) {
                    $out['color_scheme'] = 'custom';
                }
            }
        }

        if (isset($data['font_family'])) {
            $font = trim(is_scalar($data['font_family']) ? (string) $data['font_family'] : '');
            if ($font !== '' && array_key_exists($font, self::FONT_STACKS)) {
                $out['font_family'] = $font;
            }
        }

        if (isset($data['font_size'])) {
            $size = (int) (is_scalar($data['font_size']) ? $data['font_size'] : 0);
            if ($size >= self::FONT_SIZE_MIN && $size <= self::FONT_SIZE_MAX) {
                $out['font_size'] = $size;
            }
        }

        return $out;
    }

    private static function sanitizeFooterCopyright(mixed $value): string
    {
        return mb_substr(GbookText::filterXss(is_scalar($value) ? (string) $value : ''), 0, 500, 'UTF-8');
    }

    /**
     * 页脚 / 顶栏自定义连接共用消毒。
     * `$withChildren=true` 时保留一级下的 `children`（仅一层，每组最多 24 条二级）。
     *
     * @param mixed $raw
     *
     * @return list<array{text: string, url: string, children?: list<array{text: string, url: string}>}>
     */
    private static function sanitizeDesignLinks(mixed $raw, bool $withChildren = false): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $links = [];
        foreach ($raw as $link) {
            if (!is_array($link)) {
                continue;
            }

            $rawText = $link['text'] ?? '';
            $text    = mb_substr(GbookText::filterXss(is_scalar($rawText) ? (string) $rawText : ''), 0, 100, 'UTF-8');
            $url     = self::sanitizeGlobalLogo($link['url'] ?? '');
            $row     = ['text' => $text, 'url' => $url];

            if ($withChildren) {
                // 一级必须有文案；二级不再嵌套。
                if ($text === '') {
                    continue;
                }
                $children = array_slice(self::sanitizeDesignLinks($link['children'] ?? [], false), 0, 24);
                if ($children !== []) {
                    $row['children'] = $children;
                }
            } elseif ($text === '' && $url === '') {
                continue;
            }

            $links[] = $row;
        }

        return $links;
    }
}
