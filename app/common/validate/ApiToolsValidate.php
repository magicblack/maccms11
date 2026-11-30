<?php

declare(strict_types=1);

namespace app\common\validate;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use think\Request;

final class ApiToolsValidate
{
    /**
     * @param list<string> $allowed
     * @return array<string, string>
     */
    public function query(Request $request, array $allowed): array
    {
        $query = parse_url($request->server('REQUEST_URI'), PHP_URL_QUERY);
        if ($query === false) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if ($query === null || $query === '') {
            return [];
        }

        $values = [];
        foreach (explode('&', $query) as $pair) {
            $parts = explode('=', $pair, 2);
            $key   = urldecode($parts[0]);
            if (!in_array($key, $allowed, true) || array_key_exists($key, $values)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $values[$key] = urldecode($parts[1] ?? '');
        }

        return $values;
    }
}
