<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\cache\RawRedis;
use app\common\cache\RedisCommandException;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\plugin\HookDispatcher;
use app\common\plugin\PluginRegistry;
use app\common\service\auth\LegacyPasswordVerifier;
use app\common\service\captcha\CaptchaService;
use app\common\service\mail\MailService;
use app\common\service\notify\NotifyService;
use app\common\service\notify\NotifyTypeRegistry;
use app\common\service\points\PointsBizTypeRegistry;
use app\common\service\points\PointsLedgerService;
use app\common\service\sms\SmsService;
use app\common\service\user\LegacyUserAuthResolver;
use app\common\util\ClientIp;
use app\common\util\EmailHostPolicy;
use app\common\util\MemberPageCookie;
use app\common\util\PasswordPolicy;
use app\Request;
use RedisException;
use think\Cache;
use think\cache\Driver;
use think\db\exception\DuplicateException;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * 前台会员鉴权（阶段 6 前置批次「前台会员鉴权」计划；作者裁定：提前到阶段 6，
 * 是 6A/6B/6C 三个任务包的共同依赖）。
 *
 * 复用 `app\common\service\AdminAuthService` 的**形态**（token 生成方式、
 * Valkey 存法、滑动续期写法、时序侧信道防护、限流的固定窗口+原子 Lua 计数
 * 机制），只是把 Valkey key 前缀换成 `auth:user:`。**不是**从 AdminAuthService
 * 抽公共基类——两边诉求会分叉（前台有注册/密码强度/游客态，后台有 RBAC，
 * 限流阈值也不同），先各自独立实现，等真的收敛了再谈抽取（计划裁定）。
 *
 * token 只存 Valkey，key `auth:user:<sha256(token)>` → user_id，TTL 7200 秒，
 * 每次通过 resolveRequestUser() 校验成功后用原生 `\Redis::expire()` 滑动
 * 续期——EXPIRE 对不存在的 key 是空操作，不会像 SET 那样把已 logout 删除的
 * key 复活（AdminAuthService::findAdminByToken() 同款写法，这条最容易写错，
 * 照抄不自作主张改）。
 *
 * `user.status` 是三态（0=待激活 1=正常 2=封禁），与 admin 的二态不同，登录/
 * 续期校验统一用「必须恰好等于 1」而不是「排除某个特定值」的写法，天然同时
 * 挡住"待激活"与"封禁"（计划裁定，注释详见各方法内部）。
 *
 * 限流阈值不照搬后台（作者裁定），且经协调者裁定改为**三维度**（比最初
 * 提案的"IP+账号"两维度多一层"账号+IP 组合"）：
 * - IP 维度（30 次/15 分）：前台用户大量共享 NAT／校园网／移动宽带出口
 *   IP，照搬后台的 5 次/15 分会大量误伤同一出口下的正常用户，因此放宽。
 * - **账号+IP 组合维度（5 次/15 分，新增）**：同一账号在同一来源 IP 上
 *   连续失败——这是最常见的"单点撞库"场景，收紧到位。
 * - 纯账号维度（50 次/15 分，比最初提案的 5 次放宽到 50）：只按账号计数、
 *   不看 IP。最初提案把这个维度也定到 5 次/15 分，等价于"任何人只要知道
 *   一个用户名，换着 IP 打 5 次就能把该账号锁死 15 分钟"——这是对正常用户
 *   的拒绝服务攻击面，不是防护。改为 50 次是为了不让攻击者靠"知道用户名"
 *   零成本锁人，同时仍能拦住大规模分布式撞库（不同 IP 各打几次、单独看
 *   都低于账号+IP 阈值，但汇总到账号维度会累加触发）。
 * - **残余风险（已知，本阶段不做进一步处理）**：攻击者若控制的 IP 数量
 *   足够多（每个 IP 贡献 < 5 次），仍可能在纯账号维度 50 次的预算内把
 *   目标账号的登录尝试耗尽，但不会永久锁死（窗口到期后重置）；真正要
 *   兜底"账号被盯上"这类场景，后续应接入验证码/滑块之类的降级挑战
 *   （命中阈值前触发，而不是直接拒绝），本阶段不做。
 *
 * 阶段 7「用户与账号」计划任务包 7B 补齐了上一段遗留的缺口：`auth:user:
 * idx:<user_id>`（Set）反向索引记录该会员当前签发过的每个 token 哈希，
 * `issueToken()` 写入、`logout()` 摘除本 token、`invalidateAllTokens()`
 * （改密码/封禁调用）一次性使全部 token 失效——多端登录时任一设备改密码
 * 会让其它设备的登录态立即失效，不再是"最长 2 小时自然过期"。TTL/清理
 * 策略见 `issueToken()`/`findUserByToken()` 的类内注释；`AdminAuthService`
 * 同批次补了同款机制，两边不分叉。
 *
 * 风控日志（v11 取舍 10）：`login`/`login_fail`/`register` 三个动作经
 * `UserAccessLogWriter`（ 起与购买的 `buy` 事件共用，内部是
 * `CounterBuffer` 异步写入 `user_access_log`，`UserAccessLogFlusher`），
 * 见 `logAccess()`。
 *
 * 阶段 7 计划任务包 7E「v10 会员迁移」（v11 取舍第 6 条）、：`login()` 兼容
 * `migration\step\UserStep` 迁入的 v10 旧形态口令（`v10md5$` 前缀形态，以及更早迁入、不带前缀的 32 位十六进制），
 * 校验规则照 v10 `mac_verify_password()`，见 {@see LegacyPasswordVerifier}；通过后立即 `password_hash()` 重写，
 * 此后按常规 bcrypt 路径登录；时序侧信道处理见 `login()` 内部注释与 {@see LegacyPasswordVerifier} 类文档。
 */
final class UserAuthService
{
    private const TOKEN_TTL = 7200;

    /** v10 `User::login()` 判定登录名是邮箱的正则（`model/User.php:680`），原样照搬、不加锚点。 */
    private const V10_EMAIL_LOGIN_PATTERN = '/\w+([-+.]\w+)*@\w+([-.]\w+)*\.\w+([-.]\w+)*/';

    /**
     * IP 维度提案：放宽到 30 次/15 分（后台是 5 次/15 分）。理由：同一出口
     * IP 下可能有几十个共享 NAT/校园网的真实用户各自正常登录失败几次（记错
     * 密码等），5 次这种后台级别的阈值会把这些正常用户一起挡住；30 次仍然
     * 能在合理时间内拦住单点暴力破解（尤其账号维度会先于 IP 维度触发）。
     */
    private const IP_RATE_LIMIT_WINDOW = 900;
    private const IP_RATE_LIMIT_MAX    = 30;

    /**
     * 账号+IP 组合维度（新增）：5 次/15 分。防同一来源 IP 反复撞同一账号——
     * 这是最常见的单点撞库场景，收紧到与后台 IP 维度一致的严格程度。
     */
    private const ACCOUNT_IP_RATE_LIMIT_WINDOW = 900;
    private const ACCOUNT_IP_RATE_LIMIT_MAX    = 5;

    /**
     * 纯账号维度：50 次/15 分（协调者裁定，从最初提案的 5 次放宽）。只按
     * 账号计数、不看来源 IP。理由：如果也定成 5 次，等价于"任何人只要知道
     * 一个用户名，换着 IP 打 5 次就能把该账号锁死 15 分钟"——对正常用户是
     * 拒绝服务攻击面而不是防护。50 次仍能拦住大规模分布式撞库（见类注释
     * 「残余风险」一段），且不会让攻击者零成本锁死他人账号。
     */
    private const ACCOUNT_RATE_LIMIT_WINDOW = 900;
    private const ACCOUNT_RATE_LIMIT_MAX    = 50;

    /**
     * 注册限流（防批量注册，前台版新增，后台无对应物）：同一 IP 1 小时内最多
     * 注册 10 个账号。只按 IP 维度计数，不做账号维度（账号还不存在，没有
     * 账号维度可言），且不因注册成功而退还——每一次成功注册都应该真实计入
     * 配额，这与登录限流"成功了就不该继续占着失败配额"的语义不同。
     */
    private const REGISTER_RATE_LIMIT_WINDOW = 3600;
    private const REGISTER_RATE_LIMIT_MAX    = 10;

    /**
     * v10 前台登录限流（任务包 PS，`api\User::_checkLoginRateLimit()` :1174-1195）：只有
     * 「每个 IP 每 60 秒最多 10 次登录尝试」这一层，`login`/`login_or_register` 共用；计数
     * 不论成败（成功不退还）；已达上限时拒绝且**不**续期，放行的每次尝试都把窗口续到 60 秒
     * （`cache($key, $count + 1, $window)`）。v11 早先自加的账号+IP、纯账号、IP 900 秒 30 次
     * 三个维度与注册 IP 小时限流改为可选（`user.strict_rate_limit`，默认关闭 = v10）。
     */
    private const V10_LOGIN_IP_LIMIT  = 10;
    private const V10_LOGIN_IP_WINDOW = 60;

    /**
     * v10 `_checkLoginRateLimit()` 的原子版：KEYS[1] = 计数键，ARGV[1] = 上限，ARGV[2] = 窗口秒数。
     * 计数已达上限返回 -1（不改动、不续期）；否则 +1 并把 TTL 重设为窗口，返回新计数。
     */
    private const V10_LOGIN_LIMIT_LUA = <<<'LUA'
        local c = tonumber(redis.call('GET', KEYS[1]) or '0')
        if c >= tonumber(ARGV[1]) then
            return -1
        end
        c = redis.call('INCR', KEYS[1])
        redis.call('EXPIRE', KEYS[1], ARGV[2])
        return c
        LUA;

    /**
     * 固定窗口原子计数：INCR，若这次 INCR 是本窗口第一次（返回值为 1）才设置 TTL。
     * KEYS[1] = 计数器 key，ARGV[1] = 窗口秒数。返回新计数值。
     * 与 AdminAuthService 的同名脚本逐字一致（同一种正确做法，独立维护一份，
     * 不抽公共基类——见类注释）。
     */
    private const INCR_FIXED_WINDOW_LUA = <<<'LUA'
        local count = redis.call('INCR', KEYS[1])
        if count == 1 then
            redis.call('EXPIRE', KEYS[1], ARGV[1])
        end
        return count
        LUA;

    /**
     * 原子失效反向索引集合里的每一个 token（阶段 7B 返工 P2，协调者裁定）：
     * SMEMBERS 读出全部哈希、逐个拼出真实 token key 并 DEL、最后 DEL 索引
     * 集合本身，一次 EVAL 内完成，不会在"删了一半 token 但索引集合还没删"
     * 或反过来的中间状态被别的请求看到。
     *
     * KEYS[1] = 索引集合 key（已带缓存前缀）。
     * ARGV[1] = 真实 token key 的前缀（已带缓存前缀，形如 `cmsai:auth:user:`）——
     * `tokenKey()`/`addToTokenIndex()` 里真实 token key 就是这个前缀直接拼
     * 上 sha256 哈希，Lua 端用同一套拼法复原，不需要在 Redis 里另存一份
     * 映射。返回值是被摘除的 token 数，供测试断言用，不是本方法必需。
     */
    private const INVALIDATE_ALL_TOKENS_LUA = <<<'LUA'
        local hashes = redis.call('SMEMBERS', KEYS[1])
        for _, hash in ipairs(hashes) do
            redis.call('DEL', ARGV[1] .. hash)
        end
        redis.call('DEL', KEYS[1])
        return #hashes
        LUA;

    /**
     * 原子退还：key 存在且当前值 > 0 才 DECR；不改 TTL，不因退还本身把 key
     * 创建出来。
     * KEYS[1] = 计数器 key。
     */
    private const REFUND_FIXED_WINDOW_LUA = <<<'LUA'
        local value = redis.call('GET', KEYS[1])
        if value and tonumber(value) > 0 then
            redis.call('DECR', KEYS[1])
        end
        return 0
        LUA;

    /**
     * 账号不存在时用来做 password_verify 的固定假哈希（时序侧信道防护：
     * 账号不存在/已禁用/待激活时如果跳过 password_verify，耗时会比真实校验
     * 短几十毫秒，足以被用来探测账号是否存在）。cost 与
     * `password_hash(..., PASSWORD_DEFAULT)` 当前默认 cost 一致（与
     * AdminAuthService 同款断言，见 tests/Feature/UserAuthHttpTest.php）。
     * 内容是任意固定口令的 password_hash() 结果，与真实账号无关，本身不是
     * 秘密；独立生成、不与 AdminAuthService::DUMMY_PASSWORD_HASH 复用同一个
     * 常量（各自独立维护）。
     */
    private const DUMMY_PASSWORD_HASH = '$2y$10$MBXzUEKwxPs6dxKJybW7oelKTO0tdFYUqucleZjJ2lMP.9sAHMAba';

    /**
     * 风控日志 `user_access_log.action` 里本类会写入的三个取值（阶段 7「用户
     * 与账号」计划任务包 7B v11 取舍 10）。列注释里还留了 play/down/fav/…
     * 等其它模块日后各自写入的取值，本类只认这三个。
     */
    private const ACCESS_LOG_LOGIN      = 'login';
    private const ACCESS_LOG_LOGIN_FAIL = 'login_fail';
    private const ACCESS_LOG_REGISTER   = 'register';

    public function __construct(
        private readonly Cache $cache,
        private readonly UserAccessLogWriter $accessLogWriter,
        private readonly UserInviteService $userInviteService,
        private readonly HookDispatcher $hookDispatcher,
        private readonly ConfigService $configService,
        private readonly PointsLedgerService $pointsLedgerService,
        private readonly InviteMilestoneService $inviteMilestoneService,
        private readonly CaptchaService $captchaService,
        private readonly MailService $mailService,
        private readonly SmsService $smsService,
        private readonly LegacyUserAuthResolver $legacyUserAuthResolver,
        private readonly NotifyService $notifyService,
    ) {
    }

    /**
     * 阶段 19C「图形验证码与找回密码」计划新增：`$switchOn` 为 `false`
     * （开关关闭）时直接放行，不消耗验证码；为 `true` 时要求
     * `$captchaId`/`$captchaCode` 均非空且校验通过，否则抛
     * `captcha_invalid`。`user.reg_verify`/`user.login_verify`/
     * `security.admin_login_verify`/`comment.verify`/`gbook.verify` 均是
     * 这个统一口径的消费方。
     *
     * @throws ApiException captcha_invalid / captcha_service_unavailable
     */
    private function assertCaptchaIfRequired(bool $switchOn, ?string $captchaId, ?string $captchaCode): void
    {
        if (!$switchOn) {
            return;
        }

        if ($captchaId === null || $captchaId === '' || $captchaCode === null || $captchaCode === ''
                                || !$this->captchaService->verify($captchaId, $captchaCode)) {
            throw new ApiException(ErrorCode::CaptchaInvalid);
        }
    }

    /**
     * 阶段 18「部署编排」计划任务包 18V「配置逐组评估与对齐」第一批
     * （前端缺口 #6）之前，`status`/`reg_open`/`reg_status`/`reg_points`/
     * `reg_num`/`filter_words` 均硬编码为"不限制/立即可用/不送积分"。
     * 现在改为读 `config.user`，默认值取 v10 出厂值（P4 对齐，见
     * `ConfigService::SCOPES['user']` 各字段注释）。
     *
     * 阶段 19「邀请奖励与多级分佣体系」计划任务包 19I-1：`$inviter !== null`
     * 分支追加邀请注册奖励（`config.invite.invite_reg_points`，给邀请人
     * 的积分）与邀请人数里程碑判定（`InviteMilestoneService`），默认
     * 值同 v10 出厂（邀请注册奖励 10 积分、里程碑关闭）。
     *
     * 阶段 19「运维支撑与合规收尾」计划任务包 19R「注册短信/邮件验证」：
     * `$phone`/`$smsCode`/`$email`/`$mailCode` 均默认 `null`，仅
     * `config.user.reg_phone_sms`/`reg_email_sms` 开启时才生效，二者互斥
     * （`reg_phone_sms` 优先，同 v10 `elseif`），详见
     * 。校验通过后
     * 手机号/邮箱随注册事务写入 `user.phone`/`user.email`——v10 没有独立
     * 的"已验证"标记列，能写进这两列本身就代表已通过验证码核验。
     *
     * ：邀请码查无此码时静默忽略（照 v10）；`$inviteCode` 为空时 `$inviterId`（旧入口 `uid` 参数）指定邀请人。
     * `$legacyAutoRegister`：旧入口 `login_or_register` 的自动注册，照 v10 `User::loginOrRegister()`（`:530-560`）
     * 只看 `status`，不看 `reg_open`、图形码、短信/邮件码。
     *
     * @return array{token: string, expires_in: int}|array{pending: true}
     *
     * @throws ApiException too_many_requests / user_registration_disabled /
     *                       word_filter_rejected / password_too_weak /
     *                       user_name_duplicate /
     *                       user_register_ip_daily_limit_exceeded /
     *                       captcha_invalid / captcha_service_unavailable /
     *                       validation_failed / user_phone_duplicate /
     *                       user_email_duplicate / sms_verify_code_invalid /
     *                       mail_verify_code_invalid / email_host_not_allowed
     */
    public function register(
        string $name,
        string $password,
        string $ip,
        ?string $inviteCode = null,
        ?string $captchaId = null,
        ?string $captchaCode = null,
        ?string $phone = null,
        ?string $smsCode = null,
        ?string $email = null,
        ?string $mailCode = null,
        ?int $inviterId = null,
        bool $legacyAutoRegister = false,
    ): array {
        $normalizedName = trim($name);

        // v10 注册没有 IP 小时限流（只有 `reg_num` 当天同 IP 注册数上限，见下）；本限流
        // 是 v11 额外加的，仅 `user.strict_rate_limit` 打开时生效（任务包 PS）。
        if ($this->strictRateLimit()) {
            $registerKey   = self::registerRateLimitKey($ip);
            $registerCount = $this->incrementFixedWindow($registerKey, self::REGISTER_RATE_LIMIT_WINDOW);

            if ($registerCount > self::REGISTER_RATE_LIMIT_MAX) {
                throw $this->tooManyRequests($registerKey);
            }
        }

        /** @var array{status: bool, reg_open: bool, reg_status: bool, reg_points: int, reg_num: int, filter_words: array<int, string>, trysee: int, reg_verify: bool, login_verify: bool, reg_phone_sms: bool, reg_email_sms: bool, email_white_hosts: array<int, string>, email_black_hosts: array<int, string>} $userConfig */
        $userConfig = $this->configService->get('user');

        // `status`/`reg_open`：会员模块/注册总开关，语义在 v10 完全重叠
        // （两个键同时存在、同时生效），这里同样要求两者都为 true 才放行。
        if (!$userConfig['status'] || (!$legacyAutoRegister && !$userConfig['reg_open'])) {
            throw new ApiException(ErrorCode::UserRegistrationDisabled);
        }

        // 阶段 19C「图形验证码与找回密码」计划新增：`reg_verify` 默认
        // `false`（保持现状）；开启时同 v10 顺序（在用户名/密码等业务
        // 校验之前）先校验图形验证码。只约束本方法（站内账号密码注册），
        // OAuth 自动建号走独立代码路径，见 `ConfigService::SCOPES['user']`
        // 该字段注释。
        $this->assertCaptchaIfRequired(!$legacyAutoRegister && (bool) $userConfig['reg_verify'], $captchaId, $captchaCode);

        // `filter_words`：用户名过滤词，大小写不敏感子串命中即拒绝（验收
        // 口径，见 `ConfigService::SCOPES['user']` 该字段注释）。放在
        // `PasswordPolicy::validate()` 之前——用户名本身不合法时不需要
        // 再等密码强度校验才告诉调用方。
        if (self::isUsernameFiltered($normalizedName, $userConfig['filter_words'])) {
            throw new ApiException(ErrorCode::WordFilterRejected);
        }

        PasswordPolicy::validate($password);

        // 阶段 7 任务包 7D「邀请关系与用户画像」：可选 invite_code；查无此码静默忽略。
        // v10 只有 invite_code 为空时才用 uid（`User::register()` `:323-329`）。
        // v10 一次性继承规则见 UserInviteService::buildPidChain()。
        $inviter = trim((string) $inviteCode) !== ''
            ? $this->userInviteService->resolveInviter($inviteCode)
            : $this->userInviteService->resolveInviterById($inviterId ?? 0);
        $pidChain = $this->userInviteService->buildPidChain($inviter);

        // `reg_num`：同一 IP 当天注册账号数上限，`0`＝不限（v10 同源语义，
        // 见 `ConfigService::SCOPES['user']` 该字段注释「已知限制」一节——
        // 先查后插，不加锁，与既有 `REGISTER_RATE_LIMIT_MAX` 的 Valkey 固定
        // 窗口计数是两条独立防线）。放在插入前，避免产生"超限但已插入"的
        // 半成品。
        if ($userConfig['reg_num'] > 0) {
            $todayStart    = date('Y-m-d 00:00:00');
            $todayRegCount = Db::name('user')->where('reg_ip', $ip)->where('created_at', '>=', $todayStart)->count();

            if ($todayRegCount >= $userConfig['reg_num']) {
                throw new ApiException(ErrorCode::UserRegisterIpDailyLimitExceeded);
            }
        }

        // `reg_phone_sms`/`reg_email_sms`（阶段 19「运维支撑与合规收尾」
        // 计划任务包 19R「注册短信/邮件验证」新增，v10 事实：
        // `User::register()` 的 `if(reg_phone_sms){...} elseif(reg_email_sms)
        // {...}`——二者互斥，`reg_phone_sms` 优先，同一次注册最多校验一种
        // 验证码）。先查重复（`assertPhoneAvailable()`/`assertEmailAvailable()`）
        // 再消耗验证码（同 `UserFindPasswordService::resetByCode()` 既定
        // 顺序）：避免在请求必然因手机号/邮箱重复而失败时，仍白白消耗用户
        // 仅有的一次验证码额度。校验通过后的手机号/邮箱写入下方 `$row`，
        // v10 没有独立"已验证"标记列，能落库到这两列本身就代表已通过核验。
        $verifiedPhone = '';
        $verifiedEmail = '';
        // 自动注册不校验短信/邮件码（v10 `loginOrRegister()`）。
        if (!$legacyAutoRegister && $userConfig['reg_phone_sms']) {
            $phoneValue = trim((string) $phone);
            $codeValue  = trim((string) $smsCode);
            if ($phoneValue === '' || $codeValue === '') {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            $this->assertPhoneAvailable($phoneValue);
            $this->smsService->verifyCode($phoneValue, SmsService::SCENE_REGISTER, $codeValue);
            $verifiedPhone = $phoneValue;
        } elseif (!$legacyAutoRegister && $userConfig['reg_email_sms']) {
            $emailValue = trim((string) $email);
            $codeValue  = trim((string) $mailCode);
            if ($emailValue === '' || $codeValue === '') {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            // 验收退回项：`email_white_hosts`/`email_black_hosts`（同 v10
            // `check_msg()` 里的位置——早于验证码/重复占用检查），见
            // `ConfigService::SCOPES['user']` 该两字段注释、
            // `EmailHostPolicy` 类文档。
            EmailHostPolicy::assertAllowed($emailValue, $userConfig['email_white_hosts'], $userConfig['email_black_hosts']);
            $this->assertEmailAvailable($emailValue);
            $this->mailService->verifyCode($emailValue, MailService::SCENE_REGISTER, $codeValue);
            $verifiedEmail = $emailValue;
        }

        // 独立审核第一轮 P2.12 在 app\common\model\Type::createRow() 记录的
        // ThinkORM 坑同样适用于这里：`getBaseOptions()` 显式声明了 `schema`
        // （避免隐式 `SHOW FULL COLUMNS`），`Model::save()` insert 成功后紧接着
        // 调用的 `getAutoInc()` 如果命中字段信息尚未缓存，会现场发一次
        // `SHOW FULL COLUMNS`，这条查询变成连接上"最近一条"查询，
        // `lastInsertId()` 只反映最近一条查询而非最近一条 INSERT，于是
        // `$model->id` 回填成 null。换成 `Db::name('user')->insertGetId()`——
        // 它的插入路径先取 `lastInsertId()` 再调 `getAutoInc()`，顺序相反，
        // 天然不受这个坑影响；拿到 id 后再 find() 读回一条干净的模型实例。
        $now = date('Y-m-d H:i:s');
        $row = [
            'name'     => $normalizedName,
            'password' => password_hash($password, PASSWORD_DEFAULT),
            'random'   => bin2hex(random_bytes(16)),
            // `reg_status`：默认 true（现状：注册即 status=1，立即可用）；
            // false 时新账号落 status=0（待激活，与 `UserAuthService` 类
            // 文档"三态"既定语义一致），不会被 `login()` 放行，本方法结尾
            // 也不签发 token，见下方 `pending` 分支。
            'status' => $userConfig['reg_status'] ? 1 : 0,
            // `reg_num` 计数与既有 `REGISTER_RATE_LIMIT_*` 限流用的是同一个
            // 经 `ClientIp::resolve()` 解析过的 `$ip` 参数（`Auth::register()`
            // 传入），不另起一套 IP 解析逻辑。
            'reg_ip'     => $ip,
            'phone'      => $verifiedPhone,
            'email'      => $verifiedEmail,
            'pid'        => $pidChain['pid'],
            'pid_2'      => $pidChain['pid_2'],
            'pid_3'      => $pidChain['pid_3'],
            'created_at' => $now,
            'updated_at' => $now,
        ];

        // 新会员写入、邀请人 invite_count +1、注册赠送积分必须同生共死
        // （v11 取舍第 4 条：涉及关系的写入同步完成，不走异步缓冲；积分是
        // 钱，本就必须请求内同步事务落库，见 `PointsLedgerService` 类
        // 文档）。DuplicateException 在事务闭包内捕获并转换成业务错误码
        // （同 KlassService::rename() 既有写法），由 Db::transaction() 负责
        // 回滚再把 ApiException 向外抛出——建号失败时事务整体回滚，
        // `PointsLedgerService::record()` 根本不会被调用，自然不会发出
        // 积分。`record()` 内部自带一层 `Db::transaction()`，与这里的外层
        // 事务经 savepoint 正确嵌套（`vendor/topthink/think-orm` 的
        // `PDOConnection::startTrans()` 按 `transTimes` 计数，非 0 时用
        // `SAVEPOINT` 而不是重新 `beginTransaction()`），仓库内已有
        // `CashService::approve()` 调 `PointsLedgerService::settleFrozen()`
        // 的同款嵌套先例，不是本次新引入的用法。
        $id                    = 0;
        $inviteRewardPoints    = 0;
        $grantedMilestoneTiers = [];
        Db::transaction(function () use ($row, $inviter, $userConfig, &$id, &$inviteRewardPoints, &$grantedMilestoneTiers): void {
            try {
                $id = (int) Db::name('user')->insertGetId($row);
            } catch (DuplicateException) {
                // 并发唯一性保证靠 `uk_name` 唯一索引兜底（计划裁定：不要只靠
                // 先查后插）——两个并发请求都可能查到"名字未被占用"，都尝试插入，
                // 第二个会被 MySQL 拒绝（1062，think-orm 转成 DuplicateException），
                // 直接映射成业务错误码，不让它冒泡成未捕获异常。
                throw new ApiException(ErrorCode::UserNameDuplicate);
            }

            // ：注册即生成邀请码（v10 `User::register()` `:325` 插入后紧接着 `generateUniqueInviteCode()`）。
            $this->userInviteService->assignCode($id);

            if ($inviter !== null) {
                $this->userInviteService->creditInviteCount($inviter->id);

                // 阶段 19「邀请奖励与多级分佣体系」计划任务包 19I-1（设计
                // 文档第 4.3.1 节）：邀请注册奖励（给邀请人的，不是给新
                // 会员自己的——`reg_points` 才是给新会员的）+ 邀请人数
                // 里程碑判定，接在同一个事务内、`creditInviteCount()` 之后。
                $inviteConfig = $this->configService->get('invite');

                if ((int) $inviteConfig['invite_reg_points'] > 0) {
                    $pointsRecord = $this->pointsLedgerService->record(
                        $inviter->id,
                        PointsBizTypeRegistry::INVITE_REGISTER,
                        // 幂等键含新会员自己的 id——`uk_name` 唯一索引 + 事务
                        // 保证同一个新会员只会成功插入一次，这个幂等键天然
                        // 不会被同一注册事件重复消费，不需要额外幂等保护
                        // （见设计文档第 4.3.1 节）。
                        'invitee:' . $id,
                        (int) $inviteConfig['invite_reg_points'],
                        (string) $id,
                        '邀请注册奖励',
                    );
                    if (!$pointsRecord['idempotent_replay']) {
                        $inviteRewardPoints = (int) $inviteConfig['invite_reg_points'];
                    }
                }

                if ((bool) $inviteConfig['milestone_status']) {
                    $grantedMilestoneTiers = $this->inviteMilestoneService->applyIfEligible(
                        $inviter->id,
                        (string) $inviteConfig['milestone_tiers'],
                    );
                }
            }

            // `reg_points===0` 时刻意跳过——`PointsLedgerService::record()`
            // 对 `$delta===0` 会抛 `validation_failed`（语义上"不送积分"本
            // 就不该产生一笔台账），见 `ConfigService::SCOPES['user']`
            // `reg_points` 字段注释。`idempotencyKey` 用固定字符串
            // `'register'`——同一个 `$uid` 只会注册一次，`bizType`+`uid`+
            // 这个固定串已经唯一，不需要再拼时间戳之类的可变值。
            if ($userConfig['reg_points'] > 0) {
                $this->pointsLedgerService->record(
                    $id,
                    PointsBizTypeRegistry::USER_REGISTER,
                    'register',
                    $userConfig['reg_points'],
                    (string) $id,
                    '注册赠送积分',
                );
            }
        });

        /** @var User|null $user */
        $user = User::find($id);

        if ($user === null) {
            // 理论上到不了：insertGetId() 成功返回的 id 紧接着 find() 应该总能
            // 读到；真出现说明连接/事务状态有更深的问题，不静默吞掉。
            throw new \RuntimeException('user row missing immediately after insert: id=' . $id);
        }

        if ($inviter !== null) {
            $this->notifyInviteRewards($inviter->id, $inviteRewardPoints, $grantedMilestoneTiers);
        }

        // ：`config.user.reg_points > 0` 且注册事务成功后，给新注册
        // 用户发一条定向站内通知（对齐 notifyInviteRewards 的兜底：发送失败
        // 不挡注册）。href 为空——kanju 未实现 /user/plog，该通知纯展示不可点。
        if ($userConfig['reg_points'] > 0) {
            $this->notifyRegisterPoints($user->id, (int) $userConfig['reg_points']);
        }

        $this->logAccess(self::ACCESS_LOG_REGISTER, $user->id, $user->name, $ip);

        // 钩子点"用户注册后"（阶段 18「插件体系」计划任务包 18A）：纯
        // 通知式，插件返回值被忽略。放在事务外——插入用户行的事务只包住
        // 插入+邀请人计数+积分发放三步，这里是唯一确定注册成功之后的位置。
        $this->hookDispatcher->notify(PluginRegistry::HOOK_USER_AFTER_REGISTER, ['id' => $user->id, 'name' => $user->name]);

        // `reg_status=false` 时新账号 status=0（待激活），不满足 login()
        // "必须恰好等于 1" 的放行条件——同 v10 `reg()` 成功后紧接着自动
        // 登录、但 `login()` 的 `user_status=1` 查询条件命中不到刚创建的
        // 待审账号、自动登录失败的既有行为，只是 v11 用响应体显式
        // `pending: true` 表达（账号创建本身是成功的，不套用任何错误码），
        // 不签发 token。待审账号由管理员经既有 `PUT /admin/users/{id}/
        // status`（或 `batch-status`）改成 1 才能登录。
        if ($user->status !== 1) {
            return ['pending' => true];
        }

        return $this->issueToken($user);
    }

    /**
     * ：照 v10 `User::sendInviteRewardNotify()`，邀请注册奖励和各
     * 个已到账阶梯分别写消息中心“活动”通知。调用点固定在注册事务提交后；
     * 每条通知独立兜底，某一档失败时后续档位仍会继续尝试，注册主流程不受
     * 影响。
     *
     * @param array<int, array{count: int, group_id: int, duration: string, group_name: string, points: int}> $grantedTiers
     */
    private function notifyInviteRewards(int $inviterId, int $regPoints, array $grantedTiers): void
    {
        if ($regPoints > 0) {
            try {
                $this->notifyService->send(
                    $inviterId,
                    NotifyTypeRegistry::TYPE_SYSTEM_ACTIVITY,
                    (string) lang('notify.invite_reg_title'),
                    str_replace('{points}', (string) $regPoints, (string) lang('notify.invite_reg_content')),
                    '/user/invite',
                );
            } catch (Throwable $e) {
                Log::record(sprintf('邀请注册奖励通知发送失败 uid=%d: %s', $inviterId, $e->getMessage()), 'error');
            }
        }

        foreach ($grantedTiers as $tier) {
            try {
                $parts = [];
                if ($tier['group_id'] > 0 && $tier['duration'] !== '') {
                    $parts[] = str_replace(
                        ['{group}', '{duration}'],
                        [
                            $tier['group_name'],
                            (string) lang('notify.invite_reward_duration_' . $tier['duration']),
                        ],
                        (string) lang('notify.invite_reward_vip'),
                    );
                }
                if ($tier['points'] > 0) {
                    $parts[] = str_replace(
                        '{points}',
                        (string) $tier['points'],
                        (string) lang('notify.invite_reward_points'),
                    );
                }
                if ($parts === []) {
                    continue;
                }

                $this->notifyService->send(
                    $inviterId,
                    NotifyTypeRegistry::TYPE_SYSTEM_ACTIVITY,
                    (string) lang('notify.invite_reward_title'),
                    str_replace(
                        ['{count}', '{rewards}'],
                        [(string) $tier['count'], implode((string) lang('notify.invite_reward_sep'), $parts)],
                        (string) lang('notify.invite_reward_content'),
                    ),
                    '/user/invite',
                );
            } catch (Throwable $e) {
                Log::record(sprintf(
                    '邀请阶梯奖励通知发送失败 uid=%d tier=%d: %s',
                    $inviterId,
                    $tier['count'],
                    $e->getMessage(),
                ), 'error');
            }
        }
    }

    /**
     * ：`config.user.reg_points > 0` 且注册事务成功后，给新注册
     * 用户发一条定向站内通知，正文写清赠送数量与到账含义。v10 没有此通知
     * （本 issue 为 v11 新增），href 传空串——kanju 未实现 `/user/plog`，
     * 该通知在侧栏/抽屉内纯展示、不可点。失败只记日志不挡注册（对齐
     * `notifyInviteRewards()` 的兜底口径）。
     */
    private function notifyRegisterPoints(int $userId, int $points): void
    {
        try {
            $this->notifyService->send(
                $userId,
                NotifyTypeRegistry::TYPE_POINTS_REGISTER,
                (string) lang('notify.register_points_title'),
                str_replace('{points}', (string) $points, (string) lang('notify.register_points_content')),
                '',
            );
        } catch (Throwable $e) {
            Log::record(sprintf('注册赠分通知发送失败 uid=%d: %s', $userId, $e->getMessage()), 'error');
        }
    }

    /**
     * `POST /api/auth/register/check`：注册表单实时预检（阶段 19「运维
     * 支撑与合规收尾」计划任务包 19C「图形验证码与找回密码」新增，v10
     * 事实：`User::regcheck()`）。不落库、不产生任何副作用（`type=captcha`
     * 的校验会消耗该验证码的一次性额度，同 `POST /api/verify/check`）。
     * 通过时正常返回，不通过时抛出对应错误码，controller 只需转发异常。
     *
     * @throws ApiException validation_failed / user_name_duplicate /
     *                       user_email_duplicate / captcha_invalid /
     *                       captcha_service_unavailable
     */
    public function registerCheck(string $type, string $value, ?string $captchaId): void
    {
        $normalizedValue = trim($value);

        match ($type) {
            'name'    => $this->assertNameAvailable($normalizedValue),
            'email'   => $this->assertEmailAvailable($normalizedValue),
            'captcha' => $this->assertCaptchaCorrect($normalizedValue, $captchaId),
            default   => throw new ApiException(ErrorCode::ValidationFailed),
        };
    }

    /**
     * `POST /api/auth/register/code`（阶段 19「运维支撑与合规收尾」计划
     * 任务包 19R「注册短信/邮件验证」新增，v10 事实：`User::reg_msg()`）：
     * 注册页发送手机/邮箱验证码，供随后 `register()` 校验，复用既有
     * `SmsService`/`MailService` 的 `SCENE_REGISTER` 场景（限频/TTL/尝试
     * 次数上限均沿用各自既有配置）。
     *
     * 要求对应开关（`config.user.reg_phone_sms`/`reg_email_sms`）已开启，
     * 未开启时统一 `validation_failed`——**这是刻意偏离 v10 的加固**：v10
     * `send_msg()` 本身不判断这两个开关（只有前端表单按开关决定是否渲染
     * 入口），照抄会把本端点变成一个不受任何开关控制的免鉴权短信/邮件
     * 转发接口，见 
     * 「与 v10 的差异」#2。
     *
     * 不检查目标手机号/邮箱是否已被注册——同 v10：真正的去重判断在
     * `register()` 插入前完成，发码阶段允许对任意手机号/邮箱发码。
     *
     * `channel=email` 时额外过 `EmailHostPolicy`（验收退回项，同 v10
     * `send_msg()` 里的位置——发码前先校验域名），未在白名单/命中黑名单
     * 时不入队，见 `ConfigService::SCOPES['user']`
     * `email_white_hosts`/`email_black_hosts` 字段注释。
     *
     * @throws ApiException validation_failed / too_many_requests /
     *                       email_host_not_allowed
     */
    public function sendRegisterCode(string $channel, string $target): void
    {
        /** @var array{reg_phone_sms: bool, reg_email_sms: bool, email_white_hosts: array<int, string>, email_black_hosts: array<int, string>} $userConfig */
        $userConfig = $this->configService->get('user');

        if ($channel === 'phone') {
            if (!$userConfig['reg_phone_sms']) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            $this->smsService->enqueueVerificationCode($target, SmsService::SCENE_REGISTER);

            return;
        }

        if ($channel === 'email') {
            if (!$userConfig['reg_email_sms']) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            EmailHostPolicy::assertAllowed($target, $userConfig['email_white_hosts'], $userConfig['email_black_hosts']);
            $this->mailService->enqueueVerificationCode($target, MailService::SCENE_REGISTER);

            return;
        }

        throw new ApiException(ErrorCode::ValidationFailed);
    }

    private function assertNameAvailable(string $name): void
    {
        /** @var User|null $existing */
        $existing = User::where('name', $name)->find();

        if ($existing !== null) {
            throw new ApiException(ErrorCode::UserNameDuplicate);
        }
    }

    private function assertEmailAvailable(string $email): void
    {
        /** @var User|null $existing */
        $existing = User::where('email', $email)->find();

        if ($existing !== null) {
            throw new ApiException(ErrorCode::UserEmailDuplicate);
        }
    }

    /**
     * 阶段 19R 新增：同 `assertEmailAvailable()`，先查后插，无唯一索引兜底
     * （`user.phone` 只有普通索引，见 `database/migrations/
     * 20260910000008_create_user_tables.php`）——与 `assertEmailAvailable()`
     * 同一类已知的 TOCTOU 窗口，不在本包内新增修复，维持既有先例的处理
     * 水位。
     *
     * @throws ApiException user_phone_duplicate
     */
    private function assertPhoneAvailable(string $phone): void
    {
        /** @var User|null $existing */
        $existing = User::where('phone', $phone)->find();

        if ($existing !== null) {
            throw new ApiException(ErrorCode::UserPhoneDuplicate);
        }
    }

    private function assertCaptchaCorrect(string $code, ?string $captchaId): void
    {
        if ($captchaId === null || $captchaId === '' || !$this->captchaService->verify($captchaId, $code)) {
            throw new ApiException(ErrorCode::CaptchaInvalid);
        }
    }

    /**
     * `config.user.filter_words` 命中判定：大小写不敏感的子串匹配（验收
     * 口径），任意一个词命中即返回 `true`。空字符串词（首尾空白裁剪后）
     * 视为无效词，跳过——避免站长误配一个空字符串项时把所有用户名都
     * 判定为命中（`mb_stripos($name, '')` 恒为 `0`，会把这条防线变成
     * 全站封杀）。
     *
     * @param array<int, string> $words
     */
    private static function isUsernameFiltered(string $name, array $words): bool
    {
        foreach ($words as $word) {
            $word = trim((string) $word);

            if ($word === '') {
                continue;
            }

            if (mb_stripos($name, $word) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{token: string, expires_in: int}
     *
     * @throws ApiException too_many_requests / invalid_credentials /
     *                       captcha_invalid / captcha_service_unavailable
     */
    public function login(
        string $name,
        string $password,
        string $ip,
        ?string $captchaId = null,
        ?string $captchaCode = null,
    ): array {
        $result = $this->loginReturningUser($name, $password, $ip, $captchaId, $captchaCode);

        return ['token' => $result['token'], 'expires_in' => $result['expires_in']];
    }

    /**
     * 同 {@see self::login()}，另返回实际登录的会员（旧入口按它签 Cookie/JWT，不再按名称重查，）。
     *
     * `$matchEmail`：登录名形如邮箱时按 `email` 查（v10 `User::login()`，`model/User.php:680-686`）。
     * `api.php/user/login_or_register` 传 false——v10 `loginOrRegister()`（`:468-479`）只按 `user_name` 查。
     * `$checkCaptcha`：同一入口传 false——v10 `loginOrRegister()` 的登录分支不校验图形码。
     *
     * @return array{token: string, expires_in: int, user: User}
     *
     * @throws ApiException too_many_requests / invalid_credentials /
     *                       captcha_invalid / captcha_service_unavailable
     */
    public function loginReturningUser(
        string $name,
        string $password,
        string $ip,
        ?string $captchaId = null,
        ?string $captchaCode = null,
        bool $matchEmail = true,
        bool $checkCaptcha = true,
    ): array {
        // 阶段 19C「图形验证码与找回密码」计划新增：`login_verify` 默认
        // `false`（保持现状）。放在方法最前面（早于查账号/限流计数），
        // 同 v10 `login()` 顺序——验证码错误的请求不应该先耗费一次账号
        // 查询与限流计数配额。
        /** @var array{login_verify: bool} $userConfigForVerify */
        $userConfigForVerify = $this->configService->get('user');
        $this->assertCaptchaIfRequired($checkCaptcha && (bool) $userConfigForVerify['login_verify'], $captchaId, $captchaCode);

        $normalizedName = trim($name);
        $strict         = $this->strictRateLimit();

        // 先查账号，再决定账号维度限流 key 怎么算——`user` 表同样用
        // utf8mb4_0900_ai_ci 排序规则（不分大小写/重音），与 AdminAuthService
        // 同一理由：直接拼原始大小写字符串会让账号维度限流被大小写绕过。
        //
        // ：v10 正则原样照搬（不带锚点，串里任意一段形如邮箱即命中）。邮箱分支照 v10 把 `status=1` 放进查询条件——
        // `email` 不唯一，同邮箱多账号时取正常账号里 id 最小的一行；名称唯一，按名称查时 status 仍在口令之后判断（见下）。
        // 限流与风控口径不变：命中会员时账号维度按会员 id 计（邮箱与名称登录同一会员共用一个桶），没命中按输入串计。
        if ($matchEmail && preg_match(self::V10_EMAIL_LOGIN_PATTERN, $normalizedName) === 1) {
            /** @var User|null $user */
            $user = User::where('email', $normalizedName)->where('status', 1)->order('id')->find();
        } else {
            /** @var User|null $user */
            $user = User::where('name', $normalizedName)->find();
        }

        if ($strict) {
            $ipKey        = self::ipRateLimitKey($ip);
            $accountIpKey = self::accountIpRateLimitKey($normalizedName, $user, $ip);
            $accountKey   = self::accountRateLimitKey($normalizedName, $user);

            $ipCount = $this->incrementFixedWindow($ipKey, self::IP_RATE_LIMIT_WINDOW);

            if ($ipCount > self::IP_RATE_LIMIT_MAX) {
                throw $this->tooManyRequests($ipKey);
            }

            $accountIpCount = $this->incrementFixedWindow($accountIpKey, self::ACCOUNT_IP_RATE_LIMIT_WINDOW);

            if ($accountIpCount > self::ACCOUNT_IP_RATE_LIMIT_MAX) {
                throw $this->tooManyRequests($accountIpKey);
            }

            $accountCount = $this->incrementFixedWindow($accountKey, self::ACCOUNT_RATE_LIMIT_WINDOW);

            if ($accountCount > self::ACCOUNT_RATE_LIMIT_MAX) {
                throw $this->tooManyRequests($accountKey);
            }
        } else {
            $this->assertV10LoginIpLimit($ip);
        }

        // 时序安全：无论账号是否存在，都要真的跑一次 password_verify（不存在时
        // 对固定假哈希跑），且先校验口令、再判 status——顺序颠倒或提前 return
        // 都会让「口令错误」与「账号不存在/待激活/已封禁」几条路径耗时产生
        // 系统性差异。
        //
        // 阶段 7 计划任务包 7E「v10 会员迁移」（v11 取舍第 6 条）：`UserStep`
        // 把 v10 无盐 md5 口令原样迁入，`password` 列因此可能是 32 位十六进制
        // 字符串而不是 `password_hash()` 产物。这里按“是否形如 32 位十六进制”
        // 分流校验方式；**时序侧信道口径不变**——md5 路径本身（`hash_equals`）
        // 是微秒级，远快于 bcrypt 的 `password_verify()`，如果 md5 账号只走
        // `hash_equals` 而不存在账号/bcrypt 账号都要跑一次真实 `password_verify()`，
        // 三条路径的响应耗时会出现系统性差异，能被用来批量探测“这个账号是不是
        // 还没登录过一次、口令仍是 v10 迁移值”。修复：md5 路径**额外**对固定
        // 假哈希跑一次 `password_verify()`（结果丢弃，只为耗时对齐），再做真正
        // 的 `hash_equals(md5($input), $stored)` 判断。
        //
        // ：v10 四种口令存储形态（bcrypt / md5 / md5(htmlspecialchars(urldecode(trim()))) / 明文）统一由
        // `LegacyPasswordVerifier` 校验，旧形态路径同样对固定假哈希多跑一次 `password_verify()` 对齐耗时。
        $hashToVerify  = $user !== null ? (string) $user->password : self::DUMMY_PASSWORD_HASH;
        $isLegacy      = $user !== null && LegacyPasswordVerifier::needsRehash($hashToVerify);
        $passwordValid = LegacyPasswordVerifier::verify($password, $hashToVerify);

        // user.status 三态：0=待激活 1=正常 2=封禁。这里用「必须恰好等于 1」
        // 才放行，不是 admin 那种二态下「排除某个特定禁用值」的写法——如果
        // 照搬成类似 `$user->status === 2`（只挡封禁）这类判断，会让待激活
        // 账号（0）意外通过登录，是三态与二态语义不同的地方（计划明确警示）。
        if ($user === null || !$passwordValid || $user->status !== 1) {
            // 阶段 7B 风控日志：仍记规范化后的用户名——这条日志本身就是给
            // "这个用户名被反复尝试"这类风控场景看的。：`user_id` 恒记
            // 0（v10 `UserAccessLog.php:124-130`），账号存在也不记真实 id，否则
            // 攻击者能把自己的 IP 关联到受害者账号名下污染关联研判。
            $this->logAccess(self::ACCESS_LOG_LOGIN_FAIL, 0, $normalizedName, $ip);

            throw new ApiException(ErrorCode::InvalidCredentials);
        }

        // 阶段 7E：旧形态口令校验通过后立即重写为 password_hash() 格式——只在
        // 这一次成功登录之后做一次，之后该账号自然走 bcrypt 分支，不会重复重写；不影响本次登录流程（不使已签发的
        // token 失效，也不需要 invalidateAllTokens()，这不是一次“改密码”事件）。
        if ($isLegacy) {
            Db::name('user')->where('id', $user->id)->update([
                'password'   => password_hash($password, PASSWORD_DEFAULT),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
        }

        $this->logAccess(self::ACCESS_LOG_LOGIN, $user->id, $user->name, $ip);

        // 严格模式：账号+IP、纯账号两个维度都整体清零（登录成功证明"这个账号／这个
        // 账号在这个 IP 上"当前不处于被撞库状态）；IP 维度只原子退还本次
        // 占用的 1 次计数，不整体清零——写法与 AdminAuthService::login() 的
        // 账号/IP 两维度处理方式一致，理由同样详见该类的类似注释。v10 默认模式
        // 成功也计数、不退还。
        if ($strict) {
            $this->store()->delete($accountIpKey);
            $this->store()->delete($accountKey);
            $this->refundFixedWindow($ipKey);
        }

        // （v10 `application/api/controller/Auth.php:361-398`，`POST api.php/auth/jwt` 凭据换 JWT）：
        // 凭据登录成功签发 token 后写 `api_token`。v11 没有单独的 JWT 端点，`POST /api/auth/login`
        // 就是同一角色（凭据换 Bearer token）；OAuth 登录不是凭据换 token，不写。节流照 v10。
        $this->accessLogWriter->record('api_token', $user->id, '', $ip);

        // ：会员登录成功写回登录统计（照 v10 `User::login()`，`model/User.php:514-520`）。
        // 只在口令/status 全部通过之后、签发 token 之前调用——失败/待激活/封禁路径已在上面抛
        // `invalid_credentials`，绝不写。`issueTokenForMemberPageBridge()` 不是新凭据登录，不走这里。
        $this->writeMemberLoginStats((int) $user->id, $ip);

        return $this->issueToken($user) + ['user' => $user];
    }

    /**
     * legacy v10 Cookie 会话进入会员中心页时，补一枚 v11 Bearer（与
     * `loginReturningUser()` 签发的 token 同方案），供前台 JS 调 `/api/user/*`。
     *
     * @return array{token: string, expires_in: int}
     */
    public function issueTokenForMemberPageBridge(User $user): array
    {
        if ($user->status !== 1) {
            throw new ApiException(ErrorCode::InvalidCredentials);
        }

        // ：本方法只是给已通过 v10 Cookie 会话进入会员中心页的会员补一枚 v11 Bearer，
        // 不是一次新的凭据登录——**不**写回 login_* / last_login_* / login_count，否则每次打开会员
        // 中心页面都会虚增 login_count 并污染 last_login_*。登录统计只由
        // `loginReturningUser()` / `issueTokenForOAuthLogin()` 在真正的登录成功时写回。
        return $this->issueToken($user);
    }

    /**
     * OAuth 登录/自动注册成功后签发登录 token（阶段 13「系统设置与外部
     * 整合」计划任务包 13D「社交登录」复用）：第三方身份已经过
     * `app\common\service\oauth\OAuthLoginService` 完整校验（含 v11 取舍 7
     * 「不自动按 email 合并已有账号」），这里不再校验口令，只做「记风控
     * 日志 + 签发 token」，与 login() 共用同一枚 `issueToken()`/`auth:user:`
     * Valkey 方案，保证 `resolveRequestUser()`/`invalidateAllTokens()` 对
     * 这批 token 的处理与站内密码登录完全一致（同一份反向索引、同一套
     * 滑动续期）。
     *
     * @return array{token: string, expires_in: int}
     *
     * @throws ApiException invalid_credentials（账号被封禁/待激活）
     */
    public function issueTokenForOAuthLogin(User $user, string $ip): array
    {
        if ($user->status !== 1) {
            throw new ApiException(ErrorCode::InvalidCredentials);
        }

        $this->logAccess(self::ACCESS_LOG_LOGIN, $user->id, $user->name, $ip);

        // ：OAuth 已绑定登录与首次 OAuth 建号登录都走这里，同
        // `loginReturningUser()` 一样在 status 校验通过后、签发 token 前写回登录统计。
        $this->writeMemberLoginStats((int) $user->id, $ip);

        return $this->issueToken($user);
    }

    /**
     * 只失效这一个 token（阶段 7B 验收：logout 只移除本 token，不影响同一
     * 会员在其它设备上的登录态）。先读出 token 对应的 user_id 才能知道要从
     * 哪个反向索引集合里摘除自己；token 本就无效（未登录/已过期）时静默
     * 返回，与登出一个不存在的会话语义一致，不抛异常。
     */
    public function logout(string $token): void
    {
        $tokenKey = self::tokenKey($token);
        $userId   = $this->store()->get($tokenKey);

        $this->store()->delete($tokenKey);

        if ($userId !== null) {
            RawRedis::run($this->store(), fn (\Redis $redis): mixed => $redis->sRem($this->store()->getCacheKey(self::tokenIndexKey((int) $userId)), hash('sha256', $token)));
        }
    }

    /**
     * 使某会员当前全部有效 token 立即失效（阶段 7「用户与账号」计划任务包
     * 7B v11 取舍 7：改密码/封禁触发）。阶段 7B 返工 P2（协调者裁定）：改用
     * `INVALIDATE_ALL_TOKENS_LUA` 一次 EVAL 原子完成"读出索引集合全部
     * 哈希→逐个 DEL 真实 token key→DEL 索引集合本身"，不再是三步分开的 PHP
     * 循环——原子性依据：Redis 对单个 Lua 脚本的执行是不可分割的（脚本运行
     * 期间不会处理其它客户端的命令），不存在"删了一半 token、索引集合还没
     * 删掉"这种会被并发请求看到的中间状态。集合里可能混有"早已自然过期但
     * 从未 logout"的陈旧哈希（`issueToken()` 类注释「清理」一节），对这些
     * 哈希执行 DEL 是安全的 no-op，不影响正确性。
     */
    public function invalidateAllTokens(int $userId): void
    {
        $store  = $this->store();
        $idxKey = $store->getCacheKey(self::tokenIndexKey($userId));
        $prefix = $store->getCacheKey('auth:user:');

        try {
            RawRedis::run($store, function (\Redis $redis) use ($idxKey, $prefix): void {
                $revoked = $redis->eval(self::INVALIDATE_ALL_TOKENS_LUA, [$idxKey, $prefix], 1);
                if (!is_int($revoked) || $revoked < 0) {
                    throw new RedisCommandException('会员 token 撤销命令返回无效结果');
                }
            });
        } catch (RedisException|RedisCommandException $e) {
            throw new ApiException(ErrorCode::DependencyUnavailable, null, ['Retry-After' => '3']);
        }
    }

    /**
     * 解析并缓存当前请求的鉴权结果，一次请求内多次调用只做一次 Valkey 查找 +
     * 滑动续期。与 AdminAuthService::resolveRequestAdmin() 共用
     * `$request->authUser`/`$request->authResolved` 这两个 Request 属性
     * （其类型本就是 `mixed`/泛用设计，注释早已预留"阶段 6/7 前台会员鉴权
     * 实现后可能是别的模型"——见 app\Request 的属性注释）：同一次请求只会
     * 经过 admin 或 api 其中一个应用的鉴权中间件，不会同时解析出 Admin 与
     * User 两种结果，复用该属性不会互相踩踏。
     */
    public function resolveRequestUser(Request $request): ?User
    {
        if ($request->authResolved) {
            return $request->authUser instanceof User ? $request->authUser : null;
        }

        $token = self::bearerToken($request);
        $user  = $token === null ? null : $this->findUserByToken($token);

        $request->authUser     = $user;
        $request->authResolved = true;

        return $user;
    }

    /**
     * 会员**页面渲染**用的登录态解析（原裁定清单第 15 条，会员页整页登录态照
     * v10）：先走 `resolveRequestUser()`（Bearer）；请求没带 Bearer 头时再读
     * 登录/注册额外下发的页面 Cookie（`MemberPageCookie`），经同一个
     * `findUserByToken()` 校验——Cookie 与 Bearer 是同一个 token、同一份
     * Valkey 记录，logout/改密/封禁对它同样立即生效。带了 Bearer 头（哪怕
     * 无效）就不回落 Cookie，避免同一请求两套凭据互相掩盖。页面 Cookie 也无效时再认 v10 登录 Cookie。
     *
     * **只允许页面渲染路径调用**（`MemberPageGuard`、登录/注册页的已登录
     * 跳转）。`/api/*` 的 `UserAuth` 中间件与其它 API 控制器一律用
     * `resolveRequestUser()`，不读 Cookie（防 CSRF 扩面）。
     */
    public function resolvePageUser(Request $request): ?User
    {
        $user = $this->resolveRequestUser($request);

        if ($user !== null || self::bearerToken($request) !== null) {
            return $user;
        }

        $token = MemberPageCookie::token($request);
        if ($token !== null) {
            $user = $this->findUserByToken($token);
            if ($user !== null) {
                return $user;
            }
        }

        // ：Page Builder 主题的登录表单走旧入口 `api.php/user/login_or_register`，下发的是 v10 登录 Cookie
        // （`LegacyUserAuthResolver`），页面渲染同样要认它；`/api/*` 仍不读任何 Cookie。
        return $this->legacyUserAuthResolver->resolve($request);
    }

    /**
     * `api.php` 旧入口（{@see \app\common\service\user\LegacyUserAuthResolver}）额外认的 v11 凭证：`Authorization: Bearer`
     * 里的 v11 不透明 token（64 位十六进制，与 {@see resolvePageUser()} 同一份 Valkey 记录）。不是这个形状的 Bearer 一律当没有，
     * 不拿任意客户端输入去查 Valkey。
     */
    public function resolveV11BearerUser(Request $request): ?User
    {
        $bearer = self::bearerToken($request);
        if ($bearer === null || preg_match('/^[0-9a-f]{64}$/', $bearer) !== 1) {
            return null;
        }

        return $this->findUserByToken($bearer);
    }

    /**
     * 同上，另认 v11 页面 Cookie（{@see MemberPageCookie::token()}）。Cookie 是浏览器自动携带的凭证，与 v10 Cookie 三件套同等对待：
     * 旧入口的写操作照旧按「不是 Bearer JWT 就校验 CSRF」处理（`LegacyCsrfGuard`），本方法不放宽这一点。
     */
    public function resolveLegacyG1User(Request $request): ?User
    {
        $user = $this->resolveV11BearerUser($request);
        if ($user !== null) {
            return $user;
        }

        $pageToken = MemberPageCookie::token($request);

        return $pageToken === null ? null : $this->findUserByToken($pageToken);
    }

    /**
     * 解析 `Authorization: Bearer <token>` 请求头；方案名大小写不敏感
     * （与 AdminAuthService::bearerToken() 同款实现，独立维护一份）。
     */
    public static function bearerToken(Request $request): ?string
    {
        $header = $request->header('Authorization');

        if (!is_string($header) || $header === '') {
            return null;
        }

        if (preg_match('/^Bearer\s+(.+)$/i', $header, $matches) !== 1) {
            return null;
        }

        $token = trim($matches[1]);

        return $token === '' ? null : $token;
    }

    /**
     * 签发一个新 token 并写入 Valkey（注册/登录共用最后一步），同时把
     * token 的哈希登记进该会员的反向索引集合 `auth:user:idx:<user_id>`
     * （阶段 7「用户与账号」计划任务包 7B）——`invalidateAllTokens()` 靠
     * 这个集合找出"这个会员当前签发过的全部 token"，一次改密/封禁使全部
     * 设备登录态失效。
     *
     * **清理**：集合本身不设固定 TTL（多设备各自到期时间不同，任何一个
     * 有效 token 都应该让集合继续存在），改为每次新增成员前先用 `EXISTS`
     * 逐个探测集合里已有的哈希，探测到"对应 token key 已经不存在"（自然
     * TTL 到期但从未 logout）的陈旧成员就顺手 `SREM` 掉——把清理摊到每次
     * 登录/注册上，不需要额外的定时任务，且实际每个会员同时段的成员数很
     * 小（活跃设备数量级），逐个 EXISTS 的开销可忽略。集合自身的存活时间
     * 在这里、以及每次 `findUserByToken()` 校验通过时都会用 EXPIRE 续期
     * （阶段 7B 返工 P1，协调者裁定），与真实 token 的滑动续期同步——即使
     * 某个成员的清理被跳过一轮，只要这个 token 还在被使用，集合就不会早于
     * 它本身过期，`invalidateAllTokens()` 不会漏掉仍然活跃的设备。
     *
     * @return array{token: string, expires_in: int}
     */
    private function issueToken(User $user): array
    {
        $token = bin2hex(random_bytes(32));
        $this->store()->set(self::tokenKey($token), $user->id, self::TOKEN_TTL);

        $this->addToTokenIndex($user->id, $token);

        return ['token' => $token, 'expires_in' => self::TOKEN_TTL];
    }

    /**
     * 会员登录成功写回登录统计（，照 v10 `User::login()`，`model/User.php:514-520`，
     * 形态对齐 `AdminAuthService::login()` 的 #832 写回）：`last_login_at/ip` ← 原
     * `login_at/ip`，`login_at/ip` ← 本次，`login_count` +1。
     *
     * MySQL 单表 UPDATE 按 SET 的书写顺序求值、后面的赋值读到的是前面已更新的值，
     * 所以 last_* 必须写在 login_* 之前；单条 UPDATE 原子完成，不做「先读后写」的
     * PHP 循环，并发登录不会丢失计数。
     */
    private function writeMemberLoginStats(int $userId, string $ip): void
    {
        /** @var \think\db\Query $statsQuery */
        $statsQuery = Db::name('user');
        $statsQuery->where('id', $userId)
            ->exp('last_login_at', '`login_at`')
            ->exp('last_login_ip', '`login_ip`')
            ->exp('login_count', '`login_count` + 1')
            ->update(['login_at' => date('Y-m-d H:i:s'), 'login_ip' => $ip]);
    }

    private function addToTokenIndex(int $userId, string $token): void
    {
        $store  = $this->store();
        $idxKey = $store->getCacheKey(self::tokenIndexKey($userId));

        RawRedis::run($store, function (\Redis $redis) use ($store, $idxKey, $token): void {
            /** @var array<int, string> $existing */
            $existing = $redis->sMembers($idxKey);
            foreach ($existing as $hash) {
                if ($redis->exists($store->getCacheKey('auth:user:' . $hash)) === 0) {
                    $redis->sRem($idxKey, $hash);
                }
            }

            $redis->sAdd($idxKey, hash('sha256', $token));
            $redis->expire($idxKey, self::TOKEN_TTL);
        });
    }

    /**
     * 校验 token 并返回对应会员；无效/过期/账号被封禁/待激活一律返回
     * null，不区分原因。校验通过时用 EXPIRE 滑动续期——EXPIRE 对不存在的
     * key 是空操作，不会像 SET 那样把并发 logout 已删除的 key 重新建出来。
     */
    private function findUserByToken(string $token): ?User
    {
        $store  = $this->store();
        $userId = $store->get(self::tokenKey($token));

        if ($userId === null) {
            return null;
        }

        /** @var User|null $user */
        $user = User::find($userId);

        // 同 login() 里的三态判断：必须恰好等于 1 才继续持有有效会话——账号
        // 若在持有 token 期间被封禁（1→2），下一次请求就会在这里被拒绝，
        // 与 admin 现有的"被禁用立即失效"效果一致（旧 token 到自然过期前
        // 仍可能有效这一已知缺口不在本阶段范围，计划已注明）。
        if ($user === null || $user->status !== 1) {
            return null;
        }

        RawRedis::run($this->store(), fn (\Redis $redis): mixed => $redis->expire($store->getCacheKey(self::tokenKey($token)), self::TOKEN_TTL));

        // 阶段 7B 返工 P1（协调者裁定）：反向索引集合的 TTL 现在跟随 token
        // 本身的每一次滑动续期同步 EXPIRE，不再只在 issueToken() 签发时设置
        // 一次——修复了此前"单设备连续免登录使用超过 TOKEN_TTL 时，索引集合
        // 可能先于 token 本身过期，导致 invalidateAllTokens() 漏掉这个仍然
        // 有效的 token"的已知缺口。`(int) $userId` 与上面 `User::find()` 用的
        // 是同一个从 token key 读出的值，findUserByToken() 走到这里时已确认
        // 该会员存在且状态正常。
        RawRedis::run($this->store(), fn (\Redis $redis): mixed => $redis->expire($store->getCacheKey(self::tokenIndexKey((int) $userId)), self::TOKEN_TTL));

        return $user;
    }

    private function strictRateLimit(): bool
    {
        $cfg = $this->configService->get('user');

        return (bool) ($cfg['strict_rate_limit'] ?? false);
    }

    /**
     * v10 IP 10 次/60 秒登录限流（{@see V10_LOGIN_LIMIT_LUA}）。Valkey 不可用时同其它
     * 限流 fail-closed。
     *
     * @throws ApiException too_many_requests
     */
    private function assertV10LoginIpLimit(string $ip): void
    {
        $key   = 'ratelimit:user_login_v10:ip:' . ClientIp::rateLimitBucket($ip);
        $store = $this->store();

        try {
            /** @var int|false $count */
            $count = RawRedis::run($this->store(), fn (\Redis $redis): mixed => $redis->eval(self::V10_LOGIN_LIMIT_LUA, [$store->getCacheKey($key), (string) self::V10_LOGIN_IP_LIMIT, (string) self::V10_LOGIN_IP_WINDOW], 1));
            if ($count === false) {
                self::logFailClosed($key, 'Valkey Lua 命令返回 false，拒绝放行');

                throw new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) self::V10_LOGIN_IP_WINDOW]);
            }
        } catch (RedisException $e) {
            self::logFailClosed($key, $e->getMessage());

            throw new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) self::V10_LOGIN_IP_WINDOW]);
        }

        if ((int) $count === -1) {
            $ttl = RawRedis::run($this->store(), fn (\Redis $redis): mixed => $redis->ttl($store->getCacheKey($key)));

            throw new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) max(1, is_int($ttl) && $ttl > 0 ? $ttl : self::V10_LOGIN_IP_WINDOW)]);
        }
    }

    private function tooManyRequests(string $rateLimitKey): ApiException
    {
        $retryAfter = $this->ttl($rateLimitKey);

        return new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) max(1, $retryAfter)]);
    }

    /**
     * 固定窗口原子计数：本窗口第一次失败才设置 TTL，之后的失败只加计数、不
     * 重置窗口；INCR 与「是否首次」的判断在 Redis 端一次 Lua 脚本内完成，
     * 校验口令之前就能拿到准确计数，不给并发请求留下绕过窗口的空子。
     */
    /**
     * 阶段 19V-3：Valkey 不可用时 fail-closed（作者裁定 2026-09-25，见
     * `SocialRateLimiter` 类文档「阶段 19V-3」一节同一裁定的完整论证）——
     * 前台注册/登录限流（IP/账号+IP/账号三个维度 + 注册 IP 维度，共用这
     * 一个方法）在 Valkey 挂起时判定为"已超限"，返回既有 429，不再让
     * `RedisException` 冒泡成 500。先查请求内短路标记
     * （`TimeoutAwareRedis::isUnavailableThisRequest()`），命中就不再触碰
     * socket 直接判定超限；否则真正尝试一次，命令级失败同样判定超限。
     *
     * @throws ApiException too_many_requests
     */
    private function incrementFixedWindow(string $key, int $window): int
    {
        $store       = $this->store();
        $prefixedKey = $store->getCacheKey($key);

        try {
            /** @var int|false $count */
            $count = RawRedis::run($this->store(), fn (\Redis $redis): mixed => $redis->eval(self::INCR_FIXED_WINDOW_LUA, [$prefixedKey, (string) $window], 1));
            if ($count === false) {
                self::logFailClosed($key, 'Valkey Lua 命令返回 false，拒绝放行');

                throw new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) $window]);
            }
        } catch (RedisException $e) {
            self::logFailClosed($key, $e->getMessage());

            throw new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) $window]);
        }

        return (int) $count;
    }

    private static function logFailClosed(string $key, string $reason): void
    {
        Log::record(
            sprintf('UserAuthService 限流计数在 Valkey 不可用时判定为已超限（fail-closed）key=%s：%s', $key, $reason),
            'warning',
        );
    }

    /**
     * 原子退还固定窗口计数器本次占用的 1 次：key 不存在时是空操作，不会
     * 创建它；key 存在但值已是 0 时同样不再往下减。不改 TTL。
     */
    private function refundFixedWindow(string $key): void
    {
        $store       = $this->store();
        $prefixedKey = $store->getCacheKey($key);

        RawRedis::run($this->store(), fn (\Redis $redis): mixed => $redis->eval(self::REFUND_FIXED_WINDOW_LUA, [$prefixedKey], 1));
    }

    private function ttl(string $key): int
    {
        $prefixedKey = $this->store()->getCacheKey($key);
        $ttl         = RawRedis::run($this->store(), fn (\Redis $redis): mixed => $redis->ttl($prefixedKey));

        return is_int($ttl) && $ttl > 0 ? $ttl : self::IP_RATE_LIMIT_WINDOW;
    }

    private function store(): Driver
    {
        return $this->cache->store('redis');
    }

    private static function tokenKey(string $token): string
    {
        return 'auth:user:' . hash('sha256', $token);
    }

    /**
     * 反向索引集合 key（阶段 7「用户与账号」计划任务包 7B v11 取舍 7）：
     * `auth:user:idx:<user_id>` -> Set，成员是该会员当前签发过的每个 token
     * 的 sha256 哈希（与 `tokenKey()` 里嵌入真实 token key 的同一段哈希，
     * 复原真实 token key 只需拼回 `auth:user:` 前缀，见
     * `invalidateAllTokens()`）。
     */
    private static function tokenIndexKey(int $userId): string
    {
        return 'auth:user:idx:' . $userId;
    }

    /**
     * 风控日志异步写入（阶段 7「用户与账号」计划任务包 7B v11 取舍 10）： 起委托
     * {@see UserAccessLogWriter}（登录/注册与购买共用同一入口，member 编码与异步缓冲见该类文档）；
     * 账号级事件没有具体内容，`mid`/`rid` 恒为 0。
     */
    private function logAccess(string $action, int $userId, string $userName, string $ip): void
    {
        $this->accessLogWriter->record($action, $userId, $userName, $ip);
    }

    /**
     * IPv6 地址聚合到 /64 再拼 key（ClientIp::rateLimitBucket()），与
     * AdminAuthService 同一理由：同一用户/同一 ISP 前缀下换着用不同 IPv6
     * 地址太常见，不聚合限流形同虚设。
     */
    private static function ipRateLimitKey(string $ip): string
    {
        return 'ratelimit:user_login:ip:' . ClientIp::rateLimitBucket($ip);
    }

    private static function registerRateLimitKey(string $ip): string
    {
        return 'ratelimit:user_register:ip:' . ClientIp::rateLimitBucket($ip);
    }

    /**
     * 账号维度限流 key（纯账号，不看 IP）：账号存在时按账号 id（与大小写/
     * 重音无关，与 DB 排序规则对同一账号的判定天然一致）；不存在时按规范化
     * 后用户名的小写形式取哈希（同一用户名的不同大小写变体共享同一计数，
     * 不给攻击者留下靠切换大小写把预算翻 N 倍的空子；哈希只是为了避免把
     * 任意用户名原样拼进 key，不是安全考虑）。与 AdminAuthService 同款写法。
     */
    private static function accountRateLimitKey(string $normalizedName, ?User $user): string
    {
        if ($user !== null) {
            return 'ratelimit:user_login:account:id:' . $user->id;
        }

        return 'ratelimit:user_login:account:' . hash('sha256', mb_strtolower($normalizedName));
    }

    /**
     * 账号+IP 组合维度限流 key（协调者裁定新增）：账号标识部分与
     * accountRateLimitKey() 同一套大小写不敏感规则，IP 部分复用
     * ClientIp::rateLimitBucket()（IPv6 聚合到 /64，理由见 ipRateLimitKey()）。
     * 两部分拼在一起，天然与纯 IP 维度、纯账号维度的计数器互不共享。
     */
    private static function accountIpRateLimitKey(string $normalizedName, ?User $user, string $ip): string
    {
        $bucket = ClientIp::rateLimitBucket($ip);

        if ($user !== null) {
            return 'ratelimit:user_login:account_ip:id:' . $user->id . ':' . $bucket;
        }

        return 'ratelimit:user_login:account_ip:' . hash('sha256', mb_strtolower($normalizedName)) . ':' . $bucket;
    }
}
