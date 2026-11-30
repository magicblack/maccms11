<?php

declare(strict_types=1);

namespace app\common\service\collect;

/**
 * 采集入库规则（`inrule` 去重 / `uprule` 二次更新）的字母表，**按内容类型各一套**，
 * 照 v10 `application/common/model/Collect.php`。这里是唯一出处：
 * `CollectService`（资源站配置校验）、`ConfigService`（`provide.ingest_*` 校验）、
 * `CollectIngestService`（引擎）都只读这个类，字母含义见
 * `docs/contracts/admin-collect.md`「inrule / uprule 字母语义」。
 *
 * - vod `inrule` a–h（v10 `Collect.php:771-806`）、`uprule` a–w（`:986-1196`）；
 * - art `inrule` a–b（`:1526-1531`，`a` 只是界面勾选项，代码恒按名称去重）、`uprule` a–f（`:1588-1606`）；
 * - manga `inrule` a–b（`:3052-3056`，同 art）、`uprule` 仅 a（`:3085-3112`）。
 */
final class CollectRuleLetters
{
    /** ：评论入库规则的伪 mid（评论不是资源站 `mid`；13 同 `user_record.mid` 的「评论」占位，仅用于本表取字母）。 */
    public const MID_COMMENT = 13;

    /** @var array<int, array<int, string>> */
    private const INRULE = [
        CollectIngestService::MID_VOD   => ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h'],
        CollectIngestService::MID_ART   => ['a', 'b'],
        CollectIngestService::MID_MANGA => ['a', 'b'],
        // （v10 `configcollect.html`、`Collect.php:1854-1861,2120-2157,2451-2461`）：
        // actor `a` 名称（恒按名称）`b` 性别 `c` 分类；role `a` 角色名 `b` 影片名或豆瓣 ID（恒生效）
        // `c` 演员名在影片演员里 `d` 演员名在影片导演里；website `a` 名称 `b` 分类 `c` 跳转地址。
        CollectIngestService::MID_ACTOR   => ['a', 'b', 'c'],
        CollectIngestService::MID_ROLE    => ['a', 'b', 'c', 'd'],
        CollectIngestService::MID_WEBSITE => ['a', 'b', 'c'],
        // （v10 `Collect.php:2696-2702`）：comment `a` 界面勾选项（恒不参与判重）`b` 内容相同 `c` 昵称相同。
        self::MID_COMMENT => ['a', 'b', 'c'],
    ];

    /** @var array<int, array<int, string>> */
    private const UPRULE = [
        CollectIngestService::MID_VOD   => ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j', 'k', 'l', 'm', 'n', 'o', 'p', 'q', 'r', 's', 't', 'u', 'v', 'w'],
        CollectIngestService::MID_ART   => ['a', 'b', 'c', 'd', 'e', 'f'],
        CollectIngestService::MID_MANGA => ['a'],
        // actor `a` 简介正文 `b` 摘要 `c` 备注 `d` 作品 `e` 封面；role `a` 简介正文 `b` 备注 `c` 封面；
        // website `a` 简介正文 `b` 摘要 `c` 备注 `d` 跳转地址 `e` 封面。
        CollectIngestService::MID_ACTOR   => ['a', 'b', 'c', 'd', 'e'],
        CollectIngestService::MID_ROLE    => ['a', 'b', 'c'],
        CollectIngestService::MID_WEBSITE => ['a', 'b', 'c', 'd', 'e'],
        // comment `a` 更新时间（v10 `:2772`）。
        self::MID_COMMENT => ['a'],
    ];

    /**
     * @return array<int, string>
     */
    public static function inrule(int $mid): array
    {
        return self::INRULE[$mid] ?? [];
    }

    /**
     * @return array<int, string>
     */
    public static function uprule(int $mid): array
    {
        return self::UPRULE[$mid] ?? [];
    }
}
