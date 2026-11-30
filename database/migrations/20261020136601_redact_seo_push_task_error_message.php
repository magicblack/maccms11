<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * ：清洗 `seo_push_task.error_message` 里已存的凭据明文。修复前推百度失败时，网络异常消息带着完整
 * 请求地址（`…/urls?site=…&token=<明文>`）原样落库；此后 `SeoPushService::markFailed()` 写入前已脱敏，
 * 这里只处理历史行，掩码规则与 `SeoPushService::redactQueryCredentials()` 一致（照 v10 `token=***`）。
 *
 * 幂等：已掩码的行再跑一遍结果不变。`down()` 不做任何事——脱敏不可逆，也不应把明文还原回去。
 */
final class RedactSeoPushTaskErrorMessage extends Migrator
{
    public function up(): void
    {
        if (!$this->hasTable('seo_push_task')) {
            return;
        }

        $rows = $this->fetchAll(
            "SELECT `id`, `error_message` FROM `seo_push_task` WHERE `error_message` LIKE '%token=%' OR `error_message` LIKE '%key=%'",
        );

        foreach ($rows as $row) {
            $old = (string) $row['error_message'];
            $new = (string) preg_replace('/([?&](?:token|key)=)[^&\s#"\']+/i', '$1***', $old);
            if ($new === $old) {
                continue;
            }

            $this->execute('UPDATE `seo_push_task` SET `error_message` = ? WHERE `id` = ?', [$new, (int) $row['id']]);
        }
    }

    public function down(): void
    {
    }
}
