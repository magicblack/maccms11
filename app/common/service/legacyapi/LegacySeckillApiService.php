<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\seckill\SeckillService;
use app\common\util\LegacyApiEnvelope;
use app\Request;
use think\Response;

/**
 * v10 `api.php/seckill/<action>` 兼容层（阶段 19L「v10 旧入口兼容」计划批次七 G3，
 * 19l6）：v10 源码 `application/api/controller/Seckill.php` 三个动作
 * `get_list`/`get_detail`/`buy`，三个动作都要求登录（`_checkLogin()`：未登录
 * `1401 未登录`，构造函数先过 `PublicApi::check_config()` 网关）。业务落库全部复用
 * 既有 v11 {@see SeckillService}（`purchase()`：库存条件更新 + 三列唯一键 + 积分账本
 * + VIP 顺延，同一事务），本类只做「v10 参数形状 -> Service 调用」与「结果/异常 ->
 * v10 出参」两层转换；v10 出参需要的原始行、`get_detail` 单条读取、不可购买原因
 * 是 Service 上新增的只读方法（`legacyListActive()`/`findRow()`/`inactiveReason()`）。
 *
 * **`buy` 与 v10 同序**：登录 `1401` -> POST（`1001 参数错误`）-> CSRF
 * （{@see LegacyCsrfGuard}，`1001`）-> 限流（`1020`，会员桶与 IP 桶各 20 次/60 秒，
 * v10 `apiRateLimit('seckill_buy', uid, 20, 60)`）-> `seckill_id` 校验（`1001`）->
 * 购买。错误码：`1002` 不存在、`1003` 下架、`1004` 未开始、`1005` 已结束、`1006`
 * 超限购、`1007` 售罄、`1008` 积分不足（文案 `积分不够，无法升级`，v10 语言项原文）。
 * 成功 `info` 仅 `order_code`/`seckill_price_points`。
 *
 * **`get_list`** `info` 为 `list`（v10 `mac_seckill` 14 列 + `countdown` +
 * `stock_remaining` + `already_bought`）与 `total`；v10 `listData()` 默认每页 20 条，
 * `total` 是命中总数。`already_bought` 按当前用户对本页活动一次批量查询。
 * **`get_detail`** 不过滤状态/时间（v10 `infoData()` 同样不过滤），`info` 为 14 列
 * 原始行 + `already_bought`。
 *
 * **偏离表**（接 Task/Coupon 段 D57-D65）：
 *
 * - **D66**（登录门禁两层收窄为一层）：同 D61，v10 的 `1002 获取用户信息失败`（凭证有效
 *   而用户不存在）在 v11 结构上不可达。
 * - **D67**（`buy` 成功后不刷新 `group_id`/`group_name` Cookie）：v10 购买成功后把最新
 *   会员组写回 Cookie 供 v10 页面读取；v11 每次请求从库解析会员组，不依赖这两个 Cookie。
 * - **D68**（价格为 0 的活动可以购买）：v10 校验器强制 `price_points >= 1`，`buy` 里另有
 *   `1008 秒杀价配置错误` 兜底；v11 后台允许秒杀价为 0（免费领取，跳过扣分），沿用
 *   {@see SeckillService::purchase()} 既有语义，本层不额外拦截。
 * - **D69**（限流后端）：同 D64，换成 {@see LegacyApiRateLimiter}（Valkey 固定窗口，
 *   fail-closed），窗口/阈值/双桶与 v10 一致。
 * - **D70**（`get_list` 时间字段与 `total`）：v11 库中开始/结束时间为空时按 v10 的 `0`
 *   （不限）处理；`seckill_time` 取 v11 `created_at`。`get_detail` 对下架活动照 v10 返回
 *   成功。
 */
final class LegacySeckillApiService extends AbstractLegacyApiService
{
    private const RATE_DOMAIN = 'seckill_buy';

    private const RATE_MAX = 20;

    private const RATE_WINDOW = 60;

    /** v10 `listData()` 默认每页条数。 */
    private const LIST_LIMIT = 20;

    public function __construct(
        LegacyApiSupport $support,
        private readonly SeckillService $seckillService,
        private readonly LegacyApiRateLimiter $rateLimiter,
    ) {
        parent::__construct($support);
    }

    protected function dispatch(string $action, Request $request): ?Response
    {
        return match ($action) {
            'index'      => self::emptyIndex(),
            'get_list'   => $this->getList($request),
            'get_detail' => $this->getDetail($request),
            'buy'        => $this->buy($request),
            default      => null,
        };
    }

    private function getList(Request $request): Response
    {
        $userId = $this->support->currentUserId($request);
        if ($userId < 1) {
            return LegacyApiEnvelope::fail(1401, LegacyLang::t('model/user/not_login'));
        }

        $now    = time();
        $result = $this->seckillService->legacyListActive(self::LIST_LIMIT);
        $counts = $this->seckillService->purchaseCountsForUser(
            $userId,
            array_map(static fn (array $row): int => (int) $row['id'], $result['rows']),
        );

        $list = [];
        foreach ($result['rows'] as $row) {
            $item = self::seckillRow($row);
            $end  = $item['seckill_end_time'];

            $item['countdown']       = ($end > 0 && $end > $now) ? ($end - $now) : 0;
            $item['stock_remaining'] = max(0, $item['seckill_total'] - $item['seckill_sold']);
            $item['already_bought']  = ($counts[(int) $row['id']] ?? 0) > 0 ? 1 : 0;
            $list[]                  = $item;
        }

        return LegacyApiEnvelope::ok(['list' => $list, 'total' => $result['total']], LegacyLang::t('obtain_ok'));
    }

    private function getDetail(Request $request): Response
    {
        $userId = $this->support->currentUserId($request);
        if ($userId < 1) {
            return LegacyApiEnvelope::fail(1401, LegacyLang::t('model/user/not_login'));
        }

        $id = self::intParam(self::params($request), 'seckill_id', 0);
        if ($id < 1) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        $row = $this->seckillService->findRow($id);
        if ($row === null) {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t('obtain_err'));
        }

        $item                   = self::seckillRow($row);
        $counts                 = $this->seckillService->purchaseCountsForUser($userId, [$id]);
        $item['already_bought'] = ($counts[$id] ?? 0) > 0 ? 1 : 0;

        return LegacyApiEnvelope::ok($item, LegacyLang::t('obtain_ok'));
    }

    private function buy(Request $request): Response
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

        $id = self::intParam(self::params($request), 'seckill_id', 0);
        if ($id < 1) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        try {
            $result = $this->seckillService->purchase($userId, $id);
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::SeckillNotFound           => LegacyApiEnvelope::fail(1002, LegacyLang::t('seckill/not_found')),
                ErrorCode::SeckillNotActive          => $this->inactive($id),
                ErrorCode::SeckillLimitExceeded      => LegacyApiEnvelope::fail(1006, LegacyLang::t('seckill/per_user_limit')),
                ErrorCode::SeckillSoldOut            => LegacyApiEnvelope::fail(1007, LegacyLang::t('seckill/sold_out')),
                ErrorCode::PointsInsufficientBalance => LegacyApiEnvelope::fail(1008, LegacyLang::t('model/user/potins_not_enough')),
                ErrorCode::GroupUpgradeInvalid       => LegacyApiEnvelope::fail(1002, LegacyLang::t('model/user/group_not_found')),
                default                              => LegacyApiEnvelope::fail(1010, LegacyLang::t('save_err')),
            };
        }

        return LegacyApiEnvelope::ok([
            'order_code'           => $result['order_code'],
            'seckill_price_points' => $result['price_points'],
        ], LegacyLang::t('seckill/buy_ok'));
    }

    private function inactive(int $id): Response
    {
        return match ($this->seckillService->inactiveReason($id)) {
            'offline'     => LegacyApiEnvelope::fail(1003, LegacyLang::t('seckill/offline')),
            'not_started' => LegacyApiEnvelope::fail(1004, LegacyLang::t('seckill/not_started')),
            default       => LegacyApiEnvelope::fail(1005, LegacyLang::t('seckill/ended')),
        };
    }

    /**
     * v10 `mac_seckill` 表行（install.sql 14 列，原列序）。
     *
     * @param array<string, mixed> $r
     *
     * @return array{seckill_id: int, seckill_name: string, seckill_target_type: string, seckill_target_id: int, seckill_target_long: string, seckill_origin_points: int, seckill_price_points: int, seckill_total: int, seckill_sold: int, seckill_per_user: int, seckill_start_time: int, seckill_end_time: int, seckill_status: int, seckill_time: int}
     */
    private static function seckillRow(array $r): array
    {
        return [
            'seckill_id'            => (int) $r['id'],
            'seckill_name'          => (string) $r['name'],
            'seckill_target_type'   => (string) $r['target_type'],
            'seckill_target_id'     => (int) $r['target_id'],
            'seckill_target_long'   => (string) $r['target_long'],
            'seckill_origin_points' => (int) $r['origin_points'],
            'seckill_price_points'  => (int) $r['price_points'],
            'seckill_total'         => (int) $r['total'],
            'seckill_sold'          => (int) $r['sold'],
            'seckill_per_user'      => (int) $r['per_user'],
            'seckill_start_time'    => LegacyContentRows::unixTs($r['start_at']),
            'seckill_end_time'      => LegacyContentRows::unixTs($r['end_at']),
            'seckill_status'        => (int) $r['status'],
            'seckill_time'          => LegacyContentRows::unixTs($r['created_at']),
        ];
    }
}
