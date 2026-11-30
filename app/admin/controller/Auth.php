<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\Admin;
use app\common\plugin\HookDispatcher;
use app\common\plugin\PluginRegistry;
use app\common\service\AdminAuthService;
use app\common\service\AdminUnlockService;
use app\common\service\ConfigService;
use app\common\service\IpRegionService;
use app\common\util\ApiResponse;
use app\common\util\ClientIp;
use think\App;
use think\Response;

/**
 * 后台鉴权：登录 / 登出 / 当前管理员信息（docs/contracts/openapi.yaml 的 admin-auth 标签）。
 */
final class Auth extends BaseController
{
    public function __construct(
        App $app,
        private readonly AdminAuthService $authService,
        private readonly HookDispatcher $hookDispatcher,
        private readonly ConfigService $configService,
        private readonly AdminUnlockService $unlockService,
        private readonly IpRegionService $ipRegion,
    ) {
        parent::__construct($app);
    }

    public function login(): Response
    {
        $data = $this->request->post();

        // BaseController::validate() 校验通过时返回 true（不是数据），失败时抛
        // ValidateException；这里只借用它的校验/抛异常行为，数据仍取原始 $data。
        // captcha_id/captcha_code（阶段 19C「图形验证码与找回密码」计划
        // 新增）是否必填取决于 `config.security.admin_login_verify`
        // （P4 起默认 `true`，与 v10 出厂一致），由 AdminAuthService::login() 判断。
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

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * 钩子点"后台登录页数据"的落点（阶段 18「插件体系」计划任务包
     * 18A）。免鉴权（`app/admin/route/route.php` 未挂 `AdminAuth`），只
     * 返回插件贡献的数据（`ext`）及登录页是否须图形验证码（`captcha_required`，
     * 只读 `config.security.admin_login_verify`，不含其它 security 键）。
     * 18B 的 `adminloginbg` 插件会监听 `admin.login_page.data` 贡献背景图数据。
     */
    public function loginPage(): Response
    {
        $result = $this->hookDispatcher->filter(PluginRegistry::HOOK_ADMIN_LOGIN_PAGE_DATA, ['ext' => []]);
        $ext    = (is_array($result) && is_array($result['ext'] ?? null)) ? $result['ext'] : [];

        /** @var array{admin_login_verify?: bool} $security */
        $security = $this->configService->get('security');

        return ApiResponse::ok([
            'ext'              => $ext,
            'captcha_required' => (bool) ($security['admin_login_verify'] ?? false),
        ], (string) $this->request->traceId);
    }

    public function logout(): Response
    {
        $token = AdminAuthService::bearerToken($this->request);

        if ($token !== null) {
            $this->authService->logout($token);
        }

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }

    public function me(): Response
    {
        /** @var Admin $admin */
        $admin = $this->request->authUser;

        return ApiResponse::ok([
            'id'   => $admin->id,
            'name' => $admin->name,
            'auth' => $admin->auth ?? [],
            'lang' => $admin->lang,
            // （v10 `admin\controller\Index::index`）：本次请求 IP 的省份名；库内查不到（境外、IPv6、内网）为空串，
            // 由前端按界面语言显示「其它」（v10 在后端写死中文，v11 九语言后台不在后端写死文案，）。
            'ip_region' => $this->ipRegion->province(ClientIp::resolve($this->request)),
        ], (string) $this->request->traceId);
    }

    /**
     * 管理员自助改密码（阶段 7「用户与账号」计划任务包 7C，协调者裁定并入
     * 本包）：只要求登录（`AdminAuth` 中间件），不额外挂权限点——任何管理员
     * 都应该能改自己的密码。业务规则见 `AdminAuthService::changePassword()`。
     */
    public function updatePassword(): Response
    {
        /** @var Admin $admin */
        $admin = $this->request->authUser;
        $data  = (array) $this->request->put();

        $this->validate($data, [
            'old_password' => 'require|string',
            'new_password' => 'require|string',
        ]);

        $this->authService->changePassword($admin, (string) $data['old_password'], (string) $data['new_password']);

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }

    /**
     * `POST /admin/auth/unlock`：锁屏解锁，校验当前管理员密码，
     * 错误 422 `admin_unlock_password_incorrect`，超限 429。
     */
    public function unlock(): Response
    {
        /** @var Admin $admin */
        $admin = $this->request->authUser;
        $data  = (array) $this->request->post();

        if (array_diff_key($data, ['password' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $this->validate($data, ['password' => 'require|string']);

        $this->unlockService->unlock($admin, (string) $data['password']);

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }
}
