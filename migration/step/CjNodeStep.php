<?php

declare(strict_types=1);

namespace migration\step;

use app\common\service\cj\CjNodeV10Mapper;
use migration\Report;
use migration\ReportCode;
use migration\support\Convert;

/**
 * `mac_cj_node` → `cj_node`。保留 `nodeid`（v10 定时任务 `cj_run` 的 `node_id` 原值直接沿用）。
 *
 * 列名、`customize_config`、`program_config` 的映射见 {@see CjNodeV10Mapper}（与后台导入 v10 规则文件共用，）；丢弃项记 warn。
 */
final class CjNodeStep extends IdKeyedCopyStep
{
    public function name(): string
    {
        return 'cj_node';
    }

    protected function sourceTable(): string
    {
        return 'cj_node';
    }

    protected function sourceIdColumn(): string
    {
        return 'nodeid';
    }

    protected function targetTable(): string
    {
        return 'cj_node';
    }

    protected function transform(array $row, Report $report): array
    {
        $id     = (int) $row['nodeid'];
        $mapped = CjNodeV10Mapper::map($row);
        if ($mapped['dropped'] !== []) {
            $report->warn($this->name(), ReportCode::CJ_NODE_CONFIG_DROPPED, 'mac_cj_node', $id, 'v11 无法表达的配置项已丢弃：' . implode('；', $mapped['dropped']));
        }
        $fields = $mapped['fields'];

        return ['id' => $id] + array_merge($fields, [
            'customize_config' => (string) json_encode($fields['customize_config'], JSON_UNESCAPED_UNICODE),
            'program_config'   => (string) json_encode(['map' => (object) $fields['program_config']['map'], 'convert' => (object) $fields['program_config']['convert']], JSON_UNESCAPED_UNICODE),
            'last_run_at'      => Convert::unixToDatetime((int) $row['lastdate']),
        ]);
    }

    private const INT_COLUMNS = ['id', 'mid', 'source_type', 'pagesize_start', 'pagesize_end', 'par_num', 'content_page_rule', 'content_page', 'down_attachment', 'watermark', 'coll_order'];

    private const STRING_COLUMNS = [
        'name', 'source_charset', 'url_page', 'page_base', 'url_contain', 'url_except', 'url_start', 'url_end',
        'title_rule', 'title_html_rule', 'type_rule', 'type_html_rule', 'content_rule', 'content_html_rule',
        'content_page_start', 'content_page_end', 'content_nextpage',
    ];

    protected function normalize(array $row): array
    {
        $out = [];
        foreach (self::INT_COLUMNS as $key) {
            $out[$key] = (int) $row[$key];
        }
        foreach (self::STRING_COLUMNS as $key) {
            $out[$key] = (string) $row[$key];
        }
        $out['customize_config'] = self::normalizeJson($row['customize_config']);
        $out['program_config']   = self::normalizeJson($row['program_config']);
        $out['last_run_at']      = $row['last_run_at'] === null ? null : (string) $row['last_run_at'];

        return $out;
    }
}
