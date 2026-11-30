<?php

declare(strict_types=1);

namespace app\common\service\image;

use app\common\enum\AnnexMid;

/**
 * 图片本地化 / 附件台账重建的表-模块-字段单一来源（阶段 18T「图片本地化
 * 与附件台账工具」计划 §1/§2，18I 返工教训：不把表名清单写死在多处）。
 *
 * 覆盖 `app\common\enum\AnnexMid` 里的七个核心内容模块（不含插件专用的
 * `AdminLoginBg`）——每个模块的主表都有 `pic`（封面）与 `content`
 * （正文，可能含 `<img src="http...">`）两个字段，是 v10
 * `Images::sync` 关心的字段集合（附件台账 `init` 工具的扫描范围照 v10 更宽，
 * 自己维护在 `AnnexToolService::INIT_SCAN`，）。
 *
 * **`LOCALIZE_TABLES`（POST /admin/images/localize 接受的 `mid`）
 * 有意不含 `manga`**：v10 `Images::sync` 的模块清单是
 * `vod/art/topic/actor/role/website`（计划文档 §1 原文），`manga` 是
 * v11 新增的独立内容类型，不在 v10 对应范围内，`image.localize` 端点
 * 因此拒绝 `mid=manga`（422）——但 `manga` 的封面下载仍然经既有
 * `collect.image` 队列（`ImageJob::TABLE_BY_MID` 已支持），失败记录
 * 同样落 `image_sync_failure`，`MangaListFilter` 的 `pic=sync_failed`
 * 筛选一样能查到，只是不能通过本包的本地化任务补触发重试，这与"覆盖
 * v10 模块清单、不擅自扩大破坏性/触发类端点范围"的一贯口径一致。
 */
final class ImageFieldScope
{
    /**
     * 全部七个核心内容模块：表名 => 对应的 `AnnexMid`。
     *
     * @var array<string, AnnexMid>
     */
    private const TABLES = [
        'vod'     => AnnexMid::Vod,
        'art'     => AnnexMid::Art,
        'topic'   => AnnexMid::Topic,
        'actor'   => AnnexMid::Actor,
        'role'    => AnnexMid::Role,
        'website' => AnnexMid::Website,
        'manga'   => AnnexMid::Manga,
    ];

    /**
     * `POST /admin/images/localize` 接受的 `mid` 白名单（v10 模块清单，
     * 不含 `manga`，见类文档）。
     *
     * @var list<AnnexMid>
     */
    public const LOCALIZE_TABLES = [
        AnnexMid::Vod, AnnexMid::Art, AnnexMid::Topic,
        AnnexMid::Actor, AnnexMid::Role, AnnexMid::Website,
    ];

    private function __construct()
    {
    }

    public static function isKnownMid(int $mid): bool
    {
        return AnnexMid::tryFrom($mid) !== null && self::tableForMid($mid) !== null;
    }

    public static function tableForMid(int $mid): ?string
    {
        foreach (self::TABLES as $table => $case) {
            if ($case->value === $mid) {
                return $table;
            }
        }

        return null;
    }

    public static function midForTable(string $table): ?int
    {
        return isset(self::TABLES[$table]) ? self::TABLES[$table]->value : null;
    }

    public static function isLocalizeSupported(int $mid): bool
    {
        foreach (self::LOCALIZE_TABLES as $case) {
            if ($case->value === $mid) {
                return true;
            }
        }

        return false;
    }
}
