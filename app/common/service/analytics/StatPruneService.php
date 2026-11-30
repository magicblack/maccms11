<?php

declare(strict_types=1);

namespace app\common\service\analytics;

use app\common\util\CacheKey;
use InvalidArgumentException;
use think\facade\Db;

/**
 * `php think stat:prune` 的业务逻辑（阶段 16「AI 与数据分析」计划任务包
 * 16A，取舍 7：「原始明细有保留期，聚合结果长期保留……保留期可配，但下限
 * 不可为 0（否则排障时什么都没有）」）。
 *
 * **`--days` 下限是 1，不是 0**——这是本类与仓库内既有 prune 命令
 * （`OpenAppLogPrune`/`PaymentCallbackLogPrune`/`NotifyPrune` 等）的一处
 * 刻意不同：那些命令把 `--days=0` 定义成"不清理"的哨兵值，本类的保留对象
 * 是取舍 7 明确点名的"原始明细"，`--days=0` 如果按同一哨兵语义处理会让
 * 调用方误以为"传 0 就能查看到不清理的效果"，但取舍 7 的原文是"保留期
 * 下限不可为 0"——保留期概念本身不允许是 0，不是"允许配置成 0 表示关闭
 * 清理"。因此 `--days=0` 在本类里是**非法输入**（`InvalidArgumentException`），
 * 与负数、超上界同一处理方式，不是"跳过清理"的合法取值。
 *
 * `StatPrune` 命令捕获本类抛出的 `InvalidArgumentException`（同
 * `RuntimeException` 一并捕获，见该命令类文档），转成非 0 退出码 + 可读
 * 错误信息，不会变成未捕获异常。
 *
 * 三张表各自按自己的时间列清理：`stat_session` 按 `ended_at`（会话已经
 * 结束足够久）、`stat_pv`/`stat_event` 按 `created_at`。三次 `DELETE`
 * 不在同一个事务内——三张表之间没有外键/引用完整性要求，各自独立清理，
 * 其中一张失败不应该回滚另外两张已经清理成功的结果。
 */
final class StatPruneService
{
    public const DEFAULT_DAYS = 90;
    public const MIN_DAYS     = 1;
    public const MAX_DAYS     = 3650;

    /**
     * ：清理结束后让运营报表缓存（`analytics` 域）失效。
     * #1838 起行为块改读日聚合，清理明细不再改变报表数字；bump 保留，
     * 与 rollup 的失效路径一致。日聚合不在这里删除。
     */
    public function __construct(private readonly CacheKey $cacheKey)
    {
    }

    /**
     * @return array{stat_session: int, stat_pv: int, stat_event: int}
     *
     * @throws InvalidArgumentException 保留天数越界（见类文档：下限 1，不是 0）
     */
    public function prune(int $days): array
    {
        if ($days < self::MIN_DAYS || $days > self::MAX_DAYS) {
            throw new InvalidArgumentException(sprintf(
                '--days 必须是 %d-%d 之间的整数（取舍 7：埋点明细保留期下限不可为 0）',
                self::MIN_DAYS,
                self::MAX_DAYS,
            ));
        }

        $threshold = date('Y-m-d H:i:s', time() - $days * 86400);

        $deletedSession = Db::name('stat_session')->where('ended_at', '<', $threshold)->delete();
        $deletedPv      = Db::name('stat_pv')->where('created_at', '<', $threshold)->delete();
        $deletedEvent   = Db::name('stat_event')->where('created_at', '<', $threshold)->delete();

        $this->cacheKey->bumpDomain(AnalyticsReportService::CACHE_DOMAIN);

        return [
            'stat_session' => $deletedSession,
            'stat_pv'      => $deletedPv,
            'stat_event'   => $deletedEvent,
        ];
    }
}
