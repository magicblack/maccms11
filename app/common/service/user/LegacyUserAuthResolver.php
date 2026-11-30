<?php

declare(strict_types=1);

namespace app\common\service\user;

use app\common\model\User;
use app\common\service\ConfigService;
use app\common\service\UserAccessService;
use app\common\service\UserAuthService;
use app\common\util\LegacyJwt;
use app\Request;
use think\facade\Db;
use think\Response;

/**
 * v10 会员识别（阶段 19L「v10 旧入口兼容」计划批次四，设计文档
 *  第 4.1/4.2 节）。
 *
 * v10 `application/common/model/User.php::checkLogin()` 的 v11 重实现——
 * 不依赖 v11 `app\api\middleware\UserAuth` 中间件（那条走的是登录成功后
 * 签发一个不透明 token、服务端只在 Valkey 存 `auth:user:<sha256(token)>`
 * → `user_id` 的第三套机制，与 v10 的两套凭证互不相通），而是**独立**解析
 * 出 v10 两条路径各自携带的凭证，直接落到 v11 `user` 表：
 *
 * 1. **JWT Bearer**：`app.api_jwt_enabled`（本类对应 `legacy.jwt_enabled`）
 *    与 `app.api_jwt_secret`（`legacy.jwt_secret`，≥32 字符才生效，同 v10
 *    `JwtService::hasStrongSecret()`）都满足、且请求带
 *    `Authorization: Bearer <token>` 时，才进入这条路径——校验 HS256 签名、
 *    `exp`，解出 `sub`（`user.id`）/`rnd`，与库里 `user.random` 用
 *    `hash_equals()` 常量时间比较。
 * 2. **Cookie 三件套**（`user_id`/`user_name`/`user_check`）：
 *    `user_check` 必须等于 `md5($random-$name-$id-)`，`$random` 取自
 *    v11 `user.random` 列——该列在阶段 6 前置批次「前台会员鉴权」计划就
 *    已存在（`database/migrations/20260910000008_create_user_tables.php:54`，
 *    注释"会话/口令随机串"，直接对应 v10 `user_random`），v10 Cookie
 *    三件套的哈希校验算法可以**原样**在 v11 schema 上重放，不需要新增列，
 *    也就不存在设计文档设想的"v11 若无等价字段"这种情况——已核实字段
 *    存在，`user_check` 校验不会被削弱成"只凭 user_id 就信任"。
 *
 * **两条路径互斥优先级，与 v10 `checkLogin()` 顺序一致**：只有"JWT 路径
 * 真的处于生效状态"（开关开 + 密钥强度够 + 请求确实带了 Bearer 头）时才
 * 走 JWT 分支，此时**不再退化去看 Cookie**——校验失败就是未登录，不会因为
 * Cookie 恰好也带着而被放行（对应 v10 `if ($jwt !== '' &&
 * JwtService::isEnabled())` 这个联合条件：条件不成立时，哪怕请求带着
 * Bearer 头，也整体落到 Cookie 分支，不是"失败"）。
 *
 * 解出的 `User` 之后**不走 v11 `UserAuthService` 的 opaque token/Valkey
 * 路径**，直接把模型实例交给调用方，按 v11 既有 Service 的方法签名（多数
 * 本就接受 `User $user` 或 `int $userId`）使用。
 */
final class LegacyUserAuthResolver
{
    /** Cookie 存活时长（秒），照抄 v10 `User::login()` 的 `expire=>2592000`（30 天）。 */
    private const COOKIE_TTL = 2592000;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly UserAccessService $userAccessService,
    ) {
    }

    /**
     * 解析出当前请求对应的已登录会员；两条路径都不满足时返回 `null`
     * （游客，不是异常——是否要求登录由调用方按各自动作的既有语义决定，
     * 同 v10 `checkLogin()` 返回 `code!=1` 时各动作自行处理的既定口径）。
     */
    public function resolve(Request $request): ?User
    {
        $token = self::bearerToken($request);

        if ($token !== null && $this->jwtEnabled()) {
            /** @var array{jwt_secret: string} $cfg */
            $cfg = $this->configService->get('legacy');

            $user = $this->resolveByJwt($token, (string) $cfg['jwt_secret']);
            if ($user !== null) {
                return $user;
            }

            // 带着 Bearer、JWT 却不认：只再认一次 v11 不透明 token（同样走 Authorization 头），不回落任何 Cookie——
            // 互斥优先级照 v10 `checkLogin()`（见类文档）。否则篡改过的 JWT + 恰好带着的 Cookie 会被放行，
            // 而 `viaBearerJwt()` 又判定这是 Bearer 请求、跳过 CSRF。
            return $this->v11Auth()->resolveV11BearerUser($request);
        }

        $v11 = $this->v11Auth()->resolveLegacyG1User($request);
        if ($v11 !== null) {
            return $v11;
        }

        return $this->resolveByCookie($request);
    }

    /**
     * v10 `User::add_ulog()` 的 `$viaBearer = JwtService::bearerFromRequest()
     * !== '' && JwtService::isEnabled()`：判断本次请求是否走的是 JWT
     * Bearer 认证路径（而非 Cookie 会话），与 `resolve()` 内部选择认证
     * 分支的判断条件保持同一份实现，避免两处各自维护一份判断逻辑走偏。
     */
    /** v11 会员凭证（不透明 token）。`UserAuthService` 自身依赖本类，这里按需从容器取，避免构造期循环依赖。 */
    private function v11Auth(): UserAuthService
    {
        return app(UserAuthService::class);
    }

    public function viaBearerJwt(Request $request): bool
    {
        return self::bearerToken($request) !== null && $this->jwtEnabled();
    }

    /**
     * v10 `JwtService::isEnabled()`：开关打开且密钥 ≥32 字符（`hasStrongSecret()`）。会员识别与
     * `api.php/auth/jwt` 签发共用这一份判断。
     */
    public function jwtEnabled(): bool
    {
        /** @var array{jwt_enabled: bool, jwt_secret: string} $cfg */
        $cfg = $this->configService->get('legacy');

        return (bool) $cfg['jwt_enabled'] && strlen((string) $cfg['jwt_secret']) >= 32;
    }

    private function resolveByJwt(string $token, string $secret): ?User
    {
        $claims = LegacyJwt::decodeAndVerify($token, $secret);
        if ($claims === null) {
            return null;
        }

        /** @var User|null $user */
        $user = User::where('id', $claims['sub'])->where('status', 1)->find();
        if ($user === null) {
            return null;
        }

        $random = (string) $user->random;
        if ($random === '' || !hash_equals($random, $claims['rnd'])) {
            return null;
        }

        return $user;
    }

    /**
     * v10 `checkLogin()` 对三个 Cookie 值统一做
     * `htmlspecialchars(urldecode(trim(...)))`——现代客户端产生的 Cookie
     * 值通常不需要这层历史遗留转换，但为与 v10 逐字节一致，原样保留。
     */
    private function resolveByCookie(Request $request): ?User
    {
        $rawId    = $request->cookie('user_id');
        $rawName  = $request->cookie('user_name');
        $rawCheck = $request->cookie('user_check');

        if (!is_string($rawId) || !is_string($rawName) || !is_string($rawCheck)) {
            return null;
        }

        $id    = htmlspecialchars(urldecode(trim($rawId)));
        $name  = htmlspecialchars(urldecode(trim($rawName)));
        $check = htmlspecialchars(urldecode(trim($rawCheck)));

        if ($id === '' || $name === '' || $check === '' || !ctype_digit($id)) {
            return null;
        }

        /** @var User|null $user */
        $user = User::where('id', (int) $id)->where('name', $name)->where('status', 1)->find();
        if ($user === null) {
            return null;
        }

        $random = (string) $user->random;
        if ($random === '') {
            return null;
        }

        $expected = md5($random . '-' . $user->name . '-' . $user->id . '-');

        // 防御性单行：常量时间比较，防止逐字节时序侧信道探测出正确的
        // `user_check` 值（阶段 19L 计划批次四敏感性验证要求专门用例，
        // 见 tests/Feature/Legacy/LegacyUserAuthHttpTest.php）。
        if (!hash_equals($expected, $check)) {
            return null;
        }

        return $user;
    }

    /**
     * 登录/注册成功后签发 v10 格式 Cookie（阶段 19L 计划批次四，设计
     * §4.2「兼容层调用同一 UserAuthService 校验密码，成功后自己签 v10
     * 格式 Cookie，而不是 v11 的 opaque token」）。每次成功登录都重新
     * 生成 `random`（同 v10 `User::login()`），旧 Cookie（改密码前签发的）
     * 因此自然失效——这是 v10 协议下"改密码/重新登录使旧会话失效"的
     * 等价机制，对应 v11 opaque token 体系里的 `invalidateAllTokens()`。
     */
    public function issueLoginCookies(Response $response, User $user): Response
    {
        $random = $this->rotateRandom($user);

        $check  = md5($random . '-' . $user->name . '-' . $user->id . '-');
        $option = ['expire' => self::COOKIE_TTL];

        $groupId   = $this->userAccessService->primaryGroupId($user->id);
        $groupName = (string) Db::name('user_group')->where('id', $groupId)->value('name');

        return $response
            ->cookie('user_id', (string) $user->id, $option)
            ->cookie('user_name', $user->name, $option)
            ->cookie('group_id', (string) $groupId, $option)
            ->cookie('group_name', $groupName, $option)
            ->cookie('user_check', $check, $option)
            ->cookie('user_portrait', LegacyUserPortrait::of((string) $user->portrait), $option);
    }

    /**
     * `POST api.php/auth/jwt` 登录成功后签发 v10 格式 JWT（，v10 `Auth::jwt()` 调
     * `User::login(['set_cookie' => false])` 后 `JwtService::encode()`）：同样先换新 `random`（v10 登录恒换
     * `user_random`），不写 Cookie。`iss` 取 `legacy.jwt_iss`，trim 后为空按 `maccms`（v10 `JwtService::getIss()`）。
     *
     * @return array{token: string, ttl: int}
     */
    public function issueJwt(User $user): array
    {
        /** @var array{jwt_secret: string, jwt_ttl: int, jwt_iss: string} $cfg */
        $cfg = $this->configService->get('legacy');

        $iss = trim((string) $cfg['jwt_iss']);
        $ttl = max(300, min(2592000, (int) $cfg['jwt_ttl']));

        $random = $this->rotateRandom($user);

        return [
            'token' => LegacyJwt::encode($user->id, $random, (string) $cfg['jwt_secret'], $ttl, $iss !== '' ? $iss : 'maccms'),
            'ttl'   => $ttl,
        ];
    }

    /**
     * v10 `User::login()` 每次登录成功都换新 `user_random`（`application/common/model/User.php:727-728`），
     * 此前签发的 Cookie 与 JWT 随之失效。
     */
    private function rotateRandom(User $user): string
    {
        $random = md5((string) random_int(10000000, 99999999));

        Db::name('user')->where('id', $user->id)->update([
            'random'     => $random,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $user->random = $random;

        return $random;
    }

    /**
     * 登出：清空 v10 六个 Cookie（同 v10 `User::logout()`/
     * `api/controller/User::logout()`）。不使 `random` 失效——v10 `logout()`
     * 本身也不重置 `user_random`，只清 Cookie；这与 `issueLoginCookies()`
     * 每次登录都换新 `random` 合起来，效果等价于"旧 Cookie 一旦被换掉就
     * 再也用不了"，不需要在登出这一步额外做什么。
     */
    public function clearLoginCookies(Response $response): Response
    {
        $expired = ['expire' => -1];

        foreach (['user_id', 'user_name', 'group_id', 'group_name', 'user_check', 'user_portrait'] as $name) {
            $response = $response->cookie($name, '', $expired);
        }

        return $response;
    }

    /**
     * 解析 `Authorization: Bearer <token>`（与
     * `UserAuthService::bearerToken()` 同款实现，独立维护一份——v10 会员
     * 与 v11 会员是两套互不相通的鉴权体系，共用一个静态方法反而会让人
     * 误以为两者有耦合）。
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
}
