<?php

declare(strict_types=1);

namespace app\common\service\user;

use app\common\service\ConfigService;
use app\common\util\ClientIp;
use app\common\util\LegacyApiEnvelope;
use app\common\util\LegacyDomainAuth;
use app\Request;
use think\Response;

/**
 * v10 `PublicApi::check_config()` 的 v11 重实现（阶段 19L「v10 旧入口
 * 兼容」计划批次四，设计文档第 4.1 节）：挂 `PublicApi` trait 的 27 个
 * v10 控制器共用同一份总网关，`api.publicapi.status`（本类对应
 * `legacy.publicapi_status`）关闭时输出纯文本 `closed`；`charge=1`
 * （`legacy.publicapi_charge`）时按 `legacy.publicapi_auth`（`#` 分隔
 * 域名/IP 列表）做 IP 白名单，未授权同样输出纯文本（同 v10
 * `checkDomainAuth()`）。
 *
 * 与 (a) 类 `LegacyProvideService` 的六份各自独立的
 * `provide_status_<type>`/`provide_charge_<type>`/`provide_auth_<type>`
 * 不同——这里只有**一份**，对本批次的 `User`/`UserPm` 与后续批次的
 * G1~G3 全部控制器统一生效，IP 白名单判断复用同一个
 * `app\common\util\LegacyDomainAuth`（第 4.2 节「与已有 provide 的 IP
 * 白名单逻辑抽成共用」）。
 *
 * 判断顺序照 v10：先看 `status`（总开关），再看 `charge`/`auth`
 * （IP 白名单）——颠倒顺序会把"功能没开"误报成"你没权限"（同批次二
 * `LegacyProvideService` 类文档同一条口径）。
 */
final class LegacyPublicApiGate
{
    public function __construct(private readonly ConfigService $configService)
    {
    }

    /**
     * 通过返回 `null`；不通过返回应当直接输出的 `Response`。
     */
    public function check(Request $request): ?Response
    {
        /** @var array{publicapi_status: bool, publicapi_charge: bool, publicapi_auth: string} $cfg */
        $cfg = $this->configService->get('legacy');

        if (!(bool) $cfg['publicapi_status']) {
            return LegacyApiEnvelope::closed();
        }

        if ((bool) $cfg['publicapi_charge']) {
            $ip = ClientIp::resolve($request);
            if (!LegacyDomainAuth::isAuthorized($ip, (string) $cfg['publicapi_auth'])) {
                return LegacyApiEnvelope::authError();
            }
        }

        return null;
    }
}
