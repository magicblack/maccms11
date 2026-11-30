<?php

declare(strict_types=1);

namespace app\common\service\seo;

/**
 * SEO 推送目标端点显式注册表（阶段 13「系统设置与外部整合」计划任务包
 * 13E「SEO 推送」，v11 取舍 9：「目标端点白名单是代码常量」）。
 *
 * `POST /admin/seo-push` 的 `endpoint` 字段只能是这里登记过的代码，真正
 * 发起请求时使用的目标 URL（`urlFor()`）是本类的 `private const`，不接受
 * 请求方、站长配置或数据库里的任意 URL 拼出来——否则后台就成了一个
 * 目标可控的出站请求器。站长在 `config.seo` 里能配置的只有各端点的
 * 凭据（token/key），不能配置端点本身指向哪里。
 *
 * 同 `app\common\service\sms\SmsDriverRegistry`/
 * `app\common\service\points\PointsBizTypeRegistry` 的既定写法：未来新增
 * 端点只需要在这张表里加一行，不改调用方；未登记的 code 一律
 * `validation_failed`（同 `SmsService::enqueueVerificationCode()` 对
 * `scene` 的既定口径——端点是请求方每次可选的参数，不是持久化配置，不
 * 需要像 `sms.driver` 那样单开一个 `sms_driver_invalid` 错误码）。
 */
final class SeoEndpointRegistry
{
    /** 百度搜索资源平台「实时推送」接口。 */
    public const BAIDU = 'baidu';

    /**
     * 百度「快速收录」（v10 `urlsend/Baidufast`）：与实时推送同一个接口地址，
     * 区别只是用独立的 token（`config.seo.baidufast_token`）。
     */
    public const BAIDUFAST = 'baidufast';

    /** Bing/IndexNow 协议（除 Bing 外 Yandex/Naver 等搜索引擎共用同一协议）。 */
    public const BING = 'bing';

    /** @var array<string, string> 端点代码 => 目标 URL（代码常量，见类文档）。 */
    private const ENDPOINTS = [
        self::BAIDU     => 'https://data.zz.baidu.com/urls',
        self::BAIDUFAST => 'https://data.zz.baidu.com/urls',
        self::BING      => 'https://api.indexnow.org/indexnow',
    ];

    private function __construct()
    {
    }

    public static function isRegistered(string $endpoint): bool
    {
        return array_key_exists($endpoint, self::ENDPOINTS);
    }

    /**
     * @throws \InvalidArgumentException $endpoint 未登记——调用方必须先经
     *                                    `isRegistered()` 校验，这里只做
     *                                    防御性兜底，不是面向请求方的校验点
     */
    public static function urlFor(string $endpoint): string
    {
        if (!self::isRegistered($endpoint)) {
            throw new \InvalidArgumentException('未登记的 SEO 推送端点：' . $endpoint);
        }

        return self::ENDPOINTS[$endpoint];
    }

    /**
     * @return array<int, string>
     */
    public static function known(): array
    {
        return array_keys(self::ENDPOINTS);
    }
}
