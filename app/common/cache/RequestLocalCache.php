<?php

declare(strict_types=1);

namespace app\common\cache;

/**
 * L0「请求内备忘」。
 *
 * ## 为什么需要它
 *
 * #1788 的故障复盘量到：一次未命中页面缓存的首页请求向 Valkey 发约 1518
 * 条 `GET`——其中 `cachever:config` 713 次（每个跨多个 scope 的 service
 * 各自 `CacheKey::make()` 一次）、同一个 `url_rule` 配置 key 506 次。这些
 * 读在**同一个请求**内重复发生，值在这一秒内不可能变化，纯属重复往返。
 *
 * ## 边界（规范第四章无状态铁律）
 *
 * - **只活在请求内**：条目存在本对象的普通数组里，不落盘、不写文件、
 *   不进 `static`（`static` 会跨请求泄漏到同一个 php-fpm worker 的下一个
 *   请求，#1814 的教训）。本对象由容器持有，classic 模式每请求新建
 *   `App`，容器重建 = 备忘清空。
 * - **每条 1 秒硬上限**：`ttlMs` 一律被钳到 {@see self::MAX_TTL_MS}，
 *   传 0 或负数视为「不缓存」。这条上限是「请求内备忘」与「跨请求缓存」
 *   的分界线——超过 1 秒的复用就是在替 L1（Valkey）做事，那会绕开既有
 *   的失效机制。
 * - **进程级 bump 作废**：调用方把当时的 `CacheKey::bumpSeq($domain)`
 *   作为 `$invalidationSeq` 传进来，读取时与当前值不等就视为未命中。
 *   同进程内（含跨容器）`bumpDomain()` 之后立即失效，不需要再读一次
 *   Valkey 版本号——复用  建立的零往返失效信号。
 *
 * 跨进程（其他节点写的配置）看不到，这**正是**「失效边界 = 请求边界」的
 * 既定取舍：下一个请求会重建容器，重新读 Valkey。
 *
 * 与 `ThemeDisplayConfigService` 的请求内备忘是同一类东西，区别在于本类
 * 是**通用**的（key 由调用方给），因此统一收在这里，不每个 service 各写
 * 一份 `?array $memo`。
 */
final class RequestLocalCache
{
    /**
     * 单条硬上限（毫秒）。传更大的值会被钳到这个数字，见类文档。
     */
    public const MAX_TTL_MS = 1000;

    /**
     * @var array<string, array{value: mixed, expires_at: float, seq: int}>
     */
    private array $items = [];

    /**
     * 读一次备忘；未命中（不存在/过期/失效序号已变）时调用 `$producer`
     * 求值并写回。
     *
     * `$producer` 抛出的异常原样上抛，**不缓存**——调用方原有的 try/catch
     * 语义（例如 Valkey 不可达时降级查库）保持不变。
     *
     * @param int $invalidationSeq 写入时刻该域的 `CacheKey::bumpSeq()`，读取时比对
     */
    public function remember(string $key, int $invalidationSeq, callable $producer, int $ttlMs = self::MAX_TTL_MS): mixed
    {
        $ttlMs = $ttlMs > self::MAX_TTL_MS ? self::MAX_TTL_MS : $ttlMs;
        if ($ttlMs <= 0) {
            return $producer();
        }

        $now = microtime(true);
        if (array_key_exists($key, $this->items)) {
            $item = $this->items[$key];
            if ($item['seq'] === $invalidationSeq && $item['expires_at'] > $now) {
                return $item['value'];
            }
            unset($this->items[$key]);
        }

        $value = $producer();

        // 求值期间可能已经过期（producer 里有 Valkey 往返），按求值完成时刻重新算；
        // 仍然只在 MAX_TTL_MS 之内，不会因为求值慢而放大陈旧窗口。
        $this->items[$key] = [
            'value'      => $value,
            'expires_at' => microtime(true) + ($ttlMs / 1000),
            'seq'        => $invalidationSeq,
        ];

        return $value;
    }

    /**
     * 显式丢掉一条（写路径要立即看到自己的写入时使用，不依赖 1 秒过期）。
     */
    public function forget(string $key): void
    {
        unset($this->items[$key]);
    }

    /**
     * 清空全部条目（同请求内的显式失效，例如整域 bump 但没有 bumpSeq 覆盖到的场景）。
     */
    public function flush(): void
    {
        $this->items = [];
    }

    /**
     * 当前条目数，仅供测试与诊断。
     */
    public function size(): int
    {
        return count($this->items);
    }
}
