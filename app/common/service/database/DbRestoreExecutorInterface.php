<?php

declare(strict_types=1);

namespace app\common\service\database;

/**
 * 数据库整库还原的抽象（阶段 12「后台管理全集」计划任务包 12D）。
 * `app\common\job\Db\RestoreJob` 依赖本接口——测试用假实现验证"预备份
 * 失败时还原必须中止、真正的还原逻辑一次都不会被调用"（验收标准与我
 * 特别关注的一条：预备份失败绝不能把库冲掉）。
 *
 * **独立审核 P1-1 返工**：真实实现（`DbRestoreExecutor`）不再对每张表
 * 直接 `DROP TABLE` + `CREATE TABLE`（逐表窗口——崩溃可能让某表永久消失
 * 或变成空表），改为"临时表名建表 + 灌数据 → 全部就绪后一条多表
 * `RENAME TABLE` 原子换入"，见该类文档。
 */
interface DbRestoreExecutorInterface
{
    /**
     * 用本地临时文件 `$localPath`（`DbDumpWriter::writeDump()` 产出的格式）
     * 覆盖式还原整库。
     *
     * @return array{tables: int, rows: int}
     */
    public function restore(string $localPath): array;
}
