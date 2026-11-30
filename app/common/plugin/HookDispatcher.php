<?php

declare(strict_types=1);

namespace app\common\plugin;

use app\common\service\metric\MetricsService;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * 钩子分发器（阶段 18「插件体系」计划任务包 18A，取舍 4）。
 *
 * **能保证什么**：
 * 1. 失败隔离——非阻断式钩子点（目前七个钩子点全部是非阻断式，见
 *    `PluginRegistry::isBlockingHookPoint()`）里，任意一个插件的
 *    `handle()` 抛出异常，只记一条 `Log::error()`，本次分发跳过这个
 *    插件、用跳过前的累积结果继续处理排在后面的插件，不让异常向上
 *    传播影响调用方（保存内容/注册/支付等主流程）。
 * 2. 耗时观测——每次成功或失败的 `handle()` 调用都会记一次
 *    `MetricsService::METRIC_PLUGIN_HOOK_DURATION`（`tag` =
 *    `<钩子点>:<插件slug>`），供 17B 的指标体系读取。
 * 3. 超预算保护——同一次分发（同一个钩子点、同一次调用）里全部插件
 *    累计耗时超过 `TOTAL_BUDGET_MS` 后，**排在后面、还没被调用的插件**
 *    会被直接跳过并记一条 `Log::warning()`，不再调用。
 *
 * **不能保证什么（如实说明，不要误读成"钩子超时会被中断"）**：
 * PHP 做不到真正掐断一个正在阻塞/死循环的 `handle()` 调用本身——
 * `pcntl_alarm` 虽然镜像里已经可用，但在 FrankenPHP worker 模式的请求
 * 内用信号中断并不安全（可能在框架/驱动的非重入代码路径中间被打断，
 * 产生比"这次调用慢"更难排查的连接/事务半状态），本仓库不走这条路。
 * 也就是说：**正在执行中的那一次 `handle()` 调用永远会跑到它自己返回
 * 或抛异常为止**，`TOTAL_BUDGET_MS` 只能保证"下一个"插件不会再被调用，
 * 保证不了"当前这一个"会准时结束。一个真正死循环/长阻塞的钩子仍然会
 * 让当前这次请求整体变慢甚至撞上更上层的请求超时——这是已知限制，见
 * 计划文档「范围外」一节，不在本类的职责范围内解决。
 *
 * **给 filter 型钩子（尤其是支持"丢弃"语义的，如
 * `PluginRegistry::HOOK_SSE_BEFORE_PUBLISH`）写 `handle()` 的人的一条
 * 教训**（阶段 18 任务包 18E `socialws` 独立审核实测确认）：非阻断式
 * 钩子点里，`filter()` 的 `catch (Throwable)` 只记一条 `Log::error()`
 * 后 `continue`——**不会**把这次分发的结果置为 `false`，也不会向上重
 * 抛。也就是说，如果 `handle()` 内部借用了一个"命中某个条件就抛异常"
 * 的既有原语（比如 `app\common\service\social\SocialRateLimiter::
 * assert()`）来实现"这次应该丢弃"的判断，抛出的异常会被这里吞掉，
 * 效果变成"当作没有贡献、原样放行"——与"命中就丢弃"的本意正好相反。
 * 实测：把 `handle()` 临时改成调用 `assert()`（而不是自己接住返回值再
 * 判断），同一批用例里"节流命中应丢弃"的用例反而全部通过丢弃前的原样
 * 发布断言。结论：filter 型钩子要表达"丢弃"，只能靠 `handle()` 自己
 * 判断后显式 `return false`，不能依赖某个会抛异常的原语替自己做判断——
 * 抛异常在这里永远等价于"本次不贡献"，不是"这次应该丢弃"。
 */
final class HookDispatcher
{
    /**
     * 一次分发里全部插件调用的累计耗时上限（毫秒）。不是单个插件的
     * 超时值——见类文档"不能保证什么"。
     */
    private const TOTAL_BUDGET_MS = 500.0;

    public function __construct(
        private readonly MetricsService $metrics,
    ) {
    }

    /**
     * 顺序管道式分发：已启用且监听该钩子点的插件按注册表 `slugs()` 的
     * 顺序依次接收当前累积的 `$payload`，返回的数组会与当前结果做浅
     * 合并（`array_merge`，后调用的插件可以覆盖前面插件写过的键）。
     * 具体哪些键最终会被调用方采纳、是否允许覆盖输入原有的键，由各
     * 钩子点的调用方自行决定并在 `docs/contracts/plugin.md` 里注明——
     * 本类不假设任何具体字段语义。
     *
     * 任一插件返回 `false`：立即停止分发并整体返回 `false`。目前只有
     * `PluginRegistry::HOOK_SSE_BEFORE_PUBLISH` 的调用方会对这个返回值
     * 做出反应（丢弃该事件）；其余调用方按"等价于本次无变化"处理。
     *
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>|false
     */
    public function filter(string $hookPoint, array $payload): array|false
    {
        if (!PluginRegistry::isKnownHookPoint($hookPoint)) {
            throw new \InvalidArgumentException('未知钩子点：' . $hookPoint);
        }

        $result    = $payload;
        $elapsedMs = 0.0;

        foreach ($this->activeListeners($hookPoint, $elapsedMs) as $slug => $plugin) {
            if ($elapsedMs >= self::TOTAL_BUDGET_MS) {
                Log::warning(sprintf(
                    'plugin hook budget exceeded, skip remaining listener: hook=%s skipped_slug=%s elapsed_ms=%.2f budget_ms=%.2f',
                    $hookPoint,
                    $slug,
                    $elapsedMs,
                    self::TOTAL_BUDGET_MS
                ));

                continue;
            }

            $start = microtime(true);

            try {
                $outcome = $plugin->handle($hookPoint, $result);
            } catch (Throwable $e) {
                $elapsedMs += $this->recordDuration($hookPoint, $slug, $start);

                if (PluginRegistry::isBlockingHookPoint($hookPoint)) {
                    throw $e;
                }

                Log::error(sprintf(
                    'plugin hook failed (non-blocking, isolated): hook=%s slug=%s error=%s',
                    $hookPoint,
                    $slug,
                    $e->getMessage()
                ));

                continue;
            }

            $elapsedMs += $this->recordDuration($hookPoint, $slug, $start);

            if ($outcome === false) {
                return false;
            }

            if (is_array($outcome)) {
                $result = array_merge($result, $outcome);
            }
        }

        return $result;
    }

    /**
     * 通知式分发：语义与 `filter()` 完全一致，只是调用方不消费返回值
     * （"内容保存后"/"用户注册后"/"订单支付成功后"这类纯观察型钩子）。
     *
     * @param array<string, mixed> $payload
     */
    public function notify(string $hookPoint, array $payload): void
    {
        $this->filter($hookPoint, $payload);
    }

    /**
     * @return \Generator<string, PluginInterface> slug => 实例，仅当前状态为
     *         "已启用"（`plugin.status = 2`）且声明监听了该钩子点的插件，
     *         按 `PluginRegistry::slugs()` 的声明顺序返回
     */
    private function activeListeners(string $hookPoint, float &$elapsedMs): \Generator
    {
        $rows       = Db::name('plugin')->where('status', 2)->order('id')->field(['id', 'slug', 'source', 'status', 'market_version', 'package_hash', 'entry_class', 'hooks_snapshot', 'routes_snapshot'])->select()->toArray();
        $enabledSet = array_flip(array_map('strval', array_column($rows, 'slug')));

        foreach (PluginRegistry::slugs() as $slug) {
            if (!isset($enabledSet[$slug])) {
                continue;
            }

            $plugin = PluginRegistry::get($slug);
            if (in_array($hookPoint, $plugin->hooks(), true)) {
                yield $slug => $plugin;
            }
        }
        foreach ($rows as $row) {
            $slug = (string) $row['slug'];
            if ($row['source'] !== 'market' || PluginRegistry::has($slug)) {
                continue;
            }
            $snapshot = json_decode((string) $row['hooks_snapshot'], true);
            if (!is_array($snapshot) || !in_array($hookPoint, $snapshot, true)) {
                continue;
            }
            if ($elapsedMs >= self::TOTAL_BUDGET_MS) {
                Log::warning('plugin hook budget exceeded, skip market loading: hook=' . $hookPoint . ' skipped_slug=' . $slug);
                break;
            }
            $startedAt = microtime(true);
            $loaded    = null;
            try {
                $loaded = app(\app\common\service\plugin\market\PluginManagementLoader::class)->loadRuntime($row);
                $elapsedMs += (microtime(true) - $startedAt) * 1000;
                yield $slug => $loaded->plugin;
            } catch (Throwable $error) {
                if ($loaded === null) {
                    $elapsedMs += (microtime(true) - $startedAt) * 1000;
                }
                Log::error('market plugin loading failed: hook=' . $hookPoint . ' slug=' . $slug . ' error=' . $error->getMessage());
            } finally {
                $loaded?->close();
            }
        }
    }

    private function recordDuration(string $hookPoint, string $slug, float $startedAt): float
    {
        $durationMs = (microtime(true) - $startedAt) * 1000;
        $this->metrics->observeDuration(MetricsService::METRIC_PLUGIN_HOOK_DURATION, $hookPoint . ':' . $slug, $durationMs);

        return $durationMs;
    }
}
