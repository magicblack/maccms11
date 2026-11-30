<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\service\ConfigService;
use app\common\service\trade\CardService;
use app\common\service\trade\ContentUnlockService;
use app\common\service\trade\GroupUpgradeService;
use app\common\service\trade\OrderService;
use app\common\service\trade\PayChannelCatalog;
use app\common\service\trade\PaymentDriverRegistry;
use app\common\util\ClientIp;
use app\common\util\LegacyApiEnvelope;
use app\Request;
use think\Response;

/**
 * v10 `api.php/payment/<action>` 兼容层（阶段 19L「v10 旧入口兼容」计划批次七 G3，19l6，最后一个控制器）：
 * v10 源码 `application/api/controller/Payment.php` 八个动作 `get_config`/`gopay`/`notify`/`use_card`/
 * `buy_popedom`/`upgrade`/`get_groups`/`get_cards`。**`notify` 是唯一一个跳过 `PublicApi::check_config()`
 * 网关（status/charge/auth）的动作，也不要求登录**（v10 构造函数 `action !== 'notify'` 才 `check_config()`），
 * 因此本类覆盖 {@see self::handle()}：`notify` 直达，不经 {@see LegacyApiSupport::gate()}。其余 7 个动作先过网关。
 * `get_config`/`get_groups` 不要求登录；`gopay`/`use_card`/`buy_popedom`/`upgrade`/`get_cards` 各自
 * `_checkLogin()`（未登录 `1401 未登录，请先登录`）。
 *
 * 业务全部复用 v11 既有 Service：`OrderService::handleNotify()`（验签 / 金额 / 幂等入账 / 会员升级，与
 * `trade/pay/notify/:driver` 同一份）、`OrderService::startPayment()`（为已有订单发起支付）、
 * `CardService::redeem()`、`ContentUnlockService::unlock()`、`GroupUpgradeService::upgrade()`。
 *
 * **`gopay` 与 v10 同序**：登录 `1401` -> CSRF（`1001 参数错误`）-> 校验（`1001 参数错误: <文案>`）->
 * 三字段非空 -> 通道已配齐（`1002 该支付方式未开启或不存在`）-> 本人订单（`1003 订单不存在`）-> 未支付
 * （已支付 `1004 该订单已支付完成`）-> 发起。微信返回 `payment_data={type:qrcode,code_url,total_fee,out_trade_no}`，
 * 其它通道返回 `{type:html,html:"<script>location.href=..."}`（v10 Epay/Codepay 等的 `return_only` 形态）。
 *
 * **通道与订单绑定**（「用户自选支付通道照 v10」）：`gopay` 通道判定与原生 `trade/orders` 的 `payment` 共用
 * {@see PayChannelCatalog::isOpenForPayment()}；发起支付前订单 `pay_type` 改成所选通道，`notify` 只接受该通道驱动验签
 * 通过的回调（`OrderService::processNotify()`，回调换驱动一律按验签失败）。v10 `order_pay_type` 支付成功时才写，
 * v11 写在选通道时（类 1：v11 回调路由按驱动分派，必须先知道订单属于哪个通道才能防换驱动绕过验签），结果一致。
 *
 * **`notify` 输出全是纯文本**：`pay_type is required` / `该支付选项未开启！`（v10 语言项 `index/payment_status`）/
 * 成功时驱动 `ackBody()`（各网关约定，与 v10 各驱动 `echo` 的成功字样一致）/ 失败时各通道 v10 的失败字样
 * （支付宝 / 码支付 / 易支付 / 幻兮 `fail`，微信 `FAIL` XML，JeePay `sign verify failed` / `order not found` /
 * `amount mismatch` / `fail`）。**v10 `pay_type` 取值与 v11 驱动名逐个核对**：v10 类名 = `ucfirst(pay_type)`，
 * 配置键 = `pay_type` 原样小写，六个通道 `alipay`/`weixin`/`codepay`/`epay`/`jeepay`/`zhapay` 与 v11
 * `PaymentDriverRegistry` 常量一一对应；大小写不同（`Alipay`）、未知取值在 v10 都因「配置里没有这个键 ->
 * 通道未配齐」输出 `payment_status`，**不是** `payment_not`。`payment_not`（`未找到支付选项！`）只在「通道已配齐
 * 但类不存在」时输出，v11 六个通道都有驱动，该分支不可达，故不实现。
 *
 * **偏离表**（接 Order 段 D78-D85；本段从 D86 起。**作者口径：只有 (1) v11 架构强制 (2) 安全 (3) v10 明显 bug
 * 三类偏离**）：
 *
 * - **D86**（类 1：配置布局）：v10 `isPayChannelReady()` 读 `pay.<渠道>.appid/account/appkey` 等嵌套键，v11 `config.pay`
 *   是扁平键（`epay_app_id` 等），判定逻辑由 {@see PayChannelCatalog} 按 v11 键落地；支付宝在 v11 分 `openapi` /
 *   `mapi` 两种模式，必填项按模式取（`mapi` 与 v10 完全一致）。
 * - **D87**（类 1：卡密存储）：v10 `card_pwd` 明文，v11 核销只比对 sha256 散列； 起另存 AES-256-GCM 密文，
 *   `get_cards` 的 `card_pwd` 解密回显（没有密文的旧卡为空串）。v10 校验 `card_no max:16` 原样保留；`card_pwd` 上限由 v10 的 8 放宽到 64（：v11 生成的口令
 *   21-29 位，照抄 8 位上限会让 v11 新卡经兼容入口无法核销；只对超过 8 位的输入与 v10 不同）。
 * - **D88**（已改回 v10，作者 2026-10-08 裁定，）：`card_config` 读 `pay.card_url`（v10 `pay.card.url`，
 *   `v10:migrate` 的 `legacy_config` 步骤迁入），非空即 `enabled=1`。v10 判 `!empty()`；`pay.card_url` 是 `url` 类型，
 *   `'0'` 存不进去，所以判 `!== ''` 结果相同。
 * - **D89**（类 1：网关出站形态）：v11 驱动只返回 `pay_url`。微信 `code_url` = 驱动返回值；其它通道 v10 返回的
 *   HTML 表单 / 跳转脚本，本层用 `<script>location.href="<pay_url>";</script>` 表达（与 v10 Epay 系 `return_only` 一致）。
 * - **D90**（类 1：回调原文来源）：v10 `input()` 合并 GET+POST，v11 驱动验签吃原始报文。本层取 `php://input`；为空取
 *   POST 表单；再为空（网关用 GET 回调）取查询串；三种来源都剔除 `pay_type` 参数（回调 URL 自带，不在签名范围内）。
 * - **D91**（已改回 v10，作者 2026-10-08 裁定）：`notify` 验签 / 业务状态 / 金额校验复用 v11 驱动。v10 部分驱动没有这些校验
 *   （如 Epay / Codepay / Zhapay 不校验 `trade_status`，微信 / 支付宝的金额比对也不完整），v11 驱动更严格。这是阶段
 *   19B 起既有的支付安全硬化（防伪造回调入账），不为兼容入口另写一套宽松验签；正常网关回调（签名合法、交易成功、
 *   金额相符）v11 与 v10 结果一致，只有伪造 / 不完整的回调被拒。另 v11 `notify` 可按来源 IP 限频（`pay_notify` 域，
 *   `config.pay.notify_rate_max`，**任务包 PS 起出厂默认 0 = 不限，同 v10**），超限输出通道失败字样（网关会重试）。
 * - **D92**（已改回 v10，作者 2026-10-08 裁定）：`use_card` 经 v11 `CardService::redeem()`，可选按会员限频（防在线枚举卡密，
 *   `config.pay.card_redeem_rate_max`，**任务包 PS 起出厂默认 0 = 不限，同 v10**），超限输出 `1020`。
 * - **D93**（已改回 v10，作者 2026-10-08 裁定）：`upgrade` 对「要价为 0」的会员组，v10 直接零积分授予（v10 现金下单路径
 *   `upgrade_order_create()` 有 `$point < 1` 的拒绝，积分路径漏了）。按 v10 结果保持（v11 `GroupUpgradeService::upgrade()`
 *   已改为不拒绝 0 价，原生 `trade/groups/upgrade` 同步）；风险：站长漏填某档价格即等于免费开通。作者 2026-10-08
 *   裁定照 v10，不补 `< 1` 拒绝。
 * - **D94**（已改回 v10，无偏离）：v10 `buy_popedom` 没有会员组积分豁免判断（豁免只决定页面是否弹购买框），
 *   `ContentUnlockService::unlock()` 原有的豁免短路已删除，原生 `trade/content/unlock` 同步：豁免组直调接口照样扣分。
 * - **D95**（无偏离，照 v10 结果）：v10 购买要价为 0 的内容时 `setDec(0)` 受影响行数为 0 而返回
 *   `1005 积分不足，请充值后再试`——本层照抄该结果（不是修复，也不是偏离，是保持 v10 结果）；设计文档 §18.3 同此口径。
 * - **D96**（拆成两句）：① 类 1（无状态 / 无 Cookie）：v10 `buy_popedom` 成功后刷新 `group_id`/`group_name` Cookie；v11 无 PHP session /
 *   会员组 Cookie（每次请求从库解析），同理 `upgrade` 不写 Cookie。② **`buy` 风控埋点已改回 v10**：此前这里写的
 *   「风控埋点表在 v11 由行为日志中间件统一记」不成立——中间件写的是另一张抽样表 `access_log`，不是 `user_access_log`；
 *   现在购买成功（积分购买与下载额度兑换，事务已提交且非幂等重放）后经 `UserAccessLogWriter` 异步缓冲写 `user_access_log`
 *   的 `buy` 事件（`mid` 为 v10 数值，1 视频、2 文章、12 漫画），原生 `trade/content/unlock` 同步。v10 的 10 分钟节流与总开关
 *   待 #38。
 * - **D97**（**已照 v10，**：`sid`/`nid` 现在传给 `ContentUnlockService` 并入记录，按集计价站点每集各买各的，
 *   坐标不指向真实集返回 `1001`；以下为作废的历史说明）：v10 购买记录写 `mac_ulog`（`ulog_id`），v11 是 `content_unlock`；`buy_popedom` 成功回显的
 *   `ulog_id` 取 `content_unlock.id`。v10 按 `sid`/`nid`（集）粒度记购买（按集计价时每集各买各的），v11 解锁粒度是
 *   「视频 + 维度」，`sid`/`nid` 只做校验不参与记录：按集计价的站点迁移后，买一次等于整部解锁，积分收入会变少。
 *   本批不改代码，见设计文档 §18.3 / §18.4。
 * - **D98**（类 1：升级到期字段）：v10 写 `user_end_time`（时间戳），v11 写 `vip_end_at`（datetime）并在会员组映射表登记；
 *   同一个「顺延 N 天」结果。
 */
final class LegacyPaymentApiService extends AbstractLegacyApiService
{
    /** v10 `application/api/validate/Payment.php` 规则（保持定义顺序）。 */
    private const RULES = [
        'order_code' => 'require|max:30',
        'order_id'   => 'require|number|between:1,9223372036854775807',
        'payment'    => 'require|max:30',
        'card_no'    => 'require|max:16',
        // ：v10 口令 8 位故 `max:8`；v11 生成的口令 21-29 位（熵 ≥ 96 位，见 `CardService::PWD_CHARSETS`），
        // 照抄 8 会让 v11 新卡在形状校验就被拒。上限对齐原生 `TradeRedeemCardValidate` 的 `password max:64`。
        'card_pwd' => 'require|max:64',
        'mid'      => 'require|number|in:1,2',
        'id'       => 'require|number|between:1,9223372036854775807',
        'type'     => 'require|number|in:1,4,5',
        'sid'      => 'number|between:0,9223372036854775807',
        'nid'      => 'number|between:0,9223372036854775807',
        'group_id' => 'require|number|between:3,9223372036854775807',
        'long'     => 'require|in:day,week,month,year',
        'page'     => 'number|between:1,9223372036854775807',
        'limit'    => 'number|between:1,100',
    ];

    private const MESSAGES = [
        'order_code.require' => 'legacy/pay_order_code_require',
        'order_id.require'   => 'legacy/pay_order_id_require',
        'payment.require'    => 'legacy/pay_payment_require',
        'card_no.require'    => 'legacy/pay_card_no_require',
        'card_pwd.require'   => 'legacy/pay_card_pwd_require',
        'mid.require'        => 'legacy/pay_mid_require',
        'mid.in'             => 'legacy/pay_mid_in',
        'id.require'         => 'legacy/pay_id_require',
        'type.require'       => 'legacy/pay_type_require',
        'type.in'            => 'legacy/pay_type_in',
        'group_id.require'   => 'legacy/pay_group_id_require',
        'group_id.between'   => 'legacy/pay_group_id_egt',
        'long.require'       => 'legacy/pay_long_require',
        'long.in'            => 'legacy/pay_long_in',
    ];

    public function __construct(
        LegacyApiSupport $support,
        private readonly ConfigService $configService,
        private readonly PayChannelCatalog $catalog,
        private readonly OrderService $orderService,
        private readonly CardService $cardService,
        private readonly ContentUnlockService $contentUnlockService,
        private readonly GroupUpgradeService $groupUpgradeService,
    ) {
        parent::__construct($support);
    }

    /**
     * `notify` 直达（v10 构造函数不对它做网关检查），其余动作走父类的网关 + 分派。
     */
    public function handle(string $action, Request $request): Response
    {
        if ($action === 'notify') {
            return $this->notify($request);
        }

        return parent::handle($action, $request);
    }

    protected function dispatch(string $action, Request $request): ?Response
    {
        return match ($action) {
            'index'       => self::emptyIndex(),
            'get_config'  => $this->getConfig($request),
            'gopay'       => $this->gopay($request),
            'use_card'    => $this->useCard($request),
            'buy_popedom' => $this->buyPopedom($request),
            'upgrade'     => $this->upgrade($request),
            'get_groups'  => $this->getGroups(),
            'get_cards'   => $this->getCards($request),
            default       => null,
        };
    }

    private function getConfig(Request $request): Response
    {
        $cfg     = $this->configService->get('pay');
        $user    = $this->support->currentUser($request);
        $cardUrl = (string) ($cfg['card_url'] ?? '');

        return LegacyApiEnvelope::ok([
            'min'         => (float) $cfg['min'],
            'scale'       => (int) $cfg['scale'],
            'methods'     => $this->catalog->methods($cfg),
            'card_config' => ['enabled' => $cardUrl !== '' ? 1 : 0, 'card_url' => $cardUrl],
            'is_login'    => $user !== null ? 1 : 0,
            'user_points' => $user !== null ? (int) $user->points : 0,
        ], LegacyLang::t('obtain_ok'));
    }

    private function gopay(Request $request): Response
    {
        $user = $this->requireUser($request);
        if (!$user instanceof User) {
            return $user;
        }

        if (($csrfErr = LegacyCsrfGuard::check($request)) !== null) {
            return $csrfErr;
        }

        $params = self::params($request);
        if (($invalid = self::validate(self::RULES, ['order_code', 'order_id', 'payment'], $params, self::MESSAGES)) !== null) {
            return $invalid;
        }

        $orderCode = htmlspecialchars(urldecode(self::strParam($params, 'order_code')));
        $orderId   = self::intParam($params, 'order_id', 0);
        $payment   = strtolower(htmlspecialchars(urldecode(self::strParam($params, 'payment'))));

        if (empty($orderCode) || empty($orderId) || empty($payment)) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('api/param_order_fields'));
        }

        $cfg = $this->configService->get('pay');
        // v10 `gopay`：只看该通道 `appid` 是否为空（`empty($pay_config[$payment]['appid'])`）；
        // 「必填项是否配齐」是 `notify()` 的判定（`isReady()`），不是这里的。
        if (!$this->catalog->isOpenForPayment($payment, $cfg)) {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t('api/payment/payment_disabled'));
        }

        $order = $this->orderService->findOwnByIdAndCode((int) $user->id, $orderId, $orderCode);
        if ($order === null) {
            return LegacyApiEnvelope::fail(1003, LegacyLang::t('api/payment/order_not_found'));
        }
        if ((int) $order['status'] === 1) {
            return LegacyApiEnvelope::fail(1004, LegacyLang::t('api/payment/order_paid'));
        }

        $payType = self::strParam($params, 'paytype', '');

        try {
            $payment_res = $this->orderService->startPayment($order, $payment, ClientIp::resolve($request), $payType === '' ? null : $payType);
        } catch (ApiException $e) {
            return $payment === PaymentDriverRegistry::WEIXIN
                ? LegacyApiEnvelope::fail(1006, LegacyLang::t('api/payment/weixin_qr_fail'))
                : LegacyApiEnvelope::fail(1006, LegacyLang::t('legacy/pay_start_err'));
        }

        $price = number_format((float) $order['price'], 2, '.', '');
        $url   = $payment_res['pay_url'];

        $data = $payment === PaymentDriverRegistry::WEIXIN
            ? ['type' => 'qrcode', 'code_url' => $url, 'total_fee' => $price, 'out_trade_no' => $orderCode]
            : ['type' => 'html', 'html' => '<script>location.href="' . str_replace('"', '%22', $url) . '";</script>'];

        return LegacyApiEnvelope::ok([
            'payment'      => $payment,
            'order_code'   => $orderCode,
            'order_price'  => $price,
            'payment_data' => $data,
        ], LegacyLang::t('api/payment/pay_started_ok'));
    }

    /**
     * 不经网关、不要求登录、不要求任何凭证；输出全是纯文本。
     */
    private function notify(Request $request): Response
    {
        $params  = self::params($request);
        $payType = isset($params['pay_type']) && is_scalar($params['pay_type']) ? (string) $params['pay_type'] : '';

        if (empty($payType)) {
            return self::text('pay_type is required');
        }

        $cfg = $this->configService->get('pay');
        if (!PaymentDriverRegistry::isImplemented($payType) || !$this->catalog->isReady($payType, $cfg)) {
            return self::text(LegacyLang::t('index/payment_status'));
        }

        try {
            $result = $this->orderService->handleNotify($payType, $this->rawNotifyBody($request), ClientIp::resolve($request));
        } catch (ApiException $e) {
            return self::text(self::failureBody($payType, $e));
        }

        return self::text($result['ack']);
    }

    private function useCard(Request $request): Response
    {
        $userId = $this->requireLogin($request);
        if (!is_int($userId)) {
            return $userId;
        }

        $params = self::params($request);
        if (($invalid = self::validate(self::RULES, ['card_no', 'card_pwd'], $params, self::MESSAGES)) !== null) {
            return $invalid;
        }

        $cardNo  = htmlspecialchars(urldecode(self::strParam($params, 'card_no')));
        $cardPwd = htmlspecialchars(urldecode(self::strParam($params, 'card_pwd')));

        if (empty($cardNo) || empty($cardPwd)) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        try {
            $result = $this->cardService->redeem($userId, $cardNo, $cardPwd);
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::CardInvalid, ErrorCode::CardAlreadyUsed => LegacyApiEnvelope::fail(1002, LegacyLang::t('model/card/not_found')),
                ErrorCode::TooManyRequests                         => LegacyApiEnvelope::fail(1020, LegacyLang::t('legacy/too_many_requests')),
                default                                            => LegacyApiEnvelope::fail(1004, LegacyLang::t('model/card/update_card_status_err')),
            };
        }

        return LegacyApiEnvelope::ok(null, LegacyLang::t('model/card/used_card_ok', $result['points']));
    }

    private function buyPopedom(Request $request): Response
    {
        $user = $this->requireUser($request);
        if (!$user instanceof User) {
            return $user;
        }

        $params = self::params($request);
        if (($invalid = self::validate(self::RULES, ['mid', 'id', 'type', 'sid', 'nid'], $params, self::MESSAGES)) !== null) {
            return $invalid;
        }

        $userId = (int) $user->id;
        $id     = self::intParam($params, 'id', 0);
        $type   = self::intParam($params, 'type', 0);
        $sid    = self::intParam($params, 'sid', 0);
        $nid    = self::intParam($params, 'nid', 0);

        // v10：`type=1` 查文章，其余（4 播放 / 5 下载）查视频，`mid` 只影响下载额度判断。
        [$mid, $dimension] = match ($type) {
            1       => ['art', ContentUnlockService::DIMENSION_VIEW],
            4       => ['vod', ContentUnlockService::DIMENSION_PLAY],
            default => ['vod', ContentUnlockService::DIMENSION_DOWN],
        };

        $price = $this->contentUnlockService->quotePrice($mid, $dimension, $id);
        if ($price === null) {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t('obtain_err'));
        }

        // ：按集/页/话计价时 `sid`/`nid` 必须指向真实存在的集/页/话（v10 会写一条无效坐标记录并扣分，
        // 属非法输入下的收紧）；整片/整篇计价时被忽略。
        if (!$this->contentUnlockService->coordinatesExist($mid, $dimension, $id, $sid, $nid)) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        $owned = LegacyApiEnvelope::ok(null, LegacyLang::t('api/payment/already_owned'));
        if ($this->contentUnlockService->isUnlocked($userId, $mid, $dimension, $id, $sid, $nid)) {
            return $owned;
        }

        $viaQuota = false;
        if ($mid === 'vod' && $dimension === ContentUnlockService::DIMENSION_DOWN && self::intParam($params, 'mid', 0) === 1 && $price > 0) {
            $viaQuota = $this->contentUnlockService->hasDownQuota($userId);
        }

        if (!$viaQuota && $price > (int) $user->points) {
            return LegacyApiEnvelope::raw([
                'code' => 1005,
                'msg'  => LegacyLang::t('api/payment/points_need_remain', $price, (int) $user->points),
                'info' => ['need_points' => $price, 'current_points' => (int) $user->points],
            ]);
        }

        try {
            $result = $this->contentUnlockService->unlock($userId, $mid, $dimension, $id, $sid, $nid, ClientIp::resolve($request), (string) $user->name);
        } catch (ApiException $e) {
            // 要价为 0（`validation_failed`）与并发下积分被抢光（`points_insufficient_balance`）都对应 v10 的
            // 条件扣分受影响 0 行。
            return match ($e->code()) {
                ErrorCode::ValidationFailed, ErrorCode::PointsInsufficientBalance => LegacyApiEnvelope::fail(1005, $viaQuota ? LegacyLang::t('mall/download_quota_not_enough') : LegacyLang::t('api/payment/points_insufficient')),
                default                                                           => LegacyApiEnvelope::fail(1006, LegacyLang::t('api/payment/operation_retry')),
            };
        }

        if ($result['already']) {
            return $owned;
        }
        if ($viaQuota) {
            return LegacyApiEnvelope::ok(null, LegacyLang::t('mall/download_quota_used'));
        }

        $ulogId = $this->contentUnlockService->unlockRecordId($userId, $mid, $dimension, $id, $sid, $nid);

        return LegacyApiEnvelope::raw(['code' => 1, 'msg' => LegacyLang::t('save_ok'), 'ulog_id' => $ulogId, 'info' => ['ulog_id' => $ulogId]]);
    }

    /**
     * 前台旧地址 `index.php/user/ajax_buy_popedom`：扣费与
     * `api.php/payment/buy_popedom` 同一个 `ContentUnlockService::unlock()`，参数与错误码照 index 版——`mid` 认 1/2/12（12 漫画），
     * `type` 1 文章、4 播放、5 下载；未登录 1001、非 POST 1002、参数错 2001、积分或额度不足 2002、其它失败 2003。
     * 偏离：内容不存在回 `{1002}`（v10 多包一层数组，缺陷）；按集/页/话计价时坐标不存在回 2001（同 #10 收紧）；要价为 0 回「已购」，
     * 不写记录（v10 扣 0 分写一条）。
     */
    public function indexBuyPopedom(?User $user, Request $request): Response
    {
        if ($user === null) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('api/please_login_first'));
        }
        if (!$request->isPost()) {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t('param_err'));
        }
        if (($csrfErr = LegacyCsrfGuard::check($request)) !== null) {
            return $csrfErr;
        }

        $params  = self::params($request);
        $midRaw  = self::strParam($params, 'mid');
        $typeRaw = self::strParam($params, 'type');
        $id      = self::intParam($params, 'id', 0);
        if (!in_array($midRaw, ['1', '2', '12'], true) || !in_array($typeRaw, ['1', '4', '5'], true) || $id < 1) {
            return LegacyApiEnvelope::fail(2001, LegacyLang::t('param_err'));
        }
        $sid = max(0, self::intParam($params, 'sid', 0));
        $nid = max(0, self::intParam($params, 'nid', 0));

        // v10：`mid=12` 漫画；否则 `type=1` 文章，4/5 影片播放/下载。
        if ($midRaw === '12') {
            [$mid, $dimension] = ['manga', ContentUnlockService::DIMENSION_VIEW];
        } elseif ($typeRaw === '1') {
            [$mid, $dimension] = ['art', ContentUnlockService::DIMENSION_VIEW];
        } else {
            [$mid, $dimension] = ['vod', $typeRaw === '4' ? ContentUnlockService::DIMENSION_PLAY : ContentUnlockService::DIMENSION_DOWN];
        }

        $price = $this->contentUnlockService->quotePrice($mid, $dimension, $id);
        if ($price === null) {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t('obtain_err'));
        }
        if (!$this->contentUnlockService->coordinatesExist($mid, $dimension, $id, $sid, $nid)) {
            return LegacyApiEnvelope::fail(2001, LegacyLang::t('param_err'));
        }

        $userId = (int) $user->id;
        $owned  = LegacyApiEnvelope::ok(null, LegacyLang::t('index/buy_popedom1'));
        if ($price <= 0 || $this->contentUnlockService->isUnlocked($userId, $mid, $dimension, $id, $sid, $nid)) {
            return $owned;
        }

        $viaQuota     = $mid === 'vod' && $dimension === ContentUnlockService::DIMENSION_DOWN && $this->contentUnlockService->hasDownQuota($userId);
        $notEnoughMsg = LegacyLang::t('index/buy_popedom3', $price, (int) $user->points);
        if (!$viaQuota && $price > (int) $user->points) {
            return LegacyApiEnvelope::fail(2002, $notEnoughMsg);
        }

        try {
            $result = $this->contentUnlockService->unlock($userId, $mid, $dimension, $id, $sid, $nid, ClientIp::resolve($request), (string) $user->name);
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::ValidationFailed, ErrorCode::PointsInsufficientBalance => LegacyApiEnvelope::fail(2002, $viaQuota ? LegacyLang::t('mall/download_quota_not_enough') : $notEnoughMsg),
                default                                                           => LegacyApiEnvelope::fail(2003, LegacyLang::t('index/buy_popedom2')),
            };
        }

        if ($result['already']) {
            return $owned;
        }
        if ($viaQuota) {
            return LegacyApiEnvelope::ok(null, LegacyLang::t('mall/download_quota_used'));
        }

        $ulogId = $this->contentUnlockService->unlockRecordId($userId, $mid, $dimension, $id, $sid, $nid);

        return LegacyApiEnvelope::raw(['code' => 1, 'msg' => LegacyLang::t('save_ok'), 'ulog_id' => $ulogId, 'info' => ['ulog_id' => $ulogId]]);
    }

    private function upgrade(Request $request): Response
    {
        $user = $this->requireUser($request);
        if (!$user instanceof User) {
            return $user;
        }

        $params = self::params($request);
        if (($invalid = self::validate(self::RULES, ['group_id', 'long'], $params, self::MESSAGES)) !== null) {
            return $invalid;
        }

        $groupId  = self::intParam($params, 'group_id', 0);
        $duration = self::strParam($params, 'long', '');

        $status = $this->groupUpgradeService->groupStatus($groupId);
        if ($status === null) {
            return LegacyApiEnvelope::fail(1003, LegacyLang::t('model/user/group_not_found'));
        }
        if ($status === 0) {
            return LegacyApiEnvelope::fail(1004, LegacyLang::t('model/user/group_is_close'));
        }

        try {
            // v10 `User::upgrade()` 没有幂等键：每次请求都是一次独立的购买（重复提交会再扣一次、再顺延一次）。
            $this->groupUpgradeService->upgrade((int) $user->id, $groupId, $duration, 'legacy_upgrade:' . bin2hex(random_bytes(12)));
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::PointsInsufficientBalance => LegacyApiEnvelope::fail(1005, LegacyLang::t('model/user/potins_not_enough')),
                ErrorCode::GroupUpgradeInvalid       => LegacyApiEnvelope::fail(1003, LegacyLang::t('model/user/group_not_found')),
                default                              => LegacyApiEnvelope::fail(1009, LegacyLang::t('model/user/update_group_err')),
            };
        }

        return LegacyApiEnvelope::ok(null, LegacyLang::t('model/user/update_group_ok'));
    }

    private function getGroups(): Response
    {
        $result = array_map(static fn (array $g): array => [
            'group_id'           => $g['id'],
            'group_name'         => $g['name'],
            'group_status'       => $g['status'],
            'group_points_day'   => $g['points_day'],
            'group_points_week'  => $g['points_week'],
            'group_points_month' => $g['points_month'],
            'group_points_year'  => $g['points_year'],
        ], $this->groupUpgradeService->legacyPurchasableGroups());

        return LegacyApiEnvelope::ok($result, LegacyLang::t('obtain_ok'));
    }

    private function getCards(Request $request): Response
    {
        $user = $this->requireUser($request);
        if (!$user instanceof User) {
            return $user;
        }

        $params = self::params($request);
        if (($invalid = self::validate(self::RULES, ['page', 'limit'], $params, self::MESSAGES)) !== null) {
            return $invalid;
        }

        $page  = max(1, self::intParam($params, 'page', 1));
        $limit = max(1, min(100, self::intParam($params, 'limit', 20)));

        $result = $this->cardService->legacyListOwn((int) $user->id, $page, $limit);

        $owner = [
            'user_id'        => (int) $user->id,
            'user_name'      => (string) $user->name,
            'user_nick_name' => (string) $user->nick_name,
            'user_email'     => (string) $user->email,
            'user_phone'     => (string) $user->phone,
            'user_points'    => (int) $user->points,
            'user_portrait'  => (string) $user->portrait,
        ];

        $list = array_map(static fn (array $r): array => [
            'card_id'          => (int) $r['id'],
            'card_no'          => (string) $r['no'],
            'card_pwd'         => (string) $r['password'],
            'card_money'       => (int) round((float) $r['money']),
            'card_points'      => (int) $r['points'],
            'card_use_status'  => (int) $r['use_status'],
            'card_sale_status' => (int) $r['sale_status'],
            'user_id'          => (int) $r['user_id'],
            'card_add_time'    => LegacyContentRows::unixTs($r['created_at'] ?? null),
            'card_use_time'    => LegacyContentRows::unixTs($r['used_at'] ?? null),
            'user'             => $owner,
        ], $result['rows']);

        return LegacyApiEnvelope::ok([
            'code'      => 1,
            'msg'       => LegacyLang::t('data_list'),
            'page'      => $page,
            'pagecount' => (int) ceil($result['total'] / $limit),
            'limit'     => $limit,
            'total'     => $result['total'],
            'list'      => $list,
        ], LegacyLang::t('obtain_ok'));
    }

    /**
     * 网关回调的原始报文（D90）。
     */
    private function rawNotifyBody(Request $request): string
    {
        $raw = $request->getInput();
        if ($raw !== '') {
            return $raw;
        }

        $post = (array) $request->post();
        unset($post['pay_type']);
        if ($post !== []) {
            return http_build_query($post);
        }

        $get = (array) $request->get();
        unset($get['pay_type']);

        return http_build_query($get);
    }

    /**
     * v10 各通道验签 / 处理失败时 `echo` 的字样（D91）。
     */
    private static function failureBody(string $payType, ApiException $e): string
    {
        return match ($payType) {
            PaymentDriverRegistry::WEIXIN => '<xml><return_code><![CDATA[FAIL]]></return_code><return_msg><![CDATA[签名失败]]></return_msg></xml>',
            PaymentDriverRegistry::JEEPAY => match ($e->code()) {
                ErrorCode::PaySignInvalid    => 'sign verify failed',
                ErrorCode::NotFound          => 'order not found',
                ErrorCode::PayAmountMismatch => 'amount mismatch',
                default                      => 'fail',
            },
            // v10 `Zhapay.php::notify()`：验签失败 `fail`，`Order::notify()` 失败（订单不存在、金额不符等）`fail2`。
            PaymentDriverRegistry::ZHAPAY => $e->code() === ErrorCode::PaySignInvalid ? 'fail' : 'fail2',
            default                       => 'fail',
        };
    }

    private static function text(string $body): Response
    {
        return Response::create($body, 'html');
    }

    private function requireUser(Request $request): User|Response
    {
        return $this->support->currentUser($request) ?? LegacyApiEnvelope::fail(1401, LegacyLang::t('api/please_login_first'));
    }

    private function requireLogin(Request $request): int|Response
    {
        $userId = $this->support->currentUserId($request);

        return $userId > 0 ? $userId : LegacyApiEnvelope::fail(1401, LegacyLang::t('api/please_login_first'));
    }
}
