<?php

declare(strict_types=1);

namespace app\common\service\database;

/**
 * 数据库整库导出的抽象（阶段 12「后台管理全集」计划任务包 12D）。
 * `app\common\job\Db\BackupJob` 依赖本接口而不是具体实现——测试用假实现
 * 模拟"导出到一半失败"，验证临时文件在失败路径下同样被清理（验收标准 5）；
 * 生产走 `DbDumpWriter`（information_schema 现查表清单 + 逐表 `SHOW CREATE
 * TABLE` + 分块读数据），与 `CollectSourceClient`/`HttpTransportInterface`
 * 那种"真实实现 + 可替换假实现"的既有测试范式一致。
 */
interface DbDumpWriterInterface
{
    /**
     * 把整库导出写入本地临时文件 `$localPath`（调用方负责写完之后上传到
     * 对象存储、以及在 finally 里删除该临时文件——本接口只管"生成内容"，
     * 不碰对象存储也不做清理）。
     *
     * `$tables`：只导出这些表（调用方已校验是可备份表）；`null` 表示全部可备份表。
     *
     * @param list<string>|null $tables
     *
     * @return array{tables: int, rows: int}
     */
    public function writeDump(string $localPath, ?array $tables = null): array;
}
