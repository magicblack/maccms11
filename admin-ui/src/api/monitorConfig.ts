/**
 * 监控设置 API —— v11 `admin-config` 的 `monitor` scope 与心跳（阶段 18S + ）。
 *
 * - `GET/PUT /admin/config/monitor`：`metric_retain_days`、监控总开关与请求指标四键+ 六个 `user_access_*` 键
 * - 访问风控页（`system/configuseraccess`）走 `@/api/userAccessConfig`，本模块给监控页用
 * - `GET /admin/monitor/heartbeat`
 * - `GET /admin/monitor/capabilities`
 * - `GET /admin/metrics/series`、`GET /admin/monitor/live`、`GET /admin/monitor/cron-status`、
 *   `POST /admin/monitor/cron-token/reset`
 */
import type { MonitorConfig } from '@/api/generated/models/monitorConfig'
import type { MonitorConfigUpdate } from '@/api/generated/models/monitorConfigUpdate'
import type { MonitorHeartbeat } from '@/api/generated/models/monitorHeartbeat'
import type { V11Data } from '@/api/generated/helpers'
import {
  fetchAdminConfigScope,
  saveAdminConfigScope,
} from '@/api/adminScopedConfig'
import {
  adminMonitorCapabilities,
  adminMonitorCronStatus,
  adminMonitorCronTokenReset,
  adminMonitorHeartbeat,
  adminMonitorLive,
} from '@/api/generated/endpoints/admin-monitor'
import type { MonitorCapabilities } from '@/api/generated/models/monitorCapabilities'
import { adminMetricSeries, adminMetricSnapshot, adminMetricTimeseries } from '@/api/generated/endpoints/admin-metrics'
import type { AdminMetricSeriesRange } from '@/api/generated/models/adminMetricSeriesRange'
import type { MetricSeries } from '@/api/generated/models/metricSeries'
import type { MonitorLive } from '@/api/generated/models/monitorLive'
import type { MonitorCronStatus } from '@/api/generated/models/monitorCronStatus'
import type { MonitorCronTokenReset } from '@/api/generated/models/monitorCronTokenReset'
import type { MetricSnapshot } from '@/api/generated/models/metricSnapshot'
import type { AdminMetricTimeseriesParams } from '@/api/generated/models/adminMetricTimeseriesParams'
import type { MetricTimeseriesItem } from '@/api/generated/models/metricTimeseriesItem'

export type V11MonitorConfig = MonitorConfig
export type { AdminMetricSeriesRange, MetricSeries, MonitorLive, MonitorCronStatus, MonitorCronTokenReset }
export type { MonitorHeartbeat }

/** 契约硬上限（`metric_retain_days`），页面侧用同一份常量做提交前自检 */
export const MONITOR_RETAIN_DAYS_MIN = 1
export const MONITOR_RETAIN_DAYS_MAX = 3650
/** #605：采样率、慢请求阈值、分钟指标保留天数的契约范围（= v10 后台钳制） */
export const MONITOR_SAMPLE_RATE_MIN = 1
export const MONITOR_SAMPLE_RATE_MAX = 100
export const MONITOR_SLOW_MS_MIN = 50
export const MONITOR_SLOW_MS_MAX = 60000
export const MONITOR_RETAIN_MIN_DAYS_MIN = 1
export const MONITOR_RETAIN_MIN_DAYS_MAX = 14

export function fetchMonitorConfig() {
  return fetchAdminConfigScope<MonitorConfig>('monitor')
}

/** 局部更新：监控页通常只提交 `metric_retain_days` */
export function saveMonitorConfig(patch: MonitorConfigUpdate) {
  return saveAdminConfigScope<MonitorConfig>('monitor', patch)
}

export async function fetchMonitorHeartbeat(): Promise<MonitorHeartbeat> {
  const data = (await adminMonitorHeartbeat()) as unknown as V11Data<MonitorHeartbeat>
  return {
    last_heartbeat_at: data?.last_heartbeat_at ?? null,
    alive: data?.alive ?? null,
    // #745：两种来源（scheduler、外部 cron `api.php/monitor/cron`）分别展示
    scheduler_heartbeat_at: data?.scheduler_heartbeat_at ?? null,
    cron_heartbeat_at: data?.cron_heartbeat_at ?? null,
  }
}

/** 取不到的指标项与原因（键如 `php.fpm`、`sys.disk|/data`，原因是采集器给出的英文原文，同 v10）。读不到时为空表。 */
export async function fetchMonitorCapabilities(): Promise<MonitorCapabilities> {
  const data = (await adminMonitorCapabilities()) as unknown as V11Data<MonitorCapabilities>
  return { collected_at: data?.collected_at ?? null, skipped: (data?.skipped ?? {}) as Record<string, string> }
}

export type MetricGranularity = AdminMetricTimeseriesParams['granularity']

/**
 * `GET /admin/metrics/timeseries`（#605 起支持 `granularity=minute` 与 `merge_tags=1`）。「服务器性能」页用 `merge_tags=1`
 * 取全站合计，不把每条路由都拉回前端再加。
 */
export async function fetchMetricTimeseries(params: AdminMetricTimeseriesParams): Promise<MetricTimeseriesItem[]> {
  const data = (await adminMetricTimeseries(params)) as unknown as V11Data<{ items: MetricTimeseriesItem[] }>
  return data?.items ?? []
}

/** 服务器当前本地时间（`GET /admin/metrics/snapshot` 的 `generated_at`，`Y-m-d H:i:s`）：曲线时间轴以它为准，不用浏览器时钟。 */
export async function fetchMetricServerNow(): Promise<string> {
  const data = (await adminMetricSnapshot()) as unknown as V11Data<MetricSnapshot>
  return String(data?.generated_at ?? '')
}

/** v10 键的列式曲线（`data[0]` 时间轴 UNIX 秒，`data[i]` 为 `keys[i-1]`，缺点 null），区间照 v10 六档。 */
export async function fetchMetricSeries(keys: string[], range: AdminMetricSeriesRange): Promise<MetricSeries> {
  // 不能用 `V11Data<MetricSeries>`：MetricSeries 自己有 `data` 字段，会被当成信封解开。拦截器已把信封的 `data` 取出来了。
  return (await adminMetricSeries({ keys: keys.join(','), range })) as unknown as MetricSeries
}

/** 实时面板聚合（v10 `Monitor::live`，后端 5 秒共享缓存）。 */
export async function fetchMonitorLive(): Promise<MonitorLive> {
  return (await adminMonitorLive()) as unknown as V11Data<MonitorLive>
}

/** 外部 cron 地址（含令牌）与 v10 形状的心跳 `{last, age, alive}`（300 秒判活）。 */
export async function fetchMonitorCronStatus(): Promise<MonitorCronStatus> {
  return (await adminMonitorCronStatus()) as unknown as V11Data<MonitorCronStatus>
}

/** 重新生成 cron 令牌，返回新令牌与 cron 地址；旧令牌立即失效。 */
export async function resetMonitorCronToken(): Promise<MonitorCronTokenReset> {
  return (await adminMonitorCronTokenReset()) as unknown as V11Data<MonitorCronTokenReset>
}

/** v10 页面上展示与复制的 crontab 命令（`monitor/index.html:21`、`setting.html:10`）。 */
export function cronCommand(cronUrl: string): string {
  return `* * * * * curl -fsS -m 50 "${cronUrl}" >/dev/null 2>&1`
}
