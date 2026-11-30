<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\coupon\CouponService;
use app\common\util\LegacyApiEnvelope;
use app\Request;
use think\Response;

/**
 * v10 `api.php/coupon/<action>` 兼容层（阶段 19L「v10 旧入口兼容」计划
 * 批次七 G3 会员变现与交易，19l6）：v10 源码
 * `application/api/controller/Coupon.php` 两个动作 `get_list`/`receive`，
 * 构造函数先过 `PublicApi::check_config()` 网关（由
 * {@see AbstractLegacyApiService::handle()} 完成）。业务落库全部复用既有 v11
 * 原生 {@see CouponService}（`claim()` 与两个只读方法 `activeWithHolding()`/
 * `unavailableReason()`），本类只做「v10 参数形状 -> v11 Service 调用」与
 * 「v11 结果/异常 -> v10 出参」两层转换。
 *
 * **`get_list` 语义（防接错线）**：不是「我已领的券」（原生 `GET /api/coupons/mine`），
 * 也不是「全部可领的券」（原生 `GET /api/coupons`），而是**同时返回两个分组**：
 * `available`=当前有效、场景匹配、有库存、满减门槛不超过 `price`、（vip 场景）
 * 目标匹配、且本会员**尚未领取**的券；`mine`=当前有效、场景匹配、本会员**已领取**
 * 的券（先于库存判断，券被领完后持有人仍能看到自己的券）。两组的券行都是 v10
 * `mac_coupon` 15 列，`mine` 另附 `coupon_user_id`/`coupon_user_status`/
 * `order_code`/`usable`，两组都附 `coupon_target_arr`。`scene`（`all`/`recharge`/
 * `vip`，其余按 `all`）、`price`、`group_id`、`long` 四个过滤参数照 v10 实现。
 *
 * **`receive` 与 v10 同序**：登录（`1401 未登录`）-> 必须 POST（`1001 参数错误`）->
 * CSRF（{@see LegacyCsrfGuard}，`1001 参数错误`）-> 限流（`1020`，按会员与来源
 * IP 两个桶各 10 次/60 秒，v10 `apiRateLimit('coupon_receive', uid, 10, 60)` 的
 * 硬编码值）-> `coupon_id` 校验 -> 领取。领取的并发安全（库存条件更新 + 三列
 * 唯一键）由 {@see CouponService::claim()} 保证。成功信封 `info` 只有
 * `coupon_user_id`（v10 模型返回值，不多给键）。
 *
 * **偏离表**（接 Task 段 D57-D60）：
 *
 * - **D61**（类 1：v10 该分支同样不可达）：v10 `_checkLogin()` 先 `checkLogin()`，再回查用户是否存在
 *   （缺失 `1002 获取用户信息失败`）。但 v10 `checkLogin()` 自己就是 `SELECT * FROM user WHERE user_id
 *   AND user_name AND user_status=1`（JWT 路径同样按 id + 状态查库），凭证有效即已查到用户行；第二次查询
 *   只在两次查询之间用户被删的竞态下才会失败。v11 {@see LegacyApiSupport::currentUser()} 同样联表校验用户
 *   存在且启用，正常调用结果与 v10 一致（未登录 / 凭证无效 `1401 未登录`）。
 * - **D62**（类 1：v11 数据模型多出取值，迁移后结果一致）：v11 `coupon.total=0` 表示不限量、`per_user` 可大于
 *   1，v10 校验器强制 `total>=1`、`per_user=1`，v10 迁移数据里不存在这两种行，行为与 v10 一致。`available` 只在
 *   `total>0` 且 `received>=total` 时才排除；「已领」判定照 v10：持有过即进 `mine`、不进 `available`。`get_list`
 *   无分页、全部返回（同 v10）。
 * - **D63**（类 1：列类型）：v11 目标列是 MySQL JSON，读出的是规范化
 *   文本（键间空格由 MySQL 决定，与 v10 存入的原文可能不同），空值输出空串；
 *   `coupon_target_arr` 是解码结果，不受影响，客户端应读 `coupon_target_arr`。
 * - **D64**（限流后端）：v10 `apiRateLimit` 用 Redis 计数（无 Redis 回退缓存）；
 *   本类用 v11 统一的 {@see LegacyApiRateLimiter}（Valkey 固定窗口），窗口/阈值/桶划分
 *   与 v10 一致，Valkey 不可用时 fail-closed（返回 `1020`），与全站社交写入口一致。
 * - **D65**（`CouponNotAvailable` 拆回 v10 四码）：v11 `claim()` 把下架/未开始/
 *   已过期/已领完合并为一个错误码，本类经 {@see CouponService::unavailableReason()}
 *   还原成 v10 的 `1003`/`1004`/`1005`/`1007`，文案照 v10 `coupon/*` 语言项。
 */
final class LegacyCouponApiService extends AbstractLegacyApiService
{
    private const RATE_DOMAIN = 'coupon_receive';

    private const RATE_MAX = 10;

    private const RATE_WINDOW = 60;

    public function __construct(
        LegacyApiSupport $support,
        private readonly CouponService $couponService,
        private readonly LegacyApiRateLimiter $rateLimiter,
    ) {
        parent::__construct($support);
    }

    protected function dispatch(string $action, Request $request): ?Response
    {
        return match ($action) {
            'index'    => self::emptyIndex(),
            'get_list' => $this->getList($request),
            'receive'  => $this->receive($request),
            default    => null,
        };
    }

    private function getList(Request $request): Response
    {
        $userId = $this->support->currentUserId($request);
        if ($userId < 1) {
            return LegacyApiEnvelope::fail(1401, LegacyLang::t('model/user/not_login'));
        }

        $params = self::params($request);
        $scene  = self::strParam($params, 'scene', 'all');
        if (!in_array($scene, ['all', 'recharge', 'vip'], true)) {
            $scene = 'all';
        }
        $price   = isset($params['price']) && is_scalar($params['price']) ? (float) $params['price'] : 0.0;
        $groupId = self::intParam($params, 'group_id', 0);
        $long    = self::strParam($params, 'long', '');

        $available = [];
        $mine      = [];
        foreach ($this->couponService->activeWithHolding($userId) as $entry) {
            $coupon  = $entry['coupon'];
            $holding = $entry['holding'];

            if ((string) $coupon['scene'] !== 'all' && (string) $coupon['scene'] !== $scene) {
                continue;
            }

            $row = self::couponRow($coupon);

            if ($holding !== null) {
                $row['coupon_user_id']     = (int) $holding['id'];
                $row['coupon_user_status'] = (int) $holding['status'];
                $row['order_code']         = (string) $holding['order_code'];
                $row['usable']             = ((int) $holding['status'] === 0 && (string) $holding['order_code'] === '') ? 1 : 0;
                $row['coupon_target_arr']  = json_decode((string) $row['coupon_target'], true);
                $mine[]                    = $row;

                continue;
            }

            if ((int) $coupon['total'] > 0 && (int) $coupon['received'] >= (int) $coupon['total']) {
                continue;
            }
            if ($price > 0 && (float) $coupon['min_price'] > $price) {
                continue;
            }
            if ($scene === 'vip' && (string) $row['coupon_target'] !== '') {
                $target = json_decode((string) $row['coupon_target'], true);
                if (is_array($target)) {
                    if (!empty($target['groups']) && !in_array($groupId, $target['groups'], true)) {
                        continue;
                    }
                    if (!empty($target['longs']) && $long !== '' && !in_array($long, $target['longs'], true)) {
                        continue;
                    }
                }
            }

            $row['coupon_target_arr'] = json_decode((string) $row['coupon_target'], true);
            $available[]              = $row;
        }

        return LegacyApiEnvelope::ok(['available' => $available, 'mine' => $mine], LegacyLang::t('obtain_ok'));
    }

    private function receive(Request $request): Response
    {
        $userId = $this->support->currentUserId($request);
        if ($userId < 1) {
            return LegacyApiEnvelope::fail(1401, LegacyLang::t('model/user/not_login'));
        }

        if (!$request->isPost()) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        if (($csrfErr = LegacyCsrfGuard::check($request)) !== null) {
            return $csrfErr;
        }

        if (($limited = $this->rateLimiter->check($request, self::RATE_DOMAIN, $userId, self::RATE_MAX, self::RATE_WINDOW)) !== null) {
            return $limited;
        }

        $couponId = self::intParam(self::params($request), 'coupon_id', 0);
        if ($couponId < 1) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        try {
            $result = $this->couponService->claim($userId, $couponId);
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::CouponNotFound      => LegacyApiEnvelope::fail(1002, LegacyLang::t('coupon/not_found')),
                ErrorCode::CouponLimitExceeded => LegacyApiEnvelope::fail(1006, LegacyLang::t('coupon/per_user_limit')),
                ErrorCode::CouponNotAvailable  => $this->unavailable($couponId),
                default                        => LegacyApiEnvelope::fail(1009, LegacyLang::t('save_err')),
            };
        }

        return LegacyApiEnvelope::ok(['coupon_user_id' => $result['id']], LegacyLang::t('coupon/receive_ok'));
    }

    private function unavailable(int $couponId): Response
    {
        return match ($this->couponService->unavailableReason($couponId)) {
            'offline'     => LegacyApiEnvelope::fail(1003, LegacyLang::t('coupon/offline')),
            'not_started' => LegacyApiEnvelope::fail(1004, LegacyLang::t('coupon/not_started')),
            'expired'     => LegacyApiEnvelope::fail(1005, LegacyLang::t('coupon/expired')),
            default       => LegacyApiEnvelope::fail(1007, LegacyLang::t('coupon/out_of_stock')),
        };
    }

    /**
     * D99（任务包 PS，已改回 v10 口径）：v10 折扣券 `coupon_value` 是「抵扣百分比 0-100」
     * （`Coupon::calculateOrderPrice()`:251-253，抵扣 = 原价 * value / 100，列类型 `decimal(10,2)`）；
     * v11 后台把折扣券 `value` 定义为 0~1 的支付比例（0.9 = 付 9 折）。旧入口输出前换算成 v10 口径：
     * `(1 - value) * 100`，保留两位小数（0.9 -> `10.00`）。满减券（`amount`）原样输出。
     */
    public static function legacyValue(string $type, string $value): string
    {
        if ($type !== 'discount') {
            return $value;
        }

        return number_format((1 - min(1.0, max(0.0, (float) $value))) * 100, 2, '.', '');
    }

    /**
     * v10 `mac_coupon` 表行（install.sql 15 列，原列序）。
     *
     * @param array<string, mixed> $c
     *
     * @return array<string, mixed>
     */
    private static function couponRow(array $c): array
    {
        return [
            'coupon_id'         => (int) $c['id'],
            'coupon_name'       => (string) $c['name'],
            'coupon_type'       => (string) $c['type'],
            'coupon_value'      => self::legacyValue((string) $c['type'], (string) $c['value']),
            'coupon_min_price'  => (string) $c['min_price'],
            'coupon_scene'      => (string) $c['scene'],
            'coupon_target'     => (string) ($c['target'] ?? ''),
            'coupon_total'      => (int) $c['total'],
            'coupon_received'   => (int) $c['received'],
            'coupon_used'       => (int) $c['used'],
            'coupon_per_user'   => (int) $c['per_user'],
            'coupon_start_time' => LegacyContentRows::unixTs($c['start_at']),
            'coupon_end_time'   => LegacyContentRows::unixTs($c['end_at']),
            'coupon_status'     => (int) $c['status'],
            'coupon_time'       => LegacyContentRows::unixTs($c['created_at']),
        ];
    }
}
