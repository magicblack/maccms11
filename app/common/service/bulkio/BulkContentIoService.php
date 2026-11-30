<?php

declare(strict_types=1);

namespace app\common\service\bulkio;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ArtListFilter;
use app\common\service\ArtService;
use app\common\service\legacyapi\LegacyContentRows;
use app\common\service\MangaListFilter;
use app\common\service\MangaService;
use app\common\service\VodListFilter;
use app\common\service\VodService;
use app\common\util\BulkTableIo;
use RuntimeException;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * 影片 / 文章 / 漫画的批量导出与导入。
 *
 * **导出**：与各自列表同一套筛选（`VodListFilter` 等），按 id 倒序取前 `max` 行（1~10000，默认 5000，越界夹到边界，v10 同），列 = v10 全部列名，
 * 取值走 `LegacyContentRows`（不另写第三份 v10 列映射），所以 v10 旧导出文件与本导出的列一致、可互相导入。CSV 带 UTF-8 BOM、分块写入、
 * 做公式注入转义；XLSX 一律按字符串写入。`format` 只能是 `csv`（默认）/ `xlsx`，其它值 422（v10 静默回落 csv，改为显式拒绝，类别：输入收紧）。
 *
 * **导入**：`csv / txt / xlsx`，≤ 20 MB，扩展名与文件头双重判定；最多处理 2000 行，超出部分**明确报告**「已忽略 N 行」（v10 静默 break）。
 * 只接受 v11 内容 Service 允许写入的列（{@see BulkImportRowMapper::importableColumns()}），其余列忽略并在响应里列出；每行必须有名称与非空 `type_id`（v10 同）。
 * 带 id 且记录存在（且不在回收站）→ `update()`；缺省 / ≤ 0 → `create()`（新 id 由 v11 分配，**不采用文件里的 id**）；带 id 但记录不存在 → 该行失败
 * （偏离 v10：它 `update` 影响 0 行仍记成功，数据静默丢失）。写入一律经内容 Service，每行独立（Service 自带事务），一行失败不影响其它行。
 * 响应 `{imported, updated, created, failed, ignored_rows, ignored_columns, errors[≤15]}`，全部失败也是 200 + 该结构。
 */
final class BulkContentIoService
{
    public const MAX_EXPORT_ROWS = 10000;

    public const DEFAULT_EXPORT_ROWS = 5000;

    public const MAX_ERRORS = 15;

    private const EXPORT_CHUNK = 500;

    private const KINDS = ['vod', 'art', 'manga'];

    public function __construct(private readonly LegacyContentRows $legacyRows)
    {
    }

    // ---------------------------------------------------------------------
    // 导出
    // ---------------------------------------------------------------------

    /**
     * @param array<string, mixed> $query GET 查询参数（筛选键 + `max` + `format`）
     *
     * @return array{content: string, mime: string, filename: string, rows: int}
     *
     * @throws ApiException validation_failed（未知键、`format` 非法、`max` 不是整数）
     */
    public function export(string $kind, array $query): array
    {
        $this->assertKind($kind);

        $format = 'csv';
        if (array_key_exists('format', $query)) {
            if (!is_string($query['format']) || !in_array($query['format'], ['csv', 'xlsx'], true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $format = $query['format'];
        }
        if ($format === 'xlsx' && !class_exists(\ZipArchive::class)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $max = self::parseMax($query['max'] ?? null);

        unset($query['format'], $query['max']);
        $filter = match ($kind) {
            'vod'   => VodListFilter::fromArray($query),
            'art'   => ArtListFilter::fromArray($query),
            default => MangaListFilter::fromArray($query),
        };

        $columns = array_values(LegacyContentRows::allColumns($kind));
        $written = 0;

        if ($format === 'csv') {
            $out = fopen('php://temp', 'w+b');
            if ($out === false) {
                throw new RuntimeException('无法创建导出缓冲');
            }
            BulkTableIo::csvBegin($out, $columns);
            $written = $this->eachChunk($kind, $filter, $max, static function (array $values) use ($out): void {
                BulkTableIo::csvPut($out, $values);
            });
            rewind($out);
            $content = (string) stream_get_contents($out);
            fclose($out);
        } else {
            $handle = BulkTableIo::xlsxBegin($columns);
            try {
                $written = $this->eachChunk($kind, $filter, $max, static function (array $values) use (&$handle): void {
                    BulkTableIo::xlsxPut($handle, $values);
                });
                $content = BulkTableIo::xlsxFinish($handle);
            } catch (Throwable $e) {
                BulkTableIo::xlsxAbort($handle);

                throw $e;
            }
        }

        return [
            'content'  => $content,
            'mime'     => $format === 'csv' ? 'text/csv; charset=utf-8' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'filename' => $kind . '_export_' . date('Ymd_His') . '.' . $format,
            'rows'     => $written,
        ];
    }

    /**
     * `max` 查询参数：缺省 5000；整数（可带符号）越界按 v10 夹到 [1, 10000]；其它写法 422。
     *
     * @throws ApiException validation_failed
     */
    public static function parseMax(mixed $raw): int
    {
        if ($raw === null) {
            return self::DEFAULT_EXPORT_ROWS;
        }
        if (!is_string($raw) && !is_int($raw)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $text = trim((string) $raw);
        if (preg_match('/^-?\d{1,18}$/', $text) !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return min(self::MAX_EXPORT_ROWS, max(1, (int) $text));
    }

    /**
     * @param callable(array<int, mixed>): void $put
     */
    private function eachChunk(string $kind, VodListFilter|ArtListFilter|MangaListFilter $filter, int $max, callable $put): int
    {
        $service = $this->contentService($kind);
        $before  = null;
        $written = 0;

        while ($written < $max) {
            $rows = $service->exportRows($filter, $before, min(self::EXPORT_CHUNK, $max - $written));
            if ($rows === []) {
                break;
            }

            foreach ($this->legacyRows->rows($kind, $rows, ['*'], false) as $item) {
                $put(array_values($item));
            }

            $before = (int) $rows[array_key_last($rows)]['id'];
            $written += count($rows);
        }

        return $written;
    }

    // ---------------------------------------------------------------------
    // 导入
    // ---------------------------------------------------------------------

    /**
     * @return array{imported: int, updated: int, created: int, failed: int, ignored_rows: int, ignored_columns: list<string>, errors: list<array{row: int, code: string, message: string}>}
     *
     * @throws ApiException upload_too_large / validation_failed
     */
    public function importFile(string $kind, string $path, string $originalName, int $size): array
    {
        $this->assertKind($kind);

        if ($size > BulkTableIo::MAX_FILE_SIZE) {
            throw new ApiException(ErrorCode::UploadTooLarge);
        }

        $format = self::detectFormat($path, $originalName);

        try {
            $parsed = $format === 'xlsx' ? BulkTableIo::readXlsx($path) : BulkTableIo::readCsv($path);
        } catch (RuntimeException $e) {
            // ：文件日志只保留 warning 及以上，解析失败必须留痕，
            // 否则升级级别后这条唯一的失败记录会消失。
            Log::warning('批量导入文件解析失败：' . $e->getMessage());

            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $idColumn   = BulkImportRowMapper::idColumn($kind);
        $nameColumn = BulkImportRowMapper::nameColumn($kind);
        $importable = BulkImportRowMapper::importableColumns($kind);
        $known      = array_flip(array_merge($importable, [$idColumn]));

        $ignoredColumns = [];
        $columnIndex    = [];
        foreach ($parsed['header'] as $index => $name) {
            if ($name === '') {
                continue;
            }
            if (isset($known[$name])) {
                $columnIndex[$name] = $index;
            } elseif (!in_array($name, $ignoredColumns, true)) {
                $ignoredColumns[] = $name;
            }
        }

        $service = $this->contentService($kind);
        $created = 0;
        $updated = 0;
        $failed  = 0;
        $errors  = [];

        foreach ($parsed['rows'] as [$rowNo, $cells]) {
            try {
                $outcome = $this->importRow($kind, $service, $columnIndex, $cells, $idColumn, $nameColumn);
                $outcome === 'created' ? ++$created : ++$updated;
            } catch (BulkRowException $e) {
                ++$failed;
                self::pushError($errors, $rowNo, $e->errorCode, $e->getMessage());
            } catch (ApiException $e) {
                ++$failed;
                self::pushError($errors, $rowNo, $e->code()->value, $e->overrideMessage() ?? $e->code()->value);
            } catch (Throwable $e) {
                ++$failed;
                Log::error(sprintf('批量导入第 %d 行未预期的失败：%s', $rowNo, $e->getMessage()));
                self::pushError($errors, $rowNo, 'internal_error', '服务器内部错误，详见日志');
            }
        }

        return [
            'imported'        => $created + $updated,
            'updated'         => $updated,
            'created'         => $created,
            'failed'          => $failed,
            'ignored_rows'    => $parsed['ignored_rows'],
            'ignored_columns' => $ignoredColumns,
            'errors'          => $errors,
        ];
    }

    /**
     * @param array<string, int>   $columnIndex 可导入列 / id 列 → 单元格下标
     * @param array<int, string>   $cells
     *
     * @return 'created'|'updated'
     *
     * @throws BulkRowException
     * @throws ApiException
     */
    private function importRow(string $kind, VodService|ArtService|MangaService $service, array $columnIndex, array $cells, string $idColumn, string $nameColumn): string
    {
        $row = [];
        foreach ($columnIndex as $column => $index) {
            $row[$column] = (string) ($cells[$index] ?? '');
        }

        $name   = trim($row[$nameColumn] ?? '');
        $typeId = (int) trim($row['type_id'] ?? '');
        if ($name === '' || $typeId <= 0) {
            throw new BulkRowException('validation_failed', '缺少名称或分类 type_id');
        }

        $idText = trim($row[$idColumn] ?? '');
        $id     = ctype_digit($idText) && strlen($idText) <= 18 ? (int) $idText : 0;
        unset($row[$idColumn]);

        if ($id > 0) {
            $exists = Db::name($kind)->where('id', $id)->whereNull('recycled_at')->value('id');
            if ($exists === null) {
                throw new BulkRowException('not_found', '记录 id=' . $id . ' 不存在或已在回收站，未更新');
            }

            $payload = BulkImportRowMapper::toPayload($kind, $row, $service->detail($id));
            $service->update($id, $payload);

            return 'updated';
        }

        $service->create(BulkImportRowMapper::toPayload($kind, $row, null));

        return 'created';
    }

    /**
     * @param list<array{row: int, code: string, message: string}> $errors
     */
    private static function pushError(array &$errors, int $row, string $code, string $message): void
    {
        if (count($errors) < self::MAX_ERRORS) {
            $errors[] = ['row' => $row, 'code' => $code, 'message' => $message];
        }
    }

    /**
     * 格式判定：扩展名必须是 csv / txt / xlsx；csv / txt 还要看文件头——不能是 zip、前 4 KB 不含 NUL（排除伪装成 csv 的二进制）。xlsx 的内容校验交给读取（打开失败即 422）。
     *
     * @return 'csv'|'xlsx'
     *
     * @throws ApiException validation_failed
     */
    public static function detectFormat(string $path, string $originalName): string
    {
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (!in_array($ext, ['csv', 'txt', 'xlsx'], true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $head = (string) fread($handle, 4096);
        fclose($handle);

        if ($ext === 'xlsx') {
            // 不在这里查 zip 魔数：不是 zip 的 xlsx 在 `BulkTableIo::readXlsx()` 打开时同样抛异常、同样 422，重复判断没有可观察差别。
            return 'xlsx';
        }

        if (str_starts_with($head, "PK\x03\x04") || str_contains($head, "\0")) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return 'csv';
    }

    private function contentService(string $kind): VodService|ArtService|MangaService
    {
        return match ($kind) {
            'vod'   => app(VodService::class),
            'art'   => app(ArtService::class),
            default => app(MangaService::class),
        };
    }

    private function assertKind(string $kind): void
    {
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('未知内容类型：' . $kind);
        }
    }
}
