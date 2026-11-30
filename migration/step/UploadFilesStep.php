<?php

declare(strict_types=1);

namespace migration\step;

use migration\ChunkConfigurable;
use migration\Report;
use migration\ReportCode;
use migration\Step;
use migration\support\Convert;
use migration\support\V10SiteRoot;
use think\facade\Config;
use think\facade\Db;
use think\facade\Filesystem;
use Throwable;

/**
 * v10 本地 `upload/` 目录 → 默认磁盘（对象存储）。
 *
 * v10 的图片等媒体文件在站点本地 `upload/` 目录，库里存相对路径（`upload/vod/20240101/xxx.jpg`）。v11 不能把文件放节点本地磁盘，
 * 其它迁移步骤只搬数据库行，不搬文件，升级后全站旧图会裂。本步骤把 `<v10 站点根>/upload/` 下的文件批量写进默认磁盘，
 * **对象键 = 原相对路径**（`upload/...`），数据库里的路径字符串一个字都不改；读取侧 `app\common\util\LegacyUploadUrl`
 * 把 `upload/` 开头的相对路径拼到默认磁盘公开地址前缀后输出。
 *
 * - **幂等、可续传**：对象存储里该键已存在且大小一致的文件直接跳过，不重复上传；中断后重跑只补没搬完的。
 *   台账缺这一行时只补台账；对象缺失或大小不符的会重传并更新台账。
 * - **校验大小**：写入后读回对象大小，与源文件不一致报 `upload_file_verify_failed`（命令退出码非 0），不登记台账。
 * - **附件台账**：每个文件登记一行 `annex`（`mid=LegacyUpload(37)`、`rid=0`，`hash` 留空——同内容的两个路径不能共用唯一的 hash 键），
 *   登记为「已引用」，`annex:prune` 不会把它们当孤儿删掉。
 * - **只搬普通文件**：符号链接、点开头的文件、v10 的 `index.htm` 占位页、可执行脚本扩展名（php/phtml/phar 等）、路径含控制字符/反斜杠、
 *   对象键超过 512 字节、扩展名超过 8 字符、大于 4 GiB 的文件一律跳过并报 `upload_file_skipped`（warn）。
 * - 站点根未配置 / 没有 `upload/` 目录：前者与其它文件步骤一样报 `v10_site_root_missing`，后者报 `upload_dir_missing`（info）。
 * - **上传时间**：台账 `created_at` 取 v10 `mac_annex` 同一 `annex_file` 的 `annex_time`（多条取最早），没有记录退回源文件
 *   mtime，都没有才用迁移时刻；已有台账行也改成这个时间，重复执行结果不变。`mac_annex` 里指向不存在文件的记录只计数
 *   （`upload_annex_dangling`，info）；`mac_annex` 读不了时按 mtime 回退并报 `upload_annex_unreadable`（info）。
 *
 * `precheck()` 只统计，不写对象存储、不写台账。
 */
final class UploadFilesStep implements Step, ChunkConfigurable
{
    private const DIR = 'upload';

    private const DEFAULT_CHUNK = 500;

    private const KEY_MAX_BYTES = 512;

    private const EXT_MAX = 8;

    private const SIZE_MAX = 4294967295; // annex.size 是 unsigned int

    /** @var array<int, string> */
    private const FORBIDDEN_EXT = ['php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'pht', 'phps', 'htaccess'];

    /** @var array<string, string> */
    private const MIME_BY_EXT = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp',
        'bmp' => 'image/bmp', 'svg' => 'image/svg+xml', 'ico' => 'image/x-icon', 'mp4' => 'video/mp4', 'mp3' => 'audio/mpeg',
        'txt' => 'text/plain', 'zip' => 'application/zip', 'pdf' => 'application/pdf',
    ];

    private int $chunkSize = self::DEFAULT_CHUNK;

    /** 本次 walk 里 `mac_annex` 是否仍可读（读失败一次后不再查，只报一次 info）。 */
    private bool $annexReadable = true;

    public function __construct(private readonly string $v10Root)
    {
    }

    public function setChunkSize(int $chunkSize): void
    {
        $this->chunkSize = max(1, min(2000, $chunkSize));
    }

    public function name(): string
    {
        return 'upload_files';
    }

    public function precheck(Report $report): void
    {
        $stats = $this->walk($report, false);
        if ($stats !== null) {
            $report->info($this->name(), ReportCode::UPLOAD_FILES_SUMMARY, 'upload', 0, sprintf('待迁移 %d 个文件，共 %d 字节，跳过 %d 个', $stats['files'], $stats['bytes'], $stats['skipped']));
        }
    }

    public function run(Report $report): void
    {
        $stats = $this->walk($report, true);
        if ($stats !== null) {
            $report->info($this->name(), ReportCode::UPLOAD_FILES_SUMMARY, 'upload', 0, sprintf(
                '已迁移 %d 个文件（新上传 %d、已存在跳过 %d），共 %d 字节，不合规跳过 %d 个',
                $stats['files'],
                $stats['uploaded'],
                $stats['existing'],
                $stats['bytes'],
                $stats['skipped'],
            ));
        }
    }

    /**
     * @return array{files: int, bytes: int, uploaded: int, existing: int, skipped: int}|null `null` 表示整体跳过（无站点根/无 upload 目录）
     */
    private function walk(Report $report, bool $write): ?array
    {
        $root = V10SiteRoot::resolve($this->v10Root, $this->name(), $report);
        if ($root === null) {
            return null;
        }
        $base = realpath($root . '/' . self::DIR);
        if ($base === false || !is_dir($base)) {
            $report->info($this->name(), ReportCode::UPLOAD_DIR_MISSING, 'upload', 0, "v10 站点根下没有 upload/ 目录：{$root}");

            return null;
        }

        $this->annexReadable = true;
        $this->reportDanglingAnnex($report, $root);

        $disk     = (string) Config::get('filesystem.default');
        $stats    = ['files' => 0, 'bytes' => 0, 'uploaded' => 0, 'existing' => 0, 'skipped' => 0];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS),
            \RecursiveIteratorIterator::LEAVES_ONLY,
        );

        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            $name = $file->getFilename();
            if ($name === 'index.htm' || str_starts_with($name, '.')) {
                continue;
            }
            $relative = self::DIR . substr($file->getPathname(), strlen($base));
            $problem  = $this->problem($file, $relative);
            if ($problem !== null) {
                ++$stats['skipped'];
                $report->warn($this->name(), ReportCode::UPLOAD_FILE_SKIPPED, 'upload', $relative, $problem);

                continue;
            }

            $size = (int) $file->getSize();
            ++$stats['files'];
            $stats['bytes'] += $size;
            if (!$write) {
                continue;
            }

            try {
                $result = $this->migrateFile($disk, $relative, $file->getPathname(), $size, $this->uploadedAt($report, $relative, $file));
            } catch (Throwable $e) {
                $report->error($this->name(), ReportCode::UPLOAD_FILE_VERIFY_FAILED, 'upload', $relative, '写入对象存储失败：' . $e->getMessage());
                --$stats['files'];
                $stats['bytes'] -= $size;

                continue;
            }
            if ($result === 'failed') {
                $report->error($this->name(), ReportCode::UPLOAD_FILE_VERIFY_FAILED, 'upload', $relative, '对象存储里的文件大小与源文件不一致');
                --$stats['files'];
                $stats['bytes'] -= $size;

                continue;
            }
            ++$stats[$result === 'uploaded' ? 'uploaded' : 'existing'];
        }

        return $stats;
    }

    private function problem(\SplFileInfo $file, string $relative): ?string
    {
        if ($file->isLink()) {
            return '符号链接不迁移';
        }
        if (!$file->isFile() || !$file->isReadable()) {
            return '不是可读的普通文件';
        }
        if (preg_match('/[\x00-\x1f\x7f\\\\]/', $relative) === 1) {
            return '路径含控制字符或反斜杠';
        }
        if (strlen($relative) > self::KEY_MAX_BYTES) {
            return '对象键超过 512 字节';
        }
        $ext = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
        if (in_array($ext, self::FORBIDDEN_EXT, true)) {
            return '可执行脚本扩展名不迁移';
        }
        if (strlen($ext) > self::EXT_MAX) {
            return '扩展名超过 8 个字符';
        }
        if ((int) $file->getSize() > self::SIZE_MAX) {
            return '文件超过 4 GiB';
        }

        return null;
    }

    /**
     * @return 'uploaded'|'existing'|'failed'
     */
    private function migrateFile(string $disk, string $relative, string $sourcePath, int $size, string $createdAt): string
    {
        $storage = Filesystem::disk($disk);
        /** @var array<string, mixed>|null $annex */
        $annex = Db::name('annex')->where('disk', $disk)->where('path', $relative)->find();

        // ：对象已在且大小一致就不重传，台账缺了只补台账——升级指南第 9 节「空库正式迁移」会清空 annex，
        // 演练时搬过的文件仍在对象存储里，切换窗口内不必再传一遍。判定只比大小，与原先「台账在」的分支口径相同。
        if ($storage->has($relative) && (int) $storage->fileSize($relative) === $size) {
            if ($annex === null) {
                Db::name('annex')->insert(self::annexRow($disk, $relative, $size) + ['created_at' => $createdAt]);
            } elseif ((int) $annex['size'] !== $size || (string) $annex['created_at'] !== $createdAt) {
                Db::name('annex')->where('id', $annex['id'])->update(['size' => $size, 'created_at' => $createdAt]);
            }

            return 'existing';
        }

        $stream = fopen($sourcePath, 'rb');
        if ($stream === false) {
            throw new \RuntimeException('无法读取源文件');
        }
        try {
            $storage->writeStream($relative, $stream);
        } finally {
            fclose($stream);
        }
        if (!$storage->has($relative) || (int) $storage->fileSize($relative) !== $size) {
            return 'failed';
        }

        $data = self::annexRow($disk, $relative, $size) + ['created_at' => $createdAt];
        if ($annex === null) {
            Db::name('annex')->insert($data);
        } else {
            Db::name('annex')->where('id', $annex['id'])->update($data);
        }

        return 'uploaded';
    }

    /**
     * 台账的上传时间：v10 `mac_annex.annex_time`（同一文件多条取最早）→ 源文件 mtime → 迁移时刻。
     * 按 `annex_file` 索引逐文件查，不读全表。
     */
    private function uploadedAt(Report $report, string $relative, \SplFileInfo $file): string
    {
        if ($this->annexReadable) {
            try {
                $time = (int) self::v10Query()->name('annex')->where('annex_file', $relative)->where('annex_time', '>', 0)->min('annex_time');
            } catch (Throwable $e) {
                $this->annexUnreadable($report, $e);
                $time = 0;
            }
            if ($time > 0) {
                return (string) Convert::unixToDatetime($time);
            }
        }
        $mtime = $file->getMTime();

        return $mtime !== false && $mtime > 0 ? (string) Convert::unixToDatetime($mtime) : date('Y-m-d H:i:s');
    }

    /**
     * `mac_annex` 里指向站点根下不存在的文件（或不在 `upload/` 下、含 `..`）的记录：按 `annex_id` 分批扫，只报计数。
     * 这些记录本来就不会登记台账（台账按磁盘文件生成）。
     */
    private function reportDanglingAnnex(Report $report, string $root): void
    {
        $dangling = 0;
        $afterId  = 0;
        try {
            do {
                $rows = self::v10Query()->name('annex')->field('annex_id, annex_file')->where('annex_id', '>', $afterId)
                    ->order('annex_id', 'asc')->limit($this->chunkSize)->select()->toArray();
                foreach ($rows as $row) {
                    $afterId = (int) $row['annex_id'];
                    $path    = (string) $row['annex_file'];
                    if (!str_starts_with($path, self::DIR . '/') || str_contains($path, '..') || !is_file($root . '/' . $path)) {
                        ++$dangling;
                    }
                }
            } while (count($rows) === $this->chunkSize);
        } catch (Throwable $e) {
            $this->annexUnreadable($report, $e);

            return;
        }
        if ($dangling > 0) {
            $report->info($this->name(), ReportCode::UPLOAD_ANNEX_DANGLING, 'annex', 0, sprintf('v10 附件记录 %d 条指向不存在的文件，未登记台账', $dangling));
        }
    }

    private function annexUnreadable(Report $report, Throwable $e): void
    {
        if (!$this->annexReadable) {
            return;
        }
        $this->annexReadable = false;
        $report->info($this->name(), ReportCode::UPLOAD_ANNEX_UNREADABLE, 'annex', 0, '读取 v10 mac_annex 失败，上传时间按文件修改时间：' . $e->getMessage());
    }

    private static function v10Query(): \think\db\Query
    {
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();

        return $query;
    }

    /**
     * @return array{disk: string, path: string, size: int, mime: string, ext: string, original_name: string, mid: int, rid: int}
     */
    private static function annexRow(string $disk, string $relative, int $size): array
    {
        $ext = strtolower(pathinfo($relative, PATHINFO_EXTENSION));

        return [
            'disk'          => $disk,
            'path'          => $relative,
            'size'          => $size,
            'mime'          => self::MIME_BY_EXT[$ext] ?? 'application/octet-stream',
            'ext'           => $ext,
            'original_name' => substr(basename($relative), 0, 255),
            'mid'           => \app\common\enum\AnnexMid::LegacyUpload->value,
            'rid'           => 0,
        ];
    }
}
