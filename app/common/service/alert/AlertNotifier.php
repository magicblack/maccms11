<?php

declare(strict_types=1);

namespace app\common\service\alert;

use app\common\enum\AlertChannel;
use app\common\service\alert\channel\AlertChannelDriverInterface;
use app\common\service\alert\channel\DingtalkAlertChannel;
use app\common\service\alert\channel\ServerchanAlertChannel;
use app\common\service\alert\channel\TelegramAlertChannel;
use app\common\service\alert\channel\WebhookAlertChannel;
use app\common\service\alert\channel\WecomAlertChannel;
use app\common\service\ConfigService;
use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkErrorKind;
use app\common\service\http\NetworkException;
use app\common\service\http\SafeHttpClient;
use app\common\service\mail\MailerConfig;
use app\common\service\mail\MailerInterface;
use app\common\service\mail\MailHostGuard;
use app\common\service\mail\MailMessage;
use app\common\service\mail\MailTestEnvironmentBlockedException;
use app\common\service\notify\NotifyService;
use app\common\service\notify\NotifyTypeRegistry;
use think\facade\Db;

/**
 * 告警通知投递（阶段 17「监控与安全」计划任务包 17C）。本类**不引入任何
 * 新的发信/连接实现**，只是按 `AlertRule.channel` 分派到阶段 10 已经
 * 交付、已经在生产使用的既有组件：
 *
 * - `mail`：与 `app\common\service\mail\MailService::testConnection()`
 *   完全相同的组合方式——`MailHostGuard::assertAllowedForSend()` 做 SSRF
 *   复检（同一套地址校验，拒绝发生在真正连接之前），拿到校验通过的连接
 *   IP 后交给容器绑定的 `MailerInterface::send()`（生产是
 *   `SmtpMailer`，测试环境未注入假实现时会被 `MailTestEnvironmentBlockedException`
 *   拦下，同 `MailService::testConnection()` 的既有行为，见该方法文档）。
 *   `reasonForKind()` 的分类文案与 `MailService` 内部同名私有方法完全
 *   一致（纯 `match` 映射，不是发信逻辑本身，两处各自维护一份不算重复
 *   造轮子）。
 *
 * - `webhook` / `telegram` / `dingtalk` / `wecom` / `serverchan`：驱动在
 *   `app\common\service\alert\channel\`，凭据取 `config.monitor`（全局一份，规则里只选渠道，`channel_target` 不使用），
 *   出站一律 `SafeHttpClient::post()`（3 秒 / 5 秒超时）。凭据未配置返回 `not_configured`，不发请求。
 *
 * 独立审核 17C 返工 P0-2：原计划的 `notify` 渠道（`NotifyService::
 * broadcast()` 站内广播）已移除，理由见 `AlertChannel` 枚举文档与计划
 * 文档「范围外」一节——`user_id=0` 广播没有角色过滤，会把运维细节推给
 * 全体会员，与「告警通知不得到达非管理员」冲突。
 *
 * **绝不抛异常**：`send()` 统一返回 `{ok, reason}`，调用方
 * （`AlertEvaluateService`/`AlertRuleService::test()`）据此写
 * `alert_event.notify_ok`/`notify_reason` 或直接回显给站长，不需要额外
 * `catch`。`reason` 只是分类原因字符串（`ok`/`host_blocked`/`timeout`/
 * `client_error`/`server_error`/`connection_failed`/
 * `test_environment_blocked`/`channel_invalid`/`not_configured`），不落任何凭据明文
 * （硬约束 8）。
 */
final class AlertNotifier
{
    public function __construct(
        private readonly ConfigService $configService,
        private readonly MailHostGuard $mailHostGuard,
        private readonly MailerInterface $mailer,
        private readonly SafeHttpClient $http,
        private readonly NotifyService $notifyService,
    ) {
    }

    /**
     * 逗号分隔的列表（v10 `explode(',')` 后 trim、去空）；整串为空时用 `$fallback` 再拆一次。
     *
     * @return list<string>
     */
    public static function splitList(string $raw, string $fallback = ''): array
    {
        $raw = trim($raw) !== '' ? $raw : $fallback;

        return array_values(array_filter(array_map('trim', explode(',', $raw)), static fn (string $one): bool => $one !== ''));
    }

    /**
     * @param array<string, mixed> $context 结构化上下文（`status`/`severity`/`rule`/`metric`/`value`/…），只有 `webhook` 渠道会用到，其它渠道忽略
     *
     * @return array{ok: bool, reason: string}
     */
    public function send(string $channel, string $channelTarget, string $subject, string $body, array $context = []): array
    {
        $case = AlertChannel::tryFrom($channel);
        if ($case === null) {
            return ['ok' => false, 'reason' => 'channel_invalid'];
        }

        if ($case === AlertChannel::Mail) {
            // ：规则没填收件人时照 v10 发给 monitor.alert_emails，再为空回退 site.email（`AlertNotifier.php:208-230`）。
            $recipients = $channelTarget !== ''
                ? [$channelTarget]
                : self::splitList((string) $this->configService->get('monitor')['alert_emails'], (string) $this->configService->get('site')['email']);

            return $this->sendMailToAll($recipients, $subject, $body);
        }
        if ($case === AlertChannel::Notify) {
            return $this->sendInSite($subject, $body);
        }

        return $this->driverFor($case)->send($subject, $body, $context);
    }

    private function driverFor(AlertChannel $channel): AlertChannelDriverInterface
    {
        $config = $this->configService->get('monitor');
        // ：照 v10 `PushHttp::guardUrl()`，`webhook_allow_private` 打开时五个外部渠道都不做 IP 判定。
        $http = ($config['webhook_allow_private'] ?? false) === true ? $this->http->withPrivateNetworkAllowed() : $this->http;

        return match ($channel) {
            AlertChannel::Webhook                    => new WebhookAlertChannel($config, $http, static fn (): int => time(), (string) ($this->configService->get('site')['name'] ?? '')),
            AlertChannel::Telegram                   => new TelegramAlertChannel($config, $http),
            AlertChannel::Dingtalk                   => new DingtalkAlertChannel($config, $http, static fn (): int => (int) (microtime(true) * 1000)),
            AlertChannel::Wecom                      => new WecomAlertChannel($config, $http),
            AlertChannel::Serverchan                 => new ServerchanAlertChannel($config, $http),
            AlertChannel::Mail, AlertChannel::Notify => throw new \LogicException($channel->value . ' 渠道不走外部驱动'),
        };
    }

    /**
     * 站内信：逐个定向发给 `monitor.notify_user_ids` 里 `> 0` 且存在的会员，
     * 绝不广播（`user_id=0` 会被全体会员看到）。一个都没发出时 `not_configured`。
     *
     * @return array{ok: bool, reason: string}
     */
    private function sendInSite(string $subject, string $body): array
    {
        $ids = [];
        foreach (self::splitList((string) $this->configService->get('monitor')['notify_user_ids']) as $one) {
            $uid = (int) $one;
            if ($uid > 0) {
                $ids[] = $uid;
            }
        }
        $ids = $ids === [] ? [] : array_map('intval', Db::name('user')->whereIn('id', array_values(array_unique($ids)))->column('id'));
        if ($ids === []) {
            return ['ok' => false, 'reason' => 'not_configured'];
        }

        foreach ($ids as $uid) {
            $this->notifyService->send($uid, NotifyTypeRegistry::TYPE_SYSTEM_BROADCAST, $subject, $body);
        }

        return ['ok' => true, 'reason' => 'ok'];
    }

    /**
     * 照 v10 逐个收件人发，至少一个发出即 ok；全部失败时返回最后一个失败原因，没有收件人时 `not_configured`。
     *
     * @param list<string> $recipients
     *
     * @return array{ok: bool, reason: string}
     */
    private function sendMailToAll(array $recipients, string $subject, string $body): array
    {
        if ($recipients === []) {
            return ['ok' => false, 'reason' => 'not_configured'];
        }

        $last = ['ok' => false, 'reason' => 'not_configured'];
        $sent = false;
        foreach ($recipients as $to) {
            $result = $this->sendMail($to, $subject, $body);
            $sent   = $sent || $result['ok'];
            $last   = $result['ok'] ? $last : $result;
        }

        return $sent ? ['ok' => true, 'reason' => 'ok'] : $last;
    }

    /**
     * @return array{ok: bool, reason: string}
     */
    private function sendMail(string $to, string $subject, string $body): array
    {
        $cfg = $this->configService->get('mail');

        try {
            $connectIp = $this->mailHostGuard->assertAllowedForSend((string) $cfg['host']);
        } catch (BlockedUrlException) {
            return ['ok' => false, 'reason' => 'host_blocked'];
        } catch (NetworkException $e) {
            return ['ok' => false, 'reason' => self::reasonForKind($e->kind)];
        }

        $mailerConfig = new MailerConfig(
            host: (string) $cfg['host'],
            connectIp: $connectIp,
            port: (int) $cfg['port'],
            encryption: (string) $cfg['encryption'],
            username: (string) $cfg['username'],
            password: (string) $cfg['password'],
            fromAddress: (string) $cfg['from_address'],
            fromName: (string) $cfg['from_name'],
        );

        try {
            // ：照 v10 `AlertNotifier.php:226` 以 `nl2br(htmlspecialchars())` 作 HTML 正文。
            $this->mailer->send($mailerConfig, new MailMessage($to, $subject, $body, nl2br(htmlspecialchars($body, ENT_QUOTES, 'UTF-8'))));
        } catch (NetworkException $e) {
            return ['ok' => false, 'reason' => self::reasonForKind($e->kind)];
        } catch (MailTestEnvironmentBlockedException) {
            return ['ok' => false, 'reason' => 'test_environment_blocked'];
        }

        return ['ok' => true, 'reason' => 'ok'];
    }

    private static function reasonForKind(NetworkErrorKind $kind): string
    {
        return match ($kind) {
            NetworkErrorKind::Timeout          => 'timeout',
            NetworkErrorKind::ClientError      => 'client_error',
            NetworkErrorKind::ServerError      => 'server_error',
            NetworkErrorKind::ConnectionFailed => 'connection_failed',
        };
    }
}
