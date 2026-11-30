<?php

declare(strict_types=1);

namespace app\common\service\content;

use think\facade\Db;

/**
 * 后台内容列表的 AI SEO 状态（，照 v10 `admin/controller/{Vod,Art,Manga}.php` 列表
 * 批量查 `seo_ai_result`：`seo_status in (1,2)` 取原值，其余 0）。1=AI 已优化、2=降级（`SeoAiService::persist()`
 * 在 AI 失败回退规则生成时写 2，即 v10 的 `status_fallback`；迁移列注释里的「已采纳」是旧口径）。`$mid` 用 `seo_ai_result.mid` 的口径
 * （vod 1、art 2、manga 8，同 v10 与 `SeoAiService`）。
 *
 * v11 每个语言一行（`uk_obj_lang`），v10 每个内容只有一行：优先取站点默认语言（`lang=''`）那一行，
 * 没有时取最近更新的一行。当前页一次查询。
 */
final class SeoAiStatusReader
{
    public const STATUS_NONE      = 0;
    public const STATUS_OPTIMIZED = 1;
    public const STATUS_FALLBACK  = 2;

    /**
     * @param array<int> $ids
     *
     * @return array<int, int> rid => 1|2（没有命中的 rid 不出现，调用方按 0 处理）
     */
    public static function forIds(int $mid, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        /** @var \think\db\Query $query */
        $query = Db::name('seo_ai_result');
        $rows  = $query
            ->where('mid', $mid)->whereIn('rid', $ids)
            ->whereIn('status', [self::STATUS_OPTIMIZED, self::STATUS_FALLBACK])
            ->orderRaw("`lang` = '' DESC")->order('updated_at', 'desc')->order('id', 'desc')
            ->field(['rid', 'status'])
            ->select()->toArray();

        $map = [];
        foreach ($rows as $row) {
            $rid = (int) $row['rid'];
            if (!isset($map[$rid])) {
                $map[$rid] = (int) $row['status'];
            }
        }

        return $map;
    }
}
