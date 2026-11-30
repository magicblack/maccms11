<?php

declare(strict_types=1);

namespace app\common\service\database;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use think\facade\Db;

/**
 * 后台数据库管理·表级维护动作（阶段 12「后台管理全集」计划任务包 12D，
 * v11 取舍 1）：`POST /admin/database/maintain` 只开放
 * `optimize`/`repair`/`analyze` 三个白名单动作，对应 MySQL 的
 * `OPTIMIZE TABLE`/`REPAIR TABLE`/`ANALYZE TABLE`；**本类不提供任意 SQL 执行
 * 入口**（v10 `Database.php` 那种直接跑站长输入的 SQL 是一个完整的提权
 * 面）。作者裁定 14之后，任意 SQL 由独立的
 * {@see DatabaseSqlService} 提供（仅超级管理员、二次密码、全文审计），
 * 与本类的白名单动作互不相干。
 *
 * 表名校验：必须命中 `DatabaseTablesService::tableNames()` 现查
 * `information_schema` 得到的本库实际表清单，不接受请求里的任意字符串。
 * 三条维护语句本身（`OPTIMIZE TABLE` 等）是代码里的固定字符串模板，MySQL
 * 协议的预处理语句不支持把表名这种"标识符"当作绑定参数，因此表名在通过
 * 上述白名单校验之后才拼进 SQL 文本——校验先于拼接，且校验源是数据库自身
 * 现查到的表名（而不是原样信任请求字符串），这就是"表名必须命中本库实际
 * 表清单"这条取舍在实现层的落地方式。
 *
 * **`repair` 对 InnoDB 是无效操作**：MySQL 的 `REPAIR TABLE` 只对
 * MyISAM/ARCHIVE 等存储引擎有实际修复效果，本仓库全部表都是 InnoDB。
 * 站长口径（我已确认）：**原样透传** MySQL 的返回结果，不在服务层拦截或
 * 假装"已修复"——响应里的 `msg_text` 会是 MySQL 原生给出的提示（例如
 * "The storage engine for the table doesn't support repair"），前端应
 * 原样展示这条 note，不能让站长误以为点了 `repair` 就真的修复了数据；
 * 契约文档 `docs/contracts/admin-database.md` 已写明这条口径。
 */
final class DatabaseMaintainService
{
    private const ACTIONS = ['optimize', 'repair', 'analyze'];

    public function __construct(private readonly DatabaseTablesService $tablesService)
    {
    }

    /**
     * @return array{action: string, table: string, result: array<int, array<string, mixed>>}
     */
    public function run(string $action, string $table): array
    {
        if (!in_array($action, self::ACTIONS, true)) {
            throw new ApiException(ErrorCode::DbMaintainTargetInvalid);
        }

        if (!in_array($table, $this->tablesService->tableNames(), true)) {
            throw new ApiException(ErrorCode::DbMaintainTargetInvalid);
        }

        $sql = match ($action) {
            'optimize' => 'OPTIMIZE TABLE',
            'repair'   => 'REPAIR TABLE',
            'analyze'  => 'ANALYZE TABLE',
        };

        // 标识符不能用绑定参数占位——$table 已经过上面的白名单校验，
        // 只可能是数据库自己报告过的真实表名，反引号转义仍按标准做法处理
        // （表名本身不含反引号，这里是纵深防御）。
        $quotedTable = '`' . str_replace('`', '', $table) . '`';

        $rows = Db::query($sql . ' ' . $quotedTable);

        return [
            'action' => $action,
            'table'  => $table,
            'result' => array_map(static fn (array $row): array => [
                'table'    => (string) ($row['Table'] ?? $table),
                'op'       => (string) ($row['Op'] ?? $action),
                'msg_type' => (string) ($row['Msg_type'] ?? ''),
                'msg_text' => (string) ($row['Msg_text'] ?? ''),
            ], $rows),
        ];
    }
}
