<?php

declare(strict_types=1);

namespace app\common\service\webpush;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\http\BlockedUrlException;
use app\common\service\http\SafeHttpClient;
use app\common\service\social\SocialRateLimiter;
use app\common\util\ClientIp;
use think\facade\Db;

/**
 * Web Push 浏览器订阅的增/删（阶段 10「通知体系」计划任务包 10D）。
 * `user_id=0` 即匿名订阅（游客也可以订阅站点级推送，同 `notify.user_id=0`
 * "0 是合法值不是缺省占位"的既有口径），`user_id`/`endpoint` 由调用方
 * （控制器）解析后传入，本类不关心鉴权。
 *
 * **幂等**：`push_subscription` 的唯一索引 `uk_user_endpoint(user_id,
 * endpoint(191))` 保证同一 `(user_id, endpoint)` 恒只有一行——同一浏览器
 * 重复订阅（比如推送服务轮换了 `p256dh`/`auth`）走 `ON DUPLICATE KEY
 * UPDATE` 刷新既有行，不产生第二行、也不 500。
 *
 * **入口层校验（独立审核第二轮 P1 返工，只做不需要网络的判定）**：
 * `POST /api/push/subscribe` 不要求登录，任何人都能提交任意 `endpoint`。
 * 落库前只做两项不涉及网络的判定，命中任一项返回 `error.push_endpoint_blocked`
 * （422）：
 *
 * 1. 协议必须是 `https`（真实浏览器 Push API 恒用 `https`）；
 * 2. 主机部分若是**字面量 IP**（含非规范写法），复用
 *    `SafeHttpClient::assertNotObviouslyBlocked()` 判定是否命中私网/回环/
 *    保留地址黑名单——这是确定的攻击载荷，不需要解析就能判定。
 *
 * 主机部分是**域名时不做 DNS 解析、直接放行**——第一轮 P0 返工曾经在这里
 * 调用 `validateForSend()`（会触发真实 DNS 查询），第二轮独立审核实测出
 * 两个问题：(a) 本站 DNS 抖动/`NetworkException`（解析失败）会被误判成
 * "地址不安全"，把合法订阅拒之门外；(b) 本端点不需要登录也没有限频，
 * 同步 `dns_get_record()` 是可被匿名利用的 worker 阻塞面。真正的 SSRF
 * 判定交给 `app\common\job\Notify\PushJob` 投递时那一层兜底——它已经会
 * "命中 SSRF 就删该订阅、DNS 失败就走可重试路径"，且 DNS 解析结果本就会
 * "事后变脸"，入口层校验通过也不能保证投递时仍然安全，本来就不能只依赖
 * 入口层（见该类文档「故障隔离」）。
 *
 * **限频**：同一来源 IP 在 `config.webpush.subscribe_timespan` 秒内只能
 * 提交一次（复用互动与社交域统一的 `SocialRateLimiter`，域
 * `push_subscribe`，同 `gbook.timespan`/`chatroom.timespan` 既定口径，
 * `0` 表示不限制），防止匿名端点被刷。
 */
final class PushSubscriptionService
{
    /** 每会员订阅上限，照 v10 `PushSubscription::MAX_PER_USER`。 */
    public const MAX_PER_USER = 10;

    /** v10 `strlen($endpoint) > 512` 即拒绝（`push_subscription.endpoint` 列宽 512）。 */
    private const MAX_ENDPOINT_BYTES = 512;

    public function __construct(
        private readonly SafeHttpClient $safeHttpClient,
        private readonly SocialRateLimiter $rateLimiter,
        private readonly ConfigService $configService,
    ) {
    }

    /**
     * `POST /api/push/subscribe`。
     *
     * @throws ApiException ErrorCode::PushEndpointBlocked（422）：`endpoint`
     *                       非 `https`，或主机是字面量 IP 且命中 SSRF 黑名单
     * @throws ApiException ErrorCode::TooManyRequests（429）：同一来源 IP 短时间内重复提交
     * @throws ApiException ErrorCode::PushDisabled（403）：推送未就绪
     */
    public function subscribe(int $userId, string $endpoint, string $p256dh, string $auth, string $userAgent, string $ip): void
    {
        $webpush = $this->configService->get('webpush');
        if (!PushReadiness::isReady($webpush)) {
            throw new ApiException(ErrorCode::PushDisabled);
        }

        $timespan = (int) $webpush['subscribe_timespan'];
        $this->rateLimiter->assert('push_subscribe', 'ip:' . ClientIp::rateLimitBucket($ip), 1, $timespan);

        $this->store($userId, $endpoint, $p256dh, $auth, $userAgent);
    }

    /**
     * v10 `api.php/user/push_subscribe`：`endpoint`/`p256dh`/`auth`
     * 均非空、`endpoint` 不超过 512 字节，否则 `validation_failed`。限频由兼容层按 v10 的会员+IP 各 20 次/60 秒做，
     * 不叠加原生入口的「同 IP 间隔」限频。
     *
     * @throws ApiException validation_failed / push_endpoint_blocked
     */
    public function legacySubscribe(int $userId, string $endpoint, string $p256dh, string $auth, string $userAgent): void
    {
        if ($endpoint === '' || $p256dh === '' || $auth === '' || strlen($endpoint) > self::MAX_ENDPOINT_BYTES) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $this->store($userId, $endpoint, $p256dh, $auth, $userAgent);
    }

    /**
     * 落库：同一 `(user_id, endpoint)` 刷新既有行；会员（`user_id>0`）新增订阅时照 v10 `PushSubscription::saveSubscription()`
     * 的配额——已有 {@see self::MAX_PER_USER} 条就先淘汰最旧的再插入。游客（`user_id=0`）共用一个 id，不设配额。
     */
    private function store(int $userId, string $endpoint, string $p256dh, string $auth, string $userAgent): void
    {
        $this->assertEndpointAllowed($endpoint);

        $exists = Db::name('push_subscription')->where(['user_id' => $userId, 'endpoint' => $endpoint])->value('id');
        if ($exists === null && $userId > 0) {
            $count = (int) Db::name('push_subscription')->where('user_id', $userId)->count();
            if ($count >= self::MAX_PER_USER) {
                $evict = Db::name('push_subscription')->where('user_id', $userId)
                    ->order('id', 'asc')->limit($count - self::MAX_PER_USER + 1)->column('id');
                if ($evict !== []) {
                    Db::name('push_subscription')->whereIn('id', $evict)->delete();
                }
            }
        }

        $now = date('Y-m-d H:i:s');

        /** @var \think\db\Query $query */
        $query = Db::name('push_subscription');
        $query->duplicate(['p256dh', 'auth', 'user_agent', 'updated_at'])->insert([
            'user_id'    => $userId,
            'endpoint'   => $endpoint,
            'p256dh'     => $p256dh,
            'auth'       => $auth,
            'user_agent' => mb_substr($userAgent, 0, 255),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function assertEndpointAllowed(string $endpoint): void
    {
        if (strtolower((string) parse_url($endpoint, PHP_URL_SCHEME)) !== 'https') {
            throw new ApiException(ErrorCode::PushEndpointBlocked);
        }

        try {
            $this->safeHttpClient->assertNotObviouslyBlocked($endpoint);
        } catch (BlockedUrlException $e) {
            throw new ApiException(ErrorCode::PushEndpointBlocked);
        }
    }

    /**
     * `DELETE /api/push/subscribe`：按 `(user_id, endpoint)` 精确删除，
     * 不存在时同样返回成功（幂等，同「删除本就是幂等操作」的通用约定）。
     */
    public function unsubscribe(int $userId, string $endpoint): void
    {
        Db::name('push_subscription')->where(['user_id' => $userId, 'endpoint' => $endpoint])->delete();
    }
}
