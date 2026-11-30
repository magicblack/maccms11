<?php

declare(strict_types=1);

namespace app\web\controller;

use app\BaseController;
use app\common\service\InviteVisitService;
use app\common\util\ClientIp;
use app\Request;
use think\App;
use think\facade\Log;
use think\Response;
use Throwable;

/**
 * 前台会员相关的公开（无需登录）动作（阶段 19「邀请奖励与多级分佣体系」
 * 计划任务包 19I-1，设计文档第 4.3.2、4.7 节，对应 v10
 * `application/index/controller/User.php::visit()`）。
 */
final class User extends BaseController
{
    public function __construct(App $app, private readonly InviteVisitService $inviteVisitService)
    {
        parent::__construct($app);
    }

    /**
     * `GET /user/invite-visit?code=<邀请码>&redirect=<跳转路径>`：邀请人
     * 访问链接埋点，无需登录。**无论奖励是否成功发放**（功能关闭/邀请码
     * 无效/当日次数已达上限/内部异常），最终一律 302 跳转，访客无感——
     * `trackVisit()` 内部任何未预期的异常都在这里兜住，不让一次积分记账
     * 故障连累一次正常的跳转（v10 同款行为：控制器无论如何都会 302）。
     */
    public function inviteVisit(): Response
    {
        $code     = (string) $this->request->get('code', '');
        $redirect = (string) $this->request->get('redirect', '/');
        $ip       = ClientIp::resolve($this->request);

        try {
            $this->inviteVisitService->trackVisit($code, $ip, $this->refererHeader());
        } catch (Throwable $e) {
            Log::warning('InviteVisitService::trackVisit() 失败，仍照常跳转：' . $e->getMessage());
        }

        return redirect(self::resolveRedirectTarget($this->request, $redirect));
    }

    /**
     * `GET /user/visit?uid=<会员 id>&url=<跳转>`：v10 旧邀请访问链接。
     * `uid` 照 v10 取 `abs(intval())`，记账与 `invite-visit` 同一个 Service；跳转照 v10 只认带 host 且与本请求同 host 的
     * `url`，相对路径与外站一律跳 `/`。
     */
    public function visit(): Response
    {
        $uid = abs((int) $this->request->get('uid', 0));
        $url = trim((string) $this->request->get('url', ''));

        try {
            $this->inviteVisitService->trackVisitByUserId($uid, ClientIp::resolve($this->request), $this->refererHeader());
        } catch (Throwable $e) {
            Log::warning('InviteVisitService::trackVisitByUserId() 失败，仍照常跳转：' . $e->getMessage());
        }

        $parsed = parse_url($url);

        return redirect(is_array($parsed) && isset($parsed['host']) ? self::resolveRedirectTarget($this->request, $url) : '/');
    }

    /** 请求头 Referer。 */
    private function refererHeader(): string
    {
        $referer = $this->request->header('referer');

        return is_string($referer) ? $referer : '';
    }

    /**
     * 防开放重定向（同请求同 Host 才放行，其它一律回退到 `/`）。
     *
     * 反斜杠必须在 `parse_url()` 之前单独拦截——部分浏览器在导航时把
     * `/\evil.com` 等价处理成 `//evil.com`（协议相对 URL，跳到外部主机），
     * 而 `parse_url()` 不把反斜杠当路径分隔符，看不出这是一次跨主机跳转，
     * 不提前拦截就会被绕过。
     */
    private static function resolveRedirectTarget(Request $request, string $redirect): string
    {
        $redirect = trim($redirect);
        if ($redirect === '' || str_contains($redirect, '\\')) {
            return '/';
        }

        $parsed = parse_url($redirect);
        if (!is_array($parsed)) {
            return '/';
        }

        if (array_key_exists('host', $parsed)) {
            return strcasecmp((string) $parsed['host'], $request->host(true)) === 0 ? $redirect : '/';
        }

        // 无 host：只接受以单个 `/` 开头的根相对路径；`//` 开头的协议相对
        // URL、不以 `/` 开头的相对路径（含 `javascript:`/`mailto:` 等伪协议）
        // 一律拒绝。
        if (!str_starts_with($redirect, '/') || str_starts_with($redirect, '//')) {
            return '/';
        }

        return $redirect;
    }
}
