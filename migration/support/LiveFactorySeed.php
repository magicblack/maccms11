<?php

declare(strict_types=1);

namespace migration\support;

use app\common\util\DefaultLiveSeed;
use think\facade\Db;

/**
 * 全新安装的直播出厂行与 `v10:migrate` 的衔接。
 *
 * 迁移 `20261009074101_seed_default_live` 让空库 `migrate:run` 后直播表里就有
 * v10 出厂的 4 个分类、17 个频道；随后跑 `v10:migrate` 时这些行既不在账本里、
 * 也不是站长的数据，若照常交给 `ChunkedTargetGuard` 会报 `target_not_empty`、
 * 整步不写。`LiveCategoryStep`/`LiveStep` 在「账本为空 + 目标表非空」时先调
 * {@see self::isPristine()}：直播四张表里只有未改动的出厂行 → 预检视同空表，
 * 正式迁移先 {@see self::purgeIfPristine()} 再按空表迁入，结果等于 v10 源库（v10 站点
 * 自己的出厂/自建直播数据整体替换 v11 出厂行）。站长动过任何一行就不算，
 * 维持原有保护。
 *
 * 清理覆盖四张表而不只是当前步骤那一张：出厂分类与出厂频道是一组，先跑的那一步
 * 清掉整组，后跑的那一步看到空表照常迁入；只跑 `--step=live` 时同样清掉出厂分类，
 * 随后 `--step=live_category` 迁入 v10 分类。
 */
final class LiveFactorySeed
{
    public static function isPristine(): bool
    {
        // 行数超过出厂数量就不可能「只有出厂行」，免得对站长的大表整表读入内存。
        if (Db::name('live_category')->count() > count(DefaultLiveSeed::categories())
            || Db::name('live')->count()       > count(DefaultLiveSeed::channels())) {
            return false;
        }

        /** @var array<int, array<string, mixed>> $categories */
        $categories = Db::name('live_category')->select()->toArray();
        /** @var array<int, array<string, mixed>> $lives */
        $lives = Db::name('live')->select()->toArray();
        /** @var array<int, array<string, mixed>> $urls */
        $urls = Db::name('live_url')->select()->toArray();
        /** @var array<int, int|string> $i18nLiveIds */
        $i18nLiveIds = Db::name('live_i18n')->column('live_id');

        return DefaultLiveSeed::isPristine($categories, $lives, $urls, array_values(array_unique(array_map('intval', $i18nLiveIds))));
    }

    /**
     * 直播表只有出厂行时清掉它们（判定与删除在同一事务内），返回是否清理过。
     */
    public static function purgeIfPristine(): bool
    {
        return (bool) Db::transaction(static function (): bool {
            if (!self::isPristine()) {
                return false;
            }

            Db::name('live_url')->where('id', '>', 0)->delete();
            Db::name('live')->where('id', '>', 0)->delete();
            Db::name('live_category')->where('id', '>', 0)->delete();

            return true;
        });
    }
}
