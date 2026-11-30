<?php

declare(strict_types=1);

namespace app\web\controller;

use app\common\enum\ErrorCode;
use app\common\service\ConfigService;
use app\common\service\oauth\OAuthLoginService;
use app\common\service\oauth\OAuthProviderRegistry;
use app\common\service\user\LegacyUserAuthResolver;
use app\common\service\UserAuthService;
use app\common\util\AuthExternalDivert;
use app\common\util\MemberPageCookie;
use app\common\util\ThemeRenderer;
use think\App;
use think\facade\Log;
use think\Response;
use Throwable;

/**
 * 前台会员登录/注册/登出/找回密码页面壳（阶段 19「运维支撑与合规收尾」
 * 计划任务包 19U「前台会员中心」，对齐总表 P1-1，v10 事实：
 * `User::login()`/`reg()`/`logout()`/`findpass()`）。
 *
 * **业务逻辑一律不在这里**：注册/登录/找回密码提交都是既有的
 * `POST /api/auth/register`/`login`/`findPassword`/`findPasswordCode`/
 * `findPasswordReset` JSON 端点（`docs/contracts/openapi.yaml`
 * `api-auth` 标签），本类只提供可直接浏览器导航的 GET 页面壳与登录态
 * 判断——同 v10：`login()`/`reg()` 的 GET 分支本身也不查库、不组装表单
 * 数据，只是"渲染这个页面"。
 */
final class UserAuthPage extends MemberPageController
{
    /** v10 登录弹层只有这两种第三方登录，顺序照 v10 `ajax_login.html:46-51`：微信在前、QQ 在后。 */
    private const THEME_OAUTH_PROVIDERS = [OAuthProviderRegistry::WEIXIN, OAuthProviderRegistry::QQ];

    public function __construct(
        App $app,
        UserAuthService $userAuthService,
        ConfigService $configService,
        private readonly OAuthLoginService $oauthLoginService,
        private readonly LegacyUserAuthResolver $legacyUserAuthResolver,
    ) {
        parent::__construct($app, $userAuthService, $configService);
    }

    /**
     * `GET /user/login`：已登录时跳转会员中心首页；kanju 没有
     * `user/index` 时回首页，避免落到 JSON 兜底。未登录渲染登录页壳。
     */
    public function login(): Response
    {
        $divert = AuthExternalDivert::redirectOrNull($this->configService);
        if ($divert !== null) {
            return $divert;
        }

        if ($this->userAuthService->resolvePageUser($this->request) !== null) {
            return redirect($this->memberHomeUrl());
        }

        return ThemeRenderer::render($this->app, 'user/login', $this->authEnvelope() + ['oauth_error' => $this->oauthErrorMessage()]);
    }

    /**
     * 第三方登录回调失败后整页跳回本页时带的 `?oauth_error=<错误码>`（，v10 `logincallback()` 失败走 `error()`
     * 提示页）。只认 `ErrorCode` 里存在的码，文案取语言包（与 JSON 信封的 `message` 同源）；其它值一律忽略，不回显任意输入。
     */
    private function oauthErrorMessage(): string
    {
        $code = ErrorCode::tryFrom((string) $this->request->get('oauth_error', ''));

        return $code === null ? '' : (string) lang($code->messageKey());
    }

    /**
     * `GET /user/ajax_login`：登录弹窗 HTML 片段（对齐 v10 `User::ajax_login()`）。
     * 游客可访问；已登录仍返回片段（弹窗脚本会改走会员中心），不 302。
     */
    public function ajaxLogin(): Response
    {
        return ThemeRenderer::render($this->app, 'user/ajax_login', $this->authEnvelope());
    }

    /**
     * `GET /user/reg`：kanju 带邀请参数且没有会员首页时，直接回首页，
     * 由首页脚本打开注册弹层；其它情况同 `login()`，已登录时跳转会员中心首页。
     *
     * ：照 v10 `User::reg()`（`:502-516`）——`?uid=<会员id>` 是邀请人（模板存进 `sessionStorage`、注册时作为 `uid`
     * 提交）；`reg_verify`/`reg_phone_sms`/`reg_email_sms` 决定渲染图形验证码、手机 + 短信码或邮箱 + 邮件码。
     */
    public function reg(): Response
    {
        $divert = AuthExternalDivert::redirectOrNull($this->configService);
        if ($divert !== null) {
            return $divert;
        }

        $userConfig = $this->configService->get('user');
        $uidRaw     = $this->request->get('uid', '');
        $uid        = is_string($uidRaw) && preg_match('/^[1-9]\d{0,9}$/', $uidRaw) === 1 ? (int) $uidRaw : 0;
        $inviteCode = $this->queryInviteCode();

        if (($inviteCode !== '' || $uid > 0) && $this->usesKanjuHome()) {
            $query = [];
            if ($inviteCode !== '') {
                $query['invite_code'] = $inviteCode;
            }
            if ($uid > 0) {
                $query['uid'] = $uid;
            }

            return redirect($this->memberHomeUrl($query));
        }

        if ($this->userAuthService->resolvePageUser($this->request) !== null) {
            $query = [];
            if ($inviteCode !== '') {
                $query['invite_code'] = $inviteCode;
            }
            if ($uid > 0) {
                $query['uid'] = $uid;
            }

            return redirect($this->memberHomeUrl($query));
        }

        return ThemeRenderer::render($this->app, 'user/reg', $this->authEnvelope($inviteCode) + [
            'inviter_uid' => $uid,
            'reg_config'  => [
                'verify' => (bool) $userConfig['reg_verify'],
                // 二者互斥、手机优先，同 v10 模板的 `if … elseif` 与 `UserAuthService::register()`。
                'msg_channel' => (bool) $userConfig['reg_phone_sms'] ? 'phone' : ((bool) $userConfig['reg_email_sms'] ? 'email' : ''),
            ],
        ]);
    }

    /**
     * `GET /user/findpass`：找回密码页壳，不判断登录态（v10
     * `guestAllowedActions` 里 `findpass` 无条件放行，游客/登录会员访问
     * 都渲染同一个壳）。
     */
    public function findpass(): Response
    {
        return ThemeRenderer::render($this->app, 'user/findpass', $this->baseEnvelope());
    }

    /**
     * `GET /user/findpass-msg`：手机/邮箱验证码找回密码。`ac=phone` 显示手机
     * 输入，其它取值一律邮箱（v10 `$param['ac'] == 'phone'` 判断）。发码与重置走既有 `/api/auth/find-password/code`、
     * `/api/auth/find-password/reset`。游客可访问。
     */
    public function findpassMsg(): Response
    {
        $ac = $this->request->get('ac') === 'phone' ? 'phone' : 'email';

        return ThemeRenderer::render($this->app, 'user/findpass_msg', $this->baseEnvelope() + ['ac' => $ac]);
    }

    /**
     * `GET /user/logout`：持有 token（Bearer 或页面 Cookie）时调用
     * `UserAuthService::logout()` 使其失效，随后一律跳转 `/user/login`
     * 并回写过期的页面 Cookie（同 v10 `logout()` 的非 AJAX 分支：作废登录
     * 态 + 清 Cookie）。弹窗 `api.php/user/login*` 签发的 v10 三件套 Cookie
     * 亦须一并清空（`LegacyUserAuthResolver::clearLoginCookies`），否则
     * `resolvePageUser()` 仍会认为已登录。未持有 token（本来就未登录）时
     * 同样跳转，不报错——幂等。
     */
    public function logout(): Response
    {
        $tokens = array_unique(array_filter([
            UserAuthService::bearerToken($this->request),
            MemberPageCookie::token($this->request),
        ]));

        foreach ($tokens as $token) {
            try {
                $this->userAuthService->logout($token);
            } catch (Throwable $e) {
                // 登出失败不应该拦住跳转——同 InviteVisitService::trackVisit()
                // 既定口径，一次登出动作的失败不该让会员卡在当前页面出不去。
                Log::warning('UserAuthService::logout() 失败，仍照常跳转：' . $e->getMessage());
            }
        }

        $response = MemberPageCookie::clear(redirect('/user/login'), $this->request);

        return $this->legacyUserAuthResolver->clearLoginCookies($response);
    }

    /**
     * 登录/注册壳：把 URL 上的 invite_code 带进模板。UID 链接保持 UID，
     * 避免重复邀请码或邀请码变更时把注册关系指向其他会员。
     *
     * @return array<string, mixed>
     */
    private function authEnvelope(?string $inviteCode = null): array
    {
        $available = $this->oauthLoginService->availableProviders();

        return array_merge($this->baseEnvelope(), [
            'invite_code'     => $inviteCode ?? $this->queryInviteCode(),
            'oauth_providers' => array_values(array_filter(self::THEME_OAUTH_PROVIDERS, static fn (string $p): bool => in_array($p, $available, true))),
        ]);
    }

    private function queryInviteCode(): string
    {
        $value = $this->request->get('invite_code', '');
        $raw   = is_scalar($value) ? strtoupper(trim((string) $value)) : '';

        // 非空邀请码优先于 UID，包括 v10 的 L 和十六进制兜底码；超长保留 21 字符，
        // 让注册校验拒绝而非悄悄退回 UID，避免绑定错误的邀请人。
        return mb_substr($raw, 0, 21);
    }

    /**
     * 会员落点：仅 kanju 缺 `user/index` 时回首页；其它主题及未启用模板时保持旧行为。
     *
     * @param array<string, int|string> $query
     */
    private function memberHomeUrl(array $query = []): string
    {
        $base = $this->usesKanjuHome() ? '/' : '/user/index';

        if ($query === []) {
            return $base;
        }

        return $base . '?' . http_build_query($query);
    }

    private function usesKanjuHome(): bool
    {
        $active = $this->request->activeTemplatePack ?? (string) ($this->configService->get('template')['active'] ?? '');

        return $active === 'kanju' && !ThemeRenderer::templateExists($this->app, 'user/index');
    }
}
