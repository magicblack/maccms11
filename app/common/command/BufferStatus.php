<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\buffer\BufferKeys;
use app\common\buffer\BufferRegistry;
use app\common\cache\RawRedis;
use app\common\cache\RedisCommandException;
use app\common\service\ConfigService;
use Redis;
use think\cache\Driver;
use think\console\Command;
use think\console\Input;
use think\console\Output;
use think\facade\Cache;
use think\facade\Log;

/**
 * `php think buffer:status`（2026-09-11 计划「异步批量写入」/「阶段 2D」2D1
 * 「组件」）：逐个已登记的缓冲名输出 pending 近似值、各 field 的 Hash 长度、
 * 是否存在遗留 flushing key、最近一次成功刷写时间；距今超过
 * `interval × 10` 时输出警告并记 error 日志。
 *
 * 从未成功刷写过（`buffer:last_flush:<name>` 不存在）只作为信息输出，不视为
 * 超龄告警——刚上线、还没来得及跑第一轮 `buffer:flush` 是正常状态，不是故障。
 */
final class BufferStatus extends Command
{
    protected function configure(): void
    {
        $this->setName('buffer:status')
            ->setDescription('输出每个已登记缓冲的积压、遗留批次与最近刷写时间');
    }

    protected function execute(Input $input, Output $output): int
    {
        /** @var BufferRegistry $registry */
        $registry = app(BufferRegistry::class);
        /** @var ConfigService $configService */
        $configService = app(ConfigService::class);

        $interval = (int) $configService->get('buffer')['interval'];

        $store = Cache::store('redis');

        return RawRedis::run($store, fn (Redis $redis): int => $this->reportStatus($redis, $store, $registry, $interval, $output));
    }

    private function reportStatus(Redis $redis, Driver $store, BufferRegistry $registry, int $interval, Output $output): int
    {
        foreach ($registry->names() as $name) {
            $redis->clearLastError();
            $pending = (int) ($store->get(BufferKeys::pending($name)) ?? 0);
            if ($redis->getLastError() !== null) {
                throw new RedisCommandException('缓冲 pending 读取失败：' . $redis->getLastError());
            }

            $fieldLengths = [];
            foreach ($registry->fields($name) as $field) {
                $length = $redis->hLen($store->getCacheKey(BufferKeys::counter($name, $field)));
                if ($length === false) {
                    throw new RedisCommandException('缓冲哈希长度读取失败');
                }
                $fieldLengths[$field] = (int) $length;
            }

            $hasLeftover = $this->hasLeftoverFlushingKey($redis, $store, $name, $registry->fields($name));

            $redis->clearLastError();
            $lastFlush = $store->get(BufferKeys::lastFlush($name));
            if ($redis->getLastError() !== null) {
                throw new RedisCommandException('缓冲最近刷写时间读取失败：' . $redis->getLastError());
            }

            $output->writeln(sprintf('<info>%s</info>', $name));
            $output->writeln('  pending(近似): ' . $pending);
            foreach ($fieldLengths as $field => $len) {
                $output->writeln("  hash[{$field}]: {$len}");
            }
            $output->writeln('  遗留 flushing key: ' . ($hasLeftover ? '是' : '否'));

            if ($lastFlush === null) {
                $output->writeln('  最近刷写时间: 从未刷写');

                continue;
            }

            $lastFlushTs = (int) $lastFlush;
            $output->writeln('  最近刷写时间: ' . date('Y-m-d H:i:s', $lastFlushTs));

            $age = time() - $lastFlushTs;
            if ($age > $interval * 10) {
                $output->writeln(sprintf('  <error>警告：距上次成功刷写已 %d 秒，超过 interval×10（%d 秒）</error>', $age, $interval * 10));
                Log::record(
                    sprintf('buffer:status 检测到 %s 超过 interval×10 未成功刷写（距今 %d 秒）', $name, $age),
                    'error',
                );
            }
        }

        return 0;
    }

    /**
     * @param array<int, string> $fields
     */
    private function hasLeftoverFlushingKey(Redis $redis, \think\cache\Driver $store, string $name, array $fields): bool
    {
        if ($redis->setOption(Redis::OPT_SCAN, Redis::SCAN_RETRY) === false) {
            throw new RedisCommandException('缓冲状态扫描选项设置失败');
        }

        foreach ($fields as $field) {
            $pattern = $store->getCacheKey(BufferKeys::counterFlushingPattern($name, $field));
            $cursor  = null;

            do {
                $redis->clearLastError();
                /** @var array<int, string>|false $keys */
                $keys = $redis->scan($cursor, $pattern, 100);
                if ($keys === false && $redis->getLastError() !== null) {
                    throw new RedisCommandException('缓冲状态扫描失败：' . $redis->getLastError());
                }
                if (is_array($keys) && $keys !== []) {
                    return true;
                }
            } while ($cursor);
        }

        return false;
    }
}
