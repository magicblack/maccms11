<?php

declare(strict_types=1);

namespace app\common\service\upload;

use app\common\enum\AnnexMid;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\job\Annex\InitJob;
use app\common\job\Annex\ScanJob;
use app\common\job\Annex\VerifyJob;
use app\common\service\content\DiskImageCleaner;
use app\common\service\database\ClaimOutcome;
use InvalidArgumentException;
use think\facade\Config;
use think\facade\Db;
use think\facade\Filesystem;
use think\facade\Queue;
use Throwable;

/**
 * 附件台账三个工具（verify 核对台账 / init 台账重建 / scan 扫存储）的
 * 登记 + 状态机 + 预览/执行分批处理（阶段 18T「图片本地化与附件台账
 * 工具」计划 §2）。三个工具共用一套「预览 -> 执行」两段式（照 18K-B
 * 扫描/清洗的写法），预览产出指纹、执行带回指纹校验，指纹不一致 409。
 *
 * **同一时间只允许一个台账任务运行**（照 18K-B `malware_scan` 单飞
 * 写法，但本类是**跨三个工具的全局单飞**，不是每个工具各自单飞——
 * 三个工具都会遍历 `annex`/内容表/对象存储，同时跑多个会互相争抢
 * 同一批资源，计划文档字面「同一时间只允许一个台账任务运行」也是
 * 单数）：预览与执行共用同一把锁（`annex_tool_task`/
 * `annex_tool_execution` 两张表的 `queued`/`running` 行合并判断）。
 *
 * **触发时的存储连通性探测**：`triggerPreview()`/`submitExecution()`
 * 调用 `AnnexStorageProbeInterface::list()` 做一次最小探测（列举至多
 * 1 个对象），失败时收窄成 422 `integrity_storage_unreachable`（复用
 * 18Q 新增的错误码）——不是等真正执行到一半才在异步任务里发现存储
 * 不可达，那样触发接口会先返回 201 成功、随后任务才悄悄失败，与计划
 * 文档「预览/执行返回 422，不报 5xx」的要求不符。
 */
final class AnnexToolService
{
    public const TYPE_VERIFY = 'verify';
    public const TYPE_INIT   = 'init';
    public const TYPE_SCAN   = 'scan';

    public const STATUS_QUEUED  = 0;
    public const STATUS_RUNNING = 1;
    public const STATUS_DONE    = 2;
    public const STATUS_FAILED  = 3;

    private const TASK_TABLE = 'annex_tool_task';
    private const ROW_TABLE  = 'annex_tool_task_row';
    private const EXEC_TABLE = 'annex_tool_execution';

    /** `GET .../{id}` 响应里 `rows` 展示的上限（计划文档 §2「预览返回...前 200 条」）。 */
    private const PREVIEW_ROWS_DISPLAY_LIMIT = 200;

    /** `init` 工具单次预览允许写入候选行数上限，防止极端情况下无界增长。 */
    private const INIT_MAX_CANDIDATES = 10000;

    /**
     * `scan` 工具依次枚举的存储前缀：`upload/`（v10 本地目录迁来，`UploadFilesStep`）与 `uploads/`（`UploadService::buildStorageKey()`）。
     *  之前只列 `uploads/`，v10 迁来的对象一个也列不出。
     */
    private const SCAN_PREFIXES = ['upload/', 'uploads/'];

    /**
     * `init` 工具扫描的表与字段（，v10 `Annex::init()` 扫 actor/art/topic/type/vod/website/role 的 `_pic`/`_pic_thumb`/`_pic_slide`
     * 与 `_content`；v11 另有 manga）。只列 v11 表里实际存在的列。
     *
     * @var array<string, array{pics: list<string>, content: bool}>
     */
    private const INIT_SCAN = [
        'vod'     => ['pics' => ['pic', 'pic_thumb', 'pic_slide'], 'content' => true],
        'art'     => ['pics' => ['pic', 'pic_thumb', 'pic_slide'], 'content' => true],
        'topic'   => ['pics' => ['pic', 'pic_thumb', 'pic_slide'], 'content' => true],
        'manga'   => ['pics' => ['pic', 'pic_thumb', 'pic_slide'], 'content' => true],
        'actor'   => ['pics' => ['pic'], 'content' => true],
        'role'    => ['pics' => ['pic'], 'content' => true],
        'website' => ['pics' => ['pic'], 'content' => true],
        'type'    => ['pics' => ['pic'], 'content' => false],
    ];

    /** 裸相对路径：两棵上传树之一，不含空白、引号、尖括号、`?#`、反斜杠、控制字符。 */
    private const RELATIVE_UPLOAD_PATH = '#^uploads?/[^\s"\'<>?\#\\\\\x00-\x1f]+$#';

    /** `scan` 工具单批向存储请求的对象数。 */
    private const SCAN_LIST_BATCH = 1000;

    /** 分批处理的块大小，与 18K-B `MalwareCleanService::CHUNK_SIZE` 同一数量级。 */
    private const CHUNK_SIZE = 500;

    public function __construct(
        private readonly AnnexStorageProbeInterface $storage = new AnnexStorageProbe(),
        private readonly DiskImageCleaner $diskImageCleaner = new DiskImageCleaner(),
        private readonly int $scanMaxObjects = 100000,
    ) {
    }

    // ==================== 预览（触发 + 查询 + 状态机） ====================

    /**
     * @return array<string, mixed>
     */
    public function triggerPreview(string $type, ?int $requestedBy): array
    {
        $this->pingStorage();
        $this->assertNoneRunning();

        $now = date('Y-m-d H:i:s');
        $id  = (int) Db::name(self::TASK_TABLE)->insertGetId([
            'type'         => $type,
            'status'       => self::STATUS_QUEUED,
            'requested_by' => $requestedBy,
            'created_at'   => $now,
        ]);

        $this->pushPreviewJob($type, $id);

        return $this->previewDetail($id);
    }

    /**
     * @return array<string, mixed>
     */
    public function previewDetail(int $id): array
    {
        $task = $this->findRaw(self::TASK_TABLE, $id);

        /** @var list<array<string, mixed>> $rows */
        $rows = Db::name(self::ROW_TABLE)->where('task_id', $id)->order('id', 'asc')->limit(self::PREVIEW_ROWS_DISPLAY_LIMIT)->select()->toArray();

        return [
            'id'                  => (int) $task['id'],
            'type'                => (string) $task['type'],
            'status'              => self::statusLabel((int) $task['status']),
            'candidate_count'     => $task['candidate_count'] !== null ? (int) $task['candidate_count'] : null,
            'truncated'           => (bool) $task['truncated'],
            'confirm_fingerprint' => $task['confirm_fingerprint'],
            'error_message'       => $task['error_message'],
            'created_at'          => $task['created_at'],
            'started_at'          => $task['started_at'],
            'finished_at'         => $task['finished_at'],
            'rows'                => array_map(
                static fn (array $r): array => [
                    'id'       => (int) $r['id'],
                    'annex_id' => $r['annex_id'] !== null ? (int) $r['annex_id'] : null,
                    'disk'     => (string) $r['disk'],
                    'path'     => (string) $r['path'],
                ],
                $rows,
            ),
        ];
    }

    public function claimPreview(int $id): ClaimOutcome
    {
        return $this->claim(self::TASK_TABLE, $id);
    }

    public function restartPreviewAfterCrash(int $id): void
    {
        $this->restartAfterCrash(self::TASK_TABLE, $id);
    }

    /**
     * 真正的预览计算，按 `type` 分派。
     *
     * @return array{rows: list<array{annex_id: ?int, disk: string, path: string}>, truncated: bool}
     */
    public function runPreview(string $type): array
    {
        return match ($type) {
            self::TYPE_VERIFY => $this->runVerifyPreview(),
            self::TYPE_INIT   => $this->runInitPreview(),
            self::TYPE_SCAN   => $this->runScanPreview(),
            default           => ['rows' => [], 'truncated' => false],
        };
    }

    /**
     * `verify`：逐条检查台账里的对象是否仍存在于存储，失效的（对象已不
     * 存在）记为候选行。按 `annex` 全表大小分批读取，不设候选行上限
     * （台账规模有界，不是无界外部输入）。
     *
     * @return array{rows: list<array{annex_id: int, disk: string, path: string}>, truncated: bool}
     */
    private function runVerifyPreview(): array
    {
        $rows = [];
        /** @var \think\db\Query $query */
        $query = Db::name('annex');
        $query->chunk(self::CHUNK_SIZE, function ($chunk) use (&$rows): void {
            foreach ($chunk as $row) {
                if (!$this->storage->exists((string) $row['disk'], (string) $row['path'])) {
                    $rows[] = ['annex_id' => (int) $row['id'], 'disk' => (string) $row['disk'], 'path' => (string) $row['path']];
                }
            }
        }, 'id');

        return ['rows' => $rows, 'truncated' => false];
    }

    /**
     * `init`：扫描 {@see INIT_SCAN} 登记的表的图片字段与正文，命中且台账里没有的补进候选行；上限
     * {@see INIT_MAX_CANDIDATES}，达到上限即停止并标记 `truncated`。
     *
     * 识别三种形态：
     * - 本站完整公开 URL（`DiskImageCleaner::ownDiskPath()`，同「pic=external」筛选的口径）；
     * - 裸相对路径 `upload/…`、`uploads/…`（v10 `substr($val,0,6)=='upload'`；`collect.image`/`image.localize` 写回的也是这种）；
     * - 正文 `<img src="/upload…">`，去掉前导 `/`（v10 `substr($img_src,0,7)=='/upload'`）。
     *
     * @return array{rows: list<array{annex_id: null, disk: string, path: string}>, truncated: bool}
     */
    private function runInitPreview(): array
    {
        /** @var array<string, bool> $existing */
        $existing = [];
        foreach (Db::name('annex')->column('path') as $path) {
            $existing[(string) $path] = true;
        }

        $defaultDisk = (string) Config::get('filesystem.default');
        $seen        = [];
        $rows        = [];
        $truncated   = false;

        foreach (self::INIT_SCAN as $table => $scan) {
            if ($truncated) {
                break;
            }

            $fields = array_merge(['id'], $scan['pics'], $scan['content'] ? ['content'] : []);
            /** @var \think\db\Query $query */
            $query = Db::name($table);
            $query->field($fields)->chunk(self::CHUNK_SIZE, function ($chunk) use (&$rows, &$seen, &$truncated, $existing, $defaultDisk, $scan): bool {
                foreach ($chunk as $row) {
                    $pics = array_map(static fn (string $column): string => (string) ($row[$column] ?? ''), $scan['pics']);
                    foreach ($this->candidatePathsInRow($pics, $scan['content'] ? (string) ($row['content'] ?? '') : '') as $path) {
                        if (isset($existing[$path]) || isset($seen[$path])) {
                            continue;
                        }
                        $seen[$path] = true;
                        $rows[]      = ['annex_id' => null, 'disk' => $defaultDisk, 'path' => $path];

                        if (count($rows) >= self::INIT_MAX_CANDIDATES) {
                            $truncated = true;

                            return false;
                        }
                    }
                }

                return true;
            }, 'id');
        }

        return ['rows' => $rows, 'truncated' => $truncated];
    }

    /**
     * @param list<string> $picValues
     *
     * @return list<string>
     */
    private function candidatePathsInRow(array $picValues, string $contentValue): array
    {
        $paths = [];
        foreach ($picValues as $picValue) {
            $path = $this->ownStoragePath($picValue, false);
            if ($path !== null) {
                $paths[] = $path;
            }
        }

        preg_match_all('/<img\b[^>]*\bsrc=["\']([^"\']+)["\']/i', $contentValue, $matches);
        foreach ($matches[1] as $src) {
            $path = $this->ownStoragePath((string) $src, true);
            if ($path !== null) {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /**
     * 字段值 → 本站存储对象键；不是本站存储返回 null。
     * 本站完整公开 URL 照旧取前缀后的部分；其余只认两棵上传树的裸相对路径，`$inContent` 时另认 `/upload…`（v10 正文形态）。
     */
    private function ownStoragePath(string $value, bool $inContent): ?string
    {
        $value = trim($value);
        $own   = $this->diskImageCleaner->ownDiskPath($value);
        if ($own !== null) {
            return $own === '' ? null : $own;
        }

        $path = $inContent && str_starts_with($value, '/upload') ? substr($value, 1) : $value;
        if (preg_match(self::RELATIVE_UPLOAD_PATH, $path) !== 1) {
            return null;
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return null;
            }
        }

        return $path;
    }

    /**
     * `scan`：分页列举 `SCAN_PREFIX` 前缀下的存储对象，台账里没有的补进
     * 候选行；单次预览最多列举 {@see $scanMaxObjects} 个对象（默认
     * 10 万，构造函数可配置，供测试与未来调参使用），超过时标记
     * `truncated`。
     *
     * @return array{rows: list<array{annex_id: null, disk: string, path: string}>, truncated: bool}
     */
    private function runScanPreview(): array
    {
        /** @var array<string, bool> $existing */
        $existing = [];
        foreach (Db::name('annex')->column('path') as $path) {
            $existing[(string) $path] = true;
        }

        $disk      = (string) Config::get('filesystem.default');
        $rows      = [];
        $truncated = false;
        $token     = null;
        $scanned   = 0;

        foreach (self::SCAN_PREFIXES as $prefix) {
            $token = null;
            do {
                $page = $this->storage->list($disk, $prefix, $token, self::SCAN_LIST_BATCH);
                foreach ($page['keys'] as $item) {
                    ++$scanned;
                    if (!isset($existing[$item['path']])) {
                        $rows[] = ['annex_id' => null, 'disk' => $disk, 'path' => $item['path']];
                    }

                    if ($scanned >= $this->scanMaxObjects) {
                        $truncated = true;

                        break 3;
                    }
                }

                $token = $page['next_token'];
            } while ($token !== null);
        }

        return ['rows' => $rows, 'truncated' => $truncated];
    }

    /**
     * @param list<array{annex_id: ?int, disk: string, path: string}> $rows
     */
    public function completePreview(int $id, array $rows, bool $truncated): void
    {
        Db::name(self::ROW_TABLE)->where('task_id', $id)->delete();

        $now = date('Y-m-d H:i:s');
        foreach (array_chunk($rows, self::CHUNK_SIZE) as $chunk) {
            Db::name(self::ROW_TABLE)->insertAll(array_map(
                static fn (array $row): array => [
                    'task_id'    => $id,
                    'annex_id'   => $row['annex_id'],
                    'disk'       => $row['disk'],
                    'path'       => $row['path'],
                    'created_at' => $now,
                ],
                $chunk,
            ));
        }

        /** @var list<array<string, mixed>> $written */
        $written     = Db::name(self::ROW_TABLE)->where('task_id', $id)->order('id', 'asc')->select()->toArray();
        $fingerprint = self::computeFingerprint($written);

        Db::name(self::TASK_TABLE)->where('id', $id)->where('status', self::STATUS_RUNNING)->update([
            'status'              => self::STATUS_DONE,
            'candidate_count'     => count($written),
            'truncated'           => $truncated ? 1 : 0,
            'confirm_fingerprint' => $fingerprint,
            'finished_at'         => $now,
        ]);
    }

    public function markPreviewFailed(int $id, string $message): void
    {
        $this->markFailed(self::TASK_TABLE, $id, $message);
    }

    // ==================== 执行（触发 + 查询 + 状态机） ====================

    /**
     * @return array<string, mixed>
     */
    public function submitExecution(string $type, int $taskId, string $fingerprint, ?int $createdBy): array
    {
        $task = Db::name(self::TASK_TABLE)->where('id', $taskId)->where('type', $type)->find();
        if ($task === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        if ((int) $task['status'] !== self::STATUS_DONE || $task['confirm_fingerprint'] === null) {
            throw new ApiException(ErrorCode::AnnexToolPreviewNotDone);
        }

        if (!hash_equals((string) $task['confirm_fingerprint'], $fingerprint)) {
            throw new ApiException(ErrorCode::AnnexToolFingerprintStale);
        }

        $this->pingStorage();
        $this->assertNoneRunning();

        $now = date('Y-m-d H:i:s');
        $id  = (int) Db::name(self::EXEC_TABLE)->insertGetId([
            'type'                  => $type,
            'status'                => self::STATUS_QUEUED,
            'task_id'               => $taskId,
            'confirm_fingerprint'   => $fingerprint,
            'total_candidate_count' => (int) $task['candidate_count'],
            'created_by'            => $createdBy,
            'created_at'            => $now,
            'updated_at'            => $now,
        ]);

        $this->pushExecuteJob($type, $id);

        return $this->executionDetail($id);
    }

    /**
     * @return array<string, mixed>
     */
    public function executionDetail(int $id): array
    {
        $execution = $this->findRaw(self::EXEC_TABLE, $id);

        return [
            'id'                    => (int) $execution['id'],
            'type'                  => (string) $execution['type'],
            'status'                => self::statusLabel((int) $execution['status']),
            'task_id'               => (int) $execution['task_id'],
            'total_candidate_count' => (int) $execution['total_candidate_count'],
            'processed_count'       => $execution['processed_count'] !== null ? (int) $execution['processed_count'] : null,
            'skipped_count'         => $execution['skipped_count']   !== null ? (int) $execution['skipped_count'] : null,
            'error_message'         => $execution['error_message'],
            'created_by'            => $execution['created_by'] !== null ? (int) $execution['created_by'] : null,
            'created_at'            => $execution['created_at'],
            'started_at'            => $execution['started_at'],
            'finished_at'           => $execution['finished_at'],
        ];
    }

    public function claimExecution(int $id): ClaimOutcome
    {
        return $this->claim(self::EXEC_TABLE, $id);
    }

    public function restartExecutionAfterCrash(int $id): void
    {
        $this->restartAfterCrash(self::EXEC_TABLE, $id);
    }

    /**
     * 真正的执行：读取该次预览的候选行，按 {@see CHUNK_SIZE} 分块，每块
     * 提交后立即累加写回 `processed_count`/`skipped_count`。
     *
     * @return array{processed: int, skipped: int}
     */
    public function execute(int $id): array
    {
        $execution = $this->findRaw(self::EXEC_TABLE, $id);
        $type      = (string) $execution['type'];
        $taskId    = (int) $execution['task_id'];

        /** @var list<array<string, mixed>> $rows */
        $rows = Db::name(self::ROW_TABLE)->where('task_id', $taskId)->order('id', 'asc')->select()->toArray();

        $processed = 0;
        $skipped   = 0;
        foreach (array_chunk($rows, self::CHUNK_SIZE) as $chunk) {
            [$chunkProcessed, $chunkSkipped] = $type === self::TYPE_VERIFY
                ? $this->executeVerifyChunk($chunk)
                : $this->executeInsertChunk($chunk, $type === self::TYPE_INIT);

            $processed += $chunkProcessed;
            $skipped   += $chunkSkipped;

            Db::name(self::EXEC_TABLE)->where('id', $id)->update([
                'processed_count' => $processed,
                'skipped_count'   => $skipped,
                'updated_at'      => date('Y-m-d H:i:s'),
            ]);
        }

        return ['processed' => $processed, 'skipped' => $skipped];
    }

    /**
     * `verify` 执行：对每一行再确认一次仍失效才删除对应台账行——预览到
     * 执行之间对象被补回的（存储上又出现了同名对象），安全跳过不删除。
     *
     * @param list<array<string, mixed>> $chunk
     *
     * @return array{0: int, 1: int}
     */
    private function executeVerifyChunk(array $chunk): array
    {
        $processed = 0;
        $skipped   = 0;

        foreach ($chunk as $row) {
            if ($this->storage->exists((string) $row['disk'], (string) $row['path'])) {
                // 预览之后对象又出现了（被补回/存储侧恢复），不再是失效
                // 台账行，安全跳过，不删除。
                ++$skipped;

                continue;
            }

            $affected = Db::name('annex')->where('id', (int) $row['annex_id'])->delete();
            if ($affected > 0) {
                ++$processed;
            } else {
                ++$skipped;
            }
        }

        return [$processed, $skipped];
    }

    /**
     * `init`/`scan` 共用的执行逻辑：确认对象确实存在于存储、台账里确实
     * 还没有同 `disk+path` 的行后才补登；`hash` 留 `NULL`——同迁移文件
     * 注释「v10 历史数据没有 hash，允许为 NULL 不参与去重」的既有先例，
     * 本工具补登的对象同样没有下载内容重新计算哈希，属于同一类历史/
     * 外部来源数据。
     *
     * `$fromContent`（init 工具）补登的行写 `mid=LegacyUpload(37)`、`rid=0`：这些文件被内容行引用，台账无法逐条反查引用方，
     * 写 NULL 的话 `annex:prune` 过期后会把仍在用的文件删掉。scan 工具只知道对象存在，仍写 NULL。
     *
     * @param list<array<string, mixed>> $chunk
     *
     * @return array{0: int, 1: int}
     */
    private function executeInsertChunk(array $chunk, bool $fromContent): array
    {
        $processed = 0;
        $skipped   = 0;

        foreach ($chunk as $row) {
            $disk = (string) $row['disk'];
            $path = (string) $row['path'];

            if (Db::name('annex')->where('disk', $disk)->where('path', $path)->count() > 0) {
                ++$skipped;

                continue;
            }

            $size = $this->storage->size($disk, $path);
            if ($size === null) {
                // 预览之后对象已被删除，安全跳过。
                ++$skipped;

                continue;
            }

            $ext  = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            $mime = '';
            try {
                $mime = (string) Filesystem::disk($disk)->mimeType($path);
            } catch (Throwable) {
                // 取不到 MIME 不影响补登，留空即可，不阻塞整个执行。
            }

            Db::name('annex')->insert([
                'disk'          => $disk,
                'path'          => $path,
                'size'          => $size,
                'mime'          => $mime,
                'ext'           => $ext,
                'original_name' => '',
                'hash'          => null,
                'mid'           => $fromContent ? AnnexMid::LegacyUpload->value : null,
                'rid'           => $fromContent ? 0 : null,
                'created_at'    => date('Y-m-d H:i:s'),
            ]);
            ++$processed;
        }

        return [$processed, $skipped];
    }

    /**
     * @param array{processed: int, skipped: int} $result
     */
    public function markExecutionDone(int $id, array $result): void
    {
        Db::name(self::EXEC_TABLE)->where('id', $id)->where('status', self::STATUS_RUNNING)->update([
            'status'          => self::STATUS_DONE,
            'processed_count' => $result['processed'],
            'skipped_count'   => $result['skipped'],
            'finished_at'     => date('Y-m-d H:i:s'),
            'updated_at'      => date('Y-m-d H:i:s'),
        ]);
    }

    public function markExecutionFailed(int $id, string $message): void
    {
        $this->markFailed(self::EXEC_TABLE, $id, $message);
    }

    // ==================== 共用小工具 ====================

    /**
     * 按 `type` 分派预览任务投递，每个分支都是字面量类名 + 字面量队列名
     * 的 `Queue::push()` 调用——`tests/Unit/Queue/QueueRegistryScanTest.php`
     * 的静态扫描器按 token 解析队列名，只认字面量字符串/同文件
     * `self::CONST` 引用，不解析 `'annex.' . $type` 这类运行时拼接表达式
     * （生产目录内的动态队列名不在白名单内，直接判失败，逼人工确认，见
     * 该测试类文档）。三个分支各自单独一次 `Queue::push()` 调用，不是
     * DRY 得不够，是刻意满足静态扫描要求。
     */
    private function pushPreviewJob(string $type, int $taskId): void
    {
        match ($type) {
            self::TYPE_VERIFY => Queue::push(VerifyJob::class, ['phase' => 'preview', 'task_id' => $taskId], 'annex.verify'),
            self::TYPE_INIT   => Queue::push(InitJob::class, ['phase' => 'preview', 'task_id' => $taskId], 'annex.init'),
            self::TYPE_SCAN   => Queue::push(ScanJob::class, ['phase' => 'preview', 'task_id' => $taskId], 'annex.scan'),
            default           => throw new InvalidArgumentException("未知的附件台账工具类型：{$type}"),
        };
    }

    /** 执行任务投递，写法与 {@see pushPreviewJob()} 同理，同样的静态扫描约束。 */
    private function pushExecuteJob(string $type, int $executionId): void
    {
        match ($type) {
            self::TYPE_VERIFY => Queue::push(VerifyJob::class, ['phase' => 'execute', 'execution_id' => $executionId], 'annex.verify'),
            self::TYPE_INIT   => Queue::push(InitJob::class, ['phase' => 'execute', 'execution_id' => $executionId], 'annex.init'),
            self::TYPE_SCAN   => Queue::push(ScanJob::class, ['phase' => 'execute', 'execution_id' => $executionId], 'annex.scan'),
            default           => throw new InvalidArgumentException("未知的附件台账工具类型：{$type}"),
        };
    }

    /**
     * 触发前的最小存储连通性探测：列举至多 1 个对象，失败即视为存储
     * 不可达，收窄成 422（计划文档 §2「存储不可达时...不报 5xx」）。
     */
    private function pingStorage(): void
    {
        try {
            $this->storage->list((string) Config::get('filesystem.default'), '', null, 1);
        } catch (AnnexStorageUnreachableException) {
            throw new ApiException(ErrorCode::IntegrityStorageUnreachable);
        }
    }

    private function assertNoneRunning(): void
    {
        $runningTask = Db::name(self::TASK_TABLE)->whereIn('status', [self::STATUS_QUEUED, self::STATUS_RUNNING])->count();
        $runningExec = Db::name(self::EXEC_TABLE)->whereIn('status', [self::STATUS_QUEUED, self::STATUS_RUNNING])->count();
        if ($runningTask > 0 || $runningExec > 0) {
            throw new ApiException(ErrorCode::AnnexToolAlreadyRunning);
        }
    }

    private function claim(string $table, int $id): ClaimOutcome
    {
        $now = date('Y-m-d H:i:s');

        $update = ['status' => self::STATUS_RUNNING, 'started_at' => $now];
        if ($table === self::EXEC_TABLE) {
            $update['updated_at'] = $now;
        }

        $affected = Db::name($table)->where('id', $id)->where('status', self::STATUS_QUEUED)->update($update);
        if ($affected > 0) {
            return ClaimOutcome::ClaimedFresh;
        }

        $row = Db::name($table)->where('id', $id)->find();
        if ($row === null || (int) $row['status'] !== self::STATUS_RUNNING) {
            return ClaimOutcome::AlreadyFinished;
        }

        return ClaimOutcome::RecoveredFromCrash;
    }

    private function restartAfterCrash(string $table, int $id): void
    {
        Db::name($table)->where('id', $id)->where('status', self::STATUS_RUNNING)->update(['started_at' => date('Y-m-d H:i:s')]);
    }

    private function markFailed(string $table, int $id, string $message): void
    {
        $update = [
            'error_message' => $message,
            'status'        => self::STATUS_FAILED,
            'finished_at'   => date('Y-m-d H:i:s'),
        ];
        if ($table === self::EXEC_TABLE) {
            $update['updated_at'] = date('Y-m-d H:i:s');
        }

        Db::name($table)->where('id', $id)->whereIn('status', [self::STATUS_QUEUED, self::STATUS_RUNNING])->update($update);
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private static function computeFingerprint(array $rows): string
    {
        $buffer = '';
        foreach ($rows as $row) {
            $buffer .= $row['id'] . ':' . ($row['annex_id'] ?? '') . ':' . $row['disk'] . ':' . $row['path'] . ';';
        }

        return hash('sha256', $buffer);
    }

    private static function statusLabel(int $status): string
    {
        return match ($status) {
            self::STATUS_QUEUED  => 'queued',
            self::STATUS_RUNNING => 'running',
            self::STATUS_DONE    => 'done',
            self::STATUS_FAILED  => 'failed',
            default              => 'unknown',
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function findRaw(string $table, int $id): array
    {
        $row = Db::name($table)->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $row;
    }
}
