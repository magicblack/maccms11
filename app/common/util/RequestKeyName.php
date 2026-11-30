<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * 把请求体里的键名放进失败信封 `field`前的过滤：键名来自客户端，只回显形如标识符的
 * （字母、数字、下划线，1–64 字符），其余（超长、带标签或控制字符等）返回 null——信封里不出 `field`，
 * 避免把任意输入原样反射进响应的 `field` 与 `message`。
 */
final class RequestKeyName
{
    public static function forField(int|string $key): ?string
    {
        $name = (string) $key;

        return preg_match('/\A[A-Za-z0-9_]{1,64}\z/', $name) === 1 ? $name : null;
    }
}
