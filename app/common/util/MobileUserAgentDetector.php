<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * 手机设备 User-Agent 判定（阶段 18W「多站（站群）能力」计划任务包 18W-3
 * 「请求识别与站点模板落地」，设计见
 *  第 4 节）。
 *
 * 关键词表逐字照搬 v10 `application/common/behavior/Init.php:69`
 * （大小写不敏感，`preg_match()` 的 `i` 修饰符已经处理大小写，不需要像 v10
 * 那样先 `strtolower()` 一遍再匹配）：
 *
 * `
 * nokia|sony|ericsson|mot|samsung|sgh|lg|philips|panasonic|alcatel|lenovo|
 * meizu|cldc|midp|iphone|wap|mobile|android
 * `
 *
 * 不引入任何第三方设备识别库/GeoIP（与对齐总表 `mainland_ip_limit` 那类
 * 需要选型的能力是完全不同量级的问题，不要混在一起做，见设计文档第 4 节）。
 * 本类是纯函数工具类，不持有任何状态、不发起任何 I/O。
 */
final class MobileUserAgentDetector
{
    private const PATTERN = '/(nokia|sony|ericsson|mot|samsung|sgh|lg|philips|panasonic|alcatel|lenovo|meizu|cldc|midp|iphone|wap|mobile|android)/i';

    public static function isMobile(string $userAgent): bool
    {
        return preg_match(self::PATTERN, $userAgent) === 1;
    }
}
