/**
 * 告警规则与事件（v11 `admin-alert-rules` / `admin-alert-events` / `admin-alert-channels` 标签； 起字段照 v10
 * `mac_monitor_alert_rule` / `mac_monitor_alert_event`）。
 *
 * 要守住的几点：
 * 1. **渠道取自契约枚举**、一条规则可选多个（可以一个不选：事件照记、不外发，同 v10）；
 * 2. 数据源 `metric` 的指标分两类：v11 原生指标（只用 count/sum，耗时类必须 sum）与 v10 指标键（`sys.cpu.pct` 之类，
 *    用 avg/max/min/sum/last/p95）；`analytics` 规则只认七个运营指标，聚合恒为 last、持续恒为 0；
 * 3. 渠道「测试发送」是 HTTP 200 + `{ok, sent, failed, skipped}`——失败不是 HTTP 错误，页面按 `ok` 展示，不能走 catch 当接口失败。
 *
 * 本模块只放取值/枚举与数据获取，**不放展示文案**。
 */
import type { AlertRule } from '@/api/generated/models/alertRule'
import type { AlertEvent } from '@/api/generated/models/alertEvent'
import type { AlertRuleWriteRequest } from '@/api/generated/models/alertRuleWriteRequest'
import { AlertRuleChannelsItem } from '@/api/generated/models/alertRuleChannelsItem'
import type { V11Data } from '@/api/generated/helpers'
import {
  adminAlertChannelTest,
  adminAlertEventAcknowledge,
  adminAlertEventList,
  adminAlertRuleEnableRecommended,
  adminAlertRuleCreate,
  adminAlertRuleDelete,
  adminAlertRuleList,
  adminAlertRuleShow,
  adminAlertRuleUpdate,
  adminAlertRuleUpdateStatus,
} from '@/api/generated/endpoints/admin-alert'

export type { AlertRule, AlertEvent, AlertRuleWriteRequest }

export type AlertChannel = AlertRuleChannelsItem

/** v11 原生指标（下拉给出；`metric` 枚举与 `views.monitor.rule.metricOptions.*` 一一对应） */
export const ALERT_METRICS = [
  'http_request',
  'http_error',
  'collect_run_success',
  'collect_run_failure',
  'ai_call',
  'ai_call_failure',
  'http_rate_limited',
  'queue_job_duration',
] as const

/** 原生指标里耗时类的：只能按「耗时总和」统计（契约的双向绑定之一） */
export const ALERT_DURATION_METRICS = ['queue_job_duration'] as const

/** 原生指标另外还有一个不进下拉的（站长手填也认），用于判断「是不是原生指标」 */
const ALERT_NATIVE_METRICS: readonly string[] = [...ALERT_METRICS, 'custom_schedule.task_failed']

/** v10 指标键示例（输入框联想；v10 是自由填写，后端只校验字符集） */
export const ALERT_V10_METRIC_SAMPLES = [
  'sys.cpu.pct',
  'sys.mem.used_pct',
  'sys.disk.used_pct|/',
  'http.5xx',
  'http.4xx',
  'http.lat',
  'db.threads_connected',
  'db.slow_queries',
  'fpm.listen_queue',
  'sec.cc_max_hits',
  'sec.scan_hits',
  'sec.abnormal_ip_high',
] as const

/** 运营数据异常检测支持的指标（v10 `AnalyticsAnomaly`） */
export const ALERT_ANALYTICS_METRICS = [
  'analytics.pv',
  'analytics.uv',
  'analytics.session_cnt',
  'analytics.order_cnt',
  'analytics.order_amount',
  'analytics.bounce_rate',
  'analytics.recharge_amount',
] as const

/** 数据源 */
export const ALERT_SOURCES = ['metric', 'analytics'] as const

/** 原生指标的聚合：`count` 观测次数 / `sum` 耗时总和 */
export const ALERT_AGGREGATES = ['count', 'sum'] as const

/** v10 指标键的聚合（v10 `agg_list`） */
export const ALERT_V10_AGGREGATES = ['avg', 'max', 'min', 'sum', 'last', 'p95'] as const

/** 运营数据的检测方式（v10 `rule_info.html` 的顺序） */
export const ALERT_DETECT_MODES = ['zscore', 'zerodrop', 'yoy', 'mom'] as const

/** 严重度：1 提示 / 2 警告 / 3 严重 */
export const ALERT_SEVERITIES = [1, 2, 3] as const

export function isAlertNativeMetric(metric: string | undefined | null): boolean {
  return !!metric && ALERT_NATIVE_METRICS.includes(metric)
}

export function isAlertDurationMetric(metric: string | undefined | null): boolean {
  return !!metric && (ALERT_DURATION_METRICS as readonly string[]).includes(metric)
}

/** 指标可选的聚合：原生指标按耗时类与否二选一，其余用 v10 六种 */
export function alertAggregatesFor(metric: string | undefined | null): readonly string[] {
  if (isAlertNativeMetric(metric)) return isAlertDurationMetric(metric) ? ['sum'] : ['count']
  return ALERT_V10_AGGREGATES
}

/** 切换指标后的缺省聚合：原生指标 count/sum，v10 指标键沿用 v10 新建表单的 avg */
export function alertDefaultAggregate(metric: string | undefined | null): string {
  return alertAggregatesFor(metric).includes('avg') ? 'avg' : alertAggregatesFor(metric)[0]
}

/** 比较符 */
export const ALERT_COMPARATORS = ['gt', 'gte', 'lt', 'lte'] as const

/**
 * 渠道：取自契约生成的枚举（与后端 `AlertChannel` 同一来源），不手写。
 * 邮件收件人可留空（发给监控设置里的告警邮箱，再为空回退站点邮箱）；站内信收件会员与五个外部渠道的凭据都在监控设置里。
 */
export const ALERT_CHANNELS = Object.values(AlertRuleChannelsItem)

/** 凭据在监控设置页填写的五个外部渠道 */
export const ALERT_EXTERNAL_CHANNELS = ALERT_CHANNELS.filter((c) => c !== 'mail' && c !== 'notify')

/** 事件状态 */
export const ALERT_EVENT_STATUSES = ['triggered', 'acknowledged', 'recovered'] as const

/** 契约里的取值范围（前端提交前自检用；文案在视图侧） */
export const ALERT_LIMITS = {
  name: { maxLength: 100 },
  metric: { maxLength: 64 },
  tag: { maxLength: 191 },
  channel_target: { maxLength: 255 },
  detect_param: { maxLength: 500 },
  window_minutes: { min: 1, max: 1440 },
  threshold: { min: -99999999999999, max: 99999999999999 },
  minutes: { min: 0, max: 1440 },
} as const

export type AlertRulePage = {
  list: AlertRule[]
  total: number
  page: number
  limit: number
}

export type AlertEventPage = {
  list: AlertEvent[]
  total: number
  page: number
  limit: number
}

/** 渠道「测试发送」的结果：`ok=false` 时原因在 `failed`（`渠道: 原因`）/`skipped`（固定分类，不含凭据） */
export type AlertChannelTestResult = { ok: boolean; sent: string[]; failed: string[]; skipped: string[] }

/** 确认告警事件（契约：仅 triggered 可确认、幂等、不接受请求体键） */
export async function acknowledgeAlertEvent(id: number): Promise<void> {
  await adminAlertEventAcknowledge(id)
}

/** 一键启用推荐规则，返回本次启用的条数 */
export async function enableRecommendedAlertRules(): Promise<number> {
  const data = (await adminAlertRuleEnableRecommended({})) as unknown as V11Data<{ enabled?: number }>
  return Number(data.enabled) || 0
}

export async function fetchAlertRuleList(query: { page?: number; limit?: number } = {}): Promise<AlertRulePage> {
  const data = (await adminAlertRuleList({
    page: query.page ?? 1,
    per_page: query.limit ?? 20,
  })) as unknown as V11Data<{ items?: AlertRule[]; pagination?: { total?: number; page?: number; per_page?: number } }>
  return {
    list: data.items || [],
    total: data.pagination?.total ?? 0,
    page: data.pagination?.page ?? query.page ?? 1,
    limit: data.pagination?.per_page ?? query.limit ?? 20,
  }
}

export async function fetchAlertRule(id: number): Promise<AlertRule> {
  return (await adminAlertRuleShow(id)) as unknown as AlertRule
}

export async function createAlertRule(body: AlertRuleWriteRequest): Promise<AlertRule> {
  return (await adminAlertRuleCreate(body)) as unknown as AlertRule
}

export async function updateAlertRule(id: number, body: AlertRuleWriteRequest): Promise<AlertRule> {
  return (await adminAlertRuleUpdate(id, body)) as unknown as AlertRule
}

export async function deleteAlertRule(id: number): Promise<void> {
  await adminAlertRuleDelete(id)
}

/** 启用/停用（`enabled` 0/1） */
export async function setAlertRuleEnabled(id: number, enabled: boolean): Promise<AlertRule> {
  return (await adminAlertRuleUpdateStatus(id, { enabled: enabled ? 1 : 0 })) as unknown as AlertRule
}

/**
 * 按渠道测试发送（`POST /admin/alert-channels/{channel}/test`，v10 `Monitor::test_push()`）：用监控设置里已保存的凭据发一条测试告警，
 * 不需要先有规则。**别用 catch 判失败**：接口 200，成败在 `ok` 里。
 */
export async function testAlertChannel(channel: AlertChannel): Promise<AlertChannelTestResult> {
  const res = (await adminAlertChannelTest(channel, {})) as unknown as Partial<AlertChannelTestResult>
  return { ok: !!res.ok, sent: res.sent ?? [], failed: res.failed ?? [], skipped: res.skipped ?? [] }
}

export async function fetchAlertEventList(query: {
  page?: number
  limit?: number
  ruleId?: number | string
  status?: string
} = {}): Promise<AlertEventPage> {
  const rid = query.ruleId === undefined || query.ruleId === '' ? undefined : Number(query.ruleId)
  const data = (await adminAlertEventList({
    page: query.page ?? 1,
    per_page: query.limit ?? 20,
    alert_rule_id: Number.isFinite(rid) ? rid : undefined,
    status: (query.status || undefined) as (typeof ALERT_EVENT_STATUSES)[number] | undefined,
  })) as unknown as V11Data<{ items?: AlertEvent[]; pagination?: { total?: number; page?: number; per_page?: number } }>
  return {
    list: data.items || [],
    total: data.pagination?.total ?? 0,
    page: data.pagination?.page ?? query.page ?? 1,
    limit: data.pagination?.per_page ?? query.limit ?? 20,
  }
}
