<?php

declare(strict_types=1);

namespace app\common\service\database;

use app\common\service\ConfigService;
use RuntimeException;
use think\facade\Db;
use think\facade\Filesystem;

/**
 * 备份任务的"生成 + 上传"公共逻辑（阶段 12「后台管理全集」计划任务包
 * 12D），被 `app\common\job\Db\BackupJob`（普通备份）与
 * `app\common\job\Db\RestoreJob`（还原前自动生成的预备份，v11 取舍 4）
 * 共用，避免两处各写一份临时文件管理/上传/校验和逻辑。
 *
 * 只负责"把整库导出写到本地临时文件、上传对象存储、算校验和"，不碰
 * `db_backup_task` 的状态机——调用方（Job）在拿到本方法的返回值或异常后
 * 自己决定 markDone/markFailed/release（网络错误分类交给调用方，因为
 * 重试需要 think-queue 的 `Job` 对象，不应该下沉到这一层）。
 *
 * 临时文件路径落在 `runtime/db-backup/`（无状态铁律"临时目录除外"），
 * 调用方必须在 `finally` 里删除——本方法内部同样用 `finally` 保证正常/
 * 异常两条路径都不遗留临时文件（验收标准 5）。
 */
final class BackupExecutionService
{
    /**
     * `$dumpWriter` 用默认值而不是容器接口绑定（同
     * `app\common\service\http\SafeHttpClient` 的既定写法）：容器只在
     * `bound(DbDumpWriterInterface::class)` 为真时才会尝试 `make()` 这个
     * 接口，测试用 `$app->bind(DbDumpWriterInterface::class, fn () => ...)`
     * 换上假实现；生产环境从未绑定过这个接口，直接落到这个默认值。
     */
    public function __construct(private readonly DbDumpWriterInterface $dumpWriter = new DbDumpWriter(new DatabaseTablesService()))
    {
    }

    /**
     * ：导出后照 v10 `application/common/util/Database.php` 分卷、可选 gzip，逐卷上传。
     * `checksum` 是整份未压缩内容的 sha256（单卷未压缩时即对象本身的 sha256，与 #603 之前一致），
     * `size_bytes` 是各卷对象大小之和，`object_key` 是第 1 卷。
     *
     * @return array{tables: int, rows: int, checksum: string, size_bytes: int, object_key: string, volumes: int}
     */
    public function produce(int $taskId): array
    {
        $tempPath = $this->tempPath($taskId);
        $dir      = dirname($tempPath);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('无法创建备份临时目录：' . $dir);
        }

        try {
            // ：只备份所选的表（任务行 `tables`，NULL = 全部）。
            $selected = Db::name('db_backup_task')->where('id', $taskId)->value('tables');
            $tables   = is_string($selected) ? json_decode($selected, true) : null;
            $result   = $this->dumpWriter->writeDump($tempPath, is_array($tables) ? array_values(array_map('strval', $tables)) : null);

            $checksum = hash_file('sha256', $tempPath);
            if ($checksum === false) {
                throw new RuntimeException('计算备份文件校验和失败');
            }

            /** @var array{backup_part_size?: int, backup_compress?: bool, backup_compress_level?: int} $config */
            $config   = app(ConfigService::class)->get('database');
            $partSize = max(1024, (int) ($config['backup_part_size'] ?? 20971520));
            $compress = ($config['backup_compress'] ?? true) === true;
            $level    = min(9, max(1, (int) ($config['backup_compress_level'] ?? 4)));

            [$volumes, $size] = $this->uploadVolumes($taskId, $tempPath, $partSize, $compress, $level);

            return [
                'tables'     => $result['tables'],
                'rows'       => $result['rows'],
                'checksum'   => $checksum,
                'size_bytes' => $size,
                'object_key' => BackupVolumeKeys::key($taskId, 1, $compress),
                'volumes'    => $volumes,
            ];
        } finally {
            if (is_file($tempPath)) {
                unlink($tempPath);
            }
        }
    }

    /**
     * 按行切卷（v10 `write()`/`open()`，`util/Database.php:46-102`）：每行计长度，压缩时按一半计；累计超过 `$partSize`
     * 且当前卷非空时开新卷——一卷不超过 `$partSize` 加一行的长度。卷先流式写本地临时文件（压缩用 `gzopen`，同 v10），
     * 写完上传再删，内存只占一行。同一任务重投时卷数可能变少，多出来的旧卷顺手删掉。
     *
     * @return array{0: int, 1: int} 卷数、各卷对象大小之和
     */
    private function uploadVolumes(int $taskId, string $dumpPath, int $partSize, bool $compress, int $level): array
    {
        $input = fopen($dumpPath, 'rb');
        if ($input === false) {
            throw new RuntimeException('无法打开备份临时文件');
        }

        $volumePath = $dumpPath . '.part' . ($compress ? '.gz' : '');
        $volume     = 0;
        $total      = 0;
        $output     = null;
        $counted    = 0;
        try {
            while (($line = fgets($input)) !== false) {
                $length = $compress ? intdiv(strlen($line), 2) : strlen($line);
                if ($output !== null && $counted + $length > $partSize) {
                    [$handle, $output] = [$output, null];
                    $total += $this->closeAndUpload($handle, $compress, $volumePath, BackupVolumeKeys::key($taskId, $volume, $compress));
                }
                if ($output === null) {
                    $output  = $this->openVolume($volumePath, $compress, $level);
                    $counted = 0;
                    $volume++;
                }
                if (($compress ? gzwrite($output, $line) : fwrite($output, $line)) === false) {
                    throw new RuntimeException('写入备份卷失败');
                }
                $counted += $length;
            }
            if ($output === null) {
                // 空库也落一卷，还原时有东西可读（v10 每卷至少有文件头）。
                $output = $this->openVolume($volumePath, $compress, $level);
                $volume++;
            }
            [$handle, $output] = [$output, null];
            $total += $this->closeAndUpload($handle, $compress, $volumePath, BackupVolumeKeys::key($taskId, $volume, $compress));
        } finally {
            fclose($input);
            if ($output !== null) {
                $compress ? gzclose($output) : fclose($output);
            }
            if (is_file($volumePath)) {
                unlink($volumePath);
            }
        }

        $disk = Filesystem::disk('s3');
        for ($stale = $volume + 1; $disk->fileExists(BackupVolumeKeys::key($taskId, $stale, $compress)); $stale++) {
            $disk->delete(BackupVolumeKeys::key($taskId, $stale, $compress));
        }

        return [$volume, $total];
    }

    /** @return resource */
    private function openVolume(string $path, bool $compress, int $level)
    {
        $handle = $compress ? gzopen($path, 'wb' . $level) : fopen($path, 'wb');
        if ($handle === false) {
            throw new RuntimeException('无法创建备份卷临时文件');
        }

        return $handle;
    }

    /** @param resource $handle */
    private function closeAndUpload($handle, bool $compress, string $path, string $key): int
    {
        if (!($compress ? gzclose($handle) : fclose($handle))) {
            throw new RuntimeException('关闭备份卷临时文件失败');
        }
        $size   = (int) filesize($path);
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw new RuntimeException('无法打开备份卷用于上传');
        }
        try {
            Filesystem::disk('s3')->writeStream($key, $stream, ['visibility' => 'private']);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        unlink($path);

        return $size;
    }

    /**
     * 不用 `app()->getRuntimePath()`：think-multiapp 在分派到具体子应用
     * （如 admin）时会把它改写成 `runtime/admin/`，同一个备份/还原任务
     * 如果将来既可能经由 HTTP 请求内的 sync 队列同步跑，也可能被独立的
     * `queue:work` 常驻进程（不挂在任何子应用下）消费，两种执行路径会
     * 落到不同目录，路径不再是"同一份"临时文件。改用 `getRootPath()`
     * 拼出与当前分派到哪个子应用无关的固定路径。
     */
    private function tempPath(int $taskId): string
    {
        return app()->getRootPath() . 'runtime' . DIRECTORY_SEPARATOR . 'db-backup' . DIRECTORY_SEPARATOR . 'backup-' . $taskId . '.jsonl';
    }
}
