<?php

declare(strict_types=1);

namespace app\common\service\auth;

/**
 * 会员口令统一校验器：v10 `mac_verify_password()`（`application/common.php:442-473`）认的四种口令
 * 存储形态，升级后都要能用原口令登录、改密、绑定。
 *
 * **存储格式**（`user.password`）：
 *
 * | 形态 | 存储值 | 来源 |
 * |---|---|---|
 * | bcrypt 等 `password_hash()` 产物 | 原样 | v11 原生；v10 已升级过的会员 |
 * | v10 旧形态 | `v10md5$` + 32 位十六进制 | 迁移时由 {@see self::tagV10()} 写入：v10 小写 md5 原样加前缀，明文先 md5 |
 * | 不带前缀的 32 位十六进制 | 原样 | 本 issue 之前迁移过的库（迁移只在会员首次插入时写口令，不会被重迁改写） |
 * | 空串 | 空串 | 永远校验失败 |
 *
 * **旧形态的校验**：对候选 c ∈ {r, f_new(r), f_old(r)} 比较 `md5(c)`，其中 f(r) = `htmlspecialchars(urldecode(trim(r)))`。
 * v10 的 `htmlspecialchars` 不带 flags，取运行时 PHP 的默认值，而 PHP 8.1 起默认值从 `ENT_COMPAT | ENT_HTML401`
 * 改成了 `ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401`；同一个站点的哈希可能是不同 PHP 年代写入的，两种都试。旧 flags
 * 的输出里 `&` 一律编码为 `&amp;`，不会出现新 flags 才有的 `&#039;`，所以两种同时试不会让任何不该通过的口令通过。
 * 候选为空串时跳过（v10 不接受空口令；旧 flags 遇非法 UTF-8 返回空串，不能因此让任意非法输入匹配 `md5('')`）。
 * **不比较 `stored === raw`**：提交哈希值本身不能登录（v10 注释里的「漏洞 8」）。v10 明文形态在迁移时已转成
 * `md5(明文)`，`md5(c) === md5(P)` 即 `c === P`，与 v10 第 5 步的明文比较结果相同。
 *
 * **时序**：旧形态与空串路径都额外对固定假哈希跑一次 `password_verify()`（结果丢弃），耗时与 bcrypt 路径、
 * 调用方「账号不存在时对假哈希校验」的路径对齐，不能据此探测「这个账号还没登录过、口令仍是 v10 迁移值」。
 */
final class LegacyPasswordVerifier
{
    public const PREFIX = 'v10md5$';

    /** 只用于耗时对齐的固定假哈希（`password_hash()` 产物，对应的口令无意义）。 */
    private const DUMMY_HASH = '$2y$10$MBXzUEKwxPs6dxKJybW7oelKTO0tdFYUqucleZjJ2lMP.9sAHMAba';

    public static function verify(string $raw, string $stored): bool
    {
        $legacy = self::legacyHex($stored);
        if ($legacy === null && $stored !== '') {
            return password_verify($raw, $stored);
        }

        password_verify($raw, self::DUMMY_HASH);
        if ($legacy === null || $legacy === '') {
            return false;
        }

        $matched = false;
        foreach (self::candidates($raw) as $candidate) {
            $matched = hash_equals($legacy, md5($candidate)) || $matched;
        }

        return $matched;
    }

    /**
     * 旧形态（带前缀或不带前缀的 32 位十六进制）校验通过后应改写成 `password_hash()`。
     */
    public static function needsRehash(string $stored): bool
    {
        return self::legacyHex($stored) !== null;
    }

    /**
     * v10 `user_pwd` 列值 → v11 存储格式（判定照 v10 `mac_verify_password()`：`$2` 开头是 bcrypt；
     * 小写 32 位十六进制是 md5；其余非空值是明文——大写十六进制在 v10 里同样走明文比较）。
     */
    public static function tagV10(string $v10Password): string
    {
        if ($v10Password === '' || str_starts_with($v10Password, '$2')) {
            return $v10Password;
        }

        if (preg_match('/^[0-9a-f]{32}$/', $v10Password) === 1) {
            return self::PREFIX . $v10Password;
        }

        return self::PREFIX . md5($v10Password);
    }

    /**
     * 旧形态返回小写十六进制；带前缀但其后不是 32 位十六进制返回空串（畸形，一律失败）；不是旧形态返回 null。
     */
    private static function legacyHex(string $stored): ?string
    {
        if (str_starts_with($stored, self::PREFIX)) {
            $hex = substr($stored, strlen(self::PREFIX));

            return preg_match('/^[0-9a-fA-F]{32}$/', $hex) === 1 ? strtolower($hex) : '';
        }

        return preg_match('/^[0-9a-fA-F]{32}$/', $stored) === 1 ? strtolower($stored) : null;
    }

    /**
     * @return array<int, string>
     */
    private static function candidates(string $raw): array
    {
        $decoded = urldecode(trim($raw));

        return array_values(array_unique(array_filter([
            $raw,
            htmlspecialchars($decoded, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401),
            htmlspecialchars($decoded, ENT_COMPAT | ENT_HTML401),
        ], static fn (string $candidate): bool => $candidate !== '')));
    }
}
