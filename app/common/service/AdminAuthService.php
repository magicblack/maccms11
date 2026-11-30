<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\cache\RawRedis;
use app\common\cache\RedisCommandException;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\Admin;
use app\common\service\auth\LegacyPasswordVerifier;
use app\common\service\captcha\CaptchaService;
use app\common\util\ClientIp;
use app\common\util\PasswordPolicy;
use app\Request;
use RedisException;
use think\Cache;
use think\cache\Driver;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * 后台管理员鉴权（规范第十章、计划决策 6；审核 P1/P2 决议见计划「实施修订」）。
 *
 * token 只存 Valkey，key `auth:admin:<sha256(token)>` → admin_id，TTL 7200 秒，
 * 每次通过 resolveRequestAdmin() 校验成功后用 EXPIRE 滑动续期——EXPIRE 对不存在
 * 的 key 是空操作，不会像 SET 那样把已 logout 删除的 key 复活。
 *
 * 登录失败计数两个维度都是固定窗口（TTL 只在窗口内第一次失败时设置，后续失败不重置，
 * 窗口从第一次失败起算，到期后整体重置）：
 * - IP：`ratelimit:admin_login:ip:<ip>`，15 分钟失败统计，供异常检测使用，不在登录处直接拒绝共享出口下的其它账号。
 * - 账号（不存在的用户名也计数，防止绕过 IP 维度枚举账号）：账号存在时用
 *   `ratelimit:admin_login:account:id:<admin_id>`（与大小写/重音无关，跟 admin
 *   表 utf8mb4_0900_ai_ci 排序规则对「同一账号」的判定一致，堵住靠切换大小写
 *   把限流预算翻倍的口子——审核第二轮 P1 决议第 1 条）；不存在时用
 *   `ratelimit:admin_login:account:<sha256(小写用户名)>`，20 次 / 15 分钟。
 * 计数用 Lua 脚本在 Redis 端原子完成「INCR + 仅首次 EXPIRE」，在校验口令之前就
 * 完成占位判断，避免并发请求在计数器更新完成前全部绕过限流直接进入
 * password_verify；登录成功后账号维度整体清零，IP 维度只原子退还本次占用的
 * 那 1 次计数（2026-09-11 计划「登录成功退还IP配额」：key 存在且值 > 0 才
 * DECR，不改 TTL，不因退还而创建 key）——IP 维度因此实际统计的是「失败次数」，
 * 同一出口 IP 上的成功登录不会消耗配额；这与账号维度「整体清零」不同，只是
 * 精确抵消这次自己的占位，不会被拿来清空这个 IP 之前别的账号留下的失败记录。
 *
 * 阶段 7「用户与账号」计划任务包 7B（v11 取舍 7：与前台 `UserAuthService`
 * 同批次补齐，两边不分叉）：`auth:admin:idx:<admin_id>`（Set）反向索引记录
 * 该管理员当前签发过的每个 token 哈希，`login()` 写入、`logout()` 摘除本
 * token、`invalidateAllTokens()`（改密码/封禁调用）一次性使全部 token 失效。
 * TTL/清理策略与前台版逐字一致，见 `addToTokenIndex()` 的注释。
 *
 * 阶段 7「用户与账号」计划任务包 7C（协调者裁定并入本包，`PUT /admin/auth/password`）：
 * 管理员自助改密码——`changePassword()`，与
 * `UserProfileService::changePassword()`（前台会员改密码，7B）同一口径：
 * 旧密码 `password_verify()` 校验 + 限流（按 `admin_id` 固定窗口 15 分钟
 * 5 次，无论校验成功与否都计数，成功改密不清零）+ `PasswordPolicy` 强度
 * 校验 + 新旧密码相同直接 422 + 成功后 `invalidateAllTokens()` 使该管理员
 * 当前全部设备的 token 立即失效。限流用的固定窗口 Lua 脚本、`tooManyRequests()`/
 * `ttl()` 辅助方法与登录限流复用同一份（本类既有）。
 */
final class AdminAuthService
{
    private const TOKEN_TTL = 7200;

    /**
     * 管理员自助改密码旧密码校验限流（阶段 7C，与
     * `UserProfileService::OLD_PASSWORD_RATE_LIMIT_*` 同一口径）：按
     * `admin_id` 固定窗口，15 分钟内最多 5 次，防止持有有效 token（如被盗/
     * 泄漏）的攻击者借本端点暴力枚举当前密码。
     */
    private const OLD_PASSWORD_RATE_LIMIT_WINDOW = 900;
    private const OLD_PASSWORD_RATE_LIMIT_MAX    = 5;

    private const IP_RATE_LIMIT_WINDOW      = 900;
    private const ACCOUNT_RATE_LIMIT_WINDOW = 900;
    private const ACCOUNT_RATE_LIMIT_MAX    = 20;

    /**
     * 固定窗口原子计数：INCR，若这次 INCR 是本窗口第一次（返回值为 1）才设置 TTL。
     * KEYS[1] = 计数器 key，ARGV[1] = 窗口秒数。返回新计数值。
     */
    private const INCR_FIXED_WINDOW_LUA = <<<'LUA'
        local count = redis.call('INCR', KEYS[1])
        if count == 1 then
            redis.call('EXPIRE', KEYS[1], ARGV[1])
        end
        return count
        LUA;

    /**
     * 原子失效反向索引集合里的每一个 token（阶段 7B 返工 P2，协调者裁定，
     * 与 `UserAuthService::INVALIDATE_ALL_TOKENS_LUA` 逐字同口径）：SMEMBERS
     * 读出全部哈希、逐个拼出真实 token key 并 DEL、最后 DEL 索引集合本身，
     * 一次 EVAL 内完成——Redis 对单个 Lua 脚本的执行不可分割（脚本运行期间
     * 不处理其它客户端命令），不存在"删了一半 token、索引集合还没删"这种
     * 会被并发请求看到的中间状态。
     *
     * KEYS[1] = 索引集合 key（已带缓存前缀）。
     * ARGV[1] = 真实 token key 的前缀（已带缓存前缀，形如 `cmsai:auth:admin:`）。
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
     * 创建出来（GET 对不存在的 key 返回 false，不会触发 DECR）。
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
     * 账号不存在时用来做 password_verify 的固定假哈希（审核 P1 决议第 3 条：
     * 时序侧信道——账号不存在/已禁用时如果跳过 password_verify，耗时会比真实
     * 校验短几十毫秒，足以被用来探测账号是否存在）。内容是任意固定口令的
     * password_hash() 结果，与真实账号无关，本身不是秘密。
     */
    private const DUMMY_PASSWORD_HASH = '$2y$10$k5R8x9GZ1o3m2N4pQ7sT8eu1c6v3W0yB5aH2j7L4nD9fK6iC1oS0O';

    public function __construct(
        private readonly Cache $cache,
        private readonly ConfigService $configService,
        private readonly CaptchaService $captchaService,
    ) {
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
        // 阶段 19C「图形验证码与找回密码」计划新增（v10 事实：
        // `app.admin_login_verify`，v10 出厂默认开启，P4 起 v11 默认同为
        // `true`，见 `ConfigService::SCOPES['security']` 该字段注释）。
        // 放在方法最前面，同 v10 `Admin::login()` 顺序——验证码错误的
        // 请求不应该先耗费一次账号查询与限流计数配额。
        /** @var array{admin_login_verify: bool} $securityConfig */
        $securityConfig = $this->configService->get('security');
        if ((bool) $securityConfig['admin_login_verify']) {
            if ($captchaId === null || $captchaId === '' || $captchaCode === null || $captchaCode === ''
                                    || !$this->captchaService->verify($captchaId, $captchaCode)) {
                throw new ApiException(ErrorCode::CaptchaInvalid);
            }
        }

        $normalizedName = trim($name);

        // 先查账号，再决定账号维度限流 key 怎么算——admin 表用
        // utf8mb4_0900_ai_ci 排序规则（不分大小写/重音），`PROBE`/`Probe`/`probe`
        // 查到的是同一行，但如果限流 key 直接拼原始大小写字符串，四种大小写
        // 会各自独立计数，等于账号维度限流形同虚设（审核第二轮 P1 决议第 1 条）。
        // 查询本身无论账号是否存在都会执行一次，不会因为「先查后限流」这个顺序
        // 变化引入新的时序侧信道。
        /** @var Admin|null $admin */
        $admin = Admin::where('name', $normalizedName)->find();

        $ipKey      = self::ipRateLimitKey($ip);
        $accountKey = self::accountRateLimitKey($normalizedName, $admin);

        // ：保留 IP 失败统计与依赖故障拒绝语义，避免共享出口的账号互相消耗登录配额。
        $this->incrementFixedWindow($ipKey, self::IP_RATE_LIMIT_WINDOW);

        $accountCount = $this->incrementFixedWindow($accountKey, self::ACCOUNT_RATE_LIMIT_WINDOW);

        if ($accountCount > self::ACCOUNT_RATE_LIMIT_MAX) {
            throw $this->tooManyRequests($accountKey);
        }

        // 时序安全：无论账号是否存在，都要真的跑一次 password_verify（不存在时
        // 对固定假哈希跑），且先校验口令、再判 status——顺序颠倒或提前 return
        // 都会让「口令错误」与「账号不存在/已禁用」两条路径耗时产生系统性差异。
        //
        // ：v10 迁入的管理员口令可能是旧形态（`v10md5$` 前缀或不带前缀的 md5），与会员同一个校验器
        // `LegacyPasswordVerifier`（照 v10 `mac_verify_password()`，旧形态路径同样对假哈希多跑一次对齐耗时），
        // 登录成功后改写成 password_hash()（v10 `Admin.php:148-150` 同样首登改写）。
        $hashToVerify  = $admin !== null ? (string) $admin->password : self::DUMMY_PASSWORD_HASH;
        $passwordValid = LegacyPasswordVerifier::verify($password, $hashToVerify);

        if ($admin === null || !$passwordValid || $admin->status !== 1) {
            throw new ApiException(ErrorCode::InvalidCredentials);
        }

        if (LegacyPasswordVerifier::needsRehash($hashToVerify)) {
            Db::name('admin')->where('id', $admin->id)->update([
                'password'   => password_hash($password, PASSWORD_DEFAULT),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
        }

        // 账号维度整体清零（这是本账号自己的计数，不影响其他账号）。
        $this->store()->delete($accountKey);

        // IP 维度只原子退还这次自己占用的 1 次计数（2026-09-11 计划「登录成功
        // 退还IP配额」），不是整体清零——同一出口 IP 15 分钟内多次成功登录不该
        // 触发 429，但也不能把这个 IP 之前别的失败尝试一并抹掉。
        //
        // 已知的窗口边界竞态（审核第一轮 P2 决议第 2 条，接受不修）：INCR 占位
        // 与这里的退还之间隔着一次 password_verify，如果这段时间恰好跨过了
        // 固定窗口的自然过期（key TTL 归零、Redis 自动删除），而同一 IP 又有
        // 别的请求先一步创建了下一个窗口的新 key，这里的 DECR 会精确落到那个
        // 新窗口而不是本次占用的旧窗口——效果是把新窗口里的 1 次失败计数顶掉。
        // 每次成功登录最多只能造成这 1 次的越界抵消（不会累积、不会被放大），
        // 且触发条件本身就很窄（登录耗时恰好跨窗口边界 + 同一 IP 并发），可接受。
        $this->refundFixedWindow($ipKey);

        // ：照 v10 `Admin::login`（`common/model/Admin.php:140-145`）写回登录统计。MySQL 单表 UPDATE 按 SET
        // 的书写顺序求值、后面的赋值读到的是前面已更新的值，所以 last_* 必须写在 login_* 之前。
        /** @var \think\db\Query $statsQuery */
        $statsQuery = Db::name('admin');
        $statsQuery->where('id', $admin->id)->exp('last_login_at', '`login_at`')->exp('last_login_ip', '`login_ip`')
            ->exp('login_count', '`login_count` + 1')->update(['login_at' => date('Y-m-d H:i:s'), 'login_ip' => $ip]);

        $token = bin2hex(random_bytes(32));
        $this->store()->set(self::tokenKey($token), $admin->id, self::TOKEN_TTL);
        $this->addToTokenIndex($admin->id, $token);

        return ['token' => $token, 'expires_in' => self::TOKEN_TTL];
    }

    /**
     * 只失效这一个 token（logout 不影响该管理员在其它设备上的登录态，同
     * `UserAuthService::logout()` 口径）。
     */
    public function logout(string $token): void
    {
        $tokenKey = self::tokenKey($token);
        $adminId  = $this->store()->get($tokenKey);

        $this->store()->delete($tokenKey);

        if ($adminId !== null) {
            RawRedis::run($this->store(), fn (\Redis $redis): mixed => $redis->sRem($this->store()->getCacheKey(self::tokenIndexKey((int) $adminId)), hash('sha256', $token)));
        }
    }

    /**
     * 使某管理员当前全部有效 token 立即失效（阶段 7「用户与账号」计划任务包
     * 7B：改密码/封禁调用）。阶段 7B 返工 P2：改用
     * `INVALIDATE_ALL_TOKENS_LUA` 一次 EVAL 原子完成，与
     * `UserAuthService::invalidateAllTokens()` 同口径，原子性依据见该脚本
     * 常量的注释。
     */
    public function invalidateAllTokens(int $adminId): void
    {
        $store  = $this->store();
        $idxKey = $store->getCacheKey(self::tokenIndexKey($adminId));
        $prefix = $store->getCacheKey('auth:admin:');

        try {
            RawRedis::run($store, function (\Redis $redis) use ($idxKey, $prefix): void {
                $revoked = $redis->eval(self::INVALIDATE_ALL_TOKENS_LUA, [$idxKey, $prefix], 1);
                if (!is_int($revoked) || $revoked < 0) {
                    throw new RedisCommandException('管理员 token 撤销命令返回无效结果');
                }
            });
        } catch (RedisException|RedisCommandException $e) {
            throw new ApiException(ErrorCode::DependencyUnavailable, null, ['Retry-After' => '3']);
        }
    }

    /**
     * 管理员自助改密码（阶段 7「用户与账号」计划任务包 7C，`PUT
     * /admin/auth/password`）。旧密码用 `password_verify()` 校验——本操作
     * 要求调用方已经是携带有效 token 的登录态（`AdminAuth` 中间件），账号
     * 是否存在已经确定，不存在 `login()` 那种"要不要跑一次 password_verify
     * 掩盖账号是否存在"的时序侧信道场景（与
     * `UserProfileService::changePassword()` 同一理由）。
     *
     * @throws ApiException too_many_requests / old_password_incorrect / validation_failed / password_too_weak
     */
    public function changePassword(Admin $admin, string $oldPassword, string $newPassword): void
    {
        $rateLimitKey   = self::oldPasswordRateLimitKey($admin->id);
        $rateLimitCount = $this->incrementFixedWindow($rateLimitKey, self::OLD_PASSWORD_RATE_LIMIT_WINDOW);

        if ($rateLimitCount > self::OLD_PASSWORD_RATE_LIMIT_MAX) {
            throw $this->tooManyRequests($rateLimitKey);
        }

        // ：旧口令可能仍是 v10 旧形态（迁移后还没登录过），与登录同一个校验器。
        if (!LegacyPasswordVerifier::verify($oldPassword, (string) $admin->password)) {
            throw new ApiException(ErrorCode::OldPasswordIncorrect);
        }

        // 新密码与旧密码相同直接 422，同 UserProfileService::changePassword()
        // 阶段 7B 返工 P3 的口径——password_verify() 只需要跑一次（若
        // $newPassword 真的等于旧密码，必然通过刚才那次校验用的哈希）。
        if (LegacyPasswordVerifier::verify($newPassword, (string) $admin->password)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        PasswordPolicy::validate($newPassword);

        Db::name('admin')->where('id', $admin->id)->update([
            'password'   => password_hash($newPassword, PASSWORD_DEFAULT),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        // 独立审核 P2：这一步失败绝不能悄悄吞掉——DB 密码已经改完，旧 token
        // 继续有效等同于改密没有真的生效，是安全事故。先记一条带 admin_id
        // 的 error 日志（`$e->getMessage()` 只可能来自 Valkey EVAL/连接失败
        // 本身的报错文本，不涉及密码），再原样抛出，让调用方看到 500。
        try {
            $this->invalidateAllTokens($admin->id);
        } catch (Throwable $e) {
            Log::record(
                sprintf('AdminAuthService::changePassword invalidateAllTokens 失败 admin_id=%d：%s', $admin->id, $e->getMessage()),
                'error',
            );

            throw $e;
        }
    }

    /**
     * 解析并缓存当前请求的鉴权结果，一次请求内多次调用只做一次 Valkey 查找 +
     * 滑动续期（审核 P2 决议第 11 条）——LangResolver（决定错误文案语言）与
     * AdminAuth 中间件（决定是否放行）都需要「当前管理员是谁」，结果存在
     * $request 上复用，不重复触发续期。
     */
    public function resolveRequestAdmin(Request $request): ?Admin
    {
        if ($request->authResolved) {
            return $request->authUser instanceof Admin ? $request->authUser : null;
        }

        $token = self::bearerToken($request);
        $admin = $token === null ? null : $this->findAdminByToken($token);

        $request->authUser     = $admin;
        $request->authResolved = true;

        return $admin;
    }

    /**
     * 解析 `Authorization: Bearer <token>` 请求头；方案名大小写不敏感
     * （审核 P2 决议第 15 条，RFC 7235 本就不区分大小写）。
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
     * 校验 token 并返回对应管理员；无效/过期/账号已禁用一律返回 null，不区分原因。
     * 校验通过时用 EXPIRE 滑动续期——EXPIRE 对不存在的 key 是空操作，不会像
     * SET 那样把并发 logout 已删除的 key 重新建出来（审核 P1 决议第 2 条）。
     */
    private function findAdminByToken(string $token): ?Admin
    {
        $store   = $this->store();
        $adminId = $store->get(self::tokenKey($token));

        if ($adminId === null) {
            return null;
        }

        /** @var Admin|null $admin */
        $admin = Admin::find($adminId);

        if ($admin === null || $admin->status !== 1) {
            return null;
        }

        RawRedis::run($this->store(), fn (\Redis $redis): mixed => $redis->expire($store->getCacheKey(self::tokenKey($token)), self::TOKEN_TTL));

        // 阶段 7B 返工 P1（协调者裁定，与 UserAuthService::findUserByToken()
        // 同口径）：反向索引集合的 TTL 现在跟随 token 本身的每一次滑动续期
        // 同步 EXPIRE，不再只在 login() 时设置一次——修复了此前"单设备连续
        // 免登录使用超过 TOKEN_TTL 时，索引集合可能先于 token 本身过期，
        // 导致 invalidateAllTokens() 漏掉这个仍然有效的 token"的已知缺口。
        RawRedis::run($this->store(), fn (\Redis $redis): mixed => $redis->expire($store->getCacheKey(self::tokenIndexKey((int) $adminId)), self::TOKEN_TTL));

        return $admin;
    }

    private function tooManyRequests(string $rateLimitKey): ApiException
    {
        $retryAfter = $this->ttl($rateLimitKey);

        return new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) max(1, $retryAfter)]);
    }

    /**
     * 固定窗口原子计数：本窗口第一次失败才设置 TTL，之后的失败只加计数、不重置
     * 窗口（审核 P2 决议第 8 条）；INCR 与「是否首次」的判断在 Redis 端一次 Lua
     * 脚本内完成，校验口令之前就能拿到准确计数，不给并发请求留下绕过窗口。
     *
     * **阶段 19V-3（作者裁定 2026-09-25）：请求内短路 + Valkey 不可用时
     * fail-closed。** `login()` 内两处直连调用（IP/账号维度）此前各自
     * `->handler()->eval()`，绕开 `TimeoutAwareRedis::guarded()`，真实
     * `docker pause` 实测端到端 9.02s（session 读 1 次 + 两个限流计数器各
     * 独立吃满一次读超时，3×3s，见  §16.7）。修法同 19V `CounterBuffer::incr()`/
     * `MetricsService::rawHandler()`（见 `TimeoutAwareRedis` 类文档「请求
     * 内短路」一节）：真正触碰 socket 之前先查
     * `isUnavailableThisRequest()`，命中就直接判定超限，不用再等一次读
     * 超时；未命中时真正尝试一次，命令级 `RedisException` 同样判定超限
     * （fail-closed，返回既有 429，不再冒泡成 500——与 `SocialRateLimiter`
     * 类文档「阶段 19V-3」一节同一裁定）。改动后 `login()` 挂起时的耗时
     * 回到单次 `read_timeout` 量级（第一次触达即短路标记，后续两处直接
     * 判定超限），不再是 3 次独立叠加。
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
            sprintf('AdminAuthService 限流计数在 Valkey 不可用时判定为已超限（fail-closed）key=%s：%s', $key, $reason),
            'warning',
        );
    }

    /**
     * 原子退还固定窗口计数器本次占用的 1 次（2026-09-11 计划「登录成功退还IP
     * 配额」）：key 不存在时是空操作，不会创建它；key 存在但值已是 0 时同样
     * 不再往下减。不改 TTL——窗口的到期时间不因退还而变化。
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
        return 'auth:admin:' . hash('sha256', $token);
    }

    /**
     * 反向索引集合 key（阶段 7「用户与账号」计划任务包 7B，与
     * `UserAuthService::tokenIndexKey()` 同口径）：
     * `auth:admin:idx:<admin_id>` -> Set，成员是该管理员当前签发过的每个
     * token 的 sha256 哈希。
     */
    private static function tokenIndexKey(int $adminId): string
    {
        return 'auth:admin:idx:' . $adminId;
    }

    /**
     * 与 `UserAuthService::addToTokenIndex()` 逐字同口径：登记本次新 token
     * 前先顺手清理集合里"对应 token key 已不存在"的陈旧成员（自然 TTL 到期
     * 但从未 logout），集合自身的 TTL 在这里、以及每次 `findAdminByToken()`
     * 校验通过时都会续期（阶段 7B 返工 P1），与真实 token 的滑动续期同步。
     */
    private function addToTokenIndex(int $adminId, string $token): void
    {
        $store  = $this->store();
        $idxKey = $store->getCacheKey(self::tokenIndexKey($adminId));

        RawRedis::run($store, function (\Redis $redis) use ($store, $idxKey, $token): void {
            /** @var array<int, string> $existing */
            $existing = $redis->sMembers($idxKey);
            foreach ($existing as $hash) {
                if ($redis->exists($store->getCacheKey('auth:admin:' . $hash)) === 0) {
                    $redis->sRem($idxKey, $hash);
                }
            }

            $redis->sAdd($idxKey, hash('sha256', $token));
            $redis->expire($idxKey, self::TOKEN_TTL);
        });
    }

    /**
     * 只读枚举当前全部处于登录失败统计窗口内的 IP 维度计数器（阶段 17「监控
     * 与安全」计划任务包 17D，`app\common\service\security\
     * AnomalyDetector::detectLoginBruteforce()` 复用——计划取舍「不引入
     * 独立的计数链路」：直接读本类已经在维护的 IP 维度限流计数器，不新起
     * 一套按 IP 计数的链路）。**只做 `SCAN`+`GET`，不做 `INCR`**，不影响
     * 既有限流语义。
     *
     * key 里的桶标识可能是 IPv4 地址原样，也可能是
     * `ClientIp::rateLimitBucket()` 给 IPv6 生成的紧凑桶标识（需要
     * `ClientIp::bucketToCidr()` 才能还原成合法 CIDR，调用方负责）。
     * 已到期被 Valkey 自动回收的窗口不会出现在 `SCAN` 结果里，天然不需要
     * 额外过滤。
     *
     * @return iterable<string, int> 桶标识 => 当前窗口内计数
     */
    public function scanLoginIpBuckets(): iterable
    {
        $store  = $this->store();
        $prefix = $store->getCacheKey(self::ipRateLimitKey(''));

        $cursor = null;
        do {
            /** @var array<int, string>|false $keys */
            $keys = RawRedis::run($store, function (\Redis $redis) use (&$cursor, $prefix): mixed {
                return $redis->scan($cursor, $prefix . '*', 100);
            });
            if ($keys === false) {
                break;
            }

            foreach ($keys as $key) {
                $value = RawRedis::run($store, fn (\Redis $redis): mixed => $redis->get($key));
                if ($value === false) {
                    continue;
                }

                yield substr($key, strlen($prefix)) => (int) $value;
            }
        } while ((int) $cursor !== 0);
    }

    /**
     * IPv6 地址聚合到 /64 再拼 key（ClientIp::rateLimitBucket()）——同一用户/
     * 同一 ISP 前缀下换着用不同 IPv6 地址太常见，不聚合限流形同虚设；IPv4
     * 不受影响，原样使用（审核第二轮 P2 决议第 4 条）。
     */
    private static function ipRateLimitKey(string $ip): string
    {
        return 'ratelimit:admin_login:ip:' . ClientIp::rateLimitBucket($ip);
    }

    /**
     * 账号维度限流 key：账号存在时按账号 id（与大小写/重音无关，与 DB
     * 排序规则对同一账号的判定天然一致）；不存在时按规范化后用户名的
     * 小写形式取哈希（同一用户名的不同大小写变体共享同一计数，不给攻击者
     * 留下靠切换大小写把 20 次预算翻 N 倍的空子；哈希只是为了避免把任意
     * 用户名原样拼进 key，不是安全考虑）。
     */
    private static function accountRateLimitKey(string $normalizedName, ?Admin $admin): string
    {
        if ($admin !== null) {
            return 'ratelimit:admin_login:account:id:' . $admin->id;
        }

        return 'ratelimit:admin_login:account:' . hash('sha256', mb_strtolower($normalizedName));
    }

    /**
     * 管理员自助改密码旧密码校验限流 key（阶段 7C），与
     * `UserProfileService::oldPasswordRateLimitKey()` 同一命名口径，独立
     * 前缀（`admin_change_password` vs `user_change_password`）互不共享计数。
     */
    private static function oldPasswordRateLimitKey(int $adminId): string
    {
        return 'ratelimit:admin_change_password:id:' . $adminId;
    }
}
