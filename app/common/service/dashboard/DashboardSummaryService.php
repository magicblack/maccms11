<?php

declare(strict_types=1);

namespace app\common\service\dashboard;

use app\common\service\search\MeiliAdminService;
use think\Cache;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * 后台仪表板聚合数据（阶段 12「后台管理全集」计划任务包 12B，取舍 6）。
 *
 * **不在请求路径内做任何统计计算**（设计要求 B）：`summary()` 只读
 * Valkey，`refresh()` 才真正查库/查 Meili/查对象存储，只被
 * `php think dashboard:refresh`（{@see \app\common\command\DashboardRefresh}）
 * 调用，该命令已登记进 `ScheduleRegistry`（key `dashboard_refresh`），
 * 部署侧需要把它加入 scheduler 循环——见 `docs/contracts/admin-dashboard.md`
 * 「部署清单」一节。
 *
 * **缓存未命中语义（设计要求 B）**：Valkey 里维护两份快照，`refresh()`
 * 每次都原子覆盖两者：
 *
 * - `fresh`（{@see self::FRESH_KEY}，TTL {@see self::FRESH_TTL} 秒）：
 *   命中即代表"最近一次刷新在 TTL 窗口内完成过"，`stale=false`。
 * - `last`（{@see self::LAST_KEY}，永不过期）：每次 `refresh()` 都原样
 *   覆盖写一份，只有在 `fresh` 未命中（刷新命令已经停跑超过 TTL，或
 *   Valkey 被重启/清空后 `fresh` 还没来得及被下一轮刷新重建，但
 *   `last` 在同一次清空里也一起丢了——这种情况下两者都不命中，见下）
 *   时才会被读到，代表"虽然不新鲜，但这是最后一次算出来的真实值"，
 *   `stale=true`。
 *
 * 请求路径读取顺序：先读 `fresh`，命中直接返回（`stale=false`）；未命中
 * 再读 `last`，命中则返回且标记 `stale=true`；**两者都未命中**（`dashboard:
 * refresh` 从未成功执行过一次，或 Valkey 数据被清空/重启抹掉了两份快照）
 * 时，返回一个**明确的"尚无数据"占位响应**——每个指标的 `value` 为
 * `null`、`available` 为 `false`，`generated_at` 为 `null`，
 * `stale` 恒为 `true`。这与"某指标算出来的真实值恰好是 0"是两种不同的
 * 响应形状（`value: 0, available: true` vs `value: null,
 * available: false`），前端能据此区分"当前没有内容/没有队列积压"与
 * "还没统计过，不代表真的是 0"，不会把冷启动误判成"站点是空的"。
 *
 * 为什么选"返回上一次的值 + stale 标记"而不是"缓存未命中时同步查一次"：
 * 与  取舍 6 的既定口径
 * 一致——同步查询意味着 Valkey 重启或 `dashboard:refresh` 恰好还没跑过
 * 第一次时，第一个打到这个端点的请求要在请求线程里现算全部指标（含多张
 * 大表 COUNT、Meili 探活、对象存储遍历），这正是取舍 6 想避免的"仪表板
 * 打全表 COUNT/被外部依赖拖慢请求"。代价是有一个短暂窗口（`fresh` 过期
 * 到下一次 `dashboard:refresh` 真正跑完之间）看到的是旧值——`stale`
 * 标记把这个代价如实暴露给前端，而不是悄悄藏起来。
 *
 * **TTL 与刷新周期的关系（设计要求 B3，2026-09-18 独立审核第 1 轮 P1
 * 降频后重算）**：`dashboard:refresh` 原登记为 `every_cycle`（60 秒
 * 一轮），审核指出 {@see self::collectContentCounts()}/
 * {@see self::collectMember()} 里的 COUNT 在 v10 百万级真实库上是持续性
 * 近全表扫描负载（`recycled_at` 绝大多数为 NULL，`WHERE recycled_at IS
 * NULL` 命中近全表；`user` 表的 COUNT 完全无 WHERE），每 60 秒跑一次
 * 不可接受。**统计口径本身没有改**——审核给出的两个替代方向都不成立：
 * `information_schema.tables.table_rows` 是 InnoDB 估算值（可能偏差
 * 40% 以上）且无法表达"不含回收站"这个 `WHERE recycled_at IS NULL`
 * 语义，估算值给的是全表行数，语义就是错的；接入异步计数缓冲要求在
 * 全部内容 Service 的 insert/delete 路径上维护计数器，改动面铺到全部
 * 内容模块，还会引入长期漂移问题，成本明显超过收益。真正便宜且正确的
 * 修复是**降频**：`ScheduleRegistry` 把 `dashboard_refresh` 改成
 * `hourly_at`（每小时第 15 分，见该类文档），因为仪表板的总量数字本来
 * 就不需要 60 秒的新鲜度。
 *
 * 降频后 TTL 与容忍次数重新核算：新周期是 3600 秒（1 小时）一次，
 * `FRESH_TTL` 取 10800 秒（3 倍刷新周期），容忍 **2 次连续刷新失败**
 * （原 60 秒周期下是 5 倍/容忍 4 次——倍数从 5 降到 3，是因为一次"失败"
 * 在小时级周期下代表的绝对时间窗口本身已经大得多，继续沿用 5 倍会把
 * 最坏陈旧时间放大到 6 小时，超出"总量数字不需要分钟级新鲜度"这个前提
 * 本来想表达的合理范围）。**最坏情况下数据可能陈旧 刷新周期(3600s) +
 * TTL(10800s) = 14400 秒（4 小时）**：一次刷新在窗口末尾恰好成功，随后
 * 连续 2 次刷新失败，第 3 次失败发生的瞬间 `fresh` 才刚好过期——这之前
 * 请求看到的都是 `stale=false` 但实际已有数小时未更新的数据，之后才会
 * 翻转为 `stale=true` 并回退到 `last` 快照。这是仪表板总量指标的既定
 * 取舍，不是缺陷：`stale` 字段如实暴露了这个代价，前端可以据此展示
 * "数据更新于 X 之前"而不是悄悄藏起来。
 *
 * **并发执行两次 `refresh()` 是安全的**（12F 既定范式「能登记进
 * `ScheduleRegistry` 的前提条件之一，就是这个命令本身必须并发安全」的
 * 要求）：`refresh()` 是一次纯粹的"重新计算全部指标 → 整体覆盖写两个
 * key"，不读旧值、不做增量累加（不是 `INCR` 式的读改写），两次并发执行
 * 各自独立算出一份完整、自洽的快照，最终 Valkey 里留下的是"后完成写入
 * 的那一份"，不会出现两次执行交错写出一份字段来自不同时刻的"缝合"数据
 * ——`SET` 本身是原子操作，不存在"写了一半"的中间状态。唯一的代价是
 * 重复计算浪费一次 CPU/IO，不影响正确性，因此满足登记进
 * `ScheduleRegistry` 的前提。
 *
 * **磁盘用量的取舍（设计要求 C）**：本类**不报告节点本地磁盘用量**。
 * 规范第四章的无状态铁律要求应用节点可随时销毁/新增，"本地磁盘还剩多少
 * 空间"是单个节点的属性，在多节点部署下没有统一语义（每个节点可能不同，
 * 展示哪一个都会误导站长以为那是"全站"的磁盘状况）；本仓库当前也没有
 * 任何把业务数据写节点本地磁盘的设计（上传/备份都在对象存储），本地磁盘
 * 剩余空间因此也不是运维需要靠这个仪表板监控的量——真正需要关注节点
 * 磁盘（容器 rootfs、日志滚动空间）时应该用集群级的宿主机监控，不属于
 * 应用层仪表板职责。只报告有统一语义的**对象存储**用量。
 */
final class DashboardSummaryService
{
    public const FRESH_KEY = 'dashboard:summary:fresh';

    public const LAST_KEY = 'dashboard:summary:last';

    /**
     * TTL 秒数，3 倍于降频后 `dashboard_refresh` 的刷新周期（3600 秒/
     * 1 小时），容忍 2 次连续刷新失败，见类文档「TTL 与刷新周期的关系」。
     */
    private const FRESH_TTL = 10800;

    /** @var array<string, string> 内容类型 => 主表名。 */
    private const CONTENT_TABLES = [
        'vod'   => 'vod',
        'art'   => 'art',
        'manga' => 'manga',
        'actor' => 'actor',
        'topic' => 'topic',
    ];

    /** `collect_run.status` 既有取值（迁移注释）：0=queued 1=running 2=done 3=failed 4=cancelled。 */
    private const COLLECT_RUN_STATUS_RUNNING = 1;

    public function __construct(
        private readonly Cache $cache,
        private readonly MeiliAdminService $meiliAdminService,
        private readonly QueueBacklogProbe $queueBacklogProbe = new QueueBacklogProbe(),
        private readonly ObjectStorageUsageProbeInterface $objectStorageUsageProbe = new ObjectStorageUsageProbe(),
    ) {
    }

    /**
     * `GET /admin/dashboard/summary` 的数据来源，只读 Valkey，不查库。
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $raw = $this->store()->get(self::FRESH_KEY);
        if (is_string($raw)) {
            return $this->withStale($this->decode($raw), false);
        }

        $raw = $this->store()->get(self::LAST_KEY);
        if (is_string($raw)) {
            return $this->withStale($this->decode($raw), true);
        }

        return $this->unavailablePlaceholder();
    }

    /**
     * `php think dashboard:refresh` 的真正实现：重新计算全部指标并整体
     * 覆盖写 Valkey 的两份快照。返回值供命令行输出摘要、测试断言用。
     *
     * @return array<string, mixed>
     */
    public function refresh(): array
    {
        $data = [
            'generated_at'    => date('Y-m-d H:i:s'),
            'content_counts'  => $this->collectContentCounts(),
            'member'          => $this->collectMember(),
            'queue_backlog'   => $this->collectQueueBacklog(),
            'collect_running' => $this->collectCollectRunning(),
            'meili'           => $this->collectMeili(),
            'object_storage'  => $this->collectObjectStorage(),
        ];

        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        // 两个 key 分别整体覆盖（各自都是一次原子 SET），不做部分字段更新，
        // 见类文档「并发执行两次 refresh() 是安全的」一节。
        $this->store()->set(self::FRESH_KEY, $json, self::FRESH_TTL);
        $this->store()->set(self::LAST_KEY, $json);

        return $data;
    }

    /**
     * @return array<string, array{value: int, available: bool}>
     */
    private function collectContentCounts(): array
    {
        $result = [];
        foreach (self::CONTENT_TABLES as $key => $table) {
            $count        = (int) Db::name($table)->whereNull('recycled_at')->count();
            $result[$key] = ['value' => $count, 'available' => true];
        }

        return $result;
    }

    /**
     * @return array{total: array{value: int, available: bool}, new_today: array{value: int, available: bool}}
     */
    private function collectMember(): array
    {
        $todayStart = date('Y-m-d 00:00:00');

        $total    = (int) Db::name('user')->count();
        $newToday = (int) Db::name('user')->where('created_at', '>=', $todayStart)->count();

        return [
            'total'     => ['value' => $total, 'available' => true],
            'new_today' => ['value' => $newToday, 'available' => true],
        ];
    }

    /**
     * @return array{available: bool, connections: array<string, array<string, int>>|null}
     */
    private function collectQueueBacklog(): array
    {
        try {
            return ['available' => true, 'connections' => $this->queueBacklogProbe->collect()];
        } catch (Throwable $e) {
            Log::error('dashboard:refresh 队列积压统计失败，本次结果标记不可用: ' . $e->getMessage());

            return ['available' => false, 'connections' => null];
        }
    }

    /**
     * @return array{value: int, available: bool}
     */
    private function collectCollectRunning(): array
    {
        $count = (int) Db::name('collect_run')->where('status', self::COLLECT_RUN_STATUS_RUNNING)->count();

        return ['value' => $count, 'available' => true];
    }

    /**
     * 复用既有 `MeiliAdminService::status()`（`GET /admin/meili/status`
     * 已经在用的同一个自检方法，设计要求 D「不要另起一套 Meili 客户端」）。
     * 该方法本身已经把连不上 Meili 的情形吞成 `health.ok=false` 不抛异常，
     * 这里的 try/catch 是双重保险——防御 `ConfigService::get('meili')`
     * 之类的非连通性异常，不依赖 `status()` 内部实现细节永远不抛。
     *
     * @return array<string, mixed>
     */
    private function collectMeili(): array
    {
        try {
            return ['available' => true, ...$this->meiliAdminService->status()];
        } catch (Throwable $e) {
            Log::error('dashboard:refresh Meili 状态获取失败，本次结果标记不可用: ' . $e->getMessage());

            return ['available' => false];
        }
    }

    /**
     * @return array{available: bool, object_count: int|null, bytes: int|null, approximate: bool|null}
     */
    private function collectObjectStorage(): array
    {
        try {
            $usage = $this->objectStorageUsageProbe->collect();

            return [
                'available'    => true,
                'object_count' => $usage['object_count'],
                'bytes'        => $usage['bytes'],
                'approximate'  => $usage['approximate'],
            ];
        } catch (Throwable $e) {
            Log::error('dashboard:refresh 对象存储用量统计失败，本次结果标记不可用: ' . $e->getMessage());

            return ['available' => false, 'object_count' => null, 'bytes' => null, 'approximate' => null];
        }
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function withStale(array $data, bool $stale): array
    {
        $data['stale'] = $stale;

        return $data;
    }

    /**
     * 两份快照都未命中（从未成功刷新过，或 Valkey 数据被整体清空/重启后
     * 还没来得及重建）——见类文档「缓存未命中语义」一节。
     *
     * @return array<string, mixed>
     */
    private function unavailablePlaceholder(): array
    {
        $unavailableMetric = ['value' => null, 'available' => false];

        $contentCounts = [];
        foreach (array_keys(self::CONTENT_TABLES) as $key) {
            $contentCounts[$key] = $unavailableMetric;
        }

        return [
            'generated_at'    => null,
            'stale'           => true,
            'content_counts'  => $contentCounts,
            'member'          => ['total' => $unavailableMetric, 'new_today' => $unavailableMetric],
            'queue_backlog'   => ['available' => false, 'connections' => null],
            'collect_running' => $unavailableMetric,
            'meili'           => ['available' => false],
            'object_storage'  => ['available' => false, 'object_count' => null, 'bytes' => null, 'approximate' => null],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $json): array
    {
        /** @var array<string, mixed> $data */
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        return $data;
    }

    private function store(): \think\cache\Driver
    {
        return $this->cache->store('redis');
    }
}
