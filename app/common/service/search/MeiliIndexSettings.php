<?php

declare(strict_types=1);

namespace app\common\service\search;

/**
 * 阶段 5D-1「索引与同步管道」计划：v11 版索引 settings（searchable/
 * filterable/sortable/rankingRules/typoTolerance）。字段集合对应
 * `MeiliDocumentMapper` 产出的文档结构，逐字段的取舍见该类 docblock。
 *
 * **相对 v10 的取舍**（v10 `MeilisearchService.php:106-142`：searchable 24 /
 * filterable 15 / sortable 2 / rankingRules 8 条、无同义词无停用词）：
 * - 本表是参考基准而非照抄对象（母计划「核心裁定」）——字段名/数量因
 *   v11 表结构不同而不同，但「一个不少」体现在筛选维度覆盖面上：主分类
 *   （`type_id`/`type_id_1`）、推荐级别（`level`）、地区/语种（`area`/
 *   `content_lang`）、年份（`year`）、状态类（`is_locked`/`is_end`/
 *   `copyright`）、演职员（`actors`/`directors`/`writers`/`crew`）、标签/
 *   分类（`tags`/`classes`）、统计类（`score`/`hits*`）全部覆盖。
 * - **同义词、停用词维持 v10 的「不做」**——这是语言学配置决策，本批次
 *   不引入，留给需要时的独立批次评估（不是遗漏，是范围裁定）。
 * - `typoTolerance` 保持 Meili 默认行为（启用，`minWordSizeForTypos`
 *   默认 `{oneTypo: 5, twoTypos: 9}`），只是像 v10 一样显式在 settings 里
 *   声明出来，不依赖「不配置就是默认值」的隐式行为。
 * - `rankingRules` 在 Meili 默认 6 条规则后追加 `level:desc`/`hits:desc`
 *   两条兜底排序——推荐级别高、点击量高的内容在相关性打平时优先展示，
 *   共 8 条（与 v10 数量巧合一致，但取舍理由是本批次独立给出的，不是
 *   对照 v10 凑数）。
 */
final class MeiliIndexSettings
{
    private function __construct()
    {
    }

    /**
     * @return array<int, string>
     */
    public static function searchableAttributes(): array
    {
        // 相对顺序照 v10 `MeilisearchService::indexSettingsPayload()`（`MeilisearchService.php:106-114`）：
        // 主字段与演职员/标签（v10 title subtitle en extra tags）→ 拼音→ 繁简→ 简介正文。
        // Meili 的 `attribute` 排序规则按这个顺序加权。
        return [
            'name', 'sub', 'en',
            'actors', 'directors', 'writers', 'crew',
            'tags',
            'name_py', 'name_initials', 'sub_py', 'sub_initials',
            'extra_py', 'extra_initials', 'tags_py', 'tags_initials',
            'name_t2s', 'name_s2t', 'sub_t2s', 'sub_s2t', 'tags_t2s', 'tags_s2t',
            'blurb', 'content_text',
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function filterableAttributes(): array
    {
        return [
            'mid', 'type_id', 'type_id_1', 'letter', 'level', 'status', 'is_locked',
            'area', 'content_lang', 'year', 'state', 'version', 'serial', 'weekday',
            'is_end', 'copyright', 'sex', 'vod_id', 'actor_id', 'sort', 'mid_scope',
            'age_rating', 'orientation', 'is_vip',
            'tags', 'classes', 'actors', 'directors', 'writers', 'crew',
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function sortableAttributes(): array
    {
        return [
            'level', 'score', 'hits', 'hits_day', 'hits_week', 'hits_month',
            'created_at', 'updated_at', 'year', 'sort', 'total',
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function rankingRules(): array
    {
        return ['words', 'typo', 'proximity', 'attribute', 'sort', 'exactness', 'level:desc', 'hits:desc'];
    }

    /**
     * @return array{oneTypo: int, twoTypos: int}
     */
    public static function typoToleranceMinWordSize(): array
    {
        return ['oneTypo' => 5, 'twoTypos' => 9];
    }

    /**
     * `PATCH /indexes/{uid}/settings` 请求体。
     *
     * @return array<string, mixed>
     */
    public static function toArray(): array
    {
        return [
            'searchableAttributes' => self::searchableAttributes(),
            'filterableAttributes' => self::filterableAttributes(),
            'sortableAttributes'   => self::sortableAttributes(),
            'rankingRules'         => self::rankingRules(),
            'typoTolerance'        => [
                'enabled'             => true,
                'minWordSizeForTypos' => self::typoToleranceMinWordSize(),
            ],
        ];
    }
}
