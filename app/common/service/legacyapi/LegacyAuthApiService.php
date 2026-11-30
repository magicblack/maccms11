<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\user\LegacyUserAuthResolver;
use app\common\service\user\LegacyUserPortrait;
use app\common\service\UserAccessService;
use app\common\service\UserAuthService;
use app\common\util\ClientIp;
use app\common\util\LegacyApiEnvelope;
use app\Request;
use think\facade\Db;
use think\Response;

/**
 * v10 `application/api/controller/Auth.php` 的三个动作：`jwt`、
 * `me`、`permission`。`Auth` 不挂 `PublicApi` trait（不受
 * `publicapi_*` 网关控制）；会员一律按 v10 凭证（JWT / Cookie 三件套）识别。
 *
 * 判断顺序与信封照 v10 `Auth::jwt()`（`Auth.php:361-409`）：JWT 未启用 1004 → 非 POST 1001 → 登录（失败透传
 * `User::login()` 的码：必填 1001、验证码 1002、查无/停用/密码错 1003）→ 签发。登录复用 `UserAuthService::login()`
 * （它写 `login` 与 `api_token` 两条风控日志，对应 v10 `User::login()` 与 `Auth::jwt()` 各写的一条），签发与换新
 * `random` 在 `LegacyUserAuthResolver::issueJwt()`。
 *
 * 偏离（架构强制）：v10 验证码存在 PHP 会话里，只传 `verify`；v11 无会话，`user.login_verify` 开启时还需
 * `captcha_id`，缺了按验证码错误返回 1002。
 */
final class LegacyAuthApiService implements LegacyActionHandler
{
    public function __construct(
        private readonly LegacyUserAuthResolver $authResolver,
        private readonly UserAuthService $userAuthService,
        private readonly UserAccessService $userAccessService,
        private readonly LegacyApiSupport $support,
    ) {
    }

    public function handle(string $action, Request $request): Response
    {
        return match ($action) {
            'jwt'        => $this->jwt($request),
            'me'         => $this->me($request),
            'permission' => $this->permission($request),
            default      => LegacyApiEnvelope::fail(404, LegacyLang::t('legacy/action_not_found')),
        };
    }

    private function jwt(Request $request): Response
    {
        if (!$this->authResolver->jwtEnabled()) {
            return LegacyApiEnvelope::fail(1004, 'JWT disabled');
        }
        if (!$request->isPost()) {
            return LegacyApiEnvelope::fail(1001, 'POST required');
        }

        $param = (array) $request->param();
        $name  = trim((string) ($param['user_name'] ?? ''));
        $pwd   = trim((string) ($param['user_pwd'] ?? ''));

        // v10 `User::login()` 用 `empty()` 判必填，字符串 "0" 也算空。
        if (in_array($name, ['', '0'], true) || in_array($pwd, ['', '0'], true)) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('model/user/input_require'));
        }

        $captchaId   = trim((string) ($param['captcha_id'] ?? ''));
        $captchaCode = trim((string) ($param['verify'] ?? ''));

        // ：登录名形如邮箱时按邮箱查（v10 `User::login()`），签发给实际命中的会员，不按名称重查。
        try {
            $user = $this->userAuthService->loginReturningUser($name, $pwd, ClientIp::resolve($request), $captchaId, $captchaCode)['user'];
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::CaptchaInvalid  => LegacyApiEnvelope::fail(1002, LegacyLang::t('verify_err')),
                ErrorCode::TooManyRequests => LegacyApiEnvelope::fail(1020, LegacyLang::t('legacy/login_rate_limited')),
                default                    => LegacyApiEnvelope::fail(1003, LegacyLang::t('model/user/not_found')),
            };
        }

        $jwt = $this->authResolver->issueJwt($user);

        return LegacyApiEnvelope::ok([
            'token_type'   => 'Bearer',
            'access_token' => $jwt['token'],
            'expires_in'   => $jwt['ttl'],
        ], 'ok');
    }

    /**
     * v10 `Auth::me()`（`Auth.php:33-80`）：恒 `code=1`；游客 `is_login=0` 且其余字段全 0/空串。`group_id` 取主组
     * （v10 取 `user.group_id` 逗号串第一个），`group_name` 为该组名，`vip_expire_time` 为 VIP 到期 Unix 时间戳（没有为 0）。
     */
    private function me(Request $request): Response
    {
        $user = $this->support->currentUser($request);
        if ($user === null) {
            return LegacyApiEnvelope::ok([
                'is_login'        => 0,
                'user_id'         => 0,
                'user_name'       => '',
                'nick_name'       => '',
                'group_id'        => 0,
                'group_name'      => '',
                'points'          => 0,
                'user_portrait'   => '',
                'vip_expire_time' => 0,
            ], 'ok');
        }

        $groupId = $this->userAccessService->primaryGroupId($user->id);
        $vipEnd  = (string) ($user->vip_end_at ?? '');

        return LegacyApiEnvelope::ok([
            'is_login'        => 1,
            'user_id'         => $user->id,
            'user_name'       => (string) $user->name,
            'nick_name'       => (string) $user->nick_name,
            'group_id'        => $groupId,
            'group_name'      => (string) ($this->support->groupRow($groupId)['group_name'] ?? ''),
            'points'          => (int) $user->points,
            'user_portrait'   => LegacyUserPortrait::of((string) $user->portrait),
            'vip_expire_time' => $vipEnd === '' ? 0 : (int) strtotime($vipEnd),
        ], 'ok');
    }

    /**
     * v10 `Auth::permission()`（`Auth.php:97-338`）：按「会员 + 资源」给出五个权限位。判断顺序逐条照 v10：
     * 参数（`mid`∈{1,2,6}、`id`、`action` 白名单，错为 `1001`）→ 资源不存在 `RESOURCE_NOT_FOUND` / 未上线
     * `RESOURCE_OFFLINE`（五位全 0）→ 游客：不能评论、收藏（`NOT_LOGIN`），资源要积分时三位全 0，VIP 专属时三位全 0
     * （`VIP_REQUIRED`）→ 会员：VIP 专属且非 VIP、积分不够（VIP 免积分）、视频下载积分不够、会员组无权限各自清零对应位，
     * `deny_reason` 取第一个命中的原因 → 五位全 1 时 `deny_reason` 清空 → 带 `action` 时只回该位。
     *
     * 「VIP」照 v10：有效组里存在 id ≥ 3 的组（v11 有效组已剔除过期 VIP 组，等价于 v10 的「且未过期」）。
     * `mid=6` 是 v10 这个接口自己的漫画编号（与站内模块号 12 不同），照收。回收站里的内容按「不存在」处理。
     *
     * 偏离（类别 3，v10 明显 bug，计划第二节第 1、2 条）：会员组判定用 popedom 播放列（可播/可读）与下载列（可下载），
     * 不用 v10 写错的详情列/播放列；VIP 专属用会员组现算结果，不读 v10 从不写入的 `type_extend.type_is_vip_exclusive`。
     */
    private function permission(Request $request): Response
    {
        $param  = (array) $request->param();
        $mid    = is_scalar($param['mid'] ?? null) ? (int) $param['mid'] : 0;
        $id     = is_scalar($param['id'] ?? null) ? (int) $param['id'] : 0;
        $action = is_scalar($param['action'] ?? null) ? trim((string) $param['action']) : '';

        if ($mid < 1 || $id < 1) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('legacy/param_mid_id_required'));
        }
        if ($action !== '' && !in_array($action, ['play', 'read', 'download', 'comment', 'favorite'], true)) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('legacy/param_action_invalid'));
        }

        $resource = match ($mid) {
            1       => Db::name('vod')->where('id', $id)->whereNull('recycled_at')->field('status,points_play,points_down,type_id')->find(),
            2       => Db::name('art')->where('id', $id)->whereNull('recycled_at')->field('status,points,points_detail,type_id')->find(),
            6       => Db::name('manga')->where('id', $id)->whereNull('recycled_at')->field('status,points,type_id')->find(),
            default => false,
        };
        if ($resource === false) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('legacy/param_mid_unsupported'));
        }

        $user    = $this->support->currentUser($request);
        $isLogin = $user !== null ? 1 : 0;
        $isVip   = 0;
        if ($user !== null && max([0, ...$this->userAccessService->effectiveGroupIds($user->id)]) >= 3) {
            $isVip = 1;
        }
        $head = ['is_login' => $isLogin, 'is_vip' => $isVip, 'resource' => ['mid' => $mid, 'id' => $id]];

        if ($resource === null || (int) $resource['status'] !== 1) {
            return LegacyApiEnvelope::ok($head + [
                'can_play'    => 0, 'can_read' => 0, 'can_download' => 0, 'can_comment' => 0, 'can_favorite' => 0,
                'deny_reason' => $resource === null ? 'RESOURCE_NOT_FOUND' : 'RESOURCE_OFFLINE',
            ], 'ok');
        }

        $points = match ($mid) {
            1       => (int) $resource['points_play'],
            2       => (int) $resource['points_detail'] > 0 ? (int) $resource['points_detail'] : (int) $resource['points'],
            default => (int) $resource['points'],
        };
        $typeId       = (int) $resource['type_id'];
        $vipExclusive = $typeId > 0 && $this->support->isVipExclusive($typeId) === 1;
        $can          = ['can_play' => 1, 'can_read' => 1, 'can_download' => 1, 'can_comment' => 1, 'can_favorite' => 1];
        $deny         = '';
        $denyPlayRead = static function () use (&$can): void {
            $can['can_play'] = 0;
            $can['can_read'] = 0;
        };

        if ($user === null) {
            $can['can_comment']  = 0;
            $can['can_favorite'] = 0;
            $deny                = 'NOT_LOGIN';
            if ($points > 0) {
                $denyPlayRead();
                $can['can_download'] = 0;
            }
            if ($vipExclusive) {
                $denyPlayRead();
                $can['can_download'] = 0;
                $deny                = 'VIP_REQUIRED';
            }
        } else {
            $userPoints = (int) $user->points;
            if ($vipExclusive && $isVip === 0) {
                $denyPlayRead();
                $can['can_download'] = 0;
                $deny                = 'VIP_REQUIRED';
            }
            if ($points > 0 && $isVip === 0 && $userPoints < $points) {
                $denyPlayRead();
                $deny = 'POINTS_NOT_ENOUGH';
            }
            if ($mid === 1 && $isVip === 0) {
                $downPoints = (int) $resource['points_down'];
                if ($downPoints > 0 && $userPoints < $downPoints) {
                    $can['can_download'] = 0;
                    $deny                = $deny === '' ? 'POINTS_NOT_ENOUGH' : $deny;
                }
            }
            if ($typeId > 0) {
                if (!$this->userAccessService->groupAllows($user->id, $typeId, 'play')) {
                    $denyPlayRead();
                    $deny = $deny === '' ? 'GROUP_PERMISSION_DENIED' : $deny;
                }
                if (!$this->userAccessService->groupAllows($user->id, $typeId, 'down')) {
                    $can['can_download'] = 0;
                    $deny                = $deny === '' ? 'GROUP_PERMISSION_DENIED' : $deny;
                }
            }
        }

        if (!in_array(0, $can, true)) {
            $deny = '';
        }

        if ($action !== '') {
            $key = ['play' => 'can_play', 'read' => 'can_read', 'download' => 'can_download', 'comment' => 'can_comment', 'favorite' => 'can_favorite'][$action];

            return LegacyApiEnvelope::ok($head + [$key => $can[$key], 'deny_reason' => $can[$key] === 1 ? '' : $deny], 'ok');
        }

        return LegacyApiEnvelope::ok($head + $can + ['deny_reason' => $deny], 'ok');
    }
}
