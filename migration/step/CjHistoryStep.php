<?php

declare(strict_types=1);

namespace migration\step;

use migration\ChunkConfigurable;
use migration\ProgressReporting;
use migration\Report;
use migration\ReportCode;
use migration\ReportsProgress;
use migration\Step;
use think\facade\Db;

/**
 * `mac_cj_history` → `cj_history`：已采集网址的 `md5(url)` 去重集合（`admin/controller/Cj.php:173-178`）。
 * 不迁会让 v11 再采一遍已采过的网址、重复入库。
 *
 * 行只有主键、没有可变内容，`INSERT IGNORE` 分块写入：重跑不产生差异，目标表里迁移后新增的指纹也只是同一集合的并集，
 * 所以不需要 `IdKeyedCopyStep` 那套账本与覆盖保护。`created_at` 留 NULL：v11 `CjHistoryPrune` 只清有时间的行，与 v10 不过期一致。
 */
final class CjHistoryStep implements Step, ChunkConfigurable, ProgressReporting
{
    use ReportsProgress;

    private int $chunkSize = 2000;

    public function name(): string
    {
        return 'cj_history';
    }

    public function setChunkSize(int $chunkSize): void
    {
        $this->chunkSize = max(1, min(5000, $chunkSize));
    }

    public function precheck(Report $report): void
    {
        $this->walk($report, false);
    }

    public function run(Report $report): void
    {
        $this->walk($report, true);
    }

    private function walk(Report $report, bool $write): void
    {
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        $cursor     = '';
        while (true) {
            /** @var \think\db\Query $query */
            $query = $connection->newQuery();
            $md5s  = $query->name('cj_history')->where('md5', '>', $cursor)->order('md5', 'asc')->limit($this->chunkSize)->column('md5');
            if ($md5s === []) {
                break;
            }
            $this->tickProgress(count($md5s));
            $rows = [];
            foreach ($md5s as $md5) {
                $md5 = (string) $md5;
                if (preg_match('/^[0-9a-f]{32}$/', $md5) === 1) {
                    $rows[] = ['md5' => $md5, 'created_at' => null];
                } else {
                    $report->warn($this->name(), ReportCode::CJ_HISTORY_MD5_INVALID, 'mac_cj_history', $md5, '不是 32 位小写十六进制，跳过');
                }
            }
            if ($write && $rows !== []) {
                /** @var \think\db\Query $insert */
                $insert = Db::name('cj_history');
                $insert->extra('IGNORE')->insertAll($rows);
            }
            $cursor = (string) $md5s[array_key_last($md5s)];
        }
    }
}
