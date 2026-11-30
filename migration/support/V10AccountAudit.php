<?php

declare(strict_types=1);

namespace migration\support;

use migration\Report;
use migration\ReportCode;
use think\facade\Db;

/**
 * v10 源库账号权限审计（独立审核第三轮 P2-6）：`v10` 连接的会话级 READ ONLY
 * （`config/database.php` 的 `PDO::MYSQL_ATTR_INIT_COMMAND`）只能防住"这次连接
 * 期间"的写操作，账号本身如果被授予了超出 SELECT 的权限，随时可能被别的代码
 * 路径、别的客户端用同一账号绕过（比如手动 `SET SESSION TRANSACTION READ
 * WRITE` 之后再连一次）。`precheck` 阶段读一次 `SHOW GRANTS FOR CURRENT_USER()`，
 * 只要出现 SELECT 以外的权限（`ALL PRIVILEGES`/`INSERT`/`UPDATE`/`DELETE`/
 * `DROP`/`ALTER`/`CREATE` 等）就报 warn，提示运维把 v10 账号收紧成只读。
 */
final class V10AccountAudit
{
    // 独立审核第四轮跟进第 5 项：不对应某一张具体源表的条目，统一 step='migrate'、
    // source_table='v10'（与 migration\support\MigrationLock 一致），不区分是被
    // v10:migrate 还是 v10:precheck 触发——此前这里固定用 'source'，跟
    // MigrationLock 的 'migrate' 不是同一个值。
    private const STEP = 'migrate';

    // GRANT 语句里允许出现、不代表"可写"的关键词：USAGE 是"无权限"的占位符，
    // GRANT OPTION 只是"可以再授权给别人"，SELECT 本身当然允许；SHOW VIEW
    // 只读查看视图定义（独立审核第四轮 P3-5），跟 SELECT 一样不构成写风险。
    private const HARMLESS_KEYWORDS = ['USAGE', 'SELECT', 'GRANT OPTION', 'SHOW VIEW'];

    public function check(Report $report): void
    {
        /** @var \think\db\PDOConnection $connection */
        $connection = Db::connect('v10');

        try {
            $rows = $connection->query('SHOW GRANTS FOR CURRENT_USER()');
        } catch (\Throwable $e) {
            // 独立审核第四轮 P3-5：查不到 GRANTS（权限受限、语法在个别托管
            // MySQL 上不支持等）不影响迁移本身能不能跑，但不能悄悄 return——
            // 这代表"这次审计本来应该做却没做成"，报一条 info 级让人知道审计
            // 缺失了，而不是让人误以为"审计跑过、没发现问题"。
            $report->info(
                self::STEP,
                ReportCode::V10_ACCOUNT_AUDIT_FAILED,
                'v10',
                0,
                'SHOW GRANTS FOR CURRENT_USER() 查询失败，v10 源库账号权限审计未能执行：' . $e->getMessage(),
            );

            return;
        }

        $writable = [];
        foreach ($rows as $row) {
            $grant = (string) reset($row);
            if ($grant === '') {
                continue;
            }

            if (str_starts_with($grant, 'GRANT USAGE')) {
                continue;
            }

            if (!self::isHarmlessGrant($grant)) {
                $writable[] = $grant;
            }
        }

        if ($writable !== []) {
            $report->warn(
                self::STEP,
                ReportCode::V10_ACCOUNT_WRITABLE,
                'v10',
                0,
                'v10 源库账号拥有超出 SELECT 的权限，READ ONLY 只在当前会话生效，存在被绕过写入源库的风险，'
                . '建议把该账号收紧为只读（GRANT SELECT）：' . implode(' | ', $writable),
            );
        }
    }

    /**
     * 一条 GRANT 语句里的权限是否全部落在 HARMLESS_KEYWORDS 内（独立审核第四轮
     * P3-5：从 check() 里抽出来单独成一个纯函数，便于直接反射调用测试）。
     */
    private static function isHarmlessGrant(string $grant): bool
    {
        $normalized = strtoupper($grant);
        foreach (self::extractPrivileges($normalized) as $privilege) {
            if (!in_array($privilege, self::HARMLESS_KEYWORDS, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * 从一条 `GRANT ... ON ... TO ...` 语句里提取 `GRANT` 和 `ON` 之间的权限名列表。
     *
     * @return array<int, string>
     */
    private static function extractPrivileges(string $grantStatement): array
    {
        if (preg_match('/^GRANT\s+(.*?)\s+ON\s/', $grantStatement, $matches) !== 1) {
            return [$grantStatement];
        }

        return array_map('trim', explode(',', $matches[1]));
    }
}
