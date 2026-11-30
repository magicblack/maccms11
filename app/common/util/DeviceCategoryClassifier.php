<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * User-Agent 归一化设备类别（阶段 16「AI 与数据分析」计划任务包 16A，
 * 取舍 8：「UA 只存归一化后的设备/浏览器类别」）。
 *
 * 只做粗粒度分类，**不落库原始 User-Agent 字符串**——原始 UA 里可能携带
 * 罕见浏览器插件/设备型号组合，理论上可用于设备指纹识别，与取舍 8「不
 * 采集可直接识别个人的信息」的精神冲突；分类规则用简单子串匹配（v11
 * 取舍第 7 条同类精神：不引入外部 UA 解析库处理这种非核心链路的次要
 * 需求），四个类别足以支撑 16B 的设备维度聚合，不需要更细的浏览器/系统
 * 版本区分。
 *
 * 判定顺序（先 bot 再 tablet 再 mobile，最后 desktop）：真实爬虫 UA 里
 * 常见同时包含 "mobile"（如部分搜索引擎爬虫自称移动端 UA），必须先排除
 * bot 特征，否则会被误分类成 mobile。
 */
final class DeviceCategoryClassifier
{
    public const DESKTOP = 'desktop';
    public const MOBILE  = 'mobile';
    public const TABLET  = 'tablet';
    public const BOT     = 'bot';
    public const UNKNOWN = 'unknown';

    /** @var array<int, string> */
    private const BOT_HINTS = ['bot', 'spider', 'crawler', 'crawling', 'slurp', 'bingpreview'];

    /**
     * 不自报爬虫身份、但明显不是浏览器的客户端（命令行工具、HTTP 库、无头浏览器）。只用于 {@see isAutomated()}，
     * 不参与 {@see classify()}——设备类别列的既有取值不变。
     *
     * @var array<int, string>
     */
    private const AUTOMATION_HINTS = [
        'curl/', 'wget/', 'python-requests', 'python-urllib', 'python-httpx', 'aiohttp', 'httpie', 'scrapy',
        'go-http-client', 'okhttp', 'java/', 'apache-httpclient', 'libwww-perl', 'lwp::', 'guzzlehttp', 'node-fetch',
        'axios/', 'undici', 'postmanruntime', 'insomnia', 'headlesschrome', 'phantomjs', 'puppeteer', 'playwright', 'selenium',
    ];

    /** @var array<int, string> */
    private const TABLET_HINTS = ['ipad', 'tablet'];

    /** @var array<int, string> */
    private const MOBILE_HINTS = ['mobile', 'iphone', 'android', 'ipod', 'windows phone'];

    /**
     * 是否为自动化客户端：空 UA（真实浏览器一定带 UA）、{@see classify()} 判为 bot，或命中 {@see AUTOMATION_HINTS}。
     * 供「只统计真人浏览」的场景跳过采集（`ServerPageviewTrack`）。
     */
    public static function isAutomated(string $userAgent): bool
    {
        $category = self::classify($userAgent);
        if ($category === self::UNKNOWN || $category === self::BOT) {
            return true;
        }

        $lower = strtolower($userAgent);
        foreach (self::AUTOMATION_HINTS as $hint) {
            if (str_contains($lower, $hint)) {
                return true;
            }
        }

        return false;
    }

    public static function classify(string $userAgent): string
    {
        $ua = trim($userAgent);
        if ($ua === '') {
            return self::UNKNOWN;
        }

        $lower = strtolower($ua);

        foreach (self::BOT_HINTS as $hint) {
            if (str_contains($lower, $hint)) {
                return self::BOT;
            }
        }

        foreach (self::TABLET_HINTS as $hint) {
            if (str_contains($lower, $hint)) {
                return self::TABLET;
            }
        }

        // Android 平板通常不带 "mobile" 关键字，但已被上面的 "tablet" 兜不住时
        // （厂商 UA 千差万别），退而求其次：含 android 但不含 mobile 视为
        // 平板更符合大多数厂商的实际 UA 习惯；含 android 且含 mobile 视为手机。
        if (str_contains($lower, 'android') && !str_contains($lower, 'mobile')) {
            return self::TABLET;
        }

        foreach (self::MOBILE_HINTS as $hint) {
            if (str_contains($lower, $hint)) {
                return self::MOBILE;
            }
        }

        return self::DESKTOP;
    }
}
