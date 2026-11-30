<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * 域名归一化（阶段 14「SEO、静态化、多域名」计划任务包 14A，v11 取舍 3：
 * `Host` 头不可信）。
 *
 * `domain` 表与 `DomainResolver` 共用同一套归一化规则，保证 `EXAMPLE.COM`、
 * `example.com.`（末尾多一个点，DNS 语法上合法）、`example.com:8080`
 * （带端口）三种写法归一化后落到同一个字符串，能命中同一条白名单记录/
 * 撞上同一个唯一索引。
 *
 * 步骤（顺序不可颠倒）：
 * 1. 去首尾空白。
 * 2. 去端口——从最后一个 `:` 截断（域名本身不含 `:`，请求 `Host` 头的
 *    `host:port` 形式只可能在这一处出现冒号；不处理 IPv6 字面量，本表
 *    只登记域名不登记裸 IP）。
 * 3. 去末尾的点（可能不止一个，如 `example.com..`）。
 * 4. 小写。
 * 5. IDN（含中文等非 ASCII 域名）转 punycode ASCII 形式
 *    （`idn_to_ascii()`，`ext-intl`，`deploy/Dockerfile` 已装）；已经是
 *    ASCII 的域名原样返回。转换失败（`idn_to_ascii()` 返回 `false`，如
 *    输入包含非法码点）判定为非法域名。
 * 6. 用 RFC 1035 标签规则做字符白名单校验（每段 1-63 个 `[a-z0-9-]`，
 *    首尾不能是 `-`，段间用 `.` 分隔，整串不超过 253 字符）；不满足则
 *    判定为非法域名。
 *
 * 任一步骤判定非法，`normalize()` 返回 `null`，调用方（`DomainService`
 * 建/改域名走 `validation_failed`；`DomainResolver` 解析请求 `Host` 头
 * 走「未命中白名单」的回落主域分支——不对不合法的原始输入做任何进一步
 * 处理，尤其不会把它当成缓存 key 的一部分，见该类文档「防缓存 key 膨胀」
 * 一节）。
 */
final class DomainNormalizer
{
    private const MAX_LENGTH = 253;

    private const LABEL_PATTERN = '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/';

    public static function normalize(string $raw): ?string
    {
        $host = trim($raw);
        if ($host === '') {
            return null;
        }

        // 去端口：只在最后一个 `:` 之后是纯数字时才当作端口截断，避免误伤
        // 本身就不合法但恰好含 `:` 的输入（截断后仍会在后面的字符白名单
        // 校验里被拒绝）。
        $colonPos = strrpos($host, ':');
        if ($colonPos !== false && ctype_digit(substr($host, $colonPos + 1))) {
            $host = substr($host, 0, $colonPos);
        }

        // 去末尾的点（可能不止一个）。
        $host = rtrim($host, '.');
        if ($host === '') {
            return null;
        }

        $host = strtolower($host);

        // 已是纯 ASCII 时 idn_to_ascii 原样返回（不改变大小写以外的字符），
        // 非 ASCII（IDN）时转 punycode；INTL_IDNA_VARIANT_UTS46 是当前
        // 唯一推荐变体（旧的 INTL_IDNA_VARIANT_2003 已废弃）。
        $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        if ($ascii === false || $ascii === '') {
            return null;
        }

        if (strlen($ascii) > self::MAX_LENGTH) {
            return null;
        }

        $labels = explode('.', $ascii);
        foreach ($labels as $label) {
            if (preg_match(self::LABEL_PATTERN, $label) !== 1) {
                return null;
            }
        }

        return $ascii;
    }
}
