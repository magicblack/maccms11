<?php

declare(strict_types=1);

namespace app\common\service;

/**
 * 邀请码候选出号（从 `UserInviteService` 拆出，）：8 位，去掉 `0`/`O`、`1`/`I`/`L` 后的 31 个字符。查重与写入在
 * `UserInviteService`。不是 `final`：测试换成会重复出号的实现，才能验证查重真的在起作用（随机空间 31⁸，真随机下撞不到）。
 */
class InviteCodeGenerator
{
    private const ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
    private const LENGTH   = 8;

    public function next(): string
    {
        $last = strlen(self::ALPHABET) - 1;
        $code = '';

        for ($i = 0; $i < self::LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, $last)];
        }

        return $code;
    }
}
