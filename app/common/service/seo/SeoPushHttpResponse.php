<?php

declare(strict_types=1);

namespace app\common\service\seo;

/**
 * SEO 推送目标端点对一次推送请求的原始响应（阶段 13「系统设置与外部
 * 整合」计划任务包 13E）。与 `app\common\service\webpush\PushHttpResponse`
 * 的差异：这里保留 `body`——百度实时推送接口即使业务失败也可能返回
 * HTTP 200（错误信息包在 JSON body 里，见 `SeoPushService::pushBaidu()`），
 * 必须解析响应体才能判定是否真的推送成功。
 */
final class SeoPushHttpResponse
{
    public function __construct(
        public readonly int $status,
        public readonly string $body,
    ) {
    }
}
