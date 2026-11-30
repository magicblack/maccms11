<?php

declare(strict_types=1);

namespace app\common\service\sms;

/**
 * 一条待发短信的收件手机号/模板 code/模板变量（阶段 10「通知体系」计划
 * 任务包 10C「短信通道」）。短信模板正文本身登记在服务商控制台（阿里云/
 * 腾讯云后台），本类不携带正文文本——这一点与
 * `app\common\service\mail\MailMessage`（本地渲染 subject/body 全文）不同，
 * 是短信服务商 API 的固有形状，不是本仓库的设计选择。
 */
final class SmsMessage
{
    /**
     * @param array<int|string, string> $params 模板变量：阿里云按变量名
     *                                       （字符串键，不带花括号）关联，
     *                                       腾讯云按位置（数字键，PHP 对
     *                                       形如 `'0'` 的数组键会自动转成
     *                                       int，因此类型允许 `int|string`
     *                                       混合）关联，各驱动自行按自己的
     *                                       序列化约定组装进请求参数
     */
    public function __construct(
        public readonly string $to,
        public readonly string $templateCode,
        public readonly array $params,
    ) {
    }
}
