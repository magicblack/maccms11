<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * ：清洗 `collect_run.last_error` 里已存的凭据明文。修复前资源站返回 4xx/5xx、超时或连不上时，网络异常消息
 * 带着完整请求地址（`…?ac=videolist&appid=…&appkey=<明文>&pg=1`）原样落库；此后 `NetworkException` 生成消息时已经打码，
 * 这里只处理历史行。规则与 `app\common\service\http\CredentialMask` 一致（迁移不引用应用代码，规则照抄一份）。
 *
 * 幂等：已打码的行再跑一遍结果不变。`down()` 不做任何事——打码不可逆，也不应把明文还原回去。
 */
final class RedactCollectRunLastError extends Migrator
{
    private const SECRET_PARAM = '/(?<=[?&])([^=&#\s]*(?:key|secret|token|pass|pwd|sign|auth)[^=&#\s]*)=[^&#\s]*/i';

    private const USERINFO = '#(?<=://)[^/@?\#\s]*@#';

    public function up(): void
    {
        if (!$this->hasTable('collect_run')) {
            return;
        }

        $rows = $this->fetchAll("SELECT `id`, `last_error` FROM `collect_run` WHERE `last_error` LIKE '%=%' OR `last_error` LIKE '%@%'");

        foreach ($rows as $row) {
            $old = (string) $row['last_error'];
            $new = (string) preg_replace(self::SECRET_PARAM, '$1=***', (string) preg_replace(self::USERINFO, '***@', $old));
            if ($new === $old) {
                continue;
            }

            $this->execute('UPDATE `collect_run` SET `last_error` = ? WHERE `id` = ?', [$new, (int) $row['id']]);
        }
    }

    public function down(): void
    {
    }
}
