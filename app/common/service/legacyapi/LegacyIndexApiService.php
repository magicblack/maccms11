<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\Request;
use think\Response;

/**
 * v10 `api.php/index/<action>`（`application/api/controller/Index.php`，）：只有一个空方法 `index()`，
 * ThinkPHP 5 输出 200 空响应体。
 */
final class LegacyIndexApiService extends AbstractLegacyThemeAjaxService
{
    protected function dispatch(string $action, Request $request): ?Response
    {
        return match ($action) {
            'index' => self::emptyIndex(),
            default => null,
        };
    }
}
