<?php

declare(strict_types=1);

namespace app\common\service\trade;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\exception\CouponPricingException;
use app\common\plugin\HookDispatcher;
use app\common\plugin\PluginRegistry;
use app\common\service\ConfigService;
use app\common\service\coupon\CouponService;
use app\common\service\http\SafeHttpClient;
use app\common\service\points\PointsBizTypeRegistry;
use app\common\service\points\PointsLedgerService;
use app\common\service\social\SocialRateLimiter;
use think\db\exception\DuplicateException;
use think\facade\Db;

/**
 * 储值订单（阶段 11「会员变现」计划任务包 11C）。控制器
 * `app\api\controller\Trade` 只做入参校验与出参，创建订单、处理支付
 * 回调的全部业务规则都在本类。
 *
 * **回调四件套**（v11 取舍 5，任务包硬要求；独立审核追加第 2 项后由
 * 三件套扩为四件套）：
 * 1. **验签**：签名校验在具体驱动（`PaymentDriverInterface::verifyNotify()`）
 *    完成，只信任验签通过后从报文里解析出的 `order_code`/`amount`，
 *    不信任 URL 上的任何参数（路由里唯一的 URL 参数是 `:driver`，用来
 *    选驱动，不参与任何金额/订单判定）。
 * 2. **业务状态校验**：验签只证明报文来自网关、未被篡改，不代表交易
 *    成功——同样在驱动 `verifyNotify()` 内完成（Alipay 校验 `trade_status`
 *    ∈ {`TRADE_SUCCESS`, `TRADE_FINISHED`}；Weixin 校验 `return_code`/
 *    `result_code` 同时为 `SUCCESS`），非成功值按验签失败同等处理，
 *    抛 `pay_trade_not_success`，不返回给本类、不入账、不改订单状态。
 * 3. **金额校验**：验签通过后独立比对 `amount` 与订单 `price`——即便签名
 *    合法，金额对不上也拒绝入账（防止网关侧串单/重放到不匹配的订单）。
 * 4. **幂等**：条件更新 `WHERE code=? AND status=0`，受影响 0 行视为
 *    「已处理过」，直接返回成功、不重复入账；`PointsLedgerService::record()`
 *    自身的幂等键（`recharge:<code>`）是第二层保险——即使将来这里的条件
 *    更新逻辑被改坏，积分入账仍然只会生效一次。
 *
 * 订单号见 `OrderCodeGenerator`；驱动见 `PaymentDriverRegistry`。
 */
final class OrderService
{
    private const MAX_CODE_RETRY = 5;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly SafeHttpClient $http,
        private readonly PointsLedgerService $pointsLedgerService,
        private readonly SocialRateLimiter $rateLimiter,
        private readonly CouponService $couponService,
        private readonly PaymentCallbackLogger $callbackLogger,
        private readonly HookDispatcher $hookDispatcher,
        private readonly GroupUpgradeService $groupUpgradeService,
        private readonly PayChannelCatalog $payChannelCatalog,
    ) {
    }

    /**
     * v10 `api.php/user/upgrade_order_create` 兼容用途新增（阶段 19L
     * 「v10 旧入口兼容」计划批次四返工，`app\common\service\user\
     * LegacyUserService::upgradeOrderCreate()` 调用）：创建一笔现金支付
     * 订单，`remarks` 记快照（`biz=member_upgrade` + `group_id`/
     * `duration`），只写同一张 `payment_order` 表，建单不检查或调用
     * 支付驱动；之后由 `gopay` 选通道发起支付，复用同一条
     * webhook 路由（`processNotify()`）——真正的会员组升级动作延后到
     * 支付成功回调才生效（见 {@see self::applyMemberUpgradeIfNeeded()}），
     * 不在下单这一步发生，逐字节对齐 v10 `Order::notify()` 的两段式流程
     * （下单只落一行待支付订单，`upgradeByPaidOrder()` 只在回调里跑）。
     *
     * 定价用 {@see GroupUpgradeService::quotePrice()}（与
     * `ajax_upgrade_data`/`upgrade()` 共用同一份权威定价规则），`price`
     * 与 `createOrder()` 相反方向推导——`createOrder()` 是"金额定，积分
     * 按 scale 算"，这里是"积分定（会员组标价），金额按 scale 反推"。
     *
     * 应付金额照 v10 `upgrade_order_create()`：`round($point / $scale, 2)`，保留两位小数（金额已支持带小数，
     * 见 {@see YuanAmount}；阶段 19L 批次七起不再四舍五入到整数元）。
     *
     * `$couponUserId`：与储值订单同一套
     * 「券只减现金、权益按原价、预占后支付成功才核销」——`price` 记券后现金，`points` 仍记原价积分（升级授予按
     * 原价）；建单事务内定价并预占券（{@see CouponService::priceUpgradeOrder()}/`reserveForOrder()`），支付
     * 成功回调沿用 {@see CouponService::writeOffFromOrder()} 核销，未支付超时后预占可被释放。
     *
     * @return array<string, mixed>
     *
     * @throws ApiException group_upgrade_invalid / internal_error
     * @throws CouponPricingException 用券失败（携带 v10 数字码与原因）
     */
    public function createUpgradeOrder(int $userId, int $groupId, string $duration, int $couponUserId = 0): array
    {
        $quote  = $this->groupUpgradeService->quotePrice($groupId, $duration);
        $points = $quote['points'];
        if ($points < 1) {
            // v10 `group_id<3`/`points_free` 组不允许走现金下单升级——免费组没有
            // "应付金额"，`upgrade_order_create` 本就只服务付费档位。
            throw new ApiException(ErrorCode::GroupUpgradeInvalid);
        }

        $cfg = $this->configService->get('pay');

        $scale = max(1, (int) $cfg['scale']);
        $price = YuanAmount::normalize(round($points / $scale, 2));

        [$code, $id, $price] = $this->insertUpgradeOrderRow($userId, $price, $points, $groupId, $duration, $couponUserId, $scale);

        return [
            'id'     => $id,
            'code'   => $code,
            'price'  => $price,
            'points' => $points,
            'status' => 0,
        ];
    }

    /**
     * 落库升级订单；用券时定价、落库、预占券在同一个事务里（同 {@see self::insertOrderRow()}），撞号整体重试。
     *
     * @return array{0: string, 1: int, 2: int|float} 订单号/订单 id/最终应付金额
     *
     * @throws ApiException internal_error
     * @throws CouponPricingException
     */
    private function insertUpgradeOrderRow(int $userId, int|float $price, int $points, int $groupId, string $duration, int $couponUserId, int $scale): array
    {
        $now = date('Y-m-d H:i:s');

        for ($attempt = 0; $attempt < self::MAX_CODE_RETRY; $attempt++) {
            $candidate = OrderCodeGenerator::generate(OrderCodeGenerator::PREFIX_UPGRADE);
            try {
                return Db::transaction(function () use ($userId, $price, $points, $groupId, $duration, $couponUserId, $scale, $candidate, $now): array {
                    $remarks = ['biz' => 'member_upgrade', 'group_id' => $groupId, 'duration' => $duration];
                    $pay     = $price;

                    if ($couponUserId > 0) {
                        $priced = $this->couponService->priceUpgradeOrder($userId, $couponUserId, $groupId, $duration, $points);
                        $pay    = YuanAmount::normalize(round($priced['final_points'] / $scale, 2));
                        if ((float) $pay <= 0) {
                            throw new CouponPricingException(1015, '全额抵扣券不能创建零元订单', 'zero');
                        }
                        $remarks += $priced['snapshot'] + [
                            'original_price'  => number_format((float) $price, 2, '.', ''),
                            'coupon_discount' => number_format((float) $price - (float) $pay, 2, '.', ''),
                            'pay_price'       => number_format((float) $pay, 2, '.', ''),
                        ];
                    }

                    $id = (int) Db::name('payment_order')->insertGetId([
                        'user_id'    => $userId,
                        'status'     => 0,
                        'code'       => $candidate,
                        'price'      => $pay,
                        'points'     => $points,
                        'pay_type'   => '',
                        'remarks'    => json_encode($remarks, JSON_UNESCAPED_UNICODE),
                        'created_at' => $now,
                    ]);

                    if ($couponUserId > 0) {
                        $this->couponService->reserveForOrder($couponUserId, $userId, $id, $candidate);
                    }

                    return [$candidate, $id, $pay];
                });
            } catch (DuplicateException) {
                continue;
            }
        }

        throw new ApiException(ErrorCode::InternalError);
    }

    /**
     * `POST /api/trade/orders`：创建一笔储值订单并返回网关支付地址。
     *
     * `$couponId`（阶段 11 任务包 11D「优惠券 + 秒杀」新增，可选）：使用
     * 当前会员已领取的一张优惠券抵扣本次充值金额——**不是另起一套订单
     * 逻辑**，折后金额与核销全部在下面 `insertOrderRow()` 同一个数据库
     * 事务内完成（见 `CouponService::priceRechargeOrder()`/`reserveForOrder()`），
     * 失败（券不适用/已用过）时订单本身也不会创建。`config.pay.min` 校验用的是
     * 折前金额（用户实际填写的充值档位）；**折扣只减应付现金，到账积分仍按折前原价
     * 计**（v10 口径），券在下单时只是预占，支付成功回调才核销。
     *
     * `$payType`（阶段 19「支付驱动对齐 v10」计划任务包 19B 验收返工新增，
     * 可选）：v10 Codepay/Epay/Zhapay/Jeepay 支持请求方指定子渠道（`paytype`）
     * ——未传时保持既有行为（取该驱动 `config.pay.*` 允许列表第一项）；
     * 传了但不在允许列表内（或驱动本身不支持子渠道，如 Alipay/Weixin）一律
     * 422 `validation_failed`，且**在这一步失败，不会创建订单行**（校验先于
     * {@see self::insertOrderRow()}，与 `config.pay.min` 校验同一位置）。
     * `$clientIp`（同一批返工新增）：`app\api\controller\Trade::createOrder()`
     * 用 `ClientIp::resolve()` 解析后传入，一路带到驱动
     * `createPayment()`（Weixin `spbill_create_ip`、Jeepay `clientIp` 使用，
     * 其余驱动协议无此字段，忽略不用）。
     *
     * `$payment`（「用户自选支付通道照 v10」新增，可选）：v10 `Payment::gopay()` 的 `payment` 参数——用户在
     * `GET /api/trade/pay-config` 列出的通道里任选一个下单。未传时回落 `config.pay.driver`（兼容现有前端）；
     * 传了则按 v10 `gopay` 判定（{@see PayChannelCatalog::isOpenForPayment()}：驱动已实现且该通道 `*_app_id`
     * 非空），不通过 422 `pay_driver_not_supported`，且在订单落库之前失败。订单 `pay_type` 记实际通道，
     * 回调按它验签（{@see self::processNotify()}）。
     *
     * @return array<string, mixed>
     *
     * @throws ApiException validation_failed / pay_driver_not_supported /
     *                       coupon_not_found / coupon_already_used / coupon_not_applicable
     */
    public function createOrder(int $userId, int|float $amountYuan, ?int $couponId = null, ?string $payType = null, string $clientIp = '', ?string $payment = null): array
    {
        try {
            $couponUserId                                      = $couponId === null ? 0 : $this->couponService->pickHoldingForRecharge($userId, $couponId);
            [$code, $id, $finalAmount, $points, $driver, $cfg] = $this->placeOrder($userId, $amountYuan, $couponUserId, $payType, $payment);
        } catch (CouponPricingException $e) {
            throw new ApiException(match ($e->reason()) {
                'not_yours' => ErrorCode::CouponNotFound,
                'used'      => ErrorCode::CouponAlreadyUsed,
                default     => ErrorCode::CouponNotApplicable,
            });
        }

        $driverImpl = PaymentDriverRegistry::make($driver, $cfg, $this->http);
        $payment    = $driverImpl->createPayment($code, $finalAmount, $this->notifyUrl($driver), $clientIp, $payType, $this->returnUrl($driver), $userId);

        return [
            'id'       => $id,
            'code'     => $code,
            'price'    => $finalAmount,
            'points'   => $points,
            'pay_type' => $driver,
            'status'   => 0,
            'pay_url'  => $payment['pay_url'],
        ];
    }

    /**
     * v10 兼容入口（`api.php/order/create`）专用：只落一行待支付订单，**不调用支付网关**
     * （v10 `Order::create` 只建单，付款由 `Payment::gopay` 另行发起）。最低充值额、驱动
     * 是否可用、优惠券折扣与核销、订单号生成与撞号重试全部是 {@see self::placeOrder()}，
     * 与 {@see self::createOrder()} 共用同一份，不另写。
     *
     * @return array{id: int, code: string, price: int|float, points: int, pay_type: string, created_at: string}
     *
     * @throws ApiException validation_failed / pay_driver_not_supported
     * @throws CouponPricingException 用券失败（携带 v10 数字码与原因）
     */
    public function createOrderRecord(int $userId, int|float $amountYuan, int $couponUserId = 0): array
    {
        [$code, $id, $finalAmount, $points, $driver] = $this->placeOrder($userId, $amountYuan, $couponUserId, null, null);

        return [
            'id'         => $id,
            'code'       => $code,
            'price'      => $finalAmount,
            'points'     => $points,
            'pay_type'   => $driver,
            'created_at' => (string) Db::name('payment_order')->where('id', $id)->value('created_at'),
        ];
    }

    /**
     * v10 兼容入口（`api.php/payment/gopay`）专用：订单 id + 订单号 + 会员三者同时匹配才算
     * 「本人的订单」（v10 `where order_id AND order_code AND user_id`）；不存在 / 不是本人 /
     * id 与订单号对不上一律 `null`。
     *
     * @return array<string, mixed>|null
     */
    public function findOwnByIdAndCode(int $userId, int $id, string $code): ?array
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name('payment_order')->where('id', $id)->where('code', $code)->where('user_id', $userId)
            ->field('id,user_id,status,code,price,points,pay_type,paid_at,created_at')->find();

        return $row;
    }

    /**
     * v10 兼容入口（`gopay`）专用：为**已有**的待支付订单选一个网关发起支付（v10 `gopay` 是
     * 「给订单选通道」，不建单）。驱动构造、子渠道校验、出站请求与回调地址全部沿用
     * {@see self::createOrder()} 同一套；通道判定与原生下单同一处（{@see PayChannelCatalog::isOpenForPayment()}）。
     *
     * 发起支付前把待支付订单的 `pay_type` 改成所选通道（`WHERE status=0`，只作展示与对账参考）；
     * 回调照 v10 按回调所属通道验签入账（{@see self::processNotify()}），入账时 `pay_type` 以实际完成支付的通道为准。
     *
     * @param array<string, mixed> $order {@see self::findOwnByIdAndCode()} 的返回值
     *
     * @return array{pay_url: string}
     *
     * @throws ApiException pay_driver_not_supported / 驱动出站失败
     */
    public function startPayment(array $order, string $driver, string $clientIp, ?string $payType): array
    {
        $cfg = $this->configService->get('pay');

        if (!$this->payChannelCatalog->isOpenForPayment($driver, $cfg)) {
            throw new ApiException(ErrorCode::PayDriverNotSupported);
        }
        if ((string) $order['pay_type'] !== $driver) {
            Db::name('payment_order')->where('id', (int) $order['id'])->where('status', 0)->update(['pay_type' => $driver]);
        }
        // v10 `gopay` 不校验 `paytype` 白名单（原生 `createOrder()` 的 `assertPayTypeAllowed()` 保持不动）。
        [$cfg, $payType] = self::legacyPayType($driver, $cfg, $payType);

        $driverImpl = PaymentDriverRegistry::make($driver, $cfg, $this->http);

        return $driverImpl->createPayment((string) $order['code'], YuanAmount::normalize($order['price']), $this->notifyUrl($driver), $clientIp, $payType, $this->returnUrl($driver), (int) ($order['user_id'] ?? 0));
    }

    /**
     * v10 `extend/pay/*::submit()` 对请求方 `paytype` 的处理，供 {@see self::startPayment()} 使用：
     * Alipay / Weixin 完全不读 `paytype`；Codepay / Zhapay 只做 `intval()`，不校验取值；
     * Epay / Jeepay 取值不在可选范围时静默退回默认（Epay 不指定子渠道，Jeepay 用 `ALI_WAP`）。
     * 驱动内部仍会用 {@see PayTypeSelector::resolve()} 解析，所以这里把「允许列表」改写成刚好放行
     * 该值的形态，而不是改驱动（驱动被原生下单共用）。
     *
     * @param array<string, mixed> $cfg
     *
     * @return array{0: array<string, mixed>, 1: string|null}
     */
    private static function legacyPayType(string $driver, array $cfg, ?string $payType): array
    {
        $configKey = self::PAY_TYPE_CONFIG_KEYS[$driver] ?? null;
        if ($configKey === null) {
            return [$cfg, null];
        }
        if ($payType === null) {
            return [$cfg, null];
        }

        if ($driver === PaymentDriverRegistry::CODEPAY || $driver === PaymentDriverRegistry::ZHAPAY) {
            $payType         = (string) intval($payType);
            $cfg[$configKey] = $payType;

            return [$cfg, $payType];
        }
        if ($driver === PaymentDriverRegistry::EPAY) {
            // 映射与「映射不到不传 type」都在驱动里。
            return [$cfg, $payType];
        }

        $normalized = $driver === PaymentDriverRegistry::JEEPAY ? strtoupper($payType) : $payType;
        if (!in_array($normalized, PayTypeSelector::allowedValues((string) $cfg[$configKey]), true)) {
            $cfg[$configKey] = '';

            return [$cfg, null];
        }

        return [$cfg, $payType];
    }

    /**
     * 最低充值额（`config.pay.min`，元）。
     */
    public function minAmount(): int|float
    {
        $min = $this->configService->get('pay')['min'];

        return YuanAmount::normalize(is_int($min) || is_float($min) || is_string($min) ? $min : 0);
    }

    /**
     * @return array{0: string, 1: int, 2: int|float, 3: int, 4: string, 5: array<string, mixed>} 订单号/订单 id/最终应付金额/对应积分/驱动/pay 配置
     *
     * @throws ApiException validation_failed / pay_driver_not_supported
     * @throws CouponPricingException
     */
    private function placeOrder(int $userId, int|float $amountYuan, int $couponUserId, ?string $payType, ?string $payment): array
    {
        $cfg = $this->configService->get('pay');

        $minRaw   = $cfg['min'];
        $minCents = is_int($minRaw) || is_float($minRaw) || is_string($minRaw) ? YuanAmount::toCents($minRaw) : 0;
        if ($minCents > 0 && YuanAmount::toCents($amountYuan) < $minCents) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if ($payment === null) {
            $driver = (string) $cfg['driver'];
            PaymentDriverRegistry::assertImplemented($driver);
        } else {
            // 用户自选通道：v10 `gopay` 的判定（驱动已实现 + 该通道 appid 非空）。
            $driver = $payment;
            if (!$this->payChannelCatalog->isOpenForPayment($driver, $cfg)) {
                throw new ApiException(ErrorCode::PayDriverNotSupported);
            }
        }
        $this->assertPayTypeAllowed($driver, $cfg, $payType);

        [$code, $id, $finalAmount, $points] = $this->insertOrderRow($userId, $amountYuan, (int) $cfg['scale'], $driver, $couponUserId);

        return [$code, $id, $finalAmount, $points, $driver, $cfg];
    }

    /**
     * v10 兼容入口（`get_list`）专用：本人订单**原始行**（附 `user_name`），id 倒序，
     * 可按 `status` 筛选。含升级订单（`biz=member_upgrade`）。
     *
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public function legacyListOwn(int $userId, ?int $status, int $page, int $limit): array
    {
        $builder = Db::name('payment_order')->where('user_id', $userId);
        if ($status !== null) {
            $builder->where('status', $status);
        }

        $total = (clone $builder)->count();
        $rows  = $builder->order('id', 'desc')->page($page, $limit)->select()->toArray();

        $userName = (string) Db::name('user')->where('id', $userId)->value('name');
        foreach ($rows as &$row) {
            $row['user_name'] = $userName;
        }
        unset($row);

        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * v10 兼容入口（`get_detail`/`check_status`）专用：按 id 或订单号取**本人**订单原始
     * 行；不存在与不是本人的一律 `null`（v10 `where user_id AND ...` 同样不区分）。
     * `remarks` 由调用方（兼容层）自行判断能否下发，本方法原样返回该列。
     *
     * @return array<string, mixed>|null
     */
    public function legacyFindOwn(int $userId, ?int $id, ?string $code): ?array
    {
        $builder = Db::name('payment_order')->where('user_id', $userId)
            ->field('id,user_id,status,code,price,points,pay_type,paid_at,created_at,remarks');
        if ($id !== null) {
            $builder->where('id', $id);
        } else {
            $builder->where('code', (string) $code);
        }

        /** @var array<string, mixed>|null $row */
        $row = $builder->find();

        return $row;
    }

    /**
     * 支持"请求方可选子渠道"的驱动 → 其 `config.pay.*` 允许列表配置键
     * （阶段 19「支付驱动对齐 v10」计划任务包 19B 验收返工）。Alipay/Weixin
     * 不在此列表内——v10 协议里它们没有 `paytype` 概念，见
     * {@see PaymentDriverInterface::createPayment()} 类文档。
     *
     * @var array<string, string>
     */
    private const PAY_TYPE_CONFIG_KEYS = [
        PaymentDriverRegistry::CODEPAY => 'codepay_pay_type',
        PaymentDriverRegistry::EPAY    => 'epay_pay_type',
        PaymentDriverRegistry::ZHAPAY  => 'zhapay_pay_type',
        PaymentDriverRegistry::JEEPAY  => 'jeepay_way_codes',
    ];

    /**
     * 请求方指定 `pay_type` 时提前校验，失败在插入订单行之前发生
     * （避免"订单已落库、驱动内部才发现子渠道非法"这种孤儿订单）。
     * 只做校验，不返回解析结果——驱动 `createPayment()` 内部会用同一个
     * {@see PayTypeSelector::resolve()} 再解析一次真正要用的值（含未传时
     * 取列表第一项的默认逻辑），是幂等的纯函数，两次调用不冲突。
     *
     * @param array<string, mixed> $cfg `ConfigService::get('pay')` 的完整返回值
     *
     * @throws ApiException validation_failed
     */
    private function assertPayTypeAllowed(string $driver, array $cfg, ?string $payType): void
    {
        if ($payType === null) {
            return;
        }

        $configKey = self::PAY_TYPE_CONFIG_KEYS[$driver] ?? null;
        if ($configKey === null) {
            // 该驱动没有子渠道选择的概念（Alipay/Weixin），请求携带
            // pay_type 视为非法参数，同控制器层未知字段一律 422 的口径。
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        // ：Epay 照 v10 映射不到就不传 type（不拒绝）；Zhapay 的空串与 `0` 照 v10 按 1 处理。
        if ($driver === PaymentDriverRegistry::EPAY
            || ($driver === PaymentDriverRegistry::ZHAPAY && ($payType === '' || $payType === '0'))) {
            return;
        }

        // Jeepay 允许列表匹配前先 strtoupper()（v10 `Jeepay.php::submit()`
        // 的既有大小写处理，见 JeepayDriver 类文档），这里同步做一次，
        // 否则合法的小写请求值会在这一步被提前误判为非法。
        $normalized = $driver === PaymentDriverRegistry::JEEPAY ? strtoupper($payType) : $payType;

        PayTypeSelector::resolve((string) $cfg[$configKey], $normalized);
    }

    /**
     * 服务端定价（券只减现金）、生成随机订单号、落库、预占优惠券——四者包在同一个数据库事务里（v10 是订单
     * 落库后另行预占，预占失败再删订单；这里事务回滚等价，且没有中间态）；撞号（极小概率，v10 格式：
     * 时间 + 6 位随机数）时整体重试，重试次数耗尽视为内部错误。
     *
     * **到账积分按券之前的原价计**（v10 `Order::create`：`order_points = intval(scale * original_price)`），
     * 应付金额 `price` 记折后现金；券此时只是「预占」（`coupon_user.order_code` 绑定本订单，状态仍是未使用），
     * 支付成功回调才核销（{@see CouponService::writeOffFromOrder()}），未支付超时（半小时）后可被别的订单释放。
     * `remarks` 存 v10 同款优惠券快照 JSON（无券订单为空）。
     *
     * @return array{0: string, 1: int, 2: int|float, 3: int} 订单号/订单 id/最终应付金额/对应积分
     *
     * @throws ApiException internal_error
     * @throws CouponPricingException
     */
    private function insertOrderRow(int $userId, int|float $amountYuan, int $scale, string $driver, int $couponUserId): array
    {
        $now = date('Y-m-d H:i:s');

        for ($attempt = 0; $attempt < self::MAX_CODE_RETRY; $attempt++) {
            $candidate = OrderCodeGenerator::generate();
            try {
                return Db::transaction(function () use ($userId, $amountYuan, $scale, $driver, $couponUserId, $candidate, $now): array {
                    $priced = $this->couponService->priceRechargeOrder($userId, (float) $amountYuan, $couponUserId, $driver);

                    $points = (int) ($scale * $priced['original']);
                    $pay    = YuanAmount::normalize($priced['pay']);

                    $id = (int) Db::name('payment_order')->insertGetId([
                        'user_id'    => $userId,
                        'status'     => 0,
                        'code'       => $candidate,
                        'price'      => $priced['pay'],
                        'points'     => $points,
                        'pay_type'   => $driver,
                        'remarks'    => $priced['snapshot'] === null ? null : json_encode($priced['snapshot'], JSON_UNESCAPED_UNICODE),
                        'created_at' => $now,
                    ]);

                    if ($couponUserId > 0) {
                        $this->couponService->reserveForOrder($couponUserId, $userId, $id, $candidate);
                    }

                    return [$candidate, $id, $pay, $points];
                });
            } catch (DuplicateException) {
                continue;
            }
        }

        throw new ApiException(ErrorCode::InternalError);
    }

    /**
     * 会员中心「我的充值订单」（阶段 19「运维支撑与合规收尾」计划任务包
     * 19U 顺手补， P2-14，
     * v10 事实：`User::orders()`）：本人分页列表，字段与 `showOrder()`
     * 单条查询同一份口径（不下发 `remarks`——下单快照/回调报文是内部
     * 排障用途，不面向会员）。
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function listOwn(int $userId, int $page, int $perPage): array
    {
        $builder = Db::name('payment_order')->where('user_id', $userId);

        $total = (clone $builder)->count();
        $rows  = $builder->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        $items = array_map(static fn (array $row): array => [
            'code'       => (string) $row['code'],
            'price'      => YuanAmount::normalize($row['price']),
            'points'     => (int) $row['points'],
            'pay_type'   => (string) $row['pay_type'],
            'status'     => (int) $row['status'],
            'paid_at'    => $row['paid_at'],
            'created_at' => $row['created_at'],
        ], $rows);

        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $perPage];
    }

    /**
     * ：v10 旧链接 `user/order_info?order_id=`（`index/controller/User.php:1276-1288`）按订单 id 加当前会员
     * 查订单，返回订单号；不属于本人或不存在返回 `null`。`payment_order.id` 即 v10 `order_id`（`OrderStep` 保留原 id）。
     */
    public function codeOwnedBy(int $userId, int $orderId): ?string
    {
        if ($orderId <= 0) {
            return null;
        }

        $code = Db::name('payment_order')->where('id', $orderId)->where('user_id', $userId)->value('code');

        return $code === null ? null : (string) $code;
    }

    /**
     * `GET /api/trade/orders/{code}`：本人充值订单查询。
     *
     * @return array<string, mixed>
     *
     * @throws ApiException not_found
     */
    public function showOrder(int $userId, string $code): array
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name('payment_order')->where('code', $code)->where('user_id', $userId)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return [
            'code'     => (string) $row['code'],
            'price'    => YuanAmount::normalize($row['price']),
            'points'   => (int) $row['points'],
            'pay_type' => (string) $row['pay_type'],
            'status'   => (int) $row['status'],
            'paid_at'  => $row['paid_at'],
        ];
    }

    /**
     * `POST /api/trade/pay/notify/{driver}`：支付网关回调。路由不挂鉴权
     * 中间件，靠限频兜底滥用（v11 取舍 5）。
     *
     * 阶段 15「API 平台」计划任务包 15E：本方法的判定逻辑与调用顺序
     * （限频 → 验签 → 查订单 → 金额校验 → 条件更新入账）**逐字节未变**，
     * 只是把"限频之后"的部分抽成 {@see self::processNotify()} 供
     * {@see self::replayNotify()} 复用；新增的回调流水记录
     * （{@see PaymentCallbackLogger}）包在 {@see self::runAndLog()} 里，
     * 记流水失败不影响本方法的返回值或异常。
     *
     * @return array{ack: string}
     *
     * @throws ApiException pay_driver_not_supported / pay_sign_invalid / pay_trade_not_success / pay_amount_mismatch / not_found
     */
    public function handleNotify(string $driver, string $rawBody, string $clientIp): array
    {
        $cfg = $this->configService->get('pay');

        $this->rateLimiter->assert('pay_notify', $clientIp, (int) $cfg['notify_rate_max'], (int) $cfg['notify_rate_window']);

        $outcome = $this->runAndLog($driver, $rawBody, $clientIp, $cfg, PaymentCallbackLogger::SOURCE_GATEWAY);

        return ['ack' => $outcome['ack']];
    }

    /**
     * `POST /admin/payment-callbacks/{id}/replay`（阶段 15「API 平台」
     * 计划任务包 15E，协调者裁定）：只允许重放到本站的幂等处理器，
     * **不向支付网关发任何请求**——`processNotify()` 内部只有
     * `PaymentDriverInterface::verifyNotify()`（纯本地 RSA/HMAC 校验）与
     * 数据库操作，`createPayment()`（唯一会出站的方法）永远不会被调用。
     *
     * **首次入账是可能的，且是有意支持的**：`payment_callback_log` 的行
     * 只可能在 `processNotify()` 已经真实跑过一次之后才存在，但"跑过一次"
     * 不代表"跑成功过"——最典型场景是站长配错网关密钥，回调全部
     * `pay_sign_invalid`、订单停在 `status=0` 且用户未到账，站长事后改对
     * 密钥再对着历史流水重放，此时验签会通过、条件更新
     * `WHERE code=? AND status=0` 会拿到 `affected=1`，产生**真实的首次
     * 入账**（用于配置修复后的补账）。真正的安全保证不是"不可能入账"，
     * 而是**条件更新的原子性保证不可能重复入账**——同一笔订单第二次、
     * 第三次重放，`status` 已经是 1，条件更新必然 `affected=0`，直接判定
     * 为幂等命中，这一层与线上真实回调完全共用同一段代码
     * （`processNotify()`）。
     *
     * **边界行为**（写入 `docs/contracts/admin-payment-callbacks.md`）：
     * - 重放一条验签失败/业务状态失败的流水：`verifyNotify()` 对同一份
     *   `raw_body` 重新计算，是确定性纯函数（除非站长同时更换了网关密钥），
     *   结果依旧失败，不做任何库状态变更；本次重放尝试本身也会被记一条
     *   新流水（`source=replay`）。
     * - 重放一条订单已是非 0 状态（当前 schema `payment_order.status`
     *   语义为 0=待支付/1=已支付/2=已取消，`OrderService` 目前只会写
     *   0/1，`2` 是迁移里预留但本阶段尚无业务路径会写入的取值）的流水：
     *   条件更新对任何非 0 状态都得 `affected=0`，天然按幂等命中处理，
     *   不入账、不改状态，`status=2` 与 `status=1` 处理结果相同。
     *
     * 本方法**不抛出** `processNotify()` 内部产生的 `ApiException`——
     * 那些是"这次重放揭示了当年确实处理失败"的**诊断结果**，不是"这次
     * 管理员请求本身有问题"，按协调者裁定统一转成 200 + 结构化结果体；
     * "请求本身无法执行"（流水 id 不存在/权限不足）由调用方
     * （管理员控制器）在调用本方法之前判定，走标准 404/403。
     *
     * @return array{verified: bool, error: string|null, state_changed: bool, idempotent_hit: bool, order_code: string|null}
     */
    public function replayNotify(string $driver, string $rawBody, string $operatorIp): array
    {
        $cfg = $this->configService->get('pay');

        try {
            $outcome = $this->runAndLog($driver, $rawBody, $operatorIp, $cfg, PaymentCallbackLogger::SOURCE_REPLAY);

            return [
                'verified'       => true,
                'error'          => null,
                'state_changed'  => !$outcome['idempotent_hit'],
                'idempotent_hit' => $outcome['idempotent_hit'],
                'order_code'     => $outcome['order_code'],
            ];
        } catch (ApiException $e) {
            [, $verifyResult] = self::classifyException($e);

            return [
                'verified'       => $verifyResult === 'passed',
                'error'          => $e->code()->value,
                'state_changed'  => false,
                'idempotent_hit' => false,
                'order_code'     => null,
            ];
        }
    }

    /**
     * `handleNotify()`/`replayNotify()` 共用的核心处理，逐字节沿用重构前
     * `handleNotify()` "限频之后"的判定逻辑：验签 → 查订单 → 金额校验 →
     * 条件更新入账。**任何一步的行为都不得改动**——这是阶段 11 计划定案
     * 的四件套之三（验签/金额/幂等），阶段 15E 不重做支付逻辑。
     *
     * @param array<string, mixed> $cfg `ConfigService::get('pay')` 的完整返回值
     *
     * @return array{ack: string, idempotent_hit: bool, order_code: string}
     *
     * @throws ApiException pay_driver_not_supported / pay_sign_invalid / pay_trade_not_success / pay_amount_mismatch / not_found
     */
    private function processNotify(string $driver, string $rawBody, array $cfg): array
    {
        PaymentDriverRegistry::assertImplemented($driver);
        $driverImpl = PaymentDriverRegistry::make($driver, $cfg, $this->http);

        // 验签：只信任验签通过后从报文里解析出的字段。
        $verified = $driverImpl->verifyNotify($rawBody);

        /** @var array<string, mixed>|null $order */
        $order = Db::name('payment_order')->where('code', $verified['order_code'])->find();
        if ($order === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        // 金额校验：独立于验签结果，即便签名合法也必须金额相符才能入账。报文不带金额字段（`amount=null`，
        // 照 v10 Zhapay 不读金额，）时不比对；带了就必须相符。
        if ($verified['amount'] !== null && YuanAmount::toCents($verified['amount']) !== YuanAmount::toCents($order['price'])) {
            throw new ApiException(ErrorCode::PayAmountMismatch);
        }

        $idempotentHit = false;

        Db::transaction(function () use ($order, $driver, &$idempotentHit): void {
            $affected = Db::name('payment_order')
                ->where('code', $order['code'])
                ->where('status', 0)
                // 照 v10：订单通道以实际完成支付、验签通过的通道为准（用户先选 A 后改选 B、最终在 A 付款，照样入账）。
                ->update(['status' => 1, 'paid_at' => date('Y-m-d H:i:s'), 'pay_type' => $driver]);

            if ($affected === 0) {
                // 已经处理过（重复回调）：幂等，直接视为成功，不重复入账。
                $idempotentHit = true;

                return;
            }

            $this->pointsLedgerService->record(
                (int) $order['user_id'],
                PointsBizTypeRegistry::RECHARGE,
                'recharge:' . $order['code'],
                (int) $order['points'],
                (string) $order['code'],
                '储值到账',
            );

            // 优惠券核销：订单预占的券在支付成功时才真正核销；任何券账目异常只记日志，绝不回滚订单（钱已到账）。
            $this->couponService->writeOffFromOrder($order);

            // 阶段 19L 批次四返工：现金升级订单（`remarks.biz=member_upgrade`）
            // 支付成功后，紧接着用刚入账的这笔积分购买同一笔升级——逐字节
            // 对齐 v10 `Order::notify()`：先无条件加积分，再判断
            // `remarks['biz']==='member_upgrade'` 时调用
            // `upgradeByPaidOrder()`。放在同一个事务内，失败会向上抛出、
            // 连同上面已经发生的状态翻转与积分入账一并回滚。
            $this->applyMemberUpgradeIfNeeded($order);
        });

        // 钩子点"订单支付成功后"（阶段 18「插件体系」计划任务包 18A）：
        // 纯通知式，插件返回值被忽略。放在事务外；幂等命中的重复回调
        // 不触发（`$idempotentHit === true` 说明本次不是首次入账，不能
        // 让插件把同一笔支付重复处理成功一次）。
        if (!$idempotentHit) {
            $this->hookDispatcher->notify(PluginRegistry::HOOK_ORDER_AFTER_PAY, [
                'order_code' => (string) $order['code'],
                'user_id'    => (int) $order['user_id'],
                'points'     => (int) $order['points'],
            ]);
        }

        return [
            'ack'            => $driverImpl->ackBody(),
            'idempotent_hit' => $idempotentHit,
            'order_code'     => (string) $order['code'],
        ];
    }

    /**
     * `createUpgradeOrder()` 下的订单支付成功后触发（阶段 19L 批次四
     * 返工）：`remarks` 不是 `member_upgrade` 快照（普通储值订单）时
     * 原样跳过，不影响既有储值流程。调用方负责保证在同一个事务内。
     *
     * @param array<string, mixed> $order `payment_order` 行（`processNotify()`
     *                                    查出的原始快照，`status` 翻转前）
     *
     * @throws ApiException group_upgrade_invalid / points_insufficient_balance
     */
    private function applyMemberUpgradeIfNeeded(array $order): void
    {
        $remarks = json_decode((string) ($order['remarks'] ?? ''), true);
        if (!is_array($remarks) || ($remarks['biz'] ?? '') !== 'member_upgrade') {
            return;
        }

        $this->groupUpgradeService->applyPaidUpgrade(
            (int) $order['user_id'],
            (int) ($remarks['group_id'] ?? 0),
            (string) ($remarks['duration'] ?? ''),
            (int) $order['points'],
            'legacy_upgrade:' . $order['code'],
        );
    }

    /**
     * 包一层回调流水记录：成功/失败都记一条，记流水本身失败绝不影响
     * `processNotify()` 的返回值或抛出的异常（`PaymentCallbackLogger::log()`
     * 内部自行吞掉异常，这里拿到的必定是"记完了"或"记失败但已吞"，两种
     * 情况都会继续 `return`/`throw` 原始结果）。
     *
     * @param array<string, mixed> $cfg
     *
     * @return array{ack: string, idempotent_hit: bool, order_code: string}
     *
     * @throws ApiException 原样透传 processNotify() 抛出的异常
     */
    private function runAndLog(string $driver, string $rawBody, string $clientIp, array $cfg, string $source): array
    {
        try {
            $outcome = $this->processNotify($driver, $rawBody, $cfg);

            $this->callbackLogger->log(
                $source,
                $driver,
                $outcome['order_code'],
                $rawBody,
                'passed',
                'accepted',
                $outcome['idempotent_hit'],
                $clientIp,
            );

            return $outcome;
        } catch (ApiException $e) {
            [$processResult, $verifyResult] = self::classifyException($e);

            $this->callbackLogger->log(
                $source,
                $driver,
                '',
                $rawBody,
                $verifyResult,
                $processResult,
                false,
                $clientIp,
            );

            throw $e;
        }
    }

    /**
     * `processNotify()` 会抛出的每种 `ApiException` 对应的
     * （`process_result`, `verify_result`）分类，供流水记录与
     * `replayNotify()` 的诊断结果复用，两处不重复维护同一份映射。
     *
     * - `pay_driver_not_supported`：`PaymentDriverRegistry::assertImplemented()`
     *   在 `verifyNotify()` 之前就拒绝，`verify_result=not_attempted`。
     * - `pay_sign_invalid`/`pay_trade_not_success`：均来自驱动
     *   `verifyNotify()` 内部（签名与业务状态两项合并在同一次调用里），
     *   `verify_result=failed`。
     * - `not_found`（订单查无）/`pay_amount_mismatch`：均发生在
     *   `verifyNotify()` 成功返回之后，`verify_result=passed`。
     *
     * @return array{0: string, 1: string} [process_result, verify_result]
     */
    private static function classifyException(ApiException $e): array
    {
        return match ($e->code()) {
            ErrorCode::PayDriverNotSupported => ['pay_driver_not_supported', 'not_attempted'],
            ErrorCode::PaySignInvalid        => ['pay_sign_invalid', 'failed'],
            ErrorCode::PayTradeNotSuccess    => ['pay_trade_not_success', 'failed'],
            ErrorCode::PayAmountMismatch     => ['pay_amount_mismatch', 'passed'],
            ErrorCode::NotFound              => ['order_not_found', 'passed'],
            default                          => [$e->code()->value, 'passed'],
        };
    }

    private function notifyUrl(string $driver): string
    {
        $siteUrl = (string) $this->configService->get('site')['url'];

        return rtrim($siteUrl, '/') . '/api/trade/pay/notify/' . $driver;
    }

    /**
     * 浏览器同步回跳地址，照 v10 各驱动：Alipay/Codepay/Epay/Zhapay 写 v10 旧回调地址
     * `index.php/payment/notify/pay_type/<驱动>`（`application/common/extend/pay/Alipay.php:20` 等），浏览器 GET 回跳由
     * `LegacyIndexPaymentNotify` 接住、验签入账，异步通知失败或延迟时这就是 v10 的入账兜底；Jeepay 照 v10 回到会员页
     * （v10 写的是 `index.php/user/bindpay`，v10 没有这个动作、回跳落到 404，取会员订单页 `/user/orders`）。
     */
    private function returnUrl(string $driver): string
    {
        $siteUrl = rtrim((string) $this->configService->get('site')['url'], '/');

        return $driver === 'jeepay' ? $siteUrl . '/user/orders' : $siteUrl . '/index.php/payment/notify/pay_type/' . $driver;
    }
}
