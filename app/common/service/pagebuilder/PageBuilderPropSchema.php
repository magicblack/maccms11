<?php

declare(strict_types=1);

namespace app\common\service\pagebuilder;

/**
 * 将 kit component.json props 转为搭建器 catalog / 属性面板 schema（对齐 v10 traitsFromCatalog）。
 */
final class PageBuilderPropSchema
{
    /**
     * @param array<string, mixed> $propDef
     *
     * @return array{type: string, label_key: string, label?: string, default: mixed, min?: int|float, max?: int|float, step?: int|float, option_source?: string, mid?: int, options?: list<array{label_key: string, value: string, label: string}>}
     */
    public static function fieldSchema(string $componentId, string $propName, array $propDef): array
    {
        $traitKey = (string) ($propDef['trait'] ?? $propName);
        $labelKey = self::labelKeyForProp($propName, $traitKey);

        $type = (string) ($propDef['type'] ?? 'string');
        $ui   = match ($type) {
            'number'           => 'number',
            'boolean'          => 'switch',
            'enum', 'category' => 'select',
            'image'            => 'image',
            default            => 'text',
        };

        // 字符串图片字段（logo / hero_image 等）走上传控件，对齐 v10 trait 图片体验
        if ($ui === 'text' && self::isImageProp($propName, $traitKey)) {
            $ui = 'image';
        }

        // kit 里 ratio 常标 type=string + trait=cover_ratio；对齐 v10 下拉预设（非自由文本）
        $coverRatioValues = ['default', '16-9', '4-3', '3-4', '2-3', '9-16', '69-40', '20-29', '1-1'];
        if ($traitKey === 'cover_ratio' || ($propName === 'ratio' && $traitKey === 'ratio')) {
            $ui = 'select';
            if (!isset($propDef['values']) || !is_array($propDef['values']) || $propDef['values'] === []) {
                $propDef['values'] = $coverRatioValues;
            }
            $type = 'enum';
        }

        // 专用数组编辑器（ads_grid / bottom_nav）
        if ($type === 'array') {
            $editor = (string) ($propDef['trait'] ?? '');
            $ui     = in_array($editor, ['ads_grid_items', 'bottom_nav_items'], true)
                ? $editor
                : 'text';
        }

        $field = [
            'type'      => $ui,
            'label_key' => $labelKey,
            'label'     => self::resolveLabel($labelKey, $propName),
            'default'   => $propDef['default'] ?? null,
        ];

        if ($ui === 'number') {
            if (isset($propDef['min']) && is_numeric($propDef['min'])) {
                $field['min'] = 0 + $propDef['min'];
            }
            if (isset($propDef['max']) && is_numeric($propDef['max'])) {
                $field['max'] = 0 + $propDef['max'];
            }
            if (isset($propDef['step']) && is_numeric($propDef['step'])) {
                $field['step'] = 0 + $propDef['step'];
            }
        }

        if ($type === 'category') {
            $field['option_source'] = 'category';
            $field['mid']           = isset($propDef['mid']) ? (int) $propDef['mid'] : 1;
            // allow_all 缺省 true（旧组件仍有「全部」）；filmstrip_layout 等显式 false 时透传给 ThemeDesign 过滤 options。
            $field['allow_all'] = !isset($propDef['allow_all']) || (bool) $propDef['allow_all'];
        }

        if ($ui === 'select' && isset($propDef['values']) && is_array($propDef['values'])) {
            $field['options'] = self::enumOptions($componentId, $propName, $traitKey, $propDef['values']);
        }

        return $field;
    }

    /**
     * @param array<mixed> $propDef
     */
    public static function shouldExposeProp(string $componentId, string $propName, array $propDef): bool
    {
        $type = (string) ($propDef['type'] ?? 'string');
        if ($type === 'array') {
            $trait = (string) ($propDef['trait'] ?? '');
            return in_array($trait, ['ads_grid_items', 'bottom_nav_items'], true)
                && in_array($componentId, ['ads_grid', 'bottom_nav'], true)
                && $propName === 'items';
        }
        if ($componentId === 'sec_heading' && $propName === 'title_lang') {
            return false;
        }
        if ($componentId === 'paging' && $propName === 'class') {
            return false;
        }
        if ($componentId === 'rank_list' && $propName === 'mid') {
            return false;
        }
        // 同页并排多个榜单时由预设写入锚点 id，编辑器不暴露。
        if ($componentId === 'novel_home_rank' && $propName === 'section_id') {
            return false;
        }

        // 方案 F / F5：封面槽由分类 TypeCover 定；ThemeDesign 不再暴露 card/ratio/ratio_w/h 强制覆盖。
        // component.json 仍可保留这些键，sanitizer 继续放行旧 props，渲染侧 TypeCover 非空时忽略。
        $traitKey = (string) ($propDef['trait'] ?? $propName);
        if (in_array($propName, ['card', 'ratio', 'ratio_w', 'ratio_h'], true)
            || in_array($traitKey, ['card', 'cover_ratio', 'ratio'], true)) {
            return false;
        }

        return true;
    }

    private static function labelKeyForProp(string $propName, string $traitKey): string
    {
        $byTrait = [
            'title'              => 'pb_trait_title',
            'icon'               => 'pb_trait_icon',
            'variant'            => 'pb_trait_variant',
            'count'              => 'pb_trait_count',
            'sort'               => 'pb_trait_sort',
            'by'                 => 'pb_trait_sort',
            'layout'             => 'pb_trait_layout',
            'category'           => 'pb_trait_category',
            'bind'               => 'pb_trait_bind',
            'period'             => 'pb_trait_period',
            'card'               => 'pb_trait_cover_orient',
            'cover_ratio'        => 'pb_trait_cover_ratio',
            'ratio'              => 'pb_trait_cover_ratio',
            'rank_style'         => 'pb_trait_rank_style',
            'paging'             => 'pb_trait_paging',
            'refresh'            => 'pb_trait_refresh',
            'pageurl'            => 'pb_trait_pageurl',
            'relation'           => 'pb_trait_relation',
            'member_visual'      => 'pb_trait_member_visual',
            'section_head_sort'  => 'trait_head_sort',
            'section_sort_route' => 'trait_sort_route',
            'empty_preset'       => 'trait_empty_preset',
            'nav_max'            => 'pb_trait_nav_max',
            'nav_search'         => 'pb_trait_nav_search',
            'channel_more'       => 'pb_trait_channel_more',
            'channel_live'       => 'pb_trait_channel_live',
            'channel_gbook'      => 'pb_trait_channel_gbook',
            'channel_map'        => 'pb_trait_channel_map',
            'show_intro'         => 'trait_show_intro',
            'show_toc'           => 'trait_show_toc',
            'show_chapters'      => 'trait_show_chapters',
        ];
        if (isset($byTrait[$traitKey])) {
            return $byTrait[$traitKey];
        }

        $byProp = [
            'title_lang'        => 'trait_title_lang',
            'title_key'         => 'trait_string_key',
            'more_url'          => 'pb_trait_more_url',
            'tabs_from_types'   => 'pb_trait_novel_tabs_from_types',
            'show_more'         => 'trait_show_more',
            'preset'            => 'trait_preset',
            'logo'              => 'trait_logo',
            'image'             => 'trait_image',
            'hero_image'        => 'trait_hero_image',
            'hero_image_mobile' => 'trait_hero_image_mobile',
            'cover'             => 'pb_trait_ads_grid_item_cover',
        ];
        if (isset($byProp[$propName])) {
            return $byProp[$propName];
        }

        return 'trait_' . $traitKey;
    }

    private static function resolveLabel(string $labelKey, string $fallback): string
    {
        $full = 'admin/themedesign/' . $labelKey;
        $t    = lang($full);
        if ($t !== $full && $t !== '') {
            return $t;
        }

        return $fallback;
    }

    /**
     * @param array<mixed> $values
     *
     * @return list<array{label_key: string, value: string, label: string}>
     */
    private static function enumOptions(string $componentId, string $propName, string $traitKey, array $values): array
    {
        $out = [];
        foreach ($values as $val) {
            $v      = is_scalar($val) ? (string) $val : '';
            $optKey = self::optionLabelKey($componentId, $propName, $traitKey, $v);
            $full   = 'admin/themedesign/' . $optKey;
            $label  = lang($full);
            if ($label === $full || $label === '') {
                $label = $v !== '' ? $v : '—';
            }
            $out[] = [
                'label_key' => $optKey,
                'value'     => $v,
                'label'     => $label,
            ];
        }

        return $out;
    }

    private static function optionLabelKey(string $componentId, string $propName, string $traitKey, string $value): string
    {
        if ($traitKey === 'title_mode') {
            return $value === 'type_name' ? 'trait_title_mode_type' : 'trait_title_mode_custom';
        }
        if ($traitKey === 'order') {
            return $value === 'asc' ? 'trait_order_asc' : 'trait_order_desc';
        }
        if ($traitKey === 'variant' && $value !== '') {
            return 'pb_trait_variant_' . str_replace('-', '_', $value);
        }
        if ($traitKey === 'icon') {
            if ($value === '') {
                return 'pb_trait_icon_none';
            }

            return 'pb_trait_icon_' . str_replace('-', '_', $value);
        }
        if ($traitKey === 'sort' || $traitKey === 'by') {
            return 'pb_trait_sort_' . $value;
        }
        if ($traitKey === 'layout') {
            if ($componentId === 'vod_list_np2') {
                return 'np2_layout_' . $value;
            }

            return 'pb_trait_layout_' . $value;
        }
        if ($traitKey === 'bind') {
            return 'pb_trait_bind_' . $value;
        }
        if ($traitKey === 'period') {
            return 'pb_trait_period_' . $value;
        }
        if ($traitKey === 'rank_style') {
            return 'pb_trait_rank_style_' . $value;
        }
        if ($traitKey === 'member_visual') {
            return 'pb_trait_member_visual_' . $value;
        }
        if ($traitKey === 'pageurl') {
            return 'pb_trait_pageurl_' . str_replace('/', '_', $value);
        }
        if ($traitKey === 'auth_layout') {
            return 'trait_auth_layout_' . $value;
        }
        if ($traitKey === 'auth_panel') {
            return 'trait_auth_panel_' . $value;
        }
        if ($traitKey === 'default_tab') {
            return 'trait_tab_' . $value;
        }
        if ($traitKey === 'spacer_size') {
            return 'trait_spacer_' . $value;
        }
        if ($traitKey === 'type_pick') {
            if ($value === 'all') {
                return 'trait_type_all';
            }
            if ($value === 'category') {
                return 'trait_type_category';
            }
            if ($value === 'top_types') {
                return 'trait_type_top_types';
            }
        }
        if ($traitKey === 'order') {
            return $value === 'asc' ? 'trait_order_asc' : 'trait_order_desc';
        }
        if ($traitKey === 'grid_variant') {
            return 'trait_grid_variant_' . $value;
        }
        if ($traitKey === 'filter_preset') {
            return 'trait_filter_preset_' . $value;
        }
        if ($traitKey === 'time_filter') {
            if ($value === '') {
                return 'trait_time_filter_none';
            }
            if ($value === 'today') {
                return 'trait_time_filter_today';
            }
        }
        if ($traitKey === 'section_sort_route' && $value !== '') {
            return 'trait_section_sort_route_' . $value;
        }
        if ($traitKey === 'card' && $value !== '') {
            return 'pb_trait_card_' . str_replace('-', '_', $value);
        }
        if ($traitKey === 'cover_ratio' || $traitKey === 'ratio') {
            return 'pb_trait_ratio_' . str_replace('-', '_', $value);
        }
        if ($traitKey === 'empty_preset') {
            if ($value === '') {
                return 'trait_empty_preset_none';
            }
            if ($value === 'filter') {
                return 'trait_empty_preset_filter';
            }
        }
        if ($traitKey === 'preset' && $componentId === 'novel_home_row') {
            $novel = ['hot' => 'pb_novel_row_hot', 'new' => 'pb_novel_row_new', 'finish' => 'pb_novel_row_finish'];
            if (isset($novel[$value])) {
                return $novel[$value];
            }
        }
        if ($traitKey === 'section_head_sort') {
            if ($value === '') {
                return 'trait_section_head_sort_none';
            }

            return 'trait_section_head_sort_' . $value;
        }

        return 'trait_enum_' . str_replace(['/', '-'], '_', $value);
    }

    /**
     * v10 pushCoverTraits：在 card/ratio 后追加自定义宽高（覆盖预设）。
     *
     * 方案 F / F5：ThemeDesign 已通过 {@see shouldExposeProp()} 隐藏 card/ratio，
     * 故 catalog 侧通常走早退（不再追加 ratio_w/h）。方法保留以免旧调用方断裂；
     * 若将来再次暴露 card/ratio，行为与 v10 一致。
     *
     * @param array<string, array<string, mixed>> $propsSchema
     *
     * @return array<string, array<string, mixed>>
     */
    public static function appendCoverRatioFields(array $propsSchema): array
    {
        if (!isset($propsSchema['card']) && !isset($propsSchema['ratio'])) {
            return $propsSchema;
        }
        if (!isset($propsSchema['ratio_w'])) {
            $propsSchema['ratio_w'] = [
                'type'      => 'number',
                'label_key' => 'pb_trait_ratio_w',
                'label'     => self::resolveLabel('pb_trait_ratio_w', 'ratio_w'),
                // null = 未自定义；宏里 default(0) 走封面比例预设（勿展示成 0/0）
                'default'     => null,
                'min'         => 0,
                'max'         => 999,
                'placeholder' => '',
            ];
        }
        if (!isset($propsSchema['ratio_h'])) {
            $propsSchema['ratio_h'] = [
                'type'        => 'number',
                'label_key'   => 'pb_trait_ratio_h',
                'label'       => self::resolveLabel('pb_trait_ratio_h', 'ratio_h'),
                'default'     => null,
                'min'         => 0,
                'max'         => 999,
                'placeholder' => '',
            ];
        }

        return $propsSchema;
    }

    /**
     * 组件是否声明了封面横竖/比例（用于 sanitizer 放行 ratio_w/h）。
     *
     * @param array<mixed> $schema component.json props
     */
    public static function schemaHasCoverTraits(array $schema): bool
    {
        foreach ($schema as $def) {
            if (!is_array($def)) {
                continue;
            }
            $trait = (string) ($def['trait'] ?? '');
            if ($trait === 'card' || $trait === 'cover_ratio' || $trait === 'ratio') {
                return true;
            }
        }

        return isset($schema['card']) || isset($schema['ratio']);
    }

    private static function isImageProp(string $propName, string $traitKey): bool
    {
        $names = [
            'logo', 'image', 'cover', 'hero_image', 'hero_image_mobile',
            'banner', 'thumb', 'poster', 'avatar', 'bg_image', 'background',
        ];
        if (in_array($propName, $names, true) || in_array($traitKey, $names, true)) {
            return true;
        }
        if (str_ends_with($propName, '_image') || str_ends_with($traitKey, '_image')) {
            return true;
        }
        if ($traitKey === 'empty_image' || $propName === 'empty_image') {
            return true;
        }

        return false;
    }

}
