<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use think\facade\Db;

/**
 * `GET /admin/access-logs` 只读分页查询（阶段 17「监控与安全」计划任务包
 * 17E）。`access_log` 是抽样后的 PV 级访问记录，写入路径见
 * `app\common\middleware\AccessLogSampler`/`app\common\buffer\flusher\
 * AccessLogFlusher`，本类只负责只读查询，不提供任何写接口——与
 * `app\common\service\mail\MailService::adminListLogs()` 同一分工：
 * 跨字段规则（`from`/`to` 必须成对出现、区间不超过上限）放 Service，
 * 单字段形状校验放 `app\common\validate\AccessLogAdminListValidate`。
 *
 * **时间跨度上限取 7 天**（比 `MailLogAdminListValidate`/`ShareLogAdminListValidate`
 * 等既有日志列表的 90 天上限更紧）：`access_log` 是抽样后仍然逐条追加的
 * PV 级日志，同样的自然时间窗口下行数级别比邮件/分享日志高得多，更长的
 * 查询窗口对 `idx_created_at`/`idx_is_admin_created_at`/
 * `idx_status_code_created_at` 三个索引的扫描代价也更高。
 */
final class AccessLogService
{
    public const MAX_RANGE_SECONDS = 7 * 86400;

    /**
     * @param array<string, mixed> $query 已经过 `AccessLogAdminListValidate` 的查询参数
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     *
     * @throws ApiException validation_failed（`from`/`to` 未成对出现，或区间超过 {@see self::MAX_RANGE_SECONDS}）
     */
    public function adminList(array $query): array
    {
        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        /** @var \think\db\Query $builder */
        $builder = Db::name('access_log');

        if (array_key_exists('method', $query) && (string) $query['method'] !== '') {
            $builder->where('method', (string) $query['method']);
        }
        if (array_key_exists('status_code', $query)) {
            $builder->where('status_code', (int) $query['status_code']);
        }
        if (array_key_exists('is_admin', $query)) {
            $builder->where('is_admin', (int) $query['is_admin']);
        }

        $hasFrom = array_key_exists('from', $query) && (string) $query['from'] !== '';
        $hasTo   = array_key_exists('to', $query)   && (string) $query['to']   !== '';

        if ($hasFrom xor $hasTo) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if ($hasFrom && $hasTo) {
            $fromTs = strtotime((string) $query['from']);
            $toTs   = strtotime((string) $query['to']);
            if ($fromTs === false || $toTs === false || $toTs < $fromTs || ($toTs - $fromTs) > self::MAX_RANGE_SECONDS) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            $builder->whereBetween('created_at', [(string) $query['from'], (string) $query['to']]);
        }

        $total = (clone $builder)->count();
        $rows  = $builder->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        return [
            'items'    => array_map(self::formatRow(...), $rows),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function formatRow(array $row): array
    {
        return [
            'id'          => (int) $row['id'],
            'method'      => (string) $row['method'],
            'path'        => (string) $row['path'],
            'status_code' => (int) $row['status_code'],
            'ip'          => (string) $row['ip'],
            'is_admin'    => (bool) $row['is_admin'],
            'created_at'  => (string) $row['created_at'],
        ];
    }
}
