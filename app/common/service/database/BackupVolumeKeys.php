<?php

declare(strict_types=1);

namespace app\common\service\database;

/**
 * 备份卷的对象键。照 v10 卷名 `{name}-{卷号}.sql[.gz]`（`application/common/util/Database.php:58-60`），
 * v11 为 `db-backups/{任务 id}-{卷号}.jsonl[.gz]`；`db_backup_task.object_key` 存第 1 卷。
 * 卷数为 1 时只认 `object_key` 本身，兼容 #603 之前的单文件 `db-backups/{id}.jsonl`。
 */
final class BackupVolumeKeys
{
    public static function key(int $taskId, int $volume, bool $compressed): string
    {
        return 'db-backups/' . $taskId . '-' . $volume . '.jsonl' . ($compressed ? '.gz' : '');
    }

    /** @return list<string> 按卷号排序 */
    public static function keys(string $firstKey, int $volumes): array
    {
        if ($volumes <= 1) {
            return [$firstKey];
        }
        $keys = [];
        for ($n = 1; $n <= $volumes; $n++) {
            $keys[] = (string) preg_replace('/-1(\.jsonl(?:\.gz)?)$/', '-' . $n . '$1', $firstKey);
        }

        return $keys;
    }

    public static function isCompressed(string $key): bool
    {
        return str_ends_with($key, '.gz');
    }
}
