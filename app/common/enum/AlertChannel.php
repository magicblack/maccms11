<?php

declare(strict_types=1);

namespace app\common\enum;

/**
 * 告警通知渠道白名单枚举（阶段 17「监控与安全」计划任务包 17C； 补齐 v10 的五个外部渠道）。
 *
 * - `Mail`：复用 `app\common\service\mail\MailHostGuard`（SSRF 复检）+
 *   容器绑定的 `app\common\service\mail\MailerInterface`（同
 *   `MailService::testConnection()` 的组合方式），`channel_target` 是
 *   收件邮箱地址。
 * - `Webhook` / `Telegram` / `Dingtalk` / `Wecom` / `Serverchan`：
 *   外部 HTTP 渠道，驱动在 `app\common\service\alert\channel\`，凭据是 `config.monitor` 的**全局**配置（与 v10 一致，规则里只选渠道），
 *   所以这五个渠道的 `channel_target` 必须为空，传非空值 422。
 *
 * 独立审核 17C 返工 P0-2：本包原计划的第二个取值 `Notify`（复用
 * `NotifyService::broadcast()` 写一条 `notify.user_id=0` 的站内广播）
 * 已被移除——`NotifyService::list()` 对 `user_id=0` 的行不做任何角色/
 * 受众过滤，会把告警正文（含端点、失败率、AI 调用失败、限流触发等运维
 * 细节）广播给**全体已登录会员**，与「告警通知不得到达非管理员」的硬
 * 约束冲突。本仓库当前没有「管理员站内信箱」概念，新建一套定向投递
 * 机制超出本次返工范围，故选择直接停用这条渠道而非留着一个会泄漏运维
 * 信息的通道，详见计划文档「范围外」一节。 同样不做 `notify`（v10 的 `notify_user_ids`）。
 *
 * ：照 v10 加回 `Notify`，但只走 `NotifyService::send()` 定向发给 `config.monitor.notify_user_ids` 列出的会员
 * （v10 `AlertNotifier.php:177-200` 同样逐个 `Notify::send($uid, …)`），不经过 `broadcast()`，上面那条泄漏顾虑不存在。
 * `Mail` 的 `channel_target` 改为可选：留空时照 v10 发给 `config.monitor.alert_emails`，再为空回退 `site.email`。
 */
enum AlertChannel: string
{
    case Mail = 'mail';
    // ：v10 `notify` 渠道——只发给 `config.monitor.notify_user_ids` 列出的会员（定向，绝不广播），`channel_target` 不使用。
    case Notify     = 'notify';
    case Webhook    = 'webhook';
    case Telegram   = 'telegram';
    case Dingtalk   = 'dingtalk';
    case Wecom      = 'wecom';
    case Serverchan = 'serverchan';

    /**
     * 外部 HTTP 渠道（不使用 `channel_target`，凭据在 `config.monitor`）。
     */
    public function isExternal(): bool
    {
        return $this !== self::Mail && $this !== self::Notify;
    }

    /**
     * 不使用 `channel_target` 的渠道（收件人或凭据全在 `config.monitor`）：外部 HTTP 渠道与站内信。
     */
    public function usesGlobalTarget(): bool
    {
        return $this !== self::Mail;
    }

    /**
     * 该渠道发送所必需的 `config.monitor` 键（任一为空即视为未配置）。Mail 的凭据在 `config.mail`，不在此列。
     *
     * @return array<int, string>
     */
    public function requiredConfigKeys(): array
    {
        return match ($this) {
            self::Mail       => [],
            self::Notify     => ['notify_user_ids'],
            self::Webhook    => ['webhook_url'],
            self::Telegram   => ['telegram_token', 'telegram_chat_id'],
            self::Dingtalk   => ['dingtalk_token'],
            self::Wecom      => ['wecom_key'],
            self::Serverchan => ['serverchan_key'],
        };
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
