<?php

declare(strict_types=1);

namespace app\common\validate;

use think\Validate;

/**
 * `GET /admin/metrics/timeseries` 查询参数形状校验（阶段 17「监控与
 * 安全」计划任务包 17B）。`metric` 枚举白名单**必须与**
 * `app\common\service\metric\MetricsService::KNOWN_METRICS` 保持一致
 * （`tests/Unit/Metric/MetricsServiceTest.php` 有一条专门用例守着两者
 * 不漂移，见该测试文件）。`granularity` 枚举 `minute`/`hour`/`day`，`merge_tags`
 * 取 `0`/`1`，跨度上限见
 * `app\common\service\metric\MetricQueryService`（拒绝式 422）。未知
 * 查询键由控制器拦截 422。
 */
final class AdminMetricTimeseriesValidate extends Validate
{
    /** @var array<string, string> */
    protected $rule = [
        'metric'      => 'require|in:http_request,http_error,collect_run_success,collect_run_failure,ai_call,ai_call_failure,queue_job_duration,http_rate_limited,http_slow,plugin_hook_duration,custom_schedule.task_failed,host_cpu_percent,host_mem_percent,host_disk_percent,mysql_threads_running,mysql_qps,valkey_used_memory_percent',
        'granularity' => 'require|in:minute,hour,day',
        'from'        => 'require|date',
        'to'          => 'require|date',
        'tag'         => 'max:191',
        'merge_tags'  => 'in:0,1',
    ];

    /** @var array<string, string> */
    protected $message = [
        'metric.require'      => 'metric 必填',
        'metric.in'           => 'metric 不在已知指标白名单内',
        'granularity.require' => 'granularity 必填',
        'granularity.in'      => 'granularity 只能是 minute、hour 或 day',
        'from.require'        => 'from 必填',
        'from.date'           => 'from 必须是合法日期（Y-m-d）',
        'to.require'          => 'to 必填',
        'to.date'             => 'to 必须是合法日期（Y-m-d）',
        'tag.max'             => 'tag 最长 191 字符',
        'merge_tags.in'       => 'merge_tags 只能是 0 或 1',
    ];
}
