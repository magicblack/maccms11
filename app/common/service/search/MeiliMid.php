<?php

declare(strict_types=1);

namespace app\common\service\search;

/**
 * 阶段 5D-1「索引与同步管道」计划：全站可入索引的 7 种内容类型的 `mid`
 * 常量与主表名映射。权威口径（作者指定，勿改）：
 * **1=vod 2=art 3=topic 8=actor 9=role 11=website 12=manga**。
 *
 * 与 `KlassService::ALLOWED_MID`/`TypeService::ALLOWED_MID` 是同一份白名单
 * （只是 `TypeService`/`KlassService` 额外允许 `0`=通用，这里没有「通用」
 * 内容，不含 `0`）；与 `RecycleBinService::recycle()/restore()` 调用方传入
 * 的 `$table`/`$domain` 参数（两者对这 7 个模块恒相等，见各 Service 调用点）
 * 互相印证。
 */
final class MeiliMid
{
    public const VOD     = 1;
    public const ART     = 2;
    public const TOPIC   = 3;
    public const ACTOR   = 8;
    public const ROLE    = 9;
    public const WEBSITE = 11;
    public const MANGA   = 12;

    /** @var array<int, string> mid => 主表名 */
    private const TABLE_BY_MID = [
        self::VOD     => 'vod',
        self::ART     => 'art',
        self::TOPIC   => 'topic',
        self::ACTOR   => 'actor',
        self::ROLE    => 'role',
        self::WEBSITE => 'website',
        self::MANGA   => 'manga',
    ];

    /** @var array<string, int> 主表名 => mid，`RecycleBinService` 的 `$table`/`$domain` 就是这些表名 */
    private const MID_BY_TABLE = [
        'vod'     => self::VOD,
        'art'     => self::ART,
        'topic'   => self::TOPIC,
        'actor'   => self::ACTOR,
        'role'    => self::ROLE,
        'website' => self::WEBSITE,
        'manga'   => self::MANGA,
    ];

    private function __construct()
    {
    }

    public static function isKnown(int $mid): bool
    {
        return array_key_exists($mid, self::TABLE_BY_MID);
    }

    /**
     * @return array<int, string> mid => 主表名，全部 7 个模块，供
     *                            `MeiliReindex` 全量重建时遍历
     */
    public static function all(): array
    {
        return self::TABLE_BY_MID;
    }

    public static function table(int $mid): string
    {
        return self::TABLE_BY_MID[$mid] ?? throw new \InvalidArgumentException("未知 mid: {$mid}");
    }

    public static function midForTable(string $table): ?int
    {
        return self::MID_BY_TABLE[$table] ?? null;
    }

    /**
     * Meili 文档主键：`"{mid}_{rid}"`，与 v10 `MeilisearchService.php:93`
     * 的主键格式一致（移植「能力」的一部分——多类型共享一个索引时，主键
     * 必须能唯一区分「同一个数字 id 但属于不同模块」的两条内容）。
     */
    public static function documentId(int $mid, int $rid): string
    {
        return "{$mid}_{$rid}";
    }
}
