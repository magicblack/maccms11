<?php

declare(strict_types=1);

namespace app\common\service\user;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\exception\CouponPricingException;
use app\common\model\User;
use app\common\service\captcha\LegacyCaptchaSession;
use app\common\service\ConfigService;
use app\common\service\InviteMilestoneService;
use app\common\service\legacyapi\LegacyActionHandler;
use app\common\service\legacyapi\LegacyApiRateLimiter;
use app\common\service\legacyapi\LegacyApiSupport;
use app\common\service\legacyapi\LegacyCsrfGuard;
use app\common\service\legacyapi\LegacyLang;
use app\common\service\legacyapi\LegacyReadPopedom;
use app\common\service\notify\NotifyService;
use app\common\service\points\PointsBizTypeRegistry;
use app\common\service\points\PointsLedgerService;
use app\common\service\trade\ContentUnlockService;
use app\common\service\trade\GroupUpgradeService;
use app\common\service\trade\OrderService;
use app\common\service\UserAccessService;
use app\common\service\UserAuthService;
use app\common\service\UserFindPasswordService;
use app\common\service\UserInviteService;
use app\common\service\UserProfileService;
use app\common\service\UserRecordService;
use app\common\service\webpush\PushReadiness;
use app\common\service\webpush\PushSubscriptionService;
use app\common\util\ClientIp;
use app\common\util\LegacyApiEnvelope;
use app\common\util\MemberPageCookie;
use app\Request;
use think\facade\Db;
use think\Response;

/**
 * v10 `application/api/controller/User.php`（挂 `PublicApi` trait，30 个
 * 公开动作）兼容层（阶段 19L「v10 旧入口兼容」计划批次四，设计文档
 *  第 4.2 节）。
 *
 * **原则**：业务全部复用 v11 既有 Service（`UserAuthService`/
 * `UserProfileService`/`UserRecordService`/`UserInviteService`/
 * `points\PointsLedgerService`/`notify\NotifyService`/
 * `webpush\PushSubscriptionService`/`trade\GroupUpgradeService`），本类
 * 只做"解析 v10 请求形状 → 调用对应 Service → 拼回 v10 响应信封"，不重复
 * 实现业务逻辑；没有对应 Service 覆盖的纯读聚合（`get_orders` 等）直接
 * 查表，同批次二/三 `LegacyProvideService`/`LegacyReceiveService` 的既定
 * 风格（那两个类对六种内容类型全部是 `Db::name(...)` 直查，不是通过某个
 * 更上层的 Service）。
 *
 * **验收返工（阶段 19L 批次四，2026-09-25）**：初版曾把 `get_plog` 的
 * `filter`/数字类型码、`get_reward_list` 的字段收紧、
 * `ajax_upgrade_data`/`upgrade_order_create` 的"现金下单→回调升级"两段式
 * 流程、`UserPm::unread` 的 `deleted_by_to` 叠加、`ulog_type=1`（浏览）
 * 当成"v11 无等价物"记成偏离；验收裁定这几项核实后照 v10 补齐，本节
 * 只保留裁定后**仍然成立**的偏离。已补齐的几项见对应方法的类文档
 * （`getPlog()`/`UserInviteService::listInviteesLegacy()`/
 * `OrderService::createUpgradeOrder()`/`GroupUpgradeService::
 * applyPaidUpgrade()`/`UserRecordService::recordBrowse()`/
 * `LegacyUserPmService::unread()`）。
 *
 * **与 v10 仍然成立的偏离**（均已核实、逐项记录，详见交付说明）：
 * 1. `get_ulog`/`add_ulog`/`del_ulog` 的 `type=5`（下载）：阶段 19L3b
 *    接入 19U 交付的下载历史能力后，三者均已落到真实数据——`get_ulog`
 *    经 `UserRecordService::list()`（`READABLE_ONLY_TYPES`）读真实行，
 *    `del_ulog` 的 `all=1&type=5` 直查 `user_record` 清空。`add_ulog`
 *    对照 v10 `application/api/controller/User.php::add_ulog()`/
 *    `application/index/controller/User.php::ajax_ulog()` 核实——v10
 *    **允许**客户端显式写 `type=5`（`mid=1` 视频按 `vod_points_down`
 *    收费，未付费且无既有行才拒绝 `2001`），这与 19U 原先"下载历史只能
 *    由服务端 `Down::show()` 写入、客户端不可伪造"的设计冲突。裁定照
 *    v10（通用约束"冲突时照 v10"）：`add_ulog` 开放写 `type=5`，但把
 *    v10 那套"是否已存在 Ulog 行"的粗糙判断换成 v11 已有的权威解锁记录
 *    `trade\ContentUnlockService::isUnlocked()`——`mid=1` 且该片
 *    `points_down` 定价大于零时，未解锁直接拒绝 `2001`（照抄 v10
 *    `index/ulog_fee` 文案"收费收据需单独记录"），已解锁或本就免费才
 *    调用 `UserRecordService::recordDownload()` 落地；非 vod 内容不设
 *    门槛，同 v10。`recordDownload()` 因此不再是"服务端专用、客户端不可
 *    直达"的写入路径，该方法类文档已同步更新（见其"阶段 19L3b"一节）。
 *    验收返工两处修正（见 `vodPurchaseGate()` 类文档）：① 查不到该片
 *    时不再"不设门槛直接放行写入"，改为照抄 v10 `Vod::infoData()`
 *    查不到的返回（`1002`/`获取失败`，含被移入回收站的情形）；② 补齐
 *    `type=4`（播放）同一段收费门槛判断——v10 `ulog_type>3` 本就同时
 *    覆盖播放/下载两种 type，此前只有下载有门槛，已按同一逻辑补齐播放。
 *    `get_ulog` **不传 `type`**（聚合全部类型）时的默认列表仍然不含
 *    `type=1`（浏览）/`type=5`（下载）——见 `getUlog()` 类文档，这是
 *    既有已知小缺口，本批次不处理（不影响"显式按 `type` 查询/写入/
 *    删除"这个主要用途）。
 * 2. `ajax_upgrade_data`/`upgrade_order_create` 的现金金额精度：v10
 *    保留两位小数（角/分级别），v11 已通过 YuanAmount 保持同样精度，
 *    `OrderService::createUpgradeOrder()` 按 round(points / scale, 2)
 *    计算现金金额，不再存在早期四舍五入到整数元的偏离。
 * 3. `ajax_upgrade_data`/`upgrade_order_create` 支付成功后的会员组升级
 *    失败处理：逐字节对齐 v10 `Order::notify()`——`upgradeByPaidOrder()`
 *    失败时回滚整个事务（连同刚入账的积分与订单状态翻转）。这与 v11
 *    自己对"优惠券核销失败"的既定容错级别（`OrderService::
 *    processNotify()` 同一方法内，绝不回滚已收到的钱，只记日志）方向
 *    相反——是刻意照抄 v10 在这个分支的实际选择，不是延续 v11 自己的
 *    一贯原则，详见 `GroupUpgradeService::applyPaidUpgrade()` 类文档。
 * 4. `upgrade_order_create` 的跨请求幂等：幂等键固定为
 *    `legacy_upgrade:<order_code>`，同一笔订单的重复回调天然幂等（同
 *    `recharge:<code>` 的既有做法），但"重复提交下单请求"本身不去重
 *    （每次调用都会创建一笔新订单）——v10 同样没有对"重复点下单按钮"
 *    做去重，两边行为一致，不是本层引入的新缺口。
 * 5. `get_orders`：19U 给 `OrderService` 新增了 `listOwn()`（服务前台
 *    `/user/orders` 主题页），但它的字段/类型是按模板消费定的（金额是
 *    整数元、不含 `id`/`user_id`/`user_name`/`remarks`），与 v10
 *    `mac_order` 表字段集不同构。阶段 19L3b 评估后维持本层直查
 *    `payment_order`（同批次二/三既定风格，不新增/不改动 `listOwn()`
 *    的既有主题契约），把输出字段补齐成与 v10 `order` 表逐列对应
 *    （`order_id`/`user_id`/`user_name`/`order_status`/`order_code`/
 *    `order_price`/`order_time`/`order_points`/`order_pay_type`/
 *    `order_pay_time`/`order_remarks`），不再是初版那份精简字段集。
 * 6. `del_notify`：v11 `NotifyService` 没有"会员删除自己收到的一条通知"
 *    这个端点（只有管理员 `adminDelete()`）。本层只处理"定向通知"
 *    （`notify.user_id = 当前会员`）的删除，广播通知（`user_id=0`）无法
 *    被单个会员从自己视图里移除——这是一处需要后续任务包评估是否要补
 *    "会员隐藏某条广播通知"机制的缺口，本批次不新增这套机制。
 * 7. `login`/`register`/`login_or_register` 的限流：v10 在 API 控制器层
 *    自带一个独立的"IP 60 秒 10 次"限流（`_checkLoginRateLimit()`），与
 *    `model('User')->login()`/`register()` 内部（如果有）的限流是两套。
 *    本层不重新实现这一层 IP 级计数器，直接吃 v11
 *    `UserAuthService::login()`/`register()` 自带的限流（IP/账号/账号+IP
 *    三维度），命中时统一映射成 v10 `_checkLoginRateLimit()` 用的字面量
 *    `1020`——是"合并成一套防线"，不是"少了一层防护"。
 */
final class LegacyUserService implements LegacyActionHandler
{
    /** v10 `checkLogin()` 未通过时的统一错误码（本类内绝大多数动作共用）。 */
    private const CODE_NOT_LOGIN = 1401;

    /**
     * v10 `plog_type` 数字码 -> 文案（`application/common.php::
     * mac_get_plog_type_text()` 逐条核实照抄，阶段 19L 批次四返工）。
     * 12/13 是 v10 已有的码（`MallOrder.php`/`Seckill.php` 分别写入兑换与秒杀消耗），
     * 16 是 v11 新编（v10 `Plog::saveData()` 只接受 1..13）。
     */
    private const PLOG_TYPE_TEXT = [
        1  => 'integral_recharge',
        2  => 'registration_promotion',
        3  => 'visit_promotion',
        4  => 'one_level_distribution',
        5  => 'two_level_distribution',
        6  => 'three_level_distribution',
        7  => 'points_upgrade',
        8  => 'integral_consumption',
        9  => 'integral_withdrawal',
        10 => 'plog_sign_milestone_reward',
        11 => 'plog_task_sign_reward',
        12 => 'plog_mall_exchange',
        13 => 'plog_seckill',
        // ：v11 独有的两种收入，v10 没有对应码（v10 注册赠分不记 plog，里程碑奖励复用 8「积分消费」），
        // 从 14 起新编，不与 v10 迁来的 1-13 冲突。
        14 => 'plog_user_register',
        15 => 'plog_invite_milestone',
        // ：v11 新编的秒杀到账码 16（0 积分说明行），v10 没有这个码。
        16 => 'plog_seckill_vip',
    ];

    /**
     * v10 `get_plog` 的 `filter=income` 对应的 `plog_type` 集合。`1..6/10/11` 照抄
     * v10 两个入口共同的字面量（`application/api/controller/User.php:755`、
     * `application/index/controller/User.php:992`）；17 是 v10 的「会员到账」，v11 未使用。
     * 14/15/16 是 v11 新编的收入码，
     * v10 的 `Plog::saveData()` 只接受 1..13、写不出这些码，所以并入不影响 v10 的码。
     */
    private const PLOG_FILTER_INCOME = [1, 2, 3, 4, 5, 6, 10, 11, 14, 15, 16];

    /**
     * api.php `get_plog` 的 `filter=expense`，照抄 v10 `application/api/controller/User.php:757`
     * 的字面量 `[7, 8, 9]`。商城兑换 `12`、秒杀购买 `13` 都是 v10 已有的码，但 v10 api 入口
     * 不把它们纳入 expense，v11 旧入口同样不纳入；v11 前台页另见
     * {@see self::PLOG_FILTER_EXPENSE_INDEX}。
     */
    private const PLOG_FILTER_EXPENSE = [7, 8, 9];

    /**
     * 前台积分日志页（`index/controller/User.php::plog()`，）的 `filter=expense`：v10 index
     * 入口的字面量是 `[7,8,9,12]`（`application/index/controller/User.php:994`），v11 前台从 #1678 起
     * 额外纳入秒杀购买 `13`，属 v11 前台的展示口径，不影响旧入口。`income` 两个入口相同。
     */
    private const PLOG_FILTER_EXPENSE_INDEX = [7, 8, 9, 12, 13];

    /** v10 `Notify::listForUser()` 认的六个类型短名（`common/model/Notify.php:186`）。 */
    private const NOTIFY_V10_TYPES = ['system', 'order', 'vip', 'activity', 'reply', 'announce'];

    /**
     * v11 登记类型 → v10 `notify_type` 短名（；与迁移 `NotifyStep` 用的 `NotifyTypeRegistry::LIST_ALIASES` 互逆，
     * v10 `announce`/`system` 迁入后都落 `system.broadcast`，这里取 `announce`）。表外的值（`pm.new`、`follow.new`、迁移保留的原值）原样输出。
     */
    private const NOTIFY_V10_TYPE_OF = [
        'system.broadcast'  => 'announce',
        'system.activity'   => 'activity',
        'comment.reply'     => 'reply',
        'comment.approved'  => 'reply',
        'gbook.reply'       => 'reply',
        'user.vip_expiring' => 'vip',
        'trade.vip'         => 'vip',
        'trade.order'       => 'order',
    ];

    public function __construct(
        private readonly LegacyPublicApiGate $gate,
        private readonly LegacyUserAuthResolver $authResolver,
        private readonly UserAuthService $userAuthService,
        private readonly UserProfileService $userProfileService,
        private readonly UserRecordService $userRecordService,
        private readonly UserInviteService $userInviteService,
        private readonly UserAccessService $userAccessService,
        private readonly PointsLedgerService $pointsLedgerService,
        private readonly NotifyService $notifyService,
        private readonly PushSubscriptionService $pushSubscriptionService,
        private readonly GroupUpgradeService $groupUpgradeService,
        private readonly OrderService $orderService,
        private readonly ContentUnlockService $contentUnlockService,
        private readonly UserFindPasswordService $userFindPasswordService,
        private readonly ConfigService $configService,
        private readonly LegacyApiSupport $support,
        private readonly LegacyReadPopedom $readPopedom,
        private readonly LegacyApiRateLimiter $rateLimiter,
        private readonly LegacyCaptchaSession $captchaSession,
    ) {
    }

    /**
     * v10 前台 `index.php/user/login`（POST，`application/index/controller/User.php:308-314`）：同一个 `model('User')->login()`，
     * 但不挂 `PublicApi` 总网关（那是 `api.php` 控制器的），所以绕过 {@see LegacyPublicApiGate}。
     */
    public function indexLogin(Request $request): Response
    {
        return $this->login($request);
    }

    /**
     * v10 前台 `index.php/user/reg`（POST，`application/index/controller/User.php:498-512`，）：同一个
     * `model('User')->register()`，成功后立即按 `login_verify=0` 登录，`msg` 为「注册成功，」拼登录结果的文案；
     * 待审核（`reg_status=0`）时 v10 的登录查不到启用会员，回 `1003`「注册成功，」+ `model/user/not_found`。不挂总网关。
     */
    public function indexRegister(Request $request): Response
    {
        return $this->register($request, true);
    }

    public function handle(string $action, Request $request): Response
    {
        $gateResponse = $this->gate->check($request);
        if ($gateResponse !== null) {
            return $gateResponse;
        }

        return match ($action) {
            'index'                => Response::create('', 'html'),
            'login'                => $this->login($request),
            'register'             => $this->register($request),
            'login_or_register'    => $this->loginOrRegister($request),
            'logout'               => $this->logout($request),
            'get_info'             => $this->getInfo($request),
            'update_info'          => $this->updateInfo($request),
            'get_my_invite'        => $this->getMyInvite($request),
            'get_invite_list'      => $this->getInviteList($request),
            'get_list'             => $this->getList($request),
            'get_detail'           => $this->getDetail($request),
            'find_password'        => $this->findPassword($request),
            'push_vapid'           => $this->pushVapid($request),
            'push_subscribe'       => $this->pushSubscribe($request),
            'push_unsubscribe'     => $this->pushUnsubscribe($request),
            'get_ulog'             => $this->getUlog($request),
            'get_read_chapters'    => $this->getReadChapters($request),
            'add_ulog'             => $this->addUlog($request),
            'del_ulog'             => $this->delUlog($request),
            'get_plog'             => $this->getPlog($request),
            'del_plog'             => $this->delPlog($request),
            'get_orders'           => $this->getOrders($request),
            'get_favorites_status' => $this->getFavoritesStatus($request),
            'get_reward_list'      => $this->getRewardList($request),
            'ajax_upgrade_data'    => $this->ajaxUpgradeData($request),
            'upgrade_order_create' => $this->upgradeOrderCreate($request),
            'get_notify_list'      => $this->getNotifyList($request),
            'get_notify_unread'    => $this->getNotifyUnread($request),
            'read_notify'          => $this->readNotify($request),
            'del_notify'           => $this->delNotify($request),
            default                => LegacyApiEnvelope::fail(404, LegacyLang::t('legacy/action_not_found')),
        };
    }

    // --- 会员识别相关 ---

    /**
     * `$matchEmail`：v10 `User::login()` 登录名形如邮箱时按邮箱查；`login_or_register` 传 false，
     * 照 v10 `loginOrRegister()` 只按名称。登录成功后用实际命中的会员签 Cookie，不按名称重查。
     */
    private function login(Request $request, bool $matchEmail = true): Response
    {
        $param = (array) $request->param();
        $name  = trim((string) ($param['user_name'] ?? ''));
        $pwd   = trim((string) ($param['user_pwd'] ?? ''));

        if ($name === '' || $pwd === '') {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('legacy/user_name_pwd_empty'));
        }

        // ：`login_verify` 开启时 `verify` 按旧入口验证码会话校验（v10 `User::login()` `:678`，错回 1002）；
        // `login_or_register`（`$matchEmail=false`）的登录分支照 v10 `loginOrRegister()` 不校验图形码。
        [$captchaId, $captchaCode] = $this->legacyCaptcha($request, $param);

        try {
            $loginResult = $this->userAuthService->loginReturningUser($name, $pwd, ClientIp::resolve($request), $captchaId, $captchaCode, matchEmail: $matchEmail, checkCaptcha: $matchEmail);
            $user        = $loginResult['user'];
        } catch (ApiException $e) {
            return $this->failFromException($e, 1003, [
                ErrorCode::InvalidCredentials->value => [1003, LegacyLang::t('access_or_pass_err')],
                ErrorCode::TooManyRequests->value    => [1020, LegacyLang::t('legacy/login_rate_limited')],
                ErrorCode::CaptchaInvalid->value     => [1002, LegacyLang::t('verify_err')],
            ]);
        }

        $response = LegacyApiEnvelope::ok($this->loginInfo($user), LegacyLang::t('model/user/login_ok'));

        return $this->issueLoginCookiesWithV11PageTokens($request, $response, $user, $loginResult);
    }

    /**
     * v10 `User::register()`（`model/User.php:208-360`）：必填 1002 → 图形码 1003 → 两次密码 1004 → 用户名只含字母数字 1006 → 至少 6 位 1007 →
     * 其余委托 {@see UserAuthService::register()}（重名 1005、过滤词 1008、`reg_num` 1009、`to`+`code` 手机/邮箱验证码 9001/9002、
     * 域名 1001、手机/邮箱重复 1011/1012）。`invite_code` 查无此码静默忽略，为空时用 `uid` 指定邀请人。
     */
    private function register(Request $request, bool $indexEntry = false): Response
    {
        $param = (array) $request->param();
        $name  = trim((string) ($param['user_name'] ?? ''));
        $pwd   = trim((string) ($param['user_pwd'] ?? ''));
        $pwd2  = trim((string) ($param['user_pwd2'] ?? ''));

        if ($name === '' || $pwd === '' || $pwd2 === '') {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t('legacy/input_complete'));
        }

        if ($pwd !== $pwd2) {
            return LegacyApiEnvelope::fail(1004, LegacyLang::t('legacy/pass_not_same'));
        }

        if (preg_match('/^[a-zA-Z\d]*$/', $name) !== 1) {
            return LegacyApiEnvelope::fail(1006, LegacyLang::t('model/user/name_contain'));
        }

        // v10 `validate\User` 场景 add：`user_name` `min:6`（1007「参数错误：名称最少不能低于6个字符」）。
        if (mb_strlen($name) < 6) {
            return LegacyApiEnvelope::fail(1007, LegacyLang::t('legacy/name_min_6'));
        }

        $inviteCode = array_key_exists('invite_code', $param) && trim((string) $param['invite_code']) !== ''
            ? trim((string) $param['invite_code'])
            : null;

        [$captchaId, $captchaCode] = $this->legacyCaptcha($request, $param);

        // v10 `to`/`code`：`reg_phone_sms` 开启时是手机号，否则 `reg_email_sms` 开启时是邮箱（互斥，同 v10 `elseif`）。
        $to   = trim((string) ($param['to'] ?? ''));
        $code = trim((string) ($param['code'] ?? ''));
        /** @var array{reg_phone_sms: bool} $userConfig */
        $userConfig = $this->configService->get('user');
        $byPhone    = (bool) $userConfig['reg_phone_sms'];

        try {
            $result = $this->userAuthService->register(
                $name,
                $pwd,
                ClientIp::resolve($request),
                $inviteCode,
                $captchaId,
                $captchaCode,
                phone: $byPhone ? $to : null,
                smsCode: $byPhone ? $code : null,
                email: $byPhone ? null : $to,
                mailCode: $byPhone ? null : $code,
                inviterId: (int) ($param['uid'] ?? 0),
            );
        } catch (ApiException $e) {
            return $this->failFromException($e, 1001, [
                ErrorCode::UserRegistrationDisabled->value         => [1001, LegacyLang::t('legacy/reg_closed')],
                ErrorCode::CaptchaInvalid->value                   => [1003, LegacyLang::t('verify_err')],
                ErrorCode::WordFilterRejected->value               => [1008, LegacyLang::t('model/user/name_has_sensitive_word')],
                ErrorCode::UserNameDuplicate->value                => [1005, LegacyLang::t('legacy/name_registered')],
                ErrorCode::PasswordTooWeak->value                  => [1007, LegacyLang::t('legacy/pass_weak')],
                ErrorCode::UserRegisterIpDailyLimitExceeded->value => [1009, LegacyLang::t('legacy/reg_ip_limit')],
                ErrorCode::TooManyRequests->value                  => [1020, LegacyLang::t('legacy/reg_rate_limited')],
                ErrorCode::ValidationFailed->value                 => [9001, LegacyLang::t('param_err')],
                ErrorCode::SmsVerifyCodeInvalid->value             => [9002, LegacyLang::t('model/user/msg_not_found')],
                ErrorCode::MailVerifyCodeInvalid->value            => [9002, LegacyLang::t('model/user/msg_not_found')],
                ErrorCode::EmailHostNotAllowed->value              => [1001, LegacyLang::t('model/user/email_host_not_allowed')],
                ErrorCode::UserPhoneDuplicate->value               => [1011, LegacyLang::t('model/user/phone_haved')],
                ErrorCode::UserEmailDuplicate->value               => [1012, LegacyLang::t('model/user/email_haved')],
            ]);
        }

        if ($indexEntry) {
            return $this->indexRegisteredResponse($request, $name, $result);
        }

        return $this->registeredResponse($request, $name, $result, LegacyLang::t('index/reg_ok'));
    }

    /**
     * @param array<string, mixed> $result {@see UserAuthService::register()} 的返回
     */
    private function indexRegisteredResponse(Request $request, string $name, array $result): Response
    {
        /** @var User|null $user */
        $user = array_key_exists('pending', $result) ? null : User::where('name', $name)->where('status', 1)->find();
        if ($user === null) {
            return LegacyApiEnvelope::fail(1003, LegacyLang::t('index/reg_ok') . '，' . LegacyLang::t('model/user/not_found'));
        }

        $response = LegacyApiEnvelope::ok(null, LegacyLang::t('index/reg_ok') . '，' . LegacyLang::t('model/user/login_ok'));

        return $this->issueLoginCookiesWithV11PageTokens($request, $response, $user, $result);
    }

    /**
     * v10 `User::loginOrRegister()` 自动注册分支（`model/User.php:529-622`）：只看会员系统开关（已在调用方判过）、
     * 用户名 `^[a-zA-Z\d]{3,30}$`（1006）、过滤词（1008）、`reg_num`（1009）、密码（1010）；不看 `reg_open`、图形码、
     * 短信/邮件码，无效邀请码静默忽略。密码规则沿用 v11 `PasswordPolicy`（偏离类别 2，见计划）。
     *
     * @param array<string, mixed> $post
     */
    private function autoRegister(Request $request, array $post, string $name): Response
    {
        if (preg_match('/^[a-zA-Z\d]{3,30}$/', $name) !== 1) {
            return LegacyApiEnvelope::fail(1006, LegacyLang::t('model/user/name_alnum_3_30'));
        }

        $inviteCode = trim((string) ($post['invite_code'] ?? ''));

        try {
            $result = $this->userAuthService->register(
                $name,
                trim((string) ($post['user_pwd'] ?? '')),
                ClientIp::resolve($request),
                $inviteCode !== '' ? $inviteCode : null,
                legacyAutoRegister: true,
            );
        } catch (ApiException $e) {
            return $this->failFromException($e, 1011, [
                ErrorCode::UserRegistrationDisabled->value         => [1005, LegacyLang::t('model/user/user_feature_closed')],
                ErrorCode::WordFilterRejected->value               => [1008, LegacyLang::t('model/user/name_has_sensitive_word')],
                ErrorCode::UserNameDuplicate->value                => [1011, LegacyLang::t('legacy/reg_err_retry')],
                ErrorCode::UserRegisterIpDailyLimitExceeded->value => [1009, LegacyLang::t('model/user/reg_daily_limit_reached')],
                ErrorCode::PasswordTooWeak->value                  => [1010, LegacyLang::t('legacy/pass_weak')],
                ErrorCode::TooManyRequests->value                  => [1020, LegacyLang::t('legacy/reg_rate_limited')],
            ]);
        }

        return $this->registeredResponse($request, $name, $result, LegacyLang::t('model/user/reg_ok_logged_in'));
    }

    /**
     * @param array<string, mixed> $result {@see UserAuthService::register()} 的返回
     */
    private function registeredResponse(Request $request, string $name, array $result, string $msg): Response
    {
        if (array_key_exists('pending', $result)) {
            return LegacyApiEnvelope::ok(['pending' => true], LegacyLang::t('legacy/reg_ok_pending'));
        }

        /** @var User|null $user */
        $user = User::where('name', $name)->find();
        if ($user === null) {
            return LegacyApiEnvelope::fail(1010, LegacyLang::t('legacy/reg_err'));
        }

        $response = LegacyApiEnvelope::ok($this->loginInfo($user), $msg);

        return $this->issueLoginCookiesWithV11PageTokens($request, $response, $user, $result);
    }

    /**
     * 旧入口 `verify` 参数 → [`captcha_id`, 答案]：`captcha_id` 取自 `index.php/verify/index` 种下的会话。
     * 没带 `verify` 时两者都为 null（开关开着时由 Service 判 `captcha_invalid`）。
     *
     * @param array<string, mixed> $param
     *
     * @return array{0: string|null, 1: string|null}
     */
    private function legacyCaptcha(Request $request, array $param): array
    {
        $verify = trim((string) ($param['verify'] ?? ''));
        if ($verify === '') {
            return [null, null];
        }

        return [$this->captchaSession->captchaId($request), $verify];
    }

    /**
     * v10 一步登录或自动注册：账号已存在按登录处理，不存在按注册处理
     * （类文档「原则」已说明，v11 侧 `Auth` 拆成两个端点，这里内部依次
     * 判断，不新造第三套账号创建逻辑）。
     */
    private function loginOrRegister(Request $request): Response
    {
        // 存在性判断只读 `$request->post()`；自动注册分支直接用这份 POST 体。
        $post = (array) $request->post();
        $name = trim((string) ($post['user_name'] ?? ''));

        if ($name === '') {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('legacy/user_name_empty'));
        }

        $exists = User::where('name', $name)->find() !== null;

        if ($exists) {
            $response = $this->login($request, false);
        } elseif (!(bool) ($this->configService->get('user')['status'] ?? true)) {
            // ：自动注册分支照 v10 `loginOrRegister()`（`model/User.php:539`）先看会员系统总开关。
            return LegacyApiEnvelope::fail(1005, LegacyLang::t('model/user/user_feature_closed'));
        } else {
            $response = $this->autoRegister($request, $post, $name);
        }

        // 就地改写同一个 Response 对象的 payload（`data()` 只换 body，不动
        // 已经挂在这个对象上的 `Cookie` 实例）——不能 decode 内容后
        // `Response::create()` 一个新对象，那样会丢掉 `login()`/`register()`
        // 内部 `issueLoginCookies()` 已经写进去的 Set-Cookie。
        /** @var mixed $body */
        $body = $response->getData();
        if (!is_array($body) || ($body['code'] ?? 0) !== 1) {
            return $response;
        }

        $body['action'] = $exists ? 'login' : 'register';

        return $response->data($body);
    }

    /**
     * v10 登录 Cookie + 同一次登录已签发的 v11 Bearer 页面 Cookie（PB `login_or_register`
     * 走本入口，否则会员页能打开但 JS 调 `/api/user/portrait` 无 Authorization）。
     *
     * @param array{token?: string, expires_in?: int, pending?: bool, user?: User} $v11Auth
     */
    private function issueLoginCookiesWithV11PageTokens(Request $request, Response $response, User $user, array $v11Auth): Response
    {
        $response = $this->authResolver->issueLoginCookies($response, $user);

        if (!isset($v11Auth['token'], $v11Auth['expires_in'])) {
            return $response;
        }

        return MemberPageCookie::attachV11Tokens(
            $response,
            $request,
            (string) $v11Auth['token'],
            (int) $v11Auth['expires_in'],
        );
    }

    private function logout(Request $request): Response
    {
        // 旧入口也认 v11 页面 Cookie 与 v11 Bearer（`LegacyUserAuthResolver`，#1630），登出要把这两处的 v11 token 一并作废、
        // 清掉两枚页面 Cookie；只清 v10 Cookie 三件套的话，旧入口下一次请求仍按 v11 Cookie 认出这个会员。
        $tokens = array_unique(array_filter([MemberPageCookie::token($request), UserAuthService::bearerToken($request)]));
        foreach ($tokens as $token) {
            try {
                $this->userAuthService->logout($token);
            } catch (\Throwable $e) {
                // 同 `UserAuthPage::logout()`：作废失败不拦住登出响应，Cookie 照样清
                \think\facade\Log::warning('LegacyUserService::logout() 作废 v11 token 失败：' . $e->getMessage());
            }
        }

        $response = $this->authResolver->clearLoginCookies(LegacyApiEnvelope::ok(null, LegacyLang::t('api/logged_out')));

        return MemberPageCookie::clearScriptToken(MemberPageCookie::clear($response, $request), $request);
    }

    private function getInfo(Request $request): Response
    {
        $user = $this->authResolver->resolve($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(self::CODE_NOT_LOGIN, LegacyLang::t('task/login_required'));
        }

        return LegacyApiEnvelope::ok($this->fullUserInfo($user));
    }

    private function updateInfo(Request $request): Response
    {
        $user = $this->authResolver->resolve($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(self::CODE_NOT_LOGIN, LegacyLang::t('task/login_required'));
        }

        $param = (array) $request->param();

        $profile = [];
        foreach (['nick_name' => 'user_nick_name', 'email' => 'user_email', 'phone' => 'user_phone', 'qq' => 'user_qq'] as $v11Key => $v10Key) {
            if (!empty($param[$v10Key])) {
                $profile[$v11Key] = trim((string) $param[$v10Key]);
            }
        }
        foreach (['question' => 'user_question', 'answer' => 'user_answer'] as $v11Key => $v10Key) {
            if (array_key_exists($v10Key, $param)) {
                $profile[$v11Key] = trim((string) $param[$v10Key]);
            }
        }

        $changePassword = !empty($param['user_new_pwd']) && !empty($param['user_old_pwd']);
        if ($profile === [] && !$changePassword) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('api/no_update_needed'));
        }

        // ：v10 `update_info`（`api/User.php:550-577`）先校验旧密码、再一次 update——任何一步失败都不写。
        // 资料与改密放进同一事务：资料先写，改密失败（旧密码错/强度不足/限流）整体回滚。
        try {
            Db::transaction(function () use ($user, $profile, $changePassword, $param): void {
                if ($profile !== []) {
                    $this->userProfileService->updateProfile($user, $profile);
                }
                if ($changePassword) {
                    $this->userProfileService->changePassword($user, (string) $param['user_old_pwd'], (string) $param['user_new_pwd']);
                }
            });
        } catch (ApiException $e) {
            return $this->failFromException($e, 1001, [
                ErrorCode::OldPasswordIncorrect->value => [1012, LegacyLang::t('model/user/old_pass_err')],
                ErrorCode::PasswordTooWeak->value      => [1007, LegacyLang::t('legacy/new_pass_weak')],
                ErrorCode::TooManyRequests->value      => [1020, LegacyLang::t('legacy/rate_limited')],
            ]);
        }

        return LegacyApiEnvelope::ok(null, LegacyLang::t('update_ok'));
    }

    private function getMyInvite(Request $request): Response
    {
        $user = $this->authResolver->resolve($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(self::CODE_NOT_LOGIN, LegacyLang::t('task/login_required'));
        }

        return LegacyApiEnvelope::ok([
            'user_id'           => $user->id,
            'user_name'         => $user->name,
            'user_nick_name'    => $user->nick_name,
            'user_invite_code'  => $user->invite_code,
            'user_invite_count' => $user->invite_count,
            'user_reg_time'     => self::unixTs((string) $user->created_at),
        ]);
    }

    private function getInviteList(Request $request): Response
    {
        $user = $this->authResolver->resolve($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(self::CODE_NOT_LOGIN, LegacyLang::t('task/login_required'));
        }

        $param = (array) $request->param();
        if (!empty($param['user_id']) && (int) $param['user_id'] !== $user->id) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('legacy/user_id_mismatch'));
        }

        $page  = max(1, (int) ($param['page'] ?? 1));
        $limit = max(1, min(100, (int) ($param['limit'] ?? 20)));

        /** @var array<int, array<string, mixed>> $level1 */
        $level1 = Db::name('user')->where('pid', $user->id)
            ->field(['id', 'name', 'nick_name', 'invite_code', 'invite_count', 'created_at'])
            ->order('created_at', 'desc')->order('id', 'desc')
            ->page($page, $limit)->select()->toArray();

        $total = Db::name('user')->where('pid', $user->id)->count();

        $level1Ids      = array_map(static fn (array $row): int => (int) $row['id'], $level1);
        $level2ByParent = [];
        if ($level1Ids !== []) {
            /** @var array<int, array<string, mixed>> $level2 */
            $level2 = Db::name('user')->whereIn('pid', $level1Ids)
                ->field(['id', 'name', 'nick_name', 'invite_code', 'invite_count', 'created_at', 'pid'])
                ->order('created_at', 'desc')
                ->select()->toArray();
            foreach ($level2 as $row) {
                $level2ByParent[(int) $row['pid']][] = self::formatInviteeRow($row);
            }
        }

        $list = [];
        foreach ($level1 as $row) {
            $sub                             = $level2ByParent[(int) $row['id']] ?? [];
            $formatted                       = self::formatInviteeRow($row);
            $formatted['sub_invitees']       = $sub;
            $formatted['sub_invitees_count'] = count($sub);
            $list[]                          = $formatted;
        }

        return LegacyApiEnvelope::ok([
            'user' => [
                'user_id'           => $user->id,
                'user_name'         => $user->name,
                'user_nick_name'    => $user->nick_name,
                'user_invite_code'  => $user->invite_code,
                'user_invite_count' => $user->invite_count,
                'user_reg_time'     => self::unixTs((string) $user->created_at),
            ],
            'page'      => $page,
            'limit'     => $limit,
            'total'     => $total,
                'list'  => $list,
                'rules' => $this->inviteRewardRules($user),
            ]);
    }

    /**
     * 邀请奖励提示（`user_invite_panel` 的「邀请奖励」卡）：后台「用户 → 邀请奖励」里的
     * 注册奖励积分 + 里程碑阶梯。前端拿到 `reg_points`/`tiers` 才显示卡片，
     * 两项都为 0/空时保持隐藏（没有奖励就没什么可提示）。
     *
     * @return array{reg_points: int, reward_status: int, tiers: list<array<string, mixed>>, invite_count: int}
     */
    private function inviteRewardRules(User $user): array
    {
        /** @var array{invite_reg_points?: int|string, milestone_status?: bool, milestone_tiers?: string} $cfg */
        $cfg   = (array) $this->configService->get('invite');
        $reg   = max(0, (int) ($cfg['invite_reg_points'] ?? 0));
        $on    = (bool) ($cfg['milestone_status'] ?? false);
        $tiers = [];

        if ($on) {
            $decoded    = InviteMilestoneService::decodeTiers((string) ($cfg['milestone_tiers'] ?? '[]'));
            $groupNames = $decoded === [] ? [] : Db::name('user_group')
                ->whereIn('id', array_values(array_unique(array_map(static fn (array $t): int => (int) $t['group_id'], $decoded))))
                ->column('name', 'id');
            $inviteCount = (int) $user->invite_count;
            $rewardLevel = (int) $user->invite_reward_level;

            foreach ($decoded as $tier) {
                $tiers[] = [
                    'count'      => (int) $tier['count'],
                    'group_id'   => (int) $tier['group_id'],
                    'group_name' => (string) ($groupNames[(int) $tier['group_id']] ?? ''),
                    'long'       => (string) $tier['duration'],
                    'points'     => (int) $tier['points'],
                    // 已发放过（`invite_reward_level` 记到这一档），前端据此显示「已到账」
                    'achieved' => (int) $tier['count'] <= $rewardLevel ? 1 : 0,
                ];
            }
        }

        return [
            'reg_points'    => $reg,
            'reward_status' => $on ? 1 : 0,
            'tiers'         => $tiers,
            'invite_count'  => (int) $user->invite_count,
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function formatInviteeRow(array $row): array
    {
        return [
            'user_id'           => (int) $row['id'],
            'user_name'         => (string) $row['name'],
            'user_nick_name'    => (string) $row['nick_name'],
            'user_invite_code'  => (string) $row['invite_code'],
            'user_invite_count' => (int) $row['invite_count'],
            'user_reg_time'     => self::unixTs($row['created_at']),
        ];
    }

    /**
     * 公开会员列表（安全口径同本 v10 分支既有的 #1363 加固：只列已启用
     * 账号、只输出非敏感字段、拒绝按 PII 反查、拒绝任意 `orderby`）。
     */
    private function getList(Request $request): Response
    {
        $param = (array) $request->param();

        foreach (['id', 'phone', 'email', 'qq', 'group_id'] as $deprecated) {
            if (isset($param[$deprecated]) && $param[$deprecated] !== '') {
                return LegacyApiEnvelope::fail(1001, LegacyLang::t('legacy/param_unsupported', $deprecated));
            }
        }

        foreach (['name', 'nickname'] as $field) {
            if (isset($param[$field]) && !is_string($param[$field])) {
                return LegacyApiEnvelope::fail(1001, LegacyLang::t('legacy/param_format_err', $field));
            }
        }

        $offset = max(0, (int) ($param['offset'] ?? 0));
        $limit  = max(1, min(100, (int) ($param['limit'] ?? 20)));

        /** @var \think\db\Query $query */
        $query = Db::name('user')->where('status', 1);

        if (isset($param['time_start']) && isset($param['time_end'])) {
            $query->whereBetween('created_at', [self::fromUnixTs((int) $param['time_start']), self::fromUnixTs((int) $param['time_end'])]);
        } elseif (isset($param['time_end'])) {
            $query->where('created_at', '<=', self::fromUnixTs((int) $param['time_end']));
        } elseif (isset($param['time_start'])) {
            $query->where('created_at', '>=', self::fromUnixTs((int) $param['time_start']));
        }

        if (isset($param['nickname']) && strlen((string) $param['nickname']) > 0) {
            $query->where('nick_name', 'like', '%' . self::formatSqlString((string) $param['nickname']) . '%');
        }

        if (isset($param['name']) && strlen((string) $param['name']) > 0) {
            $query->where('name', 'like', '%' . self::formatSqlString((string) $param['name']) . '%');
        }

        $total = (clone $query)->count();
        $rows  = [];
        if ($total > 0) {
            $direction   = 'desc';
            $orderColumn = 'created_at';
            if (isset($param['orderby']) && $param['orderby'] === 'reg_time') {
                $orderColumn = 'created_at';
            }
            $rows = $query->field(['id', 'name', 'nick_name', 'created_at'])
                ->order($orderColumn, $direction)->order('id', $direction)
                ->limit($offset, $limit)->select()->toArray();
        }

        $list = array_map(static fn (array $row): array => [
            'user_id'        => (int) $row['id'],
            'user_name'      => (string) $row['name'],
            'user_nick_name' => (string) $row['nick_name'],
            'user_reg_time'  => self::unixTs($row['created_at']),
        ], $rows);

        return LegacyApiEnvelope::paginated($offset, $limit, $total, $list);
    }

    private function getDetail(Request $request): Response
    {
        $param = (array) $request->param();
        $id    = (int) ($param['id'] ?? 0);
        if ($id < 1) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('legacy/param_id'));
        }

        /** @var array<string, mixed>|null $row */
        $row = Db::name('user')->where('id', $id)->where('status', 1)
            ->field(['id', 'name', 'nick_name', 'created_at', 'portrait'])
            ->find();

        if ($row === null) {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t('legacy/user_not_found'));
        }

        return LegacyApiEnvelope::ok([
            'user_id'        => (int) $row['id'],
            'user_name'      => (string) $row['name'],
            'user_nick_name' => (string) $row['nick_name'],
            'user_reg_time'  => self::unixTs($row['created_at']),
            'user_portrait'  => LegacyUserPortrait::of((string) $row['portrait']),
        ]);
    }

    private function findPassword(Request $request): Response
    {
        $param = (array) $request->param();
        $email = trim((string) ($param['user_email'] ?? ''));
        $phone = trim((string) ($param['user_phone'] ?? ''));

        if ($email === '' && $phone === '') {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('api/findpass_need_contact'));
        }

        [$channel, $target] = $phone !== '' ? ['phone', $phone] : ['email', $email];

        try {
            $this->userFindPasswordService->sendCode($channel, $target);
        } catch (ApiException $e) {
            return $this->failFromException($e, 1001, [
                ErrorCode::NotFound->value        => [1002, LegacyLang::t('legacy/user_not_found')],
                ErrorCode::TooManyRequests->value => [1020, LegacyLang::t('legacy/too_many_requests')],
            ]);
        }

        return LegacyApiEnvelope::ok(null, LegacyLang::t('legacy/code_sent'));
    }

    // --- Web Push ---

    private function pushVapid(Request $request): Response
    {
        return LegacyApiEnvelope::ok($this->vapidPublicPayload());
    }

    /** @return array{enabled: int, vapid_public: string} */
    public function vapidPublicPayload(): array
    {
        $cfg     = $this->configService->get('webpush');
        $enabled = PushReadiness::isReady($cfg);

        return ['enabled' => $enabled ? 1 : 0, 'vapid_public' => $enabled ? (string) $cfg['vapid_public_key'] : ''];
    }

    /**
     * v10 `push_subscribe`（`api/controller/User.php:470-517`，）：总开关关 → 1003；非 POST → 1001；未登录 → 1401；CSRF；
     * 会员与 IP 各 20 次/60 秒 → 1020；字段校验/配额见 `PushSubscriptionService::legacySubscribe()`，不合规 → 1001。
     */
    private function pushSubscribe(Request $request): Response
    {
        if (!(bool) $this->configService->get('webpush')['enabled']) {
            return LegacyApiEnvelope::fail(1003, LegacyLang::t('api/push_disabled'));
        }
        if (!$request->isPost()) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        $user = $this->authResolver->resolve($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(self::CODE_NOT_LOGIN, LegacyLang::t('task/login_required'));
        }

        $csrfError = LegacyCsrfGuard::check($request);
        if ($csrfError !== null) {
            return $csrfError;
        }

        $limited = $this->rateLimiter->check($request, 'legacy_push_subscribe', $user->id, 20, 60);
        if ($limited !== null) {
            return $limited;
        }

        $param    = (array) $request->param();
        $endpoint = trim((string) ($param['endpoint'] ?? ''));
        $p256dh   = '';
        $auth     = '';
        if (isset($param['keys']) && is_array($param['keys'])) {
            $p256dh = trim((string) ($param['keys']['p256dh'] ?? ''));
            $auth   = trim((string) ($param['keys']['auth'] ?? ''));
        }
        $p256dh = $p256dh !== '' ? $p256dh : trim((string) ($param['p256dh'] ?? ''));
        $auth   = $auth   !== '' ? $auth : trim((string) ($param['auth'] ?? ''));

        $userAgent = $request->header('user-agent', '');

        try {
            $this->pushSubscriptionService->legacySubscribe($user->id, $endpoint, $p256dh, $auth, is_string($userAgent) ? $userAgent : '');
        } catch (ApiException) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        return LegacyApiEnvelope::ok(null, LegacyLang::t('save_ok'));
    }

    /** v10 `push_unsubscribe`（`api/controller/User.php:522-546`）：非 POST → 1001，其余照旧。 */
    private function pushUnsubscribe(Request $request): Response
    {
        if (!$request->isPost()) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        $user = $this->authResolver->resolve($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(self::CODE_NOT_LOGIN, LegacyLang::t('task/login_required'));
        }

        $csrfError = LegacyCsrfGuard::check($request);
        if ($csrfError !== null) {
            return $csrfError;
        }

        $endpoint = trim((string) $request->param('endpoint', ''));
        if ($endpoint === '') {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        $this->pushSubscriptionService->unsubscribe($user->id, $endpoint);

        return LegacyApiEnvelope::ok(null, LegacyLang::t('del_ok'));
    }

    // --- 观看历史 / 收藏 / 想看（user_record） ---

    private const RECORD_WRITABLE_TYPES = [2, 3, 4];

    /**
     * v10 `ulog_type=1`（浏览），阶段 19L 批次四返工新增支持——见
     * `UserRecordService::TYPE_BROWSE`/`recordBrowse()` 类文档核实结论。
     * 刻意不并入 `RECORD_WRITABLE_TYPES`（那份白名单同时驱动
     * `UserRecordService::list()`/`clear()` 的调用，会牵连原生
     * `GET/DELETE /api/user/records` 的默认聚合，见该常量类文档）。
     */
    private const RECORD_TYPE_BROWSE = 1;

    /**
     * v10 `ulog_type=5`（下载），阶段 19L3b 接入 19U 交付的
     * `UserRecordService::list()`（`READABLE_ONLY_TYPES`）只读能力——见
     * 类文档「与 v10 仍然成立的偏离」第 1 条完整核实结论。
     */
    private const RECORD_TYPE_DOWNLOAD = 5;

    /**
     * v10 `ulog_type=4`（播放），走 `RECORD_WRITABLE_TYPES` 常规写入路径
     * （`UserRecordService::upsert()`），单列出这个常量只为 `add_ulog`
     * 里的付费门槛判断（{@see vodPurchaseGate()}）与 `RECORD_TYPE_DOWNLOAD`
     * 对称引用，不改变它仍属于 `RECORD_WRITABLE_TYPES` 这一事实。
     */
    private const RECORD_TYPE_PLAY = 4;

    /** mid=1（视频），`add_ulog` type=4/5 付费播放/下载门槛判断专用。 */
    private const MID_VOD = 1;

    /** mid=2（文章/小说）。 */
    private const MID_ART = 2;

    /** mid=12（漫画）。 */
    private const MID_MANGA = 12;

    /** v10 文章阅读页传的 `sid`（`read.html` 硬编码 1），响应里原样回显。 */
    private const LEGACY_ART_READ_SID = 1;

    /**
     * v10 `api.php/user/get_ulog`：`info` 照 v10 `Ulog::listData()` 的整个返回（`code`/`msg`/`page`/`pagecount`/`limit`/
     * `total`/`list`），另保留 v11 早先输出的 `rows`。不传 `type` 即全部类型（含浏览 1 与下载 5），`mid`/`type` 非空才过滤。
     * 每行在 v10 列之外附 `user_name` 与 `data{id,name,pic,link,type}`（{@see self::ulogData()}）。
     */
    private function getUlog(Request $request): Response
    {
        $user = $this->authResolver->resolve($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(self::CODE_NOT_LOGIN, LegacyLang::t('task/login_required'));
        }

        $param = (array) $request->param();
        $page  = max(1, (int) ($param['page'] ?? 1));
        $limit = max(1, min(100, (int) ($param['limit'] ?? 20)));
        $type  = !empty($param['type']) ? (int) $param['type'] : 0;
        $mid   = !empty($param['mid']) ? (int) $param['mid'] : 0;

        $result = $this->userRecordService->legacyApiUlogRows($user, $mid, $type, $page, $limit);
        $list   = $this->ulogList($user, $result['rows']);

        return LegacyApiEnvelope::ok([
            'code'      => 1,
            'msg'       => LegacyLang::t('data_list'),
            'page'      => $page,
            'pagecount' => (int) ceil($result['total'] / $limit),
            'limit'     => $limit,
            'total'     => $result['total'],
            'list'      => $list,
            'rows'      => $list,
        ], LegacyLang::t('obtain_ok'));
    }

    /**
     * v10 `Ulog::listData()` 的行：ulog 列名 + `user_id`/`ulog_points`/`user_name`，内容仍在时附 `data`。
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array<string, mixed>>
     */
    private function ulogList(User $user, array $rows): array
    {
        $data = $this->ulogData($rows);

        $list = [];
        foreach ($rows as $row) {
            $item = self::formatUlogRow($row) + [
                'user_id'     => (int) $row['user_id'],
                'ulog_points' => (int) ($row['points'] ?? 0),
                'user_name'   => (string) $user->name,
            ];
            if (isset($data[(int) $row['id']])) {
                $item['data'] = $data[(int) $row['id']];
            }
            $list[] = $item;
        }

        return $list;
    }

    /**
     * v10 `Ulog::listData()` 给每行附的 `data`：mid 1 视频、2 文章、3 专题、8 演员、12 漫画（`common/model/Ulog.php`）。
     * 链接：视频有 sid/nid 时 type 5 取下载页、其余取播放页，否则详情页；文章 type 4 且 nid>0 取阅读页 `/art/{id}/{nid}`；
     * 漫画 type 4 且 sid/nid>0 取章节页；专题/演员 `type` 恒为空数组。内容已删除或进了回收站时不附 `data`
     * （v10 此时照样拼出一组 null 值并报 notice，属 v10 自身缺陷）。
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array<string, mixed>> 以 `user_record.id` 为键
     */
    private function ulogData(array $rows): array
    {
        $tables = [1 => 'vod', 2 => 'art', 3 => 'topic', 8 => 'actor', 12 => 'manga'];
        $ids    = [];
        foreach ($rows as $row) {
            if (isset($tables[(int) $row['mid']])) {
                $ids[(int) $row['mid']][] = (int) $row['rid'];
            }
        }

        /** @var array<int, array<int, array<string, mixed>>> $contents */
        $contents = [];
        foreach ($ids as $mid => $rids) {
            $table          = $tables[$mid];
            $fields         = in_array($table, ['vod', 'art', 'manga'], true) ? 'id,type_id,name,en,pic' : 'id,name,en,pic';
            $contents[$mid] = array_column(
                Db::name($table)->whereIn('id', array_values(array_unique($rids)))->whereNull('recycled_at')->field($fields)->select()->toArray(),
                null,
                'id',
            );
        }

        $types = $this->support->rawTypes();
        $out   = [];
        foreach ($rows as $row) {
            $mid     = (int) $row['mid'];
            $content = $contents[$mid][(int) $row['rid']] ?? null;
            if ($content === null) {
                continue;
            }
            $id     = (int) $content['id'];
            $en     = (string) $content['en'];
            $typeId = (int) ($content['type_id'] ?? 0);
            $sid    = (int) $row['sid'];
            $nid    = (int) $row['nid'];
            $kind   = (int) $row['type'];

            if ($mid === 1 && $sid > 0 && $nid > 0) {
                $link = $this->support->episodeLink($kind === 5 ? 'down' : 'play', $id, $en, $typeId, $sid, $nid);
            } elseif ($mid === 2 && $kind === 4 && $nid > 0) {
                $link = '/art/' . $id . '/' . $nid;
            } elseif ($mid === 12 && $kind === 4 && $sid > 0 && $nid > 0) {
                $link = $this->support->episodeLink('manga_chapter', $id, $en, $typeId, $sid, $nid);
            } else {
                $link = $this->support->contentLink($tables[$mid], $id, $en, $typeId);
            }

            $type = [];
            if (in_array($mid, [1, 2, 12], true)) {
                $typeRow = $types[$typeId] ?? null;
                $type    = [
                    'type_id'   => $typeId,
                    'type_name' => $typeRow !== null ? (string) $typeRow['type_name'] : '',
                    'link'      => $typeRow !== null ? $this->support->typeLink($typeRow) : '',
                ];
            }

            $out[(int) $row['id']] = [
                'id'   => $id,
                'name' => (string) $content['name'],
                'pic'  => LegacyApiSupport::imageUrl($content['pic']),
                'link' => $link,
                'type' => $type,
            ];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $row `user_record` 行（`id/mid/type/rid/sid/nid/position/duration/created_at`）
     *
     * @return array<string, mixed>
     */
    private static function formatUlogRow(array $row): array
    {
        return [
            'ulog_id'       => (int) $row['id'],
            'ulog_mid'      => (int) $row['mid'],
            'ulog_type'     => (int) $row['type'],
            'ulog_rid'      => (int) $row['rid'],
            'ulog_sid'      => (int) $row['sid'],
            'ulog_nid'      => (int) $row['nid'],
            'ulog_point'    => (int) $row['position'],
            'ulog_duration' => (int) $row['duration'],
            'ulog_time'     => self::unixTs($row['created_at']),
        ];
    }

    /**
     * v10 `api.php/user/get_read_chapters`：按作品返回已读章节与最近阅读位置
     * （`info.read_chapters`/`read_count`/`last_chapter`/`last_read_time`）。
     * 查询走 `UserRecordService::readChapters()`，本方法只包成 v10 的响应形状。
     */
    private function getReadChapters(Request $request): Response
    {
        $user = $this->authResolver->resolve($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(self::CODE_NOT_LOGIN, LegacyLang::t('task/login_required'));
        }

        $param = (array) $request->param();
        $mid   = (int) ($param['mid'] ?? 0);
        $rid   = (int) ($param['rid'] ?? 0);
        $sid   = (int) ($param['sid'] ?? 0);

        try {
            $data = $this->userRecordService->readChapters($user, ['mid' => $mid, 'rid' => $rid, 'sid' => $sid]);
        } catch (ApiException $e) {
            return $this->failFromException($e, 1001, [
                ErrorCode::ValidationFailed->value => [1001, LegacyLang::t('param_err')],
            ]);
        }

        return LegacyApiEnvelope::ok([
            'mid'            => $data['mid'],
            'rid'            => $data['rid'],
            'sid'            => $mid === self::MID_ART ? self::LEGACY_ART_READ_SID : $data['sid'],
            'read_chapters'  => $data['read_chapters'],
            'read_count'     => $data['read_count'],
            'last_chapter'   => $data['last_chapter'],
            'last_read_time' => self::unixTs($data['last_read_at']),
        ]);
    }

    private function addUlog(Request $request): Response
    {
        $user = $this->authResolver->resolve($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(self::CODE_NOT_LOGIN, LegacyLang::t('task/login_required'));
        }

        // v10 `add_ulog()`：Bearer JWT 认证天然免疫 CSRF（凭证在
        // Authorization 头，不依赖 Cookie），跳过会话型 CSRF；仅 Cookie
        // 会话认证时才校验，见 `LegacyUserAuthResolver::viaBearerJwt()`。
        if (!$this->authResolver->viaBearerJwt($request)) {
            $csrfError = LegacyCsrfGuard::check($request);
            if ($csrfError !== null) {
                return $csrfError;
            }
        }

        return $this->saveUlog($user, (array) $request->post(), $request);
    }

    /**
     * 前台旧地址 `index.php/user/ajax_ulog` 的 `ac=set`：必须 POST，
     * 过 {@see LegacyCsrfGuard}（页面 Cookie 登录态），参数 `id` 即 `rid`，其后与 `add_ulog` 同一实现。
     */
    public function indexAjaxUlogSet(User $user, Request $request): Response
    {
        if (!$request->isPost()) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }
        $csrfError = LegacyCsrfGuard::check($request);
        if ($csrfError !== null) {
            return $csrfError;
        }

        $param        = (array) $request->post();
        $param['rid'] = $param['id'] ?? 0;

        return $this->saveUlog($user, $param, $request);
    }

    /**
     * 前台旧地址 `index.php/user/ajax_ulog` 的列表：`mid`/`id`/`type`
     * 大于 0 才过滤，`limit` 默认 10（v11 上限 100），按时间倒序；行形状同 {@see self::getUlog()}。
     *
     * @param array<string, mixed> $param
     *
     * @return array<string, mixed>
     */
    public function indexAjaxUlogList(User $user, array $param): array
    {
        $page  = max(1, (int) ($param['page'] ?? 1));
        $limit = (int) ($param['limit'] ?? 0) < 1 ? 10 : min(100, (int) $param['limit']);

        $result = $this->userRecordService->legacyApiUlogRows(
            $user,
            max(0, (int) ($param['mid'] ?? 0)),
            max(0, (int) ($param['type'] ?? 0)),
            $page,
            $limit,
            max(0, (int) ($param['id'] ?? 0)),
        );

        return [
            'code'      => 1,
            'msg'       => LegacyLang::t('data_list'),
            'page'      => $page,
            'pagecount' => (int) ceil($result['total'] / $limit),
            'limit'     => $limit,
            'total'     => $result['total'],
            'list'      => $this->ulogList($user, $result['rows']),
        ];
    }

    /**
     * `add_ulog` 与 `index.php/user/ajax_ulog`（`ac=set`）共用的写入：鉴权与 CSRF 由调用方完成。
     *
     * @param array<string, mixed> $param
     */
    private function saveUlog(User $user, array $param, Request $request): Response
    {
        $mid  = (int) ($param['mid'] ?? 0);
        $rid  = (int) ($param['rid'] ?? 0);
        $type = (int) ($param['type'] ?? 0);
        $sid  = (int) ($param['sid'] ?? 0);
        $nid  = (int) ($param['nid'] ?? 0);

        if ($mid < 1 || $rid < 1 || $type < 1) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        if ($type === self::RECORD_TYPE_PLAY && in_array($mid, [self::MID_ART, self::MID_MANGA], true)) {
            $gate = $this->readChapterGate($user->id, $mid, $rid, $sid, $nid);
            if ($gate !== null) {
                return $gate;
            }
        }

        if ($type === self::RECORD_TYPE_BROWSE) {
            try {
                $saved = $this->userRecordService->recordBrowse($user, $mid, $rid);
            } catch (ApiException $e) {
                return $this->failFromException($e, 1001, [
                    ErrorCode::TooManyRequests->value => [1020, LegacyLang::t('legacy/too_many_requests')],
                ]);
            }

            $formatted        = self::formatUlogRow($saved);
            $formatted['msg'] = LegacyLang::t('save_ok');

            return LegacyApiEnvelope::ok($formatted, LegacyLang::t('save_ok'));
        }

        if ($type === self::RECORD_TYPE_DOWNLOAD || $type === self::RECORD_TYPE_PLAY) {
            // v10 `ulog_mid==1 && ulog_type>3` 对播放（4）/下载（5）走同一段
            // 收费门槛判断，见 vodPurchaseGate() 类文档。
            $gate = $this->vodPurchaseGate($user->id, $mid, $type, $rid, $sid, $nid);
            if ($gate !== null) {
                return $gate;
            }
        }

        if ($type === self::RECORD_TYPE_DOWNLOAD) {
            $saved            = $this->userRecordService->recordDownload($user, $mid, $rid, $sid, $nid, ClientIp::resolve($request));
            $formatted        = self::formatUlogRow($saved);
            $formatted['msg'] = LegacyLang::t('save_ok');

            return LegacyApiEnvelope::ok($formatted, LegacyLang::t('save_ok'));
        }

        if (!in_array($type, self::RECORD_WRITABLE_TYPES, true)) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('legacy/ulog_type_unsupported'));
        }

        try {
            $saved = $this->userRecordService->upsert($user, ['mid' => $mid, 'rid' => $rid, 'type' => $type, 'sid' => $sid, 'nid' => $nid], ClientIp::resolve($request));
        } catch (ApiException $e) {
            return $this->failFromException($e, 1001, [
                ErrorCode::TooManyRequests->value => [1020, LegacyLang::t('legacy/too_many_requests')],
            ]);
        }

        $formatted        = self::formatUlogRow($saved);
        $formatted['msg'] = LegacyLang::t('save_ok');

        return LegacyApiEnvelope::ok($formatted, LegacyLang::t('save_ok'));
    }

    /**
     * v10 `add_ulog`/`ajax_ulog` 对 `mid=1`（视频）`type` in `[4,5]`
     * （播放/下载）的收费判断核实结论（阶段 19L3b 首次交付 + 验收返工，
     * 见类文档「与 v10 仍然成立的偏离」第 1 条）：v10
     * `ulog_mid==1 && ulog_type>3` 时调 `Vod::infoData()`——查不到该片
     * （含被移入回收站的情形：`infoData()` 默认按 `mergeRecycleWhere()`
     * 的 `active` 模式过滤，回收站内容同样视为"查不到"）时 `code>1`，
     * 原样返回其错误信封（`1002`/`obtain_err`，本层照抄字面量与文案）；
     * 查到后按 `vod_points_play`/`vod_points_down`（`type==4` 取 play、
     * `type==5` 取 down）非零即判定需要付费。本方法复用 v11 已有的
     * `ContentUnlockService::resolvePrice()`（与详情页锁判定、真正扣费
     * 走同一份定价口径，避免另起一份可能不一致的判断）；`mid` 非 1
     * （视频）恒不设门槛且不查库，同 v10（v10 的收费判断同样只对
     * `mid==1` 生效）。`Vod::infoData()` 除"查不到"（`1002`）外没有其它
     * 失败分支（`1001` 仅在 `$where` 为空/非数组时触发，调用方恒传非空
     * 数组，不会命中）。
     *
     * **验收返工修正**：首版把"查不到该片"当成"不设门槛"直接放行写入
     * ——与 v10 原样返回 `1002` 不一致，已改正；同一批验收还发现
     * `type==4`（播放）分支此前完全没有走这段收费判断（只有 `type==5`
     * 下载有门槛）——v10 源码 `ulog_type>3` 本就同时覆盖 4/5 两种
     * type，播放与下载共用同一段收费判断，不是下载独有，已补齐。
     *
     * @return Response|null 非 null 表示应直接把该 Response 作为
     *                        `add_ulog` 的返回值（查不到该片 `1002`，或
     *                        需要付费但未解锁 `2001`）；null 表示放行，
     *                        调用方按各自类型继续写入。
     */
    private function vodPurchaseGate(int $userId, int $mid, int $type, int $rid, int $sid = 0, int $nid = 0): ?Response
    {
        if ($mid !== self::MID_VOD) {
            return null;
        }

        $dimension = $type === self::RECORD_TYPE_DOWNLOAD
            ? ContentUnlockService::DIMENSION_DOWN
            : ContentUnlockService::DIMENSION_PLAY;

        $paywalled = $this->contentUnlockService->vodRecordPaywalled($userId, $dimension, $rid, $sid, $nid);
        if ($paywalled === null) {
            // 照抄 v10 `Vod::infoData()` 查不到时的返回（`obtain_err`）。
            return LegacyApiEnvelope::fail(1002, LegacyLang::t('obtain_err'));
        }

        if ($paywalled) {
            // 照抄 v10 `index/ulog_fee` 文案（"收费收据需单独记录"）与字面量错误码
            // `2001`。
            return LegacyApiEnvelope::fail(2001, LegacyLang::t('index/ulog_fee'));
        }

        return null;
    }

    /**
     * v10 `add_ulog` 的章节阅读记录（mid 2/12、type 4）先过 `All::record_read_chapter()`（`common/controller/All.php:1266-1315`，
     * ）：`nid<1` → 1001；作品不存在或未上架 → 1002；`check_user_popedom(...,3,...)`（{@see LegacyReadPopedom}）
     * 不通过就原样返回其结果（3001/3003，3003 带 `points`），**不写阅读记录**。文章按页（`nid`）、漫画按 `(sid, nid)` 判断是否已购。
     */
    private function readChapterGate(int $userId, int $mid, int $rid, int $sid, int $nid): ?Response
    {
        if ($nid < 1) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        $kind = $mid === self::MID_ART ? 'art' : 'manga';
        /** @var array<string, mixed>|null $row */
        $row = Db::name($kind)->where(['id' => $rid, 'status' => 1])->whereNull('recycled_at')
            ->field(['type_id', 'points', 'points_detail'])->find();
        if ($row === null) {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t('obtain_err'));
        }

        $points  = $this->readPopedom->points($kind, [$kind . '_points' => $row['points'], $kind . '_points_detail' => $row['points_detail']]);
        $popedom = $kind === 'art'
            ? $this->readPopedom->check('art', $userId, (int) $row['type_id'], $rid, $points, $nid)
            : $this->readPopedom->check('manga', $userId, (int) $row['type_id'], $rid, $points, $sid, $nid);

        return $popedom['code'] === 1 ? null : LegacyApiEnvelope::raw($popedom);
    }

    private function delUlog(Request $request): Response
    {
        $user = $this->authResolver->resolve($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(self::CODE_NOT_LOGIN, LegacyLang::t('task/login_required'));
        }

        $param = (array) $request->param();

        if (!empty($param['all']) && (string) $param['all'] === '1') {
            $type = isset($param['type']) ? (string) $param['type'] : '';
            if (!in_array($type, ['1', '2', '3', '4', '5'], true)) {
                return LegacyApiEnvelope::fail(1001, LegacyLang::t('legacy/missing_type'));
            }
            $typeInt = (int) $type;
            if ($typeInt === self::RECORD_TYPE_BROWSE || $typeInt === self::RECORD_TYPE_DOWNLOAD) {
                // 直接查表清空（同 get_ulog 的 type=1/5 分支，不经过
                // `UserRecordService::clear()`——那份白名单只含可写类型
                // （`WRITABLE_TYPES`），不含浏览/下载这两个只读或另立写入
                // 路径的类型，见 `UserRecordService::TYPE_BROWSE`/
                // `TYPE_DOWNLOAD` 类文档）。
                Db::name('user_record')->where(['user_id' => $user->id, 'type' => $typeInt])->delete();
            } elseif (in_array($typeInt, self::RECORD_WRITABLE_TYPES, true)) {
                $this->userRecordService->clear($user, ['type' => $typeInt]);
            }

            return LegacyApiEnvelope::ok(null, LegacyLang::t('del_ok'));
        }

        $ids = [];
        if (!empty($param['ids'])) {
            $ids = array_values(array_filter(array_map('intval', explode(',', (string) $param['ids']))));
        } elseif (!empty($param['ulog_id'])) {
            $ids = [(int) $param['ulog_id']];
        }

        if ($ids === []) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('legacy/missing_ids'));
        }

        // ：v10 一条 `DELETE ... WHERE user_id=? AND ulog_id IN (...)`；逐条 `delete()` 每次过限频，超额部分会被静默跳过。
        $this->userRecordService->legacyDeleteMany($user, $ids);

        return LegacyApiEnvelope::ok(null, LegacyLang::t('del_ok'));
    }

    /**
     * 前台旧地址 `index.php/user/ulog_del`：`type` 必须是 1-5；`ids`
     * （先 `htmlspecialchars(urldecode(trim()))`、逐项 `abs(intval())`）或 `all=1` 二选一；删除条件**带 `ulog_type`**，
     * 所以拿收藏的 id 配 `type=4` 删不掉收藏。
     *
     * @param array<string, mixed> $param
     *
     * @return array{code: int, msg: string}
     */
    public function indexUlogDel(User $user, array $param): array
    {
        $type   = isset($param['type']) && is_scalar($param['type']) ? (string) $param['type'] : '';
        $idsRaw = isset($param['ids'])  && is_scalar($param['ids']) ? htmlspecialchars(urldecode(trim((string) $param['ids']))) : '';
        $all    = isset($param['all'])  && is_scalar($param['all']) ? (string) $param['all'] : '';

        if (!in_array($type, ['1', '2', '3', '4', '5'], true) || ($idsRaw === '' && ($all === '' || $all === '0'))) {
            return ['code' => 1001, 'msg' => LegacyLang::t('param_err')];
        }

        if ($all === '1') {
            Db::name('user_record')->where(['user_id' => $user->id, 'type' => (int) $type])->delete();
        } else {
            $ids = array_map(static fn (string $v): int => abs((int) $v), explode(',', $idsRaw));
            $this->userRecordService->legacyDeleteMany($user, $ids, (int) $type);
        }

        return ['code' => 1, 'msg' => LegacyLang::t('del_ok')];
    }

    // --- 积分流水（points_log） ---

    private function getPlog(Request $request): Response
    {
        $user = $this->authResolver->resolve($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(self::CODE_NOT_LOGIN, LegacyLang::t('task/login_required'));
        }

        $param = (array) $request->param();
        $page  = max(1, (int) ($param['page'] ?? 1));
        $limit = max(1, min(100, (int) ($param['limit'] ?? 20)));

        $data = $this->plogList($user->id, isset($param['filter']) ? (string) $param['filter'] : '', $page, $limit, false);

        return LegacyApiEnvelope::ok($data + ['rows' => $data['list']], LegacyLang::t('obtain_ok'));
    }

    /**
     * 本人积分流水，转成 v10 `plog` 行形状。api.php `get_plog` 与前台积分日志页 `/user/plog`共用；
     * `$indexEntry` 为真时 `filter=expense` 用前台入口那组码（{@see self::PLOG_FILTER_EXPENSE_INDEX}）。
     *
     * @return array{page: int, limit: int, total: int, pagecount: int, list: array<int, array<string, mixed>>}
     */
    public function plogList(int $uid, string $filter, int $page, int $limit, bool $indexEntry): array
    {
        $filter  = trim($filter);
        $filters = [];
        if ($filter === 'income') {
            $filters['biz_type'] = self::plogBizTypesForCodes(self::PLOG_FILTER_INCOME);
        } elseif ($filter === 'expense') {
            $filters['biz_type'] = self::plogBizTypesForCodes($indexEntry ? self::PLOG_FILTER_EXPENSE_INDEX : self::PLOG_FILTER_EXPENSE);
        }

        $result = $this->pointsLedgerService->myLedger($uid, $filters, $page, $limit);

        // ：从 v10 迁来的流水（`biz_id` = `v10:plog:<id>`）原样带着 v10 的 `plog_type`（存在 `type` 列），
        // 直接用它——备注是 v10 原文，按备注推断分销级次会把 2/3 级显示成 1 级。
        $migratedIds = [];
        foreach ($result['items'] as $row) {
            if (str_starts_with((string) $row['biz_id'], PointsBizTypeRegistry::V10_PLOG_BIZ_ID_PREFIX)) {
                $migratedIds[] = (int) $row['id'];
            }
        }
        /** @var array<int, int|string> $migratedTypes */
        $migratedTypes = $migratedIds === [] ? [] : Db::name('points_log')->whereIn('id', $migratedIds)->column('type', 'id');

        // ：v10 `mac_plog` 行另有 `user_id`、`user_id_1`（关联会员，v11 `peer_uid`），`Plog::listData()` 附 `user_name`，
        // api 入口再补 `order_status`（恒 0，主题据此显示删除按钮）；`plog_points` 是无符号列，收支靠类型区分，v10 主题自己加 `-`
        // （api 入口输出有符号值时支出显示成 `--10`）。
        $peerUids = $result['items'] === [] ? [] : Db::name('points_log')->whereIn('id', array_column($result['items'], 'id'))->column('peer_uid', 'id');
        $userName = (string) Db::name('user')->where('id', $uid)->value('name');

        $list = array_map(static function (array $row) use ($migratedTypes, $peerUids, $userName, $indexEntry): array {
            $code = isset($migratedTypes[(int) $row['id']])
                ? (int) $migratedTypes[(int) $row['id']]
                : self::plogTypeCode((string) $row['biz_type'], (string) ($row['remark'] ?? ''));

            return [
                'plog_id'   => (int) $row['id'],
                'user_id'   => (int) $row['user_id'],
                'user_id_1' => (int) ($peerUids[(int) $row['id']] ?? 0),
                'plog_type' => $code,
                // 前台 `/user/plog` 的 v11 默认主题按正负号显示，保留有符号值。
                'plog_points'    => $indexEntry ? (int) $row['delta'] : abs((int) $row['delta']),
                'plog_type_text' => isset(self::PLOG_TYPE_TEXT[$code]) ? LegacyLang::t(self::PLOG_TYPE_TEXT[$code]) : '',
                'plog_remarks'   => self::normalizePlogRemark((string) ($row['remark'] ?? '')),
                'plog_time'      => self::unixTs($row['created_at']),
                'user_name'      => $userName,
                'order_status'   => 0,
            ];
        }, $result['items']);

        return [
            'page'      => $result['page'],
            'limit'     => $result['per_page'],
            'total'     => $result['total'],
            'pagecount' => $result['per_page'] > 0 ? (int) ceil($result['total'] / $result['per_page']) : 0,
            'list'      => $list,
        ];
    }

    /**
     * v11 `points_log.biz_type`（字符串）-> v10 `plog_type`（数字码）
     * 映射表（阶段 19L 批次四返工核实，取代初版"不映射、原样输出字符串"
     * 的偏离）。逐条对照 v10 源码里真实写 `plog_type` 的位置得出：
     *
     * | v10 plog_type | v10 文案 | v10 写入点 | 对应 v11 biz_type |
     * |---|---|---|---|
     * | 1 | 积分充值 | `Order::notify()`/`Card.php` 充值 | RECHARGE, CARD_REDEEM |
     * | 2 | 注册推广 | `User::register()` 邀请人注册奖励 | INVITE_REGISTER |
     * | 3 | 访问推广 | `User::visit()` 邀请人访问奖励 | INVITE_VISIT |
     * | 4/5/6 | 一/二/三级分销 | `User::reward()` 三级分销 | INVITE_COMMISSION（v11 未按级次拆分
     *   biz_type，从 remark 文案"N级分销佣金：..."里解析级次，见
     *   {@see self::inviteCommissionLevelCode()}） |
     * | 7 | 积分升级 | `User::upgrade()`/`upgradeByPaidOrder()` | GROUP_UPGRADE |
     * | 8 | 积分消费 | `index/User.php::ajax_buy_popedom()`（购买内容权限） | CONTENT_UNLOCK, MPT_RULE_UNLOCK |
     * | 9 | 积分提现 | `Cash.php` 提现核销 | CASH_WITHDRAW |
     * | 10 | 签到里程碑奖励 | `SignMilestone.php` | SIGN_MILESTONE |
     * | 11 | 任务/签到奖励 | `SignLog.php`（每日签到）与 `TaskLog.php`
     *   （任务奖励）共用同一个码 | SIGN_IN, TASK_REWARD |
     * | 12 | 积分商城兑换 | `MallOrder.php` | MALL_REDEEM |
     * | 13 | 限时秒杀 | `Seckill.php` | SECKILL_PURCHASE |
     * | 14 | 注册赠送积分（v11 新编） | v10 注册赠分直接写进初始 `user_points`，从不记 Plog | USER_REGISTER |
     * | 15 | 邀请里程碑奖励（v11 新编） | v10 `common/model/User.php:1714-1732` 写的是 8，加分却显示成「积分消费」 | INVITE_MILESTONE |
     * | 16 | 秒杀到账（v11 新编） | v11 `SeckillService::purchase()` 权益发放成功后的 0 分说明 | SECKILL_REWARD |
     *
     * 14/15 是  新编的收入码：原先 `USER_REGISTER` 落 `0`、`INVITE_MILESTONE` 并进 8，
     * 两者都是加分，却被按「非收入」显示成支出，里程碑奖励还会出现在「支出」筛选里。v10 迁来的流水
     * 仍按原 `plog_type` 输出（见 {@see self::plogList()}），不受影响。
     *
     * 另两个 v11 独有的 biz_type（`ADMIN_ADJUST` 后台人工调账，可加可减；`INVITE_COMMISSION_REVERSAL`
     * 佣金冲正骨架尚无调用方）落 `0`，`plog_type_text` 随之取空字符串——同 v10 `mac_get_plog_type_text()`
     * 对超出数组范围的取值原样返回 `''` 的既有行为。前台 `/user/plog` 的收支按 `plog_points` 正负号显示，不靠这个码。
     */
    private static function normalizePlogRemark(string $remark): string
    {
        $remark = trim($remark);
        if ($remark === '') {
            return '';
        }
        if (preg_match('/^会员组升级：(?P<d>day|week|month|year)$/', $remark, $m) === 1) {
            return GroupUpgradeService::ledgerRemark($m['d'], false);
        }
        if (preg_match('/^会员组升级（现金订单支付后）：(?P<d>day|week|month|year)$/', $remark, $m) === 1) {
            return GroupUpgradeService::ledgerRemark($m['d'], true);
        }

        return $remark;
    }

    private static function plogTypeCode(string $bizType, string $remark): int
    {
        return match ($bizType) {
            PointsBizTypeRegistry::RECHARGE, PointsBizTypeRegistry::CARD_REDEEM => 1,
            PointsBizTypeRegistry::INVITE_REGISTER                              => 2,
            PointsBizTypeRegistry::INVITE_VISIT                                 => 3,
            PointsBizTypeRegistry::INVITE_COMMISSION                            => self::inviteCommissionLevelCode($remark),
            PointsBizTypeRegistry::GROUP_UPGRADE                                => 7,
            PointsBizTypeRegistry::CONTENT_UNLOCK,
            PointsBizTypeRegistry::MPT_RULE_UNLOCK => 8,
            PointsBizTypeRegistry::CASH_WITHDRAW   => 9,
            PointsBizTypeRegistry::SIGN_MILESTONE  => 10,
            PointsBizTypeRegistry::SIGN_IN,
            PointsBizTypeRegistry::TASK_REWARD      => 11,
            PointsBizTypeRegistry::MALL_REDEEM      => 12,
            PointsBizTypeRegistry::SECKILL_PURCHASE => 13,
            PointsBizTypeRegistry::USER_REGISTER    => 14,
            PointsBizTypeRegistry::INVITE_MILESTONE => 15,
            PointsBizTypeRegistry::SECKILL_REWARD   => 16,
            default                                 => 0,
        };
    }

    /**
     * `InviteCommissionService::distributeIfEnabled()` 写入的 remark 固定
     * 形如"N级分销佣金：来自会员#…消费…积分"（见该类第 120 行调用处字面量），
     * 从文案前缀解析出级次；解析不出时落一级（4），不是"拒绝识别"——这只
     * 是展示文案的数字类型码，不影响流水本身的真实业务归属。
     */
    private static function inviteCommissionLevelCode(string $remark): int
    {
        return match (true) {
            str_starts_with($remark, '1级') => 4,
            str_starts_with($remark, '2级') => 5,
            str_starts_with($remark, '3级') => 6,
            default                         => 4,
        };
    }

    /**
     * `filter=income|expense` 用：把一组 v10 数字码反解回对应的 v11
     * `biz_type` 集合（供 `PointsLedgerService::myLedger()` 的
     * `biz_type` 数组形态筛选）。`plogTypeCode()` 的反函数，两者维护同一
     * 张表，改动映射时只需要改 `plogTypeCode()`——这里用 `match` 穷举同一
     * 份对应关系是有意的（比反向遍历一个"码 -> 多个 biz_type"的映射表更
     * 直观，代价是两处要保持同步，已在两个方法的类文档互相点名）。
     *
     * @param array<int, int> $codes
     *
     * @return array<int, string>
     */
    private static function plogBizTypesForCodes(array $codes): array
    {
        $map = [
            1  => [PointsBizTypeRegistry::RECHARGE, PointsBizTypeRegistry::CARD_REDEEM],
            2  => [PointsBizTypeRegistry::INVITE_REGISTER],
            3  => [PointsBizTypeRegistry::INVITE_VISIT],
            4  => [PointsBizTypeRegistry::INVITE_COMMISSION],
            5  => [PointsBizTypeRegistry::INVITE_COMMISSION],
            6  => [PointsBizTypeRegistry::INVITE_COMMISSION],
            7  => [PointsBizTypeRegistry::GROUP_UPGRADE],
            8  => [PointsBizTypeRegistry::CONTENT_UNLOCK, PointsBizTypeRegistry::MPT_RULE_UNLOCK],
            9  => [PointsBizTypeRegistry::CASH_WITHDRAW],
            10 => [PointsBizTypeRegistry::SIGN_MILESTONE],
            11 => [PointsBizTypeRegistry::SIGN_IN, PointsBizTypeRegistry::TASK_REWARD],
            12 => [PointsBizTypeRegistry::MALL_REDEEM],
            13 => [PointsBizTypeRegistry::SECKILL_PURCHASE],
            14 => [PointsBizTypeRegistry::USER_REGISTER],
            15 => [PointsBizTypeRegistry::INVITE_MILESTONE],
            16 => [PointsBizTypeRegistry::SECKILL_REWARD],
        ];

        $bizTypes = [];
        foreach ($codes as $code) {
            foreach ($map[$code] ?? [] as $bizType) {
                $bizTypes[$bizType] = $bizType;
            }
        }

        return array_values($bizTypes);
    }

    private function delPlog(Request $request): Response
    {
        $user = $this->authResolver->resolve($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(self::CODE_NOT_LOGIN, LegacyLang::t('task/login_required'));
        }

        $param  = (array) $request->post();
        $idsRaw = isset($param['ids']) ? trim((string) $param['ids']) : '';
        $all    = isset($param['all']) ? (string) $param['all'] : '';

        if ($idsRaw === '' && $all === '') {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        // v10 `del_plog` 只删流水（不影响 `user.points` 余额本身，那是独立
        // 存储），照抄这条行为——v11 `points_log` 同样只是台账表，删除记录
        // 不触碰 `user.points`（第 8 节类文档已说明这条不新增 Service
        // 方法，直接查表，同 `get_orders`）。
        $query = Db::name('points_log')->where('user_id', $user->id);
        if ($all !== '1') {
            $ids = array_values(array_filter(array_map('intval', explode(',', $idsRaw)), static fn (int $v): bool => $v > 0));
            if ($ids === []) {
                return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
            }
            $query->whereIn('id', $ids);
        }
        $query->delete();

        return LegacyApiEnvelope::ok(null, LegacyLang::t('del_ok'));
    }

    /**
     * v10 `mac_order` 表全部业务列 + join 出的 `user_name`（`Order::
     * listData()` 用 `o.*` 查询，见类文档「与 v10 仍然成立的偏离」第
     * 5 条核实结论）。`OrderService::listOwn()`（19U 交付）字段集是按
     * `/user/orders` 主题页需要定的，与这份 v10 字段集不同构，本方法
     * 维持直查 `payment_order`（同批次二/三既定风格），不改
     * `listOwn()` 的既有契约。`user_name` 直接取当前登录会员自身
     * （本端点只返回"我的订单"，不需要 join）。
     */
    private function getOrders(Request $request): Response
    {
        $user = $this->authResolver->resolve($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(self::CODE_NOT_LOGIN, LegacyLang::t('task/login_required'));
        }

        $param = (array) $request->param();
        $page  = max(1, (int) ($param['page'] ?? 1));
        $limit = max(1, min(100, (int) ($param['limit'] ?? 20)));

        $query = Db::name('payment_order')->where('user_id', $user->id);
        $total = (clone $query)->count();
        $rows  = $query->order('id', 'desc')->page($page, $limit)->select()->toArray();

        $list = array_map(static fn (array $row): array => [
            'order_id'       => (int) $row['id'],
            'user_id'        => (int) $row['user_id'],
            'user_name'      => $user->name,
            'order_status'   => (int) $row['status'],
            'order_code'     => (string) $row['code'],
            'order_price'    => (string) $row['price'],
            'order_time'     => self::unixTs($row['created_at']),
            'order_points'   => (int) $row['points'],
            'order_pay_type' => (string) $row['pay_type'],
            'order_pay_time' => self::unixTs($row['paid_at']),
            'order_remarks'  => (string) ($row['remarks'] ?? ''),
        ], $rows);

        // pagecount：$limit 已经过 max(1, min(100, ...)) 钳制，恒 >= 1，不需要
        // 再判断是否为 0（同处的其它 list 端点那份 per_page 来自 Service 返回值，
        // phpstan 推不出恒为正，才需要三元兜底；这里本地变量类型已确定）。
        return LegacyApiEnvelope::ok([
            'page'      => $page,
            'limit'     => $limit,
            'total'     => $total,
            'pagecount' => (int) ceil($total / $limit),
            'list'      => $list,
            'rows'      => $list,
        ]);
    }

    private function getFavoritesStatus(Request $request): Response
    {
        $user = $this->authResolver->resolve($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(self::CODE_NOT_LOGIN, LegacyLang::t('task/login_required'));
        }

        $param = (array) $request->param();
        if (empty($param['vod_ids'])) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('legacy/missing_vod_ids'));
        }

        // ：v10 `array_map('intval', explode(',', ...))` 不过滤，非数字项按 rid=0 照样出一行；`ulog_type` 任意取值如实查询。
        $vodIds   = array_map('intval', explode(',', (string) $param['vod_ids']));
        $mid      = isset($param['mid']) ? (int) $param['mid'] : 1;
        $ulogType = isset($param['ulog_type']) ? (int) $param['ulog_type'] : 2;

        // `explode()` 至少返回一项，`$vodIds` 恒非空。
        $favMap = [];
        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::name('user_record')
            ->where(['user_id' => $user->id, 'mid' => $mid, 'type' => $ulogType])
            ->whereIn('rid', $vodIds)
            ->field(['id', 'rid'])
            ->select()->toArray();
        foreach ($rows as $row) {
            $favMap[(int) $row['rid']] = (int) $row['id'];
        }

        $result = array_map(static fn (int $id): array => [
            'rid'     => $id,
            'is_fav'  => array_key_exists($id, $favMap) ? 1 : 0,
            'ulog_id' => $favMap[$id] ?? 0,
        ], $vodIds);

        return LegacyApiEnvelope::ok(['total' => count($result), 'rows' => $result], LegacyLang::t('obtain_ok'));
    }

    /**
     * v10 该动作直接 `Db::name('User')->select()`、字段不收紧（见
     * `UserInviteService::listInviteesLegacy()` 类文档核实的 v10 源码
     * 出处），本层照抄 v10 字段集（`user_id`/`user_name`/`user_nick_name`/
     * `user_invite_code`/`user_invite_count`/`user_reg_time`）——不是
     * v10 全部原始列（不含 `user_pwd` 等真正敏感字段），阶段 19L 批次四
     * 返工由初版的精简 PII 字段集改为这份更宽的对齐集。
     */
    private function getRewardList(Request $request): Response
    {
        $user = $this->authResolver->resolve($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(self::CODE_NOT_LOGIN, LegacyLang::t('task/login_required'));
        }

        $param = (array) $request->param();
        $page  = max(1, (int) ($param['page'] ?? 1));
        $limit = max(1, min(100, (int) ($param['limit'] ?? 20)));
        $level = (int) ($param['level'] ?? 1);
        $level = in_array($level, [1, 2, 3], true) ? $level : 1;

        $result = $this->userInviteService->listInviteesLegacy($user, $level, $page, $limit);

        $list = array_map(static fn (array $row): array => [
            'user_id'           => (int) $row['id'],
            'user_name'         => (string) $row['name'],
            'user_nick_name'    => (string) $row['nick_name'],
            'user_invite_code'  => (string) $row['invite_code'],
            'user_invite_count' => (int) $row['invite_count'],
            'user_reg_time'     => is_string($row['created_at']) ? self::unixTs($row['created_at']) : (int) $row['created_at'],
        ], $result['items']);

        // v10 `info` 是 `User::listData()` 的整个返回，主题按 `pagecount` 显示分页。
        return LegacyApiEnvelope::ok([
            'code'      => 1,
            'msg'       => LegacyLang::t('data_list'),
            'page'      => $result['page'],
            'pagecount' => $result['per_page'] > 0 ? (int) ceil($result['total'] / $result['per_page']) : 0,
            'limit'     => $result['per_page'],
            'total'     => $result['total'],
            'list'      => $list,
        ], LegacyLang::t('obtain_ok'));
    }

    /**
     * 会员组升级信息（展示用途，只读聚合）。字段集与取值语义照抄 v10
     * `application/api/controller/User.php::ajax_upgrade_data()`（阶段
     * 19L 批次四返工核实并对齐）：`group_points_<duration>` 是**当前生效
     * 积分价**（已经应用活动价，不是"原价"——v10 本身就没有单独暴露一个
     * "原价"字段），`price_<duration>` 是换算后的应付金额，
     * `activity_countdown_<duration>` 是活动剩余秒数，`is_activity_<duration>`
     * 是活动价命中标记；促销价的计算逻辑复用
     * `GroupUpgradeService::listPurchasableGroupPricing()`（与真正扣费时
     * `resolvePrice()` 走同一份权威规则，不另起一份可能与实付价不一致的
     * 展示专用判断）。
     */
    private function ajaxUpgradeData(Request $request): Response
    {
        // v10 `ajax_upgrade_data()` 只读，POST → 1001。
        if ($request->isPost()) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        $user  = $this->authResolver->resolve($request);
        $scale = max(1, (int) $this->configService->get('pay')['scale']);

        $rows = [];
        foreach ($this->groupUpgradeService->listPurchasableGroupPricing() as $group) {
            $row = ['group_id' => $group['group_id'], 'group_name' => $group['group_name']];
            foreach ($group['prices'] as $duration => $detail) {
                $row['group_points_' . $duration]       = $detail['points'];
                $row['price_' . $duration]              = round($detail['points'] / $scale, 2);
                $row['activity_countdown_' . $duration] = $detail['activity_countdown'];
                $row['is_activity_' . $duration]        = $detail['is_activity'] ? 1 : 0;
            }
            $rows[] = $row;
        }

        $isLogin     = $user !== null;
        $userGroupId = 1;
        $expireMode  = 'guest';
        $expireDate  = null;
        $memberMode  = 'guest';
        $memberName  = null;

        if ($isLogin) {
            $userGroupId = $this->userAccessService->primaryGroupId($user->id);
            if ($userGroupId < 3) {
                $expireMode = 'permanent';
            } else {
                $expireMode = 'date';
                $expireDate = $user->vip_end_at !== null ? (string) $user->vip_end_at : null;
            }
            $memberMode = 'member';
            $memberName = (string) Db::name('user_group')->where('id', $userGroupId)->value('name');
        }

        return LegacyApiEnvelope::dataEnvelope(1, 'ok', [
            'is_login'      => $isLogin,
            'user_points'   => $isLogin ? (int) $user->points : 0,
            'user_group_id' => $userGroupId,
            'expire_mode'   => $expireMode,
            'expire_date'   => $expireDate,
            'member_mode'   => $memberMode,
            'member_name'   => $memberName,
            'groups'        => $rows,
        ]);
    }

    /**
     * v10 `upgrade_order_create()` 兼容（阶段 19L 批次四返工——初版是
     * "同步花积分升级"，与 v10"创建待支付现金订单，网关支付成功后回调
     * 授予"两段式不同，已核实并改为真正的现金下单流程）：调用
     * `OrderService::createUpgradeOrder()` 只创建现金订单，不调用网关，
     * 返回站内支付页 `pay_url`；用户之后在 `gopay` 选择支付通道。
     * 会员组升级动作延后到支付成功回调（见
     * `OrderService::applyMemberUpgradeIfNeeded()`），不在这一步生效。
     * 响应信封是 `{code,msg,data}`（v10 字面量键名是 `data` 不是
     * `info`，见 `LegacyApiEnvelope::dataEnvelope()` 类文档）。
     */
    private function upgradeOrderCreate(Request $request): Response
    {
        // ：v10 `upgrade_order_create()`（`api/controller/User.php:1050-1180`）依次判 非 POST → 1001、未登录 → 1002、CSRF、
        // 会员与 IP 各 20 次/60 秒 → 1020（`PublicApi::apiRateLimit()`）、参数 → 1003、会员组 → 1004、有效积分 < 1 → 1005。
        if (!$request->isPost()) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        $user = $this->authResolver->resolve($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t('task/login_required'));
        }

        $csrfError = LegacyCsrfGuard::check($request);
        if ($csrfError !== null) {
            return $csrfError;
        }

        $limited = $this->rateLimiter->check($request, 'legacy_upgrade_order_create', $user->id, 20, 60);
        if ($limited !== null) {
            return $limited;
        }

        $param        = (array) $request->post();
        $groupId      = (int) ($param['group_id'] ?? 0);
        $duration     = trim((string) ($param['long'] ?? ''));
        $couponUserId = (int) ($param['coupon_user_id'] ?? 0);

        if (!in_array($duration, ['day', 'week', 'month', 'year'], true) || $groupId < 3) {
            return LegacyApiEnvelope::fail(1003, LegacyLang::t('param_err'));
        }

        try {
            if ($this->groupUpgradeService->quotePrice($groupId, $duration)['points'] < 1) {
                return LegacyApiEnvelope::fail(1005, LegacyLang::t('api/plan_not_available'));
            }
            $order = $this->orderService->createUpgradeOrder($user->id, $groupId, $duration, $couponUserId);
        } catch (CouponPricingException $e) {
            return LegacyApiEnvelope::fail($e->v10Code(), $e->getMessage());
        } catch (ApiException $e) {
            return $this->failFromException($e, 1004, [
                ErrorCode::GroupUpgradeInvalid->value => [1004, LegacyLang::t('legacy/group_not_buyable')],
                ErrorCode::ValidationFailed->value    => [1003, LegacyLang::t('param_err')],
            ]);
        }

        return LegacyApiEnvelope::dataEnvelope(1, LegacyLang::t('save_ok'), [
            'order_id'     => $order['id'],
            'order_code'   => $order['code'],
            'order_price'  => $order['price'],
            'order_points' => $order['points'],
            'pay_url'      => '/user/pay?order_code=' . $order['code'],
        ]);
    }

    // --- 站内通知 ---

    private function getNotifyList(Request $request): Response
    {
        $user = $this->authResolver->resolve($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(self::CODE_NOT_LOGIN, LegacyLang::t('task/login_required'));
        }

        $param = (array) $request->param();
        $page  = max(1, (int) ($param['page'] ?? 1));
        $limit = max(1, min(100, (int) ($param['limit'] ?? 20)));
        $type  = isset($param['type']) ? trim((string) $param['type']) : '';

        $query = ['page' => $page, 'per_page' => $limit];
        // v10 `Notify::listForUser()`：只有六个短名才过滤，其余取值视为不过滤（不报错）。
        if (in_array($type, self::NOTIFY_V10_TYPES, true)) {
            $query['type'] = $type;
        }

        try {
            $result = $this->notifyService->list($user, $query);
            $unread = $this->notifyService->unreadCount($user);
        } catch (ApiException $e) {
            return $this->failFromException($e, 1001);
        }

        // ：照 v10 `mac_notify` 原样行（`common/model/Notify.php:186-219`）。v10 主题按 `notify_read` 判未读，
        // 曾输出成 `notify_isread`，主题把全部通知显示为已读。
        $uid  = (int) $user->id;
        $list = array_map(static fn (array $row): array => [
            'notify_id'      => (int) $row['id'],
            'user_id'        => !empty($row['is_broadcast']) ? 0 : $uid,
            'notify_type'    => self::NOTIFY_V10_TYPE_OF[(string) $row['type']] ?? (string) $row['type'],
            'notify_title'   => (string) $row['title'],
            'notify_content' => (string) $row['content'],
            'notify_read'    => !empty($row['is_read']) ? 1 : 0,
            'notify_time'    => self::unixTs($row['created_at']),
            'notify_link'    => (string) $row['link'],
        ], $result['items']);

        return LegacyApiEnvelope::ok([
            'page'      => $result['page'],
            'limit'     => $result['per_page'],
            'total'     => $result['total'],
            'pagecount' => $result['per_page'] > 0 ? (int) ceil($result['total'] / $result['per_page']) : 0,
            'unread'    => $unread,
            'list'      => $list,
            'rows'      => $list,
        ], LegacyLang::t('obtain_ok'));
    }

    private function getNotifyUnread(Request $request): Response
    {
        $user = $this->authResolver->resolve($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(self::CODE_NOT_LOGIN, LegacyLang::t('task/login_required'));
        }

        try {
            $unread = $this->notifyService->unreadCount($user);
        } catch (ApiException $e) {
            return $this->failFromException($e, 1001);
        }

        return LegacyApiEnvelope::ok(['unread' => $unread], LegacyLang::t('obtain_ok'));
    }

    private function readNotify(Request $request): Response
    {
        $user = $this->authResolver->resolve($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(self::CODE_NOT_LOGIN, LegacyLang::t('task/login_required'));
        }

        $param = (array) $request->post();
        $all   = isset($param['all']) ? (string) $param['all'] : '';

        try {
            if ($all === '1') {
                $this->notifyService->markAllRead($user);

                return LegacyApiEnvelope::ok(null, LegacyLang::t('set_ok'));
            }

            // v10：`htmlspecialchars(urldecode(trim($ids)))` 后逐项 `abs(intval())`；不属于本人或不存在的 id 静默跳过。
            $idsRaw = isset($param['ids']) ? htmlspecialchars(urldecode(trim((string) $param['ids']))) : '';
            $ids    = array_values(array_filter(array_map(static fn (string $v): int => abs((int) $v), explode(',', $idsRaw)), static fn (int $v): bool => $v > 0));
            if ($ids === []) {
                return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
            }

            $this->notifyService->markReadMany($user, $ids);
        } catch (ApiException $e) {
            return $this->failFromException($e, 1001);
        }

        return LegacyApiEnvelope::ok(null, LegacyLang::t('set_ok'));
    }

    /**
     * 偏离 6（类文档）：只处理定向通知，广播通知（`user_id=0`）无法被单个
     * 会员从自己视图移除。
     */
    private function delNotify(Request $request): Response
    {
        $user = $this->authResolver->resolve($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(self::CODE_NOT_LOGIN, LegacyLang::t('task/login_required'));
        }

        $param  = (array) $request->post();
        $idsRaw = isset($param['ids']) ? trim((string) $param['ids']) : '';
        $ids    = array_values(array_filter(array_map('intval', explode(',', $idsRaw)), static fn (int $v): bool => $v > 0));
        if ($ids === []) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        Db::name('notify')->where('user_id', $user->id)->whereIn('id', $ids)->delete();

        return LegacyApiEnvelope::ok(null, LegacyLang::t('del_ok'));
    }

    // --- 通用辅助 ---

    /**
     * @return array<string, mixed>
     */
    private function loginInfo(User $user): array
    {
        $groupId = $this->userAccessService->primaryGroupId($user->id);

        return [
            'user_id'          => $user->id,
            'user_name'        => $user->name,
            'user_nick_name'   => $user->nick_name,
            'user_email'       => $user->email,
            'user_phone'       => $user->phone,
            'group_id'         => $groupId,
            'user_points'      => (int) $user->points,
            'user_exp'         => 0,
            'user_reg_time'    => self::unixTs((string) $user->created_at),
            'user_portrait'    => LegacyUserPortrait::of((string) $user->portrait),
            'user_invite_code' => (string) $user->invite_code,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function fullUserInfo(User $user): array
    {
        $groupId = $this->userAccessService->primaryGroupId($user->id);

        return [
            'user_id'           => $user->id,
            'user_name'         => $user->name,
            'user_nick_name'    => $user->nick_name,
            'user_email'        => $user->email,
            'user_phone'        => $user->phone,
            'user_qq'           => $user->qq,
            'group_id'          => $groupId,
            'user_points'       => (int) $user->points,
            'user_exp'          => 0,
            'user_integral'     => (int) $user->points,
            'user_invite_code'  => (string) $user->invite_code,
            'user_invite_count' => (int) $user->invite_count,
            'user_reg_time'     => self::unixTs((string) $user->created_at),
            'user_status'       => (int) $user->status,
            'user_portrait'     => LegacyUserPortrait::of((string) $user->portrait),
        ];
    }

    /**
     * v10 `PublicApi::format_sql_string()` 的 v11 移植（`get_list` 复用，
     * 类文档已说明：v11 查询构造器本就参数化、SQL 关键字本身不构成注入
     * 风险，这里照抄是为了与 v10 行为逐字节一致，不是修一个 v11 真实存在
     * 的漏洞）。
     */
    private static function formatSqlString(string $value): string
    {
        $value = (string) preg_replace('/\b(SELECT|INSERT|UPDATE|DELETE|DROP|UNION|WHERE|FROM|JOIN|INTO|VALUES|SET|AND|OR|NOT|EXISTS|HAVING|GROUP BY|ORDER BY|LIMIT|OFFSET)\b/i', '', $value);
        $value = (string) preg_replace('/[^\p{L}\p{N}\s\-.]/u', '', $value);

        return trim((string) preg_replace('/\s+/', ' ', $value));
    }

    private static function unixTs(mixed $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }
        $ts = strtotime((string) $value);

        return $ts === false ? 0 : $ts;
    }

    private static function fromUnixTs(int $ts): string
    {
        return date('Y-m-d H:i:s', $ts);
    }

    /**
     * @param array<string, array{0: int, 1: string}> $overrides `ErrorCode::value => [code, msg]`
     */
    private function failFromException(ApiException $e, int $fallbackCode, array $overrides = []): Response
    {
        $key = $e->code()->value;
        if (array_key_exists($key, $overrides)) {
            [$code, $msg] = $overrides[$key];

            return LegacyApiEnvelope::fail($code, $msg);
        }

        return LegacyApiEnvelope::fail($fallbackCode, $key);
    }
}
