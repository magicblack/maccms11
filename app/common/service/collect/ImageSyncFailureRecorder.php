<?php

declare(strict_types=1);

namespace app\common\service\collect;

use app\common\enum\ImageSyncFailureReason;
use think\facade\Db;

/**
 * 图片同步失败台账的读写（阶段 18T「图片本地化与附件本地化工具」计划
 * §1.1）：`app\common\job\Collect\ImageJob`（既有，本包接入）与
 * `app\common\job\Image\LocalizeJob`（本包新增）共用同一个记录器——
 * 失败 upsert（`attempts+1`），成功删除该行。内容字段本身仍不写任何
 * 标记（v11 有意不写 v10 的 `#err` 标记，见计划文档「范围外」）。
 *
 * upsert 写法同 `AnomalyDetector::recordAnomaly()`：`duplicate()` 生成
 * `INSERT ... ON DUPLICATE KEY UPDATE`，需要基于旧值计算的列
 * （`attempts`）用 `Db::raw('attempts + 1')`，不手写会被
 * `BufferCounterTest` D1-7 判定为弃用写法的取旧值函数调用（该测试对
 * `app/common/service` 全量 grep 那个已弃用的函数名，本类文档故意不
 * 原样写出那个函数名，避免自己触发这条扫描）。
 */
final class ImageSyncFailureRecorder
{
    private const TABLE = 'image_sync_failure';

    public function recordFailure(int $mid, int $rid, string $field, string $url, ImageSyncFailureReason $reason): void
    {
        $now = date('Y-m-d H:i:s');

        /** @var \think\db\Query $query */
        $query = Db::name(self::TABLE);
        $query
            ->duplicate([
                'url'       => mb_substr($url, 0, 1024),
                'reason'    => $reason->value,
                'failed_at' => $now,
                'attempts'  => Db::raw('attempts + 1'),
            ])
            ->insert([
                'mid'       => $mid,
                'rid'       => $rid,
                'field'     => $field,
                'url'       => mb_substr($url, 0, 1024),
                'reason'    => $reason->value,
                'attempts'  => 1,
                'failed_at' => $now,
            ]);
    }

    public function clearFailure(int $mid, int $rid, string $field): void
    {
        Db::name(self::TABLE)->where('mid', $mid)->where('rid', $rid)->where('field', $field)->delete();
    }

    public function hasFailure(int $mid, int $rid, string $field): bool
    {
        return Db::name(self::TABLE)->where('mid', $mid)->where('rid', $rid)->where('field', $field)->count() > 0;
    }
}
