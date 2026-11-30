<?php

declare(strict_types=1);

namespace migration\step;

use migration\Report;
use migration\ReportCode;
use migration\support\Convert;
use migration\support\PhpArrayFileReader;
use migration\support\UnsafePhpArrayFileException;

/**
 * `mac_msg` → `msg`。保留 `msg_id`。
 *
 * v10 存验证码明文（`common/model/User.php:1300-1312`），v11 存 `hash('sha256', 明文)` 加过期时间（`MailService.php:76-106`）：
 *
 * - `msg_to` 含 `@` 为邮件（`type` 0），否则为短信（`type` 1）——v10 不存通道，校验时也只按调用方的 `ac` 区分；
 * - `msg_type` 1/2/3 → `scene` `bind`/`find_password`/`register`（`User.php:1247-1251`），其它值写空串并报 warn；
 * - `expires_at` = `msg_time` + 有效期：邮件取 `email.time` 分钟（≤0 时 5），短信固定 5 分钟（`User.php:1222-1225`）。
 *   `email.time` 从 v10 站点的 `maccms.php` 读（不 include）；读不到时按 5 分钟并报 info，不影响退出码；
 * - `msg_status` 1（已用，`User.php:1464`）→ `consumed_at` = `msg_time`（v10 不记使用时间）；0 → NULL；
 * - `status` 恒为 1：v10 只在发送成功后写这张表（`User.php:1303-1312`）；
 * - `msg_content` 是发出去的正文，里面有验证码明文，替换成 `******` 后再截到 255 字，不让明文从 `content` 列漏出。
 *
 * 已过期的验证码照样迁入（保留历史），v11 校验时发现过期会自行作废。
 */
final class MsgStep extends IdKeyedCopyStep
{
    public const CONFIG_FILE = 'application/extra/maccms.php';

    private const SCENES = [1 => 'bind', 2 => 'find_password', 3 => 'register'];

    private const DEFAULT_MINUTES = 5;

    private const CODE_MASK = '******';

    private int $emailMinutes = self::DEFAULT_MINUTES;

    private ?Report $pendingReport = null;

    public function __construct(private readonly string $v10Root = '')
    {
    }

    public function name(): string
    {
        return 'msg';
    }

    protected function sourceTable(): string
    {
        return 'msg';
    }

    protected function sourceIdColumn(): string
    {
        return 'msg_id';
    }

    protected function targetTable(): string
    {
        return 'msg';
    }

    public function run(Report $report): void
    {
        $this->pendingReport = $report;
        try {
            parent::run($report);
        } finally {
            $this->pendingReport = null;
        }
    }

    public function precheck(Report $report): void
    {
        $this->pendingReport = $report;
        try {
            parent::precheck($report);
        } finally {
            $this->pendingReport = null;
        }
    }

    protected function prepare(): void
    {
        [$minutes, $reason] = $this->readEmailMinutes();
        $this->emailMinutes = $minutes;
        if ($reason !== null) {
            $this->pendingReport?->info($this->name(), ReportCode::MSG_EMAIL_TTL_DEFAULT, self::CONFIG_FILE, 0, "{$reason}，邮件验证码有效期按 v10 默认 5 分钟计算");
        }
    }

    protected function transform(array $row, Report $report): array
    {
        $to      = (string) $row['msg_to'];
        $isEmail = str_contains($to, '@');
        $type    = (int) $row['msg_type'];
        $scene   = self::SCENES[$type] ?? '';
        if ($scene === '') {
            $report->warn($this->name(), ReportCode::MSG_TYPE_UNKNOWN, 'mac_msg', (int) $row['msg_id'], "msg_type={$type} 不是 v10 的 1/2/3，用途留空迁入（v11 不会把它当成任何场景的有效验证码）");
        }

        $code    = (string) $row['msg_code'];
        $sentAt  = (int) $row['msg_time'];
        $minutes = $isEmail ? $this->emailMinutes : self::DEFAULT_MINUTES;
        $content = $code !== '' ? str_replace($code, self::CODE_MASK, (string) $row['msg_content']) : (string) $row['msg_content'];

        return [
            'id'          => (int) $row['msg_id'],
            'user_id'     => (int) $row['user_id'],
            'type'        => $isEmail ? 0 : 1,
            'scene'       => $scene,
            'status'      => 1,
            'target'      => $to,
            'code'        => $code !== '' ? hash('sha256', $code) : '',
            'content'     => mb_substr($content, 0, 255),
            'created_at'  => Convert::unixToDatetime($sentAt),
            'expires_at'  => Convert::unixToDatetime($sentAt + $minutes * 60),
            'attempts'    => 0,
            'consumed_at' => (int) $row['msg_status'] === 1 ? Convert::unixToDatetime($sentAt) : null,
        ];
    }

    protected function normalize(array $row): array
    {
        return [
            'id'          => (int) $row['id'],
            'user_id'     => (int) $row['user_id'],
            'type'        => (int) $row['type'],
            'scene'       => (string) $row['scene'],
            'status'      => (int) $row['status'],
            'target'      => (string) $row['target'],
            'code'        => (string) $row['code'],
            'content'     => (string) $row['content'],
            'created_at'  => $row['created_at'] === null ? null : (string) $row['created_at'],
            'expires_at'  => $row['expires_at'] === null ? null : (string) $row['expires_at'],
            'attempts'    => (int) $row['attempts'],
            'consumed_at' => $row['consumed_at'] === null ? null : (string) $row['consumed_at'],
        ];
    }

    /**
     * @return array{0: int, 1: string|null} [分钟数, 用默认值的原因]
     */
    private function readEmailMinutes(): array
    {
        if ($this->v10Root === '') {
            return [self::DEFAULT_MINUTES, '未配置 v10 站点根目录'];
        }
        $root = realpath($this->v10Root);
        $path = $root === false ? '' : $root . '/' . self::CONFIG_FILE;
        if ($path === '' || !is_file($path)) {
            return [self::DEFAULT_MINUTES, 'v10 站点没有 maccms.php'];
        }
        try {
            $raw = PhpArrayFileReader::read($path);
        } catch (UnsafePhpArrayFileException) {
            return [self::DEFAULT_MINUTES, 'v10 maccms.php 含不允许的语法'];
        }
        $time    = $raw['email']['time'] ?? null;
        $minutes = is_scalar($time) ? (int) $time : 0;

        // v10 `User.php:1224`：intval(email.time) ≤ 0 时用 5 分钟，这是 v10 自己的规则，不报告。
        return [$minutes > 0 ? $minutes : self::DEFAULT_MINUTES, null];
    }
}
