<?php

declare(strict_types=1);

namespace app\common\service\webpush;

/**
 * Web Push 推送服务（FCM/Mozilla autopush/…）对一次投递请求的原始响应
 * （阶段 10「通知体系」计划任务包 10D）。响应体本身不承载任何业务信息
 * （推送服务通常只在状态码上表达"收下了/订阅失效/出错"），因此不保留 body。
 */
final class PushHttpResponse
{
    /**
     * @param array<string,string> $headers 响应头，键统一转小写
     */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
    ) {
    }
}
