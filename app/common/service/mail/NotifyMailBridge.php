<?php

declare(strict_types=1);

namespace app\common\service\mail;

use think\facade\Db;

/**
 * 10A 站内通知 → 邮件副本的桥接（阶段 10「通知体系」计划任务包 10B「邮件
 * 模板与场景」首批场景之一）。`NotifyService::send()`（定向通知）在写入
 * `notify` 表之后调用本类，按会员偏好决定要不要再发一封邮件副本。
 *
 * 范围取舍：**只覆盖定向通知，不覆盖 `broadcast()`**——广播是
 * `user_id=0` 的单行、不为每个用户复制一份（10A 既定取舍，避免百万会员
 * 写爆表），本身就没有一份"收件人列表"可以拿来批量发邮件；真要做，需要
 * 新增一张"全站用户 id 枚举"表或者遍历 `user` 全表分批发信，属于超出
 * 10B 范围的新功能，10A 对 SSE 广播已经有同样的"离线不补发"限制在先，这里
 * 延续同一条限制线，记入交付报告「已知限制」。
 *
 * 偏好存储：`user.mail_notify_pref`（JSON 列，见
 * `database/migrations/20260917000005_add_mail_notify_pref_to_user.php`），
 * `{通知类型 => bool}`，缺失键或整列 NULL 视为**默认接收**（`DEFAULT_OPT_IN`）
 * ——多数站点期望"重要通知默认送达"，用户可通过邮件里的退订链接关闭。
 */
final class NotifyMailBridge
{
    private const DEFAULT_OPT_IN = true;

    public function __construct(private readonly MailService $mailService)
    {
    }

    public function maybeSendCopy(int $userId, string $type, string $title, string $content, string $link): void
    {
        $user = Db::name('user')->where('id', $userId)->field(['id', 'email', 'mail_notify_pref'])->find();
        if ($user === null) {
            return;
        }

        $email = (string) $user['email'];
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return;
        }

        if (!$this->isOptedIn($user['mail_notify_pref'], $type)) {
            return;
        }

        $this->mailService->enqueueNotificationCopy($userId, $email, $type, $title, $content, $link);
    }

    /**
     * @param mixed $rawPref `user.mail_notify_pref` 列的原始值（JSON 字符串
     *                       或已被 ORM 解码的数组，取决于是否配置了模型
     *                       json 类型转换；本类直接查 `Db::name()` 拿到的是
     *                       原始字符串，统一在此处解码）
     */
    private function isOptedIn(mixed $rawPref, string $type): bool
    {
        if (!is_string($rawPref) || $rawPref === '') {
            return self::DEFAULT_OPT_IN;
        }

        $pref = json_decode($rawPref, true);
        if (!is_array($pref) || !array_key_exists($type, $pref)) {
            return self::DEFAULT_OPT_IN;
        }

        return (bool) $pref[$type];
    }
}
