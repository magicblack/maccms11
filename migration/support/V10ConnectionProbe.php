<?php

declare(strict_types=1);

namespace migration\support;

use migration\Report;
use migration\ReportCode;
use think\facade\Db;

/**
 * 发布后 QA 修复（<部署服务器> 服务器 QA，未配置 V10_DB_*）：`v10:precheck`/`v10:migrate`
 * 此前对 v10 源库连接失败没有任何兜底——`precheck` 的 `step->precheck()`、`migrate`
 * 每个步骤的 `sourceRows()` 都是直接调用 `Db::connect('v10')->...`，源库连不上时
 * think-orm 会把连接层的 `\PDOException` 包装成 `think\db\exception\PDOException`
 * 抛出（见 vendor/topthink/think-orm/src/db/PDOConnection.php::getPDOStatement()），
 * 一路未捕获地传到 think 控制台的默认异常处理器，打印一整套异常框、退出码 255。
 *
 * 这里在两个命令各自的入口处先做一次最轻量的探测（`SELECT 1`，不碰任何具体
 * 表），失败就报一条 error 并让调用方提前退出，不再让每个步骤各自触发同一个
 * 连接失败——`v10:precheck`/`v10:migrate` 共用同一份 error code（v10_connection_failed）、
 * 同一套 step/source_table 口径（'migrate'/'v10'，与 MigrationLock/V10AccountAudit
 * 一致，见两者类文档）。
 *
 * detail 只取 `think\db\exception\PDOException::getData()` 里的 'PDO Error Info'
 * （SQLSTATE、驱动错误码、驱动错误信息）——这几项本身就不含密码，MySQL/PDO 的
 * 连接失败报错（Connection refused、Access denied for user ... (using password:
 * YES) 等）从来不会把密码原文打印出来；`think\db\exception\DbException` 构造时
 * 也已经把 'Database Config' 里的 username/password 都 unset 掉了（见该类源码）。
 *
 * 独立审核 QA 修复 P2-1：这里此前还有一段"额外用当前连接实际配置的密码原文
 * 做兜底 str_replace"的代码——已删除。原因：密码本来就不出现在这段文本里，
 * 这段替换只会按"字面子串"匹配，短口令（如单字符 'a'）几乎必然是用户名/
 * "using password"这类无关文本里的普通字符，替换后把 `'maccms10_test'@...`
 * 变成 `'m***ccms10_test'@...`、把 `using password: YES` 变成
 * `using p***ssword: YES`——反而毁坏了本来无害的诊断信息，是错误的兜底。
 */
final class V10ConnectionProbe
{
    private const STEP         = 'migrate';
    private const SOURCE_TABLE = 'v10';

    public static function check(Report $report): bool
    {
        /** @var \think\db\PDOConnection $connection */
        $connection = Db::connect('v10');

        try {
            $connection->query('select 1');
        } catch (\Throwable $e) {
            $report->error(self::STEP, ReportCode::V10_CONNECTION_FAILED, self::SOURCE_TABLE, 0, self::describe($e));

            return false;
        }

        return true;
    }

    private static function describe(\Throwable $e): string
    {
        return self::formatSqlstate($e) ?? $e->getMessage();
    }

    private static function formatSqlstate(\Throwable $e): ?string
    {
        if (!$e instanceof \think\db\exception\PDOException) {
            return null;
        }

        /** @var array<string, mixed>|null $pdoInfo */
        $pdoInfo = $e->getData()['PDO Error Info'] ?? null;
        if (!is_array($pdoInfo) || $pdoInfo === []) {
            return null;
        }

        return sprintf(
            'SQLSTATE[%s]（驱动错误码 %s）：%s',
            (string) ($pdoInfo['SQLSTATE'] ?? ''),
            (string) ($pdoInfo['Driver Error Code'] ?? ''),
            (string) ($pdoInfo['Driver Error Message'] ?? $e->getMessage()),
        );
    }
}
