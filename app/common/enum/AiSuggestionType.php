<?php

declare(strict_types=1);

namespace app\common\enum;

/**
 * `ai_suggestion.type` 枚举（阶段 16「AI 与数据分析」计划任务包 16D
 * 交付前四种，阶段 18「插件体系」计划任务包 18C `aicontent` 插件新增
 * `Title`/`Body` 两种——18C 范围裁定「只能新增 type 取值，复用既有
 * enqueue/accept/reject 链路，不自建草稿表」）。每个类型对应一个
 * "采纳时要写回内容表的目标"：
 *
 * - `Tag`：标签，采纳时写 `content_tag`（`app\common\service\TagService::
 *   sync()`），建议值/原值均为逗号分隔的标签名字符串。
 * - `Summary`：简介，采纳时写内容表 `blurb` 列。
 * - `SeoTitle`/`SeoDescription`：SEO 标题/描述，采纳时写
 *   `20260920000802_add_seo_fields_to_content_tables.php` 新增的
 *   `seo_title`/`seo_des` 列（vod/art/manga 原本没有这两列，实测只有
 *   `type`/`topic` 两组表已有同名列，`actor`/`website`/`live` 没有，
 *   本包把 `type`/`topic` 的形状补齐到内容三表，接入 `SeoMetaService`
 *   详情页渲染不在本包范围，见该迁移类文档）。
 * - `Title`：标题，采纳时写内容表 `name` 列（18C 新增，对应
 *   `plugin\aicontent\AicontentPlugin` 在 `vod.before_save` 钩子里
 *   发现标题缺失时排队的草稿建议）。
 * - `Body`：正文段落，采纳时写内容表 `content` 列（18C 新增，同上，
 *   对应影片详细介绍缺失时的草稿建议）。
 *
 * - `TypeId`：分类归属，建议值/原值均为分类 id 的十进制串
 *   （原值 `0`=未分类）；候选限定在「同 mid、`status=1`」的现有分类内，模型给出候选之外的 id 或 0 视为无建议；
 *   采纳时同时写 `type_id` 与冗余列 `type_id_1`（=所选分类的 `pid`）。
 *
 * `Tag` 不对应单一列，`contentColumn()` 对它返回 `null`——`
 * AiSuggestionService` 据此分流到 `TagService`，其余种类统一走
 * "读/写内容表某一列"的通用路径。
 */
enum AiSuggestionType: string
{
    case Tag            = 'tag';
    case Summary        = 'summary';
    case SeoTitle       = 'seo_title';
    case SeoDescription = 'seo_description';
    case Title          = 'title';
    case Body           = 'body';
    case TypeId         = 'type_id';

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    public function isTag(): bool
    {
        return $this === self::Tag;
    }

    /**
     * 采纳时要写回内容表的列名；`Tag` 不对应单一列，返回 `null`。
     */
    public function contentColumn(): ?string
    {
        return match ($this) {
            self::Tag            => null,
            self::Summary        => 'blurb',
            self::SeoTitle       => 'seo_title',
            self::SeoDescription => 'seo_des',
            self::Title          => 'name',
            self::Body           => 'content',
            self::TypeId         => 'type_id',
        };
    }

    /**
     * 拼进 AI 提示词的类型说明，供 `AiSuggestionService::buildPrompt()`
     * 渲染 `{type_label}` 占位符使用。
     */
    public function label(): string
    {
        return match ($this) {
            self::Tag            => '标签（逗号分隔的多个标签名）',
            self::Summary        => '简介',
            self::SeoTitle       => 'SEO 标题',
            self::SeoDescription => 'SEO 描述',
            self::Title          => '标题',
            self::Body           => '正文段落',
            self::TypeId         => '分类归属',
        };
    }
}
