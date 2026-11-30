<?php

declare(strict_types=1);

namespace app\common\service\playfail;

use app\common\buffer\CounterBuffer;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\social\SocialRateLimiter;
use app\common\util\CacheKey;
use app\common\util\ClientIp;
use think\facade\Db;
use think\facade\Log;

/**
 * `POST /api/play-fails` 前台匿名上报（阶段 12「后台管理全集」计划任务包
 * 12C）。与阶段 2D1 的 `POST /api/vods/{id}/play-fail`
 * （`app\api\controller\Vod::playFail()`，已标记 `deprecated`，仅为兼容
 * 既有前台调用保留）上报的是同一份数据（`vod_play_fail`，同一个
 * `CounterBuffer::incr('vod_play_fail', ...)` 接入点）——12C 把"播放失败
 * 反馈"提升为后台有独立管理面板（`GET/PUT /admin/play-fails`）的一等
 * 资源，前台上报端点因此也升级成对称的顶层写入口 `/api/play-fails`
 * （body 携带 `vod_id`，不再依赖 URL 路径段）。
 *
 * **独立审核裁定（2026-09-17，阶段 12 任务包 12C 二次返工）**：首版实现
 * 曾经只给本端点接了限流、旧端点原样不动，留下"新端点有锁、旧端点没锁"
 * 的后门——两扇门通向同一张 `vod_play_fail` 表，攻击者会直接走没锁的
 * 旧门，防滥用设计因此整体失效。返工后 `Vod::playFail()` 不再自己判定，
 * 而是把路径里的 `vod_id` 拼回请求体后整个转调本类的 `report()`——**两个
 * 端点现在共享同一套限流桶（通用 IP 限流 + 单 IP 对单线路限速）与同一套
 * 线路存在性校验**，不存在"从旧端点绕开新端点限流"的路径。原
 * `VodCounterService::reportPlayFail()`/`routeExists()` 已删除，不保留
 * 分叉实现。
 *
 * 防滥用设计（v11 取舍：任何匿名可达的写入口都必须假设会被脚本化滥用，
 * 10D Web Push 匿名毒药订阅是前车之鉴）：
 *
 * 1. **通用 IP 限流**：`play_fail_report` 域，identity `ip:<bucket>`，
 *    每 IP 每 60 秒最多 30 次（覆盖全部线路，不区分调用的是哪个端点），
 *    拦住无差别扫描式刷量。
 * 2. **单 IP 对单线路的限速**：`play_fail_report_route` 域，identity
 *    `ip:<bucket>:<vod_id>:<sid>:<nid>`，每 IP 每 300 秒对同一条
 *    `(vod_id,sid,nid)` 最多计 1 次（同样不区分调用的是哪个端点）——单个
 *    IP 无法在短时间内把某一条线路的失败计数刷到任意高，即使配合分布式
 *    多 IP，每个 IP 的边际贡献也被钉死在"5 分钟 1 次"，不存在"一个请求
 *    循环打爆某条线路计数"的路径。
 *
 *    两条限流都复用 `app\common\service\social\SocialRateLimiter`（全阶段
 *    统一限频器，不新写一套），超限统一 429 `too_many_requests`（带
 *    `Retry-After`）。
 * 3. **参数必须指向真实存在的播放源**：`vod_id`/`sid`/`nid` 必须指向真实
 *    存在的播放源（`nid=0` 表示整条线路，只校验 `sid`；非 0 时还要求该
 *    线路下存在该 `nid` 的播放地址），不存在直接 422，不写一行垃圾数据
 *    （缓冲计数是"累加已存在的行"语义，不会无中生有插入新行，但仍要在
 *    应用层挡掉无效组合，避免刷出大量"看似有效、实际线路已不存在"的
 *    计数噪音）。
 */
final class PlayFailReportService
{
    /** 通用 IP 限流：60 秒内最多 30 次（覆盖任意条线路）。 */
    private const IP_MAX    = 30;
    private const IP_WINDOW = 60;

    /** 单 IP 对单线路限速：300 秒内最多 1 次。 */
    private const ROUTE_MAX    = 1;
    private const ROUTE_WINDOW = 300;

    private const REQUIRED_KEYS = ['vod_id', 'sid', 'nid', 'event'];

    private const REASONS = ['error', 'timeout', 'script_load'];

    private const CACHE_TTL = 300;

    public function __construct(
        private readonly CounterBuffer $counterBuffer,
        private readonly SocialRateLimiter $rateLimiter,
        private readonly CacheKey $cacheKey,
        private readonly PlayFailIpStore $ipStore,
    ) {
    }

    /**
     * @param string                   $clientIp `ClientIp::resolve()` 的结果（未聚合的真实来源地址）；限流桶在这里由它算出，
     *                                           失败事件照 v10 记成该线路的 `last_fail_ip`。
     * @param array<int|string, mixed> $data     请求体解码后的原始数组——未知键必须
     *                                           能在这里被拒绝，因此不能只接收已经挑好的字段。
     *
     * @throws ApiException validation_failed / too_many_requests
     */
    public function report(string $clientIp, array $data): void
    {
        $ipBucket = ClientIp::rateLimitBucket($clientIp);

        foreach (array_keys($data) as $key) {
            if (!is_string($key) || ($key !== 'reason' && !in_array($key, self::REQUIRED_KEYS, true))) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
        foreach (self::REQUIRED_KEYS as $key) {
            if (!array_key_exists($key, $data)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        if (!$this->isStrictUint($data['vod_id']) || !$this->isStrictUint($data['sid']) || !$this->isStrictUint($data['nid'])) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $vodId  = (int) $data['vod_id'];
        $sid    = (int) $data['sid'];
        $nid    = (int) $data['nid'];
        $event  = $data['event'];
        $reason = $data['reason'] ?? null;
        if (array_key_exists('reason', $data) && (!is_string($reason) || !in_array($reason, self::REASONS, true))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (!is_string($event) || !in_array($event, ['fail', 'switch'], true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $this->rateLimiter->assert('play_fail_report', 'ip:' . $ipBucket, self::IP_MAX, self::IP_WINDOW);
        $this->rateLimiter->assert(
            'play_fail_report_route',
            "ip:{$ipBucket}:{$vodId}:{$sid}:{$nid}",
            self::ROUTE_MAX,
            self::ROUTE_WINDOW,
        );

        if (!$this->routeExists($vodId, $sid, $nid)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if ($event === 'fail') {
            $this->recordFail($clientIp, "{$vodId}:{$sid}:{$nid}");
        } else {
            $this->counterBuffer->incr('vod_play_fail', "{$vodId}:{$sid}:{$nid}", 'switch_count');
        }

        $this->logReason($vodId, $sid, $nid, $reason);
    }

    /**
     * v10 `api.php/ulog/report_fail`（`application/api/controller/Ulog.php:312-348` → `VodPlayFail::reportFail()`，）：
     * 一次上报记一次失败，`$switched`（前端已切到下一条线路）时同一次再记一次切换——v10 两个计数在同一条 UPDATE 里各加 1。
     * 限流与线路存在性校验与 {@see self::report()} 是**同一套**（同域同 identity），旧入口不是绕开限流的后门；
     * 命中限流抛 `too_many_requests`、线路不存在抛 `validation_failed`，由兼容层翻成 v10 信封。
     * v10 还按请求里的 `play_from`/`vod_name` 冗余写两列；v11 这两列取自影片本身，不收客户端传来的值。
     *
     * @throws ApiException validation_failed / too_many_requests
     */
    public function reportLegacy(string $clientIp, int $vodId, int $sid, int $nid, bool $switched, ?string $reason = null): void
    {
        $ipBucket = ClientIp::rateLimitBucket($clientIp);

        $this->rateLimiter->assert('play_fail_report', 'ip:' . $ipBucket, self::IP_MAX, self::IP_WINDOW);
        $this->rateLimiter->assert(
            'play_fail_report_route',
            "ip:{$ipBucket}:{$vodId}:{$sid}:{$nid}",
            self::ROUTE_MAX,
            self::ROUTE_WINDOW,
        );

        if ($vodId < 1 || $sid < 0 || $nid < 0 || !$this->routeExists($vodId, $sid, $nid)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $this->recordFail($clientIp, "{$vodId}:{$sid}:{$nid}");
        if ($switched) {
            $this->counterBuffer->incr('vod_play_fail', "{$vodId}:{$sid}:{$nid}", 'switch_count');
        }

        $this->logReason($vodId, $sid, $nid, $reason);
    }

    private function logReason(int $vodId, int $sid, int $nid, ?string $reason): void
    {
        if ($reason !== null && in_array($reason, self::REASONS, true)) {
            Log::warning('playback_failure_reason vod_id={vod_id} sid={sid} nid={nid} reason={reason}', [
                'vod_id' => $vodId,
                'sid'    => $sid,
                'nid'    => $nid,
                'reason' => $reason,
            ]);
        }
    }

    /**
     * 记一次失败：先存 IP 再加计数——`buffer.driver=sync` 时 `incr()` 当场调 flusher，那时必须已经读得到本次 IP。
     * IP 照 v10 截到 45 字符（`model/VodPlayFail.php:95`）；列是 `varchar(45)`，超长值会让整条多行 INSERT 报错、整批计数一起丢。
     */
    private function recordFail(string $clientIp, string $member): void
    {
        $this->ipStore->remember($member, mb_substr($clientIp, 0, 45));
        $this->counterBuffer->incr('vod_play_fail', $member, 'fail_count');
    }

    private function isStrictUint(mixed $value): bool
    {
        if (is_int($value)) {
            return $value >= 0;
        }

        return is_string($value) && $value !== '' && ctype_digit($value) && ($value === '0' || $value[0] !== '0');
    }

    /**
     * `POST /api/play-fails` 与已废弃的 `POST /api/vods/{id}/play-fail`
     * 都经由 `report()` 落到这里——这是全仓库唯一一份线路存在性校验实现
     * （原 `VodCounterService::routeExists()` 已在 12C 二次返工中删除，
     * 不再有分叉版本）。
     */
    private function routeExists(int $vodId, int $sid, int $nid): bool
    {
        $key    = $this->cacheKey->make('vod', '_', "play-route:{$vodId}:{$sid}:{$nid}");
        $cached = $this->cacheKey->get($key);
        if ($cached !== null) {
            return (bool) $cached;
        }

        $sourceExists = Db::name('vod_play_source')->where(['vod_id' => $vodId, 'sid' => $sid])->count() > 0;
        $exists       = $sourceExists
            && ($nid === 0 || Db::name('vod_play_url')->where(['vod_id' => $vodId, 'sid' => $sid, 'nid' => $nid])->count() > 0);

        $this->cacheKey->put($key, $exists, self::CACHE_TTL);

        return $exists;
    }
}
