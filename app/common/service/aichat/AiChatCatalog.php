<?php

declare(strict_types=1);

namespace app\common\service\aichat;

/**
 * AI 对话 / AI 搜索按模块检索用的表与列映射。
 *
 * `mid` 取 v11 通用口径：1 影片 2 文章 3 专题 8 演员 9 角色 11 网址 12 漫画。v10 对话接口里的 12 是「剧情」、13 是漫画——
 * v11 的 12 就是漫画，剧情不作为对话 `mid`（v11 剧情是影片的子表 `vod_plot`，按影片检索时不单列，见 `docs/contracts/ai-chat.md`）。
 *
 * - `searchColumns`：SQL 兜底 `LIKE` 的列（v10 的 `*_tag` 列在 v11 是 `content_tag` 关联，不参与；影片另有演员 `vod_person` 命中）。
 * - `actorSql`：卡片「演员」字段的取值（v10 影片是 `vod_actor`、文章 `art_from`、专题 `topic_remarks`……）。
 */
final class AiChatCatalog
{
    /**
     * @var array<int, array{table: string, type: string, searchColumns: list<string>, actorSql: string}>
     */
    private const MODULES = [
        1  => ['table' => 'vod', 'type' => 'vod', 'searchColumns' => ['name', 'sub', 'blurb'], 'actorSql' => "(SELECT GROUP_CONCAT(p.name ORDER BY p.sort SEPARATOR ',') FROM vod_person p WHERE p.vod_id = vod.id AND p.role = 1)"],
        2  => ['table' => 'art', 'type' => 'art', 'searchColumns' => ['name', 'sub', 'blurb'], 'actorSql' => 'art.author'],
        3  => ['table' => 'topic', 'type' => 'topic', 'searchColumns' => ['name', 'sub', 'blurb'], 'actorSql' => 'topic.remarks'],
        8  => ['table' => 'actor', 'type' => 'actor', 'searchColumns' => ['name', 'alias', 'works'], 'actorSql' => 'actor.alias'],
        9  => ['table' => 'role', 'type' => 'role', 'searchColumns' => ['name', 'actor_name', 'remarks'], 'actorSql' => 'role.actor_name'],
        11 => ['table' => 'website', 'type' => 'website', 'searchColumns' => ['name', 'sub', 'blurb'], 'actorSql' => 'website.remarks'],
        12 => ['table' => 'manga', 'type' => 'manga', 'searchColumns' => ['name', 'sub', 'blurb', 'author'], 'actorSql' => 'manga.author'],
    ];

    /** 对话 `mid` => `ai_search.module` 里的模块名 / 提示词里的模块名。 */
    public const MODULE_BY_MID = [1 => 'vod', 2 => 'art', 3 => 'topic', 8 => 'actor', 9 => 'role', 11 => 'website', 12 => 'manga'];

    /** v10 对话接口的漫画 mid（v10 `AiChatService.php:85` 的 `13 => 'manga'`）。 */
    public const V10_MANGA_MID = 13;

    private function __construct()
    {
    }

    /** ：v10 客户端传的 13（漫画）换成 v11 的 12；其余原样。 */
    public static function normalizeMid(int $mid): int
    {
        return $mid === self::V10_MANGA_MID ? 12 : $mid;
    }

    /**
     * @return array{table: string, type: string, searchColumns: list<string>, actorSql: string}|null
     */
    public static function forMid(int $mid): ?array
    {
        return self::MODULES[$mid] ?? null;
    }

    /** 模块名反查 mid；不认识的返回 null。 */
    public static function midByModule(string $module): ?int
    {
        $found = array_search($module, self::MODULE_BY_MID, true);

        return $found === false ? null : (int) $found;
    }
}
