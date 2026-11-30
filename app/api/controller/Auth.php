<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\model\User;
use app\common\service\UserAuthService;
use app\common\service\UserFindPasswordService;
use app\common\service\UserProfileService;
use app\common\util\ApiResponse;
use app\common\util\ClientIp;
use app\common\util\MemberPageCookie;
use app\common\validate\FindPasswordCodeValidate;
use app\common\validate\FindPasswordResetValidate;
use app\common\validate\FindPasswordValidate;
use app\common\validate\RegisterCheckValidate;
use app\common\validate\RegisterCodeValidate;
use think\App;
use think\Response;

/**
 * 前台会员鉴权：注册 / 登录 / 登出 / 当前会员信息（阶段 6 前置批次「前台会员
 * 鉴权」计划；docs/contracts/openapi.yaml 的 api-auth 标签）。`me()` 的扩展
 * 字段（主组/全部有效组/`vip_end_at`/`points`/`invite_code`）在阶段 7「用户
 * 与账号」计划任务包 7B 补齐，业务逻辑在 `UserProfileService::summary()`。
 *
 * `registerCheck()`/`findPassword()`/`findPasswordCode()`/
 * `findPasswordReset()`（阶段 19「运维支撑与合规收尾」计划任务包 19C
 * 「图形验证码与找回密码」新增）业务逻辑分别在
 * `UserAuthService::registerCheck()`/`UserFindPasswordService`。
 *
 * `registerCode()`（阶段 19「运维支撑与合规收尾」计划任务包 19R「注册
 * 短信/邮件验证」新增，v10 事实：`User::reg_msg()`）业务逻辑在
 * `UserAuthService::sendRegisterCode()`；`register()` 新增可选
 * `phone`/`sms_code`/`email`/`mail_code`，是否必填取决于
 * `config.user.reg_phone_sms`/`reg_email_sms`，由
 * `UserAuthService::register()` 判断。
 */
final class Auth extends BaseController
{
    public function __construct(
        App $app,
        private readonly UserAuthService $authService,
        private readonly UserProfileService $profileService,
        private readonly UserFindPasswordService $findPasswordService,
    ) {
        parent::__construct($app);
    }

    public function register(): Response
    {
        $data = $this->request->post();

        // name 允许字母/数字/下划线/短横线/中文，长度 3-30（`user.name` 列宽
        // 30，uk_name 唯一索引兜底并发重名，见 UserAuthService::register()）；
        // 密码强度规则在 Service 层用 PasswordPolicy 判断，独立给
        // password_too_weak 错误码，不在这里用笼统的 validation_failed。
        //
        // 独立审核 P1：字符集必须显式列举 ASCII 范围（`A-Za-z0-9`），不能用
        // `\w`——`\w` 在 `/u`（PCRE_UTF8）模式下是 Unicode-aware，会放行全角
        // 字母（Ａdmin）、西里尔字母（аdmin，字形与 ASCII 'admin' 几乎相同）、
        // 希腊字母、谚文、片假名等，形成跨文字仿冒账号名的口子；`\x{4e00}-
        // \x{9fa5}` 这个 CJK 范围是刻意放行的白名单，其它文种一律不放行。
        // invite_code 可选（阶段 7 计划任务包 7D）：未提供/空串视为不填，
        // 查无此码照 v10 静默忽略；
        // 这里只做形状校验（长度上限对齐 `user.invite_code` 列宽 20）。
        // uid 可选：invite_code 为空时按会员 id 找邀请人。
        // captcha_id/captcha_code（阶段 19C 新增）是否必填取决于
        // `config.user.reg_verify`，由 UserAuthService::register() 判断，
        // 这里只做形状校验。phone/sms_code/email/mail_code（阶段 19R
        // 「注册短信/邮件验证」新增）是否必填取决于
        // `config.user.reg_phone_sms`/`reg_email_sms`，同样由 Service 层
        // 判断；长度上限对齐 `user.phone`（20）/`user.email`（120）列宽。
        $this->validate($data, [
            'name'         => 'require|string|length:3,30|regex:/^[A-Za-z0-9_\x{4e00}-\x{9fa5}-]+$/u',
            'password'     => 'require|string',
            'invite_code'  => 'string|max:20',
            'uid'          => 'integer|gt:0',
            'captcha_id'   => 'string|max:64',
            'captcha_code' => 'string|max:20',
            'phone'        => 'string|max:20',
            'sms_code'     => 'string|max:20',
            'email'        => 'string|max:120',
            'mail_code'    => 'string|max:20',
        ]);

        $result = $this->authService->register(
            (string) $data['name'],
            (string) $data['password'],
            ClientIp::resolve($this->request),
            array_key_exists('invite_code', $data) ? (string) $data['invite_code'] : null,
            array_key_exists('captcha_id', $data) ? (string) $data['captcha_id'] : null,
            array_key_exists('captcha_code', $data) ? (string) $data['captcha_code'] : null,
            array_key_exists('phone', $data) ? (string) $data['phone'] : null,
            array_key_exists('sms_code', $data) ? (string) $data['sms_code'] : null,
            array_key_exists('email', $data) ? (string) $data['email'] : null,
            array_key_exists('mail_code', $data) ? (string) $data['mail_code'] : null,
            array_key_exists('uid', $data) ? (int) $data['uid'] : null,
        );

        return $this->withPageCookie(ApiResponse::ok($result, (string) $this->request->traceId), $result);
    }

    public function registerCode(): Response
    {
        $data = $this->request->post();
        $this->validate($data, RegisterCodeValidate::class);

        $this->authService->sendRegisterCode((string) $data['channel'], (string) $data['target']);

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }

    public function login(): Response
    {
        $data = $this->request->post();

        // BaseController::validate() 校验通过时返回 true（不是数据），失败时抛
        // ValidateException；这里只借用它的校验/抛异常行为，数据仍取原始 $data
        // （与 app\admin\controller\Auth::login() 同款写法）。captcha_id/
        // captcha_code（阶段 19C 新增）是否必填取决于
        // `config.user.login_verify`，由 UserAuthService::login() 判断。
        $this->validate($data, [
            'name'         => 'require|string',
            'password'     => 'require|string',
            'captcha_id'   => 'string|max:64',
            'captcha_code' => 'string|max:20',
        ]);

        $result = $this->authService->login(
            (string) $data['name'],
            (string) $data['password'],
            ClientIp::resolve($this->request),
            array_key_exists('captcha_id', $data) ? (string) $data['captcha_id'] : null,
            array_key_exists('captcha_code', $data) ? (string) $data['captcha_code'] : null,
        );

        return $this->withPageCookie(ApiResponse::ok($result, (string) $this->request->traceId), $result);
    }

    public function registerCheck(): Response
    {
        $data = $this->request->post();
        $this->validate($data, RegisterCheckValidate::class);

        $this->authService->registerCheck(
            (string) $data['type'],
            (string) $data['value'],
            array_key_exists('captcha_id', $data) ? (string) $data['captcha_id'] : null,
        );

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }

    public function findPassword(): Response
    {
        $data = $this->request->post();
        $this->validate($data, FindPasswordValidate::class);

        $this->findPasswordService->findByQuestion(
            (string) $data['name'],
            (string) $data['question'],
            (string) $data['answer'],
            (string) $data['password'],
            (string) $data['password2'],
            (string) $data['captcha_id'],
            (string) $data['captcha_code'],
        );

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }

    public function findPasswordCode(): Response
    {
        $data = $this->request->post();
        $this->validate($data, FindPasswordCodeValidate::class);

        $this->findPasswordService->sendCode((string) $data['channel'], (string) $data['target']);

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }

    public function findPasswordReset(): Response
    {
        $data = $this->request->post();
        $this->validate($data, FindPasswordResetValidate::class);

        $this->findPasswordService->resetByCode(
            (string) $data['channel'],
            (string) $data['target'],
            (string) $data['code'],
            (string) $data['password'],
            (string) $data['password2'],
        );

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }

    public function logout(): Response
    {
        // 作废 Bearer token 与页面 Cookie 里的 token（通常是同一个），并回写
        // 过期 Cookie。读 Cookie 只为"作废它"，不据此鉴权（本端点仍由
        // `UserAuth` 中间件要求 Bearer）。
        $tokens = array_unique(array_filter([
            UserAuthService::bearerToken($this->request),
            MemberPageCookie::token($this->request),
        ]));

        foreach ($tokens as $token) {
            $this->authService->logout($token);
        }

        return MemberPageCookie::clear(ApiResponse::ok((object) [], (string) $this->request->traceId), $this->request);
    }

    public function me(): Response
    {
        /** @var User $user */
        $user = $this->request->authUser;

        $response = ApiResponse::ok(array_merge([
            'id'        => $user->id,
            'name'      => $user->name,
            'nick_name' => $user->nick_name,
            'qq'        => (string) $user->qq,
            'email'     => $user->email,
            'phone'     => $user->phone,
        ], $this->profileService->summary($user)), (string) $this->request->traceId);

        // 壳层用 Bearer 软刷新登录态时补种页面 Cookie（与登录同值），避免只剩
        // localStorage / 脚本 Cookie 时会员页 MemberPageGuard 302 到闸门。
        $token = UserAuthService::bearerToken($this->request);
        if ($token !== null) {
            $response = MemberPageCookie::attachV11Tokens(
                $response,
                $this->request,
                $token,
                MemberPageCookie::TOKEN_TTL,
            );
        }

        return $response;
    }

    /**
     * 登录/注册成功签发 token 时，额外下发页面 Cookie（值与 `data.token`
     * 相同，只供会员页渲染，见 `MemberPageCookie`）；`pending`（待审账号，
     * 没有 token）时原样返回。
     *
     * @param array<string, mixed> $result `UserAuthService::login()/register()` 的返回值
     */
    private function withPageCookie(Response $response, array $result): Response
    {
        if (!isset($result['token'])) {
            return $response;
        }

        $response = MemberPageCookie::issue($response, $this->request, (string) $result['token'], (int) $result['expires_in']);

        return MemberPageCookie::issueScriptToken($response, $this->request, (string) $result['token'], (int) $result['expires_in']);
    }
}
