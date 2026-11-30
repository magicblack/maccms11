<?php

declare(strict_types=1);

namespace app\common\service\alert\channel;

/**
 * 告警外部推送渠道驱动契约。
 *
 * 一个渠道一个无状态类，构造时拿到 `config.monitor` 的整份配置与 `SafeHttpClient`。**出站只走
 * `SafeHttpClient::post()`**（协议白名单、目标 IP 黑名单、响应体上限都在那一层），不新建 curl 封装；
 * 单次请求连接 / 总超时 3 秒 / 5 秒（对齐 v10 `PushHttp`，{@see self::CONNECT_TIMEOUT}、{@see self::TOTAL_TIMEOUT}）。
 *
 * **绝不抛异常**：返回 `{ok, reason}`，`reason` 只是固定分类（`ok` / `not_configured` / `host_blocked` / `timeout` /
 * `client_error` / `server_error` / `connection_failed`），**不含 URL、token、secret 或上游 `errmsg`**——Telegram 的 token
 * 在 URL 路径里，钉钉 / 企业微信的 token 在查询串里，任何日志与 `alert_event.notify_reason` 都不允许出现它们。
 */
interface AlertChannelDriverInterface
{
    public const CONNECT_TIMEOUT = 3.0;
    public const TOTAL_TIMEOUT   = 5.0;

    /**
     * @param array<string, mixed> $context 结构化上下文（`status`/`severity`/`rule`/`metric`/…），只有 Webhook 渠道会用到
     *
     * @return array{ok: bool, reason: string}
     */
    public function send(string $subject, string $body, array $context): array;
}
