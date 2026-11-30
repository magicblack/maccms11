<?php

declare(strict_types=1);

namespace app\common\service\wechat;

use app\common\service\social\SocialRateLimiter;
use app\common\util\Clock;
use think\facade\Log;
use Throwable;

/**
 * 微信公众号 Webhook 签名校验（阶段 19「微信公众号对接」计划
 *  §5）。
 *
 * **签名算法**（微信公众号平台官方协议，`token`/`timestamp`/`nonce` 三个
 * 字符串排序后拼接取 SHA1，是协议常量，不是 v10 自创，见设计 §1.2/§5.1）：
 * `sort()` 后 `implode()`、`sha1()`，与请求方给出的 `signature` 做
 * **`hash_equals()`**（不用 `==`，防时序攻击——v10 用 `==` 是既有弱点，
 * v11 顺手修正，不改变正常路径的判定结果，纯加固）比较。GET 握手与 POST
 * 消息推送共用同一套算法（设计 §5.1/§5.3：v10 只在 GET 上验签，POST 完全
 * 不验签，v11 对 POST 同样执行这套校验，是本设计相对 v10 的一处有意加强，
 * 见设计 §0/§5.3 的理由）。
 *
 * `token` 为空（管理员未配置）时直接判定失败，不计算签名——避免「空 token
 * 三元组」意外拼出一个可预测的固定签名值（设计 §5.2）。
 *
 * **时间戳容差**只在 POST 消息推送路径生效（`isTimestampFresh()`），GET
 * 握手不做时间戳新鲜度判断——这是「设计没覆盖、照 v10 行为照搬」的判断点：
 * v10 `checkSignature()`（GET 与 POST 共用同一份实现，尽管 v10 从未在 POST
 * 上调用它）本身只比较签名字符串是否相等，从未有过时间戳过期判断；设计
 * §5.3/§5.4 明确把时间戳容差与限频描述为「POST 消息推送验签」的新增内容
 * （v10 完全没有 POST 验签），因此这条新增防线只加在 POST 路径，GET 握手
 * 维持 v10 的纯签名比对语义不变。
 *
 * **限频**：复用 `SocialRateLimiter`，domain 固定 `wechat_webhook`，
 * identity 用来源 IP（设计 §5.4：微信服务器 IP 段公开但会变化，不适合做
 * 白名单；限频只是兜底防滥用，不是身份鉴权）。这里用
 * `incrementFixedWindow()`（只计数、不抛异常的原子操作）而不是会抛
 * `ApiException` 的 `assert()`——设计 §5.5 明确「验签失败不能让攻击者用
 * 响应差异探测出失败原因」，限频超限与验签失败在这个端点上应当得到
 * 同样的响应（GET 空响应体 200 / POST 纯文本 `success`），不能让限频
 * 超限产生一个独立的 429 JSON 错误信封（那本身就是一种可探测的响应
 * 差异），因此本类只提供布尔判断，具体响应形状由调用方
 * （`app\api\controller\Wechat`）统一决定。
 */
final class WechatSignatureService
{
    /** `SocialRateLimiter` 限频域名，与其它既有域名（如 `comment_post`）互不相同。 */
    private const RATE_LIMIT_DOMAIN = 'wechat_webhook';

    /**
     * 每 IP 每窗口最多请求次数 / 窗口秒数的默认值（设计 §5.4：微信正常
     * 推送频率远低于此，留出充分余量）。WX-4 把这两个值改为可由
     * `weixin` scope 的 `rate_limit_max`/`rate_limit_window_seconds`
     * 配置键调整，此处的常量只作为调用方缺省兜底值，不再是唯一取值来源。
     */
    private const RATE_LIMIT_MAX = 120;

    private const RATE_LIMIT_WINDOW_SECONDS = 60;

    public function __construct(
        private readonly SocialRateLimiter $rateLimiter,
        private readonly Clock $clock,
    ) {
    }

    /**
     * 纯签名比对，GET 握手与 POST 消息推送共用。
     *
     * @param array<string, mixed> $query 原始 query 参数（`$request->get()`）
     */
    public function verifySignature(string $token, array $query): bool
    {
        if ($token === '') {
            return false;
        }

        if (!isset($query['signature'], $query['timestamp'], $query['nonce'])
            || !is_scalar($query['signature']) || !is_scalar($query['timestamp']) || !is_scalar($query['nonce'])
        ) {
            return false;
        }

        $signature = (string) $query['signature'];
        $timestamp = (string) $query['timestamp'];
        $nonce     = (string) $query['nonce'];

        $parts = [$token, $timestamp, $nonce];
        sort($parts);
        $expected = sha1(implode('', $parts));

        return hash_equals($expected, $signature);
    }

    /**
     * POST 专属：时间戳新鲜度判断（设计 §5.4）。非数字时间戳一律视为不
     * 新鲜（拒绝），不尝试宽松解析——微信协议里 `timestamp` 恒为十进制
     * 秒级 Unix 时间戳字符串。
     */
    public function isTimestampFresh(string $timestamp, int $toleranceSeconds): bool
    {
        if (!ctype_digit($timestamp)) {
            return false;
        }

        return abs((int) $this->clock->now() - (int) $timestamp) <= $toleranceSeconds;
    }

    /**
     * 限频判断（设计 §5.4）：本次调用是否已超过窗口内最大请求次数。
     * 计数本身总是发生（哪怕已经超限，仍然 `INCR`，与 `SocialRateLimiter::
     * assert()` 的既有语义一致，不做「超限后停止计数」的特殊处理）。
     *
     * **Valkey 故障降级**（设计 §10「保证任何依赖故障都不会导致 Webhook
     * 端点本身 500 或挂起」——这是一条泛化到全链路的要求，不只针对
     * `SearchService`）：`incrementFixedWindow()` 内部直接调用 phpredis，
     * 不吞任何异常，Valkey 不可达/超时（`docker pause` 场景）会抛
     * `RedisException` 一路冒泡。限频只是防滥用的软限制、不是安全边界
     * （真正的身份保证来自签名校验，见类文档），失败时放行（判定为
     * 「未超限」）比让一次 Valkey 抖动直接拒绝所有微信推送更合理——后者
     * 会让站点在 Valkey 故障期间完全收不到任何公众号消息，代价明显更大。
     *
     * @param int|null $maxRequests   窗口内最大请求次数，缺省用 {@see self::RATE_LIMIT_MAX}
     *                                （调用方读取配置缺键/取值非法时应传 `null`，而不是自己
     *                                在外层硬编码兜底值——单一来源，避免两处默认值互相漂移）
     * @param int|null $windowSeconds 窗口秒数，缺省用 {@see self::RATE_LIMIT_WINDOW_SECONDS}
     */
    public function isRateLimited(string $ip, ?int $maxRequests = null, ?int $windowSeconds = null): bool
    {
        $maxRequests   = $maxRequests   ?? self::RATE_LIMIT_MAX;
        $windowSeconds = $windowSeconds ?? self::RATE_LIMIT_WINDOW_SECONDS;

        try {
            $count = $this->rateLimiter->incrementFixedWindow(self::RATE_LIMIT_DOMAIN, $ip, $windowSeconds);
        } catch (Throwable $e) {
            Log::warning('微信公众号 Webhook 限频计数失败，已放行（fail open）：' . $e->getMessage());

            return false;
        }

        return $count > $maxRequests;
    }

    /**
     * 从 `weixin` scope 配置里解析出限频阈值（WX-4：原先硬编码在本类的两个
     * 常量改为可配置键 `rate_limit_max`/`rate_limit_window_seconds`）。
     *
     * 类型判定、范围钳制、默认值回退都是业务规则（本类的限频语义决定了
     * 「非法值等同未配置」这条口径），因此归在这里而不是调用方
     * `app\api\controller\Wechat`——Controller 只做入参校验/调 Service/
     * 出参，不应该自己判定业务规则（返工单 2026-09-28 第 1 项）。
     *
     * **不用下标直接访问**（`$config['rate_limit_max']`）：`ConfigService::
     * get()` 本身已经用「缓存键指纹 + reconcileWithDefinition()」保证返回
     * 的键集合与当前 scope 定义一致（见计划 19A-2 事故记录），但这里仍然
     * 用 `??` 加一层调用点防御——旧缓存条目在极端情况下（例如手工写入、
     * 或指纹算法本身的 bug）绕过那道防线时，不能让调用方直接
     * `Undefined array key` 触发 500，而是退回到与 {@see self::RATE_LIMIT_MAX}/
     * {@see self::RATE_LIMIT_WINDOW_SECONDS} 一致的默认值 120/60。同时校验
     * 类型与取值范围，非法值（非 `int`、或超出 scope 定义的 min/max）一律
     * 视为未配置，同样退回默认值。
     *
     * @param array<string, mixed> $config
     *
     * @return array{0: int, 1: int} [限频阈值, 窗口秒数]
     */
    public function resolveRateLimitParams(array $config): array
    {
        $max    = $config['rate_limit_max']            ?? null;
        $window = $config['rate_limit_window_seconds'] ?? null;

        $rateLimitMax           = is_int($max)    && $max    >= 1 && $max    <= 100000 ? $max : self::RATE_LIMIT_MAX;
        $rateLimitWindowSeconds = is_int($window) && $window >= 1 && $window <= 3600 ? $window : self::RATE_LIMIT_WINDOW_SECONDS;

        return [$rateLimitMax, $rateLimitWindowSeconds];
    }
}
