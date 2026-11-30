<?php

declare(strict_types=1);

namespace app\common\cache\driver;

use Redis;
use RedisException;
use think\cache\driver\Redis as BaseRedis;

/**
 * 给 `Cache::store('redis')` 的共享连接补读超时，并在单次请求内做故障
 * 短路（阶段 17「监控与安全」计划任务包 17E 独立审核 P0-1 返工引入读超时；
 * 阶段 18H「降级韧性收尾」H2 补请求内短路）。
 *
 * ## 读超时（17E）
 *
 * 框架自带的 `think\cache\driver\Redis::handler()` 只把 `timeout` 配置项
 * 传给 `\Redis::connect()` 的第三个参数——那是 **连接** 超时，phpredis 用它
 * 限制 TCP 握手的等待上限；一旦握手完成（哪怕对端进程之后完全不响应任何
 * 命令，例如 Valkey 容器被 `docker pause` 冻结——TCP 三次握手在内核态完成，
 * 不需要应用层进程醒着），后续每一次 `get()`/`set()`/`hIncrBy()` 等命令
 * 调用都没有超时保护：phpredis 的读超时默认值是 0（永不超时），请求会
 * 无限期挂起。这是「挂起 &gt;10s」这种比 500 更危险的故障模式的根因——
 * 请求不返回会把 worker 连接池耗干，拖累的不只是命中这条代码路径的请求。
 *
 * 只在 `handler()` 拿到底层连接后追加 `OPT_READ_TIMEOUT`，复用同一个
 * `timeout` 配置值（`config/cache.php` 的 `stores.redis.timeout`），不新增
 * 配置项/环境变量。全仓已 grep 确认：唯一会在 `Cache::store('redis')` 的
 * 共享连接上做长阻塞调用的是 SSE 的 Pub/Sub（`subscribe()`），而
 * `app\common\service\sse\ValkeySubscriptionSource` 按类文档明确用的是
 * **独立连接**（不共用这个共享连接），并且自己按每次 `poll()` 的超时动态
 * `setOption(Redis::OPT_READ_TIMEOUT, ...)`——本类新增的固定读超时不会
 * 影响它。仅在真正的 phpredis 扩展（`\Redis` 实例）下生效，Predis 客户端
 * 走参数数组而不是 `setOption()`，本项目 Docker 镜像用的是 phpredis
 * 扩展，不受影响。
 *
 * ## 请求内短路（阶段 18H H2）
 *
 * **问题**：17E 补的读超时是"单条命令粒度"——`docker pause` 下每一次
 * `get()`/`set()`/`hIncrBy()` 独立发起、独立等满 `OPT_READ_TIMEOUT`（当前
 * 3 秒）才失败。一条请求路径上如果有 N 个彼此独立的 Valkey 触达点（阶段
 * 17D 审核实测：`GET /admin/auth/me` 经过
 * `RequestMetricsMiddleware`/`IpAccessGuard::isWhitelisted()` 里的
 * `ConfigService::get()`/`isThrottled()`/`isBlocked()` 等 4 个触达点，
 * `docker pause valkey` 下端到端延迟从基线 8.7ms 变成 12.02s，
 * 约等于 4 × 3s），它们各自 try/catch、各自降级，`OPT_READ_TIMEOUT` 单条
 * 有上界不等于请求有上界——持续故障期间每个请求仍要占住一个 worker
 * 十几秒。
 *
 * **修法**：本类持有一个**仅生命周期等于一次请求的实例属性**
 * （`$unavailableThisRequest`/`$unavailableReason`）：本请求内只要有
 * **任意一次**命令调用抛出过 `RedisException`（无论是连接失败还是读
 * 超时），后续调用一律**在触碰 socket 之前**直接抛出同类异常，不再重新
 * 尝试、不再等待。上层调用方（`ThrottleService`/`IpBlockService`/
 * `ConfigService` 等）本来就各自 `catch (\Throwable $e)` 降级，短路后
 * 抛出的异常经同一条 catch 路径处理，行为不变，只是不再需要真的等满
 * 一次读超时才能拿到"降级"的结论。
 *
 * **必须是实例属性，不能是 `static`**（阶段 18D 返工确认过的教训，见
 * `app\common\service\plugin\mpt\MptRuleService` 类文档「请求内缓存」
 * 一节的同一论证）：本仓库 classic 模式下每个请求都有全新的 `App`
 * 容器，`Cache::store('redis')` 经容器解析到的是这次请求专属的全新驱动
 * 实例，请求结束后随容器一起释放——`static` 属性则绑定进程生命周期，
 * 会把这一个用户请求的故障状态泄漏给下一个用户的请求（例如 Valkey 已经
 * 恢复，下一个请求却因为上一个请求留下的 `static` 标记直接被短路拒绝）。
 *
 * **短路的判据只看是否抛过 `RedisException`，不区分"不可达"与"读超时
 * 后超时"两种故障形态**：两者都意味着"这次请求内继续跟 Valkey 对话没有
 * 意义"，没必要区分处理。**不覆盖"数据类型污染"这第三种形态**（`WRONGTYPE`
 * 等命令级错误——phpredis 对这类错误通常返回 `false` 而不抛异常，见
 * `MetricsService` 类文档同一警示），那类错误不代表 Valkey 不可用，本类
 * 也无法感知，不在本次短路范围内。
 *
 * **原始命令统一入口**：`runRaw()` 在 `guarded()` 内执行
 * 完整回调，连接创建和回调命令的 `RedisException` 均置位同一请求级标记。
 * 原始命令与普通驱动方法双向短路，业务侧使用 `RawRedis::run()`，不再
 * 各自手写先查标记或持有裸连接。`handler()` 保留父类兼容接口和读超时
 * 契约，仅供驱动内部与统一入口使用；源码词法防线禁止业务代码裸调。
 *
 * **不再是 `final`**（阶段 18H 由 `final` 改为可继承）：H2 的自动化测试
 * 需要构造"只把 `handler()` 换成假连接、其余方法（`get()`/`set()`/
 * `guarded()` 等）沿用真实实现"的子类，才能真正测到 `guarded()` 短路
 * 逻辑本身，而不是只测"调用即抛"这个表象——同
 * `AccessLogValkeyDegradeHttpTest.php`/`BufferCounterTest.php` D1-5 对
 * 框架自带 `think\cache\driver\Redis` 的既定测试手法，只是把继承目标换
 * 成本类。每次测试都用 `new class(...) extends TimeoutAwareRedis` 现造
 * 一个匿名子类、测完即弃，不修改共享的 `app('cache')->store('redis')`
 * 实例状态，不存在跨用例状态泄漏的风险。
 */
class TimeoutAwareRedis extends BaseRedis
{
    /**
     * 请求级状态：本请求内是否已经确认 Valkey 不可用。类文档「请求内
     * 短路」一节解释了为什么必须是实例属性、不能是 `static`。
     */
    private bool $unavailableThisRequest = false;

    private ?string $unavailableReason = null;

    /**
     * 请求级不可用状态的只读诊断接口；业务命令由统一入口负责短路。
     */
    public function isUnavailableThisRequest(): bool
    {
        return $this->unavailableThisRequest;
    }

    /**
     * 在共享连接上执行必须使用裸 Redis 对象的原子命令，并纳入请求内短路。
     *
     * @template TResult
     *
     * @param callable(Redis): TResult $callback
     *
     * @return TResult
     */
    public function runRaw(callable $callback): mixed
    {
        return $this->guarded(function () use ($callback): mixed {
            $handler = $this->handler();
            if (!$handler instanceof Redis) {
                throw new RedisException('共享缓存驱动不是 phpredis 连接');
            }

            return $callback($handler);
        });
    }

    public function handler()
    {
        return $this->rawHandler();
    }

    protected function rawHandler(): Redis
    {
        $handler = parent::handler();
        if (!$handler instanceof Redis) {
            throw new RedisException('共享缓存驱动不是 phpredis 连接');
        }

        $handler->setOption(Redis::OPT_READ_TIMEOUT, (float) $this->options['timeout']);

        return $handler;
    }

    public function has($name): bool
    {
        return (bool) $this->guarded(fn () => parent::has($name));
    }

    public function get($name, $default = null): mixed
    {
        return $this->guarded(fn () => parent::get($name, $default));
    }

    public function set($name, $value, $expire = null): bool
    {
        return (bool) $this->guarded(fn () => parent::set($name, $value, $expire));
    }

    public function inc($name, $step = 1)
    {
        return $this->guarded(fn () => parent::inc($name, $step));
    }

    public function dec($name, $step = 1)
    {
        return $this->guarded(fn () => parent::dec($name, $step));
    }

    public function delete($name): bool
    {
        return (bool) $this->guarded(fn () => parent::delete($name));
    }

    public function clear(): bool
    {
        return (bool) $this->guarded(fn () => parent::clear());
    }

    /**
     * @param array<int, string> $keys 缓存标识列表
     */
    public function clearTag($keys): void
    {
        $this->guarded(function () use ($keys): void {
            parent::clearTag($keys);
        });
    }

    public function append($name, $value): void
    {
        $this->guarded(function () use ($name, $value): void {
            parent::append($name, $value);
        });
    }

    /**
     * @return array<int|string, mixed>
     */
    public function getTagItems(string $tag): array
    {
        /** @var array<int|string, mixed> $items */
        $items = $this->guarded(fn () => parent::getTagItems($tag));

        return $items;
    }

    /**
     * 父类 `think\cache\driver\Redis::__call($method, $args)` 的参数、返回值
     * 均未声明类型；这里不能补成 `string $method, array $args`——PHP 在方法
     * 覆写时要求参数类型可逆变（子类可以放宽、不能收紧），父类参数无类型
     * 视为"接受任何类型"，子类声明具体类型是收紧，会直接触发
     * `Fatal error: Declaration ... must be compatible with ...`（改动前
     * 已实测验证：容器内直接报错，不是臆测）。只能用 PHPDoc 满足 phpstan 的
     * `missingType.parameter`/`missingType.return`，方法签名本身保持与父类
     * 一致。
     *
     * @param string             $method
     * @param array<int, mixed>  $args
     * @return mixed
     */
    public function __call($method, $args)
    {
        return $this->guarded(fn () => parent::__call($method, $args));
    }

    /**
     * 本请求内已知不可用时直接短路抛出，不再触碰 socket；否则真正执行
     * `$fn()`，命令级 `RedisException`（连接失败或读超时）记为"本请求内
     * 已不可用"并继续向上抛出（调用方的降级 catch 逻辑不变）。
     */
    private function guarded(callable $fn): mixed
    {
        if ($this->unavailableThisRequest) {
            throw new RedisException(sprintf(
                'Valkey 在本次请求内已判定不可用，直接短路降级、不再等待读超时（上一次失败：%s）',
                $this->unavailableReason ?? '未知原因'
            ));
        }

        try {
            return $fn();
        } catch (RedisException $e) {
            $this->unavailableThisRequest = true;
            $this->unavailableReason      = $e->getMessage();

            throw $e;
        }
    }
}
