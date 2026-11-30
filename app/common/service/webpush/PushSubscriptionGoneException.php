<?php

declare(strict_types=1);

namespace app\common\service\webpush;

use RuntimeException;

/**
 * 推送服务对某条 `push_subscription` 返回 404/410（阶段 10「通知体系」
 * 计划任务包 10D，v11 取舍 8）：订阅已失效（用户卸载/清除数据/更换设备
 * 等），调用方应删除该订阅行，不再重试。区别于
 * `app\common\service\http\NetworkException`（那是"这次请求没能拿到可用
 * 响应"，本类是"请求成功送达、响应明确说这个订阅不存在了"）。
 */
final class PushSubscriptionGoneException extends RuntimeException
{
}
