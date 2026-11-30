<?php

declare(strict_types=1);

namespace app\common\service\dashboard;

use Redis;
use think\facade\Queue;

/**
 * 队列积压统计（阶段 12「后台管理全集」计划任务包 12B，设计要求 A）。
 *
 * **不硬编码队列名列表**，理由见任务描述与本类：`config/queue.php` 只登记
 * 连接（`redis`/`sync`/未来的 `db` 等），不登记"这份连接下有哪些队列名"
 * ——本仓库目前也没有一张类似 `ScheduleRegistry` 的队列名显式注册表（见
 * 「遗留台账：队列名漏配
 * 缺少机制性防护」，该注册表尚未立项）。因此本类从**连接配置**出发，对
 * 每个 `type=redis` 的连接建立独立的 Redis 连接，用 `SCAN` 现场发现这份
 * 连接里实际存在的队列 key，而不是在 PHP 代码里写死 `['buffer.flush',
 * 'collect.fetch', ...]`——新增队列不需要改这个探测器一行代码，天然覆盖
 * "多连接、每连接多队列"（阶段 12D 引入独立 `db` 连接后同样适用，不需要
 * 为它单独改代码）。
 *
 * **队列 key 的识别方法**：think-queue 的 Redis 连接器
 * （`vendor/topthink/think-queue/src/queue/connector/Redis.php`）
 * `getQueue()`（326-330 行）把队列名包成 `{queues:<name>}`（花括号是
 * Redis Cluster 哈希标签语法，单实例部署下就是字面 key 名的一部分，不是
 * 被客户端剥掉的元字符），主队列 `RPUSH {queues:<name>}`，延迟/预留分别是
 * `{queues:<name>}:delayed`/`{queues:<name>}:reserved` 两个 ZSET——本类
 * 第一版按"队列名直接是裸 key"实现，被
 * `tests/Feature/Dashboard/AdminDashboardHttpTest.php`「队列积压统计」
 * 用例的真实断言（不是猜测）当场证伪：手工 `RPUSH` 一个裸 key 之后
 * `Queue::connection('redis')->size()` 读到的积压数是 0，因为
 * `size()` 内部同样先 `getQueue()` 包一层花括号，读的是另一个 key。
 * 队列命名约定是 `<domain>.<action>`（`docs/contracts/conventions.md`
 * 第 7 节）。
 *
 * **候选队列名的发现规则（2026-09-18 独立审核第 1 轮 P1 回归修复）**：
 * 第二版曾要求"先在 SCAN 结果里看到 `{queues:<name>}` 这个 LIST 主 key，
 * 才把 `<name>` 纳入候选"，被审核实测证伪——**Redis 的 LIST 被取空后会
 * 自动删除该 key**，只 `later()` 一个延迟任务、不碰主队列时，主 key 从
 * 不存在，探测结果是 `{"redis":[]}`，整条队列从结果里彻底消失，而不是
 * 显示积压为 0。这是误导性指标：下游故障导致任务退避进 `delayed` 或卡在
 * `reserved` 反复重投时，主队列可能恰好是空的（正在被消费/尚未来得及
 * 重新入队），此时仪表板显示"无积压"，实际正在堆积，会延误对真实故障
 * 的响应。修复为：`{queues:<name>}`（LIST）、`{queues:<name>}:delayed`
 * （ZSET）、`{queues:<name>}:reserved`（ZSET）三种 key 形状**任一存在**
 * 即把 `<name>` 纳入候选，不要求三者同时存在；每种形状仍然联合校验类型
 * （LIST 对主 key、ZSET 对 delayed/reserved），缓存/限流/缓冲等其它子
 * 系统的 key 不会是这三种形状之一，不会被误认成队列。
 *
 * 每个候选队列名的积压数用
 * `think\facade\Queue::connection($name)->size($queue)` 取（`lLen +
 * delayed zCard + reserved zCard`，与 think-queue 自身对"积压"的定义
 * 完全一致，这一步本身没有问题，修复只改了"哪些队列名会被纳入候选"这一
 * 步），不是本类自己重新拼装计算，避免维护两份同样的语义。
 *
 * 这是后台刷新命令内的一次性扫描，不在请求路径内执行（设计要求 B）；
 * SCAN 用游标分批（每批 500），不会长时间阻塞 Redis。
 */
final class QueueBacklogProbe
{
    private const SCAN_COUNT = 500;

    /**
     * 捕获组 1 是队列名；捕获组 2 是可选的 `:delayed`/`:reserved` 后缀
     * （不含后缀即主 LIST key）。三种形状任一匹配即为候选，见类文档。
     */
    private const QUEUE_KEY_PATTERN = '/^\{queues:([a-z][a-z0-9_]*\.[a-z][a-z0-9_]*)\}(:delayed|:reserved)?$/';

    /**
     * @return array<string, array<string, int>> 按连接名分组的 {队列名: 积压数}
     */
    public function collect(): array
    {
        $result = [];

        /** @var array<string, array<string, mixed>> $connections */
        $connections = (array) config('queue.connections', []);

        foreach ($connections as $name => $config) {
            if (($config['type'] ?? null) !== 'redis') {
                // sync 连接没有真实队列（同步执行，不落 Redis），跳过；
                // 未来出现的其它非 redis 连接同样跳过——本类只关心真实
                // 会积压的 Redis 队列。
                continue;
            }

            $result[$name] = $this->scanConnection((string) $name, $config);
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, int>
     */
    private function scanConnection(string $name, array $config): array
    {
        $redis         = new Redis();
        $connectMethod = ((bool) ($config['persistent'] ?? false)) ? 'pconnect' : 'connect';
        $redis->$connectMethod(
            (string) ($config['host'] ?? '127.0.0.1'),
            (int) ($config['port'] ?? 6379),
            (float) ($config['timeout'] ?? 2.0),
        );

        $password = (string) ($config['password'] ?? '');
        if ($password !== '') {
            $redis->auth($password);
        }

        $select = (int) ($config['select'] ?? 0);
        if ($select !== 0) {
            $redis->select($select);
        }

        $redis->setOption(Redis::OPT_SCAN, Redis::SCAN_RETRY);

        try {
            $queueNames = [];
            $cursor     = null;

            do {
                $keys = $redis->scan($cursor, '*', self::SCAN_COUNT);
                if ($keys === false) {
                    break;
                }

                foreach ($keys as $key) {
                    if (!preg_match(self::QUEUE_KEY_PATTERN, $key, $matches)) {
                        continue;
                    }

                    // 无后缀（捕获组 2 为空）是主 LIST key，`:delayed`/
                    // `:reserved` 后缀是 ZSET——按形状校验对应类型，三者
                    // 任一命中即可，不要求三者同时存在（见类文档）。
                    $suffix       = $matches[2] ?? '';
                    $expectedType = $suffix === '' ? Redis::REDIS_LIST : Redis::REDIS_ZSET;

                    if ($redis->type($key) !== $expectedType) {
                        continue;
                    }

                    $queueNames[$matches[1]] = true;
                }
            } while ($cursor !== 0);

            $backlog = [];
            foreach (array_keys($queueNames) as $queueName) {
                $backlog[$queueName] = (int) Queue::connection($name)->size($queueName);
            }

            ksort($backlog);

            return $backlog;
        } finally {
            $redis->close();
        }
    }
}
