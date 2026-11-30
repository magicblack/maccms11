<?php

declare(strict_types=1);

namespace app\common\service\oauth;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\service\ConfigService;
use app\common\service\http\SafeHttpClient;
use app\common\service\UserAuthService;
use app\common\service\UserInviteService;
use app\common\util\DeadlockRetry;
use app\common\util\FormatCharGuard;
use think\db\exception\DuplicateException;
use think\facade\Db;

/**
 * 社交登录：发起授权（`GET /api/oauth/{provider}/authorize`）与回调
 * 处理（`GET /api/oauth/{provider}/callback`）（阶段 13「系统设置与外部
 * 整合」计划任务包 13D「社交登录」）。
 *
 * **v11 取舍 7（回调绝不按 email 自动合并已有账号）**：第三方返回的
 * email 未必已验证，自动合并等于把账号劫持做成功能。`callback()` 里
 * 未绑定身份查到本站已有同 email 账号时，返回 `oauth_bind_required`，
 * **不**登录进那个账号、**不**下发它的 token、**不**改它的任何字段——
 * 未绑定的第三方身份只能走两条不碰既有账号凭据的路：登录后在
 * `POST /api/user/oauth-bindings`（见 `OAuthBindingService`）显式绑定，
 * 或者（email 不冲突时）由本类直接创建一个全新账号。
 *
 * **Q2 设计判断（回调后跳去哪里）**：`state` 只关联 `provider`，不接受
 * 也不存储任何客户端指定的跳转目标——这是一个纯 JSON API，`authorize()`/
 * `callback()` 均不产生真正的 HTTP 3xx 跳转，"跳到第三方"和"回调后如何
 * 导航"都是前端路由自己的职责，接受一个来自 `state` 的目标地址只会凭空
 * 开一个开放重定向面（攻击者构造/篡改 `state` 让用户回调后跳到钓鱼站），
 * 换来的好处（省前端一次 `sessionStorage` 读写）完全不值得，因此不做。
 *
 * **Q3 设计判断（创建新账号时用户名怎么定）**：`user.name` 恒为
 * `<provider>_<16 位随机 hex>`，不使用第三方昵称拼装——第三方昵称可能
 * 重名/含控制字符/超长/为空，任何"清洗后再查重"的方案都要处理这些边界
 * 情况且仍可能在并发下撞 `uk_name`；改用与用户输入完全无关的高熵随机值
 * 从根上避免这整类问题，64 位随机数的碰撞概率可忽略不计，因此不为
 * `user.name` 这一列做重试循环（`user_oauth.uk_provider_openid` 的碰撞
 * 是真实场景——两个并发的"同一身份首次登录"请求，见
 * `createAccountJoiningRaceIfNeeded()`）。第三方昵称做截断
 * （`NICK_NAME_MAX_LENGTH`）+ `FormatCharGuard` 过滤后写入
 * `user.nick_name`（无唯一约束，仅展示用）；过滤不通过时留空而不是拒绝
 * 整个登录流程——这是第三方数据，不是用户主动提交的表单值，没有理由
 * 因为它脏就拒绝登录。
 */
final class OAuthLoginService
{
    /** 与 `app\common\service\UserProfileService::NICK_NAME_MAX_LENGTH` 一致（`user.nick_name` 列宽）。 */
    private const NICK_NAME_MAX_LENGTH = 30;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly OAuthStateStore $stateStore,
        private readonly SafeHttpClient $http,
        private readonly UserAuthService $userAuthService,
        private readonly UserInviteService $userInviteService,
    ) {
    }

    /**
     * 当前对前台可见的第三方登录方式（`GET /api/oauth/providers`，）：等价 v10 前台按 `connect.*.status`
     * 显示登录按钮。github/gitee 以「client_id 与 secret 均非空」为可用；qq/weixin 以「`*_status` 为真且 client_id 与
     * secret 均非空」为可用。只返回 provider 名，绝不含任何凭据。顺序固定：github、gitee、qq、weixin。
     *
     * @return list<string>
     */
    public function availableProviders(): array
    {
        $config = $this->configService->get('oauth');

        $filled = static fn (string $prefix): bool => (string) $config[$prefix . '_client_id'] !== '' && (string) $config[$prefix . '_client_secret'] !== '';

        $providers = [];
        if ($filled('github')) {
            $providers[] = OAuthProviderRegistry::GITHUB;
        }
        if ($filled('gitee')) {
            $providers[] = OAuthProviderRegistry::GITEE;
        }
        if ((bool) $config['qq_status'] && $filled('qq')) {
            $providers[] = OAuthProviderRegistry::QQ;
        }
        if ((bool) $config['weixin_status'] && $filled('weixin')) {
            $providers[] = OAuthProviderRegistry::WEIXIN;
        }

        return $providers;
    }

    /**
     * @return array{authorize_url: string, state: string}
     *
     * @throws ApiException oauth_provider_unsupported
     */
    public function authorize(string $provider): array
    {
        OAuthProviderRegistry::assertImplemented($provider);

        $driver = $this->makeDriver($provider);
        $state  = $this->stateStore->create($provider);

        return [
            'authorize_url' => $driver->buildAuthorizeUrl($state, $this->redirectUri($provider)),
            'state'         => $state,
        ];
    }

    /**
     * `$currentUser` 非空（v10 旧回调入口 `index.php/user/logincallback` 且请求已登录，）时照 v10
     * `User::logincallback()`（`:358-381`）改绑：该身份不论原先绑在谁名下（或没绑）都绑到当前会员，返回 `status=bound`、
     * 不签发 token。照 v10 不检查原会员是否因此失去唯一登录方式。原生 `/api/oauth/{provider}/callback` 不传它。
     *
     * @return array{status: string, created: bool, token: string, expires_in: int}
     *
     * @throws ApiException oauth_provider_unsupported / oauth_state_invalid /
     *                       oauth_exchange_failed / oauth_bind_required /
     *                       user_registration_disabled
     */
    public function callback(string $provider, string $code, string $state, string $ip, ?User $currentUser = null): array
    {
        // Q4：未实现的 provider 在 authorize 与 callback 两个入口都要拒——
        // 只挡 authorize、不挡 callback 等于只关一半门：state 校验会先于
        // 本判定失败，但这不能替代"provider 是否被支持"这条独立判断
        // （见 OAuthProviderRegistry 类文档）。
        OAuthProviderRegistry::assertImplemented($provider);

        $payload = $this->stateStore->consume($state);
        if ($payload === null || $payload['provider'] !== $provider) {
            throw new ApiException(ErrorCode::OauthStateInvalid);
        }

        $driver  = $this->makeDriver($provider);
        $profile = $driver->fetchProfile($code, $this->redirectUri($provider));

        if ($currentUser !== null) {
            $this->bindToUser($provider, $profile['openid'], (int) $currentUser->id);

            return ['status' => 'bound', 'created' => false, 'token' => '', 'expires_in' => 0];
        }

        /** @var array{uid: int|string}|null $existingBinding */
        $existingBinding = Db::name('user_oauth')
            ->where(['provider' => $provider, 'openid' => $profile['openid']])
            ->field(['uid'])
            ->find();

        if ($existingBinding !== null) {
            $user = User::find((int) $existingBinding['uid']);
            if ($user === null) {
                // 绑定行指向的会员已不存在（理论不可达：本项目没有物理删除
                // 会员的入口），不静默吞掉，交由全局异常处理兜底。
                throw new \RuntimeException('user_oauth 绑定指向的会员不存在: uid=' . $existingBinding['uid']);
            }

            return array_merge(
                ['status' => 'login', 'created' => false],
                $this->userAuthService->issueTokenForOAuthLogin($user, $ip),
            );
        }

        // v11 取舍 7：未绑定身份命中本站已有账号的 email——不自动登录/
        // 合并，引导前端走「登录后显式绑定」。只在第三方确实返回了非空
        // email 时才判定；email 为空（第三方未授权/未设置）时没有冲突
        // 可言，直接进入下面的创建新账号路径。
        if ($profile['email'] !== '' && Db::name('user')->where('email', $profile['email'])->find() !== null) {
            throw new ApiException(ErrorCode::OauthBindRequired);
        }

        // ：首次登录要新建账号，照 v10 `logincallback()` → `User::register()`（`model/User.php:219`）
        // 受会员系统总开关与注册开关约束；已绑定身份的登录（上面）不受影响，同 v10 `login()`。
        $userConfig = $this->configService->get('user');
        if (!(bool) ($userConfig['status'] ?? true) || !(bool) ($userConfig['reg_open'] ?? true)) {
            throw new ApiException(ErrorCode::UserRegistrationDisabled);
        }

        [$uid, $created] = $this->createAccountJoiningRaceIfNeeded($provider, $profile);
        if ($created) {
            // ：v10 第三方首次登录走 `User::register()`，同样生成邀请码。
            $this->userInviteService->assignCode($uid);
        }

        /** @var User|null $user */
        $user = User::find($uid);
        if ($user === null) {
            throw new \RuntimeException('刚创建/刚查到的会员 id 读不回: uid=' . $uid);
        }

        return array_merge(
            ['status' => 'login', 'created' => $created],
            $this->userAuthService->issueTokenForOAuthLogin($user, $ip),
        );
    }

    /**
     * 创建新账号并绑定第三方身份。两个并发的"同一身份首次登录"请求都会
     * 走到这里（都在上面查到"未绑定"）——真正的唯一性判定靠
     * `user_oauth.uk_provider_openid`：谁的 INSERT 先提交谁赢，另一个的
     * INSERT 触发 `DuplicateException`，事务整体回滚（含它刚插入的
     * `user` 行，不产生孤儿账号），转而查出赢家的 uid 直接登录进那个
     * 刚被创建的账号——两个并发的"首次登录"请求最终都能拿到登录态，且
     * 只产生一个新账号，不是谁赢谁登录、谁输谁报错。
     *
     * @param array{openid: string, email: string, nickname: string} $profile
     *
     * @return array{0: int, 1: bool} [uid, 是否由本次调用创建]
     */
    private function createAccountJoiningRaceIfNeeded(string $provider, array $profile): array
    {
        try {
            $uid = DeadlockRetry::run(function () use ($provider, $profile): int {
                return Db::transaction(function () use ($provider, $profile): int {
                    $now = date('Y-m-d H:i:s');

                    $uid = (int) Db::name('user')->insertGetId([
                        'name'       => $provider . '_' . bin2hex(random_bytes(8)),
                        'password'   => '',
                        'nick_name'  => self::sanitizeNickname($profile['nickname']),
                        'email'      => $profile['email'],
                        'random'     => bin2hex(random_bytes(16)),
                        'status'     => 1,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    Db::name('user_oauth')->insert([
                        'uid'        => $uid,
                        'provider'   => $provider,
                        'openid'     => $profile['openid'],
                        'created_at' => $now,
                    ]);

                    return $uid;
                });
            });

            return [$uid, true];
        } catch (DuplicateException $e) {
            $winnerUid = (int) Db::name('user_oauth')
                ->where(['provider' => $provider, 'openid' => $profile['openid']])
                ->value('uid');

            if ($winnerUid <= 0) {
                // 撞的不是 uk_provider_openid（例如 user.uk_name 的 64 位随机
                // 值巧合碰撞，概率可忽略不计）——不是本方法设计要处理的race，
                // 原样抛出交由全局异常处理兜底（Simplicity：不为不可能场景
                // 写恢复逻辑）。
                throw $e;
            }

            return [$winnerUid, false];
        }
    }

    /**
     * 行锁下查 `(provider, openid)`：已绑 `$uid` 不动；绑在别人名下就删掉那一行、给 `$uid` 新建一行（`user_oauth` 没有
     * `updated_at`，绑定关系只删除重建、不改 uid，见建表迁移）。两个并发的首次插入由 `uk_provider_openid` 兜底，
     * 输的一方重走一遍（此时能锁到赢家那一行）。
     */
    private function bindToUser(string $provider, string $openid, int $uid): void
    {
        $where = ['provider' => $provider, 'openid' => $openid];
        $bind  = function () use ($where, $uid): void {
            DeadlockRetry::run(function () use ($where, $uid): void {
                Db::transaction(function () use ($where, $uid): void {
                    /** @var array{id: int|string, uid: int|string}|null $row */
                    $row = Db::name('user_oauth')->where($where)->lock(true)->field(['id', 'uid'])->find();
                    if ($row !== null && (int) $row['uid'] === $uid) {
                        return;
                    }
                    if ($row !== null) {
                        Db::name('user_oauth')->where('id', (int) $row['id'])->delete();
                    }
                    Db::name('user_oauth')->insert($where + ['uid' => $uid, 'created_at' => date('Y-m-d H:i:s')]);
                });
            });
        };

        try {
            $bind();
        } catch (DuplicateException) {
            $bind();
        }
    }

    private static function sanitizeNickname(string $nickname): string
    {
        $trimmed = trim($nickname);
        if ($trimmed === '') {
            return '';
        }

        $truncated = mb_substr($trimmed, 0, self::NICK_NAME_MAX_LENGTH);

        return FormatCharGuard::hasDisallowedChar($truncated) ? '' : $truncated;
    }

    private function makeDriver(string $provider): OAuthDriverInterface
    {
        return OAuthProviderRegistry::make($provider, $this->configService->get('oauth'), $this->http);
    }

    private function redirectUri(string $provider): string
    {
        return OAuthRedirectUri::for($this->configService, $provider);
    }
}
