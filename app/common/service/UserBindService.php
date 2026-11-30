<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\service\auth\LegacyPasswordVerifier;
use app\common\service\mail\MailService;
use app\common\service\sms\SmsService;
use app\common\service\social\SocialRateLimiter;
use app\common\util\EmailHostPolicy;
use think\facade\Db;

/**
 * 绑定/解绑手机号、邮箱（阶段 19「运维支撑与合规收尾」计划任务包 19U
 * 「前台会员中心」B 段，v10 事实：`User::bind()`/`unbind()`/`bindmsg()`，
 * `send_msg`/`check_msg` 的 `type=1`）。发码复用 `SmsService`/`MailService`
 * 既有的 `SCENE_BIND` 场景（哈希存储、TTL、错误尝试上限全部是那两个类既有
 * 的能力，本类不重复实现）。
 *
 * **v10 事实核实（验收返工，2026-09-25，两轮）**：判据是本地 v10 参考
 * 仓库的**当前 HEAD**——「照 v10」以 HEAD 为准，不是某个更早的历史
 * 版本。
 *
 * 1. **占用目标：静默转移，不拒绝**（第一轮返工核实，HEAD 与初始提交
 *    `e33b27f4` 一致，未变过）。`bind()` 验证码通过后直接
 *    `$this->where($where2)->update($update2)`——先把目标手机号/邮箱当前
 *    所在的**任意一行**（不管是谁）清空，再
 *    `$this->where(['user_id' => 当前会员])->update($update)`——写到当前
 *    会员。全程没有查重、没有拒绝、没有提示，是一次静默的账号资源转移。
 *    v11 照此实现（见 {@see self::bind()} 事务块），`sendCode()` 同样不
 *    做占用检查（v10 `send_msg()` 同样不检查目标是否已被占用，占用判断
 *    只发生在 `bind()` 内部这次转移动作本身）。`user_phone_duplicate`/
 *    `user_email_duplicate` 两个错误码因此**不用于绑定路径**——它们仍是
 *    `UserAuthService::register()` 校验唯一性时的既有错误码，只是本类
 *    不抛出。
 * 2. **要求当前密码重新鉴权**（第二轮返工更正）：HEAD 包含提交
 *    `279378c0e`「绑定邮箱/手机 CSRF 防护：token校验、SameSite Cookie、
 *    改绑前重新鉴权」，`bind()`/`unbind()` 均调用
 *    `verifyCurrentPassword($param['user_pwd'])`。第一轮返工曾误判"照 v10"
 *    应以更早的、不含这次加固的版本为准，把密码校验去掉了——这是误判，
 *    已更正回来。**顺序照 HEAD**：
 *    - `bind()`：**先密码、后验证码**（HEAD `bind()` 第一步就是
 *      `verifyCurrentPassword()`，通过后才调 `check_msg()` 校验验证码），
 *      v11 {@see self::bind()} 同序：先 {@see self::assertCurrentPassword()}
 *      再校验验证码。
 *    - `unbind()`：**先校验 `ac`、后密码**（HEAD `unbind()` 先
 *      `in_array($param['ac'], ['email','phone'])`，再
 *      `verifyCurrentPassword()`），v11 {@see self::unbind()} 同序。
 *    错误码/限流沿用第一轮返工之前的最初实现：`ErrorCode::
 *    OldPasswordIncorrect`（复用「改密码」既有错误码），限流复用
 *    `SocialRateLimiter`（按 `user_id` 固定窗口 900 秒 5 次，同一类风险：
 *    持有有效 token 的调用方在线枚举密码，取值同
 *    `UserProfileService::changePassword()` 既有的旧密码校验限流阈值）。
 * 3. **`unbind()` 不需要验证码**（HEAD `unbind()` 从不调用
 *    `check_msg`/`send_msg`，只要求登录态、`ac` 合法、当前密码），v11
 *    同样不要求验证码；解绑幂等（目标渠道本来就是空串时同样成功，同
 *    v10：直接写空串，不先判断"是否已经是空串"）。
 * 4. **不引入 CSRF token 校验/SameSite Cookie 加固**：`279378c0e` 同时给
 *    v10 加了 CSRF 防护，因为 v10 的会员鉴权是 PHP session（`$GLOBALS
 *    ['user']` 由服务端 session 填充，session id 经**浏览器自动携带的
 *    Cookie** 传递）——这正是 CSRF 的经典攻击面：第三方页面能让受害者
 *    浏览器"顺手"带上这枚 Cookie 发起跨站请求。v11 的会员鉴权（
 *    `UserAuthService::resolveRequestUser()`）是 **Bearer token**：调用方
 *    必须显式在 `Authorization` 请求头里携带 token，浏览器不会对跨站
 *    请求自动附加这个头——第三方页面拿不到受害者的 token，也无法让
 *    浏览器替它加上这个头，CSRF 依赖的"凭据被动携带"这个前提在这里不
 *    成立。已核实 `app/web` 虽然为渲染需要挂了
 *    `think\middleware\SessionInit`，但它不参与任何身份识别——全仓找
 *    不到任何"从 session/Cookie 读出当前会员身份"的代码路径，会员中心
 *    页面（`app/web/controller/UserBindPage.php` 等）本身只做只读渲染，
 *    真正的绑定/解绑提交是主题前端对 `POST /api/user/*` 发起的、带
 *    `Authorization` 头的 AJAX 请求，不是原生 `<form>` 提交，不存在
 *    "浏览器自动携带凭据"这条路径。因此 v11 不引入 CSRF token/SameSite
 *    Cookie，这是按当前鉴权机制的结构性差异，不是偷懒少做——这一判断
 *    与 `ConfigService.php`「v10 `app.security_*`… 没纳入本 scope 的
 *    字段与原因」一节里 `security_csrf_admin` 等三个 v10 admin CSRF
 *    配置键的既有先例理由完全一致，不是本类临时现造的论证。核实 v10
 *    HEAD 的 `CsrfGuard::checkCsrf()` 实现进一步印证：其令牌存在
 *    `$_SESSION`（`session('csrf_token')`），天然依赖 `PHPSESSID` 会话
 *    Cookie 被浏览器自动带上——这正对应 v10 自己的会员鉴权主渠道
 *    （`user_id`/`user_name`/`user_check` 三个鉴权 Cookie，`checkLogin()`
 *    里与 JWT 分支并列，Cookie 分支才是浏览器表单提交场景真正命中的
 *    那条），与 v11 的 Bearer token 模型不是同一类凭据传递方式，机制
 *    本身不可平移。
 */
final class UserBindService
{
    public const CHANNEL_PHONE = 'phone';
    public const CHANNEL_EMAIL = 'email';

    /** @var array<int, string> */
    private const CHANNELS = [self::CHANNEL_PHONE, self::CHANNEL_EMAIL];

    /** 手机号格式：同 `UserProfileService::PHONE_PATTERN`，各自独立维护一份（同一理由：诉求可能分叉）。 */
    private const PHONE_PATTERN = '/^\d{5,20}$/';

    /** 邮箱长度上限：同 `user.email` 列宽（`UserProfileService::EMAIL_MAX_LENGTH`）。 */
    private const EMAIL_MAX_LENGTH = 120;

    /**
     * 「当前密码」重新鉴权限流：按 `user_id` 固定窗口 900 秒 5 次，取值同
     * `UserProfileService::changePassword()` 既有的旧密码校验限流阈值
     * （同一类风险：持有有效 token 的调用方在线枚举密码），复用
     * `SocialRateLimiter`（已具备 Valkey 不可用 fail-closed 语义，阶段
     * 19V-3 裁定）而不是各自维护一份 Lua 固定窗口计数。
     */
    private const PWD_CHECK_RATE_MAX    = 5;
    private const PWD_CHECK_RATE_WINDOW = 900;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly SmsService $smsService,
        private readonly MailService $mailService,
        private readonly SocialRateLimiter $rateLimiter,
    ) {
    }

    /**
     * `POST /api/user/bind/send-code`：发送绑定验证码。不做占用检查——
     * 同 v10 `send_msg()`：占用判断只发生在 {@see self::bind()} 内部的
     * 转移动作本身，见类文档「v10 事实核实」第 1 条。不要求当前密码——
     * HEAD 的密码重鉴权只在 `bind()`/`unbind()`（真正改动绑定关系时），
     * `send_msg()`/`bindmsg()` 本身不校验密码。
     *
     * @throws ApiException validation_failed / email_host_not_allowed / too_many_requests
     */
    public function sendCode(User $user, string $channel, string $target): void
    {
        self::assertChannel($channel);
        $target = trim($target);

        if ($channel === self::CHANNEL_PHONE) {
            self::assertPhoneFormat($target);
            $this->smsService->enqueueVerificationCode($target, SmsService::SCENE_BIND);

            return;
        }

        self::assertEmailFormat($target);
        $this->assertEmailHostAllowed($target);
        $this->mailService->enqueueVerificationCode($target, MailService::SCENE_BIND);
    }

    /**
     * `POST /api/user/bind`：先校验当前密码，再校验验证码，通过后完成
     * 绑定（顺序同 HEAD `bind()`，见类文档「v10 事实核实」第 2 条）。
     * 目标已被其他会员占用时**静默转移**（同 v10，见类文档「v10 事实
     * 核实」第 1 条）：先清空当前持有该手机号/邮箱的那一行（可能是别的
     * 会员，也可能不存在任何一行），再写到当前会员，两步在同一事务内
     * 完成。
     *
     * @throws ApiException old_password_incorrect / too_many_requests /
     *                       validation_failed / email_host_not_allowed /
     *                       sms_verify_code_invalid / mail_verify_code_invalid
     */
    public function bind(User $user, string $channel, string $target, string $code, string $currentPassword): void
    {
        $this->assertCurrentPassword($user, $currentPassword);

        self::assertChannel($channel);
        $target = trim($target);

        if ($channel === self::CHANNEL_PHONE) {
            self::assertPhoneFormat($target);
            // 验证码一次性消费：`SmsService::verifyCode()` 成功即把该行标
            // `consumed_at`，重放（同一个码再提交一次）必然查不到未消费的
            // 行，统一 `sms_verify_code_invalid`（该类既有能力，本类不
            // 重复实现）。
            $this->smsService->verifyCode($target, SmsService::SCENE_BIND, $code);
            $this->transferContact($user->id, 'phone', $target);

            return;
        }

        self::assertEmailFormat($target);
        $this->assertEmailHostAllowed($target);
        $this->mailService->verifyCode($target, MailService::SCENE_BIND, $code);
        $this->transferContact($user->id, 'email', $target);
    }

    /**
     * `POST /api/user/unbind`：先校验 `channel`，再校验当前密码（顺序同
     * HEAD `unbind()`，见类文档「v10 事实核实」第 2、3 条），不需要
     * 验证码。幂等——目标渠道本来就未绑定时同样成功（同 v10：直接把该
     * 列写成空串，不先判断"是否已经是空串"）。
     *
     * @throws ApiException old_password_incorrect / too_many_requests / validation_failed
     */
    public function unbind(User $user, string $channel, string $currentPassword): void
    {
        self::assertChannel($channel);
        $this->assertCurrentPassword($user, $currentPassword);

        $column = $channel === self::CHANNEL_PHONE ? 'phone' : 'email';
        Db::name('user')->where('id', $user->id)->update([
            $column      => '',
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * 把 `$value` 从当前持有它的那一行（若存在）转移到 `$userId`，同一
     * 事务内完成，同 v10 `bind()` 的 `$where2`/`$update2` + 写自身两步
     * （见类文档「v10 事实核实」第 1 条）。**不按 `id <> $userId` 过滤
     * 「清空谁持有」这一步**——与 v10 完全一致：即使当前会员本来就持有
     * 该值，也是先清空、再写回，净效果不变，只是多做一轮写入。
     */
    private function transferContact(int $userId, string $column, string $value): void
    {
        $now = date('Y-m-d H:i:s');
        Db::transaction(function () use ($column, $value, $userId, $now): void {
            Db::name('user')->where($column, $value)->update([
                $column      => '',
                'updated_at' => $now,
            ]);
            Db::name('user')->where('id', $userId)->update([
                $column      => $value,
                'updated_at' => $now,
            ]);
        });
    }

    /**
     * @throws ApiException old_password_incorrect / too_many_requests
     */
    private function assertCurrentPassword(User $user, string $password): void
    {
        $this->rateLimiter->assert('user_bind_pwd_check', (string) $user->id, self::PWD_CHECK_RATE_MAX, self::PWD_CHECK_RATE_WINDOW);

        // ：当前口令可能仍是 v10 旧形态（迁移后还没登录过），与登录同一个校验器。
        if ($password === '' || !LegacyPasswordVerifier::verify($password, (string) $user->password)) {
            throw new ApiException(ErrorCode::OldPasswordIncorrect);
        }
    }

    private function assertEmailHostAllowed(string $email): void
    {
        /** @var array{email_white_hosts: array<int, string>, email_black_hosts: array<int, string>} $userConfig */
        $userConfig = $this->configService->get('user');

        EmailHostPolicy::assertAllowed($email, $userConfig['email_white_hosts'], $userConfig['email_black_hosts']);
    }

    private static function assertChannel(string $channel): void
    {
        if (!in_array($channel, self::CHANNELS, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    private static function assertPhoneFormat(string $phone): void
    {
        if (preg_match(self::PHONE_PATTERN, $phone) !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    private static function assertEmailFormat(string $email): void
    {
        if ($email === '' || mb_strlen($email) > self::EMAIL_MAX_LENGTH || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }
}
