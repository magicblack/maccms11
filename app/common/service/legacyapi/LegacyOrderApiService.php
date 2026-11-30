<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\exception\CouponPricingException;
use app\common\service\trade\OrderService;
use app\common\service\trade\YuanAmount;
use app\common\util\LegacyApiEnvelope;
use app\Request;
use think\Response;

/**
 * v10 `api.php/order/<action>` 兼容层（阶段 19L「v10 旧入口兼容」计划批次七 G3，19l6）：
 * v10 源码 `application/api/controller/Order.php` 四个动作 `create`/`get_list`/
 * `get_detail`/`check_status`（充值订单）。构造函数先过 `PublicApi::check_config()` 网关
 * （由 {@see AbstractLegacyApiService::handle()} 完成）；四个动作各自 `_checkLogin()`
 * （未登录 `1401 未登录，请先登录`）。金额下限 / 优惠券折扣与核销 / 订单号生成与撞号重试
 * 全部复用 {@see OrderService::createOrderRecord()}（与原生 `trade/orders` 共用
 * `placeOrder()`，唯一区别是兼容入口**不调支付网关**，v10 `create` 只建单）。
 *
 * **`create` 与 v10 同序**：登录 `1401` -> POST（`1001 参数错误`）-> CSRF
 * （{@see LegacyCsrfGuard}，`1001`）-> 限流（`1020`，会员桶 + IP 桶各 20 次/60 秒）->
 * 校验（`1001 参数错误: <文案>`）-> 最低充值额 `1002` -> 优惠券 -> 落库。成功 `info` 为
 * `order_code`/`order_price`/`order_points`/`order_time`。v10 没有任何去重（同一会员重复
 * 提交就是多张待支付订单），本层同样不去重，也不该去重：每次提交是一次独立的下单意图。
 * **`get_list`** `info` 是 v10 `listData()` 整个返回值（含嵌套 `code`/`msg`）：
 * `{code:1,msg:'数据列表',page,pagecount,limit,total,list}`，行 = `mac_order` 10 列 + `user_name`。
 * **`get_detail`** `info` = `mac_order` 10 列，`order_id` 优先于 `order_code`；不存在或不是
 * 本人的 `1002 获取失败`（不区分）。**`check_status`** 是**纯读库**（v10 不向网关查询），
 * `info` 为 `order_code`/`order_price`/`order_points`/`order_status`/`order_status_text`/
 * `order_pay_type`/`order_pay_time`/`order_time`，本层同样纯读库，没有主动查询能力需要补。
 *
 * **偏离表**（接 Cash 段 D71-D77）：
 *
 * - **D78**（已改回 v10，无偏离）：`price` 允许带小数（`10.5`）。`payment_order.price` 一直是 `decimal(12,2)`，
 *   原先「整元」只是应用层校验（支付驱动 / 回调金额比对都用整数元）；现在支付驱动、回调金额解析与比对全线改成
 *   按「分」处理（{@see \app\common\service\trade\YuanAmount}），原生入口共用。
 * - **D79**（已改回 v10，任务包 PS）：订单号 `PAY` + `mac_get_uniqid_code()`（14 位 `YmdHis` + 6 位随机数），
 *   见 {@see \app\common\service\trade\OrderCodeGenerator}，原生入口共用；撞号重试。`order_code` 长度 23，
 *   在 v10 校验的 `max:30` 以内。
 * - **D80**（已改回 v10，无偏离；折扣券口径见 D99）：优惠券按 v10 三步走——下单时按 `coupon_user_id`
 *   （领取记录 id）服务端定价，**券只减应付现金，到账积分仍按原价计**（`order_points = intval(scale * 原价)`），
 *   订单落库后**预占**券（`coupon_user.order_code` 绑定本订单，状态仍是未使用），支付成功回调才核销；预占超过
 *   半小时未支付可被别的订单释放（并作废那张未支付订单）。不可用原因的 v10 数字码 / 文案原样输出
 *   （`1010` 不属于当前用户 / 已使用、`1011` 已被其他订单占用、`1003/1004/1005` 下架 / 未开始 / 已过期、`1012`
 *   未达满减门槛、`1013` 场景不匹配、`1014` 适用目标不匹配、`1015` 全额抵扣券不能创建零元订单），逻辑在
 *   {@see \app\common\service\coupon\CouponService::priceRechargeOrder()}，原生 `trade/orders` 共用
 *   （原生入口的行为随之改变：到账积分按原价、券下单时预占而非核销）。
 * - **D81**（类 1：列不同）：`order_pay_type` 未支付输出 `''`、已支付输出 v11 `pay_type`（v11 建单即写驱动名，
 *   v10 支付后才写）；`order_pay_time` 取 `paid_at`（无则 `0`），`order_time` 取 `created_at`，`order_price` 两位
 *   小数字符串，`order_points` int。
 * - **D82**（类 2：安全，防泄露）：`order_remarks` 只在内容是 v11 写入的快照（带 `biz=coupon|member_upgrade`）时
 *   原样下发，与 v10 一致；其它内容一律输出空串，防止网关回调原始报文等敏感数据经这一列外泄。
 * - **D83**（类 1：v10 该分支同样不可达，同 D61）与 **D84**（无偏离，`ceil()` 的 float 经 `json_encode` 输出成整数，
 *   与 int 逐字节相同，同 D76）。
 * - **D85**（类 1：计数后端）：v10 `apiRateLimit('order_create', uid, 20, 60)` 用 Redis 计数，v11 用
 *   {@see LegacyApiRateLimiter}（Valkey 固定窗口）；阈值 / 窗口 / 会员桶 + IP 桶与 v10 一致，v10 本来就有这
 *   条限流，不是新增；Valkey 不可用时 fail-closed（v10 回退缓存计数）。
 * - **D99**（已改回 v10 输出口径，任务包 PS）：v10 折扣券 `coupon_value` 是「抵扣百分比 0-100」，抵扣 = 原价 * value / 100；
 *   v11 后台把折扣券的 `value` 定义为 0~1 的支付比例（0.9 = 付 9 折，后台校验器限定 0<value<1），后台与下单计价
 *   仍用 v11 口径（v10 折扣券数据不在迁移工具范围内，迁移后站长在后台重建）。旧入口输出（`coupon/get_list` 的
 *   `coupon_value`、本类 `order_remarks` 券快照里的 `coupon_value`）统一换算成 v10 口径：`(1 - value) * 100`，
 *   见 {@see LegacyCouponApiService::legacyValue()}（0.90 -> `10.00`）。
 */
final class LegacyOrderApiService extends AbstractLegacyApiService
{
    private const RATE_DOMAIN = 'order_create';

    private const RATE_MAX = 20;

    private const RATE_WINDOW = 60;

    /** v10 `application/api/validate/Order.php` 规则（保持定义顺序）。 */
    private const RULES = [
        'order_id'       => 'number|between:1,9223372036854775807',
        'order_code'     => 'max:30',
        'page'           => 'number|between:1,9223372036854775807',
        'limit'          => 'number|between:1,100',
        'status'         => 'number|in:0,1',
        'price'          => 'float|egt:0',
        'coupon_user_id' => 'number|egt:0',
    ];

    private const MESSAGES = [
        'order_code.max' => 'legacy/order_code_format_err',
    ];

    public function __construct(
        LegacyApiSupport $support,
        private readonly OrderService $orderService,
        private readonly LegacyApiRateLimiter $rateLimiter,
    ) {
        parent::__construct($support);
    }

    protected function dispatch(string $action, Request $request): ?Response
    {
        return match ($action) {
            'index'        => self::emptyIndex(),
            'create'       => $this->create($request),
            'get_list'     => $this->getList($request),
            'get_detail'   => $this->getDetail($request),
            'check_status' => $this->checkStatus($request),
            default        => null,
        };
    }

    private function create(Request $request): Response
    {
        $userId = $this->requireLogin($request);
        if (!is_int($userId)) {
            return $userId;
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

        $params = self::params($request);
        if (($invalid = self::validate(self::RULES, ['price', 'coupon_user_id'], $params, self::MESSAGES)) !== null) {
            return $invalid;
        }

        $price = isset($params['price']) && is_scalar($params['price']) ? (float) $params['price'] : 0.0;

        $min = $this->orderService->minAmount();
        if (YuanAmount::toCents($min) > 0 && YuanAmount::toCents($price) < YuanAmount::toCents($min)) {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t('index/min_pay', $min));
        }

        $couponUserId = self::intParam($params, 'coupon_user_id', 0);

        try {
            $order = $this->orderService->createOrderRecord($userId, $price, $couponUserId);
        } catch (CouponPricingException $e) {
            return LegacyApiEnvelope::fail($e->v10Code(), $e->getMessage());
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::ValidationFailed => LegacyApiEnvelope::fail(1002, LegacyLang::t('index/min_pay', $min)),
                default                     => LegacyApiEnvelope::fail(1002, LegacyLang::t('save_err')),
            };
        }

        return LegacyApiEnvelope::ok([
            'order_code'   => $order['code'],
            'order_price'  => $order['price'],
            'order_points' => $order['points'],
            'order_time'   => LegacyContentRows::unixTs($order['created_at']),
        ], LegacyLang::t('legacy/order_create_ok'));
    }

    private function getList(Request $request): Response
    {
        $userId = $this->requireLogin($request);
        if (!is_int($userId)) {
            return $userId;
        }

        $params = self::params($request);
        if (($invalid = self::validate(self::RULES, ['page', 'limit', 'status'], $params, self::MESSAGES)) !== null) {
            return $invalid;
        }

        $page   = max(1, self::intParam($params, 'page', 1));
        $limit  = max(1, min(100, self::intParam($params, 'limit', 20)));
        $status = isset($params['status']) && $params['status'] !== '' ? self::intParam($params, 'status', 0) : null;

        $result = $this->orderService->legacyListOwn($userId, $status, $page, $limit);

        return LegacyApiEnvelope::ok([
            'code'      => 1,
            'msg'       => LegacyLang::t('data_list'),
            'page'      => $page,
            'pagecount' => (int) ceil($result['total'] / $limit),
            'limit'     => $limit,
            'total'     => $result['total'],
            'list'      => array_map(static fn (array $row): array => self::orderRow($row) + ['user_name' => (string) $row['user_name']], $result['rows']),
        ], LegacyLang::t('obtain_ok'));
    }

    private function getDetail(Request $request): Response
    {
        $userId = $this->requireLogin($request);
        if (!is_int($userId)) {
            return $userId;
        }

        $params = self::params($request);
        if (($invalid = self::validate(self::RULES, ['order_id', 'order_code'], $params, self::MESSAGES)) !== null) {
            return $invalid;
        }

        $id   = null;
        $code = null;
        if (!empty($params['order_id'])) {
            $id = self::intParam($params, 'order_id', 0);
        } elseif (!empty($params['order_code'])) {
            $code = htmlspecialchars(urldecode(self::strParam($params, 'order_code')));
        } else {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('legacy/param_order_id_or_code_required'));
        }

        $row = $this->orderService->legacyFindOwn($userId, $id, $code);
        if ($row === null) {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t('obtain_err'));
        }

        return LegacyApiEnvelope::ok(self::orderRow($row), LegacyLang::t('obtain_ok'));
    }

    private function checkStatus(Request $request): Response
    {
        $userId = $this->requireLogin($request);
        if (!is_int($userId)) {
            return $userId;
        }

        $params = self::params($request);
        if (($invalid = self::validate(self::RULES, ['order_code'], $params, self::MESSAGES)) !== null) {
            return $invalid;
        }

        $code = htmlspecialchars(urldecode(self::strParam($params, 'order_code')));
        if (empty($code)) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('legacy/param_order_code_required'));
        }

        $row = $this->orderService->legacyFindOwn($userId, null, $code);
        if ($row === null) {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t('obtain_err'));
        }

        $order = self::orderRow($row);

        return LegacyApiEnvelope::ok([
            'order_code'        => $order['order_code'],
            'order_price'       => $order['order_price'],
            'order_points'      => $order['order_points'],
            'order_status'      => $order['order_status'],
            'order_status_text' => $order['order_status'] === 1 ? LegacyLang::t('paid') : LegacyLang::t('not_paid'),
            'order_pay_type'    => $order['order_pay_type'],
            'order_pay_time'    => $order['order_pay_time'],
            'order_time'        => $order['order_time'],
        ], LegacyLang::t('obtain_ok'));
    }

    /**
     * v10 `mac_order` 表行（install.sql 10 列，原列序）。`order_remarks` 见 {@see self::remarks()}（D82）。
     *
     * @param array<string, mixed> $r
     *
     * @return array{order_id: int, user_id: int, order_status: int, order_code: string, order_price: string, order_time: int, order_points: int, order_pay_type: string, order_pay_time: int, order_remarks: string}
     */
    private static function orderRow(array $r): array
    {
        $status = (int) $r['status'];

        return [
            'order_id'       => (int) $r['id'],
            'user_id'        => (int) $r['user_id'],
            'order_status'   => $status,
            'order_code'     => (string) $r['code'],
            'order_price'    => number_format((float) $r['price'], 2, '.', ''),
            'order_time'     => LegacyContentRows::unixTs($r['created_at'] ?? null),
            'order_points'   => (int) $r['points'],
            'order_pay_type' => $status === 1 ? (string) $r['pay_type'] : '',
            'order_pay_time' => LegacyContentRows::unixTs($r['paid_at'] ?? null),
            'order_remarks'  => self::remarks($r['remarks'] ?? null),
        ];
    }

    /**
     * v10 `order_remarks` 存优惠券快照 JSON（无券订单为空串）。v11 `remarks` 列**只**写下单快照（优惠券快照
     * `biz=coupon` / 会员升级快照 `biz=member_upgrade`），网关回调原始报文另存回调流水、不进这一列；但为防将来
     * 有人往这一列写别的东西被原样下发，只下发**带 `biz` 键的快照**，其余一律输出空串（D82）。
     */
    private static function remarks(mixed $raw): string
    {
        if (!is_string($raw) || $raw === '') {
            return '';
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !in_array($decoded['biz'] ?? null, ['coupon', 'member_upgrade'], true)) {
            return '';
        }

        // D99：折扣券快照里的 `coupon_value` 换成 v10 口径（抵扣百分比），与 `coupon/get_list` 一致。
        if (($decoded['coupon_type'] ?? null) === 'discount' && isset($decoded['coupon_value'])) {
            $decoded['coupon_value'] = LegacyCouponApiService::legacyValue('discount', (string) $decoded['coupon_value']);

            return (string) json_encode($decoded, JSON_UNESCAPED_UNICODE);
        }

        return $raw;
    }

    private function requireLogin(Request $request): int|Response
    {
        $userId = $this->support->currentUserId($request);

        return $userId > 0 ? $userId : LegacyApiEnvelope::fail(1401, LegacyLang::t('api/please_login_first'));
    }
}
