<?php

declare(strict_types=1);

namespace app\web\controller;

use app\BaseController;
use think\Response;

/**
 * 存活探针（阶段 19A 返工）：`GET /healthz`。
 *
 * 取代原先挂在 `/` 上的探针角色——`/` 现在是真实首页（渲染分类/影片
 * 列表），维护模式必须覆盖首页，不能再拿它当健康检查豁免路由；改为
 * 这个专用端点，与 `MaintenanceMode` 中间件的豁免清单同步（见该类
 * `WEB_EXEMPT_PATHS`）。
 *
 * 刻意保持最简：不查库、不读缓存业务数据、不走 `ThemeRenderer`，返回
 * 常量纯文本，`Cache-Control: no-store` 防止任何中间层/浏览器缓存把
 * 一次瞬时故障的响应当成长期真相。部署侧健康检查、CDN 回源探测等
 * 系统对系统的存活判断应指向这个路径，不再指向 `/`。
 */
final class Healthz extends BaseController
{
    public function index(): Response
    {
        return self::probeResponse();
    }

    /** 同一份应答也由最外层的 `HealthzShortCircuit` 直接返回，请求实际不会走到 `index()`。 */
    public static function probeResponse(): Response
    {
        return response('ok', 200)->header([
            'Content-Type'  => 'text/plain; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}
