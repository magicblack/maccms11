<?php

declare(strict_types=1);

namespace app\common\service\mail;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkErrorKind;
use app\common\service\http\NetworkException;
use app\common\service\social\SocialRateLimiter;
use think\facade\Db;
use think\facade\Queue;

/**
 * 邮件发送入口（阶段 10「通知体系」计划任务包 10B「邮件通道」）：模板渲染、
 * 限频、验证码哈希+TTL+尝试次数、队列入队、失败分类，全部收在这里——
 * 控制器/`NotifyMailBridge` 只调用本类的公开方法，不直接碰 `msg` 表或
 * `MailerInterface`（唯一发信入口，同 `NotifyService` 之于 `notify` 表的
 * 同一思路）。
 *
 * **发送一律走队列**（`mail.send`，v11 取舍 2）：`enqueueVerificationCode()`/
 * `enqueueNotificationCopy()` 只负责校验、限频、写 `msg` 台账、渲染内容、
 * 入队，真正调用 `MailerInterface::send()` 的是 `deliver()`——只有
 * `app\common\job\Mail\SendJob` 调用它。
 */
final class MailService
{
    /** `msg.type`：0=邮件（阶段 10C 短信通道会用 1）。 */
    private const TYPE_EMAIL = 0;

    public const SCENE_REGISTER      = 'register';
    public const SCENE_FIND_PASSWORD = 'find_password';

    /**
     * 绑定邮箱验证码场景（阶段 19「运维支撑与合规收尾」计划任务包 19U
     * 「绑定手机/邮箱」新增，补上本类文档此前预告的"第三个模板"——
     * `SmsService::SCENE_BIND` 同一批预留，短信通道已经落地，邮件通道
     * 一直缺这一个，19U 补齐）。
     */
    public const SCENE_BIND = 'bind';

    /** @var array<int, string> */
    private const VERIFY_SCENES = [self::SCENE_REGISTER, self::SCENE_FIND_PASSWORD, self::SCENE_BIND];

    public function __construct(
        private readonly ConfigService $configService,
        private readonly SocialRateLimiter $rateLimiter,
        private readonly MailHostGuard $mailHostGuard,
        private readonly MailUnsubscribeTokenService $unsubscribeTokenService,
        private readonly MailerInterface $mailer,
    ) {
    }

    /**
     * 发一个验证码到 `$target`（邮箱地址），`$scene` 决定用哪套模板
     * （`register`/`find_password`/`bind`，对齐 v10 三个模板——阶段 19U
     * 补上最后一个"绑定邮箱"）。
     *
     * 同一 `(target, scene)` 的旧码在发新码后立即失效（`consumed_at` 置
     * 当前时间）——scene 内隔离，不影响该邮箱在另一个 scene 下的在途验证码。
     *
     * @throws ApiException mail_not_configured（驱动为空）/ too_many_requests（单目标限频或全站每小时上限）/ validation_failed（scene 不在登记集合内）
     */
    public function enqueueVerificationCode(string $target, string $scene): void
    {
        if (!in_array($scene, self::VERIFY_SCENES, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $cfg = $this->configService->get('mail');

        // ：驱动为空 = 未启用，同 v10 `mac_send_mail()` 先判 `email.type` 直接返回 9005，不限频、不写台账、不入队。
        if ((string) $cfg['driver'] === '') {
            throw new ApiException(ErrorCode::MailNotConfigured);
        }

        $this->rateLimiter->assert('mail_verify_code', $target, (int) $cfg['verify_code_rate_max'], (int) $cfg['verify_code_rate_window']);
        $this->rateLimiter->assert('mail_hourly', 'global', (int) $cfg['hourly_limit'], 3600);

        $code     = self::generateCode();
        $codeHash = hash('sha256', $code);
        $now      = date('Y-m-d H:i:s');
        $expires  = date('Y-m-d H:i:s', time() + (int) $cfg['verify_code_ttl_seconds']);

        Db::name('msg')
            ->where(['target' => $target, 'scene' => $scene, 'type' => self::TYPE_EMAIL])
            ->whereNull('consumed_at')
            ->update(['consumed_at' => $now]);

        [$subject, $body, $html] = $this->renderVerifyTemplate($scene, $cfg, [
            '{code}'        => $code,
            '{ttl_minutes}' => (string) (int) ceil((int) $cfg['verify_code_ttl_seconds'] / 60),
            '{site_name}'   => (string) $this->configService->get('site')['name'],
        ]);

        $msgId = (int) Db::name('msg')->insertGetId([
            'user_id'     => 0,
            'type'        => self::TYPE_EMAIL,
            'scene'       => $scene,
            'status'      => 0,
            'target'      => $target,
            'code'        => $codeHash,
            'content'     => mb_substr($subject, 0, 255),
            'created_at'  => $now,
            'expires_at'  => $expires,
            'attempts'    => 0,
            'consumed_at' => null,
        ]);

        $this->pushSendJob($msgId, $target, $subject, $body, $html);
    }

    /**
     * 校验验证码。成功即把该行标记 `consumed_at`（一次性，不能重放）；
     * 失败递增 `attempts`，达到 `verify_code_max_attempts` 时同样标记
     * `consumed_at`（作废，即使之后有人碰巧提交对了明文也不再通过）。
     *
     * 不区分"验证码不存在"/"已过期"/"已用过"/"次数用尽"/"码不对"——统一
     * `mail_verify_code_invalid`，避免帮攻击者做区分。
     *
     * @throws ApiException mail_verify_code_invalid
     */
    public function verifyCode(string $target, string $scene, string $code): void
    {
        $cfg         = $this->configService->get('mail');
        $maxAttempts = (int) $cfg['verify_code_max_attempts'];

        /** @var array<string, mixed>|null $row */
        $row = Db::name('msg')
            ->where(['target' => $target, 'scene' => $scene, 'type' => self::TYPE_EMAIL])
            ->whereNull('consumed_at')
            ->order('id', 'desc')
            ->find();

        if ($row === null) {
            throw new ApiException(ErrorCode::MailVerifyCodeInvalid);
        }

        if (strtotime((string) $row['expires_at']) < time()) {
            Db::name('msg')->where('id', $row['id'])->update(['consumed_at' => date('Y-m-d H:i:s')]);

            throw new ApiException(ErrorCode::MailVerifyCodeInvalid);
        }

        if (hash_equals((string) $row['code'], hash('sha256', $code))) {
            Db::name('msg')->where('id', $row['id'])->update(['consumed_at' => date('Y-m-d H:i:s')]);

            return;
        }

        $attempts = (int) $row['attempts'] + 1;
        $update   = ['attempts' => $attempts];
        if ($attempts >= $maxAttempts) {
            $update['consumed_at'] = date('Y-m-d H:i:s');
        }
        Db::name('msg')->where('id', $row['id'])->update($update);

        throw new ApiException(ErrorCode::MailVerifyCodeInvalid);
    }

    /**
     * 10A 站内通知的邮件副本（`NotifyMailBridge` 调用，见该类文档）。
     * 超过全站每小时发信上限时**静默跳过**、不抛异常——这是"锦上添花"的
     * 副本通道，不是关键路径，不应该反过来影响站内通知本体（`notify` 表
     * 已经写好、SSE 已经推送）的写入语义。
     */
    public function enqueueNotificationCopy(int $userId, string $email, string $type, string $title, string $content, string $link): void
    {
        $cfg = $this->configService->get('mail');

        // ：邮件未启用时副本通道静默跳过（同下面超限口径，不影响站内通知本体）。
        if ((string) $cfg['driver'] === '') {
            return;
        }

        try {
            $this->rateLimiter->assert('mail_hourly', 'global', (int) $cfg['hourly_limit'], 3600);
        } catch (ApiException) {
            return;
        }

        $siteName       = (string) $this->configService->get('site')['name'];
        $unsubscribeUrl = $this->buildUnsubscribeUrl($userId, $type);

        $subjectTemplate = $this->resolveTemplate($cfg, 'template_notify_copy_subject', 'mail.notify_copy_subject');
        $bodyTemplate    = $this->resolveTemplate($cfg, 'template_notify_copy_body', 'mail.notify_copy_body');

        $placeholders = [
            '{title}'           => $title,
            '{content}'         => $content,
            '{link}'            => $link,
            '{site_name}'       => $siteName,
            '{unsubscribe_url}' => $unsubscribeUrl,
        ];

        $subject       = MailTemplateRenderer::render($subjectTemplate, $placeholders);
        [$body, $html] = self::renderBody($bodyTemplate, $this->isCustomTemplate($cfg, 'template_notify_copy_body'), $placeholders);

        $now   = date('Y-m-d H:i:s');
        $msgId = (int) Db::name('msg')->insertGetId([
            'user_id'     => $userId,
            'type'        => self::TYPE_EMAIL,
            'scene'       => '',
            'status'      => 0,
            'target'      => $email,
            'code'        => '',
            'content'     => mb_substr($subject, 0, 255),
            'created_at'  => $now,
            'expires_at'  => null,
            'attempts'    => 0,
            'consumed_at' => null,
        ]);

        $this->pushSendJob($msgId, $email, $subject, $body, $html);
    }

    /**
     * `app\common\job\Mail\SendJob` 专用：真正调用 `MailerInterface::send()`。
     * SSRF 复检在这里做（对所有驱动一视同仁，不是 SMTP 协议细节，见
     * `MailHostGuard` 类文档），拒绝发生在**调用 `MailerInterface::send()`
     * 之前**，命中即抛 `BlockedUrlException`，job 侧按"立即失败"处理。
     *
     * @throws BlockedUrlException
     * @throws NetworkException
     * @throws MailTestEnvironmentBlockedException 见 `MailerInterface::send()` 文档
     */
    public function deliver(int $msgId, string $to, string $subject, string $body, ?string $html = null): void
    {
        $cfg = $this->configService->get('mail');

        $connectIp = $this->mailHostGuard->assertAllowedForSend((string) $cfg['host']);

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

        $this->mailer->send($mailerConfig, new MailMessage($to, $subject, $body, $html));

        Db::name('msg')->where('id', $msgId)->update(['status' => 1]);
    }

    public function markFailed(int $msgId, string $reason): void
    {
        Db::name('msg')->where('id', $msgId)->update([
            'content' => mb_substr('[failed] ' . $reason, 0, 255),
        ]);
    }

    /**
     * `POST /admin/config/mail/test`：连通性测试，同步发送（不入队，站长
     * 需要立即拿到结果）、不写 `msg` 台账（不是一次真实的业务发信）。
     * 只返回成功/失败与失败原因分类，不回显任何凭据。
     *
     * @return array{ok: bool, reason: string}
     */
    public function testConnection(int $adminId, ?string $to = null): array
    {
        $cfg = $this->configService->get('mail');

        // ：请求体没给收件人时用保存的 `mail.test_to`（v10 `System.php:22` 用后台表单回显的 `email.test`）。
        $to ??= trim((string) $cfg['test_to']);
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $this->rateLimiter->assert('mail_config_test', 'admin:' . $adminId, (int) $cfg['test_rate_max'], (int) $cfg['test_rate_window']);

        if ((string) $cfg['driver'] === '') {
            return ['ok' => false, 'reason' => 'not_configured'];
        }

        // 独立审核 10B P0-2 返工：这里原来调用 `assertAllowed()`（config
        // 保存路径用的那个），DNS 解析失败时会静默放行、随后仍然真的去
        // 连接——跟 `deliver()` 是同一类 TOCTOU 缺口。连通性测试本身就是
        // "真的要发起一次连接"，改用 `assertAllowedForSend()`：拿到的
        // IP 直接钉死给 `MailerConfig`，DNS 解析失败也不再放行（返回
        // `connection_failed`，而不是悄悄尝试连接）。
        try {
            $connectIp = $this->mailHostGuard->assertAllowedForSend((string) $cfg['host']);
        } catch (BlockedUrlException) {
            return ['ok' => false, 'reason' => 'host_blocked'];
        } catch (NetworkException $e) {
            return ['ok' => false, 'reason' => self::reasonForKind($e->kind)];
        }

        // ：照 v10 `System.php:30-36` 用可配置的测试模板（不受 template_override_enabled 控制），某一项为空时回落内置文案。
        // v10 渲染时可用 `{$code}`（随机 6 位数字）与 `{$time}`（验证码有效期分钟）。
        $placeholders = [
            '{site_name}'   => (string) $this->configService->get('site')['name'],
            '{code}'        => sprintf('%06d', random_int(0, 999999)),
            '{ttl_minutes}' => (string) intdiv((int) $cfg['verify_code_ttl_seconds'], 60),
        ];
        $subjectTemplate = (string) $cfg['template_test_subject'];
        $bodyTemplate    = (string) $cfg['template_test_body'];
        $subject         = MailTemplateRenderer::render($subjectTemplate !== '' ? $subjectTemplate : (string) lang('mail.test_subject'), $placeholders);
        // ：站长配置的测试模板照 v10 `System.php:30-37` 按 HTML 发；留空回落的内置文案是纯文本。
        [$body, $html] = self::renderBody($bodyTemplate !== '' ? $bodyTemplate : (string) lang('mail.test_body'), $bodyTemplate !== '', $placeholders);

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
            $this->mailer->send($mailerConfig, new MailMessage($to, $subject, $body, $html));
        } catch (NetworkException $e) {
            return ['ok' => false, 'reason' => self::reasonForKind($e->kind)];
        } catch (MailTestEnvironmentBlockedException) {
            return ['ok' => false, 'reason' => 'test_environment_blocked'];
        }

        return ['ok' => true, 'reason' => 'ok'];
    }

    /**
     * 会员点击邮件里的退订链接：令牌校验通过后把对应通知类型（或 `all`）
     * 从该会员的邮件偏好里关闭。
     *
     * @throws ApiException mail_unsubscribe_token_invalid
     */
    public function unsubscribe(string $token): void
    {
        $claims = $this->unsubscribeTokenService->verify($token);
        $userId = $claims['user_id'];
        $type   = $claims['type'];

        $row = Db::name('user')->where('id', $userId)->field(['id', 'mail_notify_pref'])->find();
        if ($row === null) {
            return;
        }

        $pref = is_string($row['mail_notify_pref']) && $row['mail_notify_pref'] !== ''
            ? (array) json_decode((string) $row['mail_notify_pref'], true)
            : [];

        $pref[$type] = false;

        Db::name('user')->where('id', $userId)->update([
            'mail_notify_pref' => json_encode($pref, JSON_UNESCAPED_UNICODE),
        ]);
    }

    /**
     * `GET /admin/mail-logs`：`msg` 台账只读分页查询。`from`/`to` 必须成对
     * 出现且区间不超过 90 天——同 `ConfigService` 跨字段校验放 Service 的
     * 既定分工，`MailLogAdminListValidate` 只做单字段形状校验。
     *
     * @param array<string, mixed> $query 已经过 `MailLogAdminListValidate` 的查询参数
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     *
     * @throws ApiException validation_failed
     */
    public function adminListLogs(array $query): array
    {
        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        /** @var \think\db\Query $builder */
        $builder = Db::name('msg');

        foreach (['target', 'scene'] as $key) {
            if (array_key_exists($key, $query) && (string) $query[$key] !== '') {
                $builder->where($key, $query[$key]);
            }
        }
        foreach (['type', 'status'] as $key) {
            if (array_key_exists($key, $query)) {
                $builder->where($key, (int) $query[$key]);
            }
        }

        $hasFrom = array_key_exists('from', $query) && (string) $query['from'] !== '';
        $hasTo   = array_key_exists('to', $query)   && (string) $query['to']   !== '';

        if ($hasFrom xor $hasTo) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if ($hasFrom && $hasTo) {
            $fromTs = strtotime((string) $query['from']);
            $toTs   = strtotime((string) $query['to']);
            if ($fromTs === false || $toTs === false || $toTs < $fromTs || ($toTs - $fromTs) > 90 * 86400) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            $builder->whereBetween('created_at', [(string) $query['from'], (string) $query['to']]);
        }

        $total = (clone $builder)->count();
        $rows  = $builder->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        return [
            'items'    => array_map(self::formatLogRow(...), $rows),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function formatLogRow(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'user_id'    => (int) $row['user_id'],
            'type'       => (int) $row['type'],
            'scene'      => (string) $row['scene'],
            'status'     => (int) $row['status'],
            'target'     => (string) $row['target'],
            'content'    => (string) $row['content'],
            'created_at' => $row['created_at'] !== null ? (string) $row['created_at'] : null,
        ];
    }

    private function buildUnsubscribeUrl(int $userId, string $type): string
    {
        $token = $this->unsubscribeTokenService->issue($userId, $type);

        return rtrim((string) $this->configService->get('site')['url'], '/') . '/api/mail/unsubscribe?token=' . rawurlencode($token);
    }

    /**
     * @param array<string, mixed> $cfg
     * @param array<string, string> $placeholders
     *
     * @return array{0: string, 1: string, 2: string} [subject, 纯文本正文, HTML 正文]
     */
    private function renderVerifyTemplate(string $scene, array $cfg, array $placeholders): array
    {
        [$subjectField, $subjectLangKey, $bodyField, $bodyLangKey] = match ($scene) {
            self::SCENE_REGISTER => ['template_verify_register_subject', 'mail.verify_register_subject', 'template_verify_register_body', 'mail.verify_register_body'],
            self::SCENE_BIND     => ['template_verify_bind_subject', 'mail.verify_bind_subject', 'template_verify_bind_body', 'mail.verify_bind_body'],
            default              => ['template_verify_find_password_subject', 'mail.verify_find_password_subject', 'template_verify_find_password_body', 'mail.verify_find_password_body'],
        };

        $subject       = MailTemplateRenderer::render($this->resolveTemplate($cfg, $subjectField, $subjectLangKey), $placeholders);
        [$body, $html] = self::renderBody($this->resolveTemplate($cfg, $bodyField, $bodyLangKey), $this->isCustomTemplate($cfg, $bodyField), $placeholders);

        return [$subject, $body, $html];
    }

    /**
     * `template_override_enabled` 为假，或对应字段未填时一律用内置 9 语言
     * 译文（`lang()`），只有站长显式开启覆盖且填了非空值才用站长自定义
     * 文案——见 `config.mail` 定义处注释。
     *
     * @param array<string, mixed> $cfg
     */
    private function resolveTemplate(array $cfg, string $field, string $langKey): string
    {
        if ($this->isCustomTemplate($cfg, $field)) {
            return (string) $cfg[$field];
        }

        return (string) lang($langKey);
    }

    /** @param array<string, mixed> $cfg */
    private function isCustomTemplate(array $cfg, string $field): bool
    {
        return (bool) $cfg['template_override_enabled'] && (string) $cfg[$field] !== '';
    }

    /**
     * 正文的纯文本与 HTML 两份。
     *
     * - 站长自定义模板（v10 模板就是 HTML，`htmlspecialchars_decode` 后发出）：模板当 HTML，占位符值先
     *   `htmlspecialchars` 再代入——通知副本的 `{title}`/`{content}`/`{link}` 可能含会员输入，不转义就是邮件 HTML 注入；
     *   纯文本部分为去标签、解实体后的结果。
     * - 内置语言包文案（纯文本、带换行）：纯文本照旧，HTML 为 `nl2br(htmlspecialchars(...))`。
     *
     * @param array<string, string> $placeholders
     *
     * @return array{0: string, 1: string} [纯文本, HTML]
     */
    private static function renderBody(string $template, bool $htmlTemplate, array $placeholders): array
    {
        if (!$htmlTemplate) {
            $text = MailTemplateRenderer::render($template, $placeholders);

            return [$text, nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8'))];
        }

        $html = MailTemplateRenderer::render($template, array_map(static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8'), $placeholders));

        return [html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'), $html];
    }

    private function pushSendJob(int $msgId, string $to, string $subject, string $body, string $html): void
    {
        Queue::push(\app\common\job\Mail\SendJob::class, [
            'msg_id'  => $msgId,
            'to'      => $to,
            'subject' => $subject,
            'body'    => $body,
            'html'    => $html,
        ], 'mail.send');
    }

    private static function generateCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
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
