<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\cache\RawRedis;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\service\auth\LegacyPasswordVerifier;
use app\common\util\FormatCharGuard;
use app\common\util\PasswordPolicy;
use RedisException;
use think\Cache;
use think\cache\Driver;
use think\facade\Db;
use think\facade\Log;

/**
 * 会员中心与账号安全（阶段 7「用户与账号」计划任务包 7B）：`GET /api/auth/me`
 * 的扩展字段汇总（含只读展示 `portrait`/`portrait_thumb`）、资料修改
 * （昵称/QQ/邮箱/手机）、改密码。
 *
 * 头像上传/删除不在本类范围——阶段 19「运维支撑与合规收尾」计划任务包
 * 19M 落地在独立的 `app\common\service\UserPortraitService`（上传涉及
 * 图片重编码/对象存储/附件台账引用等一整套与"文本资料修改"不同的关注点，
 * 独立成类更清晰），本类的 `summary()` 只读取 `user.portrait`/
 * `portrait_thumb` 两列的当前值用于展示。
 */
final class UserProfileService
{
    /** 资料修改端点允许的顶层字段，未知字段一律 422（阶段 7B 验收要求）。 */
    private const PROFILE_ALLOWED_KEYS = ['nick_name', 'qq', 'email', 'phone', 'question', 'answer'];

    /** `user.question`/`answer` 列宽。 */
    private const SECURITY_QA_MAX_LENGTH = 255;

    /** 与 `user` 表对应列的 `limit` 一致，见 create_user_tables 迁移。 */
    private const NICK_NAME_MAX_LENGTH = 30;
    private const EMAIL_MAX_LENGTH     = 120;

    /**
     * QQ 号格式（实现者提案，格式与唯一性口径写进本类文档 + 契约，计划
     * 明确要求"邮箱手机不做验证"但没有免去格式校验）：纯数字，5-15 位——
     * 现网 QQ 号最短 5 位、上限远小于列宽 16；空字符串表示清空该字段。
     */
    private const QQ_PATTERN = '/^\d{5,15}$/';

    /**
     * 手机号格式：纯数字，5-20 位（列宽上限 20，未强制国际区号/11 位大陆
     * 手机号格式——v11 面向的站长可能服务海外用户，不在本阶段臆造地区限定
     * 规则）；空字符串表示清空该字段。
     */
    private const PHONE_PATTERN = '/^\d{5,20}$/';

    /**
     * 改密码旧密码校验限流（阶段 7B 返工 P2，协调者裁定）：按 `user_id`
     * 固定窗口，15 分钟内最多 5 次——防止持有有效 token（如被盗/泄漏）的
     * 攻击者借本端点暴力枚举当前密码。窗口计数在校验旧密码**之前**递增
     * （与 `UserAuthService::login()` 先占位再校验同一时序安全考量），
     * 无论本次旧密码校验成功与否都计入；成功改密**不清零**这个计数器——
     * 改密码本身不是高频操作，15 分钟 5 次的额度足够正常用户连续改密码
     * 几次都不受影响，为省一次 DEL 操作不做清零，接受"改密成功后仍占用
     * 一点点已消耗额度"这个可忽略的用户体验代价。
     */
    private const OLD_PASSWORD_RATE_LIMIT_WINDOW = 900;
    private const OLD_PASSWORD_RATE_LIMIT_MAX    = 5;

    /**
     * 固定窗口原子计数：INCR，若这次 INCR 是本窗口第一次（返回值为 1）才
     * 设置 TTL。与 `UserAuthService`/`AdminAuthService`/`PasswordUnlockService`
     * 同一种正确做法，独立维护一份（本仓库既定风格：跨域安全计数器不抽
     * 公共基类）。KEYS[1] = 计数器 key，ARGV[1] = 窗口秒数，返回新计数值。
     */
    private const INCR_FIXED_WINDOW_LUA = <<<'LUA'
        local count = redis.call('INCR', KEYS[1])
        if count == 1 then
            redis.call('EXPIRE', KEYS[1], ARGV[1])
        end
        return count
        LUA;

    /**
     * 唯一性口径（计划要求"格式与唯一性口径写契约"）：`nick_name`/`qq`/
     * `email`/`phone` 均**不做唯一性校验，允许多个账号重复**——`user` 表
     * 只给 `email`/`phone` 建了普通索引（`idx_email`/`idx_phone`，用于按
     * 值查找，不是 `unique`），且这三项本身"不做验证"（v11 取舍 8 附带
     * 结论：未经邮箱/短信通道确认归属权的联系方式，本就不适合当唯一身份
     * 使用）。唯一登录凭据仍然只有 `name`（`uk_name`），本端点不允许修改它。
     */
    public function __construct(
        private readonly UserAccessService $userAccessService,
        private readonly UserAuthService $userAuthService,
        private readonly Cache $cache,
    ) {
    }

    /**
     * 资料页的登录信息。
     *
     * @return array{reg_time: string, last_login_at: string, login_count: int, login_ip: string, login_at: string}
     */
    public function loginInfo(User $user): array
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name('user')->where('id', $user->id)->field(['created_at', 'last_login_at', 'login_count', 'login_ip', 'login_at'])->find();

        return [
            'reg_time'      => (string) ($row['created_at'] ?? ''),
            'last_login_at' => (string) ($row['last_login_at'] ?? ''),
            'login_count'   => (int) ($row['login_count'] ?? 0),
            'login_ip'      => (string) ($row['login_ip'] ?? ''),
            'login_at'      => (string) ($row['login_at'] ?? ''),
        ];
    }

    /**
     * `GET /api/auth/me` 的扩展字段（v11 取舍：主组、全部有效组、
     * `vip_end_at`、`points` 只读、`invite_code` 只读展示——生成邀请码归 7D，
     * 本方法只读取当前列值，不生成）。
     *
     * @return array<string, mixed>
     */
    public function summary(User $user): array
    {
        $groupIds       = $this->userAccessService->effectiveGroupIds($user->id);
        $primaryGroupId = $this->userAccessService->primaryGroupId($user->id);

        /** @var array<int, array{id: int|string, name: string}> $rows */
        $rows = Db::name('user_group')->whereIn('id', $groupIds)->field(['id', 'name'])->select()->toArray();

        $groups = array_map(
            static fn (array $row): array => ['id' => (int) $row['id'], 'name' => (string) $row['name']],
            $rows,
        );

        $primaryName = '';
        foreach ($groups as $group) {
            if ($group['id'] === $primaryGroupId) {
                $primaryName = $group['name'];

                break;
            }
        }

        // `vip_end_at` 是 think-orm 的 `datetime` schema 类型，`$user->vip_end_at`
        // 取到的非空值是 `think\model\type\DateTime` 包装对象而不是原始
        // 字符串——直接塞进响应数组交给 json_encode() 会因为该对象未实现
        // JsonSerializable 而被序列化成 `{}`，必须显式 (string) 转换成
        // `Y-m-d H:i:s` 字符串；空值 readTransform() 对 null 直接短路返回
        // 原始 null，不会被包装，无需特殊处理。
        $vipEndAt = $user->vip_end_at;

        return [
            'primary_group' => ['id' => $primaryGroupId, 'name' => $primaryName],
            'groups'        => $groups,
            'vip_end_at'    => $vipEndAt === null ? null : (string) $vipEndAt,
            'points'        => (int) $user->points,
            'invite_code'   => (string) $user->invite_code,
            // 阶段 19「运维支撑与合规收尾」计划任务包 19M「会员头像上传」：
            // 只读展示当前列值，空字符串表示尚未设置头像——前端按空串
            // 判断是否展示自己的默认头像图（v11 不在后端硬编码任何主题
            // 静态资源路径，见 `UserPortraitService` 类文档「与 v10 的
            // 差异」）。
            'portrait'       => (string) $user->portrait,
            'portrait_thumb' => (string) $user->portrait_thumb,
        ];
    }

    /**
     * 资料修改：昵称/QQ/邮箱/手机/密保问答，均为部分更新（只处理请求体里出现过的
     * 键，未出现的字段保持原值；出现且为空字符串表示清空该字段）。未知
     * 顶层字段一律 422（阶段 7B 验收要求）。不修改 `name`（登录账号）。
     *
     * @param array<string, mixed> $data
     */
    public function updateProfile(User $user, array $data): void
    {
        foreach (array_keys($data) as $key) {
            if (!in_array($key, self::PROFILE_ALLOWED_KEYS, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $attributes = [];

        if (array_key_exists('nick_name', $data)) {
            $attributes['nick_name'] = $this->assertNickName($data['nick_name']);
        }

        if (array_key_exists('qq', $data)) {
            $attributes['qq'] = $this->assertPattern($data['qq'], self::QQ_PATTERN);
        }

        if (array_key_exists('email', $data)) {
            $attributes['email'] = $this->assertEmail($data['email']);
        }

        if (array_key_exists('phone', $data)) {
            $attributes['phone'] = $this->assertPattern($data['phone'], self::PHONE_PATTERN);
        }

        // ：密保问答（v10 资料页 `user_question`/`user_answer`）。答案非空才写入；
        // 资料页 answer 输入框留空表示「不改密保」（PB `user_info_panel` 每次保存都会带上 question + 空 answer）。
        // 仅带 question、不带 answer 字段仍视为半套提交 → 422。
        if (array_key_exists('question', $data) || array_key_exists('answer', $data)) {
            $answer = $data['answer'] ?? null;
            // 非字符串（数字、数组等）仍按非法入参 422，不当成「留空」静默跳过
            if ($answer !== null && !is_string($answer)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $answerTrim = trim((string) $answer);
            if ($answerTrim !== '') {
                $attributes['question'] = $this->assertSecurityText($data['question'] ?? null);
                $attributes['answer']   = $this->assertSecurityText($answerTrim);
            } elseif (array_key_exists('question', $data) && !array_key_exists('answer', $data)) {
                $questionTrim = is_string($data['question'] ?? null) ? trim((string) $data['question']) : '';
                if ($questionTrim !== '') {
                    throw new ApiException(ErrorCode::ValidationFailed);
                }
            }
        }

        if ($attributes === []) {
            return;
        }

        $attributes['updated_at'] = date('Y-m-d H:i:s');

        Db::name('user')->where('id', $user->id)->update($attributes);
    }

    /**
     * 改密码：旧密码校验 + `PasswordPolicy` 强度策略 + 全 token 失效（v11
     * 取舍 7）。旧密码校验用 {@see LegacyPasswordVerifier}（：兼容 v10 旧形态，
     * 与登录同一个校验器；改密写入的新口令是 `password_hash()`，旧形态随之消失）——本操作要求调用方
     * 已经是携带有效 token 的登录态（`UserAuth` 中间件），账号是否存在已经
     * 确定，不存在 `UserAuthService::login()` 那种"要不要跑一次
     * password_verify 掩盖账号是否存在"的时序侧信道场景。
     *
     * @throws ApiException too_many_requests / old_password_incorrect / validation_failed / password_too_weak
     */
    public function changePassword(User $user, string $oldPassword, string $newPassword): void
    {
        $rateLimitKey   = self::oldPasswordRateLimitKey($user->id);
        $rateLimitCount = $this->incrementFixedWindow($rateLimitKey, self::OLD_PASSWORD_RATE_LIMIT_WINDOW);

        if ($rateLimitCount > self::OLD_PASSWORD_RATE_LIMIT_MAX) {
            $retryAfter = $this->ttl($rateLimitKey);

            throw new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) max(1, $retryAfter)]);
        }

        // ：旧口令可能仍是 v10 旧形态（迁移后还没登录过），与登录同一个校验器。
        if (!LegacyPasswordVerifier::verify($oldPassword, (string) $user->password)) {
            throw new ApiException(ErrorCode::OldPasswordIncorrect);
        }

        // 阶段 7B 返工 P3（协调者裁定，顺手做）：新密码与旧密码相同直接
        // 422，不是"改密成功但其实什么都没变"这种静默空操作——`password_verify()`
        // 只需要跑一次（`$newPassword` 若真的等于旧密码，必然通过刚才那次
        // 校验用的哈希），不额外再算一次哈希。
        if (LegacyPasswordVerifier::verify($newPassword, (string) $user->password)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        PasswordPolicy::validate($newPassword);

        Db::name('user')->where('id', $user->id)->update([
            'password'   => password_hash($newPassword, PASSWORD_DEFAULT),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $this->userAuthService->invalidateAllTokens($user->id);
    }

    private function assertSecurityText(mixed $value): string
    {
        if (!is_string($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $value = trim($value);
        if ($value === '' || mb_strlen($value) > self::SECURITY_QA_MAX_LENGTH || FormatCharGuard::hasDisallowedChar($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $value;
    }

    private function assertNickName(mixed $value): string
    {
        if (!is_string($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $value = trim($value);
        if (mb_strlen($value) > self::NICK_NAME_MAX_LENGTH || FormatCharGuard::hasDisallowedChar($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $value;
    }

    private function assertEmail(mixed $value): string
    {
        if (!is_string($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $value = trim($value);
        if ($value === '') {
            return '';
        }

        if (mb_strlen($value) > self::EMAIL_MAX_LENGTH || filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $value;
    }

    private function assertPattern(mixed $value, string $pattern): string
    {
        if (!is_string($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $value = trim($value);
        if ($value === '') {
            return '';
        }

        if (preg_match($pattern, $value) !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $value;
    }

    /**
     * 固定窗口原子计数：本窗口第一次调用才设置 TTL，之后的调用只加计数、不
     * 重置窗口；INCR 与「是否首次」的判断在 Redis 端一次 Lua 脚本内完成，
     * 校验旧密码之前就能拿到准确计数，不给并发请求留下绕过窗口的空子（与
     * `UserAuthService::incrementFixedWindow()` 同款写法，独立维护一份）。
     */
    /**
     * 阶段 19V-3：Valkey 不可用时 fail-closed（作者裁定 2026-09-25，见
     * `SocialRateLimiter` 类文档「阶段 19V-3」一节同一裁定的完整论证）——
     * 改密码旧密码校验限流在 Valkey 挂起时判定为"已超限"，返回既有 429，
     * 不再让 `RedisException` 冒泡成 500。先查请求内短路标记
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
            sprintf('UserProfileService 限流计数在 Valkey 不可用时判定为已超限（fail-closed）key=%s：%s', $key, $reason),
            'warning',
        );
    }

    private function ttl(string $key): int
    {
        $prefixedKey = $this->store()->getCacheKey($key);
        $ttl         = RawRedis::run($this->store(), fn (\Redis $redis): mixed => $redis->ttl($prefixedKey));

        return is_int($ttl) && $ttl > 0 ? $ttl : self::OLD_PASSWORD_RATE_LIMIT_WINDOW;
    }

    private static function oldPasswordRateLimitKey(int $userId): string
    {
        return 'ratelimit:user_change_password:id:' . $userId;
    }

    private function store(): Driver
    {
        return $this->cache->store('redis');
    }
}
