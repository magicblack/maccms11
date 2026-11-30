<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use think\facade\Db;

/**
 * `GET /admin/stat-pv`：后台 PV 埋点明细只读分页列表。
 * 这是相对 `app\common\service\analytics\AnalyticsQueryService`「只读
 * 聚合表、不扫明细」的**明确只读例外**——唯一一个直接扫 `stat_pv` 原始
 * 明细表的后台查询，因此**强制带时间窗**（都缺省时默认「今日」= 站点
 * 时区日界，跨度上限 31 天，越界拒绝式 422），任何不带时间窗的查询都会
 * 被拒绝，绝不全表扫描。业务逻辑全部在本类；Controller 只做「校验形状 →
 * 调 Service → 出参」。
 */
final class StatPvAdminService
{
    /** `from`/`to` 跨度上限（天），同 `admin-analytics` 的拒绝式口径。 */
    public const MAX_RANGE_DAYS = 31;

    /** `GET /admin/stat-pv` 允许的查询键。 */
    private const ALLOWED_LIST_QUERY_KEYS = ['from', 'to', 'user_id', 'visitor_id', 'route', 'page', 'per_page'];

    /**
     * @param array<string, mixed> $query 已经过 `AdminStatPvListValidate` 校验
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     *
     * @throws ApiException validation_failed（`from`/`to` 未成对出现、区间非法或超过 31 天、未知查询键）
     */
    public function adminList(array $query): array
    {
        self::assertNoUnknownKeys($query);

        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        /** @var \think\db\Query $builder */
        $builder = Db::name('stat_pv');

        if (array_key_exists('user_id', $query)) {
            $builder->where('user_id', (int) $query['user_id']);
        }
        if (array_key_exists('visitor_id', $query) && (string) $query['visitor_id'] !== '') {
            $builder->where('visitor_id', (string) $query['visitor_id']);
        }
        if (array_key_exists('route', $query) && (string) $query['route'] !== '') {
            $builder->where('route', (string) $query['route']);
        }

        [$fromDay, $toDay] = self::resolveWindow($query);
        $builder->where('created_at', '>=', $fromDay . ' 00:00:00')
            ->where('created_at', '<=', $toDay . ' 23:59:59');

        $total = (clone $builder)->count();
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $builder->field(['id', 'route', 'content_ref', 'created_at', 'visitor_id', 'user_id', 'stay_ms', 'prev_path', 'referer_host'])
            ->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        return [
            'items'    => array_map(self::format(...), $rows),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * 解析时间窗：`from`/`to` 必须成对出现；都缺省时默认「今日」（站点
     * 时区日界）。跨度超过 {@see self::MAX_RANGE_DAYS} 天、`to < from`、
     * 或日期非法，一律拒绝式 422——不放行后截断，绝不让无界窗口落到
     * `stat_pv` 上扫全表。
     *
     * @param array<string, mixed> $query
     *
     * @return array{0: string, 1: string} [fromDay, toDay]（均为 Y-m-d）
     *
     * @throws ApiException validation_failed
     */
    private static function resolveWindow(array $query): array
    {
        $hasFrom = array_key_exists('from', $query) && (string) $query['from'] !== '';
        $hasTo   = array_key_exists('to', $query)   && (string) $query['to']   !== '';

        if ($hasFrom xor $hasTo) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (!$hasFrom && !$hasTo) {
            // 默认「今日」：站点进程时区（config/app.php 的 default_timezone）下的日界。
            $today = date('Y-m-d');

            return [$today, $today];
        }

        $fromTs = strtotime((string) $query['from']);
        $toTs   = strtotime((string) $query['to']);
        if ($fromTs === false || $toTs === false || $toTs < $fromTs || ($toTs - $fromTs) > self::MAX_RANGE_DAYS * 86400) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return [(string) $query['from'], (string) $query['to']];
    }

    /**
     * @param array<string, mixed> $row `stat_pv` 原始行
     *
     * @return array<string, mixed> 契约列（见 openapi `StatPvAdmin`）
     */
    private static function format(array $row): array
    {
        return [
            'id'           => (int) $row['id'],
            'route'        => (string) $row['route'],
            'content_ref'  => (string) $row['content_ref'],
            'created_at'   => $row['created_at'] !== null ? (string) $row['created_at'] : null,
            'visitor_id'   => (string) $row['visitor_id'],
            'user_id'      => (int) $row['user_id'],
            'stay_ms'      => (int) $row['stay_ms'],
            'prev_path'    => (string) $row['prev_path'],
            'referer_host' => (string) $row['referer_host'],
        ];
    }

    /**
     * @param array<string, mixed> $query
     *
     * @throws ApiException validation_failed
     */
    private static function assertNoUnknownKeys(array $query): void
    {
        foreach (array_keys($query) as $key) {
            if (!in_array($key, self::ALLOWED_LIST_QUERY_KEYS, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
    }
}
