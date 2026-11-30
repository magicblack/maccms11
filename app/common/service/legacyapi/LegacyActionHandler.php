<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\Request;
use think\Response;

/**
 * `api.php/<controller>/<action>` 形态的 v10 `PublicApi` 家族兼容控制器
 * 统一入口（阶段 19L「v10 旧入口兼容」计划批次五）：`app\api\middleware\
 * LegacyApiPhpDispatch` 解析出 `<action>` 后调用 `handle()`，实现类内部按
 * 动作名分派，未知动作自行兜底。
 */
interface LegacyActionHandler
{
    public function handle(string $action, Request $request): Response;
}
