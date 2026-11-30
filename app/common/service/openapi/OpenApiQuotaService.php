<?php

declare(strict_types=1);

namespace app\common\service\openapi;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\social\SocialRateLimiter;
use app\common\util\Clock;
use think\facade\Db;

/**
 * 第三方应用配额与限流（阶段 15「API 平台」计划任务包 15C，v11 取舍 3）。
 *
 * **判定顺序：先限流，后配额**——限流是短期防护（保护后端不被瞬时流量
 * 打垮），配额是按天的业务性用量上限。被限流拒绝的请求**不计入**当日
 * 配额：限流触发后客户端通常会很快重试（响应带 `Retry-After`），如果
 * 这些重试也消耗配额，会出现"仅仅因为被限流、还没真正拿到服务，当日配额
 * 就被打光"的反直觉结果，对第三方的重试策略不公平。配额判断本身对**通过
 * 限流**的请求做 INCR 后比较——即使这次判断结果是超额拒绝，这次尝试仍然
 * 计入当日计数（同 `SocialRateLimiter::assert()` 既有的固定窗口范式：
 * INCR 后比较，不做"先 GET 判断、再决定要不要 SET"的非原子读改写，避免
 * 并发下的竞态）。
 *
 * **日界定义**：按站点进程时区（`config/app.php` 的 `default_timezone`，
 * 当前固定 `Asia/Shanghai`，`think\App::initialize()` 启动时
 * `date_default_timezone_set()`，全站统一，MySQL 连接时区
 * 见 `config/database.php`）的自然日，每天 00:00（Asia/Shanghai）重置，
 * 与仓库既有的"按天"口径（`SignInService`/`TaskService` 的
 * `date('Y-m-d')`）完全一致，不额外引入 UTC 或另一套时区规则——第三方
 * 只需要知道"本站在 UTC+8"，不需要为这一个接口单独理解一套不同的日界。
 * `Clock::now()` 返回的是与时区无关的 Unix 时间戳，`date('Ymd', ...)`
 * 读取的是当前进程时区，两者结合后可注入时钟推进即可精确测试跨日行为，
 * 不依赖真实 `sleep()`。
 *
 * **Valkey key 设计与 TTL 回收**：复用 `SocialRateLimiter::incrementFixedWindow()`/
 * `peek()`（见该方法 PHPDoc「复用点」），domain 用 `openapi_quota`/
 * `openapi_quota_rejected`，identity 用 `<app_id>:<Ymd>`，因此每天产生一组
 * 新 key，`windowSeconds` 传 `QUOTA_KEY_TTL`（2 天）——第一次 INCR 时设置
 * TTL，过期后 Valkey 自动回收，不需要任何主动清理旧 key 的代码；2 天而
 * 不是 1 天的余量是留给 `open-app-quota:archive` 命令按 `--days` 回溯
 * 归档时，"今天"与"昨天"两天的原始计数都还在，不会因为归档命令晚跑
 * 几个小时就读不到数据。
 *
 * **Valkey 数据丢失时的行为：放行（计数清零重新累积）**——与全仓库既有的
 * "可容错统计走 Valkey 异步批量写"哲学一致（hits/播放失败/日志计数等
 * 均接受 Valkey 故障时精度下降，不假死服务）。配额是业务性的公平使用
 * 上限，不是安全边界；Valkey 重启后计数从 0 开始意味着当天已消耗的用量
 * "免费"恢复一次，这是选择可用性优先的直接后果，需要更严格配额边界的
 * 场景不适合本方案（需要引入同步落库或强一致存储，超出本阶段范围与
 * 现有基础设施）。Valkey 完全不可达（连接异常，不是"重启后为空"）时，
 * 本类不做任何 try/catch 特判——异常按 `SocialRateLimiter` 现有行为原样
 * 向上抛出，由框架统一异常处理兜底（同全仓库其它 Valkey 调用点一致的
 * 既有行为，不为本包新增一套降级基础设施）。
 *
 * **原子操作**：`SocialRateLimiter::incrementFixedWindow()` 内部是单条 Lua
 * 脚本（`INCR` + 首次命中时 `EXPIRE`），不是 `GET` 再 `SET`——避免并发下
 * 两个请求都读到"未超额"从而都被放行，实际合计已经超额的竞态。
 */
final class OpenApiQuotaService
{
    /** 限流域名（identity = `(string) $appId`）。 */
    private const RATE_LIMIT_DOMAIN = 'openapi_call';

    /** 配额计数域名（identity = `<app_id>:<Ymd>`）。 */
    private const QUOTA_DOMAIN = 'openapi_quota';

    /** 配额超限被拒次数域名（identity = `<app_id>:<Ymd>`）。 */
    private const QUOTA_REJECTED_DOMAIN = 'openapi_quota_rejected';

    /**
     * 配额计数 key 的 TTL（秒）：2 天，见类文档「Valkey key 设计与 TTL
     * 回收」。
     */
    private const QUOTA_KEY_TTL = 172800;

    /**
     * `GET /admin/open-apps/{id}/usage` 查询串白名单，未登记的键一律 422
     * （既有铁律，`OpenAppService::list()` 同口径）。
     */
    private const ALLOWED_USAGE_QUERY_KEYS = ['days'];

    /**
     * `days` 的上下界（「形态二」：列表/聚合端点的数值型参数必须
     * 同时钳制上下界，且要有专门用例——下界防 `days=0`/负数请求出"零天"或
     * 语义不明的响应，上界防"查过去 3650 天"这种一次请求触发几十上百次
     * Valkey `peek()` 调用（`days>1` 时还会各查一次
     * `open_app_quota_daily`）拖垮响应时间/数据库连接池）。90 天覆盖常见
     * 的"近一个季度"排障/对账场景，量级同 `notify.retain_days`
     * （默认 90）等既有配置项。
     */
    private const USAGE_MIN_DAYS     = 1;
    private const USAGE_MAX_DAYS     = 90;
    private const USAGE_DEFAULT_DAYS = 7;

    public function __construct(
        private readonly Clock $clock,
        private readonly SocialRateLimiter $rateLimiter,
    ) {
    }

    /**
     * 限流 + 配额联合判定，见类文档「判定顺序」。调用方（15B/15D）在鉴权
     * 通过之后、真正处理请求之前调用。
     *
     * @throws ApiException too_many_requests（限流触发，429，带
     *                       `Retry-After`）或 open_app_quota_exceeded
     *                       （配额耗尽，429）
     */
    public function assertWithinLimits(int $appId, int $dailyQuota, int $rateLimitMax, int $rateLimitWindowSeconds): void
    {
        // 先限流：被限流拒绝的请求不到达下面的配额 INCR，不计入当日配额。
        $this->rateLimiter->assert(self::RATE_LIMIT_DOMAIN, (string) $appId, $rateLimitMax, $rateLimitWindowSeconds);

        if ($dailyQuota <= 0) {
            // 0 = 不限（daily_quota 字段既有语义，OpenAppService::assertQuota()
            // 同口径），不做任何 Valkey 操作，usage 端点对这类应用恒显示
            // used=0/rejected=0（已知限制，见交付报告）。
            return;
        }

        $identity = $appId . ':' . $this->today();
        $count    = $this->rateLimiter->incrementFixedWindow(self::QUOTA_DOMAIN, $identity, self::QUOTA_KEY_TTL);

        if ($count > $dailyQuota) {
            $this->rateLimiter->incrementFixedWindow(self::QUOTA_REJECTED_DOMAIN, $identity, self::QUOTA_KEY_TTL);

            throw new ApiException(ErrorCode::OpenAppQuotaExceeded);
        }
    }

    /**
     * 指定应用在指定日期（`Ymd`）的用量快照，只读不计数（`usage` 端点用，
     * 见 `SocialRateLimiter::peek()`）。
     *
     * `used` 是"进入配额判断阶段的请求数"（含压线超额的那一次，也含超额后
     * 客户端继续重试的每一次尝试——同限流器固定窗口的既有偏差，不做二次
     * 判断区分"计数"与"真正放行的请求"），`rejected` 是其中因超额被拒绝
     * 的次数；`used - rejected` 即真正被放行处理的请求数。`daily_quota=0`
     * （不限）的应用恒为 `used=0, rejected=0`（见 `assertWithinLimits()`
     * 对应分支）。被限流拒绝的请求不反映在这里（见类文档「判定顺序」）。
     *
     * @return array{date: string, used: int, rejected: int}
     */
    public function usageOn(int $appId, string $ymd): array
    {
        $identity = $appId . ':' . $ymd;

        return [
            'date'     => $ymd,
            'used'     => $this->rateLimiter->peek(self::QUOTA_DOMAIN, $identity),
            'rejected' => $this->rateLimiter->peek(self::QUOTA_REJECTED_DOMAIN, $identity),
        ];
    }

    /**
     * `GET /admin/open-apps/{id}/usage` 的聚合入口：近 `days` 天（含今天，
     * 由近到远排列）的用量与被拒次数。今天的数据恒直接读 Valkey 实时值
     * （`usageOn()`），更早的日期优先读 `open_app_quota_daily` 归档表
     * （`php think open-app-quota:archive` 写入，见该命令类文档），归档
     * 尚未覆盖到（命令还没跑过，或该天在 Valkey `QUOTA_KEY_TTL` 窗口内
     * 但归档命令碰巧还没来得及执行）时回退读 Valkey 实时值——保证在归档
     * 命令按计划每天运行的前提下，`usage` 端点始终能拿到数据，不会因为
     * "归档还没跑"而对刚过去不久的日期返回错误的 0。
     *
     * @param array<string, mixed> $query
     *
     * @return array{items: array<int, array{date: string, used: int, rejected: int}>}
     */
    public function usageReport(int $appId, array $query): array
    {
        $this->assertNoUnknownKeys($query, self::ALLOWED_USAGE_QUERY_KEYS);
        $days = array_key_exists('days', $query) ? $this->assertDays($query['days']) : self::USAGE_DEFAULT_DAYS;

        $now   = (int) $this->clock->now();
        $items = [];

        for ($offset = 0; $offset < $days; $offset++) {
            $ymd = date('Ymd', $now - $offset * 86400);

            $items[] = $offset === 0
                ? $this->usageOn($appId, $ymd)
                : $this->usageOnWithArchiveFallback($appId, $ymd);
        }

        return ['items' => $items];
    }

    /**
     * @return array{date: string, used: int, rejected: int}
     */
    private function usageOnWithArchiveFallback(int $appId, string $ymd): array
    {
        $row = Db::name('open_app_quota_daily')->where(['app_id' => $appId, 'date' => (int) $ymd])->find();

        if ($row !== null) {
            return [
                'date'     => $ymd,
                'used'     => (int) $row['used'],
                'rejected' => (int) $row['rejected'],
            ];
        }

        return $this->usageOn($appId, $ymd);
    }

    /**
     * 防御性单行：`days` 的下界（拒绝 0/负数，避免语义不明的空区间或
     * `date('Ymd', $now - $offset * 86400)` 在极端负值下产生不可控的循环
     * 次数）与上界（防止一次请求触发过多 Valkey/MySQL 查询，见类文档
     * 「`days` 的上下界」）。
     */
    private function assertDays(mixed $value): int
    {
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $days = (int) $value;
        if ($days < self::USAGE_MIN_DAYS || $days > self::USAGE_MAX_DAYS) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $days;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<int, string>   $allowedKeys
     */
    private function assertNoUnknownKeys(array $data, array $allowedKeys): void
    {
        foreach (array_keys($data) as $key) {
            if (!in_array($key, $allowedKeys, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
    }

    /**
     * 当前进程时区（Asia/Shanghai）下 `Clock::now()` 对应的日历日，
     * `Ymd` 形式（如 `20260920`）。
     */
    private function today(): string
    {
        return date('Ymd', (int) $this->clock->now());
    }
}
