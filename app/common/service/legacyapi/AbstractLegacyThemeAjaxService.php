<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\util\LegacyApiEnvelope;
use app\Request;
use think\Response;

/**
 * (c) 类兼容控制器的共同骨架。v10 这几个控制器只继承
 * `application/api/controller/Base.php`，不挂 `PublicApi` trait，所以**不过** `publicapi_*` 总网关——与
 * {@see AbstractLegacyApiService} 唯一的区别就是 `handle()` 不调 `LegacyApiSupport::gate()`；参数读取等辅助方法沿用。
 */
abstract class AbstractLegacyThemeAjaxService extends AbstractLegacyApiService
{
    public function handle(string $action, Request $request): Response
    {
        return $this->dispatch($action, $request) ?? LegacyApiEnvelope::fail(404, LegacyLang::t('legacy/action_not_found'));
    }
}
