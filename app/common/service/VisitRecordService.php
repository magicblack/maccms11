<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\service\social\SocialRateLimiter;
use think\facade\Db;
use think\facade\Log;

/**
 * 运行期写 `visit` 来访记录，推广来访与网址来路共用，对应 v10 `User::visit()`
 * （`application/common/model/User.php:1478-1520`）与 `Website::visit()`（`application/common/model/Website.php:645-672`）
 * 里「当日计数 → 未达上限写一行」那一段。
 *
 * 当日计数：v10 数 `visit` 表 `(user_id, ip, 今日)` 行数（先查后插，有竞态），这里沿用 `InviteVisitService` 既有的
 * Valkey 原子计数（`SocialRateLimiter::incrementFixedWindow()`，窗口 25 小时、key 含日期，天然按日归零）；
 * 上限 `empty()` 按 1，同 v10。
 *
 * `referer` 照 v10 `htmlspecialchars()` 转义后存储（后台列表直接回显这一列），再按列宽 255 截断，截断处不留半个实体。
 * 写库失败只记日志、返回 0，不抛给调用方——v10 写失败返回 103，调用方据此不加分/不计数，页面照常响应。
 */
final class VisitRecordService
{
    /** 固定窗口 25 小时（覆盖跨零点边界），key 已含日期串，天然按日归零。 */
    private const WINDOW_SECONDS = 90000;

    private const REFERER_MAX_LENGTH = 255;

    public function __construct(private readonly SocialRateLimiter $rateLimiter)
    {
    }

    /**
     * @param string $scope 计数域（同一来源类型共用一个域）
     *
     * @return int 写入了一行时返回这是当日第几次（≥1，调用方可拼进幂等键）；达到上限或写库失败返回 0
     */
    public function record(string $scope, int $userId, string $ip, string $referer, int $dailyLimit): int
    {
        $identity = $userId . ':' . $ip . ':' . date('Y-m-d');
        $count    = $this->rateLimiter->incrementFixedWindow($scope, $identity, self::WINDOW_SECONDS);
        if ($count > max(1, $dailyLimit)) {
            return 0;
        }

        try {
            Db::name('visit')->insert([
                'user_id'    => $userId,
                'ip'         => mb_substr($ip, 0, 45),
                'referer'    => self::escapeReferer($referer),
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            Log::error('visit 来访记录写入失败（' . $scope . ' user_id=' . $userId . '）：' . $e->getMessage());

            return 0;
        }

        return $count;
    }

    public static function escapeReferer(string $referer): string
    {
        $escaped = htmlspecialchars($referer);
        if (mb_strlen($escaped) <= self::REFERER_MAX_LENGTH) {
            return $escaped;
        }

        // 截在实体中间（如 `&am`）时去掉残缺部分，避免存进一个坏实体。
        return (string) preg_replace('/&[a-zA-Z0-9#]*$/', '', mb_substr($escaped, 0, self::REFERER_MAX_LENGTH));
    }
}
