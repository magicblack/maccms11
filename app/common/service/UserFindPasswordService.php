<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\service\captcha\CaptchaService;
use app\common\service\mail\MailService;
use app\common\service\sms\SmsService;
use app\common\util\PasswordPolicy;
use think\facade\Db;

/**
 * 找回密码（阶段 19「运维支撑与合规收尾」计划任务包 19C「图形验证码与
 * 找回密码」新增，v11 全库此前无任何找回密码端点）。v10 有两套互不依赖
 * 的找回方式，本类均照做：
 *
 * 1. `findByQuestion()`（对应 v10 `User::findpass()`）：用户名 + 密保
 *    问题 + 答案 + 新密码 ×2 + 图形验证码，**恒需验证码，不受任何配置
 *    开关控制**（同 v10：`findpass()` 无条件调用 `captcha_check()`）。
 *    三者联合精确匹配不到任何会员时统一 422
 *    `find_password_answer_mismatch`，不区分具体是哪一项不对，防止帮
 *    攻击者做区分（同 v10 `findpass_not_found` 单一错误码语义）。
 * 2. `sendCode()`/`resetByCode()`（对应 v10 `User::findpass_msg()`/
 *    `findpass_reset()`）：先发一枚邮箱/短信验证码到已登记的
 *    `email`/`phone`，再凭验证码 + 新密码 ×2 重置。复用既有
 *    `MailService`/`SmsService` 的 `SCENE_FIND_PASSWORD` 场景（阶段 10
 *    起就已定义，此前无任何消费方，本类是首个接入方）——不额外走图形
 *    验证码，同 v10：`findpass_msg()`/`findpass_reset()` 均不调用
 *    `captcha_check()`，验证码通道本身已是一层身份核验。
 *
 * **两条路径成功后都调用 `UserAuthService::invalidateAllTokens()`**
 * （v11 新增，v10 无此机制）：找回密码等价于"未经原密码验证的强制改
 * 密"，理应同 `PUT /api/user/password` 一样让该会员当前全部有效登录
 * token 立即失效，不给已被盗用的旧会话继续可用的窗口。
 *
 * **目标邮箱/手机未登记时返回 `not_found`**（同 v10 `email_err`/
 * `phone_err` 语义：明确告知，非防枚举场景）：与验证码本身对错统一
 * 模糊化为 `mail_verify_code_invalid`/`sms_verify_code_invalid` 的口径
 * 不冲突——那是"验证码是否正确"的问题，这是"这个联系方式是否存在"的
 * 问题，两者本就是不同维度。
 */
final class UserFindPasswordService
{
    public function __construct(
        private readonly CaptchaService $captchaService,
        private readonly UserAuthService $userAuthService,
        private readonly MailService $mailService,
        private readonly SmsService $smsService,
    ) {
    }

    /**
     * @throws ApiException captcha_invalid / captcha_service_unavailable /
     *                       validation_failed / password_too_weak /
     *                       find_password_answer_mismatch
     */
    public function findByQuestion(
        string $name,
        string $question,
        string $answer,
        string $password,
        string $password2,
        string $captchaId,
        string $captchaCode,
    ): void {
        // 恒需验证码，不受任何开关控制，同 v10 `findpass()`。
        if (!$this->captchaService->verify($captchaId, $captchaCode)) {
            throw new ApiException(ErrorCode::CaptchaInvalid);
        }

        if ($password !== $password2) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        PasswordPolicy::validate($password);

        // 用户名/密保问题/密保答案三者都要命中（同 v10 `where` 三个条件同时命中），不做大小写/空白归一化——密保答案
        // 本就应当要求与登记时完全一致，过度宽松反而削弱这层核验的强度。
        // ：问题与答案不在 SQL 里比——两列是 `utf8mb4_0900_ai_ci`，软连字符、零宽字符、BOM 与空串比较
        // 相等，未设密保（出厂空串）的账号会被任何人重置。改为按用户名取行后在 PHP 里逐字节比较；没设密保的账号
        // 不走这条路，错误码与答错相同，不泄露「此账号没设密保」。
        /** @var User|null $user */
        $user = User::where('name', trim($name))->find();

        if ($user === null || !self::securityAnswerMatches((string) $user->question, (string) $user->answer, $question, $answer)) {
            throw new ApiException(ErrorCode::FindPasswordAnswerMismatch);
        }

        $this->resetPassword($user, $password);
    }

    /**
     * @throws ApiException validation_failed / not_found / too_many_requests
     */
    public function sendCode(string $channel, string $target): void
    {
        $user = $this->findUserByChannel($channel, $target);

        if ($channel === 'email') {
            $this->mailService->enqueueVerificationCode($target, MailService::SCENE_FIND_PASSWORD);
        } else {
            $this->smsService->enqueueVerificationCode($target, SmsService::SCENE_FIND_PASSWORD);
        }

        unset($user);
    }

    /**
     * @throws ApiException validation_failed / not_found / password_too_weak /
     *                       mail_verify_code_invalid / sms_verify_code_invalid
     */
    public function resetByCode(
        string $channel,
        string $target,
        string $code,
        string $password,
        string $password2,
    ): void {
        $user = $this->findUserByChannel($channel, $target);

        if ($password !== $password2) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        PasswordPolicy::validate($password);

        // 先确认目标会员存在、密码本身合规，再消耗验证码——避免在提交
        // 明显无效的请求时白白作废用户仅有的一次验证码额度（v11
        // `MailService::verifyCode()`/`SmsService::verifyCode()` 是
        // "校验即消耗"的单体 API，此处用调用顺序达到同样效果）。
        if ($channel === 'email') {
            $this->mailService->verifyCode($target, MailService::SCENE_FIND_PASSWORD, $code);
        } else {
            $this->smsService->verifyCode($target, SmsService::SCENE_FIND_PASSWORD, $code);
        }

        $this->resetPassword($user, $password);
    }

    /**
     * @throws ApiException validation_failed / not_found
     */
    private function findUserByChannel(string $channel, string $target): User
    {
        if (!in_array($channel, ['email', 'phone'], true) || trim($target) === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $column = $channel === 'email' ? 'email' : 'phone';

        /** @var User|null $user */
        $user = User::where($column, $target)->find();

        if ($user === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $user;
    }

    private static function securityAnswerMatches(string $storedQuestion, string $storedAnswer, string $question, string $answer): bool
    {
        if ($storedQuestion === '' || $storedAnswer === '') {
            return false;
        }

        // 两项都比完再合并结果，不因问题不对提前返回。
        $questionOk = hash_equals($storedQuestion, $question);
        $answerOk   = hash_equals($storedAnswer, $answer);

        return $questionOk && $answerOk;
    }

    private function resetPassword(User $user, string $password): void
    {
        Db::name('user')->where('id', $user->id)->update([
            'password'   => password_hash($password, PASSWORD_DEFAULT),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $this->userAuthService->invalidateAllTokens($user->id);
    }
}
