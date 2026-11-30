<?php

declare(strict_types=1);

namespace app\common\service\oauth;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\service\ConfigService;
use app\common\service\http\SafeHttpClient;
use app\common\util\DeadlockRetry;
use think\db\exception\DuplicateException;
use think\facade\Db;

/**
 * 登录态下的第三方绑定管理（阶段 13「系统设置与外部整合」计划任务包
 * 13D「社交登录」）：`POST /api/user/oauth-bindings` 显式绑定、
 * `GET /api/user/oauth-bindings` 列出本人绑定、
 * `DELETE /api/user/oauth-bindings/{id}` 解绑。
 *
 * 绑定入口与 `OAuthLoginService::callback()` 共用同一个
 * `OAuthStateStore`/驱动注册表——`state` 只关联 `provider`，不关联"这是
 * 登录流程还是绑定流程"，由客户端把回调拿到的 `code`/`state` 提交到
 * 哪个端点（`GET .../callback` 还是本类的 `bind()`）决定语义，两个入口
 * 对同一个 `state` 互斥地一次性消费（先到先得，另一个必然拿到
 * `oauth_state_invalid`），不存在"同一个 state 被两条路径分别消费一次"
 * 的情况。
 *
 * 解绑的孤岛保护（v11 取舍，同「最后一个超管不可删」的道理，见
 * `app\common\service\AdminManageService::assertSurvivesWithLock()`
 * PHPDoc）：解绑后该账号将没有任何可用登录方式（`user.password` 为空且
 * 这是最后一条 `user_oauth` 绑定）时拒绝，422
 * `oauth_last_binding_protected`；并发下两个解绑请求同时发起时，必须
 * 用「锁住该会员当前全部绑定行再判定」防止把最后两条绑定同时清空
 * （`unbind()`）。
 */
final class OAuthBindingService
{
    public function __construct(
        private readonly ConfigService $configService,
        private readonly OAuthStateStore $stateStore,
        private readonly SafeHttpClient $http,
    ) {
    }

    /**
     * @return array<int, array{id: int, provider: string, created_at: string}>
     */
    public function list(User $user): array
    {
        /** @var array<int, array{id: int|string, provider: string, created_at: string|null}> $rows */
        $rows = Db::name('user_oauth')
            ->where('uid', $user->id)
            ->order('id', 'asc')
            ->field(['id', 'provider', 'created_at'])
            ->select()
            ->toArray();

        return array_map(static fn (array $row): array => [
            'id'         => (int) $row['id'],
            'provider'   => (string) $row['provider'],
            'created_at' => (string) $row['created_at'],
        ], $rows);
    }

    /**
     * @return array{id: int, provider: string, created_at: string}
     *
     * @throws ApiException oauth_provider_unsupported / oauth_state_invalid /
     *                       oauth_exchange_failed / oauth_binding_duplicate
     */
    public function bind(User $user, string $provider, string $code, string $state): array
    {
        OAuthProviderRegistry::assertImplemented($provider);

        $payload = $this->stateStore->consume($state);
        if ($payload === null || $payload['provider'] !== $provider) {
            throw new ApiException(ErrorCode::OauthStateInvalid);
        }

        $driver      = OAuthProviderRegistry::make($provider, $this->configService->get('oauth'), $this->http);
        $redirectUri = OAuthRedirectUri::for($this->configService, $provider);
        $profile     = $driver->fetchProfile($code, $redirectUri);

        /** @var array{uid: int|string}|null $existing */
        $existing = Db::name('user_oauth')
            ->where(['provider' => $provider, 'openid' => $profile['openid']])
            ->field(['uid'])
            ->find();

        if ($existing !== null) {
            if ((int) $existing['uid'] === $user->id) {
                // 已经绑定在自己名下：幂等返回，不重复插入、不报错。
                /** @var array{id: int|string, created_at: string} $row */
                $row = Db::name('user_oauth')
                    ->where(['provider' => $provider, 'openid' => $profile['openid']])
                    ->field(['id', 'created_at'])
                    ->find();

                return ['id' => (int) $row['id'], 'provider' => $provider, 'created_at' => (string) $row['created_at']];
            }

            throw new ApiException(ErrorCode::OauthBindingDuplicate);
        }

        $now = date('Y-m-d H:i:s');

        try {
            $id = DeadlockRetry::run(function () use ($user, $provider, $profile, $now): int {
                return (int) Db::name('user_oauth')->insertGetId([
                    'uid'        => $user->id,
                    'provider'   => $provider,
                    'openid'     => $profile['openid'],
                    'created_at' => $now,
                ]);
            });
        } catch (DuplicateException) {
            // 并发下被别的请求抢先绑定同一 (provider, openid)——`uk_provider_openid`
            // 兜底，不区分抢先者是自己另一个并发请求还是别的账号，统一
            // 409（docs/contracts/conventions.md 第 9 节：不用"先查后插"当
            // 唯一的并发防线）。
            throw new ApiException(ErrorCode::OauthBindingDuplicate);
        }

        return ['id' => $id, 'provider' => $provider, 'created_at' => $now];
    }

    /**
     * @throws ApiException not_found / oauth_last_binding_protected
     */
    public function unbind(User $user, int $id): void
    {
        DeadlockRetry::run(function () use ($user, $id): void {
            Db::transaction(function () use ($user, $id): void {
                // 锁住该会员**当前全部**绑定行（不是只锁目标行）——两个并发
                // 解绑请求各自处理不同的绑定 id 时，若只锁目标行，各自的
                // SELECT 都能在对方 COMMIT 之前读到"还有另一条绑定"，于是都
                // 通过判定，最终两条绑定都被删除、该账号变成登录孤岛——同
                // `AdminManageService::assertSurvivesWithLock()` 要堵的
                // TOCTOU 竞态是同一类问题，写法照抄：`ORDER BY id` 保证并发
                // 事务以同一顺序请求这些行锁，不会因加锁顺序不同互相死锁；
                // 万一仍侥幸撞上死锁，由外层 `DeadlockRetry::run()` 重试。
                /** @var array<int, array{id: int|string}> $rows */
                $rows = Db::name('user_oauth')
                    ->where('uid', $user->id)
                    ->order('id', 'asc')
                    ->lock(true)
                    ->field(['id'])
                    ->select()
                    ->toArray();

                $lockedIds = array_map(static fn (array $row): int => (int) $row['id'], $rows);

                if (!in_array($id, $lockedIds, true)) {
                    throw new ApiException(ErrorCode::NotFound);
                }

                $remaining = array_values(array_filter($lockedIds, static fn (int $lockedId): bool => $lockedId !== $id));

                if ($remaining === []) {
                    // password 现查（不用调用方传入的、可能陈旧的 User 模型
                    // 快照），与"最后超管保护"同一纪律。
                    $password = (string) Db::name('user')->where('id', $user->id)->value('password');
                    if ($password === '') {
                        throw new ApiException(ErrorCode::OauthLastBindingProtected);
                    }
                }

                Db::name('user_oauth')->where('id', $id)->delete();
            });
        });
    }
}
