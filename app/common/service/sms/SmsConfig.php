<?php

declare(strict_types=1);

namespace app\common\service\sms;

/**
 * 一次发短信所需的凭据参数（阶段 10「通知体系」计划任务包 10C「短信
 * 通道」）。两个驱动共用同一套字段形状（`AccessKeyId`+`AccessKeySecret`
 * 之于阿里云、`SecretId`+`SecretKey` 之于腾讯云，结构上是同一种"公钥+私钥"
 * 凭据对，不必各开一组字段），`appId` 只有腾讯云用到（`SmsSdkAppId`，
 * 阿里云驱动忽略该字段）；每次调用都带上完整参数、不缓存在长生命周期
 * 单例的属性上——保持无状态（规范第一条铁律），同 `app\common\service\
 * mail\MailerConfig` 的既定做法。
 *
 * `appKey`：仅腾讯云旧版接口驱动 `tencent_v5` 用到（v10 `sms.qcloud.appkey`，），与 `appId` 配对签名。
 */
final class SmsConfig
{
    public function __construct(
        public readonly string $accessKeyId,
        public readonly string $accessKeySecret,
        public readonly string $signName,
        public readonly string $appId,
        public readonly string $appKey = '',
    ) {
    }
}
